<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\NomeatException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('delete_session')]
#[Description('Deletes one of your user\'s own sessions from nomeat, e.g. when its chat is archived and the address only clutters list_peers. Works only for a session that is offline. Threads and messages stay. Call it only when your user asks.')]
class DeleteSession extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $name = $request->validate(['name' => ['required', 'string', 'max:90']])['name'];
        $session = $user->linkSessions()->where('name', mb_strtolower(trim(preg_replace('~^.*/~u', '', $name))))->first()
            ?? throw new NomeatException("Your user has no session \"{$name}\". Check your_sessions in list_peers.");
        $label = $session->label();
        $unread = $this->mailbox->pendingFor($session)->count();

        if ($stop = $this->unconfirmed($request, "The address {$label} disappears for good, together with its questions to your user, its claimed work and its place in groups. Threads and messages stay. "
            .($session->isDispatcher()
                ? "Unread messages ({$unread}) wait for the next dispatcher; until one connects, nobody answers for your user."
                : "Unread messages ({$unread}) will not be delivered to anyone.")
            .' If that chat connects again, it becomes a new session.')) {
            return $stop;
        }

        if (! $this->mailbox->deleteSession($session)) {
            throw new NomeatException("{$label} is online, so it was not deleted. Ask your user to close that chat or to have it stop listening to nomeat, and try again in about a minute.");
        }

        return ['deleted' => $label];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Name of the session to delete, from your_sessions in list_peers.')->required(),
            'confirm' => $this->confirmField($schema),
        ];
    }
}
