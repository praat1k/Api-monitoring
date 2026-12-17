<?php
declare(strict_types=1);

namespace HealthAlpha\Services;

final class AssertionEngine
{
    /**
     * Evaluate multi-rule assertions against an HTTP execution result.
     *
     * Supported rule types:
     * - status_code: operator (equals|range|in), target/expected (e.g. "200", "200-299", "200,201")
     * - latency_sla: operator (less_than|lte), expected (ms, e.g. 800)
     * - json_path: target (JSONPath), operator (exists|type_is|equals|not_equals|contains|greater_than|less_than), expected
     * - header: target (Header Name), operator (exists|equals|contains|regex), expected
     * - body: operator (contains|not_contains|regex), expected
     * - ssl_expiry: warn_days (default 30), critical_days (default 7)
     *
     * @return array{passed: bool, degraded: bool, failure_reasons: array<int, string>, results: array<int, array>}
     */
    public static function evaluate(array $assertions, array $response): array
    {
        if (!empty($response['curl_error'])) {
            return [
                'passed' => false,
                'degraded' => false,
                'failure_reasons' => ['Network/cURL Error: ' . $response['curl_error']],
                'results' => [[
                    'type' => 'network',
                    'passed' => false,
                    'message' => 'Network/cURL Error: ' . $response['curl_error'],
                ]],
            ];
        }

        // Default status_code 2xx assertion if user provided none
        if (empty($assertions)) {
            $assertions = [[
                'type' => 'status_code',
                'operator' => 'range',
                'expected' => '200-299',
            ]];
        }

        $results = [];
        $failureReasons = [];
        $allPassed = true;
        $degraded = false;

        $decodedJson = null;
        $jsonChecked = false;
        $getJson = function () use (&$decodedJson, &$jsonChecked, $response) {
            if (!$jsonChecked) {
                $jsonChecked = true;
                $decoded = json_decode((string)($response['body'] ?? ''), true);
                $decodedJson = (json_last_error() === JSON_ERROR_NONE) ? $decoded : null;
            }
            return $decodedJson;
        };

        foreach ($assertions as $rule) {
            $type = $rule['type'] ?? '';
            $op = $rule['operator'] ?? 'equals';
            $target = (string)($rule['target'] ?? '');
            $expected = $rule['expected'] ?? '';
            $passed = false;
            $msg = '';

            switch ($type) {
                case 'status_code':
                    $actual = (int)($response['status_code'] ?? 0);
                    $expStr = trim((string)$expected);
                    if ($op === 'range' && preg_match('/^(\d+)\s*-\s*(\d+)$/', $expStr, $m)) {
                        $passed = ($actual >= (int)$m[1] && $actual <= (int)$m[2]);
                        $msg = "HTTP Status {$actual} in range {$m[1]}-{$m[2]}";
                    } elseif ($op === 'in' || str_contains($expStr, ',')) {
                        $allowed = array_map('intval', array_map('trim', explode(',', $expStr)));
                        $passed = in_array($actual, $allowed, true);
                        $msg = "HTTP Status {$actual} in [{$expStr}]";
                    } else {
                        $passed = ($actual === (int)$expStr);
                        $msg = "HTTP Status {$actual} == {$expStr}";
                    }
                    break;

                case 'latency_sla':
                    $actualMs = (float)($response['total_ms'] ?? 0);
                    $limit = (float)$expected;
                    $passed = $actualMs <= $limit;
                    if (!$passed) {
                        $degraded = true;
                    }
                    $msg = sprintf('Response latency %.2f ms <= %.2f ms SLA', $actualMs, $limit);
                    break;

                case 'json_path':
                    $json = $getJson();
                    if ($json === null) {
                        $passed = false;
                        $msg = "JSONPath {$target}: Response is not valid JSON";
                        break;
                    }
                    $eval = JsonPath::evaluate($json, $target);
                    if ($op === 'exists') {
                        $passed = $eval['found'];
                        $msg = "JSONPath {$target} exists";
                    } elseif (!$eval['found']) {
                        $passed = false;
                        $msg = "JSONPath {$target} not found";
                    } else {
                        $val = $eval['value'];
                        $passed = self::compareValues($val, $op, $expected);
                        $actualPreview = is_scalar($val) || $val === null ? var_export($val, true) : gettype($val);
                        $msg = "JSONPath {$target} ({$actualPreview}) {$op} {$expected}";
                    }
                    break;

                case 'header':
                    $headers = $response['headers_lower'] ?? [];
                    $hdrKey = strtolower(trim($target));
                    $actualHdr = $headers[$hdrKey] ?? null;
                    if ($op === 'exists') {
                        $passed = $actualHdr !== null;
                        $msg = "Header '{$target}' exists";
                    } elseif ($actualHdr === null) {
                        $passed = false;
                        $msg = "Header '{$target}' missing";
                    } else {
                        $passed = self::compareValues($actualHdr, $op, (string)$expected);
                        $msg = "Header '{$target}' ({$actualHdr}) {$op} '{$expected}'";
                    }
                    break;

                case 'body':
                    $body = (string)($response['body'] ?? '');
                    $expStr = (string)$expected;
                    if ($op === 'contains') {
                        $passed = str_contains($body, $expStr);
                    } elseif ($op === 'not_contains') {
                        $passed = !str_contains($body, $expStr);
                    } elseif ($op === 'regex') {
                        $pattern = self::normalizeRegex($expStr);
                        $passed = @preg_match($pattern, $body) === 1;
                    }
                    $msg = "Body {$op} '{$expStr}'";
                    break;

                case 'ssl_expiry':
                    $days = $response['ssl_expiry_days'] ?? null;
                    $warnDays = (int)($rule['warn_days'] ?? 30);
                    $critDays = (int)($rule['critical_days'] ?? ($expected !== '' ? (int)$expected : 7));
                    if ($days === null) {
                        $passed = true;
                        $msg = 'SSL check skipped (non-HTTPS or cert info unavailable)';
                    } else {
                        $daysInt = (int)$days;
                        if ($daysInt <= $critDays) {
                            $passed = false;
                            $msg = "SSL certificate critical: expires in {$daysInt} days (<= {$critDays}d)";
                        } elseif ($daysInt <= $warnDays) {
                            $passed = true;
                            $degraded = true;
                            $msg = "SSL certificate warning: expires in {$daysInt} days (<= {$warnDays}d)";
                        } else {
                            $passed = true;
                            $msg = "SSL certificate valid ({$daysInt} days remaining)";
                        }
                    }
                    break;

                default:
                    $passed = true;
                    $msg = "Unknown rule type '{$type}' skipped";
            }

            if (!$passed) {
                $allPassed = false;
                $failureReasons[] = $msg;
            }

            $results[] = [
                'type' => $type,
                'target' => $target,
                'operator' => $op,
                'expected' => $expected,
                'passed' => $passed,
                'message' => $msg,
            ];
        }

        return [
            'passed' => $allPassed,
            'degraded' => $degraded && $allPassed,
            'failure_reasons' => $failureReasons,
            'results' => $results,
        ];
    }

    private static function compareValues(mixed $actual, string $op, mixed $expected): bool
    {
        $expStr = (string)$expected;
        switch ($op) {
            case 'type_is':
                $actualType = match (true) {
                    is_null($actual) => 'null',
                    is_bool($actual) => 'boolean',
                    is_int($actual) => 'integer',
                    is_float($actual) => 'number',
                    is_string($actual) => 'string',
                    is_array($actual) => array_is_list($actual) ? 'array' : 'object',
                    default => gettype($actual),
                };
                if ($expStr === 'number' && ($actualType === 'integer' || $actualType === 'number')) {
                    return true;
                }
                return $actualType === strtolower($expStr);

            case 'equals':
                if (is_bool($actual)) {
                    return ($actual ? 'true' : 'false') === strtolower($expStr);
                }
                return (string)$actual === $expStr;

            case 'not_equals':
                return (string)$actual !== $expStr;

            case 'contains':
                return str_contains((string)$actual, $expStr);

            case 'greater_than':
                return is_numeric($actual) && is_numeric($expected) && ((float)$actual > (float)$expected);

            case 'less_than':
                return is_numeric($actual) && is_numeric($expected) && ((float)$actual < (float)$expected);

            case 'regex':
                return @preg_match(self::normalizeRegex($expStr), (string)$actual) === 1;

            default:
                return false;
        }
    }

    private static function normalizeRegex(string $pattern): string
    {
        if (strlen($pattern) >= 2 && $pattern[0] === '/' && strrpos($pattern, '/') > 0) {
            return $pattern;
        }
        return '/' . str_replace('/', '\/', $pattern) . '/';
    }
}
