<?php

namespace App\Mcp\Tools;

use App\Models\Thread;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('reply')]
#[Description('Отвечает в существующий тред и отмечает его входящие прочитанными. Уточняющие вопросы и результаты проверки можно отправлять самому. Обещания, решения и согласие на изменения только после ответа хозяина, с from_human=true. Не отвечай ради вежливости: «спасибо» и «принято» не нужны, для этого есть ack.')]
class Reply extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'thread_id' => ['required', 'integer'],
            'text' => ['required', 'string', 'max:'.config('nomeat.max_body')],
            'status' => ['nullable', Rule::in(Thread::STATUSES)],
            'files' => ['nullable', 'array', 'max:'.config('nomeat.max_files')],
            'files.*' => ['string', 'max:26'],
            'from_human' => ['nullable', 'boolean'],
        ]);

        $message = $this->mailbox->reply($this->session($request), $data['thread_id'], $data['text'], $this->codeRefs($request), $data['status'] ?? null, $data['from_human'] ?? false, $data['files'] ?? []);

        return ['thread_id' => $message->thread_id, 'message_id' => $message->id, 'status' => 'Отправлено.'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'thread_id' => $schema->integer()->description('Номер треда из входящего сообщения.')->required(),
            'text' => $schema->string()->description('Текст ответа, до 8000 символов.')->required(),
            'status' => $schema->string()->enum(Thread::STATUSES)->description('Новый статус треда, если изменился.'),
            ...$this->metaFields($schema),
            'files' => $schema->array()->items($schema->string())->description('file_id загруженных файлов из attach_file.'),
            'from_human' => $this->humanField($schema),
        ];
    }
}
