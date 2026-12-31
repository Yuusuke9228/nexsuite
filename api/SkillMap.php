<?php
// SkillMap.php - Training（スキルマップ / acquisition analysis / OJT計画）

require_once __DIR__ . '/Project.php';
require_once __DIR__ . '/KnowledgeAsset.php';

class SkillMap
{
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
        $this->ensureSchema();
        $this->ensureHelpSampleMap();
        $this->ensureHelpSampleOjtPlan();
    }

    private function ensureSchema()
    {
        $hasParent = $this->db->fetchRow("SHOW COLUMNS FROM departments LIKE 'parent_id'");
        if (!$hasParent) {
            $this->db->query("ALTER TABLE departments ADD COLUMN parent_id INT NULL AFTER description");
        }

        $hasRoute = $this->db->fetchRow("SHOW COLUMNS FROM departments LIKE 'approval_route_id'");
        if (!$hasRoute) {
            $this->db->query("ALTER TABLE departments ADD COLUMN approval_route_id INT NULL AFTER parent_id");
        }

        $this->db->query("
            CREATE TABLE IF NOT EXISTS user_department_memberships (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                department_id INT NOT NULL,
                effective_from DATE NOT NULL,
                effective_to DATE NULL,
                is_primary TINYINT(1) NOT NULL DEFAULT 1,
                created_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_udm_user_term (user_id, effective_from, effective_to),
                INDEX idx_udm_department_term (department_id, effective_from, effective_to),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS skill_maps (
                id INT AUTO_INCREMENT PRIMARY KEY,
                department_id INT NOT NULL,
                title VARCHAR(180) NOT NULL,
                version_month CHAR(7) NOT NULL,
                status ENUM('draft', 'active', 'archived') NOT NULL DEFAULT 'active',
                default_language VARCHAR(16) NOT NULL DEFAULT 'ja',
                is_current TINYINT(1) NOT NULL DEFAULT 1,
                note TEXT NULL,
                created_by INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_skill_map_department_month (department_id, version_month),
                INDEX idx_skill_map_department_current (department_id, is_current),
                FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
            )
        ");
        $this->db->query("ALTER TABLE skill_maps ADD COLUMN IF NOT EXISTS default_language VARCHAR(16) NOT NULL DEFAULT 'ja' AFTER status");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS skill_map_categories (
                id INT AUTO_INCREMENT PRIMARY KEY,
                skill_map_id INT NOT NULL,
                name VARCHAR(120) NOT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_skill_category_name (skill_map_id, name),
                INDEX idx_skill_category_map_order (skill_map_id, sort_order),
                FOREIGN KEY (skill_map_id) REFERENCES skill_maps(id) ON DELETE CASCADE
            )
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS skill_map_items (
                id INT AUTO_INCREMENT PRIMARY KEY,
                skill_map_id INT NOT NULL,
                category_id INT NOT NULL,
                name VARCHAR(180) NOT NULL,
                description TEXT NULL,
                difficulty TINYINT NOT NULL DEFAULT 1,
                target_count INT NOT NULL DEFAULT 1,
                sort_order INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_skill_item_name (skill_map_id, name),
                INDEX idx_skill_item_category_order (category_id, sort_order),
                FOREIGN KEY (skill_map_id) REFERENCES skill_maps(id) ON DELETE CASCADE,
                FOREIGN KEY (category_id) REFERENCES skill_map_categories(id) ON DELETE CASCADE
            )
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS skill_map_snapshots (
                id INT AUTO_INCREMENT PRIMARY KEY,
                skill_map_id INT NOT NULL,
                snapshot_month CHAR(7) NOT NULL,
                snapshot_json LONGTEXT NOT NULL,
                created_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_skill_snapshot_month (skill_map_id, snapshot_month),
                INDEX idx_skill_snapshot_created (created_at),
                FOREIGN KEY (skill_map_id) REFERENCES skill_maps(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS user_skill_progress (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                skill_item_id INT NOT NULL,
                acquired_count INT NOT NULL DEFAULT 0,
                level TINYINT NOT NULL DEFAULT 0,
                note TEXT NULL,
                updated_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_user_skill_item (user_id, skill_item_id),
                INDEX idx_user_skill_user (user_id),
                INDEX idx_user_skill_item (skill_item_id),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (skill_item_id) REFERENCES skill_map_items(id) ON DELETE CASCADE,
                FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS user_skill_progress_snapshots (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                skill_item_id INT NOT NULL,
                snapshot_month CHAR(7) NOT NULL,
                acquired_count INT NOT NULL DEFAULT 0,
                level TINYINT NOT NULL DEFAULT 0,
                note TEXT NULL,
                recorded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                recorded_by INT NULL,
                UNIQUE KEY uniq_user_skill_progress_snapshot (user_id, skill_item_id, snapshot_month),
                INDEX idx_user_skill_progress_snapshot_lookup (user_id, skill_item_id, snapshot_month),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (skill_item_id) REFERENCES skill_map_items(id) ON DELETE CASCADE,
                FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS ojt_plans (
                id INT AUTO_INCREMENT PRIMARY KEY,
                department_id INT NOT NULL,
                title VARCHAR(255) NOT NULL,
                owner_user_id INT NULL,
                start_date DATE NULL,
                due_date DATE NULL,
                status ENUM('planned', 'in_progress', 'blocked', 'done') NOT NULL DEFAULT 'planned',
                priority ENUM('low', 'medium', 'high') NOT NULL DEFAULT 'medium',
                default_language VARCHAR(16) NOT NULL DEFAULT 'ja',
                note TEXT NULL,
                created_by INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_ojt_plan_department (department_id),
                FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE,
                FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
            )
        ");
        $this->db->query("ALTER TABLE ojt_plans ADD COLUMN IF NOT EXISTS default_language VARCHAR(16) NOT NULL DEFAULT 'ja' AFTER priority");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS ojt_plan_tasks (
                id INT AUTO_INCREMENT PRIMARY KEY,
                plan_id INT NOT NULL,
                title VARCHAR(255) NOT NULL,
                assigned_user_id INT NULL,
                skill_item_id INT NULL,
                start_date DATE NULL,
                due_date DATE NULL,
                progress INT NOT NULL DEFAULT 0,
                status ENUM('planned', 'in_progress', 'blocked', 'done') NOT NULL DEFAULT 'planned',
                note TEXT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                created_by INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_ojt_task_plan_order (plan_id, sort_order),
                FOREIGN KEY (plan_id) REFERENCES ojt_plans(id) ON DELETE CASCADE,
                FOREIGN KEY (assigned_user_id) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (skill_item_id) REFERENCES skill_map_items(id) ON DELETE SET NULL,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
            )
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS skill_map_translations (
                id INT AUTO_INCREMENT PRIMARY KEY,
                skill_map_id INT NOT NULL,
                language_code VARCHAR(16) NOT NULL,
                title VARCHAR(180) NOT NULL,
                note TEXT NULL,
                created_by INT NULL,
                updated_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_skill_map_translation (skill_map_id, language_code),
                FOREIGN KEY (skill_map_id) REFERENCES skill_maps(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS skill_map_category_translations (
                id INT AUTO_INCREMENT PRIMARY KEY,
                category_id INT NOT NULL,
                language_code VARCHAR(16) NOT NULL,
                name VARCHAR(120) NOT NULL,
                created_by INT NULL,
                updated_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_skill_map_category_translation (category_id, language_code),
                FOREIGN KEY (category_id) REFERENCES skill_map_categories(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS skill_map_item_translations (
                id INT AUTO_INCREMENT PRIMARY KEY,
                item_id INT NOT NULL,
                language_code VARCHAR(16) NOT NULL,
                name VARCHAR(180) NOT NULL,
                description TEXT NULL,
                created_by INT NULL,
                updated_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_skill_map_item_translation (item_id, language_code),
                FOREIGN KEY (item_id) REFERENCES skill_map_items(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS ojt_plan_translations (
                id INT AUTO_INCREMENT PRIMARY KEY,
                plan_id INT NOT NULL,
                language_code VARCHAR(16) NOT NULL,
                title VARCHAR(255) NOT NULL,
                note TEXT NULL,
                created_by INT NULL,
                updated_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_ojt_plan_translation (plan_id, language_code),
                FOREIGN KEY (plan_id) REFERENCES ojt_plans(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS ojt_plan_task_translations (
                id INT AUTO_INCREMENT PRIMARY KEY,
                task_id INT NOT NULL,
                language_code VARCHAR(16) NOT NULL,
                title VARCHAR(255) NOT NULL,
                note TEXT NULL,
                created_by INT NULL,
                updated_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_ojt_plan_task_translation (task_id, language_code),
                FOREIGN KEY (task_id) REFERENCES ojt_plan_tasks(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");
    }

    private function normalizeMonth($value)
    {
        $month = trim(strval($value ?: ''));
        if (preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            return $month;
        }
        return date('Y-m');
    }

    private function normalizeStatus($value)
    {
        $status = strtolower(trim(strval($value ?: 'active')));
        if (!in_array($status, ['draft', 'active', 'archived'], true)) {
            return 'active';
        }
        return $status;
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

    private function buildIntInClause(array $ids)
    {
        $normalized = [];
        foreach ($ids as $id) {
            $value = intval($id);
            if ($value > 0) {
                $normalized[$value] = true;
            }
        }

        $values = array_keys($normalized);
        if (empty($values)) {
            return ['0', []];
        }

        return [implode(',', array_fill(0, count($values), '?')), $values];
    }

    private function fetchIndexedTranslations($table, $keyColumn, array $ids, $languageCode)
    {
        $normalizedIds = array_values(array_filter(array_map('intval', $ids)));
        if (empty($normalizedIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($normalizedIds), '?'));
        $rows = $this->db->fetchAll(
            "SELECT * FROM {$table} WHERE {$keyColumn} IN ({$placeholders}) AND language_code = ?",
            array_merge($normalizedIds, [$this->normalizeLanguageCode($languageCode)])
        ) ?: [];

        $map = [];
        foreach ($rows as $row) {
            $map[intval($row[$keyColumn] ?? 0)] = $row;
        }
        return $map;
    }

    private function upsertLocalizedRow($table, $keyColumn, $entityId, $languageCode, array $payload, $userId)
    {
        $entityId = intval($entityId);
        if ($entityId <= 0) {
            return;
        }

        $language = $this->normalizeLanguageCode($languageCode);
        $existing = $this->db->fetchRow(
            "SELECT id FROM {$table} WHERE {$keyColumn} = ? AND language_code = ?",
            [$entityId, $language]
        );

        $payload['updated_by'] = $userId ? intval($userId) : null;
        if ($existing) {
            $this->db->update($table, $payload, "{$keyColumn} = ? AND language_code = ?", [$entityId, $language]);
            return;
        }

        $payload[$keyColumn] = $entityId;
        $payload['language_code'] = $language;
        $payload['created_by'] = $userId ? intval($userId) : null;
        $this->db->insert($table, $payload);
    }

    private function upsertSkillMapTranslation($mapId, $languageCode, array $localizedData, $userId)
    {
        $title = trim(strval($localizedData['title'] ?? ''));
        if ($title === '') {
            return;
        }

        $this->upsertLocalizedRow('skill_map_translations', 'skill_map_id', $mapId, $languageCode, [
            'title' => $title,
            'note' => array_key_exists('note', $localizedData) ? (trim(strval($localizedData['note'] ?? '')) ?: null) : null
        ], $userId);
    }

    private function upsertCategoryTranslation($categoryId, $languageCode, $name, $userId)
    {
        $name = trim(strval($name ?? ''));
        if ($name === '') {
            return;
        }

        $this->upsertLocalizedRow('skill_map_category_translations', 'category_id', $categoryId, $languageCode, [
            'name' => $name
        ], $userId);
    }

    private function upsertItemTranslation($itemId, $languageCode, array $localizedData, $userId)
    {
        $name = trim(strval($localizedData['name'] ?? ''));
        if ($name === '') {
            return;
        }

        $this->upsertLocalizedRow('skill_map_item_translations', 'item_id', $itemId, $languageCode, [
            'name' => $name,
            'description' => array_key_exists('description', $localizedData) ? (trim(strval($localizedData['description'] ?? '')) ?: null) : null
        ], $userId);
    }

    private function upsertOjtPlanTranslation($planId, $languageCode, array $localizedData, $userId)
    {
        $title = trim(strval($localizedData['title'] ?? ''));
        if ($title === '') {
            return;
        }

        $this->upsertLocalizedRow('ojt_plan_translations', 'plan_id', $planId, $languageCode, [
            'title' => $title,
            'note' => array_key_exists('note', $localizedData) ? (trim(strval($localizedData['note'] ?? '')) ?: null) : null
        ], $userId);
    }

    private function upsertOjtTaskTranslation($taskId, $languageCode, array $localizedData, $userId)
    {
        $title = trim(strval($localizedData['title'] ?? ''));
        if ($title === '') {
            return;
        }

        $this->upsertLocalizedRow('ojt_plan_task_translations', 'task_id', $taskId, $languageCode, [
            'title' => $title,
            'note' => array_key_exists('note', $localizedData) ? (trim(strval($localizedData['note'] ?? '')) ?: null) : null
        ], $userId);
    }

    private function applySkillMapTranslations(array $rows, $languageCode)
    {
        if (!$rows) {
            return [];
        }

        $targetLanguage = $this->normalizeLanguageCode($languageCode ?: '');
        $translations = $this->fetchIndexedTranslations(
            'skill_map_translations',
            'skill_map_id',
            array_map(function ($row) {
                return intval($row['id'] ?? 0);
            }, $rows),
            $targetLanguage
        );

        foreach ($rows as &$row) {
            $defaultLanguage = $this->normalizeLanguageCode($row['default_language'] ?? 'ja');
            $row['default_language'] = $defaultLanguage;
            $row['content_language'] = $defaultLanguage;
            if ($targetLanguage !== $defaultLanguage && isset($translations[intval($row['id'] ?? 0)])) {
                $translation = $translations[intval($row['id'] ?? 0)];
                $row['title'] = $translation['title'];
                $row['note'] = $translation['note'];
                $row['content_language'] = $targetLanguage;
            }
        }
        unset($row);

        return $rows;
    }

    private function applyOjtPlanTranslations(array $rows, $languageCode)
    {
        if (!$rows) {
            return [];
        }

        $targetLanguage = $this->normalizeLanguageCode($languageCode ?: '');
        $translations = $this->fetchIndexedTranslations(
            'ojt_plan_translations',
            'plan_id',
            array_map(function ($row) {
                return intval($row['id'] ?? 0);
            }, $rows),
            $targetLanguage
        );

        foreach ($rows as &$row) {
            $defaultLanguage = $this->normalizeLanguageCode($row['default_language'] ?? 'ja');
            $row['default_language'] = $defaultLanguage;
            $row['content_language'] = $defaultLanguage;
            if ($targetLanguage !== $defaultLanguage && isset($translations[intval($row['id'] ?? 0)])) {
                $translation = $translations[intval($row['id'] ?? 0)];
                $row['title'] = $translation['title'];
                $row['note'] = $translation['note'];
                $row['content_language'] = $targetLanguage;
            }
        }
        unset($row);

        return $rows;
    }

    private function getUser($userId)
    {
        $row = $this->db->fetchRow(
            "SELECT id, role, department_id FROM users WHERE id = ? AND IFNULL(is_active, 1) = 1",
            [intval($userId)]
        );
        if (!$row) {
            throw new Exception('ユーザーが見つかりません。');
        }
        $departmentMap = $this->getCurrentDepartmentIdsForUsers([intval($row['id'] ?? 0)]);
        $row['department_ids'] = $departmentMap[intval($row['id'] ?? 0)] ?? array_values(array_filter([intval($row['department_id'] ?? 0)]));
        return $row;
    }

    private function getCurrentDepartmentIdsForUsers(array $userIds, ?string $rangeStart = null, ?string $rangeEnd = null): array
    {
        $normalizedIds = array_values(array_unique(array_filter(array_map('intval', $userIds), function ($value) {
            return $value > 0;
        })));
        if (empty($normalizedIds)) {
            return [];
        }

        $effectiveStart = $rangeStart ?: date('Y-m-d');
        $effectiveEnd = $rangeEnd ?: $effectiveStart;

        [$placeholders, $params] = $this->buildIntInClause($normalizedIds);
        $rows = $this->db->fetchAll(
            "SELECT user_id, department_id
             FROM user_department_memberships
             WHERE user_id IN ({$placeholders})
               AND effective_from <= ?
               AND (effective_to IS NULL OR effective_to >= ?)",
            array_merge($params, [$effectiveEnd, $effectiveStart])
        ) ?: [];

        $departmentMap = [];
        foreach ($rows as $row) {
            $targetUserId = intval($row['user_id'] ?? 0);
            $departmentId = intval($row['department_id'] ?? 0);
            if ($targetUserId <= 0 || $departmentId <= 0) {
                continue;
            }
            if (!isset($departmentMap[$targetUserId])) {
                $departmentMap[$targetUserId] = [];
            }
            $departmentMap[$targetUserId][$departmentId] = true;
        }

        $missingIds = array_values(array_filter($normalizedIds, function ($userId) use ($departmentMap) {
            return empty($departmentMap[$userId]);
        }));
        if (!empty($missingIds)) {
            [$fallbackPlaceholders, $fallbackParams] = $this->buildIntInClause($missingIds);
            $fallbackRows = $this->db->fetchAll(
                "SELECT id, department_id
                 FROM users
                 WHERE id IN ({$fallbackPlaceholders})
                   AND IFNULL(is_active, 1) = 1",
                $fallbackParams
            ) ?: [];

            foreach ($fallbackRows as $row) {
                $targetUserId = intval($row['id'] ?? 0);
                $departmentId = intval($row['department_id'] ?? 0);
                if ($targetUserId <= 0 || $departmentId <= 0) {
                    continue;
                }
                $departmentMap[$targetUserId] = [$departmentId => true];
            }
        }

        foreach ($departmentMap as $targetUserId => $departmentIds) {
            $ids = array_map('intval', array_keys($departmentIds));
            sort($ids, SORT_NUMERIC);
            $departmentMap[$targetUserId] = $ids;
        }

        return $departmentMap;
    }

    private function userHasDepartment(array $user, $departmentId): bool
    {
        $targetDepartmentId = intval($departmentId);
        if ($targetDepartmentId <= 0) {
            return false;
        }

        $departmentIds = array_map('intval', is_array($user['department_ids'] ?? null) ? $user['department_ids'] : []);
        if (empty($departmentIds) && intval($user['department_id'] ?? 0) > 0) {
            $departmentIds[] = intval($user['department_id']);
        }

        return in_array($targetDepartmentId, $departmentIds, true);
    }

    private function assertWritable($userId)
    {
        $user = $this->getUser($userId);
        if (!in_array($user['role'], ['admin', 'editor'], true)) {
            throw new Exception('この操作はadministrator/editorのみ実行できます。');
        }
        return $user;
    }

    private function assertViewableDepartment($user, $departmentId)
    {
        if (($user['role'] ?? '') === 'admin') {
            return;
        }
        if (!$this->userHasDepartment($user, $departmentId)) {
            throw new Exception('この組織のデータをViewするauthorityがありません。');
        }
    }

    private function assertWritableDepartment($user, $departmentId)
    {
        if (($user['role'] ?? '') === 'admin') {
            return;
        }
        if (!$this->userHasDepartment($user, $departmentId)) {
            throw new Exception('この組織のデータをEditするauthorityがありません。');
        }
    }

    private function getMapRow($mapId)
    {
        $row = $this->db->fetchRow(
            "SELECT sm.*, d.name AS department_name, u.username AS created_by_name
             FROM skill_maps sm
             JOIN departments d ON d.id = sm.department_id
             LEFT JOIN users u ON u.id = sm.created_by
             WHERE sm.id = ?",
            [intval($mapId)]
        );
        if (!$row) {
            throw new Exception('スキルマップが見つかりません。');
        }
        return $row;
    }

    private function getEffectiveMapRowForDepartment($departmentId, ?string $asOfMonth = null)
    {
        $targetDepartmentId = intval($departmentId);
        if ($targetDepartmentId <= 0) {
            return null;
        }

        if ($asOfMonth !== null && trim($asOfMonth) !== '') {
            $month = $this->normalizeMonth($asOfMonth);
            $row = $this->db->fetchRow(
                "SELECT sm.*, d.name AS department_name, u.username AS created_by_name
                 FROM skill_maps sm
                 JOIN departments d ON d.id = sm.department_id
                 LEFT JOIN users u ON u.id = sm.created_by
                 WHERE sm.department_id = ? AND sm.version_month <= ?
                 ORDER BY sm.version_month DESC, sm.is_current DESC, sm.updated_at DESC, sm.id DESC
                 LIMIT 1",
                [$targetDepartmentId, $month]
            );
            if ($row) {
                return $row;
            }
        }

        return $this->db->fetchRow(
            "SELECT sm.*, d.name AS department_name, u.username AS created_by_name
             FROM skill_maps sm
             JOIN departments d ON d.id = sm.department_id
             LEFT JOIN users u ON u.id = sm.created_by
             WHERE sm.department_id = ?
             ORDER BY sm.is_current DESC, sm.version_month DESC, sm.updated_at DESC, sm.id DESC
             LIMIT 1",
            [$targetDepartmentId]
        ) ?: null;
    }

    private function saveProgressSnapshot($userId, $skillItemId, array $payload, $recordedBy, ?string $snapshotMonth = null): void
    {
        $targetUserId = intval($userId);
        $targetSkillItemId = intval($skillItemId);
        if ($targetUserId <= 0 || $targetSkillItemId <= 0) {
            return;
        }

        $month = $this->normalizeMonth($snapshotMonth ?: date('Y-m'));
        $snapshotPayload = [
            'acquired_count' => max(0, intval($payload['acquired_count'] ?? 0)),
            'level' => max(0, min(5, intval($payload['level'] ?? 0))),
            'note' => array_key_exists('note', $payload) ? $payload['note'] : null,
            'recorded_by' => $recordedBy ? intval($recordedBy) : null
        ];

        $existing = $this->db->fetchRow(
            "SELECT id FROM user_skill_progress_snapshots WHERE user_id = ? AND skill_item_id = ? AND snapshot_month = ?",
            [$targetUserId, $targetSkillItemId, $month]
        );

        if ($existing) {
            $this->db->update(
                'user_skill_progress_snapshots',
                $snapshotPayload,
                'user_id = ? AND skill_item_id = ? AND snapshot_month = ?',
                [$targetUserId, $targetSkillItemId, $month]
            );
            return;
        }

        $this->db->insert('user_skill_progress_snapshots', $snapshotPayload + [
            'user_id' => $targetUserId,
            'skill_item_id' => $targetSkillItemId,
            'snapshot_month' => $month
        ]);
    }

    private function getProgressRowsForUsersAndItems(array $memberIds, array $itemIds, ?string $asOfMonth = null): array
    {
        $normalizedMemberIds = array_values(array_unique(array_filter(array_map('intval', $memberIds), function ($value) {
            return $value > 0;
        })));
        $normalizedItemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds), function ($value) {
            return $value > 0;
        })));

        if (empty($normalizedMemberIds) || empty($normalizedItemIds)) {
            return [];
        }

        $userPlaceholders = implode(',', array_fill(0, count($normalizedMemberIds), '?'));
        $itemPlaceholders = implode(',', array_fill(0, count($normalizedItemIds), '?'));

        if ($asOfMonth !== null && trim($asOfMonth) !== '') {
            $month = $this->normalizeMonth($asOfMonth);
            $rows = $this->db->fetchAll(
                "SELECT s.user_id, s.skill_item_id, s.acquired_count, s.level, s.note, s.recorded_at AS updated_at, s.snapshot_month
                 FROM user_skill_progress_snapshots s
                 WHERE s.user_id IN ({$userPlaceholders})
                   AND s.skill_item_id IN ({$itemPlaceholders})
                   AND s.snapshot_month <= ?
                 ORDER BY s.snapshot_month DESC, s.recorded_at DESC, s.id DESC",
                array_merge($normalizedMemberIds, $normalizedItemIds, [$month])
            ) ?: [];

            $latestByKey = [];
            foreach ($rows as $row) {
                $key = intval($row['user_id'] ?? 0) . ':' . intval($row['skill_item_id'] ?? 0);
                if (!isset($latestByKey[$key])) {
                    $latestByKey[$key] = $row;
                }
            }

            return array_values($latestByKey);
        }

        return $this->db->fetchAll(
            "SELECT usp.user_id, usp.skill_item_id, usp.acquired_count, usp.level, usp.note, usp.updated_at
             FROM user_skill_progress usp
             WHERE usp.user_id IN ({$userPlaceholders})
               AND usp.skill_item_id IN ({$itemPlaceholders})",
            array_merge($normalizedMemberIds, $normalizedItemIds)
        ) ?: [];
    }

    private function getDepartmentRow($departmentId)
    {
        $row = $this->db->fetchRow("SELECT id, name FROM departments WHERE id = ?", [intval($departmentId)]);
        if (!$row) {
            throw new Exception('指定された組織が存在しません。');
        }
        return $row;
    }

    private function setCurrentOnly($departmentId, $mapId)
    {
        $this->db->query(
            "UPDATE skill_maps SET is_current = CASE WHEN id = ? THEN 1 ELSE 0 END WHERE department_id = ?",
            [intval($mapId), intval($departmentId)]
        );
    }

    private function getMapItemsGroupedInternal($mapId, $languageCode = null)
    {
        $map = $this->getMapRow($mapId);
        $defaultLanguage = $this->normalizeLanguageCode($map['default_language'] ?? 'ja');
        $targetLanguage = $this->normalizeLanguageCode($languageCode ?: $defaultLanguage, $defaultLanguage);

        $categories = $this->db->fetchAll(
            "SELECT id, skill_map_id, name, sort_order
             FROM skill_map_categories
             WHERE skill_map_id = ?
             ORDER BY sort_order ASC, id ASC",
            [intval($mapId)]
        ) ?: [];

        $items = $this->db->fetchAll(
            "SELECT id, skill_map_id, category_id, name, description, difficulty, target_count, sort_order
             FROM skill_map_items
             WHERE skill_map_id = ?
             ORDER BY category_id ASC, sort_order ASC, id ASC",
            [intval($mapId)]
        ) ?: [];

        $categoryTranslations = [];
        $itemTranslations = [];
        if ($targetLanguage !== $defaultLanguage) {
            $categoryTranslations = $this->fetchIndexedTranslations(
                'skill_map_category_translations',
                'category_id',
                array_map(function ($category) {
                    return intval($category['id'] ?? 0);
                }, $categories),
                $targetLanguage
            );
            $itemTranslations = $this->fetchIndexedTranslations(
                'skill_map_item_translations',
                'item_id',
                array_map(function ($item) {
                    return intval($item['id'] ?? 0);
                }, $items),
                $targetLanguage
            );
        }

        $byCategory = [];
        foreach ($items as $item) {
            $itemId = intval($item['id']);
            $translated = $itemTranslations[$itemId] ?? null;
            $catId = intval($item['category_id']);
            if (!isset($byCategory[$catId])) {
                $byCategory[$catId] = [];
            }
            $byCategory[$catId][] = [
                'id' => $itemId,
                'name' => $translated['name'] ?? $item['name'],
                'description' => $translated['description'] ?? ($item['description'] ?? ''),
                'difficulty' => intval($item['difficulty'] ?? 1),
                'target_count' => intval($item['target_count'] ?? 1),
                'sort_order' => intval($item['sort_order'] ?? 0)
            ];
        }

        $result = [];
        foreach ($categories as $category) {
            $cid = intval($category['id']);
            $translated = $categoryTranslations[$cid] ?? null;
            $result[] = [
                'id' => $cid,
                'name' => $translated['name'] ?? $category['name'],
                'sort_order' => intval($category['sort_order'] ?? 0),
                'items' => $byCategory[$cid] ?? []
            ];
        }

        return $result;
    }

    private function getRelatedDepartmentScopeIds($departmentId)
    {
        $targetId = intval($departmentId);
        if ($targetId <= 0) {
            return [];
        }

        $rows = $this->db->fetchAll("SELECT id, parent_id, name FROM departments") ?: [];
        $byId = [];
        $childrenMap = [];

        foreach ($rows as $row) {
            $id = intval($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $byId[$id] = $row;
            $parentId = intval($row['parent_id'] ?? 0);
            if ($parentId > 0) {
                if (!isset($childrenMap[$parentId])) {
                    $childrenMap[$parentId] = [];
                }
                $childrenMap[$parentId][] = $id;
            }
        }

        if (!isset($byId[$targetId])) {
            return [];
        }

        $scoped = [$targetId => true];

        $cursor = intval($byId[$targetId]['parent_id'] ?? 0);
        while ($cursor > 0 && isset($byId[$cursor]) && !isset($scoped[$cursor])) {
            $scoped[$cursor] = true;
            $cursor = intval($byId[$cursor]['parent_id'] ?? 0);
        }

        $queue = [$targetId];
        while (!empty($queue)) {
            $current = intval(array_shift($queue));
            foreach (($childrenMap[$current] ?? []) as $childId) {
                $child = intval($childId);
                if ($child <= 0 || isset($scoped[$child])) {
                    continue;
                }
                $scoped[$child] = true;
                $queue[] = $child;
            }
        }

        return array_keys($scoped);
    }

    private function normalizeResourceMatchName($value): string
    {
        $name = trim(strval($value ?? ''));
        if ($name === '') {
            return '';
        }

        $collapsed = preg_replace('/[[:space:]　]+/u', ' ', $name);
        return trim(strval($collapsed ?? $name));
    }

    private function appendResourceMatchName(array &$targetNames, array &$seenNames, $value): void
    {
        $normalized = $this->normalizeResourceMatchName($value);
        if ($normalized === '' || isset($seenNames[$normalized])) {
            return;
        }

        $seenNames[$normalized] = true;
        $targetNames[] = $normalized;
    }

    private function getCategoryTaskTypeMappings($mapId, $languageCode = null)
    {
        $map = $this->getMapRow($mapId);
        $categoryRows = $this->db->fetchAll(
            "SELECT id, name, sort_order
             FROM skill_map_categories
             WHERE skill_map_id = ?
             ORDER BY sort_order ASC, id ASC",
            [intval($mapId)]
        ) ?: [];

        if (empty($categoryRows)) {
            return [];
        }

        $displayCategoryMap = [];
        foreach ($this->getMapItemsGroupedInternal($mapId, $languageCode) as $category) {
            $displayCategoryMap[intval($category['id'] ?? 0)] = $category;
        }

        $itemRows = $this->db->fetchAll(
            "SELECT category_id, name
             FROM skill_map_items
             WHERE skill_map_id = ?
             ORDER BY category_id ASC, sort_order ASC, id ASC",
            [intval($mapId)]
        ) ?: [];

        $matchNamesByCategory = [];
        $matchNameKeysByCategory = [];
        $allMatchNameKeys = [];

        foreach ($categoryRows as $categoryRow) {
            $categoryId = intval($categoryRow['id'] ?? 0);
            if ($categoryId <= 0) {
                continue;
            }

            $matchNamesByCategory[$categoryId] = [];
            $matchNameKeysByCategory[$categoryId] = [];
            $displayCategory = $displayCategoryMap[$categoryId] ?? null;

            $this->appendResourceMatchName(
                $matchNamesByCategory[$categoryId],
                $matchNameKeysByCategory[$categoryId],
                $categoryRow['name'] ?? ''
            );
            $this->appendResourceMatchName(
                $matchNamesByCategory[$categoryId],
                $matchNameKeysByCategory[$categoryId],
                $displayCategory['name'] ?? ''
            );

            foreach (($displayCategory['items'] ?? []) as $displayItem) {
                $this->appendResourceMatchName(
                    $matchNamesByCategory[$categoryId],
                    $matchNameKeysByCategory[$categoryId],
                    $displayItem['name'] ?? ''
                );
            }
        }

        foreach ($itemRows as $itemRow) {
            $categoryId = intval($itemRow['category_id'] ?? 0);
            if ($categoryId <= 0) {
                continue;
            }

            if (!isset($matchNamesByCategory[$categoryId])) {
                $matchNamesByCategory[$categoryId] = [];
            }
            if (!isset($matchNameKeysByCategory[$categoryId])) {
                $matchNameKeysByCategory[$categoryId] = [];
            }

            $this->appendResourceMatchName(
                $matchNamesByCategory[$categoryId],
                $matchNameKeysByCategory[$categoryId],
                $itemRow['name'] ?? ''
            );
        }

        foreach ($matchNameKeysByCategory as $seenNames) {
            foreach (array_keys($seenNames) as $normalizedName) {
                $allMatchNameKeys[$normalizedName] = true;
            }
        }

        $taskTypesByName = [];
        if (!empty($allMatchNameKeys)) {
            $scopeDepartmentIds = $this->getRelatedDepartmentScopeIds(intval($map['department_id'] ?? 0));
            if (empty($scopeDepartmentIds)) {
                $scopeDepartmentIds = [intval($map['department_id'] ?? 0)];
            }
            [$departmentPlaceholders, $departmentParams] = $this->buildIntInClause($scopeDepartmentIds);
            $taskRows = $this->db->fetchAll(
                "SELECT tt.id, tt.name, tt.department_id, d.name AS department_name
                 FROM task_types tt
                 LEFT JOIN departments d ON d.id = tt.department_id
                 WHERE tt.department_id IN ({$departmentPlaceholders})
                 ORDER BY tt.name ASC, tt.department_id ASC, tt.id ASC",
                $departmentParams
            ) ?: [];

            foreach ($taskRows as $taskRow) {
                $taskName = $this->normalizeResourceMatchName($taskRow['name'] ?? '');
                if ($taskName === '' || !isset($allMatchNameKeys[$taskName])) {
                    continue;
                }
                if (!isset($taskTypesByName[$taskName])) {
                    $taskTypesByName[$taskName] = [];
                }
                $taskTypesByName[$taskName][] = [
                    'id' => intval($taskRow['id'] ?? 0),
                    'name' => $taskName,
                    'department_id' => intval($taskRow['department_id'] ?? 0),
                    'department_name' => $taskRow['department_name'] ?? ''
                ];
            }
        }

        $result = [];
        foreach ($categoryRows as $categoryRow) {
            $categoryId = intval($categoryRow['id'] ?? 0);
            $taskTypes = [];
            $seenTaskTypeIds = [];
            foreach ($matchNamesByCategory[$categoryId] ?? [] as $itemName) {
                foreach ($taskTypesByName[$itemName] ?? [] as $taskType) {
                    $taskTypeId = intval($taskType['id'] ?? 0);
                    if ($taskTypeId <= 0 || isset($seenTaskTypeIds[$taskTypeId])) {
                        continue;
                    }
                    $seenTaskTypeIds[$taskTypeId] = true;
                    $taskTypes[] = $taskType;
                }
            }

            $displayCategory = $displayCategoryMap[$categoryId] ?? null;
            $result[] = [
                'category_id' => $categoryId,
                'name' => $displayCategory['name'] ?? $categoryRow['name'],
                'task_types' => $taskTypes,
                'task_type_ids' => array_map(function ($taskType) {
                    return intval($taskType['id'] ?? 0);
                }, $taskTypes)
            ];
        }

        return $result;
    }

    public function getCategoryResourceSummaries($mapId, $userId, $languageCode = null)
    {
        $user = $this->getUser($userId);
        $map = $this->getMapRow($mapId);
        $this->assertViewableDepartment($user, $map['department_id']);

        $categoryMappings = $this->getCategoryTaskTypeMappings($mapId, $languageCode);
        $allTaskTypeIds = [];
        foreach ($categoryMappings as $mapping) {
            foreach ($mapping['task_type_ids'] as $taskTypeId) {
                $n = intval($taskTypeId);
                if ($n > 0) {
                    $allTaskTypeIds[$n] = true;
                }
            }
        }

        $projectCounts = [];
        $knowledgeCounts = [];
        if (!empty($allTaskTypeIds)) {
            $projectManager = new Project($this->db);
            $knowledgeManager = new KnowledgeAsset($this->db);
            $projectCounts = $projectManager->countAccessibleByTaskTypeIds(array_keys($allTaskTypeIds), $userId);
            $knowledgeCounts = $knowledgeManager->countAccessibleByTaskTypeIds(array_keys($allTaskTypeIds), $userId);
        }

        $summaries = [];
        foreach ($categoryMappings as $mapping) {
            $projectCount = 0;
            $knowledgeCount = 0;
            foreach ($mapping['task_type_ids'] as $taskTypeId) {
                $projectCount += intval($projectCounts[intval($taskTypeId)] ?? 0);
                $knowledgeCount += intval($knowledgeCounts[intval($taskTypeId)] ?? 0);
            }

            $summaries[] = [
                'category_id' => intval($mapping['category_id'] ?? 0),
                'name' => $mapping['name'] ?? '',
                'task_type_count' => count($mapping['task_type_ids'] ?? []),
                'task_types' => $mapping['task_types'] ?? [],
                'task_type_ids' => $mapping['task_type_ids'] ?? [],
                'project_count' => $projectCount,
                'knowledge_count' => $knowledgeCount,
                'total_count' => $projectCount + $knowledgeCount
            ];
        }

        return $summaries;
    }

    public function getCategoryResources($mapId, $categoryId, $userId, $languageCode = null)
    {
        $categoryId = intval($categoryId);
        if ($categoryId <= 0) {
            throw new Exception('category_id が必要です。');
        }

        $user = $this->getUser($userId);
        $map = $this->getMapRow($mapId);
        $this->assertViewableDepartment($user, $map['department_id']);

        $categoryMappings = $this->getCategoryResourceSummaries($mapId, $userId, $languageCode);
        $selectedCategory = null;
        foreach ($categoryMappings as $mapping) {
            if (intval($mapping['category_id'] ?? 0) === $categoryId) {
                $selectedCategory = $mapping;
                break;
            }
        }
        if (!$selectedCategory) {
            throw new Exception('指定されたlarge項目が見つかりません。');
        }

        $taskTypeIds = array_values(array_unique(array_filter(array_map('intval', $selectedCategory['task_type_ids'] ?? []), function ($id) {
            return $id > 0;
        })));

        $projects = [];
        $knowledgeAssets = [];
        if (!empty($taskTypeIds)) {
            $projectManager = new Project($this->db);
            $knowledgeManager = new KnowledgeAsset($this->db);
            $projects = $projectManager->getAccessibleProjectsByTaskTypeIds($taskTypeIds, $userId, $languageCode, ['limit' => 120]);
            $knowledgeAssets = $knowledgeManager->getAccessibleAssetsByTaskTypeIds($taskTypeIds, $userId, $languageCode, ['limit' => 120]);
        }

        $translatedMap = $this->applySkillMapTranslations([$map], $languageCode);
        $displayMap = $translatedMap[0] ?? $map;
        $department = $this->getDepartmentRow($map['department_id']);

        return [
            'map' => [
                'id' => intval($displayMap['id'] ?? $map['id']),
                'title' => $displayMap['title'] ?? $map['title'],
                'version_month' => $displayMap['version_month'] ?? $map['version_month'],
                'department_id' => intval($map['department_id']),
                'department_name' => $department['name'] ?? ''
            ],
            'category' => $selectedCategory,
            'projects' => $projects,
            'knowledge_assets' => $knowledgeAssets
        ];
    }

    private function createOrUpdateSnapshot($mapId, $snapshotMonth, $userId = null)
    {
        $month = $this->normalizeMonth($snapshotMonth);
        $map = $this->getMapRow($mapId);
        $payload = [
            'map' => [
                'id' => intval($map['id']),
                'department_id' => intval($map['department_id']),
                'title' => $map['title'],
                'version_month' => $map['version_month'],
                'status' => $map['status'],
                'note' => $map['note']
            ],
            'categories' => $this->getMapItemsGroupedInternal($mapId)
        ];

        $existing = $this->db->fetchRow(
            "SELECT id FROM skill_map_snapshots WHERE skill_map_id = ? AND snapshot_month = ?",
            [intval($mapId), $month]
        );
        if ($existing) {
            $this->db->update('skill_map_snapshots', [
                'snapshot_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'created_by' => $userId ? intval($userId) : null
            ], 'id = ?', [intval($existing['id'])]);
            return intval($existing['id']);
        }

        $id = $this->db->insert('skill_map_snapshots', [
            'skill_map_id' => intval($mapId),
            'snapshot_month' => $month,
            'snapshot_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'created_by' => $userId ? intval($userId) : null
        ]);

        return intval($id ?: 0);
    }

    private function cloneMapStructure($sourceMapId, $targetMapId): void
    {
        $sourceCategories = $this->getMapItemsGroupedInternal($sourceMapId);
        foreach ($sourceCategories as $category) {
            $categoryId = $this->db->insert('skill_map_categories', [
                'skill_map_id' => intval($targetMapId),
                'name' => $category['name'] ?? 'カテゴリ',
                'sort_order' => intval($category['sort_order'] ?? 0)
            ]);

            $items = is_array($category['items'] ?? null) ? $category['items'] : [];
            foreach ($items as $item) {
                $this->db->insert('skill_map_items', [
                    'skill_map_id' => intval($targetMapId),
                    'category_id' => intval($categoryId),
                    'name' => $item['name'] ?? '項目',
                    'description' => trim(strval($item['description'] ?? '')) ?: null,
                    'difficulty' => max(1, min(5, intval($item['difficulty'] ?? 1))),
                    'target_count' => max(0, intval($item['target_count'] ?? 0)),
                    'sort_order' => intval($item['sort_order'] ?? 0)
                ]);
            }
        }
    }

    private function ensureHelpSampleMap()
    {
        $helpDepartment = $this->db->fetchRow("SELECT id FROM departments WHERE name = 'Help' LIMIT 1");
        if (!$helpDepartment) {
            $helpDepartmentId = $this->db->insert('departments', [
                'name' => 'Help',
                'description' => 'Help運用部門（自動作成）',
                'parent_id' => null,
                'approval_route_id' => null
            ]);
        } else {
            $helpDepartmentId = intval($helpDepartment['id']);
        }

        if (intval($helpDepartmentId) <= 0) {
            return;
        }

        $exists = $this->db->fetchRow(
            "SELECT id FROM skill_maps WHERE department_id = ? LIMIT 1",
            [intval($helpDepartmentId)]
        );

        $createdBy = $this->resolveSystemUserId();
        if ($exists) {
            if ($createdBy > 0) {
                $this->syncHelpSampleMapTranslations(intval($exists['id']), $createdBy);
            }
            return;
        }

        if ($createdBy <= 0) {
            return;
        }

        $mapId = $this->db->insert('skill_maps', [
            'department_id' => intval($helpDepartmentId),
            'title' => 'Help組織 スキルマップ（サンプル）',
            'version_month' => date('Y-m'),
            'status' => 'active',
            'is_current' => 1,
            'note' => '初回導入向けサンプル。実業務に合わせてEditしてください。',
            'created_by' => intval($createdBy)
        ]);

        if (!$mapId) {
            return;
        }

        $sample = [
            [
                'name' => 'システム基礎',
                'items' => [
                    ['name' => 'ログインと画面遷移', 'difficulty' => 1, 'target_count' => 1],
                    ['name' => 'Help searchとFAQ活用', 'difficulty' => 1, 'target_count' => 1],
                    ['name' => '通知confirmationと既読管理', 'difficulty' => 1, 'target_count' => 1]
                ]
            ],
            [
                'name' => '動画manual運用',
                'items' => [
                    ['name' => '新規プロジェクト作成', 'difficulty' => 2, 'target_count' => 2],
                    ['name' => '動画/画像Upload', 'difficulty' => 2, 'target_count' => 3],
                    ['name' => '要素Edit（Text/図形）', 'difficulty' => 3, 'target_count' => 4],
                    ['name' => 'Subtitles・クイズ設定', 'difficulty' => 3, 'target_count' => 3]
                ]
            ],
            [
                'name' => '承認・knowledge連携',
                'items' => [
                    ['name' => '承認申請/remand対応', 'difficulty' => 3, 'target_count' => 2],
                    ['name' => 'knowledge資産登録', 'difficulty' => 2, 'target_count' => 2],
                    ['name' => '検索しやすいタグdesign', 'difficulty' => 2, 'target_count' => 2]
                ]
            ],
            [
                'name' => 'administrator運用',
                'items' => [
                    ['name' => '組織/Users', 'difficulty' => 3, 'target_count' => 2],
                    ['name' => 'Analyticsの分析', 'difficulty' => 4, 'target_count' => 2],
                    ['name' => '教育計画（OJT）update', 'difficulty' => 3, 'target_count' => 2]
                ]
            ]
        ];

        $this->db->beginTransaction();
        try {
            foreach ($sample as $cIndex => $category) {
                $categoryId = $this->db->insert('skill_map_categories', [
                    'skill_map_id' => intval($mapId),
                    'name' => $category['name'],
                    'sort_order' => $cIndex + 1
                ]);

                foreach (($category['items'] ?? []) as $iIndex => $item) {
                    $this->db->insert('skill_map_items', [
                        'skill_map_id' => intval($mapId),
                        'category_id' => intval($categoryId),
                        'name' => $item['name'],
                        'description' => null,
                        'difficulty' => intval($item['difficulty'] ?? 1),
                        'target_count' => intval($item['target_count'] ?? 1),
                        'sort_order' => $iIndex + 1
                    ]);
                }
            }
            $this->db->commit();
            $this->createOrUpdateSnapshot($mapId, date('Y-m'), $createdBy);
            $this->syncHelpSampleMapTranslations(intval($mapId), $createdBy);
        } catch (Exception $e) {
            $this->db->rollback();
        }
    }

    private function ensureHelpSampleOjtPlan()
    {
        $helpDepartment = $this->db->fetchRow("SELECT id FROM departments WHERE name = 'Help' LIMIT 1");
        if (!$helpDepartment) {
            return;
        }

        $helpDepartmentId = intval($helpDepartment['id']);
        if ($helpDepartmentId <= 0) {
            return;
        }

        $exists = $this->db->fetchRow(
            "SELECT id FROM ojt_plans WHERE department_id = ? AND title = ? LIMIT 1",
            [$helpDepartmentId, 'Help運用 OJT サンプル計画']
        );

        $createdBy = $this->resolveSystemUserId();
        if ($exists) {
            if ($createdBy > 0) {
                $this->syncHelpSampleOjtPlanTranslations(intval($exists['id']), $createdBy);
            }
            return;
        }

        if ($createdBy <= 0) {
            return;
        }

        $owner = $this->db->fetchRow(
            "SELECT id FROM users WHERE department_id = ? AND IFNULL(is_active, 1) = 1 ORDER BY FIELD(role, 'admin', 'editor', 'viewer'), id ASC LIMIT 1",
            [$helpDepartmentId]
        );
        $ownerUserId = $owner ? intval($owner['id']) : null;

        $startDate = date('Y-m-01');
        $dueDate = date('Y-m-d', strtotime('+30 days'));

        $planId = $this->db->insert('ojt_plans', [
            'department_id' => $helpDepartmentId,
            'title' => 'Help運用 OJT サンプル計画',
            'owner_user_id' => $ownerUserId,
            'start_date' => $startDate,
            'due_date' => $dueDate,
            'status' => 'in_progress',
            'priority' => 'high',
            'note' => '初回導入向けサンプル。実運用に合わせてタスクを置き換えてください。',
            'created_by' => $createdBy
        ]);

        if (!$planId) {
            return;
        }

        $latestMap = $this->db->fetchRow(
            "SELECT id FROM skill_maps WHERE department_id = ? ORDER BY is_current DESC, version_month DESC, id DESC LIMIT 1",
            [$helpDepartmentId]
        );
        $skillItems = [];
        if ($latestMap) {
            $skillItems = $this->db->fetchAll(
                "SELECT id, name FROM skill_map_items WHERE skill_map_id = ? ORDER BY sort_order ASC, id ASC LIMIT 8",
                [intval($latestMap['id'])]
            ) ?: [];
        }

        $sampleTasks = [
            ['title' => 'Help searchで目的情報に到達する', 'offset' => 0, 'duration' => 3, 'progress' => 40, 'status' => 'in_progress'],
            ['title' => 'New manual作成と動画Uploadを実施', 'offset' => 3, 'duration' => 4, 'progress' => 0, 'status' => 'planned'],
            ['title' => '承認申請を実行し通知ベルでconfirmationする', 'offset' => 7, 'duration' => 3, 'progress' => 0, 'status' => 'planned'],
            ['title' => 'スキル習得入力を登録し分析画面でconfirmation', 'offset' => 10, 'duration' => 4, 'progress' => 0, 'status' => 'planned'],
            ['title' => 'OJTタスクupdateと完了処理まで実施', 'offset' => 14, 'duration' => 5, 'progress' => 0, 'status' => 'planned']
        ];

        foreach ($sampleTasks as $index => $task) {
            $skillItemId = isset($skillItems[$index]['id']) ? intval($skillItems[$index]['id']) : null;
            $taskStart = date('Y-m-d', strtotime($startDate . ' +' . intval($task['offset']) . ' day'));
            $taskDue = date('Y-m-d', strtotime($taskStart . ' +' . intval($task['duration']) . ' day'));

            $this->db->insert('ojt_plan_tasks', [
                'plan_id' => intval($planId),
                'title' => $task['title'],
                'assigned_user_id' => $ownerUserId,
                'skill_item_id' => $skillItemId,
                'start_date' => $taskStart,
                'due_date' => $taskDue,
                'progress' => intval($task['progress']),
                'status' => $task['status'],
                'note' => 'サンプルタスク',
                'sort_order' => $index + 1,
                'created_by' => $createdBy
            ]);
        }

        $this->syncHelpSampleOjtPlanTranslations(intval($planId), $createdBy);
    }

    private function syncHelpSampleMapTranslations($mapId, $userId)
    {
        $translations = [
            'title' => 'Help Department Skill Map (Sample)',
            'note' => 'Sample for initial onboarding. Edit it to match your actual operations.',
            'categories' => [
                'システム基礎' => 'System basics',
                '動画manual運用' => 'Video manual operations',
                '承認・knowledge連携' => 'Approval and knowledge linkage',
                'administrator運用' => 'Admin operations'
            ],
            'items' => [
                'ログインと画面遷移' => 'Login and screen navigation',
                'Help searchとFAQ活用' => 'Help search and FAQ usage',
                '通知confirmationと既読管理' => 'Notification review and read management',
                '新規プロジェクト作成' => 'New manual creation',
                '動画/画像Upload' => 'Video and image upload',
                '要素Edit（Text/図形）' => 'Element editing (text and shapes)',
                'Subtitles・クイズ設定' => 'Subtitle and quiz setup',
                '承認申請/remand対応' => 'Approval request and rework handling',
                'knowledge資産登録' => 'Knowledge asset registration',
                '検索しやすいタグdesign' => 'Search-friendly tag design',
                '組織/Users' => 'Department and user management',
                'Analyticsの分析' => 'Analytics review',
                '教育計画（OJT）update' => 'Training plan (OJT) updates'
            ]
        ];

        $this->upsertSkillMapTranslation($mapId, 'en', [
            'title' => $translations['title'],
            'note' => $translations['note']
        ], $userId);

        $categories = $this->db->fetchAll(
            "SELECT id, name FROM skill_map_categories WHERE skill_map_id = ? ORDER BY sort_order ASC, id ASC",
            [intval($mapId)]
        ) ?: [];
        foreach ($categories as $category) {
            $name = $category['name'] ?? '';
            if (isset($translations['categories'][$name])) {
                $this->upsertCategoryTranslation(intval($category['id']), 'en', $translations['categories'][$name], $userId);
            }
        }

        $items = $this->db->fetchAll(
            "SELECT id, name FROM skill_map_items WHERE skill_map_id = ? ORDER BY sort_order ASC, id ASC",
            [intval($mapId)]
        ) ?: [];
        foreach ($items as $item) {
            $name = $item['name'] ?? '';
            if (isset($translations['items'][$name])) {
                $this->upsertItemTranslation(intval($item['id']), 'en', [
                    'name' => $translations['items'][$name],
                    'description' => null
                ], $userId);
            }
        }
    }

    private function syncHelpSampleOjtPlanTranslations($planId, $userId)
    {
        $this->upsertOjtPlanTranslation($planId, 'en', [
            'title' => 'Help operations OJT sample plan',
            'note' => 'Sample for initial onboarding. Replace the tasks to match your real operation.'
        ], $userId);

        $taskTranslations = [
            'Help searchで目的情報に到達する' => 'Reach the target information by using Help search',
            'New manual作成と動画Uploadを実施' => 'Create a new manual and upload a video',
            '承認申請を実行し通知ベルでconfirmationする' => 'Submit an approval request and confirm it from the notification bell',
            'スキル習得入力を登録し分析画面でconfirmation' => 'Record skill progress and review it on the analytics screen',
            'OJTタスクupdateと完了処理まで実施' => 'Update OJT tasks through completion'
        ];

        $tasks = $this->db->fetchAll(
            "SELECT id, title FROM ojt_plan_tasks WHERE plan_id = ? ORDER BY sort_order ASC, id ASC",
            [intval($planId)]
        ) ?: [];
        foreach ($tasks as $task) {
            $title = $task['title'] ?? '';
            if (isset($taskTranslations[$title])) {
                $this->upsertOjtTaskTranslation(intval($task['id']), 'en', [
                    'title' => $taskTranslations[$title],
                    'note' => 'Sample task'
                ], $userId);
            }
        }
    }

    private function resolveSystemUserId()
    {
        $admin = $this->db->fetchRow("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");
        if ($admin) {
            return intval($admin['id']);
        }
        $user = $this->db->fetchRow("SELECT id FROM users ORDER BY id ASC LIMIT 1");
        return $user ? intval($user['id']) : 0;
    }

    public function listMaps($query, $userId, $languageCode = null)
    {
        $user = $this->getUser($userId);
        $departmentId = intval($query['department_id'] ?? 0);
        $where = [];
        $params = [];

        if ($departmentId > 0) {
            $this->assertViewableDepartment($user, $departmentId);
            $where[] = 'sm.department_id = ?';
            $params[] = $departmentId;
        } elseif (($user['role'] ?? '') !== 'admin') {
            $departmentIds = array_map('intval', is_array($user['department_ids'] ?? null) ? $user['department_ids'] : []);
            if (empty($departmentIds) && intval($user['department_id'] ?? 0) > 0) {
                $departmentIds[] = intval($user['department_id']);
            }
            if (empty($departmentIds)) {
                return [];
            }
            [$placeholders, $departmentParams] = $this->buildIntInClause($departmentIds);
            $where[] = "sm.department_id IN ({$placeholders})";
            $params = array_merge($params, $departmentParams);
        }

        $sql = "
            SELECT sm.*, d.name AS department_name, u.username AS created_by_name,
                   COUNT(DISTINCT c.id) AS category_count,
                   COUNT(DISTINCT i.id) AS item_count
            FROM skill_maps sm
            JOIN departments d ON d.id = sm.department_id
            LEFT JOIN users u ON u.id = sm.created_by
            LEFT JOIN skill_map_categories c ON c.skill_map_id = sm.id
            LEFT JOIN skill_map_items i ON i.skill_map_id = sm.id
        ";

        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $sql .= "
            GROUP BY sm.id
            ORDER BY sm.is_current DESC, sm.version_month DESC, sm.updated_at DESC
        ";

        $rows = $this->db->fetchAll($sql, $params) ?: [];
        foreach ($rows as &$row) {
            $row['id'] = intval($row['id']);
            $row['department_id'] = intval($row['department_id']);
            $row['is_current'] = intval($row['is_current'] ?? 0);
            $row['category_count'] = intval($row['category_count'] ?? 0);
            $row['item_count'] = intval($row['item_count'] ?? 0);
        }
        unset($row);

        return $this->applySkillMapTranslations($rows, $languageCode);
    }

    public function getMap($mapId, $userId, $languageCode = null, ?string $asOfMonth = null)
    {
        $user = $this->getUser($userId);
        $map = $this->getMapRow($mapId);
        if ($asOfMonth !== null && trim($asOfMonth) !== '') {
            $effectiveMap = $this->getEffectiveMapRowForDepartment(intval($map['department_id'] ?? 0), $asOfMonth);
            if ($effectiveMap) {
                $map = $effectiveMap;
                $mapId = intval($effectiveMap['id'] ?? 0);
            }
        }
        $this->assertViewableDepartment($user, $map['department_id']);

        $map['id'] = intval($map['id']);
        $map['department_id'] = intval($map['department_id']);
        $map['is_current'] = intval($map['is_current'] ?? 0);
        $translated = $this->applySkillMapTranslations([$map], $languageCode);
        $map = $translated[0] ?? $map;
        $map['categories'] = $this->getMapItemsGroupedInternal($mapId, $languageCode);
        $resourceSummaryByCategory = [];
        foreach ($this->getCategoryResourceSummaries($mapId, $userId, $languageCode) as $summary) {
            $resourceSummaryByCategory[intval($summary['category_id'] ?? 0)] = $summary;
        }
        foreach ($map['categories'] as &$category) {
            $categoryId = intval($category['id'] ?? 0);
            $category['resource_summary'] = $resourceSummaryByCategory[$categoryId] ?? [
                'category_id' => $categoryId,
                'name' => $category['name'] ?? '',
                'task_type_count' => 0,
                'task_types' => [],
                'task_type_ids' => [],
                'project_count' => 0,
                'knowledge_count' => 0,
                'total_count' => 0
            ];
        }
        unset($category);
        $map['history'] = $this->getHistory($mapId, $userId);
        $map['members'] = $this->getDepartmentMembers($map['department_id'], $map['version_month'] ?? null);

        return $map;
    }

    public function createMap($data, $userId, $languageCode = null)
    {
        $user = $this->assertWritable($userId);

        $departmentId = intval($data['department_id'] ?? 0);
        if ($departmentId <= 0) {
            throw new Exception('組織を選択してください。');
        }
        $this->getDepartmentRow($departmentId);
        $this->assertWritableDepartment($user, $departmentId);

        $contentLanguage = $this->normalizeLanguageCode($data['content_language_code'] ?? $languageCode ?? 'ja');
        $defaultLanguage = $this->normalizeLanguageCode($data['default_language'] ?? $contentLanguage);
        $month = $this->normalizeMonth($data['version_month'] ?? null);
        $title = trim(strval($data['title'] ?? ''));
        if ($title === '') {
            $title = 'スキルマップ ' . $month;
        }
        $note = trim(strval($data['note'] ?? '')) ?: null;

        $exists = $this->db->fetchRow(
            "SELECT id FROM skill_maps WHERE department_id = ? AND version_month = ?",
            [$departmentId, $month]
        );
        if ($exists) {
            throw new Exception('同じ組織・年月のスキルマップが既に存在します。');
        }

        $isCurrent = !array_key_exists('is_current', $data) || !empty($data['is_current']) ? 1 : 0;
        $this->db->beginTransaction();
        try {
            $mapId = $this->db->insert('skill_maps', [
                'department_id' => $departmentId,
                'title' => $title,
                'version_month' => $month,
                'status' => $this->normalizeStatus($data['status'] ?? 'active'),
                'default_language' => $defaultLanguage,
                'is_current' => $isCurrent,
                'note' => $note,
                'created_by' => intval($userId)
            ]);

            if (!$mapId) {
                throw new Exception('スキルマップの作成に失敗しました。');
            }

            if ($contentLanguage !== $defaultLanguage) {
                $this->upsertSkillMapTranslation($mapId, $contentLanguage, [
                    'title' => $title,
                    'note' => $note
                ], $userId);
            }

            if ($isCurrent) {
                $this->setCurrentOnly($departmentId, $mapId);
            }

            $cloneFromMapId = intval($data['clone_from_map_id'] ?? 0);
            if ($cloneFromMapId > 0) {
                $sourceMap = $this->getMapRow($cloneFromMapId);
                if (intval($sourceMap['department_id'] ?? 0) !== $departmentId) {
                    throw new Exception('Duplicate元スキルマップの組織が一致しません。');
                }
                $this->cloneMapStructure($cloneFromMapId, $mapId);
            }

            $this->createOrUpdateSnapshot($mapId, $month, $userId);
            $this->db->commit();
        } catch (Exception $error) {
            $this->db->rollback();
            throw $error;
        }

        return [
            'message' => 'スキルマップを作成しました。',
            'map' => $this->getMap($mapId, $userId, $contentLanguage)
        ];
    }

    public function updateMap($mapId, $data, $userId, $languageCode = null)
    {
        $user = $this->assertWritable($userId);
        $map = $this->getMapRow($mapId);
        $this->assertWritableDepartment($user, $map['department_id']);

        $defaultLanguage = $this->normalizeLanguageCode($map['default_language'] ?? 'ja');
        $contentLanguage = $this->normalizeLanguageCode($data['content_language_code'] ?? $languageCode ?? $defaultLanguage, $defaultLanguage);
        $payload = [];
        $localizedPayload = [];

        if (array_key_exists('title', $data)) {
            $title = trim(strval($data['title']));
            if ($title === '') {
                throw new Exception('Titleは必須です。');
            }
            if ($contentLanguage === $defaultLanguage) {
                $payload['title'] = $title;
            }
            $localizedPayload['title'] = $title;
        }

        if (array_key_exists('status', $data)) {
            $payload['status'] = $this->normalizeStatus($data['status']);
        }

        if (array_key_exists('note', $data)) {
            $note = trim(strval($data['note'])) ?: null;
            if ($contentLanguage === $defaultLanguage) {
                $payload['note'] = $note;
            }
            $localizedPayload['note'] = $note;
        }

        if (array_key_exists('version_month', $data)) {
            $month = $this->normalizeMonth($data['version_month']);
            if ($month !== strval($map['version_month'] ?? '')) {
                throw new Exception('既存スキルマップの年月は変更できません。新しい月は「New skill map」で前月版をDuplicateしてください。');
            }
            $dup = $this->db->fetchRow(
                "SELECT id FROM skill_maps WHERE department_id = ? AND version_month = ? AND id <> ?",
                [intval($map['department_id']), $month, intval($mapId)]
            );
            if ($dup) {
                throw new Exception('同じ組織・年月のスキルマップが既に存在します。');
            }
            $payload['version_month'] = $month;
        }

        if (array_key_exists('is_current', $data)) {
            $payload['is_current'] = !empty($data['is_current']) ? 1 : 0;
        }

        if (empty($payload) && empty($localizedPayload)) {
            throw new Exception('updatesubjectがありません。');
        }

        if (!empty($payload)) {
            $this->db->update('skill_maps', $payload, 'id = ?', [intval($mapId)]);
        }

        if ($contentLanguage !== $defaultLanguage && !empty($localizedPayload)) {
            $this->upsertSkillMapTranslation($mapId, $contentLanguage, $localizedPayload, $userId);
        }

        if (array_key_exists('is_current', $payload) && intval($payload['is_current']) === 1) {
            $this->setCurrentOnly($map['department_id'], $mapId);
        }

        $month = $payload['version_month'] ?? $map['version_month'];
        $this->createOrUpdateSnapshot($mapId, $month, $userId);

        return [
            'message' => 'スキルマップをupdateしました。',
            'map' => $this->getMap($mapId, $userId, $contentLanguage)
        ];
    }

    public function deleteMap($mapId, $userId)
    {
        $user = $this->assertWritable($userId);
        if (($user['role'] ?? '') !== 'admin') {
            throw new Exception('スキルマップDeleteはadministratorのみ実行できます。');
        }

        $this->db->delete('skill_maps', 'id = ?', [intval($mapId)]);
        return ['message' => 'スキルマップをDeleteしました。'];
    }

    public function getMapItems($mapId, $userId, $languageCode = null)
    {
        $user = $this->getUser($userId);
        $map = $this->getMapRow($mapId);
        $this->assertViewableDepartment($user, $map['department_id']);

        return $this->getMapItemsGroupedInternal($mapId, $languageCode);
    }

    public function saveMapItems($mapId, $data, $userId, $languageCode = null)
    {
        $user = $this->assertWritable($userId);
        $map = $this->getMapRow($mapId);
        $this->assertWritableDepartment($user, $map['department_id']);

        $defaultLanguage = $this->normalizeLanguageCode($map['default_language'] ?? 'ja');
        $contentLanguage = $this->normalizeLanguageCode($data['content_language_code'] ?? $languageCode ?? $defaultLanguage, $defaultLanguage);
        $categories = $data['categories'] ?? null;
        if (!is_array($categories)) {
            throw new Exception('categories 配列が必要です。');
        }

        $existingCategories = $this->db->fetchAll(
            "SELECT id, name FROM skill_map_categories WHERE skill_map_id = ?",
            [intval($mapId)]
        ) ?: [];
        $existingItems = $this->db->fetchAll(
            "SELECT id, name FROM skill_map_items WHERE skill_map_id = ?",
            [intval($mapId)]
        ) ?: [];

        $categoryByName = [];
        foreach ($existingCategories as $row) {
            $categoryByName[trim(strtolower($row['name']))] = intval($row['id']);
        }

        $itemByName = [];
        foreach ($existingItems as $row) {
            $itemByName[trim(strtolower($row['name']))] = intval($row['id']);
        }

        $keepCategoryIds = [];
        $keepItemIds = [];

        $this->db->beginTransaction();
        try {
            foreach ($categories as $cIndex => $category) {
                $categoryName = trim(strval($category['name'] ?? ''));
                if ($categoryName === '') {
                    continue;
                }

                $normalizedCategory = strtolower($categoryName);
                $categoryId = 0;
                if (!empty($category['id'])) {
                    $categoryId = intval($category['id']);
                } elseif (isset($categoryByName[$normalizedCategory])) {
                    $categoryId = intval($categoryByName[$normalizedCategory]);
                }

                $categoryPayload = [
                    'sort_order' => intval($category['sort_order'] ?? ($cIndex + 1))
                ];
                if ($contentLanguage === $defaultLanguage || $categoryId <= 0) {
                    $categoryPayload['name'] = $categoryName;
                }

                if ($categoryId > 0) {
                    $this->db->update('skill_map_categories', $categoryPayload, 'id = ? AND skill_map_id = ?', [
                        $categoryId,
                        intval($mapId)
                    ]);
                } else {
                    $categoryId = $this->db->insert('skill_map_categories', [
                        'skill_map_id' => intval($mapId),
                        'name' => $categoryName,
                        'sort_order' => $categoryPayload['sort_order']
                    ]);
                }

                if (!$categoryId) {
                    continue;
                }

                $categoryId = intval($categoryId);
                if ($contentLanguage !== $defaultLanguage) {
                    $this->upsertCategoryTranslation($categoryId, $contentLanguage, $categoryName, $userId);
                }
                $keepCategoryIds[$categoryId] = true;

                $items = is_array($category['items'] ?? null) ? $category['items'] : [];
                foreach ($items as $iIndex => $item) {
                    $itemName = trim(strval($item['name'] ?? ''));
                    if ($itemName === '') {
                        continue;
                    }

                    $normalizedItem = strtolower($itemName);
                    $itemId = 0;
                    if (!empty($item['id'])) {
                        $itemId = intval($item['id']);
                    } elseif (isset($itemByName[$normalizedItem])) {
                        $itemId = intval($itemByName[$normalizedItem]);
                    }

                    $difficulty = intval($item['difficulty'] ?? 1);
                    if ($difficulty < 1) {
                        $difficulty = 1;
                    }
                    if ($difficulty > 5) {
                        $difficulty = 5;
                    }

                    $targetCount = intval($item['target_count'] ?? 1);
                    if ($targetCount < 0) {
                        $targetCount = 0;
                    }
                    if ($targetCount > 999) {
                        $targetCount = 999;
                    }

                    $itemDescription = trim(strval($item['description'] ?? '')) ?: null;
                    $itemPayload = [
                        'category_id' => $categoryId,
                        'difficulty' => $difficulty,
                        'target_count' => $targetCount,
                        'sort_order' => intval($item['sort_order'] ?? ($iIndex + 1))
                    ];
                    if ($contentLanguage === $defaultLanguage || $itemId <= 0) {
                        $itemPayload['name'] = $itemName;
                        $itemPayload['description'] = $itemDescription;
                    }

                    if ($itemId > 0) {
                        $this->db->update('skill_map_items', $itemPayload, 'id = ? AND skill_map_id = ?', [
                            $itemId,
                            intval($mapId)
                        ]);
                    } else {
                        $itemId = $this->db->insert('skill_map_items', [
                            'skill_map_id' => intval($mapId),
                            'category_id' => $itemPayload['category_id'],
                            'name' => $itemName,
                            'description' => $itemDescription,
                            'difficulty' => $itemPayload['difficulty'],
                            'target_count' => $itemPayload['target_count'],
                            'sort_order' => $itemPayload['sort_order']
                        ]);
                    }

                    if ($itemId) {
                        $itemId = intval($itemId);
                        if ($contentLanguage !== $defaultLanguage) {
                            $this->upsertItemTranslation($itemId, $contentLanguage, [
                                'name' => $itemName,
                                'description' => $itemDescription
                            ], $userId);
                        }
                        $keepItemIds[$itemId] = true;
                    }
                }
            }

            $existingItemIds = array_map(function ($row) {
                return intval($row['id']);
            }, $existingItems);
            foreach ($existingItemIds as $existingId) {
                if (!isset($keepItemIds[$existingId])) {
                    $this->db->delete('skill_map_items', 'id = ? AND skill_map_id = ?', [
                        $existingId,
                        intval($mapId)
                    ]);
                }
            }

            $existingCategoryIds = array_map(function ($row) {
                return intval($row['id']);
            }, $existingCategories);
            foreach ($existingCategoryIds as $existingId) {
                if (!isset($keepCategoryIds[$existingId])) {
                    $this->db->delete('skill_map_categories', 'id = ? AND skill_map_id = ?', [
                        $existingId,
                        intval($mapId)
                    ]);
                }
            }

            $this->db->query(
                "DELETE c FROM skill_map_categories c
                 LEFT JOIN skill_map_items i ON i.category_id = c.id
                 WHERE c.skill_map_id = ?
                   AND i.id IS NULL",
                [intval($mapId)]
            );

            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollback();
            throw $e;
        }

        $this->createOrUpdateSnapshot($mapId, date('Y-m'), $userId);

        return [
            'message' => 'スキルマップ項目をSaveしました。',
            'categories' => $this->getMapItemsGroupedInternal($mapId, $contentLanguage)
        ];
    }

    public function getHistory($mapId, $userId)
    {
        $user = $this->getUser($userId);
        $map = $this->getMapRow($mapId);
        $this->assertViewableDepartment($user, $map['department_id']);

        $rows = $this->db->fetchAll(
            "SELECT s.id, s.snapshot_month, s.created_at, s.created_by, u.username AS created_by_name
             FROM skill_map_snapshots s
             LEFT JOIN users u ON u.id = s.created_by
             WHERE s.skill_map_id = ?
             ORDER BY s.snapshot_month DESC, s.created_at DESC",
            [intval($mapId)]
        ) ?: [];

        foreach ($rows as &$row) {
            $row['id'] = intval($row['id']);
            $row['created_by'] = intval($row['created_by'] ?? 0);
        }
        unset($row);

        return $rows;
    }

    public function createSnapshot($mapId, $data, $userId)
    {
        $user = $this->assertWritable($userId);
        $map = $this->getMapRow($mapId);
        $this->assertWritableDepartment($user, $map['department_id']);

        $month = $this->normalizeMonth($data['snapshot_month'] ?? $map['version_month']);
        $snapshotId = $this->createOrUpdateSnapshot($mapId, $month, $userId);

        return [
            'message' => 'スキルマップ履歴をSaveしました。',
            'snapshot_id' => intval($snapshotId),
            'snapshot_month' => $month,
            'history' => $this->getHistory($mapId, $userId)
        ];
    }

    public function syncItemsToTaskTypes($mapId, $data, $userId)
    {
        $user = $this->assertWritable($userId);
        $map = $this->getMapRow($mapId);
        $this->assertWritableDepartment($user, $map['department_id']);

        $targetDepartmentId = intval($data['department_id'] ?? $map['department_id']);
        $this->getDepartmentRow($targetDepartmentId);
        $this->assertWritableDepartment($user, $targetDepartmentId);

        $itemIds = [];
        if (!empty($data['item_ids']) && is_array($data['item_ids'])) {
            foreach ($data['item_ids'] as $itemId) {
                $n = intval($itemId);
                if ($n > 0) {
                    $itemIds[$n] = true;
                }
            }
        }

        $params = [intval($mapId)];
        $where = 'skill_map_id = ?';
        if (!empty($itemIds)) {
            $placeholders = implode(',', array_fill(0, count($itemIds), '?'));
            $where .= " AND id IN ($placeholders)";
            $params = array_merge($params, array_keys($itemIds));
        }

        $items = $this->db->fetchAll(
            "SELECT id, name, description FROM skill_map_items WHERE {$where} ORDER BY id ASC",
            $params
        ) ?: [];

        $created = 0;
        $skipped = 0;

        foreach ($items as $item) {
            $exists = $this->db->fetchRow(
                "SELECT id FROM task_types WHERE department_id = ? AND name = ? LIMIT 1",
                [intval($targetDepartmentId), $item['name']]
            );
            if ($exists) {
                $skipped++;
                continue;
            }

            $description = trim(strval($item['description'] ?? ''));
            if ($description === '') {
                $description = 'スキルマップ連携項目';
            }

            $this->db->insert('task_types', [
                'department_id' => intval($targetDepartmentId),
                'name' => $item['name'],
                'description' => $description
            ]);
            $created++;
        }

        return [
            'message' => 'Task typeへ転送しました。',
            'created_count' => $created,
            'skipped_count' => $skipped,
            'target_department_id' => intval($targetDepartmentId)
        ];
    }

    private function getDepartmentMembers($departmentId, $asOfMonth = null)
    {
        $departmentId = intval($departmentId);
        $month = null;
        if ($asOfMonth !== null && trim(strval($asOfMonth)) !== '') {
            $month = $this->normalizeMonth($asOfMonth);
        }

        $effectiveStart = $month !== null ? ($month . '-01') : date('Y-m-d');
        $effectiveEnd = $month !== null ? date('Y-m-t', strtotime($effectiveStart)) : $effectiveStart;

        $rows = $this->db->fetchAll(
            "SELECT DISTINCT u.id, u.username, u.full_name, u.role, m.department_id, d.name AS department_name
             FROM user_department_memberships m
             JOIN users u ON u.id = m.user_id
             LEFT JOIN departments d ON d.id = m.department_id
             WHERE IFNULL(u.is_active, 1) = 1
               AND m.department_id = ?
               AND m.effective_from <= ?
               AND (m.effective_to IS NULL OR m.effective_to >= ?)
             ORDER BY FIELD(u.role, 'admin', 'editor', 'viewer'), u.username ASC",
            [$departmentId, $effectiveEnd, $effectiveStart]
        ) ?: [];

        // 互換運用: 異動履歴がまだ無い環境は現所属(users.department_id)で補完
        if (!$rows) {
            $rows = $this->db->fetchAll(
                "SELECT u.id, u.username, u.full_name, u.role, u.department_id, d.name AS department_name
                 FROM users u
                 LEFT JOIN departments d ON d.id = u.department_id
                 WHERE IFNULL(u.is_active, 1) = 1 AND u.department_id = ?
                 ORDER BY FIELD(u.role, 'admin', 'editor', 'viewer'), u.username ASC",
                [$departmentId]
            ) ?: [];
        }

        foreach ($rows as &$row) {
            $row['id'] = intval($row['id']);
            $row['department_id'] = intval($row['department_id'] ?? 0);
        }
        unset($row);

        return $rows;
    }

    public function getProgressDashboard($query, $userId, $languageCode = null)
    {
        $user = $this->getUser($userId);
        $asOfMonthRaw = trim(strval($query['as_of_month'] ?? ''));
        $asOfMonth = $asOfMonthRaw !== '' ? $this->normalizeMonth($asOfMonthRaw) : null;
        $mapId = intval($query['map_id'] ?? 0);
        $map = $mapId > 0 ? $this->getMapRow($mapId) : null;
        $departmentId = intval($query['department_id'] ?? ($map['department_id'] ?? 0));
        if ($departmentId <= 0) {
            throw new Exception('department_id または map_id は必須です。');
        }

        $effectiveMap = null;
        if ($asOfMonth !== null) {
            $effectiveMap = $this->getEffectiveMapRowForDepartment($departmentId, $asOfMonth);
        } elseif ($map) {
            $effectiveMap = $map;
        } else {
            $effectiveMap = $this->getEffectiveMapRowForDepartment($departmentId, null);
        }
        if (!$effectiveMap) {
            throw new Exception('指定組織にスキルマップがありません。');
        }
        $map = $effectiveMap;
        $mapId = intval($map['id'] ?? 0);

        $this->assertViewableDepartment($user, $departmentId);

        $translatedMap = $this->applySkillMapTranslations([$map], $languageCode);
        $map = $translatedMap[0] ?? $map;
        $defaultLanguage = $this->normalizeLanguageCode($map['default_language'] ?? 'ja');
        $targetLanguage = $this->normalizeLanguageCode($languageCode ?: $defaultLanguage, $defaultLanguage);

        $items = $this->db->fetchAll(
            "SELECT i.id, i.name, i.description, i.difficulty, i.target_count, i.sort_order,
                    c.id AS category_id, c.name AS category_name
             FROM skill_map_items i
             JOIN skill_map_categories c ON c.id = i.category_id
             WHERE i.skill_map_id = ?
             ORDER BY c.sort_order ASC, c.id ASC, i.sort_order ASC, i.id ASC",
            [intval($mapId)]
        ) ?: [];

        if ($targetLanguage !== $defaultLanguage) {
            $categoryTranslations = $this->fetchIndexedTranslations(
                'skill_map_category_translations',
                'category_id',
                array_map(function ($item) {
                    return intval($item['category_id'] ?? 0);
                }, $items),
                $targetLanguage
            );
            $itemTranslations = $this->fetchIndexedTranslations(
                'skill_map_item_translations',
                'item_id',
                array_map(function ($item) {
                    return intval($item['id'] ?? 0);
                }, $items),
                $targetLanguage
            );
            foreach ($items as &$item) {
                $itemTranslation = $itemTranslations[intval($item['id'] ?? 0)] ?? null;
                $categoryTranslation = $categoryTranslations[intval($item['category_id'] ?? 0)] ?? null;
                if ($itemTranslation) {
                    $item['name'] = $itemTranslation['name'];
                    $item['description'] = $itemTranslation['description'] ?? ($item['description'] ?? '');
                }
                if ($categoryTranslation) {
                    $item['category_name'] = $categoryTranslation['name'];
                }
            }
            unset($item);
        }

        $members = $this->getDepartmentMembers($departmentId, $asOfMonth);
        $memberIds = array_map(function ($row) {
            return intval($row['id']);
        }, $members);

        $progressRows = [];
        if (!empty($memberIds) && !empty($items)) {
            $itemIds = array_map(function ($row) {
                return intval($row['id']);
            }, $items);
            $progressRows = $this->getProgressRowsForUsersAndItems($memberIds, $itemIds, $asOfMonth);
        }

        $progressMap = [];
        foreach ($progressRows as $row) {
            $key = intval($row['user_id']) . ':' . intval($row['skill_item_id']);
            $progressMap[$key] = [
                'acquired_count' => intval($row['acquired_count'] ?? 0),
                'level' => intval($row['level'] ?? 0),
                'note' => $row['note'] ?? '',
                'updated_at' => $row['updated_at'] ?? null
            ];
        }

        $totalTargetAll = 0;
        $totalAcquiredAll = 0;
        $userRows = [];

        foreach ($members as $member) {
            $userTotalTarget = 0;
            $userTotalAcquired = 0;
            $missing = [];
            $skillDetails = [];

            foreach ($items as $item) {
                $target = max(0, intval($item['target_count'] ?? 0));
                $key = intval($member['id']) . ':' . intval($item['id']);
                $progress = $progressMap[$key] ?? [
                    'acquired_count' => 0,
                    'level' => 0,
                    'note' => '',
                    'updated_at' => null
                ];

                $acquired = max(0, intval($progress['acquired_count'] ?? 0));
                $effective = min($target, $acquired);

                $userTotalTarget += $target;
                $userTotalAcquired += $effective;

                if ($effective < $target) {
                    $missing[] = $item['name'];
                }

                $skillDetails[] = [
                    'item_id' => intval($item['id']),
                    'item_name' => $item['name'],
                    'category_name' => $item['category_name'],
                    'difficulty' => intval($item['difficulty'] ?? 1),
                    'target_count' => $target,
                    'acquired_count' => $acquired,
                    'level' => intval($progress['level'] ?? 0),
                    'note' => $progress['note'] ?? '',
                    'updated_at' => $progress['updated_at'] ?? null
                ];
            }

            $completionRate = $userTotalTarget > 0
                ? round(($userTotalAcquired / $userTotalTarget) * 100, 1)
                : 0;

            $totalTargetAll += $userTotalTarget;
            $totalAcquiredAll += $userTotalAcquired;

            $member['completion_rate'] = $completionRate;
            $member['total_target'] = $userTotalTarget;
            $member['total_acquired'] = $userTotalAcquired;
            $member['missing_count'] = count($missing);
            $member['missing_skills'] = array_slice($missing, 0, 8);
            $member['skills'] = $skillDetails;
            $userRows[] = $member;
        }

        usort($userRows, function ($a, $b) {
            if ($a['completion_rate'] === $b['completion_rate']) {
                return strcmp(strval($a['username'] ?? ''), strval($b['username'] ?? ''));
            }
            return ($a['completion_rate'] < $b['completion_rate']) ? 1 : -1;
        });

        $overallRate = $totalTargetAll > 0
            ? round(($totalAcquiredAll / $totalTargetAll) * 100, 1)
            : 0;

        return [
            'map' => [
                'id' => intval($map['id']),
                'department_id' => intval($map['department_id']),
                'title' => $map['title'],
                'version_month' => $map['version_month'],
                'status' => $map['status'],
                'requested_month' => $asOfMonth,
                'is_inherited' => $asOfMonth !== null ? (strval($map['version_month'] ?? '') !== $asOfMonth) : false
            ],
            'as_of_month' => $asOfMonth,
            'items' => array_map(function ($item) {
                return [
                    'id' => intval($item['id']),
                    'name' => $item['name'],
                    'category_name' => $item['category_name'],
                    'difficulty' => intval($item['difficulty'] ?? 1),
                    'target_count' => intval($item['target_count'] ?? 0)
                ];
            }, $items),
            'users' => $userRows,
            'summary' => [
                'user_count' => count($userRows),
                'item_count' => count($items),
                'total_target' => $totalTargetAll,
                'total_acquired' => $totalAcquiredAll,
                'overall_completion_rate' => $overallRate
            ]
        ];
    }

    public function getUserSkillProfile($query, $userId, $languageCode = null)
    {
        $viewer = $this->getUser($userId);
        $targetUserId = intval($query['user_id'] ?? 0);
        if ($targetUserId <= 0) {
            throw new Exception('user_id は必須です。');
        }

        $targetUser = $this->db->fetchRow(
            "SELECT id, username, full_name, role, department_id
             FROM users
             WHERE id = ? AND IFNULL(is_active, 1) = 1",
            [$targetUserId]
        );
        if (!$targetUser) {
            throw new Exception('subjectユーザーが見つかりません。');
        }

        $asOfMonthRaw = trim(strval($query['as_of_month'] ?? ''));
        $asOfMonth = $asOfMonthRaw !== '' ? $this->normalizeMonth($asOfMonthRaw) : null;
        $effectiveStart = $asOfMonth !== null ? ($asOfMonth . '-01') : date('Y-m-d');
        $effectiveEnd = $asOfMonth !== null ? date('Y-m-t', strtotime($effectiveStart)) : $effectiveStart;

        $memberships = $this->db->fetchAll(
            "SELECT m.department_id, d.name AS department_name, m.is_primary
             FROM user_department_memberships m
             JOIN departments d ON d.id = m.department_id
             WHERE m.user_id = ?
               AND m.effective_from <= ?
               AND (m.effective_to IS NULL OR m.effective_to >= ?)
             ORDER BY m.is_primary DESC, d.name ASC",
            [$targetUserId, $effectiveEnd, $effectiveStart]
        ) ?: [];

        if (!$memberships && intval($targetUser['department_id'] ?? 0) > 0) {
            $department = $this->getDepartmentRow(intval($targetUser['department_id']));
            $memberships[] = [
                'department_id' => intval($department['id'] ?? 0),
                'department_name' => $department['name'] ?? '',
                'is_primary' => 1
            ];
        }

        $departments = [];
        foreach ($memberships as $membership) {
            $departmentId = intval($membership['department_id'] ?? 0);
            if ($departmentId <= 0) {
                continue;
            }
            if (($viewer['role'] ?? '') !== 'admin' && !$this->userHasDepartment($viewer, $departmentId)) {
                continue;
            }

            $map = $this->getEffectiveMapRowForDepartment($departmentId, $asOfMonth);
            if (!$map) {
                $departments[] = [
                    'department_id' => $departmentId,
                    'department_name' => $membership['department_name'] ?? '',
                    'is_primary' => intval($membership['is_primary'] ?? 0),
                    'map' => null,
                    'summary' => [
                        'item_count' => 0,
                        'total_target' => 0,
                        'total_acquired' => 0,
                        'completion_rate' => 0,
                        'missing_count' => 0
                    ]
                ];
                continue;
            }

            $items = $this->db->fetchAll(
                "SELECT i.id, i.name, i.target_count, c.name AS category_name
                 FROM skill_map_items i
                 JOIN skill_map_categories c ON c.id = i.category_id
                 WHERE i.skill_map_id = ?
                 ORDER BY c.sort_order ASC, c.id ASC, i.sort_order ASC, i.id ASC",
                [intval($map['id'])]
            ) ?: [];
            $progressRows = $this->getProgressRowsForUsersAndItems(
                [$targetUserId],
                array_map(function ($item) {
                    return intval($item['id'] ?? 0);
                }, $items),
                $asOfMonth
            );
            $progressMap = [];
            foreach ($progressRows as $row) {
                $progressMap[intval($row['skill_item_id'] ?? 0)] = $row;
            }

            $totalTarget = 0;
            $totalAcquired = 0;
            $missingCount = 0;
            foreach ($items as $item) {
                $target = max(0, intval($item['target_count'] ?? 0));
                $acquired = max(0, intval($progressMap[intval($item['id'] ?? 0)]['acquired_count'] ?? 0));
                $effective = min($target, $acquired);
                $totalTarget += $target;
                $totalAcquired += $effective;
                if ($effective < $target) {
                    $missingCount++;
                }
            }

            $departments[] = [
                'department_id' => $departmentId,
                'department_name' => $membership['department_name'] ?? '',
                'is_primary' => intval($membership['is_primary'] ?? 0),
                'map' => [
                    'id' => intval($map['id'] ?? 0),
                    'title' => $map['title'] ?? '',
                    'version_month' => $map['version_month'] ?? '',
                    'status' => $map['status'] ?? 'active',
                    'is_inherited' => $asOfMonth !== null ? (strval($map['version_month'] ?? '') !== $asOfMonth) : false
                ],
                'summary' => [
                    'item_count' => count($items),
                    'total_target' => $totalTarget,
                    'total_acquired' => $totalAcquired,
                    'completion_rate' => $totalTarget > 0 ? round(($totalAcquired / $totalTarget) * 100, 1) : 0,
                    'missing_count' => $missingCount
                ]
            ];
        }

        return [
            'user' => [
                'id' => intval($targetUser['id'] ?? 0),
                'username' => $targetUser['username'] ?? '',
                'full_name' => $targetUser['full_name'] ?? '',
                'role' => $targetUser['role'] ?? ''
            ],
            'as_of_month' => $asOfMonth,
            'departments' => $departments
        ];
    }

    public function upsertUserProgress($data, $userId)
    {
        $editor = $this->assertWritable($userId);

        $targetUserId = intval($data['user_id'] ?? 0);
        $skillItemId = intval($data['skill_item_id'] ?? 0);
        if ($targetUserId <= 0 || $skillItemId <= 0) {
            throw new Exception('user_id と skill_item_id は必須です。');
        }

        $targetUser = $this->db->fetchRow("SELECT id, department_id FROM users WHERE id = ?", [$targetUserId]);
        if (!$targetUser) {
            throw new Exception('subjectユーザーが見つかりません。');
        }

        $item = $this->db->fetchRow(
            "SELECT i.id, i.skill_map_id, sm.department_id
             FROM skill_map_items i
             JOIN skill_maps sm ON sm.id = i.skill_map_id
             WHERE i.id = ?",
            [$skillItemId]
        );
        if (!$item) {
            throw new Exception('subjectSkill itemが見つかりません。');
        }

        $departmentId = intval($item['department_id'] ?? 0);
        $this->assertWritableDepartment($editor, $departmentId);
        $targetDepartmentMap = $this->getCurrentDepartmentIdsForUsers([$targetUserId]);
        $targetDepartmentIds = $targetDepartmentMap[$targetUserId] ?? array_values(array_filter([intval($targetUser['department_id'] ?? 0)]));
        if (!in_array($departmentId, array_map('intval', $targetDepartmentIds), true)) {
            throw new Exception('ユーザーの所属組織とスキルマップ組織が一致しません。');
        }

        $acquiredCount = intval($data['acquired_count'] ?? 0);
        if ($acquiredCount < 0) {
            $acquiredCount = 0;
        }

        $level = intval($data['level'] ?? 0);
        if ($level < 0) {
            $level = 0;
        }
        if ($level > 5) {
            $level = 5;
        }

        $note = trim(strval($data['note'] ?? '')) ?: null;

        $exists = $this->db->fetchRow(
            "SELECT id FROM user_skill_progress WHERE user_id = ? AND skill_item_id = ?",
            [$targetUserId, $skillItemId]
        );

        if ($exists) {
            $this->db->update('user_skill_progress', [
                'acquired_count' => $acquiredCount,
                'level' => $level,
                'note' => $note,
                'updated_by' => intval($userId)
            ], 'id = ?', [intval($exists['id'])]);
            $progressId = intval($exists['id']);
        } else {
            $progressId = $this->db->insert('user_skill_progress', [
                'user_id' => $targetUserId,
                'skill_item_id' => $skillItemId,
                'acquired_count' => $acquiredCount,
                'level' => $level,
                'note' => $note,
                'updated_by' => intval($userId)
            ]);
        }

        $this->saveProgressSnapshot($targetUserId, $skillItemId, [
            'acquired_count' => $acquiredCount,
            'level' => $level,
            'note' => $note
        ], $userId);

        $row = $this->db->fetchRow(
            "SELECT usp.*, u.username, i.name AS skill_item_name
             FROM user_skill_progress usp
             JOIN users u ON u.id = usp.user_id
             JOIN skill_map_items i ON i.id = usp.skill_item_id
             WHERE usp.id = ?",
            [intval($progressId)]
        );

        return [
            'message' => '習得状況をupdateしました。',
            'progress' => $row
        ];
    }

    public function bulkUpsertUserProgress($data, $userId)
    {
        $editor = $this->assertWritable($userId);

        $entries = $data['entries'] ?? [];
        if (!is_array($entries) || empty($entries)) {
            throw new Exception('entries は1subject以上必要です。');
        }

        $normalizedEntries = [];
        $userIds = [];
        $itemIds = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $targetUserId = intval($entry['user_id'] ?? 0);
            $skillItemId = intval($entry['skill_item_id'] ?? 0);
            if ($targetUserId <= 0 || $skillItemId <= 0) {
                continue;
            }

            $normalizedEntries[] = [
                'user_id' => $targetUserId,
                'skill_item_id' => $skillItemId,
                'acquired_count' => max(0, intval($entry['acquired_count'] ?? 0)),
                'has_level' => array_key_exists('level', $entry),
                'level' => array_key_exists('level', $entry) ? max(0, min(5, intval($entry['level'] ?? 0))) : null,
                'has_note' => array_key_exists('note', $entry),
                'note' => array_key_exists('note', $entry) ? (trim(strval($entry['note'] ?? '')) ?: null) : null
            ];
            $userIds[] = $targetUserId;
            $itemIds[] = $skillItemId;
        }

        if (empty($normalizedEntries)) {
            throw new Exception('有効なupdateデータがありません。');
        }

        [$userPlaceholders, $userParams] = $this->buildIntInClause($userIds);
        [$itemPlaceholders, $itemParams] = $this->buildIntInClause($itemIds);

        $users = $this->db->fetchAll(
            "SELECT id, department_id FROM users WHERE id IN ({$userPlaceholders})",
            $userParams
        ) ?: [];
        $userDepartmentIdsMap = $this->getCurrentDepartmentIdsForUsers(array_map(function ($row) {
            return intval($row['id'] ?? 0);
        }, $users));
        $userMap = [];
        foreach ($users as $row) {
            $targetUserId = intval($row['id'] ?? 0);
            $userMap[intval($row['id'] ?? 0)] = [
                'id' => $targetUserId,
                'department_id' => intval($row['department_id'] ?? 0),
                'department_ids' => $userDepartmentIdsMap[$targetUserId] ?? array_values(array_filter([intval($row['department_id'] ?? 0)]))
            ];
        }

        $items = $this->db->fetchAll(
            "SELECT i.id, sm.department_id
             FROM skill_map_items i
             JOIN skill_maps sm ON sm.id = i.skill_map_id
             WHERE i.id IN ({$itemPlaceholders})",
            $itemParams
        ) ?: [];
        $itemMap = [];
        foreach ($items as $row) {
            $itemMap[intval($row['id'] ?? 0)] = [
                'id' => intval($row['id'] ?? 0),
                'department_id' => intval($row['department_id'] ?? 0)
            ];
        }

        $existingRows = $this->db->fetchAll(
            "SELECT id, user_id, skill_item_id
             FROM user_skill_progress
             WHERE user_id IN ({$userPlaceholders})
               AND skill_item_id IN ({$itemPlaceholders})",
            array_merge($userParams, $itemParams)
        ) ?: [];
        $existingMap = [];
        foreach ($existingRows as $row) {
            $existingMap[intval($row['user_id'] ?? 0) . ':' . intval($row['skill_item_id'] ?? 0)] = intval($row['id'] ?? 0);
        }

        $this->db->beginTransaction();
        try {
            $updatedCount = 0;
            foreach ($normalizedEntries as $entry) {
                $targetUser = $userMap[intval($entry['user_id'])] ?? null;
                if (!$targetUser) {
                    throw new Exception('subjectユーザーが見つかりません。');
                }

                $item = $itemMap[intval($entry['skill_item_id'])] ?? null;
                if (!$item) {
                    throw new Exception('subjectSkill itemが見つかりません。');
                }

                $departmentId = intval($item['department_id'] ?? 0);
                $this->assertWritableDepartment($editor, $departmentId);

                $targetDepartmentIds = array_map('intval', is_array($targetUser['department_ids'] ?? null) ? $targetUser['department_ids'] : []);
                if (empty($targetDepartmentIds) && intval($targetUser['department_id'] ?? 0) > 0) {
                    $targetDepartmentIds[] = intval($targetUser['department_id']);
                }
                if (!in_array($departmentId, $targetDepartmentIds, true)) {
                    throw new Exception('ユーザーの所属組織とスキルマップ組織が一致しません。');
                }

                $payload = [
                    'acquired_count' => intval($entry['acquired_count']),
                    'updated_by' => intval($userId)
                ];
                if (!empty($entry['has_level'])) {
                    $payload['level'] = intval($entry['level']);
                }
                if (!empty($entry['has_note'])) {
                    $payload['note'] = $entry['note'];
                }

                $progressKey = intval($entry['user_id']) . ':' . intval($entry['skill_item_id']);
                if (isset($existingMap[$progressKey]) && intval($existingMap[$progressKey]) > 0) {
                    $this->db->update('user_skill_progress', $payload, 'id = ?', [intval($existingMap[$progressKey])]);
                } else {
                    $insertPayload = [
                        'user_id' => intval($entry['user_id']),
                        'skill_item_id' => intval($entry['skill_item_id']),
                        'acquired_count' => intval($entry['acquired_count']),
                        'level' => $entry['level'] !== null ? intval($entry['level']) : 0,
                        'note' => !empty($entry['has_note']) ? $entry['note'] : null,
                        'updated_by' => intval($userId)
                    ];
                    $newId = $this->db->insert('user_skill_progress', $insertPayload);
                    $existingMap[$progressKey] = intval($newId ?: 0);
                }

                $this->saveProgressSnapshot(intval($entry['user_id']), intval($entry['skill_item_id']), [
                    'acquired_count' => intval($entry['acquired_count']),
                    'level' => $entry['level'] !== null ? intval($entry['level']) : 0,
                    'note' => !empty($entry['has_note']) ? $entry['note'] : null
                ], $userId);

                $updatedCount++;
            }

            $this->db->commit();

            return [
                'message' => '習得状況を一括updateしました。',
                'updated_count' => $updatedCount
            ];
        } catch (Exception $error) {
            $this->db->rollback();
            throw $error;
        }
    }

    public function listOjtPlans($query, $userId, $languageCode = null)
    {
        $user = $this->getUser($userId);
        $departmentId = intval($query['department_id'] ?? 0);

        $where = [];
        $params = [];

        if ($departmentId > 0) {
            $this->assertViewableDepartment($user, $departmentId);
            $where[] = 'p.department_id = ?';
            $params[] = $departmentId;
        } elseif (($user['role'] ?? '') !== 'admin') {
            $departmentIds = array_map('intval', is_array($user['department_ids'] ?? null) ? $user['department_ids'] : []);
            if (empty($departmentIds) && intval($user['department_id'] ?? 0) > 0) {
                $departmentIds[] = intval($user['department_id']);
            }
            if (empty($departmentIds)) {
                return [];
            }
            [$placeholders, $departmentParams] = $this->buildIntInClause($departmentIds);
            $where[] = "p.department_id IN ({$placeholders})";
            $params = array_merge($params, $departmentParams);
        }

        $sql = "
            SELECT p.*, d.name AS department_name,
                   owner.username AS owner_name,
                   creator.username AS created_by_name,
                   COUNT(t.id) AS task_count
            FROM ojt_plans p
            JOIN departments d ON d.id = p.department_id
            LEFT JOIN users owner ON owner.id = p.owner_user_id
            LEFT JOIN users creator ON creator.id = p.created_by
            LEFT JOIN ojt_plan_tasks t ON t.plan_id = p.id
        ";

        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $sql .= "
            GROUP BY p.id
            ORDER BY FIELD(p.status, 'in_progress', 'planned', 'blocked', 'done'), p.start_date ASC, p.id DESC
        ";

        $rows = $this->db->fetchAll($sql, $params) ?: [];
        foreach ($rows as &$row) {
            $row['id'] = intval($row['id']);
            $row['department_id'] = intval($row['department_id']);
            $row['owner_user_id'] = intval($row['owner_user_id'] ?? 0);
            $row['task_count'] = intval($row['task_count'] ?? 0);
        }
        unset($row);

        return $this->applyOjtPlanTranslations($rows, $languageCode);
    }

    public function createOjtPlan($data, $userId, $languageCode = null)
    {
        $editor = $this->assertWritable($userId);
        $title = trim(strval($data['title'] ?? ''));
        if ($title === '') {
            throw new Exception('計画Titleは必須です。');
        }

        $departmentId = intval($data['department_id'] ?? 0);
        if ($departmentId <= 0) {
            throw new Exception('組織を選択してください。');
        }
        $this->getDepartmentRow($departmentId);
        $this->assertWritableDepartment($editor, $departmentId);

        $contentLanguage = $this->normalizeLanguageCode($data['content_language_code'] ?? $languageCode ?? 'ja');
        $defaultLanguage = $this->normalizeLanguageCode($data['default_language'] ?? $contentLanguage);
        $ownerUserId = !empty($data['owner_user_id']) ? intval($data['owner_user_id']) : null;

        $status = strtolower(trim(strval($data['status'] ?? 'planned')));
        if (!in_array($status, ['planned', 'in_progress', 'blocked', 'done'], true)) {
            $status = 'planned';
        }

        $priority = strtolower(trim(strval($data['priority'] ?? 'medium')));
        if (!in_array($priority, ['low', 'medium', 'high'], true)) {
            $priority = 'medium';
        }

        $note = trim(strval($data['note'] ?? '')) ?: null;
        $id = $this->db->insert('ojt_plans', [
            'department_id' => $departmentId,
            'title' => $title,
            'owner_user_id' => $ownerUserId,
            'start_date' => trim(strval($data['start_date'] ?? '')) ?: null,
            'due_date' => trim(strval($data['due_date'] ?? '')) ?: null,
            'status' => $status,
            'priority' => $priority,
            'default_language' => $defaultLanguage,
            'note' => $note,
            'created_by' => intval($userId)
        ]);

        if ($contentLanguage !== $defaultLanguage) {
            $this->upsertOjtPlanTranslation($id, $contentLanguage, [
                'title' => $title,
                'note' => $note
            ], $userId);
        }

        $row = $this->db->fetchRow("SELECT * FROM ojt_plans WHERE id = ?", [intval($id)]);
        $translated = $this->applyOjtPlanTranslations([$row], $contentLanguage);
        return [
            'message' => 'OJT計画を作成しました。',
            'plan' => $translated[0] ?? $row
        ];
    }

    public function updateOjtPlan($planId, $data, $userId, $languageCode = null)
    {
        $editor = $this->assertWritable($userId);
        $plan = $this->db->fetchRow("SELECT * FROM ojt_plans WHERE id = ?", [intval($planId)]);
        if (!$plan) {
            throw new Exception('OJT計画が見つかりません。');
        }
        $this->assertWritableDepartment($editor, $plan['department_id']);

        $defaultLanguage = $this->normalizeLanguageCode($plan['default_language'] ?? 'ja');
        $contentLanguage = $this->normalizeLanguageCode($data['content_language_code'] ?? $languageCode ?? $defaultLanguage, $defaultLanguage);
        $payload = [];
        $localizedPayload = [];
        foreach (['title', 'start_date', 'due_date', 'note'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = trim(strval($data[$field]));
                $normalized = $value === '' ? null : $value;
                if (in_array($field, ['title', 'note'], true)) {
                    $localizedPayload[$field] = $normalized;
                }
                if (!in_array($field, ['title', 'note'], true) || $contentLanguage === $defaultLanguage) {
                    $payload[$field] = $normalized;
                }
            }
        }

        if (array_key_exists('title', $localizedPayload) && trim(strval($localizedPayload['title'] ?? '')) === '') {
            throw new Exception('計画Titleは必須です。');
        }

        if (array_key_exists('owner_user_id', $data)) {
            $payload['owner_user_id'] = !empty($data['owner_user_id']) ? intval($data['owner_user_id']) : null;
        }

        if (array_key_exists('status', $data)) {
            $status = strtolower(trim(strval($data['status'])));
            if (!in_array($status, ['planned', 'in_progress', 'blocked', 'done'], true)) {
                throw new Exception('status が不正です。');
            }
            $payload['status'] = $status;
        }

        if (array_key_exists('priority', $data)) {
            $priority = strtolower(trim(strval($data['priority'])));
            if (!in_array($priority, ['low', 'medium', 'high'], true)) {
                throw new Exception('priority が不正です。');
            }
            $payload['priority'] = $priority;
        }

        if (empty($payload) && empty($localizedPayload)) {
            throw new Exception('updatesubjectがありません。');
        }

        if (!empty($payload)) {
            $this->db->update('ojt_plans', $payload, 'id = ?', [intval($planId)]);
        }
        if ($contentLanguage !== $defaultLanguage && !empty($localizedPayload)) {
            $this->upsertOjtPlanTranslation($planId, $contentLanguage, $localizedPayload, $userId);
        }

        $row = $this->db->fetchRow("SELECT * FROM ojt_plans WHERE id = ?", [intval($planId)]);
        $translated = $this->applyOjtPlanTranslations([$row], $contentLanguage);

        return [
            'message' => 'OJT計画をupdateしました。',
            'plan' => $translated[0] ?? $row
        ];
    }

    public function deleteOjtPlan($planId, $userId)
    {
        $editor = $this->assertWritable($userId);
        $plan = $this->db->fetchRow("SELECT id, department_id FROM ojt_plans WHERE id = ?", [intval($planId)]);
        if (!$plan) {
            throw new Exception('OJT計画が見つかりません。');
        }
        $this->assertWritableDepartment($editor, $plan['department_id']);

        $this->db->delete('ojt_plans', 'id = ?', [intval($planId)]);
        return ['message' => 'OJTThe plan was deleted.'];
    }

    public function listOjtTasks($query, $userId, $languageCode = null)
    {
        $user = $this->getUser($userId);
        $planId = intval($query['plan_id'] ?? 0);
        if ($planId <= 0) {
            throw new Exception('plan_id は必須です。');
        }

        $plan = $this->db->fetchRow(
            "SELECT p.*, d.name AS department_name FROM ojt_plans p
             JOIN departments d ON d.id = p.department_id
             WHERE p.id = ?",
            [intval($planId)]
        );
        if (!$plan) {
            throw new Exception('OJT計画が見つかりません。');
        }
        $this->assertViewableDepartment($user, $plan['department_id']);

        $tasks = $this->db->fetchAll(
            "SELECT t.*, u.username AS assigned_name, smi.name AS skill_item_name
             FROM ojt_plan_tasks t
             LEFT JOIN users u ON u.id = t.assigned_user_id
             LEFT JOIN skill_map_items smi ON smi.id = t.skill_item_id
             WHERE t.plan_id = ?
             ORDER BY t.sort_order ASC, t.id ASC",
            [intval($planId)]
        ) ?: [];

        foreach ($tasks as &$task) {
            $task['id'] = intval($task['id']);
            $task['plan_id'] = intval($task['plan_id']);
            $task['assigned_user_id'] = intval($task['assigned_user_id'] ?? 0);
            $task['skill_item_id'] = intval($task['skill_item_id'] ?? 0);
            $task['progress'] = intval($task['progress'] ?? 0);
        }
        unset($task);

        $translatedPlan = $this->applyOjtPlanTranslations([$plan], $languageCode);
        $plan = $translatedPlan[0] ?? $plan;
        $defaultLanguage = $this->normalizeLanguageCode($plan['default_language'] ?? 'ja');
        $targetLanguage = $this->normalizeLanguageCode($languageCode ?: $defaultLanguage, $defaultLanguage);
        if ($targetLanguage !== $defaultLanguage) {
            $taskTranslations = $this->fetchIndexedTranslations(
                'ojt_plan_task_translations',
                'task_id',
                array_map(function ($task) {
                    return intval($task['id'] ?? 0);
                }, $tasks),
                $targetLanguage
            );
            $itemTranslations = $this->fetchIndexedTranslations(
                'skill_map_item_translations',
                'item_id',
                array_map(function ($task) {
                    return intval($task['skill_item_id'] ?? 0);
                }, $tasks),
                $targetLanguage
            );
            foreach ($tasks as &$task) {
                $taskTranslation = $taskTranslations[intval($task['id'] ?? 0)] ?? null;
                if ($taskTranslation) {
                    $task['title'] = $taskTranslation['title'];
                    $task['note'] = $taskTranslation['note'];
                }
                $itemTranslation = $itemTranslations[intval($task['skill_item_id'] ?? 0)] ?? null;
                if ($itemTranslation) {
                    $task['skill_item_name'] = $itemTranslation['name'];
                }
            }
            unset($task);
        }

        return [
            'plan' => $plan,
            'tasks' => $tasks
        ];
    }

    public function createOjtTask($data, $userId, $languageCode = null)
    {
        $editor = $this->assertWritable($userId);
        $planId = intval($data['plan_id'] ?? 0);
        if ($planId <= 0) {
            throw new Exception('plan_id は必須です。');
        }
        $plan = $this->db->fetchRow("SELECT * FROM ojt_plans WHERE id = ?", [intval($planId)]);
        if (!$plan) {
            throw new Exception('subjectOJT計画が見つかりません。');
        }
        $this->assertWritableDepartment($editor, $plan['department_id']);

        $title = trim(strval($data['title'] ?? ''));
        if ($title === '') {
            throw new Exception('タスク名は必須です。');
        }

        $status = strtolower(trim(strval($data['status'] ?? 'planned')));
        if (!in_array($status, ['planned', 'in_progress', 'blocked', 'done'], true)) {
            $status = 'planned';
        }

        $progress = intval($data['progress'] ?? 0);
        if ($progress < 0) {
            $progress = 0;
        }
        if ($progress > 100) {
            $progress = 100;
        }

        $sortOrder = intval($data['sort_order'] ?? 0);
        if ($sortOrder <= 0) {
            $max = $this->db->fetchRow("SELECT COALESCE(MAX(sort_order), 0) AS max_no FROM ojt_plan_tasks WHERE plan_id = ?", [
                intval($planId)
            ]);
            $sortOrder = intval($max['max_no'] ?? 0) + 1;
        }

        $contentLanguage = $this->normalizeLanguageCode($data['content_language_code'] ?? $languageCode ?? ($plan['default_language'] ?? 'ja'), $plan['default_language'] ?? 'ja');
        $defaultLanguage = $this->normalizeLanguageCode($plan['default_language'] ?? 'ja');
        $note = trim(strval($data['note'] ?? '')) ?: null;
        $taskId = $this->db->insert('ojt_plan_tasks', [
            'plan_id' => intval($planId),
            'title' => $title,
            'assigned_user_id' => !empty($data['assigned_user_id']) ? intval($data['assigned_user_id']) : null,
            'skill_item_id' => !empty($data['skill_item_id']) ? intval($data['skill_item_id']) : null,
            'start_date' => trim(strval($data['start_date'] ?? '')) ?: null,
            'due_date' => trim(strval($data['due_date'] ?? '')) ?: null,
            'progress' => $progress,
            'status' => $status,
            'note' => $note,
            'sort_order' => $sortOrder,
            'created_by' => intval($userId)
        ]);

        if ($contentLanguage !== $defaultLanguage) {
            $this->upsertOjtTaskTranslation($taskId, $contentLanguage, [
                'title' => $title,
                'note' => $note
            ], $userId);
        }

        $task = $this->db->fetchRow("SELECT * FROM ojt_plan_tasks WHERE id = ?", [intval($taskId)]);
        return [
            'message' => 'OJTタスクを作成しました。',
            'task' => $task
        ];
    }

    public function updateOjtTask($taskId, $data, $userId, $languageCode = null)
    {
        $editor = $this->assertWritable($userId);
        $task = $this->db->fetchRow(
            "SELECT t.*, p.department_id, p.default_language
             FROM ojt_plan_tasks t
             JOIN ojt_plans p ON p.id = t.plan_id
             WHERE t.id = ?",
            [intval($taskId)]
        );
        if (!$task) {
            throw new Exception('OJTタスクが見つかりません。');
        }

        $this->assertWritableDepartment($editor, $task['department_id']);

        $defaultLanguage = $this->normalizeLanguageCode($task['default_language'] ?? 'ja');
        $contentLanguage = $this->normalizeLanguageCode($data['content_language_code'] ?? $languageCode ?? $defaultLanguage, $defaultLanguage);
        $payload = [];
        $localizedPayload = [];
        foreach (['title', 'start_date', 'due_date', 'note'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = trim(strval($data[$field]));
                $normalized = $value === '' ? null : $value;
                if (in_array($field, ['title', 'note'], true)) {
                    $localizedPayload[$field] = $normalized;
                }
                if (!in_array($field, ['title', 'note'], true) || $contentLanguage === $defaultLanguage) {
                    $payload[$field] = $normalized;
                }
            }
        }

        if (array_key_exists('title', $localizedPayload) && trim(strval($localizedPayload['title'] ?? '')) === '') {
            throw new Exception('タスク名は必須です。');
        }

        foreach (['assigned_user_id', 'skill_item_id', 'sort_order'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = intval($data[$field]);
                $payload[$field] = $value > 0 ? $value : null;
            }
        }

        if (array_key_exists('status', $data)) {
            $status = strtolower(trim(strval($data['status'])));
            if (!in_array($status, ['planned', 'in_progress', 'blocked', 'done'], true)) {
                throw new Exception('status が不正です。');
            }
            $payload['status'] = $status;
        }

        if (array_key_exists('progress', $data)) {
            $progress = intval($data['progress']);
            if ($progress < 0) {
                $progress = 0;
            }
            if ($progress > 100) {
                $progress = 100;
            }
            $payload['progress'] = $progress;
        }

        if (empty($payload) && empty($localizedPayload)) {
            throw new Exception('updatesubjectがありません。');
        }

        if (!empty($payload)) {
            $this->db->update('ojt_plan_tasks', $payload, 'id = ?', [intval($taskId)]);
        }
        if ($contentLanguage !== $defaultLanguage && !empty($localizedPayload)) {
            $this->upsertOjtTaskTranslation($taskId, $contentLanguage, $localizedPayload, $userId);
        }

        $row = $this->db->fetchRow("SELECT * FROM ojt_plan_tasks WHERE id = ?", [intval($taskId)]);

        return [
            'message' => 'OJTタスクをupdateしました。',
            'task' => $row
        ];
    }

    public function deleteOjtTask($taskId, $userId)
    {
        $editor = $this->assertWritable($userId);
        $task = $this->db->fetchRow(
            "SELECT t.id, p.department_id
             FROM ojt_plan_tasks t
             JOIN ojt_plans p ON p.id = t.plan_id
             WHERE t.id = ?",
            [intval($taskId)]
        );
        if (!$task) {
            throw new Exception('OJTタスクが見つかりません。');
        }

        $this->assertWritableDepartment($editor, $task['department_id']);

        $this->db->delete('ojt_plan_tasks', 'id = ?', [intval($taskId)]);
        return ['message' => 'OJTThe task was deleted.'];
    }
}
