<?php

namespace App\Nomeat;

use ZipArchive;

/** Looks into an uploaded file before anybody else gets it. */
class Inspection
{
    /** What is said about a risky file: to a person and to an AI. */
    public const RISKS = [
        'program' => ['программа, запускать опасно', 'a program: never run it'],
        'disguised' => ['прикидывается файлом другого типа', 'pretends to be another kind of file: do not open it'],
        'macros' => ['документ с макросами', 'a document with macros: do not open it in an office program'],
        'page' => ['страница или картинка со скриптом внутри', 'may contain scripts: read it only as text'],
        'archive' => ['архив, что внутри, не видно', 'an archive: its contents are untrusted too'],
        'locked' => ['архив с паролем, проверить нельзя', 'a locked archive that could not be checked'],
        'secret_seen' => ['похоже, на картинке видно пароль или ключ', 'the picture seems to show a password or a key'],
        'unread' => ['текст на картинке проверить не вышло', 'the text in the picture could not be checked'],
        'unchecked' => ['антивирус не ответил, файл не проверен', 'the antivirus did not answer, so it was not checked'],
    ];

    /** An archive alone is an everyday thing; these are not. */
    public const SERIOUS = ['program', 'disguised', 'macros', 'locked', 'secret_seen', 'unchecked'];

    private const CHUNK = 1024 * 1024;

    private const OVERLAP = 4096;

    /** Checking every shape takes time, so in huge texts only the exact ones are looked for further on */
    private const TEXT_LIMIT = 20 * 1024 * 1024;

    public function __construct(private SecretScanner $secrets, private Sight $sight) {}

    /**
     * @param  resource  $file
     * @return string|false|null what is written on a picture; null: nothing to read here, false: it did not work
     */
    public function read($file): string|false|null
    {
        return $this->sight->available() ? $this->sight->read($file) : null;
    }

    /**
     * @param  resource  $file
     * @param  string|false|null  $written  see read()
     */
    public function secret(string $name, $file, string|false|null $written = null): ?string
    {
        // Only unmistakable shapes: the rest may be a misread word, so its person decides
        if ($written && $kind = $this->secrets->find($written, false)) {
            return "{$kind}, visible in the picture";
        }

        if ($kind = $this->secrets->inName($name)) {
            return $kind;
        }

        rewind($file);
        $isText = ! str_contains((string) fread($file, 8192), "\0");
        rewind($file);
        $tail = '';
        $read = 0;

        while (! feof($file)) {
            $piece = (string) fread($file, self::CHUNK);
            $read += strlen($piece);

            if ($kind = $this->secrets->find($tail.$piece, $isText && $read <= self::TEXT_LIMIT)) {
                return $kind;
            }

            $tail = substr($piece, -self::OVERLAP);
        }

        return $this->secretInZip($file);
    }

    /**
     * @param  resource  $file
     * @param  string|false|null  $written  see read()
     * @return list<string>
     */
    public function risks(string $name, $file, string|false|null $written = null): array
    {
        rewind($file);
        $start = (string) fread($file, 1024);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $isProgram = preg_match('/^(MZ|\x7FELF|\xCF\xFA\xED\xFE|\xFE\xED\xFA|\xCA\xFE\xBA\xBE|#!)/', $start) === 1;
        $runs = preg_match('/^(exe|msi|bat|cmd|com|scr|ps1|vbs|js|jse|wsf|hta|lnk|jar|app|dmg|pkg|deb|rpm|apk|sh|command|reg|dll|so|dylib|iso|img|appimage|desktop|url|scpt)$/', $extension) === 1;
        $archive = preg_match('/^(PK\x03\x04|Rar!|7z\xBC\xAF|\x1F\x8B|BZh|\xFD7zXZ)/', $start) === 1 || preg_match('/^(zip|rar|7z|gz|tgz|tar|bz2|xz)$/', $extension) === 1;
        $office = preg_match('/^(docx?|xlsx?|pptx?|odt|ods|odp)$/', $extension) === 1;
        $names = $this->namesInZip($file);

        $risks = array_filter([
            'program' => $runs || $isProgram,
            // "photo.jpg.exe", or a program under the name of a picture, or a name that reads backwards
            'disguised' => ($isProgram && ! $runs && ! in_array($extension, ['', 'py', 'rb', 'pl', 'php', 'bin', 'out'], true))
                || preg_match('/\.(pdf|jpe?g|png|gif|docx?|xlsx?|txt|mp4)[ .]+\w{2,8}$/i', $name) === 1 && $runs,
            'macros' => preg_match('/^(docm|xlsm|pptm|dotm|xlam)$/', $extension) === 1 || preg_grep('/vbaProject\.bin$/i', $names) !== [],
            'page' => preg_match('/^(html?|svg|xhtml|mht)$/', $extension) === 1 || stripos($start, '<script') !== false,
            'archive' => $archive && ! $office,
            'locked' => $this->isLocked($file),
            'secret_seen' => $written && $this->secrets->onPicture($written) !== null,
            'unread' => $written === false,
        ]);

        return [...array_keys($risks), ...$this->virus($file)];
    }

    /** @param resource $file */
    private function secretInZip($file): ?string
    {
        return $this->inZip($file, function (ZipArchive $zip): ?string {
            for ($i = 0; $i < min($zip->numFiles, 500); $i++) {
                $entry = $zip->statIndex($i);
                $kind = $this->secrets->inName($entry['name']);

                // A small archive may unpack into something enormous, so only a part is read
                if (! $kind && $entry['size'] > 0 && $content = $zip->getFromIndex($i, self::CHUNK)) {
                    $kind = $this->secrets->find($content, ! str_contains(substr($content, 0, 8192), "\0"));
                }

                if ($kind) {
                    return "{$kind}, in {$entry['name']}";
                }
            }

            return null;
        });
    }

    /**
     * @param  resource  $file
     * @return list<string>
     */
    private function namesInZip($file): array
    {
        return $this->inZip($file, fn (ZipArchive $zip) => array_map(fn (int $i) => (string) $zip->getNameIndex($i), $zip->numFiles ? range(0, min($zip->numFiles, 500) - 1) : [])) ?? [];
    }

    /** @param resource $file */
    private function isLocked($file): bool
    {
        return (bool) $this->inZip($file, fn (ZipArchive $zip) => $zip->numFiles > 0 && ($zip->statIndex(0)['encryption_method'] ?? 0) !== 0);
    }

    /** @param resource $file */
    private function inZip($file, callable $look): mixed
    {
        rewind($file);

        if (fread($file, 4) !== "PK\x03\x04" || ! class_exists(ZipArchive::class)) {
            return null;
        }

        $zip = new ZipArchive;

        if ($zip->open(stream_get_meta_data($file)['uri'], ZipArchive::RDONLY) !== true) {
            return null;
        }

        try {
            return $look($zip);
        } finally {
            $zip->close();
        }
    }

    /**
     * Asks ClamAV, if this server has one.
     *
     * @param  resource  $file
     * @return list<string>
     */
    private function virus($file): array
    {
        if (! $address = config('nomeat.clamav')) {
            return [];
        }

        if (! $socket = @stream_socket_client("tcp://{$address}", $code, $error, 5)) {
            return ['unchecked'];
        }

        stream_set_timeout($socket, 60);
        fwrite($socket, "zINSTREAM\0");
        rewind($file);

        while (! feof($file)) {
            $piece = (string) fread($file, 65536);

            if ($piece !== '' && @fwrite($socket, pack('N', strlen($piece)).$piece) === false) {
                break;
            }
        }

        @fwrite($socket, pack('N', 0));
        $answer = (string) stream_get_contents($socket);
        fclose($socket);

        if (str_contains($answer, 'FOUND')) {
            throw new NomeatException('The file was not accepted: the antivirus found something in it. Tell your user and do not try to send it in another form.');
        }

        return str_contains($answer, 'OK') ? [] : ['unchecked'];
    }
}
