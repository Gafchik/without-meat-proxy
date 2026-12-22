<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\NomeatException;
use App\Nomeat\Telegram;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('connect_telegram')]
#[Description('Connects your user\'s Telegram so that questions from ask_human come there too, or disconnects it. Call it only when your user asks.')]
class ConnectTelegram extends AdminTool
{
    protected function manage(Request $request, User $user): array
    {
        if ($request->validate(['disconnect' => ['nullable', 'boolean']])['disconnect'] ?? false) {
            $user->update(['telegram_id' => null]);

            return ['status' => 'Disconnected.'];
        }

        $link = app(Telegram::class)->connectLink($user)
            ?? throw new NomeatException('There is no working Telegram bot on this server. How to set it up is in the README, section Telegram; your user has to do it themselves.');

        return ['link' => $link, 'next' => 'Give the link to your user: they open it and press Start. It works once, within 15 minutes. Texts of questions will pass through Telegram servers.'];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['disconnect' => $schema->boolean()->description('true disconnects.')];
    }
}
