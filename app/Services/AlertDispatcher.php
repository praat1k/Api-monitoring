<?php
declare(strict_types=1);

namespace HealthAlpha\Services;

use HealthAlpha\Core\Database;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailException;

final class AlertDispatcher
{
    public static function dispatchIncidentAlert(array $incident, array $monitor, string $eventType = 'opened'): void
    {
        $pdo = Database::getConnection();
        $enc = new EncryptionService();

        $channelIds = json_decode((string)($monitor['alert_channels_json'] ?? '[]'), true) ?: [];
        if (empty($channelIds)) {
            $stmt = $pdo->prepare('SELECT * FROM alert_channels WHERE workspace_id = :ws AND is_active = 1');
            $stmt->execute(['ws' => (int)$monitor['workspace_id']]);
            $channels = $stmt->fetchAll();
        } else {
            $placeholders = implode(',', array_fill(0, count($channelIds), '?'));
            $stmt = $pdo->prepare("SELECT * FROM alert_channels WHERE id IN ($placeholders) AND is_active = 1");
            $stmt->execute(array_map('intval', $channelIds));
            $channels = $stmt->fetchAll();
        }

        if (empty($channels)) {
            return;
        }

        $title = match ($eventType) {
            'resolved' => "[RESOLVED] {$monitor['name']} recovered ({$incident['incident_code']})",
            'ssl_warning' => "[SSL WARNING] {$monitor['name']} certificate expiring soon",
            default => "[DOWN] {$monitor['name']} failed checks ({$incident['incident_code']})",
        };

        $summary = $eventType === 'resolved'
            ? "Monitor '{$monitor['name']}' is back UP. Incident {$incident['incident_code']} has been auto-resolved."
            : "Monitor '{$monitor['name']}' triggered incident {$incident['incident_code']}. Reason: " . ($incident['failure_summary'] ?? 'Assertion failed');

        foreach ($channels as $ch) {
            $cfg = $enc->decryptJson((string)$ch['config_encrypted']);
            $res = self::sendToChannel($ch['channel_type'], $cfg, $title, $summary, $incident, $monitor, $eventType);

            $logStmt = $pdo->prepare(
                'INSERT INTO alert_logs (incident_id, channel_type, recipient, payload_sent, delivery_status, response_message, sent_at)
                 VALUES (:iid, :ctype, :recip, :payload, :status, :msg, NOW())'
            );
            $logStmt->execute([
                'iid' => (int)$incident['id'],
                'ctype' => $ch['channel_type'],
                'recip' => $res['recipient'],
                'payload' => $res['payload'],
                'status' => $res['ok'] ? 'sent' : 'failed',
                'msg' => $res['message'],
            ]);
        }
    }

    public static function sendToChannel(string $type, array $cfg, string $title, string $summary, array $incident = [], array $monitor = [], string $eventType = 'test'): array
    {
        $payloadArray = [
            'platform' => 'HealthAlpha API Monitoring & Testing Platform',
            'event' => $eventType,
            'title' => $title,
            'message' => $summary,
            'incident_code' => $incident['incident_code'] ?? null,
            'monitor' => $monitor['name'] ?? null,
            'timestamp' => date('c'),
        ];

        switch ($type) {
            case 'smtp':
                return self::sendSmtp($cfg, $title, $summary);

            case 'slack':
                $url = (string)($cfg['webhook_url'] ?? '');
                $emoji = $eventType === 'resolved' ? ':large_green_circle:' : ':red_circle:';
                $body = ['text' => "{$emoji} *{$title}*\n{$summary}"];
                return self::postWebhook($url, $body, $cfg['webhook_url'] ?? 'slack');

            case 'discord':
                $url = (string)($cfg['webhook_url'] ?? '');
                $color = $eventType === 'resolved' ? 2278750 : 15548997;
                $body = ['embeds' => [['title' => $title, 'description' => $summary, 'color' => $color, 'timestamp' => date('c')]]];
                return self::postWebhook($url, $body, $url);

            case 'teams':
                $url = (string)($cfg['webhook_url'] ?? '');
                $themeColor = $eventType === 'resolved' ? '10B981' : 'EF4444';
                $body = [
                    '@type' => 'MessageCard',
                    '@context' => 'https://schema.org/extensions',
                    'themeColor' => $themeColor,
                    'summary' => $title,
                    'sections' => [[
                        'activityTitle' => $title,
                        'text' => $summary,
                    ]],
                ];
                return self::postWebhook($url, $body, $url);

            case 'telegram':
                $token = (string)($cfg['bot_token'] ?? '');
                $chatId = (string)($cfg['chat_id'] ?? '');
                $url = "https://api.telegram.org/bot{$token}/sendMessage";
                $body = ['chat_id' => $chatId, 'text' => "{$title}\n\n{$summary}"];
                return self::postWebhook($url, $body, "telegram:{$chatId}");

            case 'webhook':
            default:
                $url = (string)($cfg['webhook_url'] ?? '');
                $secret = (string)($cfg['secret'] ?? '');
                $headers = ['Content-Type: application/json'];
                $jsonPayload = json_encode($payloadArray, JSON_UNESCAPED_SLASHES) ?: '{}';
                if ($secret !== '') {
                    $headers[] = 'X-HealthAlpha-Signature: sha256=' . hash_hmac('sha256', $jsonPayload, $secret);
                }
                return self::postWebhook($url, $payloadArray, $url, $headers);
        }
    }

    public static function sendSmtp(array $cfg, string $subject, string $bodyText): array
    {
        $to = (string)($cfg['to_email'] ?? '');
        if (empty($cfg['host']) && empty($to)) {
            $cfg = array_merge(self::getGlobalSmtpConfig(), $cfg);
        }
        $to = (string)($cfg['to_email'] ?? $cfg['from_email'] ?? '');
        $payload = json_encode(['to' => $to, 'subject' => $subject, 'body' => $bodyText]);

        if (empty($cfg['host']) || empty($to)) {
            return ['ok' => false, 'recipient' => $to ?: 'unconfigured', 'payload' => $payload, 'message' => 'SMTP host or recipient not configured'];
        }

        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host = (string)$cfg['host'];
            $mail->Port = (int)($cfg['port'] ?? 587);
            $mail->SMTPAuth = !empty($cfg['username']);
            $mail->Username = (string)($cfg['username'] ?? '');
            $mail->Password = (string)($cfg['password'] ?? '');
            if (($cfg['encryption'] ?? 'tls') === 'ssl') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            } elseif (($cfg['encryption'] ?? 'tls') === 'tls') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            }
            $mail->Timeout = 8;
            $mail->setFrom((string)($cfg['from_email'] ?? 'alerts@healthalpha.local'), 'HealthAlpha APIMon');
            foreach (array_filter(array_map('trim', explode(',', $to))) as $addr) {
                $mail->addAddress($addr);
            }
            $mail->Subject = $subject;
            $mail->Body = $bodyText;
            $mail->send();
            return ['ok' => true, 'recipient' => $to, 'payload' => $payload, 'message' => 'SMTP sent'];
        } catch (MailException $e) {
            return ['ok' => false, 'recipient' => $to, 'payload' => $payload, 'message' => $mail->ErrorInfo ?: $e->getMessage()];
        }
    }

    public static function getGlobalSmtpConfig(): array
    {
        $stmt = Database::getConnection()->prepare("SELECT setting_value, is_encrypted FROM system_settings WHERE setting_key = 'smtp_config' LIMIT 1");
        $stmt->execute();
        $row = $stmt->fetch();
        if (!$row || empty($row['setting_value'])) {
            return [];
        }
        if ((int)$row['is_encrypted'] === 1) {
            return (new EncryptionService())->decryptJson((string)$row['setting_value']);
        }
        return json_decode((string)$row['setting_value'], true) ?: [];
    }

    private static function postWebhook(string $url, array $payload, string $recipientLabel, array $headers = ['Content-Type: application/json']): array
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}';
        if ($url === '') {
            return ['ok' => false, 'recipient' => $recipientLabel, 'payload' => $json, 'message' => 'Webhook URL is empty'];
        }
        $ssrf = SsrfGuard::validateUrl($url);
        if (!$ssrf['allowed']) {
            return ['ok' => false, 'recipient' => $recipientLabel, 'payload' => $json, 'message' => $ssrf['reason']];
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        $ok = ($err === '' && $code >= 200 && $code < 300);
        return [
            'ok' => $ok,
            'recipient' => $recipientLabel,
            'payload' => $json,
            'message' => $ok ? "HTTP {$code}" : ($err ?: "HTTP {$code}: " . substr((string)$resp, 0, 200)),
        ];
    }
}
