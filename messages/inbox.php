<?php
/**
 * Přijaté zprávy přihlášeného uživatele, nepřečtené jsou zvýrazněné.
 */
require_once __DIR__ . '/common.php';
$userId = (int)$_SESSION['user_id'];
$messages = [];
$error = '';
try {
    $stmt = $pdo->prepare('SELECT m.id, m.subject, m.is_read, m.created_at, u.first_name, u.last_name, u.login FROM messages m JOIN users u ON u.id = m.sender_id WHERE m.receiver_id = ? ORDER BY m.created_at DESC, m.id DESC');
    $stmt->execute([$userId]);
    $messages = $stmt->fetchAll();
} catch (PDOException $ex) {
    error_log((string)$ex);
    $error = 'Přijaté zprávy se nepodařilo načíst.';
}
msg_header('Přijaté zprávy', 'inbox');
if ($error): ?><div class="alert alert-error" role="alert"><?= msg_h($error) ?></div><?php endif; ?>
<div class="card"><h2>Přijaté zprávy</h2>
<?php if (!$messages && !$error): ?><p>Zatím nemáte žádné přijaté zprávy.</p><?php endif; ?>
<?php foreach ($messages as $message): ?>
<a class="message-item <?= !$message['is_read'] ? 'message-unread' : '' ?>" href="detail.php?id=<?= (int)$message['id'] ?>">
<div><strong><?= msg_h($message['first_name'] . ' ' . $message['last_name']) ?></strong>
<p><?= msg_h(msg_subject($message['subject'])) ?></p>
<span class="badge <?= $message['is_read'] ? 'badge-success' : 'badge-warning' ?>"><?= $message['is_read'] ? 'Přečteno' : 'Nepřečteno' ?></span></div>
<span class="message-date"><?= msg_h(msg_date($message['created_at'])) ?></span>
</a>
<?php endforeach; ?></div>
<?php msg_footer(); ?>
