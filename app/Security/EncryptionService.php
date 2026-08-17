<?php

declare(strict_types=1);

namespace App\Security;

final class EncryptionService
{
    private const CIPHER = 'aes-256-gcm';
    private const FORMAT = 'pdm:v1';
    private const NONCE_BYTES = 12;
    private const TAG_BYTES = 16;

    /** @var array<string, string> Binary keys indexed by key id. */
    private array $keys = [];

    /**
     * @param array<string, string> $encodedKeys Base64-prefixed 256-bit keys.
     */
    public function __construct(array $encodedKeys, private readonly string $primaryKeyId)
    {
        if (! preg_match('/\A[a-zA-Z0-9._-]{1,64}\z/', $primaryKeyId)) {
            throw new CryptoException('The primary encryption key id is invalid.');
        }

        foreach ($encodedKeys as $keyId => $encodedKey) {
            if (! is_string($keyId) || ! preg_match('/\A[a-zA-Z0-9._-]{1,64}\z/', $keyId)) {
                throw new CryptoException('An encryption key id is invalid.');
            }

            $this->keys[$keyId] = $this->decodeConfiguredKey($encodedKey);
        }

        if (! isset($this->keys[$primaryKeyId])) {
            throw new CryptoException('The primary encryption key is not configured.');
        }
    }

    public function encrypt(string $plaintext, string $context = 'database'): string
    {
        $this->assertContext($context);

        $nonce = random_bytes(self::NONCE_BYTES);
        $tag   = '';
        $aad   = $this->additionalAuthenticatedData($this->primaryKeyId, $context);

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $this->keys[$this->primaryKeyId],
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $aad,
            self::TAG_BYTES,
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_BYTES) {
            throw new CryptoException('Encryption failed.');
        }

        return implode(':', [
            self::FORMAT,
            $this->primaryKeyId,
            $this->base64UrlEncode($nonce),
            $this->base64UrlEncode($tag),
            $this->base64UrlEncode($ciphertext),
        ]);
    }

    public function decrypt(string $payload, string $context = 'database'): string
    {
        $this->assertContext($context);

        $parts = explode(':', $payload, 6);

        if (count($parts) !== 6 || $parts[0] !== 'pdm' || $parts[1] !== 'v1') {
            throw new CryptoException('Encrypted value has an unsupported format.');
        }

        [, , $keyId, $encodedNonce, $encodedTag, $encodedCiphertext] = $parts;

        if (! isset($this->keys[$keyId])) {
            throw new CryptoException('Encrypted value references an unavailable key.');
        }

        $nonce     = $this->base64UrlDecode($encodedNonce);
        $tag       = $this->base64UrlDecode($encodedTag);
        $ciphertext = $this->base64UrlDecode($encodedCiphertext);

        if (strlen($nonce) !== self::NONCE_BYTES || strlen($tag) !== self::TAG_BYTES) {
            throw new CryptoException('Encrypted value is malformed.');
        }

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $this->keys[$keyId],
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $this->additionalAuthenticatedData($keyId, $context),
        );

        if ($plaintext === false) {
            throw new CryptoException('Encrypted value failed authentication.');
        }

        return $plaintext;
    }

    public function keyId(string $payload): string
    {
        $parts = explode(':', $payload, 4);

        if (count($parts) !== 4 || $parts[0] !== 'pdm' || $parts[1] !== 'v1') {
            throw new CryptoException('Encrypted value has an unsupported format.');
        }

        return $parts[2];
    }

    private function decodeConfiguredKey(string $encodedKey): string
    {
        if (! str_starts_with($encodedKey, 'base64:')) {
            throw new CryptoException('Encryption keys must use the base64: prefix.');
        }

        $key = base64_decode(substr($encodedKey, 7), true);

        if ($key === false || strlen($key) !== 32) {
            throw new CryptoException('Encryption keys must decode to exactly 32 bytes.');
        }

        return $key;
    }

    private function additionalAuthenticatedData(string $keyId, string $context): string
    {
        return self::FORMAT . ':' . $keyId . ':' . $context;
    }

    private function assertContext(string $context): void
    {
        if ($context === '' || strlen($context) > 255) {
            throw new CryptoException('Encryption context must contain between 1 and 255 bytes.');
        }
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        if (! preg_match('/\A[A-Za-z0-9_-]*\z/', $value)) {
            throw new CryptoException('Encrypted value contains invalid encoding.');
        }

        $padding = (4 - (strlen($value) % 4)) % 4;
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', $padding), true);

        if ($decoded === false) {
            throw new CryptoException('Encrypted value contains invalid encoding.');
        }

        return $decoded;
    }
}
