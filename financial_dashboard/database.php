<?php
class Database {
    private $host = "localhost";
    private $db_name = "financial_dashboard";
    private $username = "root";
    private $password = "";
    private ?PDO $conn = null;

    public function getConnection(): PDO {
        if ($this->conn instanceof PDO) {
            return $this->conn;
        }
        
        $dsn = "mysql:host={$this->host};dbname={$this->db_name};charset=utf8mb4";
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        
        try {
            $this->conn = new PDO($dsn, $this->username, $this->password, $options);
            return $this->conn;
        } catch (PDOException $e) {
            // Log error details (in production, use a proper logging system)
            error_log("Database connection failed: " . $e->getMessage());
            
            // Throw a generic exception for security
            throw new RuntimeException("Database connection failed. Please try again later.");
        }
    }
    
    // Helper method to check if table exists
    public function tableExists($tableName): bool {
        try {
            $result = $this->conn->query("SELECT 1 FROM $tableName LIMIT 1");
            return $result !== false;
        } catch (PDOException $e) {
            return false;
        }
    }
}