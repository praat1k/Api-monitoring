<?php
declare(strict_types=1);

namespace HealthAlpha\Controllers;

use HealthAlpha\Core\Auth;
use HealthAlpha\Core\Database;
use HealthAlpha\Core\Response;
use HealthAlpha\Services\AssertionEngine;
use HealthAlpha\Services\CollectionPortService;
use HealthAlpha\Services\HttpRunnerService;

final class WorkbenchController
{
    private static function jsonBody(): array
    {
        return json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
    }

    public static function collections(array $params): void
    {
        $wsId = (int)$params['id'];
        Auth::requireWorkspaceAccess($wsId, 'workspace.view');
        $pdo = Database::getConnection();

        $cStmt = $pdo->prepare('SELECT * FROM collections WHERE workspace_id = :ws ORDER BY id ASC');
        $cStmt->execute(['ws' => $wsId]);
        $collections = $cStmt->fetchAll();

        $eStmt = $pdo->prepare('SELECT * FROM api_endpoints WHERE workspace_id = :ws ORDER BY id ASC');
        $eStmt->execute(['ws' => $wsId]);
        $endpoints = $eStmt->fetchAll();

        foreach ($endpoints as &$ep) {
            $ep['query_params'] = json_decode((string)$ep['query_params_json'], true) ?: [];
            $ep['headers'] = json_decode((string)$ep['headers_json'], true) ?: [];
            $ep['auth'] = json_decode((string)$ep['auth_json'], true) ?: ['type' => 'none'];
            $ep['assertions'] = json_decode((string)$ep['assertions_json'], true) ?: [];
        }

        Response::json(['collections' => $collections, 'endpoints' => $endpoints]);
    }

    public static function createCollection(array $params): void
    {
        $wsId = (int)$params['id'];
        $user = Auth::requireWorkspaceAccess($wsId, 'collection.manage');
        $body = self::jsonBody();
        $name = trim((string)($body['name'] ?? ''));
        if ($name === '') {
            Response::json(['error' => 'Collection name is required'], 422);
        }
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('INSERT INTO collections (workspace_id, name, description, created_by) VALUES (:ws, :name, :desc, :uid)');
        $stmt->execute(['ws' => $wsId, 'name' => $name, 'desc' => (string)($body['description'] ?? ''), 'uid' => (int)$user['id']]);
        $id = (int)$pdo->lastInsertId();
        Auth::audit('collection.create', 'collection', (string)$id, ['name' => $name], $wsId);
        Response::json(['id' => $id, 'name' => $name], 201);
    }

    public static function saveEndpoint(array $params): void
    {
        $wsId = (int)$params['id'];
        $user = Auth::requireWorkspaceAccess($wsId, 'collection.manage');
        $body = self::jsonBody();

        $epId = isset($body['id']) ? (int)$body['id'] : 0;
        $name = trim((string)($body['name'] ?? 'Untitled Request'));
        $method = strtoupper(trim((string)($body['method'] ?? 'GET')));
        $url = trim((string)($body['url'] ?? ''));
        if ($url === '') {
            Response::json(['error' => 'Request URL is required'], 422);
        }

        $fields = [
            'workspace_id' => $wsId,
            'collection_id' => !empty($body['collection_id']) ? (int)$body['collection_id'] : null,
            'name' => $name,
            'method' => in_array($method, ['GET','POST','PUT','PATCH','DELETE','HEAD','OPTIONS'], true) ? $method : 'GET',
            'url' => $url,
            'query_params_json' => json_encode($body['query_params'] ?? []),
            'headers_json' => json_encode($body['headers'] ?? []),
            'auth_json' => json_encode($body['auth'] ?? ['type' => 'none']),
            'body_type' => (string)($body['body_type'] ?? 'none'),
            'body_payload' => (string)($body['body_payload'] ?? ''),
            'assertions_json' => json_encode($body['assertions'] ?? []),
            'timeout_ms' => max(1000, min(60000, (int)($body['timeout_ms'] ?? 10000))),
        ];

        $pdo = Database::getConnection();
        if ($epId > 0) {
            $sql = 'UPDATE api_endpoints SET collection_id = :collection_id, name = :name, method = :method, url = :url,
                    query_params_json = :query_params_json, headers_json = :headers_json, auth_json = :auth_json,
                    body_type = :body_type, body_payload = :body_payload, assertions_json = :assertions_json, timeout_ms = :timeout_ms
                    WHERE id = :id AND workspace_id = :workspace_id';
            $fields['id'] = $epId;
            $pdo->prepare($sql)->execute($fields);
        } else {
            $fields['created_by'] = (int)$user['id'];
            $sql = 'INSERT INTO api_endpoints (workspace_id, collection_id, name, method, url, query_params_json, headers_json, auth_json, body_type, body_payload, assertions_json, timeout_ms, created_by)
                    VALUES (:workspace_id, :collection_id, :name, :method, :url, :query_params_json, :headers_json, :auth_json, :body_type, :body_payload, :assertions_json, :timeout_ms, :created_by)';
            $pdo->prepare($sql)->execute($fields);
            $epId = (int)$pdo->lastInsertId();
        }

        Auth::audit('endpoint.save', 'api_endpoint', (string)$epId, ['name' => $name, 'method' => $method], $wsId);
        Response::json(['id' => $epId, 'ok' => true]);
    }

    public static function deleteEndpoint(array $params): void
    {
        $wsId = (int)$params['id'];
        $epId = (int)$params['endpointId'];
        Auth::requireWorkspaceAccess($wsId, 'collection.manage');
        Database::getConnection()->prepare('DELETE FROM api_endpoints WHERE id = :id AND workspace_id = :ws')
            ->execute(['id' => $epId, 'ws' => $wsId]);
        Auth::audit('endpoint.delete', 'api_endpoint', (string)$epId, [], $wsId);
        Response::json(['ok' => true]);
    }

    public static function execute(array $params): void
    {
        $wsId = (int)$params['id'];
        Auth::requireWorkspaceAccess($wsId, 'workbench.run');
        $body = self::jsonBody();

        $envId = !empty($body['environment_id']) ? (int)$body['environment_id'] : null;
        $vars = WorkspaceController::getEnvironmentVariablesMap($wsId, $envId);

        $result = HttpRunnerService::executeSingle($body, $vars);
        $assertions = $body['assertions'] ?? [];
        $eval = AssertionEngine::evaluate(is_array($assertions) ? $assertions : [], $result);

        Response::json([
            'response' => $result,
            'assertion_eval' => $eval,
        ]);
    }

    public static function importCollection(array $params): void
    {
        $wsId = (int)$params['id'];
        $user = Auth::requireWorkspaceAccess($wsId, 'collection.manage');
        $body = self::jsonBody();
        $jsonText = $body['content'] ?? null;
        $doc = is_string($jsonText) ? json_decode($jsonText, true) : ($body['document'] ?? null);

        if (!is_array($doc)) {
            Response::json(['error' => 'Invalid JSON document provided'], 422);
        }

        try {
            $summary = CollectionPortService::importJson($wsId, (int)$user['id'], $doc);
            Auth::audit('collection.import', 'collection', (string)$summary['collection_id'], $summary, $wsId);
            Response::json($summary, 201);
        } catch (\Throwable $e) {
            Response::json(['error' => $e->getMessage()], 422);
        }
    }

    public static function exportCollection(array $params): void
    {
        $wsId = (int)$params['id'];
        $colId = (int)$params['collectionId'];
        Auth::requireWorkspaceAccess($wsId, 'workspace.view');

        $exported = CollectionPortService::exportCollection($colId);
        $json = json_encode($exported, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}';
        $filename = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $exported['info']['name'] ?? 'collection') . '.json';
        Response::download($json, $filename, 'application/json');
    }
}
