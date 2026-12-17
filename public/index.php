<?php
declare(strict_types=1);

// Handle static files cleanly when using PHP built-in server
if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $file = __DIR__ . $path;
    if ($path !== '/' && is_file($file)) {
        return false;
    }
}

$cfg = require dirname(__DIR__) . '/config/app.php';
date_default_timezone_set($cfg['timezone']);

require dirname(__DIR__) . '/vendor/autoload.php';

use HealthAlpha\Controllers\AdminController;
use HealthAlpha\Controllers\AiController;
use HealthAlpha\Controllers\AlertChannelController;
use HealthAlpha\Controllers\AuthController;
use HealthAlpha\Controllers\DashboardController;
use HealthAlpha\Controllers\FlowController;
use HealthAlpha\Controllers\IncidentController;
use HealthAlpha\Controllers\MockApiController;
use HealthAlpha\Controllers\MonitorController;
use HealthAlpha\Controllers\ReportController;
use HealthAlpha\Controllers\StatusPageController;
use HealthAlpha\Controllers\WorkbenchController;
use HealthAlpha\Controllers\WorkspaceController;
use HealthAlpha\Core\Response;
use HealthAlpha\Core\Router;
use HealthAlpha\Core\Security;

Security::startSecureSession();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($uri, PHP_URL_PATH) ?: '/';

// CSRF verification for mutating API routes
$csrfExempt = [
    '/api/auth/login',
    '/api/auth/verify-2fa',
    '/api/auth/password-reset/request',
    '/api/auth/password-reset/confirm',
];
if (str_starts_with($path, '/api/') && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) && !in_array($path, $csrfExempt, true)) {
    $hdrToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!Security::verifyCsrf($hdrToken)) {
        Response::json(['error' => 'Invalid or missing CSRF token'], 419);
    }
}

$router = new Router();

// Main SPA & Public Views
$router->get('/', function (): void {
    Response::view('app', ['csrfToken' => Security::csrfToken()]);
});
$router->get('/status/{slug}', [StatusPageController::class, 'renderPublic']);

// Built-in safe HealthAlpha Mock API endpoints
$router->get('/mock-api/{action}', [MockApiController::class, 'handle']);
$router->post('/mock-api/{action}', [MockApiController::class, 'handle']);

// Auth & Profile
$router->get('/api/auth/me', [AuthController::class, 'me']);
$router->post('/api/auth/login', [AuthController::class, 'login']);
$router->post('/api/auth/verify-2fa', [AuthController::class, 'verify2fa']);
$router->post('/api/auth/logout', [AuthController::class, 'logout']);
$router->post('/api/auth/2fa/setup', [AuthController::class, 'setup2fa']);
$router->post('/api/auth/2fa/enable', [AuthController::class, 'enable2fa']);
$router->post('/api/auth/2fa/disable', [AuthController::class, 'disable2fa']);
$router->post('/api/auth/password-reset/request', [AuthController::class, 'requestPasswordReset']);
$router->post('/api/auth/password-reset/confirm', [AuthController::class, 'resetPassword']);

// Workspaces & Environments
$router->get('/api/workspaces', [WorkspaceController::class, 'index']);
$router->post('/api/workspaces', [WorkspaceController::class, 'create']);
$router->get('/api/workspaces/{id}/environments', [WorkspaceController::class, 'environments']);
$router->post('/api/workspaces/{id}/environments', [WorkspaceController::class, 'saveEnvironment']);
$router->delete('/api/workspaces/{id}/environments/{envId}', [WorkspaceController::class, 'deleteEnvironment']);
$router->get('/api/workspaces/{id}/members', [WorkspaceController::class, 'members']);
$router->post('/api/workspaces/{id}/members', [WorkspaceController::class, 'assignMember']);

// Dashboard Telemetry
$router->get('/api/workspaces/{id}/dashboard', [DashboardController::class, 'summary']);

// Workbench, Collections & Import/Export
$router->get('/api/workspaces/{id}/collections', [WorkbenchController::class, 'collections']);
$router->post('/api/workspaces/{id}/collections', [WorkbenchController::class, 'createCollection']);
$router->post('/api/workspaces/{id}/collections/import', [WorkbenchController::class, 'importCollection']);
$router->get('/api/workspaces/{id}/collections/{collectionId}/export', [WorkbenchController::class, 'exportCollection']);
$router->post('/api/workspaces/{id}/endpoints', [WorkbenchController::class, 'saveEndpoint']);
$router->delete('/api/workspaces/{id}/endpoints/{endpointId}', [WorkbenchController::class, 'deleteEndpoint']);
$router->post('/api/workspaces/{id}/workbench/execute', [WorkbenchController::class, 'execute']);

// HealthAlpha AI Assistant
$router->get('/api/workspaces/{id}/ai/status', [AiController::class, 'status']);
$router->get('/api/workspaces/{id}/ai/conversations', [AiController::class, 'conversations']);
$router->get('/api/workspaces/{id}/ai/conversations/{convId}', [AiController::class, 'conversationMessages']);
$router->delete('/api/workspaces/{id}/ai/conversations/{convId}', [AiController::class, 'deleteConversation']);
$router->post('/api/workspaces/{id}/ai/chat', [AiController::class, 'chat']);
$router->post('/api/workspaces/{id}/ai/confirm', [AiController::class, 'confirm']);

// Chained API Test Flows
$router->get('/api/workspaces/{id}/flows', [FlowController::class, 'index']);
$router->post('/api/workspaces/{id}/flows', [FlowController::class, 'save']);
$router->post('/api/workspaces/{id}/flows/{flowId}/run', [FlowController::class, 'run']);
$router->get('/api/workspaces/{id}/flows/runs/{runId}/export', [FlowController::class, 'exportRun']);

// Monitors & Maintenance Windows
$router->get('/api/workspaces/{id}/monitors', [MonitorController::class, 'index']);
$router->post('/api/workspaces/{id}/monitors', [MonitorController::class, 'save']);
$router->post('/api/workspaces/{id}/monitors/{monitorId}/toggle', [MonitorController::class, 'toggle']);
$router->post('/api/workspaces/{id}/monitors/{monitorId}/run', [MonitorController::class, 'runNow']);
$router->get('/api/workspaces/{id}/monitors/{monitorId}/logs', [MonitorController::class, 'logs']);
$router->delete('/api/workspaces/{id}/monitors/{monitorId}', [MonitorController::class, 'delete']);
$router->get('/api/workspaces/{id}/maintenance', [MonitorController::class, 'maintenanceList']);
$router->post('/api/workspaces/{id}/maintenance', [MonitorController::class, 'maintenanceCreate']);
$router->delete('/api/workspaces/{id}/maintenance/{mwId}', [MonitorController::class, 'maintenanceDelete']);

// Incidents & Alert Channels
$router->get('/api/workspaces/{id}/incidents', [IncidentController::class, 'index']);
$router->post('/api/workspaces/{id}/incidents/{incidentId}/acknowledge', [IncidentController::class, 'acknowledge']);
$router->post('/api/workspaces/{id}/incidents/{incidentId}/resolve', [IncidentController::class, 'resolve']);
$router->post('/api/workspaces/{id}/incidents/{incidentId}/note', [IncidentController::class, 'updateNote']);
$router->get('/api/workspaces/{id}/alert-channels', [AlertChannelController::class, 'index']);
$router->post('/api/workspaces/{id}/alert-channels', [AlertChannelController::class, 'save']);
$router->post('/api/workspaces/{id}/alert-channels/{channelId}/test', [AlertChannelController::class, 'test']);
$router->delete('/api/workspaces/{id}/alert-channels/{channelId}', [AlertChannelController::class, 'delete']);

// Status Pages & SLA Reports
$router->get('/api/workspaces/{id}/status-pages', [StatusPageController::class, 'index']);
$router->post('/api/workspaces/{id}/status-pages', [StatusPageController::class, 'save']);
$router->delete('/api/workspaces/{id}/status-pages/{pageId}', [StatusPageController::class, 'delete']);
$router->get('/api/workspaces/{id}/reports/sla', [ReportController::class, 'sla']);

// Super Admin
$router->get('/api/admin/users', [AdminController::class, 'users']);
$router->post('/api/admin/users', [AdminController::class, 'saveUser']);
$router->get('/api/admin/settings', [AdminController::class, 'settings']);
$router->post('/api/admin/settings', [AdminController::class, 'saveSettings']);
$router->get('/api/admin/ai/models', [AdminController::class, 'aiModels']);
$router->get('/api/admin/audit-logs', [AdminController::class, 'auditLogs']);
$router->post('/api/admin/worker/run', [AdminController::class, 'runWorkerNow']);
$router->post('/api/admin/cleanup/run', [AdminController::class, 'runCleanupNow']);

$router->dispatch($method, $uri);
