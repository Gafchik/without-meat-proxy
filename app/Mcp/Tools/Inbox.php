<?php

namespace App\Mcp\Tools;

use App\Models\Message;
use App\Models\User;
use App\Nomeat\Frame;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('inbox')]
#[Description('Shows messages this session has not handled yet. They normally arrive on their own; call this when your user asks or when you may have missed something.')]
class Inbox extends NomeatTool
{
    protected bool $limited = true;

    protected function run(Request $request, User $user): array
    {
        $request->validate(['all' => ['nullable', 'boolean']]);

        return ['messages' => $this->mailbox->inbox($this->session($request), (bool) $request->get('all', false))->map(fn (Message $message) => [
            ...$this->present($message),
            // The same that a socket event carries, for those who read only here
            ...array_filter(['note_from_nomeat' => $message->recalled_at === null ? Frame::note($message) : null, 'to_answer' => Frame::howToReply($message)]),
        ])];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'all' => $schema->boolean()->description('true: also what other sessions of your user have not handled, within the groups this session is in.'),
        ];
    }
}
