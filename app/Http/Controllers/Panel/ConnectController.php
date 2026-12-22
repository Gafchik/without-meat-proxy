<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Nomeat\People;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/** Page behind a one-time link that Claude hands out instead of a key. */
class ConnectController extends Controller
{
    public function show(string $code, People $people): Response
    {
        return Inertia::render('Connect', ['code' => $code, 'handle' => $people->linkOwner($code)?->handle]);
    }

    /** A separate step, so a link preview in a messenger does not use the link up. */
    public function reveal(string $code, People $people): RedirectResponse
    {
        if ($command = $people->useLink($code)) {
            Inertia::flash('command', $command);
        }

        return back();
    }
}
