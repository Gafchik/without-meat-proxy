<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\People;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('disconnect_person')]
#[Description('Cuts a person added by your user off this server: their key, panel access and groups. Call it only when your user asks.')]
class DisconnectPerson extends AdminTool
{
    protected function manage(Request $request, User $user): array
    {
        $person = $this->invited($request, $user);

        if ($stop = $this->unconfirmed($request, "{$person->handle} loses the key, panel access and all groups they did not create. Old threads stay. They can be let in again later with connect_link.")) {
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
