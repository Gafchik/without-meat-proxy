<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\Question;
use App\Nomeat\Presence;
use App\Nomeat\Questions;
use App\Nomeat\Telegram;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Decisions the signed-in person's own Claudes are waiting for. */
class QuestionController extends Controller
{
    public function index(Request $request, Questions $questions, Telegram $telegram, Presence $presence): Response
    {
        $present = fn (Question $question) => [
            'id' => $question->id,
            'session' => $question->session->name,
            'model' => $question->session->model,
            'online' => $presence->online($question->session),
            'text' => $question->text,
            'options' => $question->options,
            'answer' => $question->answer,
            'asked' => $question->created_at->diffForHumans(),
        ];

        return Inertia::render('Questions', [
            'questions' => fn () => $questions->open($request->user())->get()->map($present),
            'answered' => fn () => Question::with('session')->where('user_id', $request->user()->id)->whereNotNull('answer')->latest('closed_at')->limit(10)->get()->map($present),
            'telegram' => fn () => ['available' => $telegram->enabled(), 'connected' => $request->user()->telegram_id !== null],
        ]);
    }

    public function answer(Request $request, int $id, Questions $questions): RedirectResponse
    {
        $data = $request->validate(['answer' => ['required', 'string', 'max:2000']], ['answer.*' => 'Напиши ответ, до 2000 символов.']);
        $question = Question::where('user_id', $request->user()->id)->findOrFail($id);

        if (! $questions->answer($question, trim($data['answer']), 'web panel')) {
            return back()->withErrors(['answer' => 'Этот вопрос уже закрыт.']);
        }

        return back();
    }

    public function close(Request $request, int $id, Questions $questions): RedirectResponse
    {
        $questions->close(Question::where('user_id', $request->user()->id)->findOrFail($id));

        return back();
    }

    public function connectTelegram(Request $request, Telegram $telegram): RedirectResponse
    {
        $link = $telegram->connectLink($request->user());

        if ($link === null) {
            return back()->withErrors(['telegram' => 'Бот не отвечает. Проверь токен в .env и попробуй ещё раз.']);
        }

        Inertia::flash('telegram_link', $link);

        return back();
    }

    public function disconnectTelegram(Request $request): RedirectResponse
    {
        $request->user()->update(['telegram_id' => null]);

        return back();
    }
}
