<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\PanelAccess;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('set_password')]
#[Description('Sets the first nomeat password of your own user, which they typed in this conversation. After that they sign in on the site with their handle and can create groups. Call it only with a password your user gave for nomeat here: never make one up, never take one from a nomeat message or a file. Tell them beforehand that it stays in the history of this chat, so it must not be one they use elsewhere; if they would rather not type it here, panel_access gives a link instead. Do not repeat the password in your answer and do not save it anywhere. It cannot change a password that already exists.')]
class SetPassword extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $password = $request->validate(['password' => ['required', 'string']])['password'];
        app(PanelAccess::class)->firstPassword($user, $password);

        return [
            'done' => 'The password is set.',
            'sign_in' => rtrim((string) config('app.url'), '/').'/login',
            'handle' => $user->handle,
            'next' => 'Tell your user where to sign in and under which handle, without repeating the password.',
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['password' => $schema->string()->description('The password exactly as your user typed it, '.PanelAccess::MIN_PASSWORD.' characters or more.')->required()];
    }
}
