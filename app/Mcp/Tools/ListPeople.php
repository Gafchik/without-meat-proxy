<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\People;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_people')]
#[Description('Shows the people your user added to this server or shares a group with, and for those they added, whether they are connected and may use the web panel. To see who can be written to now, use list_peers.')]
class ListPeople extends AdminTool
{
    protected function manage(Request $request, User $user): array
    {
        $sees = $this->sees($request, $user)?->pluck('name');
        $people = app(People::class)->visibleTo($user)
            ->map(fn (array $person) => $sees === null ? $person : [...$person, 'groups' => $person['groups']->intersect($sees)->values()])
            ->filter(fn (array $person) => $sees === null || $person['is_me'] || $person['groups']->isNotEmpty())->values();

        return ['note' => $sees === null ? null : self::REST, 'people' => $people->map(fn (array $person) => array_filter([
            'handle' => $person['handle'],
            'name' => $person['name'],
            'shared_groups' => $person['groups'],
            'is_your_user' => $person['is_me'] ?: null,
            'added_by_your_user' => $person['is_mine'],
            'connected' => $person['connected'] ?? null,
            'panel_access' => $person['is_admin'] ?? null,
        ], fn ($value) => $value !== null))];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['session' => $schema->string()->description('Your session, if this chat is connected.')];
    }
}
