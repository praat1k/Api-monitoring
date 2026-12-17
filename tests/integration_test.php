<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use HealthAlpha\Services\EncryptionService;
use HealthAlpha\Services\SsrfGuard;
use HealthAlpha\Services\TotpService;

$baseUrl = 'http://127.0.0.1:8080';
$pass = 0;
$fail = 0;

function assertTrue(bool $cond, string $label): void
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

function httpCall(string $method, string $url, ?array $body = null, array $headers = [], ?string $cookieJar = null): array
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

echo "=== HealthAlpha SRS Integration Verification ===\n";

// 1. Crypto & Security unit checks
$enc = new EncryptionService();
$secretText = 'ha_live_secret_token_2026';
$cipher = $enc->encrypt($secretText);
assertTrue(str_starts_with($cipher, 'gcm:') && $enc->decrypt($cipher) === $secretText, 'AES-256-GCM encryption/decryption roundtrip');

$totpSecret = TotpService::generateSecret();
$totpCode = TotpService::getCode($totpSecret);
assertTrue(TotpService::verifyCode($totpSecret, $totpCode), 'RFC 6238 TOTP 2FA code generation & verification');

$ssrfMeta = SsrfGuard::validateUrl('http://169.254.169.254/latest/meta-data/');
$ssrfPriv = SsrfGuard::validateUrl('http://10.0.0.12/admin');
assertTrue(!$ssrfMeta['allowed'] && !$ssrfPriv['allowed'], 'SSRF Guard blocks AWS metadata (169.254.169.254) and private RFC1918 (10.0.0.0/8)');

// 2. Public HTML & Status Page
$home = httpCall('GET', "{$baseUrl}/");
assertTrue($home['code'] === 200 && str_contains($home['raw'], 'HealthAlpha'), 'Main portal UI loads (HTTP 200)');

$statusPage = httpCall('GET', "{$baseUrl}/status/healthalpha-core");
assertTrue($statusPage['code'] === 200 && str_contains($statusPage['raw'], 'Component Uptime (Last 30 Days)'), 'Branded Status Page renders 30-day uptime bars');

// 3. Auth, CSRF, and RBAC
$cookieAdmin = tempnam(sys_get_temp_dir(), 'ha_adm_');
$login = httpCall('POST', "{$baseUrl}/api/auth/login", ['email' => 'admin@healthalpha.in', 'password' => 'HealthAlpha@2026'], [], $cookieAdmin);
assertTrue($login['code'] === 200 && !empty($login['json']['csrf_token']), 'Admin login succeeds with session & CSRF token');
$csrf = $login['json']['csrf_token'];

$csrfReject = httpCall('POST', "{$baseUrl}/api/workspaces", ['name' => 'NoCSRF'], [], $cookieAdmin);
assertTrue($csrfReject['code'] === 419, 'CSRF protection rejects POST without X-CSRF-Token (HTTP 419)');

$cookieViewer = tempnam(sys_get_temp_dir(), 'ha_view_');
$vLogin = httpCall('POST', "{$baseUrl}/api/auth/login", ['email' => 'viewer@healthalpha.in', 'password' => 'HealthAlpha@2026'], [], $cookieViewer);
$vCsrf = $vLogin['json']['csrf_token'] ?? '';
$rbacReject = httpCall('POST', "{$baseUrl}/api/workspaces", ['name' => 'Unauthorized'], ["X-CSRF-Token: {$vCsrf}"], $cookieViewer);
assertTrue($rbacReject['code'] === 403, 'RBAC enforces read-only Viewer cannot create workspaces (HTTP 403)');

// 4. Dashboard Telemetry
$dash = httpCall('GET', "{$baseUrl}/api/workspaces/1/dashboard", null, [], $cookieAdmin);
assertTrue($dash['code'] === 200 && isset($dash['json']['percentiles']['p95']), 'Dashboard telemetry returns health counts, latency series & P50/P95/P99');

// 5. Interactive Workbench Execution (Variable Substitution + GraphQL + Assertions)
$wbExec = httpCall('POST', "{$baseUrl}/api/workspaces/1/workbench/execute", [
    'method' => 'POST',
    'url' => '{{base_url}}/graphql',
    'body_type' => 'graphql',
    'body_payload' => json_encode(['query' => 'query { clinicStatus { healthy } }']),
    'assertions' => [
        ['type' => 'status_code', 'operator' => 'equals', 'expected' => '200'],
        ['type' => 'latency_sla', 'operator' => 'less_than', 'expected' => '1500'],
        ['type' => 'json_path', 'target' => '$.data.clinicStatus.healthy', 'operator' => 'equals', 'expected' => 'true'],
    ],
], ["X-CSRF-Token: {$csrf}"], $cookieAdmin);
assertTrue($wbExec['code'] === 200 && ($wbExec['json']['assertion_eval']['passed'] ?? false) === true, 'Workbench executes GraphQL with {{base_url}} substitution & JSONPath assertions');

// 6. Chained Multi-Step Flow Execution
$flowRun = httpCall('POST', "{$baseUrl}/api/workspaces/1/flows/1/run", [], ["X-CSRF-Token: {$csrf}"], $cookieAdmin);
assertTrue($flowRun['code'] === 200 && ($flowRun['json']['status'] ?? '') === 'passed' && (int)($flowRun['json']['passed_steps'] ?? 0) === 2, 'Chained Test Flow extracts access_token from Step 1 and authenticates Step 2');

// 7. Postman v2.1 Import & Export
$postmanDoc = [
    'info' => ['name' => 'Verification Suite'],
    'item' => [['name' => 'Mock Health', 'request' => ['method' => 'GET', 'url' => ['raw' => '{{base_url}}/health']]]],
];
$imp = httpCall('POST', "{$baseUrl}/api/workspaces/1/collections/import", ['document' => $postmanDoc], ["X-CSRF-Token: {$csrf}"], $cookieAdmin);
assertTrue($imp['code'] === 201 && (int)($imp['json']['imported_endpoints'] ?? 0) === 1, 'Postman v2.1 JSON import creates collection & endpoints');

// 8. SLA Reports (CSV & Dompdf PDF)
$csvRep = httpCall('GET', "{$baseUrl}/api/workspaces/1/reports/sla?days=30&format=csv", null, [], $cookieAdmin);
assertTrue($csvRep['code'] === 200 && str_contains($csvRep['raw'], 'HealthAlpha Private Limited'), 'SLA CSV report downloads properly');

$pdfRep = httpCall('GET', "{$baseUrl}/api/workspaces/1/reports/sla?days=30&format=pdf", null, [], $cookieAdmin);
assertTrue($pdfRep['code'] === 200 && str_starts_with($pdfRep['raw'], '%PDF-'), 'SLA PDF report generated via Dompdf');

@unlink($cookieAdmin);
@unlink($cookieViewer);

echo "=== Summary: {$pass} passed, {$fail} failed ===\n";
exit($fail > 0 ? 1 : 0);
