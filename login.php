<?php
/**
 * Přihlášení uživatele.
 * Bezpečnost: připravené dotazy (SQL injection), password_verify (hash hesla),
 * session_regenerate_id (session fixation), vazba relace na prohlížeč (session hijacking),
 * CSRF token, automatické odhlášení po 20 min nečinnosti (includes/auth_check.php).
 */
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth_check.php';

// Přihlášeného uživatele rovnou přesměrujeme do profilu.
if (isset($_SESSION['user_id'])) {
    header('Location: profile.php');
    exit();
}

$error = '';
$info  = '';
$login = '';
$msg   = $_GET['msg'] ?? '';

if ($msg === 'timeout') {
    $info = 'Byli jste automaticky odhlášeni z důvodu neaktivity (20 minut).';
} elseif ($msg === 'security') {
    $error = 'Relace byla ukončena z bezpečnostních důvodů. Přihlaste se prosím znovu.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $login    = is_string($_POST['login'] ?? null) ? trim($_POST['login']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    if (!csrf_valid()) {
        $error = 'Platnost formuláře vypršela, odešlete ho prosím znovu.';
    } elseif ($login === '' || $password === '') {
        $error = 'Vyplňte login i heslo.';
    } else {
        $stmt = $pdo->prepare('SELECT id, login, password, role, first_name FROM users WHERE login = ?');
        $stmt->execute([$login]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {
            // Nové ID relace po přihlášení – ochrana proti session fixation.
            session_regenerate_id(true);

            $_SESSION['user_id']       = (int)$user['id'];
            $_SESSION['login']         = $user['login'];
            $_SESSION['role']          = $user['role'];
            $_SESSION['first_name']    = $user['first_name'];
            $_SESSION['USER_AGENT']    = $_SERVER['HTTP_USER_AGENT'] ?? '';
            $_SESSION['LAST_ACTIVITY'] = time();
            unset($_SESSION['csrf_token']); // nový token pro přihlášenou relaci

            // Případné přehashování hesla, pokud PHP mezitím změnilo výchozí algoritmus.
            if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
                $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
            }

            header('Location: profile.php');
            exit();
        }
        // Stejná hláška pro neexistující login i špatné heslo (neprozrazujeme, které účty existují).
        $error = 'Nesprávné přihlašovací jméno nebo heslo.';
    }
}
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="cs">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Přihlášení | Knihovna</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
<?php include __DIR__ . '/includes/navbar.php'; ?>
<main>
<div class="container">
<div class="card auth-card">
    <h1 class="page-title">Přihlášení do systému</h1>

    <?php if ($info): ?><div class="alert alert-info" role="status"><?= $e($info) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-error" role="alert"><?= $e($error) ?></div><?php endif; ?>

    <form method="POST" class="js-validate" novalidate>
        <?= csrf_field() ?>
        <div class="form-group">
            <label for="login">Login (uživatelské jméno)</label>
            <input class="form-control" type="text" id="login" name="login" value="<?= $e($login) ?>"
                   maxlength="50" autocomplete="username" required autofocus>
        </div>
        <div class="form-group">
            <label for="password">Heslo</label>
            <input class="form-control" type="password" id="password" name="password" maxlength="72"
                   autocomplete="current-password" required>
        </div>
        <button type="submit" class="btn btn-success btn-block">Přihlásit se</button>
    </form>

    <p style="text-align:center;margin-top:15px">Nemáte účet? <a href="register.php"><strong>Zaregistrujte se</strong></a></p>
</div>
</div>
</main>
<script src="js/validation.js"></script>
</body>
</html>
