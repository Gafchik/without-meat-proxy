<?php

namespace App\Nomeat;

use App\Models\Contact;
use App\Models\User;

/** How far a person trusts another one, and whom they do not want to hear. Only the person changes the trust, never an AI. */
class Contacts
{
    /** Text and files wait for the person. With hands_free nobody is that until their user says so. */
    public const NEW = 'new';

    /** Text goes at once unless it looks odd, files wait. */
    public const KNOWN = 'known';

    /** Everything goes at once unless it looks odd. */
    public const OWN = 'own';

    public const LEVELS = [self::NEW, self::KNOWN, self::OWN];

    /** As the panel calls them. */
    public const NAMES = [self::NEW => 'новый', self::KNOWN => 'знакомый', self::OWN => 'свой'];

    public function __construct(private Journal $journal) {}

    public function trust(User $user, User $other): string
    {
        return $this->of($user, $other)->trust ?? config('nomeat.default_trust');
    }

    public function setTrust(User $user, User $other, string $level): void
    {
        Contact::updateOrCreate(['user_id' => $user->id, 'contact_id' => $other->id], ['trust' => $level]);
        $this->journal->add($user, 'trust_changed', ['person' => $other->handle, 'level' => $level]);

        if ($level !== self::NEW) {
            app(Door::class)->letIn($user, $other);
        }
    }

    public function blocked(User $user, User $other): bool
    {
        return $this->of($user, $other)?->blocked_at !== null;
    }

    public function block(User $user, User $other, bool $block): void
    {
        Contact::updateOrCreate(['user_id' => $user->id, 'contact_id' => $other->id], ['blocked_at' => $block ? now() : null]);
        $this->journal->add($user, $block ? 'blocked' : 'unblocked', ['person' => $other->handle]);
    }

    /** Whether the first word of the other one may go straight to the chats of this person. */
    public function hears(User $user, User $other): bool
    {
        return $this->of($user, $other)?->admitted_at !== null || $this->trust($user, $other) !== self::NEW;
    }

    public function admit(User $user, User $other): void
    {
        Contact::updateOrCreate(['user_id' => $user->id, 'contact_id' => $other->id], ['admitted_at' => now()]);
    }

    private function of(User $user, User $other): ?Contact
    {
        return Contact::where('user_id', $user->id)->where('contact_id', $other->id)->first();
    }
}
