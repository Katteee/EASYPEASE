CREATE DATABASE IF NOT EXISTS library_system CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE library_system;

-- 1. Tabulka uživatelů
--    password   – hash bcrypt (password_hash)
--    email      – šifrováno AES-256-GCM ("enc:v1:..."), proto nemůže být UNIQUE
--    email_hash – HMAC-SHA256 normalizovaného e-mailu ("slepý index") – zajišťuje unikátnost e-mailu
--    phone      – šifrováno AES-256-GCM
--    avatar     – název souboru v uploads/avatars/ (JPEG 800 × XXX, kvalita 90)
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    login VARCHAR(50) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    first_name VARCHAR(50) NOT NULL,
    last_name VARCHAR(50) NOT NULL,
    email VARCHAR(255) NOT NULL,
    email_hash CHAR(64) NOT NULL UNIQUE,
    phone VARCHAR(255) NOT NULL,
    gender ENUM('male', 'female', 'other') NOT NULL,
    avatar VARCHAR(255) NULL DEFAULT NULL,
    role ENUM('user', 'admin') NOT NULL DEFAULT 'user',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- 2. Tabulka knih
--    isbn, genre, year_published jsou nepovinné (NULL = neuvedeno); UNIQUE u isbn povoluje více hodnot NULL
CREATE TABLE IF NOT EXISTS books (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    author VARCHAR(150) NOT NULL,
    isbn VARCHAR(20) NULL UNIQUE,
    genre VARCHAR(50) NULL,
    year_published INT NULL,
    description TEXT,
    total_copies INT NOT NULL DEFAULT 1,
    available_copies INT NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- 3. Tabulka rezervací
CREATE TABLE IF NOT EXISTS reservations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    book_id INT NOT NULL,
    status ENUM('active', 'cancelled', 'completed') DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (book_id) REFERENCES books(id) ON DELETE RESTRICT
);

-- 4. Tabulka zpráv (předmět i text jsou šifrované AES-256-GCM)
CREATE TABLE IF NOT EXISTS messages (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sender_id INT NOT NULL,
    receiver_id INT NOT NULL,
    subject TEXT NOT NULL,
    body TEXT NOT NULL,
    is_read TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (receiver_id) REFERENCES users(id) ON DELETE CASCADE
);

-- Výchozího administrátora NELZE vložit přímo v SQL, protože jeho e-mail a telefon
-- musí být zašifrovány klíčem aplikace. Vytvoří ho instalační skript:
--   E:\xampp\php\php.exe tools\setup.php      (nebo http://localhost/EASYPEASE/tools/setup.php)
