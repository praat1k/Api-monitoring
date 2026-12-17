<?php
declare(strict_types=1);

namespace HealthAlpha\Controllers;

use HealthAlpha\Core\Auth;
use HealthAlpha\Core\Database;
use HealthAlpha\Core\Response;
use HealthAlpha\Services\AiProviderService;
use HealthAlpha\Services\AiSecurityHelper;
use HealthAlpha\Services\AiToolExecutor;

final class AiController
{
    private static function jsonBody(): array
    {
        return json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
    }

    public static function status(array $params): void
    {
        $wsId = (int)$params['id'];
        Auth::requireWorkspaceAccess($wsId, 'workspace.view');

        $svc = new AiProviderService();
        $status = $svc->getStatus();
        $status['capabilities'] = [
            'workbench_run' => Auth::can('workbench.run', $wsId),
            'collection_manage' => Auth::can('collection.manage', $wsId),
            'monitor_manage' => Auth::can('monitor.manage', $wsId),
        ];

        Response::json($status);
    }

    public static function conversations(array $params): void
    {
        $wsId = (int)$params['id'];
        $user = Auth::requireWorkspaceAccess($wsId, 'workspace.view');
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            'SELECT id, title, created_at, updated_at FROM ai_conversations
             WHERE user_id = :uid AND workspace_id = :ws
             ORDER BY updated_at DESC LIMIT 20'
        );
        $stmt->execute(['uid' => (int)$user['id'], 'ws' => $wsId]);
        $conversations = $stmt->fetchAll();

        $messages = [];
        $activeId = !empty($conversations[0]['id']) ? (int)$conversations[0]['id'] : null;
        if ($activeId !== null) {
            $messages = self::fetchMessages($activeId);
        }

        Response::json([
            'conversations' => $conversations,
            'active_conversation_id' => $activeId,
            'messages' => $messages,
        ]);
    }

    public static function conversationMessages(array $params): void
    {
        $wsId = (int)$params['id'];
        $convId = (int)$params['convId'];
        $user = Auth::requireWorkspaceAccess($wsId, 'workspace.view');

        $conv = self::loadOwnedConversation($convId, (int)$user['id'], $wsId);
        if (!$conv) {
            Response::json(['error' => 'Conversation not found'], 404);
        }

        Response::json([
            'conversation' => $conv,
            'messages' => self::fetchMessages($convId),
        ]);
    }

    public static function deleteConversation(array $params): void
    {
        $wsId = (int)$params['id'];
        $convId = (int)$params['convId'];
        $user = Auth::requireWorkspaceAccess($wsId, 'workspace.view');

        $pdo = Database::getConnection();
        $pdo->prepare('DELETE FROM ai_conversations WHERE id = :id AND user_id = :uid AND workspace_id = :ws')
            ->execute(['id' => $convId, 'uid' => (int)$user['id'], 'ws' => $wsId]);

        Response::json(['ok' => true]);
    }

    public static function chat(array $params): void
    {
        $wsId = (int)$params['id'];
        $user = Auth::requireWorkspaceAccess($wsId, 'workspace.view');
        $body = self::jsonBody();

        $userMsg = AiSecurityHelper::sanitizeUserInput((string)($body['message'] ?? ''));
        if ($userMsg === '') {
            Response::json(['error' => 'Message cannot be empty'], 422);
        }

        $aiService = new AiProviderService();
        $status = $aiService->getStatus();
        $rate = AiSecurityHelper::checkRateLimit((int)$user['id'], (int)($status['rate_limit_per_min'] ?? 20));
        if (!$rate['allowed']) {
            Response::json([
                'error' => "AI rate limit exceeded ({$rate['limit']} requests/minute). Please wait a moment.",
            ], 429);
        }

        $pdo = Database::getConnection();
        $convId = !empty($body['conversation_id']) ? (int)$body['conversation_id'] : 0;
        if ($convId > 0) {
            $owned = self::loadOwnedConversation($convId, (int)$user['id'], $wsId);
            if (!$owned) {
                $convId = 0;
            }
        }

        if ($convId <= 0) {
            $title = mb_substr($userMsg, 0, 80);
            $stmt = $pdo->prepare('INSERT INTO ai_conversations (user_id, workspace_id, title) VALUES (:uid, :ws, :title)');
            $stmt->execute(['uid' => (int)$user['id'], 'ws' => $wsId, 'title' => $title]);
            $convId = (int)$pdo->lastInsertId();
        }

        // Load recent history before saving new user message
        $histStmt = $pdo->prepare(
            "SELECT role, message FROM ai_messages
             WHERE conversation_id = :cid AND role IN ('user', 'assistant')
             ORDER BY id DESC LIMIT 12"
        );
        $histStmt->execute(['cid' => $convId]);
        $history = array_reverse($histStmt->fetchAll());

        // Persist user message
        $msgStmt = $pdo->prepare(
            'INSERT INTO ai_messages (conversation_id, role, message, metadata_json) VALUES (:cid, :role, :msg, :meta)'
        );
        $msgStmt->execute(['cid' => $convId, 'role' => 'user', 'msg' => $userMsg, 'meta' => null]);

        $draft = is_array($body['workbench_draft'] ?? null) ? $body['workbench_draft'] : [];
        $lastResp = is_array($body['last_response'] ?? null) ? $body['last_response'] : null;

        // Build safe context summary for system prompt
        $wsStmt = $pdo->prepare('SELECT name FROM workspaces WHERE id = :id LIMIT 1');
        $wsStmt->execute(['id' => $wsId]);
        $wsName = (string)($wsStmt->fetchColumn() ?: 'Workspace');

        $envName = 'Default';
        if (!empty($draft['environment_id'])) {
            $eStmt = $pdo->prepare('SELECT name FROM environments WHERE id = :id AND workspace_id = :ws LIMIT 1');
            $eStmt->execute(['id' => (int)$draft['environment_id'], 'ws' => $wsId]);
            $envName = (string)($eStmt->fetchColumn() ?: 'Default');
        }

        $executor = new AiToolExecutor($wsId, (int)$user['id'], $convId, $draft, $lastResp);
        $result = $aiService->runConversation($history, $userMsg, [
            'workspace_name' => $wsName,
            'environment_name' => $envName,
            'endpoint_name' => $draft['name'] ?? 'None',
            'method' => $draft['method'] ?? 'GET',
            'url' => $draft['url'] ?? '',
        ], $executor);

        $meta = [
            'tool_cards' => $result['tool_cards'] ?? [],
            'pending_confirmations' => $result['pending_confirmations'] ?? [],
            'error_code' => $result['error_code'] ?? null,
        ];

        $msgStmt->execute([
            'cid' => $convId,
            'role' => 'assistant',
            'msg' => (string)$result['reply'],
            'meta' => json_encode($meta, JSON_UNESCAPED_SLASHES),
        ]);
        $pdo->prepare('UPDATE ai_conversations SET updated_at = NOW() WHERE id = :id')->execute(['id' => $convId]);

        Response::json([
            'ok' => (bool)$result['ok'],
            'error_code' => $result['error_code'] ?? null,
            'conversation_id' => $convId,
            'reply' => $result['reply'],
            'tool_cards' => $result['tool_cards'] ?? [],
            'pending_confirmations' => $result['pending_confirmations'] ?? [],
            'workbench_sync' => $result['workbench_sync'] ?? null,
        ]);
    }

    public static function confirm(array $params): void
    {
        $wsId = (int)$params['id'];
        $user = Auth::requireWorkspaceAccess($wsId, 'workspace.view');
        $body = self::jsonBody();

        $actionId = (int)($body['action_id'] ?? 0);
        $approve = !empty($body['approve']);
        $convId = !empty($body['conversation_id']) ? (int)$body['conversation_id'] : null;
        $draft = is_array($body['workbench_draft'] ?? null) ? $body['workbench_draft'] : [];

        if ($actionId <= 0) {
            Response::json(['error' => 'Valid action_id required'], 422);
        }

        $executor = new AiToolExecutor($wsId, (int)$user['id'], $convId, $draft, null);
        $outcome = $executor->confirmAction($actionId, $approve);

        if ($convId !== null && $convId > 0 && self::loadOwnedConversation($convId, (int)$user['id'], $wsId)) {
            $pdo = Database::getConnection();
            $meta = ['tool_cards' => $outcome['tool_cards'] ?? [], 'confirmed_action_id' => $actionId];
            $pdo->prepare('INSERT INTO ai_messages (conversation_id, role, message, metadata_json) VALUES (:cid, "assistant", :msg, :meta)')
                ->execute([
                    'cid' => $convId,
                    'msg' => (string)($outcome['message'] ?? $outcome['error'] ?? 'Processed'),
                    'meta' => json_encode($meta, JSON_UNESCAPED_SLASHES),
                ]);
        }

        if (empty($outcome['ok']) && !empty($outcome['error']) && str_contains($outcome['error'], 'Forbidden')) {
            Response::json($outcome, 403);
        }

        Response::json($outcome);
    }

    private static function loadOwnedConversation(int $convId, int $userId, int $wsId): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT id, title, created_at, updated_at FROM ai_conversations WHERE id = :id AND user_id = :uid AND workspace_id = :ws LIMIT 1'
        );
        $stmt->execute(['id' => $convId, 'uid' => $userId, 'ws' => $wsId]);
        return $stmt->fetch() ?: null;
    }

    private static function fetchMessages(int $convId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT id, role, message, metadata_json, created_at FROM ai_messages WHERE conversation_id = :cid ORDER BY id ASC LIMIT 100'
        );
        $stmt->execute(['cid' => $convId]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['metadata'] = !empty($r['metadata_json']) ? (json_decode((string)$r['metadata_json'], true) ?: []) : [];
            unset($r['metadata_json']);
        }
        return $rows;
    }
}
