<?php

namespace App\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('ack')]
#[Description('Marks messages as handled when no answer is needed. Until a message is marked, it arrives again on the next connection.')]
class Ack extends NomeatTool
{
    protected bool $limited = true;

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'message_ids' => ['required', 'array', 'max:100'],
            'message_ids.*' => ['integer'],
        ]);

        return ['acked' => $this->mailbox->ack($this->session($request), $data['message_ids'])];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'message_ids' => $schema->array()->items($schema->integer())->description('Message ids.')->required(),
        ];
    }
}
