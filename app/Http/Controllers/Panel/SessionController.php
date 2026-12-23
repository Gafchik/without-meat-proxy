<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\LinkSession;
use App\Nomeat\Groups;
use App\Nomeat\Mailbox;
use App\Nomeat\Presence;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The signed-in person's own sessions. */
class SessionController extends Controller
{
    public function index(Request $request, Mailbox $mailbox, Groups $groups, Presence $presence): Response
    {
        return Inertia::render('Sessions', [
            'sessions' => fn () => $request->user()->linkSessions()->with('user')->orderBy('name')->get()->map(fn (LinkSession $session) => [
                'id' => $session->id,
                'name' => $session->name,
                'model' => $session->model,
                'about' => $session->about,
                'online' => $presence->online($session),
                'seen' => $session->last_seen_at?->diffForHumans(),
                'dispatcher' => $session->isDispatcher(),
                'groups' => $groups->ofSession($session)->pluck('name'),
                'unread' => $mailbox->pendingFor($session)->count(),
            ]),
        ]);
    }

    public function destroy(Request $request, int $id, Mailbox $mailbox): RedirectResponse
    {
        if (! $mailbox->deleteSession($request->user()->linkSessions()->findOrFail($id))) {
            return back()->withErrors(['session' => 'Этот чат сейчас в сети. Закрой его и попробуй через минуту.']);
        }

        return back();
    }
}
