<?php

namespace App\Nomeat;

use Illuminate\Support\Facades\Redis;
use Throwable;

/** Tells the socket server that a session has something new. */
class Waker
{
    public const CHANNEL = 'nomeat:wake';

    public function wake(?int $sessionId): void
    {
        if ($sessionId === null) {
            return;
        }

        try {
            Redis::publish(self::CHANNEL, (string) $sessionId);
        } catch (Throwable $e) {
            // The message is already in Postgres; the socket server's sweep will deliver it
            report($e);
        }
    }
}
