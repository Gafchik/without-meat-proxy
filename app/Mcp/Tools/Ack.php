<?php

namespace App\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('ack')]
#[Description('Отмечает сообщения обработанными, когда отвечать не нужно. Пока сообщение не отмечено, оно придёт снова при следующем подключении.')]
class Ack extends NomeatTool
{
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
            'message_ids' => $schema->array()->items($schema->integer())->description('Номера сообщений.')->required(),
        ];
    }
}
