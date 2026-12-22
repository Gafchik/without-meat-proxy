<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Presence;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('move_thread')]
#[Description('Передаёт тред другой сессии того же хозяина вместе с историей. Та сессия получит сообщение сама, пересказывать не нужно.')]
class MoveThread extends NomeatTool
{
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
            'thread_id' => $schema->integer()->description('Номер треда.')->required(),
            'to' => $schema->string()->description('Имя сессии хозяина, например «api».')->required(),
        ];
    }
}
