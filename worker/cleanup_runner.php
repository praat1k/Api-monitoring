#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

use HealthAlpha\Core\Database;
use HealthAlpha\Services\SlaCalculator;

$pdo = Database::getConnection();
$stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'retention_policy' LIMIT 1");
$stmt->execute();
$row = $stmt->fetch();
$policy = $row ? (json_decode((string)$row['setting_value'], true) ?: []) : [];

$rawDays = max(1, (int)($policy['raw_snippet_days'] ?? 30));
$metricsDays = max(30, (int)($policy['metrics_days'] ?? 365));

// Aggregate yesterday's metrics into daily_metrics
$yesterday = date('Y-m-d', strtotime('-1 day'));
$monIds = $pdo->query('SELECT id FROM monitors')->fetchAll(PDO::FETCH_COLUMN);
foreach ($monIds as $mid) {
    $lStmt = $pdo->prepare(
        'SELECT total_ms, is_success FROM execution_logs WHERE monitor_id = :mid AND DATE(checked_at) = :d ORDER BY total_ms ASC'
    );
    $lStmt->execute(['mid' => (int)$mid, 'd' => $yesterday]);
    $rows = $lStmt->fetchAll();
    if (empty($rows)) continue;

    $total = count($rows);
    $ok = 0;
    $lats = [];
    foreach ($rows as $r) {
        if ((int)$r['is_success'] === 1) $ok++;
        $lats[] = (float)$r['total_ms'];
    }
    $avg = array_sum($lats) / $total;
    $uptime = round(($ok / $total) * 100, 3);

    $pdo->prepare(
        'INSERT INTO daily_metrics (monitor_id, metric_date, total_checks, success_checks, uptime_pct, avg_ms, p50_ms, p95_ms, p99_ms)
         VALUES (:mid, :d, :tot, :ok, :up, :avg, :p50, :p95, :p99)
         ON DUPLICATE KEY UPDATE total_checks = VALUES(total_checks), success_checks = VALUES(success_checks),
         uptime_pct = VALUES(uptime_pct), avg_ms = VALUES(avg_ms), p50_ms = VALUES(p50_ms), p95_ms = VALUES(p95_ms), p99_ms = VALUES(p99_ms)'
    )->execute([
        'mid' => (int)$mid,
        'd' => $yesterday,
        'tot' => $total,
        'ok' => $ok,
        'up' => $uptime,
        'avg' => round($avg, 2),
        'p50' => SlaCalculator::percentile($lats, 50),
        'p95' => SlaCalculator::percentile($lats, 95),
        'p99' => SlaCalculator::percentile($lats, 99),
    ]);
}

// Nullify raw response snippets older than raw_snippet_days
$prunedSnippets = $pdo->prepare("UPDATE execution_logs SET response_snippet = NULL WHERE response_snippet IS NOT NULL AND checked_at < DATE_SUB(NOW(), INTERVAL :days DAY)");
$prunedSnippets->execute(['days' => $rawDays]);

// Delete raw execution logs older than metrics_days
$prunedLogs = $pdo->prepare("DELETE FROM execution_logs WHERE checked_at < DATE_SUB(NOW(), INTERVAL :days DAY)");
$prunedLogs->execute(['days' => $metricsDays]);

echo sprintf(
    "[%s] Cleanup complete: aggregated %s, cleared snippets >%dd (%d rows), pruned logs >%dd (%d rows)\n",
    date('c'), $yesterday, $rawDays, $prunedSnippets->rowCount(), $metricsDays, $prunedLogs->rowCount()
);
