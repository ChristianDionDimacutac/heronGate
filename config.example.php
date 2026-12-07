<?php
// Rename this file to config.php and fill in your local credentials

define('DB_HOST', '127.0.0.1');
define('DB_NAME', 'herongate');
define('DB_USER', 'root');
define('DB_PASS', '');

define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_USER', 'your-email@umak.edu.ph');
define('SMTP_PASS', 'your-16-char-app-password');
define('SMTP_PORT', 587);

function getDB() {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4";
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
    return $pdo;
}