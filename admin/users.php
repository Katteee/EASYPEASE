<?php
/**
 * Administrace: seznam všech uživatelů (přístup jen pro roli admin).
 * E-mail a telefon jsou v DB šifrované – pro zobrazení se dešifrují.
 */
require_once __DIR__ . '/../includes/admin_guard.php';
require_once __DIR__ . '/../includes/user_service.php';
require_once __DIR__ . '/../includes/image_upload.php';

$users = array_map('user_decrypt', $pdo->query(
    'SELECT id, login, first_name, last_name, email, phone, avatar, role, created_at FROM users ORDER BY id DESC'
)->fetchAll());
?>
<!doctype html>
<html lang="cs">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Správa uživatelů | Knihovna</title>
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
<?php include __DIR__ . '/../includes/navbar.php'; ?>
<main>
<div class="container">
    <h1 class="page-title">Správa uživatelů</h1>
    <div class="card">
        <div class="table-wrapper">
            <table class="table">
                <thead>
                <tr><th>ID</th><th>Foto</th><th>Jméno</th><th>Login</th><th>E-mail</th><th>Telefon</th><th>Role</th><th>Akce</th></tr>
                </thead>
                <tbody>
                <?php foreach ($users as $u): $img = avatar_url($u['avatar']); ?>
                    <tr>
                        <td><?= (int)$u['id'] ?></td>
                        <td><?php if ($img): ?><img class="avatar-small" src="../<?= admin_h($img) ?>" alt=""><?php else: ?>👤<?php endif; ?></td>
                        <td><?= admin_h($u['first_name'] . ' ' . $u['last_name']) ?></td>
                        <td><?= admin_h($u['login']) ?></td>
                        <td><?= admin_h($u['email']) ?></td>
                        <td><?= admin_h($u['phone']) ?></td>
                        <td><span class="badge <?= $u['role'] === 'admin' ? 'badge-admin' : 'badge-user' ?>"><?= admin_h($u['role']) ?></span></td>
                        <td><a class="btn btn-primary btn-small" href="user_detail.php?id=<?= (int)$u['id'] ?>">Detail / Upravit</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</main>
</body>
</html>
