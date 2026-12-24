<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Nomeat\Authors;
use App\Nomeat\Invites;
use App\Nomeat\Keys;
use App\Nomeat\NomeatException;
use App\Nomeat\People;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as TextResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One address for both readers: an AI gets plain-text instructions it can follow
 * by itself, a person gets a page.
 */
class ConnectController extends Controller
{
    private const AI = '#claude|anthropic|gpt|openai|codex|curl|wget|python|node|undici|axios|powershell|go-http#i';

    public function __construct(private People $people, private Invites $invites) {}

    public function show(Request $request, string $code): Response|TextResponse
    {
        $owner = $this->people->linkOwner($code);
        $invite = $owner ? null : $this->invites->find($code);
        $link = [
            'link' => url("/connect/{$code}"),
            'handle' => $owner?->handle,
            'group' => ($owner ? $this->people->linkGroup($code) : $invite['group'] ?? null)?->name,
            'invite' => $invite !== null,
        ];

        if (! $request->header('X-Inertia') && $this->isAi($request)) {
            return $this->text(view('connect', [...$link, 'mcp' => $this->people->mcpUrl()])->render(), $owner || $invite ? 200 : 404);
        }

        if ($invite && ! $request->user()) {
            // After signing in or registering the person comes back here
            redirect()->setIntendedUrl($link['link']);
        }

        return Inertia::render('Connect', [
            ...$link,
            'code' => $code,
            'me' => $invite ? $request->user()?->handle : null,
            'registration' => config('nomeat.registration'),
        ]);
    }

    /** A separate step, so a link preview in a messenger does not use the link up. */
    public function reveal(Request $request, string $code): RedirectResponse
    {
        if ($request->user() && $this->invites->find($code)) {
            try {
                $group = $this->invites->accept($request->user(), $code);
                app(Keys::class)->shut($request->user(), $group) && Inertia::flash('notice', GroupController::shutNotice($group));

                return redirect("/groups/{$group->id}");
            } catch (NomeatException) {
                return back();
            }
        }

        if ($key = $this->people->useLink($code)) {
            Inertia::flash('command', $this->people->command($key));
        }

        return back();
    }

    /** For the command from the instructions: the key goes from here into the settings, past the chat. */
    public function key(Request $request, string $code, Authors $authors): TextResponse
    {
        $device = (string) $request->string('device') ?: $authors->program($request->userAgent());

        if ($this->invites->knows($code)) {
            $open = $this->invites->find($code) !== null;

            try {
                return $this->text($this->invites->register($code, (string) $request->string('handle'), (string) $request->input('password'), $device));
            } catch (NomeatException $e) {
                return $this->text($e->getMessage(), $open ? 422 : 404);
            }
        }

        $key = $this->people->useLink($code, $device);

        return $key ? $this->text($key) : $this->text('This link was already used or is older than a day. Ask for a new one.', 404);
    }

    private function isAi(Request $request): bool
    {
        // Only browsers send this, including the one inside the Claude app, whose name would match below
        if ($request->header('Sec-Fetch-Dest') === 'document') {
            return false;
        }

        return ! str_contains((string) $request->header('Accept'), 'text/html') || preg_match(self::AI, (string) $request->userAgent()) === 1;
    }

    private function text(string $text, int $status = 200): TextResponse
    {
        return response($text, $status, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }
}
