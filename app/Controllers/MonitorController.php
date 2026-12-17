<?php
declare(strict_types=1);

namespace HealthAlpha\Controllers;

use HealthAlpha\Core\Auth;
use HealthAlpha\Core\Database;
use HealthAlpha\Core\Response;
use HealthAlpha\Services\AlertDispatcher;
use HealthAlpha\Services\AssertionEngine;
use HealthAlpha\Services\HttpRunnerService;

final class MonitorController
{
    private static function jsonBody(): array
    {
        return json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
    }

    public static function index(array $params): void
    {
        $wsId = (int)$params['id'];
        Auth::requireWorkspaceAccess($wsId, 'monitor.view');
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            'SELECT m.*, e.name AS endpoint_name, e.method, e.url, e.timeout_ms,
                    (SELECT COUNT(*) FROM execution_logs l WHERE l.monitor_id = m.id AND l.checked_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)) AS checks_24h,
                    (SELECT SUM(CASE WHEN l.is_success = 1 THEN 1 ELSE 0 END) FROM execution_logs l WHERE l.monitor_id = m.id AND l.checked_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)) AS ok_24h,
                    (SELECT AVG(l.total_ms) FROM execution_logs l WHERE l.monitor_id = m.id AND l.checked_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)) AS avg_ms_24h
             FROM monitors m
             JOIN api_endpoints e ON e.id = m.endpoint_id
             WHERE m.workspace_id = :ws
             ORDER BY m.id DESC'
        );
        $stmt->execute(['ws' => $wsId]);
        $monitors = $stmt->fetchAll();

        foreach ($monitors as &$m) {
            $m['assertions'] = json_decode((string)$m['assertions_json'], true) ?: [];
            $m['alert_channels'] = json_decode((string)$m['alert_channels_json'], true) ?: [];
            $c = (int)$m['checks_24h'];
            $ok = (int)$m['ok_24h'];
            $m['uptime_24h'] = $c > 0 ? round(($ok / $c) * 100, 2) : 100.0;
            $m['avg_ms_24h'] = round((float)($m['avg_ms_24h'] ?? 0), 2);
        }

        Response::json(['monitors' => $monitors]);
    }

    public static function save(array $params): void
    {
        $wsId = (int)$params['id'];
        Auth::requireWorkspaceAccess($wsId, 'monitor.manage');
        $body = self::jsonBody();

        $monId = isset($body['id']) ? (int)$body['id'] : 0;
        $endpointId = (int)($body['endpoint_id'] ?? 0);
        $name = trim((string)($body['name'] ?? ''));
        $interval = (int)($body['interval_sec'] ?? 60);
        $allowedIntervals = [60, 180, 300, 900, 1800, 3600, 21600, 86400];
        if (!in_array($interval, $allowedIntervals, true)) {
            $interval = 60;
        }

        if ($endpointId <= 0 || $name === '') {
            Response::json(['error' => 'Endpoint and monitor name are required'], 422);
        }

        $pdo = Database::getConnection();
        $isActive = isset($body['is_active']) ? (int)(bool)$body['is_active'] : 1;
        $status = $isActive === 0 ? 'paused' : ($monId > 0 ? null : 'pending');

        $data = [
            'workspace_id' => $wsId,
            'endpoint_id' => $endpointId,
            'environment_id' => !empty($body['environment_id']) ? (int)$body['environment_id'] : null,
            'name' => $name,
            'interval_sec' => $interval,
            'retry_count' => max(0, min(3, (int)($body['retry_count'] ?? 2))),
            'retry_backoff_sec' => max(1, min(15, (int)($body['retry_backoff_sec'] ?? 5))),
            'failure_threshold' => max(1, min(5, (int)($body['failure_threshold'] ?? 2))),
            'assertions_json' => json_encode($body['assertions'] ?? []),
            'alert_channels_json' => json_encode($body['alert_channels'] ?? []),
            'is_active' => $isActive,
        ];

        if ($monId > 0) {
            $sql = 'UPDATE monitors SET endpoint_id = :endpoint_id, environment_id = :environment_id, name = :name,
                    interval_sec = :interval_sec, retry_count = :retry_count, retry_backoff_sec = :retry_backoff_sec,
                    failure_threshold = :failure_threshold, assertions_json = :assertions_json,
                    alert_channels_json = :alert_channels_json, is_active = :is_active';
            if ($status !== null) {
                $sql .= ', current_status = :current_status';
                $data['current_status'] = $status;
            }
            $sql .= ' WHERE id = :id AND workspace_id = :workspace_id';
            $data['id'] = $monId;
            $pdo->prepare($sql)->execute($data);
        } else {
            $data['current_status'] = $status;
            $pdo->prepare(
                'INSERT INTO monitors (workspace_id, endpoint_id, environment_id, name, interval_sec, retry_count, retry_backoff_sec, failure_threshold, assertions_json, alert_channels_json, current_status, next_run_at, is_active)
                 VALUES (:workspace_id, :endpoint_id, :environment_id, :name, :interval_sec, :retry_count, :retry_backoff_sec, :failure_threshold, :assertions_json, :alert_channels_json, :current_status, NOW(), :is_active)'
            )->execute($data);
            $monId = (int)$pdo->lastInsertId();
        }

        Auth::audit('monitor.save', 'monitor', (string)$monId, ['name' => $name, 'interval_sec' => $interval], $wsId);
        Response::json(['id' => $monId, 'ok' => true]);
    }

    public static function toggle(array $params): void
    {
        $wsId = (int)$params['id'];
        $monId = (int)$params['monitorId'];
        Auth::requireWorkspaceAccess($wsId, 'monitor.manage');
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT is_active FROM monitors WHERE id = :id AND workspace_id = :ws LIMIT 1');
        $stmt->execute(['id' => $monId, 'ws' => $wsId]);
        $mon = $stmt->fetch();
        if (!$mon) {
            Response::json(['error' => 'Monitor not found'], 404);
        }
        $nextActive = ((int)$mon['is_active'] === 1) ? 0 : 1;
        $nextStatus = $nextActive === 0 ? 'paused' : 'pending';
        $pdo->prepare('UPDATE monitors SET is_active = :a, current_status = :s, next_run_at = NOW() WHERE id = :id')
            ->execute(['a' => $nextActive, 's' => $nextStatus, 'id' => $monId]);
        Auth::audit('monitor.toggle', 'monitor', (string)$monId, ['is_active' => $nextActive], $wsId);
        Response::json(['ok' => true, 'is_active' => (bool)$nextActive, 'current_status' => $nextStatus]);
    }

    public static function delete(array $params): void
    {
        $wsId = (int)$params['id'];
        $monId = (int)$params['monitorId'];
        Auth::requireWorkspaceAccess($wsId, 'monitor.manage');
        Database::getConnection()->prepare('DELETE FROM monitors WHERE id = :id AND workspace_id = :ws')
            ->execute(['id' => $monId, 'ws' => $wsId]);
        Auth::audit('monitor.delete', 'monitor', (string)$monId, [], $wsId);
        Response::json(['ok' => true]);
    }

    public static function runNow(array $params): void
    {
        $wsId = (int)$params['id'];
        $monId = (int)$params['monitorId'];
        Auth::requireWorkspaceAccess($wsId, 'monitor.manage');
        $outcome = self::executeMonitorCheck($monId, $wsId, false);
        Response::json($outcome);
    }

    public static function logs(array $params): void
    {
        $wsId = (int)$params['id'];
        $monId = (int)$params['monitorId'];
        Auth::requireWorkspaceAccess($wsId, 'monitor.view');
        $limit = max(10, min(200, (int)($_GET['limit'] ?? 60)));

        $stmt = Database::getConnection()->prepare(
            "SELECT l.* FROM execution_logs l
             JOIN monitors m ON m.id = l.monitor_id
             WHERE l.monitor_id = :mid AND m.workspace_id = :ws
             ORDER BY l.checked_at DESC
             LIMIT {$limit}"
        );
        $stmt->execute(['mid' => $monId, 'ws' => $wsId]);
        Response::json(['logs' => $stmt->fetchAll()]);
    }

    public static function maintenanceList(array $params): void
    {
        $wsId = (int)$params['id'];
        Auth::requireWorkspaceAccess($wsId, 'monitor.view');
        $stmt = Database::getConnection()->prepare(
            'SELECT mw.*, m.name AS monitor_name
             FROM maintenance_windows mw
             LEFT JOIN monitors m ON m.id = mw.monitor_id
             WHERE mw.workspace_id = :ws ORDER BY mw.starts_at DESC'
        );
        $stmt->execute(['ws' => $wsId]);
        Response::json(['maintenance_windows' => $stmt->fetchAll()]);
    }

    public static function maintenanceCreate(array $params): void
    {
        $wsId = (int)$params['id'];
        $user = Auth::requireWorkspaceAccess($wsId, 'monitor.manage');
        $body = self::jsonBody();
        $title = trim((string)($body['title'] ?? 'Scheduled Maintenance'));
        $starts = str_replace('T', ' ', (string)($body['starts_at'] ?? ''));
        $ends = str_replace('T', ' ', (string)($body['ends_at'] ?? ''));
        if ($starts === '' || $ends === '') {
            Response::json(['error' => 'Start and end datetime required'], 422);
        }
        $pdo = Database::getConnection();
        $pdo->prepare(
            'INSERT INTO maintenance_windows (workspace_id, monitor_id, title, starts_at, ends_at, created_by)
             VALUES (:ws, :mid, :title, :st, :en, :uid)'
        )->execute([
            'ws' => $wsId,
            'mid' => !empty($body['monitor_id']) ? (int)$body['monitor_id'] : null,
            'title' => $title,
            'st' => $starts,
            'en' => $ends,
            'uid' => (int)$user['id'],
        ]);
        Response::json(['id' => (int)$pdo->lastInsertId(), 'ok' => true], 201);
    }

    public static function maintenanceDelete(array $params): void
    {
        $wsId = (int)$params['id'];
        $mwId = (int)$params['mwId'];
        Auth::requireWorkspaceAccess($wsId, 'monitor.manage');
        Database::getConnection()->prepare('DELETE FROM maintenance_windows WHERE id = :id AND workspace_id = :ws')
            ->execute(['id' => $mwId, 'ws' => $wsId]);
        Response::json(['ok' => true]);
    }

    /**
     * Shared synthetic check evaluation (used by Run Now and CLI Worker).
     */
    public static function executeMonitorCheck(int $monitorId, ?int $workspaceId = null, bool $useSleepBackoff = true): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'SELECT m.*, e.method, e.url, e.query_params_json, e.headers_json, e.auth_json, e.body_type, e.body_payload, e.timeout_ms
             FROM monitors m
             JOIN api_endpoints e ON e.id = m.endpoint_id
             WHERE m.id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $monitorId]);
        $m = $stmt->fetch();
        if (!$m || ($workspaceId !== null && (int)$m['workspace_id'] !== $workspaceId)) {
            Response::json(['error' => 'Monitor not found'], 404);
        }

        $vars = WorkspaceController::getEnvironmentVariablesMap((int)$m['workspace_id'], $m['environment_id'] ? (int)$m['environment_id'] : null);
        $req = [
            'method' => $m['method'],
            'url' => $m['url'],
            'query_params' => json_decode((string)$m['query_params_json'], true) ?: [],
            'headers' => json_decode((string)$m['headers_json'], true) ?: [],
            'auth' => json_decode((string)$m['auth_json'], true) ?: ['type' => 'none'],
            'body_type' => $m['body_type'],
            'body_payload' => $m['body_payload'],
            'timeout_ms' => (int)$m['timeout_ms'],
        ];
        $assertions = json_decode((string)$m['assertions_json'], true) ?: [];

        $res = HttpRunnerService::executeSingle($req, $vars);
        $eval = AssertionEngine::evaluate($assertions, $res);

        // Anti-flapping confirmation retries on failure
        $retriesAttempted = 0;
        if (!$eval['passed'] && (int)$m['retry_count'] > 0) {
            $maxRetries = min(2, (int)$m['retry_count']);
            $backoff = $useSleepBackoff ? max(1, (int)$m['retry_backoff_sec']) : 1;
            for ($r = 1; $r <= $maxRetries; $r++) {
                $retriesAttempted = $r;
                sleep($backoff);
                $res = HttpRunnerService::executeSingle($req, $vars);
                $eval = AssertionEngine::evaluate($assertions, $res);
                if ($eval['passed']) {
                    break;
                }
            }
        }

        self::recordResultAndTransition($m, $res, $eval);

        return [
            'monitor_id' => $monitorId,
            'retries_attempted' => $retriesAttempted,
            'response' => $res,
            'assertion_eval' => $eval,
        ];
    }

    public static function recordResultAndTransition(array $m, array $res, array $eval, bool $suppressedByMaintenance = false): void
    {
        $pdo = Database::getConnection();
        $mid = (int)$m['id'];
        $wsId = (int)$m['workspace_id'];
        $failureReason = $eval['passed'] ? null : implode('; ', $eval['failure_reasons']);

        $pdo->prepare(
            'INSERT INTO execution_logs
             (monitor_id, status_code, dns_ms, connect_ms, tls_ms, ttfb_ms, download_ms, total_ms, is_success, failure_reason, assertion_results_json, ssl_expiry_days, response_snippet, checked_at)
             VALUES (:mid, :sc, :dns, :conn, :tls, :ttfb, :dl, :tot, :ok, :reason, :asr, :ssl, :snip, NOW())'
        )->execute([
            'mid' => $mid,
            'sc' => (int)$res['status_code'],
            'dns' => $res['dns_ms'],
            'conn' => $res['connect_ms'],
            'tls' => $res['tls_ms'],
            'ttfb' => $res['ttfb_ms'],
            'dl' => $res['download_ms'],
            'tot' => $res['total_ms'],
            'ok' => $eval['passed'] ? 1 : 0,
            'reason' => $failureReason,
            'asr' => json_encode($eval['results']),
            'ssl' => $res['ssl_expiry_days'],
            'snip' => substr((string)($res['body'] ?? ''), 0, 2000),
        ]);

        $consecutive = $eval['passed'] ? 0 : ((int)$m['consecutive_failures'] + 1);
        $threshold = max(1, (int)$m['failure_threshold']);

        $newStatus = $eval['passed']
            ? ($eval['degraded'] ? 'degraded' : 'up')
            : ($consecutive >= $threshold ? 'down' : ($m['current_status'] === 'down' ? 'down' : 'degraded'));

        $pdo->prepare(
            'UPDATE monitors SET current_status = :st, consecutive_failures = :cf, ssl_expiry_days = :ssl, ssl_subject = :sub, ssl_issuer = :iss,
             last_run_at = NOW(), next_run_at = DATE_ADD(NOW(), INTERVAL interval_sec SECOND) WHERE id = :id'
        )->execute([
            'st' => $newStatus,
            'cf' => $consecutive,
            'ssl' => $res['ssl_expiry_days'],
            'sub' => $res['ssl_subject'],
            'iss' => $res['ssl_issuer'],
            'id' => $mid,
        ]);

        if ($suppressedByMaintenance) {
            return;
        }

        // Incident state machine
        $openStmt = $pdo->prepare("SELECT * FROM incidents WHERE monitor_id = :mid AND status IN ('open', 'acknowledged') ORDER BY id DESC LIMIT 1");
        $openStmt->execute(['mid' => $mid]);
        $openIncident = $openStmt->fetch();

        if (!$eval['passed'] && $consecutive >= $threshold && !$openIncident) {
            $code = 'INC-' . date('Y') . '-' . str_pad((string)random_int(1000, 9999), 4, '0', STR_PAD_LEFT);
            $pdo->prepare(
                'INSERT INTO incidents (incident_code, workspace_id, monitor_id, started_at, detected_at, failure_summary, status)
                 VALUES (:code, :ws, :mid, NOW(), NOW(), :summary, \'open\')'
            )->execute([
                'code' => $code,
                'ws' => $wsId,
                'mid' => $mid,
                'summary' => $failureReason ?: 'Threshold breached',
            ]);
            $incId = (int)$pdo->lastInsertId();
            $incRow = $pdo->query("SELECT * FROM incidents WHERE id = {$incId}")->fetch();
            if ($incRow) {
                AlertDispatcher::dispatchIncidentAlert($incRow, $m, 'opened');
            }
        } elseif ($eval['passed'] && $openIncident) {
            $pdo->prepare("UPDATE incidents SET status = 'resolved', resolved_at = NOW() WHERE id = :id")
                ->execute(['id' => (int)$openIncident['id']]);
            $openIncident['status'] = 'resolved';
            AlertDispatcher::dispatchIncidentAlert($openIncident, $m, 'resolved');
        }
    }
}
