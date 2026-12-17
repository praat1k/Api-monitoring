<?php
declare(strict_types=1);

namespace HealthAlpha\Services;

use HealthAlpha\Controllers\WorkspaceController;
use HealthAlpha\Core\Auth;
use HealthAlpha\Core\Database;

final class AiToolExecutor
{
    private int $workspaceId;
    private int $userId;
    private ?int $conversationId;
    private array $workbenchDraft;
    private ?array $lastResponse;

    /** @var array<int, array> */
    private array $toolCards = [];
    /** @var array<int, array> */
    private array $pendingConfirmations = [];
    private ?array $workbenchSync = null;

    public function __construct(int $workspaceId, int $userId, ?int $conversationId, array $workbenchDraft = [], ?array $lastResponse = null)
    {
        $this->workspaceId = $workspaceId;
        $this->userId = $userId;
        $this->conversationId = $conversationId;
        $this->workbenchDraft = $workbenchDraft;
        $this->lastResponse = $lastResponse;
    }

    public function getToolCards(): array
    {
        return $this->toolCards;
    }

    public function getPendingConfirmations(): array
    {
        return $this->pendingConfirmations;
    }

    public function getWorkbenchSync(): ?array
    {
        return $this->workbenchSync;
    }

    /**
     * Tool schemas in canonical JSON Schema format for OpenAI / Gemini / Anthropic / Ollama.
     * @return array<int, array>
     */
    public static function getToolSchemas(): array
    {
        return [
            [
                'name' => 'get_current_workspace',
                'description' => 'Get the active workspace details and the current user role and permissions.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => new \stdClass(),
                ],
            ],
            [
                'name' => 'get_current_environment',
                'description' => 'Get the active environment (Dev, Staging, UAT, Production) and available variables (secrets masked).',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'environment_name' => ['type' => 'string', 'description' => 'Optional environment name to inspect instead of currently selected one'],
                    ],
                ],
            ],
            [
                'name' => 'get_current_api_request',
                'description' => 'Get the currently selected API request configuration in the API Workbench (method, URL, headers, query params, body, assertions).',
                'parameters' => [
                    'type' => 'object',
                    'properties' => new \stdClass(),
                ],
            ],
            [
                'name' => 'get_api_authentication_config',
                'description' => 'Inspect the authentication configuration of the current or specified endpoint (API Key, Bearer Token, Basic, OAuth2) and verify whether referenced environment variables exist (without exposing secrets).',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'endpoint_id' => ['type' => 'integer', 'description' => 'Optional endpoint ID; defaults to current Workbench endpoint'],
                    ],
                ],
            ],
            [
                'name' => 'execute_api_request',
                'description' => 'Execute an HTTP/GraphQL API request through the HealthAlpha PHP cURL engine with SSRF protection and AssertionEngine evaluation. Mutating methods (POST, PUT, PATCH, DELETE) or Production targets require confirmation.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'endpoint_id' => ['type' => 'integer', 'description' => 'Optional saved endpoint ID to run instead of current Workbench draft'],
                        'endpoint_name' => ['type' => 'string', 'description' => 'Optional saved endpoint name to find and run'],
                        'method' => ['type' => 'string', 'description' => 'Optional HTTP method override (GET, POST, PUT, PATCH, DELETE, HEAD, OPTIONS)'],
                        'url' => ['type' => 'string', 'description' => 'Optional URL override (supports {{base_url}} variables)'],
                        'environment_name' => ['type' => 'string', 'description' => 'Optional environment name override (e.g. Dev, Staging, UAT, Production)'],
                        'extra_assertions' => [
                            'type' => 'array',
                            'description' => 'Optional additional assertions to evaluate on this run',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'type' => ['type' => 'string', 'enum' => ['status_code', 'latency_sla', 'json_path', 'header', 'body', 'ssl_expiry']],
                                    'target' => ['type' => 'string'],
                                    'operator' => ['type' => 'string'],
                                    'expected' => ['type' => 'string'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            [
                'name' => 'inspect_api_response',
                'description' => 'Inspect the latest API execution response (HTTP status, headers, latency breakdown, JSON structure, SSL metadata, and failure diagnosis).',
                'parameters' => [
                    'type' => 'object',
                    'properties' => new \stdClass(),
                ],
            ],
            [
                'name' => 'validate_api_assertions',
                'description' => 'Evaluate a list of assertion rules against the most recent API response using AssertionEngine.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'assertions' => [
                            'type' => 'array',
                            'description' => 'Assertion rules to evaluate',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'type' => ['type' => 'string', 'enum' => ['status_code', 'latency_sla', 'json_path', 'header', 'body', 'ssl_expiry']],
                                    'target' => ['type' => 'string'],
                                    'operator' => ['type' => 'string'],
                                    'expected' => ['type' => 'string'],
                                ],
                                'required' => ['type', 'operator'],
                            ],
                        ],
                    ],
                    'required' => ['assertions'],
                ],
            ],
            [
                'name' => 'get_collection_endpoints',
                'description' => 'List collections and saved API endpoints in the active workspace.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'collection_id' => ['type' => 'integer', 'description' => 'Optional collection ID filter'],
                        'collection_name' => ['type' => 'string', 'description' => 'Optional collection name filter'],
                    ],
                ],
            ],
            [
                'name' => 'execute_collection_tests',
                'description' => 'Execute all endpoints in a collection concurrently using PHP curl_multi_* and evaluate assertions.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'collection_id' => ['type' => 'integer', 'description' => 'Collection ID to run'],
                        'collection_name' => ['type' => 'string', 'description' => 'Collection name to run'],
                    ],
                ],
            ],
            [
                'name' => 'get_recent_execution_logs',
                'description' => 'Fetch recent synthetic monitor execution logs from the database (can filter to failed checks only).',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'description' => 'Number of logs to return (default 10, max 50)'],
                        'only_failures' => ['type' => 'boolean', 'description' => 'If true, return only failed checks (is_success = 0)'],
                        'monitor_name' => ['type' => 'string', 'description' => 'Optional monitor name filter'],
                    ],
                ],
            ],
            [
                'name' => 'create_api_assertions',
                'description' => 'Prepare and preview structured AssertionEngine rules for the current endpoint and request user confirmation before saving them.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'endpoint_id' => ['type' => 'integer', 'description' => 'Optional endpoint ID; defaults to current Workbench endpoint'],
                        'mode' => ['type' => 'string', 'enum' => ['append', 'replace'], 'description' => 'Whether to append to existing assertions or replace them'],
                        'assertions' => [
                            'type' => 'array',
                            'description' => 'Assertion rules in HealthAlpha AssertionEngine format',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'type' => ['type' => 'string', 'enum' => ['status_code', 'latency_sla', 'json_path', 'header', 'body', 'ssl_expiry']],
                                    'target' => ['type' => 'string'],
                                    'operator' => ['type' => 'string'],
                                    'expected' => ['type' => 'string'],
                                ],
                                'required' => ['type', 'operator'],
                            ],
                        ],
                    ],
                    'required' => ['assertions'],
                ],
            ],
            [
                'name' => 'create_synthetic_monitor',
                'description' => 'Prepare a synthetic monitor configuration for the active or specified endpoint and ask the user for confirmation before saving to the database.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'endpoint_id' => ['type' => 'integer', 'description' => 'Optional endpoint ID; defaults to current Workbench endpoint'],
                        'name' => ['type' => 'string', 'description' => 'Monitor name'],
                        'interval_minutes' => ['type' => 'integer', 'description' => 'Polling interval in minutes (1, 3, 5, 15, 30, 60, 360, or 1440)'],
                        'failure_threshold' => ['type' => 'integer', 'description' => 'Consecutive failures before opening an incident (1-5, default 2)'],
                    ],
                ],
            ],
            [
                'name' => 'get_monitor_status',
                'description' => 'Get current status, 24h uptime, average latency, and SSL expiry of synthetic monitors in the workspace.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'monitor_name' => ['type' => 'string', 'description' => 'Optional monitor name filter'],
                    ],
                ],
            ],
            [
                'name' => 'get_incident_details',
                'description' => 'Get open or recent incidents, root cause notes, and alert delivery logs in the workspace.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => ['type' => 'string', 'enum' => ['all', 'open', 'acknowledged', 'resolved'], 'description' => 'Optional incident status filter'],
                    ],
                ],
            ],
            [
                'name' => 'generate_api_test_report',
                'description' => 'Generate a consolidated API test & SLA compliance report for the active endpoint or workspace.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'days' => ['type' => 'integer', 'description' => 'SLA reporting window in days (default 30)'],
                        'include_live_test' => ['type' => 'boolean', 'description' => 'If true and current request is safe GET/HEAD, include a live probe result'],
                    ],
                ],
            ],
        ];
    }

    public function executeTool(string $name, array $args = []): array
    {
        try {
            return match ($name) {
                'get_current_workspace' => $this->getCurrentWorkspace(),
                'get_current_environment' => $this->getCurrentEnvironment($args),
                'get_current_api_request' => $this->getCurrentApiRequest(),
                'get_api_authentication_config' => $this->getApiAuthenticationConfig($args),
                'execute_api_request' => $this->executeApiRequest($args, false),
                'inspect_api_response' => $this->inspectApiResponse(),
                'validate_api_assertions' => $this->validateApiAssertions($args),
                'get_collection_endpoints' => $this->getCollectionEndpoints($args),
                'execute_collection_tests' => $this->executeCollectionTests($args, false),
                'get_recent_execution_logs' => $this->getRecentExecutionLogs($args),
                'create_api_assertions' => $this->createApiAssertions($args),
                'create_synthetic_monitor' => $this->createSyntheticMonitor($args),
                'get_monitor_status' => $this->getMonitorStatus($args),
                'get_incident_details' => $this->getIncidentDetails($args),
                'generate_api_test_report' => $this->generateApiTestReport($args),
                default => ['ok' => false, 'error' => "Unknown tool: {$name}"],
            };
        } catch (\Throwable $e) {
            $this->logAction($name, 'failed', null, null, $args, $e->getMessage());
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public function confirmAction(int $actionId, bool $approve): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'SELECT * FROM ai_action_logs WHERE id = :id AND workspace_id = :ws AND user_id = :uid LIMIT 1'
        );
        $stmt->execute(['id' => $actionId, 'ws' => $this->workspaceId, 'uid' => $this->userId]);
        $action = $stmt->fetch();
        if (!$action) {
            return ['ok' => false, 'error' => 'Pending AI action not found'];
        }
        if ($action['action_status'] !== 'pending_confirmation') {
            return ['ok' => false, 'error' => 'This action has already been processed (' . $action['action_status'] . ')'];
        }

        $payload = json_decode((string)$action['payload_json'], true) ?: [];

        if (!$approve) {
            $pdo->prepare("UPDATE ai_action_logs SET action_status = 'cancelled', result_summary = 'Cancelled by user' WHERE id = :id")
                ->execute(['id' => $actionId]);
            Auth::audit('ai.action_cancel', 'ai_action_log', (string)$actionId, ['action_type' => $action['action_type']], $this->workspaceId);
            return [
                'ok' => true,
                'status' => 'cancelled',
                'message' => 'Action cancelled. No changes or requests were executed.',
                'tool_cards' => [[
                    'kind' => 'info',
                    'status' => 'CANCELLED',
                    'title' => 'Action Cancelled',
                    'summary' => 'User cancelled ' . $action['action_type'] . '.',
                ]],
            ];
        }

        switch ($action['action_type']) {
            case 'execute_api_request':
                if (!Auth::can('workbench.run', $this->workspaceId)) {
                    return ['ok' => false, 'error' => 'Forbidden: insufficient RBAC permissions (workbench.run)'];
                }
                $res = $this->executeApiRequest($payload, true);
                $pdo->prepare("UPDATE ai_action_logs SET action_status = :st, result_summary = :sum WHERE id = :id")
                    ->execute([
                        'st' => !empty($res['ok']) ? 'executed' : 'failed',
                        'sum' => (string)($res['summary'] ?? 'Executed confirmed request'),
                        'id' => $actionId,
                    ]);
                Auth::audit('ai.execute_confirmed', 'api_endpoint', (string)($action['related_endpoint_id'] ?? ''), [
                    'method' => $res['method'] ?? '',
                    'status_code' => $res['status_code'] ?? 0,
                ], $this->workspaceId);
                return [
                    'ok' => (bool)($res['ok'] ?? false),
                    'status' => 'executed',
                    'message' => $this->formatExecutionConfirmationMessage($res),
                    'tool_cards' => $this->toolCards,
                    'workbench_sync' => $this->workbenchSync,
                ];

            case 'execute_collection_tests':
                if (!Auth::can('workbench.run', $this->workspaceId)) {
                    return ['ok' => false, 'error' => 'Forbidden: insufficient RBAC permissions (workbench.run)'];
                }
                $res = $this->executeCollectionTests($payload, true);
                $pdo->prepare("UPDATE ai_action_logs SET action_status = 'executed', result_summary = :sum WHERE id = :id")
                    ->execute(['sum' => (string)($res['summary'] ?? 'Collection executed'), 'id' => $actionId]);
                Auth::audit('ai.collection_test_confirmed', 'collection', (string)($payload['collection_id'] ?? ''), [
                    'total_tested' => $res['total_tested'] ?? 0,
                    'failed' => $res['failed_requests'] ?? 0,
                ], $this->workspaceId);
                return [
                    'ok' => true,
                    'status' => 'executed',
                    'message' => (string)($res['summary'] ?? 'Collection tests completed.'),
                    'tool_cards' => $this->toolCards,
                ];

            case 'create_api_assertions':
                if (!Auth::can('collection.manage', $this->workspaceId)) {
                    return ['ok' => false, 'error' => 'Forbidden: insufficient RBAC permissions (collection.manage)'];
                }
                $res = $this->persistAssertions($payload);
                $pdo->prepare("UPDATE ai_action_logs SET action_status = 'executed', result_summary = :sum WHERE id = :id")
                    ->execute(['sum' => $res['summary'], 'id' => $actionId]);
                Auth::audit('ai.assertions_save', 'api_endpoint', (string)($payload['endpoint_id'] ?? ''), [
                    'count' => count($res['assertions']),
                ], $this->workspaceId);
                return [
                    'ok' => true,
                    'status' => 'executed',
                    'message' => $res['summary'],
                    'tool_cards' => [[
                        'kind' => 'assertions',
                        'status' => 'SAVED',
                        'title' => 'Assertions Saved',
                        'assertions' => $res['assertions'],
                        'summary' => $res['summary'],
                    ]],
                    'workbench_sync' => [
                        'assertions' => $res['assertions'],
                        'endpoint_id' => $payload['endpoint_id'] ?? null,
                    ],
                ];

            case 'create_synthetic_monitor':
                if (!Auth::can('monitor.manage', $this->workspaceId)) {
                    return ['ok' => false, 'error' => 'Forbidden: insufficient RBAC permissions (monitor.manage)'];
                }
                $res = $this->persistSyntheticMonitor($payload);
                if (!$res['ok']) {
                    $pdo->prepare("UPDATE ai_action_logs SET action_status = 'failed', result_summary = :sum WHERE id = :id")
                        ->execute(['sum' => $res['error'], 'id' => $actionId]);
                    return $res;
                }
                $pdo->prepare("UPDATE ai_action_logs SET action_status = 'executed', related_endpoint_id = :eid, result_summary = :sum WHERE id = :id")
                    ->execute(['eid' => $res['endpoint_id'], 'sum' => $res['summary'], 'id' => $actionId]);
                Auth::audit('ai.monitor_create', 'monitor', (string)$res['monitor_id'], [
                    'name' => $res['name'],
                    'interval_sec' => $res['interval_sec'],
                ], $this->workspaceId);
                return [
                    'ok' => true,
                    'status' => 'executed',
                    'message' => $res['summary'],
                    'tool_cards' => [[
                        'kind' => 'monitor',
                        'status' => 'CREATED',
                        'title' => 'Synthetic Monitor Created',
                        'monitor_id' => $res['monitor_id'],
                        'name' => $res['name'],
                        'interval_sec' => $res['interval_sec'],
                        'summary' => $res['summary'],
                    ]],
                    'workbench_sync' => ['refresh_monitors' => true],
                ];

            default:
                return ['ok' => false, 'error' => 'Unsupported confirmation action type: ' . $action['action_type']];
        }
    }

    private function getCurrentWorkspace(): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT id, name, slug, description, created_at FROM workspaces WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $this->workspaceId]);
        $ws = $stmt->fetch();
        $user = Auth::requireAuth();
        $role = Auth::effectiveRole($user, $this->workspaceId);

        return [
            'ok' => (bool)$ws,
            'workspace' => $ws ?: null,
            'user_role' => $role,
            'can_run_workbench' => Auth::can('workbench.run', $this->workspaceId),
            'can_manage_collections' => Auth::can('collection.manage', $this->workspaceId),
            'can_manage_monitors' => Auth::can('monitor.manage', $this->workspaceId),
        ];
    }

    private function getCurrentEnvironment(array $args): array
    {
        $envRow = $this->resolveEnvironment($args['environment_name'] ?? null);
        if (!$envRow) {
            return ['ok' => true, 'environment' => null, 'variables' => []];
        }
        $raw = (new EncryptionService())->decryptJson((string)$envRow['variables_json_encrypted']);
        $safeVars = [];
        foreach ($raw as $k => $v) {
            $isSecret = is_array($v)
                ? !empty($v['secret'])
                : (str_contains(strtolower((string)$k), 'secret') || str_contains(strtolower((string)$k), 'token') || str_contains(strtolower((string)$k), 'key') || str_contains(strtolower((string)$k), 'pass'));
            $val = is_array($v) ? (string)($v['value'] ?? '') : (string)$v;
            $safeVars[] = [
                'key' => $k,
                'value' => $isSecret ? AiSecurityHelper::maskSecret($val) : $val,
                'secret' => $isSecret,
                'is_set' => $val !== '',
            ];
        }

        return [
            'ok' => true,
            'environment' => [
                'id' => (int)$envRow['id'],
                'name' => $envRow['name'],
                'is_default' => (bool)$envRow['is_default'],
            ],
            'variables' => $safeVars,
        ];
    }

    private function getCurrentApiRequest(): array
    {
        $req = $this->resolveActiveRequest();
        $secrets = AiSecurityHelper::collectKnownSecrets($this->workspaceId, $req['environment_id'] ?? null, $req);
        $safeReq = AiSecurityHelper::redactRequestDraft($req, $secrets);

        return [
            'ok' => true,
            'request' => $safeReq,
        ];
    }

    private function getApiAuthenticationConfig(array $args): array
    {
        $req = $this->resolveActiveRequest($args['endpoint_id'] ?? null);
        $envRow = $this->resolveEnvironment(null);
        $envId = $envRow ? (int)$envRow['id'] : null;
        $varsMap = WorkspaceController::getEnvironmentVariablesMap($this->workspaceId, $envId);
        $secrets = AiSecurityHelper::collectKnownSecrets($this->workspaceId, $envId, $req);

        $auth = is_array($req['auth'] ?? null) ? $req['auth'] : ['type' => 'none'];
        $authType = $auth['type'] ?? 'none';
        $detectedSources = [];
        $missingVars = [];

        $checkTemplateVars = function (string $val) use ($varsMap, &$missingVars): array {
            $refs = [];
            if (preg_match_all('/\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}/', $val, $matches)) {
                foreach ($matches[1] as $varName) {
                    $exists = array_key_exists($varName, $varsMap) && $varsMap[$varName] !== '';
                    $refs[] = ['variable' => $varName, 'resolved' => $exists];
                    if (!$exists) {
                        $missingVars[] = $varName;
                    }
                }
            }
            return $refs;
        };

        if ($authType === 'bearer') {
            $tok = (string)($auth['token'] ?? '');
            $detectedSources[] = [
                'source' => 'auth_helper',
                'type' => 'bearer',
                'token_preview' => str_contains($tok, '{{') ? $tok : AiSecurityHelper::maskSecret($tok),
                'variables' => $checkTemplateVars($tok),
                'configured' => $tok !== '',
            ];
        } elseif ($authType === 'basic') {
            $u = (string)($auth['username'] ?? '');
            $p = (string)($auth['password'] ?? '');
            $detectedSources[] = [
                'source' => 'auth_helper',
                'type' => 'basic',
                'username' => $u,
                'password_configured' => $p !== '',
                'variables' => array_merge($checkTemplateVars($u), $checkTemplateVars($p)),
                'configured' => $u !== '' && $p !== '',
            ];
        } elseif ($authType === 'apikey') {
            $kName = (string)($auth['key_name'] ?? '');
            $kVal = (string)($auth['key_value'] ?? '');
            $detectedSources[] = [
                'source' => 'auth_helper',
                'type' => 'apikey',
                'in' => $auth['in'] ?? 'header',
                'key_name' => $kName,
                'value_preview' => str_contains($kVal, '{{') ? $kVal : AiSecurityHelper::maskSecret($kVal),
                'variables' => $checkTemplateVars($kVal),
                'configured' => $kName !== '' && $kVal !== '',
            ];
        } elseif ($authType === 'oauth2_client_credentials') {
            $detectedSources[] = [
                'source' => 'auth_helper',
                'type' => 'oauth2_client_credentials',
                'token_url' => (string)($auth['token_url'] ?? ''),
                'client_id_set' => !empty($auth['client_id']),
                'client_secret_set' => !empty($auth['client_secret']),
                'configured' => !empty($auth['token_url']) && !empty($auth['client_id']) && !empty($auth['client_secret']),
            ];
        }

        // Also inspect headers & query params for Authorization / API Key headers!
        foreach (($req['headers'] ?? []) as $h) {
            if (!is_array($h) || (isset($h['enabled']) && !$h['enabled'])) {
                continue;
            }
            $hk = (string)($h['key'] ?? '');
            $hv = (string)($h['value'] ?? '');
            $lower = strtolower($hk);
            if (in_array($lower, ['authorization', 'x-api-key', 'api-key', 'x-auth-token'], true) || str_contains($lower, 'api-key') || str_contains($lower, 'token')) {
                $inferredType = $lower === 'authorization'
                    ? (stripos($hv, 'bearer') !== false ? 'bearer_header' : (stripos($hv, 'basic') !== false ? 'basic_header' : 'authorization_header'))
                    : 'apikey_header';
                $detectedSources[] = [
                    'source' => 'request_header',
                    'type' => $inferredType,
                    'header_name' => $hk,
                    'value_preview' => str_contains($hv, '{{') ? $hv : AiSecurityHelper::maskSecret($hv),
                    'variables' => $checkTemplateVars($hv),
                    'configured' => $hv !== '',
                ];
            }
        }

        foreach (($req['query_params'] ?? []) as $qp) {
            if (!is_array($qp) || (isset($qp['enabled']) && !$qp['enabled'])) {
                continue;
            }
            $qk = (string)($qp['key'] ?? '');
            $qv = (string)($qp['value'] ?? '');
            $lower = strtolower($qk);
            if (str_contains($lower, 'key') || str_contains($lower, 'token') || str_contains($lower, 'auth')) {
                $detectedSources[] = [
                    'source' => 'query_param',
                    'type' => 'apikey_query',
                    'param_name' => $qk,
                    'value_preview' => str_contains($qv, '{{') ? $qv : AiSecurityHelper::maskSecret($qv),
                    'variables' => $checkTemplateVars($qv),
                    'configured' => $qv !== '',
                ];
            }
        }

        $safeReq = AiSecurityHelper::redactRequestDraft($req, $secrets);

        return [
            'ok' => true,
            'endpoint_name' => $safeReq['name'] ?? 'Untitled Request',
            'method' => $safeReq['method'] ?? 'GET',
            'url' => $safeReq['url'] ?? '',
            'environment' => $envRow ? ['id' => (int)$envRow['id'], 'name' => $envRow['name']] : null,
            'auth_helper_type' => $authType,
            'detected_auth_mechanisms' => $detectedSources,
            'has_authentication' => !empty($detectedSources),
            'missing_variables' => array_values(array_unique($missingVars)),
        ];
    }

    private function executeApiRequest(array $args, bool $confirmed): array
    {
        if (!Auth::can('workbench.run', $this->workspaceId)) {
            return ['ok' => false, 'error' => 'Forbidden: insufficient RBAC permissions (workbench.run)'];
        }

        $req = $this->resolveActiveRequest($args['endpoint_id'] ?? null, $args['endpoint_name'] ?? null);
        if (!empty($args['method'])) {
            $req['method'] = strtoupper(trim((string)$args['method']));
        }
        if (!empty($args['url'])) {
            $req['url'] = trim((string)$args['url']);
        }
        if (trim((string)($req['url'] ?? '')) === '') {
            return ['ok' => false, 'error' => 'No endpoint URL is selected or provided. Please select an endpoint in the Workbench or specify a URL.'];
        }

        $envRow = $this->resolveEnvironment($args['environment_name'] ?? null);
        $envId = $envRow ? (int)$envRow['id'] : ($req['environment_id'] ?? null);
        $envName = $envRow['name'] ?? 'Default';

        $method = strtoupper((string)($req['method'] ?? 'GET'));
        $isMutating = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);
        $isProduction = strcasecmp($envName, 'Production') === 0;

        if (!$confirmed && ($isMutating || $isProduction)) {
            $reasons = [];
            if ($isMutating) {
                $reasons[] = "{$method} requests can modify server state";
            }
            if ($isProduction) {
                $reasons[] = "Target environment is Production";
            }
            $actionPayload = [
                'endpoint_id' => $req['id'] ?? 0,
                'method' => $method,
                'url' => $req['url'],
                'environment_name' => $envName,
                'extra_assertions' => $args['extra_assertions'] ?? [],
                'draft_snapshot' => $req,
            ];
            $actionId = $this->logAction(
                'execute_api_request',
                'pending_confirmation',
                !empty($req['id']) ? (int)$req['id'] : null,
                null,
                $actionPayload,
                implode('; ', $reasons)
            );
            $card = [
                'kind' => 'confirmation',
                'action_id' => $actionId,
                'action_type' => 'execute_api_request',
                'status' => 'REQUIRES CONFIRMATION',
                'title' => "Confirm {$method} Request Execution",
                'endpoint_name' => $req['name'] ?? 'Untitled Request',
                'method' => $method,
                'url' => $req['url'],
                'environment' => $envName,
                'reason' => implode('. ', $reasons) . '.',
            ];
            $this->pendingConfirmations[] = $card;
            $this->toolCards[] = $card;
            return [
                'ok' => true,
                'requires_confirmation' => true,
                'action_id' => $actionId,
                'reason' => $card['reason'],
                'message' => 'Confirmation required before executing this request. Please approve or cancel using the confirmation card.',
            ];
        }

        // If confirmed with snapshot, prefer snapshot so draft edits stay consistent
        if ($confirmed && !empty($args['draft_snapshot']) && is_array($args['draft_snapshot'])) {
            $req = $args['draft_snapshot'];
            if (!empty($args['method'])) $req['method'] = strtoupper((string)$args['method']);
            if (!empty($args['url'])) $req['url'] = (string)$args['url'];
        }

        $vars = WorkspaceController::getEnvironmentVariablesMap($this->workspaceId, $envId ? (int)$envId : null);
        $secrets = AiSecurityHelper::collectKnownSecrets($this->workspaceId, $envId ? (int)$envId : null, $req);

        $assertions = is_array($req['assertions'] ?? null) ? $req['assertions'] : [];
        if (!empty($args['extra_assertions']) && is_array($args['extra_assertions'])) {
            $assertions = array_merge($assertions, $args['extra_assertions']);
        }

        $result = HttpRunnerService::executeSingle($req, $vars);
        $eval = AssertionEngine::evaluate($assertions, $result);

        $this->lastResponse = [
            'request' => AiSecurityHelper::redactRequestDraft($req, $secrets),
            'response' => $result,
            'assertion_eval' => $eval,
            'environment' => $envName,
        ];

        // Redact secrets before returning to AI model or storing in AI logs/UI cards
        $redactedResult = AiSecurityHelper::redactData($result, $secrets);
        $authSummary = $this->getApiAuthenticationConfig(['endpoint_id' => $req['id'] ?? 0]);
        $diagnosis = $this->analyzeHttpOutcome($result, $eval, $authSummary);

        $passedCount = count(array_filter($eval['results'] ?? [], fn($r) => !empty($r['passed'])));
        $failedCount = count($eval['results'] ?? []) - $passedCount;
        $statusOk = empty($result['curl_error']) && !empty($eval['passed']);

        $card = [
            'kind' => 'execution',
            'status' => !empty($result['curl_error']) ? 'ERROR' : ($statusOk ? 'SUCCESS' : 'FAILED'),
            'title' => 'API TEST RESULT',
            'endpoint_name' => $req['name'] ?? 'Untitled Request',
            'method' => $method,
            'url' => $redactedResult['resolved_url'] ?? $req['url'],
            'environment' => $envName,
            'http_status' => (int)($result['status_code'] ?? 0),
            'total_ms' => $result['total_ms'] ?? 0,
            'auth_label' => $diagnosis['auth_label'],
            'auth_result' => $diagnosis['auth_result'],
            'assertions_passed' => $passedCount,
            'assertions_failed' => $failedCount,
            'failure_reasons' => $eval['failure_reasons'] ?? [],
            'curl_error' => $redactedResult['curl_error'] ?? '',
        ];
        $this->toolCards[] = $card;

        // Sync back to Workbench Live Response (with redacted headers/body)
        $this->workbenchSync = [
            'live_response' => [
                'response' => $redactedResult,
                'assertion_eval' => $eval,
            ],
        ];

        $summaryText = sprintf(
            '%s %s -> HTTP %d (%s ms), %d/%d assertions passed',
            $method,
            $req['name'] ?? $req['url'],
            (int)($result['status_code'] ?? 0),
            $result['total_ms'] ?? 0,
            $passedCount,
            $passedCount + $failedCount
        );
        $this->logAction(
            'execute_api_request',
            $statusOk ? 'executed' : 'failed',
            !empty($req['id']) ? (int)$req['id'] : null,
            null,
            ['method' => $method, 'url' => $req['url'], 'environment' => $envName],
            $summaryText
        );
        Auth::audit('ai.workbench_execute', 'api_endpoint', (string)($req['id'] ?? ''), [
            'method' => $method,
            'status_code' => (int)($result['status_code'] ?? 0),
            'total_ms' => $result['total_ms'] ?? 0,
        ], $this->workspaceId);

        return [
            'ok' => $statusOk,
            'summary' => $summaryText,
            'endpoint_name' => $req['name'] ?? 'Untitled Request',
            'method' => $method,
            'environment' => $envName,
            'status_code' => (int)($result['status_code'] ?? 0),
            'total_ms' => $result['total_ms'] ?? 0,
            'timings_ms' => [
                'dns' => $result['dns_ms'] ?? 0,
                'connect' => $result['connect_ms'] ?? 0,
                'tls' => $result['tls_ms'] ?? 0,
                'ttfb' => $result['ttfb_ms'] ?? 0,
                'download' => $result['download_ms'] ?? 0,
            ],
            'ssl_expiry_days' => $result['ssl_expiry_days'] ?? null,
            'curl_error' => $redactedResult['curl_error'] ?? '',
            'headers' => $redactedResult['headers'] ?? [],
            'body_excerpt' => AiSecurityHelper::truncateForModel((string)($redactedResult['body'] ?? ''), 4000),
            'assertion_eval' => $eval,
            'diagnosis' => $diagnosis,
        ];
    }

    private function inspectApiResponse(): array
    {
        if (empty($this->lastResponse) || empty($this->lastResponse['response'])) {
            return [
                'ok' => false,
                'error' => 'No API response is currently loaded. Run execute_api_request first or click Send in the Workbench.',
            ];
        }
        $r = $this->lastResponse['response'];
        $ev = $this->lastResponse['assertion_eval'] ?? ['passed' => null, 'results' => [], 'failure_reasons' => []];
        $req = $this->lastResponse['request'] ?? [];
        $secrets = AiSecurityHelper::collectKnownSecrets($this->workspaceId, null, $req);
        $redacted = AiSecurityHelper::redactData($r, $secrets);

        $decoded = json_decode((string)($redacted['body'] ?? ''), true);
        $isJson = json_last_error() === JSON_ERROR_NONE;

        return [
            'ok' => true,
            'endpoint_name' => $req['name'] ?? 'Active Request',
            'method' => $req['method'] ?? 'GET',
            'status_code' => (int)($redacted['status_code'] ?? 0),
            'total_ms' => $redacted['total_ms'] ?? 0,
            'size_bytes' => $redacted['size_bytes'] ?? 0,
            'ssl_expiry_days' => $redacted['ssl_expiry_days'] ?? null,
            'curl_error' => $redacted['curl_error'] ?? '',
            'is_json' => $isJson,
            'top_level_keys' => is_array($decoded) ? array_slice(array_keys($decoded), 0, 30) : [],
            'headers' => $redacted['headers'] ?? [],
            'body_excerpt' => AiSecurityHelper::truncateForModel((string)($redacted['body'] ?? ''), 4500),
            'assertion_eval' => $ev,
        ];
    }

    private function validateApiAssertions(array $args): array
    {
        $rules = $args['assertions'] ?? [];
        if (!is_array($rules) || empty($rules)) {
            return ['ok' => false, 'error' => 'Provide one or more assertion rules to validate.'];
        }
        if (empty($this->lastResponse) || empty($this->lastResponse['response'])) {
            return ['ok' => false, 'error' => 'No executed response available yet. Execute the API request first.'];
        }
        $eval = AssertionEngine::evaluate($rules, $this->lastResponse['response']);
        $passedCount = count(array_filter($eval['results'], fn($r) => !empty($r['passed'])));
        $totalCount = count($eval['results']);

        $this->toolCards[] = [
            'kind' => 'assertions',
            'status' => $eval['passed'] ? 'PASSED' : 'FAILED',
            'title' => 'Assertion Validation',
            'assertions' => $eval['results'],
            'summary' => "{$passedCount}/{$totalCount} assertions passed.",
        ];

        return [
            'ok' => $eval['passed'],
            'passed_count' => $passedCount,
            'total_count' => $totalCount,
            'assertion_eval' => $eval,
        ];
    }

    private function getCollectionEndpoints(array $args): array
    {
        $pdo = Database::getConnection();
        $cStmt = $pdo->prepare('SELECT id, name, description FROM collections WHERE workspace_id = :ws ORDER BY id ASC');
        $cStmt->execute(['ws' => $this->workspaceId]);
        $collections = $cStmt->fetchAll();

        $eStmt = $pdo->prepare('SELECT id, collection_id, name, method, url, auth_json, body_type, assertions_json FROM api_endpoints WHERE workspace_id = :ws ORDER BY id ASC');
        $eStmt->execute(['ws' => $this->workspaceId]);
        $endpoints = $eStmt->fetchAll();

        $filterColId = !empty($args['collection_id']) ? (int)$args['collection_id'] : null;
        $filterColName = trim((string)($args['collection_name'] ?? ''));

        if ($filterColId === null && $filterColName !== '') {
            foreach ($collections as $c) {
                if (stripos($c['name'], $filterColName) !== false) {
                    $filterColId = (int)$c['id'];
                    break;
                }
            }
        }

        $safeEndpoints = [];
        foreach ($endpoints as $ep) {
            if ($filterColId !== null && (int)$ep['collection_id'] !== $filterColId) {
                continue;
            }
            $auth = json_decode((string)$ep['auth_json'], true) ?: ['type' => 'none'];
            $safeEndpoints[] = [
                'id' => (int)$ep['id'],
                'collection_id' => $ep['collection_id'] ? (int)$ep['collection_id'] : null,
                'name' => $ep['name'],
                'method' => $ep['method'],
                'url' => $ep['url'],
                'auth_type' => $auth['type'] ?? 'none',
                'body_type' => $ep['body_type'],
                'assertions_count' => count(json_decode((string)$ep['assertions_json'], true) ?: []),
            ];
        }

        return [
            'ok' => true,
            'collections' => $collections,
            'endpoints' => $safeEndpoints,
        ];
    }

    private function executeCollectionTests(array $args, bool $confirmed): array
    {
        if (!Auth::can('workbench.run', $this->workspaceId)) {
            return ['ok' => false, 'error' => 'Forbidden: insufficient RBAC permissions (workbench.run)'];
        }

        $pdo = Database::getConnection();
        $colId = !empty($args['collection_id']) ? (int)$args['collection_id'] : 0;
        $colNameQuery = trim((string)($args['collection_name'] ?? ''));

        if ($colId <= 0 && $colNameQuery !== '') {
            $cStmt = $pdo->prepare('SELECT id, name FROM collections WHERE workspace_id = :ws');
            $cStmt->execute(['ws' => $this->workspaceId]);
            foreach ($cStmt->fetchAll() as $c) {
                if (stripos($c['name'], $colNameQuery) !== false) {
                    $colId = (int)$c['id'];
                    break;
                }
            }
        }

        if ($colId <= 0 && !empty($this->workbenchDraft['collection_id'])) {
            $colId = (int)$this->workbenchDraft['collection_id'];
        }

        if ($colId <= 0) {
            return ['ok' => false, 'error' => 'No collection specified or selected. Please select a collection or mention its name.'];
        }

        $colStmt = $pdo->prepare('SELECT * FROM collections WHERE id = :id AND workspace_id = :ws LIMIT 1');
        $colStmt->execute(['id' => $colId, 'ws' => $this->workspaceId]);
        $collection = $colStmt->fetch();
        if (!$collection) {
            return ['ok' => false, 'error' => 'Collection not found in this workspace.'];
        }

        $epStmt = $pdo->prepare('SELECT * FROM api_endpoints WHERE workspace_id = :ws AND collection_id = :cid ORDER BY id ASC');
        $epStmt->execute(['ws' => $this->workspaceId, 'cid' => $colId]);
        $endpoints = $epStmt->fetchAll();
        if (empty($endpoints)) {
            return ['ok' => false, 'error' => "Collection '{$collection['name']}' has no endpoints."];
        }

        $envRow = $this->resolveEnvironment(null);
        $envId = $envRow ? (int)$envRow['id'] : null;
        $envName = $envRow['name'] ?? 'Default';

        $hasMutating = false;
        foreach ($endpoints as $ep) {
            if (in_array(strtoupper($ep['method']), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                $hasMutating = true;
                break;
            }
        }
        $isProduction = strcasecmp($envName, 'Production') === 0;

        if (!$confirmed && ($hasMutating || $isProduction)) {
            $reasons = [];
            if ($hasMutating) $reasons[] = 'collection contains POST/PUT/PATCH/DELETE endpoints';
            if ($isProduction) $reasons[] = 'target environment is Production';
            $payload = ['collection_id' => $colId, 'collection_name' => $collection['name']];
            $actionId = $this->logAction(
                'execute_collection_tests',
                'pending_confirmation',
                null,
                null,
                $payload,
                "Confirm running {$collection['name']} ({$envName}): " . implode('; ', $reasons)
            );
            $card = [
                'kind' => 'confirmation',
                'action_id' => $actionId,
                'action_type' => 'execute_collection_tests',
                'status' => 'REQUIRES CONFIRMATION',
                'title' => "Confirm Collection Test Run: {$collection['name']}",
                'environment' => $envName,
                'endpoint_count' => count($endpoints),
                'reason' => ucfirst(implode(' and ', $reasons)) . '.',
            ];
            $this->pendingConfirmations[] = $card;
            $this->toolCards[] = $card;
            return [
                'ok' => true,
                'requires_confirmation' => true,
                'action_id' => $actionId,
                'reason' => $card['reason'],
            ];
        }

        $vars = WorkspaceController::getEnvironmentVariablesMap($this->workspaceId, $envId);
        $jobs = [];
        $epMap = [];
        foreach ($endpoints as $ep) {
            $req = [
                'method' => $ep['method'],
                'url' => $ep['url'],
                'query_params' => json_decode((string)$ep['query_params_json'], true) ?: [],
                'headers' => json_decode((string)$ep['headers_json'], true) ?: [],
                'auth' => json_decode((string)$ep['auth_json'], true) ?: ['type' => 'none'],
                'body_type' => $ep['body_type'],
                'body_payload' => $ep['body_payload'],
                'timeout_ms' => (int)$ep['timeout_ms'],
            ];
            $jobs[] = ['key' => (int)$ep['id'], 'request' => $req, 'variables' => $vars];
            $epMap[(int)$ep['id']] = $ep;
        }

        $multiResults = HttpRunnerService::executeMulti($jobs);
        $items = [];
        $okCount = 0;
        $failCount = 0;
        $authFailures = 0;
        $assertionFailures = 0;
        $totalMsSum = 0.0;

        foreach ($multiResults as $epId => $res) {
            $ep = $epMap[$epId];
            $assertions = json_decode((string)$ep['assertions_json'], true) ?: [];
            $eval = AssertionEngine::evaluate($assertions, $res);
            $code = (int)($res['status_code'] ?? 0);
            $ms = (float)($res['total_ms'] ?? 0);
            $totalMsSum += $ms;

            $passed = empty($res['curl_error']) && !empty($eval['passed']);
            if ($passed) {
                $okCount++;
            } else {
                $failCount++;
                if (in_array($code, [401, 403], true)) {
                    $authFailures++;
                }
                if (empty($eval['passed'])) {
                    $assertionFailures++;
                }
            }

            $items[] = [
                'endpoint_id' => $epId,
                'name' => $ep['name'],
                'method' => $ep['method'],
                'status_code' => $code,
                'total_ms' => $ms,
                'passed' => $passed,
                'failure_reasons' => $eval['failure_reasons'] ?? [],
                'curl_error' => $res['curl_error'] ?? '',
            ];
        }

        $total = count($items);
        $avgMs = $total > 0 ? round($totalMsSum / $total, 2) : 0.0;
        $summary = "Collection '{$collection['name']}' tested: {$okCount}/{$total} passed, {$failCount} failed (avg {$avgMs} ms).";

        $card = [
            'kind' => 'collection_report',
            'status' => $failCount === 0 ? 'SUCCESS' : 'FAILED',
            'title' => "Collection Report: {$collection['name']}",
            'environment' => $envName,
            'total_tested' => $total,
            'successful' => $okCount,
            'failed' => $failCount,
            'avg_ms' => $avgMs,
            'auth_failures' => $authFailures,
            'assertion_failures' => $assertionFailures,
            'endpoints' => $items,
        ];
        $this->toolCards[] = $card;
        $this->logAction('execute_collection_tests', $failCount === 0 ? 'executed' : 'failed', null, null, ['collection_id' => $colId], $summary);
        Auth::audit('ai.collection_test', 'collection', (string)$colId, ['total' => $total, 'failed' => $failCount], $this->workspaceId);

        return [
            'ok' => $failCount === 0,
            'summary' => $summary,
            'collection_name' => $collection['name'],
            'environment' => $envName,
            'total_tested' => $total,
            'successful_requests' => $okCount,
            'failed_requests' => $failCount,
            'average_response_time_ms' => $avgMs,
            'auth_failures' => $authFailures,
            'assertion_failures' => $assertionFailures,
            'results' => $items,
        ];
    }

    private function getRecentExecutionLogs(array $args): array
    {
        if (!Auth::can('monitor.view', $this->workspaceId)) {
            return ['ok' => false, 'error' => 'Forbidden: insufficient RBAC permissions (monitor.view)'];
        }
        $limit = max(1, min(50, (int)($args['limit'] ?? 10)));
        $onlyFailures = !empty($args['only_failures']);
        $monitorName = trim((string)($args['monitor_name'] ?? ''));

        $sql = 'SELECT l.id, l.monitor_id, m.name AS monitor_name, e.method, e.url, l.status_code, l.total_ms, l.is_success, l.failure_reason, l.checked_at
                FROM execution_logs l
                JOIN monitors m ON m.id = l.monitor_id
                JOIN api_endpoints e ON e.id = m.endpoint_id
                WHERE m.workspace_id = :ws';
        $params = ['ws' => $this->workspaceId];

        if ($onlyFailures) {
            $sql .= ' AND l.is_success = 0';
        }
        if ($monitorName !== '') {
            $sql .= ' AND m.name LIKE :mname';
            $params['mname'] = '%' . $monitorName . '%';
        }
        $sql .= " ORDER BY l.checked_at DESC LIMIT {$limit}";

        $stmt = Database::getConnection()->prepare($sql);
        $stmt->execute($params);
        $logs = $stmt->fetchAll();

        $this->toolCards[] = [
            'kind' => 'logs',
            'status' => 'INFO',
            'title' => $onlyFailures ? "Last " . count($logs) . " Failed Monitor Checks" : "Recent Execution Logs",
            'logs' => $logs,
        ];

        return [
            'ok' => true,
            'count' => count($logs),
            'only_failures' => $onlyFailures,
            'logs' => $logs,
        ];
    }

    private function createApiAssertions(array $args): array
    {
        if (!Auth::can('collection.manage', $this->workspaceId)) {
            return ['ok' => false, 'error' => 'Forbidden: insufficient RBAC permissions (collection.manage)'];
        }

        $rules = $args['assertions'] ?? [];
        if (!is_array($rules) || empty($rules)) {
            return ['ok' => false, 'error' => 'Provide one or more assertion rules to generate.'];
        }

        $normalized = [];
        $validTypes = ['status_code', 'latency_sla', 'json_path', 'header', 'body', 'ssl_expiry'];
        foreach ($rules as $r) {
            $type = (string)($r['type'] ?? '');
            if (!in_array($type, $validTypes, true)) {
                continue;
            }
            $normalized[] = [
                'type' => $type,
                'target' => (string)($r['target'] ?? ''),
                'operator' => (string)($r['operator'] ?? 'equals'),
                'expected' => (string)($r['expected'] ?? ''),
            ];
        }

        if (empty($normalized)) {
            return ['ok' => false, 'error' => 'No valid assertion rules were provided.'];
        }

        $req = $this->resolveActiveRequest($args['endpoint_id'] ?? null);
        $epId = !empty($req['id']) ? (int)$req['id'] : 0;
        $mode = ($args['mode'] ?? 'append') === 'replace' ? 'replace' : 'append';

        $payload = [
            'endpoint_id' => $epId,
            'endpoint_name' => $req['name'] ?? 'Workbench Request',
            'mode' => $mode,
            'assertions' => $normalized,
        ];

        $actionId = $this->logAction(
            'create_api_assertions',
            'pending_confirmation',
            $epId > 0 ? $epId : null,
            null,
            $payload,
            'Preview ' . count($normalized) . ' generated assertion(s)'
        );

        $card = [
            'kind' => 'confirmation',
            'action_id' => $actionId,
            'action_type' => 'create_api_assertions',
            'status' => 'REQUIRES CONFIRMATION',
            'title' => 'Review Generated Assertions',
            'endpoint_name' => $req['name'] ?? 'Workbench Request',
            'assertions' => $normalized,
            'reason' => "Review the " . count($normalized) . " generated assertion rule(s) before applying ({$mode}).",
        ];
        $this->pendingConfirmations[] = $card;
        $this->toolCards[] = $card;

        return [
            'ok' => true,
            'requires_confirmation' => true,
            'action_id' => $actionId,
            'assertions_preview' => $normalized,
            'message' => 'Generated assertion rules are ready for user review and confirmation.',
        ];
    }

    private function createSyntheticMonitor(array $args): array
    {
        if (!Auth::can('monitor.manage', $this->workspaceId)) {
            return ['ok' => false, 'error' => 'Forbidden: insufficient RBAC permissions (monitor.manage)'];
        }

        $req = $this->resolveActiveRequest($args['endpoint_id'] ?? null);
        $epId = !empty($req['id']) ? (int)$req['id'] : 0;
        if ($epId <= 0) {
            return [
                'ok' => false,
                'error' => 'The active request is not saved to a collection yet. Please save the endpoint in the Workbench first so a monitor can reference it.',
            ];
        }

        $mins = max(1, (int)($args['interval_minutes'] ?? 5));
        $requestedSec = $mins * 60;
        $allowed = [60, 180, 300, 900, 1800, 3600, 21600, 86400];
        $intervalSec = $allowed[0];
        $bestDiff = PHP_INT_MAX;
        foreach ($allowed as $cand) {
            $diff = abs($cand - $requestedSec);
            if ($diff < $bestDiff) {
                $bestDiff = $diff;
                $intervalSec = $cand;
            }
        }

        $pdo = Database::getConnection();
        $chStmt = $pdo->prepare('SELECT id, name, channel_type FROM alert_channels WHERE workspace_id = :ws AND is_active = 1');
        $chStmt->execute(['ws' => $this->workspaceId]);
        $channels = $chStmt->fetchAll();

        $envRow = $this->resolveEnvironment(null);
        $envId = $envRow ? (int)$envRow['id'] : null;

        $assertions = is_array($req['assertions'] ?? null) && !empty($req['assertions'])
            ? $req['assertions']
            : [['type' => 'status_code', 'operator' => 'range', 'expected' => '200-299']];

        $monitorName = trim((string)($args['name'] ?? ($req['name'] . ' Monitor')));
        $failureThreshold = max(1, min(5, (int)($args['failure_threshold'] ?? 2)));

        $payload = [
            'endpoint_id' => $epId,
            'endpoint_name' => $req['name'],
            'environment_id' => $envId,
            'environment_name' => $envRow['name'] ?? 'Default',
            'name' => $monitorName,
            'interval_sec' => $intervalSec,
            'failure_threshold' => $failureThreshold,
            'assertions' => $assertions,
            'alert_channels' => array_map(fn($c) => (int)$c['id'], $channels),
            'alert_channel_names' => array_map(fn($c) => $c['name'] . ' (' . strtoupper($c['channel_type']) . ')', $channels),
        ];

        $actionId = $this->logAction(
            'create_synthetic_monitor',
            'pending_confirmation',
            $epId,
            null,
            $payload,
            "Preview monitor '{$monitorName}' every {$intervalSec}s"
        );

        $card = [
            'kind' => 'confirmation',
            'action_id' => $actionId,
            'action_type' => 'create_synthetic_monitor',
            'status' => 'REQUIRES CONFIRMATION',
            'title' => 'Confirm Synthetic Monitor Creation',
            'monitor_name' => $monitorName,
            'endpoint_name' => $req['name'],
            'environment' => $payload['environment_name'],
            'interval_sec' => $intervalSec,
            'alert_channels' => $payload['alert_channel_names'],
            'assertions_count' => count($assertions),
            'reason' => "Create monitor polling every " . ($intervalSec >= 3600 ? ($intervalSec / 3600) . 'h' : ($intervalSec / 60) . 'm') . " with " . count($channels) . " active alert channel(s).",
        ];
        $this->pendingConfirmations[] = $card;
        $this->toolCards[] = $card;

        return [
            'ok' => true,
            'requires_confirmation' => true,
            'action_id' => $actionId,
            'preview' => $payload,
            'message' => 'Monitor preview prepared. Ask the user to confirm creation.',
        ];
    }

    private function getMonitorStatus(array $args): array
    {
        if (!Auth::can('monitor.view', $this->workspaceId)) {
            return ['ok' => false, 'error' => 'Forbidden: insufficient RBAC permissions (monitor.view)'];
        }
        $nameFilter = trim((string)($args['monitor_name'] ?? ''));
        $sql = 'SELECT m.id, m.name, m.current_status, m.interval_sec, m.consecutive_failures, m.ssl_expiry_days, m.last_run_at, e.method, e.url,
                       (SELECT COUNT(*) FROM execution_logs l WHERE l.monitor_id = m.id AND l.checked_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)) AS checks_24h,
                       (SELECT SUM(CASE WHEN l.is_success = 1 THEN 1 ELSE 0 END) FROM execution_logs l WHERE l.monitor_id = m.id AND l.checked_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)) AS ok_24h,
                       (SELECT AVG(l.total_ms) FROM execution_logs l WHERE l.monitor_id = m.id AND l.checked_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)) AS avg_ms_24h
                FROM monitors m
                JOIN api_endpoints e ON e.id = m.endpoint_id
                WHERE m.workspace_id = :ws';
        $params = ['ws' => $this->workspaceId];
        if ($nameFilter !== '') {
            $sql .= ' AND m.name LIKE :mname';
            $params['mname'] = '%' . $nameFilter . '%';
        }
        $sql .= ' ORDER BY m.id DESC';
        $stmt = Database::getConnection()->prepare($sql);
        $stmt->execute($params);
        $monitors = $stmt->fetchAll();
        foreach ($monitors as &$m) {
            $c = (int)$m['checks_24h'];
            $ok = (int)$m['ok_24h'];
            $m['uptime_24h'] = $c > 0 ? round(($ok / $c) * 100, 2) : 100.0;
            $m['avg_ms_24h'] = round((float)($m['avg_ms_24h'] ?? 0), 2);
        }

        return ['ok' => true, 'monitors' => $monitors];
    }

    private function getIncidentDetails(array $args): array
    {
        if (!Auth::can('incident.view', $this->workspaceId)) {
            return ['ok' => false, 'error' => 'Forbidden: insufficient RBAC permissions (incident.view)'];
        }
        $status = (string)($args['status'] ?? 'all');
        $sql = 'SELECT i.id, i.incident_code, i.status, i.started_at, i.detected_at, i.acknowledged_at, i.resolved_at, i.failure_summary, i.root_cause_note, m.name AS monitor_name
                FROM incidents i
                JOIN monitors m ON m.id = i.monitor_id
                WHERE i.workspace_id = :ws';
        $params = ['ws' => $this->workspaceId];
        if (in_array($status, ['open', 'acknowledged', 'resolved'], true)) {
            $sql .= ' AND i.status = :st';
            $params['st'] = $status;
        }
        $sql .= ' ORDER BY i.id DESC LIMIT 25';
        $stmt = Database::getConnection()->prepare($sql);
        $stmt->execute($params);

        return ['ok' => true, 'incidents' => $stmt->fetchAll()];
    }

    private function generateApiTestReport(array $args): array
    {
        $days = max(1, min(90, (int)($args['days'] ?? 30)));
        $sla = SlaCalculator::getWorkspaceSummary($this->workspaceId, $days);
        $req = $this->resolveActiveRequest();
        $epId = !empty($req['id']) ? (int)$req['id'] : 0;

        $liveCheck = null;
        if (!empty($args['include_live_test']) && in_array(strtoupper((string)($req['method'] ?? 'GET')), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $liveCheck = $this->executeApiRequest([], false);
        } elseif (!empty($this->lastResponse['response'])) {
            $liveCheck = $this->inspectApiResponse();
        }

        $matchingMonitors = array_values(array_filter($sla['monitors'], function ($m) use ($req) {
            return !empty($req['url']) && ($m['url'] === $req['url'] || stripos($m['name'], (string)($req['name'] ?? '')) !== false);
        }));

        $report = [
            'generated_at' => $sla['generated_at'],
            'window_days' => $days,
            'endpoint' => [
                'id' => $epId,
                'name' => $req['name'] ?? 'Active Request',
                'method' => $req['method'] ?? 'GET',
                'url' => $req['url'] ?? '',
            ],
            'live_test' => $liveCheck,
            'matching_monitors' => $matchingMonitors,
            'workspace_monitor_count' => count($sla['monitors']),
            'recent_breaches' => array_slice($sla['breaches'], 0, 10),
        ];

        $this->toolCards[] = [
            'kind' => 'report',
            'status' => 'READY',
            'title' => 'API Test & SLA Report (' . $days . 'd)',
            'report' => $report,
        ];

        return ['ok' => true, 'report' => $report];
    }

    private function persistAssertions(array $payload): array
    {
        $epId = (int)($payload['endpoint_id'] ?? 0);
        $newRules = is_array($payload['assertions'] ?? null) ? $payload['assertions'] : [];
        $mode = ($payload['mode'] ?? 'append') === 'replace' ? 'replace' : 'append';
        $finalRules = $newRules;

        if ($epId > 0) {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare('SELECT assertions_json FROM api_endpoints WHERE id = :id AND workspace_id = :ws LIMIT 1');
            $stmt->execute(['id' => $epId, 'ws' => $this->workspaceId]);
            $row = $stmt->fetch();
            if ($row && $mode === 'append') {
                $existing = json_decode((string)$row['assertions_json'], true) ?: [];
                $finalRules = array_merge($existing, $newRules);
            }
            $pdo->prepare('UPDATE api_endpoints SET assertions_json = :asr WHERE id = :id AND workspace_id = :ws')
                ->execute(['asr' => json_encode($finalRules), 'id' => $epId, 'ws' => $this->workspaceId]);
        }

        return [
            'assertions' => $finalRules,
            'summary' => sprintf('Saved %d assertion rule(s) to %s.', count($finalRules), $payload['endpoint_name'] ?? 'Workbench'),
        ];
    }

    private function persistSyntheticMonitor(array $payload): array
    {
        $epId = (int)($payload['endpoint_id'] ?? 0);
        $name = trim((string)($payload['name'] ?? ''));
        $intervalSec = (int)($payload['interval_sec'] ?? 300);
        if ($epId <= 0 || $name === '') {
            return ['ok' => false, 'error' => 'Invalid endpoint or monitor name'];
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'INSERT INTO monitors (workspace_id, endpoint_id, environment_id, name, interval_sec, retry_count, retry_backoff_sec, failure_threshold, assertions_json, alert_channels_json, current_status, next_run_at, is_active)
             VALUES (:ws, :eid, :env, :name, :intv, 2, 5, :ft, :asr, :ch, "pending", NOW(), 1)'
        );
        $stmt->execute([
            'ws' => $this->workspaceId,
            'eid' => $epId,
            'env' => !empty($payload['environment_id']) ? (int)$payload['environment_id'] : null,
            'name' => $name,
            'intv' => $intervalSec,
            'ft' => max(1, min(5, (int)($payload['failure_threshold'] ?? 2))),
            'asr' => json_encode($payload['assertions'] ?? []),
            'ch' => json_encode($payload['alert_channels'] ?? []),
        ]);
        $monId = (int)$pdo->lastInsertId();

        return [
            'ok' => true,
            'monitor_id' => $monId,
            'endpoint_id' => $epId,
            'name' => $name,
            'interval_sec' => $intervalSec,
            'summary' => "Synthetic monitor '{$name}' (#{$monId}) created and scheduled every {$intervalSec}s.",
        ];
    }

    private function resolveEnvironment(?string $nameOverride): ?array
    {
        $pdo = Database::getConnection();
        if ($nameOverride !== null && trim($nameOverride) !== '') {
            $stmt = $pdo->prepare('SELECT * FROM environments WHERE workspace_id = :ws AND LOWER(name) = LOWER(:n) LIMIT 1');
            $stmt->execute(['ws' => $this->workspaceId, 'n' => trim($nameOverride)]);
            $row = $stmt->fetch();
            if ($row) {
                return $row;
            }
        }
        $draftEnvId = !empty($this->workbenchDraft['environment_id']) ? (int)$this->workbenchDraft['environment_id'] : 0;
        if ($draftEnvId > 0) {
            $stmt = $pdo->prepare('SELECT * FROM environments WHERE id = :id AND workspace_id = :ws LIMIT 1');
            $stmt->execute(['id' => $draftEnvId, 'ws' => $this->workspaceId]);
            $row = $stmt->fetch();
            if ($row) {
                return $row;
            }
        }
        $stmt = $pdo->prepare('SELECT * FROM environments WHERE workspace_id = :ws ORDER BY is_default DESC, id ASC LIMIT 1');
        $stmt->execute(['ws' => $this->workspaceId]);
        return $stmt->fetch() ?: null;
    }

    private function resolveActiveRequest(?int $endpointIdOverride = null, ?string $endpointNameOverride = null): array
    {
        $pdo = Database::getConnection();
        $row = null;

        if ($endpointIdOverride !== null && $endpointIdOverride > 0) {
            $stmt = $pdo->prepare('SELECT * FROM api_endpoints WHERE id = :id AND workspace_id = :ws LIMIT 1');
            $stmt->execute(['id' => $endpointIdOverride, 'ws' => $this->workspaceId]);
            $row = $stmt->fetch();
        } elseif ($endpointNameOverride !== null && trim($endpointNameOverride) !== '') {
            $stmt = $pdo->prepare('SELECT * FROM api_endpoints WHERE workspace_id = :ws AND name LIKE :n ORDER BY id ASC LIMIT 1');
            $stmt->execute(['ws' => $this->workspaceId, 'n' => '%' . trim($endpointNameOverride) . '%']);
            $row = $stmt->fetch();
        }

        if ($row) {
            return [
                'id' => (int)$row['id'],
                'collection_id' => $row['collection_id'] ? (int)$row['collection_id'] : null,
                'environment_id' => $this->workbenchDraft['environment_id'] ?? null,
                'name' => $row['name'],
                'method' => $row['method'],
                'url' => $row['url'],
                'query_params' => json_decode((string)$row['query_params_json'], true) ?: [],
                'headers' => json_decode((string)$row['headers_json'], true) ?: [],
                'auth' => json_decode((string)$row['auth_json'], true) ?: ['type' => 'none'],
                'body_type' => $row['body_type'],
                'body_payload' => $row['body_payload'],
                'assertions' => json_decode((string)$row['assertions_json'], true) ?: [],
                'timeout_ms' => (int)$row['timeout_ms'],
            ];
        }

        if (!empty($this->workbenchDraft) && !empty($this->workbenchDraft['url'])) {
            return $this->workbenchDraft;
        }

        $stmt = $pdo->prepare('SELECT * FROM api_endpoints WHERE workspace_id = :ws ORDER BY id ASC LIMIT 1');
        $stmt->execute(['ws' => $this->workspaceId]);
        $fallback = $stmt->fetch();
        if ($fallback) {
            return [
                'id' => (int)$fallback['id'],
                'collection_id' => $fallback['collection_id'] ? (int)$fallback['collection_id'] : null,
                'environment_id' => $this->workbenchDraft['environment_id'] ?? null,
                'name' => $fallback['name'],
                'method' => $fallback['method'],
                'url' => $fallback['url'],
                'query_params' => json_decode((string)$fallback['query_params_json'], true) ?: [],
                'headers' => json_decode((string)$fallback['headers_json'], true) ?: [],
                'auth' => json_decode((string)$fallback['auth_json'], true) ?: ['type' => 'none'],
                'body_type' => $fallback['body_type'],
                'body_payload' => $fallback['body_payload'],
                'assertions' => json_decode((string)$fallback['assertions_json'], true) ?: [],
                'timeout_ms' => (int)$fallback['timeout_ms'],
            ];
        }

        return ['id' => 0, 'name' => 'Untitled Request', 'method' => 'GET', 'url' => '', 'auth' => ['type' => 'none'], 'assertions' => []];
    }

    private function analyzeHttpOutcome(array $result, array $eval, array $authSummary): array
    {
        $code = (int)($result['status_code'] ?? 0);
        $err = (string)($result['curl_error'] ?? '');
        $hasAuth = !empty($authSummary['has_authentication']);
        $authMechanisms = $authSummary['detected_auth_mechanisms'] ?? [];
        $authLabel = $hasAuth ? strtoupper((string)($authMechanisms[0]['type'] ?? 'Auth')) : 'None';

        if ($err !== '') {
            $category = str_contains(strtolower($err), 'ssrf') ? 'ssrf_blocked'
                : (str_contains(strtolower($err), 'timed out') ? 'timeout'
                : (str_contains(strtolower($err), 'ssl') ? 'ssl_error' : 'network_error'));
            return [
                'category' => $category,
                'auth_label' => $authLabel,
                'auth_result' => 'Not evaluated (network/policy error)',
                'notes' => $err,
            ];
        }

        if ($code === 401) {
            return [
                'category' => 'authentication_failed',
                'auth_label' => $authLabel,
                'auth_result' => 'Failed (HTTP 401 Unauthorized)',
                'notes' => 'Server rejected authentication. Credential may be invalid, expired, missing, or formatted incorrectly.',
            ];
        }

        if ($code === 403) {
            return [
                'category' => 'authorization_denied',
                'auth_label' => $authLabel,
                'auth_result' => 'Denied (HTTP 403 Forbidden)',
                'notes' => 'Request reached authorization check but lacks required scope/permissions or is blocked by policy (distinct from 401 invalid credentials).',
            ];
        }

        if ($code >= 200 && $code < 300) {
            $authResult = $hasAuth
                ? 'Accepted for this endpoint (HTTP ' . $code . ')'
                : 'No auth configured (HTTP ' . $code . ' returned without auth challenge; key validation inconclusive if endpoint is public)';
            return [
                'category' => empty($eval['passed']) ? 'assertion_failed' : 'healthy',
                'auth_label' => $authLabel,
                'auth_result' => $authResult,
                'notes' => empty($eval['passed']) ? 'HTTP succeeded but one or more assertions failed.' : 'Endpoint responded cleanly.',
            ];
        }

        return [
            'category' => $code >= 500 ? 'server_error' : 'client_error',
            'auth_label' => $authLabel,
            'auth_result' => "Inconclusive (HTTP {$code})",
            'notes' => "Endpoint returned HTTP {$code}.",
        ];
    }

    private function formatExecutionConfirmationMessage(array $res): string
    {
        if (!empty($res['curl_error'])) {
            return "Confirmed execution failed with error: " . $res['curl_error'];
        }
        return sprintf(
            "Confirmed execution completed: %s returned HTTP %d in %s ms (%s).",
            $res['endpoint_name'] ?? 'Endpoint',
            (int)($res['status_code'] ?? 0),
            $res['total_ms'] ?? 0,
            !empty($res['ok']) ? 'All assertions passed' : 'Checks/assertions failed'
        );
    }

    private function logAction(string $type, string $status, ?int $endpointId, ?int $execLogId, array $payload, string $summary): int
    {
        try {
            $pdo = Database::getConnection();
            $secrets = AiSecurityHelper::collectKnownSecrets($this->workspaceId, null, $payload);
            $safePayload = AiSecurityHelper::redactData($payload, $secrets);
            $stmt = $pdo->prepare(
                'INSERT INTO ai_action_logs (user_id, workspace_id, conversation_id, action_type, action_status, related_endpoint_id, execution_log_id, payload_json, result_summary)
                 VALUES (:uid, :ws, :cid, :atype, :astat, :eid, :exid, :payload, :sum)'
            );
            $stmt->execute([
                'uid' => $this->userId,
                'ws' => $this->workspaceId,
                'cid' => $this->conversationId,
                'atype' => $type,
                'astat' => $status,
                'eid' => $endpointId,
                'exid' => $execLogId,
                'payload' => json_encode($safePayload, JSON_UNESCAPED_SLASHES),
                'sum' => $summary,
            ]);
            return (int)$pdo->lastInsertId();
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
