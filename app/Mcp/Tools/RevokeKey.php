<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Keys;
use App\Nomeat\NomeatException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('revoke_key')]
#[Description('Takes away the key of one computer or program of your user, from security_overview: its chats stop sending and receiving at once. For a lost laptop or a key nobody recognises. Call it only when your user asks.')]
class RevokeKey extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $id = $request->validate(['key_id' => ['required', 'integer']])['key_id'];
        $keys = app(Keys::class);
        $key = $keys->of($user)->find($id) ?? throw new NomeatException('Your user has no such key. Check security_overview.');
        $own = $keys->current($user)?->id === $key->id;

        if ($stop = $this->unconfirmed($request, "The key \"{$key->name}\" stops working at once".($own ? ', and it is the one this chat uses: this chat will be cut off too' : '').'. To connect that computer again, a new link is needed (connect_link).')) {
            return $stop;
        }

        $keys->revoke($user, [$key->id]);

        return ['revoked' => $key->name];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['key_id' => $schema->integer()->description('key_id from security_overview.')->required(), 'confirm' => $this->confirmField($schema)];
    }
}
