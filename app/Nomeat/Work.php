<?php

namespace App\Nomeat;

use App\Models\Claim;
use App\Models\Group;
use App\Models\LinkSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Announcements of who is changing which files, so that overlaps surface before the code is written. */
class Work
{
    public function __construct(private Groups $groups, private SecretScanner $secrets) {}

    /**
     * @param  list<string>  $paths
     * @return array{claim: Claim, conflicts: Collection<int, Claim>}
     */
    public function claim(LinkSession $session, string $repo, array $paths, string $about, ?string $branch, ?string $group): array
    {
        $repo = $this->normalizeRepo($repo);
        $paths = array_values(array_unique(array_filter(array_map($this->normalizePath(...), $paths), fn ($path) => $path !== '')));

        if ($repo === '' || $paths === []) {
            throw new NomeatException('Give the repository and at least one file or folder, with paths from the root of the repository.');
        }

        if ($kind = $this->secrets->find(implode("\n", [$about, $branch ?? '', ...$paths]))) {
            throw new NomeatException("Not announced: it seems to contain a secret ({$kind}). Remove it and try again.");
        }

        $claim = Claim::updateOrCreate(['link_session_id' => $session->id, 'repo' => $repo], [
            'user_id' => $session->user_id,
            'group_id' => $this->pickGroup($session, $group)?->id,
            'branch' => $branch,
            'about' => $about,
            'paths' => $paths,
            'expires_at' => now()->addHours(config('nomeat.claim_hours')),
        ]);

        // Looked up after saving: of two simultaneous claims at least one sees the other
        $conflicts = $this->visibleTo($session)->where('repo', $repo)->get()
            ->filter(fn (Claim $other) => $this->overlap($paths, $other->paths) !== [])->values();

        return ['claim' => $claim, 'conflicts' => $conflicts];
    }

    public function release(LinkSession $session, ?string $repo): int
    {
        return Claim::where('link_session_id', $session->id)
            ->when($repo, fn (Builder $q) => $q->where('repo', $this->normalizeRepo($repo)))
            ->delete();
    }

    /** Paths of the first list that touch the second one: the same file, or a folder and something inside it. */
    public function overlap(array $paths, array $others): array
    {
        $inside = fn (string $a, string $b) => $a === $b || $b === '.' || str_starts_with($a, $b.'/');

        return array_values(array_filter($paths, fn ($a) => array_any($others, fn ($b) => $inside($a, $b) || $inside($b, $a))));
    }

    /** @return Builder<Claim> */
    public function activeIn(Group $group): Builder
    {
        return Claim::with('session.user')->where('group_id', $group->id)->where('expires_at', '>', now())->latest('updated_at');
    }

    /** Other sessions of the same person, and everything announced in the person's groups. */
    private function visibleTo(LinkSession $session): Builder
    {
        return Claim::with('session.user', 'group')
            ->where('link_session_id', '!=', $session->id)
            ->where('expires_at', '>', now())
            ->where(fn (Builder $q) => $q
                ->where('user_id', $session->user_id)
                ->orWhereIn('group_id', $session->user->groups()->select('groups.id')));
    }

    private function pickGroup(LinkSession $session, ?string $name): ?Group
    {
        $groups = $this->groups->ofSession($session);

        if ($name !== null) {
            return $groups->firstWhere('name', mb_strtolower(trim($name)))
                ?? throw new NomeatException("This session is not in the group \"{$name}\". Leave group out, or ask your user whether to enter it with join_group.");
        }

        if ($groups->count() > 1) {
            throw new NomeatException('This session is in several groups: "'.$groups->pluck('name')->implode('", "').'". Repeat with the group this repository belongs to; if that is not clear, ask your user. The others must not see it.');
        }

        return $groups->first();
    }

    /** "git@github.com:Acme/Shop.git", "acme/shop" and "shop" are the same repository. */
    private function normalizeRepo(string $repo): string
    {
        $repo = preg_replace('/\.git$/', '', rtrim(mb_strtolower(trim($repo)), '/'));

        return (string) last(preg_split('#[/:\\\\]#', $repo));
    }

    private function normalizePath(string $path): string
    {
        // A line number may follow, as in OrderService.php:142
        $path = preg_replace('/:\d+(-\d+)?$/', '', str_replace('\\', '/', trim($path)));
        $path = trim(preg_replace('#^(\./)+#', '', $path), '/');

        // A pattern covers its folder: app/Orders/** means app/Orders
        return preg_replace('#/?\*.*$#', '', $path) ?: ($path === '' ? '' : '.');
    }
}
