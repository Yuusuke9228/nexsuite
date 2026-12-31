<?php
// EnterpriseIdentity.php - SSO/SAML設定とSCIMプロビジョニング

class EnterpriseIdentity
{
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
        $this->ensureSchema();
    }

    private function ensureSchema()
    {
        $this->db->query("
            CREATE TABLE IF NOT EXISTS sso_settings (
                id INT PRIMARY KEY,
                enabled TINYINT(1) NOT NULL DEFAULT 0,
                provider_name VARCHAR(100) NOT NULL DEFAULT 'Enterprise IdP',
                saml_issuer VARCHAR(255) NULL,
                saml_entrypoint_url VARCHAR(512) NULL,
                saml_certificate TEXT NULL,
                header_mode_enabled TINYINT(1) NOT NULL DEFAULT 1,
                trusted_header_email VARCHAR(100) NOT NULL DEFAULT 'X-SSO-Email',
                trusted_header_name VARCHAR(100) NOT NULL DEFAULT 'X-SSO-Name',
                trusted_header_external_id VARCHAR(100) NOT NULL DEFAULT 'X-SSO-External-Id',
                trusted_header_issuer VARCHAR(100) NOT NULL DEFAULT 'X-SSO-Issuer',
                default_role ENUM('admin', 'editor', 'viewer') NOT NULL DEFAULT 'viewer',
                auto_provision TINYINT(1) NOT NULL DEFAULT 1,
                updated_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");

        $exists = $this->db->fetchRow("SELECT id FROM sso_settings WHERE id = 1");
        if (!$exists) {
            $this->db->insert('sso_settings', ['id' => 1]);
        }

        $this->db->query("
            CREATE TABLE IF NOT EXISTS sso_identities (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                issuer VARCHAR(255) NOT NULL,
                external_id VARCHAR(255) NOT NULL,
                email VARCHAR(255) NULL,
                last_login_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_sso_identity (issuer, external_id),
                INDEX idx_sso_user (user_id),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS scim_tokens (
                id INT AUTO_INCREMENT PRIMARY KEY,
                label VARCHAR(120) NOT NULL,
                token_hash CHAR(64) NOT NULL UNIQUE,
                enabled TINYINT(1) NOT NULL DEFAULT 1,
                expires_at DATETIME NULL,
                last_used_at DATETIME NULL,
                created_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");

        $hasIsActive = $this->db->fetchRow("SHOW COLUMNS FROM users LIKE 'is_active'");
        if (!$hasIsActive) {
            $this->db->query("ALTER TABLE users ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER role");
            $this->db->query("ALTER TABLE users ADD INDEX idx_users_is_active (is_active)");
        }
    }

    private function normalizeHeaders($headers = null)
    {
        $normalized = [];

        if (is_array($headers)) {
            foreach ($headers as $key => $value) {
                $k = strtolower(str_replace('_', '-', strval($key)));
                if (strpos($k, 'http-') === 0) {
                    $k = substr($k, 5);
                }
                $normalized[$k] = $value;
            }
        }

        if (function_exists('getallheaders')) {
            $rawHeaders = getallheaders();
            if (is_array($rawHeaders)) {
                foreach ($rawHeaders as $key => $value) {
                    $normalized[strtolower(strval($key))] = $value;
                }
            }
        }

        return $normalized;
    }

    private function extractHeaderValue($headers, $name, $fallback = null)
    {
        $key = strtolower(str_replace('_', '-', strval($name)));
        if (isset($headers[$key])) {
            return trim(strval($headers[$key]));
        }
        return $fallback;
    }

    private function sanitizeUsernameSeed($seed)
    {
        $seed = strtolower(trim(strval($seed)));
        $seed = preg_replace('/[^a-z0-9._-]/', '-', $seed);
        $seed = trim($seed, '-');
        if ($seed === '') {
            $seed = 'sso-user';
        }
        return substr($seed, 0, 50);
    }

    private function generateUniqueUsername($seed)
    {
        $base = $this->sanitizeUsernameSeed($seed);
        $candidate = $base;
        $index = 1;
        while (true) {
            $exists = $this->db->fetchRow("SELECT id FROM users WHERE username = ?", [$candidate]);
            if (!$exists) {
                return $candidate;
            }
            $candidate = substr($base, 0, 40) . '-' . $index;
            $index++;
        }
    }

    private function getScimIdentity($userId)
    {
        $row = $this->db->fetchRow("SELECT external_id FROM sso_identities WHERE user_id = ? AND issuer = 'scim' LIMIT 1", [intval($userId)]);
        return $row ? $row['external_id'] : null;
    }

    private function normalizeRole($value, $fallback = 'viewer')
    {
        $role = strtolower(trim(strval($value)));
        if (!in_array($role, ['admin', 'editor', 'viewer'], true)) {
            return $fallback;
        }
        return $role;
    }

    private function resolveDepartmentId($raw)
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_numeric($raw)) {
            $row = $this->db->fetchRow("SELECT id FROM departments WHERE id = ?", [intval($raw)]);
            return $row ? intval($row['id']) : null;
        }
        $row = $this->db->fetchRow("SELECT id FROM departments WHERE name = ?", [strval($raw)]);
        return $row ? intval($row['id']) : null;
    }

    private function scimResourceFromUser($user)
    {
        $externalId = $this->getScimIdentity($user['id']);
        $department = $user['department_name'] ?? null;
        $email = $user['email'] ?? '';

        return [
            'schemas' => [
                'urn:ietf:params:scim:schemas:core:2.0:User',
                'urn:ietf:params:scim:schemas:extension:enterprise:2.0:User'
            ],
            'id' => strval($user['id']),
            'externalId' => $externalId,
            'userName' => $user['username'],
            'active' => intval($user['is_active'] ?? 1) === 1,
            'name' => [
                'formatted' => $user['full_name'] ?: $user['username']
            ],
            'emails' => [
                ['value' => $email, 'type' => 'work', 'primary' => true]
            ],
            'roles' => [
                ['value' => $user['role']]
            ],
            'urn:ietf:params:scim:schemas:extension:enterprise:2.0:User' => [
                'department' => $department
            ],
            'meta' => [
                'resourceType' => 'User',
                'created' => $user['created_at'] ?? null,
                'lastModified' => $user['updated_at'] ?? null
            ]
        ];
    }

    public function getSsoConfig()
    {
        $row = $this->db->fetchRow("SELECT * FROM sso_settings WHERE id = 1");
        if (!$row) {
            throw new Exception('SSO設定が見つかりません。');
        }
        return $row;
    }

    public function updateSsoConfig($payload, $updatedBy)
    {
        $allowed = [
            'enabled', 'provider_name', 'saml_issuer', 'saml_entrypoint_url', 'saml_certificate',
            'header_mode_enabled', 'trusted_header_email', 'trusted_header_name',
            'trusted_header_external_id', 'trusted_header_issuer', 'default_role', 'auto_provision'
        ];

        $update = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $payload)) {
                $update[$key] = $payload[$key];
            }
        }

        foreach (['enabled', 'header_mode_enabled', 'auto_provision'] as $boolField) {
            if (array_key_exists($boolField, $update)) {
                $update[$boolField] = intval($update[$boolField]) ? 1 : 0;
            }
        }
        if (array_key_exists('default_role', $update)) {
            $update['default_role'] = $this->normalizeRole($update['default_role'], 'viewer');
        }

        $update['updated_by'] = intval($updatedBy);
        $this->db->update('sso_settings', $update, 'id = 1');
        return $this->getSsoConfig();
    }

    public function getSamlMetadataXml()
    {
        $entityId = rtrim(APP_URL, '/') . '/api/api.php?type=sso&action=metadata';
        $acsUrl = rtrim(APP_URL, '/') . '/api/api.php?type=sso&action=login';

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<EntityDescriptor xmlns="urn:oasis:names:tc:SAML:2.0:metadata" entityID="' . htmlspecialchars($entityId, ENT_QUOTES, 'UTF-8') . '">'
            . '<SPSSODescriptor AuthnRequestsSigned="false" WantAssertionsSigned="false" protocolSupportEnumeration="urn:oasis:names:tc:SAML:2.0:protocol">'
            . '<NameIDFormat>urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress</NameIDFormat>'
            . '<AssertionConsumerService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST" Location="' . htmlspecialchars($acsUrl, ENT_QUOTES, 'UTF-8') . '" index="1"/>'
            . '</SPSSODescriptor>'
            . '</EntityDescriptor>';
    }

    public function issueScimToken($label, $expiresAt, $createdBy)
    {
        $label = trim(strval($label));
        if ($label === '') {
            $label = 'SCIM Token';
        }

        $plain = 'scim_' . bin2hex(random_bytes(24));
        $hash = hash('sha256', $plain);

        $id = $this->db->insert('scim_tokens', [
            'label' => substr($label, 0, 120),
            'token_hash' => $hash,
            'enabled' => 1,
            'expires_at' => $expiresAt ? $expiresAt : null,
            'created_by' => intval($createdBy)
        ]);

        return [
            'id' => intval($id),
            'label' => $label,
            'token' => $plain,
            'expires_at' => $expiresAt ?: null
        ];
    }

    public function listScimTokens()
    {
        return $this->db->fetchAll("
            SELECT t.id, t.label, t.enabled, t.expires_at, t.last_used_at, t.created_at, u.username AS created_by_name
            FROM scim_tokens t
            LEFT JOIN users u ON u.id = t.created_by
            ORDER BY t.id DESC
        ");
    }

    public function revokeScimToken($tokenId)
    {
        $this->db->update('scim_tokens', ['enabled' => 0], 'id = ?', [intval($tokenId)]);
        return ['message' => 'The SCIM token was revoked.'];
    }

    public function authenticateScimToken($token)
    {
        if (!$token) {
            return null;
        }
        $hash = hash('sha256', $token);
        $row = $this->db->fetchRow("
            SELECT *
            FROM scim_tokens
            WHERE token_hash = ?
              AND enabled = 1
              AND (expires_at IS NULL OR expires_at > NOW())
            LIMIT 1
        ", [$hash]);

        if (!$row) {
            return null;
        }

        $this->db->update('scim_tokens', ['last_used_at' => date('Y-m-d H:i:s')], 'id = ?', [intval($row['id'])]);
        return $row;
    }

    public function loginWithTrustedHeaders($headers, $auth)
    {
        $config = $this->getSsoConfig();
        if (!intval($config['enabled'])) {
            throw new Exception('SSOは無効です。');
        }
        if (!intval($config['header_mode_enabled'])) {
            throw new Exception('この環境ではヘッダー連携SSOが無効です。');
        }

        $headerMap = $this->normalizeHeaders($headers);
        $email = $this->extractHeaderValue($headerMap, $config['trusted_header_email']);
        if ($email === '') {
            throw new Exception('SSOヘッダーにメールアドレスがありません。');
        }

        $fullName = $this->extractHeaderValue($headerMap, $config['trusted_header_name'], '');
        $externalId = $this->extractHeaderValue($headerMap, $config['trusted_header_external_id'], $email);
        $issuer = $this->extractHeaderValue($headerMap, $config['trusted_header_issuer'], $config['saml_issuer'] ?: 'header-sso');

        $user = $this->db->fetchRow("
            SELECT u.id, u.username, u.email, u.full_name, u.department_id, u.role, IFNULL(u.is_active, 1) AS is_active
            FROM sso_identities si
            JOIN users u ON u.id = si.user_id
            WHERE si.issuer = ? AND si.external_id = ?
            LIMIT 1
        ", [$issuer, $externalId]);

        if (!$user) {
            $user = $this->db->fetchRow("
                SELECT id, username, email, full_name, department_id, role, IFNULL(is_active, 1) AS is_active
                FROM users
                WHERE email = ?
                LIMIT 1
            ", [$email]);
        }

        if (!$user && intval($config['auto_provision'])) {
            $usernameSeed = strstr($email, '@', true);
            if ($usernameSeed === false) {
                $usernameSeed = $email;
            }
            $username = $this->generateUniqueUsername($usernameSeed);
            $passwordHash = password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT);
            $userId = $this->db->insert('users', [
                'username' => $username,
                'password' => $passwordHash,
                'email' => $email,
                'full_name' => $fullName ?: $username,
                'role' => $this->normalizeRole($config['default_role'], 'viewer'),
                'is_active' => 1
            ]);
            $user = $this->db->fetchRow("
                SELECT id, username, email, full_name, department_id, role, IFNULL(is_active, 1) AS is_active
                FROM users WHERE id = ?
            ", [$userId]);
        }

        if (!$user) {
            throw new Exception('SSOユーザーの自動作成が無効、またはユーザーが見つかりません。');
        }
        if (intval($user['is_active']) !== 1) {
            throw new Exception('このSSOユーザーは無効化されています。');
        }

        $identity = $this->db->fetchRow("SELECT id FROM sso_identities WHERE issuer = ? AND external_id = ?", [$issuer, $externalId]);
        if ($identity) {
            $this->db->update('sso_identities', [
                'user_id' => intval($user['id']),
                'email' => $email,
                'last_login_at' => date('Y-m-d H:i:s')
            ], 'id = ?', [intval($identity['id'])]);
        } else {
            $this->db->insert('sso_identities', [
                'user_id' => intval($user['id']),
                'issuer' => $issuer,
                'external_id' => $externalId,
                'email' => $email,
                'last_login_at' => date('Y-m-d H:i:s')
            ]);
        }

        if ($fullName && $fullName !== ($user['full_name'] ?? '')) {
            $this->db->update('users', ['full_name' => $fullName], 'id = ?', [intval($user['id'])]);
            $user['full_name'] = $fullName;
        }
        if ($email !== ($user['email'] ?? '')) {
            $this->db->update('users', ['email' => $email], 'id = ?', [intval($user['id'])]);
            $user['email'] = $email;
        }

        $token = $auth->issueTokenForUser(intval($user['id']));
        unset($user['is_active']);

        return [
            'user' => $user,
            'token' => $token,
            'sso' => [
                'issuer' => $issuer,
                'external_id' => $externalId
            ]
        ];
    }

    public function listScimUsers($query = [])
    {
        $where = [];
        $params = [];
        $filter = $query['filter'] ?? '';
        if ($filter) {
            if (preg_match('/userName\\s+eq\\s+"([^"]+)"/i', $filter, $m)) {
                $where[] = 'u.username = ?';
                $params[] = $m[1];
            } else if (preg_match('/emails\\.value\\s+eq\\s+"([^"]+)"/i', $filter, $m)) {
                $where[] = 'u.email = ?';
                $params[] = $m[1];
            }
        }

        $sql = "
            SELECT u.id, u.username, u.email, u.full_name, u.role, u.department_id, IFNULL(u.is_active, 1) AS is_active,
                   u.created_at, u.updated_at, d.name AS department_name
            FROM users u
            LEFT JOIN departments d ON d.id = u.department_id
        ";
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY u.id ASC LIMIT 2000';

        $rows = $this->db->fetchAll($sql, $params);
        $resources = [];
        foreach ($rows as $row) {
            $resources[] = $this->scimResourceFromUser($row);
        }

        return [
            'schemas' => ['urn:ietf:params:scim:api:messages:2.0:ListResponse'],
            'totalResults' => count($resources),
            'startIndex' => 1,
            'itemsPerPage' => count($resources),
            'Resources' => $resources
        ];
    }

    public function getScimUser($userId)
    {
        $row = $this->db->fetchRow("
            SELECT u.id, u.username, u.email, u.full_name, u.role, u.department_id, IFNULL(u.is_active, 1) AS is_active,
                   u.created_at, u.updated_at, d.name AS department_name
            FROM users u
            LEFT JOIN departments d ON d.id = u.department_id
            WHERE u.id = ?
        ", [intval($userId)]);
        if (!$row) {
            throw new Exception('SCIMユーザーが見つかりません。');
        }
        return $this->scimResourceFromUser($row);
    }

    private function parseScimPayload($payload, $isPatch = false)
    {
        $map = [];

        if ($isPatch && !empty($payload['Operations']) && is_array($payload['Operations'])) {
            foreach ($payload['Operations'] as $op) {
                $path = strtolower(trim(strval($op['path'] ?? '')));
                $value = $op['value'] ?? null;
                if ($path === '' || $path === 'username') {
                    if (is_array($value) && isset($value['userName'])) {
                        $map['username'] = $value['userName'];
                    } else if (is_string($value)) {
                        $map['username'] = $value;
                    }
                } else if ($path === 'name.formatted' && is_string($value)) {
                    $map['full_name'] = $value;
                } else if (strpos($path, 'emails') === 0) {
                    if (is_string($value)) {
                        $map['email'] = $value;
                    } else if (is_array($value) && isset($value[0]['value'])) {
                        $map['email'] = $value[0]['value'];
                    }
                } else if ($path === 'active') {
                    $map['is_active'] = $value ? 1 : 0;
                } else if ($path === 'externalid') {
                    $map['external_id'] = strval($value);
                } else if ($path === 'roles') {
                    if (is_array($value) && isset($value[0]['value'])) {
                        $map['role'] = $value[0]['value'];
                    } else if (is_string($value)) {
                        $map['role'] = $value;
                    }
                }
            }
            return $map;
        }

        if (isset($payload['userName'])) {
            $map['username'] = $payload['userName'];
        }
        if (isset($payload['name']['formatted'])) {
            $map['full_name'] = $payload['name']['formatted'];
        }
        if (!empty($payload['emails']) && is_array($payload['emails']) && isset($payload['emails'][0]['value'])) {
            $map['email'] = $payload['emails'][0]['value'];
        }
        if (array_key_exists('active', $payload)) {
            $map['is_active'] = $payload['active'] ? 1 : 0;
        }
        if (isset($payload['externalId'])) {
            $map['external_id'] = strval($payload['externalId']);
        }
        if (!empty($payload['roles']) && is_array($payload['roles']) && isset($payload['roles'][0]['value'])) {
            $map['role'] = $payload['roles'][0]['value'];
        }
        if (isset($payload['urn:ietf:params:scim:schemas:extension:enterprise:2.0:User']['department'])) {
            $map['department'] = $payload['urn:ietf:params:scim:schemas:extension:enterprise:2.0:User']['department'];
        }

        return $map;
    }

    public function createScimUser($payload)
    {
        $mapped = $this->parseScimPayload($payload, false);
        $username = $this->generateUniqueUsername($mapped['username'] ?? ($mapped['email'] ?? 'scim-user'));
        $email = trim(strval($mapped['email'] ?? ''));
        if ($email === '') {
            $email = $username . '@local.invalid';
        }

        $existsEmail = $this->db->fetchRow("SELECT id FROM users WHERE email = ?", [$email]);
        if ($existsEmail) {
            throw new Exception('同じメールアドレスのユーザーが既に存在します。');
        }

        $departmentId = null;
        if (array_key_exists('department', $mapped)) {
            $departmentId = $this->resolveDepartmentId($mapped['department']);
        }

        $userId = $this->db->insert('users', [
            'username' => $username,
            'password' => password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT),
            'email' => $email,
            'full_name' => trim(strval($mapped['full_name'] ?? $username)),
            'role' => $this->normalizeRole($mapped['role'] ?? 'viewer', 'viewer'),
            'department_id' => $departmentId,
            'is_active' => array_key_exists('is_active', $mapped) ? intval($mapped['is_active']) : 1
        ]);

        if (!empty($mapped['external_id'])) {
            $this->db->insert('sso_identities', [
                'user_id' => intval($userId),
                'issuer' => 'scim',
                'external_id' => $mapped['external_id'],
                'email' => $email
            ]);
        }

        return $this->getScimUser($userId);
    }

    public function updateScimUser($userId, $payload, $isPatch = false)
    {
        $userId = intval($userId);
        $user = $this->db->fetchRow("SELECT * FROM users WHERE id = ?", [$userId]);
        if (!$user) {
            throw new Exception('SCIMユーザーが見つかりません。');
        }

        $mapped = $this->parseScimPayload($payload, $isPatch);
        $update = [];

        if (array_key_exists('username', $mapped)) {
            $newName = trim(strval($mapped['username']));
            if ($newName !== '' && $newName !== $user['username']) {
                $exists = $this->db->fetchRow("SELECT id FROM users WHERE username = ? AND id <> ?", [$newName, $userId]);
                if ($exists) {
                    throw new Exception('このユーザー名は既に存在します。');
                }
                $update['username'] = $newName;
            }
        }

        if (array_key_exists('email', $mapped)) {
            $newEmail = trim(strval($mapped['email']));
            if ($newEmail !== '' && $newEmail !== $user['email']) {
                $exists = $this->db->fetchRow("SELECT id FROM users WHERE email = ? AND id <> ?", [$newEmail, $userId]);
                if ($exists) {
                    throw new Exception('このメールアドレスは既に存在します。');
                }
                $update['email'] = $newEmail;
            }
        }

        if (array_key_exists('full_name', $mapped)) {
            $update['full_name'] = trim(strval($mapped['full_name']));
        }
        if (array_key_exists('role', $mapped)) {
            $update['role'] = $this->normalizeRole($mapped['role'], $user['role']);
        }
        if (array_key_exists('is_active', $mapped)) {
            $update['is_active'] = intval($mapped['is_active']) ? 1 : 0;
        }
        if (array_key_exists('department', $mapped)) {
            $update['department_id'] = $this->resolveDepartmentId($mapped['department']);
        }

        if (!empty($update)) {
            $this->db->update('users', $update, 'id = ?', [$userId]);
        }

        if (array_key_exists('external_id', $mapped) && $mapped['external_id'] !== '') {
            $identity = $this->db->fetchRow("SELECT id FROM sso_identities WHERE issuer = 'scim' AND user_id = ?", [$userId]);
            if ($identity) {
                $this->db->update('sso_identities', [
                    'external_id' => $mapped['external_id'],
                    'email' => $update['email'] ?? $user['email']
                ], 'id = ?', [intval($identity['id'])]);
            } else {
                $this->db->insert('sso_identities', [
                    'user_id' => $userId,
                    'issuer' => 'scim',
                    'external_id' => $mapped['external_id'],
                    'email' => $update['email'] ?? $user['email']
                ]);
            }
        }

        return $this->getScimUser($userId);
    }

    public function deactivateScimUser($userId)
    {
        $userId = intval($userId);
        $this->db->update('users', ['is_active' => 0], 'id = ?', [$userId]);
        return ['message' => 'The SCIM user was disabled.', 'id' => $userId];
    }
}
