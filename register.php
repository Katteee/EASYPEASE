<?php
/**
 * Registrace nového uživatele.
 * Povinné údaje: jméno, příjmení, e-mail, telefon, pohlaví, profilová fotografie, login, heslo.
 * Validace probíhá na klientu (js/validation.js) i na serveru (includes/user_service.php).
 */
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/includes/user_service.php';
require_once __DIR__ . '/includes/image_upload.php';

// Přihlášený uživatel se nemusí registrovat.
if (isset($_SESSION['user_id'])) {
    header('Location: profile.php');
    exit();
}

$errors  = [];
$success = false;
$data    = ['login' => '', 'first_name' => '', 'last_name' => '', 'email' => '', 'phone' => '', 'gender' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        $errors[] = 'Platnost formuláře vypršela, odešlete ho prosím znovu.';
    } else {
        // 1) Validace textových údajů
        [$data, $errors] = user_validate($_POST, true, true);

        // 2) Unikátnost loginu a e-mailu (připravené dotazy = ochrana proti SQL injection)
        if (!$errors && user_login_taken($pdo, $data['login'])) $errors[] = 'Tento login je již obsazen.';
        if (!$errors && user_email_taken($pdo, $data['email'])) $errors[] = 'Tento e-mail je již zaregistrován.';

        // 3) Profilová fotografie – ověření formátu/rozlišení a převod na JPEG 800 × XXX
        $photo = null;
        try {
            $photo = avatar_prepare($_FILES['avatar'] ?? []);
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        } catch (Throwable $e) {
            error_log((string)$e);
            $errors[] = 'Fotografii se nepodařilo zpracovat.';
        }

        // 4) Uložení uživatele (heslo hash, e-mail a telefon šifrovaně) a fotografie
        if (!$errors) {
            $avatarFile = null;
            try {
                $pdo->beginTransaction();
                $enc = user_encrypted_columns($data);
                $pdo->prepare("INSERT INTO users (login, password, first_name, last_name, email, email_hash, phone, gender, role)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'user')")
                    ->execute([$data['login'], password_hash($data['password'], PASSWORD_DEFAULT), $data['first_name'],
                               $data['last_name'], $enc['email'], $enc['email_hash'], $enc['phone'], $data['gender']]);
                $userId = (int)$pdo->lastInsertId();
                $avatarFile = avatar_store($photo, $userId);
                $pdo->prepare('UPDATE users SET avatar = ? WHERE id = ?')->execute([$avatarFile, $userId]);
                $pdo->commit();
                $success = true;
                $data = array_map(fn() => '', $data);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                avatar_delete($avatarFile);
                error_log((string)$e);
                $errors[] = ($e instanceof PDOException && $e->getCode() === '23000')
                    ? 'Login nebo e-mail je již obsazen.'
                    : 'Registraci se nepodařilo dokončit. Zkuste to prosím znovu.';
            }
        }
    }
}
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="cs">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Registrace | Knihovna</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
<?php include __DIR__ . '/includes/navbar.php'; ?>
<main>
<div class="container">
<div class="card auth-card">
    <h1 class="page-title">Registrace nového čtenáře</h1>

    <?php if ($errors): ?>
        <div class="alert alert-error" role="alert">
            <?php foreach ($errors as $err): ?><div><?= $e($err) ?></div><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="alert alert-success" role="status">
            Registrace byla úspěšná! <a href="login.php"><strong>Přejít na přihlášení</strong></a>
        </div>
    <?php endif; ?>

    <!-- novalidate: chyby zobrazuje vlastní JS validace (js/validation.js) s českými hláškami -->
    <form method="POST" enctype="multipart/form-data" class="js-validate" novalidate>
        <?= csrf_field() ?>
        <div class="form-row">
            <div class="form-group">
                <label for="first_name">Jméno *</label>
                <input class="form-control" type="text" id="first_name" name="first_name" value="<?= $e($data['first_name']) ?>"
                       maxlength="50" autocomplete="given-name" data-rule="name" required>
            </div>
            <div class="form-group">
                <label for="last_name">Příjmení *</label>
                <input class="form-control" type="text" id="last_name" name="last_name" value="<?= $e($data['last_name']) ?>"
                       maxlength="50" autocomplete="family-name" data-rule="name" required>
            </div>
        </div>

        <div class="form-group">
            <label for="email">E-mail *</label>
            <input class="form-control" type="email" id="email" name="email" value="<?= $e($data['email']) ?>"
                   maxlength="100" autocomplete="email" placeholder="jan.novak@example.cz" data-rule="email" required>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="phone">Telefon *</label>
                <input class="form-control" type="tel" id="phone" name="phone" value="<?= $e($data['phone']) ?>"
                       maxlength="20" autocomplete="tel" placeholder="+420123456789" pattern="\+?[0-9 \-]{9,20}" data-rule="phone" required>
            </div>
            <div class="form-group">
                <label for="gender">Pohlaví *</label>
                <select class="form-control" id="gender" name="gender" required>
                    <?= gender_options($data['gender']) ?>
                </select>
            </div>
        </div>

        <div class="form-group">
            <label for="avatar">Profilová fotografie *</label>
            <input class="form-control" type="file" id="avatar" name="avatar" required data-rule="photo" data-preview="avatar-preview"
                   accept=".jpg,.jpeg,.png,.gif,.bmp,.tif,.tiff,.webp,image/jpeg,image/png,image/gif,image/bmp,image/tiff,image/webp">
            <small class="form-hint">JPEG, PNG, GIF, BMP, TIFF nebo WebP, max. 10 MB, min. 100 × 100 px. Uloží se jako JPEG o šířce 800 px.</small>
            <img id="avatar-preview" class="photo-preview" alt="Náhled fotografie" hidden>
        </div>

        <div class="form-group">
            <label for="login">Login (uživatelské jméno) *</label>
            <input class="form-control" type="text" id="login" name="login" value="<?= $e($data['login']) ?>"
                   minlength="3" maxlength="50" autocomplete="username" data-rule="login" required>
            <small class="form-hint">3–50 znaků: písmena bez diakritiky, číslice, _ . -</small>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="password">Heslo *</label>
                <input class="form-control" type="password" id="password" name="password"
                       minlength="8" maxlength="72" autocomplete="new-password" data-rule="password" required>
                <small class="form-hint">Min. 8 znaků, písmeno i číslice.</small>
            </div>
            <div class="form-group">
                <label for="password_confirm">Heslo znovu *</label>
                <input class="form-control" type="password" id="password_confirm" name="password_confirm"
                       autocomplete="new-password" data-rule="confirm" required>
            </div>
        </div>

        <button type="submit" class="btn btn-primary btn-block">Zaregistrovat se</button>
    </form>

    <p style="text-align:center;margin-top:15px">Již máte účet? <a href="login.php"><strong>Přihlaste se</strong></a></p>
</div>
</div>
</main>
<script src="js/validation.js"></script>
</body>
</html>
