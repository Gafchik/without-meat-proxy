<?php

namespace App\Nomeat;

use App\Models\Group;
use App\Models\LinkSession;
use App\Models\Message;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * One-time links to a group. They name nobody: whoever has an account enters under it,
 * and only somebody new picks a handle, so an invitation never makes a second account.
 */
class Invites
{
    public function __construct(private People $people, private Groups $groups, private PanelAccess $access) {}

    public function create(User $by, Group $group): string
    {
        $code = Str::random(48);
        Cache::put($this->key($code), ['group' => $group->id, 'by' => $by->id], now()->addHours(config('nomeat.setup_hours')));

        return url("/connect/{$code}");
    }

    /** @return array{group: Group, by: User}|null */
    public function find(string $code): ?array
    {
        $invite = Cache::get($this->key($code));
        $by = $invite ? User::find($invite['by']) : null;
        // An invitation dies with the group and with the right to invite
        $group = $by ? Group::find($invite['group']) : null;

        return $group && $this->groups->mayInvite($group, $by) ? compact('group', 'by') : null;
    }

    public function accept(User $user, string $link): Group
    {
        $here = parse_url((string) config('app.url'), PHP_URL_HOST);
        $there = parse_url(trim($link), PHP_URL_HOST);

        if ($there && $there !== $here) {
            throw new NomeatException("This link is from another nomeat server, {$there}, and this chat is connected to {$here}. The link itself may be fine. Tell your user that the nomeat entry in the settings of this program is old, and offer to replace it: curl -s the link and follow the instructions, starting with the check of the address.");
        }

        $code = preg_match('#([A-Za-z0-9]{48})/?$#', trim($link), $m) ? $m[1] : '';

        if ($this->people->linkOwner($code)?->is($user)) {
            throw new NomeatException('This link connects nomeat on a computer that does not have it yet, and here it already works. Nothing to accept: connect as usual, then call join_group if your user named a group.');
        }

        return $this->once($code, function (Group $group) use ($user, $code) {
            if ($group->members()->whereKey($user->id)->exists()) {
                return $group; // The link stays good for the person it was meant for
            }

            $group->members()->attach($user->id);
            Cache::forget($this->key($code));

            return $group;
        });
    }

    /** For somebody without an account: makes one and gives its key out once. The password may come later. */
    public function register(string $code, string $handle, string $password = ''): string
    {
        $handle = mb_strtolower(trim($handle, " @\t\n"));

        return $this->once($code, function (Group $group, User $by) use ($code, $handle, $password) {
            if (preg_match(User::HANDLE, $handle) !== 1) {
                throw new NomeatException('Nothing has been done, the link still works. Put the handle your user chose into the command: letters, digits, dot, hyphen or underscore, no spaces, up to 40 characters.');
            }

            if ($password !== '' && $problem = $this->access->problem($password)) {
                throw new NomeatException("Nothing has been done, the link still works. {$problem}");
            }

            $user = User::where('handle', $handle)->first();

            if ($user && ! $this->unfinished($user, $by)) {
                throw new NomeatException("Nothing has been done, the link still works. The handle \"{$handle}\" is taken. Ask your user whether it is theirs. If not, they choose another one. If it is and they have a password, they open the link in a browser and sign in. If it is and they never set a password, whoever invited them makes a personal link: the page «Люди» → «Ссылка для подключения», or connect_link.");
            }

            if ($user) {
                $user->tokens()->delete();
                $user->groups()->syncWithoutDetaching([$group->id]);
            }

            $user ??= $this->people->add($by, $handle, null, [$group->id]);

            if ($password !== '') {
                $this->access->firstPassword($user, $password);
            }

            $key = $user->createToken('claude')->plainTextToken;
            Cache::forget($this->key($code));

            return $key;
        });
    }

    /**
     * The setup broke off and the key was lost. A new link of the same inviter may finish it: nothing
     * was ever written under this account, so whoever takes it over learns nothing.
     */
    private function unfinished(User $user, User $by): bool
    {
        return $user->invited_by === $by->id && $user->password === null
            && ! LinkSession::where('user_id', $user->id)->exists()
            // Chats can be deleted, messages stay
            && ! Message::where('sender_user_id', $user->id)->orWhere('recipient_user_id', $user->id)->exists();
    }

    /**
     * Two people opening the same link at once must not both get in.
     *
     * @template T
     *
     * @param  Closure(Group, User): T  $use
     * @return T
     */
    private function once(string $code, Closure $use): mixed
    {
        return Cache::lock($this->key($code).':lock', 10)->block(5, function () use ($code, $use) {
            $invite = $this->find($code) ?? throw new NomeatException('This invitation does not work: it was already used or is older than a day. Tell your user to ask for a new one.');

            return $use($invite['group'], $invite['by']);
        });
    }

    private function key(string $code): string
    {
        return 'nomeat:invite:'.hash('sha256', $code);
    }
}
