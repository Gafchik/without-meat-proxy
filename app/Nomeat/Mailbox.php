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
                throw new NomeatException("Имя «{$name}» уже занято другой открытой сессией. Спроси у хозяина другое имя. Если он говорит, что это имя надо забрать, повтори с takeover=true.");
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
            ?? throw new NomeatException("Сессии «{$name}» нет. Сначала вызови connect.");
    }

    public function send(LinkSession $from, string $to, string $body, ?string $subject, array $meta, bool $fromHuman, array $files = []): Message
    {
        [$user, $session] = $this->resolveAddress($from->user, $to);

        if ($session?->is($from)) {
            throw new NomeatException('Нельзя написать самому себе в ту же сессию.');
        }

        $this->guardContent($from, $body, $subject, $meta);

        $message = DB::transaction(function () use ($from, $user, $session, $body, $subject, $meta, $fromHuman, $files) {
            $thread = Thread::create([
                'subject' => $subject,
                'from_user_id' => $from->user_id,
                'from_session_id' => $from->id,
                'to_user_id' => $user->id,
                'to_session_id' => $session?->id,
                'auto_streak' => $fromHuman ? 0 : 1,
            ]);

            return $this->append($thread, $from, $user->id, $session?->id, $body, $meta, $fromHuman, $files);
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

            if (! $fromHuman && $thread->status === 'waiting_human') {
                throw new NomeatException('Тред ждёт решения человека. Не отвечай сам: дождись хозяина и отправь его решение с from_human=true.');
            }

            if (! $fromHuman && $thread->auto_streak >= config('nomeat.max_auto_streak')) {
                throw new NomeatException("В треде уже {$thread->auto_streak} сообщений подряд без человека, он на паузе. Коротко расскажи хозяину, о чём речь, и спроси, что ответить. Потом отправь с from_human=true.");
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

            return $this->append($thread, $from, $thread->{"{$other}_user_id"}, $thread->{"{$other}_session_id"}, $body, $meta, $fromHuman, $files);
        });

        $this->waker->wake($message->recipient_session_id);

        return $message;
    }

    public function setStatus(LinkSession $session, int $threadId, string $status, bool $fromHuman): Thread
    {
        $this->thread($session->user, $threadId);

        return DB::transaction(function () use ($session, $threadId, $status, $fromHuman) {
            $thread = Thread::lockForUpdate()->findOrFail($threadId);
            $this->requireSide($thread, $session);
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
                throw new NomeatException("Сессия «{$target->name}» уже участвует в этом треде с другой стороны.");
            }

            $previous = $thread->{"{$side}_session_id"};

            if ($previous === $target->id) {
                throw new NomeatException("Тред уже у сессии «{$target->name}».");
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
        return $thread?->involves($user) ? $thread : throw new NomeatException("Треда #{$id} нет или он не твой.");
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

            return $session ? [$user, $session] : throw new NomeatException("Адрес «{$to}» не найден или закрыт. Посмотри list_peers или напиши человеку без имени сессии.");
        }

        $own = LinkSession::where('user_id', $me->id)->where('name', $to)->first();
        $user = User::where('handle', $to)->first();

        if ($own && $user && ! $user->is($me)) {
            throw new NomeatException("«{$to}» это и твоя сессия, и человек. Уточни: «{$me->handle}/{$to}» или «{$to}/".config('nomeat.dispatcher').'».');
        }

        if ($own) {
            return [$me, $own];
        }

        if (! $user) {
            throw new NomeatException("Адрес «{$to}» не найден. Посмотри list_peers.");
        }

        // No session name: goes to the dispatcher, or waits until someone picks it up
        return [$user, LinkSession::where('user_id', $user->id)->where('name', config('nomeat.dispatcher'))->first()];
    }

    private function findVisible(User $me, User $owner, string $name): ?LinkSession
    {
        $session = LinkSession::where('user_id', $owner->id)->where('name', $name)->first();

        return $session && ($owner->is($me) || $session->is_public || $session->isDispatcher()) ? $session : null;
    }

    private function append(Thread $thread, LinkSession $from, int $userId, ?int $sessionId, string $body, array $meta, bool $fromHuman, array $files): Message
    {
        $message = $thread->messages()->create([
            'sender_user_id' => $from->user_id,
            'sender_label' => $from->label(),
            'recipient_user_id' => $userId,
            'recipient_session_id' => $sessionId,
            'body' => $body,
            'meta' => $meta ?: null,
            'from_human' => $fromHuman,
        ]);

        $this->files->attach($message, $files);

        return $message;
    }

    private function applyStatus(Thread $thread, LinkSession $by, string $status, bool $fromHuman): void
    {
        if ($thread->status === 'waiting_human' && $status !== 'waiting_human' && ! ($fromHuman && $thread->waiting_user_id === $by->user_id)) {
            throw new NomeatException('Тред ждёт решения человека, которого спросили. Снять паузу может только он.');
        }

        $thread->status = $status;
        $thread->waiting_user_id = $status === 'waiting_human' ? ($thread->waiting_user_id ?? $by->user_id) : null;
    }

    private function requireSide(Thread $thread, LinkSession $session): string
    {
        return $thread->sideOf($session)
            ?? throw new NomeatException("Тред #{$thread->id} ведёт другая сессия. Сначала перекинь его сюда: move_thread.");
    }

    private function guardContent(LinkSession $from, string $body, ?string $subject, array $meta): void
    {
        if ($kind = $this->secrets->find(implode("\n", [$body, $subject ?? '', ...array_values($meta)]))) {
            throw new NomeatException("Сообщение не отправлено: похоже, в нём есть секрет ({$kind}). Убери его и отправь снова.");
        }

        if (! RateLimiter::attempt("nomeat:send:{$from->id}", config('nomeat.rate_limit'), fn () => true, config('nomeat.rate_window'))) {
            throw new NomeatException('Слишком много сообщений за 10 минут, отправка на паузе. Скажи об этом хозяину: возможно, сессии зациклились.');
        }
    }

    private function adoptUnclaimed(LinkSession $dispatcher): void
    {
        DB::transaction(function () use ($dispatcher) {
            $id = $dispatcher->user_id;
            Thread::where('to_user_id', $id)->whereNull('to_session_id')->update(['to_session_id' => $dispatcher->id]);
            Thread::where('from_user_id', $id)->whereNull('from_session_id')->where('to_session_id', '!=', $dispatcher->id)->update(['from_session_id' => $dispatcher->id]);
            Message::where('recipient_user_id', $id)->whereNull('recipient_session_id')->update(['recipient_session_id' => $dispatcher->id]);
        });
    }

    private function normalizeName(string $name): string
    {
        $name = mb_strtolower(trim($name));

        if (preg_match('/^[\pL\pN][\pL\pN _.-]{0,39}$/u', $name) !== 1) {
            throw new NomeatException('Имя сессии: до 40 символов, буквы, цифры, пробел, точка, дефис или подчёркивание.');
        }

        return $name;
    }
}
