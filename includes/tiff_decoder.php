<?php
/**
 * Jednoduchý dekodér formátu TIFF v čistém PHP.
 *
 * Důvod: knihovna GD (dostupná v XAMPP) TIFF neumí načíst a rozšíření Imagick
 * v XAMPP standardně není. Pokud je Imagick k dispozici, použije se přednostně
 * (viz includes/image_upload.php).
 *
 * Podporováno (pokrývá běžné TIFF soubory z grafických editorů a skenerů):
 *   - little-endian (II) i big-endian (MM), první obrázek (IFD) v souboru,
 *   - 8 bitů na kanál; šedotónové (0/1), RGB (2) a paletové (3) obrázky, alfa kanál,
 *   - komprese: žádná (1), LZW (5), Deflate (8, 32946), PackBits (32773),
 *   - horizontální prediktor (Predictor = 2), uložení po pásech (strips).
 * Nepodporováno: dlaždice (tiles), 16bitové kanály, CMYK, JPEG uvnitř TIFF.
 *
 * Specifikace: Adobe TIFF Revision 6.0 (https://www.itu.int/itudoc/itu-t/com16/tiff-fx/docs/tiff6.pdf).
 * Kód je napsán týmem podle specifikace, nebyl převzat z cizích zdrojů.
 */

/**
 * Načte TIFF soubor a vrátí obrázek GD.
 * @throws RuntimeException pokud soubor nelze dekódovat
 */
function tiff_load(string $path, int $maxPixels = 25_000_000): GdImage {
    $d = file_get_contents($path);
    if ($d === false || strlen($d) < 8) throw new RuntimeException('Soubor TIFF nelze přečíst.');

    // --- Hlavička: pořadí bajtů + "magické číslo" 42 + offset prvního IFD ---
    $bo = substr($d, 0, 2);
    if ($bo !== 'II' && $bo !== 'MM') throw new RuntimeException('Neplatný soubor TIFF.');
    $le = $bo === 'II';
    $u16 = fn(int $o): int => unpack($le ? 'v' : 'n', substr($d, $o, 2))[1];
    $u32 = fn(int $o): int => unpack($le ? 'V' : 'N', substr($d, $o, 4))[1];
    if ($u16(2) !== 42) throw new RuntimeException('Nepodporovaná varianta TIFF (např. BigTIFF).');
    $ifd = $u32(4);
    if ($ifd + 2 > strlen($d)) throw new RuntimeException('Poškozený soubor TIFF.');

    // --- Čtení položek IFD (tag, typ, počet, hodnota/offset) ---
    $typeSize = [1 => 1, 2 => 1, 3 => 2, 4 => 4, 5 => 8, 6 => 1, 7 => 1, 8 => 2, 9 => 4, 10 => 8, 11 => 4, 12 => 8];
    $tags = [];
    $n = $u16($ifd);
    for ($i = 0; $i < $n; $i++) {
        $e = $ifd + 2 + $i * 12;
        if ($e + 12 > strlen($d)) break;
        $tag = $u16($e); $type = $u16($e + 2); $count = $u32($e + 4);
        $size = ($typeSize[$type] ?? 1) * $count;
        $off = $size <= 4 ? $e + 8 : $u32($e + 8); // malé hodnoty jsou přímo v položce
        if (!in_array($type, [3, 4], true)) { $tags[$tag] = null; continue; } // potřebujeme jen SHORT/LONG
        $vals = [];
        for ($k = 0; $k < min($count, 1_000_000); $k++) {
            $vals[] = $type === 3 ? $u16($off + $k * 2) : $u32($off + $k * 4);
        }
        $tags[$tag] = $vals;
    }

    $get = fn(int $t, $def = null) => isset($tags[$t][0]) ? $tags[$t][0] : $def;
    $w = (int)$get(256, 0); $h = (int)$get(257, 0);
    $bits = $tags[258] ?? [1];
    $comp = (int)$get(259, 1);
    $photo = (int)$get(262, -1);
    $spp = (int)$get(277, 1);
    $planar = (int)$get(284, 1);
    $pred = (int)$get(317, 1);
    $offsets = $tags[273] ?? null;
    $counts = $tags[279] ?? null;

    if ($w < 1 || $h < 1 || $w * $h > $maxPixels) throw new RuntimeException('Nepodporované rozlišení obrázku TIFF.');
    if (isset($tags[322])) throw new RuntimeException('TIFF s dlaždicemi (tiles) není podporován.');
    if (!$offsets || !$counts || count($offsets) !== count($counts)) throw new RuntimeException('Poškozený soubor TIFF (chybí data).');
    foreach ($bits as $b) if ((int)$b !== 8) throw new RuntimeException('Podporovány jsou pouze TIFF s 8 bity na kanál.');
    if ($planar !== 1 && $spp > 1) throw new RuntimeException('Nepodporované uspořádání kanálů TIFF.');
    if (!in_array($photo, [0, 1, 2, 3], true)) throw new RuntimeException('Nepodporovaný barevný model TIFF (např. CMYK).');
    if (!in_array($comp, [1, 5, 8, 32946, 32773], true)) throw new RuntimeException('Nepodporovaná komprese TIFF.');

    // --- Dekomprese všech pásů do jednoho bufferu ---
    $raw = '';
    $rowsPerStrip = (int)$get(278, $h);
    $rowBytes = $w * $spp;
    foreach ($offsets as $i => $off) {
        $chunk = substr($d, $off, $counts[$i]);
        $strip = match ($comp) {
            1 => $chunk,
            5 => tiff_lzw_decode($chunk),
            8, 32946 => (string)@gzuncompress($chunk),
            32773 => tiff_packbits_decode($chunk),
        };
        // Horizontální prediktor: každý bajt je rozdíl oproti stejnému kanálu předchozího pixelu.
        if ($pred === 2) {
            $rows = intdiv(strlen($strip), $rowBytes);
            for ($r = 0; $r < $rows; $r++) {
                $base = $r * $rowBytes;
                for ($x = $spp; $x < $rowBytes; $x++) {
                    $strip[$base + $x] = chr((ord($strip[$base + $x]) + ord($strip[$base + $x - $spp])) & 0xFF);
                }
            }
        }
        $raw .= substr($strip, 0, $rowsPerStrip * $rowBytes);
    }
    $need = $rowBytes * $h;
    if (strlen($raw) < $need) $raw = str_pad($raw, $need, "\0");

    // --- Paleta barev (ColorMap: 3 × 256 hodnot 0–65535) ---
    $map = $tags[320] ?? null;
    if ($photo === 3 && (!$map || count($map) < 768)) throw new RuntimeException('Paletový TIFF bez palety barev.');

    // --- Převod na 24bitový BMP v paměti a načtení přes GD (rychlejší než imagesetpixel) ---
    $pad = (4 - ($w * 3) % 4) % 4;
    $pixels = '';
    for ($y = $h - 1; $y >= 0; $y--) {          // BMP ukládá řádky odspodu
        $row = '';
        $p = $y * $rowBytes;
        for ($x = 0; $x < $w; $x++, $p += $spp) {
            $a = 255;
            if ($photo === 2) {                  // RGB (+ případně alfa)
                $r = ord($raw[$p]); $g = ord($raw[$p + 1]); $b = ord($raw[$p + 2]);
                if ($spp >= 4) $a = ord($raw[$p + 3]);
            } elseif ($photo === 3) {            // paleta
                $idx = ord($raw[$p]);
                $r = $map[$idx] >> 8; $g = $map[256 + $idx] >> 8; $b = $map[512 + $idx] >> 8;
            } else {                             // odstíny šedi
                $r = $g = $b = $photo === 0 ? 255 - ord($raw[$p]) : ord($raw[$p]);
                if ($spp >= 2) $a = ord($raw[$p + 1]);
            }
            if ($a < 255) {                      // průhlednost složíme na bílé pozadí
                $r = intdiv($r * $a + 255 * (255 - $a), 255);
                $g = intdiv($g * $a + 255 * (255 - $a), 255);
                $b = intdiv($b * $a + 255 * (255 - $a), 255);
            }
            $row .= chr($b) . chr($g) . chr($r);
        }
        $pixels .= $row . str_repeat("\0", $pad);
    }
    $bmp = 'BM' . pack('V', 54 + strlen($pixels)) . "\0\0\0\0" . pack('V', 54)
         . pack('VVVvvVVVVVV', 40, $w, $h, 1, 24, 0, strlen($pixels), 2835, 2835, 0, 0)
         . $pixels;
    $img = @imagecreatefromstring($bmp);
    if (!$img) throw new RuntimeException('Obrázek TIFF se nepodařilo převést.');
    return $img;
}

/** Dekomprese LZW dle TIFF 6.0 (kódy 9–12 bitů, MSB first, kód 256 = clear, 257 = konec). */
function tiff_lzw_decode(string $in): string {
    $out = '';
    $len = strlen($in);
    $pos = 0; $buf = 0; $bufBits = 0;
    $codeLen = 9; $next = 258; $prev = null;
    $dict = [];
    for ($i = 0; $i < 256; $i++) $dict[$i] = chr($i);
    $base = $dict;

    while (true) {
        while ($bufBits < $codeLen) {
            if ($pos >= $len) return $out;
            $buf = (($buf << 8) | ord($in[$pos++])) & 0xFFFFFF;
            $bufBits += 8;
        }
        $code = ($buf >> ($bufBits - $codeLen)) & ((1 << $codeLen) - 1);
        $bufBits -= $codeLen;

        if ($code === 257) break;                // konec dat
        if ($code === 256) {                     // reset slovníku
            $dict = $base; $next = 258; $codeLen = 9; $prev = null;
            continue;
        }
        if ($prev === null) {
            $entry = $dict[$code] ?? '';
            $out .= $entry; $prev = $entry;
            continue;
        }
        if (isset($dict[$code])) $entry = $dict[$code];
        elseif ($code === $next) $entry = $prev . $prev[0];
        else throw new RuntimeException('Poškozená LZW data v TIFF.');

        $out .= $entry;
        $dict[$next++] = $prev . $entry[0];
        $prev = $entry;
        // "Early change": šířka kódu roste o jedno slovo dříve (libtiff kompatibilní).
        if ($next >= (1 << $codeLen) - 1 && $codeLen < 12) $codeLen++;
    }
    return $out;
}

/** Dekomprese PackBits (jednoduché RLE od Apple). */
function tiff_packbits_decode(string $in): string {
    $out = '';
    $len = strlen($in);
    for ($i = 0; $i < $len;) {
        $n = ord($in[$i++]);
        if ($n > 127) $n -= 256;                 // znaménkový bajt
        if ($n >= 0) { $out .= substr($in, $i, $n + 1); $i += $n + 1; }
        elseif ($n !== -128) { $out .= str_repeat($in[$i] ?? "\0", 1 - $n); $i++; }
    }
    return $out;
}
