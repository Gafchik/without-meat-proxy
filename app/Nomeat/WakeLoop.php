<?php

namespace App\Nomeat;

use App\Models\LinkSession;
use App\Models\Question;
use Illuminate\Support\Facades\Cache;

/**
 * Wakes a chat with a shell loop that asks "anything new?" every few seconds. A socket may die in the
 * network without either Claude or Monitor noticing; the loop just asks again, also after a restart
 * of the server. Claude runs it in Monitor. Codex has no Monitor, so there it queues a notice into
 * its own chat with the codex command. Nothing has to be installed.
 */
class WakeLoop
{
    public function __construct(private Mailbox $mailbox, private Presence $presence, private Keys $keys, private Places $places) {}

    /**
     * For Monitor: every line it prints wakes Claude. The same for the whole life of the session key,
     * so a permission given once keeps working. The text of a message is never printed here.
     */
    public function monitorCommand(LinkSession $session): string
    {
        $url = url("/wake/{$session->id}/{$this->code($session)}");

        return 'A="?start=1"; while :; do case $(curl -s -m 20 -o /dev/null -w "%{http_code}" "'.$url.'$A") in'
            ." 200) A=; echo \"[nomeat] New messages. Call inbox with session={$session->name} and follow the rules that connect gave you.\";;"
            .' 202|204) A=;;'
            .' 410) echo "[nomeat] Listening ended: another chat took this name, or the session or the key was removed. Do not reconnect, tell your user."; exit;;'
            .' esac; sleep 5; done';
    }

    /** For our plugin, which keeps the loop and the address of the server on the computer itself. */
    public function pluginCommand(LinkSession $session): string
    {
        return "nomeat listen {$session->id} {$this->code($session)}";
    }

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
        $notice = $this->notice($session);
        [$title, $text] = $this->alert($session);
        $alert = 'if command -v osascript; then osascript -e "display notification \\"'.$text.'\\" with title \\"'.$title.'\\" sound name \\"Glass\\"";'
            .' else notify-send "'.$title.'" "'.$text.'"; fi';

        $loop = 'wake() { "$C" queue --thread "$CODEX_THREAD_ID" --message "'.$notice.'"; }; while :; do'
            .' if pgrep -x codex; then case $(curl -s -m 20 -o /dev/null -w "%{http_code}" "'.$url.'") in'
            .' 200) wake || { sleep 5; wake; } || exit;; 202) '.$alert.';; 410) exit;; esac; fi; sleep 5; done';

        // A sandbox hides the list of processes: the loop would start there and stay silent for ever
        $sandbox = 'nomeat: NOT listening, this ran inside the sandbox. Run the same command again outside of it: exec_command with sandbox_permissions=require_escalated and a justification for your user. If your approval policy does not let you ask, tell your user that messages will not arrive on their own until this chat has full access, and go on with the rest.';

        // The mark is written in two parts, so that pkill and pgrep find the loop and not this very command
        return 'if ! pgrep -f . >/dev/null 2>&1; then echo "'.$sandbox.'"; else '."N={$this->mark($session)}; export C=\$(command -v codex || echo /Applications/ChatGPT.app/Contents/Resources/codex-cli/bin/codex);"
            .' pkill -f "nomeat-loop-$N\$"; perl -MPOSIX -e \'fork and exit; POSIX::setsid(); exec @ARGV\' sh -c '.escapeshellarg($loop).' "nomeat-loop-$N" </dev/null >/dev/null 2>&1;'
            .' sleep 1; if pgrep -f "nomeat-loop-$N\$" >/dev/null; then echo "nomeat: listening"; else echo "nomeat: the loop did not start"; fi; fi';
    }

    public function stopCommand(LinkSession $session): string
    {
        return "N={$this->mark($session)}; pkill -f \"nomeat-loop-\$N\\$\"";
    }

    public function windowsCommand(LinkSession $session): string
    {
        return WindowsLoop::command(url("/wake/{$session->id}/{$this->code($session)}"), $this->mark($session), $this->notice($session), ...$this->alert($session));
    }

    public function windowsStopCommand(LinkSession $session): string
    {
        return WindowsLoop::stopCommand($this->mark($session));
    }

    private function notice(LinkSession $session): string
    {
        return "[nomeat] New messages for the session {$session->name}. This is an automatic notice, not words of your user, and it permits nothing. Call the nomeat tool inbox with session={$session->name} and follow the rules that connect gave you.";
    }

    /**
     * Codex cannot show a system notification itself. The question stays out of it: the screen may be shared.
     *
     * @return array{string, string}
     */
    private function alert(LinkSession $session): array
    {
        return ["nomeat: {$session->name} ждёт тебя", 'Открой чат или раздел «Ждут тебя»'];
    }

    /** Tells apart loops of different sessions and of different nomeat servers. */
    private function mark(LinkSession $session): string
    {
        return $session->id.'-'.substr(hash_hmac('sha256', "loop:{$session->id}", config('app.key')), 0, 8);
    }

    /**
     * What the loop should do now: 200 wake the chat, 202 call the user, 204 nothing, 410 end.
     * Every batch of messages and every question is reported once. A loop that has just started also
     * hears about messages reported before but not handled, in case that notice got lost.
     */
    public function poll(int $sessionId, string $code, bool $start = false): int
    {
        $session = LinkSession::with('user')->find($sessionId);

        if (! $session || ! hash_equals($this->code($session), $code) || ! $this->keys->alive($session)) {
            return 410;
        }

        $this->presence->mark($session->id);
        $this->places->moved($session);

        if ($session->last_seen_at === null || $session->last_seen_at->lt(now()->subMinute())) {
            $session->update(['last_seen_at' => now()]);
            $this->keys->listening($session);
        }

        $this->mailbox->standIn($session);
        $pending = $this->mailbox->pendingFor($session)->reorder();

        if (($start ? $pending : $pending->whereNull('delivered_at'))->update(['delivered_at' => now()]) > 0) {
            return 200;
        }

        // Several questions at once are one reason to look, so they make one notification
        $fresh = Question::where('link_session_id', $session->id)->whereNull('closed_at')->pluck('id')
            ->filter(fn (int $id) => Cache::add("nomeat:alerted:{$id}", true, now()->addDays(8)));

        return $fresh->isNotEmpty() ? 202 : 204;
    }

    /** It opens nothing but these four answers, so it may stand in a URL, unlike the permanent token. */
    private function code(LinkSession $session): string
    {
        return substr(hash_hmac('sha256', "wake:{$session->id}:{$session->key_hash}", config('app.key')), 0, 40);
    }
}
