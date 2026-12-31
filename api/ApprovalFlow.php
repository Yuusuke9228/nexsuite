<?php
// ApprovalFlow.php - Approval flow設定/ルート管理

class ApprovalFlow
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
            CREATE TABLE IF NOT EXISTS approval_company_settings (
                id TINYINT PRIMARY KEY,
                default_approval_required TINYINT(1) NOT NULL DEFAULT 0,
                updated_by INT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");
        $this->db->query("
            INSERT INTO approval_company_settings (id, default_approval_required)
            SELECT 1, 0 FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM approval_company_settings WHERE id = 1)
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS approval_routes (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(120) NOT NULL,
                description TEXT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS approval_route_steps (
                id INT AUTO_INCREMENT PRIMARY KEY,
                route_id INT NOT NULL,
                step_order INT NOT NULL,
                step_name VARCHAR(120) NULL,
                approver_type ENUM('admin','user') NOT NULL DEFAULT 'admin',
                approver_user_id INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (route_id) REFERENCES approval_routes(id) ON DELETE CASCADE,
                FOREIGN KEY (approver_user_id) REFERENCES users(id) ON DELETE SET NULL,
                UNIQUE KEY uniq_route_step_order (route_id, step_order)
            )
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_approval_requests (
                id INT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                requested_by INT NOT NULL,
                route_id INT NULL,
                current_step_order INT NOT NULL DEFAULT 1,
                status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
                request_comment TEXT NULL,
                review_comment TEXT NULL,
                reviewed_by INT NULL,
                reviewed_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");
        $this->db->query("ALTER TABLE project_approval_requests ADD COLUMN IF NOT EXISTS route_id INT NULL AFTER requested_by");
        $this->db->query("ALTER TABLE project_approval_requests ADD COLUMN IF NOT EXISTS current_step_order INT NOT NULL DEFAULT 1 AFTER route_id");
        $idxRequestRoute = $this->db->fetchRow("
            SELECT COUNT(*) AS cnt
            FROM information_schema.statistics
            WHERE table_schema = DATABASE()
              AND table_name = 'project_approval_requests'
              AND index_name = 'idx_project_approval_route'
        ");
        if (!$idxRequestRoute || intval($idxRequestRoute['cnt']) === 0) {
            $this->db->query("CREATE INDEX IF NOT EXISTS idx_project_approval_route ON project_approval_requests(route_id)");
        }

        $hasDepartmentRoute = $this->db->fetchRow("SHOW COLUMNS FROM departments LIKE 'approval_route_id'");
        if (!$hasDepartmentRoute) {
            $this->db->query("ALTER TABLE departments ADD COLUMN approval_route_id INT NULL AFTER parent_id");
        }

        $idxDepartmentRoute = $this->db->fetchRow("
            SELECT COUNT(*) AS cnt
            FROM information_schema.statistics
            WHERE table_schema = DATABASE()
              AND table_name = 'departments'
              AND index_name = 'idx_departments_approval_route_id'
        ");
        if (!$idxDepartmentRoute || intval($idxDepartmentRoute['cnt']) === 0) {
            $this->db->query("CREATE INDEX IF NOT EXISTS idx_departments_approval_route_id ON departments(approval_route_id)");
        }

        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_approval_request_steps (
                id INT AUTO_INCREMENT PRIMARY KEY,
                request_id INT NOT NULL,
                project_id INT NOT NULL,
                step_order INT NOT NULL,
                step_name VARCHAR(120) NULL,
                approver_type ENUM('admin','user') NOT NULL DEFAULT 'admin',
                approver_user_id INT NULL,
                status ENUM('pending','approved','rejected','skipped') NOT NULL DEFAULT 'pending',
                reviewed_by INT NULL,
                reviewed_at DATETIME NULL,
                review_comment TEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (request_id) REFERENCES project_approval_requests(id) ON DELETE CASCADE,
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (approver_user_id) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL,
                UNIQUE KEY uniq_request_step (request_id, step_order)
            )
        ");
    }

    public function getCompanySettings()
    {
        $row = $this->db->fetchRow("
            SELECT s.id, s.default_approval_required, s.updated_at, s.updated_by, u.username AS updated_by_name
            FROM approval_company_settings s
            LEFT JOIN users u ON u.id = s.updated_by
            WHERE s.id = 1
        ");
        if (!$row) {
            return [
                'id' => 1,
                'default_approval_required' => 0,
                'updated_at' => null,
                'updated_by' => null,
                'updated_by_name' => null
            ];
        }
        $row['default_approval_required'] = intval($row['default_approval_required'] ?? 0);
        return $row;
    }

    public function updateCompanySettings($data, $userId)
    {
        $required = !empty($data['default_approval_required']) ? 1 : 0;
        $this->db->update('approval_company_settings', [
            'default_approval_required' => $required,
            'updated_by' => intval($userId)
        ], 'id = 1');

        return [
            'message' => '会社デフォルト承認設定をupdateしました。',
            'settings' => $this->getCompanySettings()
        ];
    }

    public function getApproverCandidates()
    {
        return $this->db->fetchAll("
            SELECT id, username, full_name, role, department_id
            FROM users
            WHERE is_active = 1
            ORDER BY role = 'admin' DESC, username ASC
        ") ?: [];
    }

    public function listRoutes($query = [])
    {
        $withInactive = !empty($query['include_inactive']);
        $where = $withInactive ? '' : 'WHERE r.is_active = 1';
        $rows = $this->db->fetchAll("
            SELECT r.*, creator.username AS created_by_name,
                   COUNT(DISTINCT d.id) AS department_count
            FROM approval_routes r
            LEFT JOIN users creator ON creator.id = r.created_by
            LEFT JOIN departments d ON d.approval_route_id = r.id
            {$where}
            GROUP BY r.id
            ORDER BY r.updated_at DESC, r.id DESC
        ") ?: [];

        foreach ($rows as &$row) {
            $row['is_active'] = intval($row['is_active'] ?? 0);
            $row['steps'] = $this->getRouteSteps(intval($row['id']));
        }
        unset($row);

        return $rows;
    }

    public function getRoute($routeId)
    {
        $route = $this->db->fetchRow("
            SELECT r.*, creator.username AS created_by_name
            FROM approval_routes r
            LEFT JOIN users creator ON creator.id = r.created_by
            WHERE r.id = ?
        ", [intval($routeId)]);

        if (!$route) {
            throw new Exception('Approval routeが見つかりません。');
        }

        $route['is_active'] = intval($route['is_active'] ?? 0);
        $route['steps'] = $this->getRouteSteps(intval($route['id']));
        return $route;
    }

    public function createRoute($data, $userId)
    {
        $name = trim(strval($data['name'] ?? ''));
        if ($name === '') {
            throw new Exception('route nameは必須です。');
        }

        $steps = $this->normalizeSteps($data['steps'] ?? []);
        $payload = [
            'name' => $name,
            'description' => trim(strval($data['description'] ?? '')) ?: null,
            'is_active' => !array_key_exists('is_active', $data) || !empty($data['is_active']) ? 1 : 0,
            'created_by' => intval($userId)
        ];

        $this->db->beginTransaction();
        try {
            $routeId = $this->db->insert('approval_routes', $payload);
            foreach ($steps as $step) {
                $this->db->insert('approval_route_steps', [
                    'route_id' => intval($routeId),
                    'step_order' => intval($step['step_order']),
                    'step_name' => $step['step_name'],
                    'approver_type' => $step['approver_type'],
                    'approver_user_id' => $step['approver_user_id']
                ]);
            }
            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollback();
            throw $e;
        }

        return [
            'message' => 'Approval routeを作成しました。',
            'route' => $this->getRoute($routeId)
        ];
    }

    public function updateRoute($routeId, $data)
    {
        $routeId = intval($routeId);
        $existing = $this->db->fetchRow("SELECT id FROM approval_routes WHERE id = ?", [$routeId]);
        if (!$existing) {
            throw new Exception('Approval routeが見つかりません。');
        }

        $name = trim(strval($data['name'] ?? ''));
        if ($name === '') {
            throw new Exception('route nameは必須です。');
        }
        $steps = $this->normalizeSteps($data['steps'] ?? []);

        $this->db->beginTransaction();
        try {
            $this->db->update('approval_routes', [
                'name' => $name,
                'description' => trim(strval($data['description'] ?? '')) ?: null,
                'is_active' => !array_key_exists('is_active', $data) || !empty($data['is_active']) ? 1 : 0
            ], 'id = ?', [$routeId]);

            $this->db->delete('approval_route_steps', 'route_id = ?', [$routeId]);
            foreach ($steps as $step) {
                $this->db->insert('approval_route_steps', [
                    'route_id' => $routeId,
                    'step_order' => intval($step['step_order']),
                    'step_name' => $step['step_name'],
                    'approver_type' => $step['approver_type'],
                    'approver_user_id' => $step['approver_user_id']
                ]);
            }

            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollback();
            throw $e;
        }

        return [
            'message' => 'Approval routeをupdateしました。',
            'route' => $this->getRoute($routeId)
        ];
    }

    public function deleteRoute($routeId)
    {
        $routeId = intval($routeId);
        $route = $this->db->fetchRow("SELECT id FROM approval_routes WHERE id = ?", [$routeId]);
        if (!$route) {
            throw new Exception('Approval routeが見つかりません。');
        }

        $usingCount = $this->db->fetchRow("SELECT COUNT(*) AS cnt FROM departments WHERE approval_route_id = ?", [$routeId]);
        if ($usingCount && intval($usingCount['cnt']) > 0) {
            throw new Exception('このApproval routeは組織に割り当て済みのためDeleteできません。');
        }

        $this->db->delete('approval_routes', 'id = ?', [$routeId]);
        return ['message' => 'The approval route was deleted.'];
    }

    public function resolveRouteWithSteps($departmentId)
    {
        if (!$departmentId) {
            return ['route_id' => null, 'steps' => $this->buildFallbackSteps()];
        }

        $row = $this->db->fetchRow("
            SELECT r.id AS route_id
            FROM departments d
            LEFT JOIN approval_routes r ON r.id = d.approval_route_id
            WHERE d.id = ? AND r.is_active = 1
        ", [intval($departmentId)]);

        $routeId = intval($row['route_id'] ?? 0);
        if ($routeId <= 0) {
            return ['route_id' => null, 'steps' => $this->buildFallbackSteps()];
        }

        $steps = $this->getRouteSteps($routeId);
        if (!$steps) {
            $steps = $this->buildFallbackSteps();
        }

        return ['route_id' => $routeId, 'steps' => $steps];
    }

    public function isUserStepApprover($userId, $step)
    {
        $userId = intval($userId);
        if ($userId <= 0 || !$step) {
            return false;
        }

        $user = $this->db->fetchRow("SELECT id, role FROM users WHERE id = ? AND is_active = 1", [$userId]);
        if (!$user) {
            return false;
        }

        $type = $step['approver_type'] ?? 'admin';
        if ($user['role'] === 'admin') {
            return true;
        }

        if ($type === 'admin') {
            return false;
        }

        return intval($step['approver_user_id'] ?? 0) === $userId;
    }

    public function getCurrentPendingStep($requestId)
    {
        return $this->db->fetchRow("
            SELECT s.*, u.username AS approver_user_name
            FROM project_approval_request_steps s
            LEFT JOIN users u ON u.id = s.approver_user_id
            WHERE s.request_id = ? AND s.status = 'pending'
            ORDER BY s.step_order ASC
            LIMIT 1
        ", [intval($requestId)]);
    }

    public function getRouteSteps($routeId)
    {
        return $this->db->fetchAll("
            SELECT s.*, u.username AS approver_user_name
            FROM approval_route_steps s
            LEFT JOIN users u ON u.id = s.approver_user_id
            WHERE s.route_id = ?
            ORDER BY s.step_order ASC, s.id ASC
        ", [intval($routeId)]) ?: [];
    }

    public function getDefaultApprovalRequired()
    {
        $settings = $this->getCompanySettings();
        return intval($settings['default_approval_required'] ?? 0) === 1;
    }

    private function buildFallbackSteps()
    {
        return [[
            'step_order' => 1,
            'step_name' => 'administrator承認',
            'approver_type' => 'admin',
            'approver_user_id' => null,
            'approver_user_name' => null
        ]];
    }

    private function normalizeSteps($rawSteps)
    {
        $steps = [];
        if (!is_array($rawSteps)) {
            $rawSteps = [];
        }

        foreach ($rawSteps as $step) {
            if (!is_array($step)) {
                continue;
            }
            $approverType = strtolower(trim(strval($step['approver_type'] ?? 'admin')));
            if (!in_array($approverType, ['admin', 'user'], true)) {
                throw new Exception('承認者タイプが不正です。');
            }

            $approverUserId = null;
            if ($approverType === 'user') {
                $approverUserId = intval($step['approver_user_id'] ?? 0);
                if ($approverUserId <= 0) {
                    throw new Exception('承認者タイプがユーザーの場合は承認者を指定してください。');
                }
                $user = $this->db->fetchRow("SELECT id FROM users WHERE id = ? AND is_active = 1", [$approverUserId]);
                if (!$user) {
                    throw new Exception('指定された承認者ユーザーが見つかりません。');
                }
            }

            $steps[] = [
                'step_order' => count($steps) + 1,
                'step_name' => trim(strval($step['step_name'] ?? '')) ?: null,
                'approver_type' => $approverType,
                'approver_user_id' => $approverUserId
            ];
        }

        if (!$steps) {
            $steps = $this->buildFallbackSteps();
        }

        return $steps;
    }
}
