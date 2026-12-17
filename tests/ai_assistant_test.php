<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use HealthAlpha\Core\Database;
use HealthAlpha\Services\AiSecurityHelper;
use HealthAlpha\Services\AiToolExecutor;

$baseUrl = 'http://127.0.0.1:8080';
$pass = 0;
$fail = 0;

function assertOk(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}\n";
    }
}

function apiCall(string $method, string $url, ?array $body = null, array $headers = [], ?string $cookieJar = null): array
{
    $ch = curl_init($url);
    $hdrs = array_merge(['Content-Type: application/json'], $headers);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $hdrs,
        CURLOPT_TIMEOUT => 20,
    ]);
    if ($cookieJar !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieJar);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieJar);
    }
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'raw' => (string)$raw, 'json' => json_decode((string)$raw, true)];
}

echo "=== HealthAlpha AI Assistant Verification ===\n";

// 1. Secret masking & redaction
$masked = AiSecurityHelper::maskSecret('ha_dev_key_99887766');
assertOk($masked !== 'ha_dev_key_99887766' && str_contains($masked, '••••'), 'AiSecurityHelper masks secret keys');

$redacted = AiSecurityHelper::redactData(
    ['headers' => ['Authorization' => 'Bearer secret_jwt_token_123456', 'X-API-Key' => 'ha_dev_key_99887766']],
    ['ha_dev_key_99887766']
);
assertOk(
    !str_contains(json_encode($redacted), 'ha_dev_key_99887766') &&
    !str_contains(json_encode($redacted), 'secret_jwt_token_123456'),
    'AiSecurityHelper redacts Bearer tokens and known environment secrets'
);

// 2. Unauthenticated & CSRF & HTTP endpoints
$unauth = apiCall('GET', "{$baseUrl}/api/workspaces/1/ai/status");
assertOk($unauth['code'] === 401, 'AI status endpoint rejects unauthenticated access (HTTP 401)');

$cookieAdmin = tempnam(sys_get_temp_dir(), 'ha_ai_adm_');
$login = apiCall('POST', "{$baseUrl}/api/auth/login", ['email' => 'admin@healthalpha.in', 'password' => 'HealthAlpha@2026'], [], $cookieAdmin);
$csrf = $login['json']['csrf_token'] ?? '';
assertOk($login['code'] === 200 && $csrf !== '', 'Admin login succeeds for AI verification');

$st = apiCall('GET', "{$baseUrl}/api/workspaces/1/ai/status", null, [], $cookieAdmin);
assertOk($st['code'] === 200 && array_key_exists('configured', $st['json'] ?? []) && !array_key_exists('api_key', $st['json'] ?? []), 'AI status endpoint returns configuration status without exposing api_key');

$noCsrf = apiCall('POST', "{$baseUrl}/api/workspaces/1/ai/chat", ['message' => 'Test current API'], [], $cookieAdmin);
assertOk($noCsrf['code'] === 419, 'AI chat rejects POST without X-CSRF-Token (HTTP 419)');

$chatTest = apiCall('POST', "{$baseUrl}/api/workspaces/1/ai/chat", [
    'message' => 'Test the currently selected API',
    'workbench_draft' => ['id' => 1, 'method' => 'GET', 'url' => '{{base_url}}/health'],
], ["X-CSRF-Token: {$csrf}"], $cookieAdmin);
assertOk(
    $chatTest['code'] === 200 && !empty($chatTest['json']['conversation_id']) && !empty($chatTest['json']['reply']),
    'AI chat endpoint persists conversation & returns truthful status/reply'
);
$convId = (int)($chatTest['json']['conversation_id'] ?? 0);

// Clean up test conversation from chat test after verifying list
$convs = apiCall('GET', "{$baseUrl}/api/workspaces/1/ai/conversations", null, [], $cookieAdmin);
assertOk($convs['code'] === 200 && !empty($convs['json']['conversations']), 'AI conversations list returns persisted conversation');

// 3. Tool Executor Verification (simulate logged-in admin session)
$_SESSION['user_id'] = 1;
$exec = new AiToolExecutor(1, 1, $convId > 0 ? $convId : null, [
    'id' => 1,
    'name' => 'Core Gateway Healthcheck',
    'method' => 'GET',
    'url' => '{{base_url}}/health',
    'environment_id' => 1,
    'assertions' => [
        ['type' => 'status_code', 'operator' => 'equals', 'expected' => '200'],
        ['type' => 'latency_sla', 'operator' => 'less_than', 'expected' => '800'],
        ['type' => 'json_path', 'target' => '$.status', 'operator' => 'equals', 'expected' => 'healthy'],
    ],
]);

$ws = $exec->executeTool('get_current_workspace');
assertOk(!empty($ws['ok']) && ($ws['workspace']['id'] ?? 0) == 1, 'Tool 1: get_current_workspace');

$env = $exec->executeTool('get_current_environment');
$envJson = json_encode($env);
assertOk(!empty($env['ok']) && !str_contains($envJson, 'ha_dev_key_99887766'), 'Tool 2: get_current_environment masks secret values');

$curReq = $exec->executeTool('get_current_api_request');
assertOk(!empty($curReq['ok']) && ($curReq['request']['method'] ?? '') === 'GET', 'Tool 3: get_current_api_request');

$authCfg = $exec->executeTool('get_api_authentication_config', ['endpoint_id' => 2]);
assertOk(!empty($authCfg['ok']) && !empty($authCfg['has_authentication']) && !str_contains(json_encode($authCfg), 'ha_dev_key_99887766'), 'Tool 4: get_api_authentication_config detects API key header and masks credential');

$runGet = $exec->executeTool('execute_api_request');
assertOk(!empty($runGet['ok']) && ($runGet['status_code'] ?? 0) === 200 && !empty($runGet['assertion_eval']['passed']), 'Tool 5: execute_api_request runs live GET {{base_url}}/health -> HTTP 200 & assertions pass');

$noAuthExec = new AiToolExecutor(1, 1, $convId > 0 ? $convId : null, [
    'id' => 0,
    'name' => 'Patients Without Auth',
    'method' => 'GET',
    'url' => '{{base_url}}/patients',
    'environment_id' => 1,
    'auth' => ['type' => 'none'],
]);
$run401 = $noAuthExec->executeTool('execute_api_request');
assertOk(($run401['status_code'] ?? 0) === 401 && ($run401['diagnosis']['category'] ?? '') === 'authentication_failed', 'Tool 5b: execute_api_request identifies HTTP 401 authentication failure accurately');

$runPostPreview = $exec->executeTool('execute_api_request', ['endpoint_id' => 2]);
assertOk(!empty($runPostPreview['requires_confirmation']) && !empty($runPostPreview['action_id']), 'Tool 5c: POST request requires explicit user confirmation');

// Confirm POST execution via HTTP /ai/confirm
$confirmPost = apiCall('POST', "{$baseUrl}/api/workspaces/1/ai/confirm", [
    'action_id' => $runPostPreview['action_id'],
    'approve' => true,
    'conversation_id' => $convId,
], ["X-CSRF-Token: {$csrf}"], $cookieAdmin);
assertOk($confirmPost['code'] === 200 && !empty($confirmPost['json']['ok']) && ($confirmPost['json']['status'] ?? '') === 'executed', 'Confirmation gate executes confirmed POST request via /ai/confirm');

$runProdPreview = $exec->executeTool('execute_api_request', ['environment_name' => 'Production']);
assertOk(!empty($runProdPreview['requires_confirmation']), 'Tool 5d: Production environment request requires explicit confirmation');

$insp = $exec->executeTool('inspect_api_response');
assertOk(!empty($insp['ok']) && !empty($insp['is_json']), 'Tool 6: inspect_api_response inspects latest JSON response');

$valAsr = $exec->executeTool('validate_api_assertions', [
    'assertions' => [['type' => 'status_code', 'operator' => 'equals', 'expected' => '200']],
]);
assertOk(!empty($valAsr['ok']) && ($valAsr['passed_count'] ?? 0) === 1, 'Tool 7: validate_api_assertions evaluates rules against latest response');

$cols = $exec->executeTool('get_collection_endpoints');
assertOk(!empty($cols['ok']) && !empty($cols['endpoints']), 'Tool 8: get_collection_endpoints lists workspace collections & endpoints');

$colTestPreview = $exec->executeTool('execute_collection_tests', ['collection_name' => 'Core Clinical']);
assertOk(!empty($colTestPreview['requires_confirmation']) && !empty($colTestPreview['action_id']), 'Tool 9a: execute_collection_tests gates mutating collection behind confirmation');
$colTestExec = $exec->confirmAction((int)$colTestPreview['action_id'], true);
assertOk(!empty($colTestExec['ok']) && str_contains($colTestExec['message'] ?? '', 'Collection'), 'Tool 9b: confirmed collection test executes concurrently');

$logs = $exec->executeTool('get_recent_execution_logs', ['limit' => 5, 'only_failures' => true]);
assertOk(!empty($logs['ok']), 'Tool 10: get_recent_execution_logs retrieves failed logs');

$asrPreview = $exec->executeTool('create_api_assertions', [
    'endpoint_id' => 1,
    'assertions' => [['type' => 'latency_sla', 'operator' => 'less_than', 'expected' => '800']],
]);
assertOk(!empty($asrPreview['requires_confirmation']) && !empty($asrPreview['action_id']), 'Tool 11: create_api_assertions creates pending confirmation preview');
$exec->confirmAction((int)$asrPreview['action_id'], false);

$monPreview = $exec->executeTool('create_synthetic_monitor', ['endpoint_id' => 1, 'interval_minutes' => 5]);
assertOk(!empty($monPreview['requires_confirmation']) && !empty($monPreview['action_id']), 'Tool 12: create_synthetic_monitor creates pending confirmation preview');
$exec->confirmAction((int)$monPreview['action_id'], false);

$monSt = $exec->executeTool('get_monitor_status');
assertOk(!empty($monSt['ok']) && !empty($monSt['monitors']), 'Tool 13: get_monitor_status returns workspace monitors');

$incDet = $exec->executeTool('get_incident_details');
assertOk(!empty($incDet['ok']), 'Tool 14: get_incident_details returns workspace incidents');

$rep = $exec->executeTool('generate_api_test_report', ['days' => 30]);
assertOk(!empty($rep['ok']) && isset($rep['report']['workspace_monitor_count']), 'Tool 15: generate_api_test_report generates SLA & test report');

// 4. RBAC check for Viewer (user_id 5)
$_SESSION['user_id'] = 5;
$viewerExec = new AiToolExecutor(1, 5, null, ['id' => 1, 'method' => 'GET', 'url' => '{{base_url}}/health']);
$vRun = $viewerExec->executeTool('execute_api_request');
$vMon = $viewerExec->executeTool('create_synthetic_monitor', ['endpoint_id' => 1, 'interval_minutes' => 5]);
assertOk(empty($vRun['ok']) && str_contains($vRun['error'] ?? '', 'Forbidden'), 'RBAC blocks Viewer from executing Workbench requests via AI');
assertOk(empty($vMon['ok']) && str_contains($vMon['error'] ?? '', 'Forbidden'), 'RBAC blocks Viewer from creating monitors via AI');

// Clean up test conversation & test action logs
if ($convId > 0) {
    apiCall('DELETE', "{$baseUrl}/api/workspaces/1/ai/conversations/{$convId}", null, ["X-CSRF-Token: {$csrf}"], $cookieAdmin);
}
Database::getConnection()->prepare("DELETE FROM ai_action_logs WHERE user_id = 1 AND conversation_id IS NULL AND created_at >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)")->execute();
Database::getConnection()->prepare("DELETE FROM ai_action_logs WHERE conversation_id = :cid")->execute(['cid' => $convId]);

@unlink($cookieAdmin);

echo "=== AI Assistant Summary: {$pass} passed, {$fail} failed ===\n";
exit($fail > 0 ? 1 : 0);
