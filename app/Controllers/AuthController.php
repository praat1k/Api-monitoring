<?php
declare(strict_types=1);

namespace HealthAlpha\Controllers;

use HealthAlpha\Core\Auth;
use HealthAlpha\Core\Database;
use HealthAlpha\Core\Response;
use HealthAlpha\Core\Security;
use HealthAlpha\Services\AlertDispatcher;
use HealthAlpha\Services\EncryptionService;
use HealthAlpha\Services\TotpService;

final class AuthController
{
    private static function jsonBody(): array
    {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw ?: '{}', true);
        return is_array($data) ? $data : [];
    }

    public static function login(): void
    {
        $body = self::jsonBody();
        $email = strtolower(trim((string)($body['email'] ?? '')));
        $password = (string)($body['password'] ?? '');

        if ($email === '' || $password === '') {
            Response::json(['error' => 'Email and password are required'], 422);
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT * FROM users WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();

        if (!$user || !Security::verifyPassword($password, $user['password_hash'])) {
            Response::json(['error' => 'Invalid email or password'], 401);
        }

        if ($user['status'] !== 'active') {
            Response::json(['error' => 'Account is ' . $user['status']], 403);
        }

        Security::regenerateSession();

        if ((int)$user['two_factor_enabled'] === 1 && !empty($user['two_factor_secret'])) {
            $_SESSION['pending_2fa_user_id'] = (int)$user['id'];
            Response::json(['requires_2fa' => true, 'message' => 'Enter your 6-digit TOTP authenticator code']);
        }

        $_SESSION['user_id'] = (int)$user['id'];
        $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = :id')->execute(['id' => (int)$user['id']]);
        Auth::audit('user.login', 'user', (string)$user['id'], ['email' => $email]);

        Response::json([
            'requires_2fa' => false,
            'csrf_token' => Security::csrfToken(),
            'user' => [
                'id' => (int)$user['id'],
                'name' => $user['name'],
                'email' => $user['email'],
                'role' => $user['role'],
                'two_factor_enabled' => (bool)$user['two_factor_enabled'],
            ],
        ]);
    }

    public static function verify2fa(): void
    {
        $body = self::jsonBody();
        $code = trim((string)($body['code'] ?? ''));
        $uid = (int)($_SESSION['pending_2fa_user_id'] ?? 0);

        if ($uid <= 0) {
            Response::json(['error' => 'No pending 2FA session'], 400);
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $uid]);
        $user = $stmt->fetch();

        if (!$user || empty($user['two_factor_secret'])) {
            Response::json(['error' => '2FA configuration missing'], 400);
        }

        $secret = (new EncryptionService())->decrypt((string)$user['two_factor_secret']);
        if (!TotpService::verifyCode($secret, $code)) {
            Response::json(['error' => 'Invalid 2FA verification code'], 401);
        }

        unset($_SESSION['pending_2fa_user_id']);
        Security::regenerateSession();
        $_SESSION['user_id'] = (int)$user['id'];
        $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = :id')->execute(['id' => (int)$user['id']]);
        Auth::audit('user.login_2fa', 'user', (string)$user['id']);

        Response::json([
            'ok' => true,
            'csrf_token' => Security::csrfToken(),
            'user' => [
                'id' => (int)$user['id'],
                'name' => $user['name'],
                'email' => $user['email'],
                'role' => $user['role'],
                'two_factor_enabled' => true,
            ],
        ]);
    }

    public static function logout(): void
    {
        $user = Auth::user();
        if ($user) {
            Auth::audit('user.logout', 'user', (string)$user['id']);
        }
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        Response::json(['ok' => true]);
    }

    public static function me(): void
    {
        $user = Auth::user();
        if (!$user) {
            Response::json(['authenticated' => false, 'csrf_token' => Security::csrfToken()]);
        }
        Response::json([
            'authenticated' => true,
            'csrf_token' => Security::csrfToken(),
            'user' => $user,
        ]);
    }

    public static function setup2fa(): void
    {
        $user = Auth::requireAuth();
        $secret = TotpService::generateSecret();
        $_SESSION['setup_2fa_secret'] = $secret;
        $uri = TotpService::getProvisioningUri($user['email'], $secret);
        Response::json([
            'secret' => $secret,
            'provisioning_uri' => $uri,
            'current_code_preview' => TotpService::getCode($secret),
        ]);
    }

    public static function enable2fa(): void
    {
        $user = Auth::requireAuth();
        $body = self::jsonBody();
        $code = trim((string)($body['code'] ?? ''));
        $secret = $_SESSION['setup_2fa_secret'] ?? '';

        if ($secret === '' || !TotpService::verifyCode($secret, $code)) {
            Response::json(['error' => 'Invalid TOTP code. Please verify your authenticator code.'], 422);
        }

        $enc = (new EncryptionService())->encrypt($secret);
        Database::getConnection()->prepare('UPDATE users SET two_factor_secret = :sec, two_factor_enabled = 1 WHERE id = :id')
            ->execute(['sec' => $enc, 'id' => (int)$user['id']]);
        unset($_SESSION['setup_2fa_secret']);
        Auth::audit('user.2fa_enabled', 'user', (string)$user['id']);
        Response::json(['ok' => true, 'two_factor_enabled' => true]);
    }

    public static function disable2fa(): void
    {
        $user = Auth::requireAuth();
        Database::getConnection()->prepare('UPDATE users SET two_factor_secret = NULL, two_factor_enabled = 0 WHERE id = :id')
            ->execute(['id' => (int)$user['id']]);
        Auth::audit('user.2fa_disabled', 'user', (string)$user['id']);
        Response::json(['ok' => true, 'two_factor_enabled' => false]);
    }

    public static function requestPasswordReset(): void
    {
        $body = self::jsonBody();
        $email = strtolower(trim((string)($body['email'] ?? '')));
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT id, name, email FROM users WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();

        if (!$user) {
            Response::json(['ok' => true, 'message' => 'If an account matches that email, a reset token has been dispatched.']);
        }

        $rawToken = bin2hex(random_bytes(24));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = date('Y-m-d H:i:s', time() + 1800);

        $pdo->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (:uid, :th, :exp)')
            ->execute(['uid' => (int)$user['id'], 'th' => $tokenHash, 'exp' => $expiresAt]);

        $smtpCfg = AlertDispatcher::getGlobalSmtpConfig();
        $smtpCfg['to_email'] = $user['email'];
        $mailRes = AlertDispatcher::sendSmtp(
            $smtpCfg,
            'HealthAlpha APIMon - Password Reset Token',
            "Hello {$user['name']},\n\nUse this password reset token within 30 minutes:\n{$rawToken}\n\nHealthAlpha API Monitoring & Testing Platform"
        );

        Auth::audit('user.password_reset_requested', 'user', (string)$user['id'], ['smtp_sent' => $mailRes['ok']]);

        $resp = ['ok' => true, 'message' => 'Password reset token generated.', 'smtp_dispatched' => $mailRes['ok']];
        if (!$mailRes['ok']) {
            $resp['dev_token_notice'] = 'SMTP not configured on server; local reset token: ' . $rawToken;
        }
        Response::json($resp);
    }

    public static function resetPassword(): void
    {
        $body = self::jsonBody();
        $token = trim((string)($body['token'] ?? ''));
        $newPass = (string)($body['new_password'] ?? '');

        if ($token === '' || strlen($newPass) < 8) {
            Response::json(['error' => 'Valid token and password (min 8 chars) required'], 422);
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT * FROM password_resets WHERE token_hash = :th AND used_at IS NULL AND expires_at >= NOW() ORDER BY id DESC LIMIT 1');
        $stmt->execute(['th' => hash('sha256', $token)]);
        $reset = $stmt->fetch();

        if (!$reset) {
            Response::json(['error' => 'Invalid or expired reset token'], 400);
        }

        $pdo->prepare('UPDATE users SET password_hash = :ph WHERE id = :uid')
            ->execute(['ph' => Security::hashPassword($newPass), 'uid' => (int)$reset['user_id']]);
        $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE id = :id')
            ->execute(['id' => (int)$reset['id']]);

        Auth::audit('user.password_reset_completed', 'user', (string)$reset['user_id']);
        Response::json(['ok' => true, 'message' => 'Password updated successfully']);
    }
}
