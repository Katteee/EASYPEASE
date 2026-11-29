<?php
/**
 * Společná logika pro údaje uživatele – používá ji registrace, profil i administrace,
 * aby pravidla validace a šifrování byla na jednom místě.
 *
 * Uložení v DB (GDPR):
 *   password  – hash bcrypt (password_hash, nelze zpětně získat),
 *   email     – šifrováno AES-256-GCM + email_hash (HMAC-SHA256) pro kontrolu unikátnosti,
 *   phone     – šifrováno AES-256-GCM,
 *   login, jméno, příjmení, pohlaví – v čitelné podobě (potřebné pro výpisy a vyhledávání příjemců).
 */
require_once __DIR__ . '/crypto.php';

const USER_GENDERS = ['male' => 'Muž', 'female' => 'Žena', 'other' => 'Jiné'];

// Regulární výrazy – stejné vzory používá i frontend (js/validation.js).
const RE_LOGIN = '/^[A-Za-z0-9_.\-]{3,50}$/D';           // písmena bez diakritiky, číslice, _ . -
const RE_NAME  = '/^[\p{L}][\p{L}\' \-]{0,49}$/uD';       // písmena vč. diakritiky, mezera, apostrof, pomlčka
const RE_PHONE = '/^\+?[0-9]{9,15}$/D';                   // např. +420123456789 (mezery/pomlčky se odstraní)
const PASSWORD_MIN = 8;

/**
 * Validuje osobní údaje z formuláře.
 * @param array $in     data z $_POST
 * @param bool  $withLogin  ověřovat i login (jen při registraci)
 * @param bool  $passwordRequired heslo povinné (registrace) / volitelné (změna v profilu)
 * @return array{0: array, 1: string[]} [očištěná data, chyby]
 */
function user_validate(array $in, bool $withLogin, bool $passwordRequired): array {
    $s = fn(string $k): string => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
    $data = [
        'first_name' => $s('first_name'),
        'last_name'  => $s('last_name'),
        'email'      => mb_strtolower($s('email'), 'UTF-8'),
        'phone'      => preg_replace('/[\s\-()]/', '', $s('phone')), // normalizace: jen číslice a „+“
        'gender'     => $s('gender'),
        'password'   => is_string($in['password'] ?? null) ? $in['password'] : '',
    ];
    $errors = [];

    if ($withLogin) {
        $data['login'] = $s('login');
        if (!preg_match(RE_LOGIN, $data['login'])) {
            $errors[] = 'Login musí mít 3–50 znaků a obsahovat jen písmena bez diakritiky, číslice, _ . -';
        }
    }
    if (!preg_match(RE_NAME, $data['first_name'])) $errors[] = 'Zadejte platné jméno (pouze písmena, max. 50 znaků).';
    if (!preg_match(RE_NAME, $data['last_name']))  $errors[] = 'Zadejte platné příjmení (pouze písmena, max. 50 znaků).';
    if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL) || strlen($data['email']) > 100) {
        $errors[] = 'Zadejte platný e-mail (např. jan.novak@example.cz).';
    }
    if (!preg_match(RE_PHONE, $data['phone'])) {
        $errors[] = 'Zadejte platné telefonní číslo – 9 až 15 číslic, volitelně s „+“ (např. +420123456789).';
    }
    if (!isset(USER_GENDERS[$data['gender']])) $errors[] = 'Vyberte pohlaví.';

    $pw = $data['password'];
    if ($passwordRequired || $pw !== '') {
        if (strlen($pw) < PASSWORD_MIN || strlen($pw) > 72 || !preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) {
            $errors[] = 'Heslo musí mít ' . PASSWORD_MIN . '–72 znaků a obsahovat alespoň jedno písmeno a jednu číslici.';
        } elseif (($in['password_confirm'] ?? null) !== $pw) {
            $errors[] = 'Hesla se neshodují.';
        }
    }
    return [$data, $errors];
}

/** Je e-mail už použit jiným uživatelem? (porovnání přes slepý index, e-mail je v DB šifrovaný) */
function user_email_taken(PDO $pdo, string $email, int $exceptId = 0): bool {
    $st = $pdo->prepare('SELECT 1 FROM users WHERE email_hash = ? AND id <> ?');
    $st->execute([email_index($email), $exceptId]);
    return (bool)$st->fetchColumn();
}

/** Je login obsazen? */
function user_login_taken(PDO $pdo, string $login): bool {
    $st = $pdo->prepare('SELECT 1 FROM users WHERE login = ?');
    $st->execute([$login]);
    return (bool)$st->fetchColumn();
}

/** Připraví sloupce citlivých údajů pro zápis do DB (šifrování + index). */
function user_encrypted_columns(array $data): array {
    return [
        'email'      => encrypt_value($data['email']),
        'email_hash' => email_index($data['email']),
        'phone'      => encrypt_value($data['phone']),
    ];
}

/** Dešifruje citlivé údaje v řádku z DB (pro zobrazení). */
function user_decrypt(array $row): array {
    foreach (['email', 'phone'] as $col) {
        if (array_key_exists($col, $row)) $row[$col] = decrypt_value($row[$col]);
    }
    return $row;
}

/**
 * Uloží změny osobních údajů existujícího uživatele (profil i administrace).
 * Heslo se mění jen tehdy, když bylo vyplněno.
 */
function user_update(PDO $pdo, int $id, array $data): void {
    $enc = user_encrypted_columns($data);
    $sql = 'UPDATE users SET first_name = ?, last_name = ?, email = ?, email_hash = ?, phone = ?, gender = ?';
    $params = [$data['first_name'], $data['last_name'], $enc['email'], $enc['email_hash'], $enc['phone'], $data['gender']];
    if ($data['password'] !== '') {
        $sql .= ', password = ?';
        $params[] = password_hash($data['password'], PASSWORD_DEFAULT);
    }
    $params[] = $id;
    $pdo->prepare($sql . ' WHERE id = ?')->execute($params);
}

/** Výběr pohlaví pro formulář. */
function gender_options(string $selected): string {
    $html = '<option value="">-- Vyberte --</option>';
    foreach (USER_GENDERS as $val => $label) {
        $html .= '<option value="' . $val . '"' . ($val === $selected ? ' selected' : '') . '>' . $label . '</option>';
    }
    return $html;
}
