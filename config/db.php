<?php

    // Machine-specific credentials go in config/db.local.php (git-ignored), which can define()
    // any of DB_HOST, DB_NAME, DB_USER or DB_PASS. Anything it leaves out uses the XAMPP default below.
    if (is_file(__DIR__ . '/db.local.php')) {
        require __DIR__ . '/db.local.php';
    }

    defined('DB_HOST') || define('DB_HOST', 'localhost');
    defined('DB_NAME') || define('DB_NAME', 'lab_management');
    defined('DB_USER') || define('DB_USER', 'root');
    defined('DB_PASS') || define('DB_PASS', '');
    const DB_CHARSET = 'utf8mb4';

    const APP_TIMEZONE = 'Asia/Colombo';
    date_default_timezone_set(APP_TIMEZONE);

    function open_db_connection() {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '" . date('P') . "'",
        ];

        try {
            return new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            error_log("Database connection failed: " . $e->getMessage());
            die("A required service is unavailable.");
        }
    }

    function close_db_connection(&$pdo) {
        $pdo = null;
    }
