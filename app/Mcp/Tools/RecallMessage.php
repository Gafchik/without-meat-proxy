<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Erasure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('recall_message')]
#[Description('Takes back a message your user\'s sessions sent, with its files («отзови сообщение»): the text and the files are deleted on the server. What the other side has already read or downloaded stays with them. Call it only when your user asks, or at once if you notice that you sent something you should not have; then tell your user.')]
class RecallMessage extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $id = $request->validate(['message_id' => ['required', 'integer']])['message_id'];
        $message = app(Erasure::class)->recall($user, $id);

        return ['recalled' => $message->id, 'next' => $message->delivered_at !== null
            ? 'The other side may have read it before. If there was a password or a key in it, tell your user to change it now.'
            : 'It had not been delivered yet.'];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['message_id' => $schema->integer()->description('message_id from the response of send_message or reply, or from read_thread.')->required()];
    }
}
