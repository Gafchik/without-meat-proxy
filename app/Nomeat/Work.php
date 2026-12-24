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
    public function __construct(private Groups $groups, private Wall $wall, private SecretScanner $secrets) {}

    /**
     * @param  list<string>  $paths
     * @return array{claim: Claim, conflicts: Collection<int, Claim>}
     */
    public function claim(LinkSession $session, string $repo, array $paths, string $about, ?string $branch, ?string $group): array
    {
        $repo = $this->normalizeRepo($repo);
        $paths = array_values(array_unique(array_merge(...array_map(Paths::normalize(...), array_values($paths)))));

        if ($repo === '' || $paths === []) {
            throw new NomeatException('Give the repository and at least one file or folder, with paths from the root of the repository.');
        }

        if ($kind = $this->secrets->find(implode("\n", [$about, $branch ?? '', ...$paths]))) {
            throw new NomeatException("Not announced: it seems to contain a secret ({$kind}). Remove it and try again.");
        }

        $group = $this->pickGroup($session, $group);

        // An expired announcement is over, so a new one must not inherit its start
        Claim::where('link_session_id', $session->id)->where('expires_at', '<=', now())->delete();
        $current = Claim::where('link_session_id', $session->id)->get()->first(fn (Claim $own) => $this->sameRepo($own->repo, $repo));

        $claim = Claim::updateOrCreate(['link_session_id' => $session->id, 'repo' => $current->repo ?? $repo], [
            'repo' => $repo,
            'user_id' => $session->user_id,
            'group_id' => $group?->id,
            'branch' => $branch,
            'about' => $about,
            'paths' => $paths,
            'expires_at' => now()->addHours(config('nomeat.claim_hours')),
        ]);

        // Looked up after saving: of two simultaneous claims at least one sees the other
        $conflicts = $this->visibleTo($session)->get()
            ->filter(fn (Claim $other) => $this->sameRepo($other->repo, $repo) && $this->overlap($paths, $other->paths) !== [])->values();

        return ['claim' => $claim, 'conflicts' => $conflicts];
    }

    public function release(LinkSession $session, ?string $repo): int
    {
        $ids = Claim::where('link_session_id', $session->id)->get()
            ->filter(fn (Claim $claim) => $repo === null || $this->sameRepo($claim->repo, $this->normalizeRepo($repo)))->modelKeys();

        return Claim::whereKey($ids)->delete();
    }

    /** Paths of the first list that touch the second one: the same file, a folder and something inside it, or a pattern. */
    public function overlap(array $paths, array $others): array
    {
        return array_values(array_filter($paths, fn ($a) => array_any($others, fn ($b) => Paths::overlap($a, $b))));
    }

    /** @return Builder<Claim> */
    public function activeIn(Group $group): Builder
    {
        return Claim::with('session.user')->where('group_id', $group->id)->where('expires_at', '>', now())->latest('updated_at');
    }

    /** @param list<string> $paths */
    public function isBroad(array $paths): bool
    {
        return array_intersect($paths, ['.', '', '*', '**']) !== [];
    }

    /** The other session of the same person works for a group that this one must not learn about. */
    public function apart(Claim $other, LinkSession $session): bool
    {
        return $other->user_id === $session->user_id && $this->wall->outside($other->session, $this->groups->ofSession($session)->modelKeys())->isNotEmpty();
    }

    /** What was announced in the same groups, and by the person's own sessions. Some of those may be behind the wall: see apart(). */
    private function visibleTo(LinkSession $session): Builder
    {
        return Claim::with('session.user', 'group')
            ->where('link_session_id', '!=', $session->id)
            ->where('expires_at', '>', now())
            ->where(fn (Builder $q) => $q
                ->where('user_id', $session->user_id)
                ->orWhereIn('group_id', $this->groups->ofSession($session)->modelKeys()));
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

    /** "git@github.com:Acme/Shop.git" and "acme/shop" become "acme/shop"; a folder on disk gives only its name. */
    private function normalizeRepo(string $repo): string
    {
        $repo = preg_replace('/\.git$/', '', rtrim(mb_strtolower(trim(str_replace('\\', '/', $repo))), '/'));

        if (preg_match('#^(/|~|\.|[a-z]:/)#', $repo)) {
            return basename($repo);
        }

        // Drops the host of an address together with any credentials in it
        $repo = preg_replace(['#^[a-z+]+://[^/]*/#', '#^[^/]*@[^/:]*:#'], '', $repo);

        return implode('/', array_slice(array_values(array_filter(explode('/', $repo), fn ($part) => $part !== '')), -2));
    }

    /** "shop" may be any shop, but "acme/shop" and "other/shop" are different. */
    private function sameRepo(string $a, string $b): bool
    {
        return $a === $b || (basename($a) === basename($b) && ! (str_contains($a, '/') && str_contains($b, '/')));
    }
}
