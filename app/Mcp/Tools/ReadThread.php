<?php

namespace App\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('read_thread')]
#[Description('Shows the status and messages of a thread, the last 50.')]
class ReadThread extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $request->validate(['thread_id' => ['required', 'integer']]);
        $thread = $this->mailbox->thread($user, $request->get('thread_id'));

        return [
            'thread_id' => $thread->id,
            'subject' => $thread->subject,
            'group' => $thread->group?->name,
            'kind' => $thread->kind,
            'status' => $thread->status,
            'messages' => $thread->messages()->with('attachments')->latest('id')->limit(50)->get()->reverse()->values()->map($this->present(...)),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['thread_id' => $schema->integer()->description('Thread id.')->required()];
    }
}
