<?php

namespace App\Mcp\Tools;

use App\Models\LinkSession;
use App\Models\Outgoing;
use App\Models\Thread;
use App\Models\User;
use App\Nomeat\Fridge;
use App\Nomeat\NomeatException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('hand_off_task')]
#[Description('Hands unfinished work to another person or another session of your user, so that they can continue from the same point. Call it only when your user asks to hand a task over. Gather the facts from this conversation and git, not from memory. The recipient sees only what you write here and what is pushed: check git status, and if work is uncommitted or unpushed, ask your user whether to push the branch or to attach a patch (git diff > file, then attach_file). Never commit or push without their consent. Write in the language your user uses.')]
class HandOffTask extends NomeatTool
{
    protected bool $sends = true;

    protected bool $limited = true;

    private const SECTIONS = [
        'goal' => 'Goal',
        'done' => 'Done',
        'remaining' => 'Remaining',
        'stuck' => 'Stuck on',
        'tried' => 'Tried, did not work',
        'how_to_check' => 'How to check',
    ];

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'to' => ['required', 'string', 'max:90'],
            'group' => ['nullable', 'string', 'max:40'],
            'title' => ['required', 'string', 'max:200'],
            'goal' => ['required', 'string'],
            'done' => ['required', 'string'],
            'remaining' => ['required', 'string'],
            'stuck' => ['nullable', 'string'],
            'tried' => ['nullable', 'string'],
            'how_to_check' => ['nullable', 'string'],
            'files' => ['nullable', 'array', 'max:'.config('nomeat.max_files')],
            'files.*' => ['string', 'max:26'],
            'files_approved' => ['nullable', 'boolean'],
            'from_human' => ['nullable', 'boolean'],
            'later' => ['nullable', 'boolean'],
            'ticket' => ['nullable', 'string', 'max:300', 'not_regex:/[\r\n]/'],
        ]);
        $later = $data['later'] ?? false;
        $ticket = trim($data['ticket'] ?? '');
        $session = $this->session($request);

        if ($later && $ticket === '') {
            throw new NomeatException('Not put into the fridge: give ticket, the name by which this context is found later. A ticket id or a link to it (MD-123); if there is none, a short name of the feature.');
        }

        if ($later && $entry = $this->existing($ticket, $data['to'], $data['group'] ?? null, $user, $session)) {
            throw new NomeatException("Your user already has an entry about this ticket there: thread {$entry->id}. Add only what is new or has changed, with reply in that thread (if another chat holds it, first move_thread with to=your own session).");
        }

        $sections = array_filter(array_intersect_key($data, self::SECTIONS), fn ($text) => $text !== null && trim($text) !== '');
        $body = implode("\n\n", array_map(fn ($key, $text) => self::SECTIONS[$key].":\n".trim($text), array_keys($sections), $sections));

        $message = $this->mailbox->send($session, $data['to'], $body, $data['title'], array_filter(['ticket' => $ticket, ...$this->codeRefs($request)]), $data['from_human'] ?? false, $data['files'] ?? [], 'task', $data['group'] ?? null, filesApproved: $data['files_approved'] ?? false, later: $later);

        if ($message instanceof Outgoing) {
            return $this->held($message);
        }

        return [
            'thread_id' => $message->thread_id,
            'group' => $message->thread->group?->name,
            'message_id' => $message->id,
            'status' => $later && $message->held_at === null ? 'Put into the fridge of the recipient. Their chat mentions it once and nobody is asked to start now. list_tasks shows when it is taken and finished; when something changes, add it with reply in this thread. Only your user and the recipient see it.' : ($message->recipient_session_id || $message->held_at !== null ? $this->delivery($message, 'Sent. The recipient will accept or decline in this thread.') : 'Saved. A chat of the recipient gets the task as soon as one that fits is open.'),
        ];
    }

    private function existing(string $ticket, string $to, ?string $group, User $user, LinkSession $session): ?Thread
    {
        return app(Fridge::class)->about($ticket, $user, false, $session)->first(fn (Thread $entry) => User::find($entry->to_user_id)?->handle === mb_strtolower(trim(explode('/', $to)[0]))
            && ($group === null || $entry->group?->name === mb_strtolower(trim($group))));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'to' => $schema->string()->description('Recipient, same as in send_message.')->required(),
            'later' => $schema->boolean()->description('true: this is context for later, put it into the fridge of the recipient («положи Максу в холодильник», «пусть возьмёт, когда освободится»). Needs ticket. They are not interrupted, the context is kept, and any of their chats in the group takes it when they have time. Use it whenever your user does not need it done right now or it is not known when the other one gets to it. The sender may be away by then, so write everything that is needed to do it without asking: contracts, addresses, examples of requests and responses, decisions made and why. To put a task aside for your own user, use their handle as the recipient.'),
            'ticket' => $schema->string()->description('Ticket id or a link to it (MD-123), or a short name if there is no ticket. Required with later=true. If your user has not named one, look at the branch and this conversation, and ask them only if there is nothing. Later it is found by this: «дополни MD-123 в холодильнике Макса».'),
            'title' => $schema->string()->description('The task in a few words.')->required(),
            'goal' => $schema->string()->description('What should work in the end and why it is needed.')->required(),
            'done' => $schema->string()->description('What is finished and how it was verified. Say so if it was not verified.')->required(),
            'remaining' => $schema->string()->description('What is left, as concrete steps in order.')->required(),
            'stuck' => $schema->string()->description('What is blocking, with exact error text.'),
            'tried' => $schema->string()->description('What was tried and why it did not work, so nobody repeats it.'),
            'how_to_check' => $schema->string()->description('Commands or steps that show the task is done.'),
            'group' => $this->groupField($schema),
            ...$this->metaFields($schema),
            'files' => $schema->array()->items($schema->string())->description('file_id of files uploaded with attach_file, e.g. a patch with uncommitted work.'),
            'files_approved' => $this->filesApprovedField($schema),
            'from_human' => $this->humanField($schema),
        ];
    }
}
