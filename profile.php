<?php
/**
 * Profil přihlášeného uživatele.
 * Zobrazuje osobní údaje, roli v systému a odkaz na interní zprávy.
 * Uživatel může upravit POUZE své údaje – ID se bere výhradně ze session, nikdy z formuláře.
 */
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/includes/user_service.php';
require_once __DIR__ . '/includes/image_upload.php';

require_login();

$userId  = (int)$_SESSION['user_id'];
$errors  = [];
$success = '';

/** Načte uživatele z DB a dešifruje citlivé údaje. */
function load_user(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    return $row ? user_decrypt($row) : null;
}

$user = load_user($pdo, $userId);
if (!$user) {               // účet mezitím smazán
    header('Location: logout.php');
    exit();
}
$form = $user;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!csrf_valid()) {
        $errors[] = 'Platnost formuláře vypršela, odešlete ho prosím znovu.';

    // 1) Úprava osobních údajů (případně i hesla)
    } elseif ($action === 'update_profile') {
        [$data, $errors] = user_validate($_POST, false, false);
        if (!$errors && user_email_taken($pdo, $data['email'], $userId)) {
            $errors[] = 'Tento e-mail již používá jiný uživatel.';
        }
        if (!$errors) {
            user_update($pdo, $userId, $data);
            $_SESSION['first_name'] = $data['first_name'];
            $success = 'Údaje byly úspěšně uloženy.';
            $user = $form = load_user($pdo, $userId);
        } else {
            $form = array_merge($user, $data); // ponechat, co uživatel napsal
        }

    // 2) Nová profilová fotografie (JPEG 800 × XXX, kvalita 90)
    } elseif ($action === 'upload_avatar') {
        try {
            $file = avatar_store(avatar_prepare($_FILES['avatar'] ?? []), $userId, $user['avatar']);
            $pdo->prepare('UPDATE users SET avatar = ? WHERE id = ?')->execute([$file, $userId]);
            [$w, $h] = getimagesize(AVATAR_DIR . $file);
            $success = "Fotografie byla nahrána (JPEG {$w} × {$h} px, kvalita " . AVATAR_QUALITY . ').';
            $user = $form = load_user($pdo, $userId);
        } catch (InvalidArgumentException $ex) {
            $errors[] = $ex->getMessage();
        } catch (Throwable $ex) {
            error_log((string)$ex);
            $errors[] = 'Fotografii se nepodařilo uložit.';
        }
    }
}

$avatar = avatar_url($user['avatar']);
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="cs">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Můj profil | Knihovna</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
<?php include __DIR__ . '/includes/navbar.php'; ?>
<main>
<div class="container">
    <h1 class="page-title">Můj profil</h1>

    <?php if ($errors): ?>
        <div class="alert alert-error" role="alert">
            <?php foreach ($errors as $err): ?><div><?= $e($err) ?></div><?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php if ($success): ?><div class="alert alert-success" role="status"><?= $e($success) ?></div><?php endif; ?>

    <!-- Osobní údaje a role -->
    <section class="card">
        <div class="profile-head">
            <?php if ($avatar): ?>
                <img src="<?= $e($avatar) ?>" alt="Profilová fotografie" class="avatar">
            <?php else: ?>
                <div class="avatar-placeholder" aria-hidden="true">👤</div>
            <?php endif; ?>
            <div>
                <h2><?= $e($user['first_name'] . ' ' . $user['last_name']) ?></h2>
                <p>Role v systému:
                    <span class="badge <?= $user['role'] === 'admin' ? 'badge-admin' : 'badge-user' ?>">
                        <?= $user['role'] === 'admin' ? 'Administrátor' : 'Uživatel' ?>
                    </span>
                </p>
                <p style="margin-top:10px">
                    <a class="btn btn-primary btn-small" href="messages/inbox.php">✉ Zprávy</a>
                    <a class="btn btn-secondary btn-small" href="messages/new.php">Napsat zprávu</a>
                </p>
            </div>
        </div>
        <hr style="margin:20px 0;border:0;border-top:1px solid #e5e7eb">
        <dl class="info-list">
            <dt>Login</dt><dd><?= $e($user['login']) ?></dd>
            <dt>Jméno a příjmení</dt><dd><?= $e($user['first_name'] . ' ' . $user['last_name']) ?></dd>
            <dt>E-mail</dt><dd><?= $e($user['email']) ?></dd>
            <dt>Telefon</dt><dd><?= $e($user['phone']) ?></dd>
            <dt>Pohlaví</dt><dd><?= $e(USER_GENDERS[$user['gender']] ?? $user['gender']) ?></dd>
            <dt>Registrován</dt><dd><?= $e(date('d. m. Y H:i', strtotime($user['created_at']))) ?></dd>
        </dl>
    </section>

    <!-- Změna fotografie -->
    <section class="card form-container">
        <h2>Změnit profilovou fotografii</h2>
        <form method="POST" enctype="multipart/form-data" class="js-validate" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="upload_avatar">
            <div class="form-group">
                <label for="avatar">Nová fotografie</label>
                <input class="form-control" type="file" id="avatar" name="avatar" required data-rule="photo" data-preview="avatar-preview"
                       accept=".jpg,.jpeg,.png,.gif,.bmp,.tif,.tiff,.webp,image/jpeg,image/png,image/gif,image/bmp,image/tiff,image/webp">
                <small class="form-hint">JPEG, PNG, GIF, BMP, TIFF nebo WebP, max. 10 MB. Uloží se jako JPEG 800 px na šířku.</small>
                <img id="avatar-preview" class="photo-preview" alt="Náhled fotografie" hidden>
            </div>
            <button type="submit" class="btn btn-primary">Nahrát fotografii</button>
        </form>
    </section>

    <!-- Úprava osobních údajů -->
    <section class="card form-container">
        <h2>Upravit osobní údaje</h2>
        <form method="POST" class="js-validate" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="update_profile">
            <div class="form-row">
                <div class="form-group">
                    <label for="first_name">Jméno *</label>
                    <input class="form-control" type="text" id="first_name" name="first_name" value="<?= $e($form['first_name']) ?>" maxlength="50" data-rule="name" required>
                </div>
                <div class="form-group">
                    <label for="last_name">Příjmení *</label>
                    <input class="form-control" type="text" id="last_name" name="last_name" value="<?= $e($form['last_name']) ?>" maxlength="50" data-rule="name" required>
                </div>
            </div>
            <div class="form-group">
                <label for="email">E-mail *</label>
                <input class="form-control" type="email" id="email" name="email" value="<?= $e($form['email']) ?>" maxlength="100" data-rule="email" required>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label for="phone">Telefon *</label>
                    <input class="form-control" type="tel" id="phone" name="phone" value="<?= $e($form['phone']) ?>" maxlength="20" data-rule="phone" required>
                </div>
                <div class="form-group">
                    <label for="gender">Pohlaví *</label>
                    <select class="form-control" id="gender" name="gender" required><?= gender_options($form['gender']) ?></select>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label for="password">Nové heslo</label>
                    <input class="form-control" type="password" id="password" name="password" maxlength="72" autocomplete="new-password" data-rule="password" placeholder="Ponechte prázdné = beze změny">
                </div>
                <div class="form-group">
                    <label for="password_confirm">Nové heslo znovu</label>
                    <input class="form-control" type="password" id="password_confirm" name="password_confirm" autocomplete="new-password" data-rule="confirm">
                </div>
            </div>
            <button type="submit" class="btn btn-primary">Uložit změny</button>
        </form>
    </section>

    <p><a class="btn btn-danger" href="logout.php">Odhlásit se</a></p>
</div>
</main>
<script src="js/validation.js"></script>
</body>
</html>
