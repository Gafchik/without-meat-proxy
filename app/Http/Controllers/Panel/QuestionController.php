<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Message;
use App\Models\Outgoing;
use App\Models\Question;
use App\Models\User;
use App\Nomeat\Contacts;
use App\Nomeat\Door;
use App\Nomeat\Erasure;
use App\Nomeat\Files;
use App\Nomeat\NomeatException;
use App\Nomeat\Outbox;
use App\Nomeat\Presence;
use App\Nomeat\Questions;
use App\Nomeat\Signatures;
use App\Nomeat\Telegram;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Decisions the signed-in person's own Claudes are waiting for. */
class QuestionController extends Controller
{
    public function index(Request $request, Questions $questions, Outbox $outbox, Files $files, Signatures $signatures, Telegram $telegram, Presence $presence, Door $door): Response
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
            'knocks' => fn () => $door->waiting($request->user())->map(fn (Collection $messages, int $id) => [
                'id' => $id,
                'handle' => ($from = User::findOrFail($id))->handle,
                'name' => $signatures->seenBy($request->user(), $from),
                'group' => $messages->first()->thread->group?->name,
                'messages' => $messages->map(fn (Message $message) => [
                    'id' => $message->id,
                    'subject' => $message->thread->subject,
                    'text' => $message->body,
                    'meta' => (object) ($message->meta ?? []),
                    'when' => $message->created_at->diffForHumans(),
                    'files' => $message->attachments->whereNull('purged_at')->map(fn (Attachment $file) => ['name' => $file->name, 'size' => Number::fileSize($file->size, maxPrecision: 1), 'risks' => $files->risks($file)])->values(),
                ]),
            ])->values(),
            'outgoing' => fn () => $outbox->open($request->user())->get()->map(fn (Outgoing $outgoing) => [
                'id' => $outgoing->id,
                'kind' => $outgoing->kind,
                'session' => $outgoing->session->name,
                'to' => $outgoing->recipient?->handle,
                'to_name' => $outgoing->recipient ? $signatures->seenBy($request->user(), $outgoing->recipient) : null,
                'to_me' => $outgoing->recipient_user_id === $request->user()->id,
                'group' => $outgoing->group?->name,
                'subject' => $outgoing->payload['subject'] ?? null,
                'text' => $outgoing->payload['body'] ?? null,
                'meta' => (object) ($outgoing->payload['meta'] ?? []),
                'reasons' => array_map(fn (string $code) => Outbox::REASONS[$code][0] ?? $code, $outgoing->reasons),
                'opens_key' => in_array('key', $outgoing->reasons, true),
                'mixes' => in_array('group', $outgoing->reasons, true),
                'can_trust' => in_array('new_person', $outgoing->reasons, true) && $outgoing->recipient !== null,
                'asked' => $outgoing->created_at->diffForHumans(),
                'files' => $outgoing->files->map(fn (Attachment $file) => [
                    'id' => $file->id, 'name' => $file->name, 'size' => Number::fileSize($file->size, maxPrecision: 1), 'risks' => $files->risks($file),
                    'image' => $files->imageType($file) !== null, 'url' => "/outgoing/{$outgoing->id}/files/{$file->id}",
                ]),
            ]),
            'sent' => fn () => Message::withHeld()->with('attachments', 'thread')->where('sender_user_id', $request->user()->id)->where('recipient_user_id', '!=', $request->user()->id)
                ->where('created_at', '>', now()->subDays(7))->whereNull('recalled_at')->latest('id')->limit(20)->get()
                ->map(fn (Message $message) => [
                    'id' => $message->id,
                    'to' => User::find($message->recipient_user_id)?->handle,
                    'text' => Str::limit($message->body, 200),
                    'files' => $message->attachments->whereNull('purged_at')->pluck('name')->values(),
                    'read' => $message->delivered_at !== null || $message->acked_at !== null,
                    'when' => $message->created_at->diffForHumans(),
                ]),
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

    /** The only way in for somebody new, together with the button in Telegram. */
    public function letIn(Request $request, int $id, Door $door): RedirectResponse
    {
        $door->letIn($request->user(), $this->knocking($request, $id, $door));

        return back();
    }

    public function turnAway(Request $request, int $id, Door $door, Contacts $contacts): RedirectResponse
    {
        $contacts->block($request->user(), $this->knocking($request, $id, $door), true);

        return back();
    }

    private function knocking(Request $request, int $id, Door $door): User
    {
        abort_unless($door->waiting($request->user())->has($id), 404);

        return User::findOrFail($id);
    }

    /** The only way out for what waits, together with the button in Telegram. */
    public function approve(Request $request, int $id, Outbox $outbox, Contacts $contacts): RedirectResponse
    {
        $trust = $request->validate(['trust' => ['nullable', 'boolean']])['trust'] ?? false;
        $outgoing = $this->outgoing($request, $id);

        try {
            if (! $outbox->approve($outgoing)) {
                return back()->withErrors(['outgoing' => 'Это уже решено.']);
            }
        } catch (NomeatException) {
            return back()->withErrors(['outgoing' => 'Не отправилось: общей группы больше нет, этот человек не принимает сообщения, нажат «Стоп» или чат удалён.']);
        }

        if ($trust && $outgoing->recipient && ! $outgoing->recipient->is($request->user())) {
            $contacts->setTrust($request->user(), $outgoing->recipient, Contacts::KNOWN);
        }

        return back();
    }

    public function recall(Request $request, int $id, Erasure $erasure): RedirectResponse
    {
        try {
            $erasure->recall($request->user(), $id);
        } catch (NomeatException) {
            abort(404);
        }

        return back();
    }

    public function refuse(Request $request, int $id, Outbox $outbox): RedirectResponse
    {
        $outbox->refuse($this->outgoing($request, $id));

        return back();
    }

    /** What exactly is about to leave. Only pictures are shown; everything else is downloaded and never opened by the browser here. */
    public function file(Request $request, int $id, string $fileId, Files $files): StreamedResponse
    {
        $file = $this->outgoing($request, $id)->files()->findOrFail($fileId);
        $type = $request->boolean('save') ? null : $files->imageType($file);

        return $files->disk()->response($file->path(), $file->name, [
            'Content-Type' => $type ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ], $type ? 'inline' : 'attachment');
    }

    private function outgoing(Request $request, int $id): Outgoing
    {
        return Outgoing::with('user', 'session', 'recipient', 'group')->where('user_id', $request->user()->id)->findOrFail($id);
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
