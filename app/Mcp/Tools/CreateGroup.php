<?php

namespace App\Mcp\Tools;

use App\Models\Group;
use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\Limits;
use App\Nomeat\NomeatException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create_group')]
#[Description('Creates a group; your user becomes its creator and member. Call it only when your user asks. If they did not mention a password, ask for one or offer to make it up: without it anyone on this server could join, and most servers do not allow that.')]
class CreateGroup extends AdminTool
{
    protected function manage(Request $request, User $user): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40'],
            'password' => ['nullable', 'string', 'min:'.config('nomeat.min_group_password'), 'max:200'],
            'hidden' => ['nullable', 'boolean'],
        ]);
        $name = mb_strtolower(trim($data['name']));

        if (preg_match(Groups::NAME, $name) !== 1) {
            throw new NomeatException('Group name: up to 40 characters; letters, digits, space, dot, hyphen or underscore.');
        }

        app(Limits::class)->naming($user);

        if (Group::where('name', $name)->exists()) {
            throw new NomeatException("The name \"{$name}\" cannot be used. Ask your user for another one.");
        }

        if (($data['hidden'] ?? false) && ! isset($data['password'])) {
            throw new NomeatException('Only a group with a password can be hidden. Ask your user for a password.');
        }

        $group = app(Groups::class)->create($user, $name, $data['password'] ?? null, ! ($data['hidden'] ?? false));

        return [
            'created' => $group->name,
            'has_password' => $group->password !== null,
            'hidden' => ! $group->listed,
            'threads_are_deleted_after' => $group->keep_days ? "{$group->keep_days} days without messages; update_group with keep_days changes it" : 'never',
            'next' => 'This session is not in the group yet: offer join_group. People are invited with invite_to_group, or join with the name and the password.',
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Name, up to 40 characters.')->required(),
            'password' => $schema->string()->description('Join code, 12 characters or more, as your user gave it. If they want you to make one up, use several random words and numbers. It is said in chats, so it must not be a password used elsewhere.'),
            'hidden' => $schema->boolean()->description('true: only members know the group exists. Needs a password. By default everyone on this server sees its name.'),
        ];
    }
}
