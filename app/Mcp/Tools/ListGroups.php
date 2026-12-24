<?php

namespace App\Mcp\Tools;

use App\Models\Group;
use App\Models\User;
use App\Nomeat\Groups;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_groups')]
#[Description('Shows the groups your user is in, whether they created them (then they can remove anyone from there) or may invite people, with the sessions that entered each one, and the public groups they could join. Hidden groups are not shown to outsiders: your user has to know the exact name.')]
class ListGroups extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $groups = app(Groups::class);

        return [
            'joined' => $user->groups()->withCount('members')->orderBy('name')->get()->map(fn (Group $group) => [
                'group' => $group->name,
                'people' => $group->members_count,
                'created_by_your_user' => $group->owner_id === $user->id,
                'your_user_may_invite' => $groups->mayInvite($group, $user),
                ...($group->owner_id === $user->id ? ['allowed_to_invite' => $group->members()->wherePivot('can_invite', true)->pluck('handle')] : []),
                'your_sessions' => $groups->sessionsIn($group)->where('user_id', $user->id)->pluck('name')->values(),
            ]),
            'can_join' => $groups->joinable($user)->map(fn (Group $group) => [
                'group' => $group->name,
                'needs_password' => $group->password !== null,
            ]),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
