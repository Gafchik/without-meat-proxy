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
#[Description('Меняет статус треда без отправки сообщения. researching: разбираешься. waiting_human: нужен ответ хозяина, тред встаёт на паузу, и Клоды в нём не отвечают. confirmed, not_a_bug, fixed, closed: итог. Чтобы собеседник сразу узнал итог, используй reply со status.')]
class SetStatus extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'thread_id' => ['required', 'integer'],
            'status' => ['required', Rule::in(Thread::STATUSES)],
            'from_human' => ['nullable', 'boolean'],
        ]);
        $thread = $this->mailbox->setStatus($this->session($request), $data['thread_id'], $data['status'], $data['from_human'] ?? false);

        return ['thread_id' => $thread->id, 'status' => $thread->status];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'thread_id' => $schema->integer()->description('Номер треда.')->required(),
            'status' => $schema->string()->enum(Thread::STATUSES)->description('Новый статус.')->required(),
            'from_human' => $this->humanField($schema),
        ];
    }
}
