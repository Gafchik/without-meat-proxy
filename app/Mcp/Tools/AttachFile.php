<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Files;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Number;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('attach_file')]
#[Description('Готовит отправку любого файла: скриншота, лога, архива, документа. Возвращает команду curl. Выполни её, подставив путь к файлу на диске, и передай file_id в files у send_message или reply. Содержимое файла в аргументы не пиши. Для картинки, которую хозяин вставил в чат, возьми её путь на диске. Если отправляешь другому человеку, сначала сам посмотри файл: при виде токена, пароля или личных данных спроси хозяина.')]
class AttachFile extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $request->validate(['name' => ['required', 'string', 'max:255']]);
        ['attachment' => $file, 'url' => $url] = app(Files::class)->reserve($this->session($request), $request->get('name'));

        return [
            'file_id' => $file->id,
            'name' => $file->name,
            'run' => "curl -sS -T 'ПУТЬ_К_ФАЙЛУ' '{$url}'",
            'limits' => 'До '.Number::fileSize(config('nomeat.max_file')).'. Ссылка одноразовая, действует '.config('nomeat.upload_minutes').' минут.',
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'name' => $schema->string()->description('Имя файла, которое увидит получатель, с расширением.')->required(),
        ];
    }
}
