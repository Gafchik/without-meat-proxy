<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\People;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('disconnect_person')]
#[Description('Takes back the access of a person your user added who has not come in yet: the link, the key and the groups. Whoever has come in owns their account; remove_from_group stops sharing a group with them. Call it only when your user asks.')]
class DisconnectPerson extends AdminTool
{
    protected function manage(Request $request, User $user): array
    {
        $person = $this->invited($request, $user);

        if ($stop = $this->unconfirmed($request, "{$person->handle} can no longer come in with the link they got and is out of all groups. They can be let in again later with connect_link.")) {
            return $stop;
        }

        app(People::class)->disconnect($person);

        return ['disconnected' => $person->handle];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['handle' => $this->handleField($schema), 'confirm' => $this->confirmField($schema)];
    }
}
