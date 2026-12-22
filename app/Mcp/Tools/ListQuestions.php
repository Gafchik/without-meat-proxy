<?php

namespace App\Mcp\Tools;

use App\Models\Question;
use App\Models\User;
use App\Nomeat\Presence;
use App\Nomeat\Questions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_questions')]
#[Description('Shows questions of all sessions of your user that wait for their decision («кто меня ждёт?»). You cannot answer them: your user does it in the web panel, in Telegram or in the chat that asked. Those no longer needed can be closed with withdraw_question.')]
class ListQuestions extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        return ['questions' => app(Questions::class)->open($user)->get()->map(fn (Question $question) => [
            'question_id' => $question->id,
            'session' => $question->session->name,
            'online' => app(Presence::class)->online($question->session),
            'text' => $question->text,
            'options' => $question->options,
            'asked_at' => $question->created_at->toIso8601String(),
        ])];
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
