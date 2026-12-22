<?php

namespace App\Nomeat;

use App\Models\Group;
use App\Models\LinkSession;
use App\Models\Note;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Shared memory of a group: agreements every Claude in it should know. */
class Notes
{
    public function __construct(private Groups $groups, private SecretScanner $secrets) {}

    public function add(Group $group, User $author, string $text): Note
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text));

        if ($kind = $this->secrets->find($text)) {
            throw new NomeatException("Not saved: it seems to contain a secret ({$kind}). Everyone in the group would see it.");
        }

        return DB::transaction(function () use ($group, $author, $text) {
            Group::lockForUpdate()->find($group->id);

            if (Note::where('group_id', $group->id)->count() >= config('nomeat.max_notes')) {
                throw new NomeatException('The memory of this group is full ('.config('nomeat.max_notes').' notes). Show your user list_notes and ask which ones to forget.');
            }

            return Note::create(['group_id' => $group->id, 'user_id' => $author->id, 'text' => $text]);
        });
    }

    public function remove(User $user, int $id): Note
    {
        $note = Note::whereIn('group_id', $user->groups()->select('groups.id'))->find($id)
            ?? throw new NomeatException("There is no note #{$id} in the groups of your user. Check list_notes.");

        if ($note->user_id !== $user->id && $note->group->owner_id !== $user->id) {
            throw new NomeatException('Only the author of a note or the creator of the group can remove it.');
        }

        $note->delete();

        return $note;
    }

    /**
     * What to tell a session on connecting: everything the first time, later only what is new.
     *
     * @return Collection<int, Note>
     */
    public function forSession(LinkSession $session, bool $onlyNew): Collection
    {
        $seen = $onlyNew ? ($session->notes_seen ?? []) : [];
        $notes = Note::with('group', 'author')
            ->whereIn('group_id', $this->groups->ofSession($session)->pluck('id'))
            ->orderBy('id')->get()
            ->filter(fn (Note $note) => $note->id > ($seen[$note->group_id] ?? 0))->values();

        $session->update(['notes_seen' => $notes->pluck('id', 'group_id')->all() + $seen]);

        return $notes;
    }

    /** @return Collection<int, Note> everything a session should know on entering a group */
    public function onJoining(LinkSession $session, Group $group): Collection
    {
        $notes = $this->of($group);

        if ($notes->isNotEmpty()) {
            $session->update(['notes_seen' => [$group->id => $notes->last()->id] + ($session->notes_seen ?? [])]);
        }

        return $notes;
    }

    /** @return Collection<int, Note> */
    public function of(Group $group): Collection
    {
        return Note::with('group', 'author')->where('group_id', $group->id)->orderBy('id')->get();
    }
}
