<?php

namespace App\Nomeat;

use App\Models\Attachment;
use App\Models\LinkSession;
use App\Models\Message;
use App\Models\Outgoing;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

/**
 * Files travel by curl over signed links, never through the model: writing one out
 * as a tool argument would cost Claude a token for every few bytes.
 */
class Files
{
    /** Larger pictures do not fit into the memory of one request */
    private const PHOTO_BYTES = 30 * 1024 * 1024;

    public function __construct(private Inspection $inspection, private Limits $limits, private SecretScanner $secrets) {}

    /** @return array{attachment: Attachment, url: string} */
    public function reserve(LinkSession $session, string $name): array
    {
        if (! RateLimiter::attempt("nomeat:files:{$session->user_id}", config('nomeat.rate_limit'), fn () => true, config('nomeat.rate_window'))) {
            throw new NomeatException('Too many files in 10 minutes. Wait, or send them as one archive.');
        }

        // Judged by the name it has on the computer: ours loses the leading dot
        if ($kind = $this->secrets->inName(basename(str_replace('\\', '/', trim($name))))) {
            throw new NomeatException("The file was not accepted: by its name it is a secret ({$kind}). Do not send it under another name; tell your user.");
        }

        $this->ensureSpace($session->user_id, 1);

        $attachment = Attachment::create(['user_id' => $session->user_id, 'name' => $this->safeName($name)]);

        return ['attachment' => $attachment, 'url' => $this->sign('files.upload', $attachment, now()->addMinutes(config('nomeat.upload_minutes')))];
    }

    /**
     * @param  resource  $body
     */
    public function store(Attachment $attachment, $body): void
    {
        // Claimed first, so the same link cannot replace a file that is already there
        if (Attachment::whereKey($attachment->id)->whereNull('uploaded_at')->update(['uploaded_at' => now()]) === 0) {
            throw new NomeatException('This file is already uploaded. For another file, call attach_file again.');
        }

        $max = config('nomeat.max_file');
        $target = tmpfile();
        $size = stream_copy_to_stream($body, $target, $max + 1);

        if ($size === 0 || $size > $max) {
            // Through the query: the model in memory does not know it was claimed
            Attachment::whereKey($attachment->id)->update(['uploaded_at' => null]);

            throw new NomeatException($size === 0 ? 'The file is empty, check the path.' : 'The file is larger than '.Number::fileSize($max).'. Compress it or send only the relevant part.');
        }

        try {
            $this->ensureSpace($attachment->user_id, $size);

            $written = $this->inspection->read($target);

            if ($kind = $this->inspection->secret($attachment->name, $target, $written)) {
                throw new NomeatException("The file was not accepted: it seems to contain a secret ({$kind}). Take it out and upload again with the same command; do not rename, encode or pack it to get it through. If your user is sure that there is no secret, they can pass the file on themselves.");
            }

            $size = $this->withoutMetadata($target, $size);
            $risks = $this->inspection->risks($attachment->name, $target, $written);
        } catch (NomeatException $e) {
            Attachment::whereKey($attachment->id)->update(['uploaded_at' => null]);

            throw $e;
        }

        rewind($target);
        $this->disk()->writeStream($attachment->path(), $target);
        $attachment->update(['size' => $size, 'risks' => $risks ?: null]);
    }

    /** @param resource $file */
    private function withoutMetadata($file, int $size): int
    {
        rewind($file);

        if ($size > self::PHOTO_BYTES || preg_match('/^(\xFF\xD8\xFF|\x89PNG|RIFF)/', (string) fread($file, 4)) !== 1) {
            return $size;
        }

        rewind($file);
        $clean = Photos::clean((string) stream_get_contents($file));
        ftruncate($file, 0);
        rewind($file);
        fwrite($file, $clean);

        return strlen($clean);
    }

    private function ensureSpace(?int $userId, int $bytes): void
    {
        $stored = Attachment::whereNull('purged_at');

        $user = User::find($userId);
        $room = $this->limits->storage($user);

        if ((clone $stored)->where('user_id', $userId)->sum('size') + $bytes > $room) {
            throw new NomeatException('Your user already keeps '.Number::fileSize($room).' of files here, which is the limit. Files are deleted after '.config('nomeat.keep_files_days').' days; until then send smaller ones or only the relevant part.');
        }

        // The last part is kept for those who have been here for a while, so a crowd of new accounts cannot fill the server
        if ($stored->sum('size') + $bytes > config('nomeat.max_stored') * ($this->limits->isNew($user) ? 0.8 : 1)) {
            throw new NomeatException('The server has no room for files now. Send the relevant part as text, and tell your user.');
        }
    }

    /** @param list<string> $ids */
    public function attach(Message $message, array $ids): void
    {
        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            return;
        }

        $attached = Attachment::whereKey($ids)
            ->where('user_id', $message->sender_user_id)
            ->whereNull('message_id')->whereNull('outgoing_id')->whereNull('purged_at')->whereNotNull('size')
            ->update(['message_id' => $message->id]);

        if ($attached !== count($ids)) {
            throw new NomeatException('Message not sent: one of the files is not uploaded or was already sent. Call attach_file and run the upload command for each file.');
        }
    }

    /**
     * Files of a message that waits for its user: they are kept with it and cannot go with another one.
     *
     * @param  list<string>  $ids
     */
    public function keepFor(Outgoing $outgoing, array $ids): void
    {
        $ids = array_values(array_unique($ids));
        $kept = $ids === [] ? 0 : Attachment::whereKey($ids)->where('user_id', $outgoing->user_id)
            ->whereNull('message_id')->whereNull('outgoing_id')->whereNull('purged_at')->whereNotNull('size')
            ->update(['outgoing_id' => $outgoing->id]);

        if ($kept !== count($ids)) {
            throw new NomeatException('Message not sent: one of the files is not uploaded or was already sent. Call attach_file and run the upload command for each file.');
        }
    }

    /** One line per file, with a fresh link for this reader: "screen.png, 340 KB: http://…" */
    public function describe(Message $message, User $reader): array
    {
        $open = $this->mayRead($message, $reader);

        return $message->attachments->map(fn (Attachment $file) => $file->name.', '.Number::fileSize($file->size, maxPrecision: 1).$this->warning($file).': '.match (true) {
            $file->purged_at !== null => 'deleted, storage period expired',
            ! $open => 'not available any more',
            default => $this->sign('files.download', $file, now()->addMinutes(config('nomeat.download_minutes')), ['once' => Str::random(16), 'for' => $reader->id, 'epoch' => User::find($message->sender_user_id)->links_epoch]),
        })->all();
    }

    /** A link is only as good as the right behind it: whoever left the group or was sent out has none. */
    public function linkWorks(Attachment $file, int $readerId, int $epoch): bool
    {
        $message = $file->message;
        $reader = User::find($readerId);

        return $message && $reader && User::find($message->sender_user_id)?->links_epoch === $epoch && $this->mayRead($message, $reader);
    }

    /** Whoever finds the link later, in a log or in the history of a chat, gets nothing. */
    public function useLink(string $once): bool
    {
        return $once !== '' && Cache::add('nomeat:download:'.hash('sha256', $once), true, now()->addMinutes(config('nomeat.download_minutes') + 5));
    }

    private function mayRead(Message $message, User $reader): bool
    {
        if (! in_array($reader->id, [$message->sender_user_id, $message->recipient_user_id], true)) {
            return false;
        }

        // Its text waits at the door, and so do its files
        if ($message->held_at !== null && $reader->id !== $message->sender_user_id) {
            return false;
        }

        return $message->sender_user_id === $message->recipient_user_id || $message->sender_user_id === $reader->id
            || $message->thread->group?->members()->whereKey($reader->id)->exists();
    }

    /**
     * Deletes files for good, on the disk and in the list.
     *
     * @param  Builder<Attachment>  $files
     */
    public function erase(Builder $files): void
    {
        $files->get()->each(function (Attachment $file): void {
            $this->disk()->delete($file->path());
            $file->delete();
        });
    }

    public function purge(): int
    {
        $old = Attachment::whereNull('purged_at')->where(fn ($q) => $q
            // A task may wait for long, and it is of no use without its files. But not for ever: the room is shared by all
            ->where('created_at', '<', now()->subDays(config('nomeat.keep_task_files_days')))
            ->orWhere(fn ($q) => $q->where('created_at', '<', now()->subDays(config('nomeat.keep_files_days')))
                ->where(fn ($q) => $q->whereNull('message_id')->orWhereNotIn('message_id', Message::withHeld()->whereIn('thread_id', Fridge::unfinished()->select('id'))->select('id'))))
            // What waits for its user is kept until they decide
            ->orWhere(fn ($q) => $q->whereNull('message_id')->whereNotIn('id', Attachment::whereNotNull('outgoing_id')
                ->whereIn('outgoing_id', Outgoing::whereNull('closed_at')->select('id'))->select('id'))->where('created_at', '<', now()->subDay())));

        return $old->get()->each(function (Attachment $file): void {
            $this->disk()->delete($file->path());
            $file->message_id ? $file->update(['purged_at' => now()]) : $file->delete();
        })->count();
    }

    /** The type of a picture that a browser may show, judged by its content; null for anything else. */
    public function imageType(Attachment $file): ?string
    {
        if (preg_match('/\.(png|jpe?g|gif|webp)$/i', $file->name) !== 1 || ! $stream = $this->disk()->readStream($file->path())) {
            return null;
        }

        $start = (string) fread($stream, 16);
        fclose($stream);

        return match (true) {
            str_starts_with($start, "\x89PNG\r\n") => 'image/png',
            str_starts_with($start, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($start, 'GIF8') => 'image/gif',
            str_starts_with($start, 'RIFF') && substr($start, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
    }

    /** @return list<string> what a person should know before letting the file out */
    public function risks(Attachment $file): array
    {
        return array_map(fn (string $risk) => Inspection::RISKS[$risk][0] ?? $risk, $file->risks ?? []);
    }

    private function warning(Attachment $file): string
    {
        $risks = array_map(fn (string $risk) => Inspection::RISKS[$risk][1] ?? $risk, $file->risks ?? []);

        return $risks === [] ? '' : ' (CAREFUL: '.implode('; ', $risks).')';
    }

    public function disk(): Filesystem
    {
        return Storage::disk('local');
    }

    private function sign(string $route, Attachment $file, \DateTimeInterface $expires, array $extra = []): string
    {
        // Relative signature: stays valid behind a proxy that changes the host or scheme
        return rtrim(config('app.url'), '/').URL::temporarySignedRoute($route, $expires, ['attachment' => $file->id, ...$extra], absolute: false);
    }

    /** The name ends up in the recipient's shell commands, so only harmless characters stay. */
    private function safeName(string $name): string
    {
        $name = preg_replace('/[^\pL\pN._() -]+/u', '_', basename(str_replace('\\', '/', trim($name)))) ?? '';
        $extension = mb_substr(pathinfo($name, PATHINFO_EXTENSION), 0, 20);
        $base = mb_substr(ltrim(pathinfo($name, PATHINFO_FILENAME), '.- '), 0, 100);

        return ($base === '' ? 'file' : $base).($extension === '' ? '' : ".{$extension}");
    }
}
