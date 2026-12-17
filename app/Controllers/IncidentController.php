<?php
declare(strict_types=1);

namespace HealthAlpha\Controllers;

use HealthAlpha\Core\Auth;
use HealthAlpha\Core\Database;
use HealthAlpha\Core\Response;
use HealthAlpha\Services\AlertDispatcher;

final class IncidentController
{
    private static function jsonBody(): array
    {
        return json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
    }

    public static function index(array $params): void
    {
        $wsId = (int)$params['id'];
        Auth::requireWorkspaceAccess($wsId, 'incident.view');
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            'SELECT i.*, m.name AS monitor_name, e.method, e.url, u.name AS acknowledged_by_name
             FROM incidents i
             JOIN monitors m ON m.id = i.monitor_id
             JOIN api_endpoints e ON e.id = m.endpoint_id
             LEFT JOIN users u ON u.id = i.acknowledged_by
             WHERE i.workspace_id = :ws
             ORDER BY i.started_at DESC
             LIMIT 100'
        );
        $stmt->execute(['ws' => $wsId]);
        $incidents = $stmt->fetchAll();

        foreach ($incidents as &$inc) {
            $aStmt = $pdo->prepare('SELECT id, channel_type, recipient, delivery_status, response_message, sent_at FROM alert_logs WHERE incident_id = :iid ORDER BY sent_at DESC');
            $aStmt->execute(['iid' => (int)$inc['id']]);
            $inc['alerts'] = $aStmt->fetchAll();
        }

        Response::json(['incidents' => $incidents]);
    }

    public static function acknowledge(array $params): void
    {
        $wsId = (int)$params['id'];
        $incId = (int)$params['incidentId'];
        $user = Auth::requireWorkspaceAccess($wsId, 'incident.manage');
        $body = self::jsonBody();

        $pdo = Database::getConnection();
        $pdo->prepare(
            "UPDATE incidents SET status = 'acknowledged', acknowledged_at = NOW(), acknowledged_by = :uid,
             root_cause_note = COALESCE(NULLIF(:note, ''), root_cause_note)
             WHERE id = :id AND workspace_id = :ws AND status = 'open'"
        )->execute([
            'uid' => (int)$user['id'],
            'note' => trim((string)($body['root_cause_note'] ?? '')),
            'id' => $incId,
            'ws' => $wsId,
        ]);

        Auth::audit('incident.acknowledge', 'incident', (string)$incId, [], $wsId);
        Response::json(['ok' => true]);
    }

    public static function resolve(array $params): void
    {
        $wsId = (int)$params['id'];
        $incId = (int)$params['incidentId'];
        Auth::requireWorkspaceAccess($wsId, 'incident.manage');
        $body = self::jsonBody();
        $note = trim((string)($body['root_cause_note'] ?? ''));

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT i.*, m.name AS monitor_name, m.alert_channels_json, m.workspace_id FROM incidents i JOIN monitors m ON m.id = i.monitor_id WHERE i.id = :id AND i.workspace_id = :ws LIMIT 1');
        $stmt->execute(['id' => $incId, 'ws' => $wsId]);
        $inc = $stmt->fetch();
        if (!$inc) {
            Response::json(['error' => 'Incident not found'], 404);
        }

        $pdo->prepare(
            "UPDATE incidents SET status = 'resolved', resolved_at = NOW(),
             root_cause_note = COALESCE(NULLIF(:note, ''), root_cause_note)
             WHERE id = :id"
        )->execute(['note' => $note, 'id' => $incId]);

        $inc['status'] = 'resolved';
        AlertDispatcher::dispatchIncidentAlert($inc, ['name' => $inc['monitor_name'], 'workspace_id' => $wsId, 'alert_channels_json' => $inc['alert_channels_json']], 'resolved');
        Auth::audit('incident.resolve', 'incident', (string)$incId, ['note' => $note], $wsId);
        Response::json(['ok' => true]);
    }

    public static function updateNote(array $params): void
    {
        $wsId = (int)$params['id'];
        $incId = (int)$params['incidentId'];
        Auth::requireWorkspaceAccess($wsId, 'incident.manage');
        $body = self::jsonBody();
        $note = trim((string)($body['root_cause_note'] ?? ''));

        Database::getConnection()->prepare('UPDATE incidents SET root_cause_note = :note WHERE id = :id AND workspace_id = :ws')
            ->execute(['note' => $note, 'id' => $incId, 'ws' => $wsId]);
        Auth::audit('incident.note', 'incident', (string)$incId, [], $wsId);
        Response::json(['ok' => true]);
    }
}
