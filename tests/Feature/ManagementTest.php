<?php

namespace Tests\Feature;

use App\Mcp\NomeatServer;
use App\Mcp\Tools\AddPerson;
use App\Mcp\Tools\Connect;
use App\Mcp\Tools\ConnectLink;
use App\Mcp\Tools\ConnectTelegram;
use App\Mcp\Tools\CreateGroup;
use App\Mcp\Tools\DeleteGroup;
use App\Mcp\Tools\DisconnectPerson;
use App\Mcp\Tools\ListGroups;
use App\Mcp\Tools\ListPeople;
use App\Mcp\Tools\ListQuestions;
use App\Mcp\Tools\ListWork;
use App\Mcp\Tools\PanelAccessTool;
use App\Mcp\Tools\RemoveFromGroup;
use App\Mcp\Tools\UpdateGroup;
use App\Models\Group;
use App\Models\LinkSession;
use App\Models\Question;
use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\Mailbox;
use App\Nomeat\NomeatException;
use App\Nomeat\Notes;
use App\Nomeat\People;
use App\Nomeat\Work;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Everything the panel can do, done by Claude with the same rights. */
class ManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $zhenya;

    private User $vlad;

    private Group $mobius;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['nomeat.telegram_token' => null]);
        $this->zhenya = User::factory()->create(['handle' => 'женя', 'is_admin' => true]);
        $this->vlad = User::factory()->create(['handle' => 'влад', 'invited_by' => $this->zhenya->id]);
        $this->mobius = app(Groups::class)->create($this->zhenya, 'mobius', '1111', true);
        $this->mobius->members()->attach($this->vlad);
    }

    private function tool(User $user, string $tool, array $args = [])
    {
        return NomeatServer::actingAs($user)->tool($tool, $args);
    }

    public function test_tools_are_only_for_those_who_may_use_the_panel(): void
    {
        foreach ([
            [CreateGroup::class, ['name' => 'x']], [UpdateGroup::class, ['group' => 'mobius', 'password' => 'пароль-номер-2']],
            [DeleteGroup::class, ['group' => 'mobius', 'confirm' => true]],
            [ListPeople::class, []], [AddPerson::class, ['handle' => 'олег']], [ConnectLink::class, ['handle' => 'влад', 'confirm' => true]],
            [PanelAccessTool::class, ['handle' => 'женя', 'allow' => true, 'confirm' => true]], [DisconnectPerson::class, ['handle' => 'женя', 'confirm' => true]],
            [ConnectTelegram::class, []],
        ] as [$tool, $args]) {
            $this->tool($this->vlad, $tool, $args)->assertHasErrors()->assertSee('web panel');
        }
        $this->assertSame([2, 1], [User::count(), Group::count()]);
    }

    public function test_creator_removes_people_even_without_the_panel(): void
    {
        $this->zhenya->update(['is_admin' => false]);
        $kick = fn (User $by, string $handle, array $extra = []) => $this->tool($by, RemoveFromGroup::class, ['group' => 'mobius', 'handle' => $handle, ...$extra]);

        $this->tool($this->zhenya, Connect::class, ['name' => 'api'])->assertSee('"groups_your_user_created":["mobius"]');
        $this->tool($this->vlad, Connect::class, ['name' => 'ревью'])->assertSee('"groups_your_user_created":[]');
        $this->tool($this->zhenya, ListGroups::class, ['session' => 'api'])->assertSee('"created_by_your_user":true');
        $this->tool($this->vlad, ListGroups::class, ['session' => 'ревью'])->assertSee('"created_by_your_user":false');

        $kick($this->vlad, 'женя', ['confirm' => true])->assertHasErrors()->assertSee('Only the creator');
        $kick($this->zhenya, 'влад')->assertOk()->assertSee('Nothing has been done yet');
        $this->assertSame(2, $this->mobius->members()->count());
        $kick($this->zhenya, 'влад', ['confirm' => true])->assertOk()->assertSee('"removed":"влад"');
        $this->assertSame(['женя'], $this->mobius->members()->pluck('handle')->all());
    }

    public function test_admin_manages_only_own_groups_and_people(): void
    {
        $this->vlad->update(['is_admin' => true]);
        $oleg = User::factory()->create(['handle' => 'олег']);

        foreach ([
            [UpdateGroup::class, ['group' => 'mobius', 'password' => 'пароль-номер-2']], [DeleteGroup::class, ['group' => 'mobius', 'confirm' => true]],
            [RemoveFromGroup::class, ['group' => 'mobius', 'handle' => 'женя', 'confirm' => true]], [AddPerson::class, ['handle' => 'новый', 'groups' => ['mobius']]],
        ] as [$tool, $args]) {
            $this->tool($this->vlad, $tool, $args)->assertHasErrors()->assertSee('Only the creator');
        }
        foreach (['женя', 'олег', 'никого'] as $handle) {
            $this->tool($this->vlad, DisconnectPerson::class, ['handle' => $handle, 'confirm' => true])->assertHasErrors()->assertSee('cannot manage');
            $this->tool($this->vlad, ConnectLink::class, ['handle' => $handle, 'confirm' => true])->assertHasErrors();
            $this->tool($this->vlad, PanelAccessTool::class, ['handle' => $handle, 'allow' => true, 'confirm' => true])->assertHasErrors();
        }
        $this->vlad->linkSessions()->create(['name' => 'ревью', 'key_hash' => 'x']);
        $this->tool($this->vlad, ListPeople::class, ['session' => 'ревью'])->assertSee('женя')->assertDontSee('олег');
        $this->assertFalse($oleg->fresh()->is_admin);
        $this->assertNull(User::firstWhere('handle', 'новый'));
    }

    public function test_group_lives_its_whole_life_through_claude(): void
    {
        $this->tool($this->zhenya, CreateGroup::class, ['name' => 'Orbita', 'hidden' => true])->assertHasErrors();
        $this->tool($this->zhenya, CreateGroup::class, ['name' => 'mobius'])->assertHasErrors();
        $this->tool($this->zhenya, CreateGroup::class, ['name' => 'Orbita', 'password' => 'пароль-номер-2', 'hidden' => true])->assertOk()->assertDontSee('пароль-номер-2');
        $orbita = Group::firstWhere('name', 'orbita');
        $this->assertFalse($orbita->listed);

        $this->tool($this->zhenya, UpdateGroup::class, ['group' => 'orbita'])->assertHasErrors();
        $this->tool($this->zhenya, UpdateGroup::class, ['group' => 'orbita', 'password' => 'пароль-номер-3'])->assertOk();
        $this->assertTrue(Hash::check('пароль-номер-3', $orbita->fresh()->password));
        $this->assertFalse($orbita->fresh()->listed);
        $this->tool($this->zhenya, UpdateGroup::class, ['group' => 'orbita', 'hidden' => false])->assertOk();
        $this->assertTrue(Hash::check('пароль-номер-3', $orbita->fresh()->password));

        $this->tool($this->zhenya, UpdateGroup::class, ['group' => 'orbita', 'remove_password' => true])->assertSee('Nothing has been done');
        $this->assertNotNull($orbita->fresh()->password);
        $this->tool($this->zhenya, UpdateGroup::class, ['group' => 'orbita', 'remove_password' => true, 'confirm' => true])->assertOk();
        $this->assertNull($orbita->fresh()->password);

        $this->tool($this->zhenya, DeleteGroup::class, ['group' => 'orbita'])->assertSee('Nothing has been done');
        $this->assertModelExists($orbita);
        $this->tool($this->zhenya, DeleteGroup::class, ['group' => 'orbita', 'confirm' => true])->assertOk();
        $this->assertModelMissing($orbita);

        $this->tool($this->zhenya, RemoveFromGroup::class, ['group' => 'mobius', 'handle' => 'женя', 'confirm' => true])->assertHasErrors();
        $this->tool($this->zhenya, RemoveFromGroup::class, ['group' => 'mobius', 'handle' => 'влад', 'confirm' => true])->assertSee('change the password');
        $this->assertSame(1, $this->mobius->members()->count());
    }

    public function test_invitation_link_shows_the_command_once_and_the_key_stays_away_from_claude(): void
    {
        $this->tool($this->zhenya, AddPerson::class, ['handle' => 'влад'])->assertHasErrors();
        $this->tool($this->zhenya, AddPerson::class, ['handle' => 'Олег', 'name' => 'Олег', 'groups' => ['mobius']])->assertOk()->assertSee('connect')->assertDontSee('Bearer');
        $oleg = User::firstWhere('handle', 'олег');
        $this->assertSame(0, $oleg->tokens()->count());
        $this->assertSame(['mobius'], $oleg->groups()->pluck('name')->all());

        $people = app(People::class);
        $old = $people->connectLink($oleg);
        $link = $people->connectLink($oleg);
        $this->get($old)->assertInertia(fn ($page) => $page->where('handle', null));
        $this->get($link)->assertInertia(fn ($page) => $page->component('Connect')->where('handle', 'олег'));
        $this->assertSame(0, $oleg->tokens()->count());

        $this->post($link)->assertRedirect();
        $this->assertStringContainsString('Bearer ', session('inertia.flash_data')['command']);
        $this->post($link);
        $this->assertSame(1, $oleg->tokens()->count());

        $unused = $people->connectLink($oleg);
        $this->tool($this->zhenya, DisconnectPerson::class, ['handle' => 'олег'])->assertSee('Nothing has been done');
        $this->tool($this->zhenya, DisconnectPerson::class, ['handle' => 'олег', 'confirm' => true])->assertOk();
        $this->post($unused);
        $this->assertSame(0, $oleg->tokens()->count());
    }

    public function test_new_links_and_panel_access_need_confirmation(): void
    {
        $this->vlad->createToken('claude');
        $this->zhenya->createToken('claude');

        // The key opens one group, unless the person says otherwise
        $this->tool($this->zhenya, ConnectLink::class, ['handle' => 'женя', 'confirm' => true])->assertHasErrors()->assertSee('all_groups');

        foreach (['влад', 'женя'] as $handle) {
            $this->tool($this->zhenya, ConnectLink::class, ['handle' => $handle, 'all_groups' => true])->assertSee('Nothing has been done');
        }
        $this->assertSame(1, $this->vlad->tokens()->count());
        $this->tool($this->zhenya, ConnectLink::class, ['handle' => 'влад', 'confirm' => true])->assertSee('connect');
        $this->tool($this->zhenya, ConnectLink::class, ['handle' => 'женя', 'all_groups' => true, 'confirm' => true])->assertSee('connect');
        $this->assertSame([0, 1], [$this->vlad->tokens()->count(), $this->zhenya->tokens()->count()]);

        $this->tool($this->zhenya, PanelAccessTool::class, ['handle' => 'влад', 'allow' => true])->assertSee('Nothing has been done');
        $this->assertFalse($this->vlad->fresh()->is_admin);
        $this->tool($this->zhenya, PanelAccessTool::class, ['handle' => 'влад', 'allow' => true, 'confirm' => true])->assertSee('setup');
        $this->assertTrue($this->vlad->fresh()->is_admin);
        $this->tool($this->zhenya, PanelAccessTool::class, ['handle' => 'влад', 'allow' => false, 'confirm' => true])->assertOk();
        $this->assertFalse($this->vlad->fresh()->is_admin);
        $this->tool($this->zhenya, ConnectTelegram::class)->assertHasErrors()->assertSee('README');
    }

    public function test_one_time_links_cannot_be_sent_or_remembered(): void
    {
        $session = LinkSession::create(['user_id' => $this->zhenya->id, 'name' => 'api', 'key_hash' => 'x']);
        $link = app(People::class)->connectLink($this->vlad);

        foreach ([fn () => app(Mailbox::class)->send($session, 'влад', $link, null, [], true), fn () => app(Notes::class)->add($this->mobius, $this->zhenya, $link)] as $leak) {
            try {
                $leak();
                $this->fail('Ссылка ушла');
            } catch (NomeatException $e) {
                $this->assertStringContainsString('one-time nomeat link', $e->getMessage());
            }
        }
    }

    public function test_overviews_show_only_what_is_ones_own(): void
    {
        $api = LinkSession::create(['user_id' => $this->zhenya->id, 'name' => 'api', 'key_hash' => 'x']);
        $this->mobius->sessions()->attach($api);
        app(Work::class)->claim($api, 'shop', ['app/A.php'], 'чиню', null, null);
        Question::create(['user_id' => $this->zhenya->id, 'link_session_id' => $api->id, 'text' => 'Мержить?', 'options' => []]);

        $eve = User::factory()->create(['handle' => 'ева']);
        LinkSession::create(['user_id' => $eve->id, 'name' => 'чат', 'key_hash' => 'x']);
        $this->mobius->sessions()->attach(LinkSession::create(['user_id' => $this->vlad->id, 'name' => 'ревью', 'key_hash' => 'x']));
        $this->tool($this->vlad, ListWork::class, ['session' => 'ревью', 'group' => 'mobius'])->assertSee(['женя/api', 'app/A.php']);
        $this->tool($eve, ListWork::class, ['session' => 'чат', 'group' => 'mobius'])->assertHasErrors();
        $this->tool($this->zhenya, ListQuestions::class, ['session' => 'api'])->assertSee('Мержить?');
        $this->tool($this->vlad, ListQuestions::class, ['session' => 'ревью'])->assertOk()->assertDontSee('Мержить?');
    }
}
