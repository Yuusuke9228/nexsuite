<?php
// AuditTrail.php - 監査ログと改ざん検知（ハッシュチェーン）

class AuditTrail
{
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
        $this->ensureTable();
    }

    private function ensureTable()
    {
        $this->db->query("
            CREATE TABLE IF NOT EXISTS audit_logs (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                actor_user_id INT NULL,
                actor_source ENUM('user', 'scim', 'system', 'anonymous') NOT NULL DEFAULT 'user',
                http_method VARCHAR(10) NOT NULL,
                resource_type VARCHAR(64) NULL,
                resource_id VARCHAR(128) NULL,
                action_name VARCHAR(128) NULL,
                request_json LONGTEXT NULL,
                response_json LONGTEXT NULL,
                status_code INT NOT NULL DEFAULT 200,
                ip_address VARCHAR(64) NULL,
                user_agent VARCHAR(255) NULL,
                prev_hash CHAR(64) NOT NULL,
                entry_hash CHAR(64) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_audit_created (created_at),
                INDEX idx_audit_actor (actor_user_id),
                INDEX idx_audit_resource (resource_type, resource_id),
                CONSTRAINT fk_audit_actor_user FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
            )
        ");
    }

    private function sortRecursive($value)
    {
        if (!is_array($value)) {
            return $value;
        }

        if (array_keys($value) !== range(0, count($value) - 1)) {
            ksort($value);
        }

        foreach ($value as $key => $child) {
            $value[$key] = $this->sortRecursive($child);
        }

        return $value;
    }

    private function encodeJson($value)
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }
            $decoded = json_decode($trimmed, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $value = $decoded;
            } else {
                return json_encode(['raw' => $trimmed], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        $sorted = $this->sortRecursive($value);
        return json_encode($sorted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function logHttpMutation($entry)
    {
        // Serialize tail read and append across PHP workers sharing this database.
        $lock = $this->db->fetchRow("SELECT GET_LOCK(CONCAT('nx-audit:', DATABASE()), 5) AS acquired");
        if ((int)($lock['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('Audit log lock unavailable.');
        }
        try {
            return $this->appendMutation($entry);
        } finally {
            $this->db->fetchRow("SELECT RELEASE_LOCK(CONCAT('nx-audit:', DATABASE()))");
        }
    }

    private function appendMutation($entry)
    {
        $requestJson = $this->encodeJson($entry['request_body'] ?? null);
        $responseJson = $this->encodeJson($entry['response_body'] ?? null);
        $actorUserId = isset($entry['actor_user_id']) && $entry['actor_user_id'] ? intval($entry['actor_user_id']) : null;
        $actorSource = $entry['actor_source'] ?? 'user';
        $httpMethod = strtoupper($entry['http_method'] ?? 'POST');
        $resourceType = $entry['resource_type'] ?? null;
        $resourceId = isset($entry['resource_id']) ? strval($entry['resource_id']) : null;
        $actionName = $entry['action_name'] ?? null;
        $statusCode = intval($entry['status_code'] ?? 200);
        $ipAddress = $entry['ip_address'] ?? null;
        $userAgent = isset($entry['user_agent']) ? substr(strval($entry['user_agent']), 0, 255) : null;

        $prev = $this->db->fetchRow("SELECT entry_hash FROM audit_logs ORDER BY id DESC LIMIT 1");
        $prevHash = $prev ? $prev['entry_hash'] : str_repeat('0', 64);

        $chainPayload = json_encode([
            'actor_user_id' => $actorUserId,
            'actor_source' => $actorSource,
            'http_method' => $httpMethod,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'action_name' => $actionName,
            'request_json' => $requestJson,
            'response_json' => $responseJson,
            'status_code' => $statusCode,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $entryHash = hash('sha256', $prevHash . '|' . $chainPayload);

        $id = $this->db->insert('audit_logs', [
            'actor_user_id' => $actorUserId,
            'actor_source' => $actorSource,
            'http_method' => $httpMethod,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'action_name' => $actionName,
            'request_json' => $requestJson,
            'response_json' => $responseJson,
            'status_code' => $statusCode,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
            'prev_hash' => $prevHash,
            'entry_hash' => $entryHash
        ]);

        return [
            'id' => intval($id),
            'entry_hash' => $entryHash
        ];
    }

    public function getLogs($filters = [])
    {
        $where = [];
        $params = [];

        if (!empty($filters['resource_type'])) {
            $where[] = 'a.resource_type = ?';
            $params[] = $filters['resource_type'];
        }
        if (!empty($filters['http_method'])) {
            $where[] = 'a.http_method = ?';
            $params[] = strtoupper($filters['http_method']);
        }
        if (!empty($filters['actor_user_id'])) {
            $where[] = 'a.actor_user_id = ?';
            $params[] = intval($filters['actor_user_id']);
        }
        if (!empty($filters['from'])) {
            $where[] = 'a.created_at >= ?';
            $params[] = $filters['from'] . ' 00:00:00';
        }
        if (!empty($filters['to'])) {
            $where[] = 'a.created_at <= ?';
            $params[] = $filters['to'] . ' 23:59:59';
        }

        $sql = "
            SELECT a.*, u.username AS actor_username
            FROM audit_logs a
            LEFT JOIN users u ON u.id = a.actor_user_id
        ";
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY a.id DESC';

        $limit = isset($filters['limit']) ? intval($filters['limit']) : 100;
        if ($limit < 1) {
            $limit = 100;
        }
        if ($limit > 500) {
            $limit = 500;
        }
        $offset = isset($filters['offset']) ? intval($filters['offset']) : 0;
        if ($offset < 0) {
            $offset = 0;
        }
        $sql .= " LIMIT {$limit} OFFSET {$offset}";

        return $this->db->fetchAll($sql, $params);
    }

    public function verifyIntegrity($limit = 5000)
    {
        $limit = intval($limit);
        if ($limit < 1) {
            $limit = 5000;
        }
        if ($limit > 50000) {
            $limit = 50000;
        }

        $rows = $this->db->fetchAll("
            SELECT id, actor_user_id, actor_source, http_method, resource_type, resource_id, action_name,
                   request_json, response_json, status_code, ip_address, user_agent, prev_hash, entry_hash, created_at
            FROM audit_logs
            ORDER BY id ASC
            LIMIT {$limit}
        ");

        $expectedPrev = str_repeat('0', 64);
        $invalid = [];
        $checked = 0;

        foreach ($rows as $row) {
            $checked++;

            if ($row['prev_hash'] !== $expectedPrev) {
                $invalid[] = [
                    'id' => intval($row['id']),
                    'reason' => 'prev_hash mismatch'
                ];
                $expectedPrev = $row['entry_hash'];
                continue;
            }

            $payload = json_encode([
                'actor_user_id' => $row['actor_user_id'] !== null ? intval($row['actor_user_id']) : null,
                'actor_source' => $row['actor_source'],
                'http_method' => $row['http_method'],
                'resource_type' => $row['resource_type'],
                'resource_id' => $row['resource_id'],
                'action_name' => $row['action_name'],
                'request_json' => $row['request_json'],
                'response_json' => $row['response_json'],
                'status_code' => intval($row['status_code']),
                'ip_address' => $row['ip_address'],
                'user_agent' => $row['user_agent']
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $calcHash = hash('sha256', $row['prev_hash'] . '|' . $payload);
            if (!hash_equals($row['entry_hash'], $calcHash)) {
                $invalid[] = [
                    'id' => intval($row['id']),
                    'reason' => 'entry_hash mismatch'
                ];
            }

            $expectedPrev = $row['entry_hash'];
        }

        return [
            'checked_count' => $checked,
            'is_valid' => count($invalid) === 0,
            'invalid_items' => $invalid
        ];
    }
}
