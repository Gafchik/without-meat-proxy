<?php

namespace App\Nomeat;

/** Paths and patterns from the root of a repository, and whether two of them can mean the same file. */
class Paths
{
    /** @return list<string> several when the pattern has alternatives: src/*.{js,vue} */
    public static function normalize(string $path): array
    {
        $path = str_replace('\\', '/', trim($path));

        // Guessing where the repository starts could miss an overlap in silence
        if (preg_match('#^(/|~|[A-Za-z]:/)#', $path)) {
            throw new NomeatException("\"{$path}\" is not a path from the root of the repository. Repeat with paths like app/Orders/OrderService.php, without a leading slash; \".\" means the whole repository.");
        }

        if (substr_count($path, '{') > 2) {
            throw new NomeatException("\"{$path}\" has too many alternatives. List the files or folders separately.");
        }

        if (preg_match('/^(.*?)\{([^{}\/]*,[^{}\/]*)\}(.*)$/', $path, $m)) {
            return array_merge(...array_map(fn ($option) => self::normalize($m[1].$option.$m[3]), explode(',', $m[2])));
        }

        // A line number may follow, as in OrderService.php:142
        $path = preg_replace('/:\d+(-\d+)?$/', '', $path);
        $parts = [];

        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                if (array_pop($parts) === null) {
                    throw new NomeatException("\"{$path}\" leads outside the repository. Give paths from its root.");
                }
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        // Everything in a folder is the folder itself: app/Orders/** means app/Orders
        while ($parts !== [] && in_array(end($parts), ['*', '**'], true)) {
            array_pop($parts);
        }

        return $path === '' ? [] : [implode('/', $parts) ?: '.'];
    }

    public static function overlap(string $a, string $b): bool
    {
        if ($a === $b || $a === '.' || $b === '.') {
            return true;
        }

        return match ([str_contains($a, '*'), str_contains($b, '*')]) {
            [false, false] => self::nested($a, $b),
            [true, false] => self::patternTouches($a, $b),
            [false, true] => self::patternTouches($b, $a),
            [true, true] => self::nested(self::folder($a), self::folder($b))
                && (self::matches(basename($a), basename($b)) || self::matches(basename($b), basename($a))),
        };
    }

    private static function patternTouches(string $pattern, string $path): bool
    {
        if (self::matches($pattern, $path)) {
            return true;
        }

        // A file either matches or not. A folder may hold matches, but *.md alone
        // names no place, and warning about every folder would teach people to ignore it
        $folder = self::folder($pattern);

        return $folder !== '' && ! preg_match('#[^/]\.[^/.]+$#', $path) && self::nested($folder, $path);
    }

    private static function nested(string $a, string $b): bool
    {
        return $a === $b || $a === '' || $b === '' || str_starts_with($a, $b.'/') || str_starts_with($b, $a.'/');
    }

    /** The part of a pattern before the first folder or file with a wildcard. */
    private static function folder(string $pattern): string
    {
        return implode('/', array_slice(explode('/', $pattern), 0, substr_count(strstr($pattern, '*', true), '/')));
    }

    private static function matches(string $pattern, string $path): bool
    {
        // Like in .gitignore, a pattern without folders matches at any depth
        $pattern = str_contains($pattern, '/') ? $pattern : '**/'.$pattern;
        $regex = strtr(preg_quote($pattern, '#'), ['\*\*/' => '(?:.*/)?', '\*\*' => '.*', '\*' => '[^/]*']);

        return preg_match("#^{$regex}(?:/.*)?$#u", $path) === 1;
    }
}
