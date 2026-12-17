<?php
declare(strict_types=1);

namespace HealthAlpha\Services;

use HealthAlpha\Core\Database;

final class AiSecurityHelper
{
    private const SENSITIVE_KEYS = [
        'api_key', 'apikey', 'key_value', 'token', 'access_token', 'refresh_token',
        'id_token', 'secret', 'client_secret', 'password', 'pass', 'authorization',
        'x-api-key', 'x-auth-token', 'cookie', 'set-cookie', 'private_key',
    ];

    public static function maskSecret(?string $value): string
    {
        $str = (string)$value;
        if ($str === '') {
            return '';
        }
        $len = strlen($str);
        if ($len <= 6) {
            return '••••••';
        }
        return substr($str, 0, 3) . '••••' . substr($str, -3);
    }

    /**
     * Collect all secret strings in the active environment and request draft so they can be redacted.
     * @return array<int, string>
     */
    public static function collectKnownSecrets(int $workspaceId, ?int $envId, array $draft = []): array
    {
        $secrets = [];
        try {
            $pdo = Database::getConnection();
            if ($envId !== null && $envId > 0) {
                $stmt = $pdo->prepare('SELECT variables_json_encrypted FROM environments WHERE id = :id AND workspace_id = :ws LIMIT 1');
                $stmt->execute(['id' => $envId, 'ws' => $workspaceId]);
            } else {
                $stmt = $pdo->prepare('SELECT variables_json_encrypted FROM environments WHERE workspace_id = :ws ORDER BY is_default DESC, id ASC LIMIT 1');
                $stmt->execute(['ws' => $workspaceId]);
            }
            $row = $stmt->fetch();
            if ($row && !empty($row['variables_json_encrypted'])) {
                $raw = (new EncryptionService())->decryptJson((string)$row['variables_json_encrypted']);
                foreach ($raw as $k => $v) {
                    $val = is_array($v) ? (string)($v['value'] ?? '') : (string)$v;
                    $isSecret = is_array($v)
                        ? !empty($v['secret'])
                        : self::isSensitiveKey((string)$k);
                    if ($isSecret && strlen($val) >= 4) {
                        $secrets[] = $val;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Best-effort collection
        }

        $auth = $draft['auth'] ?? [];
        if (is_array($auth)) {
            foreach (['token', 'password', 'key_value', 'client_secret'] as $field) {
                if (!empty($auth[$field]) && is_string($auth[$field]) && !str_contains($auth[$field], '{{') && strlen($auth[$field]) >= 4) {
                    $secrets[] = $auth[$field];
                }
            }
        }

        return array_values(array_unique($secrets));
    }

    public static function redactData(mixed $data, array $knownSecrets = []): mixed
    {
        if (is_string($data)) {
            $out = $data;
            foreach ($knownSecrets as $sec) {
                if ($sec !== '' && str_contains($out, $sec)) {
                    $out = str_replace($sec, self::maskSecret($sec), $out);
                }
            }
            // Redact inline Bearer tokens if present
            $out = preg_replace_callback('/(Bearer\s+)([A-Za-z0-9._\-]{8,})/i', function ($m) {
                return $m[1] . self::maskSecret($m[2]);
            }, $out) ?? $out;
            return $out;
        }

        if (!is_array($data)) {
            return $data;
        }

        $redacted = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && self::isSensitiveKey($k) && is_string($v) && $v !== '' && !str_contains($v, '{{')) {
                $redacted[$k] = self::maskSecret($v);
            } elseif (is_array($v) && isset($v['key'], $v['value']) && self::isSensitiveKey((string)$v['key'])) {
                $copy = $v;
                if (is_string($copy['value']) && $copy['value'] !== '' && !str_contains($copy['value'], '{{')) {
                    $copy['value'] = self::maskSecret($copy['value']);
                }
                $redacted[$k] = $copy;
            } else {
                $redacted[$k] = self::redactData($v, $knownSecrets);
            }
        }
        return $redacted;
    }

    public static function redactRequestDraft(array $draft, array $knownSecrets = []): array
    {
        $copy = $draft;
        if (isset($copy['auth']) && is_array($copy['auth'])) {
            foreach (['token', 'password', 'key_value', 'client_secret'] as $f) {
                if (!empty($copy['auth'][$f]) && !str_contains((string)$copy['auth'][$f], '{{')) {
                    $copy['auth'][$f] = self::maskSecret((string)$copy['auth'][$f]);
                }
            }
        }
        if (isset($copy['headers']) && is_array($copy['headers'])) {
            $copy['headers'] = self::redactData($copy['headers'], $knownSecrets);
        }
        if (isset($copy['query_params']) && is_array($copy['query_params'])) {
            $copy['query_params'] = self::redactData($copy['query_params'], $knownSecrets);
        }
        return $copy;
    }

    public static function sanitizeUserInput(string $input): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $input) ?? $input;
        $clean = trim($clean);
        if (strlen($clean) > 4000) {
            $clean = substr($clean, 0, 4000);
        }
        return $clean;
    }

    public static function truncateForModel(string $text, int $maxBytes = 6000): string
    {
        if (strlen($text) <= $maxBytes) {
            return $text;
        }
        return substr($text, 0, $maxBytes) . "\n...[truncated " . (strlen($text) - $maxBytes) . " bytes]";
    }

    /**
     * Enforce per-user AI request rate limit (sliding 60-second window).
     * @return array{allowed: bool, remaining: int, limit: int}
     */
    public static function checkRateLimit(int $userId, int $limitPerMin): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM ai_messages m
             JOIN ai_conversations c ON c.id = m.conversation_id
             WHERE c.user_id = :uid AND m.role = 'user' AND m.created_at >= DATE_SUB(NOW(), INTERVAL 1 MINUTE)"
        );
        $stmt->execute(['uid' => $userId]);
        $count = (int)$stmt->fetchColumn();
        return [
            'allowed' => $count < $limitPerMin,
            'remaining' => max(0, $limitPerMin - $count),
            'limit' => $limitPerMin,
        ];
    }

    private static function isSensitiveKey(string $key): bool
    {
        $lower = strtolower(trim($key));
        foreach (self::SENSITIVE_KEYS as $needle) {
            if ($lower === $needle || str_contains($lower, $needle)) {
                return true;
            }
        }
        return false;
    }
}
