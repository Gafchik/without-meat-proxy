<?php

namespace App\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('inbox')]
#[Description('Показывает необработанные сообщения этой сессии. Обычно они приходят сами, вызывай по просьбе хозяина или если мог что-то пропустить.')]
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
            'all' => $schema->boolean()->description('true: по всем сессиям хозяина.'),
        ];
    }
}
