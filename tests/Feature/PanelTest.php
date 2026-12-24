<?php

namespace Tests\Feature;

use App\Models\Group;
use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\PanelAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PanelTest extends TestCase
{
    use RefreshDatabase;

    private User $zhenya;

    private User $vlad;

    private User $olesya;

    private Group $mobius;

    private Group $orbita;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->zhenya = User::factory()->create(['handle' => 'женя', 'password' => 'длинный-пароль', 'is_admin' => true]);
        $this->vlad = User::factory()->create(['handle' => 'влад', 'password' => 'длинный-пароль', 'is_admin' => true, 'invited_by' => $this->zhenya->id]);
        $this->olesya = User::factory()->create(['handle' => 'олеся', 'invited_by' => $this->zhenya->id]);
        $groups = app(Groups::class);
        $this->mobius = $groups->create($this->zhenya, 'mobius', '1111', true);
        $this->orbita = $groups->create($this->zhenya, 'orbita', '2222', false);
        $this->mobius->members()->attach($this->vlad);
        $this->orbita->members()->attach($this->olesya);
    }

    public function test_only_admins_can_sign_in(): void
    {
        $this->get('/groups')->assertRedirect('/login');
        $this->olesya->update(['password' => 'длинный-пароль']);

        $this->post('/login', ['handle' => 'олеся', 'password' => 'длинный-пароль'])->assertSessionHasErrors('password');
        $this->post('/login', ['handle' => 'женя', 'password' => 'мимо'])->assertSessionHasErrors('password');
        $this->assertGuest();
        $this->post('/login', ['handle' => ' Женя ', 'password' => 'длинный-пароль'])->assertRedirect('/groups');
        $this->assertAuthenticatedAs($this->zhenya);
    }

    public function test_login_is_rate_limited(): void
    {
        foreach (range(1, 5) as $_) {
            $this->post('/login', ['handle' => 'женя', 'password' => 'мимо']);
        }

        $this->post('/login', ['handle' => 'женя', 'password' => 'длинный-пароль'])->assertSessionHasErrors('password');
        $this->assertGuest();
    }

    public function test_setup_link_works_once_and_dies_with_the_access(): void
    {
        $link = app(PanelAccess::class)->grant($this->olesya);
        $form = ['password' => 'новый-пароль', 'password_confirmation' => 'новый-пароль'];

        $this->olesya->update(['is_admin' => false]);
        $this->post($link, $form)->assertSessionHasErrors('password');

        $link = app(PanelAccess::class)->grant($this->olesya);
        $this->post($link, $form)->assertRedirect('/groups');
        $this->assertTrue(Hash::check('новый-пароль', $this->olesya->fresh()->password));
        $this->post('/logout');
        $this->post($link, $form)->assertSessionHasErrors('password');
    }

    public function test_admin_sees_only_own_groups_and_people(): void
    {
        $this->signIn($this->vlad);

        $this->get('/groups')->assertInertia(fn (AssertableInertia $page) => $page->component('Groups')->has('groups', 1)->where('groups.0.name', 'mobius')->missing('groups.0.password'));
        $this->get("/groups/{$this->orbita->id}")->assertNotFound();
        $this->get('/people')->assertInertia(fn (AssertableInertia $page) => $page->has('people', 2)
            ->where('people.0.handle', 'влад')->where('people.1.handle', 'женя')
            ->where('people.1.groups', ['mobius'])->missing('people.1.is_admin'));
    }

    public function test_only_the_creator_manages_a_group(): void
    {
        $this->signIn($this->vlad);
        $url = "/groups/{$this->mobius->id}";
        $this->put($url, ['password' => 'взлом-пароля-группы'])->assertNotFound();
        $this->delete($url)->assertNotFound();
        $this->delete("{$url}/members/{$this->zhenya->id}")->assertNotFound();

        $this->signIn($this->zhenya);
        $this->put($url, ['password' => 'пароль-номер-3', 'listed' => false])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('пароль-номер-3', $this->mobius->fresh()->password));
        $this->assertFalse($this->mobius->fresh()->listed);
        $this->delete("{$url}/members/{$this->vlad->id}")->assertRedirect();
        $this->assertSame(['женя'], $this->mobius->members()->pluck('handle')->all());

        // Without a password the group is open, and an open group cannot be hidden
        $this->put($url, ['password' => null, 'listed' => false]);
        $this->assertTrue($this->mobius->fresh()->listed);
        $this->delete($url)->assertRedirect('/groups');
        $this->assertModelMissing($this->mobius);
    }

    public function test_group_is_created_with_validation(): void
    {
        $this->signIn($this->zhenya);
        $this->post('/groups', ['name' => ' MOBIUS '])->assertSessionHasErrors('name');
        $this->post('/groups', ['name' => 'a/b'])->assertSessionHasErrors('name');
        $this->post('/groups', ['name' => 'Новая', 'password' => 'короткий', 'listed' => true])->assertSessionHasErrors('password');
        $this->post('/groups', ['name' => 'Новая', 'password' => 'длинный пароль 12', 'listed' => true])->assertSessionHasNoErrors();
        $this->assertSame($this->zhenya->id, Group::firstWhere('name', 'новая')->owner_id);
    }

    public function test_new_person_gets_a_link_that_connects_them(): void
    {
        $this->signIn($this->zhenya)->post('/people', ['handle' => 'олег', 'groups' => [$this->orbita->id]])->assertSessionHasNoErrors();

        $oleg = User::firstWhere('handle', 'олег');
        $this->assertSame(['orbita'], $oleg->groups()->pluck('name')->all());

        $text = $this->flashed()['text'];
        $this->assertStringNotContainsString('Bearer', $text);
        $this->app['auth']->forgetGuards();
        $key = $this->post($text.'/key')->assertOk()->getContent();
        $this->withToken($key)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk();
    }

    public function test_people_are_managed_only_by_whoever_invited_them(): void
    {
        $this->zhenya->createToken('claude');
        $this->signIn($this->vlad);
        foreach (['command', 'panel'] as $action) {
            $this->post("/people/{$this->zhenya->id}/{$action}")->assertNotFound();
        }
        $this->delete("/people/{$this->zhenya->id}")->assertNotFound();
        $this->post('/people', ['handle' => 'олег', 'groups' => [$this->mobius->id]])->assertSessionHasErrors('groups.0');

        // Connecting one more computer of one's own must not cut off the open chats
        $this->signIn($this->zhenya)->post("/people/{$this->zhenya->id}/command");
        $this->post($this->flashed()['text'].'/key')->assertOk();
        $this->assertSame(2, $this->zhenya->tokens()->count());

        $this->vlad->createToken('claude');
        $this->delete("/people/{$this->vlad->id}")->assertRedirect();
        $this->assertSame(0, $this->vlad->tokens()->count());
        $this->assertSame(0, $this->vlad->groups()->count());
        $this->signIn($this->vlad->fresh())->get('/groups')->assertRedirect('/login');
    }

    /** A fresh session each time: panel sessions are tied to one person's password. */
    private function signIn(User $user): static
    {
        session()->flush();

        return $this->actingAs($user);
    }

    private function flashed(): array
    {
        return session('inertia.flash_data')['secret'];
    }
}
