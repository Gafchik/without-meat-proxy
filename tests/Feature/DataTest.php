<?php

namespace Tests\Feature;

use App\Mcp\NomeatServer;
use App\Mcp\Tools\AttachFile;
use App\Mcp\Tools\Connect;
use App\Models\Attachment;
use App\Models\Group;
use App\Models\LinkSession;
use App\Models\Message;
use App\Models\Thread;
use App\Models\User;
use App\Nomeat\Contacts;
use App\Nomeat\Erasure;
use App\Nomeat\Files;
use App\Nomeat\Groups;
use App\Nomeat\Keys;
use App\Nomeat\Mailbox;
use App\Nomeat\NomeatException;
use App\Nomeat\Photos;
use App\Nomeat\SecretScanner;
use App\Nomeat\Waker;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

/** What leaves by accident together with files, and what stays behind on the server. */
class DataTest extends TestCase
{
    use RefreshDatabase;

    private User $ann;

    private User $bob;

    private Group $team;

    private LinkSession $chat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('local');
        config(['nomeat.telegram_token' => null, 'nomeat.clamav' => null]);
        $this->mock(Waker::class, fn ($mock) => $mock->shouldReceive('wake'));
        [$this->ann, $this->bob] = [User::factory()->create(['handle' => 'ann', 'name' => 'Ann', 'is_admin' => true, 'password' => 'long-password-1']), User::factory()->create(['handle' => 'bob', 'name' => 'Bob'])];
        $this->team = app(Groups::class)->create($this->ann, 'team', 'right-password', true);
        $this->team->members()->attach($this->bob);
        $this->chat = $this->ann->linkSessions()->create(['name' => 'a', 'key_hash' => 'x']);
        $this->team->sessions()->attach([$this->chat->id, $this->bob->linkSessions()->create(['name' => 'b', 'key_hash' => 'x'])->id]);
        app(Contacts::class)->setTrust($this->ann, $this->bob, 'own');
        app(Contacts::class)->setTrust($this->bob, $this->ann, 'own');
    }

    private function upload(string $name, string $content): Attachment
    {
        ['attachment' => $file, 'url' => $url] = app(Files::class)->reserve($this->chat, $name);
        $this->call('PUT', $url, content: $content)->assertOk();

        return $file->fresh();
    }

    private function refused(string $name, string $content)
    {
        return $this->call('PUT', app(Files::class)->reserve($this->chat, $name)['url'], content: $content)->assertStatus(422);
    }

    /** @param array<string, string> $files */
    private function zip(array $files, ?string $password = null): string
    {
        $path = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
            $password === null || $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password);
        }
        $zip->close();

        return tap((string) file_get_contents($path), fn () => unlink($path));
    }

    /** @return list<array{string}> in pieces, so that nobody takes them for real ones */
    public static function secrets(): array
    {
        $j = fn (string ...$parts) => [implode('', $parts)];

        return [
            'database address' => $j('postgres://admin:hunter2', 'hunter2@db.example.com/prod'),
            'in words' => $j('пароль от прода: Zx9!', 'kLmnop'),
            'Google' => $j('AIza', str_repeat('a', 35)),
            'Stripe' => $j('sk', '_live_', str_repeat('a', 24)),
            'npm' => $j('npm_', str_repeat('a', 36)),
            'Telegram' => $j('123456789:', 'AA', str_repeat('b', 33)),
            'yaml' => $j('password: hunter2', 'hunter2'),
            '.env' => $j('DB_PASS=hunter2', 'hunter2'),
            'AWS' => $j('AWS_SECRET_ACCESS_KEY=wJalrXUt', 'nFEMIabcdef'),
            'base64' => [base64_encode('DB_PASSWORD=supersecretvalue')],
            'hex' => [bin2hex('DB_PASSWORD=supersecretvalue')],
            'header' => $j('Authorization: Bearer abcdef', 'abcdefabcdefabcdef'),
            'card' => ['4111 1111 1111 1111'],
            'PuTTY' => $j('PuTTY-User-', 'Key-File-3: ssh-ed25519'),
            'file link' => $j('https://nomeat.example/files/01jabc?expires=1&signature=', str_repeat('a', 64)),
        ];
    }

    #[DataProvider('secrets')]
    public function test_secrets_are_noticed(string $text): void
    {
        $this->assertNotNull(app(SecretScanner::class)->find("смотри, вот так:\n{$text}\nпонял?"));
        $this->refused('notes.txt', "первая строка\n{$text}\n")->assertSee('secret');
    }

    public function test_everyday_text_is_not_a_secret(): void
    {
        foreach ([
            'Поле password в форме теперь обязательное, минимум 10 символов.', 'DB_PASSWORD=', 'API_KEY=${API_KEY}', 'password: <your password>',
            'commit 4315d0e1c2b3a4958677685940392817a6b5c4d3', 'https://example.com/docs#tokens', 'Токен живёт сутки, потом нужен новый.',
            'app/Nomeat/SecretScanner.php:42', 'заказ 1234 5678 9012 3456',
        ] as $text) {
            $this->assertNull(app(SecretScanner::class)->find($text), $text);
        }
    }

    public function test_secrets_hide_in_names_depth_and_archives(): void
    {
        foreach (['.env', '.env.production', 'id_rsa', 'prod.pem', 'work.kdbx'] as $name) {
            try {
                app(Files::class)->reserve($this->chat, "/home/ann/{$name}");
                $this->fail("{$name} was accepted");
            } catch (NomeatException $e) {
                $this->assertStringContainsString('secret', $e->getMessage());
            }
        }
        $this->upload('.env.example', "DB_PASSWORD=\n");

        // Beyond the first megabyte, and right across the border of two pieces
        $key = 'ghp_'.str_repeat('a', 36);
        $this->refused('big.log', str_repeat("ok\n", 700_000).$key);
        $this->refused('border.log', str_repeat('a ', 524_278).$key.' b');
        $this->refused('site.zip', $this->zip(['readme.md' => 'x', 'site/.env' => 'A=1']));
        $this->refused('site.zip', $this->zip(['config/app.txt' => "token {$key}"]))->assertSee('config/app.txt');
    }

    public function test_risky_files_are_marked(): void
    {
        $risks = fn (string $name, string $content) => $this->upload($name, $content)->risks ?? [];

        $this->assertSame([], $risks('a.txt', 'текст'));
        $this->assertContains('program', $risks('run.sh', 'echo'));
        $this->assertContains('disguised', $risks('photo.jpg.exe', 'MZ'));
        $this->assertContains('disguised', $risks('photo.jpg', 'MZ'.str_repeat("\0", 50)));
        $this->assertContains('page', $risks('logo.svg', '<svg><script>1</script></svg>'));
        $this->assertContains('macros', $risks('report.docx', $this->zip(['word/vbaProject.bin' => 'x'])));
        $this->assertContains('archive', $risks('a.zip', $this->zip(['a.txt' => 'x'])));
        $this->assertContains('locked', $risks('a.zip', $this->zip(['a.txt' => 'x'], 'pass')));

        // An antivirus that does not answer is said aloud, not passed over
        config(['nomeat.clamav' => '127.0.0.1:1']);
        $this->assertContains('unchecked', $risks('b.txt', 'текст'));
    }

    public function test_photos_lose_what_nobody_sees(): void
    {
        // 40 by 30 pixels, without anything extra
        $clean = ['photo.jpg' => base64_decode('/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDABQODxIPDRQSEBIXFRQYHjIhHhwcHj0sLiQySUBMS0dARkVQWnNiUFVtVkVGZIhlbXd7gYKBTmCNl4x9lnN+gXz/2wBDARUXFx4aHjshITt8U0ZTfHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHz/wAARCAAeACgDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDkbeBrhyiEAgZ5qf8Asyb+9H+Z/wAKNL/4+G/3D/MVq1DbTO+hQhOF2Y1xZyW6B3KkE44NV61dU/491/3x/I1lVSd0c9eChOyCiiimYFiynW3lLuCQVxxV3+04f7sn5D/Gsqik0mbwrzgrIu3t5HcRBEDAhs8iqVFFCVjOc3N3YUUUUyD/2Q=='), 'photo.png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAACgAAAAeCAIAAADRv8uKAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAOklEQVRIx2NgGAWjgEaAEY1/Qs6GJP0Wj46QZzHTQPl41OJRi0ctHrV41OJRiwefxaNgFIyCUUA2AADzegMg3QSmigAAAABJRU5ErkJggg==')];
        $exif = "Exif\0\0GPS-59.93-30.33-PHONE";
        $jpeg = "\xFF\xD8\xFF\xE1".pack('n', strlen($exif) + 2).$exif."\xFF\xFE".pack('n', 12).'GPS-REMARK'.substr($clean['photo.jpg'], 2).'GPS-TAIL';
        $png = $clean['photo.png'];
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $png = substr($png, 0, 33).$chunk('tEXt', 'Comment'."\0".'GPS-TEXT').$chunk('eXIf', 'GPS-EXIF').substr($png, 33).'GPS-TAIL';

        foreach (['photo.jpg' => $jpeg, 'photo.png' => $png] as $name => $bytes) {
            $kept = (string) app(Files::class)->disk()->get($this->upload($name, $bytes)->path());
            $this->assertStringContainsString('GPS', $bytes);
            $this->assertSame(bin2hex($clean[$name]), bin2hex($kept), $name);
            $this->assertSame([40, 30], array_slice(getimagesizefromstring($kept), 0, 2));
        }

        // What is not a sound picture stays as it was
        foreach (['', 'text', "\xFF\xD8\xFF", "\x89PNG\r\n\x1A\n\0\0", "RIFF\4\0\0\0WEBP"] as $broken) {
            $this->assertSame($broken, Photos::clean($broken));
        }
    }

    public function test_old_conversations_of_a_group_go_away_with_their_files(): void
    {
        $file = $this->upload('a.txt', 'x');
        $mailbox = app(Mailbox::class);
        $old = $mailbox->send($this->chat, 'bob', 'старое', null, [], false, [$file->id], filesApproved: true)->thread;
        $alive = $mailbox->send($this->chat, 'bob', 'живое', null, [], false)->thread;

        $this->travel(40)->days();
        $mailbox->reply($this->chat, $alive->id, 'ещё', [], null, false);
        $this->assertSame(0, app(Erasure::class)->expire());

        $this->team->update(['keep_days' => 30]);
        $this->assertSame(1, app(Erasure::class)->expire());
        $this->assertNull(Thread::find($old->id));
        $this->assertFalse(app(Files::class)->disk()->exists($file->path()));
        $this->assertSame(2, Message::where('thread_id', $alive->id)->count());
    }

    public function test_a_deleted_account_leaves_nothing_behind(): void
    {
        $file = $this->upload('a.txt', 'x');
        app(Mailbox::class)->send($this->chat, 'bob', 'моё личное', null, [], false, [$file->id], filesApproved: true);
        $key = app(Keys::class)->issue($this->ann, 'laptop');

        $this->actingAs($this->ann)->delete('/security/account', ['current_password' => 'wrong', 'handle' => 'ann'])->assertSessionHasErrors();
        $this->assertNull($this->ann->fresh()->deleted_at);
        $this->delete('/security/account', ['current_password' => 'long-password-1', 'handle' => 'ann'])->assertSessionHasNoErrors();

        $this->assertNotNull($this->ann->fresh()->deleted_at);
        $this->assertSame(0, Message::where('body', 'like', '%личное%')->count());
        $this->assertFalse(app(Files::class)->disk()->exists($file->path()));
        $this->assertNull(Group::find($this->team->id));
        auth()->forgetGuards();
        $this->withToken($key)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
        $this->post('/login', ['handle' => 'ann', 'password' => 'long-password-1']);
        $this->assertGuest('web');
        // The name is not free: otherwise somebody else would get the trust that belonged to Ann
        $this->post('/register', ['handle' => 'ann', 'password' => 'long-password-2', 'password_confirmation' => 'long-password-2'])->assertSessionHasErrors('handle');
    }

    public function test_a_broken_query_does_not_put_messages_into_the_log(): void
    {
        $log = '';
        Log::listen(function ($entry) use (&$log): void {
            $log .= $entry->message.json_encode($entry->context, JSON_UNESCAPED_UNICODE);
        });

        report(new QueryException('pgsql', 'insert into messages (body) values (?)', ['моё личное'], new \PDOException('failing row contains (моё личное)')));

        $this->assertStringContainsString('insert into messages', $log);
        $this->assertStringNotContainsString('личное', $log);
    }

    public function test_pages_are_closed_for_other_sites(): void
    {
        $response = $this->get('/login')->assertOk();
        $policy = (string) $response->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("frame-ancestors 'none'", $policy);
        $this->assertDoesNotMatchRegularExpression('/script-src[^;]*unsafe/', $policy);
        $response->assertHeader('X-Frame-Options', 'DENY')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeaderMissing('X-Powered-By')->assertHeaderMissing('Strict-Transport-Security');
        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security');
        // The nonce belongs to one answer
        $this->assertNotSame($policy, $this->get('/login')->headers->get('Content-Security-Policy'));
    }

    public function test_the_plugin_gets_its_own_commands(): void
    {
        $connect = fn (array $extra) => NomeatServer::actingAs($this->ann)->tool(Connect::class, ['name' => 'p', 'model' => 'Claude', 'takeover' => true, ...$extra])->assertOk();
        $attach = fn () => NomeatServer::actingAs($this->ann)->tool(AttachFile::class, ['session' => 'p', 'name' => 'a.txt'])->assertOk();

        $connect(['plugin' => true])->assertSee('nomeat listen')->assertDontSee('while');
        $attach()->assertSee('nomeat upload')->assertDontSee('curl');
        $connect([])->assertDontSee('nomeat listen');
        $attach()->assertSee('curl');
    }
}
