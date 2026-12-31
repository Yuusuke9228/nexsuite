<?php

require_once __DIR__ . '/SqlScriptRunner.php';

class MigrationManager
{
    private $connection;
    private $isPdo = false;

    public function __construct($connection)
    {
        $this->connection = $connection;
        $this->isPdo = $connection instanceof PDO;
    }

    public function applyPending()
    {
        $this->ensureSchema();
        $this->bootstrapLegacyBaseline();

        foreach ($this->discoverMigrations() as $migration) {
            if ($this->hasMigration($migration['version'])) {
                continue;
            }

            $this->beginTransaction();
            try {
                SqlScriptRunner::executeFile($this->resolvePdo(), $migration['path']);
                $this->runStatement("
                    INSERT INTO schema_migrations (version, migration_name, checksum)
                    VALUES (?, ?, ?)
                ", [
                    $migration['version'],
                    $migration['name'],
                    sha1_file($migration['path']) ?: ''
                ]);
                if ($this->inTransaction()) {
                    $this->commit();
                }
            } catch (Exception $e) {
                if ($this->inTransaction()) {
                    $this->rollBack();
                }
                throw $e;
            }
        }
    }

    private function ensureSchema()
    {
        $this->exec("
            CREATE TABLE IF NOT EXISTS schema_migrations (
                id INT AUTO_INCREMENT PRIMARY KEY,
                version VARCHAR(64) NOT NULL UNIQUE,
                migration_name VARCHAR(255) NOT NULL,
                checksum CHAR(40) NOT NULL DEFAULT '',
                applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )
        ");
    }

    private function bootstrapLegacyBaseline()
    {
        $count = intval($this->queryValue("SELECT COUNT(*) FROM schema_migrations"));
        if ($count > 0) {
            return;
        }

        foreach (['users', 'projects', 'departments'] as $table) {
            if (!$this->tableExists($table)) {
                return;
            }
        }

        $this->runStatement("
            INSERT INTO schema_migrations (version, migration_name, checksum)
            VALUES (?, ?, ?)
        ", [
            '00000000_000000_legacy_baseline',
            'Legacy baseline before schema migrations',
            ''
        ]);
    }

    private function discoverMigrations()
    {
        $dir = dirname(__DIR__) . '/sql/migrations';
        if (!is_dir($dir)) {
            return [];
        }

        $paths = glob($dir . '/*.sql');
        if (!$paths) {
            return [];
        }

        sort($paths, SORT_STRING);
        $items = [];
        foreach ($paths as $path) {
            $name = basename($path);
            $items[] = [
                'version' => preg_replace('/\.sql$/', '', $name),
                'name' => $name,
                'path' => $path
            ];
        }

        return $items;
    }

    private function hasMigration($version)
    {
        return (bool) $this->fetchValue("SELECT id FROM schema_migrations WHERE version = ? LIMIT 1", [$version]);
    }

    private function tableExists($tableName)
    {
        return (bool) $this->fetchValue("
            SELECT TABLE_NAME
            FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
            LIMIT 1
        ", [$tableName]);
    }

    private function beginTransaction()
    {
        if ($this->isPdo) {
            return $this->connection->beginTransaction();
        }
        return $this->connection->beginTransaction();
    }

    private function commit()
    {
        if ($this->isPdo) {
            return $this->connection->commit();
        }
        return $this->connection->commit();
    }

    private function rollBack()
    {
        if ($this->isPdo) {
            return $this->connection->rollBack();
        }
        return $this->connection->rollback();
    }

    private function inTransaction()
    {
        if ($this->isPdo) {
            return $this->connection->inTransaction();
        }
        return true;
    }

    private function exec($sql)
    {
        if ($this->isPdo) {
            return $this->connection->exec($sql);
        }
        return $this->connection->query($sql);
    }

    private function runStatement($sql, $params = [])
    {
        if ($this->isPdo) {
            $stmt = $this->connection->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        }
        return $this->connection->query($sql, $params);
    }

    private function queryValue($sql)
    {
        if ($this->isPdo) {
            return $this->connection->query($sql)->fetchColumn();
        }
        $row = $this->connection->fetchRow($sql);
        return $row ? array_shift($row) : null;
    }

    private function fetchValue($sql, $params = [])
    {
        if ($this->isPdo) {
            $stmt = $this->connection->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchColumn();
        }
        $stmt = $this->connection->query($sql, $params);
        return $stmt ? $stmt->fetchColumn() : null;
    }

    private function resolvePdo()
    {
        if ($this->isPdo) {
            return $this->connection;
        }
        throw new Exception('PDO接続が必要です。Installer 以外では PDO で初期化してください。');
    }
}
