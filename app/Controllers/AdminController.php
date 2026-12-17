<?php
declare(strict_types=1);

namespace HealthAlpha\Controllers;

use HealthAlpha\Core\Auth;
use HealthAlpha\Core\Database;
use HealthAlpha\Core\Response;
use HealthAlpha\Core\Security;
use HealthAlpha\Services\AiProviderService;
use HealthAlpha\Services\AiSecurityHelper;
use HealthAlpha\Services\EncryptionService;

final class AdminController
{
    private static function jsonBody(): array
    {
        return json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
    }

    public static function users(): void
    {
        Auth::requirePermission('*');
        $rows = Database::getConnection()->query(
            'SELECT id, name, email, role, two_factor_enabled, status, last_login_at, created_at FROM users ORDER BY id ASC'
        )->fetchAll();
        Response::json(['users' => $rows]);
    }

    public static function saveUser(): void
    {
        Auth::requirePermission('*');
        $body = self::jsonBody();
        $id = isset($body['id']) ? (int)$body['id'] : 0;
        $name = trim((string)($body['name'] ?? ''));
        $email = strtolower(trim((string)($body['email'] ?? '')));
        $role = (string)($body['role'] ?? 'developer');
        $status = (string)($body['status'] ?? 'active');
        $password = (string)($body['password'] ?? '');

        if ($name === '' || $email === '' || !array_key_exists($role, Auth::ROLES)) {
            Response::json(['error' => 'Valid name, email, and role required'], 422);
        }

        $pdo = Database::getConnection();
        if ($id > 0) {
            $pdo->prepare('UPDATE users SET name = :name, email = :email, role = :role, status = :status WHERE id = :id')
                ->execute(['name' => $name, 'email' => $email, 'role' => $role, 'status' => $status, 'id' => $id]);
            if ($password !== '') {
                $pdo->prepare('UPDATE users SET password_hash = :ph WHERE id = :id')
                    ->execute(['ph' => Security::hashPassword($password), 'id' => $id]);
            }
        } else {
            if (strlen($password) < 8) {
                Response::json(['error' => 'Password (min 8 chars) required for new user'], 422);
            }
            $pdo->prepare('INSERT INTO users (name, email, password_hash, role, status) VALUES (:name, :email, :ph, :role, :status)')
                ->execute(['name' => $name, 'email' => $email, 'ph' => Security::hashPassword($password), 'role' => $role, 'status' => $status]);
            $id = (int)$pdo->lastInsertId();
        }

        Auth::audit('admin.user_save', 'user', (string)$id, ['email' => $email, 'role' => $role]);
        Response::json(['id' => $id, 'ok' => true]);
    }

    public static function settings(): void
    {
        Auth::requirePermission('*');
        $rows = Database::getConnection()->query('SELECT * FROM system_settings')->fetchAll();
        $enc = new EncryptionService();
        $out = [];
        foreach ($rows as $r) {
            if ((int)$r['is_encrypted'] === 1 && !empty($r['setting_value'])) {
                $out[$r['setting_key']] = $enc->decryptJson((string)$r['setting_value']);
            } else {
                $decoded = json_decode((string)$r['setting_value'], true);
                $out[$r['setting_key']] = (json_last_error() === JSON_ERROR_NONE) ? $decoded : $r['setting_value'];
            }
        }
        if (isset($out['ai_config']) && is_array($out['ai_config'])) {
            $rawKey = (string)($out['ai_config']['api_key'] ?? '');
            $out['ai_config']['has_api_key'] = $rawKey !== '';
            $out['ai_config']['masked_key'] = $rawKey !== '' ? AiSecurityHelper::maskSecret($rawKey) : '';
            $out['ai_config']['api_key'] = '';
        }
        Response::json(['settings' => $out]);
    }

    public static function saveSettings(): void
    {
        Auth::requirePermission('*');
        $body = self::jsonBody();
        $pdo = Database::getConnection();
        $enc = new EncryptionService();

        $stmt = $pdo->prepare(
            'INSERT INTO system_settings (setting_key, setting_value, is_encrypted) VALUES (:k, :v, :e)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), is_encrypted = VALUES(is_encrypted)'
        );

        if (isset($body['smtp_config']) && is_array($body['smtp_config'])) {
            $stmt->execute(['k' => 'smtp_config', 'v' => $enc->encryptJson($body['smtp_config']), 'e' => 1]);
        }
        if (isset($body['retention_policy']) && is_array($body['retention_policy'])) {
            $stmt->execute(['k' => 'retention_policy', 'v' => json_encode($body['retention_policy']), 'e' => 0]);
        }
        if (isset($body['ssrf_allowlist'])) {
            $stmt->execute(['k' => 'ssrf_allowlist', 'v' => (string)$body['ssrf_allowlist'], 'e' => 0]);
        }
        if (isset($body['ai_config']) && is_array($body['ai_config'])) {
            $incoming = $body['ai_config'];
            $existingKey = '';
            $curStmt = $pdo->prepare("SELECT setting_value, is_encrypted FROM system_settings WHERE setting_key = 'ai_config' LIMIT 1");
            $curStmt->execute();
            $curRow = $curStmt->fetch();
            if ($curRow && !empty($curRow['setting_value']) && (int)$curRow['is_encrypted'] === 1) {
                $prev = $enc->decryptJson((string)$curRow['setting_value']);
                $existingKey = (string)($prev['api_key'] ?? '');
            }
            $newKey = trim((string)($incoming['api_key'] ?? ''));
            $aiPayload = [
                'provider' => strtolower(trim((string)($incoming['provider'] ?? ''))),
                'model' => trim((string)($incoming['model'] ?? '')),
                'base_url' => rtrim(trim((string)($incoming['base_url'] ?? '')), '/'),
                'api_key' => $newKey !== '' ? $newKey : $existingKey,
            ];
            $stmt->execute(['k' => 'ai_config', 'v' => $enc->encryptJson($aiPayload), 'e' => 1]);
        }

        Auth::audit('admin.settings_save', 'system_settings', 'global');
        Response::json(['ok' => true]);
    }

    public static function auditLogs(): void
    {
        Auth::requirePermission('*');
        $rows = Database::getConnection()->query(
            'SELECT a.*, u.name AS user_name, u.email AS user_email
             FROM audit_logs a
             LEFT JOIN users u ON u.id = a.user_id
             ORDER BY a.id DESC LIMIT 150'
        )->fetchAll();
        Response::json(['audit_logs' => $rows]);
    }

    public static function runWorkerNow(): void
    {
        Auth::requirePermission('*');
        $phpBin = dirname(__DIR__, 2) . '/healthalpha tools/php/bin/php';
        if (!file_exists($phpBin)) {
            $phpBin = PHP_BINARY;
        }
        $worker = dirname(__DIR__, 2) . '/worker/monitor_runner.php';
        $output = shell_exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($worker) . ' --force 2>&1');
        Auth::audit('admin.worker_run', 'worker', 'monitor_runner');
        Response::json(['ok' => true, 'output' => $output]);
    }

    public static function runCleanupNow(): void
    {
        Auth::requirePermission('*');
        $phpBin = dirname(__DIR__, 2) . '/healthalpha tools/php/bin/php';
        if (!file_exists($phpBin)) {
            $phpBin = PHP_BINARY;
        }
        $worker = dirname(__DIR__, 2) . '/worker/cleanup_runner.php';
        $output = shell_exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($worker) . ' 2>&1');
        Auth::audit('admin.cleanup_run', 'worker', 'cleanup_runner');
        Response::json(['ok' => true, 'output' => $output]);
    }

    public static function aiModels(): void
    {
        Auth::requirePermission('*');
        $svc = new AiProviderService();
        $status = $svc->getStatus();
        $models = $svc->listAvailableModels();
        Response::json([
            'provider' => $status['provider'],
            'current_model' => $status['model'],
            'models' => $models,
        ]);
    }
}
