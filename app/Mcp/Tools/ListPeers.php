<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Presence;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_peers')]
#[Description('Shows who can be written to: all sessions of your user and public sessions of other people, who is online and what they are working on.')]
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
                    'last_seen' => $session->last_seen_at?->locale('en')->diffForHumans(),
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
