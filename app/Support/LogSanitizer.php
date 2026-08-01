<?php

namespace App\Support;

class LogSanitizer
{
    /**
     * Recursively sanitize log context values by redacting sensitive keys and obvious secrets.
     */
    public static function sanitize(mixed $value): mixed
    {
        if (is_array($value)) {
            $sanitized = [];

            foreach ($value as $key => $item) {
                $sanitized[self::sanitizeKey($key)] = self::sanitize($item);
            }

            return $sanitized;
        }

        if (is_string($value)) {
            return self::sanitizeString($value);
        }

        return $value;
    }

    private static function sanitizeKey(mixed $key): mixed
    {
        if (!is_string($key)) {
            return $key;
        }

        return self::isSensitiveKey($key) ? '[REDACTED]' : $key;
    }

    private static function sanitizeString(string $value): string
    {
        $patterns = [
            '/(api[_-]?key|secret|token|private[_-]?key|mnemonic|seed|password)=([^\s,]+)/i' => '$1=[REDACTED]',
            '/("(?:api[_-]?key|secret|token|private[_-]?key|mnemonic|seed|password)"\s*:\s*")(.*?)(")/i' => '"$1":"[REDACTED]"',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $value = preg_replace($pattern, $replacement, $value) ?? $value;
        }

        return $value;
    }

    private static function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower($key);

        return str_contains($normalized, 'key')
            || str_contains($normalized, 'secret')
            || str_contains($normalized, 'token')
            || str_contains($normalized, 'password')
            || str_contains($normalized, 'mnemonic')
            || str_contains($normalized, 'seed')
            || str_contains($normalized, 'private');
    }
}
