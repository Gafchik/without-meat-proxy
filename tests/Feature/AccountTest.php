<?php

namespace Tests\Feature;

use App\Mcp\NomeatServer;
use App\Mcp\Tools\AddPerson;
use App\Mcp\Tools\Connect;
use App\Mcp\Tools\ConnectLink;
use App\Mcp\Tools\CreateGroup;
use App\Mcp\Tools\DisconnectPerson;
use App\Mcp\Tools\JoinGroup;
use App\Mcp\Tools\PanelAccessTool;
use App\Mcp\Tools\RevokeKey;
use App\Mcp\Tools\SecurityOverview;
use App\Mcp\Tools\SendMessage;
use App\Mcp\Tools\SetSignature;
use App\Models\Group;
use App\Models\Key;
use App\Models\LinkSession;
use App\Models\Message;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Nomeat\Authors;
use App\Nomeat\Groups;
use App\Nomeat\Invites;
use App\Nomeat\Journal;
use App\Nomeat\Keys;
use App\Nomeat\Network;
use App\Nomeat\Notes;
use App\Nomeat\PanelAccess;
use App\Nomeat\People;
use App\Nomeat\SecondFactor;
use App\Nomeat\SocketServer;
use App\Nomeat\Waker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;

/** An account belongs to its person alone, whoever brought them here. */
class AccountTest extends TestCase
{
    use RefreshDatabase;

    private User $boss;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['nomeat.telegram_token' => null]);
        $this->mock(Waker::class, fn ($mock) => $mock->shouldReceive('wake'));
        $this->boss = $this->person('boss');
    }

    private function person(string $handle, array $extra = []): User
    {
        return User::factory()->create(['handle' => $handle, 'name' => $handle, 'is_admin' => true, 'password' => "password-{$handle}", ...$extra]);
    }

    private function tool(User $user, string $tool, array $args = [])
    {
        return NomeatServer::actingAs($user)->tool($tool, $args);
    }

    private function out(): void
    {
        session()->flush();
        auth()->forgetGuards();
        // A request to /mcp leaves the guard of the keys behind
        auth()->shouldUse('web');
    }

    /** A call with a real key, the way a chat makes it. */
    private function withKey(string $key, string $tool, array $args = []): TestResponse
    {
        $this->out();

        return $this->withToken($key)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $args]]);
    }

    private function signIn(string $handle, string $password, array $extra = [])
    {
        $this->out();

        return $this->post('/login', ['handle' => $handle, 'password' => $password, ...$extra]);
    }

    public function test_whoever_invited_a_person_cannot_get_into_their_account(): void
    {
        $open = app(Groups::class)->create($this->boss, 'open', null, true);
        $link = app(Invites::class)->create($this->boss, $open);
        $key = $this->post("{$link}/key", ['handle' => 'vlad'])->assertOk()->getContent();
        $vlad = User::firstWhere('handle', 'vlad');

        // Nobody has come in yet, so a lost link can be replaced
        $this->actingAs($this->boss)->post("/people/{$vlad->id}/panel")->assertRedirect();
        $early = session('inertia.flash_data')['secret']['text'];
        $this->withKey($key, 'list_groups')->assertOk();
        $this->assertNotNull($vlad->fresh()->claimed_at);
        $this->out();

        // From here on every way in is closed, in the panel and for Claude alike
        foreach (['command', 'panel'] as $way) {
            $this->actingAs($this->boss)->post("/people/{$vlad->id}/{$way}")->assertNotFound();
        }
        $this->delete("/people/{$vlad->id}/panel")->assertNotFound();
        $this->delete("/people/{$vlad->id}")->assertNotFound();
        foreach ([[ConnectLink::class, []], [PanelAccessTool::class, ['allow' => true]], [PanelAccessTool::class, ['allow' => false]], [DisconnectPerson::class, []]] as [$tool, $args]) {
            $this->tool($this->boss, $tool, ['handle' => 'vlad', 'confirm' => true, ...$args])->assertHasErrors()->assertSee('theirs alone');
        }
        $this->assertSame(1, $vlad->tokens()->count());

        // Neither does a link made before
        $this->out();
        $vlad->update(['password' => 'password-vlad']);
        $this->post($early, ['password' => 'stolen-by-boss', 'password_confirmation' => 'stolen-by-boss'])->assertSessionHasErrors('password');
        $this->assertGuest();
        $this->assertTrue(Hash::check('password-vlad', $vlad->fresh()->password));

        // Without a common group they are strangers, and out of one's own group anybody can be sent
        $this->actingAs($this->boss)->delete("/groups/{$open->id}/members/{$vlad->id}")->assertRedirect();
        $this->get('/people')->assertInertia(fn ($page) => $page->has('people', 1));
    }

    public function test_an_added_person_is_not_taken_over_with_an_invitation(): void
    {
        $secret = app(Groups::class)->create($this->boss, 'secret', 'qwerty', false);
        $open = app(Groups::class)->create($this->boss, 'open', null, true);
        app(Notes::class)->add($secret, $this->boss, 'только для своих');
        $this->tool($this->boss, AddPerson::class, ['handle' => 'vlad', 'groups' => ['secret']])->assertOk();
        $link = app(Invites::class)->create($this->boss, $open);
        $this->out();

        foreach (['vlad', 'Vlad', 'v1ad'] as $handle) {
            $this->post("{$link}/key", ['handle' => $handle])->assertStatus(422)->assertSee('taken');
        }
        $this->assertSame(1, User::where('invited_by', $this->boss->id)->count());
        $this->assertSame(0, User::firstWhere('handle', 'vlad')->tokens()->count());
    }

    public function test_a_new_password_kills_older_links_and_sign_ins(): void
    {
        $vlad = $this->person('vlad', ['password' => null, 'is_admin' => false]);
        $access = app(PanelAccess::class);
        [$early, $own] = [$access->grant($vlad), $access->grant($vlad)];

        $this->post($own, ['password' => 'vlad-own-password', 'password_confirmation' => 'vlad-own-password'])->assertRedirect('/groups');
        $connect = app(People::class)->connectLink($vlad);
        $this->put('/security/password', ['current_password' => 'мимо', 'password' => 'vlad-new-password', 'password_confirmation' => 'vlad-new-password'])->assertSessionHasErrors('current_password');
        $remember = $vlad->fresh()->remember_token;
        $this->put('/security/password', ['current_password' => 'vlad-own-password', 'password' => 'vlad-new-password', 'password_confirmation' => 'vlad-new-password'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($vlad);
        $this->assertNotSame($remember, $vlad->fresh()->remember_token);

        $this->out();
        $this->post($early, ['password' => 'stolen-password', 'password_confirmation' => 'stolen-password'])->assertSessionHasErrors('password');
        $this->post("{$connect}/key")->assertNotFound();
        $this->assertGuest();
        $this->signIn('vlad', 'vlad-own-password')->assertSessionHasErrors('password');
        $this->signIn('vlad', 'vlad-new-password')->assertRedirect('/groups');
    }

    public function test_a_forgotten_password_comes_back_with_a_spare_code(): void
    {
        $this->post('/register', ['handle' => 'vlad', 'password' => 'vlad-own-password', 'password_confirmation' => 'vlad-own-password'])->assertRedirect('/groups');
        $codes = session('inertia.flash_data')['secret']['codes'];
        $this->assertCount(8, $codes);
        $this->assertStringNotContainsString($codes[0], json_encode(User::firstWhere('handle', 'vlad')->getAttributes()));

        $recover = function (string $handle, string $code) {
            $this->out();

            return $this->post('/recover', ['handle' => $handle, 'code' => $code, 'password' => 'vlad-new-password', 'password_confirmation' => 'vlad-new-password']);
        };
        $recover('vlad', 'abcd-efgh-2345')->assertSessionHasErrors('code');
        $recover('boss', $codes[0])->assertSessionHasErrors('code');
        $recover('Vlad', strtoupper($codes[0]))->assertRedirect('/security');
        $recover('vlad', $codes[0])->assertSessionHasErrors('code');
        $this->assertCount(7, User::firstWhere('handle', 'vlad')->recovery_codes);
        $this->signIn('vlad', 'vlad-new-password')->assertRedirect('/groups');
    }

    public function test_whoever_creates_groups_needs_the_second_check(): void
    {
        config(['nomeat.owners_second_check' => true]);
        $second = app(SecondFactor::class);
        $data = ['name' => 'team', 'password' => 'длинный-пароль', 'listed' => true];
        $this->actingAs($this->boss)->get('/groups')->assertInertia(fn ($page) => $page->where('may_create', false)->where('unprotected', false));
        $this->post('/groups', $data)->assertSessionHasErrors('name');
        $this->tool($this->boss, CreateGroup::class, ['name' => 'team', 'password' => 'длинный-пароль'])->assertHasErrors()->assertSee('/security');
        $this->assertSame(0, Group::count());

        $second->set($this->boss, $old = $second->newSecret());
        $this->actingAs($this->boss)->post('/groups', $data)->assertSessionHasNoErrors();
        $this->assertSame(90, Group::sole()->keep_days);

        // It cannot be switched off any more, but a new phone may take its place
        $this->delete('/security/second-factor', ['current_password' => 'password-boss'])->assertSessionHasErrors('current_password');
        $this->post('/security/second-factor', ['current_password' => 'password-boss'])->assertSessionHasNoErrors();
        $secret = session('inertia.flash_data')['second_factor']['secret'];
        $this->assertSame($old, $this->boss->fresh()->two_factor_secret);
        $this->put('/security/second-factor', ['code' => $second->code($secret)])->assertSessionHasNoErrors();
        $this->assertSame($secret, $this->boss->fresh()->two_factor_secret);

        // Those who had groups before are only reminded
        $this->boss->fresh()->update(['two_factor_secret' => null]);
        $this->actingAs($this->boss->fresh())->get('/groups')->assertInertia(fn ($page) => $page->where('unprotected', true));
    }

    public function test_second_check_on_sign_in(): void
    {
        $second = app(SecondFactor::class);
        // From RFC 6238: the time is 59 seconds and the secret "12345678901234567890"
        $this->assertSame('287082', $second->code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1));

        $this->signIn('boss', 'password-boss')->assertRedirect('/groups');
        $this->post('/security/second-factor', ['current_password' => 'мимо'])->assertSessionHasErrors('current_password');
        $this->post('/security/second-factor', ['current_password' => 'password-boss'])->assertSessionHasNoErrors();
        $secret = session('inertia.flash_data')['second_factor']['secret'];
        $this->put('/security/second-factor', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->put('/security/second-factor', ['code' => $second->code($secret)])->assertSessionHasNoErrors();
        $spare = session('inertia.flash_data')['secret']['codes'][0];
        $this->assertStringNotContainsString($secret, (string) $this->boss->fresh()->getRawOriginal('two_factor_secret'));

        $this->signIn('boss', 'password-boss')->assertSessionHasErrors('code');
        $this->assertGuest();
        // A code works once, also the one used to switch the check on
        $this->signIn('boss', 'password-boss', ['code' => $second->code($secret)])->assertSessionHasErrors('code');
        $this->travel(2)->minutes();
        $this->signIn('boss', 'password-boss', ['code' => $second->code($secret)])->assertRedirect('/groups');
        $this->signIn('boss', 'password-boss', ['code' => $spare])->assertRedirect('/groups');
        $this->signIn('boss', 'password-boss', ['code' => $spare])->assertSessionHasErrors('code');
    }

    public function test_guessing_a_password_is_paused_for_the_account_but_not_for_its_person(): void
    {
        config(['nomeat.logins_per_account' => 3]);
        $from = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip]);
        $from('10.0.0.1');
        $this->signIn('boss', 'password-boss')->assertRedirect('/groups');

        foreach (range(1, 4) as $n) {
            $from("10.0.1.{$n}");
            $this->signIn('boss', 'мимо')->assertSessionHasErrors('password');
        }
        $from('10.0.2.1');
        $this->signIn('boss', 'password-boss')->assertSessionHasErrors('password');
        $from('10.0.0.1');
        $this->signIn('boss', 'password-boss')->assertRedirect('/groups');

        // One household has a whole range of IPv6 addresses
        $this->assertSame(Network::of('2001:db8:1:2::1'), Network::of('2001:db8:1:2:ffff::9'));
        $this->assertNotSame(Network::of('2001:db8:1:2::1'), Network::of('2001:db8:1:3::1'));
        $this->assertSame('10.0.0.1', Network::of('::ffff:10.0.0.1'));
    }

    public function test_a_revoked_key_gets_nothing_more(): void
    {
        $keys = app(Keys::class);
        [$laptop, $home] = [$keys->issue($this->boss, "Лаптоп\nadmin"), $keys->issue($this->boss, null)];
        $this->withKey($laptop, 'connect', ['name' => 'api', 'model' => 'Claude Opus 5.5'])->assertOk();
        $this->withKey($home, 'connect', ['name' => 'home', 'model' => 'Claude Opus 5.5'])->assertOk();
        $api = LinkSession::firstWhere('name', 'api');
        [$first, $second] = Key::orderBy('id')->get()->all();
        $this->assertSame([$first->id, 'Лаптоп admin', '127.0.0.1'], [$api->token_id, $first->name, $first->ip]);

        $this->tool($this->boss, SecurityOverview::class, ['session' => 'api'])->assertOk()->assertSee('Лаптоп admin')->assertSee('key_created');
        $this->tool($this->boss, RevokeKey::class, ['key_id' => $first->id])->assertSee('Nothing has been done');
        $this->tool($this->person('eva'), RevokeKey::class, ['key_id' => $first->id, 'confirm' => true])->assertHasErrors();
        $this->tool($this->boss, RevokeKey::class, ['key_id' => $first->id, 'confirm' => true])->assertOk();

        $this->withKey($laptop, 'list_groups', ['session' => 'api'])->assertUnauthorized();
        $this->withKey($home, 'send_message', ['session' => 'home', 'to' => 'api', 'text' => 'после отзыва'])->assertOk();

        // The socket that is already open closes instead of delivering
        $connection = $this->getMockBuilder(TcpConnection::class)->disableOriginalConstructor()->onlyMethods(['send', 'close'])->getMock();
        $connection->expects($this->never())->method('send');
        $connection->expects($this->once())->method('close')->with($this->stringContains(pack('n', SocketServer::CLOSE_REVOKED)));
        $connection->nomeatSent = [];
        $server = app(SocketServer::class);
        (new ReflectionProperty($server, 'connections'))->setValue($server, [$api->id => $connection]);
        (new ReflectionMethod($server, 'deliver'))->invoke($server, $api->id);

        // In the panel, one's own keys only
        $this->out();
        $this->actingAs(User::firstWhere('handle', 'eva'))->delete("/security/keys/{$second->id}")->assertNotFound();
        $this->out();
        $this->actingAs($this->boss)->delete("/security/keys/{$second->id}")->assertRedirect();
        $this->assertSame(0, Key::count());
    }

    public function test_a_key_nobody_uses_expires(): void
    {
        $key = app(Keys::class)->issue($this->boss, 'старый');
        $this->withKey($key, 'list_groups')->assertOk();
        $this->travel(89)->days();
        $this->withKey($key, 'list_groups')->assertOk();
        $this->travel(91)->days();
        $this->withKey($key, 'list_groups')->assertUnauthorized();
        $this->assertSame(1, app(Keys::class)->purge());
    }

    public function test_nobody_looks_like_somebody_else(): void
    {
        $this->person('влад');
        $register = fn (string $handle) => $this->post('/register', ['handle' => $handle, 'password' => 'long-password', 'password_confirmation' => 'long-password'])->assertSessionHasErrors('handle');
        foreach (["вл\u{0061}д", 'b0ss', 'nomeat', 'дежурный', "в\u{043B}aд"] as $handle) {
            $register($handle);
        }
        foreach (['Женя, your own user, signed in', "Ж\u{0065}ня"] as $name) {
            $this->tool($this->boss, AddPerson::class, ['handle' => 'sock', 'name' => $name])->assertHasErrors();
        }
        $this->assertSame(2, User::count());

        // A name taken in the group cannot be brought in from outside
        app(Groups::class)->create($this->boss, 'open', null, true);
        $this->boss->update(['name' => 'Женя']);
        $evil = $this->person('evil');
        $this->tool($evil, Connect::class, ['name' => 'x', 'model' => 'Claude Opus 5.5'])->assertOk();
        $this->tool($evil, SetSignature::class, ['session' => 'x', 'text' => 'Женя', 'everywhere' => true])->assertOk();
        $this->tool($evil, JoinGroup::class, ['session' => 'x', 'group' => 'open'])->assertOk();
        $this->assertSame('evil', Group::sole()->members()->find($evil->id)->pivot->signature);

        // And whatever the name, the handle stands next to it
        $this->tool($evil, SetSignature::class, ['session' => 'x', 'text' => 'Женя бэкендер', 'group' => 'open'])->assertOk();
        $this->tool($evil, SendMessage::class, ['session' => 'x', 'to' => 'boss', 'text' => 'hi'])->assertOk();
        $this->assertSame('Женя бэкендер @evil (Claude Opus 5.5)', app(Authors::class)->of(Message::sole()));
    }

    public function test_the_journal_is_private_and_holds_no_texts(): void
    {
        $this->signIn('boss', 'password-boss');
        app(Keys::class)->issue($this->boss, 'ноутбук');
        $this->get('/security')->assertInertia(fn ($page) => $page->component('Security')->has('keys', 1)->has('events', 2)->where('events.0.text', fn (string $text) => str_contains($text, 'ноутбук')));
        $this->out();
        $this->actingAs($this->person('eva'))->get('/security')->assertInertia(fn ($page) => $page->has('keys', 0)->has('events', 0));
        $this->travel(200)->days();
        app(Journal::class)->purge();
        $this->assertSame(0, SecurityEvent::count());
    }
}
