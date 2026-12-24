<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Nomeat\Invites;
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
        $group = $owner ? $this->people->linkGroup($code) : $invite['group'] ?? null;

        if (! $request->header('X-Inertia') && $this->isAi($request)) {
            return $this->text(view('connect', [
                'link' => url("/connect/{$code}"),
                'mcp' => $this->people->mcpUrl(),
                'handle' => $owner->handle ?? $invite['user']->handle ?? null,
                'group' => $group?->name,
                'connects' => $owner !== null,
            ])->render(), $owner || $invite ? 200 : 404);
        }

        return Inertia::render('Connect', [
            'code' => $code,
            'link' => url("/connect/{$code}"),
            'handle' => $owner->handle ?? $invite['user']->handle ?? null,
            'group' => $group?->name,
            'connects' => $owner !== null,
            // Their nomeat may not be connected yet, but they can enter from the panel as well
            'can_enter' => $invite !== null && $invite['user']->is($request->user()),
        ]);
    }

    /** A separate step, so a link preview in a messenger does not use the link up. */
    public function reveal(Request $request, string $code): RedirectResponse
    {
        if ($request->user() && $this->invites->find($code)) {
            try {
                return redirect('/groups/'.$this->invites->accept($request->user(), $code)->id);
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
    public function key(string $code): TextResponse
    {
        $key = $this->people->useLink($code);

        return $key ? $this->text($key) : $this->text('This link was already used or is older than a day. Ask for a new one.', 404);
    }

    private function isAi(Request $request): bool
    {
        return ! str_contains((string) $request->header('Accept'), 'text/html') || preg_match(self::AI, (string) $request->userAgent()) === 1;
    }

    private function text(string $text, int $status = 200): TextResponse
    {
        return response($text, $status, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }
}
