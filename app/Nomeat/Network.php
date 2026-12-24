<?php

namespace App\Nomeat;

/** Whom to count when attempts are limited. One household gets a whole /64 of IPv6, so single addresses mean nothing there. */
class Network
{
    public static function of(?string $ip): string
    {
        $bytes = $ip === null ? false : @inet_pton($ip);

        return match (true) {
            $bytes === false => 'unknown',
            strlen($bytes) === 4 => $ip,
            // ::ffff:1.2.3.4 is an IPv4 address written differently
            str_starts_with($bytes, str_repeat("\0", 10)."\xff\xff") => inet_ntop(substr($bytes, 12)),
            default => inet_ntop(substr($bytes, 0, 8).str_repeat("\0", 8)).'/64',
        };
    }

    public static function current(): string
    {
        return self::of(request()->ip());
    }
}
