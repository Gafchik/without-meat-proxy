<?php

namespace App\Mcp\Tools;

use App\Models\Group;
use App\Models\LinkSession;
use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\Presence;
use App\Nomeat\Signatures;
use App\Nomeat\Wall;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_peers')]
#[Description('Shows who can be written to from this session: the other sessions of your user, and for each group this session is in its people and the sessions they let into it. Also who is online and what they are working on. A session of your user that works for other groups is shown by name only. A name may tell the role of a person in that group; write to the handle.')]
class ListPeers extends NomeatTool
{
    protected bool $limited = true;

    protected function run(Request $request, User $user): array
    {
        $groups = app(Groups::class);
        $me = $this->session($request);
        $inside = app(Wall::class)->sessionsInside($me)->modelKeys();

        return [
            'your_sessions' => $user->linkSessions()->with('user')->orderBy('name')->get()->map(fn (LinkSession $session) => [
                ...$this->describe($session, $user, in_array($session->id, $inside, true) ? $session->about : null),
                ...in_array($session->id, $inside, true) ? ['groups' => $groups->ofSession($session)->pluck('name')] : ['works_for' => 'other groups: do not ask it about them and do not tell it to answer somebody here'],
            ]),
            'groups' => $groups->ofSession($me)->map(function (Group $group) use ($groups, $user) {
                $sessions = $groups->sessionsIn($group)->groupBy('user_id');
                $names = app(Signatures::class)->in($group);
                $about = $groups->descriptions($group);

                return [
                    'group' => $group->name,
                    'your_user_is_called' => $names[$user->id],
                    'people' => $group->members()->whereKeyNot($user->id)->orderBy('handle')->get()->map(fn (User $person) => [
                        'handle' => $person->handle,
                        'name' => $names[$person->id],
                        'sessions' => $sessions->get($person->id, collect())->map(fn (LinkSession $session) => $this->describe($session, $user, $about->get($session->id)))->values(),
                    ]),
                ];
            }),
        ];
    }

    /** @return array<string, mixed> */
    private function describe(LinkSession $session, User $viewer, ?string $about): array
    {
        $presence = app(Presence::class);

        return $presence->visible($session, $viewer) ? [
            'address' => $session->label(),
            'model' => $session->model,
            'online' => $presence->online($session),
            'last_seen' => $session->last_seen_at?->locale('en')->diffForHumans(),
            'about' => $about,
        ] : ['address' => $session->label(), 'model' => $session->model, 'about' => $about];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['session' => $this->sessionField($schema)];
    }
}
