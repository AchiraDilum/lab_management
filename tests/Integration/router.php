<?php

// Router for PHP's built-in web server, used only by the integration tests (TestApp starts it).
// It points the app at the throwaway test database, then runs the requested page from public/.
// config/db.php keeps a DB_NAME that is already defined, so nothing in the app changes for tests.

$test_db = getenv('LAB_TEST_DB');
if (!$test_db) {
    http_response_code(500);
    exit('LAB_TEST_DB is not set. Start this server through the integration tests.');
}
define('DB_NAME', $test_db);

// Keep test sessions apart from the ones Apache writes.
$sessions = sys_get_temp_dir() . '/lab-management-test-sessions';
if (!is_dir($sessions)) {
    mkdir($sessions, 0700, true);
}
ini_set('session.save_path', $sessions);

$public = realpath(__DIR__ . '/../../public');
$path   = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$file   = realpath($public . ($path === '/' ? '/index.php' : $path));

if ($file === false || !str_starts_with($file, $public . DIRECTORY_SEPARATOR) || !str_ends_with($file, '.php')) {
    http_response_code(404);
    exit;
}

chdir(dirname($file));
require $file;
