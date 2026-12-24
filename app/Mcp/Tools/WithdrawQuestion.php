<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Outbox;
use App\Nomeat\Questions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('withdraw_question')]
#[Description('Closes a question asked with ask_human that no longer needs an answer, for example because your user answered in this chat. With request_id instead: takes back a message of this session that waits for «Отправить». A question of another session may be closed only when your user asks.')]
class WithdrawQuestion extends NomeatTool
{
    protected bool $limited = true;

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['question_id' => ['nullable', 'integer', 'required_without:request_id'], 'request_id' => ['nullable', 'integer']]);

        if (isset($data['request_id'])) {
            return ['status' => app(Outbox::class)->withdraw($this->session($request), $data['request_id']) ? 'Taken back, it will not be sent.' : 'Your user has already decided about it.'];
        }

        $closed = app(Questions::class)->withdraw($this->session($request), $data['question_id']);

        return ['status' => $closed ? 'Closed.' : 'It was already closed. If your user answered it, the answer comes as a [nomeat] message; if it differs from what they said here, ask them which one counts.'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'question_id' => $schema->integer()->description('Id from ask_human.'),
            'request_id' => $schema->integer()->description('Id from the response that said it waits for your user.'),
        ];
    }
}
