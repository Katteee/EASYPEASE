<?php
/**
 * Odhlášení uživatele: smaže data relace na serveru i cookie relace v prohlížeči.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Vymazání dat relace
$_SESSION = [];

// Smazání cookie relace v prohlížeči
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params["path"],
        $params["domain"],
        $params["secure"],
        $params["httponly"]
    );
}

// Zrušení relace na serveru
session_destroy();

header("Location: login.php");
exit();