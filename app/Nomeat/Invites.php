<?php

namespace App\Nomeat;

use App\Models\Group;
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
    public function __construct(private People $people) {}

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
        // An invitation dies with the group
        $group = $invite ? Group::where('owner_id', $invite['by'])->find($invite['group']) : null;

        return $by && $group ? compact('group', 'by') : null;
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

    /** For somebody without an account: makes one and gives its key out once. */
    public function register(string $code, string $handle): string
    {
        $handle = mb_strtolower(trim($handle, " @\t\n"));

        return $this->once($code, function (Group $group, User $by) use ($code, $handle) {
            if (preg_match(User::HANDLE, $handle) !== 1) {
                throw new NomeatException('Nothing has been done, the link still works. Put the handle your user chose into the command: letters, digits, dot, hyphen or underscore, no spaces, up to 40 characters.');
            }

            if (User::where('handle', $handle)->exists()) {
                throw new NomeatException("Nothing has been done, the link still works. The handle \"{$handle}\" is taken. If it belongs to your user, they should open the link in a browser and sign in; otherwise ask them for another handle.");
            }

            $key = $this->people->add($by, $handle, null, [$group->id])->createToken('claude')->plainTextToken;
            Cache::forget($this->key($code));

            return $key;
        });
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
