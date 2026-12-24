<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\LinkSession;
use App\Models\Message;
use App\Models\Thread;
use App\Models\User;
use App\Nomeat\Fridge;
use App\Nomeat\Signatures;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/** Context that people have left for each other for later. */
class FridgeController extends Controller
{
    public function __construct(private Fridge $fridge, private Signatures $signatures) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Fridge', [
            'for_me' => fn () => $this->present($request->user(), true),
            'from_me' => fn () => $this->present($request->user(), false),
        ]);
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        $this->fridge->putAway($request->user(), $id);

        return back();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function present(User $me, bool $forMe): Collection
    {
        return $this->fridge->tasks($me, $forMe)->get()->map(function (Thread $task) use ($me, $forMe) {
            $ticket = Fridge::ticket($task);
            $other = User::find($forMe ? $task->from_user_id : $task->to_user_id);
            // The sender sees their own words also while these wait at the door of the other one
            $messages = ($forMe ? $task->messages() : $task->allMessages())->with('attachments')->where('side', 'from')->oldest('id')->limit(20)->get();

            return [
                'id' => $task->id,
                'ticket' => $ticket === null ? null : Fridge::key($ticket),
                // Nothing but a web address may become a link
                'link' => $ticket !== null && preg_match('~^https?://\S+$~i', $ticket) ? $ticket : null,
                'title' => $task->subject ?? 'Без названия',
                'who' => $other && ! $other->is($me) ? $this->signatures->seenBy($me, $other) : null,
                'group' => $task->group?->name,
                'state' => match (true) {
                    in_array($task->status, ['done', 'fixed'], true) => 'done',
                    in_array($task->status, Thread::FINISHED, true) => 'gone',
                    $task->status === 'shelved' => 'shelved',
                    $task->status === 'open' => 'offered',
                    default => 'taken',
                },
                'chat' => $forMe && $task->to_session_id ? LinkSession::find($task->to_session_id)?->name : null,
                'when' => $task->created_at->diffForHumans(),
                'branch' => $messages->first()?->meta['branch'] ?? null,
                'texts' => $messages->whereNull('recalled_at')->map(fn (Message $message) => [
                    'id' => $message->id,
                    'text' => $message->body,
                    'when' => $message->created_at->diffForHumans(),
                    'files' => $message->attachments->whereNull('purged_at')->map(fn (Attachment $file) => $file->name)->values(),
                ])->values(),
            ];
        });
    }
}
