<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Questions;
use App\Nomeat\Wall;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('ask_human')]
#[Description('Puts a question to your own user where they will see it away from this chat: in the web panel and, if they connected it, in Telegram. Use it when you cannot go on without their decision, right after asking the same in the chat. The answer arrives as a [nomeat] message, so do not wait or poll. Make the question clear without the chat: who wants what, what you checked, what you propose. The text leaves this computer: no secrets and no large pieces of code. If your user answers in the chat first, call withdraw_question.')]
class AskHuman extends NomeatTool
{
    protected bool $sends = true;

    protected bool $limited = true;

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'max:1500'],
            'options' => ['nullable', 'array', 'max:4'],
            'options.*' => ['string', 'min:1', 'max:60', 'distinct'],
            'thread_id' => ['nullable', 'integer'],
        ]);
        $thread = isset($data['thread_id']) ? app(Wall::class)->thread($this->session($request), $data['thread_id']) : null;
        $question = app(Questions::class)->ask($this->session($request), $data['question'], array_values($data['options'] ?? []), $thread);

        return [
            'question_id' => $question->id,
            'sent_to' => $question->telegram_message_id ? 'web panel and Telegram' : 'web panel',
            'next' => 'Do not do what you asked about until the answer arrives. Other work may go on.',
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'question' => $schema->string()->description('The question, up to 1500 characters, in the language of your user.')->required(),
            'options' => $schema->array()->items($schema->string())->description('Up to 4 short answers for buttons, in the language of the question. Pass them whenever the question has a short answer, yes and no included; without them your user has to type. They can always answer in their own words.'),
            'thread_id' => $schema->integer()->description('Thread the question is about, if any.'),
        ];
    }
}
