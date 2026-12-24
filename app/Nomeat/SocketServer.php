<?php

namespace App\Nomeat;

use App\Models\LinkSession;
use Illuminate\Support\Facades\DB;
use Throwable;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Redis\Client as RedisClient;
use Workerman\Timer;
use Workerman\Worker;

/**
 * One-way socket: the server talks, Claude's Monitor listens.
 *
 * Every text frame wakes a Claude session and costs it a turn, so nothing but
 * real messages may be sent as text. Keep-alive uses protocol-level pings.
 */
class SocketServer
{
    /** The same chat connected again. */
    public const CLOSE_RENEWED = 4000;

    /** Another chat took the name. */
    public const CLOSE_REPLACED = 4001;

    /** The key of this computer was taken away. */
    public const CLOSE_REVOKED = 4002;

    public const CLOSE_BAD_TICKET = 4003;

    private const PING_EVERY = 20;

    private const SWEEP_EVERY = 5;

    private const MAX_BURST = 20;

    /** @var array<int, TcpConnection> session id => its only connection */
    private array $connections = [];

    public function __construct(
        private Mailbox $mailbox,
        private Presence $presence,
        private Tickets $tickets,
        private Keys $keys,
    ) {}

    public function run(): void
    {
        global $argv;
        $argv = ['nomeat', 'start'];

        Worker::$pidFile = storage_path('framework/nomeat-socket.pid');
        Worker::$logFile = storage_path('logs/socket.log');

        $worker = new Worker(config('nomeat.ws_listen'));
        $worker->name = 'nomeat-socket';
        $worker->count = 1;
        $worker->onWorkerStart = fn () => $this->started();
        $worker->onWebSocketConnected = fn (TcpConnection $c, Request $r) => $this->safely(fn () => $this->opened($c, $r));
        $worker->onWebSocketPong = function (TcpConnection $c): void {
            $c->nomeatPongAt = time();
        };
        $worker->onWebSocketClose = static function (TcpConnection $c): void {
            $c->nomeatClosedBy ??= 'the client said goodbye';
            $c->close("\x88\x02\x03\xe8", true);
        };
        $worker->onMessage = static function (): void {};
        $worker->onClose = fn (TcpConnection $c) => $this->safely(fn () => $this->closed($c));

        Worker::runAll();
    }

    private function started(): void
    {
        // The process was forked: it must not share the parent's database connection
        DB::purge();

        $redis = config('database.redis.default');
        $client = new RedisClient("redis://{$redis['host']}:{$redis['port']}");

        if (! empty($redis['password'])) {
            $client->auth($redis['password']);
        }

        $client->subscribe([Waker::CHANNEL], fn ($channel, $id) => $this->safely(fn () => $this->deliver((int) $id)));

        // Collects answers when time is up and covers wake-ups lost while Redis was unavailable
        Timer::add(self::SWEEP_EVERY, fn () => $this->safely(function (): void {
            $this->mailbox->closeDuePolls();

            foreach (array_keys($this->connections) as $id) {
                $this->deliver($id);
            }
        }));

        Timer::add(self::PING_EVERY, fn () => $this->safely($this->heartbeat(...)));
    }

    private function opened(TcpConnection $connection, Request $request): void
    {
        $ticket = preg_match('#^/listen/([A-Za-z0-9]{48})$#', $request->path(), $m) ? $m[1] : null;
        $id = $ticket ? $this->tickets->redeem($ticket) : null;

        // It changes when another chat takes the name
        $keyHash = $id === null ? null : LinkSession::whereKey($id)->value('key_hash');

        if ($keyHash === null) {
            $this->closeWith($connection, self::CLOSE_BAD_TICKET, 'ticket expired, call connect again');

            return;
        }

        $previous = $this->connections[$id] ?? null;

        $connection->nomeatSession = $id;
        $connection->nomeatKeyHash = $keyHash;
        $connection->nomeatPongAt = $connection->nomeatOpenedAt = time();
        $connection->nomeatSent = [];
        $this->connections[$id] = $connection;

        if ($previous) {
            $previous->nomeatKeyHash === $keyHash
                ? $this->closeWith($previous, self::CLOSE_RENEWED, 'you connected again, the new connection is listening')
                : $this->closeWith($previous, self::CLOSE_REPLACED, 'another chat took this name');
        }

        $this->presence->mark($id);
        LinkSession::whereKey($id)->update(['last_seen_at' => now()]);
        $this->log("session {$id} opened".($previous ? ', replaced its previous connection' : ''));
        $this->deliver($id);
    }

    private function closed(TcpConnection $connection): void
    {
        $id = $connection->nomeatSession ?? null;

        if ($id !== null) {
            $this->log("session {$id} closed after ".(time() - $connection->nomeatOpenedAt).'s: '.($connection->nomeatClosedBy ?? 'the connection broke'));
        }

        // A replaced connection must not mark its successor as offline
        if ($id === null || ($this->connections[$id] ?? null) !== $connection) {
            return;
        }

        unset($this->connections[$id]);
        $this->presence->clear($id);
        LinkSession::whereKey($id)->update(['last_seen_at' => now()]);
    }

    private function deliver(int $id): void
    {
        $connection = $this->connections[$id] ?? null;

        if (! $connection) {
            return;
        }

        $session = LinkSession::find($id);

        if (! $session) {
            $connection->close();

            return;
        }

        if (! $this->keys->alive($session)) {
            $this->closeWith($connection, self::CLOSE_REVOKED, 'the key was revoked');

            return;
        }

        $this->mailbox->standIn($session);
        $messages = $this->mailbox->pendingFor($session)
            ->with('thread', 'attachments')
            ->whereNotIn('id', array_keys($connection->nomeatSent))
            ->limit(self::MAX_BURST)
            ->get();

        foreach ($messages as $message) {
            if ($connection->send(Frame::message($message)) === false) {
                return;
            }

            $connection->nomeatSent[$message->id] = true;
            $message->update(['delivered_at' => now()]);
        }
    }

    private function heartbeat(): void
    {
        foreach ($this->connections as $id => $connection) {
            if (time() - $connection->nomeatPongAt > self::PING_EVERY * 3) {
                $connection->nomeatClosedBy = 'no answer to pings';
                $connection->destroy();

                continue;
            }

            $connection->send("\x89\x00", true);
            $this->presence->mark($id);
            $session = LinkSession::find($id);
            $session && $this->keys->listening($session);
        }
    }

    private function closeWith(TcpConnection $connection, int $code, string $reason): void
    {
        $connection->nomeatClosedBy = "by us, {$code}";
        $payload = pack('n', $code).$reason;
        $connection->close("\x88".chr(strlen($payload)).$payload, true);
    }

    /** Only numbers and reasons: no names, tickets or texts. */
    private function log(string $line): void
    {
        Worker::safeEcho(gmdate('H:i:s')." {$line}\n");
    }

    private function safely(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
