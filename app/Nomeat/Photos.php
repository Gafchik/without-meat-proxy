<?php

namespace App\Nomeat;

/** Takes out of a picture what nobody sees in it: the place, the time, the phone, the programs, hidden previews. */
class Photos
{
    /** @return string the same picture without its metadata; anything that is not a sound picture comes back as it was */
    public static function clean(string $bytes): string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => self::jpeg($bytes),
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => self::png($bytes),
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => self::webp($bytes),
            default => $bytes,
        };
    }

    private static function jpeg(string $bytes): string
    {
        $out = "\xFF\xD8";
        $at = 2;
        $length = strlen($bytes);
        $turn = null;

        while ($at + 4 <= $length && $bytes[$at] === "\xFF") {
            $marker = ord($bytes[$at + 1]);

            // From here on goes the picture itself. Whatever is appended after its end is dropped too
            if ($marker === 0xDA) {
                $end = strrpos($bytes, "\xFF\xD9");
                $first = strpos($bytes, "\xFF\xD9", $at);
                $end = $first !== false && str_starts_with(substr($bytes, $first + 2, 2), "\xFF\xD8") ? $first : $end;

                return ($turn === null ? $out : "\xFF\xD8".self::orientation($turn).substr($out, 2))
                    .($end > $at ? substr($bytes, $at, $end - $at + 2) : substr($bytes, $at));
            }

            $size = unpack('n', $bytes, $at + 2)[1];
            $segment = substr($bytes, $at, $size + 2);

            if ($size < 2 || strlen($segment) < $size + 2) {
                break;
            }

            if ($marker === 0xE1) {
                $turn ??= self::turn($segment);
            }

            // Kept: JFIF, the colour profile and the colour transform. Without them the picture looks different
            $needed = $marker < 0xE0 || $marker === 0xE0 || $marker === 0xEE || ($marker === 0xE2 && str_contains(substr($segment, 0, 20), 'ICC_PROFILE'));

            if ($needed && $marker !== 0xFE) {
                $out .= $segment;
            }

            $at += $size + 2;
        }

        return $bytes;
    }

    /** Phones store a photo lying on its side and note that it has to be turned. Only this note survives. */
    private static function turn(string $segment): ?int
    {
        $tiff = substr($segment, 10);

        if (substr($segment, 4, 4) !== 'Exif' || strlen($tiff) < 14) {
            return null;
        }

        [$short, $long] = str_starts_with($tiff, 'II') ? ['v', 'V'] : ['n', 'N'];
        $at = unpack($long, $tiff, 4)[1];

        if ($at + 2 > strlen($tiff)) {
            return null;
        }

        for ($i = 0, $count = unpack($short, $tiff, $at)[1]; $i < $count && $at + 14 + $i * 12 <= strlen($tiff); $i++) {
            if (unpack($short, $tiff, $at + 2 + $i * 12)[1] === 0x0112) {
                $turn = unpack($short, $tiff, $at + 10 + $i * 12)[1];

                return $turn >= 2 && $turn <= 8 ? $turn : null;
            }
        }

        return null;
    }

    private static function orientation(int $turn): string
    {
        $tiff = "MM\0\x2A".pack('Nn', 8, 1).pack('nnNnn', 0x0112, 3, 1, $turn, 0).pack('N', 0);

        return "\xFF\xE1".pack('n', 8 + strlen($tiff))."Exif\0\0".$tiff;
    }

    private static function png(string $bytes): string
    {
        $out = substr($bytes, 0, 8);
        $at = 8;

        while ($at + 12 <= strlen($bytes)) {
            $size = unpack('N', $bytes, $at)[1];
            $type = substr($bytes, $at + 4, 4);

            if ($at + 12 + $size > strlen($bytes)) {
                return $bytes;
            }

            if (! in_array($type, ['tEXt', 'zTXt', 'iTXt', 'eXIf', 'tIME', 'dSIG'], true)) {
                $out .= substr($bytes, $at, 12 + $size);
            }

            if ($type === 'IEND') {
                return $out;
            }

            $at += 12 + $size;
        }

        return $bytes;
    }

    private static function webp(string $bytes): string
    {
        $out = '';
        $at = 12;

        while ($at + 8 <= strlen($bytes)) {
            $type = substr($bytes, $at, 4);
            $size = unpack('V', $bytes, $at + 4)[1];
            $chunk = substr($bytes, $at, 8 + $size + $size % 2);

            if (strlen($chunk) < 8 + $size) {
                return $bytes;
            }

            if ($type === 'VP8X') {
                // The flags promise EXIF and XMP; without the chunks the promise has to go too
                $chunk[8] = chr(ord($chunk[8]) & ~0x0C);
            }

            if ($type !== 'EXIF' && $type !== 'XMP ') {
                $out .= $chunk;
            }

            $at += 8 + $size + $size % 2;
        }

        return 'RIFF'.pack('V', 4 + strlen($out)).'WEBP'.$out;
    }
}
