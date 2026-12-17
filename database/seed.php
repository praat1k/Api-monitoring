#!/usr/bin/env php
<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use HealthAlpha\Core\Database;
use HealthAlpha\Core\Security;
use HealthAlpha\Services\EncryptionService;

$pdo = Database::getConnection();
$enc = new EncryptionService();

$existingUsers = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
if ($existingUsers > 0) {
    echo "Database already seeded.\n";
    exit(0);
}

$defaultPass = Security::hashPassword('HealthAlpha@2026');

$users = [
    ['Rajesh Sharma (Super Admin)', 'admin@healthalpha.in', 'super_admin'],
    ['Ananya Joshi (Lead Architect)', 'dev@healthalpha.in', 'developer'],
    ['Rohan Patil (QA Automation)', 'qa@healthalpha.in', 'qa_engineer'],
    ['Vikram Deshpande (DevOps SRE)', 'sre@healthalpha.in', 'devops_sre'],
    ['Meera Nair (Stakeholder)', 'viewer@healthalpha.in', 'viewer'],
];
$userIds = [];
$uStmt = $pdo->prepare('INSERT INTO users (name, email, password_hash, role, status) VALUES (:n, :e, :p, :r, "active")');
foreach ($users as [$name, $email, $role]) {
    $uStmt->execute(['n' => $name, 'e' => $email, 'p' => $defaultPass, 'r' => $role]);
    $userIds[$role] = (int)$pdo->lastInsertId();
}

// System settings
$sStmt = $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value, is_encrypted) VALUES (:k, :v, :e)');
$sStmt->execute([
    'retention_policy',
    json_encode(['raw_snippet_days' => 30, 'metrics_days' => 365]),
    0,
]);
$sStmt->execute([
    'ssrf_allowlist',
    "127.0.0.1\nlocalhost",
    0,
]);
$sStmt->execute([
    'smtp_config',
    $enc->encryptJson(['host' => '', 'port' => 587, 'encryption' => 'tls', 'username' => '', 'password' => '', 'from_email' => 'alerts@healthalpha.in']),
    1,
]);

// Workspaces
$workspaces = [
    ['HealthAlpha Core APIs', 'healthalpha-core', $userIds['developer'], 'Patient Portal, Video Consultation & Clinical Gateway APIs'],
    ['ABDM Integration', 'abdm-integration', $userIds['developer'], 'Ayushman Bharat Digital Mission (ABHA) Sandbox & Production Gateways'],
    ['Partner App APIs', 'partner-app-apis', $userIds['super_admin'], 'Third-party SMS/VoIP, Payment & Diagnostics Partner Integrations'],
];
$wsIds = [];
$wStmt = $pdo->prepare('INSERT INTO workspaces (name, slug, owner_id, description) VALUES (:n, :s, :o, :d)');
$mStmt = $pdo->prepare('INSERT INTO workspace_members (workspace_id, user_id, role) VALUES (:w, :u, :r)');

foreach ($workspaces as $idx => [$wName, $wSlug, $ownerId, $wDesc]) {
    $wStmt->execute(['n' => $wName, 's' => $wSlug, 'o' => $ownerId, 'd' => $wDesc]);
    $wsId = (int)$pdo->lastInsertId();
    $wsIds[] = $wsId;
    foreach ($userIds as $role => $uid) {
        $mStmt->execute(['w' => $wsId, 'u' => $uid, 'r' => $role]);
    }
}

// Environments for Workspace 1
$coreWsId = $wsIds[0];
$abdmWsId = $wsIds[1];
$partnerWsId = $wsIds[2];

$eStmt = $pdo->prepare('INSERT INTO environments (workspace_id, name, variables_json_encrypted, is_default) VALUES (:w, :n, :v, :d)');
$eStmt->execute([
    'w' => $coreWsId,
    'n' => 'Dev',
    'v' => $enc->encryptJson([
        'base_url' => ['value' => 'http://127.0.0.1:8080/mock-api', 'secret' => false],
        'api_key' => ['value' => 'ha_dev_key_99887766', 'secret' => true],
        'clinic_region' => ['value' => 'ap-south-1-pune', 'secret' => false],
    ]),
    'd' => 1,
]);
$devEnvId = (int)$pdo->lastInsertId();

$eStmt->execute([
    'w' => $coreWsId,
    'n' => 'Staging',
    'v' => $enc->encryptJson([
        'base_url' => ['value' => 'http://127.0.0.1:8080/mock-api', 'secret' => false],
        'api_key' => ['value' => 'ha_stg_key_55443322', 'secret' => true],
    ]),
    'd' => 0,
]);
$eStmt->execute([
    'w' => $coreWsId,
    'n' => 'UAT',
    'v' => $enc->encryptJson([
        'base_url' => ['value' => 'https://httpbin.org', 'secret' => false],
        'api_key' => ['value' => 'ha_uat_key_11223344', 'secret' => true],
    ]),
    'd' => 0,
]);
$eStmt->execute([
    'w' => $coreWsId,
    'n' => 'Production',
    'v' => $enc->encryptJson([
        'base_url' => ['value' => 'http://127.0.0.1:8080/mock-api', 'secret' => false],
        'api_key' => ['value' => 'ha_prod_secret_token_x99z', 'secret' => true],
    ]),
    'd' => 0,
]);
$eStmt->execute([
    'w' => $abdmWsId,
    'n' => 'Production',
    'v' => $enc->encryptJson(['base_url' => ['value' => 'http://127.0.0.1:8080/mock-api', 'secret' => false]]),
    'd' => 1,
]);
$eStmt->execute([
    'w' => $partnerWsId,
    'n' => 'Production',
    'v' => $enc->encryptJson(['base_url' => ['value' => 'http://127.0.0.1:8080/mock-api', 'secret' => false]]),
    'd' => 1,
]);

// Collections
$cStmt = $pdo->prepare('INSERT INTO collections (workspace_id, name, description, created_by) VALUES (:w, :n, :d, :u)');
$cStmt->execute(['w' => $coreWsId, 'n' => 'Core Clinical & Auth APIs', 'd' => 'Primary patient portal & gateway endpoints', 'u' => $userIds['developer']]);
$coreColId = (int)$pdo->lastInsertId();

$cStmt->execute(['w' => $abdmWsId, 'n' => 'ABHA Verification Suite', 'd' => 'ABDM Health ID verification & callback checks', 'u' => $userIds['developer']]);
$abdmColId = (int)$pdo->lastInsertId();

// Endpoints
$epStmt = $pdo->prepare(
    'INSERT INTO api_endpoints (workspace_id, collection_id, name, method, url, query_params_json, headers_json, auth_json, body_type, body_payload, assertions_json, timeout_ms, created_by)
     VALUES (:w, :c, :n, :m, :u, :qp, :h, :a, :bt, :bp, :asr, :t, :cb)'
);

$epStmt->execute([
    'w' => $coreWsId, 'c' => $coreColId, 'n' => 'Core Gateway Healthcheck', 'm' => 'GET',
    'u' => '{{base_url}}/health', 'qp' => '[]',
    'h' => json_encode([['key' => 'Accept', 'value' => 'application/json', 'enabled' => true]]),
    'a' => json_encode(['type' => 'none']), 'bt' => 'none', 'bp' => '',
    'asr' => json_encode([
        ['type' => 'status_code', 'operator' => 'equals', 'expected' => '200'],
        ['type' => 'latency_sla', 'operator' => 'less_than', 'expected' => '800'],
        ['type' => 'json_path', 'target' => '$.status', 'operator' => 'equals', 'expected' => 'healthy'],
        ['type' => 'header', 'target' => 'Content-Type', 'operator' => 'contains', 'expected' => 'application/json'],
    ]),
    't' => 8000, 'cb' => $userIds['developer'],
]);
$epHealthId = (int)$pdo->lastInsertId();

$epStmt->execute([
    'w' => $coreWsId, 'c' => $coreColId, 'n' => 'Issue OAuth Session Token', 'm' => 'POST',
    'u' => '{{base_url}}/auth-token', 'qp' => '[]',
    'h' => json_encode([['key' => 'X-API-Key', 'value' => '{{api_key}}', 'enabled' => true]]),
    'a' => json_encode(['type' => 'none']), 'bt' => 'json', 'bp' => json_encode(['grant_type' => 'client_credentials']),
    'asr' => json_encode([
        ['type' => 'status_code', 'operator' => 'equals', 'expected' => '200'],
        ['type' => 'json_path', 'target' => '$.data.access_token', 'operator' => 'exists', 'expected' => ''],
    ]),
    't' => 8000, 'cb' => $userIds['developer'],
]);
$epAuthId = (int)$pdo->lastInsertId();

$epStmt->execute([
    'w' => $coreWsId, 'c' => $coreColId, 'n' => 'Fetch Verified Patient Records', 'm' => 'GET',
    'u' => '{{base_url}}/patients', 'qp' => '[]',
    'h' => json_encode([['key' => 'Accept', 'value' => 'application/json', 'enabled' => true]]),
    'a' => json_encode(['type' => 'bearer', 'token' => '{{access_token}}']), 'bt' => 'none', 'bp' => '',
    'asr' => json_encode([
        ['type' => 'status_code', 'operator' => 'equals', 'expected' => '200'],
        ['type' => 'json_path', 'target' => '$.count', 'operator' => 'greater_than', 'expected' => '0'],
    ]),
    't' => 8000, 'cb' => $userIds['developer'],
]);
$epPatientsId = (int)$pdo->lastInsertId();

$epStmt->execute([
    'w' => $coreWsId, 'c' => $coreColId, 'n' => 'Teleconsultation GraphQL Status', 'm' => 'POST',
    'u' => '{{base_url}}/graphql', 'qp' => '[]', 'h' => '[]',
    'a' => json_encode(['type' => 'none']), 'bt' => 'graphql',
    'bp' => json_encode(['query' => 'query { clinicStatus { region teleconsultQueue healthy } }', 'variables' => ['region' => '{{clinic_region}}']]),
    'asr' => json_encode([
        ['type' => 'status_code', 'operator' => 'equals', 'expected' => '200'],
        ['type' => 'json_path', 'target' => '$.data.clinicStatus.healthy', 'operator' => 'equals', 'expected' => 'true'],
    ]),
    't' => 8000, 'cb' => $userIds['developer'],
]);
$epGraphqlId = (int)$pdo->lastInsertId();

$epStmt->execute([
    'w' => $coreWsId, 'c' => $coreColId, 'n' => 'ABDM Upstream Gateway Probe', 'm' => 'GET',
    'u' => '{{base_url}}/abdm-down', 'qp' => '[]', 'h' => '[]',
    'a' => json_encode(['type' => 'none']), 'bt' => 'none', 'bp' => '',
    'asr' => json_encode([['type' => 'status_code', 'operator' => 'equals', 'expected' => '200']]),
    't' => 5000, 'cb' => $userIds['developer'],
]);
$epAbdmDownId = (int)$pdo->lastInsertId();

// Chained Test Flow (FR-02.5)
$pdo->prepare('INSERT INTO test_flows (workspace_id, environment_id, name, description, created_by) VALUES (:w, :e, :n, :d, :u)')
    ->execute(['w' => $coreWsId, 'e' => $devEnvId, 'n' => 'E2E Patient Auth & Lookup Regression Flow', 'd' => 'Step 1 fetches JWT access_token via JSONPath, Step 2 calls Patient API with {{access_token}}', 'u' => $userIds['qa_engineer']]);
$flowId = (int)$pdo->lastInsertId();
$fsStmt = $pdo->prepare('INSERT INTO test_flow_steps (flow_id, step_order, endpoint_id, extract_rules_json, assertions_json, delay_ms) VALUES (:f, :o, :e, :ext, :asr, 0)');
$fsStmt->execute([
    'f' => $flowId, 'o' => 1, 'e' => $epAuthId,
    'ext' => json_encode([['variable' => 'access_token', 'json_path' => 'data.access_token']]),
    'asr' => json_encode([['type' => 'status_code', 'operator' => 'equals', 'expected' => '200']]),
]);
$fsStmt->execute([
    'f' => $flowId, 'o' => 2, 'e' => $epPatientsId,
    'ext' => '[]',
    'asr' => json_encode([
        ['type' => 'status_code', 'operator' => 'equals', 'expected' => '200'],
        ['type' => 'json_path', 'target' => 'patients[0].verified', 'operator' => 'equals', 'expected' => 'true'],
    ]),
]);

// Alert Channel
$pdo->prepare('INSERT INTO alert_channels (workspace_id, name, channel_type, config_encrypted, is_active) VALUES (:w, :n, :t, :c, 1)')
    ->execute([
        'w' => $coreWsId,
        'n' => 'SRE Operations Slack (#apimon-alerts)',
        't' => 'slack',
        'c' => $enc->encryptJson(['webhook_url' => 'https://hooks.slack.com/services/T000/B000/DEMO']),
    ]);
$slackChId = (int)$pdo->lastInsertId();

$pdo->prepare('INSERT INTO alert_channels (workspace_id, name, channel_type, config_encrypted, is_active) VALUES (:w, :n, :t, :c, 1)')
    ->execute([
        'w' => $coreWsId,
        'n' => 'On-Call Engineering Email (SMTP)',
        't' => 'smtp',
        'c' => $enc->encryptJson(['to_email' => 'sre@healthalpha.in']),
    ]);

// Monitors
$monStmt = $pdo->prepare(
    'INSERT INTO monitors (workspace_id, endpoint_id, environment_id, name, interval_sec, retry_count, retry_backoff_sec, failure_threshold, assertions_json, alert_channels_json, current_status, consecutive_failures, ssl_expiry_days, last_run_at, next_run_at, is_active)
     VALUES (:w, :e, :env, :n, :iv, 2, 5, 2, :asr, :ch, :st, :cf, :ssl, NOW(), NOW(), :act)'
);

$monStmt->execute([
    'w' => $coreWsId, 'e' => $epHealthId, 'env' => $devEnvId, 'n' => 'Core Gateway Health Monitor',
    'iv' => 60, 'asr' => json_encode([
        ['type' => 'status_code', 'operator' => 'equals', 'expected' => '200'],
        ['type' => 'latency_sla', 'operator' => 'less_than', 'expected' => '800'],
        ['type' => 'json_path', 'target' => '$.status', 'operator' => 'equals', 'expected' => 'healthy'],
    ]),
    'ch' => json_encode([$slackChId]), 'st' => 'up', 'cf' => 0, 'ssl' => 84, 'act' => 1,
]);
$monHealthId = (int)$pdo->lastInsertId();

$monStmt->execute([
    'w' => $coreWsId, 'e' => $epGraphqlId, 'env' => $devEnvId, 'n' => 'Teleconsultation GraphQL Monitor',
    'iv' => 180, 'asr' => json_encode([
        ['type' => 'status_code', 'operator' => 'equals', 'expected' => '200'],
        ['type' => 'json_path', 'target' => '$.data.clinicStatus.healthy', 'operator' => 'equals', 'expected' => 'true'],
    ]),
    'ch' => json_encode([$slackChId]), 'st' => 'up', 'cf' => 0, 'ssl' => 19, 'act' => 1, // 19 days triggers SSL warning!
]);
$monGraphqlId = (int)$pdo->lastInsertId();

$monStmt->execute([
    'w' => $coreWsId, 'e' => $epAbdmDownId, 'env' => $devEnvId, 'n' => 'ABDM Gateway Upstream Probe',
    'iv' => 300, 'asr' => json_encode([['type' => 'status_code', 'operator' => 'equals', 'expected' => '200']]),
    'ch' => json_encode([$slackChId]), 'st' => 'down', 'cf' => 3, 'ssl' => 120, 'act' => 1,
]);
$monDownId = (int)$pdo->lastInsertId();

// Seed 24h & 14-day realistic execution telemetry
$logIns = $pdo->prepare(
    'INSERT INTO execution_logs (monitor_id, status_code, dns_ms, connect_ms, tls_ms, ttfb_ms, download_ms, total_ms, is_success, failure_reason, ssl_expiry_days, response_snippet, checked_at)
     VALUES (:mid, :sc, :dns, :conn, :tls, :ttfb, :dl, :tot, :ok, :fr, :ssl, :snip, :ts)'
);

for ($i = 36; $i >= 1; $i--) {
    $ts = date('Y-m-d H:i:s', time() - ($i * 1800));
    $dns = random_int(4, 14) + (random_int(0, 99) / 100);
    $conn = random_int(8, 22) + (random_int(0, 99) / 100);
    $tls = random_int(14, 34) + (random_int(0, 99) / 100);
    $ttfb = random_int(35, 115) + (random_int(0, 99) / 100);
    $dl = random_int(2, 12) + (random_int(0, 99) / 100);
    $tot = round($dns + $conn + $tls + $ttfb + $dl, 2);

    $logIns->execute([
        'mid' => $monHealthId, 'sc' => 200, 'dns' => $dns, 'conn' => $conn, 'tls' => $tls,
        'ttfb' => $ttfb, 'dl' => $dl, 'tot' => $tot, 'ok' => 1, 'fr' => null, 'ssl' => 84,
        'snip' => '{"status":"healthy","service":"HealthAlpha Core Gateway"}', 'ts' => $ts,
    ]);

    $logIns->execute([
        'mid' => $monGraphqlId, 'sc' => 200, 'dns' => $dns, 'conn' => $conn, 'tls' => $tls,
        'ttfb' => $ttfb + 20, 'dl' => $dl, 'tot' => round($tot + 20, 2), 'ok' => 1, 'fr' => null, 'ssl' => 19,
        'snip' => '{"data":{"clinicStatus":{"healthy":true}}}', 'ts' => $ts,
    ]);

    $isDown = ($i <= 3);
    $logIns->execute([
        'mid' => $monDownId, 'sc' => $isDown ? 503 : 200, 'dns' => $dns, 'conn' => $conn, 'tls' => $tls,
        'ttfb' => $isDown ? 410.5 : $ttfb + 15, 'dl' => $dl, 'tot' => $isDown ? 480.2 : round($tot + 15, 2),
        'ok' => $isDown ? 0 : 1, 'fr' => $isDown ? 'HTTP Status 503 == 200' : null, 'ssl' => 120,
        'snip' => $isDown ? '{"error":"ABDM Gateway Upstream Timeout"}' : '{"status":"ok"}', 'ts' => $ts,
    ]);
}

// Seed multi-day historical points for 30-day uptime bars
for ($d = 14; $d >= 1; $d--) {
    $ts = date('Y-m-d 12:00:00', strtotime("-{$d} days"));
    $logIns->execute([
        'mid' => $monHealthId, 'sc' => 200, 'dns' => 6.2, 'conn' => 11.4, 'tls' => 18.1, 'ttfb' => 54.0, 'dl' => 4.2, 'tot' => 93.9,
        'ok' => 1, 'fr' => null, 'ssl' => 84, 'snip' => '{"status":"healthy"}', 'ts' => $ts,
    ]);
    $logIns->execute([
        'mid' => $monGraphqlId, 'sc' => 200, 'dns' => 7.0, 'conn' => 12.1, 'tls' => 19.3, 'ttfb' => 78.0, 'dl' => 5.0, 'tot' => 121.4,
        'ok' => 1, 'fr' => null, 'ssl' => 19, 'snip' => '{"data":{"clinicStatus":{"healthy":true}}}', 'ts' => $ts,
    ]);
    $logIns->execute([
        'mid' => $monDownId, 'sc' => $d === 4 ? 503 : 200, 'dns' => 8.1, 'conn' => 14.0, 'tls' => 21.0, 'ttfb' => 82.0, 'dl' => 4.5, 'tot' => 129.6,
        'ok' => $d === 4 ? 0 : 1, 'fr' => $d === 4 ? 'HTTP Status 503 == 200' : null, 'ssl' => 120, 'snip' => '{"status":"ok"}', 'ts' => $ts,
    ]);
}

// Seed open incident & resolved incident
$pdo->prepare(
    "INSERT INTO incidents (incident_code, workspace_id, monitor_id, started_at, detected_at, failure_summary, status)
     VALUES ('INC-2026-4091', :ws, :mid, DATE_SUB(NOW(), INTERVAL 45 MINUTE), DATE_SUB(NOW(), INTERVAL 44 MINUTE), 'HTTP Status 503 == 200 (ABDM Gateway Upstream Timeout)', 'open')"
)->execute(['ws' => $coreWsId, 'mid' => $monDownId]);
$incOpenId = (int)$pdo->lastInsertId();

$pdo->prepare(
    "INSERT INTO alert_logs (incident_id, channel_type, recipient, payload_sent, delivery_status, response_message, sent_at)
     VALUES (:iid, 'slack', 'https://hooks.slack.com/services/T000/B000/DEMO', :pay, 'sent', 'HTTP 200 (Seeded)', DATE_SUB(NOW(), INTERVAL 44 MINUTE))"
)->execute(['iid' => $incOpenId, 'pay' => json_encode(['incident_code' => 'INC-2026-4091', 'status' => 'open'])]);

$pdo->prepare(
    "INSERT INTO incidents (incident_code, workspace_id, monitor_id, started_at, detected_at, acknowledged_at, acknowledged_by, resolved_at, root_cause_note, failure_summary, status)
     VALUES ('INC-2026-3812', :ws, :mid, DATE_SUB(NOW(), INTERVAL 4 DAY), DATE_SUB(NOW(), INTERVAL 4 DAY), DATE_SUB(NOW(), INTERVAL 95 HOUR), :ack, DATE_SUB(NOW(), INTERVAL 94 HOUR), 'Transient upstream gateway restart resolved after failover.', 'HTTP Status 503 == 200', 'resolved')"
)->execute(['ws' => $coreWsId, 'mid' => $monDownId, 'ack' => $userIds['devops_sre']]);

// Branded Public Status Page
$pdo->prepare(
    "INSERT INTO status_pages (workspace_id, slug, title, description, is_public, monitor_ids_json, brand_color)
     VALUES (:ws, 'healthalpha-core', 'HealthAlpha Service Health & Uptime', 'Live operational telemetry for HealthAlpha Core Clinical APIs, Teleconsultation & ABDM Gateways.', 1, :mids, '#0284c7')"
)->execute(['ws' => $coreWsId, 'mids' => json_encode([$monHealthId, $monGraphqlId, $monDownId])]);

echo "Seed completed successfully.\n";
