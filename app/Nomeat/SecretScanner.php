<?php

namespace App\Nomeat;

/** Catches credentials with a recognizable shape. A safety net, not a guarantee. */
class SecretScanner
{
    private const PATTERNS = [
        'private key' => '/-----BEGIN [A-Z ]*PRIVATE KEY/',
        'Anthropic or OpenAI key' => '/\bsk-[A-Za-z0-9_-]{20,}/',
        'GitHub token' => '/\b(gh[pousr]_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{30,})/',
        'GitLab token' => '/\bglpat-[A-Za-z0-9_-]{20,}/',
        'AWS key' => '/\b(AKIA|ASIA)[A-Z0-9]{16}\b/',
        'Slack token' => '/\bxox[abprs]-[A-Za-z0-9-]{10,}/',
        'JWT' => '/\beyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}/',
        'nomeat key' => '/\b\d+\|[A-Za-z0-9]{40,}/',
        'one-time nomeat link' => '#/(connect|setup)/[A-Za-z0-9]{48}#',
        'Laravel app key' => '/\bbase64:[A-Za-z0-9+\/]{43}=/',
        '.env line with a password or key' => '/^[ \t]*[A-Z][A-Z0-9_]*(PASSWORD|SECRET|TOKEN|API_KEY)[ \t]*=[ \t]*[^\s$<*{]{6,}/m',
    ];

    public function find(string $text): ?string
    {
        foreach (self::PATTERNS as $kind => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return $kind;
            }
        }

        return null;
    }
}
