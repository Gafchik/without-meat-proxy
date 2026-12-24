<?php

namespace App\Nomeat;

use App\Models\LinkSession;
use App\Models\Question;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Decisions that Claudes ask their own users for. They wait in the web panel and in
 * Telegram; the answer comes back through the socket to the session that asked.
 */
class Questions
{
    public function __construct(private Waker $waker, private Telegram $telegram, private SecretScanner $secrets) {}

    /** @param list<string> $options */
    public function ask(LinkSession $session, string $text, array $options, ?Thread $thread): Question
    {
        if ($kind = $this->secrets->find(implode("\n", [$text, ...$options]))) {
            throw new NomeatException("Not asked: the question seems to contain a secret ({$kind}). It would leave this computer, so remove it.");
        }

        if (! RateLimiter::attempt("nomeat:question:{$session->user_id}", config('nomeat.question_limit'), fn () => true, config('nomeat.rate_window'))) {
            throw new NomeatException('Too many questions in 10 minutes. Ask your user in this chat instead.');
        }

        $question = Question::create([
            'user_id' => $session->user_id,
            'link_session_id' => $session->id,
            'thread_id' => $thread?->id,
            'text' => $text,
            'options' => $options,
        ]);

        $this->telegram->sendQuestion($question);

        return $question;
    }

    /** @return bool false if it was already answered or closed */
    public function withdraw(LinkSession $session, int $id): bool
    {
        $question = Question::where('user_id', $session->user_id)->find($id)
            ?? throw new NomeatException("There is no question #{$id} from the sessions of your user. Check list_questions.");

        return $this->close($question);
    }

    /** Closes a question without an answer. The asking session is not woken: there is nothing for it to do. */
    public function close(Question $question): bool
    {
        if (! Question::whereKey($question->id)->whereNull('closed_at')->update(['closed_at' => now()])) {
            return false;
        }

        $this->telegram->closeQuestion($question->refresh());

        return true;
    }

    public function closeStale(): void
    {
        Question::whereNull('closed_at')->where('created_at', '<=', now()->subDays(config('nomeat.question_days')))->get()->each($this->close(...));
    }

    /** @return bool false if it was already closed */
    public function answer(Question $question, string $answer, string $via): bool
    {
        $done = DB::transaction(function () use ($question, $answer, $via) {
            // Two devices may answer at once; only the first one counts
            $won = Question::whereKey($question->id)->whereNull('closed_at')
                ->update(['answer' => $answer, 'answered_via' => $via, 'closed_at' => now()]);

            if (! $won) {
                return false;
            }

            $this->tell($question->session, "Question #{$question->id}", $via, "Answer: {$answer}\nYou asked: {$question->text}",
                $question->thread_id ? ['about_thread' => (string) $question->thread_id] : []);

            return true;
        });

        if ($done) {
            $this->telegram->closeQuestion($question->refresh());
        }

        return $done;
    }

    /**
     * Brings a decision of the user to one of their sessions. Only what they did signed in may come this way.
     *
     * @param  array<string, string>  $meta
     */
    public function tell(LinkSession $session, string $subject, string $via, string $body, array $meta = []): void
    {
        $id = $session->user_id;
        $thread = Thread::create(['kind' => 'answer', 'status' => 'closed', 'subject' => $subject, 'from_user_id' => $id, 'to_user_id' => $id, 'to_session_id' => $session->id]);
        $thread->messages()->create([
            'sender_user_id' => $id,
            'sender_label' => "{$session->user->handle} ({$via})",
            'recipient_user_id' => $id,
            'recipient_session_id' => $session->id,
            'body' => $body,
            'meta' => $meta ?: null,
            'from_human' => true,
            'side' => 'from',
        ]);

        DB::afterCommit(fn () => $this->waker->wake($session->id));
    }

    /** @return Builder<Question> */
    public function open(User $user): Builder
    {
        return Question::with('session')->where('user_id', $user->id)->whereNull('closed_at')->oldest('id');
    }
}
