<?php
declare(strict_types=1);

namespace HealthAlpha\Controllers;

use HealthAlpha\Core\Auth;
use HealthAlpha\Core\Database;
use HealthAlpha\Core\Response;
use HealthAlpha\Services\AssertionEngine;
use HealthAlpha\Services\HttpRunnerService;
use HealthAlpha\Services\JsonPath;

final class FlowController
{
    private static function jsonBody(): array
    {
        return json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
    }

    public static function index(array $params): void
    {
        $wsId = (int)$params['id'];
        Auth::requireWorkspaceAccess($wsId, 'workspace.view');
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare('SELECT * FROM test_flows WHERE workspace_id = :ws ORDER BY id DESC');
        $stmt->execute(['ws' => $wsId]);
        $flows = $stmt->fetchAll();

        foreach ($flows as &$f) {
            $sStmt = $pdo->prepare(
                'SELECT fs.*, e.name AS endpoint_name, e.method, e.url
                 FROM test_flow_steps fs
                 JOIN api_endpoints e ON e.id = fs.endpoint_id
                 WHERE fs.flow_id = :fid
                 ORDER BY fs.step_order ASC'
            );
            $sStmt->execute(['fid' => (int)$f['id']]);
            $steps = $sStmt->fetchAll();
            foreach ($steps as &$st) {
                $st['extract_rules'] = json_decode((string)$st['extract_rules_json'], true) ?: [];
                $st['assertions'] = json_decode((string)$st['assertions_json'], true) ?: [];
            }
            $f['steps'] = $steps;

            $rStmt = $pdo->prepare('SELECT id, status, total_steps, passed_steps, total_ms, executed_at FROM test_flow_runs WHERE flow_id = :fid ORDER BY id DESC LIMIT 5');
            $rStmt->execute(['fid' => (int)$f['id']]);
            $f['recent_runs'] = $rStmt->fetchAll();
        }

        Response::json(['flows' => $flows]);
    }

    public static function save(array $params): void
    {
        $wsId = (int)$params['id'];
        $user = Auth::requireWorkspaceAccess($wsId, 'flow.manage');
        $body = self::jsonBody();

        $flowId = isset($body['id']) ? (int)$body['id'] : 0;
        $name = trim((string)($body['name'] ?? ''));
        if ($name === '') {
            Response::json(['error' => 'Test flow name required'], 422);
        }

        $pdo = Database::getConnection();
        if ($flowId > 0) {
            $pdo->prepare('UPDATE test_flows SET name = :name, description = :desc, environment_id = :env WHERE id = :id AND workspace_id = :ws')
                ->execute([
                    'name' => $name,
                    'desc' => (string)($body['description'] ?? ''),
                    'env' => !empty($body['environment_id']) ? (int)$body['environment_id'] : null,
                    'id' => $flowId,
                    'ws' => $wsId,
                ]);
            $pdo->prepare('DELETE FROM test_flow_steps WHERE flow_id = :fid')->execute(['fid' => $flowId]);
        } else {
            $pdo->prepare('INSERT INTO test_flows (workspace_id, environment_id, name, description, created_by) VALUES (:ws, :env, :name, :desc, :uid)')
                ->execute([
                    'ws' => $wsId,
                    'env' => !empty($body['environment_id']) ? (int)$body['environment_id'] : null,
                    'name' => $name,
                    'desc' => (string)($body['description'] ?? ''),
                    'uid' => (int)$user['id'],
                ]);
            $flowId = (int)$pdo->lastInsertId();
        }

        $steps = $body['steps'] ?? [];
        $insStep = $pdo->prepare(
            'INSERT INTO test_flow_steps (flow_id, step_order, endpoint_id, extract_rules_json, assertions_json, delay_ms)
             VALUES (:fid, :ord, :eid, :ext, :asr, :del)'
        );
        foreach ($steps as $idx => $st) {
            $insStep->execute([
                'fid' => $flowId,
                'ord' => $idx + 1,
                'eid' => (int)$st['endpoint_id'],
                'ext' => json_encode($st['extract_rules'] ?? []),
                'asr' => json_encode($st['assertions'] ?? []),
                'del' => (int)($st['delay_ms'] ?? 0),
            ]);
        }

        Auth::audit('flow.save', 'test_flow', (string)$flowId, ['name' => $name, 'steps' => count($steps)], $wsId);
        Response::json(['id' => $flowId, 'ok' => true]);
    }

    public static function run(array $params): void
    {
        $wsId = (int)$params['id'];
        $flowId = (int)$params['flowId'];
        $user = Auth::requireWorkspaceAccess($wsId, 'flow.run');
        $pdo = Database::getConnection();

        $fStmt = $pdo->prepare('SELECT * FROM test_flows WHERE id = :fid AND workspace_id = :ws LIMIT 1');
        $fStmt->execute(['fid' => $flowId, 'ws' => $wsId]);
        $flow = $fStmt->fetch();
        if (!$flow) {
            Response::json(['error' => 'Test flow not found'], 404);
        }

        $sStmt = $pdo->prepare(
            'SELECT fs.*, e.name AS endpoint_name, e.method, e.url, e.query_params_json, e.headers_json, e.auth_json, e.body_type, e.body_payload, e.assertions_json AS ep_assertions, e.timeout_ms
             FROM test_flow_steps fs
             JOIN api_endpoints e ON e.id = fs.endpoint_id
             WHERE fs.flow_id = :fid
             ORDER BY fs.step_order ASC'
        );
        $sStmt->execute(['fid' => $flowId]);
        $steps = $sStmt->fetchAll();

        $vars = WorkspaceController::getEnvironmentVariablesMap($wsId, $flow['environment_id'] ? (int)$flow['environment_id'] : null);

        $stepResults = [];
        $passedSteps = 0;
        $totalMs = 0.0;
        $allPassed = true;

        foreach ($steps as $st) {
            if ((int)$st['delay_ms'] > 0) {
                usleep(min((int)$st['delay_ms'], 2000) * 1000);
            }

            $req = [
                'method' => $st['method'],
                'url' => $st['url'],
                'query_params' => json_decode((string)$st['query_params_json'], true) ?: [],
                'headers' => json_decode((string)$st['headers_json'], true) ?: [],
                'auth' => json_decode((string)$st['auth_json'], true) ?: ['type' => 'none'],
                'body_type' => $st['body_type'],
                'body_payload' => $st['body_payload'],
                'timeout_ms' => (int)$st['timeout_ms'],
            ];

            $res = HttpRunnerService::executeSingle($req, $vars);
            $stepAssertions = json_decode((string)$st['assertions_json'], true) ?: (json_decode((string)$st['ep_assertions'], true) ?: []);
            $eval = AssertionEngine::evaluate($stepAssertions, $res);

            // Extract dynamic JSONPath values into $vars for subsequent steps
            $extracted = [];
            $extractRules = json_decode((string)$st['extract_rules_json'], true) ?: [];
            $decodedBody = json_decode((string)$res['body'], true);
            if (is_array($decodedBody) && !empty($extractRules)) {
                foreach ($extractRules as $er) {
                    $varName = trim((string)($er['variable'] ?? ''));
                    $jsonPath = trim((string)($er['json_path'] ?? ''));
                    if ($varName === '' || $jsonPath === '') continue;
                    $jp = JsonPath::evaluate($decodedBody, $jsonPath);
                    if ($jp['found']) {
                        $valStr = is_scalar($jp['value']) ? (string)$jp['value'] : json_encode($jp['value']);
                        $vars[$varName] = $valStr;
                        $extracted[$varName] = $valStr;
                    }
                }
            }

            if ($eval['passed']) {
                $passedSteps++;
            } else {
                $allPassed = false;
            }
            $totalMs += (float)$res['total_ms'];

            $stepResults[] = [
                'step_order' => (int)$st['step_order'],
                'endpoint_name' => $st['endpoint_name'],
                'method' => $st['method'],
                'resolved_url' => $res['resolved_url'],
                'status_code' => $res['status_code'],
                'total_ms' => $res['total_ms'],
                'passed' => $eval['passed'],
                'assertions' => $eval['results'],
                'extracted_variables' => $extracted,
                'response_preview' => substr((string)$res['body'], 0, 1000),
            ];
        }

        $status = $allPassed ? 'passed' : 'failed';
        $pdo->prepare(
            'INSERT INTO test_flow_runs (flow_id, run_by, status, total_steps, passed_steps, total_ms, results_json)
             VALUES (:fid, :uid, :st, :ts, :ps, :ms, :res)'
        )->execute([
            'fid' => $flowId,
            'uid' => (int)$user['id'],
            'st' => $status,
            'ts' => count($steps),
            'ps' => $passedSteps,
            'ms' => round($totalMs, 2),
            'res' => json_encode($stepResults),
        ]);
        $runId = (int)$pdo->lastInsertId();

        Auth::audit('flow.run', 'test_flow', (string)$flowId, ['status' => $status, 'passed_steps' => $passedSteps], $wsId);
        Response::json([
            'run_id' => $runId,
            'status' => $status,
            'total_steps' => count($steps),
            'passed_steps' => $passedSteps,
            'total_ms' => round($totalMs, 2),
            'steps' => $stepResults,
        ]);
    }

    public static function exportRun(array $params): void
    {
        $wsId = (int)$params['id'];
        $runId = (int)$params['runId'];
        Auth::requireWorkspaceAccess($wsId, 'report.export');

        $stmt = Database::getConnection()->prepare(
            'SELECT r.*, f.name AS flow_name
             FROM test_flow_runs r
             JOIN test_flows f ON f.id = r.flow_id
             WHERE r.id = :rid AND f.workspace_id = :ws LIMIT 1'
        );
        $stmt->execute(['rid' => $runId, 'ws' => $wsId]);
        $run = $stmt->fetch();
        if (!$run) {
            Response::json(['error' => 'Run not found'], 404);
        }

        $run['results'] = json_decode((string)$run['results_json'], true) ?: [];
        unset($run['results_json']);
        Response::download(json_encode($run, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}', "test-flow-run-{$runId}.json", 'application/json');
    }
}
