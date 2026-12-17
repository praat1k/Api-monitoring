<?php
declare(strict_types=1);

namespace HealthAlpha\Services;

use HealthAlpha\Core\Database;

final class CollectionPortService
{
    public static function importJson(int $workspaceId, int $userId, array $doc): array
    {
        // Detect OpenAPI 3.x / Swagger vs Postman Collection v2.1
        if (isset($doc['openapi']) || isset($doc['swagger']) || isset($doc['paths'])) {
            return self::importOpenApi($workspaceId, $userId, $doc);
        }
        if (isset($doc['info']) && isset($doc['item'])) {
            return self::importPostman($workspaceId, $userId, $doc);
        }
        throw new \InvalidArgumentException('Unsupported JSON format. Provide Postman Collection v2.1 or OpenAPI 3.0 JSON.');
    }

    private static function importPostman(int $workspaceId, int $userId, array $doc): array
    {
        $pdo = Database::getConnection();
        $colName = (string)($doc['info']['name'] ?? 'Imported Postman Collection');
        $colDesc = (string)($doc['info']['description'] ?? 'Imported from Postman v2.1 JSON');

        $stmt = $pdo->prepare('INSERT INTO collections (workspace_id, name, description, created_by) VALUES (:ws, :name, :desc, :uid)');
        $stmt->execute(['ws' => $workspaceId, 'name' => $colName, 'desc' => $colDesc, 'uid' => $userId]);
        $collectionId = (int)$pdo->lastInsertId();

        $count = 0;
        $walkItems = function (array $items, string $prefix = '') use (&$walkItems, &$count, $pdo, $workspaceId, $collectionId, $userId): void {
            foreach ($items as $item) {
                if (isset($item['item']) && is_array($item['item'])) {
                    $folder = $prefix ? $prefix . ' / ' . ($item['name'] ?? 'Folder') : ($item['name'] ?? 'Folder');
                    $walkItems($item['item'], $folder);
                    continue;
                }
                if (!isset($item['request'])) {
                    continue;
                }
                $req = $item['request'];
                $name = ($prefix ? $prefix . ' - ' : '') . ($item['name'] ?? 'Untitled Request');
                $method = strtoupper((string)($req['method'] ?? 'GET'));
                $url = is_string($req['url'] ?? null) ? $req['url'] : (string)($req['url']['raw'] ?? '');

                $headers = [];
                foreach (($req['header'] ?? []) as $h) {
                    if (!empty($h['key'])) {
                        $headers[] = ['key' => $h['key'], 'value' => $h['value'] ?? '', 'enabled' => !($h['disabled'] ?? false)];
                    }
                }

                $bodyType = 'none';
                $bodyPayload = '';
                $body = $req['body'] ?? [];
                $mode = $body['mode'] ?? '';
                if ($mode === 'raw') {
                    $raw = (string)($body['raw'] ?? '');
                    $lang = $body['options']['raw']['language'] ?? '';
                    $bodyType = ($lang === 'json' || str_starts_with(ltrim($raw), '{') || str_starts_with(ltrim($raw), '[')) ? 'json' : 'raw';
                    $bodyPayload = $raw;
                } elseif ($mode === 'urlencoded') {
                    $bodyType = 'form-urlencoded';
                    $bodyPayload = json_encode($body['urlencoded'] ?? []);
                } elseif ($mode === 'formdata') {
                    $bodyType = 'multipart';
                    $bodyPayload = json_encode($body['formdata'] ?? []);
                } elseif ($mode === 'graphql') {
                    $bodyType = 'graphql';
                    $bodyPayload = json_encode($body['graphql'] ?? []);
                }

                $auth = ['type' => 'none'];
                if (!empty($req['auth']['type'])) {
                    $at = $req['auth']['type'];
                    if ($at === 'bearer') {
                        $tok = $req['auth']['bearer'][0]['value'] ?? '';
                        $auth = ['type' => 'bearer', 'token' => $tok];
                    } elseif ($at === 'basic') {
                        $u = ''; $p = '';
                        foreach ($req['auth']['basic'] ?? [] as $kv) {
                            if (($kv['key'] ?? '') === 'username') $u = $kv['value'] ?? '';
                            if (($kv['key'] ?? '') === 'password') $p = $kv['value'] ?? '';
                        }
                        $auth = ['type' => 'basic', 'username' => $u, 'password' => $p];
                    }
                }

                $ins = $pdo->prepare(
                    'INSERT INTO api_endpoints (workspace_id, collection_id, name, method, url, headers_json, auth_json, body_type, body_payload, assertions_json, timeout_ms, created_by)
                     VALUES (:ws, :col, :name, :method, :url, :hdr, :auth, :btype, :bpay, :asr, 10000, :uid)'
                );
                $ins->execute([
                    'ws' => $workspaceId,
                    'col' => $collectionId,
                    'name' => substr($name, 0, 175),
                    'method' => in_array($method, ['GET','POST','PUT','PATCH','DELETE','HEAD','OPTIONS'], true) ? $method : 'GET',
                    'url' => $url,
                    'hdr' => json_encode($headers),
                    'auth' => json_encode($auth),
                    'btype' => $bodyType,
                    'bpay' => $bodyPayload,
                    'asr' => json_encode([['type' => 'status_code', 'operator' => 'range', 'expected' => '200-299']]),
                    'uid' => $userId,
                ]);
                $count++;
            }
        };

        $walkItems($doc['item'] ?? []);
        return ['collection_id' => $collectionId, 'collection_name' => $colName, 'imported_endpoints' => $count, 'format' => 'Postman v2.1'];
    }

    private static function importOpenApi(int $workspaceId, int $userId, array $doc): array
    {
        $pdo = Database::getConnection();
        $colName = (string)($doc['info']['title'] ?? 'Imported OpenAPI Specification');
        $colDesc = (string)($doc['info']['description'] ?? 'Imported from OpenAPI 3.0');
        $baseUrl = (string)($doc['servers'][0]['url'] ?? '{{base_url}}');
        $baseUrl = rtrim($baseUrl, '/');

        $stmt = $pdo->prepare('INSERT INTO collections (workspace_id, name, description, created_by) VALUES (:ws, :name, :desc, :uid)');
        $stmt->execute(['ws' => $workspaceId, 'name' => $colName, 'desc' => $colDesc, 'uid' => $userId]);
        $collectionId = (int)$pdo->lastInsertId();

        $count = 0;
        $validMethods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'];

        foreach (($doc['paths'] ?? []) as $path => $operations) {
            if (!is_array($operations)) continue;
            foreach ($operations as $method => $op) {
                $m = strtoupper((string)$method);
                if (!in_array($m, $validMethods, true)) continue;
                $name = (string)($op['summary'] ?? $op['operationId'] ?? ($m . ' ' . $path));
                $url = $baseUrl . $path;

                $queryParams = [];
                $headers = [];
                foreach (($op['parameters'] ?? []) as $param) {
                    if (($param['in'] ?? '') === 'query') {
                        $queryParams[] = ['key' => $param['name'], 'value' => $param['example'] ?? '', 'enabled' => true];
                    } elseif (($param['in'] ?? '') === 'header') {
                        $headers[] = ['key' => $param['name'], 'value' => $param['example'] ?? '', 'enabled' => true];
                    }
                }

                $bodyType = 'none';
                $bodyPayload = '';
                if (!empty($op['requestBody']['content']['application/json'])) {
                    $bodyType = 'json';
                    $jsonContent = $op['requestBody']['content']['application/json'];
                    $example = $jsonContent['example'] ?? ($jsonContent['schema']['example'] ?? null);
                    $bodyPayload = $example !== null ? json_encode($example, JSON_PRETTY_PRINT) : "{\n  \n}";
                }

                $ins = $pdo->prepare(
                    'INSERT INTO api_endpoints (workspace_id, collection_id, name, method, url, query_params_json, headers_json, auth_json, body_type, body_payload, assertions_json, timeout_ms, created_by)
                     VALUES (:ws, :col, :name, :method, :url, :qp, :hdr, :auth, :btype, :bpay, :asr, 10000, :uid)'
                );
                $ins->execute([
                    'ws' => $workspaceId,
                    'col' => $collectionId,
                    'name' => substr($name, 0, 175),
                    'method' => $m,
                    'url' => $url,
                    'qp' => json_encode($queryParams),
                    'hdr' => json_encode($headers),
                    'auth' => json_encode(['type' => 'none']),
                    'btype' => $bodyType,
                    'bpay' => $bodyPayload,
                    'asr' => json_encode([['type' => 'status_code', 'operator' => 'range', 'expected' => '200-299']]),
                    'uid' => $userId,
                ]);
                $count++;
            }
        }

        return ['collection_id' => $collectionId, 'collection_name' => $colName, 'imported_endpoints' => $count, 'format' => 'OpenAPI 3.0'];
    }

    public static function exportCollection(int $collectionId): array
    {
        $pdo = Database::getConnection();
        $cStmt = $pdo->prepare('SELECT * FROM collections WHERE id = :id LIMIT 1');
        $cStmt->execute(['id' => $collectionId]);
        $col = $cStmt->fetch();
        if (!$col) {
            throw new \RuntimeException('Collection not found');
        }

        $eStmt = $pdo->prepare('SELECT * FROM api_endpoints WHERE collection_id = :cid ORDER BY id ASC');
        $eStmt->execute(['cid' => $collectionId]);
        $endpoints = $eStmt->fetchAll();

        $items = [];
        foreach ($endpoints as $ep) {
            $headers = json_decode((string)$ep['headers_json'], true) ?: [];
            $items[] = [
                'name' => $ep['name'],
                'request' => [
                    'method' => $ep['method'],
                    'header' => $headers,
                    'url' => ['raw' => $ep['url']],
                    'body' => [
                        'mode' => $ep['body_type'] === 'json' ? 'raw' : $ep['body_type'],
                        'raw' => $ep['body_payload'],
                    ],
                ],
                'healthalpha_assertions' => json_decode((string)$ep['assertions_json'], true) ?: [],
                'healthalpha_timeout_ms' => (int)$ep['timeout_ms'],
            ];
        }

        return [
            'info' => [
                'name' => $col['name'],
                'description' => $col['description'],
                'schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
                'exported_by' => 'HealthAlpha API Monitoring & Testing Platform',
                'exported_at' => date('c'),
            ],
            'item' => $items,
        ];
    }
}
