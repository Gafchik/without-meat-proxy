<?php

namespace App\Nomeat;

use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

/** How much one person may send, whatever number of sessions they open. */
class Limits
{
    public function person(User $from): void
    {
        if (! RateLimiter::attempt("nomeat:send-user:{$from->id}", config('nomeat.rate_limit_person'), fn () => true, config('nomeat.rate_window'))) {
            throw new NomeatException('The sessions of your user have sent too many messages in 10 minutes, sending is paused. Tell your user: they may be stuck in a loop.');
        }
    }

    public function pair(User $from, User $to): void
    {
        if ($from->is($to)) {
            return;
        }

        if (! RateLimiter::attempt("nomeat:send-pair:{$from->id}:{$to->id}", config('nomeat.rate_limit_pair'), fn () => true, config('nomeat.rate_window'))) {
            throw new NomeatException("Too many messages to {$to->handle} in 10 minutes. Wait, and say more in fewer messages.");
        }

        $week = now()->subWeek();
        $answered = Message::where('sender_user_id', $to->id)->where('recipient_user_id', $from->id)->exists();

        // Questions to everyone have a limit of their own, and not everybody has something to say to them
        if (! $answered && Message::withHeld()->where('sender_user_id', $from->id)->where('recipient_user_id', $to->id)->where('created_at', '>', $week)
            ->whereRelation('thread', 'kind', '!=', 'question')->count() >= config('nomeat.before_answer')) {
            throw new NomeatException("{$to->handle} has not answered any of the last ".config('nomeat.before_answer').' messages, so no more can be sent until they do. Tell your user.');
        }
    }

    /** "Taken" tells that a hidden group or a person exists, so names cannot be tried in bulk. */
    public function naming(User $user): void
    {
        if (! RateLimiter::attempt("nomeat:naming:{$user->id}", config('nomeat.names_per_day'), fn () => true, 86400)) {
            throw new NomeatException('Too many names were tried today. Continue tomorrow.');
        }
    }

    public function newSession(User $user): void
    {
        if (! RateLimiter::attempt("nomeat:new-session:{$user->id}", config('nomeat.new_sessions'), fn () => true, 86400)) {
            throw new NomeatException('Too many new sessions in one day. Connect under a name that already exists, or tell your user.');
        }
    }

    /** People who are new here get less until they have been around for a while. */
    public function storage(?User $user): int
    {
        return config($this->isNew($user) ? 'nomeat.max_stored_new' : 'nomeat.max_stored_user');
    }

    public function isNew(?User $user): bool
    {
        return $user === null || $user->created_at?->gt(now()->subDays(config('nomeat.newcomer_days'))) === true;
    }
}
