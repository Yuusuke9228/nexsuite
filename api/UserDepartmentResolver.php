<?php

class UserDepartmentResolver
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
    }

    public function getCurrentMembershipRows($userId)
    {
        $userId = intval($userId);
        if ($userId <= 0) {
            return [];
        }

        $rows = $this->db->fetchAll(
            "SELECT m.id, m.user_id, m.department_id, d.name AS department_name, m.effective_from, m.effective_to, m.is_primary
             FROM user_department_memberships m
             LEFT JOIN departments d ON d.id = m.department_id
             WHERE m.user_id = ?
               AND m.effective_to IS NULL
             ORDER BY m.is_primary DESC, COALESCE(d.name, ''), m.department_id ASC",
            [$userId]
        ) ?: [];

        foreach ($rows as &$row) {
            $row['id'] = intval($row['id'] ?? 0);
            $row['user_id'] = intval($row['user_id'] ?? 0);
            $row['department_id'] = intval($row['department_id'] ?? 0);
            $row['is_primary'] = intval($row['is_primary'] ?? 0);
            $row['is_current'] = 1;
        }
        unset($row);

        return $rows;
    }

    public function getCurrentDepartmentIds($userId, $fallbackDepartmentId = null)
    {
        $rows = $this->getCurrentMembershipRows($userId);
        $ids = [];
        foreach ($rows as $row) {
            $departmentId = intval($row['department_id'] ?? 0);
            if ($departmentId > 0) {
                $ids[$departmentId] = true;
            }
        }

        if (empty($ids)) {
            $fallback = $fallbackDepartmentId !== null && $fallbackDepartmentId !== '' ? intval($fallbackDepartmentId) : 0;
            if ($fallback > 0) {
                $ids[$fallback] = true;
            }
        }

        $result = array_keys($ids);
        sort($result, SORT_NUMERIC);
        return $result;
    }

    public function getPrimaryDepartmentId($userId, $fallbackDepartmentId = null)
    {
        $rows = $this->getCurrentMembershipRows($userId);
        foreach ($rows as $row) {
            if (intval($row['is_primary'] ?? 0) === 1 && intval($row['department_id'] ?? 0) > 0) {
                return intval($row['department_id']);
            }
        }

        $departmentIds = $this->getCurrentDepartmentIds($userId, $fallbackDepartmentId);
        return !empty($departmentIds) ? intval($departmentIds[0]) : null;
    }

    public function getCurrentDepartmentIdsMap(array $userRows)
    {
        $userIds = [];
        $fallbackMap = [];
        foreach ($userRows as $user) {
            $userId = intval($user['id'] ?? 0);
            if ($userId <= 0) {
                continue;
            }
            $userIds[$userId] = true;
            $fallbackMap[$userId] = [
                'department_id' => $user['department_id'] ?? null,
                'department_name' => $user['department_name'] ?? null
            ];
        }

        $userIds = array_keys($userIds);
        if (empty($userIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        $rows = $this->db->fetchAll(
            "SELECT m.user_id, m.department_id, m.is_primary, d.name AS department_name
             FROM user_department_memberships m
             LEFT JOIN departments d ON d.id = m.department_id
             WHERE m.user_id IN ({$placeholders})
               AND m.effective_to IS NULL
             ORDER BY m.user_id ASC, m.is_primary DESC, COALESCE(d.name, ''), m.department_id ASC",
            $userIds
        ) ?: [];

        $map = [];
        foreach ($rows as $row) {
            $userId = intval($row['user_id'] ?? 0);
            if ($userId <= 0) {
                continue;
            }
            if (!isset($map[$userId])) {
                $map[$userId] = [];
            }
            $map[$userId][] = [
                'department_id' => intval($row['department_id'] ?? 0),
                'department_name' => $row['department_name'] ?? null,
                'is_primary' => intval($row['is_primary'] ?? 0),
                'is_current' => 1
            ];
        }

        foreach ($userIds as $userId) {
            if (!isset($map[$userId]) || empty($map[$userId])) {
                $fallback = $fallbackMap[$userId] ?? [];
                $fallbackId = $fallback['department_id'] !== null && $fallback['department_id'] !== ''
                    ? intval($fallback['department_id'])
                    : 0;
                if ($fallbackId > 0) {
                    $fallbackName = trim(strval($fallback['department_name'] ?? ''));
                    if ($fallbackName === '') {
                        $department = $this->db->fetchRow("SELECT name FROM departments WHERE id = ?", [$fallbackId]);
                        $fallbackName = trim(strval($department['name'] ?? ''));
                    }
                    $map[$userId] = [[
                        'department_id' => $fallbackId,
                        'department_name' => $fallbackName !== '' ? $fallbackName : null,
                        'is_primary' => 1,
                        'is_current' => 1
                    ]];
                } else {
                    $map[$userId] = [];
                }
            }
        }

        return $map;
    }

    public function hydrateUsers(array $users)
    {
        if (empty($users)) {
            return [];
        }

        $membershipMap = $this->getCurrentDepartmentIdsMap($users);
        foreach ($users as &$user) {
            $userId = intval($user['id'] ?? 0);
            $memberships = $membershipMap[$userId] ?? [];
            $departmentIds = [];
            $departmentNames = [];
            $primaryDepartmentId = null;
            $primaryDepartmentName = null;

            foreach ($memberships as $membership) {
                $departmentId = intval($membership['department_id'] ?? 0);
                if ($departmentId <= 0) {
                    continue;
                }
                $departmentIds[] = $departmentId;
                $departmentName = trim(strval($membership['department_name'] ?? ''));
                if ($departmentName !== '') {
                    $departmentNames[] = $departmentName;
                }
                if ($primaryDepartmentId === null && intval($membership['is_primary'] ?? 0) === 1) {
                    $primaryDepartmentId = $departmentId;
                    $primaryDepartmentName = $departmentName !== '' ? $departmentName : null;
                }
            }

            if ($primaryDepartmentId === null && !empty($departmentIds)) {
                $primaryDepartmentId = intval($departmentIds[0]);
                $primaryDepartmentName = !empty($departmentNames) ? $departmentNames[0] : null;
            }

            $user['department_memberships_current'] = $memberships;
            $user['department_ids'] = array_values(array_unique(array_map('intval', $departmentIds)));
            $user['department_names'] = array_values(array_unique(array_filter($departmentNames)));
            $user['primary_department_id'] = $primaryDepartmentId;
            $user['primary_department_name'] = $primaryDepartmentName;
            $user['department_id'] = $primaryDepartmentId;
            $user['department_name'] = $primaryDepartmentName;
        }
        unset($user);

        return $users;
    }

    public function sharesAnyDepartment(array $leftUser, array $rightUser)
    {
        $left = array_flip($this->getCurrentDepartmentIds($leftUser['id'] ?? 0, $leftUser['department_id'] ?? null));
        $right = $this->getCurrentDepartmentIds($rightUser['id'] ?? 0, $rightUser['department_id'] ?? null);
        foreach ($right as $departmentId) {
            if (isset($left[intval($departmentId)])) {
                return true;
            }
        }
        return false;
    }
}
