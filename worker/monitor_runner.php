#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

use HealthAlpha\Controllers\MonitorController;
use HealthAlpha\Controllers\WorkspaceController;
use HealthAlpha\Core\Database;
use HealthAlpha\Services\AssertionEngine;
use HealthAlpha\Services\HttpRunnerService;

$forceAll = in_array('--force', $argv, true);
$lockName = 'healthalpha_monitor_worker';
$lockFile = dirname(__DIR__) . '/storage/locks/monitor_worker.lock';

// File mutex + MySQL GET_LOCK() mutex
$fp = fopen($lockFile, 'c+');
if (!$fp || !flock($fp, LOCK_EX | LOCK_NB)) {
    echo "[" . date('c') . "] Another worker instance holds file lock. Exiting.\n";
    exit(0);
}

if (!Database::acquireLock($lockName, 0)) {
    echo "[" . date('c') . "] MySQL GET_LOCK busy. Exiting.\n";
    flock($fp, LOCK_UN);
    fclose($fp);
    exit(0);
}

try {
    $cfg = require dirname(__DIR__) . '/config/app.php';
    $batchLimit = (int)($cfg['worker_batch_limit'] ?? 150);
    $pdo = Database::getConnection();

    $where = $forceAll ? 'm.is_active = 1' : 'm.is_active = 1 AND m.next_run_at <= NOW()';
    $stmt = $pdo->query(
        "SELECT m.*, e.method, e.url, e.query_params_json, e.headers_json, e.auth_json, e.body_type, e.body_payload, e.timeout_ms
         FROM monitors m
         JOIN api_endpoints e ON e.id = m.endpoint_id
         WHERE {$where}
         ORDER BY m.next_run_at ASC
         LIMIT {$batchLimit}"
    );
    $monitors = $stmt->fetchAll();

    if (empty($monitors)) {
        echo "[" . date('c') . "] No due monitors.\n";
        exit(0);
    }

    // Check active maintenance windows
    $mwStmt = $pdo->query('SELECT workspace_id, monitor_id FROM maintenance_windows WHERE is_active = 1 AND NOW() BETWEEN starts_at AND ends_at');
    $activeMaintenance = $mwStmt->fetchAll();
    $isInMaintenance = function (int $wsId, int $monId) use ($activeMaintenance): bool {
        foreach ($activeMaintenance as $mw) {
            if ((int)$mw['workspace_id'] === $wsId && ($mw['monitor_id'] === null || (int)$mw['monitor_id'] === $monId)) {
                return true;
            }
        }
        return false;
    };

    $envCache = [];
    $jobs = [];
    $monMap = [];

    foreach ($monitors as $m) {
        $mid = (int)$m['id'];
        $wsId = (int)$m['workspace_id'];
        $envId = $m['environment_id'] ? (int)$m['environment_id'] : 0;
        $cacheKey = "{$wsId}:{$envId}";
        if (!isset($envCache[$cacheKey])) {
            $envCache[$cacheKey] = WorkspaceController::getEnvironmentVariablesMap($wsId, $envId ?: null);
        }
        $monMap[$mid] = [
            'monitor' => $m,
            'vars' => $envCache[$cacheKey],
            'req' => [
                'method' => $m['method'],
                'url' => $m['url'],
                'query_params' => json_decode((string)$m['query_params_json'], true) ?: [],
                'headers' => json_decode((string)$m['headers_json'], true) ?: [],
                'auth' => json_decode((string)$m['auth_json'], true) ?: ['type' => 'none'],
                'body_type' => $m['body_type'],
                'body_payload' => $m['body_payload'],
                'timeout_ms' => (int)$m['timeout_ms'],
            ],
        ];
        $jobs[] = [
            'key' => $mid,
            'request' => $monMap[$mid]['req'],
            'variables' => $monMap[$mid]['vars'],
        ];
    }

    // Concurrent curl_multi_* dispatch
    $responses = HttpRunnerService::executeMulti($jobs);

    // Evaluate assertions & handle anti-flapping retries
    $retryJobs = [];
    $firstEvals = [];
    foreach ($responses as $mid => $res) {
        $m = $monMap[$mid]['monitor'];
        $assertions = json_decode((string)$m['assertions_json'], true) ?: [];
        $eval = AssertionEngine::evaluate($assertions, $res);
        $firstEvals[$mid] = ['res' => $res, 'eval' => $eval];
        if (!$eval['passed'] && (int)$m['retry_count'] > 0) {
            $retryJobs[] = [
                'key' => $mid,
                'request' => $monMap[$mid]['req'],
                'variables' => $monMap[$mid]['vars'],
            ];
        }
    }

    if (!empty($retryJobs)) {
        sleep(5); // Anti-flapping 5-second backoff
        $retryResponses = HttpRunnerService::executeMulti($retryJobs);
        foreach ($retryResponses as $mid => $rRes) {
            $m = $monMap[$mid]['monitor'];
            $assertions = json_decode((string)$m['assertions_json'], true) ?: [];
            $rEval = AssertionEngine::evaluate($assertions, $rRes);
            $firstEvals[$mid] = ['res' => $rRes, 'eval' => $rEval];
        }
    }

    $passedCnt = 0;
    $failedCnt = 0;
    foreach ($firstEvals as $mid => $pair) {
        $m = $monMap[$mid]['monitor'];
        $suppressed = $isInMaintenance((int)$m['workspace_id'], (int)$mid);
        MonitorController::recordResultAndTransition($m, $pair['res'], $pair['eval'], $suppressed);
        if ($pair['eval']['passed']) {
            $passedCnt++;
        } else {
            $failedCnt++;
        }
    }

    $memMb = round(memory_get_peak_usage(true) / 1048576, 2);
    echo sprintf("[%s] Processed %d monitors (%d passed, %d failed) | Peak RAM: %.2f MB\n", date('c'), count($firstEvals), $passedCnt, $failedCnt, $memMb);
} finally {
    Database::releaseLock($lockName);
    flock($fp, LOCK_UN);
    fclose($fp);
}
