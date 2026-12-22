<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\People;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('connect_link')]
#[Description('Makes a new one-time link with the connection command, when a person added by your user lost it or changes computers. For your own user it adds one more computer and cuts nothing off. Call it only when your user asks.')]
class ConnectLink extends AdminTool
{
    protected function manage(Request $request, User $user): array
    {
        $handle = $request->validate(['handle' => ['required', 'string', 'max:40']])['handle'];
        $own = mb_strtolower(trim($handle, " @\t\n")) === $user->handle;
        $person = $own ? $user : $this->invited($request, $user);

        if ($own && $stop = $this->unconfirmed($request, 'Whoever opens the link can read and send messages as your user. It is only for their own other computer.')) {
            return $stop;
        }

        if (! $own && $person->tokens()->exists() && $stop = $this->unconfirmed($request, "The current key of {$person->handle} stops working at once, and they have to connect nomeat again with the new link.")) {
            return $stop;
        }

        $people = app(People::class);
        $people->revokeKeys($user, $person);

        return ['for' => $person->handle, ...$this->link($people->connectLink($person))];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['handle' => $this->handleField($schema), 'confirm' => $this->confirmField($schema)];
    }
}
