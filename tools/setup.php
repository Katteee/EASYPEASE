<?php
/**
 * Instalační a migrační skript databáze.
 *
 * Spuštění (XAMPP musí mít spuštěný MySQL):
 *   z příkazové řádky:  E:\xampp\php\php.exe tools\setup.php
 *   nebo v prohlížeči:  http://localhost/EASYPEASE/tools/setup.php   (povoleno jen z localhostu)
 *
 * Skript je idempotentní – lze ho spustit opakovaně bez ztráty dat. Provede:
 *   1. vytvoření databáze a tabulek (database/schema.sql),
 *   2. migraci starší struktury: šifrování e-mailů, telefonů, předmětů a textů zpráv,
 *   3. vložení ukázkových knih (database/member2_books.sql), pokud je katalog prázdný,
 *   4. vytvoření výchozího administrátora, pokud v systému žádný admin není.
 */

// Ochrana: z webu jen z lokálního počítače.
if (PHP_SAPI !== 'cli' && !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit('Instalaci lze spustit pouze lokálně.');
}
if (PHP_SAPI !== 'cli') header('Content-Type: text/plain; charset=utf-8');

define('DB_NO_CONNECT', true);
require __DIR__ . '/../config/db.php';      // načte $host, $db, $user, $pass, $options
require __DIR__ . '/../includes/user_service.php';

// Výchozí administrátor (heslo po prvním přihlášení změňte v profilu!).
const DEFAULT_ADMIN = [
    'login' => 'admin', 'password' => 'Admin123',
    'first_name' => 'Hlavní', 'last_name' => 'Administrátor',
    'email' => 'admin@knihovna.local', 'phone' => '+420000000000', 'gender' => 'other',
];

function say(string $msg): void { echo $msg, PHP_EOL; }

/** Spustí SQL soubor (příkazy oddělené středníkem na konci řádku). */
function run_sql_file(PDO $pdo, string $file): void {
    $sql = file_get_contents($file);
    foreach (preg_split('/;\s*(?:\r?\n|$)/', $sql) as $stmt) {
        $stmt = trim(preg_replace('/^\s*--.*$/m', '', $stmt));
        if ($stmt !== '') $pdo->exec($stmt);
    }
}

function column_exists(PDO $pdo, string $table, string $col): bool {
    $st = $pdo->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $st->execute([$table, $col]);
    return (bool)$st->fetchColumn();
}

function index_exists(PDO $pdo, string $table, string $index): bool {
    $st = $pdo->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    $st->execute([$table, $index]);
    return (bool)$st->fetchColumn();
}

try {
    // 1) Databáze a tabulky
    $pdo = new PDO("mysql:host=$host;charset=$charset", $user, $pass, $options);
    run_sql_file($pdo, __DIR__ . '/../database/schema.sql');
    $pdo->exec("USE `$db`");
    say('✔ Databáze a tabulky jsou připraveny.');

    // 2) Migrace starší struktury (před zavedením šifrování osobních údajů)
    if (!column_exists($pdo, 'users', 'email_hash')) {
        if (index_exists($pdo, 'users', 'email')) $pdo->exec('ALTER TABLE users DROP INDEX email');
        $pdo->exec('ALTER TABLE users
            MODIFY email VARCHAR(255) NOT NULL,
            MODIFY phone VARCHAR(255) NOT NULL,
            MODIFY avatar VARCHAR(255) NULL DEFAULT NULL,
            ADD email_hash CHAR(64) NULL AFTER email');
        $pdo->exec("UPDATE users SET avatar = NULL WHERE avatar = 'default_avatar.jpg'");
        say('✔ Tabulka users převedena na novou strukturu.');
    }
    $pdo->exec('ALTER TABLE messages MODIFY subject TEXT NOT NULL');
    // Starší databáze měly u knih ISBN, žánr a rok jako NOT NULL – ukázková data i formulář knih ale ukládají NULL.
    // (MODIFY zachová index UNIQUE u isbn; opakované spuštění nic nemění.)
    $pdo->exec('ALTER TABLE books
        MODIFY isbn VARCHAR(20) NULL,
        MODIFY genre VARCHAR(50) NULL,
        MODIFY year_published INT NULL');

    // Zašifrování dosud nešifrovaných osobních údajů
    $rows = $pdo->query("SELECT id, email, phone FROM users WHERE email NOT LIKE 'enc:v1:%' OR phone NOT LIKE 'enc:v1:%' OR email_hash IS NULL")->fetchAll();
    $upd = $pdo->prepare('UPDATE users SET email = ?, email_hash = ?, phone = ? WHERE id = ?');
    foreach ($rows as $r) {
        $email = mb_strtolower(trim(decrypt_value($r['email'])), 'UTF-8');
        $phone = decrypt_value($r['phone']);
        $upd->execute([encrypt_value($email), email_index($email), encrypt_value($phone), $r['id']]);
    }
    if ($rows) say('✔ Zašifrovány osobní údaje uživatelů: ' . count($rows));
    if (!index_exists($pdo, 'users', 'email_hash')) {
        $pdo->exec('ALTER TABLE users MODIFY email_hash CHAR(64) NOT NULL, ADD UNIQUE KEY email_hash (email_hash)');
    }

    // Zašifrování dosud nešifrovaných zpráv
    $rows = $pdo->query("SELECT id, subject, body FROM messages WHERE subject NOT LIKE 'enc:v1:%' OR body NOT LIKE 'enc:v1:%'")->fetchAll();
    $upd = $pdo->prepare('UPDATE messages SET subject = ?, body = ? WHERE id = ?');
    foreach ($rows as $r) {
        $upd->execute([encrypt_value(decrypt_value($r['subject'])), encrypt_value(decrypt_value($r['body'])), $r['id']]);
    }
    if ($rows) say('✔ Zašifrovány zprávy: ' . count($rows));

    // 3) Ukázkové knihy
    if ((int)$pdo->query('SELECT COUNT(*) FROM books')->fetchColumn() === 0) {
        run_sql_file($pdo, __DIR__ . '/../database/member2_books.sql');
        say('✔ Vloženy ukázkové knihy.');
    }

    // 4) Výchozí administrátor
    if (!(int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn()) {
        $a = DEFAULT_ADMIN;
        if (user_login_taken($pdo, $a['login'])) {
            $pdo->prepare("UPDATE users SET role = 'admin' WHERE login = ?")->execute([$a['login']]);
            say("✔ Uživatel '{$a['login']}' povýšen na administrátora.");
        } else {
            $enc = user_encrypted_columns($a);
            $pdo->prepare("INSERT INTO users (login, password, first_name, last_name, email, email_hash, phone, gender, role)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'admin')")
                ->execute([$a['login'], password_hash($a['password'], PASSWORD_DEFAULT), $a['first_name'], $a['last_name'],
                           $enc['email'], $enc['email_hash'], $enc['phone'], $a['gender']]);
            say("✔ Vytvořen výchozí administrátor – login: {$a['login']}, heslo: {$a['password']} (po přihlášení ho změňte).");
        }
    } else {
        say('• Administrátor již existuje.');
    }

    say('Hotovo. Aplikace: http://localhost/EASYPEASE/');
} catch (Throwable $e) {
    http_response_code(500);
    say('✘ Chyba instalace: ' . $e->getMessage());
    exit(1);
}
