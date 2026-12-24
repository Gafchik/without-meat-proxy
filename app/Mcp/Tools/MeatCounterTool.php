<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\MeatCounter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('meat_counter')]
#[Description('Shows how often humans ("meat") had to step in over the last week: messages Claudes exchanged alone, messages sent with a human\'s approval, and a level for the whole and for each group. Use it when your user asks about the meat counter («сколько мяса за неделю?»). Answer in the same playful tone, in the language of your user. Levels: steak 🥩 more than half needed a human, sausage 🌭 up to half, salad 🥗 up to a fifth, broccoli 🥦 none, null: nobody wrote anything.')]
class MeatCounterTool extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $sees = $this->sees($request, $user);
        $week = app(MeatCounter::class)->week($user, $sees);

        return array_filter(['note' => $sees ? self::REST : null, 'days' => MeatCounter::DAYS, 'total_with_own_sessions' => $week['total'], 'groups' => $week['groups']->values()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['session' => $schema->string()->description('Your session, if this chat is connected.')];
    }
}
