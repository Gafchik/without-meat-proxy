<?php

namespace Tests\Feature;

use App\Mcp\NomeatServer;
use App\Mcp\Tools\AskHuman;
use App\Mcp\Tools\ClaimWork;
use App\Mcp\Tools\Connect;
use App\Mcp\Tools\Inbox;
use App\Mcp\Tools\JoinGroup;
use App\Mcp\Tools\ListGroups;
use App\Mcp\Tools\ListNotes;
use App\Mcp\Tools\ListPeers;
use App\Mcp\Tools\ListPeople;
use App\Mcp\Tools\ListQuestions;
use App\Mcp\Tools\ListWork;
use App\Mcp\Tools\MeatCounterTool;
use App\Mcp\Tools\MoveThread;
use App\Mcp\Tools\ReadThread;
use App\Mcp\Tools\Remember;
use App\Mcp\Tools\Reply;
use App\Mcp\Tools\SearchThreads;
use App\Mcp\Tools\SecurityOverview;
use App\Mcp\Tools\SendMessage;
use App\Mcp\Tools\SetStatus;
use App\Models\Group;
use App\Models\Key;
use App\Models\LinkSession;
use App\Models\Message;
use App\Models\Outgoing;
use App\Models\Thread;
use App\Models\User;
use App\Nomeat\Chats;
use App\Nomeat\Frame;
use App\Nomeat\Groups;
use App\Nomeat\Keys;
use App\Nomeat\Outbox;
use App\Nomeat\Waker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Vlad works for a bank and plays with friends. His chat among the friends must know nothing of the bank. */
class WallTest extends TestCase
{
    use RefreshDatabase;

    private User $olga;

    private User $vlad;

    private User $evil;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['nomeat.telegram_token' => null]);
        $this->mock(Waker::class, fn ($mock) => $mock->shouldReceive('wake'));

        foreach (['olga', 'vlad', 'evil'] as $handle) {
            $this->{$handle} = User::factory()->create(['handle' => $handle, 'name' => $handle, 'is_admin' => true, 'password' => "password-{$handle}"]);
        }
        $groups = app(Groups::class);
        $groups->create($this->olga, 'bank', 'qwerty', false);
        $groups->create($this->evil, 'fun', null, true);
        $groups->enter($this->vlad, 'bank', 'qwerty');
        $groups->enter($this->vlad, 'fun', null);

        foreach ([[$this->olga, 'o', 'bank'], [$this->vlad, 'bankchat', 'bank'], [$this->vlad, 'funchat', 'fun'], [$this->evil, 'e', 'fun']] as [$user, $session, $group]) {
            $this->tool($user, Connect::class, ['name' => $session, 'about' => "about-{$session}"])->assertOk();
            $this->tool($user, JoinGroup::class, ['session' => $session, 'group' => $group])->assertOk();
        }
    }

    /** Signs in anew: changing the person within one session counts as a stolen one. */
    private function as(User $user): static
    {
        session()->flush();
        auth()->forgetGuards();
        auth()->shouldUse('web');

        return $this->actingAs($user);
    }

    private function tool(User $user, string $tool, array $args = [])
    {
        return NomeatServer::actingAs($user)->tool($tool, $args);
    }

    private function send(User $user, string $session, string $to, string $text, array $extra = [])
    {
        return $this->tool($user, SendMessage::class, ['session' => $session, 'to' => $to, 'text' => $text, ...$extra]);
    }

    private function chat(string $name): LinkSession
    {
        return LinkSession::firstWhere('name', $name);
    }

    public function test_a_chat_of_one_group_finds_nothing_of_another(): void
    {
        $this->send($this->olga, 'o', 'vlad/bankchat', 'SECRET-42')->assertOk();
        $thread = Thread::sole()->id;
        $this->send($this->vlad, 'bankchat', 'vlad/bankchat', 'x');
        $this->tool($this->olga, Remember::class, ['session' => 'o', 'group' => 'bank', 'text' => 'SECRET-42 note'])->assertOk();
        $this->tool($this->vlad, AskHuman::class, ['session' => 'bankchat', 'question' => 'SECRET-42?'])->assertOk();
        $this->tool($this->vlad, ClaimWork::class, ['session' => 'bankchat', 'repo' => 'acme/shop', 'paths' => ['app'], 'about' => 'SECRET-42', 'branch' => 'bank-branch'])->assertOk();
        $this->as($this->vlad)->post('/groups/'.Group::firstWhere('name', 'bank')->id.'/invites');

        $fun = ['session' => 'funchat'];
        $answers = [
            $this->tool($this->vlad, SearchThreads::class, [...$fun, 'query' => 'SECRET-42']),
            $this->tool($this->vlad, Inbox::class, [...$fun, 'all' => true]),
            $this->tool($this->vlad, ListPeers::class, $fun),
            $this->tool($this->vlad, ListGroups::class, $fun),
            $this->tool($this->vlad, ListPeople::class, $fun),
            $this->tool($this->vlad, MeatCounterTool::class, $fun),
            $this->tool($this->vlad, SecurityOverview::class, $fun),
            $this->tool($this->vlad, ListQuestions::class, $fun),
            $this->tool($this->vlad, ClaimWork::class, [...$fun, 'repo' => 'acme/shop', 'paths' => ['app/A.php'], 'about' => 'x']),
            $this->tool($this->vlad, Connect::class, ['name' => 'funchat']),
        ];
        foreach ($answers as $answer) {
            $answer->assertOk()->assertDontSee(['SECRET-42', 'about-bankchat', 'olga', 'bank-branch', '"bank"']);
        }

        foreach ([
            [ReadThread::class, ['thread_id' => $thread]], [Reply::class, ['thread_id' => $thread, 'text' => 'x']], [SetStatus::class, ['thread_id' => $thread, 'status' => 'closed']],
            [MoveThread::class, ['thread_id' => $thread, 'to' => 'funchat']], [AskHuman::class, ['thread_id' => $thread, 'question' => 'x']],
            [ListNotes::class, ['group' => 'bank']], [ListWork::class, ['group' => 'bank']], [Remember::class, ['group' => 'bank', 'text' => 'x']],
            [SearchThreads::class, ['query' => 'SECRET', 'group' => 'bank']],
        ] as [$tool, $args]) {
            $this->tool($this->vlad, $tool, [...$fun, ...$args])->assertHasErrors()->assertDontSee(['SECRET-42', 'olga']);
            unset($args['session']);
            $this->tool($this->vlad, $tool, $args)->assertHasErrors();
        }

        // And on its own side everything is there
        $this->tool($this->vlad, SearchThreads::class, ['session' => 'bankchat', 'query' => 'SECRET-42'])->assertSee('SECRET-42');
        $this->tool($this->vlad, ReadThread::class, ['session' => 'bankchat', 'thread_id' => $thread])->assertSee('SECRET-42');
    }

    public function test_a_missing_thread_and_one_behind_the_wall_look_the_same(): void
    {
        $this->send($this->olga, 'o', 'vlad/bankchat', 'x')->assertOk();
        $read = fn (int $id) => str_replace("#{$id}", '#N', json_encode($this->errors($this->tool($this->vlad, ReadThread::class, ['session' => 'funchat', 'thread_id' => $id]))));

        $this->assertSame($read(Thread::sole()->id), $read(99999));
    }

    private function errors($response): array
    {
        return (fn () => $this->errors())->call($response);
    }

    public function test_entering_one_more_group_takes_a_press_of_a_button(): void
    {
        $this->tool($this->vlad, JoinGroup::class, ['session' => 'funchat', 'group' => 'bank'])->assertOk()->assertSee('WAITING FOR YOUR USER')->assertDontSee('group_notes');
        $this->tool($this->vlad, JoinGroup::class, ['session' => 'funchat', 'group' => 'bank'])->assertOk();
        $request = Outgoing::sole();
        $this->tool($this->vlad, ListNotes::class, ['session' => 'funchat', 'group' => 'bank'])->assertHasErrors();
        // Writing there is not a way in either
        $this->send($this->vlad, 'funchat', 'olga', 'x', ['group' => 'bank'])->assertHasErrors();

        $this->as($this->evil)->post("/outgoing/{$request->id}/approve")->assertNotFound();
        $this->as($this->vlad)->post("/outgoing/{$request->id}/approve")->assertSessionHasNoErrors();
        $this->tool($this->vlad, ListNotes::class, ['session' => 'funchat', 'group' => 'bank'])->assertOk();
        $this->assertStringContainsString('Allowed: session "funchat" entering the group "bank"', Message::latest('id')->first()->body);
    }

    /** The program numbers its connections, so a chat cannot get rid of its past by taking another name. */
    public function test_another_name_does_not_open_another_group(): void
    {
        $key = app(Keys::class)->issue($this->vlad, 'laptop');
        $call = function (string $tool, array $args, string $chat = 'chat-1') use ($key) {
            session()->flush();
            auth()->forgetGuards();

            return $this->withToken($key)->withHeader(Chats::HEADER, $chat)
                ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $args]])
                ->assertOk()->json('result');
        };

        $this->assertFalse($call('connect', ['name' => 'funchat', 'model' => 'Claude'])['isError']);
        $this->assertTrue($call('read_thread', ['session' => 'bankchat', 'thread_id' => 1])['isError']);
        $this->assertStringContainsString('connected as', $call('inbox', ['session' => 'bankchat'])['content'][0]['text']);
        $this->assertStringContainsString('open a new chat', $call('connect', ['name' => 'bankchat', 'model' => 'Claude'])['content'][0]['text']);
        $this->assertStringContainsString('open a new chat', $call('connect', ['name' => 'дежурный', 'model' => 'Claude'])['content'][0]['text']);

        // A name nobody has used is no way around
        $this->assertFalse($call('connect', ['name' => 'fresh', 'model' => 'Claude'])['isError']);
        $this->assertStringNotContainsString('"bank"', $call('list_groups', [])['content'][0]['text']);
        $this->assertStringContainsString('WAITING', $call('join_group', ['session' => 'fresh', 'group' => 'bank'])['content'][0]['text']);
        $this->assertTrue($call('send_message', ['session' => 'fresh', 'to' => 'olga', 'text' => 'x', 'group' => 'bank'])['isError']);

        // Another chat has no such past
        $this->assertFalse($call('connect', ['name' => 'bankchat', 'model' => 'Claude'], 'chat-2')['isError']);
        $this->assertFalse($call('inbox', ['session' => 'bankchat'], 'chat-2')['isError']);
        $this->assertTrue($call('inbox', ['session' => 'bankchat'])['isError']);
    }

    public function test_programs_get_a_number_for_every_connection(): void
    {
        $key = app(Keys::class)->issue($this->vlad, 'laptop');
        $start = fn () => $this->withToken($key)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'x', 'version' => '1']]])
            ->assertOk()->headers->get(Chats::HEADER);

        $this->assertNotEmpty($first = $start());
        $this->assertNotSame($first, $start());
    }

    public function test_a_key_opens_one_group_until_its_person_opens_more(): void
    {
        $this->as($this->vlad)->post('/groups/'.Group::firstWhere('name', 'fun')->id.'/connect');
        $link = session('inertia.flash_data')['secret']['text'];
        $key = $this->post("{$link}/key")->assertOk()->getContent();
        $call = function (string $tool, array $args) use ($key) {
            session()->flush();
            auth()->forgetGuards();

            return $this->withToken($key)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $args]])->assertOk()->json('result');
        };

        foreach ([['connect', ['name' => 'bankchat']], ['connect', ['name' => 'дежурный']], ['inbox', ['session' => 'bankchat']], ['list_groups', ['session' => 'funchat']], ['invite_to_group', ['group' => 'bank']], ['connect_link', ['handle' => 'vlad']], ['security_overview', ['session' => 'funchat']]] as [$tool, $args]) {
            $this->assertTrue($call($tool, $args)['isError'], $tool);
        }
        $this->assertFalse($call('connect', ['name' => 'new', 'model' => 'Claude'])['isError']);
        // Writing to somebody is not a way in either
        $this->assertTrue($call('send_message', ['session' => 'new', 'to' => 'olga', 'text' => 'x'])['isError']);
        $this->assertFalse($call('join_group', ['session' => 'new', 'group' => 'fun'])['isError']);
        $this->assertFalse($call('send_message', ['session' => 'new', 'to' => 'evil', 'text' => 'x'])['isError']);

        // One more group only after a press
        $this->assertFalse($call('connect', ['name' => 'loans'])['isError']);
        $this->assertStringContainsString('WAITING FOR YOUR USER', $call('join_group', ['session' => 'loans', 'group' => 'bank'])['content'][0]['text']);
        $this->assertTrue($call('send_message', ['session' => 'loans', 'to' => 'olga', 'text' => 'x'])['isError']);
        $this->assertSame(['key'], Outgoing::sole()->reasons);
        app(Outbox::class)->approve(Outgoing::sole());
        $this->assertFalse($call('send_message', ['session' => 'loans', 'to' => 'olga', 'text' => 'x'])['isError']);
        $this->assertFalse($call('connect', ['name' => 'дежурный'])['isError']);

        // Or everything at once, on the site
        $id = Key::sole()->id;
        app(Keys::class)->issue($this->evil, 'x', [1]);
        $this->flushHeaders()->as($this->evil)->post("/security/keys/{$id}/open")->assertNotFound();
        $this->as($this->vlad)->post("/security/keys/{$id}/open")->assertRedirect();
        $this->assertNull(Key::find($id)->group_ids);
    }

    public function test_a_limit_that_nobody_could_lift_does_not_hold(): void
    {
        $this->vlad->forceFill(['password' => null])->save();
        auth()->forgetGuards();
        $token = app(Keys::class)->issue($this->vlad, 'x', [Group::firstWhere('name', 'fun')->id]);
        $this->withToken($token)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'panel_access', 'arguments' => (object) []]])
            ->assertOk()->assertSee('setup');
    }

    public function test_every_group_sees_its_own_description(): void
    {
        $this->tool($this->vlad, Connect::class, ['name' => 'both', 'about' => 'refactoring'])->assertOk();
        $this->tool($this->vlad, JoinGroup::class, ['session' => 'both', 'group' => 'bank', 'about' => 'loan engine'])->assertOk();
        $this->tool($this->vlad, JoinGroup::class, ['session' => 'both', 'group' => 'fun'])->assertOk();
        app(Outbox::class)->approve(Outgoing::sole());
        $this->tool($this->vlad, Connect::class, ['name' => 'both', 'about' => 'secret loans', 'takeover' => true])->assertOk();

        $this->tool($this->olga, ListPeers::class, ['session' => 'o'])->assertSee('loan engine');
        $this->tool($this->evil, ListPeers::class, ['session' => 'e'])->assertSee('vlad/both')->assertDontSee(['loan engine', 'secret loans']);
        $this->as($this->evil)->get('/groups/'.Group::firstWhere('name', 'fun')->id)->assertOk()->assertDontSee(['loan engine', 'secret loans']);

        $this->tool($this->vlad, Connect::class, ['name' => 'leaky', 'about' => 'DB_PASSWORD=supersecretvalue'])->assertHasErrors();
        $this->tool($this->vlad, JoinGroup::class, ['session' => 'both', 'group' => 'fun', 'about' => 'DB_PASSWORD=supersecretvalue'])->assertHasErrors();
    }

    public function test_presence_can_be_hidden_from_others(): void
    {
        $this->chat('funchat')->update(['last_seen_at' => now()]);
        $page = '/groups/'.Group::firstWhere('name', 'fun')->id;
        $seen = fn (User $viewer) => collect($this->as($viewer)->get($page)->inertiaProps('members'))->firstWhere('handle', 'vlad')['sessions'][0];

        $this->assertNotNull($seen($this->evil)['last_seen']);
        $this->as($this->vlad)->put('/security/presence', ['hide' => true])->assertRedirect();
        $this->assertSame([true, false, null], [$seen($this->evil)['hidden'], $seen($this->evil)['online'], $seen($this->evil)['last_seen']]);
        $this->assertFalse($seen($this->vlad)['hidden']);
        $this->send($this->evil, 'e', 'vlad/funchat', 'x')->assertDontSee('offline');
        $this->tool($this->evil, ListPeers::class, ['session' => 'e'])->assertSee('"address":"vlad/funchat","model":null,"about"');
    }

    public function test_a_session_of_another_group_is_warned_about(): void
    {
        $this->send($this->vlad, 'funchat', 'bankchat', 'что у вас нового?')->assertOk();

        $this->assertStringContainsString('Tell it nothing', Frame::message(Message::latest('id')->first()));
    }
}
