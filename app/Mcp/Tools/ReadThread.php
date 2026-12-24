<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Wall;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('read_thread')]
#[Description('Shows the status and messages of a thread, the last 50. Only threads of the groups this session is in, and those it takes part in.')]
class ReadThread extends NomeatTool
{
    protected bool $limited = true;

    protected function run(Request $request, User $user): array
    {
        $request->validate(['thread_id' => ['required', 'integer']]);
        $thread = app(Wall::class)->thread($this->session($request), $request->get('thread_id'));

        return [
            'thread_id' => $thread->id,
            'subject_from_sender' => $thread->subject,
            'group' => $thread->group?->name,
            'kind' => $thread->kind,
            'status' => $thread->status,
            'messages' => $thread->allMessages()->with('attachments')->latest('id')->limit(50)->get()->reverse()->values()->map($this->present(...)),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['session' => $this->sessionField($schema), 'thread_id' => $schema->integer()->description('Thread id.')->required()];
    }
}
