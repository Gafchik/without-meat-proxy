<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\Invites;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('invite_to_group')]
#[Description('Makes a one-time link that brings one person into a group your user created or was allowed to invite to («пригласи Влада в mobius»). The person gives the link to their own AI, and it does the rest: connects nomeat if they do not have it yet and lets them in without a password. No handle is needed: they enter under their own account or choose a handle themselves. The creator of the group can always do it, other members only if the creator allowed them (allow_inviting); access to the web panel is not needed. Call it only when your user asks.')]
class InviteToGroup extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['group' => ['required', 'string', 'max:40']]);
        $group = app(Groups::class)->inviting($user, $data['group']);

        return [
            'group' => $group->name,
            ...$this->link(app(Invites::class)->create($user, $group), $group->name),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'group' => $schema->string()->description('Name of the group.')->required(),
        ];
    }
}
