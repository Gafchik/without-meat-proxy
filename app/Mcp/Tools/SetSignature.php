<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\NomeatException;
use App\Nomeat\Signatures;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('set_signature')]
#[Description('Changes how your user is called in one group («в mobius подпиши меня как Женя, бэкенд»), or their general name, used in groups without a signature. Their address, the handle, stays the same. Only people of that group see the signature. Call it only when your user asks.')]
class SetSignature extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'group' => ['nullable', 'string', 'max:40'],
            'text' => ['nullable', 'string', 'max:200'],
        ]);
        $signatures = app(Signatures::class);
        $group = isset($data['group']) ? app(Groups::class)->ofUser($user, $data['group']) : null;
        $text = trim($data['text'] ?? '') ?: null;

        if ($text === null && $group === null) {
            throw new NomeatException('Give the new general name in text, or name the group whose signature should be removed.');
        }

        match ($text === null ? null : $signatures->problem($user, $group, $text)) {
            'format' => throw new NomeatException('Up to 60 characters: letters, digits, spaces and , . & + _ -, starting with a letter or digit.'),
            'taken' => throw new NomeatException("Somebody else is already called \"{$text}\" there. Ask your user for another one."),
            null => $signatures->set($user, $group, $text),
        };

        return [
            'handle' => $user->handle,
            'where' => $group?->name ?? 'groups without a signature',
            'called' => $text ?? $user->name,
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'group' => $schema->string()->description('Name of the group. Leave it out only if your user wants to change their general name; if that is not clear, ask.'),
            'text' => $schema->string()->description('The new signature or name, as your user said it. Leave it out to remove the signature of the group.'),
        ];
    }
}
