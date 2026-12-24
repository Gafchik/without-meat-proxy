<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Emergency;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('stop_sending')]
#[Description('Presses «Стоп» for your user: nothing from any of their sessions reaches other people any more, and all links to their files stop working. Call it when your user asks to stop everything («стоп, ничего не отправляй»), or at once if you see that something private is leaking. Only your user can switch it off, on the page «Безопасность» or with /go in Telegram.')]
class StopSending extends NomeatTool
{
    protected bool $limited = true;

    protected function run(Request $request, User $user): array
    {
        app(Emergency::class)->stop($user);

        return ['stopped' => true, 'next' => 'Tell your user now, and that they switch it off on the page «Безопасность» or with /go in Telegram.'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
