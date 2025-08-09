<?php
// config/database.php - Versão Railway
class Database {
    private $host;
    private $db_name;
    private $username;
    private $password;
    private $port;
    public $conn;

    public function __construct() {
        // Usar DATABASE_URL do Railway se disponível
        if (isset($_ENV['DATABASE_URL'])) {
            $this->parseDatabaseUrl($_ENV['DATABASE_URL']);
        } else {
            // Fallback para configuração local
            $this->host = 'localhost';
            $this->db_name = 'escola_fileserver';
            $this->username = 'root';
            $this->password = '';
            $this->port = 3306;
        }
    }

    private function parseDatabaseUrl($url) {
        $parsed = parse_url($url);
        $this->host = $parsed['host'];
        $this->port = $parsed['port'] ?? 3306;
        $this->username = $parsed['user'];
        $this->password = $parsed['pass'];
        $this->db_name = ltrim($parsed['path'], '/');
    }

    public function getConnection() {
        $this->conn = null;
        try {
            $dsn = "mysql:host=" . $this->host . ";port=" . $this->port . ";dbname=" . $this->db_name;
            $this->conn = new PDO($dsn, $this->username, $this->password);
            $this->conn->exec("set names utf8");
            $this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch(PDOException $exception) {
            echo "Connection error: " . $exception->getMessage();
        }
        return $this->conn;
    }
}
?>