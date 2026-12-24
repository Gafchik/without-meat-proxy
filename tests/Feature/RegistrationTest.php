<?php

namespace Tests\Feature;

use App\Mcp\NomeatServer;
use App\Mcp\Tools\PanelAccessTool;
use App\Models\Attachment;
use App\Models\Group;
use App\Models\LinkSession;
use App\Models\User;
use App\Nomeat\Files;
use App\Nomeat\Groups;
use App\Nomeat\Invites;
use App\Nomeat\NomeatException;
use App\Nomeat\People;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Anyone may register, so a stranger must neither learn too much nor use up the server. */
class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private User $zhenya;

    private Group $closed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->zhenya = User::factory()->create(['handle' => 'женя', 'is_admin' => true]);
        $groups = app(Groups::class);
        $groups->create($this->zhenya, 'open', null, true);
        $this->closed = $groups->create($this->zhenya, 'closed', '1111', true);
        $groups->create($this->zhenya, 'hidden-one', '2222', false);
    }

    private function register(string $handle)
    {
        return $this->post('/register', ['handle' => $handle, 'password' => 'длинный-пароль', 'password_confirmation' => 'длинный-пароль']);
    }

    public function test_a_person_registers_joins_groups_and_creates_their_own(): void
    {
        $this->get('/register')->assertInertia(fn ($page) => $page->component('Register'));
        $this->register('женя')->assertSessionHasErrors('handle');
        $this->register('два слова')->assertSessionHasErrors('handle');
        $this->post('/register', ['handle' => 'влад', 'password' => 'короткий', 'password_confirmation' => 'короткий'])->assertSessionHasErrors('password');
        $this->register(' Влад ')->assertRedirect('/groups');
        $vlad = User::firstWhere('handle', 'влад');
        $this->assertAuthenticatedAs($vlad);

        $this->get('/groups')->assertDontSee('hidden-one')->assertInertia(fn ($page) => $page
            ->where('connected', false)->has('groups', 0)->has('joinable', 2)->where('joinable.0', ['name' => 'closed', 'has_password' => true])->where('joinable.1.name', 'open'));
        $this->post('/groups/join', ['name' => 'open'])->assertSessionHasNoErrors();
        $this->post('/groups/join', ['name' => 'closed', 'password' => 'мимо'])->assertSessionHasErrors('password');
        $this->post('/groups/join', ['name' => 'Closed', 'password' => '1111'])->assertRedirect("/groups/{$this->closed->id}");
        $this->post('/groups', ['name' => 'своя', 'password' => 'пароль-номер-3'])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(['open', 'closed', 'своя'], $vlad->groups()->pluck('name')->all());

        $this->post("/groups/{$this->closed->id}/leave")->assertRedirect('/groups');
        $this->get("/groups/{$this->closed->id}")->assertNotFound();
        $this->post('/groups/'.Group::firstWhere('name', 'своя')->id.'/leave')->assertStatus(422);

        $this->post("/people/{$vlad->id}/command")->assertRedirect();
        $this->post(session('inertia.flash_data')['secret']['text'].'/key')->assertOk();
        $this->get('/groups')->assertInertia(fn ($page) => $page->where('connected', true));
    }

    public function test_missing_and_hidden_groups_look_the_same(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        foreach (['hidden-one', 'нет такой'] as $name) {
            $this->post('/groups/join', ['name' => $name, 'password' => 'мимо'])
                ->assertSessionHasErrors(['password' => 'Не вышло: такой группы нет или пароль не подходит. После нескольких ошибок вход закрывается на 10 минут.']);
        }
    }

    public function test_registration_is_limited_and_can_be_switched_off(): void
    {
        config(['nomeat.registrations_per_address' => 2]);

        foreach (['раз', 'два', 'три'] as $handle) {
            $this->register($handle);
            $this->post('/logout');
        }
        $this->assertSame(['два', 'раз'], User::whereKeyNot($this->zhenya->id)->orderBy('handle')->pluck('handle')->all());

        config(['nomeat.registration' => false]);
        $this->get('/register')->assertNotFound();
        $this->register('четыре')->assertNotFound();
    }

    public function test_many_accounts_do_not_help_to_guess_a_group_password(): void
    {
        config(['nomeat.join_attempts_network' => 3]);

        foreach (range(1, 4) as $i) {
            try {
                app(Groups::class)->enter(User::factory()->create(), 'closed', "мимо{$i}");
            } catch (NomeatException $e) {
                $last = $e->getMessage();
            }
        }

        $this->assertStringContainsString('paused', $last);
    }

    public function test_invited_person_signs_in_or_registers_and_enters_in_the_browser(): void
    {
        $vlad = User::factory()->create(['handle' => 'влад', 'password' => 'длинный-пароль', 'is_admin' => true]);
        $invite = fn () => app(Invites::class)->create($this->zhenya, $this->closed);

        $link = $invite();
        $this->post($link)->assertRedirect();
        $this->get($link)->assertInertia(fn ($page) => $page->where('me', null));
        $this->post('/login', ['handle' => 'влад', 'password' => 'длинный-пароль'])->assertRedirect($link);
        $this->get($link)->assertInertia(fn ($page) => $page->where('me', 'влад'));
        $this->post($link)->assertRedirect("/groups/{$this->closed->id}");
        $this->assertSame(1, $vlad->groups()->count());
        $this->post('/logout');

        $link = $invite();
        $this->get($link);
        $this->register('новый')->assertRedirect($link);
        $this->post($link)->assertRedirect("/groups/{$this->closed->id}");
    }

    public function test_an_invited_person_gets_the_first_password_alone_but_never_a_second(): void
    {
        $guest = app(People::class)->add($this->zhenya, 'гость', null, []);
        $ask = fn () => NomeatServer::actingAs($guest->fresh())->tool(PanelAccessTool::class);

        $ask()->assertOk()->assertSee('setup');
        $guest->fresh()->update(['password' => 'длинный-пароль']);
        $ask()->assertHasErrors()->assertDontSee('/setup/');

        app(People::class)->revokePanel($guest->fresh());
        $ask()->assertHasErrors();
        $this->assertFalse($guest->fresh()->is_admin);
    }

    public function test_nobody_fills_the_disk_or_the_database(): void
    {
        config(['nomeat.max_stored_user' => 100, 'nomeat.max_stored' => 150, 'nomeat.max_groups' => 3, 'nomeat.max_sessions' => 1]);
        $session = LinkSession::create(['user_id' => $this->zhenya->id, 'name' => 'api', 'key_hash' => 'x']);
        Attachment::create(['user_id' => $this->zhenya->id, 'name' => 'a'])->update(['size' => 100]);
        $other = LinkSession::create(['user_id' => User::factory()->create()->id, 'name' => 'api', 'key_hash' => 'x']);
        Attachment::create(['user_id' => User::factory()->create()->id, 'name' => 'b'])->update(['size' => 50]);

        foreach ([fn () => app(Files::class)->reserve($session, 'c'), fn () => app(Files::class)->reserve($other, 'c'), fn () => app(Groups::class)->create($this->zhenya, 'ещё', null, true)] as $try) {
            try {
                $try();
                $this->fail('Лимит не сработал');
            } catch (NomeatException $e) {
                $this->assertMatchesRegularExpression('/limit|no room/', $e->getMessage());
            }
        }
    }
}
