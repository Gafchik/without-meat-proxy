<?php

namespace App\Nomeat;

use App\Models\LinkSession;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Which session an open chat is. The name of a session is only what the chat says about itself, so without
 * this a chat of one group could simply call itself by the name of a chat from another one. The program
 * sends the number of its connection with every call; the AI neither sees nor chooses it.
 */
class Chats
{
    public const HEADER = 'Mcp-Session-Id';

    public function __construct(private Wall $wall, private Keys $keys) {}

    /** Before connecting: may this chat take the name? */
    public function connecting(User $user, string $name): void
    {
        $session = LinkSession::where('user_id', $user->id)->where('name', mb_strtolower(trim($name)))->first()
            ?? new LinkSession(['user_id' => $user->id, 'name' => mb_strtolower(trim($name))]);
        $this->requireKey($user, $session);
        $known = $this->known($user);

        if ($known === null || in_array($session->id, $known['sessions'], true)) {
            return;
        }

        if ($this->wall->outside($session, $known['groups'])->isNotEmpty()) {
            throw new NomeatException("This chat has already worked under another name, and session \"{$session->name}\" is in groups that this chat has not been in. What was read here could leak there and back, so ask your user to open a new chat for it.");
        }
    }

    public function connected(LinkSession $session): void
    {
        $this->remember($session, $this->known($session->user));
    }

    /** Every call that names a session. */
    public function using(LinkSession $session): void
    {
        $this->requireKey($session->user, $session);
        $known = $this->known($session->user);

        if ($known !== null && ! in_array($session->id, $known['sessions'], true) && $other = LinkSession::find(end($known['sessions']))) {
            throw new NomeatException("This chat is connected as \"{$other->name}\". Use session=\"{$other->name}\"; to change the name, call connect.");
        }

        $this->remember($session, $known);
    }

    /**
     * Groups this very chat has already worked in, under whatever name. Empty: nothing, or the program sends no number.
     *
     * @return list<int>
     */
    public function seen(User $user): array
    {
        return $this->known($user)['groups'] ?? [];
    }

    /** The session of the chat that is calling now, if the program sends a number and the chat has connected. */
    public function current(User $user): ?LinkSession
    {
        return LinkSession::where('user_id', $user->id)->find(array_last($this->known($user)['sessions'] ?? []));
    }

    public function numbered(): bool
    {
        return (string) request()->header(self::HEADER) !== '';
    }

    /** A key may be limited to some groups; then sessions that see more are out of its reach. */
    private function requireKey(User $user, LinkSession $session): void
    {
        $allowed = $this->keys->limits($user);

        if ($allowed === null) {
            return;
        }

        if ($session->isDispatcher()) {
            throw new NomeatException('The key of this computer is limited to some groups, and the dispatcher is in all of them. Connect under another name, or your user opens all groups for this key on the page «Безопасность» with «Открыть все группы».');
        }

        if ($session->exists && $this->wall->outside($session, $allowed)->isNotEmpty()) {
            throw new NomeatException("The key of this computer is limited to some groups, and session \"{$session->name}\" is in others too. Connect under another name, or your user opens all groups for this key on the page «Безопасность» with «Открыть все группы».");
        }
    }

    /** @return array{sessions: list<int>, groups: list<int>}|null what this chat has been called, the latest name last, and what it has seen */
    private function known(User $user): ?array
    {
        return ($key = $this->key($user)) ? Cache::get($key) : null;
    }

    /** @param array{sessions: list<int>, groups: list<int>}|null $before */
    private function remember(LinkSession $session, ?array $before): void
    {
        if ($key = $this->key($session->user)) {
            $groups = $this->wall->outside($session, [])->modelKeys();
            Cache::put($key, [
                'sessions' => [...array_values(array_diff($before['sessions'] ?? [], [$session->id])), $session->id],
                'groups' => array_values(array_unique([...$before['groups'] ?? [], ...$groups])),
            ], now()->addDays(30));
        }
    }

    private function key(User $user): ?string
    {
        $id = config('nomeat.bind_chats') ? (string) request()->header(self::HEADER) : '';

        return $id === '' ? null : "nomeat:chat:{$user->id}:".hash('sha256', $id);
    }
}
