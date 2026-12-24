<?php

namespace Tests\Feature;

use App\Models\Key;
use App\Models\KeyPlace;
use App\Models\LinkSession;
use App\Models\User;
use App\Nomeat\Keys;
use App\Nomeat\Network;
use App\Nomeat\Telegram;
use App\Nomeat\WakeLoop;
use App\Nomeat\Waker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** A copied key is of no use in a place where its person has never been. */
class PlacesTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = '203.0.113.5';

    private const AWAY = '198.51.100.7';

    private User $vlad;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['nomeat.telegram_token' => null]);
        $this->mock(Waker::class, fn ($mock) => $mock->shouldReceive('wake'));
        $this->vlad = User::factory()->create(['handle' => 'vlad', 'is_admin' => true, 'password' => 'длинный-пароль']);
        $this->token = app(Keys::class)->issue($this->vlad, 'ноутбук');
    }

    private function ask(string $ip, string $agent = 'claude-code/3.1', string $tool = 'connect', array $args = ['name' => 'api', 'takeover' => true]): string
    {
        auth()->forgetGuards();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->withToken($this->token)
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]], ['User-Agent' => $agent, 'Accept' => 'application/json, text/event-stream'])
            ->assertOk()->json('result.content.0.text');
    }

    private function panel(): static
    {
        $this->flushHeaders();
        session()->flush();
        auth()->forgetGuards();
        auth()->shouldUse('web');

        return $this->actingAs($this->vlad->fresh());
    }

    public function test_a_new_network_waits_for_the_person_and_the_old_one_goes_on(): void
    {
        $this->assertStringContainsString('session_key', $this->ask(self::HOME));
        // The provider has given another address
        $this->assertStringNotContainsString('Nothing was done', $this->ask('203.0.7.7'));

        foreach (['connect' => ['name' => 'api', 'takeover' => true], 'inbox' => ['session' => 'api'], 'revoke_key' => ['key_id' => 1, 'confirm' => true], 'panel_access' => []] as $tool => $args) {
            $this->assertStringStartsWith('Nothing was done', $this->ask(self::AWAY, tool: $tool, args: $args));
        }
        $this->assertStringNotContainsString('Nothing was done', $this->ask(self::HOME));
        $place = KeyPlace::whereNull('allowed_at')->sole();

        // Only its person decides
        $stranger = User::factory()->create(['is_admin' => true, 'password' => 'x']);
        $this->flushHeaders()->actingAs($stranger, 'web')->post("/security/places/{$place->id}/allow")->assertNotFound();
        $this->panel()->get('/security')->assertInertia(fn ($page) => $page->has('places', 1)->where('places.0.ip', self::AWAY)->where('new_places', 1));
        $this->post("/security/places/{$place->id}/allow")->assertRedirect();
        $this->assertStringNotContainsString('Nothing was done', $this->ask(self::AWAY));
    }

    public function test_another_program_waits_too(): void
    {
        // The setup asks with curl before the program itself does
        $this->ask(self::HOME, 'curl/8.9');
        $this->assertStringNotContainsString('Nothing was done', $this->ask(self::HOME, 'codex/2'));
        $this->assertStringStartsWith('Nothing was done', $this->ask(self::HOME, 'claude-code/3.1'));

        $this->token = app(Keys::class)->issue($this->vlad, 'другой');
        $this->ask(self::HOME);
        $this->assertStringStartsWith('Nothing was done', $this->ask(self::HOME, 'python-requests/2'));
    }

    public function test_a_chat_that_listens_carries_the_key_to_a_new_network(): void
    {
        $this->ask(self::HOME);
        preg_match('#/wake/\d+/[0-9a-f]{40}#', app(WakeLoop::class)->monitorCommand(LinkSession::sole()), $url);
        $this->flushHeaders()->withServerVariables(['REMOTE_ADDR' => self::AWAY])->get($url[0])->assertNoContent();

        $this->assertStringNotContainsString('Nothing was done', $this->ask(self::AWAY));
        // The loop says nothing about the program
        $this->assertStringStartsWith('Nothing was done', $this->ask(self::AWAY, 'curl/8.9'));
    }

    public function test_whoever_cannot_press_the_button_is_not_locked_out(): void
    {
        $this->vlad->forceFill(['password' => null])->save();
        $this->ask(self::HOME);
        $this->assertStringNotContainsString('Nothing was done', $this->ask(self::AWAY));
        $this->assertDatabaseHas('security_events', ['user_id' => $this->vlad->id, 'kind' => 'key_moved']);
    }

    public function test_the_buttons_in_telegram(): void
    {
        config(['nomeat.telegram_token' => 'token']);
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);
        $this->vlad->update(['telegram_id' => 100]);
        $press = fn (int $from, string $what) => app(Telegram::class)->handle(['callback_query' => ['id' => '1', 'from' => ['id' => $from], 'data' => 'k:'.KeyPlace::whereNull('allowed_at')->sole()->id.":{$what}"]]);

        $this->ask(self::HOME);
        $this->ask(self::AWAY);
        $this->ask(self::AWAY);
        $this->assertCount(1, Http::recorded(fn ($request) => str_contains($request['text'] ?? '', self::AWAY)));
        $press(200, 'yes');
        $this->assertStringStartsWith('Nothing was done', $this->ask(self::AWAY));
        $press(100, 'yes');
        $this->assertStringNotContainsString('Nothing was done', $this->ask(self::AWAY));

        $this->ask('192.0.2.1');
        $press(100, 'no');
        $this->assertSame(0, Key::count());
    }

    public function test_areas(): void
    {
        $this->assertSame('203.0.0.0/16', Network::area(self::HOME));
        $this->assertSame('203.0.0.0/16', Network::area('::ffff:'.self::HOME));
        $this->assertSame('2001:db8::/32', Network::area('2001:db8:1:2::3'));
        $this->assertSame('unknown', Network::area(null));
    }
}
