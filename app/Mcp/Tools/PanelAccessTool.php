<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\PanelAccess;
use App\Nomeat\People;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('panel_access')]
#[Description('Gives a person added by your user access to the web panel and to the tools that manage groups and people, or takes it away. Giving it again makes a new link for a forgotten password. Call it only when your user asks.')]
class PanelAccessTool extends AdminTool
{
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
            return ['for' => $person->handle, ...$this->link(app(PanelAccess::class)->grant($person))];
        }

        app(People::class)->revokePanel($person);

        return ['taken_from' => $person->handle];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'handle' => $this->handleField($schema),
            'allow' => $schema->boolean()->description('true gives access, false takes it away.')->required(),
            'confirm' => $this->confirmField($schema),
        ];
    }
}
