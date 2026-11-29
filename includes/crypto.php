<?php
/**
 * Šifrování citlivých údajů (GDPR) – e-mail, telefon, předmět a text zpráv.
 *
 * Algoritmus: AES-256-GCM (autentizované šifrování, knihovna OpenSSL).
 * Formát uložené hodnoty: "enc:v1:" + base64( nonce[12 B] | tag[16 B] | šifrový text ).
 *
 * Hlavní klíč (32 náhodných bajtů zapsaných jako 64 hex znaků) se hledá:
 *   1) v proměnné prostředí APP_MESSAGE_KEY (doporučeno na produkčním serveru),
 *   2) v souboru config/app_key.php (vygeneruje se automaticky při prvním použití,
 *      je v .gitignore – NIKDY ho necommitujte; bez něj nelze data dešifrovat).
 */

const CRYPTO_PREFIX = 'enc:v1:';

/** Vrátí 32bajtový hlavní klíč aplikace. */
function app_master_key(): string {
    static $key = null;
    if ($key !== null) return $key;

    $hex = getenv('APP_MESSAGE_KEY');
    if (!is_string($hex) || $hex === '') {
        $file = __DIR__ . '/../config/app_key.php';
        if (!is_file($file)) {
            // První spuštění: vygenerujeme kryptograficky bezpečný náhodný klíč.
            $content = "<?php\n// Tajný šifrovací klíč aplikace – NESDÍLET, NECOMMITOVAT, NEMAZAT (data by nešla dešifrovat).\nreturn '"
                . bin2hex(random_bytes(32)) . "';\n";
            if (file_put_contents($file, $content, LOCK_EX) === false) {
                throw new RuntimeException('Nelze vytvořit soubor se šifrovacím klíčem config/app_key.php.');
            }
        }
        $hex = require $file;
    }
    if (!is_string($hex) || !preg_match('/^[a-f0-9]{64}$/iD', $hex)) {
        throw new RuntimeException('Šifrovací klíč aplikace je neplatný (očekáváno 64 hex znaků).');
    }
    return $key = hex2bin($hex);
}

/** Zašifruje text pomocí AES-256-GCM. */
function encrypt_value(string $plaintext): string {
    $nonce = random_bytes(12); // unikátní nonce pro každou zprávu
    $tag = '';
    $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', app_master_key(), OPENSSL_RAW_DATA, $nonce, $tag);
    if ($ciphertext === false) throw new RuntimeException('Šifrování selhalo.');
    return CRYPTO_PREFIX . base64_encode($nonce . $tag . $ciphertext);
}

/** Dešifruje hodnotu; starší nešifrované hodnoty (bez prefixu) vrátí beze změny. */
function decrypt_value(?string $stored): string {
    if ($stored === null) return '';
    if (!str_starts_with($stored, CRYPTO_PREFIX)) return $stored;
    $data = base64_decode(substr($stored, strlen(CRYPTO_PREFIX)), true);
    if ($data === false || strlen($data) < 28) throw new RuntimeException('Poškozená šifrovaná data.');
    $plaintext = openssl_decrypt(substr($data, 28), 'aes-256-gcm', app_master_key(), OPENSSL_RAW_DATA, substr($data, 0, 12), substr($data, 12, 16));
    if ($plaintext === false) throw new RuntimeException('Dešifrování selhalo (špatný klíč nebo poškozená data).');
    return $plaintext;
}

/**
 * "Slepý index" e-mailu: HMAC-SHA256 z normalizovaného e-mailu.
 * Šifrovaný text je pokaždé jiný (náhodný nonce), proto pro kontrolu
 * unikátnosti e-mailu ukládáme do DB tento deterministický otisk.
 */
function email_index(string $email): string {
    $indexKey = hash_hmac('sha256', 'email-index', app_master_key(), true); // odvozený podklíč
    return hash_hmac('sha256', mb_strtolower(trim($email), 'UTF-8'), $indexKey);
}
