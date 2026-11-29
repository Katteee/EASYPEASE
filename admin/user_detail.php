<?php
/**
 * Administrace: detail a úprava libovolného uživatele.
 * Admin může měnit všechny údaje (jméno, příjmení, e-mail, telefon, pohlaví, fotografii, heslo)
 * a přidělit/odebrat roli admina. Posledního administrátora nelze degradovat.
 */
require_once __DIR__ . '/../includes/admin_guard.php';
require_once __DIR__ . '/../includes/user_service.php';
require_once __DIR__ . '/../includes/image_upload.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) { http_response_code(400); exit('Neplatné ID.'); }

/** Načte uživatele a dešifruje e-mail a telefon. */
function admin_load_user(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT id, login, first_name, last_name, email, phone, gender, avatar, role, created_at FROM users WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    return $row ? user_decrypt($row) : null;
}

$u = admin_load_user($pdo, $id);
if (!$u) { http_response_code(404); exit('Uživatel nenalezen.'); }
$form = $u;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    admin_check_csrf();
    $action = $_POST['action'] ?? '';

    // 1) Úprava údajů a role
    if ($action === 'update') {
        [$data, $errors] = user_validate($_POST, false, false);
        $role = (string)($_POST['role'] ?? '');
        if (!in_array($role, ['user', 'admin'], true)) $errors[] = 'Neplatná role.';
        if (!$errors && user_email_taken($pdo, $data['email'], $id)) $errors[] = 'Tento e-mail již používá jiný uživatel.';

        if (!$errors) {
            try {
                $pdo->beginTransaction();
                // Zamkneme řádek, aby dva admini současně neodebrali roli poslednímu adminovi.
                $lock = $pdo->prepare('SELECT role FROM users WHERE id = ? FOR UPDATE');
                $lock->execute([$id]);
                $oldRole = $lock->fetchColumn();
                if ($oldRole === false) throw new RuntimeException('Uživatel neexistuje.');
                if ($oldRole === 'admin' && $role === 'user'
                    && (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() <= 1) {
                    throw new RuntimeException('Nelze odebrat roli poslednímu administrátorovi.');
                }
                user_update($pdo, $id, $data);
                $pdo->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $id]);
                $pdo->commit();

                // Admin si sám odebral roli → do administrace už nemá přístup.
                if ($id === (int)$_SESSION['user_id'] && $role !== 'admin') {
                    $_SESSION['role'] = 'user';
                    header('Location: ../profile.php', true, 303); exit;
                }
                header('Location: user_detail.php?id=' . $id . '&saved=1', true, 303); exit;
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log((string)$ex);
                // Vlastní hlášky (RuntimeException) zobrazíme, technické chyby DB ne.
                $errors[] = ($ex instanceof RuntimeException && !$ex instanceof PDOException) ? $ex->getMessage() : 'Údaje nelze uložit.';
            }
        }
        $form = array_merge($u, $data ?? [], ['role' => $role]);

    // 2) Nová fotografie uživatele
    } elseif ($action === 'avatar') {
        try {
            $file = avatar_store(avatar_prepare($_FILES['avatar'] ?? []), $id, $u['avatar']);
            $pdo->prepare('UPDATE users SET avatar = ? WHERE id = ?')->execute([$file, $id]);
            header('Location: user_detail.php?id=' . $id . '&saved=1', true, 303); exit;
        } catch (InvalidArgumentException $ex) {
            $errors[] = $ex->getMessage();
        } catch (Throwable $ex) {
            error_log((string)$ex);
            $errors[] = 'Fotografii se nepodařilo uložit.';
        }
    }
}
$avatar = avatar_url($u['avatar']);
?>
<!doctype html>
<html lang="cs">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Detail uživatele | Knihovna</title>
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
<?php include __DIR__ . '/../includes/navbar.php'; ?>
<main>
<div class="container">
    <h1 class="page-title">Uživatel #<?= (int)$u['id'] ?> – <?= admin_h($u['login']) ?></h1>

    <?php if ($errors): ?>
        <div class="alert alert-error" role="alert"><?php foreach ($errors as $err): ?><div><?= admin_h($err) ?></div><?php endforeach; ?></div>
    <?php endif; ?>
    <?php if (isset($_GET['saved'])): ?><div class="alert alert-success" role="status">Změny byly uloženy.</div><?php endif; ?>

    <section class="card">
        <div class="profile-head">
            <?php if ($avatar): ?>
                <img src="../<?= admin_h($avatar) ?>" alt="Fotografie uživatele" class="avatar">
            <?php else: ?>
                <div class="avatar-placeholder" aria-hidden="true">👤</div>
            <?php endif; ?>
            <div>
                <p><strong>Login:</strong> <?= admin_h($u['login']) ?></p>
                <p><strong>Registrace:</strong> <?= admin_h(date('d. m. Y H:i', strtotime($u['created_at']))) ?></p>
                <p><strong>Role:</strong> <span class="badge <?= $u['role'] === 'admin' ? 'badge-admin' : 'badge-user' ?>"><?= admin_h($u['role']) ?></span></p>
            </div>
        </div>
        <form method="post" enctype="multipart/form-data" class="js-validate" novalidate style="margin-top:20px">
            <input type="hidden" name="csrf" value="<?= admin_h(admin_csrf()) ?>">
            <input type="hidden" name="action" value="avatar">
            <div class="form-group">
                <label for="avatar">Nahrát novou fotografii</label>
                <input class="form-control" type="file" id="avatar" name="avatar" required data-rule="photo"
                       accept=".jpg,.jpeg,.png,.gif,.bmp,.tif,.tiff,.webp,image/jpeg,image/png,image/gif,image/bmp,image/tiff,image/webp">
            </div>
            <button class="btn btn-secondary">Nahrát fotografii</button>
        </form>
    </section>

    <section class="card form-container">
        <h2>Upravit údaje</h2>
        <form method="post" class="js-validate" novalidate>
            <input type="hidden" name="csrf" value="<?= admin_h(admin_csrf()) ?>">
            <input type="hidden" name="action" value="update">
            <div class="form-row">
                <div class="form-group">
                    <label for="first_name">Jméno *</label>
                    <input class="form-control" id="first_name" name="first_name" value="<?= admin_h($form['first_name']) ?>" maxlength="50" data-rule="name" required>
                </div>
                <div class="form-group">
                    <label for="last_name">Příjmení *</label>
                    <input class="form-control" id="last_name" name="last_name" value="<?= admin_h($form['last_name']) ?>" maxlength="50" data-rule="name" required>
                </div>
            </div>
            <div class="form-group">
                <label for="email">E-mail *</label>
                <input class="form-control" type="email" id="email" name="email" value="<?= admin_h($form['email']) ?>" maxlength="100" data-rule="email" required>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label for="phone">Telefon *</label>
                    <input class="form-control" type="tel" id="phone" name="phone" value="<?= admin_h($form['phone']) ?>" maxlength="20" data-rule="phone" required>
                </div>
                <div class="form-group">
                    <label for="gender">Pohlaví *</label>
                    <select class="form-control" id="gender" name="gender" required><?= gender_options($form['gender']) ?></select>
                </div>
            </div>
            <div class="form-group">
                <label for="role">Role</label>
                <select class="form-control" id="role" name="role">
                    <option value="user" <?= $form['role'] === 'user' ? 'selected' : '' ?>>Uživatel</option>
                    <option value="admin" <?= $form['role'] === 'admin' ? 'selected' : '' ?>>Administrátor</option>
                </select>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label for="password">Nové heslo</label>
                    <input class="form-control" type="password" id="password" name="password" maxlength="72" autocomplete="new-password" data-rule="password" placeholder="Prázdné = beze změny">
                </div>
                <div class="form-group">
                    <label for="password_confirm">Nové heslo znovu</label>
                    <input class="form-control" type="password" id="password_confirm" name="password_confirm" autocomplete="new-password" data-rule="confirm">
                </div>
            </div>
            <button class="btn btn-primary">Uložit změny</button>
            <a class="btn btn-secondary" href="users.php">Zpět na seznam</a>
        </form>
    </section>
</div>
</main>
<script src="../js/validation.js"></script>
</body>
</html>
