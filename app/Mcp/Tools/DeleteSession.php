<?php

namespace App\Mcp\Tools;

use App\Models\LinkSession;
use App\Models\User;
use App\Nomeat\NomeatException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('delete_session')]
#[Description('Deletes one of your user\'s own sessions from nomeat, e.g. when its chat is archived and the address only clutters list_peers. Also when a chat is broken and a new one replaces it: pass_to hands its threads and unread messages to the new one first. Works only for a session that is offline. Threads and messages stay. Call it only when your user asks.')]
class DeleteSession extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:90'], 'pass_to' => ['nullable', 'string', 'max:90']]);
        $session = $this->own($user, $data['name']);
        $heir = isset($data['pass_to']) ? $this->own($user, $data['pass_to']) : null;

        if ($heir?->is($session)) {
            throw new NomeatException('pass_to has to be another session, the one that goes on with the work.');
        }

        $label = $session->label();
        $unread = $this->mailbox->pendingFor($session)->count();
        $threads = $heir ? $this->mailbox->inheritable($session, $heir)->modelKeys() : [];
        $passed = $heir ? $this->mailbox->pendingFor($session)->whereIn('thread_id', $threads)->count() : 0;
        $lost = $unread - $passed;

        if ($stop = $this->unconfirmed($request, "The address {$label} disappears for good, together with its questions to your user, its claimed work and its place in groups. Threads and messages stay. "
            .($heir ? "{$heir->label()} goes on with its threads (".count($threads)."), unread messages: {$passed}. " : '')
            .match (true) {
                $session->isDispatcher() => "Unread messages ({$lost}) wait for the next dispatcher; until one connects, nobody answers for your user.",
                $heir && $lost === 0 => 'No unread message is lost.',
                $heir !== null => "Unread messages ({$lost}) will not be delivered to anyone: {$heir->label()} is not in all the groups of the old chat, or wrote them itself. To keep them, your user first lets it into those groups (join_group).",
                $unread > 0 => "Unread messages ({$unread}) will not be delivered to anyone. If another chat of your user takes over this work, offer to hand them over: repeat with pass_to and the name of that chat.",
                default => "Unread messages ({$unread}) will not be delivered to anyone. Answers to its threads will not find it either; if another chat of your user takes over this work, offer pass_to with the name of that chat.",
            }
            .' If that chat connects again, it becomes a new session.')) {
            return $stop;
        }

        if (! $this->mailbox->deleteSession($session, $heir)) {
            throw new NomeatException("{$label} is online, so it was not deleted. Ask your user to close that chat or to have it stop listening to nomeat, and try again in about a minute.");
        }

        return ['deleted' => $label, ...($heir ? [
            'passed_to' => $heir->label(),
            'threads' => count($threads),
            'unread' => $passed,
            'next' => $passed > 0 ? 'The unread messages are in the inbox of that chat now. If it is this one, call inbox.' : null,
        ] : [])];
    }

    private function own(User $user, string $name): LinkSession
    {
        return $user->linkSessions()->where('name', mb_strtolower(trim(preg_replace('~^.*/~u', '', $name))))->first()
            ?? throw new NomeatException("Your user has no session \"{$name}\". Check your_sessions in list_peers.");
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Name of the session to delete, from your_sessions in list_peers.')->required(),
            'pass_to' => $schema->string()->description('Name of your user\'s session that goes on with the threads and gets the unread messages, e.g. the new chat that replaces a broken one. Only threads of groups it is in are handed over.'),
            'confirm' => $this->confirmField($schema),
        ];
    }
}
