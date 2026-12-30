<?php
/** Database Wrapper (Singleton) */

class DB {
    private static $instance = null;
    private $pdo;

    /** The collation every table in database.sql is declared with. */
    private const CONNECTION_CHARSET   = 'utf8mb4';
    private const CONNECTION_COLLATION = 'utf8mb4_unicode_ci';

    private function __construct() {
        require_once __DIR__ . '/app_log.php';
        $config = require __DIR__ . '/config.php';
        
        $dsn = "mysql:host=" . $config['db']['host'] . ";dbname=" . $config['db']['name'] . ";charset=" . self::CONNECTION_CHARSET;
        
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // Fail hard on SQL errors
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false, // Strictly use real prepared statements
            // PHP runs in UTC (see init.php).
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+00:00', NAMES "
                . self::CONNECTION_CHARSET . " COLLATE " . self::CONNECTION_COLLATION,
            // Deliberately NOT persistent.
        ];

        try {
            $this->pdo = new PDO($dsn, $config['db']['user'], $config['db']['password'], $options);
        } catch (PDOException $e) {
            // Prevent leaking credentials in error logs
            app_log("Database Connection Error: " . $e->getMessage());

            // A plain die here used to return HTTP 200 with no cache headers.
            if (!headers_sent()) {
                http_response_code(503);
                header('Retry-After: 60');
                header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
                header('Pragma: no-cache');
                header('X-Robots-Tag: noindex');
            }

            die("A database error occurred. Please try again later.");
        }
    }

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new DB();
        }
        return self::$instance;
    }

    /** A fresh connection, for a request that waited on other servers long enough for MySQL to drop the first. */
    public static function reconnect(): PDO {
        self::$instance = new DB();
        return self::$instance->pdo;
    }

    public function getConnection() {
        return $this->pdo;
    }
}
