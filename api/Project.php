<?php
// Project.php - Manualsクラス

require_once __DIR__ . '/UserDepartmentResolver.php';

class Project
{
    private $db;
    private $departmentResolver;
    private $allowedVisibilities = ['private', 'department', 'selected_users', 'selected_departments', 'company'];

    /**
     * コンストラクタ
     */
    public function __construct($db)
    {
        $this->db = $db;
        $this->departmentResolver = new UserDepartmentResolver($db);
        $this->ensureSchema();
    }

    private function toLocalPath($storedPath)
    {
        if (!$storedPath) {
            return null;
        }

        if (strpos($storedPath, '/') === 0) {
            $basePath = defined('APP_BASE_PATH') ? rtrim(APP_BASE_PATH, '/') : '';
            $trimmed = $storedPath;
            if ($basePath !== '' && strpos($storedPath, $basePath . '/') === 0) {
                $trimmed = substr($storedPath, strlen($basePath));
            }
            return dirname(__DIR__) . $trimmed;
        }

        return $storedPath;
    }

    private function ensureSchema()
    {
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS detailed_description TEXT");
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS tags TEXT");
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS is_template TINYINT(1) DEFAULT 0");
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS template_category VARCHAR(100) NULL");
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS source_template_id INT NULL");
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS visibility ENUM('private','department','selected_users','selected_departments','company') NOT NULL DEFAULT 'department' AFTER status");
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS default_language VARCHAR(16) NOT NULL DEFAULT 'ja' AFTER visibility");
        $this->db->query("ALTER TABLE projects MODIFY COLUMN visibility ENUM('private','department','selected_users','selected_departments','company') NOT NULL DEFAULT 'department'");
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS approval_required TINYINT(1) NOT NULL DEFAULT 0");
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS approval_status ENUM('not_required','draft','pending','approved','rejected') NOT NULL DEFAULT 'not_required'");
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS approval_requested_by INT NULL");
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS approval_requested_at DATETIME NULL");
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS approval_reviewed_by INT NULL");
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS approval_reviewed_at DATETIME NULL");
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS approval_comment TEXT NULL");
        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_steps (
                id INT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                step_time FLOAT NOT NULL DEFAULT 0,
                step_text TEXT NOT NULL,
                ai_title VARCHAR(255) NULL,
                ai_description TEXT NULL,
                ai_requires_review TINYINT(1) NOT NULL DEFAULT 0,
                ai_confidence FLOAT NOT NULL DEFAULT 0,
                ai_video_type VARCHAR(64) NULL,
                ai_source_mode VARCHAR(32) NULL,
                ai_thumbnail_path VARCHAR(255) NULL,
                ai_meta_json LONGTEXT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                created_by INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )
        ");
        $this->db->query("ALTER TABLE project_steps ADD COLUMN IF NOT EXISTS ai_title VARCHAR(255) NULL AFTER step_text");
        $this->db->query("ALTER TABLE project_steps ADD COLUMN IF NOT EXISTS ai_description TEXT NULL AFTER ai_title");
        $this->db->query("ALTER TABLE project_steps ADD COLUMN IF NOT EXISTS ai_requires_review TINYINT(1) NOT NULL DEFAULT 0 AFTER ai_description");
        $this->db->query("ALTER TABLE project_steps ADD COLUMN IF NOT EXISTS ai_confidence FLOAT NOT NULL DEFAULT 0 AFTER ai_requires_review");
        $this->db->query("ALTER TABLE project_steps ADD COLUMN IF NOT EXISTS ai_video_type VARCHAR(64) NULL AFTER ai_confidence");
        $this->db->query("ALTER TABLE project_steps ADD COLUMN IF NOT EXISTS ai_source_mode VARCHAR(32) NULL AFTER ai_video_type");
        $this->db->query("ALTER TABLE project_steps ADD COLUMN IF NOT EXISTS ai_thumbnail_path VARCHAR(255) NULL AFTER ai_source_mode");
        $this->db->query("ALTER TABLE project_steps ADD COLUMN IF NOT EXISTS ai_meta_json LONGTEXT NULL AFTER ai_thumbnail_path");
        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_versions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                changed_by INT NOT NULL,
                change_note VARCHAR(255) DEFAULT NULL,
                snapshot_json LONGTEXT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE CASCADE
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
        $idxProject = $this->db->fetchRow("SELECT COUNT(*) AS cnt FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'project_approval_requests' AND index_name = 'idx_project_approval_project'");
        if (!$idxProject || intval($idxProject['cnt']) === 0) {
            $this->db->query("CREATE INDEX IF NOT EXISTS idx_project_approval_project ON project_approval_requests(project_id)");
        }
        $idxStatus = $this->db->fetchRow("SELECT COUNT(*) AS cnt FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'project_approval_requests' AND index_name = 'idx_project_approval_status'");
        if (!$idxStatus || intval($idxStatus['cnt']) === 0) {
            $this->db->query("CREATE INDEX IF NOT EXISTS idx_project_approval_status ON project_approval_requests(status)");
        }
        $idxCreated = $this->db->fetchRow("SELECT COUNT(*) AS cnt FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'project_approval_requests' AND index_name = 'idx_project_approval_created'");
        if (!$idxCreated || intval($idxCreated['cnt']) === 0) {
            $this->db->query("CREATE INDEX IF NOT EXISTS idx_project_approval_created ON project_approval_requests(created_at)");
        }
        $idxRoute = $this->db->fetchRow("SELECT COUNT(*) AS cnt FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'project_approval_requests' AND index_name = 'idx_project_approval_route'");
        if (!$idxRoute || intval($idxRoute['cnt']) === 0) {
            $this->db->query("CREATE INDEX IF NOT EXISTS idx_project_approval_route ON project_approval_requests(route_id)");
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
        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_access_users (
                project_id INT NOT NULL,
                user_id INT NOT NULL,
                granted_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (project_id, user_id),
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");
        $this->db->query("CREATE INDEX IF NOT EXISTS idx_project_access_user ON project_access_users(user_id)");
        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_access_departments (
                project_id INT NOT NULL,
                department_id INT NOT NULL,
                granted_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (project_id, department_id),
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE,
                FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");
        $this->db->query("CREATE INDEX IF NOT EXISTS idx_project_access_department ON project_access_departments(department_id)");
        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_narrations (
                id INT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                language_code VARCHAR(10) NOT NULL DEFAULT 'ja',
                file_name VARCHAR(255) NOT NULL,
                file_path VARCHAR(255) NOT NULL,
                file_size INT NOT NULL DEFAULT 0,
                created_by INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )
        ");
        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_content_translations (
                id INT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                language_code VARCHAR(16) NOT NULL,
                title VARCHAR(255) NOT NULL,
                description TEXT NULL,
                detailed_description LONGTEXT NULL,
                created_by INT NULL,
                updated_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_project_content_translation (project_id, language_code),
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");
    }

    private function getUserContext($userId)
    {
        if (!$userId) {
            return null;
        }

        $user = $this->db->fetchRow(
            "SELECT id, role, department_id, IFNULL(is_active, 1) AS is_active FROM users WHERE id = ?",
            [intval($userId)]
        );
        if (!$user) {
            return null;
        }
        $rows = $this->departmentResolver->hydrateUsers([$user]);
        return $rows[0] ?? $user;
    }

    private function getUserDepartmentIds($user)
    {
        if (!is_array($user)) {
            return [];
        }
        $ids = $user['department_ids'] ?? [];
        if (!is_array($ids) || empty($ids)) {
            $fallback = intval($user['department_id'] ?? 0);
            return $fallback > 0 ? [$fallback] : [];
        }
        return array_values(array_map('intval', $ids));
    }

    private function userHasDepartment($user, $departmentId)
    {
        $departmentId = intval($departmentId ?? 0);
        if ($departmentId <= 0) {
            return false;
        }

        foreach ($this->getUserDepartmentIds($user) as $candidate) {
            if (intval($candidate) === $departmentId) {
                return true;
            }
        }
        return false;
    }

    private function normalizeLanguageCode($languageCode, $fallback = 'ja')
    {
        $value = trim(str_replace('_', '-', strval($languageCode ?? '')));
        if ($value === '') {
            $value = trim(str_replace('_', '-', strval($fallback ?: 'ja')));
        }
        if ($value === '') {
            $value = 'ja';
        }
        return substr($value, 0, 16);
    }

    private function getProjectTranslationRows($projectId)
    {
        return $this->db->fetchAll(
            "SELECT language_code, title, description, detailed_description
             FROM project_content_translations
             WHERE project_id = ?
             ORDER BY language_code ASC",
            [intval($projectId)]
        ) ?: [];
    }

    private function upsertProjectTranslation($projectId, $languageCode, array $localizedData, $userId)
    {
        $projectId = intval($projectId);
        if ($projectId <= 0) {
            return;
        }

        $language = $this->normalizeLanguageCode($languageCode);
        $title = trim(strval($localizedData['title'] ?? ''));
        if ($title === '') {
            return;
        }

        $payload = [
            'title' => $title,
            'description' => array_key_exists('description', $localizedData) ? $localizedData['description'] : null,
            'detailed_description' => array_key_exists('detailed_description', $localizedData) ? $localizedData['detailed_description'] : null,
            'updated_by' => $userId ? intval($userId) : null
        ];

        $existing = $this->db->fetchRow(
            "SELECT id FROM project_content_translations WHERE project_id = ? AND language_code = ?",
            [$projectId, $language]
        );

        if ($existing) {
            $this->db->update('project_content_translations', $payload, 'project_id = ? AND language_code = ?', [$projectId, $language]);
            return;
        }

        $payload['project_id'] = $projectId;
        $payload['language_code'] = $language;
        $payload['created_by'] = $userId ? intval($userId) : null;
        $this->db->insert('project_content_translations', $payload);
    }

    private function applyProjectTranslations(array $projects, $languageCode)
    {
        if (!$projects) {
            return [];
        }

        $targetLanguage = $this->normalizeLanguageCode($languageCode ?: '');
        if ($targetLanguage === '') {
            return $projects;
        }

        $projectIds = [];
        foreach ($projects as $project) {
            $projectIds[] = intval($project['id'] ?? 0);
        }
        $projectIds = array_values(array_filter(array_unique($projectIds)));

        if (empty($projectIds)) {
            return $projects;
        }

        $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
        $rows = $this->db->fetchAll(
            "SELECT project_id, language_code, title, description, detailed_description
             FROM project_content_translations
             WHERE project_id IN ({$placeholders}) AND language_code = ?",
            array_merge($projectIds, [$targetLanguage])
        ) ?: [];

        $translationMap = [];
        foreach ($rows as $row) {
            $translationMap[intval($row['project_id'])] = $row;
        }

        foreach ($projects as &$project) {
            $defaultLanguage = $this->normalizeLanguageCode($project['default_language'] ?? 'ja');
            $project['default_language'] = $defaultLanguage;
            $project['content_language'] = $defaultLanguage;

            if ($targetLanguage !== $defaultLanguage && isset($translationMap[intval($project['id'] ?? 0)])) {
                $translation = $translationMap[intval($project['id'] ?? 0)];
                $project['title'] = $translation['title'];
                $project['description'] = $translation['description'];
                $project['detailed_description'] = $translation['detailed_description'];
                $project['content_language'] = $targetLanguage;
            }
        }
        unset($project);

        return $projects;
    }

    private function buildProjectAvailableLanguages($projectId, $defaultLanguage, $subtitles = [], $narrations = [])
    {
        $languages = [$this->normalizeLanguageCode($defaultLanguage ?: 'ja')];

        foreach ($this->getProjectTranslationRows($projectId) as $translation) {
            $languages[] = $this->normalizeLanguageCode($translation['language_code'] ?? '');
        }

        foreach ($subtitles as $subtitle) {
            if (!empty($subtitle['language_code'])) {
                $languages[] = $this->normalizeLanguageCode($subtitle['language_code']);
            }
        }

        foreach ($narrations as $narration) {
            if (!empty($narration['language_code'])) {
                $languages[] = $this->normalizeLanguageCode($narration['language_code']);
            }
        }

        $languages = array_values(array_unique(array_filter($languages)));
        sort($languages, SORT_NATURAL);
        return $languages;
    }

    private function normalizeVisibility($visibility)
    {
        return in_array($visibility, $this->allowedVisibilities, true) ? $visibility : 'department';
    }

    private function normalizeScopeDepartmentId($departmentId, $user, $useUserDefault = false)
    {
        if ($departmentId !== null && $departmentId !== '') {
            $value = intval($departmentId);
            if ($value > 0) {
                $department = $this->db->fetchRow("SELECT id FROM departments WHERE id = ?", [$value]);
                if (!$department) {
                    throw new Exception('指定されたDepartmentが存在しません。');
                }
                return $value;
            }
            return null;
        }

        if ($useUserDefault && !empty($user['primary_department_id'])) {
            return intval($user['primary_department_id']);
        }

        if ($useUserDefault && !empty($user['department_id'])) {
            return intval($user['department_id']);
        }

        return null;
    }

    private function normalizeTargetUserIds($userIds, $actorUser, $scopeDepartmentId = null)
    {
        if (!is_array($userIds)) {
            return [];
        }

        $unique = [];
        foreach ($userIds as $userId) {
            $id = intval($userId);
            if ($id > 0) {
                $unique[$id] = true;
            }
        }

        $normalized = array_keys($unique);
        if (empty($normalized)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($normalized), '?'));
        $rawRows = $this->db->fetchAll(
            "SELECT id, department_id, IFNULL(is_active, 1) AS is_active FROM users WHERE id IN ({$placeholders})",
            $normalized
        ) ?: [];

        if (count($rawRows) !== count($normalized)) {
            throw new Exception('指定されたユーザーの一部が存在しません。');
        }

        $rows = $this->departmentResolver->hydrateUsers($rawRows);
        $rowMap = [];
        foreach ($rows as $row) {
            $rowMap[intval($row['id'])] = $row;
        }

        $actorDepartmentIds = !empty($scopeDepartmentId)
            ? [intval($scopeDepartmentId)]
            : $this->getUserDepartmentIds($actorUser);
        $isAdmin = ($actorUser['role'] ?? '') === 'admin';

        foreach ($normalized as $id) {
            $row = $rowMap[$id] ?? null;
            if (!$row || intval($row['is_active'] ?? 0) !== 1) {
                throw new Exception('無効なユーザーは公開subjectに指定できません。');
            }

            if ($isAdmin) {
                continue;
            }

            if (intval($id) === intval($actorUser['id'] ?? 0)) {
                continue;
            }

            $matches = false;
            foreach ($this->getUserDepartmentIds($row) as $departmentId) {
                if (in_array(intval($departmentId), $actorDepartmentIds, true)) {
                    $matches = true;
                    break;
                }
            }

            if (!$matches) {
                throw new Exception('editorは同一Departmentのユーザーのみ公開subjectに指定できます。');
            }
        }

        sort($normalized, SORT_NUMERIC);
        return $normalized;
    }

    private function normalizeTargetDepartmentIds($departmentIds)
    {
        if (!is_array($departmentIds)) {
            return [];
        }

        $unique = [];
        foreach ($departmentIds as $departmentId) {
            $id = intval($departmentId);
            if ($id > 0) {
                $unique[$id] = true;
            }
        }

        $normalized = array_keys($unique);
        if (empty($normalized)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($normalized), '?'));
        $rows = $this->db->fetchAll(
            "SELECT id FROM departments WHERE id IN ({$placeholders})",
            $normalized
        ) ?: [];

        if (count($rows) !== count($normalized)) {
            throw new Exception('指定された組織の一部が存在しません。');
        }

        sort($normalized, SORT_NUMERIC);
        return $normalized;
    }

    private function getProjectAccessUsers($projectId)
    {
        $rows = $this->db->fetchAll(
            "SELECT u.id, u.username, u.full_name, u.department_id, d.name AS department_name
             FROM project_access_users pau
             INNER JOIN users u ON u.id = pau.user_id
             LEFT JOIN departments d ON d.id = u.department_id
             WHERE pau.project_id = ?
            ORDER BY COALESCE(d.name, ''), u.username",
            [intval($projectId)]
        ) ?: [];

        $rows = $this->departmentResolver->hydrateUsers($rows);
        usort($rows, static function ($left, $right) {
            $leftName = trim(strval($left['primary_department_name'] ?? ''));
            $rightName = trim(strval($right['primary_department_name'] ?? ''));
            if ($leftName === $rightName) {
                return strcmp(strval($left['username'] ?? ''), strval($right['username'] ?? ''));
            }
            return strcmp($leftName, $rightName);
        });
        return $rows;
    }

    private function getProjectAccessUserIds($projectId)
    {
        $rows = $this->db->fetchAll(
            "SELECT user_id FROM project_access_users WHERE project_id = ? ORDER BY user_id ASC",
            [intval($projectId)]
        ) ?: [];

        return array_map(function ($row) {
            return intval($row['user_id'] ?? 0);
        }, $rows);
    }

    private function getProjectAccessDepartments($projectId)
    {
        return $this->db->fetchAll(
            "SELECT d.id, d.name, d.parent_id
             FROM project_access_departments pad
             INNER JOIN departments d ON d.id = pad.department_id
             WHERE pad.project_id = ?
             ORDER BY COALESCE(d.name, ''), d.id ASC",
            [intval($projectId)]
        ) ?: [];
    }

    private function getProjectAccessDepartmentIds($projectId)
    {
        $rows = $this->db->fetchAll(
            "SELECT department_id FROM project_access_departments WHERE project_id = ? ORDER BY department_id ASC",
            [intval($projectId)]
        ) ?: [];

        return array_map(function ($row) {
            return intval($row['department_id'] ?? 0);
        }, $rows);
    }

    private function syncProjectAccessUsers($projectId, $visibility, $userIds, $actorUserId)
    {
        $this->db->delete('project_access_users', 'project_id = ?', [intval($projectId)]);

        if ($visibility !== 'selected_users' || empty($userIds)) {
            return;
        }

        foreach ($userIds as $userId) {
            $this->db->insert('project_access_users', [
                'project_id' => intval($projectId),
                'user_id' => intval($userId),
                'granted_by' => $actorUserId ? intval($actorUserId) : null
            ]);
        }
    }

    private function syncProjectAccessDepartments($projectId, $visibility, $departmentIds, $actorUserId)
    {
        $this->db->delete('project_access_departments', 'project_id = ?', [intval($projectId)]);

        if ($visibility !== 'selected_departments' || empty($departmentIds)) {
            return;
        }

        foreach ($departmentIds as $departmentId) {
            $this->db->insert('project_access_departments', [
                'project_id' => intval($projectId),
                'department_id' => intval($departmentId),
                'granted_by' => $actorUserId ? intval($actorUserId) : null
            ]);
        }
    }

    private function buildProjectAccessWhere($userId, $user)
    {
        if (!$user) {
            return ['1 = 0', []];
        }

        if (($user['role'] ?? '') === 'admin') {
            return ['1 = 1', []];
        }

        $departmentIds = $this->getUserDepartmentIds($user);
        if (empty($departmentIds)) {
            $departmentIds = [0];
        }
        $departmentPlaceholders = implode(',', array_fill(0, count($departmentIds), '?'));
        $editorDepartmentSql = "p.department_id IS NOT NULL AND p.department_id IN ({$departmentPlaceholders})";
        $viewerDepartmentSql = "p.visibility = 'department' AND p.department_id IS NOT NULL AND p.department_id IN ({$departmentPlaceholders})";
        $selectedDepartmentSql = "p.visibility = 'selected_departments' AND EXISTS (
                            SELECT 1
                            FROM project_access_departments pad
                            WHERE pad.project_id = p.id
                              AND pad.department_id IN ({$departmentPlaceholders})
                        )";

        $params = [
            intval($userId),
            $user['role'] ?? ''
        ];
        $params = array_merge($params, $departmentIds, [intval($userId)]);
        $params = array_merge($params, $departmentIds, [intval($userId)]);
        $params = array_merge($params, $departmentIds);

        return ["
            (
                p.created_by = ?
                OR (? = 'editor' AND {$editorDepartmentSql})
                OR EXISTS (
                    SELECT 1
                    FROM project_approval_requests r
                    INNER JOIN project_approval_request_steps s ON s.request_id = r.id
                    WHERE r.project_id = p.id
                      AND r.status = 'pending'
                      AND s.status = 'pending'
                      AND s.approver_type = 'user'
                      AND s.approver_user_id = ?
                )
                OR (
                    p.status = 'published'
                    AND (p.approval_required <> 1 OR p.approval_status = 'approved')
                    AND (
                        p.visibility = 'company'
                        OR ({$viewerDepartmentSql})
                        OR (p.visibility = 'selected_users' AND EXISTS (
                            SELECT 1
                            FROM project_access_users pau
                            WHERE pau.project_id = p.id
                              AND pau.user_id = ?
                        ))
                        OR ({$selectedDepartmentSql})
                    )
                )
            )
        ", $params];
    }

    /**
     * 全manualを取得（authorityに基づく）
     */
    public function getAllProjects($userId, $languageCode = null)
    {
        $user = $this->getUserContext($userId);
        if (!$user) {
            throw new Exception('ユーザーが見つかりません。');
        }

        [$whereSql, $params] = $this->buildProjectAccessWhere($userId, $user);

        $sql = "SELECT p.*, d.name as department_name, t.name as task_name, 
                COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) as creator_name,
                IFNULL(ps.step_texts, '') AS step_texts,
                (
                    SELECT COUNT(*)
                    FROM project_access_users pau
                    WHERE pau.project_id = p.id
                ) AS access_user_count,
                (
                    SELECT COUNT(*)
                    FROM project_access_departments pad
                    WHERE pad.project_id = p.id
                ) AS access_department_count
                FROM projects p
                LEFT JOIN departments d ON p.department_id = d.id
                LEFT JOIN task_types t ON p.task_type_id = t.id
                LEFT JOIN users u ON p.created_by = u.id
                LEFT JOIN (
                    SELECT project_id, GROUP_CONCAT(step_text SEPARATOR ' ') AS step_texts
                    FROM project_steps
                    GROUP BY project_id
                ) ps ON ps.project_id = p.id
                WHERE {$whereSql}
                ORDER BY p.created_at DESC";
        $projects = $this->db->fetchAll($sql, $params);
        $projects = $this->attachPreviewMedia($projects);
        return $this->applyProjectTranslations($projects, $languageCode);
    }

    public function countAccessibleByTaskTypeIds(array $taskTypeIds, $userId)
    {
        $normalizedIds = array_values(array_unique(array_filter(array_map('intval', $taskTypeIds), function ($id) {
            return $id > 0;
        })));
        if (empty($normalizedIds)) {
            return [];
        }

        $user = $this->getUserContext($userId);
        if (!$user) {
            throw new Exception('ユーザーが見つかりません。');
        }

        [$whereSql, $params] = $this->buildProjectAccessWhere($userId, $user);
        $placeholders = implode(',', array_fill(0, count($normalizedIds), '?'));
        $rows = $this->db->fetchAll(
            "SELECT p.task_type_id, COUNT(*) AS total
             FROM projects p
             WHERE {$whereSql}
               AND p.task_type_id IN ({$placeholders})
             GROUP BY p.task_type_id",
            array_merge($params, $normalizedIds)
        ) ?: [];

        $counts = [];
        foreach ($rows as $row) {
            $counts[intval($row['task_type_id'] ?? 0)] = intval($row['total'] ?? 0);
        }

        return $counts;
    }

    public function getAccessibleProjectsByTaskTypeIds(array $taskTypeIds, $userId, $languageCode = null, array $options = [])
    {
        $normalizedIds = array_values(array_unique(array_filter(array_map('intval', $taskTypeIds), function ($id) {
            return $id > 0;
        })));
        if (empty($normalizedIds)) {
            return [];
        }

        $user = $this->getUserContext($userId);
        if (!$user) {
            throw new Exception('ユーザーが見つかりません。');
        }

        [$whereSql, $params] = $this->buildProjectAccessWhere($userId, $user);
        $placeholders = implode(',', array_fill(0, count($normalizedIds), '?'));
        $limit = max(1, min(300, intval($options['limit'] ?? 120)));

        $sql = "SELECT p.*, d.name as department_name, t.name as task_name,
                COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) as creator_name,
                IFNULL(ps.step_texts, '') AS step_texts,
                (
                    SELECT COUNT(*)
                    FROM project_access_users pau
                    WHERE pau.project_id = p.id
                ) AS access_user_count,
                (
                    SELECT COUNT(*)
                    FROM project_access_departments pad
                    WHERE pad.project_id = p.id
                ) AS access_department_count
                FROM projects p
                LEFT JOIN departments d ON p.department_id = d.id
                LEFT JOIN task_types t ON p.task_type_id = t.id
                LEFT JOIN users u ON p.created_by = u.id
                LEFT JOIN (
                    SELECT project_id, GROUP_CONCAT(step_text SEPARATOR ' ') AS step_texts
                    FROM project_steps
                    GROUP BY project_id
                ) ps ON ps.project_id = p.id
                WHERE {$whereSql}
                  AND p.task_type_id IN ({$placeholders})
                ORDER BY p.updated_at DESC, p.id DESC
                LIMIT {$limit}";

        $projects = $this->db->fetchAll($sql, array_merge($params, $normalizedIds)) ?: [];
        $projects = $this->attachPreviewMedia($projects);
        return $this->applyProjectTranslations($projects, $languageCode);
    }

    private function attachPreviewMedia($projects)
    {
        if (!$projects || !is_array($projects)) {
            return [];
        }

        $projectIds = [];
        foreach ($projects as $project) {
            $projectIds[] = intval($project['id']);
        }
        $projectIds = array_values(array_unique($projectIds));

        if (empty($projectIds)) {
            return $projects;
        }

        $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
        $sql = "
            SELECT m.project_id, m.file_path, m.file_type
            FROM media_files m
            INNER JOIN (
                SELECT project_id,
                       COALESCE(
                           MIN(CASE WHEN file_type = 'image' THEN id END),
                           MIN(CASE WHEN file_type = 'video' THEN id END),
                           MIN(id)
                       ) AS selected_media_id
                FROM media_files
                WHERE project_id IN ($placeholders)
                GROUP BY project_id
            ) picked ON picked.selected_media_id = m.id
        ";
        $rows = $this->db->fetchAll($sql, $projectIds) ?: [];

        $previewMap = [];
        foreach ($rows as $row) {
            $previewMap[intval($row['project_id'])] = [
                'preview_media_path' => $row['file_path'],
                'preview_media_type' => $row['file_type']
            ];
        }

        foreach ($projects as &$project) {
            $projectId = intval($project['id']);
            if (isset($previewMap[$projectId])) {
                $project['preview_media_path'] = $previewMap[$projectId]['preview_media_path'];
                $project['preview_media_type'] = $previewMap[$projectId]['preview_media_type'];
            } else {
                $project['preview_media_path'] = null;
                $project['preview_media_type'] = null;
            }
        }
        unset($project);

        return $projects;
    }

    private function loadRawProjectMedia($projectId)
    {
        return $this->db->fetchAll("SELECT * FROM media_files WHERE project_id = ?", [intval($projectId)]) ?: [];
    }

    private function loadAccessibleProjectMedia($projectId, array $rawMedia)
    {
        if (empty($rawMedia)) {
            return ['media' => [], 'missing' => []];
        }

        if (!class_exists('Media')) {
            require_once __DIR__ . '/Media.php';
        }

        try {
            $mediaApi = new Media($this->db);
            $accessibleMedia = $mediaApi->getMediaByProject(intval($projectId));
        } catch (Throwable $error) {
            $accessibleMedia = [];
        }

        $accessibleIds = [];
        foreach ($accessibleMedia as $media) {
            $accessibleIds[intval($media['id'] ?? 0)] = true;
        }

        $missingMedia = [];
        foreach ($rawMedia as $media) {
            $mediaId = intval($media['id'] ?? 0);
            if ($mediaId > 0 && !isset($accessibleIds[$mediaId])) {
                $missingMedia[] = $media;
            }
        }

        return [
            'media' => $accessibleMedia,
            'missing' => $missingMedia
        ];
    }

    private function attachProjectMedia(array $project): array
    {
        $projectId = intval($project['id'] ?? 0);
        $rawMedia = $this->loadRawProjectMedia($projectId);
        $accessible = $this->loadAccessibleProjectMedia($projectId, $rawMedia);

        $project['media'] = $accessible['media'];
        $project['media_record_count'] = count($rawMedia);
        $project['missing_media_count'] = count($accessible['missing']);
        $project['missing_media_files'] = array_map(static function ($media): array {
            return [
                'id' => intval($media['id'] ?? 0),
                'file_name' => strval($media['file_name'] ?? ''),
                'file_path' => strval($media['file_path'] ?? '')
            ];
        }, $accessible['missing']);

        return $project;
    }

    /**
     * manual詳細を取得
     */
    public function getProject($projectId, $userId = null, $languageCode = null)
    {
        if ($userId !== null) {
            if (!class_exists('AccessControl')) {
                require_once __DIR__ . '/AccessControl.php';
            }
            $access = new AccessControl($this->db);
            if (!$access->canViewProject($userId, $projectId)) {
                throw new Exception('このmanualをViewするauthorityがありません。');
            }
        }

        $sql = "SELECT p.*, d.name as department_name, d.approval_route_id as department_approval_route_id,
                ar.name as department_approval_route_name, t.name as task_name, 
                COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) as creator_name
                FROM projects p
                LEFT JOIN departments d ON p.department_id = d.id
                LEFT JOIN approval_routes ar ON ar.id = d.approval_route_id
                LEFT JOIN task_types t ON p.task_type_id = t.id
                LEFT JOIN users u ON p.created_by = u.id
                WHERE p.id = ?";

        $project = $this->db->fetchRow($sql, [$projectId]);

        if (!$project) {
            throw new Exception('The manual could not be found.');
        }

        $project = $this->attachProjectMedia($project);

        // manualに関連する要素を取得
        $sql = "SELECT * FROM elements WHERE project_id = ?";
        $elements = $this->db->fetchAll($sql, [$projectId]);
        $project['elements'] = $elements;

        $project['steps'] = $this->db->fetchAll("SELECT * FROM project_steps WHERE project_id = ? ORDER BY sort_order ASC, step_time ASC", [$projectId]) ?: [];
        $project['subtitles'] = $this->db->fetchAll("SELECT * FROM project_subtitles WHERE project_id = ? ORDER BY language_code, start_time ASC", [$projectId]) ?: [];
        $project['quizzes'] = $this->db->fetchAll("SELECT * FROM project_quizzes WHERE project_id = ? ORDER BY sort_order ASC, id ASC", [$projectId]) ?: [];
        $project['narrations'] = $this->db->fetchAll("SELECT * FROM project_narrations WHERE project_id = ? ORDER BY created_at DESC", [$projectId]) ?: [];
        $project['access_user_ids'] = $this->getProjectAccessUserIds($projectId);
        $project['access_users'] = $this->getProjectAccessUsers($projectId);
        $project['access_user_count'] = count($project['access_user_ids']);
        $project['access_department_ids'] = $this->getProjectAccessDepartmentIds($projectId);
        $project['access_departments'] = $this->getProjectAccessDepartments($projectId);
        $project['access_department_count'] = count($project['access_department_ids']);
        $project['translations'] = $this->getProjectTranslationRows($projectId);
        $project['available_languages'] = $this->buildProjectAvailableLanguages(
            $projectId,
            $project['default_language'] ?? 'ja',
            $project['subtitles'],
            $project['narrations']
        );

        $project['approval_can_review'] = 0;
        $project['approval_current_step_order'] = null;
        $project['approval_current_step_name'] = null;
        $project['approval_current_step_approver_type'] = null;
        $project['approval_current_step_approver_user_name'] = null;

        if (intval($project['approval_required'] ?? 0) === 1 && ($project['approval_status'] ?? '') === 'pending') {
            $pendingRequest = $this->db->fetchRow(
                "SELECT id, current_step_order FROM project_approval_requests WHERE project_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1",
                [intval($projectId)]
            );
            if ($pendingRequest) {
                $approvalFlow = $this->getApprovalFlow();
                $step = $approvalFlow->getCurrentPendingStep($pendingRequest['id']);
                if ($step) {
                    $project['approval_current_step_order'] = intval($step['step_order'] ?? 0);
                    $project['approval_current_step_name'] = $step['step_name'] ?? null;
                    $project['approval_current_step_approver_type'] = $step['approver_type'] ?? null;
                    $project['approval_current_step_approver_user_name'] = $step['approver_user_name'] ?? null;
                    if ($userId !== null && $approvalFlow->isUserStepApprover($userId, $step)) {
                        $project['approval_can_review'] = 1;
                    }
                }
            }
        }

        $translated = $this->applyProjectTranslations([$project], $languageCode);
        return $translated[0];
    }

    /**
     * New manual作成
     */
    public function createProject($data)
    {
        if (empty($data['title'])) {
            throw new Exception('Titleは必須です。');
        }

        $createdBy = intval($data['created_by'] ?? 0);
        $creator = $this->getUserContext($createdBy);
        if (!$creator || intval($creator['is_active'] ?? 0) !== 1) {
            throw new Exception('作成ユーザーが見つかりません。');
        }

        $isAdmin = ($creator['role'] ?? '') === 'admin';
        $contentLanguage = $this->normalizeLanguageCode($data['content_language_code'] ?? 'ja');
        $defaultLanguage = $this->normalizeLanguageCode($data['default_language'] ?? $contentLanguage);
        $visibility = $this->normalizeVisibility($data['visibility'] ?? 'department');
        $data['visibility'] = $visibility;
        $data['default_language'] = $defaultLanguage;
        $data['department_id'] = $this->normalizeScopeDepartmentId($data['department_id'] ?? null, $creator, true);

        if ($contentLanguage !== $defaultLanguage) {
            throw new Exception('New時のDefault languageは現在入力しているlanguageと同じにしてください。別languageは作成後に追加してください。');
        }

        if ($visibility === 'department' && empty($data['department_id'])) {
            throw new Exception('Department内公開を選ぶ場合はDepartmentを設定してください。');
        }

        if (!empty($data['task_type_id'])) {
            $taskType = $this->db->fetchRow("SELECT id FROM task_types WHERE id = ?", [$data['task_type_id']]);
            if (!$taskType) {
                throw new Exception('指定されたTask typeが存在しません。');
            }
        }

        $accessUserIds = $this->normalizeTargetUserIds($data['access_user_ids'] ?? [], $creator, $data['department_id'] ?? null);
        if ($visibility === 'selected_users' && empty($accessUserIds)) {
            throw new Exception('特定ユーザー公開を選ぶ場合は公開subjectユーザーを指定してください。');
        }
        $accessDepartmentIds = $this->normalizeTargetDepartmentIds($data['access_department_ids'] ?? []);
        if ($visibility === 'selected_departments' && empty($accessDepartmentIds)) {
            throw new Exception('特定組織公開を選ぶ場合は公開subject組織を指定してください。');
        }

        if (array_key_exists('approval_required', $data)) {
            $approvalRequired = !empty($data['approval_required']) ? 1 : 0;
        } else {
            $approvalRequired = $this->getApprovalFlow()->getDefaultApprovalRequired() ? 1 : 0;
        }
        $status = $data['status'] ?? 'draft';
        $data['approval_required'] = $approvalRequired;

        if ($approvalRequired) {
            if ($status === 'published' && !$isAdmin) {
                throw new Exception('Approval flowが有効なため、承認完了前は公開できません。');
            }
            if ($status === 'published' && $isAdmin) {
                $data['approval_status'] = 'approved';
                $data['approval_reviewed_by'] = $createdBy;
                $data['approval_reviewed_at'] = date('Y-m-d H:i:s');
                $data['approval_comment'] = 'administratorにより即時公開';
            } else {
                $data['approval_status'] = 'draft';
            }
        } else {
            $data['approval_status'] = 'not_required';
            $data['approval_requested_by'] = null;
            $data['approval_requested_at'] = null;
            $data['approval_reviewed_by'] = null;
            $data['approval_reviewed_at'] = null;
            $data['approval_comment'] = null;
        }

        unset($data['access_user_ids']);
        unset($data['access_department_ids']);
        unset($data['content_language_code']);

        $this->db->beginTransaction();
        try {
            $projectId = $this->db->insert('projects', $data);
            if (!$projectId) {
                throw new Exception('manualの作成に失敗しました。');
            }

            if ($contentLanguage !== $defaultLanguage) {
                $this->upsertProjectTranslation($projectId, $contentLanguage, [
                    'title' => $data['title'] ?? '',
                    'description' => $data['description'] ?? null,
                    'detailed_description' => $data['detailed_description'] ?? null
                ], $createdBy);
            }

            $this->syncProjectAccessUsers($projectId, $visibility, $accessUserIds, $createdBy);
            $this->syncProjectAccessDepartments($projectId, $visibility, $accessDepartmentIds, $createdBy);
            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollback();
            throw $e;
        }

        return ['id' => $projectId, 'message' => 'manualが作成されました。'];
    }

    /**
     * manualupdate
     */
    public function updateProject($projectId, $data, $userId)
    {
        $project = $this->db->fetchRow("SELECT * FROM projects WHERE id = ?", [$projectId]);

        if (!$project) {
            throw new Exception('The manual could not be found.');
        }

        $user = $this->getUserContext($userId);
        if (!$user) {
            throw new Exception('ユーザーが見つかりません。');
        }

        if (intval($project['created_by']) !== intval($userId) && ($user['role'] ?? '') !== 'admin') {
            throw new Exception('このmanualをEditするauthorityがありません。');
        }

        $isAdmin = ($user['role'] ?? '') === 'admin';
        $defaultLanguage = $this->normalizeLanguageCode($project['default_language'] ?? 'ja');
        $contentLanguage = $this->normalizeLanguageCode($data['content_language_code'] ?? $defaultLanguage, $defaultLanguage);
        $visibility = $this->normalizeVisibility($data['visibility'] ?? ($project['visibility'] ?? 'department'));
        $data['visibility'] = $visibility;
        $data['default_language'] = $defaultLanguage;
        $data['department_id'] = array_key_exists('department_id', $data)
            ? $this->normalizeScopeDepartmentId($data['department_id'], $user, false)
            : ($project['department_id'] !== null && $project['department_id'] !== '' ? intval($project['department_id']) : null);

        if ($visibility === 'department' && empty($data['department_id'])) {
            throw new Exception('Department内公開を選ぶ場合はDepartmentを設定してください。');
        }

        if (!empty($data['task_type_id'])) {
            $taskType = $this->db->fetchRow("SELECT id FROM task_types WHERE id = ?", [$data['task_type_id']]);
            if (!$taskType) {
                throw new Exception('指定されたTask typeが存在しません。');
            }
        }

        $accessUserIds = $this->normalizeTargetUserIds($data['access_user_ids'] ?? $this->getProjectAccessUserIds($projectId), $user, $data['department_id'] ?? null);
        if ($visibility === 'selected_users' && empty($accessUserIds)) {
            throw new Exception('特定ユーザー公開を選ぶ場合は公開subjectユーザーを指定してください。');
        }
        $accessDepartmentIds = $this->normalizeTargetDepartmentIds($data['access_department_ids'] ?? $this->getProjectAccessDepartmentIds($projectId));
        if ($visibility === 'selected_departments' && empty($accessDepartmentIds)) {
            throw new Exception('特定組織公開を選ぶ場合は公開subject組織を指定してください。');
        }

        $localizedData = [
            'title' => trim(strval($data['title'] ?? $project['title'] ?? '')),
            'description' => array_key_exists('description', $data) ? $data['description'] : ($project['description'] ?? null),
            'detailed_description' => array_key_exists('detailed_description', $data) ? $data['detailed_description'] : ($project['detailed_description'] ?? null)
        ];

        if ($contentLanguage !== $defaultLanguage) {
            unset($data['title'], $data['description'], $data['detailed_description']);
        }

        // 承認関連フィールドは専用APIでのみupdate
        unset($data['approval_status']);
        unset($data['approval_requested_by']);
        unset($data['approval_requested_at']);
        unset($data['approval_reviewed_by']);
        unset($data['approval_reviewed_at']);
        unset($data['approval_comment']);

        $incomingApprovalRequired = array_key_exists('approval_required', $data)
            ? (intval($data['approval_required']) === 1 ? 1 : 0)
            : (intval($project['approval_required'] ?? 0) === 1 ? 1 : 0);
        $targetStatus = $data['status'] ?? $project['status'];
        $currentApprovalStatus = $project['approval_status'] ?? 'not_required';
        $nextApprovalStatus = $currentApprovalStatus;

        if ($incomingApprovalRequired) {
            if (intval($project['approval_required'] ?? 0) !== 1) {
                $nextApprovalStatus = 'draft';
            }

            if (!$isAdmin && $currentApprovalStatus === 'approved' && $this->hasApprovalRelevantChanges($data)) {
                $nextApprovalStatus = 'draft';
                $targetStatus = 'draft';
                $data['status'] = 'draft';
            }

            if ($targetStatus === 'published' && !$isAdmin && $nextApprovalStatus !== 'approved') {
                throw new Exception('承認が完了していないため公開できません。Submit approval requestしてください。');
            }

            if ($targetStatus === 'published' && $isAdmin && $nextApprovalStatus !== 'approved') {
                $nextApprovalStatus = 'approved';
                $data['approval_reviewed_by'] = $userId;
                $data['approval_reviewed_at'] = date('Y-m-d H:i:s');
                $data['approval_comment'] = 'administratorが公開時に承認';
            }

            $data['approval_required'] = 1;
            $data['approval_status'] = $nextApprovalStatus;
            if ($nextApprovalStatus !== 'approved' && !array_key_exists('approval_reviewed_by', $data)) {
                $data['approval_reviewed_by'] = null;
                $data['approval_reviewed_at'] = null;
            }
        } else {
            $data['approval_required'] = 0;
            $data['approval_status'] = 'not_required';
            $data['approval_requested_by'] = null;
            $data['approval_requested_at'] = null;
            $data['approval_reviewed_by'] = null;
            $data['approval_reviewed_at'] = null;
            $data['approval_comment'] = null;
        }

        // Change historyスナップショットをSave
        $snapshot = $this->getProject($projectId, $userId);
        $this->db->insert('project_versions', [
            'project_id' => $projectId,
            'changed_by' => $userId,
            'change_note' => $data['change_note'] ?? null,
            'snapshot_json' => json_encode($snapshot, JSON_UNESCAPED_UNICODE)
        ]);

        // update不可フィールドをDelete
        unset($data['id']);
        unset($data['created_by']);
        unset($data['created_at']);
        unset($data['change_note']);
        unset($data['access_user_ids']);
        unset($data['access_department_ids']);
        unset($data['content_language_code']);

        $this->db->beginTransaction();
        try {
            $result = $this->db->update('projects', $data, 'id = ?', [$projectId]);
            if (!$result) {
                throw new Exception('manualのupdateに失敗しました。');
            }

            if ($contentLanguage !== $defaultLanguage) {
                $this->upsertProjectTranslation($projectId, $contentLanguage, $localizedData, $userId);
            }

            $this->syncProjectAccessUsers($projectId, $visibility, $accessUserIds, $userId);
            $this->syncProjectAccessDepartments($projectId, $visibility, $accessDepartmentIds, $userId);
            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollback();
            throw $e;
        }

        return ['message' => 'manualがupdateされました。'];
    }

    public function submitApprovalRequest($projectId, $userId, $data = [])
    {
        if (!$this->canManageProject($userId, $projectId)) {
            throw new Exception('このmanualの承認申請を行うauthorityがありません。');
        }

        $project = $this->db->fetchRow("SELECT id, title, status, approval_required, department_id FROM projects WHERE id = ?", [$projectId]);
        if (!$project) {
            throw new Exception('The manual could not be found.');
        }
        if (intval($project['approval_required'] ?? 0) !== 1) {
            throw new Exception('このmanualはApproval flowが無効です。');
        }

        $existingPending = $this->db->fetchRow(
            "SELECT id FROM project_approval_requests WHERE project_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1",
            [intval($projectId)]
        );
        if ($existingPending) {
            throw new Exception('このmanualは既に承認待ちです。');
        }

        $comment = trim(strval($data['comment'] ?? ''));
        $now = date('Y-m-d H:i:s');
        $approvalFlow = $this->getApprovalFlow();
        $route = $approvalFlow->resolveRouteWithSteps($project['department_id'] ?? null);
        $routeId = intval($route['route_id'] ?? 0);
        $steps = is_array($route['steps'] ?? null) ? $route['steps'] : [];
        if (!$steps) {
            $steps = [[
                'step_order' => 1,
                'step_name' => 'administrator承認',
                'approver_type' => 'admin',
                'approver_user_id' => null
            ]];
        }

        $this->db->beginTransaction();
        try {
            $updatePayload = [
                'approval_status' => 'pending',
                'approval_requested_by' => intval($userId),
                'approval_requested_at' => $now,
                'approval_reviewed_by' => null,
                'approval_reviewed_at' => null,
                'approval_comment' => $comment !== '' ? $comment : null
            ];
            if (($project['status'] ?? 'draft') === 'published') {
                $updatePayload['status'] = 'draft';
            }
            $this->db->update('projects', $updatePayload, 'id = ?', [$projectId]);

            $requestId = $this->db->insert('project_approval_requests', [
                'project_id' => intval($projectId),
                'requested_by' => intval($userId),
                'route_id' => $routeId > 0 ? $routeId : null,
                'current_step_order' => 1,
                'status' => 'pending',
                'request_comment' => $comment !== '' ? $comment : null
            ]);

            foreach ($steps as $step) {
                $this->db->insert('project_approval_request_steps', [
                    'request_id' => intval($requestId),
                    'project_id' => intval($projectId),
                    'step_order' => intval($step['step_order'] ?? 1),
                    'step_name' => $step['step_name'] ?? null,
                    'approver_type' => $step['approver_type'] ?? 'admin',
                    'approver_user_id' => $step['approver_user_id'] ?? null,
                    'status' => 'pending'
                ]);
            }

            $this->db->commit();
            $this->notifyCurrentApprovalStep($projectId, $project['title'] ?? ('manual#' . intval($projectId)), $requestId, $userId);
            return [
                'message' => 'Submit approval requestしました。',
                'project_id' => intval($projectId),
                'approval_status' => 'pending',
                'request_id' => intval($requestId),
                'route_id' => $routeId > 0 ? $routeId : null,
                'step_count' => count($steps)
            ];
        } catch (Exception $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    public function reviewApprovalRequest($projectId, $reviewerId, $decision, $data = [])
    {
        $project = $this->db->fetchRow(
            "SELECT id, title, approval_required, approval_requested_by, approval_status FROM projects WHERE id = ?",
            [$projectId]
        );
        if (!$project) {
            throw new Exception('The manual could not be found.');
        }
        if (intval($project['approval_required'] ?? 0) !== 1) {
            throw new Exception('このmanualはApproval flowが無効です。');
        }

        $decision = strtolower(trim(strval($decision)));
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new Exception('承認resultが不正です。');
        }

        $finalStatus = $decision === 'approve' ? 'approved' : 'rejected';
        $reviewComment = trim(strval($data['comment'] ?? ''));
        $now = date('Y-m-d H:i:s');

        $pendingRequest = $this->db->fetchRow(
            "SELECT * FROM project_approval_requests WHERE project_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1",
            [$projectId]
        );
        if (!$pendingRequest) {
            throw new Exception('承認待ちの申請がありません。');
        }

        $approvalFlow = $this->getApprovalFlow();
        $currentStep = $approvalFlow->getCurrentPendingStep($pendingRequest['id']);
        if (!$currentStep) {
            $this->db->insert('project_approval_request_steps', [
                'request_id' => intval($pendingRequest['id']),
                'project_id' => intval($projectId),
                'step_order' => 1,
                'step_name' => 'administrator承認',
                'approver_type' => 'admin',
                'approver_user_id' => null,
                'status' => 'pending'
            ]);
            $currentStep = $approvalFlow->getCurrentPendingStep($pendingRequest['id']);
            if (!$currentStep) {
                throw new Exception('Approval step情報が見つかりません。');
            }
        }

        if (!$approvalFlow->isUserStepApprover($reviewerId, $currentStep)) {
            throw new Exception('現在ステップの承認authorityがありません。');
        }

        $this->db->beginTransaction();
        try {
            $this->db->update('project_approval_request_steps', [
                'status' => $finalStatus,
                'reviewed_by' => intval($reviewerId),
                'reviewed_at' => $now,
                'review_comment' => $reviewComment !== '' ? $reviewComment : null
            ], 'id = ?', [intval($currentStep['id'])]);

            if ($decision === 'reject') {
                $this->db->update('project_approval_request_steps', [
                    'status' => 'skipped'
                ], 'request_id = ? AND status = ? AND step_order > ?', [
                    intval($pendingRequest['id']),
                    'pending',
                    intval($currentStep['step_order'])
                ]);

                $this->db->update('project_approval_requests', [
                    'status' => 'rejected',
                    'current_step_order' => intval($currentStep['step_order']),
                    'review_comment' => $reviewComment !== '' ? $reviewComment : null,
                    'reviewed_by' => intval($reviewerId),
                    'reviewed_at' => $now
                ], 'id = ?', [intval($pendingRequest['id'])]);

                $this->db->update('projects', [
                    'approval_status' => 'rejected',
                    'approval_reviewed_by' => intval($reviewerId),
                    'approval_reviewed_at' => $now,
                    'approval_comment' => $reviewComment !== '' ? $reviewComment : null,
                    'status' => 'draft'
                ], 'id = ?', [$projectId]);

                $this->db->commit();
                $this->notifyApprovalOutcome(
                    $projectId,
                    $project['title'] ?? ('manual#' . intval($projectId)),
                    intval($project['approval_requested_by'] ?? 0),
                    'rejected',
                    $reviewComment,
                    $reviewerId
                );
                return [
                    'message' => 'remandしました。',
                    'project_id' => intval($projectId),
                    'approval_status' => 'rejected',
                    'current_step_order' => intval($currentStep['step_order'])
                ];
            }

            $nextStep = $this->db->fetchRow("
                SELECT id, step_order
                FROM project_approval_request_steps
                WHERE request_id = ? AND status = 'pending'
                ORDER BY step_order ASC
                LIMIT 1
            ", [intval($pendingRequest['id'])]);

            if ($nextStep) {
                $this->db->update('project_approval_requests', [
                    'current_step_order' => intval($nextStep['step_order'])
                ], 'id = ?', [intval($pendingRequest['id'])]);

                $this->db->update('projects', [
                    'approval_status' => 'pending',
                    'approval_comment' => $reviewComment !== '' ? $reviewComment : null
                ], 'id = ?', [$projectId]);

                $this->db->commit();
                $this->notifyCurrentApprovalStep(
                    $projectId,
                    $project['title'] ?? ('manual#' . intval($projectId)),
                    intval($pendingRequest['id']),
                    $reviewerId
                );
                return [
                    'message' => '承認しました。次ステップへ進みました。',
                    'project_id' => intval($projectId),
                    'approval_status' => 'pending',
                    'current_step_order' => intval($nextStep['step_order'])
                ];
            } else {
                $this->db->update('project_approval_requests', [
                    'status' => 'approved',
                    'current_step_order' => intval($currentStep['step_order']),
                    'review_comment' => $reviewComment !== '' ? $reviewComment : null,
                    'reviewed_by' => intval($reviewerId),
                    'reviewed_at' => $now
                ], 'id = ?', [intval($pendingRequest['id'])]);

                $this->db->update('projects', [
                    'approval_status' => 'approved',
                    'approval_reviewed_by' => intval($reviewerId),
                    'approval_reviewed_at' => $now,
                    'approval_comment' => $reviewComment !== '' ? $reviewComment : null,
                    'status' => 'published'
                ], 'id = ?', [$projectId]);

                $this->db->commit();
                $this->notifyApprovalOutcome(
                    $projectId,
                    $project['title'] ?? ('manual#' . intval($projectId)),
                    intval($project['approval_requested_by'] ?? 0),
                    'approved',
                    $reviewComment,
                    $reviewerId
                );
                return [
                    'message' => '承認しました。公開Statusにupdateしました。',
                    'project_id' => intval($projectId),
                    'approval_status' => 'approved'
                ];
            }
        } catch (Exception $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    public function getApprovalQueue($userId, $filters = [])
    {
        $userRole = $this->getUserRole($userId);
        if (!$userRole) {
            throw new Exception('ユーザーが見つかりません。');
        }

        $status = strtolower(trim(strval($filters['status'] ?? 'pending')));
        $allowed = ['pending', 'approved', 'rejected', 'draft', 'all'];
        if (!in_array($status, $allowed, true)) {
            $status = 'pending';
        }

        if ($status === 'pending') {
            $where = ["r.status = 'pending'"];
            $params = [];
            if ($userRole !== 'admin') {
                $where[] = "s.approver_type = 'user' AND s.approver_user_id = ?";
                $params[] = intval($userId);
            }

            $sql = "
                SELECT p.id, p.title, p.status, p.approval_status,
                       d.name AS department_name,
                       COALESCE(NULLIF(TRIM(creator.full_name), ''), creator.username) AS creator_name,
                       COALESCE(NULLIF(TRIM(req.full_name), ''), req.username) AS requested_by_name,
                       r.id AS request_id, r.created_at AS requested_at, r.current_step_order,
                       r.route_id, ar.name AS route_name,
                       s.step_order AS current_step, s.step_name AS current_step_name, s.approver_type, s.approver_user_id,
                       COALESCE(NULLIF(TRIM(su.full_name), ''), su.username) AS approver_user_name
                FROM project_approval_requests r
                INNER JOIN projects p ON p.id = r.project_id
                LEFT JOIN departments d ON d.id = p.department_id
                LEFT JOIN users creator ON creator.id = p.created_by
                LEFT JOIN users req ON req.id = r.requested_by
                LEFT JOIN approval_routes ar ON ar.id = r.route_id
                LEFT JOIN project_approval_request_steps s
                    ON s.request_id = r.id AND s.step_order = r.current_step_order
                LEFT JOIN users su ON su.id = s.approver_user_id
                WHERE " . implode(' AND ', $where) . "
                ORDER BY r.created_at DESC, r.id DESC
            ";

            return $this->db->fetchAll($sql, $params) ?: [];
        }

        if ($userRole !== 'admin') {
            throw new Exception('この一覧はadministratorのみViewできます。');
        }

        $where = ["p.approval_required = 1"];
        $params = [];
        if ($status !== 'all') {
            $where[] = "p.approval_status = ?";
            $params[] = $status;
        }
        $sql = "
            SELECT p.id, p.title, p.status, p.approval_status, p.approval_requested_at, p.approval_reviewed_at,
                   d.name AS department_name,
                   COALESCE(NULLIF(TRIM(creator.full_name), ''), creator.username) AS creator_name,
                   COALESCE(NULLIF(TRIM(req.full_name), ''), req.username) AS requested_by_name
            FROM projects p
            LEFT JOIN departments d ON d.id = p.department_id
            LEFT JOIN users creator ON creator.id = p.created_by
            LEFT JOIN users req ON req.id = p.approval_requested_by
            WHERE " . implode(' AND ', $where) . "
            ORDER BY p.approval_status = 'pending' DESC, p.approval_requested_at DESC, p.updated_at DESC
        ";

        return $this->db->fetchAll($sql, $params) ?: [];
    }

    public function getApprovalHistory($projectId, $userId)
    {
        if (!$this->canManageProject($userId, $projectId) && $this->getUserRole($userId) !== 'admin') {
            throw new Exception('このmanualのApproval historyをViewするauthorityがありません。');
        }

        $sql = "
            SELECT r.id AS request_id, r.project_id, r.status AS request_status, r.request_comment,
                   r.review_comment AS request_review_comment, r.created_at AS request_created_at, r.reviewed_at AS request_reviewed_at,
                   COALESCE(NULLIF(TRIM(req.full_name), ''), req.username) AS requested_by_name,
                   COALESCE(NULLIF(TRIM(rev.full_name), ''), rev.username) AS reviewed_by_name,
                   s.step_order, s.step_name, s.approver_type, s.approver_user_id,
                   COALESCE(NULLIF(TRIM(au.full_name), ''), au.username) AS approver_user_name,
                   s.status, s.review_comment, s.reviewed_at,
                   COALESCE(NULLIF(TRIM(sr.full_name), ''), sr.username) AS step_reviewed_by_name
            FROM project_approval_requests r
            LEFT JOIN project_approval_request_steps s ON s.request_id = r.id
            LEFT JOIN users req ON req.id = r.requested_by
            LEFT JOIN users rev ON rev.id = r.reviewed_by
            LEFT JOIN users au ON au.id = s.approver_user_id
            LEFT JOIN users sr ON sr.id = s.reviewed_by
            WHERE r.project_id = ?
            ORDER BY r.id DESC, s.step_order ASC
            LIMIT 100
        ";

        return $this->db->fetchAll($sql, [intval($projectId)]) ?: [];
    }

    public function getVersions($projectId)
    {
        return $this->db->fetchAll("
            SELECT v.id, v.project_id, v.changed_by, v.change_note, v.created_at,
                   COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS changed_by_name
            FROM project_versions v
            LEFT JOIN users u ON u.id = v.changed_by
            WHERE v.project_id = ?
            ORDER BY v.created_at DESC
        ", [$projectId]);
    }

    private function canManageProject($userId, $projectId)
    {
        if (!$userId) {
            return false;
        }

        if (!class_exists('AccessControl')) {
            require_once __DIR__ . '/AccessControl.php';
        }
        $access = new AccessControl($this->db);
        return $access->canManageProject($userId, $projectId);
    }

    private function getUserRole($userId)
    {
        if (!$userId) {
            return null;
        }
        $row = $this->db->fetchRow("SELECT role FROM users WHERE id = ?", [intval($userId)]);
        return $row['role'] ?? null;
    }

    private function getApprovalFlow()
    {
        if (!class_exists('ApprovalFlow')) {
            require_once __DIR__ . '/ApprovalFlow.php';
        }
        return new ApprovalFlow($this->db);
    }

    private function getNotificationCenter()
    {
        if (!class_exists('NotificationCenter')) {
            require_once __DIR__ . '/NotificationCenter.php';
        }
        return new NotificationCenter($this->db);
    }

    private function resolveApprovalRecipientsByStep($step)
    {
        if (!$step || !is_array($step)) {
            return [];
        }

        $type = $step['approver_type'] ?? 'admin';
        if ($type === 'user' && !empty($step['approver_user_id'])) {
            return [intval($step['approver_user_id'])];
        }

        $rows = $this->db->fetchAll("SELECT id FROM users WHERE role = 'admin' AND IFNULL(is_active, 1) = 1") ?: [];
        $ids = [];
        foreach ($rows as $row) {
            $id = intval($row['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    private function notifyCurrentApprovalStep($projectId, $projectTitle, $requestId, $actorUserId = null)
    {
        try {
            $step = $this->getApprovalFlow()->getCurrentPendingStep($requestId);
            if (!$step) {
                return;
            }

            $recipients = $this->resolveApprovalRecipientsByStep($step);
            $recipients = array_values(array_filter(array_unique(array_map('intval', $recipients)), function ($id) use ($actorUserId) {
                if ($id <= 0) {
                    return false;
                }
                if ($actorUserId && intval($actorUserId) === $id) {
                    return false;
                }
                return true;
            }));

            if (empty($recipients)) {
                return;
            }

            $stepOrder = intval($step['step_order'] ?? 0);
            $stepName = trim(strval($step['step_name'] ?? ''));
            $stepLabel = $stepOrder > 0
                ? ('Step' . $stepOrder . ($stepName !== '' ? ' ' . $stepName : ''))
                : ($stepName !== '' ? $stepName : 'Approval step');

            $this->getNotificationCenter()->notifyUsers(
                $recipients,
                'approval_pending',
                '承認依頼が届きました',
                sprintf('「%s」の承認依頼（%s）をconfirmationしてください。', $projectTitle, $stepLabel),
                'index.html',
                [
                    'project_id' => intval($projectId),
                    'request_id' => intval($requestId),
                    'step_order' => $stepOrder
                ],
                $actorUserId ? intval($actorUserId) : null
            );
        } catch (Exception $e) {
            error_log('notifyCurrentApprovalStep failed: ' . $e->getMessage());
        }
    }

    private function notifyApprovalOutcome($projectId, $projectTitle, $requestedBy, $status, $comment, $actorUserId = null)
    {
        $recipient = intval($requestedBy);
        if ($recipient <= 0) {
            return;
        }
        if ($actorUserId && intval($actorUserId) === $recipient) {
            return;
        }

        $approved = strtolower(trim(strval($status))) === 'approved';
        $title = $approved ? '承認が完了しました' : '承認がremandされました';
        $message = $approved
            ? sprintf('「%s」が承認され公開可能になりました。', $projectTitle)
            : sprintf('「%s」がremandされました。Contentをconfirmationして再申請してください。', $projectTitle);

        $trimmed = trim(strval($comment ?: ''));
        if ($trimmed !== '') {
            $message .= ' コメント: ' . $trimmed;
        }

        try {
            $this->getNotificationCenter()->create(
                $recipient,
                $approved ? 'approval_approved' : 'approval_rejected',
                $title,
                $message,
                'index.html',
                [
                    'project_id' => intval($projectId),
                    'approval_status' => $approved ? 'approved' : 'rejected'
                ],
                $actorUserId ? intval($actorUserId) : null
            );
        } catch (Exception $e) {
            error_log('notifyApprovalOutcome failed: ' . $e->getMessage());
        }
    }

    private function hasApprovalRelevantChanges($data)
    {
        $relevantKeys = [
            'title',
            'description',
            'detailed_description',
            'department_id',
            'task_type_id',
            'visibility',
            'access_user_ids',
            'access_department_ids',
            'tags',
            'is_template',
            'template_category'
        ];
        foreach ($relevantKeys as $key) {
            if (array_key_exists($key, $data)) {
                return true;
            }
        }
        return false;
    }

    /**
     * manualDelete
     */
    public function deleteProject($projectId, $userId)
    {
        // manualの存在とauthorityをconfirmation
        $sql = "SELECT * FROM projects WHERE id = ?";
        $project = $this->db->fetchRow($sql, [$projectId]);

        if (!$project) {
            throw new Exception('The manual could not be found.');
        }

        // authorityチェック - administratorのみDelete可能
        $sql = "SELECT role FROM users WHERE id = ?";
        $user = $this->db->fetchRow($sql, [$userId]);

        if (!$user || $user['role'] !== 'admin') {
            throw new Exception('Only administrators can delete manuals.');
        }

        try {
            // トランザクション開始
            $this->db->beginTransaction();

            // 関連するメディアファイルをDelete
            $sql = "SELECT file_path FROM media_files WHERE project_id = ?";
            $mediaFiles = $this->db->fetchAll($sql, [$projectId]);

            foreach ($mediaFiles as $file) {
                $localPath = $this->toLocalPath($file['file_path']);
                if ($localPath && file_exists($localPath)) {
                    unlink($localPath);
                }
            }

            // データベースから関連レコードをDelete（外部キー制約により自動的にDeleteされる場合もある）
            $this->db->delete('media_files', 'project_id = ?', [$projectId]);
            $this->db->delete('elements', 'project_id = ?', [$projectId]);
            $this->db->delete('timeline', 'project_id = ?', [$projectId]);

            // manualDelete
            $result = $this->db->delete('projects', 'id = ?', [$projectId]);

            if (!$result) {
                throw new Exception('Failed to delete the manual。');
            }

            // コミット
            $this->db->commit();

            return ['message' => 'manualがDeleteされました。'];
        } catch (Exception $e) {
            // ロールバック
            $this->db->rollback();
            throw $e;
        }
    }

    /**
     * shared linkを生成
     */
    public function generateShareLink($projectId, $userId)
    {
        // 処理開始をログに記録（デバッグ用）
        error_log("generateShareLink: start for project_id=$projectId, user_id=$userId");

        // manualの存在をconfirmation
        $sql = "SELECT * FROM projects WHERE id = ?";
        $project = $this->db->fetchRow($sql, [$projectId]);

        if (!$project) {
            error_log("generateShareLink: project not found");
            throw new Exception('The manual could not be found.');
        }

        if ((int)$project['created_by'] !== (int)$userId && !(new Auth($this->db))->isAdmin($userId)) {
            throw new Exception('Only the owner or an administrator can share this manual.');
        }
        if (($project['status'] ?? '') !== 'published'
            || (!empty($project['approval_required']) && ($project['approval_status'] ?? '') !== 'approved')) {
            throw new Exception('Publish and approve the manual before sharing.');
        }

        try {
            // project_shares テーブルが存在するかconfirmation
            $tablesResult = $this->db->fetchAll("SHOW TABLES LIKE 'project_shares'");
            if (empty($tablesResult)) {
                // テーブルが存在しない場合は作成
                error_log("generateShareLink: Creating project_shares table");
                $this->db->query("
                CREATE TABLE IF NOT EXISTS project_shares (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    project_id INT NOT NULL,
                    share_key VARCHAR(64) NOT NULL UNIQUE,
                    created_by INT NOT NULL,
                    expiry_date DATETIME NOT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                    FOREIGN KEY (created_by) REFERENCES users(id)
                )
            ");
            }

            // ランダムな共有キーを生成
            $shareKey = bin2hex(random_bytes(16));
            $expiryDate = date('Y-m-d H:i:s', strtotime('+30 days'));

            // 既存のshared linkをconfirmation
            $sql = "SELECT id FROM project_shares WHERE project_id = ?";
            $existingShare = $this->db->fetchRow($sql, [$projectId]);

            if ($existingShare) {
                // 既存のLinkをupdate
                error_log("generateShareLink: Updating existing share");
                $result = $this->db->update('project_shares', [
                    'share_key' => $shareKey,
                    'expiry_date' => $expiryDate,
                    'updated_at' => date('Y-m-d H:i:s')
                ], 'project_id = ?', [$projectId]);
            } else {
                // 新規Linkを作成
                error_log("generateShareLink: Creating new share");
                $result = $this->db->insert('project_shares', [
                    'project_id' => $projectId,
                    'share_key' => $shareKey,
                    'created_by' => $userId,
                    'expiry_date' => $expiryDate
                ]);
            }

            if (!$result) {
                error_log("generateShareLink: Failed to save share link");
                throw new Exception('Failed to generate the share link。');
            }

            // 共有URL生成
            // $shareUrl = APP_URL . '/share.html?key=' . $shareKey;
            $shareUrl = APP_URL . '/view.html?id=' . $projectId . '&key=' . $shareKey;

            $response = [
                'share_key' => $shareKey,
                'share_url' => $shareUrl,
                'expiry_date' => $expiryDate,
                'message' => 'shared linkを生成しました。'
            ];


            return $response;
        } catch (Exception $e) {
            error_log("generateShareLink: Exception - " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * shared linkを無効化
     */
    public function removeShareLink($projectId, $userId)
    {
        // manualの存在とauthorityをconfirmation
        $sql = "SELECT * FROM projects WHERE id = ?";
        $project = $this->db->fetchRow($sql, [$projectId]);

        if (!$project) {
            throw new Exception('The manual could not be found.');
        }

        // authorityチェック - AuthorまたはadministratorのみLinkDelete可能
        $sql = "SELECT role FROM users WHERE id = ?";
        $user = $this->db->fetchRow($sql, [$userId]);

        if ($project['created_by'] != $userId && $user['role'] !== 'admin') {
            throw new Exception('このmanualのshared linkをDeleteするauthorityがありません。');
        }

        // shared linkをDelete
        $result = $this->db->delete('project_shares', 'project_id = ?', [$projectId]);

        if (!$result) {
            throw new Exception('Failed to delete the share link。');
        }

        return ['message' => 'shared linkをDeleteしました。'];
    }

    /**
     * 共有キーでmanualを取得（認証なしでアクセス）
     */
    public function getSharedProject($shareKey, $languageCode = null)
    {


        // 共有キーの有効性をconfirmation
        $sql = "SELECT ps.*, p.id as project_id, p.title 
            FROM project_shares ps
            JOIN projects p ON ps.project_id = p.id 
            WHERE ps.share_key = ? AND ps.expiry_date > NOW()
              AND p.status = 'published' AND (p.approval_required = 0 OR p.approval_status = 'approved')";
        $share = $this->db->fetchRow($sql, [$shareKey]);

        if (!$share) {
            error_log("getSharedProject: Invalid or expired share key");
            throw new Exception('有効なshared linkではないか、期限切れです。');
        }

        error_log("getSharedProject: Valid share key, fetching project id: " . $share['project_id']);

        // manual詳細を取得
        $sql = "SELECT p.*, d.name as department_name, t.name as task_name, 
            COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) as creator_name
            FROM projects p
            LEFT JOIN departments d ON p.department_id = d.id
            LEFT JOIN task_types t ON p.task_type_id = t.id
            LEFT JOIN users u ON p.created_by = u.id
            WHERE p.id = ?";

        $project = $this->db->fetchRow($sql, [$share['project_id']]);

        if (!$project) {
            error_log("getSharedProject: Project not found");
            throw new Exception('The manual could not be found.');
        }
        if (($project['status'] ?? '') !== 'published'
            || (!empty($project['approval_required']) && ($project['approval_status'] ?? '') !== 'approved')) {
            throw new Exception('This manual is no longer available.');
        }

        $project = $this->attachProjectMedia($project);

        // manualに関連する要素を取得
        $sql = "SELECT * FROM elements WHERE project_id = ?";
        $elements = $this->db->fetchAll($sql, [$share['project_id']]);
        $project['elements'] = $elements;
        $project['subtitles'] = $this->db->fetchAll("SELECT * FROM project_subtitles WHERE project_id = ? ORDER BY language_code, start_time ASC", [$share['project_id']]) ?: [];
        $project['narrations'] = $this->db->fetchAll("SELECT * FROM project_narrations WHERE project_id = ? ORDER BY created_at DESC", [$share['project_id']]) ?: [];

        // 共有情報を追加
        $project['share_info'] = [
            'share_key' => $share['share_key'],
            'expiry_date' => $share['expiry_date']
        ];

        $project['translations'] = $this->getProjectTranslationRows($project['id']);
        $project['available_languages'] = $this->buildProjectAvailableLanguages(
            $project['id'],
            $project['default_language'] ?? 'ja',
            $project['subtitles'] ?? [],
            $project['narrations'] ?? []
        );

        error_log("getSharedProject: Successfully fetched project and related data");
        $translated = $this->applyProjectTranslations([$project], $languageCode);
        return $translated[0];
    }

    /**
     * manualをHTML形式でダウンロード
     */
    public function downloadProjectAsHTML($projectId, $shareKey = null, $languageCode = null)
    {


        try {
            $project = null;

            // 共有キーが指定されている場合
            if ($shareKey) {
                error_log("downloadProjectAsHTML: Using share key");

                // 共有キーの有効性をconfirmation
                $sql = "SELECT ps.project_id 
                    FROM project_shares ps
                    WHERE ps.share_key = ? AND ps.expiry_date > NOW()";
                $share = $this->db->fetchRow($sql, [$shareKey]);

                if (!$share) {
                    error_log("downloadProjectAsHTML: Invalid or expired share key");
                    throw new Exception('有効なshared linkではないか、期限切れです。');
                }

                if ($share['project_id'] != $projectId) {
                    error_log("downloadProjectAsHTML: Project ID mismatch");
                    throw new Exception('共有キーとmanualIDが一致しません。');
                }

                // Manual informationを取得
                $project = $this->getProjectDataForDownload($projectId, $languageCode);
            } else {
                error_log("downloadProjectAsHTML: No share key, getting project directly");
                // 認証済みユーザーのアクセス - 直接Manual informationを取得
                $project = $this->getProjectDataForDownload($projectId, $languageCode);
            }

            if (!$project) {
                error_log("downloadProjectAsHTML: Project not found");
                throw new Exception('The manual could not be found.');
            }

            // HTMLを生成して出力
            error_log("downloadProjectAsHTML: Generating HTML");
            $html = $this->generateExportHTML($project, $shareKey ? $this->buildSharedViewUrl($projectId, $shareKey) : null);

            // Content-Typeヘッダーは呼び出し元で設定済み
            echo $html;
        } catch (Exception $e) {
            error_log("downloadProjectAsHTML Error: " . $e->getMessage());
            throw $e;
        }
    }

    public function downloadProjectQrLabelSheet($projectId, $shareKey = null, $languageCode = null)
    {


        try {
            $project = null;
            if ($shareKey) {
                $sql = "SELECT ps.project_id 
                    FROM project_shares ps
                    WHERE ps.share_key = ? AND ps.expiry_date > NOW()";
                $share = $this->db->fetchRow($sql, [$shareKey]);

                if (!$share) {
                    throw new Exception('有効なshared linkではないか、期限切れです。');
                }
                if (intval($share['project_id'] ?? 0) !== intval($projectId)) {
                    throw new Exception('共有キーとmanualIDが一致しません。');
                }
                $project = $this->getProjectDataForDownload($projectId, $languageCode);
            } else {
                $project = $this->getProjectDataForDownload($projectId, $languageCode);
            }

            if (!$project) {
                throw new Exception('The manual could not be found.');
            }

            $shareUrl = $shareKey ? $this->buildSharedViewUrl($projectId, $shareKey) : null;
            if (!$shareUrl) {
                throw new Exception('QRlabel用の共有URLを生成できませんでした。先にshared linkを作成してください。');
            }

            echo $this->generateQrLabelHTML($project, $shareUrl);
        } catch (Exception $e) {
            error_log("downloadProjectQrLabelSheet Error: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * ダウンロード用にmanualデータを取得
     */
    private function getProjectDataForDownload($projectId, $languageCode = null)
    {
        // manualBasic informationを取得
        $sql = "SELECT p.*, d.name as department_name, t.name as task_name, 
            COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) as creator_name
            FROM projects p
            LEFT JOIN departments d ON p.department_id = d.id
            LEFT JOIN task_types t ON p.task_type_id = t.id
            LEFT JOIN users u ON p.created_by = u.id
            WHERE p.id = ?";

        $project = $this->db->fetchRow($sql, [$projectId]);

        if (!$project) {
            return null;
        }

        // manualに関連するメディアファイルを取得
        $sql = "SELECT * FROM media_files WHERE project_id = ?";
        $media = $this->db->fetchAll($sql, [$projectId]);
        $project['media'] = $media;

        // manualに関連する要素を取得
        $sql = "SELECT * FROM elements WHERE project_id = ?";
        $elements = $this->db->fetchAll($sql, [$projectId]);
        $project['elements'] = $elements;

        $project['translations'] = $this->getProjectTranslationRows($projectId);
        $translated = $this->applyProjectTranslations([$project], $languageCode);
        return $translated[0];
    }

    /**
     * manualをZIPアーカイブとしてダウンロード
     */
    public function downloadProjectAsZip($projectId, $shareKey = null, $languageCode = null)
    {
        try {
            // manualデータを取得
            $project = null;

            // 共有キーが指定されている場合
            if ($shareKey) {
                // 共有キーの有効性をconfirmation
                $sql = "SELECT ps.project_id 
                    FROM project_shares ps
                    WHERE ps.share_key = ? AND ps.expiry_date > NOW()";
                $share = $this->db->fetchRow($sql, [$shareKey]);

                if (!$share || $share['project_id'] != $projectId) {
                    throw new Exception('有効なshared linkではないか、期限切れです。');
                }

                // Manual informationを取得
                $project = $this->getProjectDataForDownload($projectId, $languageCode);
            } else {
                // 認証済みユーザーのアクセス
                $project = $this->getProjectDataForDownload($projectId, $languageCode);
            }

            if (!$project) {
                throw new Exception('The manual could not be found.');
            }

            // 一時ディレクトリを作成
            $tempDir = sys_get_temp_dir() . '/manual_export_' . uniqid();
            if (!file_exists($tempDir)) {
                mkdir($tempDir, 0755, true);
            }

            // メディアファイルをcopy
            $mediaFiles = [];
            foreach ($project['media'] as &$media) {
                $sourceFile = $this->toLocalPath($media['file_path']);
                if (!$sourceFile) {
                    $media['file_path'] = '';
                    continue;
                }
                $fileName = basename($sourceFile);
                $destFile = $tempDir . '/' . $fileName;

                if ($sourceFile && file_exists($sourceFile) && copy($sourceFile, $destFile)) {
                    // ファイルパスを相対パスに変更
                    $media['file_path'] = $fileName;
                    $mediaFiles[] = $destFile;
                } else {
                    // ファイルが存在しないか、copyに失敗した場合
                    $media['file_path'] = '';
                }
            }

            // HTMLファイルを生成
            $htmlContent = $this->generateExportHTML($project, $shareKey ? $this->buildSharedViewUrl($projectId, $shareKey) : null);
            $htmlFile = $tempDir . '/index.html';
            file_put_contents($htmlFile, $htmlContent);

            // ZIPファイル名
            $zipFileName = 'manual_' . $projectId . '_' . date('Ymd_His') . '.zip';
            $zipFilePath = $tempDir . '/' . $zipFileName;

            // ZIPアーカイブを作成
            $zip = new ZipArchive();
            if ($zip->open($zipFilePath, ZipArchive::CREATE) !== TRUE) {
                throw new Exception('ZIPファイルの作成に失敗しました。');
            }

            // HTMLファイルを追加
            $zip->addFile($htmlFile, 'index.html');

            // メディアファイルを追加
            foreach ($project['media'] as $media) {
                if (!empty($media['file_path'])) {
                    $sourcePath = $tempDir . '/' . $media['file_path'];
                    $zip->addFile($sourcePath, $media['file_path']);
                }
            }

            $zip->close();

            // ダウンロードヘッダーを設定
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $zipFileName . '"');
            header('Content-Length: ' . filesize($zipFilePath));
            header('Pragma: no-cache');
            header('Expires: 0');

            // ZIPファイルを出力
            readfile($zipFilePath);

            // 一時ファイルとディレクトリをDelete
            @unlink($zipFilePath);
            @unlink($htmlFile);
            foreach ($mediaFiles as $file) {
                @unlink($file);
            }
            @rmdir($tempDir);

            exit;
        } catch (Exception $e) {
            error_log("downloadProjectAsZip Error: " . $e->getMessage());
            throw $e;
        }
    }

    private function buildSharedViewUrl($projectId, $shareKey)
    {
        $projectId = intval($projectId);
        $key = trim(strval($shareKey));
        if ($key === '' || $projectId <= 0) {
            return null;
        }
        return rtrim(APP_URL, '/') . '/view.html?id=' . $projectId . '&key=' . rawurlencode($key);
    }

    private function loadEmbeddedQrScript()
    {
        $path = dirname(__DIR__) . '/js/vendor/qrcode.min.js';
        if (!is_file($path)) {
            return '';
        }
        return file_get_contents($path) ?: '';
    }

    /**
     * ZIPアーカイブ用のHTMLを生成
     */
    private function generateExportHTML($project, $shareUrl = null)
    {
        $safeShareUrl = $shareUrl ? htmlspecialchars($shareUrl, ENT_QUOTES, 'UTF-8') : '';
        $qrScript = $shareUrl ? $this->loadEmbeddedQrScript() : '';
        $sharePrintBlock = $shareUrl ? '
                    <section class="share-print-card">
                        <div>
                            <h2>共有QRコード</h2>
                            <p>このQRコードを印刷資料に載せると、スマホから共有manualを直接開けます。</p>
                            <div class="share-print-url">' . $safeShareUrl . '</div>
                        </div>
                        <div id="share-qr-code" class="share-print-qr" aria-label="共有QRコード"></div>
                    </section>' : '';

        // HTMLコンテンツの生成
        $html = '<!DOCTYPE html>
            <html lang="ja">
            <head>
                <meta charset="UTF-8">
                <meta name="viewport" content="width=device-width, initial-scale=1.0">
                <title>' . htmlspecialchars($project['title']) . ' - manual</title>
                <style>
                    body {
                        font-family: "Helvetica Neue", Arial, sans-serif;
                        line-height: 1.6;
                        color: #333;
                        max-width: 1200px;
                        margin: 0 auto;
                        padding: 20px;
                    }
                    header {
                        margin-bottom: 30px;
                        border-bottom: 1px solid #eee;
                        padding-bottom: 20px;
                    }
                    .print-toolbar {
                        display: flex;
                        justify-content: flex-end;
                        margin-bottom: 16px;
                    }
                    h1 {
                        font-size: 2em;
                        margin-bottom: 10px;
                    }
                    .meta {
                        color: #666;
                        font-size: 0.9em;
                        margin-bottom: 20px;
                    }
                    .description {
                        margin-bottom: 30px;
                    }
                    .share-print-card {
                        display: flex;
                        align-items: center;
                        justify-content: space-between;
                        gap: 24px;
                        padding: 18px 20px;
                        margin-bottom: 28px;
                        border: 1px solid #d9e0e7;
                        border-radius: 14px;
                        background: #f8fbff;
                    }
                    .share-print-card h2 {
                        font-size: 1.15rem;
                        margin: 0 0 8px;
                    }
                    .share-print-card p {
                        margin: 0 0 12px;
                    }
                    .share-print-url {
                        font-size: 0.85rem;
                        color: #506173;
                        word-break: break-all;
                    }
                    .share-print-qr {
                        width: 160px;
                        min-width: 160px;
                        height: 160px;
                        background: #fff;
                        border: 1px solid #d9e0e7;
                        border-radius: 10px;
                        padding: 8px;
                    }
                    .media-container {
                        position: relative;
                        margin-bottom: 30px;
                        max-width: 100%;
                        overflow: hidden;
                    }
                    .media-content {
                        position: relative;
                    }
                    video {
                        max-width: 100%;
                        height: auto;
                        display: block;
                    }
                    img {
                        max-width: 100%;
                        height: auto;
                        display: block;
                    }
                    .controls {
                        margin-top: 10px;
                    }
                    button {
                        background-color: #0d6efd;
                        color: white;
                        border: none;
                        padding: 8px 16px;
                        border-radius: 4px;
                        cursor: pointer;
                        margin-right: 10px;
                    }
                    button:hover {
                        background-color: #0b5ed7;
                    }
                    .elements-container {
                        position: absolute;
                        top: 0;
                        left: 0;
                        width: 100%;
                        height: 100%;
                        pointer-events: none;
                    }
                    .element-text {
                        position: absolute;
                        background-color: rgba(255, 255, 255, 0.7);
                        padding: 5px;
                        border-radius: 3px;
                        z-index: 10;
                    }
                    .element-rectangle {
                        position: absolute;
                        background-color: rgba(0, 123, 255, 0.3);
                        border: 2px solid rgba(0, 123, 255, 0.5);
                        z-index: 10;
                    }
                    .element-circle {
                        position: absolute;
                        background-color: rgba(220, 53, 69, 0.3);
                        border: 2px solid rgba(220, 53, 69, 0.5);
                        border-radius: 50%;
                        z-index: 10;
                    }
                    .element-arrow {
                        position: absolute;
                        height: 2px;
                        background-color: #dc3545;
                        z-index: 10;
                    }
                    .element-arrow:after {
                        content: "";
                        position: absolute;
                        right: -10px;
                        top: -4px;
                        width: 0;
                        height: 0;
                        border-top: 5px solid transparent;
                        border-bottom: 5px solid transparent;
                        border-left: 10px solid #dc3545;
                    }
                    footer {
                        margin-top: 50px;
                        border-top: 1px solid #eee;
                        padding-top: 20px;
                        font-size: 0.9em;
                        color: #666;
                        text-align: center;
                    }
                    @media print {
                        body {
                            padding: 0;
                        }
                        .print-toolbar {
                            display: none;
                        }
                        .share-print-card {
                            break-inside: avoid;
                        }
                    }
                </style>
            </head>
            <body>
                <div class="print-toolbar">
                    <button onclick="window.print()">印刷 / PDFSave</button>
                </div>
                <header>
                    <h1>' . htmlspecialchars($project['title']) . '</h1>
                    <div class="meta">
                        <div>Department: ' . htmlspecialchars($project['department_name'] ?? 'Not set') . '</div>
                        <div>Task type: ' . htmlspecialchars($project['task_name'] ?? 'Not set') . '</div>
                        <div>Author: ' . htmlspecialchars($project['creator_name'] ?? '不明') . '</div>
                    </div>
                    <div class="description">' . nl2br(htmlspecialchars($project['description'] ?? '')) . '</div>
                    ' . $sharePrintBlock . '
                </header>
                
                <main>';

        // メディアコンテンツを追加
        foreach ($project['media'] as $media) {
            $html .= '
                <div class="media-container" id="media-' . $media['id'] . '">
                    <div class="media-content">';

            if ($media['file_type'] === 'video') {
                // 動画ファイルへの相対パス
                $html .= '
                    <video id="video-' . $media['id'] . '" controls>
                        <source src="' . htmlspecialchars($media['file_path']) . '">
                        お使いのブラウザはビデオタグをサポートしていません。
                    </video>
                    <div class="controls">
                        <button onclick="document.getElementById(\'video-' . $media['id'] . '\').play()">reproduction</button>
                        <button onclick="document.getElementById(\'video-' . $media['id'] . '\').pause()">pause</button>
                        <button onclick="document.getElementById(\'video-' . $media['id'] . '\').currentTime = 0; document.getElementById(\'video-' . $media['id'] . '\').pause()">Stop</button>
                    </div>';
            } else {
                // 画像ファイルへの相対パス
                $html .= '
                    <img src="' . htmlspecialchars($media['file_path']) . '" alt="' . htmlspecialchars($media['file_name']) . '">';
            }

            // このメディアに関連する要素を追加
            $html .= '
                <div class="elements-container">';

            foreach ($project['elements'] as $element) {
                // 時間に基づいてdata属性を追加
                $startTime = $element['start_time'] ?? 0;
                $endTime = $element['end_time'] ?? 10;

                $style = 'left: ' . htmlspecialchars($element['position_x']) . '%; ' .
                    'top: ' . htmlspecialchars($element['position_y']) . '%; ' .
                    'width: ' . htmlspecialchars($element['width']) . 'px; ' .
                    'height: ' . htmlspecialchars($element['height']) . 'px; ';

                // 回転があれば追加
                if (!empty($element['rotation'])) {
                    $style .= 'transform: rotate(' . htmlspecialchars($element['rotation']) . 'deg); ';
                }

                switch ($element['element_type']) {
                    case 'text':
                        $style .= 'color: ' . htmlspecialchars($element['color'] ?? '#000000') . '; ' .
                            'background-color: ' . htmlspecialchars($element['background'] ?? 'rgba(255,255,255,0.7)') . '; ' .
                            'font-size: ' . htmlspecialchars($element['font_size'] ?? '16') . 'px; ';
                        $html .= '
                            <div class="element-text" style="' . $style . '" data-start-time="' . $startTime . '" data-end-time="' . $endTime . '">' . htmlspecialchars($element['content'] ?? 'Text') . '</div>';
                        break;

                    case 'rectangle':
                        $style .= 'background-color: ' . htmlspecialchars($element['background'] ?? 'rgba(0,123,255,0.3)') . '; ';
                        if (!empty($element['border_width'])) {
                            $style .= 'border-width: ' . htmlspecialchars($element['border_width']) . 'px; ' .
                                'border-color: ' . htmlspecialchars($element['border_color'] ?? '#0d6efd') . '; ';
                        }
                        $html .= '
                            <div class="element-rectangle" style="' . $style . '" data-start-time="' . $startTime . '" data-end-time="' . $endTime . '"></div>';
                        break;

                    case 'circle':
                        $style .= 'background-color: ' . htmlspecialchars($element['background'] ?? 'rgba(220,53,69,0.3)') . '; ';
                        if (!empty($element['border_width'])) {
                            $style .= 'border-width: ' . htmlspecialchars($element['border_width']) . 'px; ' .
                                'border-color: ' . htmlspecialchars($element['border_color'] ?? '#dc3545') . '; ';
                        }
                        $html .= '
                            <div class="element-circle" style="' . $style . '" data-start-time="' . $startTime . '" data-end-time="' . $endTime . '"></div>';
                        break;

                    case 'arrow':
                        $style .= 'background-color: ' . htmlspecialchars($element['color'] ?? '#dc3545') . '; ';
                        $html .= '
                            <div class="element-arrow" style="' . $style . '" data-start-time="' . $startTime . '" data-end-time="' . $endTime . '"></div>';
                        break;
                }
            }

            $html .= '
                </div>
            </div>
        </div>';
        }

        $html .= '
                </main>
                
                <footer>
                    <p>このmanualは「NexSuite」で作成されました。</p>
                    <p>Creation date時: ' . date('Y-m-d H:i:s') . '</p>
                </footer>

                <script>
                ' . $qrScript . '
                // ビデオ要素に時間updateイベントリスナーを追加
                document.addEventListener("DOMContentLoaded", function() {
                    ' . ($shareUrl ? '
                    if (window.QRCode) {
                        new QRCode(document.getElementById("share-qr-code"), {
                            text: ' . json_encode($shareUrl, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ',
                            width: 144,
                            height: 144
                        });
                    }
                    ' : '') . '
                    // 各ビデオ要素にイベントリスナーを追加
                    const videos = document.querySelectorAll("video");
                    videos.forEach(function(video) {
                        video.addEventListener("timeupdate", function() {
                            updateElementsVisibility(this);
                        });
                        
                        // reproduction・pause時にも要素のdisplay/非displayをupdate
                        video.addEventListener("play", function() {
                            updateElementsVisibility(this);
                        });
                        
                        video.addEventListener("pause", function() {
                            updateElementsVisibility(this);
                        });
                    });
                    
                    // 各要素のdisplay／非displayを制御
                    function updateElementsVisibility(videoElement) {
                        const mediaId = videoElement.id.replace("video-", "");
                        const mediaContainer = document.getElementById(`media-${mediaId}`);
                        if (!mediaContainer) return;
                        
                        const elements = mediaContainer.querySelectorAll(".elements-container > div");
                        const currentTime = videoElement.currentTime;
                        
                        elements.forEach(function(element) {
                            // data属性から開始時間とend時間を取得
                            const startTime = parseFloat(element.getAttribute("data-start-time") || "0");
                            const endTime = parseFloat(element.getAttribute("data-end-time") || "999999");
                            
                            if (currentTime >= startTime && currentTime <= endTime) {
                                element.style.display = "block";
                            } else {
                                element.style.display = "none";
                            }
                        });
                    }
                    
                    // 初期Statusでは全ての要素をdisplay
                    videos.forEach(function(video) {
                        const mediaId = video.id.replace("video-", "");
                        const mediaContainer = document.getElementById(`media-${mediaId}`);
                        if (!mediaContainer) return;
                        
                        const elements = mediaContainer.querySelectorAll(".elements-container > div");
                        elements.forEach(function(element) {
                            element.style.display = "block";
                        });
                    });
                });
                </script>
            </body>
            </html>';

        return $html;
    }

    private function generateQrLabelHTML($project, $shareUrl)
    {
        $safeTitle = htmlspecialchars(strval($project['title'] ?? 'manual'), ENT_QUOTES, 'UTF-8');
        $safeDepartment = htmlspecialchars(strval($project['department_name'] ?? 'Not set'), ENT_QUOTES, 'UTF-8');
        $safeTask = htmlspecialchars(strval($project['task_name'] ?? 'Not set'), ENT_QUOTES, 'UTF-8');
        $safeShareUrl = htmlspecialchars(strval($shareUrl), ENT_QUOTES, 'UTF-8');
        $qrScript = $this->loadEmbeddedQrScript();
        $qrJson = json_encode(strval($shareUrl), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $labelsHtml = '';
        for ($i = 1; $i <= 4; $i += 1) {
            $labelsHtml .= '
                <section class="qr-label-card">
                    <div class="qr-label-header">
                        <div class="qr-label-kicker">機械貼付用QRlabel</div>
                        <h1>' . $safeTitle . '</h1>
                    </div>
                    <div class="qr-label-meta">
                        <div><span>Department</span><strong>' . $safeDepartment . '</strong></div>
                        <div><span>Task type</span><strong>' . $safeTask . '</strong></div>
                    </div>
                    <div class="qr-label-body">
                        <div id="qr-label-code-' . $i . '" class="qr-label-code" aria-label="共有QRコード"></div>
                        <div class="qr-label-caption">
                            <div class="qr-label-note">スマホで読み取ると、このmanualを直接開けます。</div>
                            <div class="qr-label-subnote">現場掲示・設備貼付用</div>
                        </div>
                    </div>
                    <div class="qr-label-footer">QR読取先: ' . $safeShareUrl . '</div>
                </section>';
        }

        return '<!DOCTYPE html>
            <html lang="ja">
            <head>
                <meta charset="UTF-8">
                <meta name="viewport" content="width=device-width, initial-scale=1.0">
                <title>' . $safeTitle . ' - QRlabel印刷</title>
                <style>
                    @page {
                        size: A4 portrait;
                        margin: 10mm;
                    }
                    * {
                        box-sizing: border-box;
                    }
                    body {
                        margin: 0;
                        font-family: "Helvetica Neue", Arial, sans-serif;
                        background: #f4f6f8;
                        color: #1f2933;
                    }
                    .print-toolbar {
                        position: sticky;
                        top: 0;
                        z-index: 10;
                        display: flex;
                        justify-content: flex-end;
                        gap: 12px;
                        padding: 16px 20px;
                        background: rgba(255,255,255,0.96);
                        border-bottom: 1px solid #dde5ed;
                    }
                    .print-toolbar button {
                        border: none;
                        border-radius: 999px;
                        padding: 10px 18px;
                        font-size: 14px;
                        cursor: pointer;
                        background: #0d6efd;
                        color: #fff;
                    }
                    .sheet {
                        width: 190mm;
                        min-height: 277mm;
                        margin: 0 auto;
                        padding: 6mm 0;
                        display: grid;
                        grid-template-columns: 1fr 1fr;
                        grid-template-rows: 1fr 1fr;
                        gap: 8mm;
                    }
                    .qr-label-card {
                        background: #fff;
                        border: 1.6mm dashed #cbd5df;
                        border-radius: 6mm;
                        padding: 7mm;
                        display: flex;
                        flex-direction: column;
                        justify-content: space-between;
                        min-height: 128mm;
                        break-inside: avoid;
                    }
                    .qr-label-kicker {
                        font-size: 11px;
                        font-weight: 700;
                        letter-spacing: 0.08em;
                        color: #52606d;
                        margin-bottom: 4px;
                    }
                    .qr-label-card h1 {
                        margin: 0;
                        font-size: 18px;
                        line-height: 1.35;
                    }
                    .qr-label-meta {
                        display: grid;
                        grid-template-columns: 1fr;
                        gap: 8px;
                        margin-top: 12px;
                    }
                    .qr-label-meta span {
                        display: block;
                        font-size: 11px;
                        color: #52606d;
                        margin-bottom: 2px;
                    }
                    .qr-label-meta strong {
                        display: block;
                        font-size: 16px;
                        line-height: 1.35;
                    }
                    .qr-label-body {
                        margin-top: 14px;
                        display: grid;
                        grid-template-columns: 76mm 1fr;
                        gap: 8mm;
                        align-items: center;
                    }
                    .qr-label-code {
                        width: 72mm;
                        height: 72mm;
                        padding: 4mm;
                        border: 1px solid #d9e2ec;
                        border-radius: 4mm;
                        background: #fff;
                        display: flex;
                        align-items: center;
                        justify-content: center;
                    }
                    .qr-label-caption {
                        display: flex;
                        flex-direction: column;
                        gap: 8px;
                    }
                    .qr-label-note {
                        font-size: 13px;
                        line-height: 1.6;
                    }
                    .qr-label-subnote {
                        font-size: 12px;
                        font-weight: 600;
                        color: #52606d;
                    }
                    .qr-label-footer {
                        margin-top: 10px;
                        font-size: 9px;
                        line-height: 1.4;
                        color: #52606d;
                        word-break: break-all;
                    }
                    @media print {
                        body {
                            background: #fff;
                        }
                        .print-toolbar {
                            display: none;
                        }
                        .sheet {
                            width: 100%;
                            min-height: auto;
                            padding: 0;
                            margin: 0;
                            gap: 6mm;
                        }
                    }
                </style>
            </head>
            <body>
                <div class="print-toolbar">
                    <button type="button" onclick="window.print()">印刷 / PDFSave</button>
                </div>
                <main class="sheet">
                    ' . $labelsHtml . '
                </main>
                <script>
                    ' . $qrScript . '
                    document.addEventListener("DOMContentLoaded", function() {
                        if (!window.QRCode) {
                            return;
                        }
                        for (let i = 1; i <= 4; i += 1) {
                            const target = document.getElementById("qr-label-code-" + i);
                            if (!target) {
                                continue;
                            }
                            new QRCode(target, {
                                text: ' . $qrJson . ',
                                width: 240,
                                height: 240
                            });
                        }
                    });
                </script>
            </body>
            </html>';
    }
}
