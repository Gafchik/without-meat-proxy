<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Contacts;
use App\Nomeat\NomeatException;
use App\Nomeat\People;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('block_person')]
#[Description('Blocks a person for your user («заблокируй Влада»): neither of the two can write to the other any more, in any group. The other person is not told. Call it only when your user asks. Only your user can take it back, on the page «Люди».')]
class BlockPerson extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $handle = mb_strtolower(trim($request->validate(['handle' => ['required', 'string', 'max:40']])['handle'], " @\t\n"));
        $known = app(People::class)->visibleTo($user)->firstWhere('handle', $handle);

        if ($known === null || $known['is_me']) {
            throw new NomeatException("Your user shares no group with \"{$handle}\". Check the handle in list_peers.");
        }

        if ($stop = $this->unconfirmed($request, "Your user and {$handle} stop receiving messages from each other. {$handle} is not told.")) {
            return $stop;
        }

        app(Contacts::class)->block($user, User::findOrFail($known['id']), true);

        return ['blocked' => $handle, 'next' => 'Your user can take it back on the page «Люди». In a group they created they can also remove the person with remove_from_group.'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'handle' => $schema->string()->description('Handle of the person, from list_peers.')->required(),
            'confirm' => $this->confirmField($schema),
        ];
    }
}
