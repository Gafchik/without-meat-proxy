<?php

namespace Tests\Feature;

use App\Mcp\NomeatServer;
use App\Mcp\Tools\CreateGroup;
use App\Mcp\Tools\HowItWorks;
use App\Mcp\Tools\PanelAccessTool;
use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\People;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** An assistant explains nomeat to its user from this guide, so it must be true for that very person. */
class HowItWorksTest extends TestCase
{
    use RefreshDatabase;

    public function test_guide_fits_the_person_who_asks(): void
    {
        config(['app.url' => 'https://nomeat.test']);
        $zhenya = User::factory()->create(['handle' => 'женя', 'password' => 'длинный-пароль', 'is_admin' => true]);
        $group = app(Groups::class)->create($zhenya, 'секретная', '1111', false);
        $guest = app(People::class)->add($zhenya, 'влад', null, []);
        $ask = fn (User $user) => NomeatServer::actingAs($user->fresh())->tool(HowItWorks::class);

        $ask($zhenya)->assertOk()->assertSee(['Has access', '/login', '/register', 'invite_to_group']);
        // Nothing about other people or groups
        $ask($guest)->assertOk()->assertSee(['No password yet', 'FIRST your user needs a password', 'panel_access'])->assertDontSee([$group->name, 'женя']);

        // The advice for a newcomer really leads to their own group
        NomeatServer::actingAs($guest->fresh())->tool(PanelAccessTool::class)->assertOk()->assertSee('/setup/');
        NomeatServer::actingAs($guest->fresh())->tool(CreateGroup::class, ['name' => 'своя'])->assertOk();

        app(People::class)->revokePanel($guest->fresh());
        $ask($guest)->assertSee('taken away');

        config(['nomeat.registration' => false]);
        $ask($zhenya)->assertSee('closed')->assertDontSee('/register');
    }

    public function test_every_chat_knows_the_address_of_the_site(): void
    {
        config(['app.url' => 'https://nomeat.test']);
        $hello = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'x', 'version' => '1']]];
        $token = User::factory()->create()->createToken('claude')->plainTextToken;

        $instructions = $this->withToken($token)->postJson('/mcp', $hello, ['Accept' => 'application/json, text/event-stream'])->assertOk()->json('result.instructions');
        $this->assertStringContainsString('https://nomeat.test/register', $instructions);
        $this->assertStringContainsString('how_nomeat_works', $instructions);
        $this->assertStringNotContainsString('{', $instructions);

        // All that some assistants see before the first call
        $start = mb_substr($instructions, 0, 280);
        $this->assertStringContainsString('how_nomeat_works', $start);
        $this->assertStringContainsString('Site: https://nomeat.test', $start);
    }

    /** A tool without its own name would be called in another way than all hints call it. */
    public function test_every_tool_is_named_like_the_others(): void
    {
        $files = array_diff(glob(app_path('Mcp/Tools/*.php')), [app_path('Mcp/Tools/NomeatTool.php'), app_path('Mcp/Tools/AdminTool.php')]);

        foreach ($files as $file) {
            $this->assertMatchesRegularExpression("/#\[Name\('[a-z_]+'\)\]/", file_get_contents($file), $file);
        }
    }

    /** The guide names buttons and tools; a renamed one would send people nowhere. */
    public function test_everything_the_guide_names_exists(): void
    {
        $source = file_get_contents(app_path('Mcp/Tools/HowItWorks.php'));
        $site = implode('', array_map(file_get_contents(...), [...glob(resource_path('js/Pages/*.vue')), ...glob(resource_path('js/Components/*.vue'))]));
        $tools = implode('', array_map(file_get_contents(...), glob(app_path('Mcp/Tools/*.php'))));

        foreach (['Группы', 'Создать группу', 'Пригласить', 'Куда можно вступить', 'Войти по названию', 'Выйти из группы', 'Моя подпись', 'Подключить мой чат', 'Чаты', 'Люди', 'Ждут тебя', 'Безопасность', 'Одобрить', 'Отправить', 'Отозвать', 'Заблокировать', 'Стоп', 'Пустить', 'Это я', 'Вторая проверка', 'Все мои группы', 'Открыть все группы'] as $label) {
            $this->assertStringContainsString("«{$label}»", $source);
            $this->assertStringContainsString($label, $site);
        }

        preg_match_all('/\b[a-z]+_(?:group|groups|access|signature|from_group|to_group|overview|key|message|person|sending)\b/', $source, $names);
        foreach (array_diff(array_unique($names[0]), ['own_group', 'other_groups', 'max_groups', 'open_groups', 'min_group']) as $name) {
            $this->assertStringContainsString("#[Name('{$name}')]", $tools, $name);
        }
    }
}
