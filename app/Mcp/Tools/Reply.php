<?php

namespace App\Mcp\Tools;

use App\Models\Outgoing;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('reply')]
#[Description('Replies in an existing thread and marks its incoming messages as read. Write in the language of the latest message from the other side. You may send clarifying questions and findings on your own. Promises, decisions and consent to changes only after your user answers, with from_human=true. Do not reply out of politeness: "thanks" and "got it" are not needed, use ack.')]
class Reply extends NomeatTool
{
    protected bool $sends = true;

    protected bool $limited = true;

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'thread_id' => ['required', 'integer'],
            'text' => ['required', 'string', 'max:'.config('nomeat.max_body')],
            'status' => ['nullable', Rule::in(Thread::STATUSES)],
            'files' => ['nullable', 'array', 'max:'.config('nomeat.max_files')],
            'files.*' => ['string', 'max:26'],
            'files_approved' => ['nullable', 'boolean'],
            'from_human' => ['nullable', 'boolean'],
        ]);

        $message = $this->mailbox->reply($this->session($request), $data['thread_id'], $data['text'], $this->codeRefs($request), $data['status'] ?? null, $data['from_human'] ?? false, $data['files'] ?? [], filesApproved: $data['files_approved'] ?? false);

        if ($message instanceof Outgoing) {
            return $this->held($message);
        }

        return ['thread_id' => $message->thread_id, 'message_id' => $message->id, 'status' => $this->delivery($message)];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'thread_id' => $schema->integer()->description('Thread id from the incoming message.')->required(),
            'text' => $schema->string()->description('Reply text, up to 8000 characters.')->required(),
            'status' => $schema->string()->enum(Thread::STATUSES)->description('New thread status, if it changed.'),
            ...$this->metaFields($schema),
            'files' => $schema->array()->items($schema->string())->description('file_id of files uploaded with attach_file.'),
            'files_approved' => $this->filesApprovedField($schema),
            'from_human' => $this->humanField($schema),
        ];
    }
}
