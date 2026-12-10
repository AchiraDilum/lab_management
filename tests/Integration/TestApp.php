<?php

// Runs the app for the integration tests:
// - a throwaway database, lab_management_test, rebuilt from database/schema.sql and seed.sql before
//   every test and dropped at the end of the run;
// - PHP's built-in web server on 127.0.0.1, with router.php pointing the app at that database.
// The real lab_management database and the XAMPP Apache setup are never touched.
// Needs XAMPP's MySQL running. LAB_TEST_PORT and LAB_MYSQL_BIN override the defaults below.
final class TestApp
{
    public const DB = 'lab_management_test';

    // Every seeded account gets this password for the run. It's random, so nothing secret is stored.
    public static string $password = '';

    private static $server  = null;
    private static int $port = 0;
    private static string $hash = '';
    private static ?PDO $pdo = null;

    public static function start(): void
    {
        if (self::$server !== null) {
            return;
        }
        register_shutdown_function([self::class, 'stop']);

        self::$password = bin2hex(random_bytes(8));
        self::$hash     = password_hash(self::$password, PASSWORD_DEFAULT);
        self::$port     = (int)(getenv('LAB_TEST_PORT') ?: 8765);

        // Fails early, with MySQL's own message, if MySQL isn't running.
        self::resetDatabase();

        if ($socket = @fsockopen('127.0.0.1', self::$port)) {
            fclose($socket);
            throw new RuntimeException('Port ' . self::$port . ' is already in use. Set LAB_TEST_PORT to a free port.');
        }

        $log = sys_get_temp_dir() . '/lab-management-test-server.log';
        file_put_contents($log, '');
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, '-t', PROJECT_ROOT . '/public', __DIR__ . '/router.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            PROJECT_ROOT . '/public',
            ['LAB_TEST_DB' => self::DB] + getenv()
        );

        for ($try = 0; $try < 50; $try++) {
            if ($socket = @fsockopen('127.0.0.1', self::$port)) {
                fclose($socket);
                return;
            }
            usleep(100_000);
        }
        throw new RuntimeException("The test web server didn't start. Its output is in {$log}.");
    }

    public static function stop(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
        self::$pdo = null;
        self::mysql('DROP DATABASE IF EXISTS `' . self::DB . '`;');
    }

    // Rebuilds the test database exactly as README.md tells people to create the real one, then gives
    // every seeded account the run's password and clears the seeded admin's must_change_password.
    public static function resetDatabase(): void
    {
        self::$pdo = null;

        $sql = file_get_contents(PROJECT_ROOT . '/database/schema.sql') . "\n"
             . file_get_contents(PROJECT_ROOT . '/database/seed.sql');
        $sql = 'DROP DATABASE IF EXISTS `' . self::DB . "`;\n"
             . str_replace('`lab_management`', '`' . self::DB . '`', $sql);

        // Refuse to run anything that names another database.
        preg_match_all('/`(lab_management\w*)`/', $sql, $names);
        if (array_unique($names[1]) !== [self::DB]) {
            throw new RuntimeException('The test SQL names a database other than ' . self::DB . '.');
        }

        self::mysql($sql);
        self::db()->prepare('UPDATE users SET password_hash = ?, must_change_password = 0')->execute([self::$hash]);
    }

    public static function db(): PDO
    {
        return self::$pdo ??= new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . self::DB . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    public static function url(string $path): string
    {
        return 'http://127.0.0.1:' . self::$port . '/' . ltrim($path, '/');
    }

    private static function mysql(string $sql): void
    {
        $bin     = getenv('LAB_MYSQL_BIN') ?: '/Applications/XAMPP/xamppfiles/bin/mysql';
        $process = proc_open(
            [$bin, '--host=' . DB_HOST, '--user=' . DB_USER],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['MYSQL_PWD' => DB_PASS] + getenv()
        );
        if (!is_resource($process)) {
            throw new RuntimeException("Couldn't run {$bin}.");
        }
        fwrite($pipes[0], $sql);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('mysql failed: ' . trim($error));
        }
    }
}
