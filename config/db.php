<?php
// Parametry připojení k databázi MySQL (XAMPP)
$host    = '127.0.0.1';
$db      = 'library_system';
$user    = 'root';
$pass    = '';
$charset = 'utf8mb4';

$dsn = "mysql:host=$host;dbname=$db;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // Při chybě SQL se vyhodí výjimka
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,       // Výsledky standardně jako asociativní pole
    PDO::ATTR_EMULATE_PREPARES   => false,                  // Skutečné připravené dotazy (ochrana proti SQL injection)
];

// Instalační skript (tools/setup.php) si připojení vytváří sám – databáze ještě nemusí existovat.
if (!defined('DB_NO_CONNECT')) {
    try {
        $pdo = new PDO($dsn, $user, $pass, $options);
    } catch (PDOException $e) {
        error_log((string)$e);
        http_response_code(503);
        die("Nepodařilo se připojit k databázi. Je spuštěn MySQL a proběhla instalace (tools/setup.php)?");
    }
}