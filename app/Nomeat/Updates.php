<?php

namespace App\Nomeat;

use App\Mcp\NomeatServer;
use App\Models\LinkSession;
use App\Models\Thread;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use ReflectionClass;

/**
 * Tells the open chats that nomeat can do something new. A program reads the list of tools once, when it connects,
 * so after a deploy a chat would not know about it. Only the program can read the list again, and it does so
 * when the server sends SIGNAL with the response of any tool. The message is for the AI in the chat.
 */
class Updates
{
    public const SIGNAL = 'notifications/tools/list_changed';

    private const ANNOUNCED = 'nomeat:announced';

    private const QUEUE = 'nomeat:update-queue';

    public function __construct(private Presence $presence, private Waker $waker) {}

    /** The program of this connection has just got the current list. */
    public function listed(Request $request): void
    {
        if ($number = $request->header(Chats::HEADER)) {
            $this->remember($number);
        }
    }

    /** Another program may stand behind the name now, and nobody knows how old its list is. */
    public function connected(LinkSession $session): void
    {
        Cache::forget($this->key("session {$session->id}"));
    }

    /**
     * Whether the program still holds an older list. Says so once per version, in case it does not listen.
     * Newer programs send no number of the connection, then the session tells them apart.
     */
    public function outdated(Request $request, ?LinkSession $session): bool
    {
        $who = $request->header(Chats::HEADER) ?: ($session ? "session {$session->id}" : null);

        // The signal goes in a stream before the response, and not every program reads streams
        if ($who === null || ! str_contains((string) $request->header('Accept'), 'text/event-stream') || Cache::get($this->key($who)) === $this->code()) {
            return false;
        }

        $this->remember($who);

        return true;
    }

    /**
     * Runs every minute and does something only after a deploy that has changed what chats can do or how they should behave:
     * every message costs a turn of an open chat. Closed chats learn it when they connect. A few chats at a time,
     * so that they do not all come back to the server at once.
     *
     * @return int how many chats were told now
     */
    public function announce(): int
    {
        // The next update waits until everybody has heard about this one
        $queue = Cache::get(self::QUEUE) ?? $this->next();

        if ($queue === null) {
            return 0;
        }

        $sessions = LinkSession::findMany($queue['sessions'])->filter($this->presence->online(...));
        $told = $sessions->take(config('nomeat.updates_per_minute'));
        $rest = $sessions->skip($told->count())->modelKeys();
        $rest === [] ? Cache::forget(self::QUEUE) : Cache::put(self::QUEUE, [...$queue, 'sessions' => $rest], now()->addDay());
        $told->each(fn (LinkSession $session) => $this->tell($session, $queue['text']));

        return $told->count();
    }

    /** @return array{text: string, sessions: list<int>}|null */
    private function next(): ?array
    {
        $now = $this->abilities();
        $before = Cache::get(self::ANNOUNCED);

        if ($before === $now) {
            return null;
        }

        // While the containers restart, chats look closed. A deploy that fails is rolled back by then as well
        $seen = 'nomeat:update:'.md5(json_encode($now));

        if (Cache::add($seen, now()->timestamp, 3600) || Cache::get($seen) > now()->subSeconds(50)->timestamp) {
            return null;
        }

        Cache::forget($seen);
        Cache::forever(self::ANNOUNCED, $now);

        return ['text' => $this->describe($before['tools'] ?? null, $now['tools']), 'sessions' => LinkSession::pluck('id')->all()];
    }

    private function tell(LinkSession $session, string $text): void
    {
        DB::transaction(function () use ($session, $text) {
            // The latest one is enough
            Thread::where('kind', 'update')->where('to_session_id', $session->id)->get()->each->delete();
            $side = ['from_user_id' => $session->user_id, 'to_user_id' => $session->user_id, 'to_session_id' => $session->id];
            Thread::create(['kind' => 'update', 'status' => 'closed', ...$side])->messages()->create([
                'sender_user_id' => $session->user_id,
                'sender_label' => 'nomeat',
                'recipient_user_id' => $session->user_id,
                'recipient_session_id' => $session->id,
                'body' => $text,
                'side' => 'from',
            ]);
        });
        $this->waker->wake($session->id);
    }

    /** @return array{tools: array<string, string>, rules: string} */
    private function abilities(): array
    {
        $tools = [];

        foreach ((new ReflectionClass(NomeatServer::class))->getDefaultProperties()['tools'] as $class) {
            $tool = app($class);
            $tools[$tool->name()] = md5(json_encode($tool->toArray()));
        }

        ksort($tools);

        return ['tools' => $tools, 'rules' => md5(implode('', array_map(fn (string $file) => md5_file(app_path("Mcp/{$file}.php")), ['NomeatServer', 'Tools/Connect', 'Tools/HowItWorks'])))];
    }

    /**
     * @param  array<string, string>|null  $before
     * @param  array<string, string>  $now
     */
    private function describe(?array $before, array $now): string
    {
        $parts = $before === null ? [] : array_filter([
            'New tools' => array_keys(array_diff_key($now, $before)),
            'Changed tools' => array_keys(array_diff_assoc(array_intersect_key($now, $before), $before)),
            'Removed tools' => array_keys(array_diff_key($before, $now)),
        ]);

        return $parts === []
            ? 'The tools or the rules of nomeat have changed.'
            : implode("\n", array_map(fn (string $what, array $names) => "{$what}: ".implode(', ', $names), array_keys($parts), $parts));
    }

    /** Cheap, because it is asked with every call. Differs more often than the abilities do, which costs nobody a turn. */
    private function code(): string
    {
        static $code = null;

        return $code ??= md5(implode('', array_map(md5_file(...), [...glob(app_path('Mcp/*.php')), ...glob(app_path('Mcp/Tools/*.php'))])));
    }

    private function remember(string $who): void
    {
        Cache::put($this->key($who), $this->code(), now()->addDays(30));
    }

    private function key(string $who): string
    {
        return 'nomeat:tools:'.hash('sha256', $who);
    }
}
