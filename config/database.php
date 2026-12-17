<?php
declare(strict_types=1);

return [
    'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => (int)(getenv('DB_PORT') ?: 3306),
    'database' => getenv('DB_NAME') ?: 'healthalpha_apimon',
    'username' => getenv('DB_USER') ?: 'root',
    'password' => getenv('DB_PASS') ?: '',
    'charset' => 'utf8mb4',
    'socket' => getenv('DB_SOCKET') ?: '/Users/apple/Desktop/API Monitoring & Testing Platform/healthalpha tools/mysql-data/mysql.sock',
];
