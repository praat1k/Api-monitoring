<?php
declare(strict_types=1);

return [
    'app_name' => 'HealthAlpha API Monitoring & Testing Platform',
    'company' => 'HealthAlpha Private Limited',
    'env' => getenv('APP_ENV') ?: 'production',
    'url' => getenv('APP_URL') ?: 'http://127.0.0.1:8080',
    'timezone' => 'Asia/Kolkata',
    // 32-byte AES-256 key (hex/raw fallback for local deployment; override via APP_ENCRYPTION_KEY env var)
    'encryption_key' => getenv('APP_ENCRYPTION_KEY') ?: 'ha_apimon_2026_aes256_secret_key_9f8e7d6c5b4a3210',
    'cipher' => 'aes-256-gcm',
    'session_name' => 'healthalpha_apimon_sid',
    'session_lifetime' => 86400,
    'worker_batch_limit' => 150,
    'default_timeout_ms' => 10000,
];
