<?php

namespace App\Nomeat;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * One-time passes for the socket. Monitor cannot send headers, so the permanent
 * token must never end up in the socket URL: a short-lived ticket goes there instead.
 */
class Tickets
{
    public function issue(int $sessionId): string
    {
        $ticket = Str::random(48);
        Cache::put($this->key($ticket), $sessionId, config('nomeat.ticket_ttl'));

        return $ticket;
    }

    public function redeem(string $ticket): ?int
    {
        // add() is atomic, so only one connection can win the same ticket
        if (! Cache::add($this->key($ticket).':used', true, config('nomeat.ticket_ttl') * 2)) {
            return null;
        }

        return Cache::pull($this->key($ticket));
    }

    private function key(string $ticket): string
    {
        return 'nomeat:ticket:'.hash('sha256', $ticket);
    }
}
