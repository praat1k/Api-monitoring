<?php
declare(strict_types=1);

namespace HealthAlpha\Core;

use PDO;

final class Auth
{
    public const ROLES = [
        'super_admin' => 'Super Admin',
        'developer' => 'Developer / Architect',
        'qa_engineer' => 'QA / Test Engineer',
        'devops_sre' => 'DevOps / SRE',
        'viewer' => 'Viewer / Stakeholder',
    ];

    private const PERMISSIONS = [
        'super_admin' => ['*'],
        'developer' => [
            'workspace.create', 'workspace.edit', 'workspace.view',
            'environment.manage', 'collection.manage', 'workbench.run',
            'flow.manage', 'flow.run', 'monitor.manage', 'monitor.view',
            'incident.view', 'alert.manage', 'status_page.manage', 'report.export',
        ],
        'qa_engineer' => [
            'workspace.view', 'collection.manage', 'workbench.run',
            'flow.manage', 'flow.run', 'monitor.view', 'monitor.manage',
            'incident.view', 'report.export',
        ],
        'devops_sre' => [
            'workspace.view', 'monitor.view', 'monitor.manage',
            'incident.view', 'incident.manage', 'alert.manage',
            'maintenance.manage', 'status_page.manage', 'report.export',
        ],
        'viewer' => [
            'workspace.view', 'monitor.view', 'incident.view', 'status_page.view', 'report.export',
        ],
    ];

    public static function user(): ?array
    {
        if (empty($_SESSION['user_id'])) {
            return null;
        }

        static $cached = null;
        if ($cached !== null && (int)$cached['id'] === (int)$_SESSION['user_id']) {
            return $cached;
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT id, name, email, role, two_factor_enabled, status, last_login_at, created_at FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => (int)$_SESSION['user_id']]);
        $user = $stmt->fetch();

        if (!$user || $user['status'] !== 'active') {
            unset($_SESSION['user_id']);
            return null;
        }

        $cached = $user;
        return $user;
    }

    public static function requireAuth(): array
    {
        $user = self::user();
        if (!$user) {
            Response::json(['error' => 'Authentication required'], 401);
        }
        return $user;
    }

    public static function effectiveRole(array $user, ?int $workspaceId = null): string
    {
        if ($user['role'] === 'super_admin') {
            return 'super_admin';
        }
        if ($workspaceId !== null) {
            $stmt = Database::getConnection()->prepare(
                'SELECT role FROM workspace_members WHERE workspace_id = :ws AND user_id = :uid LIMIT 1'
            );
            $stmt->execute(['ws' => $workspaceId, 'uid' => (int)$user['id']]);
            $row = $stmt->fetch();
            if ($row && !empty($row['role'])) {
                return $row['role'];
            }
        }
        return $user['role'];
    }

    public static function can(string $permission, ?int $workspaceId = null): bool
    {
        $user = self::user();
        if (!$user) {
            return false;
        }
        $role = self::effectiveRole($user, $workspaceId);
        $allowed = self::PERMISSIONS[$role] ?? [];
        return in_array('*', $allowed, true) || in_array($permission, $allowed, true);
    }

    public static function requirePermission(string $permission, ?int $workspaceId = null): array
    {
        $user = self::requireAuth();
        if (!self::can($permission, $workspaceId)) {
            Response::json([
                'error' => 'Forbidden: insufficient RBAC permissions (' . $permission . ')',
                'role' => self::effectiveRole($user, $workspaceId),
            ], 403);
        }
        return $user;
    }

    public static function requireWorkspaceAccess(int $workspaceId, string $permission = 'workspace.view'): array
    {
        $user = self::requireAuth();
        if ($user['role'] !== 'super_admin') {
            $stmt = Database::getConnection()->prepare(
                'SELECT id FROM workspaces WHERE id = :ws AND owner_id = :uid
                 UNION
                 SELECT workspace_id AS id FROM workspace_members WHERE workspace_id = :ws2 AND user_id = :uid2
                 LIMIT 1'
            );
            $stmt->execute([
                'ws' => $workspaceId, 'uid' => (int)$user['id'],
                'ws2' => $workspaceId, 'uid2' => (int)$user['id'],
            ]);
            if (!$stmt->fetch()) {
                // Viewers can view all workspaces if global viewer or assigned; let's verify membership
                if ($user['role'] !== 'viewer') {
                    Response::json(['error' => 'Access denied to workspace'], 403);
                }
            }
        }
        return self::requirePermission($permission, $workspaceId);
    }

    public static function audit(string $action, string $entityType, ?string $entityId = null, array $details = [], ?int $workspaceId = null): void
    {
        $userId = $_SESSION['user_id'] ?? null;
        try {
            $stmt = Database::getConnection()->prepare(
                'INSERT INTO audit_logs (user_id, workspace_id, action, entity_type, entity_id, details_json, ip_address)
                 VALUES (:uid, :ws, :action, :etype, :eid, :details, :ip)'
            );
            $stmt->execute([
                'uid' => $userId ? (int)$userId : null,
                'ws' => $workspaceId,
                'action' => $action,
                'etype' => $entityType,
                'eid' => $entityId,
                'details' => json_encode($details, JSON_UNESCAPED_SLASHES),
                'ip' => Security::clientIp(),
            ]);
        } catch (\Throwable $e) {
            // Non-blocking audit failure
        }
    }
}
