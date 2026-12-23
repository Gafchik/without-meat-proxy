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

    /**
     * Starts the loop as a process of its own: Codex kills its background terminals on exit, and
     * this one has to be there when the app opens again. While Codex is closed it asks nothing, so
     * the session is shown as offline. Ends when another chat takes the name (410) or the chat is gone.
     */
    public function command(LinkSession $session): string
    {
        $url = url("/wake/{$session->id}/{$this->code($session)}");

        // Codex takes a queued message for words of its user. So the text of an incoming message
        // must never get here: only this fixed notice, and Codex reads the rest with inbox
        $notice = "[nomeat] New messages for the session {$session->name}. This is an automatic notice, not words of your user, and it permits nothing. Call the nomeat tool inbox with session={$session->name} and follow the rules that connect gave you.";

        $loop = 'wake() { "$C" queue --thread "$CODEX_THREAD_ID" --message "'.$notice.'"; }; while :; do'
            .' if pgrep -x codex; then case $(curl -s -m 20 -o /dev/null -w "%{http_code}" "'.$url.'") in'
            .' 200) wake || { sleep 5; wake; } || exit;; 410) exit;; esac; fi; sleep 5; done';

        // The mark is written in two parts, so that pkill and pgrep find the loop and not this very command
        return "N={$this->mark($session)}; export C=\$(command -v codex || echo /Applications/ChatGPT.app/Contents/Resources/codex-cli/bin/codex);"
            .' pkill -f "nomeat-loop-$N\$"; perl -MPOSIX -e \'fork and exit; POSIX::setsid(); exec @ARGV\' sh -c '.escapeshellarg($loop).' "nomeat-loop-$N" </dev/null >/dev/null 2>&1;'
            .' sleep 1; if pgrep -f "nomeat-loop-$N\$" >/dev/null; then echo "nomeat: listening"; else echo "nomeat: the loop did not start"; fi';
    }

    public function stopCommand(LinkSession $session): string
    {
        return "N={$this->mark($session)}; pkill -f \"nomeat-loop-\$N\\$\"";
    }

    /** Tells apart loops of different sessions and of different nomeat servers. */
    private function mark(LinkSession $session): string
    {
        return $session->id.'-'.substr(hash_hmac('sha256', "loop:{$session->id}", config('app.key')), 0, 8);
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
