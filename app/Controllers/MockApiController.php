<?php
declare(strict_types=1);

namespace HealthAlpha\Controllers;

use HealthAlpha\Core\Response;

final class MockApiController
{
    public static function handle(array $params): void
    {
        $action = $params['action'] ?? 'health';
        header('X-HealthAlpha-Mock: true');
        header('Cache-Control: no-store');

        switch ($action) {
            case 'health':
                Response::json([
                    'status' => 'healthy',
                    'service' => 'HealthAlpha Core Gateway',
                    'version' => '2.4.1',
                    'uptime_seconds' => 948210,
                    'timestamp' => date('c'),
                ]);

            case 'auth-token':
                Response::json([
                    'success' => true,
                    'data' => [
                        'access_token' => 'ha_live_' . bin2hex(random_bytes(12)),
                        'token_type' => 'Bearer',
                        'expires_in' => 3600,
                    ],
                ]);

            case 'patients':
                $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
                if (!str_starts_with($authHeader, 'Bearer ')) {
                    Response::json(['error' => 'Unauthorized: missing Bearer token'], 401);
                }
                Response::json([
                    'status' => 'ok',
                    'count' => 2,
                    'patients' => [
                        ['id' => 101, 'abha_id' => '91-4421-8890-1122', 'name' => 'Aarav Kulkarni', 'verified' => true],
                        ['id' => 102, 'abha_id' => '91-5510-3321-7741', 'name' => 'Sneha Deshmukh', 'verified' => true],
                    ],
                ]);

            case 'graphql':
                $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
                Response::json([
                    'data' => [
                        'clinicStatus' => [
                            'region' => 'ap-south-1-pune',
                            'teleconsultQueue' => 4,
                            'healthy' => true,
                        ],
                        'receivedQuery' => $input['query'] ?? null,
                    ],
                ]);

            case 'abdm-down':
                Response::json([
                    'error' => 'ABDM Gateway Upstream Timeout',
                    'code' => 'GATEWAY_504',
                ], 503);

            default:
                Response::json(['status' => 'ok', 'endpoint' => $action]);
        }
    }
}
