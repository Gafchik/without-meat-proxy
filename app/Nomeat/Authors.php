<?php

namespace App\Nomeat;

use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Who wrote a message, for people: "Влад (Claude Opus 5.5)". The model is what the session
 * says about itself, so it is only shown and never decides anything.
 */
class Authors
{
    private const PROGRAMS = ['claude' => 'Claude', 'codex' => 'Codex', 'gemini' => 'Gemini', 'cursor' => 'Cursor'];

    public function __construct(private Signatures $signatures) {}

    /** What a session calls itself, made safe to stand in a message header. */
    public function model(?string $declared): ?string
    {
        // "openai/gpt-6 (high)" becomes "gpt-6"; what is left cannot imitate the rest of a header
        $text = Str::afterLast(Str::before((string) $declared, '('), '/');
        $text = trim(preg_replace('/[^\pL\pN.+-]+/u', ' ', $text), ' .+-');
        $text = trim(mb_substr($text, 0, 40));

        return $text !== '' ? $text : null;
    }

    /** For those who do not name their model: at least the program. */
    public function program(?string $userAgent): ?string
    {
        foreach (self::PROGRAMS as $part => $name) {
            if (stripos((string) $userAgent, $part) !== false) {
                return $name;
            }
        }

        return null;
    }

    /** Null when nomeat itself or the reader's own user wrote it, or the AI is unknown. */
    public function of(Message $message): ?string
    {
        if ($message->sender_model === null) {
            return null;
        }

        $group = $message->thread->group;
        $name = ($group ? $this->signatures->of($message->sender_user_id, $group) : null) ?? User::find($message->sender_user_id)?->name;

        return trim(preg_replace('/[\s()]+/u', ' ', (string) $name))." ({$message->sender_model})";
    }
}
