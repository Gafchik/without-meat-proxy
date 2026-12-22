<?php

namespace App\Nomeat;

use App\Models\LinkSession;
use App\Models\Message;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/** All the rules live here; MCP tools and the socket server only call into it. */
class Mailbox
{
    public function __construct(
        private Presence $presence,
        private Tickets $tickets,
        private Waker $waker,
        private SecretScanner $secrets,
        private Files $files,
    ) {}

    /** @return array{session: LinkSession, key: string, url: string, pending: int} */
    public function connect(User $user, string $name, ?string $about, ?bool $public, ?string $key, bool $takeover): array
    {
        $name = $this->normalizeName($name);

        [$session, $key] = DB::transaction(function () use ($user, $name, $about, $public, $key, $takeover) {
            $session = LinkSession::where('user_id', $user->id)->where('name', $name)->lockForUpdate()->first();
            $sameChat = $session && $key !== null && hash_equals($session->key_hash, hash('sha256', $key));

            if ($session && ! $sameChat && ! $takeover && $this->presence->online($session)) {
                throw new NomeatException("The name \"{$name}\" is taken by another open session. Ask your user for a different name. If they say to take this one over, retry with takeover=true.");
            }

            if (! $sameChat) {
                $key = Str::random(32);
            }

            $session ??= new LinkSession(['user_id' => $user->id, 'name' => $name]);
            $session->key_hash = hash('sha256', $key);
            $session->about = $about ?? $session->about;
            $session->is_public = $public ?? $session->is_public ?? false;
            $session->save();

            return [$session, $key];
        });

        if ($session->isDispatcher()) {
            $this->adoptUnclaimed($session);
        }

        return [
            'session' => $session,
            'key' => $key,
            'url' => rtrim(config('nomeat.ws_url'), '/').'/listen/'.$this->tickets->issue($session->id),
            'pending' => $this->pendingFor($session)->count(),
        ];
    }

    public function ownSession(User $user, string $name): LinkSession
    {
        return LinkSession::where('user_id', $user->id)->where('name', $this->normalizeName($name))->first()
            ?? throw new NomeatException("There is no session \"{$name}\". Call connect first.");
    }

    public function send(LinkSession $from, string $to, string $body, ?string $subject, array $meta, bool $fromHuman, array $files = [], string $kind = 'message'): Message
    {
        [$user, $session] = $this->resolveAddress($from->user, $to);

        if ($session?->is($from)) {
            throw new NomeatException('A session cannot write to itself.');
        }

        if (mb_strlen($body) > config('nomeat.max_body')) {
            throw new NomeatException('The text is longer than '.config('nomeat.max_body').' characters in total. Shorten it or attach the details as a file.');
        }

        $this->guardContent($from, $body, $subject, $meta);

        $message = DB::transaction(function () use ($from, $user, $session, $body, $subject, $meta, $fromHuman, $files, $kind) {
            $thread = Thread::create([
                'kind' => $kind,
                'subject' => $subject,
                'from_user_id' => $from->user_id,
                'from_session_id' => $from->id,
                'to_user_id' => $user->id,
                'to_session_id' => $session?->id,
                'auto_streak' => $fromHuman ? 0 : 1,
            ]);

            return $this->append($thread, 'from', $from, $user->id, $session?->id, $body, $meta, $fromHuman, $files);
        });

        $this->waker->wake($message->recipient_session_id);

        return $message;
    }

    public function reply(LinkSession $from, int $threadId, string $body, array $meta, ?string $status, bool $fromHuman, array $files = []): Message
    {
        $this->thread($from->user, $threadId);
        $this->guardContent($from, $body, null, $meta);

        $message = DB::transaction(function () use ($from, $threadId, $body, $meta, $status, $fromHuman, $files) {
            $thread = Thread::lockForUpdate()->findOrFail($threadId);
            $side = $this->requireSide($thread, $from);

            if ($thread->kind === 'poll') {
                throw new NomeatException('This thread only collects answers. To talk to one of the people, reply in their own thread; its id is next to their answer.');
            }

            if (! $fromHuman && $thread->status === 'waiting_human') {
                throw new NomeatException('The thread is waiting for a human decision. Do not reply on your own: wait for your user and send their decision with from_human=true.');
            }

            if (! $fromHuman && $thread->auto_streak >= config('nomeat.max_auto_streak')) {
                throw new NomeatException("The thread has {$thread->auto_streak} messages in a row without a human, so it is paused. Briefly tell your user what it is about and ask what to answer. Then send it with from_human=true.");
            }

            $thread->auto_streak = $fromHuman ? 0 : $thread->auto_streak + 1;

            // Only the human who was asked can lift the pause
            if ($fromHuman && $thread->status === 'waiting_human' && $thread->waiting_user_id === $from->user_id) {
                $thread->fill(['status' => 'open', 'waiting_user_id' => null]);
            }

            if ($status !== null) {
                $this->applyStatus($thread, $from, $status, $fromHuman);
            }

            $thread->save();

            $other = $side === 'from' ? 'to' : 'from';

            // Answering a thread means its earlier messages have been handled
            $thread->messages()->where('recipient_session_id', $from->id)->whereNull('acked_at')->update(['acked_at' => now()]);

            $message = $this->append($thread, $side, $from, $thread->{"{$other}_user_id"}, $thread->{"{$other}_session_id"}, $body, $meta, $fromHuman, $files);

            if ($side === 'to' && $thread->poll_thread_id !== null) {
                $this->collectAnswer($thread->poll_thread_id, $message);
            }

            return $message;
        });

        $this->waker->wake($message->recipient_session_id);

        return $message;
    }

    /**
     * Asks everyone the same question. Answers are held back and delivered as one
     * message, so the asker is woken once and not once per recipient.
     */
    public function ask(LinkSession $from, string $question, ?string $subject, array $meta, bool $people, int $minutes, bool $fromHuman): Thread
    {
        $targets = $people ? $this->everyoneElse($from) : $this->otherOnlineSessions($from);

        if ($targets->isEmpty()) {
            throw new NomeatException($people
                ? 'There are no other people on this server yet. To ask the other sessions of your user, use audience=my_sessions.'
                : 'Your user has no other sessions online, apart from the dispatcher.');
        }

        $this->guardContent($from, $question, $subject, $meta);

        if (! RateLimiter::attempt("nomeat:ask:{$from->user_id}", config('nomeat.poll_limit'), fn () => true, config('nomeat.rate_window'))) {
            throw new NomeatException('Too many questions to everyone in 10 minutes. Write to a specific person instead.');
        }

        return DB::transaction(function () use ($from, $question, $subject, $meta, $minutes, $fromHuman, $targets) {
            $poll = Thread::create([
                'kind' => 'poll',
                'status' => 'open',
                'subject' => $subject,
                'from_user_id' => $from->user_id,
                'to_user_id' => $from->user_id,
                'to_session_id' => $from->id,
                'closes_at' => now()->addMinutes($minutes),
            ]);

            foreach ($targets as [$userId, $sessionId]) {
                $thread = Thread::create([
                    'kind' => 'question',
                    'poll_thread_id' => $poll->id,
                    'subject' => $subject,
                    'from_user_id' => $from->user_id,
                    'from_session_id' => $from->id,
                    'to_user_id' => $userId,
                    'to_session_id' => $sessionId,
                    'auto_streak' => $fromHuman ? 0 : 1,
                ]);
                $this->append($thread, 'from', $from, $userId, $sessionId, $question, $meta, $fromHuman, []);
                DB::afterCommit(fn () => $this->waker->wake($sessionId));
            }

            return $poll;
        });
    }

    public function closeDuePolls(): void
    {
        $due = Thread::where('kind', 'poll')->where('status', 'open')->where('closes_at', '<=', now())->pluck('id');

        foreach ($due as $id) {
            DB::transaction(fn () => $this->closePoll(Thread::lockForUpdate()->findOrFail($id)));
        }
    }

    public function setStatus(LinkSession $session, int $threadId, string $status, bool $fromHuman): Thread
    {
        $this->thread($session->user, $threadId);

        return DB::transaction(function () use ($session, $threadId, $status, $fromHuman) {
            $thread = Thread::lockForUpdate()->findOrFail($threadId);
            $this->requireSide($thread, $session);

            if ($thread->kind === 'poll') {
                if ($status !== 'closed') {
                    throw new NomeatException('A question to everyone can only be closed: status=closed collects the answers received so far.');
                }

                $this->closePoll($thread);

                return $thread;
            }

            $this->applyStatus($thread, $session, $status, $fromHuman);
            $thread->save();

            return $thread;
        });
    }

    /** Hands the caller's side of a thread to another session of the same person. */
    public function move(LinkSession $by, int $threadId, string $to): LinkSession
    {
        $this->thread($by->user, $threadId);
        $target = $this->ownSession($by->user, Str::after($to, '/'));

        DB::transaction(function () use ($by, $threadId, $target) {
            $thread = Thread::lockForUpdate()->findOrFail($threadId);

            // A sibling session may also move a thread, e.g. when the one holding it is gone
            $side = $thread->sideOf($by) ?? ($thread->to_user_id === $by->user_id ? 'to' : 'from');
            $other = $side === 'from' ? 'to' : 'from';

            if ($thread->{"{$other}_session_id"} === $target->id) {
                throw new NomeatException("Session \"{$target->name}\" is already on the other side of this thread.");
            }

            $previous = $thread->{"{$side}_session_id"};

            if ($previous === $target->id) {
                throw new NomeatException("Session \"{$target->name}\" already holds this thread.");
            }

            $thread->update(["{$side}_session_id" => $target->id]);

            $mine = $thread->messages()->where('recipient_user_id', $by->user_id)->where('recipient_session_id', $previous);
            $ids = (clone $mine)->whereNull('acked_at')->pluck('id');

            // If everything was already read, resend the last message so the new session wakes up
            if ($ids->isEmpty()) {
                $ids = (clone $mine)->latest('id')->limit(1)->pluck('id');
            }

            Message::whereKey($ids)->update(['recipient_session_id' => $target->id, 'acked_at' => null, 'delivered_at' => null]);
        });

        $this->waker->wake($target->id);

        return $target;
    }

    public function ack(LinkSession $session, array $messageIds): int
    {
        return Message::whereKey($messageIds)
            ->where('recipient_session_id', $session->id)
            ->whereNull('acked_at')
            ->update(['acked_at' => now()]);
    }

    /** @return Collection<int, Message> */
    public function inbox(LinkSession $session, bool $all): Collection
    {
        return Message::with('thread', 'attachments')
            ->where('recipient_user_id', $session->user_id)
            ->whereNull('acked_at')
            ->unless($all, fn (Builder $q) => $q->where(
                fn (Builder $q) => $q->where('recipient_session_id', $session->id)->orWhereNull('recipient_session_id')
            ))
            ->oldest('id')->limit(50)->get();
    }

    /** @return Collection<int, LinkSession> */
    public function peers(User $viewer): Collection
    {
        return LinkSession::with('user')
            ->where(fn (Builder $q) => $q
                ->where('user_id', $viewer->id)
                ->orWhere('is_public', true)
                ->orWhere('name', config('nomeat.dispatcher')))
            ->orderBy('user_id')->orderBy('name')->get();
    }

    public function thread(User $user, int $id): Thread
    {
        $thread = Thread::find($id);

        // Same answer for "missing" and "not yours", so ids cannot be probed
        return $thread?->involves($user) ? $thread : throw new NomeatException("Thread #{$id} does not exist or is not yours.");
    }

    /** @return Builder<Message> */
    public function pendingFor(LinkSession $session): Builder
    {
        return Message::where('recipient_session_id', $session->id)->whereNull('acked_at')->oldest('id');
    }

    /** @return array{User, ?LinkSession} */
    private function resolveAddress(User $me, string $to): array
    {
        $to = mb_strtolower(trim($to, " \t\n@"));

        if (str_contains($to, '/')) {
            [$handle, $name] = array_map(trim(...), explode('/', $to, 2));
            $user = $handle === '' ? $me : User::where('handle', $handle)->first();
            $session = $user ? $this->findVisible($me, $user, $name) : null;

            return $session ? [$user, $session] : throw new NomeatException("Address \"{$to}\" was not found or is not public. Check list_peers, or write to the person without a session name.");
        }

        $own = LinkSession::where('user_id', $me->id)->where('name', $to)->first();
        $user = User::where('handle', $to)->first();

        if ($own && $user && ! $user->is($me)) {
            throw new NomeatException("\"{$to}\" is both your user's session and a person. Be specific: \"{$me->handle}/{$to}\" or \"{$to}/".config('nomeat.dispatcher').'".');
        }

        if ($own) {
            return [$me, $own];
        }

        if (! $user) {
            throw new NomeatException("Address \"{$to}\" was not found. Check list_peers.");
        }

        // No session name: goes to the dispatcher, or waits until someone picks it up
        return [$user, LinkSession::where('user_id', $user->id)->where('name', config('nomeat.dispatcher'))->first()];
    }

    private function findVisible(User $me, User $owner, string $name): ?LinkSession
    {
        $session = LinkSession::where('user_id', $owner->id)->where('name', $name)->first();

        return $session && ($owner->is($me) || $session->is_public || $session->isDispatcher()) ? $session : null;
    }

    private function append(Thread $thread, string $side, LinkSession $from, int $userId, ?int $sessionId, string $body, array $meta, bool $fromHuman, array $files): Message
    {
        $message = $thread->messages()->create([
            'sender_user_id' => $from->user_id,
            'sender_label' => $from->label(),
            'recipient_user_id' => $userId,
            'recipient_session_id' => $sessionId,
            'body' => $body,
            'meta' => $meta ?: null,
            'from_human' => $fromHuman,
            'side' => $side,
        ]);

        $this->files->attach($message, $files);

        return $message;
    }

    /** @return Collection<int, array{int, ?int}> user id and session id, null when they have no dispatcher */
    private function everyoneElse(LinkSession $from): Collection
    {
        $dispatchers = LinkSession::where('name', config('nomeat.dispatcher'))->pluck('id', 'user_id');

        return User::whereKeyNot($from->user_id)->orderBy('id')->pluck('id')->map(fn (int $id) => [$id, $dispatchers->get($id)]);
    }

    /** @return Collection<int, array{int, int}> */
    private function otherOnlineSessions(LinkSession $from): Collection
    {
        return LinkSession::where('user_id', $from->user_id)->whereKeyNot($from->id)
            ->where('name', '!=', config('nomeat.dispatcher'))->orderBy('id')->get()
            ->filter(fn (LinkSession $s) => $this->presence->online($s))
            ->map(fn (LinkSession $s) => [$s->user_id, $s->id])->values();
    }

    private function collectAnswer(int $pollId, Message $answer): void
    {
        // The lock makes simultaneous answers take turns, so the last one always sees the others
        $poll = Thread::lockForUpdate()->findOrFail($pollId);

        // Late answers are delivered like ordinary messages
        if ($poll->status !== 'open') {
            return;
        }

        $answer->update(['acked_at' => now()]);

        if ($poll->questions()->whereDoesntHave('messages', fn (Builder $q) => $q->where('side', 'to'))->doesntExist()) {
            $this->closePoll($poll);
        }
    }

    /** Expects the poll to be locked. */
    private function closePoll(Thread $poll): void
    {
        if ($poll->status !== 'open') {
            return;
        }

        $answered = [];
        $silent = [];

        foreach ($poll->questions()->orderBy('id')->get() as $thread) {
            $answers = $thread->messages()->where('side', 'to')->orderBy('id')->get();

            if ($answers->isEmpty()) {
                $silent[] = LinkSession::find($thread->to_session_id)?->label() ?? User::find($thread->to_user_id)->handle;

                continue;
            }

            // Quoted line by line, so one person's answer cannot pose as someone else's
            $text = mb_substr($answers->pluck('body')->implode("\n"), 0, 1500);
            $answered[] = "{$answers->last()->sender_label}, thread #{$thread->id}:\n> ".preg_replace('/\R/u', "\n> ", $text);
        }

        $total = count($answered) + count($silent);
        $body = implode("\n\n", array_filter([
            'Answered '.count($answered)." of {$total}.",
            ...$answered,
            $silent ? 'No answer: '.implode(', ', $silent).'.' : null,
        ]));

        $poll->update(['status' => 'closed']);
        $poll->messages()->create([
            'sender_user_id' => $poll->from_user_id,
            'sender_label' => 'nomeat',
            'recipient_user_id' => $poll->to_user_id,
            'recipient_session_id' => $poll->to_session_id,
            'body' => $body,
            'side' => 'from',
        ]);

        DB::afterCommit(fn () => $this->waker->wake($poll->to_session_id));
    }

    private function applyStatus(Thread $thread, LinkSession $by, string $status, bool $fromHuman): void
    {
        if ($thread->status === 'waiting_human' && $status !== 'waiting_human' && ! ($fromHuman && $thread->waiting_user_id === $by->user_id)) {
            throw new NomeatException('The thread is waiting for a decision from the person who was asked. Only they can lift the pause.');
        }

        $thread->status = $status;
        $thread->waiting_user_id = $status === 'waiting_human' ? ($thread->waiting_user_id ?? $by->user_id) : null;
    }

    private function requireSide(Thread $thread, LinkSession $session): string
    {
        return $thread->sideOf($session)
            ?? throw new NomeatException("Thread #{$thread->id} is held by another session. Move it here first: move_thread.");
    }

    private function guardContent(LinkSession $from, string $body, ?string $subject, array $meta): void
    {
        if ($kind = $this->secrets->find(implode("\n", [$body, $subject ?? '', ...array_values($meta)]))) {
            throw new NomeatException("Message not sent: it seems to contain a secret ({$kind}). Remove it and send again.");
        }

        if (! RateLimiter::attempt("nomeat:send:{$from->id}", config('nomeat.rate_limit'), fn () => true, config('nomeat.rate_window'))) {
            throw new NomeatException('Too many messages in 10 minutes, sending is paused. Tell your user: the sessions may be stuck in a loop.');
        }
    }

    private function adoptUnclaimed(LinkSession $dispatcher): void
    {
        DB::transaction(function () use ($dispatcher) {
            $id = $dispatcher->user_id;
            Thread::where('to_user_id', $id)->whereNull('to_session_id')->update(['to_session_id' => $dispatcher->id]);
            Thread::where('from_user_id', $id)->where('kind', '!=', 'poll')->whereNull('from_session_id')->where('to_session_id', '!=', $dispatcher->id)->update(['from_session_id' => $dispatcher->id]);
            Message::where('recipient_user_id', $id)->whereNull('recipient_session_id')->update(['recipient_session_id' => $dispatcher->id]);
        });
    }

    private function normalizeName(string $name): string
    {
        $name = mb_strtolower(trim($name));

        if (preg_match('/^[\pL\pN][\pL\pN _.-]{0,39}$/u', $name) !== 1) {
            throw new NomeatException('Session name: up to 40 characters; letters, digits, space, dot, hyphen or underscore.');
        }

        return $name;
    }
}
