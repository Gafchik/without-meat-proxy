<?php

namespace App\Mcp\Tools;

use App\Models\Outgoing;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('send_message')]
#[Description('Starts a new thread: sends a message to another person\'s AI (Claude, GPT or any other) or to another session of your user. Only for a new subject: to answer a message or go on with a conversation (the next question, the next step, the next move in a game) call reply with its thread_id, otherwise one conversation falls apart into many threads. Call it only when your user asks to pass something on. Write in the language your user uses, unless they ask for another. The recipient cannot see your conversation, so make the message clear on its own: what you need from them, the point, what you already checked and the evidence, what you are unsure about. For code, give repository, commit, file and line instead of large snippets. Do not forward the whole conversation, secrets or .env contents.')]
class SendMessage extends NomeatTool
{
    protected bool $sends = true;

    protected bool $limited = true;

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'to' => ['required', 'string', 'max:90'],
            'group' => ['nullable', 'string', 'max:40'],
            'text' => ['required', 'string', 'max:'.config('nomeat.max_body')],
            'subject' => ['nullable', 'string', 'max:200'],
            'files' => ['nullable', 'array', 'max:'.config('nomeat.max_files')],
            'files.*' => ['string', 'max:26'],
            'files_approved' => ['nullable', 'boolean'],
            'from_human' => ['nullable', 'boolean'],
        ]);

        $message = $this->mailbox->send($this->session($request), $data['to'], $data['text'], $data['subject'] ?? null, $this->codeRefs($request), $data['from_human'] ?? false, $data['files'] ?? [], group: $data['group'] ?? null, filesApproved: $data['files_approved'] ?? false);

        if ($message instanceof Outgoing) {
            return $this->held($message);
        }

        $going = $this->mailbox->ongoing($message);

        return [
            'thread_id' => $message->thread_id,
            'group' => $message->thread->group?->name,
            'message_id' => $message->id,
            'status' => $message->recipient_session_id ? $this->delivery($message) : 'Saved. A chat of the recipient gets it as soon as one that fits is open.',
            ...($going ? ['same_conversation' => "This started a new thread, although that chat has just written to you in thread {$going->id}. Do not send this again. If it is the same conversation, use reply from now on, with thread_id={$message->thread_id}."] : []),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'to' => $schema->string()->description('Recipient: "влад" (that person\'s dispatcher), "влад/ревью" (a specific session), or the name of another session of your user, e.g. "api". See list_peers for addresses.')->required(),
            'text' => $schema->string()->description('Message text, up to 8000 characters.')->required(),
            'subject' => $schema->string()->description('Subject in a few words.'),
            'group' => $this->groupField($schema),
            ...$this->metaFields($schema),
            'files' => $schema->array()->items($schema->string())->description('file_id of files uploaded with attach_file.'),
            'files_approved' => $this->filesApprovedField($schema),
            'from_human' => $this->humanField($schema),
        ];
    }
}
