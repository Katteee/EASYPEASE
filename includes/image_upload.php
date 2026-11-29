<?php
/**
 * Zpracování profilové fotografie.
 *
 * Požadavky zadání:
 *  - přijímané formáty: JPEG, PNG, GIF, BMP, TIFF (+ WebP); jiný formát je odmítnut,
 *  - výsledek se uloží jako JPEG v kvalitě 90,
 *  - jednotné proporcionální rozlišení 800 × XXX px (šířka vždy 800, výška dle poměru stran),
 *  - obrázek s nevyhovujícím rozlišením (příliš malý / extrémně velký) je odmítnut.
 */
require_once __DIR__ . '/tiff_decoder.php';

const AVATAR_WIDTH       = 800;               // cílová šířka v px
const AVATAR_QUALITY     = 90;                // kvalita JPEG
const AVATAR_MAX_BYTES   = 10 * 1024 * 1024;  // max. velikost souboru 10 MB
const AVATAR_MIN_SIDE    = 100;               // min. šířka i výška zdrojového obrázku
const AVATAR_MAX_SIDE    = 8000;              // max. šířka i výška zdrojového obrázku
const AVATAR_MAX_RATIO   = 4;                 // max. poměr stran (zabrání „nudlím“ 800×10 px)
const AVATAR_DIR         = __DIR__ . '/../uploads/avatars/';

/** Povolené MIME typy (zjištěné z obsahu souboru, ne z přípony) => název formátu. */
const AVATAR_MIMES = [
    'image/jpeg' => 'JPEG', 'image/png' => 'PNG', 'image/gif' => 'GIF',
    'image/bmp' => 'BMP', 'image/x-bmp' => 'BMP', 'image/x-ms-bmp' => 'BMP',
    'image/tiff' => 'TIFF', 'image/webp' => 'WebP',
];

/**
 * Ověří nahraný soubor a vrátí obrázek GD již zmenšený na 800 × XXX px.
 * @param array $file položka z $_FILES
 * @throws InvalidArgumentException s českou chybovou hláškou pro uživatele
 */
function avatar_prepare(array $file): GdImage {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        throw new InvalidArgumentException('Vyberte profilovou fotografii.');
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        throw new InvalidArgumentException('Fotografie je příliš velká (maximum 10 MB).');
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Fotografii se nepodařilo nahrát.');
    }
    if ($file['size'] > AVATAR_MAX_BYTES) {
        throw new InvalidArgumentException('Fotografie je příliš velká (maximum 10 MB).');
    }
    if (!extension_loaded('gd')) {
        throw new RuntimeException('Na serveru chybí PHP rozšíření GD (povolte extension=gd v php.ini).');
    }

    // Typ souboru určujeme z jeho obsahu (finfo), protože přípona i MIME od prohlížeče se dají podvrhnout.
    $tmp  = $file['tmp_name'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    if (!isset(AVATAR_MIMES[$mime])) {
        throw new InvalidArgumentException('Nepodporovaný formát obrázku. Povoleny jsou JPEG, PNG, GIF, BMP, TIFF a WebP.');
    }

    // Kontrola rozlišení ještě před dekódováním (ochrana proti „dekompresním bombám“).
    $info = @getimagesize($tmp);
    if ($info === false) throw new InvalidArgumentException('Soubor není platný obrázek.');
    [$w, $h] = $info;
    if ($w < AVATAR_MIN_SIDE || $h < AVATAR_MIN_SIDE) {
        throw new InvalidArgumentException('Rozlišení fotografie je příliš malé (minimum ' . AVATAR_MIN_SIDE . ' × ' . AVATAR_MIN_SIDE . ' px).');
    }
    if ($w > AVATAR_MAX_SIDE || $h > AVATAR_MAX_SIDE) {
        throw new InvalidArgumentException('Rozlišení fotografie je příliš velké (maximum ' . AVATAR_MAX_SIDE . ' px na stranu).');
    }
    if (max($w, $h) / min($w, $h) > AVATAR_MAX_RATIO) {
        throw new InvalidArgumentException('Nevhodný poměr stran fotografie (maximálně 1:' . AVATAR_MAX_RATIO . ').');
    }

    // Načtení zdrojového obrázku podle formátu.
    try {
        $src = match (AVATAR_MIMES[$mime]) {
            'JPEG' => @imagecreatefromjpeg($tmp),
            'PNG'  => @imagecreatefrompng($tmp),
            'GIF'  => @imagecreatefromgif($tmp),
            'BMP'  => @imagecreatefrombmp($tmp),
            'WebP' => @imagecreatefromwebp($tmp),
            'TIFF' => avatar_load_tiff($tmp),
        };
    } catch (RuntimeException $e) {
        throw new InvalidArgumentException($e->getMessage());
    }
    if (!$src) throw new InvalidArgumentException('Obrázek se nepodařilo zpracovat (poškozený soubor?).');

    // Fotografie z mobilů mají orientaci v EXIF – otočíme je správně.
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($tmp);
        $angle = [3 => 180, 6 => -90, 8 => 90][$exif['Orientation'] ?? 1] ?? 0;
        if ($angle) $src = imagerotate($src, $angle, 0);
    }

    // Proporcionální změna velikosti na šířku 800 px (800 × XXX).
    $srcW = imagesx($src);
    $srcH = imagesy($src);
    $dstW = AVATAR_WIDTH;
    $dstH = max(1, (int)round($srcH * $dstW / $srcW));
    $dst  = imagecreatetruecolor($dstW, $dstH);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // průhlednost → bílé pozadí (JPEG nemá alfa kanál)
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);
    imagedestroy($src);
    return $dst;
}

/** TIFF: přednostně Imagick (pokud je nainstalován), jinak vlastní dekodér. */
function avatar_load_tiff(string $path): GdImage {
    if (class_exists('Imagick')) {
        $im = new Imagick($path);
        $im->setIteratorIndex(0);
        $im->setImageFormat('png');
        $gd = imagecreatefromstring($im->getImageBlob());
        if ($gd) return $gd;
    }
    return tiff_load($path);
}

/**
 * Uloží připravený obrázek jako JPEG (kvalita 90) a vrátí název souboru.
 * Starou fotografii uživatele smaže.
 */
function avatar_store(GdImage $img, int $userId, ?string $oldFile = null): string {
    if (!is_dir(AVATAR_DIR) && !mkdir(AVATAR_DIR, 0755, true)) {
        throw new RuntimeException('Nelze vytvořit adresář pro fotografie.');
    }
    // Název generuje server (ne uživatel) – nelze tak podstrčit cestu ani spustitelný soubor.
    $name = 'avatar_' . $userId . '_' . bin2hex(random_bytes(8)) . '.jpg';
    if (!imagejpeg($img, AVATAR_DIR . $name, AVATAR_QUALITY)) {
        throw new RuntimeException('Fotografii se nepodařilo uložit.');
    }
    imagedestroy($img);
    avatar_delete($oldFile);
    return $name;
}

/** Smaže soubor fotografie (pouze náš vlastní formát názvu – ochrana proti path traversal). */
function avatar_delete(?string $file): void {
    if ($file && preg_match('/^avatar_\d+_[a-f0-9]+\.jpg$/D', $file) && is_file(AVATAR_DIR . $file)) {
        @unlink(AVATAR_DIR . $file);
    }
}

/** Relativní URL fotografie vůči kořeni aplikace, nebo null, pokud uživatel fotku nemá. */
function avatar_url(?string $file): ?string {
    if ($file && preg_match('/^avatar_\d+_[a-z0-9]+\.jpg$/D', $file) && is_file(AVATAR_DIR . $file)) {
        return 'uploads/avatars/' . $file;
    }
    return null;
}
