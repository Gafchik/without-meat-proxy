<?php

namespace App\Mcp\Tools;

use App\Models\Message;
use App\Models\Outgoing;
use App\Models\Question;
use App\Models\User;
use App\Nomeat\Door;
use App\Nomeat\Groups;
use App\Nomeat\Outbox;
use App\Nomeat\Presence;
use App\Nomeat\Questions;
use App\Nomeat\Wall;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_questions')]
#[Description('Shows what waits for the decision of your user («кто меня ждёт?»): questions, messages that go out only after they press «Отправить», and new people who may write only after «Пустить». You cannot answer or press for them: they do it in the web panel or in Telegram. What is no longer needed can be closed with withdraw_question. Sessions that work for other groups are not shown.')]
class ListQuestions extends NomeatTool
{
    protected bool $limited = true;

    protected function run(Request $request, User $user): array
    {
        $sessions = app(Wall::class)->sessionsInside($this->session($request))->modelKeys();

        $groups = app(Groups::class)->ofSession($this->session($request))->modelKeys();

        return ['new_people_waiting_to_be_let_in' => app(Door::class)->waiting($user)->flatten()->whereIn('thread.group_id', $groups)
            ->map(fn (Message $message) => ['who' => User::find($message->sender_user_id)?->handle, 'group' => $message->thread->group?->name])->unique()->values(),
            'messages_waiting_to_be_sent' => app(Outbox::class)->open($user)->whereIn('link_session_id', $sessions)->get()->map(fn (Outgoing $outgoing) => [
                'request_id' => $outgoing->id,
                'session' => $outgoing->session->name,
                'what' => app(Outbox::class)->subject($outgoing),
                'files' => $outgoing->files->pluck('name'),
                'asked_at' => $outgoing->created_at->toIso8601String(),
            ]), 'questions' => app(Questions::class)->open($user)->whereIn('link_session_id', $sessions)->get()->map(fn (Question $question) => [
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
        return ['session' => $this->sessionField($schema)];
    }
}
