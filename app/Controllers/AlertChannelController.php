<?php
declare(strict_types=1);

namespace HealthAlpha\Controllers;

use HealthAlpha\Core\Auth;
use HealthAlpha\Core\Database;
use HealthAlpha\Core\Response;
use HealthAlpha\Services\AlertDispatcher;
use HealthAlpha\Services\EncryptionService;

final class AlertChannelController
{
    private static function jsonBody(): array
    {
        return json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
    }

    public static function index(array $params): void
    {
        $wsId = (int)$params['id'];
        Auth::requireWorkspaceAccess($wsId, 'workspace.view');
        $canManage = Auth::can('alert.manage', $wsId);

        $stmt = Database::getConnection()->prepare('SELECT * FROM alert_channels WHERE workspace_id = :ws ORDER BY id DESC');
        $stmt->execute(['ws' => $wsId]);
        $rows = $stmt->fetchAll();

        $enc = new EncryptionService();
        foreach ($rows as &$r) {
            $cfg = $enc->decryptJson((string)$r['config_encrypted']);
            if (!$canManage) {
                foreach ($cfg as $k => $v) {
                    if (is_string($v) && (str_contains($k, 'secret') || str_contains($k, 'password') || str_contains($k, 'token') || str_contains($k, 'url'))) {
                        $cfg[$k] = '••••••••';
                    }
                }
            }
            $r['config'] = $cfg;
            unset($r['config_encrypted']);
        }
        Response::json(['channels' => $rows]);
    }

    public static function save(array $params): void
    {
        $wsId = (int)$params['id'];
        Auth::requireWorkspaceAccess($wsId, 'alert.manage');
        $body = self::jsonBody();

        $chId = isset($body['id']) ? (int)$body['id'] : 0;
        $name = trim((string)($body['name'] ?? ''));
        $type = (string)($body['channel_type'] ?? 'webhook');
        $cfg = $body['config'] ?? [];

        if ($name === '' || !in_array($type, ['smtp', 'slack', 'telegram', 'teams', 'discord', 'webhook'], true)) {
            Response::json(['error' => 'Valid channel name and type required'], 422);
        }

        $enc = (new EncryptionService())->encryptJson(is_array($cfg) ? $cfg : []);
        $pdo = Database::getConnection();
        $isActive = isset($body['is_active']) ? (int)(bool)$body['is_active'] : 1;

        if ($chId > 0) {
            $pdo->prepare('UPDATE alert_channels SET name = :name, channel_type = :type, config_encrypted = :cfg, is_active = :act WHERE id = :id AND workspace_id = :ws')
                ->execute(['name' => $name, 'type' => $type, 'cfg' => $enc, 'act' => $isActive, 'id' => $chId, 'ws' => $wsId]);
        } else {
            $pdo->prepare('INSERT INTO alert_channels (workspace_id, name, channel_type, config_encrypted, is_active) VALUES (:ws, :name, :type, :cfg, :act)')
                ->execute(['ws' => $wsId, 'name' => $name, 'type' => $type, 'cfg' => $enc, 'act' => $isActive]);
            $chId = (int)$pdo->lastInsertId();
        }

        Auth::audit('alert_channel.save', 'alert_channel', (string)$chId, ['name' => $name, 'type' => $type], $wsId);
        Response::json(['id' => $chId, 'ok' => true]);
    }

    public static function delete(array $params): void
    {
        $wsId = (int)$params['id'];
        $chId = (int)$params['channelId'];
        Auth::requireWorkspaceAccess($wsId, 'alert.manage');
        Database::getConnection()->prepare('DELETE FROM alert_channels WHERE id = :id AND workspace_id = :ws')
            ->execute(['id' => $chId, 'ws' => $wsId]);
        Auth::audit('alert_channel.delete', 'alert_channel', (string)$chId, [], $wsId);
        Response::json(['ok' => true]);
    }

    public static function test(array $params): void
    {
        $wsId = (int)$params['id'];
        $chId = (int)$params['channelId'];
        Auth::requireWorkspaceAccess($wsId, 'alert.manage');

        $stmt = Database::getConnection()->prepare('SELECT * FROM alert_channels WHERE id = :id AND workspace_id = :ws LIMIT 1');
        $stmt->execute(['id' => $chId, 'ws' => $wsId]);
        $ch = $stmt->fetch();
        if (!$ch) {
            Response::json(['error' => 'Channel not found'], 404);
        }

        $cfg = (new EncryptionService())->decryptJson((string)$ch['config_encrypted']);
        $res = AlertDispatcher::sendToChannel(
            $ch['channel_type'],
            $cfg,
            '[TEST] HealthAlpha APIMon Alert Verification',
            'This is a live test notification from HealthAlpha API Monitoring & Testing Platform.',
            ['incident_code' => 'INC-TEST-0000'],
            ['name' => $ch['name']],
            'test'
        );
        Response::json($res);
    }
}
