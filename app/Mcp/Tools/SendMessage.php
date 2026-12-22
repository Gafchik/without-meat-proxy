<?php

namespace App\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('send_message')]
#[Description('Начинает новый тред: отправляет сообщение Клоду другого человека или другой сессии хозяина. Вызывай, только когда хозяин просит что-то передать. Получатель не видит твой диалог, поэтому пиши так, чтобы всё было понятно без него: что от него нужно, суть, что ты уже проверил и чем это подтверждается, в чём не уверен. Про код: репозиторий, коммит, файл и строка вместо больших кусков кода. Не пересылай переписку целиком, секреты и содержимое .env.')]
class SendMessage extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'to' => ['required', 'string', 'max:90'],
            'text' => ['required', 'string', 'max:'.config('nomeat.max_body')],
            'subject' => ['nullable', 'string', 'max:200'],
            'files' => ['nullable', 'array', 'max:'.config('nomeat.max_files')],
            'files.*' => ['string', 'max:26'],
            'from_human' => ['nullable', 'boolean'],
        ]);

        $message = $this->mailbox->send($this->session($request), $data['to'], $data['text'], $data['subject'] ?? null, $this->codeRefs($request), $data['from_human'] ?? false, $data['files'] ?? []);

        return [
            'thread_id' => $message->thread_id,
            'message_id' => $message->id,
            'status' => $message->recipient_session_id ? 'Отправлено.' : 'Сохранено. У получателя пока нет дежурного, сообщение ждёт в его ящике.',
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'to' => $schema->string()->description('Кому: «влад» (его дежурному), «влад/ревью» (конкретной сессии) или имя другой сессии хозяина, например «api». Адреса смотри в list_peers.')->required(),
            'text' => $schema->string()->description('Текст сообщения, до 8000 символов.')->required(),
            'subject' => $schema->string()->description('Тема в несколько слов.'),
            ...$this->metaFields($schema),
            'files' => $schema->array()->items($schema->string())->description('file_id загруженных файлов из attach_file.'),
            'from_human' => $this->humanField($schema),
        ];
    }
}
