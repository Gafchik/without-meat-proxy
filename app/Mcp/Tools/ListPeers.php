<?php

namespace App\Mcp\Tools;

use App\Models\Group;
use App\Models\LinkSession;
use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\Presence;
use App\Nomeat\Signatures;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_peers')]
#[Description('Shows who can be written to: all sessions of your user with their groups, and for each group of your user its people and the sessions they let into it. Also who is online and what they are working on. A name may tell the role of a person in that group; write to the handle.')]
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
                $names = app(Signatures::class)->in($group);

                return [
                    'group' => $group->name,
                    'your_user_is_called' => $names[$user->id],
                    'people' => $group->members()->whereKeyNot($user->id)->orderBy('handle')->get()->map(fn (User $person) => [
                        'handle' => $person->handle,
                        'name' => $names[$person->id],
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
            'model' => $session->model,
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
