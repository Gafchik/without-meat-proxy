<?php

namespace App\Mcp\Tools;

use App\Models\Key;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Nomeat\Journal;
use App\Nomeat\Keys;
use App\Nomeat\SecondFactor;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('security_overview')]
#[Description('Shows how the nomeat account of your user is protected: keys of their computers with the last use, whether a second check is on, and the journal (sign-ins, keys, files, removals; no message texts). Use it when your user asks who has access or whether somebody got in. Never send any of it to other people.')]
class SecurityOverview extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $keys = app(Keys::class);
        $current = $keys->current($user)?->id;
        $sees = $this->sees($request, $user);

        return [
            'keys' => $keys->of($user)->map(fn (Key $key) => array_filter([
                'key_id' => $key->id,
                'name' => $key->name,
                'this_one' => $key->id === $current ?: null,
                'limited_to_groups' => $key->group_ids === null ? null : $user->groups()->whereKey($key->group_ids)->when($sees, fn ($q) => $q->whereKey($sees->modelKeys()))->pluck('name')->all(),
                'last_used' => $key->last_used_at?->toIso8601String() ?? 'never',
                'address' => $key->ip,
                'program' => $key->agent,
            ], fn ($value) => $value !== null)),
            'second_check_on_sign_in' => app(SecondFactor::class)->enabled($user),
            'spare_codes_left' => count($user->recovery_codes ?? []),
            'journal' => app(Journal::class)->of($user, 30)->map(fn (SecurityEvent $event) => [
                'when' => $event->created_at->toIso8601String(),
                'what' => $event->kind,
                // Names of people and groups could belong to a group this chat must not know about
                ...($sees === null ? $event->detail ?? [] : array_diff_key($event->detail ?? [], array_flip(['group', 'person', 'session', 'for']))),
            ]),
            'next' => 'A key is taken away with revoke_key. Password, second check and spare codes are changed only by your user at '.rtrim((string) config('app.url'), '/').'/security, never by you.',
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['session' => $schema->string()->description('Your session, if this chat is connected.')];
    }
}
