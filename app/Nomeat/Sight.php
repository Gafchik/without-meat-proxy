<?php

namespace App\Nomeat;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Reads the text of a picture, so that a key on a screenshot is noticed as well. It misreads letters, so it is
 * a net and not a wall. Without tesseract on the server pictures go unread, as the person is told.
 */
class Sight
{
    /** A screenshot of a 5K display has fifteen million points, and more would take too much memory */
    private const POINTS = 16_000_000;

    private const SECONDS = 25;

    private const MEMORY = 700 * 1024 * 1024;

    public function available(): bool
    {
        return config('nomeat.read_pictures') && $this->program() !== null;
    }

    /**
     * @param  resource  $file
     * @return string|false|null null: not a picture, false: a picture that could not be read
     */
    public function read($file): string|false|null
    {
        rewind($file);
        $path = stream_get_meta_data($file)['uri'];
        $size = @getimagesize($path);

        if ($size === false || ! in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            return null;
        }

        if (! $this->available() || $size[0] * $size[1] > self::POINTS) {
            return false;
        }

        // One at a time, or several big screenshots together would take all the memory of the server
        try {
            return Cache::lock('nomeat:sight', self::SECONDS + 5)->block(20, fn () => $this->recognize($path));
        } catch (LockTimeoutException) {
            return false;
        }
    }

    private function recognize(string $path): string|false
    {
        // A strange picture must not take the server down with it, nor find anything in the environment
        $process = new Process(['env', '-i', 'OMP_THREAD_LIMIT=1', 'prlimit', '--as='.self::MEMORY, '--cpu='.self::SECONDS, '--core=0', $this->program(), $path, 'stdout', '-l', 'eng+rus', '--psm', '11', '--dpi', '150'], timeout: self::SECONDS);

        try {
            $process->run();
        } catch (Throwable $e) {
            Log::warning('A picture was not read: '.class_basename($e));

            return false;
        }

        return $process->isSuccessful() ? $process->getOutput() : false;
    }

    private function program(): ?string
    {
        return (new ExecutableFinder)->find('tesseract');
    }
}
