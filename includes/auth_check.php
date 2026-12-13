<?php
// Bezpečné nastavení cookie relace (ochrana proti XSS a CSRF)
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', // na HTTPS posílat cookie jen šifrovaně
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    ini_set('session.use_strict_mode', '1');   // odmítnout neznámé (podvržené) ID relace – ochrana proti session fixation
    ini_set('session.use_only_cookies', '1');  // ID relace nikdy z URL (nelze ho podstrčit odkazem)
    session_start();
}

// Pravidelná obměna ID relace (každých 5 minut) – případně odcizené ID rychle přestane platit.
if (isset($_SESSION['user_id'])) {
    if (!isset($_SESSION['ID_CREATED'])) {
        $_SESSION['ID_CREATED'] = time();
    } elseif (time() - $_SESSION['ID_CREATED'] > 300) {
        session_regenerate_id(true);
        $_SESSION['ID_CREATED'] = time();
    }
}

// Základní URL aplikace (funguje v kořeni serveru i v podsložce, např. /EASYPEASE)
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

// 1. Ochrana proti session hijacking (relace je svázána s User-Agentem prohlížeče)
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

// 2. Automatické odhlášení po 20 minutách nečinnosti (1200 sekund)
if (isset($_SESSION['user_id'], $_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY'] > 1200)) {
    session_unset();
    session_destroy();
    header("Location: " . app_url("login.php?msg=timeout"));
    exit();
}
$_SESSION['LAST_ACTIVITY'] = time();

// 3. Kontrola přihlášení (přístup jen pro přihlášené uživatele)
function require_login(): void {
    if (!isset($_SESSION['user_id'])) {
        header("Location: " . app_url("login.php"));
        exit();
    }
}

// 4. Kontrola oprávnění administrátora (přístup jen pro roli admin)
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