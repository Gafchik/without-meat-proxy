<?php

namespace App\Mcp\Tools;

use App\Models\Claim;
use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\Presence;
use App\Nomeat\Work;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_work')]
#[Description('Shows who in a group is changing which files now («кто сейчас что правит?»). To announce your own work, use claim_work.')]
class ListWork extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $group = app(Groups::class)->ofUser($user, $request->validate(['group' => ['required', 'string', 'max:40']])['group']);

        return ['group' => $group->name, 'work' => app(Work::class)->activeIn($group)->get()->map(fn (Claim $claim) => [
            'who' => $claim->session->label(),
            'model' => $claim->session->model,
            'online' => app(Presence::class)->online($claim->session),
            'about' => $claim->about,
            'repo' => $claim->repo,
            'branch' => $claim->branch,
            'paths' => $claim->paths,
            'since' => $claim->created_at->toIso8601String(),
        ])];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['group' => $schema->string()->description('Name of the group.')->required()];
    }
}
