<?php

declare(strict_types=1);

namespace App\Security;

final class SecretRedactionService
{
    private const MASK = '********';

    /**
     * @var list<string>
     */
    private const SECRET_KEYS = [
        'authorization',
        'password',
        'passwd',
        'pwd',
        'token',
        'api_token',
        'api_key',
        'apikey',
        'private_key',
        'private_key_passphrase',
        'passphrase',
        'sudo_password',
        'database_password',
        'db_password',
        'app_key',
        'secret',
    ];

    public function redact(string $value): string
    {
        $patterns = [
            '/-----BEGIN (?:[A-Z0-9 ]*PRIVATE KEY)-----.*?-----END (?:[A-Z0-9 ]*PRIVATE KEY)-----/s',
            '/(?im)(\bAuthorization\s*:\s*(?:Bearer|Basic)\s+)[^\r\n]+/',
            '/(?i)\bBearer\s+[A-Za-z0-9._~+\/-]+={0,2}/',
            '/(?i)(\b(?:password|passwd|pwd|token|(?:api|cloudflare|pelican)[_-]?token|api[_-]?key|app[_-]?key|private[_-]?key[_-]?passphrase|passphrase|sudo[_-]?password|database[_-]?password|db[_-]?password|secret)\b["\']?\s*(?:=|:|=>)\s*)(?:"[^"]*"|\'[^\']*\'|[^\s,;&]+)/',
            '/(?i)(\b[a-z][a-z0-9+.-]*:\/\/[^:\/\s]+:)[^@\s]+(@)/',
        ];

        $replacements = [
            '[REDACTED PRIVATE KEY]',
            '$1' . self::MASK,
            'Bearer ' . self::MASK,
            '$1' . self::MASK,
            '$1' . self::MASK . '$2',
        ];

        return preg_replace($patterns, $replacements, $value) ?? self::MASK;
    }

    /**
     * @param array<string|int, mixed> $metadata
     *
     * @return array<string|int, mixed>
     */
    public function redactMetadata(array $metadata): array
    {
        foreach ($metadata as $key => $value) {
            if (is_string($key) && $this->isSecretKey($key)) {
                $metadata[$key] = self::MASK;

                continue;
            }

            if (is_array($value)) {
                $metadata[$key] = $this->redactMetadata($value);
            } elseif (is_string($value)) {
                $metadata[$key] = $this->redact($value);
            }
        }

        return $metadata;
    }

    private function isSecretKey(string $key): bool
    {
        $normalized = strtolower(str_replace(['-', ' '], '_', $key));

        return in_array($normalized, self::SECRET_KEYS, true)
            || str_ends_with($normalized, '_password')
            || str_ends_with($normalized, '_token')
            || str_ends_with($normalized, '_secret')
            || str_ends_with($normalized, '_api_key');
    }
}
