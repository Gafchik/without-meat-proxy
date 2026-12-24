<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Nomeat\Files;
use App\Nomeat\NomeatException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Answers in plain text: the reader is Claude looking at curl's output. */
class FileController
{
    public function __construct(private Files $files) {}

    public function upload(Request $request, Attachment $attachment): Response
    {
        try {
            $this->files->store($attachment, $request->getContent(true));
        } catch (NomeatException $e) {
            return $this->text($e->getMessage(), 422);
        }

        return $this->text("Uploaded. Now pass files=[\"{$attachment->id}\"] to send_message or reply.");
    }

    public function download(Request $request, Attachment $attachment): Response|StreamedResponse
    {
        // The signature covers all of it, so nobody can change them
        if (! $this->files->linkWorks($attachment, $request->integer('for'), $request->integer('epoch', -1))) {
            return $this->text('This link does not work any more. read_thread gives a fresh one, if the file is still available.', 410);
        }

        if ($attachment->purged_at || ! $this->files->disk()->exists($attachment->path())) {
            return $this->text('The file is gone.', 410);
        }

        // HEAD only asks whether the file is there
        if ($request->isMethod('GET') && ! $this->files->useLink((string) $request->query('once'))) {
            return $this->text('This link was already used, each one works once. read_thread gives a fresh one.', 410);
        }

        return $this->files->disk()->download($attachment->path(), $attachment->name, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function text(string $text, int $status = 200): Response
    {
        return response($text."\n", $status, ['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
