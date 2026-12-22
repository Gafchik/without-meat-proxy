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
            $secret = $this->files->store($attachment, $request->getContent(true));
        } catch (NomeatException $e) {
            return $this->text($e->getMessage(), 422);
        }

        return $this->text("Uploaded. Now pass files=[\"{$attachment->id}\"] to send_message or reply."
            .($secret ? " Warning: the file seems to contain a secret ({$secret}). Do not send it until you have asked your user." : ''));
    }

    public function download(Attachment $attachment): Response|StreamedResponse
    {
        if ($attachment->purged_at || ! $this->files->disk()->exists($attachment->path())) {
            return $this->text('The file is gone.', 410);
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
