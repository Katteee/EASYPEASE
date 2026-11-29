<?php
// Безопасные настройки cookie для сессии (защита от XSS и CSRF)
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    ini_set('session.use_strict_mode', '1'); // odmítnout neznámé (podvržené) ID relace – ochrana proti session fixation
    session_start();
}

// Базовый URL приложения (работает и в корне сервера, и в подпапке, напр. /EASYPEASE)
function app_url(string $path = ''): string {
    static $base = null;
    if ($base === null) {
        $root   = str_replace('\\', '/', (string)realpath(dirname(__DIR__)));
        $script = str_replace('\\', '/', (string)realpath($_SERVER['SCRIPT_FILENAME'] ?? ''));
        $rel    = ($script !== '' && str_starts_with($script, $root . '/')) ? substr($script, strlen($root)) : '';
        $name   = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
        $base   = ($rel !== '' && str_ends_with($name, $rel)) ? substr($name, 0, -strlen($rel)) : '';
    }
    return $base . '/' . ltrim($path, '/');
}

// 1. Защита от Session Hijacking (привязка сессии к User-Agent браузера)
$currentUserAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
if (isset($_SESSION['user_id'])) {
    if (!isset($_SESSION['USER_AGENT'])) {
        $_SESSION['USER_AGENT'] = $currentUserAgent;
    } elseif ($_SESSION['USER_AGENT'] !== $currentUserAgent) {
        session_unset();
        session_destroy();
        header("Location: " . app_url("login.php?msg=security"));
        exit();
    }
}

// 2. Автоматический логаут после 20 минут неактивности (1200 секунд)
if (isset($_SESSION['user_id'], $_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY'] > 1200)) {
    session_unset();
    session_destroy();
    header("Location: " . app_url("login.php?msg=timeout"));
    exit();
}
$_SESSION['LAST_ACTIVITY'] = time();

// 3. Проверка авторизации (доступ только для вошедших пользователей)
function require_login(): void {
    if (!isset($_SESSION['user_id'])) {
        header("Location: " . app_url("login.php"));
        exit();
    }
}

// 4. Проверка прав администратора (доступ только для роли admin)
function require_admin(): void {
    require_login();
    if (($_SESSION['role'] ?? '') !== 'admin') {
        http_response_code(403);
        die("Přístup odepřen (403 Forbidden). Tato stránka je pouze pro administrátory.");
    }
}

// 5. Ochrana formulářů proti CSRF (token uložený v relaci, porovnání v konstantním čase)
function csrf_token(): string {
    return $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
}
function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '">';
}
function csrf_valid(): bool {
    return is_string($_POST['csrf'] ?? null) && hash_equals(csrf_token(), $_POST['csrf']);
}

// 6. Úplné zrušení relace (data na serveru i cookie v prohlížeči)
function destroy_user_session(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}