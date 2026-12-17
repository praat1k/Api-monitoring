<?php
declare(strict_types=1);

namespace HealthAlpha\Core;

use PDO;
use PDOException;

final class Database
{
    private static ?PDO $instance = null;

    public static function getConnection(): PDO
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        $cfg = require dirname(__DIR__, 2) . '/config/database.php';

        $dsn = !empty($cfg['socket']) && file_exists($cfg['socket'])
            ? sprintf('mysql:unix_socket=%s;dbname=%s;charset=%s', $cfg['socket'], $cfg['database'], $cfg['charset'])
            : sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $cfg['host'], $cfg['port'], $cfg['database'], $cfg['charset']);

        try {
            self::$instance = new PDO($dsn, $cfg['username'], $cfg['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
        } catch (PDOException $e) {
            throw new PDOException('Database connection failed: ' . $e->getMessage(), (int)$e->getCode());
        }

        return self::$instance;
    }

    public static function acquireLock(string $lockName, int $timeoutSec = 0): bool
    {
        $stmt = self::getConnection()->prepare('SELECT GET_LOCK(:name, :timeout) AS acquired');
        $stmt->execute(['name' => $lockName, 'timeout' => $timeoutSec]);
        $row = $stmt->fetch();
        return isset($row['acquired']) && (int)$row['acquired'] === 1;
    }

    public static function releaseLock(string $lockName): void
    {
        $stmt = self::getConnection()->prepare('SELECT RELEASE_LOCK(:name)');
        $stmt->execute(['name' => $lockName]);
    }
}
