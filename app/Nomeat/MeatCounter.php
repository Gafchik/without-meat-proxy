<?php

namespace App\Nomeat;

use App\Models\Group;
use App\Models\Message;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** How often Claudes managed without a human over the last week. The project's name obliges. */
class MeatCounter
{
    public const DAYS = 7;

    public function __construct(private Signatures $signatures) {}

    /**
     * @return array{total: array<string, mixed>, groups: Collection<int, array<string, mixed>>} groups keyed by id
     */
    public function week(User $user, ?Collection $groups = null): array
    {
        $groups ??= $user->groups()->orderBy('name')->get();

        // Poll summaries come from the server, and "answer" threads carry a decision that
        // is counted when Claude passes it on, so neither is a message between Claudes
        $rows = Message::query()
            ->join('threads', 'threads.id', '=', 'messages.thread_id')
            ->where('messages.created_at', '>=', now()->subDays(self::DAYS))
            ->whereNotIn('threads.kind', ['poll', 'answer', 'notice', 'update'])
            ->where(fn (Builder $q) => $q
                ->whereIn('threads.group_id', $groups->pluck('id'))
                ->orWhere(fn (Builder $q) => $q->where('threads.from_user_id', $user->id)->where('threads.to_user_id', $user->id)))
            ->groupBy('threads.group_id', 'messages.sender_user_id', 'messages.from_human')
            ->selectRaw('threads.group_id, messages.sender_user_id, messages.from_human, count(*) as amount')
            ->toBase()->get();

        $names = User::findMany($rows->pluck('sender_user_id')->unique())->mapWithKeys(fn (User $person) => [$person->id => $this->signatures->seenBy($user, $person)]);

        return [
            'total' => $this->summarize($rows, $names),
            'groups' => $groups->mapWithKeys(fn (Group $group) => [
                $group->id => ['group' => $group->name, ...$this->summarize($rows->where('group_id', $group->id), $this->signatures->in($group)->union($names))],
            ]),
        ];
    }

    /** @return array<string, mixed> */
    private function summarize(Collection $rows, Collection $names): array
    {
        [$human, $alone] = $rows->partition(fn ($row) => (bool) $row->from_human)->map(fn (Collection $part) => (int) $part->sum('amount'));
        $byPerson = $rows->filter(fn ($row) => (bool) $row->from_human)->groupBy('sender_user_id')->map->sum('amount')->sortDesc();

        return [
            'alone' => $alone,
            'with_human' => $human,
            'copy_pastes_saved' => max(0, $alone - $human),
            'level' => $this->level($alone, $human),
            'most_wanted' => $byPerson->isEmpty() ? null : ['name' => $names[$byPerson->keys()->first()], 'times' => (int) $byPerson->first()],
        ];
    }

    private function level(int $alone, int $human): ?string
    {
        $total = $alone + $human;

        return match (true) {
            $total === 0 => null,
            $human === 0 => 'broccoli',
            $human / $total <= 0.2 => 'salad',
            $human / $total <= 0.5 => 'sausage',
            default => 'steak',
        };
    }
}
