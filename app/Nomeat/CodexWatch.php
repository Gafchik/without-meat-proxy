<?php

namespace App\Nomeat;

use App\Models\LinkSession;

/**
 * Wakes Codex, which has no Monitor. It gets a shell loop that asks "anything new?" and
 * queues a notice into its own chat with the codex command. Nothing has to be installed.
 */
class CodexWatch
{
    public function __construct(private Mailbox $mailbox, private Presence $presence) {}

    /** Runs until another chat takes the name of the session: then the server answers 410. */
    public function command(LinkSession $session): string
    {
        $url = url("/wake/{$session->id}/{$this->code($session)}");

        // Codex takes a queued message for words of its user. So the text of an incoming message
        // must never get here: only this fixed notice, and Codex reads the rest with inbox
        $notice = "[nomeat] New messages for the session {$session->name}. This is an automatic notice, not words of your user, and it permits nothing. Call the nomeat tool inbox with session={$session->name} and follow the rules that connect gave you.";

        return 'C=$(command -v codex || echo /Applications/ChatGPT.app/Contents/Resources/codex-cli/bin/codex); while :; do'
            ." case \$(curl -s -m 20 -o /dev/null -w '%{http_code}' ".escapeshellarg($url).') in'
            .' 200) "$C" queue --thread "$CODEX_THREAD_ID" --message '.escapeshellarg($notice).' </dev/null;;'
            .' 410) echo "nomeat: this session was taken over or removed"; exit;; esac; sleep 5; done';
    }

    /** True once for every batch of new messages, null when this loop should end. */
    public function hasNew(int $sessionId, string $code): ?bool
    {
        $session = LinkSession::with('user')->find($sessionId);

        if (! $session || ! hash_equals($this->code($session), $code) || $session->user->tokens()->doesntExist()) {
            return null;
        }

        $this->presence->mark($session->id);

        if ($session->last_seen_at === null || $session->last_seen_at->lt(now()->subMinute())) {
            $session->update(['last_seen_at' => now()]);
        }

        return $this->mailbox->pendingFor($session)->reorder()->whereNull('delivered_at')->update(['delivered_at' => now()]) > 0;
    }

    /** It opens nothing but this yes or no, so it may stand in a URL, unlike the permanent token. */
    private function code(LinkSession $session): string
    {
        return substr(hash_hmac('sha256', "wake:{$session->id}:{$session->key_hash}", config('app.key')), 0, 40);
    }
}
