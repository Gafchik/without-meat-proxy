<?php

namespace Tests\Feature;

use App\Mcp\NomeatServer;
use App\Mcp\Tools\Ack;
use App\Mcp\Tools\Inbox;
use App\Mcp\Tools\Reply;
use App\Models\LinkSession;
use App\Models\Message;
use App\Models\Thread;
use App\Models\User;
use App\Nomeat\Chats;
use App\Nomeat\Frame;
use App\Nomeat\Mailbox;
use App\Nomeat\Presence;
use App\Nomeat\Updates;
use App\Nomeat\Waker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** After a deploy the open chats learn what is new, and their programs read the list of tools again. */
class UpdatesTest extends TestCase
{
    use RefreshDatabase;

    private function open(User $user, string $name, bool $online = true): LinkSession
    {
        $session = app(Mailbox::class)->connect($user, $name, null, null, false)['session'];
        $online && app(Presence::class)->mark($session->id);

        return $session;
    }

    private function announce(): int
    {
        $this->assertSame(0, app(Updates::class)->announce());
        $this->travel(61)->seconds();
        LinkSession::where('name', 'not like', 'closed%')->pluck('id')->each(app(Presence::class)->mark(...));

        return app(Updates::class)->announce();
    }

    public function test_only_open_chats_are_told_and_only_once(): void
    {
        $user = User::factory()->create();
        $open = $this->open($user, 'open');
        $this->open(User::factory()->create(), 'other');
        $this->open($user, 'closed', false);
        $this->mock(Waker::class, fn ($mock) => $mock->shouldReceive('wake')->times(2));

        // A new server has nothing to compare with, and without a change of the tools nobody is woken
        $this->assertSame(0, $this->announce());
        $this->assertSame(0, $this->announce());

        // The next deploy brings one tool, changes another one and drops a third
        $known = Cache::get('nomeat:announced');
        unset($known['tools']['list_tasks']);
        $known['tools']['reply'] = 'old';
        $known['tools']['old_tool'] = 'x';
        Cache::forever('nomeat:announced', $known);
        $this->travel(2)->hours();
        $this->assertSame(2, $this->announce());

        $message = Message::where('recipient_session_id', $open->id)->sole();
        $this->assertSame("New tools: list_tasks\nChanged tools: reply\nRemoved tools: old_tool", $message->body);
        $this->assertStringContainsString('(the server)', Frame::message($message));
        $this->assertStringContainsString('from the server, not from a person', Frame::message($message));

        $tool = fn (string $class, array $args = []) => NomeatServer::actingAs($user)->tool($class, ['session' => 'open', ...$args]);
        $tool(Inbox::class)->assertSee(['what_changed', 'the server', 'list_tasks'])->assertDontSee('data_from_sender');
        $tool(Reply::class, ['thread_id' => $message->thread_id, 'text' => 'ок'])->assertHasErrors(['nobody to reply to']);
        $tool(Ack::class, ['message_ids' => [$message->id]])->assertOk();
        $tool(Inbox::class)->assertDontSee('list_tasks');
        $this->assertSame(2, Thread::where('kind', 'update')->count());
        $this->assertSame(0, $this->announce());
    }

    public function test_chats_are_told_a_few_at_a_time(): void
    {
        config(['nomeat.updates_per_minute' => 2]);
        $this->mock(Waker::class, fn ($mock) => $mock->shouldReceive('wake'));
        $user = User::factory()->create();
        foreach (range(1, 5) as $n) {
            $this->open($user, "chat {$n}");
        }

        Cache::forever('nomeat:announced', ['tools' => ['old' => 'x']]);
        $this->assertSame(2, $this->announce());
        // Another deploy meanwhile: nobody misses the first message and nobody gets both at once
        Cache::forever('nomeat:announced', ['tools' => ['x' => 'y']]);
        $this->assertSame([2, 1, 0], [app(Updates::class)->announce(), app(Updates::class)->announce(), app(Updates::class)->announce()]);
        $this->assertSame(5, Message::distinct()->count('recipient_session_id'));
        $this->assertSame(5, Message::count());
    }

    public function test_a_program_with_an_old_list_is_asked_to_read_it_again(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('claude')->plainTextToken;
        $this->open($user, 'open');
        $rpc = fn (string $method, array $params, string $chat = 'one'): TestResponse => $this->withToken($token)
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], ['Accept' => 'application/json, text/event-stream', Chats::HEADER => $chat])->assertOk();
        $call = fn (string $chat = 'one') => $rpc('tools/call', ['name' => 'inbox', 'arguments' => ['session' => 'open']], $chat);

        $this->assertTrue($rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'x', 'version' => '1']])->json('result.capabilities.tools.listChanged'));
        $rpc('tools/list', []);
        $this->assertIsArray($call()->json('result.content'));

        // A deploy
        Cache::put('nomeat:tools:'.hash('sha256', 'one'), 'old');
        $stream = $call()->streamedContent();
        $this->assertStringContainsString(trim(json_encode(Updates::SIGNAL), '"'), $stream);
        $this->assertStringContainsString('"result"', $stream);
        // A program that does not listen is not asked with every call
        $this->assertIsArray($call()->json('result.content'));

        // Newer programs send no number: the chat is told once after connect and once after a deploy
        $session = LinkSession::sole();
        $this->assertStringContainsString('"result"', $call('')->streamedContent());
        $this->assertIsArray($call('')->json('result.content'));
        app(Updates::class)->connected($session);
        $this->assertStringContainsString('list_changed', $call('')->streamedContent());

        // And one that reads no streams gets plain JSON
        app(Updates::class)->connected($session);
        $this->withToken($token)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'inbox', 'arguments' => ['session' => 'open']]], ['Accept' => 'application/json', Chats::HEADER => ''])->assertOk()->assertJsonPath('result.isError', false);
    }
}
