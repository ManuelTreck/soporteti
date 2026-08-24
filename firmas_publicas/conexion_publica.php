<?php
require_once __DIR__ . '/config.php';

$charset = defined('PUBLIC_DB_CHARSET') ? PUBLIC_DB_CHARSET : 'utf8mb4';
$dsn = 'mysql:host=' . PUBLIC_DB_HOST . ';dbname=' . PUBLIC_DB_NAME . ';charset=' . $charset;

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];

$pdo = new PDO($dsn, PUBLIC_DB_USER, PUBLIC_DB_PASS, $options);

try {
    $pdo->exec("SET time_zone = '-04:00'");
} catch (Throwable $e) {
}

