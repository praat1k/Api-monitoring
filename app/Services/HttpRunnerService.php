<?php
declare(strict_types=1);

namespace HealthAlpha\Services;

final class HttpRunnerService
{
    public static function substituteVariables(string $input, array $variables): string
    {
        if ($input === '' || empty($variables)) {
            return $input;
        }
        return preg_replace_callback('/\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}/', function ($m) use ($variables) {
            $key = $m[1];
            return array_key_exists($key, $variables) ? (string)$variables[$key] : $m[0];
        }, $input) ?? $input;
    }

    /**
     * Execute a single HTTP/GraphQL request definition.
     */
    public static function executeSingle(array $request, array $variables = []): array
    {
        $results = self::executeMulti([['key' => 0, 'request' => $request, 'variables' => $variables]]);
        return $results[0];
    }

    /**
     * Execute multiple HTTP/HTTPS requests concurrently using PHP curl_multi_* parallelism.
     * @param array<int, array{key: mixed, request: array, variables?: array}> $jobs
     * @return array<mixed, array>
     */
    public static function executeMulti(array $jobs): array
    {
        if (empty($jobs)) {
            return [];
        }

        $mh = curl_multi_init();
        $handles = [];
        $outputs = [];

        foreach ($jobs as $job) {
            $key = $job['key'];
            $req = $job['request'];
            $vars = $job['variables'] ?? [];

            $prepared = self::prepareRequest($req, $vars);
            if (!$prepared['ssrf_allowed']) {
                $outputs[$key] = [
                    'status_code' => 0,
                    'dns_ms' => 0.0,
                    'connect_ms' => 0.0,
                    'tls_ms' => 0.0,
                    'ttfb_ms' => 0.0,
                    'download_ms' => 0.0,
                    'total_ms' => 0.0,
                    'headers' => [],
                    'headers_lower' => [],
                    'body' => '',
                    'size_bytes' => 0,
                    'ssl_expiry_days' => null,
                    'ssl_subject' => null,
                    'ssl_issuer' => null,
                    'resolved_url' => $prepared['url'],
                    'curl_error' => $prepared['ssrf_reason'],
                ];
                continue;
            }

            $ch = curl_init();
            $responseHeaders = [];

            curl_setopt_array($ch, [
                CURLOPT_URL => $prepared['url'],
                CURLOPT_CUSTOMREQUEST => $prepared['method'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER => false,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_CONNECTTIMEOUT_MS => min($prepared['timeout_ms'], 8000),
                CURLOPT_TIMEOUT_MS => $prepared['timeout_ms'],
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_CERTINFO => true,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'HealthAlpha-APIMon/1.0 (+https://healthalpha.in)',
                CURLOPT_HTTPHEADER => $prepared['headers'],
                CURLOPT_HEADERFUNCTION => function ($curl, $headerLine) use (&$responseHeaders) {
                    $len = strlen($headerLine);
                    $parts = explode(':', $headerLine, 2);
                    if (count($parts) === 2) {
                        $name = trim($parts[0]);
                        $value = trim($parts[1]);
                        $responseHeaders[$name] = $value;
                    }
                    return $len;
                },
            ]);

            if ($prepared['method'] === 'HEAD') {
                curl_setopt($ch, CURLOPT_NOBODY, true);
            }

            if ($prepared['post_fields'] !== null && !in_array($prepared['method'], ['GET', 'HEAD'], true)) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $prepared['post_fields']);
            }

            curl_multi_add_handle($mh, $ch);
            $handles[$key] = [
                'ch' => $ch,
                'headers_ref' => &$responseHeaders,
                'url' => $prepared['url'],
            ];
            unset($responseHeaders);
        }

        // Execute multi handles concurrently
        if (!empty($handles)) {
            $running = null;
            do {
                $status = curl_multi_exec($mh, $running);
                if ($running) {
                    curl_multi_select($mh, 0.25);
                }
            } while ($running > 0 && $status === CURLM_OK);

            foreach ($handles as $key => $info) {
                $ch = $info['ch'];
                $body = curl_multi_getcontent($ch);
                if (!is_string($body)) {
                    $body = '';
                }
                $errNo = curl_errno($ch);
                $errMsg = $errNo !== 0 ? curl_error($ch) : '';
                $curlInfo = curl_getinfo($ch);

                $dnsMs = round(($curlInfo['namelookup_time'] ?? 0) * 1000, 2);
                $connectCumMs = round(($curlInfo['connect_time'] ?? 0) * 1000, 2);
                $appConnectMs = round(($curlInfo['appconnect_time'] ?? 0) * 1000, 2);
                $pretransferMs = round(($curlInfo['pretransfer_time'] ?? 0) * 1000, 2);
                $starttransferMs = round(($curlInfo['starttransfer_time'] ?? 0) * 1000, 2);
                $totalMs = round(($curlInfo['total_time'] ?? 0) * 1000, 2);

                $connectMs = max(0.0, round($connectCumMs - $dnsMs, 2));
                $tlsMs = $appConnectMs > 0 ? max(0.0, round($appConnectMs - $connectCumMs, 2)) : max(0.0, round($pretransferMs - $connectCumMs, 2));
                $ttfbMs = max(0.0, round($starttransferMs - max($pretransferMs, $connectCumMs), 2));
                $downloadMs = max(0.0, round($totalMs - $starttransferMs, 2));

                $sslMeta = self::extractSslMeta($curlInfo['certinfo'] ?? []);
                $hdrs = $info['headers_ref'];
                $hdrsLower = [];
                foreach ($hdrs as $hk => $hv) {
                    $hdrsLower[strtolower((string)$hk)] = $hv;
                }

                $outputs[$key] = [
                    'status_code' => (int)($curlInfo['http_code'] ?? 0),
                    'dns_ms' => $dnsMs,
                    'connect_ms' => $connectMs,
                    'tls_ms' => $tlsMs,
                    'ttfb_ms' => $ttfbMs,
                    'download_ms' => $downloadMs,
                    'total_ms' => $totalMs,
                    'headers' => $hdrs,
                    'headers_lower' => $hdrsLower,
                    'body' => $body,
                    'size_bytes' => strlen($body),
                    'ssl_expiry_days' => $sslMeta['days'],
                    'ssl_subject' => $sslMeta['subject'],
                    'ssl_issuer' => $sslMeta['issuer'],
                    'resolved_url' => $curlInfo['url'] ?? $info['url'],
                    'curl_error' => $errMsg,
                ];

                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
        }

        curl_multi_close($mh);
        return $outputs;
    }

    private static function prepareRequest(array $req, array $vars): array
    {
        $method = strtoupper(trim((string)($req['method'] ?? 'GET')));
        $url = self::substituteVariables(trim((string)($req['url'] ?? '')), $vars);

        // Append query params
        $queryParams = $req['query_params'] ?? [];
        if (is_string($queryParams)) {
            $queryParams = json_decode($queryParams, true) ?: [];
        }
        $queryPairs = [];
        foreach ($queryParams as $qp) {
            if (isset($qp['enabled']) && !$qp['enabled']) {
                continue;
            }
            $k = self::substituteVariables((string)($qp['key'] ?? ''), $vars);
            $v = self::substituteVariables((string)($qp['value'] ?? ''), $vars);
            if ($k !== '') {
                $queryPairs[$k] = $v;
            }
        }

        // Headers
        $headersRaw = $req['headers'] ?? [];
        if (is_string($headersRaw)) {
            $headersRaw = json_decode($headersRaw, true) ?: [];
        }
        $headerMap = [];
        foreach ($headersRaw as $k => $v) {
            if (is_array($v)) {
                if (isset($v['enabled']) && !$v['enabled']) {
                    continue;
                }
                $hk = self::substituteVariables((string)($v['key'] ?? ''), $vars);
                $hv = self::substituteVariables((string)($v['value'] ?? ''), $vars);
                if ($hk !== '') {
                    $headerMap[$hk] = $hv;
                }
            } else {
                $hk = self::substituteVariables((string)$k, $vars);
                $hv = self::substituteVariables((string)$v, $vars);
                if ($hk !== '') {
                    $headerMap[$hk] = $hv;
                }
            }
        }

        // Auth helpers
        $auth = $req['auth'] ?? [];
        if (is_string($auth)) {
            $auth = json_decode($auth, true) ?: [];
        }
        $authType = $auth['type'] ?? 'none';
        if ($authType === 'bearer' && !empty($auth['token'])) {
            $token = self::substituteVariables((string)$auth['token'], $vars);
            $headerMap['Authorization'] = 'Bearer ' . $token;
        } elseif ($authType === 'basic') {
            $user = self::substituteVariables((string)($auth['username'] ?? ''), $vars);
            $pass = self::substituteVariables((string)($auth['password'] ?? ''), $vars);
            $headerMap['Authorization'] = 'Basic ' . base64_encode($user . ':' . $pass);
        } elseif ($authType === 'apikey' && !empty($auth['key_name'])) {
            $kName = self::substituteVariables((string)$auth['key_name'], $vars);
            $kVal = self::substituteVariables((string)($auth['key_value'] ?? ''), $vars);
            if (($auth['in'] ?? 'header') === 'query') {
                $queryPairs[$kName] = $kVal;
            } else {
                $headerMap[$kName] = $kVal;
            }
        } elseif ($authType === 'oauth2_client_credentials' && !empty($auth['token_url'])) {
            $tokenUrl = self::substituteVariables((string)$auth['token_url'], $vars);
            $clientId = self::substituteVariables((string)($auth['client_id'] ?? ''), $vars);
            $clientSecret = self::substituteVariables((string)($auth['client_secret'] ?? ''), $vars);
            $scope = self::substituteVariables((string)($auth['scope'] ?? ''), $vars);
            $fetched = self::fetchOAuth2ClientToken($tokenUrl, $clientId, $clientSecret, $scope);
            if ($fetched !== null) {
                $headerMap['Authorization'] = 'Bearer ' . $fetched;
            }
        }

        if (!empty($queryPairs)) {
            $sep = str_contains($url, '?') ? '&' : '?';
            $url .= $sep . http_build_query($queryPairs);
        }

        // SSRF check
        $ssrf = SsrfGuard::validateUrl($url);

        // Body construction
        $bodyType = $req['body_type'] ?? 'none';
        $payload = $req['body_payload'] ?? '';
        $postFields = null;

        if ($bodyType === 'json' && $payload !== '') {
            $postFields = self::substituteVariables((string)$payload, $vars);
            if (!self::hasHeader($headerMap, 'Content-Type')) {
                $headerMap['Content-Type'] = 'application/json';
            }
        } elseif ($bodyType === 'raw' && $payload !== '') {
            $postFields = self::substituteVariables((string)$payload, $vars);
            if (!self::hasHeader($headerMap, 'Content-Type')) {
                $headerMap['Content-Type'] = str_starts_with(ltrim($postFields), '<') ? 'application/xml' : 'text/plain';
            }
        } elseif ($bodyType === 'form-urlencoded') {
            $decoded = is_string($payload) ? (json_decode($payload, true) ?: []) : (is_array($payload) ? $payload : []);
            $form = [];
            foreach ($decoded as $item) {
                if (is_array($item) && isset($item['key'])) {
                    if (isset($item['enabled']) && !$item['enabled']) continue;
                    $form[self::substituteVariables((string)$item['key'], $vars)] = self::substituteVariables((string)($item['value'] ?? ''), $vars);
                }
            }
            $postFields = !empty($form) ? http_build_query($form) : self::substituteVariables((string)$payload, $vars);
            if (!self::hasHeader($headerMap, 'Content-Type')) {
                $headerMap['Content-Type'] = 'application/x-www-form-urlencoded';
            }
        } elseif ($bodyType === 'multipart') {
            $decoded = is_string($payload) ? (json_decode($payload, true) ?: []) : (is_array($payload) ? $payload : []);
            $multi = [];
            foreach ($decoded as $item) {
                if (is_array($item) && !empty($item['key'])) {
                    if (isset($item['enabled']) && !$item['enabled']) continue;
                    $multi[self::substituteVariables((string)$item['key'], $vars)] = self::substituteVariables((string)($item['value'] ?? ''), $vars);
                }
            }
            $postFields = $multi;
        } elseif ($bodyType === 'graphql') {
            $gql = is_string($payload) ? (json_decode($payload, true) ?: null) : (is_array($payload) ? $payload : null);
            if (is_array($gql) && isset($gql['query'])) {
                $query = self::substituteVariables((string)$gql['query'], $vars);
                $gqlVarsRaw = $gql['variables'] ?? [];
                if (is_string($gqlVarsRaw) && trim($gqlVarsRaw) !== '') {
                    $gqlVarsRaw = json_decode(self::substituteVariables($gqlVarsRaw, $vars), true) ?: [];
                }
                $postFields = json_encode(['query' => $query, 'variables' => $gqlVarsRaw ?: new \stdClass()], JSON_UNESCAPED_SLASHES);
            } else {
                $postFields = json_encode(['query' => self::substituteVariables((string)$payload, $vars)], JSON_UNESCAPED_SLASHES);
            }
            if (!self::hasHeader($headerMap, 'Content-Type')) {
                $headerMap['Content-Type'] = 'application/json';
            }
        }

        $headerLines = [];
        foreach ($headerMap as $hk => $hv) {
            $headerLines[] = $hk . ': ' . $hv;
        }

        return [
            'method' => $method,
            'url' => $url,
            'headers' => $headerLines,
            'post_fields' => $postFields,
            'timeout_ms' => max(1000, min(60000, (int)($req['timeout_ms'] ?? 10000))),
            'ssrf_allowed' => $ssrf['allowed'],
            'ssrf_reason' => $ssrf['reason'],
        ];
    }

    private static function hasHeader(array $headerMap, string $target): bool
    {
        foreach (array_keys($headerMap) as $k) {
            if (strcasecmp($k, $target) === 0) {
                return true;
            }
        }
        return false;
    }

    private static function fetchOAuth2ClientToken(string $tokenUrl, string $clientId, string $clientSecret, string $scope): ?string
    {
        $ssrf = SsrfGuard::validateUrl($tokenUrl);
        if (!$ssrf['allowed']) {
            return null;
        }
        $ch = curl_init($tokenUrl);
        $params = [
            'grant_type' => 'client_credentials',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
        ];
        if ($scope !== '') {
            $params['scope'] = $scope;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);
        if (!is_string($resp)) {
            return null;
        }
        $json = json_decode($resp, true);
        return is_array($json) && !empty($json['access_token']) ? (string)$json['access_token'] : null;
    }

    private static function extractSslMeta(array $certInfo): array
    {
        if (empty($certInfo) || !is_array($certInfo[0] ?? null)) {
            return ['days' => null, 'subject' => null, 'issuer' => null];
        }
        $leaf = $certInfo[0];
        $expireStr = $leaf['Expire date'] ?? null;
        $days = null;
        if (is_string($expireStr)) {
            $ts = strtotime($expireStr);
            if ($ts !== false) {
                $days = (int)floor(($ts - time()) / 86400);
            }
        }
        return [
            'days' => $days,
            'subject' => $leaf['Subject'] ?? null,
            'issuer' => $leaf['Issuer'] ?? null,
        ];
    }
}
