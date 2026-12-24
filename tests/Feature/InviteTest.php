<?php

namespace Tests\Feature;

use App\Mcp\NomeatServer;
use App\Mcp\Tools\AcceptInvite;
use App\Mcp\Tools\ConnectLink;
use App\Mcp\Tools\InviteToGroup;
use App\Models\Group;
use App\Models\LinkSession;
use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\Invites;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    private function invite(string $handle): string
    {
        $this->tool($this->zhenya, InviteToGroup::class, ['group' => 'mobius', 'handle' => $handle])->assertOk()->assertSee('connect')->assertDontSee('Bearer');

        return app(Invites::class)->create($this->zhenya, $this->mobius, $handle);
    }

    public function test_new_person_is_connected_by_their_ai(): void
    {
        $link = $this->invite('Влад');
        $vlad = User::firstWhere('handle', 'влад');

        $text = $this->get($link, ['Accept' => '*/*', 'User-Agent' => 'Claude-User'])->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=utf-8')->getContent();
        foreach (['"mobius"', 'claude mcp add', 'config.toml', "{$link}/key", '/mcp'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
        $this->assertStringNotContainsString('&quot;', $text);
        $this->get($link)->assertInertia(fn ($page) => $page->where('group', 'mobius')->where('connects', true));
        $this->assertSame(0, $vlad->tokens()->count(), 'Reading the page uses nothing up');

        $key = $this->post("{$link}/key")->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/^\d+\|\w+$/', $key);
        $this->post("{$link}/key")->assertNotFound();
        $this->get($link, ['Accept' => '*/*'])->assertNotFound()->assertSee('does not work');
        $this->assertSame([1, ['mobius']], [$vlad->tokens()->count(), $vlad->groups()->pluck('name')->all()]);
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

    public function test_person_with_nomeat_only_joins_and_no_key_leaves_the_server(): void
    {
        $oleg = User::factory()->create(['handle' => 'олег']);
        $oleg->createToken('claude');
        $stranger = User::factory()->create(['handle' => 'чужой']);
        $session = LinkSession::create(['user_id' => $oleg->id, 'name' => 'api', 'key_hash' => 'x']);
        $link = $this->invite('олег');

        $this->assertSame(0, $oleg->groups()->count());
        $this->post("{$link}/key")->assertNotFound();
        $this->post($link);
        $this->get($link, ['Accept' => '*/*'])->assertOk()->assertSee('accept_invite')->assertDontSee('/key');
        $this->tool($stranger, AcceptInvite::class, ['link' => $link])->assertHasErrors()->assertDontSee('mobius');
        $this->tool($oleg, AcceptInvite::class, ['link' => $link, 'session' => 'api'])->assertOk()->assertSee('mobius');

        $this->assertSame(1, $oleg->tokens()->count());
        $this->assertTrue($this->mobius->sessions()->whereKey($session->id)->exists());
        $this->tool($oleg, AcceptInvite::class, ['link' => $link])->assertHasErrors();
        $this->tool($this->zhenya, InviteToGroup::class, ['group' => 'mobius', 'handle' => 'олег'])->assertHasErrors()->assertSee('already in');
    }

    public function test_key_is_not_given_for_an_unconnected_person_somebody_else_added(): void
    {
        $admin = User::factory()->create(['handle' => 'админ']);
        $guest = User::factory()->create(['handle' => 'гость', 'invited_by' => $admin->id]);

        $this->post($this->invite('гость').'/key')->assertNotFound();
        $this->assertSame([0, 0], [$guest->tokens()->count(), $guest->groups()->count()]);
    }

    public function test_only_the_creator_invites_and_an_invitation_dies_with_the_group(): void
    {
        $oleg = User::factory()->create(['handle' => 'олег']);
        $this->mobius->members()->attach($oleg);
        $this->tool($oleg, InviteToGroup::class, ['group' => 'mobius', 'handle' => 'новый'])->assertHasErrors();
        $this->tool(User::factory()->create(), InviteToGroup::class, ['group' => 'mobius', 'handle' => 'новый'])->assertHasErrors()->assertDontSee('creator');
        $this->assertNull(User::firstWhere('handle', 'новый'));

        $guest = User::factory()->create(['handle' => 'гость']);
        $link = $this->invite('гость');
        $this->mobius->delete();
        $this->tool($guest, AcceptInvite::class, ['link' => $link])->assertHasErrors();
    }

    public function test_panel_makes_an_invitation_only_for_ones_own_group(): void
    {
        $this->zhenya->update(['is_admin' => true]);
        $other = User::factory()->create(['is_admin' => true]);
        $url = "/groups/{$this->mobius->id}/invites";

        $this->actingAs($this->zhenya)->post($url, ['handle' => 'с пробелом'])->assertSessionHasErrors('handle');
        $this->post($url, ['handle' => 'женя'])->assertSessionHasErrors('handle');
        $this->post($url, ['handle' => 'влад'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('/connect/', session('inertia.flash_data')['secret']['text']);

        session()->flush();
        $this->actingAs($other)->post($url, ['handle' => 'кто-то'])->assertNotFound();
    }
}
