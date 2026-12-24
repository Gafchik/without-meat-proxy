<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\NomeatException;
use App\Nomeat\People;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('connect_link')]
#[Description('Makes a new one-time link that connects nomeat, when a person added by your user lost it or changes computers. For your own user it adds one more computer and cuts nothing off. Call it only when your user asks.')]
class ConnectLink extends AdminTool
{
    protected function manage(Request $request, User $user): array
    {
        $data = $request->validate(['handle' => ['required', 'string', 'max:40'], 'group' => ['nullable', 'string', 'max:40'], 'all_groups' => ['nullable', 'boolean']]);
        $handle = $data['handle'];
        $own = mb_strtolower(trim($handle, " @\t\n")) === $user->handle;
        $person = $own ? $user : $this->invited($request, $user);

        if ($own && ! isset($data['group']) && ! ($data['all_groups'] ?? false)) {
            throw new NomeatException('Ask your user which group the other computer is for and name it in group: its key opens only that one. If they want it to open all of their groups, pass all_groups=true.');
        }

        if ($own && $stop = $this->unconfirmed($request, 'Whoever opens the link can read and send messages as your user. It is only for their own other computer.')) {
            return $stop;
        }

        if (! $own && $person->tokens()->exists() && $stop = $this->unconfirmed($request, "The current key of {$person->handle} stops working at once, and they have to connect nomeat again with the new link.")) {
            return $stop;
        }

        // Only groups they share: nothing may be told about the others
        $group = isset($data['group']) ? $user->groups()->where('name', mb_strtolower(trim($data['group'])))->first() : null;

        if (isset($data['group']) && ! $group?->members()->whereKey($person->id)->exists()) {
            throw new NomeatException('Your user and this person are not together in such a group. Check list_groups, or use invite_to_group.');
        }

        $people = app(People::class);

        return ['for' => $person->handle, ...$this->link($people->newLink($user, $person, $group, (bool) ($data['all_groups'] ?? false)), $group?->name)];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['handle' => $this->handleField($schema), 'group' => $schema->string()->description('Group the chat should enter right after connecting. The person must already be in it.'),
            'all_groups' => $schema->boolean()->description('Only for your own user, and only if they said so: the key opens all of their groups. By default it opens the one in group.'), 'confirm' => $this->confirmField($schema)];
    }
}
