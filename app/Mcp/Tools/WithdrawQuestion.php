<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Questions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('withdraw_question')]
#[Description('Closes a question asked with ask_human that no longer needs an answer, for example because your user answered in this chat.')]
class WithdrawQuestion extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['question_id' => ['required', 'integer']]);
        app(Questions::class)->withdraw($this->session($request), $data['question_id']);

        return ['status' => 'Closed.'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'question_id' => $schema->integer()->description('Id from ask_human.')->required(),
        ];
    }
}
