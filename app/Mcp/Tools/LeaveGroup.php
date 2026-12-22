<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Groups;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('leave_group')]
#[Description('Takes a session out of a group: its people no longer see the session or start new threads with it. Threads it already takes part in stay with it. Call it only when your user asks.')]
class LeaveGroup extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'group' => ['required', 'string', 'max:40'],
            'everywhere' => ['nullable', 'boolean'],
        ]);
        $session = $this->session($request);
        $groups = app(Groups::class);
        $group = $groups->leave($session, $data['group'], $data['everywhere'] ?? false);

        return [
            'left' => $group->name,
            'session_groups' => $groups->ofSession($session)->pluck('name'),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'group' => $schema->string()->description('Name of the group.')->required(),
            'everywhere' => $schema->boolean()->description('true: your user leaves the group completely, with all sessions, and needs the password to return. Only if they said so.'),
        ];
    }
}
