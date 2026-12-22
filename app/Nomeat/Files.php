<?php

namespace App\Nomeat;

use App\Models\Attachment;
use App\Models\LinkSession;
use App\Models\Message;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Number;

/**
 * Files travel by curl over signed links, never through the model: writing one out
 * as a tool argument would cost Claude a token for every few bytes.
 */
class Files
{
    private const SCAN_BYTES = 1024 * 1024;

    public function __construct(private SecretScanner $secrets) {}

    /** @return array{attachment: Attachment, url: string} */
    public function reserve(LinkSession $session, string $name): array
    {
        if (! RateLimiter::attempt("nomeat:files:{$session->id}", config('nomeat.rate_limit'), fn () => true, config('nomeat.rate_window'))) {
            throw new NomeatException('Слишком много файлов за 10 минут. Подожди или отправь архивом.');
        }

        $attachment = Attachment::create(['user_id' => $session->user_id, 'name' => $this->safeName($name)]);

        return ['attachment' => $attachment, 'url' => $this->sign('files.upload', $attachment, now()->addMinutes(config('nomeat.upload_minutes')))];
    }

    /**
     * @param  resource  $body
     * @return ?string kind of secret noticed in the content, if any
     */
    public function store(Attachment $attachment, $body): ?string
    {
        // Claimed first, so the same link cannot replace a file that is already there
        if (Attachment::whereKey($attachment->id)->whereNull('uploaded_at')->update(['uploaded_at' => now()]) === 0) {
            throw new NomeatException('Этот файл уже загружен. Для другого файла вызови attach_file ещё раз.');
        }

        $max = config('nomeat.max_file');
        $target = tmpfile();
        $size = stream_copy_to_stream($body, $target, $max + 1);

        if ($size === 0 || $size > $max) {
            // Through the query: the model in memory does not know it was claimed
            Attachment::whereKey($attachment->id)->update(['uploaded_at' => null]);

            throw new NomeatException($size === 0 ? 'Файл пустой, проверь путь.' : 'Файл больше '.Number::fileSize($max).'. Сожми его или отправь нужную часть.');
        }

        rewind($target);
        $this->disk()->writeStream($attachment->path(), $target);
        $attachment->update(['size' => $size]);

        rewind($target);

        return $this->secrets->find((string) stream_get_contents($target, self::SCAN_BYTES));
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
            ->whereNull('message_id')->whereNull('purged_at')->whereNotNull('size')
            ->update(['message_id' => $message->id]);

        if ($attached !== count($ids)) {
            throw new NomeatException('Сообщение не отправлено: какой-то из файлов не загружен или уже отправлен. Вызови attach_file и выполни команду загрузки для каждого файла.');
        }
    }

    /** One line per file, with a fresh link: "screen.png, 340 KB: http://…" */
    public function describe(Message $message): array
    {
        return $message->attachments->map(fn (Attachment $file) => $file->name.', '.Number::fileSize($file->size, maxPrecision: 1).': '.(
            $file->purged_at ? 'удалён, срок хранения истёк' : $this->sign('files.download', $file, now()->addHours(config('nomeat.download_hours')))
        ))->all();
    }

    public function purge(): int
    {
        $old = Attachment::whereNull('purged_at')->where(fn ($q) => $q
            ->where('created_at', '<', now()->subDays(config('nomeat.keep_files_days')))
            ->orWhere(fn ($q) => $q->whereNull('message_id')->where('created_at', '<', now()->subDay())));

        return $old->get()->each(function (Attachment $file): void {
            $this->disk()->delete($file->path());
            $file->message_id ? $file->update(['purged_at' => now()]) : $file->delete();
        })->count();
    }

    public function disk(): Filesystem
    {
        return Storage::disk('local');
    }

    private function sign(string $route, Attachment $file, \DateTimeInterface $expires): string
    {
        // Relative signature: stays valid behind a proxy that changes the host or scheme
        return rtrim(config('app.url'), '/').URL::temporarySignedRoute($route, $expires, ['attachment' => $file->id], absolute: false);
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
