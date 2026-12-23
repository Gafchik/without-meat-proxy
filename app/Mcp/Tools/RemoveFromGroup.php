<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\NomeatException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('remove_from_group')]
#[Description('Removes any person, with all their sessions, from a group your user created («выгони Влада из mobius», "kick Vlad out"). Being its creator is enough, access to the web panel is not needed. list_groups shows which groups those are. Call it only when your user asks.')]
class RemoveFromGroup extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['group' => ['required', 'string', 'max:40'], 'handle' => ['required', 'string', 'max:40']]);
        $groups = app(Groups::class);
        $group = $groups->owned($user, $data['group']);
        $person = $group->members()->where('handle', mb_strtolower(trim($data['handle'], " @\t\n")))->first()
            ?? throw new NomeatException("There is no \"{$data['handle']}\" in this group. Check list_peers.");

        if ($person->is($user)) {
            throw new NomeatException('Your user created this group and cannot leave it. It can only be deleted.');
        }

        if ($stop = $this->unconfirmed($request, "{$person->handle} and \"{$group->name}\" stop seeing each other. Old threads stay readable, but nothing can be written there.")) {
            return $stop;
        }

        $groups->remove($group, $person);

        return array_filter([
            'removed' => $person->handle,
            'group' => $group->name,
            'next' => $group->password !== null
                ? 'They know the password and can come back. Offer your user to change it with update_group.'
                : 'The group is open, so they can come back. Offer your user to set a password with update_group.',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'group' => $schema->string()->description('Name of the group.')->required(),
            'handle' => $schema->string()->description('Handle of the person, from list_peers.')->required(),
            'confirm' => $this->confirmField($schema),
        ];
    }
}
