<?php
declare(strict_types=1);

namespace HealthAlpha\Services;

final class JsonPath
{
    /**
     * Evaluate a JSONPath expression (e.g. $.data.access_token, data.items[0].id, items[*].status, items.length)
     * @return array{found: bool, value: mixed}
     */
    public static function evaluate(mixed $data, string $path): array
    {
        $path = trim($path);
        if ($path === '' || $path === '$') {
            return ['found' => true, 'value' => $data];
        }

        if (str_starts_with($path, '$.')) {
            $path = substr($path, 2);
        } elseif (str_starts_with($path, '$[')) {
            $path = substr($path, 1);
        } elseif (str_starts_with($path, '$')) {
            $path = substr($path, 1);
        }

        $tokens = self::tokenize($path);
        return self::walk($data, $tokens);
    }

    private static function tokenize(string $path): array
    {
        $tokens = [];
        $len = strlen($path);
        $buf = '';
        for ($i = 0; $i < $len; $i++) {
            $ch = $path[$i];
            if ($ch === '.') {
                if ($buf !== '') {
                    $tokens[] = $buf;
                    $buf = '';
                }
            } elseif ($ch === '[') {
                if ($buf !== '') {
                    $tokens[] = $buf;
                    $buf = '';
                }
                $end = strpos($path, ']', $i);
                if ($end === false) {
                    $buf .= substr($path, $i);
                    break;
                }
                $inner = trim(substr($path, $i + 1, $end - $i - 1), " '\"");
                $tokens[] = '[' . $inner . ']';
                $i = $end;
            } else {
                $buf .= $ch;
            }
        }
        if ($buf !== '') {
            $tokens[] = $buf;
        }
        return $tokens;
    }

    private static function walk(mixed $current, array $tokens): array
    {
        if (empty($tokens)) {
            return ['found' => true, 'value' => $current];
        }

        $token = array_shift($tokens);

        if ($token === '[*]') {
            if (!is_array($current)) {
                return ['found' => false, 'value' => null];
            }
            $results = [];
            foreach ($current as $item) {
                $res = self::walk($item, $tokens);
                if ($res['found']) {
                    $results[] = $res['value'];
                }
            }
            return ['found' => !empty($results), 'value' => $results];
        }

        if (str_starts_with($token, '[') && str_ends_with($token, ']')) {
            $key = substr($token, 1, -1);
            if (is_array($current)) {
                $idx = ctype_digit($key) ? (int)$key : $key;
                if (array_key_exists($idx, $current)) {
                    return self::walk($current[$idx], $tokens);
                }
            }
            return ['found' => false, 'value' => null];
        }

        if ($token === 'length' && empty($tokens) && is_array($current)) {
            return ['found' => true, 'value' => count($current)];
        }

        if (is_array($current) && array_key_exists($token, $current)) {
            return self::walk($current[$token], $tokens);
        }

        return ['found' => false, 'value' => null];
    }
}
