<?php
declare(strict_types=1);

namespace HealthAlpha\Core;

final class Response
{
    public static function json(array $payload, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function view(string $template, array $data = []): void
    {
        extract($data, EXTR_SKIP);
        $path = dirname(__DIR__) . '/Views/' . ltrim($template, '/') . '.php';
        if (!file_exists($path)) {
            http_response_code(500);
            echo 'View not found: ' . Security::e($template);
            exit;
        }
        require $path;
    }

    public static function download(string $content, string $filename, string $contentType): never
    {
        header('Content-Type: ' . $contentType);
        header('Content-Disposition: attachment; filename="' . basename($filename) . '"');
        header('Content-Length: ' . strlen($content));
        header('Cache-Control: no-store');
        echo $content;
        exit;
    }
}
