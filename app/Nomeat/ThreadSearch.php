<?php

namespace App\Nomeat;

use App\Models\Group;
use App\Models\LinkSession;
use App\Models\Message;
use App\Models\Thread;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Finds past threads by keywords, on the caller's side of the wall. The more of the words a thread has, the higher it ranks. */
class ThreadSearch
{
    private const MAX_TERMS = 8;

    private const SNIPPET = 300;

    public function __construct(private Wall $wall) {}

    /** @return Collection<int, array{thread: Thread, matched: list<string>, snippet: string}> */
    public function find(LinkSession $session, string $query, int $limit = 10, ?Group $group = null): Collection
    {
        $terms = $this->terms($query);

        if ($terms === []) {
            throw new NomeatException('Give at least one keyword of three or more characters.');
        }

        $matched = [];

        foreach ($terms as $term) {
            $ids = $this->wall->threads(Thread::query(), $session)
                ->when($group, fn (Builder $q) => $q->where('group_id', $group->id))
                ->where(fn (Builder $q) => $q
                    ->where(fn (Builder $q) => $this->matches($q, 'subject', $term))
                    ->orWhereHas('allMessages', fn (Builder $q) => $this->messageMatches($q, $term)))
                ->latest('id')->limit(200)->pluck('id');

            foreach ($ids as $id) {
                $matched[$id][] = $term;
            }
        }

        return Thread::findMany(array_keys($matched))
            ->sortBy([fn ($a, $b) => count($matched[$b->id]) <=> count($matched[$a->id]), fn ($a, $b) => $b->id <=> $a->id])
            ->take($limit)->values()
            ->map(fn (Thread $thread) => [
                'thread' => $thread,
                'matched' => $matched[$thread->id],
                'snippet' => $this->snippet($thread, $matched[$thread->id]),
            ]);
    }

    /** @return list<string> */
    private function terms(string $query): array
    {
        $words = preg_split('/[^\pL\pN_.\/:-]+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY);
        $words = array_filter(array_map(fn ($w) => trim($w, '.:/-'), $words), fn ($w) => mb_strlen($w) >= 3);

        return array_slice(array_values(array_unique($words)), 0, self::MAX_TERMS);
    }

    private function messageMatches(Builder $query, string $term): void
    {
        $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $this->matches($q, 'body', $term))
            ->orWhereRaw($this->isPostgres() ? 'meta::text ilike ?' : 'meta like ?', [$this->like($term)])
            ->orWhereHas('attachments', fn (Builder $q) => $q->whereRaw($this->isPostgres() ? 'name ilike ?' : 'name like ?', [$this->like($term)])));
    }

    private function matches(Builder $query, string $column, string $term): void
    {
        if (! $this->isPostgres()) {
            $query->whereRaw("{$column} like ?", [$this->like($term)]);

            return;
        }

        $query->whereRaw("to_tsvector('russian', {$column}) @@ plainto_tsquery('russian', ?)", [$term]);

        // Identifiers also match in the middle: "OrderService" inside "app/OrderService.php:142"
        if (preg_match('/[a-z0-9_]/', $term)) {
            $query->orWhereRaw("{$column} ilike ?", [$this->like($term)]);
        }
    }

    /** @param list<string> $terms */
    private function snippet(Thread $thread, array $terms): string
    {
        $message = $thread->allMessages()
            ->where(function (Builder $q) use ($terms): void {
                foreach ($terms as $term) {
                    $q->orWhere(fn (Builder $q) => $this->messageMatches($q, $term));
                }
            })->oldest('id')->first() ?? $thread->allMessages()->oldest('id')->first();

        $body = trim(preg_replace('/\s+/u', ' ', $message instanceof Message ? $message->body : ''));
        $positions = array_filter(array_map(fn ($t) => mb_stripos($body, $t), $terms), is_int(...));
        $start = max(0, ($positions === [] ? 0 : min($positions)) - 80);

        return ($start > 0 ? '…' : '').mb_substr($body, $start, self::SNIPPET).(mb_strlen($body) > $start + self::SNIPPET ? '…' : '');
    }

    private function like(string $term): string
    {
        return '%'.addcslashes($term, '%_\\').'%';
    }

    private function isPostgres(): bool
    {
        return DB::getDriverName() === 'pgsql';
    }
}
