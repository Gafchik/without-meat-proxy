<?php

namespace App\Mcp\Tools;

use App\Models\Thread;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('set_status')]
#[Description('Changes the status of a thread without sending a message. researching: you are looking into it. waiting_human: your user has to answer; the thread is paused and Claudes do not reply in it. confirmed, not_a_bug, fixed, done, closed: the outcome. A thread that waits for your user goes on only after they answered your ask_human with this thread_id. accepted, declined: the answer to a task handoff, after your user decides. To let the other side know the outcome right away, use reply with status.')]
class SetStatus extends NomeatTool
{
    protected bool $limited = true;

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'thread_id' => ['required', 'integer'],
            'status' => ['required', Rule::in(Thread::STATUSES)],
        ]);
        $thread = $this->mailbox->setStatus($this->session($request), $data['thread_id'], $data['status']);

        return ['thread_id' => $thread->id, 'status' => $thread->status];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'thread_id' => $schema->integer()->description('Thread id.')->required(),
            'status' => $schema->string()->enum(Thread::STATUSES)->description('New status.')->required(),
        ];
    }
}
