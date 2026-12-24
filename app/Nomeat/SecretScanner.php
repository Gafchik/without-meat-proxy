<?php

namespace App\Nomeat;

/**
 * Notices passwords and keys before they leave for somebody else. It cannot catch everything, so it is the
 * second net: the first one is that messages to new people and all files wait for their user.
 */
class SecretScanner
{
    /** Shapes that hardly ever appear by accident, so even binary files are checked for them. */
    private const EXACT = [
        'private key' => '/-----BEGIN [A-Z ]*PRIVATE KEY|PuTTY-User-Key-File-\d|AGE-SECRET-KEY-1[A-Z0-9]{20,}/',
        'Anthropic or OpenAI key' => '/\bsk-[A-Za-z0-9_-]{20,}/',
        'GitHub token' => '/\b(gh[pousr]_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{30,})/',
        'GitLab token' => '/\bglpat-[A-Za-z0-9_-]{20,}/',
        'AWS key' => '/\b(AKIA|ASIA)[A-Z0-9]{16}\b/',
        'Google key' => '/\bAIza[A-Za-z0-9_-]{35}|\bya29\.[A-Za-z0-9_-]{20,}|"private_key_id"\s*:/',
        'Stripe key' => '/\b(sk|rk|whsec)_(live|test)?_?[A-Za-z0-9]{24,}/',
        'package registry token' => '/\bnpm_[A-Za-z0-9]{36}|\bpypi-[A-Za-z0-9_-]{40,}/',
        'Telegram bot token' => '/\b\d{8,10}:AA[A-Za-z0-9_-]{33}/',
        'Slack token' => '/\bxox[abeprs]-[A-Za-z0-9-]{10,}|hooks\.slack\.com\/services\/T[A-Z0-9]+\/B[A-Z0-9]+\/\w+/',
        'service token' => '/\b(hf_[A-Za-z0-9]{30,}|dop_v1_[a-f0-9]{60,}|SG\.[\w-]{20,}\.[\w-]{20,}|hvs\.[\w-]{20,}|y0_[\w-]{30,}|AQVN[\w-]{30,})/',
        'JWT' => '/\beyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}/',
        'nomeat key' => '/\b\d+\|[A-Za-z0-9]{40,}/',
        'one-time nomeat link' => '#/(connect|setup)/[A-Za-z0-9]{48}#',
        'private nomeat link' => '#[?&]signature=[0-9a-f]{64}|/wake/\d+/[0-9a-f]{40}#',
        'Laravel app key' => '/\bbase64:[A-Za-z0-9+\/]{43}=/',
    ];

    /** Shapes that make sense only in text. */
    private const TEXT = [
        '.env line with a password or key' => '/^[ \t]*(export[ \t]+)?[A-Z][A-Z0-9_]*(PASSWORD|PASSWD|PASS|SECRET|TOKEN|API_?KEY|ACCESS_KEY|PRIVATE_KEY)[A-Z0-9_]*[ \t]*=[ \t]*["\']?[^\s$<*{"\']{6,}/m',
        'address with a password' => '#\b[a-z][a-z0-9+.-]{1,20}://[^\s/:@]*:[^\s/@<>*${}]{3,}@[\w.-]+#i',
        'authorization header' => '/\b(authorization|x-api-key|cookie)["\']?\s*[:=]\s*["\']?((bearer|basic|token)\s+)?[\w.+\/=~%-]{20,}/i',
        'cloud storage key' => '/\bAccountKey=[A-Za-z0-9+\/=]{40,}/',
        'key of a cluster' => '/\bclient-key-data:\s*[A-Za-z0-9+\/=]{40,}/',
        '.netrc line' => '/\bmachine\s+\S+\s+login\s+\S+\s+password\s+\S+/i',
        'password hash' => '#\$(2[aby]|5|6|y|argon2id?)\$[\w./$=,+-]{20,}#',
    ];

    /** "password: …" in any language spoken here. The value has to look like one: letters together with digits. */
    private const NAMED = '/(?<![\pL\pN])(парол[ья]\w*|пасс|password|passwd|passphrase|pwd|pass|secret|token|api[ _-]?key|секрет|токен|ключ)["\']?(?:[ \t]+[\pL.]{1,12}){0,3}[ \t]*[:=—-]{1,2}>?[ \t]*["\'`]?(?=[^\s"\'`]*\pL)(?=[^\s"\'`]*\d)([^\s"\'`<>(){}\[\]$,;]{8,})/iu';

    /** @param bool $text false: a binary file, where only exact shapes mean anything */
    public function find(string $text, bool $isText = true): ?string
    {
        return $this->plain($text, $isText) ?? ($isText ? $this->encoded($text) : null);
    }

    /** Letters are misread and long keys fall apart, so here their beginnings are enough. */
    public function onPicture(string $text): ?string
    {
        return $this->find($text) ?? (preg_match('/\bgh[pousr]_\w{4}|github_pat_|glpat-|\bAKIA\w{6}|\bsk-(ant|proj|or)\b|\bxox[abeprs]-|\beyJ\w{12}|PRIVATE KEY-|\bsk_live|\bAIza\w{8}/', $text) === 1 ? 'the beginning of a key' : null);
    }

    /** A file that is a secret as a whole, judged by its name. */
    public function inName(string $name): ?string
    {
        return preg_match('/(^|[\/\\\\])(\.env(?!\.(example|sample|dist|template)$)[\w.-]*|id_(rsa|dsa|ecdsa|ed25519)|\.netrc|\.pgpass|\.htpasswd|credentials|\.npmrc|\.git-credentials|[^\/\\\\]*\.(pem|key|p12|pfx|kdbx?|ppk|jks|keystore|ovpn))$/i', $name) === 1
            ? 'a file that keeps passwords or keys' : null;
    }

    private function plain(string $text, bool $isText): ?string
    {
        foreach ($isText ? [...self::EXACT, ...self::TEXT] : self::EXACT as $kind => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return $kind;
            }
        }

        if (! $isText) {
            return null;
        }

        return match (true) {
            preg_match(self::NAMED, mb_scrub($text)) === 1 => 'a password or key next to its name',
            $this->hasCard($text) => 'bank card number',
            default => null,
        };
    }

    /** The usual trick, and an honest accident too: the same thing in base64 or hex. */
    private function encoded(string $text): ?string
    {
        preg_match_all('#[A-Za-z0-9+/_-]{24,}={0,2}#', $text, $pieces);

        foreach (array_slice($pieces[0], 0, 200) as $piece) {
            $tries = [base64_decode(strtr($piece, '-_', '+/'), true), strlen($piece) % 2 === 0 && ctype_xdigit($piece) ? hex2bin($piece) : false];

            foreach ($tries as $decoded) {
                if ($decoded && preg_match('/[^\P{C}\s]/u', $decoded) === 0 && $kind = $this->plain($decoded, true)) {
                    return "{$kind}, encoded";
                }
            }
        }

        return null;
    }

    private function hasCard(string $text): bool
    {
        preg_match_all('/(?<!\d)(?:\d{4}[ -]){3}\d{4}(?!\d)|(?:card|карт)\D{0,20}(\d{16})(?!\d)/iu', mb_scrub($text), $found);

        foreach ($found[0] as $number) {
            $sum = 0;

            foreach (str_split(strrev(preg_replace('/\D/', '', $number))) as $i => $digit) {
                $value = (int) $digit * ($i % 2 ? 2 : 1);
                $sum += $value > 9 ? $value - 9 : $value;
            }

            if ($sum % 10 === 0) {
                return true;
            }
        }

        return false;
    }
}
