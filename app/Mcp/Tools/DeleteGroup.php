<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Groups;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('delete_group')]
#[Description('Deletes a group for everyone. Only its creator can, and it cannot be undone. Call it only when your user asks.')]
class DeleteGroup extends AdminTool
{
    protected function manage(Request $request, User $user): array
    {
        $data = $request->validate(['group' => ['required', 'string', 'max:40']]);
        $group = app(Groups::class)->owned($user, $data['group']);

        if ($stop = $this->unconfirmed($request, "\"{$group->name}\" ({$group->members()->count()} people) disappears for good together with its shared notes. Its people stop seeing each other unless they share another group. Old threads stay readable, but nothing can be written there.")) {
            return $stop;
        }

        $group->delete();

        return ['deleted' => $group->name];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'group' => $schema->string()->description('Name of the group.')->required(),
            'confirm' => $this->confirmField($schema),
        ];
    }
}
