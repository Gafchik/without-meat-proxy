<?php

namespace App\Nomeat;

use App\Models\Group;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * How people are called. The handle is the address and never changes; next to it goes
 * the signature chosen for a group, or the general name. A signature is known only in its group.
 */
class Signatures
{
    // No quotes, brackets, colons or slashes: it stands next to the sender in message headers
    private const PATTERN = '/^[\pL\pN][\pL\pN ,.&+_-]{0,59}$/u';

    /** @return 'format'|'mixed'|'reserved'|null what is wrong with the text wherever it is used */
    public function shape(string $text): ?string
    {
        return match (true) {
            preg_match(self::PATTERN, $text) !== 1 => 'format',
            Names::mixed($text) => 'mixed',
            Names::reserved($text) => 'reserved',
            default => null,
        };
    }

    /** @return 'format'|'mixed'|'reserved'|'taken'|null what is wrong with the text; without a group it is the general name */
    public function problem(User $user, ?Group $group, string $text): ?string
    {
        if ($problem = $this->shape($text)) {
            return $problem;
        }

        // The general name shows only where there is no signature
        $groups = $group ? collect([$group]) : $user->groups()->wherePivotNull('signature')->get();
        $taken = $groups->flatMap(fn (Group $group) => $group->members()->whereKeyNot($user->id)->get())
            ->flatMap(fn (User $other) => [$other->handle, $other->pivot->signature ?? $other->name]);

        return $taken->contains(fn (string $name) => Names::alike($name, $text)) ? 'taken' : null;
    }

    /** Whoever comes into a group under a name that somebody there already has is called by the handle. */
    public function onEntering(User $user, Group $group): void
    {
        if ($this->problem($user, $group, $user->name) !== null) {
            $this->set($user, $group, $user->handle);
        }
    }

    /** Expects a text without problems. Null brings the general name back. */
    public function set(User $user, ?Group $group, ?string $text): void
    {
        $group ? $group->members()->updateExistingPivot($user->id, ['signature' => $text]) : $user->update(['name' => $text]);
    }

    public function of(int $userId, Group $group): ?string
    {
        return $group->members()->whereKey($userId)->first()?->pivot->signature;
    }

    /** @return Collection<int, string> names in one group by user id */
    public function in(Group $group): Collection
    {
        return $group->members()->get()->mapWithKeys(fn (User $user) => [$user->id => $user->pivot->signature ?? $user->name]);
    }

    /** A name for places that are not about one group; signatures from groups the viewer is not in stay unknown. */
    public function seenBy(User $viewer, User $person): string
    {
        $signature = $person->is($viewer) ? null : $person->groups()
            ->whereKey($viewer->groups()->pluck('groups.id'))->wherePivotNotNull('signature')->orderBy('name')->first()?->pivot->signature;

        return $signature ?? $person->name;
    }
}
