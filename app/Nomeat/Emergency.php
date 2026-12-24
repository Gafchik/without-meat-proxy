<?php

namespace App\Nomeat;

use App\Models\User;

/** «Стоп»: one press after which nothing of this person reaches others, whatever their AIs do. */
class Emergency
{
    public function __construct(private Journal $journal) {}

    /** Links to files given out before stop working for good, also after resuming. */
    public function stop(User $user): void
    {
        $user->increment('links_epoch');

        if ($user->stopped_at === null) {
            $user->update(['stopped_at' => now()]);
            $this->journal->add($user, 'stopped');
        }
    }

    /** Only from the panel or Telegram: an AI may stop, but not start again. */
    public function resume(User $user): void
    {
        if ($user->stopped_at !== null) {
            $user->update(['stopped_at' => null]);
            $this->journal->add($user, 'resumed');
        }
    }
}
