<?php

namespace App\Nomeat;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** The second check on signing in: a code from an app (RFC 6238), or one of the one-time codes kept on paper. */
class SecondFactor
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const STEP = 30;

    private const CODES = 8;

    public function __construct(private Journal $journal) {}

    public function enabled(User $user): bool
    {
        return $user->two_factor_secret !== null;
    }

    public function newSecret(): string
    {
        return implode('', array_map(fn () => self::ALPHABET[random_int(0, 31)], range(1, 32)));
    }

    /** What an authenticator app reads from the QR code. */
    public function address(User $user, string $secret): string
    {
        return 'otpauth://totp/'.rawurlencode("nomeat:{$user->handle}")."?secret={$secret}&issuer=nomeat";
    }

    public function code(string $secret, ?int $step = null): string
    {
        $bits = implode('', array_map(fn (string $char) => str_pad(decbin(strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT), str_split($secret)));
        $key = implode('', array_map(fn (string $byte) => chr(bindec($byte)), array_filter(str_split($bits, 8), fn (string $byte) => strlen($byte) === 8)));
        $hash = hash_hmac('sha1', pack('J', $step ?? $this->step()), $key, true);
        $number = unpack('N', substr($hash, ord($hash[19]) & 0x0F, 4))[1] & 0x7FFFFFFF;

        return str_pad((string) ($number % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /** Null switches it off. */
    public function set(User $user, ?string $secret): void
    {
        $user->update(['two_factor_secret' => $secret]);
        $this->journal->add($user, $secret === null ? 'second_factor_off' : 'second_factor_on');
    }

    public function matches(User $user, string $secret, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code);

        // Clocks of phones are a little off, so the neighbours count too
        foreach ([0, -1, 1] as $shift) {
            $step = $this->step() + $shift;

            // Seen over a shoulder, a code must not work for the second time
            if (hash_equals($this->code($secret, $step), $code)) {
                return Cache::add("nomeat:totp:{$user->id}:{$step}", true, self::STEP * 4);
            }
        }

        return false;
    }

    /** A code from the app or one of the spare ones. */
    public function passes(User $user, string $code): bool
    {
        return ($this->enabled($user) && $this->matches($user, $user->two_factor_secret, $code)) || $this->spend($user, $code);
    }

    /** @return list<string> shown once; new ones replace the old ones */
    public function newCodes(User $user): array
    {
        $codes = array_map(fn () => strtolower(implode('-', str_split(substr($this->newSecret(), 0, 12), 4))), range(1, self::CODES));
        $user->update(['recovery_codes' => array_map($this->hash(...), $codes)]);
        $this->journal->add($user, 'recovery_codes_made');

        return $codes;
    }

    /** Each spare code works once. */
    public function spend(User $user, string $code): bool
    {
        $hash = $this->hash($code);
        $spent = DB::transaction(function () use ($user, $hash) {
            $fresh = User::lockForUpdate()->find($user->id);
            $left = array_values(array_filter($fresh->recovery_codes ?? [], fn (string $known) => ! hash_equals($known, $hash)));

            if (count($left) === count($fresh->recovery_codes ?? [])) {
                return false;
            }

            return $fresh->update(['recovery_codes' => $left]);
        });

        if ($spent) {
            $user->refresh();
            $this->journal->add($user, 'recovery_code_used', ['left' => count($user->recovery_codes)]);
        }

        return $spent;
    }

    private function step(): int
    {
        return intdiv(now()->getTimestamp(), self::STEP);
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', strtolower(preg_replace('/[^A-Za-z0-9]/', '', $code)), config('app.key'));
    }
}
