<?php
// Šifrování zpráv – tenká vrstva nad společným modulem includes/crypto.php (AES-256-GCM).
require_once __DIR__ . '/crypto.php';

function message_encrypt(string $plaintext): string { return encrypt_value($plaintext); }
function message_decrypt(string $stored): string { return decrypt_value($stored); }
