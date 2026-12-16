<?php

class Database {
    private string $host;
    private string $port;
    private string $db_name;
    private string $username;
    private string $password;
    private string $charset = "utf8mb4";
    private string $sslCa;
    public ?PDO $conn = null;

    /**
     * Connection settings come from environment variables so the same code runs
     * against local XAMPP (defaults) or a managed MySQL over TLS (Render, Aiven, ...).
     */
    public function __construct() {
        $this->host     = getenv('DB_HOST') ?: 'localhost';
        $this->port     = getenv('DB_PORT') ?: '3306';
        $this->db_name  = getenv('DB_NAME') ?: 'portfolio_cms';
        $this->username = getenv('DB_USER') ?: 'root';
        $this->password = getenv('DB_PASS') ?: '';
        $this->sslCa    = getenv('DB_SSL_CA') ?: '';
    }

    /**
     * Establish and return PDO database connection.
     *
     * @return PDO|null
     */
    public function getConnection(): ?PDO {
        $this->conn = null;

        $dsn = sprintf(
            "mysql:host=%s;port=%s;dbname=%s;charset=%s",
            $this->host,
            $this->port,
            $this->db_name,
            $this->charset
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 5,
        ];

        if ($this->sslCa !== '') {
            if (!is_file($this->sslCa)) {
                error_log('[Database] DB_SSL_CA file not found: ' . $this->sslCa);
                throw new RuntimeException('Database TLS CA file not found.');
            }
            $options[PDO::MYSQL_ATTR_SSL_CA] = $this->sslCa;
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
        }

        try {
            $this->conn = new PDO($dsn, $this->username, $this->password, $options);
        } catch (PDOException $exception) {
            // Log details for operators, never expose credentials/host to clients.
            // Never log secret values - only presence/length so misnamed env vars are diagnosable.
            error_log(sprintf(
                '[Database] Connection failed: %s | env DB_HOST=%s DB_PORT=%s DB_NAME=%s DB_USER=%s DB_PASS=%s DB_SSL_CA=%s',
                $exception->getMessage(),
                $this->host,
                $this->port,
                $this->db_name,
                $this->username,
                $this->password === '' ? 'EMPTY' : 'set(len=' . strlen($this->password) . ')',
                $this->sslCa === '' ? 'EMPTY' : $this->sslCa
            ));
            throw $exception;
        }

        return $this->conn;
    }
}
