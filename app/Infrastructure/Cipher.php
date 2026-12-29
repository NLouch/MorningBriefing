<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure;

/** AEAD helpers. New data uses OpenSSL AES-256-GCM whenever it exists, so the web and CLI builds agree. */
final class Cipher
{
    public const AES_NONCE_BYTES = 12;
    public const AES_TAG_BYTES = 16;
    private const AES = 'aes-256-gcm';

    public readonly bool $openssl;
    public readonly bool $sodium;

    public function __construct(?bool $openssl = null, ?bool $sodium = null)
    {
        $this->openssl = ($openssl ?? true) && function_exists('openssl_encrypt') && in_array(self::AES, openssl_get_cipher_methods(), true);
        $this->sodium = ($sodium ?? true) && function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt') && function_exists('sodium_crypto_secretbox');
    }

    public function available(): bool
    {
        return $this->openssl || $this->sodium;
    }

    public function label(): string
    {
        return match (true) {
            $this->openssl => 'AES-256-GCM via OpenSSL',
            $this->sodium => 'libsodium',
            default => 'none',
        };
    }

    public function describe(): string
    {
        return 'openssl ' . ($this->openssl ? 'present' : 'missing') . ', sodium ' . ($this->sodium ? 'present' : 'missing') . ', encryption ' . $this->label();
    }

    /** @return array{nonce: string, ciphertext: string} Ciphertext ends with the 16-byte tag. */
    public function sealAes(#[\SensitiveParameter] string $plain, string $aad, #[\SensitiveParameter] string $key): array
    {
        $nonce = random_bytes(self::AES_NONCE_BYTES);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::AES, $key, OPENSSL_RAW_DATA, $nonce, $tag, $aad, self::AES_TAG_BYTES);
        if (!is_string($cipher) || strlen($tag) !== self::AES_TAG_BYTES) {
            throw new \RuntimeException('Encryption failed.');
        }
        return ['nonce' => $nonce, 'ciphertext' => $cipher . $tag];
    }

    public function openAes(string $ciphertext, string $aad, string $nonce, #[\SensitiveParameter] string $key): ?string
    {
        if (!$this->openssl || strlen($nonce) !== self::AES_NONCE_BYTES || strlen($ciphertext) < self::AES_TAG_BYTES) {
            return null;
        }
        $plain = openssl_decrypt(
            substr($ciphertext, 0, -self::AES_TAG_BYTES),
            self::AES,
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            substr($ciphertext, -self::AES_TAG_BYTES),
            $aad,
        );
        return is_string($plain) ? $plain : null;
    }
}
