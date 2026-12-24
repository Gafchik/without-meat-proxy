<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\Limits;
use App\Nomeat\NomeatException;
use App\Nomeat\People;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('add_person')]
#[Description('Adds a new person to this server without a group, or into several groups your user created at once, and returns a one-time link for them. For one group use invite_to_group. Call it only when your user asks. The person gives the link to their own AI, which connects nomeat by itself.')]
class AddPerson extends AdminTool
{
    protected function manage(Request $request, User $user): array
    {
        $data = $request->validate([
            'handle' => ['required', 'string', 'max:40'],
            'name' => ['nullable', 'string', 'max:60'],
            'groups' => ['nullable', 'array', 'max:20'],
            'groups.*' => ['string', 'max:40'],
        ]);
        $handle = mb_strtolower(trim($data['handle'], " @\t\n"));

        app(Limits::class)->naming($user);
        $people = app(People::class);

        match ($people->handleProblem($handle)) {
            'format' => throw new NomeatException('Handle: letters, digits, dot, hyphen or underscore, no spaces, up to 40 characters.'),
            'mixed' => throw new NomeatException("The handle \"{$handle}\" mixes letters of different alphabets in one word. Write it in one alphabet."),
            'reserved' => throw new NomeatException("The handle \"{$handle}\" would look like the server itself. Ask your user for another one."),
            'taken' => throw new NomeatException("The handle \"{$handle}\", or one that looks like it, is taken. If this is the same person, they need no new account: they join a group with its name and password. Otherwise ask your user for another handle."),
            null => null,
        };

        $ids = array_map(fn (string $name) => app(Groups::class)->owned($user, $name)->id, $data['groups'] ?? []);
        $person = $people->add($user, $handle, $data['name'] ?? null, array_values(array_unique($ids)));

        return [
            'added' => $person->handle,
            'groups' => $person->groups()->orderBy('name')->pluck('name'),
            ...$this->link($people->newLink($user, $person)),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'handle' => $schema->string()->description('Short name without spaces; people write to it and it cannot be changed later, so make sure your user is fine with it.')->required(),
            'name' => $schema->string()->description('How to show the person, e.g. "Vlad". The handle by default.'),
            'groups' => $schema->array()->items($schema->string())->description('Groups created by your user to put the person into right away.'),
        ];
    }
}
