<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Presence;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_peers')]
#[Description('Показывает, кому можно написать: все сессии хозяина и открытые сессии других людей, кто из них в сети и чем занят.')]
class ListPeers extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $presence = app(Presence::class);
        $sessions = $this->mailbox->peers($user)->groupBy('user_id');

        return [
            'people' => User::orderBy('handle')->get()->map(fn (User $person) => [
                'handle' => $person->handle,
                'name' => $person->name,
                'is_you' => $person->is($user),
                'sessions' => $sessions->get($person->id, collect())->map(fn ($session) => [
                    'address' => $session->label(),
                    'online' => $presence->online($session),
                    'last_seen' => $session->last_seen_at?->diffForHumans(),
                    'about' => $session->about,
                ])->values(),
            ]),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
