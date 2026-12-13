# Knihovní informační systém – manuál

Webová aplikace knihovny: registrace a přihlášení čtenářů, správa profilu s fotografií,
katalog a rezervace knih, interní zprávy mezi uživateli a administrace uživatelů.

**Technologie:** PHP 8.1+ (PDO, OpenSSL, GD, fileinfo), MySQL/MariaDB, HTML5, CSS3, JavaScript (bez knihoven).

---

## 1. Instalace (XAMPP, Windows)

1. Nainstalujte **XAMPP** s komponentami *Apache*, *MySQL*, *PHP* a *phpMyAdmin*.
2. V `C:\xampp\php\php.ini` (příp. `E:\xampp\...`) odkomentujte řádek `extension=gd`
   (je nutné pro zpracování fotografií) a v **XAMPP Control Panel** spusťte **Apache** a **MySQL**.
3. Zpřístupněte projekt Apachi – buď ho zkopírujte do `xampp\htdocs\EASYPEASE`,
   nebo vytvořte odkaz (příkazová řádka):
   ```
   mklink /J C:\xampp\htdocs\EASYPEASE C:\cesta\k\projektu\EASYPEASE
   ```
4. Spusťte instalaci databáze – jednou z možností:
   - v prohlížeči: <http://localhost/EASYPEASE/tools/setup.php>
   - nebo v příkazové řádce ve složce projektu: `C:\xampp\php\php.exe tools\setup.php`

   Skript vytvoří databázi `library_system`, tabulky, ukázkové knihy a **výchozího administrátora**.
   Lze ho spustit opakovaně – existující data nesmaže (starší databázi převede na šifrovanou podobu).
5. Otevřete aplikaci: <http://localhost/EASYPEASE/>

Připojení k DB se nastavuje v `config/db.php` (výchozí XAMPP: uživatel `root`, bez hesla).

### Výchozí administrátor

| Login   | Heslo      |
|---------|------------|
| `admin` | `Admin123` |

> Heslo po prvním přihlášení změňte v sekci **Profil → Upravit osobní údaje**.

### Šifrovací klíč

Při prvním spuštění se automaticky vygeneruje soubor `config/app_key.php` s náhodným 256bitovým klíčem.
Tímto klíčem jsou šifrovány e-maily, telefony a zprávy. **Soubor nesdílejte, necommitujte (je v `.gitignore`)
a nemažte** – bez něj nelze data dešifrovat. Na produkčním serveru lze klíč místo souboru zadat
proměnnou prostředí `APP_MESSAGE_KEY` (64 hex znaků).

---

## 2. Uživatelská příručka

### Registrace
Menu **Registrace**. Vyplňte všechny údaje: jméno, příjmení, e-mail, telefon, pohlaví,
profilovou fotografii, login a heslo (2×). Chybně vyplněná pole se zvýrazní červeně
s vysvětlením už při psaní; formulář nelze odeslat, dokud není vše v pořádku.

| Pole | Pravidlo |
|------|----------|
| Jméno, příjmení | pouze písmena (i s diakritikou), mezera, `-`, `'`; max. 50 znaků |
| E-mail | platný formát, unikátní v systému |
| Telefon | 9–15 číslic, volitelně `+` na začátku (mezery a pomlčky jsou povoleny) |
| Login | 3–50 znaků: písmena bez diakritiky, číslice, `_ . -`; unikátní |
| Heslo | 8–72 znaků, alespoň jedno písmeno a jedna číslice |
| Fotografie | JPEG, PNG, GIF, BMP, TIFF nebo WebP; max. 10 MB; 100–8000 px na stranu; poměr stran max. 1:4 |

Fotografie se na serveru převede na **JPEG (kvalita 90) o šířce 800 px** a proporcionální výšce (800 × XXX).
Soubor v jiném formátu nebo s nevyhovujícím rozlišením je odmítnut.

### Přihlášení a odhlášení
Menu **Přihlášení**. Po přihlášení se zobrazí **profil** s osobními údaji a rolí v systému.
Po **20 minutách nečinnosti** je uživatel automaticky odhlášen. Odhlášení: menu **Odhlásit**.

### Profil
Úprava vlastních údajů, změna hesla (nepovinné) a nahrání nové fotografie.
Každý uživatel může upravovat **pouze sám sebe**.

### Zprávy
Menu **Zprávy**:
- **Přijaté zprávy** – nepřečtené jsou zvýrazněné,
- **Odeslané zprávy** – složka odeslané pošty,
- **+ Nová zpráva** – výběr příjemce, předmět a text.

Při nové příchozí zprávě se v menu zobrazí **počet nepřečtených zpráv** a na stránkách
se objeví **žlutá notifikace** s odkazem do přijatých zpráv.

### Knihy a rezervace
Menu **Knihy** – vyhledávání a filtrování katalogu, detail knihy, rezervace (po přihlášení).
Menu **Moje rezervace** – přehled a zrušení rezervací.

### Administrace (pouze role admin)
- **Dashboard** – statistiky a poslední registrace/rezervace,
- **Uživatelé** – seznam všech uživatelů → **Detail / Upravit**: změna libovolných údajů
  (jméno, příjmení, e-mail, telefon, pohlaví, heslo, fotografie) a **přidělení/odebrání role admin**.
  Poslednímu administrátorovi roli odebrat nelze,
- **Administrace knih** – přidání, úprava a mazání knih.

---

## 3. Bezpečnost

| Hrozba / požadavek | Řešení |
|---|---|
| Hesla | `password_hash()` (bcrypt), ověření `password_verify()` |
| Citlivé údaje (GDPR) | e-mail, telefon, předmět i text zpráv šifrovány **AES-256-GCM** (OpenSSL, náhodný nonce, autentizační tag) – `includes/crypto.php` |
| Unikátnost šifrovaného e-mailu | „slepý index“ `email_hash` = HMAC-SHA256 (odvozený klíč) s indexem UNIQUE |
| SQL injection | výhradně připravené dotazy PDO (`prepare` + `execute`), `ATTR_EMULATE_PREPARES = false` |
| XSS | veškerý výstup přes `htmlspecialchars()` |
| CSRF | token v relaci u všech formulářů, porovnání `hash_equals()` |
| Session hijacking | vazba relace na User-Agent, cookie `HttpOnly` + `SameSite=Lax` (+ `Secure` na HTTPS), `session.use_strict_mode`, `session.use_only_cookies`, obměna ID relace každých 5 minut |
| Session fixation | `session_regenerate_id(true)` po přihlášení |
| Neaktivita | automatické odhlášení po 20 minutách (`includes/auth_check.php`) |
| Nahrávání souborů | typ zjišťován z obsahu (`finfo`), kontrola rozlišení před dekódováním, nový název generuje server, obrázek je vždy překódován; ve složce `uploads/` je zakázáno spouštění skriptů |
| Přístup k interním souborům | `.htaccess` blokuje `config/`, `includes/`, `database/` a výpis složek |
| Validace vstupů | na klientu (`js/validation.js`) i na serveru (`includes/user_service.php`, `filter_var`, regulární výrazy) |

---

## 4. Struktura projektu

```
index.php              přesměrování do katalogu
register.php           registrace
login.php / logout.php přihlášení / odhlášení
profile.php            profil uživatele
books.php, book.php    katalog a detail knihy
reservations.php       rezervace
messages/              interní zprávy (inbox, sent, new, detail)
admin/                 administrace (dashboard, uživatelé, knihy)
includes/
  auth_check.php       relace, timeout, ochrana proti hijackingu, CSRF
  crypto.php           šifrování AES-256-GCM, slepý index e-mailu
  user_service.php     validace a uložení údajů uživatele
  image_upload.php     zpracování fotografie (JPEG 800 × XXX, kvalita 90)
  tiff_decoder.php     dekodér TIFF (GD formát TIFF nepodporuje)
  navbar.php           navigace + notifikace nových zpráv
js/validation.js       klientská validace formulářů
css/                   styly (responzivní – mobil / tablet / desktop)
database/              SQL schéma a ukázková data
tools/setup.php        instalace a migrace databáze
```

---

## 5. Zdroje

Kód byl napsán týmem. Při vývoji byla použita oficiální dokumentace:

- PHP Manual – PDO, `password_hash`, `openssl_encrypt`, GD, `finfo`, session: <https://www.php.net/manual/>
- OWASP Cheat Sheet Series – Session Management, CSRF Prevention, File Upload, Password Storage:
  <https://cheatsheetseries.owasp.org/>
- Adobe TIFF Revision 6.0 (formát TIFF, komprese LZW a PackBits – podle ní je napsán `includes/tiff_decoder.php`)
- MDN Web Docs – HTML formuláře a Constraint Validation: <https://developer.mozilla.org/>
