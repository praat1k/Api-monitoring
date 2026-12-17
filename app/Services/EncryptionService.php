<?php
declare(strict_types=1);

namespace HealthAlpha\Services;

final class EncryptionService
{
    private string $key;
    private string $cipher;

    public function __construct(?string $key = null, ?string $cipher = null)
    {
        $cfg = require dirname(__DIR__, 2) . '/config/app.php';
        $rawKey = $key ?? $cfg['encryption_key'];
        // Derive deterministic 32-byte key for AES-256
        $this->key = hash('sha256', $rawKey, true);
        $this->cipher = $cipher ?? $cfg['cipher'] ?? 'aes-256-gcm';
    }

    public function encrypt(string $plaintext): string
    {
        if ($this->cipher === 'aes-256-gcm') {
            $iv = random_bytes(12);
            $tag = '';
            $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
            if ($ciphertext === false) {
                throw new \RuntimeException('AES-256-GCM encryption failed');
            }
            return 'gcm:' . base64_encode($iv . $tag . $ciphertext);
        }

        $iv = random_bytes(16);
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-cbc', $this->key, OPENSSL_RAW_DATA, $iv);
        if ($ciphertext === false) {
            throw new \RuntimeException('AES-256-CBC encryption failed');
        }
        $hmac = hash_hmac('sha256', $iv . $ciphertext, $this->key, true);
        return 'cbc:' . base64_encode($iv . $hmac . $ciphertext);
    }

    public function decrypt(string $payload): string
    {
        if ($payload === '') {
            return '';
        }

        if (str_starts_with($payload, 'gcm:')) {
            $raw = base64_decode(substr($payload, 4), true);
            if ($raw === false || strlen($raw) < 28) {
                return '';
            }
            $iv = substr($raw, 0, 12);
            $tag = substr($raw, 12, 16);
            $ciphertext = substr($raw, 28);
            $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag);
            return $plain === false ? '' : $plain;
        }

        if (str_starts_with($payload, 'cbc:')) {
            $raw = base64_decode(substr($payload, 4), true);
            if ($raw === false || strlen($raw) < 48) {
                return '';
            }
            $iv = substr($raw, 0, 16);
            $hmac = substr($raw, 16, 32);
            $ciphertext = substr($raw, 48);
            $calc = hash_hmac('sha256', $iv . $ciphertext, $this->key, true);
            if (!hash_equals($hmac, $calc)) {
                return '';
            }
            $plain = openssl_decrypt($ciphertext, 'aes-256-cbc', $this->key, OPENSSL_RAW_DATA, $iv);
            return $plain === false ? '' : $plain;
        }

        return $payload;
    }

    public function encryptJson(array $data): string
    {
        return $this->encrypt(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');
    }

    public function decryptJson(string $payload): array
    {
        $plain = $this->decrypt($payload);
        if ($plain === '') {
            return [];
        }
        $decoded = json_decode($plain, true);
        return is_array($decoded) ? $decoded : [];
    }
}
