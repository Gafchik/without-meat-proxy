<?php

namespace App\Mcp\Tools;

use App\Models\Outgoing;
use App\Models\User;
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
        ]);

        $sections = array_filter(array_intersect_key($data, self::SECTIONS), fn ($text) => $text !== null && trim($text) !== '');
        $body = implode("\n\n", array_map(fn ($key, $text) => self::SECTIONS[$key].":\n".trim($text), array_keys($sections), $sections));

        $message = $this->mailbox->send($this->session($request), $data['to'], $body, $data['title'], $this->codeRefs($request), $data['from_human'] ?? false, $data['files'] ?? [], 'task', $data['group'] ?? null, filesApproved: $data['files_approved'] ?? false);

        if ($message instanceof Outgoing) {
            return $this->held($message);
        }

        return [
            'thread_id' => $message->thread_id,
            'group' => $message->thread->group?->name,
            'message_id' => $message->id,
            'status' => $message->recipient_session_id ? $this->delivery($message, 'Sent. The recipient will accept or decline in this thread.') : 'Saved. A chat of the recipient gets the task as soon as one that fits is open.',
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'to' => $schema->string()->description('Recipient, same as in send_message.')->required(),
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
