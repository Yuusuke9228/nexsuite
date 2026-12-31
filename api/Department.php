<?php
// Department.php - DepartmentとTask type管理クラス

class Department
{
    private $db;

    /**
     * コンストラクタ
     */
    public function __construct($db)
    {
        $this->db = $db;
        $this->ensureSchema();
    }

    private function ensureSchema()
    {
        if (!class_exists('ApprovalFlow')) {
            require_once __DIR__ . '/ApprovalFlow.php';
        }
        new ApprovalFlow($this->db);

        $hasParent = $this->db->fetchRow("SHOW COLUMNS FROM departments LIKE 'parent_id'");
        if (!$hasParent) {
            $this->db->query("ALTER TABLE departments ADD COLUMN parent_id INT NULL AFTER description");
            $this->db->query("ALTER TABLE departments ADD INDEX idx_departments_parent_id (parent_id)");
        }

        $hasRoute = $this->db->fetchRow("SHOW COLUMNS FROM departments LIKE 'approval_route_id'");
        if (!$hasRoute) {
            $this->db->query("ALTER TABLE departments ADD COLUMN approval_route_id INT NULL AFTER parent_id");
        }

        $idxRoute = $this->db->fetchRow("
            SELECT COUNT(*) AS cnt
            FROM information_schema.statistics
            WHERE table_schema = DATABASE()
              AND table_name = 'departments'
              AND index_name = 'idx_departments_approval_route_id'
        ");
        if (!$idxRoute || intval($idxRoute['cnt']) === 0) {
            $this->db->query("CREATE INDEX IF NOT EXISTS idx_departments_approval_route_id ON departments(approval_route_id)");
        }
    }

    private function assertNoCircularParent($departmentId, $parentId)
    {
        if ($parentId === null || $parentId === '') {
            return;
        }

        $targetId = intval($departmentId);
        $currentId = intval($parentId);
        $visited = [];

        while ($currentId > 0) {
            if ($currentId === $targetId) {
                throw new Exception('子組織をparent organizationには設定できません。');
            }

            if (isset($visited[$currentId])) {
                throw new Exception('組織階層に循環参照が存在するためupdateできません。');
            }
            $visited[$currentId] = true;

            $row = $this->db->fetchRow("SELECT parent_id FROM departments WHERE id = ?", [$currentId]);
            if (!$row || $row['parent_id'] === null || $row['parent_id'] === '') {
                break;
            }

            $currentId = intval($row['parent_id']);
        }
    }

    /**
     * 全Departmentを取得
     */
    public function getAllDepartments()
    {
        $sql = "SELECT d.*, p.name AS parent_name, r.name AS approval_route_name
                FROM departments d
                LEFT JOIN departments p ON p.id = d.parent_id
                LEFT JOIN approval_routes r ON r.id = d.approval_route_id
                ORDER BY COALESCE(d.parent_id, 0), d.name";
        return $this->db->fetchAll($sql);
    }

    /**
     * Department詳細を取得
     */
    public function getDepartment($departmentId)
    {
        $sql = "SELECT d.*, r.name AS approval_route_name
                FROM departments d
                LEFT JOIN approval_routes r ON r.id = d.approval_route_id
                WHERE d.id = ?";
        $department = $this->db->fetchRow($sql, [$departmentId]);

        if (!$department) {
            throw new Exception('Departmentが見つかりません。');
        }

        return $department;
    }


    private function tableExists($tableName)
    {
        $row = $this->db->fetchRow(
            "SELECT COUNT(*) AS cnt
             FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = ?",
            [$tableName]
        );
        return $row && intval($row['cnt']) > 0;
    }

    private function buildInClause($ids)
    {
        $normalized = [];
        foreach ((array)$ids as $id) {
            $n = intval($id);
            if ($n > 0) {
                $normalized[$n] = true;
            }
        }

        $values = array_keys($normalized);
        if (empty($values)) {
            return ['0', []];
        }

        $placeholders = implode(',', array_fill(0, count($values), '?'));
        return [$placeholders, $values];
    }

    private function getDepartmentScopeIds($departmentId)
    {
        $targetId = intval($departmentId);
        if ($targetId <= 0) {
            throw new Exception('DepartmentIDが不正です。');
        }

        $rows = $this->db->fetchAll("SELECT id, parent_id FROM departments") ?: [];
        $childrenMap = [];
        $exists = false;

        foreach ($rows as $row) {
            $id = intval($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            if ($id === $targetId) {
                $exists = true;
            }

            $parentRaw = $row['parent_id'] ?? null;
            $parentId = ($parentRaw === null || $parentRaw === '') ? 0 : intval($parentRaw);
            if ($parentId > 0) {
                if (!isset($childrenMap[$parentId])) {
                    $childrenMap[$parentId] = [];
                }
                $childrenMap[$parentId][] = $id;
            }
        }

        if (!$exists) {
            throw new Exception('Departmentが見つかりません。');
        }

        $queue = [$targetId];
        $scoped = [];
        while (!empty($queue)) {
            $current = intval(array_shift($queue));
            if ($current <= 0 || isset($scoped[$current])) {
                continue;
            }
            $scoped[$current] = true;
            foreach (($childrenMap[$current] ?? []) as $childId) {
                $child = intval($childId);
                if ($child > 0 && !isset($scoped[$child])) {
                    $queue[] = $child;
                }
            }
        }

        return array_keys($scoped);
    }

    private function formatRate($numerator, $denominator)
    {
        $n = floatval($numerator);
        $d = floatval($denominator);
        if ($d <= 0) {
            return 0.0;
        }
        return round(($n / $d) * 100, 1);
    }

    public function getDepartmentProgress($departmentId)
    {
        $department = $this->getDepartment($departmentId);
        $scopeIds = $this->getDepartmentScopeIds($departmentId);
        [$inClause, $inParams] = $this->buildInClause($scopeIds);

        $scopeRows = $this->db->fetchAll(
            "SELECT id, name FROM departments WHERE id IN ({$inClause}) ORDER BY name",
            $inParams
        ) ?: [];
        $scopeNames = array_map(function ($row) {
            return strval($row['name'] ?? '');
        }, $scopeRows);

        $userSummary = $this->db->fetchRow(
            "SELECT COUNT(*) AS total_users
             FROM users
             WHERE IFNULL(is_active, 1) = 1
               AND department_id IN ({$inClause})",
            $inParams
        ) ?: ['total_users' => 0];
        $activeUserCount = intval($userSummary['total_users'] ?? 0);

        $projectSummary = $this->db->fetchRow(
            "SELECT
                COUNT(*) AS total_projects,
                SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END) AS published_count,
                SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) AS in_progress_count,
                SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) AS draft_count,
                SUM(CASE WHEN status = 'archived' THEN 1 ELSE 0 END) AS archived_count,
                SUM(CASE WHEN IFNULL(is_template, 0) = 1 THEN 1 ELSE 0 END) AS template_count
             FROM projects
             WHERE department_id IN ({$inClause})",
            $inParams
        ) ?: [];
        $projectTotal = intval($projectSummary['total_projects'] ?? 0);
        $projectPublished = intval($projectSummary['published_count'] ?? 0);
        $projectInProgress = intval($projectSummary['in_progress_count'] ?? 0);
        $projectDraft = intval($projectSummary['draft_count'] ?? 0);
        $projectArchived = intval($projectSummary['archived_count'] ?? 0);
        $projectTemplate = intval($projectSummary['template_count'] ?? 0);
        $publishRate = $this->formatRate($projectPublished, $projectTotal);

        $planTotal = 0;
        $planDone = 0;
        $planInProgress = 0;
        $planPlanned = 0;
        $planBlocked = 0;
        if ($this->tableExists('manual_plans')) {
            $planSummary = $this->db->fetchRow(
                "SELECT
                    COUNT(*) AS total_count,
                    SUM(CASE WHEN status = 'done' THEN 1 ELSE 0 END) AS done_count,
                    SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) AS in_progress_count,
                    SUM(CASE WHEN status = 'planned' THEN 1 ELSE 0 END) AS planned_count,
                    SUM(CASE WHEN status = 'blocked' THEN 1 ELSE 0 END) AS blocked_count
                 FROM manual_plans
                 WHERE department_id IN ({$inClause})",
                $inParams
            ) ?: [];
            $planTotal = intval($planSummary['total_count'] ?? 0);
            $planDone = intval($planSummary['done_count'] ?? 0);
            $planInProgress = intval($planSummary['in_progress_count'] ?? 0);
            $planPlanned = intval($planSummary['planned_count'] ?? 0);
            $planBlocked = intval($planSummary['blocked_count'] ?? 0);
        }
        $planDoneRate = $this->formatRate($planDone, $planTotal);

        $learningTotal = 0;
        $learningCompleted = 0;
        $learningInProgress = 0;
        $learningNotStarted = 0;
        $learningOverdue = 0;
        $learningDueSoon = 0;
        if ($this->tableExists('learning_assignments')) {
            $learningSummary = $this->db->fetchRow(
                "SELECT
                    COUNT(*) AS total_count,
                    SUM(CASE WHEN la.status = 'completed' THEN 1 ELSE 0 END) AS completed_count,
                    SUM(CASE WHEN la.status = 'in_progress' THEN 1 ELSE 0 END) AS in_progress_count,
                    SUM(CASE WHEN la.status = 'not_started' THEN 1 ELSE 0 END) AS not_started_count,
                    SUM(CASE WHEN la.status = 'overdue' THEN 1 ELSE 0 END) AS overdue_count,
                    SUM(CASE
                        WHEN la.status <> 'completed'
                         AND la.due_date IS NOT NULL
                         AND la.due_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)
                        THEN 1 ELSE 0
                    END) AS due_soon_count
                 FROM learning_assignments la
                 JOIN users u ON u.id = la.user_id
                 WHERE IFNULL(u.is_active, 1) = 1
                   AND u.department_id IN ({$inClause})",
                $inParams
            ) ?: [];

            $learningTotal = intval($learningSummary['total_count'] ?? 0);
            $learningCompleted = intval($learningSummary['completed_count'] ?? 0);
            $learningInProgress = intval($learningSummary['in_progress_count'] ?? 0);
            $learningNotStarted = intval($learningSummary['not_started_count'] ?? 0);
            $learningOverdue = intval($learningSummary['overdue_count'] ?? 0);
            $learningDueSoon = intval($learningSummary['due_soon_count'] ?? 0);
        }
        $learningRate = $this->formatRate($learningCompleted, $learningTotal);

        $ojtPlanCount = 0;
        $ojtTaskTotal = 0;
        $ojtDone = 0;
        $ojtInProgress = 0;
        $ojtPlanned = 0;
        $ojtBlocked = 0;
        $ojtAverageProgress = 0.0;
        if ($this->tableExists('ojt_plans') && $this->tableExists('ojt_plan_tasks')) {
            $ojtPlanRow = $this->db->fetchRow(
                "SELECT COUNT(*) AS plan_count FROM ojt_plans WHERE department_id IN ({$inClause})",
                $inParams
            ) ?: [];
            $ojtPlanCount = intval($ojtPlanRow['plan_count'] ?? 0);

            $ojtSummary = $this->db->fetchRow(
                "SELECT
                    COUNT(*) AS total_count,
                    SUM(CASE WHEN t.status = 'done' OR IFNULL(t.progress, 0) >= 100 THEN 1 ELSE 0 END) AS done_count,
                    SUM(CASE WHEN t.status = 'in_progress' THEN 1 ELSE 0 END) AS in_progress_count,
                    SUM(CASE WHEN t.status = 'planned' THEN 1 ELSE 0 END) AS planned_count,
                    SUM(CASE WHEN t.status = 'blocked' THEN 1 ELSE 0 END) AS blocked_count,
                    AVG(IFNULL(t.progress, 0)) AS avg_progress
                 FROM ojt_plan_tasks t
                 JOIN ojt_plans p ON p.id = t.plan_id
                 WHERE p.department_id IN ({$inClause})",
                $inParams
            ) ?: [];

            $ojtTaskTotal = intval($ojtSummary['total_count'] ?? 0);
            $ojtDone = intval($ojtSummary['done_count'] ?? 0);
            $ojtInProgress = intval($ojtSummary['in_progress_count'] ?? 0);
            $ojtPlanned = intval($ojtSummary['planned_count'] ?? 0);
            $ojtBlocked = intval($ojtSummary['blocked_count'] ?? 0);
            $ojtAverageProgress = round(floatval($ojtSummary['avg_progress'] ?? 0), 1);
        }
        $ojtRate = $this->formatRate($ojtDone, $ojtTaskTotal);

        $skillTargetTotal = 0;
        $skillAcquiredTotal = 0;
        $skillTrackedUsers = 0;
        $skillItemCount = 0;
        if ($this->tableExists('skill_maps')
            && $this->tableExists('skill_map_items')
            && $this->tableExists('user_skill_progress')) {
            $usersByDepartment = $this->db->fetchAll(
                "SELECT department_id, COUNT(*) AS user_count
                 FROM users
                 WHERE IFNULL(is_active, 1) = 1
                   AND department_id IN ({$inClause})
                 GROUP BY department_id",
                $inParams
            ) ?: [];

            $targetsByDepartment = $this->db->fetchAll(
                "SELECT sm.department_id, SUM(i.target_count) AS target_per_user, COUNT(i.id) AS item_count
                 FROM skill_maps sm
                 JOIN skill_map_items i ON i.skill_map_id = sm.id
                 WHERE sm.department_id IN ({$inClause})
                   AND sm.is_current = 1
                 GROUP BY sm.department_id",
                $inParams
            ) ?: [];

            $userCountMap = [];
            foreach ($usersByDepartment as $row) {
                $userCountMap[intval($row['department_id'] ?? 0)] = intval($row['user_count'] ?? 0);
            }
            $targetMap = [];
            foreach ($targetsByDepartment as $row) {
                $deptId = intval($row['department_id'] ?? 0);
                $targetMap[$deptId] = intval($row['target_per_user'] ?? 0);
                $skillItemCount += intval($row['item_count'] ?? 0);
            }

            foreach ($userCountMap as $deptId => $count) {
                $skillTargetTotal += intval($targetMap[$deptId] ?? 0) * intval($count);
            }

            $skillAcquiredRow = $this->db->fetchRow(
                "SELECT SUM(LEAST(i.target_count, IFNULL(usp.acquired_count, 0))) AS total_acquired
                 FROM user_skill_progress usp
                 JOIN users u ON u.id = usp.user_id
                 JOIN skill_map_items i ON i.id = usp.skill_item_id
                 JOIN skill_maps sm ON sm.id = i.skill_map_id
                 WHERE IFNULL(u.is_active, 1) = 1
                   AND u.department_id IN ({$inClause})
                   AND sm.department_id = u.department_id
                   AND sm.is_current = 1",
                $inParams
            ) ?: [];
            $skillAcquiredTotal = intval($skillAcquiredRow['total_acquired'] ?? 0);

            $skillTrackedRow = $this->db->fetchRow(
                "SELECT COUNT(DISTINCT usp.user_id) AS tracked_users
                 FROM user_skill_progress usp
                 JOIN users u ON u.id = usp.user_id
                 JOIN skill_map_items i ON i.id = usp.skill_item_id
                 JOIN skill_maps sm ON sm.id = i.skill_map_id
                 WHERE IFNULL(u.is_active, 1) = 1
                   AND u.department_id IN ({$inClause})
                   AND sm.department_id = u.department_id
                   AND sm.is_current = 1",
                $inParams
            ) ?: [];
            $skillTrackedUsers = intval($skillTrackedRow['tracked_users'] ?? 0);
        }
        $skillRate = $this->formatRate($skillAcquiredTotal, $skillTargetTotal);

        $educationRateComponents = [];
        if ($learningTotal > 0) {
            $educationRateComponents[] = $learningRate;
        }
        if ($ojtTaskTotal > 0) {
            $educationRateComponents[] = $ojtRate;
        }
        if ($skillTargetTotal > 0) {
            $educationRateComponents[] = $skillRate;
        }
        $educationOverallRate = empty($educationRateComponents)
            ? 0.0
            : round(array_sum($educationRateComponents) / count($educationRateComponents), 1);

        $manualRateComponents = [];
        if ($projectTotal > 0) {
            $manualRateComponents[] = $publishRate;
        }
        if ($planTotal > 0) {
            $manualRateComponents[] = $planDoneRate;
        }
        $manualOverallRate = empty($manualRateComponents)
            ? 0.0
            : round(array_sum($manualRateComponents) / count($manualRateComponents), 1);

        $monthStart = date('Y-m-01', strtotime('-5 month'));
        $monthlyRows = $this->db->fetchAll(
            "SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym,
                    COUNT(*) AS created_count,
                    SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END) AS published_count
             FROM projects
             WHERE department_id IN ({$inClause})
               AND created_at >= ?
             GROUP BY DATE_FORMAT(created_at, '%Y-%m')
             ORDER BY ym ASC",
            array_merge($inParams, [$monthStart])
        ) ?: [];

        $monthlyMap = [];
        for ($offset = 5; $offset >= 0; $offset--) {
            $ym = date('Y-m', strtotime('-' . $offset . ' month'));
            $monthlyMap[$ym] = [
                'month' => $ym,
                'created_count' => 0,
                'published_count' => 0
            ];
        }
        foreach ($monthlyRows as $row) {
            $ym = strval($row['ym'] ?? '');
            if (isset($monthlyMap[$ym])) {
                $monthlyMap[$ym]['created_count'] = intval($row['created_count'] ?? 0);
                $monthlyMap[$ym]['published_count'] = intval($row['published_count'] ?? 0);
            }
        }

        return [
            'department' => [
                'id' => intval($department['id'] ?? 0),
                'name' => $department['name'] ?? ''
            ],
            'scope' => [
                'department_ids' => array_map('intval', $scopeIds),
                'department_count' => count($scopeIds),
                'department_names' => $scopeNames
            ],
            'education' => [
                'overall_rate' => $educationOverallRate,
                'active_user_count' => $activeUserCount,
                'learning_rate' => $learningRate,
                'learning' => [
                    'total_assignments' => $learningTotal,
                    'completed_count' => $learningCompleted,
                    'in_progress_count' => $learningInProgress,
                    'not_started_count' => $learningNotStarted,
                    'overdue_count' => $learningOverdue,
                    'due_soon_count' => $learningDueSoon
                ],
                'ojt_rate' => $ojtRate,
                'ojt' => [
                    'plan_count' => $ojtPlanCount,
                    'total_tasks' => $ojtTaskTotal,
                    'done_count' => $ojtDone,
                    'in_progress_count' => $ojtInProgress,
                    'planned_count' => $ojtPlanned,
                    'blocked_count' => $ojtBlocked,
                    'average_progress' => $ojtAverageProgress
                ],
                'skill_rate' => $skillRate,
                'skill' => [
                    'item_count' => $skillItemCount,
                    'tracked_users' => $skillTrackedUsers,
                    'total_target' => $skillTargetTotal,
                    'total_acquired' => $skillAcquiredTotal
                ]
            ],
            'manuals' => [
                'overall_rate' => $manualOverallRate,
                'publish_rate' => $publishRate,
                'plan_done_rate' => $planDoneRate,
                'projects' => [
                    'total_count' => $projectTotal,
                    'published_count' => $projectPublished,
                    'in_progress_count' => $projectInProgress,
                    'draft_count' => $projectDraft,
                    'archived_count' => $projectArchived,
                    'template_count' => $projectTemplate
                ],
                'plans' => [
                    'total_count' => $planTotal,
                    'done_count' => $planDone,
                    'in_progress_count' => $planInProgress,
                    'planned_count' => $planPlanned,
                    'blocked_count' => $planBlocked
                ],
                'monthly' => array_values($monthlyMap)
            ],
            'updated_at' => date('Y-m-d H:i:s')
        ];
    }

    /**
     * 新規Department作成
     */
    public function createDepartment($data)
    {
        // 必須フィールドの検証
        if (empty($data['name'])) {
            throw new Exception('Department名は必須です。');
        }

        if (array_key_exists('parent_id', $data) && $data['parent_id'] !== null && $data['parent_id'] !== '') {
            $parent = $this->db->fetchRow("SELECT id FROM departments WHERE id = ?", [intval($data['parent_id'])]);
            if (!$parent) {
                throw new Exception('指定されたparent organizationが存在しません。');
            }
            $data['parent_id'] = intval($data['parent_id']);
        } else {
            $data['parent_id'] = null;
        }

        $data['approval_route_id'] = $this->normalizeApprovalRouteId($data['approval_route_id'] ?? null);

        // Department名の重複チェック
        $sql = "SELECT id FROM departments WHERE name = ?";
        $existingDepartment = $this->db->fetchRow($sql, [$data['name']]);

        if ($existingDepartment) {
            throw new Exception('このDepartment名は既に使用されています。');
        }

        // Departmentの作成
        $departmentId = $this->db->insert('departments', $data);

        if (!$departmentId) {
            throw new Exception('Departmentの作成に失敗しました。');
        }

        return ['id' => $departmentId, 'message' => 'The department was created.'];
    }

    /**
     * Departmentupdate
     */
    public function updateDepartment($departmentId, $data)
    {
        // Departmentの存在confirmation
        $sql = "SELECT * FROM departments WHERE id = ?";
        $department = $this->db->fetchRow($sql, [$departmentId]);

        if (!$department) {
            throw new Exception('Departmentが見つかりません。');
        }

        // Department名の重複チェック（自分自身は除く）
        if (!empty($data['name']) && $data['name'] !== $department['name']) {
            $sql = "SELECT id FROM departments WHERE name = ? AND id != ?";
            $existingDepartment = $this->db->fetchRow($sql, [$data['name'], $departmentId]);

            if ($existingDepartment) {
                throw new Exception('このDepartment名は既に使用されています。');
            }
        }

        if (array_key_exists('parent_id', $data)) {
            if ($data['parent_id'] === '' || $data['parent_id'] === null) {
                $data['parent_id'] = null;
            } else {
                $parentId = intval($data['parent_id']);
                if ($parentId === intval($departmentId)) {
                    throw new Exception('自身をparent organizationには設定できません。');
                }
                $parent = $this->db->fetchRow("SELECT id FROM departments WHERE id = ?", [$parentId]);
                if (!$parent) {
                    throw new Exception('指定されたparent organizationが存在しません。');
                }
                $this->assertNoCircularParent($departmentId, $parentId);
                $data['parent_id'] = $parentId;
            }
        }

        if (array_key_exists('approval_route_id', $data)) {
            $data['approval_route_id'] = $this->normalizeApprovalRouteId($data['approval_route_id']);
        }

        // update不可フィールドをDelete
        unset($data['id']);
        unset($data['created_at']);

        // Departmentupdate
        $result = $this->db->update('departments', $data, 'id = ?', [$departmentId]);

        if (!$result) {
            throw new Exception('Departmentのupdateに失敗しました。');
        }

        return ['message' => 'The department was updated.'];
    }

    private function normalizeApprovalRouteId($value)
    {
        if ($value === null || $value === '') {
            return null;
        }

        $routeId = intval($value);
        if ($routeId <= 0) {
            return null;
        }

        $route = $this->db->fetchRow("SELECT id, is_active FROM approval_routes WHERE id = ?", [$routeId]);
        if (!$route) {
            throw new Exception('指定されたApproval routeが存在しません。');
        }

        return $routeId;
    }

    public function seedDemoHierarchy()
    {
        $seed = [
            [
                'create_name' => '工程管理部',
                'aliases' => ['工程管理部', '工程管理'],
                'children' => ['生産管理', '物流', '検査']
            ],
            [
                'create_name' => '製造部',
                'aliases' => ['製造部'],
                'children' => ['Assembly', 'Inspection', '加工', '検品', '仕上げ', '準備']
            ]
        ];

        $created = 0;
        foreach ($seed as $definition) {
            $parentId = 0;
            foreach ($definition['aliases'] as $alias) {
                $parent = $this->db->fetchRow("SELECT id FROM departments WHERE name = ? ORDER BY id ASC LIMIT 1", [$alias]);
                if ($parent) {
                    $parentId = intval($parent['id']);
                    break;
                }
            }

            if ($parentId <= 0) {
                $parentId = $this->db->insert('departments', [
                    'name' => $definition['create_name'],
                    'description' => $definition['create_name'] . '（自動作成）',
                    'parent_id' => null
                ]);
                $created++;
            }

            foreach ($definition['children'] as $childName) {
                $child = $this->db->fetchRow("SELECT id FROM departments WHERE name = ? AND parent_id " . ($parentId ? "= ?" : "IS NULL"), $parentId ? [$childName, $parentId] : [$childName]);
                if (!$child) {
                    $this->db->insert('departments', [
                        'name' => $childName,
                        'description' => $childName . '（自動作成）',
                        'parent_id' => $parentId
                    ]);
                    $created++;
                }
            }
        }

        return ['message' => 'The department hierarchy was added.', 'created_count' => $created];
    }

    /**
     * DepartmentDelete
     */
    public function deleteDepartment($departmentId)
    {
        // Departmentの存在confirmation
        $sql = "SELECT * FROM departments WHERE id = ?";
        $department = $this->db->fetchRow($sql, [$departmentId]);

        if (!$department) {
            throw new Exception('Departmentが見つかりません。');
        }

        // 関連するmanualのconfirmation
        $sql = "SELECT COUNT(*) as count FROM projects WHERE department_id = ?";
        $result = $this->db->fetchRow($sql, [$departmentId]);

        if ($result && $result['count'] > 0) {
            throw new Exception('このDepartmentに関連するmanualが存在するためDeleteできません。');
        }

        // 関連するユーザーのconfirmation
        $sql = "SELECT COUNT(*) as count FROM users WHERE department_id = ?";
        $result = $this->db->fetchRow($sql, [$departmentId]);

        if ($result && $result['count'] > 0) {
            throw new Exception('このDepartmentに所属するユーザーが存在するためDeleteできません。');
        }

        try {
            // トランザクション開始
            $this->db->beginTransaction();

            // 関連するTask typeのDelete
            $this->db->delete('task_types', 'department_id = ?', [$departmentId]);

            // DepartmentのDelete
            $result = $this->db->delete('departments', 'id = ?', [$departmentId]);

            if (!$result) {
                throw new Exception('DepartmentのDeleteに失敗しました。');
            }

            // コミット
            $this->db->commit();

            return ['message' => 'The department was deleted.'];
        } catch (Exception $e) {
            // ロールバック
            $this->db->rollback();
            throw $e;
        }
    }

    /**
     * 全Task typeを取得
     */
    public function getAllTasks()
    {
        $sql = "SELECT t.*, d.name as department_name 
                FROM task_types t
                LEFT JOIN departments d ON t.department_id = d.id
                ORDER BY d.name, t.name";
        return $this->db->fetchAll($sql);
    }

    /**
     * Departmentに関連するTask typeを取得
     */
    public function getTasksByDepartment($departmentId)
    {
        $sql = "SELECT * FROM task_types WHERE department_id = ? ORDER BY name";
        return $this->db->fetchAll($sql, [$departmentId]);
    }

    /**
     * Task type詳細を取得
     */
    public function getTask($taskId)
    {
        $sql = "SELECT t.*, d.name as department_name 
                FROM task_types t
                LEFT JOIN departments d ON t.department_id = d.id
                WHERE t.id = ?";
        $task = $this->db->fetchRow($sql, [$taskId]);

        if (!$task) {
            throw new Exception('Task typeが見つかりません。');
        }

        return $task;
    }

    /**
     * 新規Task type作成
     */
    public function createTask($data)
    {
        // 必須フィールドの検証
        if (empty($data['name']) || empty($data['department_id'])) {
            throw new Exception('work type nameとDepartmentIDは必須です。');
        }

        // Departmentの存在confirmation
        $sql = "SELECT id FROM departments WHERE id = ?";
        $department = $this->db->fetchRow($sql, [$data['department_id']]);

        if (!$department) {
            throw new Exception('指定されたDepartmentが存在しません。');
        }

        // work type nameの重複チェック（同じDepartment内で）
        $sql = "SELECT id FROM task_types WHERE name = ? AND department_id = ?";
        $existingTask = $this->db->fetchRow($sql, [$data['name'], $data['department_id']]);

        if ($existingTask) {
            throw new Exception('このwork type nameは既に同じDepartment内で使用されています。');
        }

        // Task typeの作成
        $taskId = $this->db->insert('task_types', $data);

        if (!$taskId) {
            throw new Exception('Task typeの作成に失敗しました。');
        }

        return ['id' => $taskId, 'message' => 'The task type was created.'];
    }

    /**
     * Task typeupdate
     */
    public function updateTask($taskId, $data)
    {
        // Task typeの存在confirmation
        $sql = "SELECT * FROM task_types WHERE id = ?";
        $task = $this->db->fetchRow($sql, [$taskId]);

        if (!$task) {
            throw new Exception('Task typeが見つかりません。');
        }

        // Departmentの変更がある場合は存在confirmation
        if (!empty($data['department_id']) && $data['department_id'] !== $task['department_id']) {
            $sql = "SELECT id FROM departments WHERE id = ?";
            $department = $this->db->fetchRow($sql, [$data['department_id']]);

            if (!$department) {
                throw new Exception('指定されたDepartmentが存在しません。');
            }
        }

        // work type nameの重複チェック（同じDepartment内で、自分自身は除く）
        if (!empty($data['name']) && !empty($data['department_id'])) {
            $departmentId = $data['department_id'];
            $sql = "SELECT id FROM task_types WHERE name = ? AND department_id = ? AND id != ?";
            $existingTask = $this->db->fetchRow($sql, [$data['name'], $departmentId, $taskId]);

            if ($existingTask) {
                throw new Exception('このwork type nameは既に同じDepartment内で使用されています。');
            }
        } else if (!empty($data['name'])) {
            $departmentId = $task['department_id'];
            $sql = "SELECT id FROM task_types WHERE name = ? AND department_id = ? AND id != ?";
            $existingTask = $this->db->fetchRow($sql, [$data['name'], $departmentId, $taskId]);

            if ($existingTask) {
                throw new Exception('このwork type nameは既に同じDepartment内で使用されています。');
            }
        }

        // update不可フィールドをDelete
        unset($data['id']);
        unset($data['created_at']);

        // Task typeupdate
        $result = $this->db->update('task_types', $data, 'id = ?', [$taskId]);

        if (!$result) {
            throw new Exception('Task typeのupdateに失敗しました。');
        }

        return ['message' => 'The task type was updated.'];
    }

    /**
     * Task typeDelete
     */
    public function deleteTask($taskId)
    {
        // Task typeの存在confirmation
        $sql = "SELECT * FROM task_types WHERE id = ?";
        $task = $this->db->fetchRow($sql, [$taskId]);

        if (!$task) {
            throw new Exception('Task typeが見つかりません。');
        }

        // 関連するmanualのconfirmation
        $sql = "SELECT COUNT(*) as count FROM projects WHERE task_type_id = ?";
        $result = $this->db->fetchRow($sql, [$taskId]);

        if ($result && $result['count'] > 0) {
            throw new Exception('このTask typeに関連するmanualが存在するためDeleteできません。');
        }

        // Task typeのDelete
        $result = $this->db->delete('task_types', 'id = ?', [$taskId]);

        if (!$result) {
            throw new Exception('Task typeのDeleteに失敗しました。');
        }

        return ['message' => 'The task type was deleted.'];
    }
}
