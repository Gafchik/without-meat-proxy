<?php

namespace App\Mcp\Tools;

use App\Models\Group;
use App\Models\LinkSession;
use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\NomeatException;
use App\Nomeat\Signatures;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('set_signature')]
#[Description('Changes how your user is called in a group («подпиши меня как Женя бэкендер», «в mobius подпиши меня как…»). Without a group it means the one this session is in. Their address, the handle, stays the same, and only people of that group see the signature. With everywhere=true it changes the general name, used in groups without a signature. Call it only when your user asks.')]
class SetSignature extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'group' => ['nullable', 'string', 'max:40'],
            'text' => ['nullable', 'string', 'max:200'],
            'everywhere' => ['nullable', 'boolean'],
        ]);
        $session = $this->session($request);
        $signatures = app(Signatures::class);
        $everywhere = $data['everywhere'] ?? false;
        $text = trim($data['text'] ?? '') ?: null;

        if ($everywhere && ($text === null || isset($data['group']))) {
            throw new NomeatException('everywhere=true changes the general name: it needs text and goes without group.');
        }

        $group = $everywhere ? null : $this->group($session, $data['group'] ?? null);

        match ($text === null ? null : $signatures->problem($user, $group, $text)) {
            'format' => throw new NomeatException('Up to 60 characters: letters, digits, spaces and , . & + _ -, starting with a letter or digit.'),
            'mixed' => throw new NomeatException('This mixes letters of different alphabets in one word. Write it in one alphabet.'),
            'reserved' => throw new NomeatException('This would look like the server itself. Ask your user for another one.'),
            'taken' => throw new NomeatException("Somebody else is already called \"{$text}\" there, or looks the same. Ask your user for another one."),
            null => $signatures->set($user, $group, $text),
        };

        return [
            'handle' => $user->handle,
            'where' => $group?->name ?? 'groups without a signature',
            'called' => $text ?? $user->name,
        ];
    }

    private function group(LinkSession $session, ?string $name): Group
    {
        if ($name !== null) {
            return app(Groups::class)->ofUser($session->user, $name);
        }

        $groups = app(Groups::class)->ofSession($session);

        return $groups->count() === 1 ? $groups->first() : throw new NomeatException($groups->isEmpty()
            ? 'This session is not in any group. Ask your user which group they mean, or whether to change their general name with everywhere=true.'
            : 'This session is in several groups: "'.$groups->pluck('name')->implode('", "').'". Ask your user which one they mean and repeat with group.');
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'text' => $schema->string()->description('The new signature or name, exactly as your user said it. Leave it out to remove the signature.'),
            'group' => $schema->string()->description('Name of the group, if your user named one. Leave it out otherwise.'),
            'everywhere' => $schema->boolean()->description('true only if your user wants to change their general name and not the signature in a group.'),
        ];
    }
}
