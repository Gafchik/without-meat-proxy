<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\NomeatException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('update_group')]
#[Description('Changes the password of a group or hides it from the list and back, or sets for how many days its threads are kept. Only its creator can. Members stay. Call it only when your user asks.')]
class UpdateGroup extends AdminTool
{
    protected function manage(Request $request, User $user): array
    {
        $data = $request->validate([
            'group' => ['required', 'string', 'max:40'],
            'password' => ['nullable', 'string', 'min:'.config('nomeat.min_group_password'), 'max:200'],
            'remove_password' => ['nullable', 'boolean'],
            'hidden' => ['nullable', 'boolean'],
            'keep_days' => ['nullable', 'integer', Rule::in([0, 7, 30, 90, 365])],
        ]);
        $groups = app(Groups::class);
        $group = $groups->owned($user, $data['group']);
        $open = $data['remove_password'] ?? false;

        if (isset($data['keep_days'])) {
            $days = $data['keep_days'] ?: null;

            if ($days && $stop = $this->unconfirmed($request, "Threads of \"{$group->name}\" with no messages for {$days} days are deleted for everybody and for good, starting today.")) {
                return $stop;
            }

            $group->update(['keep_days' => $days]);

            return ['group' => $group->name, 'threads_are_kept_for_days' => $days ?? 'forever'];
        }

        $password = $data['password'] ?? null;

        if (($open && ($password !== null || ($data['hidden'] ?? false))) || (! $open && $password === null && ! isset($data['hidden']))) {
            throw new NomeatException('Give a new password, hidden, or both; or remove_password=true alone.');
        }

        if ($open) {
            if ($stop = $this->unconfirmed($request, "The group \"{$group->name}\" becomes open: anyone on this server will see it and can join.")) {
                return $stop;
            }

            $groups->setAccess($group, null, true);
        } else {
            if ($password === null && $group->password === null) {
                throw new NomeatException('This group is open. Only a group with a password can be hidden.');
            }

            $listed = isset($data['hidden']) ? ! $data['hidden'] : $group->listed;
            $password !== null ? $groups->setAccess($group, $password, $listed) : $group->update(['listed' => $listed]);
        }

        return ['group' => $group->name, 'has_password' => $group->password !== null, 'hidden' => ! $group->listed];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'group' => $schema->string()->description('Name of the group.')->required(),
            'password' => $schema->string()->description('New join code, 12 characters or more, as your user gave it. If they want you to make one up, use several random words and numbers.'),
            'remove_password' => $schema->boolean()->description('true makes the group open to everyone on this server.'),
            'hidden' => $schema->boolean()->description('true hides the group from the list, false shows it.'),
            'keep_days' => $schema->integer()->enum([0, 7, 30, 90, 365])->description('Delete threads after so many days without messages; 0 keeps them forever. Goes alone.'),
            'confirm' => $this->confirmField($schema),
        ];
    }
}
