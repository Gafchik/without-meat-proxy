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
#[Description('Makes a one-time link that brings one person into a group your user created («пригласи Влада в mobius»). The person gives the link to their own AI, and it does the rest: connects nomeat if they do not have it yet and lets them in without a password. Being the creator of the group is enough, access to the web panel is not needed. Call it only when your user asks.')]
class InviteToGroup extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['group' => ['required', 'string', 'max:40'], 'handle' => ['required', 'string', 'max:40']]);
        $group = app(Groups::class)->owned($user, $data['group']);

        return [
            'group' => $group->name,
            'for' => mb_strtolower(trim($data['handle'], " @\t\n")),
            ...$this->link(app(Invites::class)->create($user, $group, $data['handle']), $group->name),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'group' => $schema->string()->description('Name of the group.')->required(),
            'handle' => $schema->string()->description('Short name of the person, without spaces. For somebody new it becomes their address and cannot be changed later, so make sure your user is fine with it. For somebody who has nomeat it must be their handle.')->required(),
        ];
    }
}
