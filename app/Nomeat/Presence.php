<?php

namespace App\Nomeat;

use App\Models\LinkSession;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/** Who has an open socket right now. The socket server keeps the marks alive. */
class Presence
{
    public function online(LinkSession $session): bool
    {
        return Cache::has($this->key($session->id));
    }

    /** What another person may see: somebody who hides it is never online for others. */
    public function shown(LinkSession $session, User $viewer): bool
    {
        return $this->visible($session, $viewer) && $this->online($session);
    }

    public function visible(LinkSession $session, User $viewer): bool
    {
        return $session->user_id === $viewer->id || ! $session->user->hide_presence;
    }

    public function mark(int $sessionId): void
    {
        Cache::put($this->key($sessionId), true, config('nomeat.presence_ttl'));
    }

    public function clear(int $sessionId): void
    {
        Cache::forget($this->key($sessionId));
    }

    private function key(int $sessionId): string
    {
        return "nomeat:online:{$sessionId}";
    }
}
