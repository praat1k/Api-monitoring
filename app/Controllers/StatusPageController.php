<?php
declare(strict_types=1);

namespace HealthAlpha\Controllers;

use HealthAlpha\Core\Auth;
use HealthAlpha\Core\Database;
use HealthAlpha\Core\Response;

final class StatusPageController
{
    private static function jsonBody(): array
    {
        return json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
    }

    public static function index(array $params): void
    {
        $wsId = (int)$params['id'];
        Auth::requireWorkspaceAccess($wsId, 'workspace.view');
        $stmt = Database::getConnection()->prepare('SELECT * FROM status_pages WHERE workspace_id = :ws ORDER BY id DESC');
        $stmt->execute(['ws' => $wsId]);
        $pages = $stmt->fetchAll();
        foreach ($pages as &$p) {
            $p['monitor_ids'] = json_decode((string)$p['monitor_ids_json'], true) ?: [];
        }
        Response::json(['status_pages' => $pages]);
    }

    public static function save(array $params): void
    {
        $wsId = (int)$params['id'];
        Auth::requireWorkspaceAccess($wsId, 'status_page.manage');
        $body = self::jsonBody();

        $spId = isset($body['id']) ? (int)$body['id'] : 0;
        $title = trim((string)($body['title'] ?? ''));
        $slug = trim(preg_replace('/[^a-z0-9-]+/', '-', strtolower((string)($body['slug'] ?? $title))) ?? '', '-');
        if ($title === '' || $slug === '') {
            Response::json(['error' => 'Title and valid slug required'], 422);
        }

        $monitorIds = array_map('intval', $body['monitor_ids'] ?? []);
        $isPublic = isset($body['is_public']) ? (int)(bool)$body['is_public'] : 1;
        $desc = trim((string)($body['description'] ?? ''));
        $color = trim((string)($body['brand_color'] ?? '#0284c7'));

        $pdo = Database::getConnection();
        if ($spId > 0) {
            $pdo->prepare('UPDATE status_pages SET slug = :slug, title = :title, description = :desc, is_public = :pub, monitor_ids_json = :mids, brand_color = :col WHERE id = :id AND workspace_id = :ws')
                ->execute(['slug' => $slug, 'title' => $title, 'desc' => $desc, 'pub' => $isPublic, 'mids' => json_encode($monitorIds), 'col' => $color, 'id' => $spId, 'ws' => $wsId]);
        } else {
            $pdo->prepare('INSERT INTO status_pages (workspace_id, slug, title, description, is_public, monitor_ids_json, brand_color) VALUES (:ws, :slug, :title, :desc, :pub, :mids, :col)')
                ->execute(['ws' => $wsId, 'slug' => $slug, 'title' => $title, 'desc' => $desc, 'pub' => $isPublic, 'mids' => json_encode($monitorIds), 'col' => $color]);
            $spId = (int)$pdo->lastInsertId();
        }
        Auth::audit('status_page.save', 'status_page', (string)$spId, ['slug' => $slug], $wsId);
        Response::json(['id' => $spId, 'slug' => $slug, 'ok' => true]);
    }

    public static function delete(array $params): void
    {
        $wsId = (int)$params['id'];
        $spId = (int)$params['pageId'];
        Auth::requireWorkspaceAccess($wsId, 'status_page.manage');
        Database::getConnection()->prepare('DELETE FROM status_pages WHERE id = :id AND workspace_id = :ws')
            ->execute(['id' => $spId, 'ws' => $wsId]);
        Response::json(['ok' => true]);
    }

    public static function renderPublic(array $params): void
    {
        $slug = trim((string)$params['slug']);
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT sp.*, w.name AS workspace_name FROM status_pages sp JOIN workspaces w ON w.id = sp.workspace_id WHERE sp.slug = :slug LIMIT 1');
        $stmt->execute(['slug' => $slug]);
        $page = $stmt->fetch();

        if (!$page) {
            http_response_code(404);
            echo 'Status page not found';
            return;
        }

        if ((int)$page['is_public'] === 0 && !Auth::user()) {
            http_response_code(403);
            echo 'This is an internal HealthAlpha status page. Please sign in first.';
            return;
        }

        $mids = json_decode((string)$page['monitor_ids_json'], true) ?: [];
        $monitors = [];
        if (!empty($mids)) {
            $placeholders = implode(',', array_fill(0, count($mids), '?'));
            $mStmt = $pdo->prepare("SELECT m.*, e.method, e.url FROM monitors m JOIN api_endpoints e ON e.id = m.endpoint_id WHERE m.id IN ($placeholders)");
            $mStmt->execute(array_map('intval', $mids));
            $monitors = $mStmt->fetchAll();
        } else {
            $mStmt = $pdo->prepare('SELECT m.*, e.method, e.url FROM monitors m JOIN api_endpoints e ON e.id = m.endpoint_id WHERE m.workspace_id = :ws');
            $mStmt->execute(['ws' => (int)$page['workspace_id']]);
            $monitors = $mStmt->fetchAll();
        }

        // Build 30-day daily uptime bars per monitor
        foreach ($monitors as &$m) {
            $bars = [];
            $bStmt = $pdo->prepare(
                'SELECT DATE(checked_at) AS day,
                        COUNT(*) AS total,
                        SUM(CASE WHEN is_success = 1 THEN 1 ELSE 0 END) AS ok,
                        ROUND(AVG(total_ms), 1) AS avg_ms
                 FROM execution_logs
                 WHERE monitor_id = :mid AND checked_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
                 GROUP BY DATE(checked_at)
                 ORDER BY day ASC'
            );
            $bStmt->execute(['mid' => (int)$m['id']]);
            $byDay = [];
            foreach ($bStmt->fetchAll() as $row) {
                $byDay[$row['day']] = $row;
            }
            $totalAll = 0;
            $okAll = 0;
            for ($d = 29; $d >= 0; $d--) {
                $dayStr = date('Y-m-d', strtotime("-{$d} days"));
                if (isset($byDay[$dayStr])) {
                    $t = (int)$byDay[$dayStr]['total'];
                    $o = (int)$byDay[$dayStr]['ok'];
                    $totalAll += $t;
                    $okAll += $o;
                    $pct = $t > 0 ? round(($o / $t) * 100, 2) : 100.0;
                    $bars[] = ['date' => $dayStr, 'pct' => $pct, 'state' => $pct >= 99.5 ? 'up' : ($pct >= 90 ? 'degraded' : 'down'), 'checks' => $t];
                } else {
                    $bars[] = ['date' => $dayStr, 'pct' => null, 'state' => 'nodata', 'checks' => 0];
                }
            }
            $m['bars'] = $bars;
            $m['uptime_30d'] = $totalAll > 0 ? round(($okAll / $totalAll) * 100, 3) : 100.0;
        }

        $incStmt = $pdo->prepare(
            'SELECT i.*, m.name AS monitor_name FROM incidents i JOIN monitors m ON m.id = i.monitor_id
             WHERE i.workspace_id = :ws ORDER BY i.started_at DESC LIMIT 10'
        );
        $incStmt->execute(['ws' => (int)$page['workspace_id']]);
        $incidents = $incStmt->fetchAll();

        Response::view('status_page', [
            'page' => $page,
            'monitors' => $monitors,
            'incidents' => $incidents,
        ]);
    }
}
