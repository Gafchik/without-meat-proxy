<?php

namespace App\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('inbox')]
#[Description('Shows messages this session has not handled yet. They normally arrive on their own; call this when your user asks or when you may have missed something.')]
class Inbox extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $request->validate(['all' => ['nullable', 'boolean']]);

        return ['messages' => $this->mailbox->inbox($this->session($request), (bool) $request->get('all', false))->map($this->present(...))];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'all' => $schema->boolean()->description('true: across all sessions of your user.'),
        ];
    }
}
