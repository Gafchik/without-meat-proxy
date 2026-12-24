<?php

namespace App\Nomeat;

use App\Models\Attachment;
use App\Models\Group;
use App\Models\LinkSession;
use App\Models\Message;
use App\Models\Outgoing;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What does not go out at once. Something odd waits until the AI that wrote it has looked again; with hands_free
 * off, and for people whose messages the user asked to hold, it waits for a button that no tool presses.
 */
class Outbox
{
    /** Why something waits: for the person and for the AI. */
    public const REASONS = [
        'new_person' => ['Этому человеку ты ещё не доверяешь', 'your user has not marked this person as known'],
        'file' => ['Внутри файл', 'files to this person wait for your user'],
        'risky_file' => ['Файл выглядит опасно', 'the file looks risky'],
        'encoded' => ['В тексте закодированный кусок', 'the text has a long encoded piece or invisible characters'],
        'large' => ['Необычно много текста', 'the text is unusually large'],
        'volume' => ['За сутки этому человеку ушло очень много текста', 'this person has received a lot of text today'],
        'pause' => ['Чаты долго переписывались без тебя', 'the thread is paused until your user steps in'],
        'other_groups' => ['Чат видит и другие группы, где этого человека нет', 'this session also sees groups that this person is not in'],
        'key' => ['Ключ этого компьютера пока не открывает эту группу', 'the key of this computer does not open this group yet'],
        'group' => ['Чат уже работает в другой группе', 'this session already works for another group'],
    ];

    /** With hands_free the AI itself may let these through after a second look. The rest is what its user chose to hold. */
    private const SECOND_LOOK = ['encoded', 'large', 'volume', 'risky_file', 'pause'];

    public function __construct(private Contacts $contacts, private Telegram $telegram, private Journal $journal, private Wall $wall) {}

    /**
     * Why a message to another person has to wait. Empty: it may go.
     *
     * @param  list<string>  $fileIds
     * @return list<string>
     */
    public function reasons(LinkSession $session, User $to, string $text, array $fileIds): array
    {
        $from = $session->user;

        if ($from->is($to)) {
            return [];
        }

        $trust = $this->contacts->trust($from, $to);
        $reasons = $this->oddities($text);

        if (mb_strlen($text) + $this->sentToday($from, $to) > config('nomeat.daily_text')) {
            $reasons[] = 'volume';
        }

        if ($trust === Contacts::NEW) {
            $reasons[] = 'new_person';
        }

        // It could be talked into telling here what it has read there
        if ($trust === Contacts::KNOWN && $this->wall->outside($session, $to->groups()->pluck('groups.id')->all())->isNotEmpty()) {
            $reasons[] = 'other_groups';
        }

        if ($fileIds !== [] && $trust !== Contacts::OWN) {
            $reasons[] = 'file';
        }

        if ($fileIds !== [] && Attachment::whereKey($fileIds)->where('user_id', $from->id)->get()->contains(fn (Attachment $file) => array_intersect($file->risks ?? [], Inspection::SERIOUS) !== [])) {
            $reasons[] = 'risky_file';
        }

        return $reasons;
    }

    /** @return list<string> */
    private function oddities(string $text): array
    {
        // Something long without spaces that is not an address or a path, or characters nobody can see
        $encoded = preg_match('#(?<![\w/.:%?=&-])[A-Za-z0-9+/=_-]{'.config('nomeat.encoded_text').',}#', $text) === 1
            || preg_match('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{E0000}-\x{E007F}]{3,}|[\x{202A}-\x{202E}\x{E0000}-\x{E007F}]/u', $text) === 1;

        return array_keys(array_filter(['encoded' => $encoded, 'large' => ! config('nomeat.hands_free') && mb_strlen($text) > config('nomeat.large_text')]));
    }

    private function sentToday(User $from, User $to): int
    {
        return (int) Message::withHeld()->where('sender_user_id', $from->id)->where('recipient_user_id', $to->id)
            ->where('created_at', '>', now()->subDay())->sum(DB::raw('length(body)'));
    }

    /**
     * @param  array<string, mixed>  $payload  arguments of the call, to repeat it after the button
     * @param  list<string>  $reasons
     */
    public function hold(LinkSession $session, string $kind, array $payload, array $reasons, ?User $to = null, ?Group $group = null, ?Thread $thread = null): Outgoing
    {
        $outgoing = DB::transaction(function () use ($session, $kind, $payload, $reasons, $to, $group, $thread) {
            User::lockForUpdate()->find($session->user_id);

            if ($this->open($session->user)->count() >= config('nomeat.max_waiting')) {
                throw new NomeatException('Nothing was sent: '.config('nomeat.max_waiting').' messages already wait for your user on the page «Ждут тебя». Tell them, and wait until they have looked through those.');
            }

            $outgoing = Outgoing::create([
                'user_id' => $session->user_id,
                'link_session_id' => $session->id,
                'kind' => $kind,
                'recipient_user_id' => $to?->id,
                'group_id' => $group?->id,
                'thread_id' => $thread?->id,
                'payload' => $payload,
                'reasons' => array_values(array_unique($reasons)),
            ]);
            app(Files::class)->keepFor($outgoing, $payload['files'] ?? []);

            return $outgoing;
        });

        $this->letsAi($outgoing) || $this->telegram->sendOutgoing($outgoing);

        return $outgoing;
    }

    /** Whether the AI may decide about this itself. */
    public function letsAi(Outgoing $outgoing): bool
    {
        // A person may have changed their mind about the other one since it was stopped
        return config('nomeat.hands_free') && (array_diff($outgoing->reasons, self::SECOND_LOOK) === []
            || ($outgoing->recipient && $this->contacts->trust($outgoing->user, $outgoing->recipient) === Contacts::OWN));
    }

    /** The AI has looked again and stands by it. */
    public function release(LinkSession $session, int $id): Outgoing
    {
        $outgoing = $this->ofSession($session, $id);

        if (! $this->letsAi($outgoing)) {
            throw new NomeatException('Nothing was sent: your user asked to hold this themselves, so only they can let it go, with «Отправить» on the page «Ждут тебя» or in Telegram.');
        }

        if (! $this->approve($outgoing, byAi: true)) {
            throw new NomeatException("Request #{$id} is already closed: it was sent or taken back.");
        }

        return $outgoing;
    }

    private function ofSession(LinkSession $session, int $id): Outgoing
    {
        return Outgoing::where('link_session_id', $session->id)->find($id)
            ?? throw new NomeatException("There is no request #{$id} from this session.");
    }

    /** @return Builder<Outgoing> */
    public function open(User $user): Builder
    {
        return Outgoing::with('session', 'recipient', 'group', 'files')->where('user_id', $user->id)->whereNull('closed_at')->oldest('id');
    }

    /**
     * The person pressed «Отправить». Throws if it cannot be sent any more.
     *
     * @return bool false if it was already decided
     */
    public function approve(Outgoing $outgoing, bool $byAi = false): bool
    {
        $done = DB::transaction(function () use ($outgoing) {
            if (! $this->finish($outgoing, 'allowed')) {
                return false;
            }

            Attachment::where('outgoing_id', $outgoing->id)->update(['outgoing_id' => null]);
            $sent = $this->carryOut($outgoing);
            $outgoing->update(['message_id' => $sent instanceof Message ? $sent->id : null]);

            return true;
        });

        if ($done) {
            // Whoever writes to somebody wants to hear the answer
            if (in_array($outgoing->kind, ['message', 'reply'], true) && $outgoing->recipient && ! $outgoing->recipient->is($outgoing->user)) {
                app(Door::class)->letIn($outgoing->user, $outgoing->recipient);
            }

            $this->journal->add($outgoing->user, match (true) {
                $byAi => 'message_released', $outgoing->kind === 'enter' => 'group_opened', default => 'message_approved'
            }, array_filter([
                'person' => $outgoing->recipient?->handle, 'group' => $outgoing->group?->name, 'session' => $outgoing->session->name,
            ]));
            $this->telegram->closeOutgoing($outgoing);
        }

        return $done;
    }

    /** @return bool false if it was already decided */
    public function refuse(Outgoing $outgoing): bool
    {
        if (! $this->finish($outgoing, 'refused')) {
            return false;
        }

        $this->journal->add($outgoing->user, 'message_refused', array_filter(['person' => $outgoing->recipient?->handle, 'group' => $outgoing->group?->name, 'session' => $outgoing->session->name]));
        $this->telegram->closeOutgoing($outgoing);
        // The chat has to know, or it would go on as if the message had been sent
        app(Questions::class)->tell($outgoing->session, "Request #{$outgoing->id}", 'nomeat', 'Refused: '.$this->subject($outgoing), ['about_request' => (string) $outgoing->id]);

        return true;
    }

    /** The AI itself takes it back; nobody has to be told. */
    public function withdraw(LinkSession $session, int $id): bool
    {
        return $this->close($this->ofSession($session, $id), 'withdrawn');
    }

    public function closeStale(): void
    {
        Outgoing::with('user')->whereNull('closed_at')->where('created_at', '<=', now()->subDays(config('nomeat.question_days')))->get()
            ->each(fn (Outgoing $outgoing) => $this->close($outgoing, 'expired'));
    }

    /** What the request is about, for the AI that made it: only its own words. */
    public function subject(Outgoing $outgoing): string
    {
        return match ($outgoing->kind) {
            'enter' => "session \"{$outgoing->session->name}\" entering the group \"{$outgoing->group?->name}\"",
            'poll' => "your question to everyone in \"{$outgoing->group?->name}\"",
            'reply' => "your reply in thread #{$outgoing->thread_id}",
            default => 'your message to '.($outgoing->recipient?->handle ?? 'somebody who is gone'),
        };
    }

    private function close(Outgoing $outgoing, string $outcome): bool
    {
        if (! $this->finish($outgoing, $outcome)) {
            return false;
        }

        $this->telegram->closeOutgoing($outgoing);

        return true;
    }

    /** Two devices may decide at once; only the first one counts. */
    private function finish(Outgoing $outgoing, string $outcome): bool
    {
        if (! Outgoing::whereKey($outgoing->id)->whereNull('closed_at')->update(['closed_at' => now(), 'outcome' => $outcome])) {
            return false;
        }

        $outgoing->refresh();

        return true;
    }

    private function carryOut(Outgoing $outgoing): Message|Thread|null
    {
        $mailbox = app(Mailbox::class);
        $call = $outgoing->payload;
        $session = $outgoing->session;

        return match ($outgoing->kind) {
            'message' => $mailbox->send($session, $call['to'], $call['body'], $call['subject'], $call['meta'], $call['from_human'], $call['files'], $call['kind'], $outgoing->group?->name, approved: true, later: $call['later'] ?? false),
            'reply' => $mailbox->reply($session, $outgoing->thread_id ?? 0, $call['body'], $call['meta'], $call['status'], $call['from_human'], $call['files'], approved: true),
            'poll' => $mailbox->ask($session, $call['body'], $call['subject'], $call['meta'], true, $call['minutes'], $call['from_human'], $outgoing->group?->name, approved: true),
            'enter' => $this->enter($outgoing),
        };
    }

    private function enter(Outgoing $outgoing): null
    {
        $group = $outgoing->group ?? throw new NomeatException('The group is gone.');
        app(Keys::class)->open($outgoing->session->token_id, $group);
        $outgoing->session->isDispatcher() || app(Groups::class)->letIn($group, $outgoing->session, $outgoing->payload['about'] ?? null);
        app(Questions::class)->tell($outgoing->session, "Request #{$outgoing->id}", 'nomeat', 'Allowed: '.$this->subject($outgoing), ['about_request' => (string) $outgoing->id]);

        return null;
    }
}
