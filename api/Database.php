<?php
// Database.php - データベース接続とクエリ処理を行うクラス

class Database
{
    private $conn;
    private static $instance = null;

    /**
     * シングルトンパターン - 単一のデータベース接続を保証する
     */
    public static function getInstance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * コンストラクタ - データベース接続を確立
     */
    public function pdo(): PDO
    {
        return $this->conn;
    }

    private function __construct()
    {
        $host = defined('DB_HOST') ? DB_HOST : 'localhost';
        $dbName = defined('DB_NAME') ? DB_NAME : '';
        $charset = defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4';
        $port = defined('DB_PORT') ? intval(DB_PORT) : 0;
        $socket = defined('DB_SOCKET') ? trim(DB_SOCKET) : '';

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        $dsnList = [];
        if ($socket !== '') {
            $dsnList[] = "mysql:host={$host};dbname={$dbName};charset={$charset};unix_socket={$socket}";
        }

        $primaryDsn = "mysql:host={$host};dbname={$dbName};charset={$charset}";
        if ($port > 0) {
            $primaryDsn .= ";port={$port}";
        }
        $dsnList[] = $primaryDsn;
        $dsnList[] = "mysql:host={$host};dbname={$dbName};charset={$charset}";

        $lastError = null;
        foreach ([$dsnList[0]] as $dsn) {
            try {
                $this->conn = new PDO($dsn, DB_USER, DB_PASS, $options);
                return;
            } catch (PDOException $e) {
                $lastError = $e->getMessage();
            }
        }

        error_log("データベース接続Error: " . ($lastError ?: 'unknown'));
        throw new Exception('データベースへの接続に失敗しました。administratorにお問い合わせください。');
    }

    /**
     * プリペアドステートメントを使用してクエリを実行
     */
    public function query($sql, $params = [])
    {
        try {
            $stmt = $this->conn->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        } catch (PDOException $e) {
            error_log("クエリ実行Error: " . $e->getMessage() . " - SQL: " . $sql);
            return false;
        }
    }

    /**
     * 単一行を取得
     */
    public function fetchRow($sql, $params = [])
    {
        $stmt = $this->query($sql, $params);
        return $stmt ? $stmt->fetch() : false;
    }

    /**
     * 複数行を取得
     */
    public function fetchAll($sql, $params = [])
    {
        $stmt = $this->query($sql, $params);
        return $stmt ? $stmt->fetchAll() : false;
    }

    /**
     * 指定テーブルにデータを挿入
     */
    public function insert($table, $data)
    {
        foreach (array_keys($data) as $column) {
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $column)) throw new InvalidArgumentException('Invalid column');
        }
        $columns = implode(', ', array_keys($data));
        $placeholders = implode(', ', array_fill(0, count($data), '?'));
        $sql = "INSERT INTO {$table} ({$columns}) VALUES ({$placeholders})";

        $stmt = $this->query($sql, array_values($data));
        if ($stmt) {
            return $this->conn->lastInsertId();
        }
        return false;
    }

    /**
     * 指定テーブルのデータをupdate
     */
    public function update($table, $data, $where, $whereParams = [])
    {
        $setParts = [];
        $params = [];

        foreach ($data as $key => $value) {
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $key)) throw new InvalidArgumentException('Invalid column');
            $setParts[] = "{$key} = ?";
            $params[] = $value;
        }

        $setClause = implode(', ', $setParts);
        $sql = "UPDATE {$table} SET {$setClause} WHERE {$where}";

        return $this->query($sql, array_merge($params, $whereParams));
    }

    /**
     * 指定テーブルからデータをDelete
     */
    public function delete($table, $where, $params = [])
    {
        $sql = "DELETE FROM {$table} WHERE {$where}";
        return $this->query($sql, $params);
    }

    /**
     * トランザクション開始
     */
    public function beginTransaction()
    {
        return $this->conn->beginTransaction();
    }

    /**
     * トランザクションコミット
     */
    public function commit()
    {
        return $this->conn->commit();
    }

    /**
     * トランザクションロールバック
     */
    public function rollback()
    {
        return $this->conn->rollBack();
    }
}
