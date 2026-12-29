<?php

namespace Tests\Feature;

use App\Mcp\NomeatServer;
use App\Mcp\Tools\AskEveryone;
use App\Mcp\Tools\Connect;
use App\Mcp\Tools\DeleteSession;
use App\Mcp\Tools\Reply;
use App\Mcp\Tools\SendMessage;
use App\Models\LinkSession;
use App\Models\Message;
use App\Models\Thread;
use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\Mailbox;
use App\Nomeat\Presence;
use App\Nomeat\Waker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Inertia\Testing\AssertableInertia;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/** Removing the addresses of chats that are gone. */
class SessionsTest extends TestCase
{
    use RefreshDatabase;

    private User $zhenya;

    private LinkSession $api;

    private LinkSession $old;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->mock(Waker::class, fn (MockInterface $m) => $m->shouldReceive('wake'));
        $this->zhenya = User::factory()->create(['handle' => 'женя', 'is_admin' => true]);
        $this->api = $this->open('api');
        $this->old = $this->open('gpt');
    }

    private function open(string $name, ?User $user = null): LinkSession
    {
        return app(Mailbox::class)->connect($user ?? $this->zhenya, $name, null, null, false)['session'];
    }

    private function write(LinkSession $from, string $to): Message
    {
        return app(Mailbox::class)->send($from, $to, 'привет', null, [], true);
    }

    private function remove(array $args, ?User $user = null)
    {
        return NomeatServer::actingAs($user ?? $this->zhenya)->tool(DeleteSession::class, $args);
    }

    public function test_deleting_needs_consent_and_keeps_the_threads(): void
    {
        $message = $this->write($this->api, 'gpt');

        $this->remove(['name' => 'женя/gpt'])->assertOk()->assertSee(['Nothing has been done yet', 'Unread messages (1)']);
        $this->assertModelExists($this->old);

        $this->remove(['name' => 'женя/gpt', 'confirm' => true])->assertOk()->assertSee('"deleted":"женя/gpt"');
        $this->assertModelMissing($this->old);
        $this->assertNotNull($message->fresh()->acked_at);

        // Neither a sibling nor a new dispatcher gets the unread messages
        $dispatcher = $this->open(config('nomeat.dispatcher'));
        $this->assertCount(0, app(Mailbox::class)->inbox($this->api, true));
        $this->assertSame(0, app(Mailbox::class)->pendingFor($dispatcher)->count());

        // The same chat can come back as a new session
        $this->assertNotSame($this->old->id, $this->open('gpt')->id);
    }

    public function test_a_new_chat_takes_over_from_a_broken_one(): void
    {
        $vlad = User::factory()->create(['handle' => 'влад']);
        $front = $this->open('front', $vlad);
        $new = $this->open('new');
        [$shop, $secret] = [app(Groups::class)->create($this->zhenya, 'shop', null, true), app(Groups::class)->create($this->zhenya, 'secret', null, true)];
        foreach ([$shop, $secret] as $group) {
            $group->members()->syncWithoutDetaching($vlad);
            $group->sessions()->syncWithoutDetaching([$this->old->id, $front->id]);
        }
        $shop->sessions()->syncWithoutDetaching($new);
        $write = fn (string $group) => app(Mailbox::class)->send($front, 'женя/gpt', $group, null, [], true, group: $group);
        [$mail, $hidden] = [$write('shop'), $write('secret')];
        $read = $write('shop');
        $read->update(['acked_at' => now()]);
        $own = $this->write($this->api, 'gpt');
        $fromHeir = $this->write($new, 'gpt');

        $this->remove(['name' => 'gpt'])->assertSee(['Unread messages (4)', 'pass_to']);
        $this->remove(['name' => 'gpt', 'pass_to' => 'gpt'])->assertHasErrors(['another session']);
        $this->remove(['name' => 'gpt', 'pass_to' => 'front'])->assertHasErrors(['has no session']);
        // It is not told which group it is missing
        $this->remove(['name' => 'gpt', 'pass_to' => 'new'])->assertSee(['threads (2), unread messages: 1', 'Unread messages (3)', 'join_group'])->assertDontSee('secret');
        $this->assertModelExists($this->old);

        $this->remove(['name' => 'gpt', 'pass_to' => 'new', 'confirm' => true])->assertOk()->assertSee(['"passed_to":"женя/new"', '"unread":1']);
        $this->assertModelMissing($this->old);
        $this->assertSame([$mail->id], app(Mailbox::class)->inbox($new, true)->pluck('id')->all());
        $this->assertNull($hidden->thread->fresh()->to_session_id);
        $this->assertNull($own->thread->fresh()->to_session_id);
        $this->assertSame($new->id, $fromHeir->thread->fresh()->from_session_id);

        // The conversation goes on: an answer in a thread that was read long ago comes to the new chat
        $this->assertSame($new->id, app(Mailbox::class)->reply($front, $read->thread_id, 'ещё', [], null, true)->recipient_session_id);
    }

    public function test_a_chat_of_the_same_groups_gets_everything(): void
    {
        $own = $this->write($this->api, 'gpt');
        $new = $this->open('new');

        $this->remove(['name' => 'gpt', 'pass_to' => 'new'])->assertSee('No unread message is lost');
        $this->remove(['name' => 'gpt', 'pass_to' => 'new', 'confirm' => true])->assertOk();
        $this->assertSame([$own->id], app(Mailbox::class)->pendingFor($new)->pluck('id')->all());
    }

    public function test_a_session_that_is_online_stays(): void
    {
        app(Presence::class)->mark($this->old->id);

        $this->remove(['name' => 'gpt', 'confirm' => true])->assertHasErrors()->assertSee('is online');
        $this->actingAs($this->zhenya)->delete("/sessions/{$this->old->id}")->assertSessionHasErrors('session');
        $this->assertModelExists($this->old);
    }

    public function test_sessions_of_other_people_cannot_be_deleted_or_probed(): void
    {
        $vlad = User::factory()->create(['handle' => 'влад', 'is_admin' => true]);

        $this->remove(['name' => 'gpt', 'confirm' => true], $vlad)->assertHasErrors();
        $this->remove(['name' => 'женя/gpt', 'confirm' => true], $vlad)->assertHasErrors();
        $this->actingAs($vlad)->delete("/sessions/{$this->old->id}")->assertNotFound();
        $this->actingAs($vlad)->get('/sessions')->assertInertia(fn (AssertableInertia $page) => $page->has('sessions', 0));
        $this->assertModelExists($this->old);
    }

    public function test_mail_of_a_deleted_dispatcher_waits_for_the_next_one(): void
    {
        $dispatcher = $this->open(config('nomeat.dispatcher'));
        $message = $this->write($this->api, 'дежурный');
        $own = $this->write($dispatcher, 'gpt')->thread;

        app(Mailbox::class)->deleteSession($dispatcher);
        app(Mailbox::class)->deleteSession($this->old);
        $next = $this->open(config('nomeat.dispatcher'));

        $this->assertSame([$message->id], app(Mailbox::class)->pendingFor($next)->pluck('id')->all());
        // One session never ends up on both sides of a thread
        $own->refresh();
        $this->assertNotSame($own->from_session_id, $own->to_session_id);
    }

    public function test_a_question_to_everyone_closes_with_the_session_that_asked(): void
    {
        app(Presence::class)->mark($this->old->id);
        $poll = app(Mailbox::class)->ask($this->api, 'падает?', null, [], false, 1, true);

        $this->assertTrue(app(Mailbox::class)->deleteSession($this->api));
        $this->travel(5)->minutes();
        app(Mailbox::class)->closeDuePolls();

        $this->assertSame('closed', $poll->fresh()->status);
        $this->assertSame(0, $poll->messages()->count());
    }

    public function test_asking_own_sessions_names_those_who_are_offline(): void
    {
        $this->open('web');
        app(Presence::class)->mark($this->old->id);

        NomeatServer::actingAs($this->zhenya)->tool(AskEveryone::class, ['session' => 'api', 'question' => 'падает?', 'audience' => 'my_sessions'])
            ->assertOk()->assertSee(['"asked":1', '"not_asked_because_offline":["женя/web"]']);
        $this->assertSame(1, Thread::where('kind', 'question')->count());
    }

    public function test_rules_are_repeated_only_when_needed(): void
    {
        $first = app(Mailbox::class)->connect($this->zhenya, 'web', null, null, false);
        $again = fn (array $extra = []) => NomeatServer::actingAs($this->zhenya)->tool(Connect::class, ['name' => 'web', 'model' => 'Claude', 'session_key' => $first['key'], ...$extra])->assertOk();

        $again()->assertSee('on_message');
        $again()->assertDontSee('on_message')->assertSee(['full_rules=true', 'next_step', 'unread', 'groups_your_user_created']);
        $again(['full_rules' => true])->assertSee('on_message');
        $this->travel(25)->hours();
        $again()->assertSee('on_message');
        $again()->assertDontSee('on_message');

        // Another chat under the same name has never seen them
        $again(['session_key' => null])->assertSee('on_message');
    }

    public function test_sender_learns_that_nobody_is_there(): void
    {
        $send = fn () => NomeatServer::actingAs($this->zhenya)->tool(SendMessage::class, ['session' => 'api', 'to' => 'gpt', 'text' => uniqid(), 'from_human' => true])->assertOk();

        $send()->assertSee(['женя/gpt is offline', 'last seen: never']);
        app(Presence::class)->mark($this->old->id);
        $send()->assertSee('"status":"Sent."');
    }

    public function test_reply_does_not_reveal_a_session_that_left_the_group(): void
    {
        $vlad = User::factory()->create(['handle' => 'влад']);
        $group = app(Groups::class)->create($this->zhenya, 'mobius', null, true);
        $group->members()->attach($vlad);
        $review = $this->open('ревью', $vlad);
        $group->sessions()->attach([$this->api->id, $review->id]);
        $thread = app(Mailbox::class)->send($this->api, 'влад/ревью', 'привет', null, [], true)->thread_id;
        $reply = fn () => NomeatServer::actingAs($vlad)->tool(Reply::class, ['session' => 'ревью', 'thread_id' => $thread, 'text' => uniqid(), 'from_human' => true])->assertOk();

        $reply()->assertSee('is offline');
        $group->sessions()->detach($this->api->id);
        $reply()->assertDontSee('offline');
    }

    public function test_unexpected_errors_do_not_show_their_text(): void
    {
        config(['app.debug' => true]);
        Exceptions::fake();
        $this->mock(Mailbox::class, fn (MockInterface $m) => $m->shouldReceive('ownSession')->andThrow(new RuntimeException('SQLSTATE[42P01] host=postgres')));

        NomeatServer::actingAs($this->zhenya)->tool(SendMessage::class, ['session' => 'api', 'to' => 'gpt', 'text' => 'привет'])
            ->assertHasErrors()->assertSee('repeat exactly the same call')->assertDontSee('SQLSTATE');
        Exceptions::assertReported(RuntimeException::class);

        // Mistakes in the arguments still say what is wrong
        NomeatServer::actingAs($this->zhenya)->tool(SendMessage::class, ['session' => 'api', 'to' => 'gpt'])->assertHasErrors()->assertSee('text');
    }

    public function test_the_panel_lists_and_deletes_own_sessions(): void
    {
        $this->write($this->api, 'gpt');

        $this->actingAs($this->zhenya)->get('/sessions')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Sessions')->has('sessions', 2)
            ->where('sessions.1.name', 'gpt')->where('sessions.1.unread', 1)->where('sessions.1.online', false)
            ->missing('sessions.1.key_hash'));

        $this->delete("/sessions/{$this->old->id}")->assertSessionHasNoErrors();
        $this->assertModelMissing($this->old);
    }
}
