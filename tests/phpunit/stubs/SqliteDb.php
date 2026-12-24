<?php
/** Stands in for includes/db.php with an in-memory SQLite database. */
class DB {
    private static $instance;
    private $pdo;
    private function __construct() {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }
    public static function getInstance() { return self::$instance ??= new self(); }
    public function getConnection() { return $this->pdo; }
}
