<?php
declare(strict_types=1);

namespace HealthAlpha\Services;

use HealthAlpha\Core\Database;

final class SlaCalculator
{
    public static function getWorkspaceSummary(int $workspaceId, int $days = 30): array
    {
        $pdo = Database::getConnection();
        $since = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        $monStmt = $pdo->prepare(
            'SELECT m.*, e.method, e.url
             FROM monitors m
             JOIN api_endpoints e ON e.id = m.endpoint_id
             WHERE m.workspace_id = :ws
             ORDER BY m.id ASC'
        );
        $monStmt->execute(['ws' => $workspaceId]);
        $monitors = $monStmt->fetchAll();

        $rows = [];
        foreach ($monitors as $m) {
            $mid = (int)$m['id'];
            $logStmt = $pdo->prepare(
                'SELECT COUNT(*) AS total,
                        SUM(CASE WHEN is_success = 1 THEN 1 ELSE 0 END) AS ok_count,
                        AVG(total_ms) AS avg_ms,
                        MAX(total_ms) AS max_ms
                 FROM execution_logs
                 WHERE monitor_id = :mid AND checked_at >= :since'
            );
            $logStmt->execute(['mid' => $mid, 'since' => $since]);
            $agg = $logStmt->fetch() ?: ['total' => 0, 'ok_count' => 0, 'avg_ms' => 0, 'max_ms' => 0];

            $latStmt = $pdo->prepare(
                'SELECT total_ms FROM execution_logs WHERE monitor_id = :mid AND checked_at >= :since ORDER BY total_ms ASC'
            );
            $latStmt->execute(['mid' => $mid, 'since' => $since]);
            $latencies = array_map('floatval', array_column($latStmt->fetchAll(), 'total_ms'));

            $incStmt = $pdo->prepare(
                'SELECT started_at, detected_at, resolved_at, status FROM incidents WHERE monitor_id = :mid AND started_at >= :since'
            );
            $incStmt->execute(['mid' => $mid, 'since' => $since]);
            $incidents = $incStmt->fetchAll();

            $mttdSec = 0.0;
            $mttrSec = 0.0;
            $mttdCount = 0;
            $mttrCount = 0;
            foreach ($incidents as $inc) {
                if (!empty($inc['detected_at']) && !empty($inc['started_at'])) {
                    $mttdSec += max(0, strtotime($inc['detected_at']) - strtotime($inc['started_at']));
                    $mttdCount++;
                }
                if (!empty($inc['resolved_at']) && !empty($inc['started_at'])) {
                    $mttrSec += max(0, strtotime($inc['resolved_at']) - strtotime($inc['started_at']));
                    $mttrCount++;
                }
            }

            $total = (int)$agg['total'];
            $ok = (int)$agg['ok_count'];
            $uptime = $total > 0 ? round(($ok / $total) * 100, 3) : 100.000;

            $rows[] = [
                'monitor_id' => $mid,
                'name' => $m['name'],
                'method' => $m['method'],
                'url' => $m['url'],
                'current_status' => $m['current_status'],
                'ssl_expiry_days' => $m['ssl_expiry_days'],
                'total_checks' => $total,
                'failed_checks' => $total - $ok,
                'uptime_pct' => $uptime,
                'avg_ms' => round((float)($agg['avg_ms'] ?? 0), 2),
                'p50_ms' => self::percentile($latencies, 50),
                'p95_ms' => self::percentile($latencies, 95),
                'p99_ms' => self::percentile($latencies, 99),
                'incidents_count' => count($incidents),
                'mttd_sec' => $mttdCount > 0 ? round($mttdSec / $mttdCount, 1) : 0.0,
                'mttr_sec' => $mttrCount > 0 ? round($mttrSec / $mttrCount, 1) : 0.0,
            ];
        }

        // Breach logs
        $breachStmt = $pdo->prepare(
            'SELECT l.checked_at, l.status_code, l.total_ms, l.failure_reason, m.name AS monitor_name
             FROM execution_logs l
             JOIN monitors m ON m.id = l.monitor_id
             WHERE m.workspace_id = :ws AND l.is_success = 0 AND l.checked_at >= :since
             ORDER BY l.checked_at DESC
             LIMIT 100'
        );
        $breachStmt->execute(['ws' => $workspaceId, 'since' => $since]);

        return [
            'days' => $days,
            'generated_at' => date('Y-m-d H:i:s'),
            'monitors' => $rows,
            'breaches' => $breachStmt->fetchAll(),
        ];
    }

    public static function percentile(array $sortedValues, float $pct): float
    {
        $n = count($sortedValues);
        if ($n === 0) {
            return 0.0;
        }
        $idx = ($pct / 100) * ($n - 1);
        $low = (int)floor($idx);
        $high = (int)ceil($idx);
        if ($low === $high) {
            return round($sortedValues[$low], 2);
        }
        $weight = $idx - $low;
        return round($sortedValues[$low] * (1 - $weight) + $sortedValues[$high] * $weight, 2);
    }
}
