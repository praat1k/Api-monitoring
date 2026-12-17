<?php
declare(strict_types=1);

namespace HealthAlpha\Controllers;

use HealthAlpha\Core\Auth;
use HealthAlpha\Core\Database;
use HealthAlpha\Core\Response;
use HealthAlpha\Services\EncryptionService;

final class WorkspaceController
{
    private static function jsonBody(): array
    {
        return json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
    }

    public static function index(): void
    {
        $user = Auth::requireAuth();
        $pdo = Database::getConnection();

        if ($user['role'] === 'super_admin' || $user['role'] === 'viewer') {
            $stmt = $pdo->query(
                'SELECT w.*, u.name AS owner_name,
                        (SELECT COUNT(*) FROM monitors m WHERE m.workspace_id = w.id) AS monitor_count,
                        (SELECT COUNT(*) FROM api_endpoints e WHERE e.workspace_id = w.id) AS endpoint_count
                 FROM workspaces w
                 JOIN users u ON u.id = w.owner_id
                 ORDER BY w.id ASC'
            );
            $rows = $stmt->fetchAll();
        } else {
            $stmt = $pdo->prepare(
                'SELECT DISTINCT w.*, u.name AS owner_name,
                        (SELECT COUNT(*) FROM monitors m WHERE m.workspace_id = w.id) AS monitor_count,
                        (SELECT COUNT(*) FROM api_endpoints e WHERE e.workspace_id = w.id) AS endpoint_count
                 FROM workspaces w
                 JOIN users u ON u.id = w.owner_id
                 LEFT JOIN workspace_members wm ON wm.workspace_id = w.id AND wm.user_id = :uid
                 WHERE w.owner_id = :uid2 OR wm.user_id IS NOT NULL
                 ORDER BY w.id ASC'
            );
            $stmt->execute(['uid' => (int)$user['id'], 'uid2' => (int)$user['id']]);
            $rows = $stmt->fetchAll();
        }

        foreach ($rows as &$r) {
            $r['effective_role'] = Auth::effectiveRole($user, (int)$r['id']);
        }
        Response::json(['workspaces' => $rows]);
    }

    public static function create(): void
    {
        $user = Auth::requirePermission('workspace.create');
        $body = self::jsonBody();
        $name = trim((string)($body['name'] ?? ''));
        $desc = trim((string)($body['description'] ?? ''));
        if ($name === '') {
            Response::json(['error' => 'Workspace name is required'], 422);
        }

        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)) ?? 'workspace', '-');
        $slug .= '-' . substr(bin2hex(random_bytes(3)), 0, 4);

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('INSERT INTO workspaces (name, slug, owner_id, description) VALUES (:name, :slug, :owner, :desc)');
        $stmt->execute(['name' => $name, 'slug' => $slug, 'owner' => (int)$user['id'], 'desc' => $desc]);
        $wsId = (int)$pdo->lastInsertId();

        $pdo->prepare('INSERT INTO workspace_members (workspace_id, user_id, role) VALUES (:ws, :uid, :role)')
            ->execute(['ws' => $wsId, 'uid' => (int)$user['id'], 'role' => $user['role']]);

        // Create default Dev & Production environments
        $enc = new EncryptionService();
        $envStmt = $pdo->prepare('INSERT INTO environments (workspace_id, name, variables_json_encrypted, is_default) VALUES (:ws, :name, :enc, :def)');
        $envStmt->execute(['ws' => $wsId, 'name' => 'Dev', 'enc' => $enc->encryptJson([]), 'def' => 1]);
        $envStmt->execute(['ws' => $wsId, 'name' => 'Production', 'enc' => $enc->encryptJson([]), 'def' => 0]);

        Auth::audit('workspace.create', 'workspace', (string)$wsId, ['name' => $name], $wsId);
        Response::json(['id' => $wsId, 'slug' => $slug, 'name' => $name], 201);
    }

    public static function environments(array $params): void
    {
        $wsId = (int)$params['id'];
        $user = Auth::requireWorkspaceAccess($wsId, 'workspace.view');
        $canManage = Auth::can('environment.manage', $wsId);

        $stmt = Database::getConnection()->prepare('SELECT * FROM environments WHERE workspace_id = :ws ORDER BY is_default DESC, id ASC');
        $stmt->execute(['ws' => $wsId]);
        $envs = $stmt->fetchAll();

        $enc = new EncryptionService();
        $result = [];
        foreach ($envs as $env) {
            $vars = $enc->decryptJson((string)$env['variables_json_encrypted']);
            $formatted = [];
            foreach ($vars as $k => $v) {
                $isSecret = is_array($v) ? (bool)($v['secret'] ?? false) : str_contains(strtolower((string)$k), 'secret') || str_contains(strtolower((string)$k), 'token') || str_contains(strtolower((string)$k), 'key') || str_contains(strtolower((string)$k), 'pass');
                $val = is_array($v) ? (string)($v['value'] ?? '') : (string)$v;
                $formatted[] = [
                    'key' => $k,
                    'value' => ($isSecret && !$canManage) ? '••••••••' : $val,
                    'secret' => $isSecret,
                ];
            }
            $result[] = [
                'id' => (int)$env['id'],
                'name' => $env['name'],
                'is_default' => (bool)$env['is_default'],
                'variables' => $formatted,
            ];
        }

        Response::json(['environments' => $result]);
    }

    public static function saveEnvironment(array $params): void
    {
        $wsId = (int)$params['id'];
        Auth::requireWorkspaceAccess($wsId, 'environment.manage');
        $body = self::jsonBody();
        $envId = isset($body['id']) ? (int)$body['id'] : 0;
        $name = trim((string)($body['name'] ?? ''));
        $varsList = $body['variables'] ?? [];
        $isDefault = !empty($body['is_default']) ? 1 : 0;

        if ($name === '') {
            Response::json(['error' => 'Environment name required'], 422);
        }

        $varMap = [];
        foreach ($varsList as $item) {
            $k = trim((string)($item['key'] ?? ''));
            if ($k === '') continue;
            $varMap[$k] = [
                'value' => (string)($item['value'] ?? ''),
                'secret' => !empty($item['secret']),
            ];
        }

        $enc = (new EncryptionService())->encryptJson($varMap);
        $pdo = Database::getConnection();

        if ($isDefault === 1) {
            $pdo->prepare('UPDATE environments SET is_default = 0 WHERE workspace_id = :ws')->execute(['ws' => $wsId]);
        }

        if ($envId > 0) {
            $pdo->prepare('UPDATE environments SET name = :name, variables_json_encrypted = :enc, is_default = :def WHERE id = :id AND workspace_id = :ws')
                ->execute(['name' => $name, 'enc' => $enc, 'def' => $isDefault, 'id' => $envId, 'ws' => $wsId]);
        } else {
            $pdo->prepare('INSERT INTO environments (workspace_id, name, variables_json_encrypted, is_default) VALUES (:ws, :name, :enc, :def)')
                ->execute(['ws' => $wsId, 'name' => $name, 'enc' => $enc, 'def' => $isDefault]);
            $envId = (int)$pdo->lastInsertId();
        }

        Auth::audit('environment.save', 'environment', (string)$envId, ['name' => $name], $wsId);
        Response::json(['id' => $envId, 'ok' => true]);
    }

    public static function deleteEnvironment(array $params): void
    {
        $wsId = (int)$params['id'];
        $envId = (int)$params['envId'];
        Auth::requireWorkspaceAccess($wsId, 'environment.manage');
        Database::getConnection()->prepare('DELETE FROM environments WHERE id = :id AND workspace_id = :ws')
            ->execute(['id' => $envId, 'ws' => $wsId]);
        Auth::audit('environment.delete', 'environment', (string)$envId, [], $wsId);
        Response::json(['ok' => true]);
    }

    public static function members(array $params): void
    {
        $wsId = (int)$params['id'];
        Auth::requireWorkspaceAccess($wsId, 'workspace.view');
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'SELECT wm.id, wm.user_id, wm.role, u.name, u.email
             FROM workspace_members wm
             JOIN users u ON u.id = wm.user_id
             WHERE wm.workspace_id = :ws ORDER BY u.name ASC'
        );
        $stmt->execute(['ws' => $wsId]);
        Response::json(['members' => $stmt->fetchAll()]);
    }

    public static function assignMember(array $params): void
    {
        $wsId = (int)$params['id'];
        Auth::requireWorkspaceAccess($wsId, 'workspace.edit');
        $body = self::jsonBody();
        $userId = (int)($body['user_id'] ?? 0);
        $role = (string)($body['role'] ?? 'developer');
        if (!array_key_exists($role, Auth::ROLES) || $userId <= 0) {
            Response::json(['error' => 'Valid user_id and role required'], 422);
        }
        Database::getConnection()->prepare(
            'INSERT INTO workspace_members (workspace_id, user_id, role) VALUES (:ws, :uid, :role)
             ON DUPLICATE KEY UPDATE role = VALUES(role)'
        )->execute(['ws' => $wsId, 'uid' => $userId, 'role' => $role]);
        Auth::audit('workspace.member_assign', 'workspace', (string)$wsId, ['user_id' => $userId, 'role' => $role], $wsId);
        Response::json(['ok' => true]);
    }

    public static function getEnvironmentVariablesMap(int $workspaceId, ?int $envId): array
    {
        $pdo = Database::getConnection();
        if ($envId !== null && $envId > 0) {
            $stmt = $pdo->prepare('SELECT variables_json_encrypted FROM environments WHERE id = :id AND workspace_id = :ws LIMIT 1');
            $stmt->execute(['id' => $envId, 'ws' => $workspaceId]);
        } else {
            $stmt = $pdo->prepare('SELECT variables_json_encrypted FROM environments WHERE workspace_id = :ws ORDER BY is_default DESC, id ASC LIMIT 1');
            $stmt->execute(['ws' => $workspaceId]);
        }
        $row = $stmt->fetch();
        if (!$row) {
            return [];
        }
        $raw = (new EncryptionService())->decryptJson((string)$row['variables_json_encrypted']);
        $flat = [];
        foreach ($raw as $k => $v) {
            $flat[$k] = is_array($v) ? (string)($v['value'] ?? '') : (string)$v;
        }
        return $flat;
    }
}
