<?php
/**
 * db.php - thin PDO wrapper (singleton).
 */
require_once __DIR__ . '/config.php';

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        CFG_DB_HOST, CFG_DB_PORT, CFG_DB_NAME);

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+00:00', sql_mode = ''",
    ];

    try {
        $pdo = new PDO($dsn, CFG_DB_USER, CFG_DB_PASS, $options);
    } catch (PDOException $e) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode([
            'ok'    => false,
            'error' => 'Database connection failed.',
            'hint'  => 'Check CFG_DB_* in config.php and that the schema.sql is imported.',
            'raw'   => (string)$e->getMessage(),
        ]);
        exit;
    }
    return $pdo;
}
