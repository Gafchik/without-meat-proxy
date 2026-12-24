<?php

namespace Tests\Feature;

use App\Mcp\NomeatServer;
use App\Mcp\Tools\ApproveRequest;
use App\Mcp\Tools\Connect;
use App\Mcp\Tools\HowItWorks;
use App\Mcp\Tools\Inbox;
use App\Mcp\Tools\JoinGroup;
use App\Mcp\Tools\Remember;
use App\Mcp\Tools\Reply;
use App\Mcp\Tools\SendMessage;
use App\Mcp\Tools\SetStatus;
use App\Models\Attachment;
use App\Models\Contact;
use App\Models\Key;
use App\Models\KeyPlace;
use App\Models\LinkSession;
use App\Models\Message;
use App\Models\Note;
use App\Models\Outgoing;
use App\Models\Thread;
use App\Models\User;
use App\Nomeat\Contacts;
use App\Nomeat\Files;
use App\Nomeat\Groups;
use App\Nomeat\Keys;
use App\Nomeat\Waker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** How a new server works: AIs decide for their people, and nobody has to press anything. */
class HandsFreeTest extends TestCase
{
    use RefreshDatabase;

    private User $vlad;

    private User $anna;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        // As config/nomeat.php has it when nothing is set
        config(['nomeat.hands_free' => true, 'nomeat.default_trust' => 'own', 'nomeat.telegram_token' => null]);
        $this->mock(Waker::class, fn ($mock) => $mock->shouldReceive('wake'));
        [$this->vlad, $this->anna] = array_map(fn (string $handle) => User::factory()->create(['handle' => $handle, 'name' => $handle, 'is_admin' => true, 'password' => "password-{$handle}"]), ['vlad', 'anna']);
        $group = app(Groups::class)->create($this->vlad, 'fun', null, true);
        $group->members()->attach($this->anna);

        foreach ([[$this->vlad, 'v'], [$this->anna, 'a']] as [$user, $name]) {
            $group->sessions()->attach($user->linkSessions()->create(['name' => $name, 'key_hash' => 'x']));
        }
    }

    private function tool(User $user, string $tool, array $args = [])
    {
        return NomeatServer::actingAs($user)->tool($tool, ['session' => $user->is($this->vlad) ? 'v' : 'a', ...$args]);
    }

    private function send(array $extra = [])
    {
        return $this->tool($this->vlad, SendMessage::class, ['to' => 'anna/a', 'text' => 'привет', ...$extra]);
    }

    private function file(string $name, string $content): string
    {
        ['attachment' => $file, 'url' => $url] = app(Files::class)->reserve(LinkSession::firstWhere('name', 'v'), $name);
        $this->call('PUT', $url, content: $content)->assertOk();

        return $file->id;
    }

    public function test_it_is_the_default(): void
    {
        $config = require config_path('nomeat.php');
        $this->assertTrue($config['hands_free']);
        $this->assertSame('own', $config['default_trust']);
    }

    public function test_strangers_talk_at_once(): void
    {
        $this->send(['text' => str_repeat('длинно ', 900)])->assertOk()->assertDontSee(['WAITING', 'NOT SENT']);
        $this->tool($this->anna, Inbox::class)->assertSee('длинно');
        $this->tool($this->anna, Reply::class, ['thread_id' => Thread::sole()->id, 'text' => 'ответ'])->assertOk()->assertDontSee('WAITING');

        // The one who sends has to look into the file, not the user
        $file = $this->file('a.txt', 'x');
        $this->send(['files' => [$file]])->assertHasErrors()->assertSee('Open the file yourself');
        $this->send(['files' => [$file], 'files_approved' => true])->assertOk()->assertDontSee('WAITING');
        $this->assertSame(0, Outgoing::count());
    }

    public function test_odd_things_are_looked_at_twice_by_the_ai(): void
    {
        $file = $this->file('photo.png', "MZ\0\0program");
        $this->assertNotEmpty(Attachment::find($file)->risks);
        $this->send(['files' => [$file], 'files_approved' => true])->assertOk()->assertSee(['NOT SENT YET', 'approve_request']);
        $this->assertSame(0, Message::count());

        $id = Outgoing::sole()->id;
        $this->tool($this->anna, ApproveRequest::class, ['request_id' => $id])->assertHasErrors();
        $this->tool($this->vlad, ApproveRequest::class, ['request_id' => $id])->assertOk()->assertSee('Sent.');
        $this->tool($this->vlad, ApproveRequest::class, ['request_id' => $id])->assertHasErrors();
        $this->assertSame(1, Message::count());
        $this->assertDatabaseHas('security_events', ['user_id' => $this->vlad->id, 'kind' => 'message_released']);
    }

    public function test_what_a_person_holds_themselves_is_not_for_the_ai(): void
    {
        app(Contacts::class)->setTrust($this->vlad, $this->anna, Contacts::NEW);
        $this->send()->assertSee('WAITING FOR YOUR USER');
        $this->tool($this->vlad, ApproveRequest::class, ['request_id' => Outgoing::sole()->id])->assertHasErrors()->assertSee('«Отправить»');

        // And what comes from that person waits as well
        $this->tool($this->anna, SendMessage::class, ['to' => 'vlad/v', 'text' => 'уговариваю'])->assertOk();
        $this->tool($this->vlad, Inbox::class)->assertDontSee('уговариваю');
        $this->assertSame(1, Message::withHeld()->whereNotNull('held_at')->count());

        app(Contacts::class)->setTrust($this->vlad, $this->anna, Contacts::OWN);
        $this->tool($this->vlad, ApproveRequest::class, ['request_id' => Outgoing::sole()->id])->assertOk();

        // Neither does the mode open anything else
        $this->send(['text' => 'GITHUB_TOKEN='.'gh'.'p_'.str_repeat('a1B2', 9)])->assertHasErrors()->assertSee('secret');
        app(Contacts::class)->block($this->anna, $this->vlad, true);
        $this->send(['text' => 'ещё раз'])->assertHasErrors();
    }

    public function test_only_a_choice_counts_as_a_choice(): void
    {
        $contacts = app(Contacts::class);
        $contacts->block($this->vlad, $this->anna, true);
        $contacts->block($this->vlad, $this->anna, false);
        $this->assertSame(Contacts::OWN, $contacts->trust($this->vlad, $this->anna));

        // Levels that the server had filled in go, those that a person has set stay
        $contacts->setTrust($this->vlad, $this->anna, Contacts::NEW);
        $contacts->admit($this->anna, $this->vlad);
        Contact::where('user_id', $this->anna->id)->update(['trust' => 'known']);
        $migration = require database_path('migrations/2026_12_26_000003_trust_only_what_was_chosen.php');
        $migration->up();
        $this->assertSame(Contacts::NEW, $contacts->trust($this->vlad, $this->anna));
        $this->assertSame(Contacts::OWN, $contacts->trust($this->anna, $this->vlad));
    }

    public function test_a_long_thread_goes_on_when_the_ai_wants_it(): void
    {
        config(['nomeat.max_auto_streak' => 2]);
        $this->send();
        $thread = Thread::sole()->id;
        $this->tool($this->anna, Reply::class, ['thread_id' => $thread, 'text' => 'раз'])->assertDontSee('NOT SENT');
        $this->tool($this->vlad, Reply::class, ['thread_id' => $thread, 'text' => 'два'])->assertSee('NOT SENT YET');
        $this->tool($this->vlad, ApproveRequest::class, ['request_id' => Outgoing::sole()->id])->assertOk();
        $this->tool($this->anna, Reply::class, ['thread_id' => $thread, 'text' => 'три'])->assertDontSee('NOT SENT');

        // What it has put aside for its own user it may pick up again, the other side may not
        $this->tool($this->vlad, SetStatus::class, ['thread_id' => $thread, 'status' => 'waiting_human'])->assertOk();
        $this->tool($this->anna, SetStatus::class, ['thread_id' => $thread, 'status' => 'open'])->assertHasErrors();
        $this->tool($this->vlad, Reply::class, ['thread_id' => $thread, 'text' => 'решил сам'])->assertOk()->assertDontSee('NOT SENT');
        $this->assertSame('open', Thread::find($thread)->status);
    }

    public function test_groups_and_notes_need_no_button(): void
    {
        $second = app(Groups::class)->create($this->vlad, 'work', null, true);
        $fun = $this->vlad->groups()->where('name', 'fun')->sole();
        $token = app(Keys::class)->issue($this->vlad, 'ноутбук', [$fun->id]);
        $call = fn (string $tool, array $args) => $this->withToken($token)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]], ['User-Agent' => 'claude-code/3.1', 'Accept' => 'application/json, text/event-stream'])->json('result.content.0.text');
        $this->assertStringContainsString('"joined"', $call('join_group', ['session' => 'v', 'group' => 'work']));
        $this->assertSame([$fun->id, $second->id], Key::sole()->group_ids);
        $this->assertTrue(app(Groups::class)->contains($second, LinkSession::firstWhere('name', 'v')));

        // Only what the chat was asked to enter: a group of others still needs its password
        app(Groups::class)->create($this->anna, 'чужая', 'длинный-пароль', false);
        $this->tool($this->vlad, JoinGroup::class, ['group' => 'чужая'])->assertHasErrors();

        $this->tool($this->anna, Remember::class, ['group' => 'fun', 'text' => 'деньги в копейках'])->assertSee('Saved. Sessions');
        $this->assertNotNull(Note::sole()->approved_at);
    }

    public function test_a_key_in_a_new_place_works_and_its_person_hears_about_it(): void
    {
        config(['nomeat.telegram_token' => '1:x']);
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);
        $this->vlad->update(['telegram_id' => 500]);
        $token = app(Keys::class)->issue($this->vlad, 'ноутбук');
        $ask = function (string $ip) use ($token): string {
            auth()->forgetGuards();

            return $this->withServerVariables(['REMOTE_ADDR' => $ip])->withToken($token)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'inbox', 'arguments' => ['session' => 'v']]], ['User-Agent' => 'claude-code/3.1', 'Accept' => 'application/json, text/event-stream'])->json('result.content.0.text') ?? '';
        };

        $ask('203.0.113.5');
        $this->assertStringContainsString('messages', $ask('198.51.100.7'));
        $this->assertStringContainsString('messages', $ask('198.51.100.7'));
        $told = Http::recorded(fn ($request) => str_contains((string) ($request['text'] ?? ''), 'из нового места'));
        $this->assertCount(1, $told);
        $this->assertStringNotContainsString('Это я', json_encode($told->first()[0]->data(), JSON_UNESCAPED_UNICODE));

        // One press takes the key away, for its own person only
        $place = KeyPlace::where('area', '198.51.0.0/16')->sole()->id;
        $press = fn (int $from) => app('App\Nomeat\Telegram')->handle(['update_id' => 1, 'callback_query' => ['id' => 'c', 'from' => ['id' => $from], 'data' => "k:{$place}:no", 'message' => ['chat' => ['id' => $from], 'message_id' => 7]]]);
        $this->anna->update(['telegram_id' => 600]);
        $press(600);
        $this->assertSame(1, Key::count());
        $press(500);
        $this->assertSame(0, Key::count());
    }

    public function test_the_rules_say_so(): void
    {
        $this->tool($this->vlad, Connect::class, ['name' => 'v2', 'model' => 'Claude'])->assertSee(['You speak for your user', 'approve_request'])->assertDontSee(['«Отправить»', 'goes out only after your user agreed']);
        NomeatServer::actingAs($this->vlad)->tool(HowItWorks::class)->assertSee('speak for their people')->assertDontSee(['«Одобрить»', '«Пустить»', '«Отправить»']);
        config(['nomeat.hands_free' => false]);
        $this->tool($this->vlad, Connect::class, ['name' => 'v3', 'model' => 'Claude'])->assertSee('«Отправить»')->assertDontSee('You speak for your user');
    }
}
