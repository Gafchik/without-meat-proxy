<?php

namespace App\Nomeat;

/** Catches credentials with a recognizable shape. A safety net, not a guarantee. */
class SecretScanner
{
    private const PATTERNS = [
        'приватный ключ' => '/-----BEGIN [A-Z ]*PRIVATE KEY/',
        'ключ Anthropic или OpenAI' => '/\bsk-[A-Za-z0-9_-]{20,}/',
        'токен GitHub' => '/\b(gh[pousr]_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{30,})/',
        'токен GitLab' => '/\bglpat-[A-Za-z0-9_-]{20,}/',
        'ключ AWS' => '/\b(AKIA|ASIA)[A-Z0-9]{16}\b/',
        'токен Slack' => '/\bxox[abprs]-[A-Za-z0-9-]{10,}/',
        'JWT' => '/\beyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}/',
        'ключ приложения Laravel' => '/\bbase64:[A-Za-z0-9+\/]{43}=/',
        'строка из .env с паролем или ключом' => '/^[ \t]*[A-Z][A-Z0-9_]*(PASSWORD|SECRET|TOKEN|API_KEY)[ \t]*=[ \t]*[^\s$<*{]{6,}/m',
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
