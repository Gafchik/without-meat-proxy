<?php

namespace App\Mcp\Tools;

use App\Models\Group;
use App\Models\LinkSession;
use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\Presence;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_peers')]
#[Description('Shows who can be written to: all sessions of your user with their groups, and for each group of your user its people and the sessions they let into it. Also who is online and what they are working on.')]
class ListPeers extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $groups = app(Groups::class);

        return [
            'your_sessions' => $user->linkSessions()->with('user')->orderBy('name')->get()->map(fn (LinkSession $session) => [
                ...$this->describe($session),
                'groups' => $groups->ofSession($session)->pluck('name'),
            ]),
            'groups' => $user->groups()->orderBy('name')->get()->map(function (Group $group) use ($groups, $user) {
                $sessions = $groups->sessionsIn($group)->groupBy('user_id');

                return [
                    'group' => $group->name,
                    'people' => $group->members()->whereKeyNot($user->id)->orderBy('handle')->get()->map(fn (User $person) => [
                        'handle' => $person->handle,
                        'name' => $person->name,
                        'sessions' => $sessions->get($person->id, collect())->map($this->describe(...))->values(),
                    ]),
                ];
            }),
        ];
    }

    /** @return array<string, mixed> */
    private function describe(LinkSession $session): array
    {
        return [
            'address' => $session->label(),
            'online' => app(Presence::class)->online($session),
            'last_seen' => $session->last_seen_at?->locale('en')->diffForHumans(),
            'about' => $session->about,
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
