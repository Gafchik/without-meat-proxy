<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Presence;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('move_thread')]
#[Description('Hands a thread, with its history, to another session of the same user. That session receives the message on its own; there is no need to retell it. A thread from a group can only go to a session that is in that group.')]
class MoveThread extends NomeatTool
{
    protected bool $limited = true;

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'thread_id' => ['required', 'integer'],
            'to' => ['required', 'string', 'max:90'],
        ]);
        $target = $this->mailbox->move($this->session($request), $data['thread_id'], $data['to']);

        return [
            'moved_to' => $target->label(),
            'online' => app(Presence::class)->online($target),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'thread_id' => $schema->integer()->description('Thread id.')->required(),
            'to' => $schema->string()->description('Name of your user\'s session, e.g. "api".')->required(),
        ];
    }
}
