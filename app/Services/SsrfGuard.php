<?php
declare(strict_types=1);

namespace HealthAlpha\Services;

use HealthAlpha\Core\Database;

final class SsrfGuard
{
    private const BLOCKED_CIDRS = [
        '127.0.0.0/8',
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
        '169.254.0.0/16',
        '0.0.0.0/8',
        '100.64.0.0/10',
    ];

    /**
     * Validate target URL against SSRF rules unless allowlisted by Super Admin.
     * @return array{allowed: bool, reason: string, resolved_ips: array<int, string>}
     */
    public static function validateUrl(string $url): array
    {
        $parts = parse_url($url);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return ['allowed' => false, 'reason' => 'Invalid URL format', 'resolved_ips' => []];
        }

        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return ['allowed' => false, 'reason' => 'Only HTTP/HTTPS schemes are permitted', 'resolved_ips' => []];
        }

        $host = trim(strtolower($parts['host']), '[]');
        $allowlist = self::getAllowlist();

        // Check explicit host allowlist
        if (in_array($host, $allowlist, true)) {
            return ['allowed' => true, 'reason' => 'Allowlisted host', 'resolved_ips' => [$host]];
        }

        // If literal IP
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (self::isPrivateIp($host) && !self::isIpAllowlisted($host, $allowlist)) {
                return [
                    'allowed' => false,
                    'reason' => "SSRF protection blocked private/internal IP: {$host}",
                    'resolved_ips' => [$host],
                ];
            }
            return ['allowed' => true, 'reason' => 'OK', 'resolved_ips' => [$host]];
        }

        // Resolve DNS
        $ips = @gethostbynamel($host);
        if ($ips === false || empty($ips)) {
            // Allow cURL to handle unresolvable host error naturally unless host is localhost
            if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
                return [
                    'allowed' => false,
                    'reason' => "SSRF protection blocked internal hostname: {$host}",
                    'resolved_ips' => [],
                ];
            }
            return ['allowed' => true, 'reason' => 'DNS deferred to runtime', 'resolved_ips' => []];
        }

        foreach ($ips as $ip) {
            if (self::isPrivateIp($ip) && !self::isIpAllowlisted($ip, $allowlist)) {
                return [
                    'allowed' => false,
                    'reason' => "SSRF protection blocked resolved private IP {$ip} for host {$host}",
                    'resolved_ips' => $ips,
                ];
            }
        }

        return ['allowed' => true, 'reason' => 'OK', 'resolved_ips' => $ips];
    }

    public static function getAllowlist(): array
    {
        try {
            $stmt = Database::getConnection()->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'ssrf_allowlist' LIMIT 1");
            $stmt->execute();
            $row = $stmt->fetch();
            if (!$row || empty($row['setting_value'])) {
                return [];
            }
            $items = preg_split('/[\r\n,;]+/', (string)$row['setting_value']) ?: [];
            return array_values(array_filter(array_map(fn($s) => strtolower(trim($s)), $items)));
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function isPrivateIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $lower = strtolower($ip);
            if ($lower === '::1' || $lower === '::' || str_starts_with($lower, 'fe80:') || str_starts_with($lower, 'fc') || str_starts_with($lower, 'fd')) {
                return true;
            }
            return false;
        }

        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return true;
        }

        foreach (self::BLOCKED_CIDRS as $cidr) {
            if (self::cidrMatch($ip, $cidr)) {
                return true;
            }
        }
        return false;
    }

    private static function isIpAllowlisted(string $ip, array $allowlist): bool
    {
        foreach ($allowlist as $entry) {
            if ($entry === $ip) {
                return true;
            }
            if (str_contains($entry, '/') && self::cidrMatch($ip, $entry)) {
                return true;
            }
        }
        return false;
    }

    private static function cidrMatch(string $ip, string $cidr): bool
    {
        if (!str_contains($cidr, '/')) {
            return $ip === $cidr;
        }
        [$subnet, $bits] = explode('/', $cidr, 2);
        $ipLong = ip2long($ip);
        $subLong = ip2long($subnet);
        if ($ipLong === false || $subLong === false) {
            return false;
        }
        $mask = -1 << (32 - (int)$bits);
        return ($ipLong & $mask) === ($subLong & $mask);
    }
}
