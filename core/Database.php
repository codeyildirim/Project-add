<?php
namespace Core;

use PDO;
use PDOStatement;

class Database
{
    private static ?PDO $pdo = null;

    public static function get(): PDO
    {
        if (self::$pdo === null) {
            $c = require BASE_PATH . '/config/database.php';
            $dsn = "mysql:host={$c['host']};port={$c['port']};dbname={$c['name']};charset=utf8mb4";
            self::$pdo = new PDO($dsn, $c['user'], $c['pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        }
        return self::$pdo;
    }

    public static function run(string $sql, array $p = []): PDOStatement
    {
        $stmt = self::get()->prepare($sql);
        $stmt->execute($p);
        return $stmt;
    }

    public static function fetch(string $sql, array $p = []): ?array
    {
        return self::run($sql, $p)->fetch() ?: null;
    }

    public static function fetchAll(string $sql, array $p = []): array
    {
        return self::run($sql, $p)->fetchAll();
    }

    public static function lastId(): string
    {
        return self::get()->lastInsertId();
    }
}
