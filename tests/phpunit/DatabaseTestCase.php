<?php
use PHPUnit\Framework\TestCase;

/** Gives the models an empty copy of database.sql, once per test class. */
abstract class DatabaseTestCase extends TestCase
{
    protected static ?PDO $db = null;

    public static function setUpBeforeClass(): void
    {
        self::$db = null;
        $name = (string) getenv('ENGAGE_TEST_DB_NAME');
        if ($name === '') return;
        if (!preg_match('/^\w+_test$/', $name)) {
            throw new RuntimeException('ENGAGE_TEST_DB_NAME must end in "_test": the database is dropped.');
        }
        $host = getenv('ENGAGE_TEST_DB_HOST') ?: '127.0.0.1';
        $user = getenv('ENGAGE_TEST_DB_USER') ?: 'root';
        $pass = (string) getenv('ENGAGE_TEST_DB_PASSWORD');
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+00:00', NAMES utf8mb4 COLLATE utf8mb4_unicode_ci"];

        $server = new PDO("mysql:host=$host", $user, $pass, $options);
        $server->exec("DROP DATABASE IF EXISTS `$name`");
        $server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        putenv('MYSQL_PWD=' . $pass);
        passthru(sprintf('mysql --protocol=tcp -h %s -u %s %s < %s', escapeshellarg($host), escapeshellarg($user),
            escapeshellarg($name), escapeshellarg(dirname(__DIR__, 2) . '/database.sql')), $status);
        if ($status !== 0) throw new RuntimeException('Could not load database.sql');
        self::$db = new PDO("mysql:host=$host;dbname=$name;charset=utf8mb4", $user, $pass, $options);

        // Point the DB singleton at this connection, so no config.php is needed.
        $class = new ReflectionClass(DB::class);
        $instance = $class->newInstanceWithoutConstructor();
        $pdo = $class->getProperty('pdo');
        $pdo->setAccessible(true);
        $pdo->setValue($instance, self::$db);
        $singleton = $class->getProperty('instance');
        $singleton->setAccessible(true);
        $singleton->setValue(null, $instance);
    }

    protected function setUp(): void
    {
        if (!self::$db) $this->markTestSkipped('Set ENGAGE_TEST_DB_NAME to run the database tests.');
        $_SESSION = [];
        Crypto::useKeyForTests(str_repeat('k', 32));
    }

    protected function tearDown(): void
    {
        Crypto::useKeyForTests(null);
    }

    protected function value(string $sql, array $args = [])
    {
        $st = self::$db->prepare($sql);
        $st->execute($args);
        return $st->fetchColumn();
    }
}
