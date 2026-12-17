<?php
declare(strict_types=1);

namespace HealthAlpha\Controllers;

use HealthAlpha\Core\Auth;
use HealthAlpha\Core\Database;
use HealthAlpha\Core\Response;
use HealthAlpha\Services\SlaCalculator;

final class DashboardController
{
    public static function summary(array $params): void
    {
        $wsId = (int)$params['id'];
        Auth::requireWorkspaceAccess($wsId, 'monitor.view');
        $pdo = Database::getConnection();

        // Health summary counts
        $cntStmt = $pdo->prepare(
            'SELECT current_status, COUNT(*) AS cnt FROM monitors WHERE workspace_id = :ws GROUP BY current_status'
        );
        $cntStmt->execute(['ws' => $wsId]);
        $counts = ['up' => 0, 'down' => 0, 'degraded' => 0, 'paused' => 0, 'pending' => 0];
        foreach ($cntStmt->fetchAll() as $r) {
            $counts[$r['current_status']] = (int)$r['cnt'];
        }

        // 24h latency series (grouped by hour or recent checks)
        $seriesStmt = $pdo->prepare(
            'SELECT DATE_FORMAT(MIN(l.checked_at), "%H:%i") AS label,
                    ROUND(AVG(l.dns_ms), 2) AS dns_ms,
                    ROUND(AVG(l.connect_ms), 2) AS connect_ms,
                    ROUND(AVG(l.tls_ms), 2) AS tls_ms,
                    ROUND(AVG(l.ttfb_ms), 2) AS ttfb_ms,
                    ROUND(AVG(l.download_ms), 2) AS download_ms,
                    ROUND(AVG(l.total_ms), 2) AS total_ms
             FROM execution_logs l
             JOIN monitors m ON m.id = l.monitor_id
             WHERE m.workspace_id = :ws AND l.checked_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
             GROUP BY DATE_FORMAT(l.checked_at, "%Y-%m-%d %H:%i")
             ORDER BY MIN(l.checked_at) DESC
             LIMIT 40'
        );
        $seriesStmt->execute(['ws' => $wsId]);
        $series = array_reverse($seriesStmt->fetchAll());

        // Status code distribution (24h)
        $scStmt = $pdo->prepare(
            'SELECT
                SUM(CASE WHEN l.status_code BETWEEN 200 AND 299 THEN 1 ELSE 0 END) AS s2xx,
                SUM(CASE WHEN l.status_code BETWEEN 300 AND 399 THEN 1 ELSE 0 END) AS s3xx,
                SUM(CASE WHEN l.status_code BETWEEN 400 AND 499 THEN 1 ELSE 0 END) AS s4xx,
                SUM(CASE WHEN l.status_code >= 500 OR l.status_code = 0 THEN 1 ELSE 0 END) AS s5xx
             FROM execution_logs l
             JOIN monitors m ON m.id = l.monitor_id
             WHERE m.workspace_id = :ws AND l.checked_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)'
        );
        $scStmt->execute(['ws' => $wsId]);
        $statusDist = $scStmt->fetch() ?: ['s2xx' => 0, 's3xx' => 0, 's4xx' => 0, 's5xx' => 0];

        // Percentiles across last 24h
        $latStmt = $pdo->prepare(
            'SELECT l.total_ms FROM execution_logs l
             JOIN monitors m ON m.id = l.monitor_id
             WHERE m.workspace_id = :ws AND l.checked_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
             ORDER BY l.total_ms ASC'
        );
        $latStmt->execute(['ws' => $wsId]);
        $lats = array_map('floatval', array_column($latStmt->fetchAll(), 'total_ms'));

        // Recent failures
        $failStmt = $pdo->prepare(
            'SELECT l.id, l.monitor_id, l.status_code, l.total_ms, l.failure_reason, l.checked_at, m.name AS monitor_name
             FROM execution_logs l
             JOIN monitors m ON m.id = l.monitor_id
             WHERE m.workspace_id = :ws AND l.is_success = 0
             ORDER BY l.checked_at DESC
             LIMIT 12'
        );
        $failStmt->execute(['ws' => $wsId]);

        // SSL alerts
        $sslStmt = $pdo->prepare(
            'SELECT id, name, ssl_expiry_days, ssl_subject, ssl_issuer
             FROM monitors
             WHERE workspace_id = :ws AND ssl_expiry_days IS NOT NULL AND ssl_expiry_days <= 30
             ORDER BY ssl_expiry_days ASC'
        );
        $sslStmt->execute(['ws' => $wsId]);

        // Overall 24h uptime
        $total24 = (int)$statusDist['s2xx'] + (int)$statusDist['s3xx'] + (int)$statusDist['s4xx'] + (int)$statusDist['s5xx'];
        $okStmt = $pdo->prepare(
            'SELECT COUNT(*) AS total, SUM(CASE WHEN l.is_success = 1 THEN 1 ELSE 0 END) AS ok
             FROM execution_logs l
             JOIN monitors m ON m.id = l.monitor_id
             WHERE m.workspace_id = :ws AND l.checked_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)'
        );
        $okStmt->execute(['ws' => $wsId]);
        $okRow = $okStmt->fetch() ?: ['total' => 0, 'ok' => 0];
        $uptime24 = ((int)$okRow['total']) > 0 ? round(((int)$okRow['ok'] / (int)$okRow['total']) * 100, 3) : 100.0;

        Response::json([
            'counts' => $counts,
            'uptime_24h' => $uptime24,
            'total_checks_24h' => $total24,
            'percentiles' => [
                'p50' => SlaCalculator::percentile($lats, 50),
                'p95' => SlaCalculator::percentile($lats, 95),
                'p99' => SlaCalculator::percentile($lats, 99),
            ],
            'latency_series' => $series,
            'status_distribution' => [
                '2xx' => (int)$statusDist['s2xx'],
                '3xx' => (int)$statusDist['s3xx'],
                '4xx' => (int)$statusDist['s4xx'],
                '5xx_err' => (int)$statusDist['s5xx'],
            ],
            'recent_failures' => $failStmt->fetchAll(),
            'ssl_warnings' => $sslStmt->fetchAll(),
        ]);
    }
}
