<?php

namespace Tests\Feature;

use App\Mcp\NomeatServer;
use App\Mcp\Tools\AcceptInvite;
use App\Mcp\Tools\AllowInviting;
use App\Mcp\Tools\ConnectLink;
use App\Mcp\Tools\CreateGroup;
use App\Mcp\Tools\InviteToGroup;
use App\Mcp\Tools\ListGroups;
use App\Mcp\Tools\RemoveFromGroup;
use App\Mcp\Tools\SetPassword;
use App\Mcp\Tools\UpdateGroup;
use App\Models\Group;
use App\Models\LinkSession;
use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\Invites;
use App\Nomeat\People;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** A link to a group that an AI can follow by itself. */
class InviteTest extends TestCase
{
    use RefreshDatabase;

    private User $zhenya;

    private Group $mobius;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        // Not an admin: being the creator of the group is enough
        $this->zhenya = User::factory()->create(['handle' => 'женя', 'is_admin' => false]);
        $this->mobius = app(Groups::class)->create($this->zhenya, 'mobius', '1111', false);
    }

    private function tool(User $user, string $tool, array $args)
    {
        return NomeatServer::actingAs($user)->tool($tool, $args);
    }

    private function invite(): string
    {
        $this->tool($this->zhenya, InviteToGroup::class, ['group' => 'mobius'])->assertOk()->assertSee('connect')->assertDontSee('Bearer');

        // The tool call above signed the creator in, and the link is opened by somebody else
        auth()->forgetGuards();

        return app(Invites::class)->create($this->zhenya, $this->mobius);
    }

    public function test_new_person_picks_a_handle_and_is_connected_by_their_ai(): void
    {
        $link = $this->invite();

        $text = $this->get($link, ['Accept' => '*/*', 'User-Agent' => 'Claude-User'])->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=utf-8')->getContent();
        foreach (['"mobius"', 'claude mcp add', 'config.toml', "'handle=HANDLE' {$link}/key", 'accept_invite', '/mcp'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
        $this->assertStringNotContainsString('&quot;', $text);
        $this->get($link)->assertInertia(fn ($page) => $page->where('group', 'mobius')->where('invite', true)->where('me', null));

        $this->get($link, ['Accept' => 'text/html', 'User-Agent' => 'Mozilla/5.0 Claude/1.0', 'Sec-Fetch-Dest' => 'document'])->assertInertia();

        // Mistakes use nothing up and make no accounts
        $this->post("{$link}/key")->assertStatus(422)->assertSee('still works');
        $this->post("{$link}/key", ['handle' => 'два слова'])->assertStatus(422);
        $this->post("{$link}/key", ['handle' => 'Женя'])->assertStatus(422)->assertSee('taken');
        $this->assertSame([1, 0], [User::count(), $this->zhenya->tokens()->count()]);

        $key = $this->post("{$link}/key", ['handle' => 'Влад'])->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/^\d+\|\w+$/', $key);
        $vlad = User::firstWhere('handle', 'влад');
        $this->assertSame([1, ['mobius'], $this->zhenya->id], [$vlad->tokens()->count(), $vlad->groups()->pluck('name')->all(), $vlad->invited_by]);

        $this->post("{$link}/key", ['handle' => 'второй'])->assertNotFound();
        $this->get($link, ['Accept' => '*/*'])->assertNotFound()->assertSee('does not work');
        $this->assertNull(User::firstWhere('handle', 'второй'));
    }

    public function test_a_broken_off_setup_is_finished_with_the_same_link_and_no_other(): void
    {
        $link = $this->invite();
        $first = $this->post("{$link}/key", ['handle' => 'влад'])->assertOk()->getContent();
        $vlad = User::firstWhere('handle', 'влад');

        // Another link of the same inviter may be in other hands
        $this->post($this->invite().'/key', ['handle' => 'влад'])->assertStatus(422)->assertSee('taken');

        // The key got lost: the same link gives a new one, and the old one stops working
        $second = $this->post("{$link}/key", ['handle' => 'влад'])->assertOk()->getContent();
        $this->assertNotSame($first, $second);
        $this->assertSame([1, 1], [$vlad->tokens()->count(), User::where('handle', 'влад')->count()]);

        // Somebody else's invitation must not reach this account
        $oleg = User::factory()->create(['handle' => 'олег']);
        $foreign = app(Invites::class)->create($oleg, app(Groups::class)->create($oleg, 'чужая', null, true));
        $this->post("{$foreign}/key", ['handle' => 'влад'])->assertStatus(422);

        // Once the key has been used, the link is worth nothing
        $this->withToken($second)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertOk();
        auth()->forgetGuards();
        $this->post("{$link}/key", ['handle' => 'влад'])->assertNotFound();
        $this->assertSame(1, $vlad->tokens()->count());
    }

    public function test_own_chat_is_connected_from_the_page_of_a_group(): void
    {
        $this->zhenya->update(['is_admin' => true]);
        $this->actingAs($this->zhenya)->post("/groups/{$this->mobius->id}/connect")->assertRedirect();
        $secret = session('inertia.flash_data')['secret'];
        $this->assertSame([true, 'mobius'], [$secret['own'], $secret['group']]);

        $text = $this->get($secret['text'], ['Accept' => '*/*'])->assertOk()->getContent();
        foreach (['join_group with group="mobius"', 'paste the same message', 'open a new chat'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
        $this->post($secret['text'].'/key')->assertOk();
        $this->get($secret['text'], ['Accept' => '*/*'])->assertNotFound()->assertSee('join_group');

        // Another key does not cut the first one off
        $this->post("/groups/{$this->mobius->id}/connect");
        $this->assertSame(1, $this->zhenya->tokens()->count());

        $this->tool($this->zhenya, ConnectLink::class, ['handle' => 'женя', 'group' => 'mobius', 'confirm' => true])->assertOk()->assertSee('зайди в группу mobius');
        $this->tool($this->zhenya, ConnectLink::class, ['handle' => 'женя', 'group' => 'чужая', 'confirm' => true])->assertHasErrors();

        $this->actingAs(User::factory()->create(['is_admin' => true]))->post("/groups/{$this->mobius->id}/connect")->assertNotFound();
    }

    public function test_person_with_nomeat_enters_under_their_own_account(): void
    {
        [$oleg, $late] = User::factory()->count(2)->create();
        $session = LinkSession::create(['user_id' => $oleg->id, 'name' => 'api', 'key_hash' => 'x']);
        $link = $this->invite();
        $people = User::count();

        // Whoever is in already does not use the link up
        $this->tool($this->zhenya, AcceptInvite::class, ['link' => $link])->assertOk();
        $this->tool($oleg, AcceptInvite::class, ['link' => $link, 'session' => 'api'])->assertOk()->assertSee('mobius');

        $this->assertTrue($this->mobius->sessions()->whereKey($session->id)->exists());
        $this->assertSame([$people, 0], [User::count(), $oleg->tokens()->count()]);
        $this->tool($late, AcceptInvite::class, ['link' => $link])->assertHasErrors()->assertDontSee('mobius');
        $this->assertSame(0, $late->groups()->count());

        // An old entry in the settings leads to another server, and a new link is not to blame
        $this->tool($late, AcceptInvite::class, ['link' => 'https://other.example/connect/'.str_repeat('a', 48)])
            ->assertHasErrors()->assertSee('another nomeat server, other.example');
    }

    public function test_only_the_creator_invites_and_an_invitation_dies_with_the_group(): void
    {
        $oleg = User::factory()->create(['handle' => 'олег']);
        $this->mobius->members()->attach($oleg);
        $this->tool($oleg, InviteToGroup::class, ['group' => 'mobius'])->assertHasErrors();
        $this->tool(User::factory()->create(), InviteToGroup::class, ['group' => 'mobius'])->assertHasErrors()->assertDontSee('creator');

        $link = $this->invite();
        $this->mobius->delete();
        $this->tool(User::factory()->create(), AcceptInvite::class, ['link' => $link])->assertHasErrors();
        $this->post("{$link}/key", ['handle' => 'гость'])->assertNotFound();
    }

    public function test_the_creator_lets_a_member_invite_and_takes_it_back(): void
    {
        $oleg = User::factory()->create(['handle' => 'олег', 'is_admin' => true]);
        $this->mobius->members()->attach($oleg);
        $allow = fn (User $by, string $handle, bool $allow, array $extra = []) => $this->tool($by, AllowInviting::class, ['group' => 'mobius', 'handle' => $handle, 'allow' => $allow, ...$extra]);

        $allow($oleg, 'олег', true, ['confirm' => true])->assertHasErrors()->assertSee('Only the creator');
        $allow($this->zhenya, 'никто', true)->assertHasErrors();
        $allow($this->zhenya, 'олег', true)->assertOk()->assertSee('Nothing has been done');
        $this->tool($oleg, InviteToGroup::class, ['group' => 'mobius'])->assertHasErrors()->assertSee('may not invite');

        $allow($this->zhenya, 'Олег', true, ['confirm' => true])->assertOk();
        $this->tool($oleg, InviteToGroup::class, ['group' => 'mobius'])->assertOk()->assertSee('/connect/');
        foreach ([$oleg, $this->zhenya] as $person) {
            $this->mobius->sessions()->attach($person->linkSessions()->create(['name' => 'чат', 'key_hash' => 'x']));
        }
        $this->tool($oleg, ListGroups::class, ['session' => 'чат'])->assertSee('"your_user_may_invite":true')->assertDontSee('allowed_to_invite');
        $this->tool($this->zhenya, ListGroups::class, ['session' => 'чат'])->assertSee('"allowed_to_invite":["олег"]');

        // Nothing but inviting
        $this->tool($oleg, RemoveFromGroup::class, ['group' => 'mobius', 'handle' => 'женя', 'confirm' => true])->assertHasErrors();
        $this->tool($oleg, UpdateGroup::class, ['group' => 'mobius', 'password' => 'другой-пароль-2'])->assertHasErrors();
        $this->actingAs($oleg)->delete("/groups/{$this->mobius->id}")->assertNotFound();

        auth()->forgetGuards();
        $invites = app(Invites::class);
        [$used, $left] = [$invites->create($oleg, $this->mobius), $invites->create($oleg, $this->mobius)];
        $this->post("{$used}/key", ['handle' => 'гость'])->assertOk();
        $this->assertSame($oleg->id, User::firstWhere('handle', 'гость')->invited_by);

        // Taking the right back stops the links that are still out there, and people stay
        $allow($this->zhenya, 'олег', false)->assertOk();
        auth()->forgetGuards();
        $this->post("{$left}/key", ['handle' => 'второй'])->assertNotFound();
        $this->assertTrue($this->mobius->members()->where('handle', 'гость')->exists());

        // It does not come back with a new membership
        $allow($this->zhenya, 'олег', true, ['confirm' => true])->assertOk();
        app(Groups::class)->remove($this->mobius, $oleg);
        $this->assertNull($invites->find(basename($left)));
        $this->mobius->members()->attach($oleg);
        $this->assertFalse(app(Groups::class)->mayInvite($this->mobius, $oleg));
    }

    public function test_the_right_to_invite_is_given_on_the_page_of_the_group(): void
    {
        $this->zhenya->update(['is_admin' => true]);
        $oleg = User::factory()->create(['is_admin' => true]);
        $this->mobius->members()->attach($oleg);
        $page = "/groups/{$this->mobius->id}";

        $this->actingAs($oleg)->post("{$page}/invites")->assertNotFound();
        $this->put("{$page}/members/{$oleg->id}/inviting", ['allow' => true])->assertNotFound();

        $this->actingAs($this->zhenya)->put("{$page}/members/{$oleg->id}/inviting", ['allow' => true])->assertRedirect();
        $this->put("{$page}/members/{$this->zhenya->id}/inviting", ['allow' => true])->assertStatus(422);

        $this->actingAs($oleg)->get($page)->assertInertia(fn ($p) => $p->where('group.can_invite', true)->where('group.is_mine', false));
        $this->post("{$page}/invites")->assertRedirect();
        $this->assertSame('mobius', session('inertia.flash_data')['secret']['group']);
    }

    public function test_new_person_may_set_a_password_right_in_the_chat(): void
    {
        $link = $this->invite();
        $this->assertStringContainsString("--data-urlencode 'password=PASSWORD'", $this->get($link, ['Accept' => '*/*'])->getContent());

        // A bad password makes no account and does not use the link up
        foreach (['короткий', '111111111111'] as $bad) {
            $this->post("{$link}/key", ['handle' => 'влад', 'password' => $bad])->assertStatus(422)->assertSee('still works')->assertDontSee($bad);
        }
        $this->assertNull(User::firstWhere('handle', 'влад'));

        $this->post("{$link}/key", ['handle' => 'влад', 'password' => "мой ' пароль 1"])->assertOk();
        $this->post('/login', ['handle' => 'влад', 'password' => "мой ' пароль 1"])->assertRedirect('/groups');
    }

    public function test_first_password_is_set_by_the_ai_and_never_replaced(): void
    {
        $this->post($this->invite().'/key', ['handle' => 'влад'])->assertOk();
        $vlad = User::firstWhere('handle', 'влад');
        $set = fn (string $password) => $this->tool($vlad->fresh(), SetPassword::class, ['password' => $password]);

        $set('короткий')->assertHasErrors()->assertDontSee('короткий');
        $set('первый-пароль')->assertOk()->assertSee('/login')->assertDontSee('первый-пароль');
        $set('другой-пароль')->assertHasErrors()->assertSee('already had a password');
        $this->assertTrue(Hash::check('первый-пароль', $vlad->fresh()->password));
        $this->tool($vlad->fresh(), CreateGroup::class, ['name' => 'своя'])->assertOk();

        // Access that was taken away does not come back this way
        app(People::class)->revokePanel($vlad->fresh());
        $set('третий-пароль')->assertHasErrors();
        $this->assertFalse($vlad->fresh()->is_admin);
    }

    public function test_panel_makes_an_invitation_only_for_ones_own_group(): void
    {
        $this->zhenya->update(['is_admin' => true]);
        $url = "/groups/{$this->mobius->id}/invites";

        $this->actingAs($this->zhenya)->post($url)->assertRedirect();
        $secret = session('inertia.flash_data')['secret'];
        $this->assertSame([true, 'mobius'], [$secret['invite'], $secret['group']]);

        session()->flush();
        $this->actingAs(User::factory()->create(['is_admin' => true]))->post($url)->assertNotFound();
    }
}
