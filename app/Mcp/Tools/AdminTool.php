<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\NomeatException;
use App\Nomeat\People;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

/** What the web panel can do, for the same people who may use the panel. */
abstract class AdminTool extends NomeatTool
{
    /** @return array<string, mixed> */
    abstract protected function manage(Request $request, User $user): array;

    protected function run(Request $request, User $user): array
    {
        if (! $user->is_admin) {
            throw new NomeatException('This needs access to the web panel, and your user does not have it. Offer it: they type a password here and you call set_password, or panel_access without a handle makes a link with which they set it themselves. If that is refused, the access was taken away, and only whoever runs the server gives it back.');
        }

        return $this->manage($request, $user);
    }

    protected function handleField(JsonSchema $schema): mixed
    {
        return $schema->string()->description('Handle of the person, from list_people.')->required();
    }

    protected function invited(Request $request, User $user): User
    {
        $handle = mb_strtolower(trim($request->validate(['handle' => ['required', 'string', 'max:40']])['handle'], " @\t\n"));

        return app(People::class)->managed($user, $handle);
    }
}
