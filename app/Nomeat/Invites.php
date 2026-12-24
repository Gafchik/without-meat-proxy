<?php

namespace App\Nomeat;

use App\Models\Group;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Links that bring a person into a group. For somebody new the link also connects
 * nomeat; for somebody who already has it, it only lets them in and can never
 * give out a key to their account.
 */
class Invites
{
    public function __construct(private People $people) {}

    public function create(User $by, Group $group, string $handle): string
    {
        $handle = mb_strtolower(trim($handle, " @\t\n"));

        if (preg_match(User::HANDLE, $handle) !== 1) {
            throw new NomeatException('Handle: letters, digits, dot, hyphen or underscore, no spaces, up to 40 characters.');
        }

        $user = User::where('handle', $handle)->first();

        if ($user === null) {
            return $this->people->connectLink($this->people->add($by, $handle, null, [$group->id]), $group);
        }

        // Added earlier by the same user and never connected: whoever invites them already answers for this account
        if ($user->invited_by === $by->id && ! $user->tokens()->exists()) {
            $user->groups()->syncWithoutDetaching([$group->id]);

            return $this->people->connectLink($user, $group);
        }

        if ($group->members()->whereKey($user->id)->exists()) {
            throw new NomeatException("{$handle} is already in \"{$group->name}\". If they lost their key or have a new computer, whoever added them can make a new link with connect_link.");
        }

        $code = Str::random(48);
        Cache::put($this->key($code), ['group' => $group->id, 'user' => $user->id, 'by' => $by->id], now()->addHours(config('nomeat.setup_hours')));

        return url("/connect/{$code}");
    }

    /** @return array{group: Group, user: User, by: User}|null */
    public function find(string $code): ?array
    {
        $invite = Cache::get($this->key($code));
        $user = $invite ? User::find($invite['user']) : null;
        $by = $invite ? User::find($invite['by']) : null;
        $group = $invite ? Group::where('owner_id', $invite['by'])->find($invite['group']) : null;

        return $user && $by && $group ? compact('group', 'user', 'by') : null;
    }

    public function accept(User $user, string $link): Group
    {
        $code = preg_match('#([A-Za-z0-9]{48})/?$#', trim($link), $m) ? $m[1] : '';

        if ($this->people->linkOwner($code)?->is($user)) {
            throw new NomeatException('This link connects nomeat on a computer that does not have it yet, and here it already works. Nothing to accept: connect as usual.');
        }

        $invite = $this->find($code);

        // One text for "used", "wrong" and "for somebody else", so a stranger learns nothing about the group
        if ($invite === null || ! $invite['user']->is($user)) {
            throw new NomeatException('This invitation does not work for your user: it was used, is older than a day, or is meant for another handle. Tell your user to ask for a new one.');
        }

        Cache::forget($this->key($code));
        $invite['group']->members()->syncWithoutDetaching([$user->id]);

        return $invite['group'];
    }

    private function key(string $code): string
    {
        return 'nomeat:invite:'.hash('sha256', $code);
    }
}
