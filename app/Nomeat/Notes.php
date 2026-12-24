<?php

namespace App\Nomeat;

use App\Models\Group;
use App\Models\LinkSession;
use App\Models\Note;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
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

            $mine = $group->owner_id === null || $group->owner_id === $author->id;

            if (! $mine && Note::where('group_id', $group->id)->where('user_id', $author->id)->count() >= config('nomeat.max_notes_member')) {
                throw new NomeatException('Your user already has '.config('nomeat.max_notes_member').' notes in this group, which is the limit for a member. One of them can be removed with forget.');
            }

            // Every AI of the group is told a note, so without hands_free its creator has to agree first
            return Note::create(['group_id' => $group->id, 'user_id' => $author->id, 'text' => $text, 'approved_at' => $mine || config('nomeat.hands_free') ? now() : null]);
        });
    }

    /** Only in the panel: an AI could be talked into letting a harmful note through. */
    public function approve(User $owner, int $id): void
    {
        Note::whereRelation('group', 'owner_id', $owner->id)->findOrFail($id)->update(['approved_at' => now()]);
    }

    /** @return Builder<Note> what AIs may be told: approved, and by somebody who is still in the group */
    private function valid(): Builder
    {
        return Note::with('group', 'author')->whereNotNull('approved_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('group_user')->whereColumn('group_user.group_id', 'notes.group_id')->whereColumn('group_user.user_id', 'notes.user_id'));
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
        $all = $this->valid()->whereIn('group_id', $this->groups->ofSession($session)->pluck('id'))->orderBy('id')->get();
        $notes = $all->reject(fn (Note $note) => $this->wasSeen($note, $seen[$note->group_id] ?? []))->values();

        $session->update(['notes_seen' => $all->groupBy('group_id')->map->modelKeys()->all() + ($session->notes_seen ?? [])]);

        return $notes;
    }

    /** @return Collection<int, Note> everything a session should know on entering a group */
    public function onJoining(LinkSession $session, Group $group): Collection
    {
        $notes = $this->of($group);

        if ($notes->isNotEmpty()) {
            $session->update(['notes_seen' => [$group->id => $notes->modelKeys()] + ($session->notes_seen ?? [])]);
        }

        return $notes;
    }

    /** @return Collection<int, Note> */
    public function of(Group $group): Collection
    {
        return $this->valid()->where('group_id', $group->id)->orderBy('id')->get();
    }

    /** @return Collection<int, Note> for the page of the group: with those that wait, for whoever may see them */
    public function onPage(Group $group, User $viewer): Collection
    {
        $waiting = Note::with('group', 'author')->where('group_id', $group->id)->whereNull('approved_at')
            ->when($group->owner_id !== $viewer->id, fn (Builder $q) => $q->where('user_id', $viewer->id))->orderBy('id')->get();

        return $this->of($group)->concat($waiting)->values();
    }

    /**
     * Notes are approved in any order, so every one is remembered. Earlier only the number of the last one was.
     *
     * @param  list<int>|int  $seen
     */
    private function wasSeen(Note $note, array|int $seen): bool
    {
        return is_array($seen) ? in_array($note->id, $seen, true) : $note->id <= $seen;
    }
}
