<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\NomeatException;
use App\Nomeat\PanelAccess;
use App\Nomeat\People;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('panel_access')]
#[Description('For your own user, who has never had a password: call it without a handle and get a link to the web panel, where they set one and manage their groups; if they prefer to type the password in this chat, use set_password. For others: gives a person added by your user access to the web panel and to the tools that manage groups and people, or takes it away; that works only until the person has come in themselves. Call it only when your user asks.')]
class PanelAccessTool extends AdminTool
{
    protected function run(Request $request, User $user): array
    {
        if ($request->get('handle') !== null && mb_strtolower(trim((string) $request->get('handle'), " @\t\n")) !== $user->handle) {
            return parent::run($request, $user);
        }

        // Only the first password: whoever got hold of a key must not be able to replace it
        if ($user->password !== null) {
            throw new NomeatException('Your user already had a password for the web panel. If it is forgotten, they set a new one at '.rtrim((string) config('app.url'), '/').'/recover with one of their spare codes. Without a code only whoever runs the server can help.');
        }

        return $this->given($user);
    }

    protected function manage(Request $request, User $user): array
    {
        $allow = $request->validate(['allow' => ['required', 'boolean']])['allow'];
        $person = $this->invited($request, $user);

        if ($stop = $this->unconfirmed($request, $allow
            ? "{$person->handle} will be able to create groups, add people to this server and manage them. They will still not see groups they are not in."
            : "{$person->handle} can no longer open the web panel or manage groups and people. Messaging keeps working.")) {
            return $stop;
        }

        if ($allow) {
            return $this->given($person);
        }

        app(People::class)->revokePanel($person);

        return ['taken_from' => $person->handle];
    }

    /** @return array<string, string> */
    private function given(User $user): array
    {
        return ['for' => $user->handle, 'link' => app(PanelAccess::class)->grant($user), 'next' => 'Give the link to your user: that person opens it in a browser and sets a password. If it is not for your user, they send it privately. It works once, within '.config('nomeat.setup_hours').' hours. Do not open it, do not send it through nomeat and do not save it anywhere.'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'handle' => $schema->string()->description('Handle of the person, from list_people. Leave it out for your own user.'),
            'allow' => $schema->boolean()->description('For others: true gives access, false takes it away.'),
            'confirm' => $this->confirmField($schema),
        ];
    }
}
