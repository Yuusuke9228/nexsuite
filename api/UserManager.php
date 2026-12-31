<?php
// UserManager.php - Usersクラス

require_once __DIR__ . '/UserDepartmentResolver.php';

class UserManager
{
    private $db;
    private $departmentResolver;

    /**
     * コンストラクタ
     */
    public function __construct($db)
    {
        $this->db = $db;
        $this->departmentResolver = new UserDepartmentResolver($db);
        $this->ensureSchema();
    }

    private function ensureSchema()
    {
        $hasIsActive = $this->db->fetchRow("SHOW COLUMNS FROM users LIKE 'is_active'");
        if (!$hasIsActive) {
            $this->db->query("ALTER TABLE users ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER role");
            $this->db->query("ALTER TABLE users ADD INDEX idx_users_is_active (is_active)");
        }

        $this->backfillCurrentDepartmentMemberships();
    }

    private function normalizeDateString($value, $fallback = null)
    {
        $str = trim(strval($value ?? ''));
        if ($str === '') {
            return $fallback ?: date('Y-m-d');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $str)) {
            return $str;
        }

        $parsed = strtotime($str);
        if ($parsed === false) {
            return $fallback ?: date('Y-m-d');
        }

        return date('Y-m-d', $parsed);
    }

    private function backfillCurrentDepartmentMemberships()
    {
        $rows = $this->db->fetchAll("
            SELECT u.id, u.department_id, u.created_at
            FROM users u
            WHERE u.department_id IS NOT NULL
              AND NOT EXISTS (
                  SELECT 1
                  FROM user_department_memberships m
                  WHERE m.user_id = u.id
                    AND m.department_id = u.department_id
                    AND m.effective_to IS NULL
              )
        ") ?: [];

        foreach ($rows as $row) {
            $this->db->insert('user_department_memberships', [
                'user_id' => intval($row['id']),
                'department_id' => intval($row['department_id']),
                'effective_from' => $this->normalizeDateString($row['created_at'] ?? '', date('Y-m-d')),
                'effective_to' => null,
                'is_primary' => 1,
                'created_by' => null
            ]);
        }
    }

    private function getMembershipHistory($userId)
    {
        $rows = $this->db->fetchAll("
            SELECT m.id, m.user_id, m.department_id, d.name AS department_name,
                   m.effective_from, m.effective_to, m.is_primary, m.created_at
            FROM user_department_memberships m
            LEFT JOIN departments d ON d.id = m.department_id
            WHERE m.user_id = ?
            ORDER BY m.effective_from DESC, m.id DESC
        ", [intval($userId)]) ?: [];

        foreach ($rows as &$row) {
            $row['id'] = intval($row['id']);
            $row['user_id'] = intval($row['user_id']);
            $row['department_id'] = intval($row['department_id']);
            $row['is_primary'] = intval($row['is_primary'] ?? 0);
            $row['is_current'] = $row['effective_to'] === null ? 1 : 0;
        }
        unset($row);

        return $rows;
    }

    private function normalizeDepartmentIds($departmentIds)
    {
        if (!is_array($departmentIds)) {
            return [];
        }

        $normalized = [];
        foreach ($departmentIds as $departmentId) {
            $value = intval($departmentId);
            if ($value > 0) {
                $normalized[$value] = true;
            }
        }

        $ids = array_keys($normalized);
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    private function resolveDepartmentSelection(array &$userData)
    {
        $departmentIds = [];

        if (array_key_exists('department_ids', $userData)) {
            $departmentIds = $this->normalizeDepartmentIds($userData['department_ids']);
            unset($userData['department_ids']);
        }

        $primaryDepartmentId = null;
        if (array_key_exists('primary_department_id', $userData)) {
            $value = $userData['primary_department_id'];
            if ($value !== '' && $value !== null) {
                $primaryDepartmentId = intval($value);
            }
            unset($userData['primary_department_id']);
        }

        if (array_key_exists('department_id', $userData)) {
            if ($userData['department_id'] === '' || $userData['department_id'] === null) {
                $userData['department_id'] = null;
            } else {
                $departmentId = intval($userData['department_id']);
                $department = $this->db->fetchRow("SELECT id FROM departments WHERE id = ?", [$departmentId]);
                if (!$department) {
                    throw new Exception('指定されたDepartmentが存在しません。');
                }
                $userData['department_id'] = $departmentId;
                if (!in_array($departmentId, $departmentIds, true)) {
                    $departmentIds[] = $departmentId;
                }
                if ($primaryDepartmentId === null) {
                    $primaryDepartmentId = $departmentId;
                }
            }
        }

        $departmentIds = $this->normalizeDepartmentIds($departmentIds);
        foreach ($departmentIds as $departmentId) {
            $department = $this->db->fetchRow("SELECT id FROM departments WHERE id = ?", [$departmentId]);
            if (!$department) {
                throw new Exception('指定されたDepartmentが存在しません。');
            }
        }

        if ($primaryDepartmentId !== null) {
            $department = $this->db->fetchRow("SELECT id FROM departments WHERE id = ?", [$primaryDepartmentId]);
            if (!$department) {
                throw new Exception('指定された主所属組織が存在しません。');
            }
            if (!in_array($primaryDepartmentId, $departmentIds, true)) {
                $departmentIds[] = $primaryDepartmentId;
                sort($departmentIds, SORT_NUMERIC);
            }
        }

        if ($primaryDepartmentId === null && !empty($departmentIds)) {
            $primaryDepartmentId = intval($departmentIds[0]);
        }

        $userData['department_id'] = $primaryDepartmentId ?: null;

        return [
            'department_ids' => $departmentIds,
            'primary_department_id' => $primaryDepartmentId ?: null
        ];
    }

    private function syncDepartmentMemberships($targetUserId, array $afterDepartmentIds, $primaryDepartmentId, $effectiveDate, $actorUserId = null)
    {
        $userId = intval($targetUserId);
        $effectiveFrom = $this->normalizeDateString($effectiveDate, date('Y-m-d'));
        $closeDate = date('Y-m-d', strtotime($effectiveFrom . ' -1 day'));
        $currentRows = $this->departmentResolver->getCurrentMembershipRows($userId);
        $currentByDepartment = [];
        foreach ($currentRows as $row) {
            $currentByDepartment[intval($row['department_id'] ?? 0)] = $row;
        }

        $afterDepartmentIds = $this->normalizeDepartmentIds($afterDepartmentIds);
        $primaryDepartmentId = $primaryDepartmentId !== null && $primaryDepartmentId !== '' ? intval($primaryDepartmentId) : null;
        if ($primaryDepartmentId !== null && $primaryDepartmentId > 0 && !in_array($primaryDepartmentId, $afterDepartmentIds, true)) {
            $afterDepartmentIds[] = $primaryDepartmentId;
            sort($afterDepartmentIds, SORT_NUMERIC);
        }

        foreach ($currentByDepartment as $departmentId => $row) {
            if (!in_array($departmentId, $afterDepartmentIds, true)) {
                $this->db->query(
                    "UPDATE user_department_memberships SET effective_to = ?, is_primary = 0 WHERE user_id = ? AND department_id = ? AND effective_to IS NULL",
                    [$closeDate, $userId, $departmentId]
                );
            }
        }

        foreach ($afterDepartmentIds as $departmentId) {
            $isPrimary = $primaryDepartmentId !== null && intval($primaryDepartmentId) === intval($departmentId) ? 1 : 0;
            if (isset($currentByDepartment[$departmentId])) {
                $this->db->query(
                    "UPDATE user_department_memberships SET is_primary = ? WHERE user_id = ? AND department_id = ? AND effective_to IS NULL",
                    [$isPrimary, $userId, $departmentId]
                );
                continue;
            }

            $this->db->insert('user_department_memberships', [
                'user_id' => $userId,
                'department_id' => $departmentId,
                'effective_from' => $effectiveFrom,
                'effective_to' => null,
                'is_primary' => $isPrimary,
                'created_by' => $actorUserId ? intval($actorUserId) : null
            ]);
        }
    }

    private function syncDepartmentMembership($targetUserId, $beforeDepartmentId, $afterDepartmentId, $effectiveDate, $actorUserId = null)
    {
        $after = $afterDepartmentId !== null && $afterDepartmentId !== '' ? intval($afterDepartmentId) : null;
        $this->syncDepartmentMemberships(
            $targetUserId,
            $after ? [$after] : [],
            $after,
            $effectiveDate,
            $actorUserId
        );
    }

    /**
     * 全ユーザーを取得（パスワードは除外）
     */
    public function getAllUsers()
    {
        $sql = "SELECT id, username, email, full_name, department_id, role, IFNULL(is_active, 1) AS is_active, created_at, updated_at
                FROM users ORDER BY username";

        $users = $this->db->fetchAll($sql) ?: [];
        return $this->departmentResolver->hydrateUsers($users);
    }

    public function getAssignableUsers($actorUserId)
    {
        $actorRows = $this->departmentResolver->hydrateUsers([
            $this->db->fetchRow(
                "SELECT id, role, department_id, IFNULL(is_active, 1) AS is_active FROM users WHERE id = ?",
                [intval($actorUserId)]
            ) ?: []
        ]);
        $actor = $actorRows[0] ?? null;
        if (!$actor || empty($actor['id']) || intval($actor['is_active'] ?? 0) !== 1) {
            throw new Exception('ユーザーが見つかりません。');
        }

        $users = array_values(array_filter($this->getAllUsers(), static function ($user) {
            return intval($user['is_active'] ?? 0) === 1;
        }));

        if (($actor['role'] ?? '') !== 'admin') {
            $users = array_values(array_filter($users, function ($user) use ($actor, $actorUserId) {
                if (intval($user['id'] ?? 0) === intval($actorUserId)) {
                    return true;
                }
                return $this->departmentResolver->sharesAnyDepartment($actor, $user);
            }));
        }

        usort($users, static function ($left, $right) {
            $leftName = trim(strval($left['primary_department_name'] ?? ''));
            $rightName = trim(strval($right['primary_department_name'] ?? ''));
            if ($leftName === $rightName) {
                return strcmp(strval($left['username'] ?? ''), strval($right['username'] ?? ''));
            }
            return strcmp($leftName, $rightName);
        });

        return $users;
    }

    /**
     * ユーザー詳細を取得（パスワードは除外）
     */
    public function getUser($userId)
    {
        $sql = "SELECT id, username, email, full_name, department_id, role, IFNULL(is_active, 1) AS is_active, created_at, updated_at
                FROM users WHERE id = ?";

        $user = $this->db->fetchRow($sql, [$userId]);

        if (!$user) {
            throw new Exception('ユーザーが見つかりません。');
        }

        $user['department_memberships'] = $this->getMembershipHistory($userId);
        $hydrated = $this->departmentResolver->hydrateUsers([$user]);
        $hydratedUser = $hydrated[0] ?? $user;
        $hydratedUser['department_memberships'] = $user['department_memberships'];
        return $hydratedUser;
    }

    /**
     * new userを作成
     */
    public function createUser($userData, $actorUserId = null)
    {
        if (empty($userData['username']) || empty($userData['email'])) {
            throw new Exception('ユーザーコードとメールアドレスは必須です。');
        }

        if (empty($userData['password'])) {
            $userData['password'] = $this->generateRandomPassword();
            $generatedPassword = $userData['password'];
        }

        $existingUser = $this->db->fetchRow("SELECT id FROM users WHERE username = ?", [$userData['username']]);
        if ($existingUser) {
            throw new Exception('このユーザーコードは既に使用されています。');
        }

        $existingEmail = $this->db->fetchRow("SELECT id FROM users WHERE email = ?", [$userData['email']]);
        if ($existingEmail) {
            throw new Exception('このメールアドレスは既に使用されています。');
        }

        $userData['password'] = password_hash($userData['password'], PASSWORD_DEFAULT);

        if (empty($userData['role'])) {
            $userData['role'] = 'viewer';
        }

        if (!array_key_exists('is_active', $userData)) {
            $userData['is_active'] = 1;
        } else {
            $userData['is_active'] = intval($userData['is_active']) ? 1 : 0;
        }

        $transferEffectiveDate = $this->normalizeDateString($userData['transfer_effective_date'] ?? '', date('Y-m-d'));
        unset($userData['transfer_effective_date']);

        $departmentSelection = $this->resolveDepartmentSelection($userData);

        $userId = $this->db->insert('users', $userData);
        if (!$userId) {
            throw new Exception('ユーザー登録に失敗しました。');
        }

        $this->syncDepartmentMemberships(
            intval($userId),
            $departmentSelection['department_ids'],
            $departmentSelection['primary_department_id'],
            $transferEffectiveDate,
            $actorUserId
        );

        $response = ['id' => $userId, 'message' => 'The user was created.'];
        if (isset($generatedPassword)) {
            $response['generated_password'] = $generatedPassword;
            $response['message'] .= ' 生成されたパスワードをユーザーに通知してください。';
        }

        return $response;
    }

    /**
     * ユーザー情報をupdate
     */
    public function updateUser($userId, $userData, $actorUserId = null)
    {
        $user = $this->db->fetchRow("SELECT * FROM users WHERE id = ?", [$userId]);
        if (!$user) {
            throw new Exception('ユーザーが見つかりません。');
        }

        if (!empty($userData['username']) && $userData['username'] !== $user['username']) {
            $existingUser = $this->db->fetchRow("SELECT id FROM users WHERE username = ? AND id != ?", [$userData['username'], $userId]);
            if ($existingUser) {
                throw new Exception('このユーザーコードは既に使用されています。');
            }
        }

        if (!empty($userData['email']) && $userData['email'] !== $user['email']) {
            $existingEmail = $this->db->fetchRow("SELECT id FROM users WHERE email = ? AND id != ?", [$userData['email'], $userId]);
            if ($existingEmail) {
                throw new Exception('このメールアドレスは既に使用されています。');
            }
        }

        $passwordChanged = false;
        if (!empty($userData['password'])) {
            $userData['password'] = password_hash($userData['password'], PASSWORD_DEFAULT);
            $passwordChanged = true;
        } else {
            unset($userData['password']);
        }

        unset($userData['id']);
        unset($userData['created_at']);

        if (array_key_exists('is_active', $userData)) {
            $userData['is_active'] = intval($userData['is_active']) ? 1 : 0;
        }

        $hasDepartmentSelection = array_key_exists('department_id', $userData)
            || array_key_exists('department_ids', $userData)
            || array_key_exists('primary_department_id', $userData);
        $departmentSelection = $hasDepartmentSelection
            ? $this->resolveDepartmentSelection($userData)
            : null;

        $transferEffectiveDate = $this->normalizeDateString($userData['transfer_effective_date'] ?? '', date('Y-m-d'));
        unset($userData['transfer_effective_date']);

        if (empty($userData)) {
            throw new Exception('updateするデータがありません。');
        }

        $result = $this->db->update('users', $userData, 'id = ?', [$userId]);
        if (!$result) {
            throw new Exception('ユーザー情報のupdateに失敗しました。');
        }
        if ($passwordChanged || array_key_exists('is_active', $userData) || isset($userData['role'])) {
            $this->db->query('DELETE FROM app_sessions WHERE user_id=?', [$userId]);
        }

        if ($departmentSelection !== null) {
            $this->syncDepartmentMemberships(
                intval($userId),
                $departmentSelection['department_ids'],
                $departmentSelection['primary_department_id'],
                $transferEffectiveDate,
                $actorUserId
            );
        }

        $message = 'ユーザー情報をupdateしました。';
        if ($passwordChanged) {
            $message .= ' パスワードも変更されました。';
        }

        return ['message' => $message];
    }

    /**
     * ユーザーをDelete
     */
    public function deleteUser($userId)
    {
        $user = $this->db->fetchRow("SELECT * FROM users WHERE id = ?", [$userId]);

        if (!$user) {
            throw new Exception('ユーザーが見つかりません。');
        }

        if ($user['role'] === 'admin') {
            $adminCount = $this->db->fetchRow("SELECT COUNT(*) as count FROM users WHERE role = 'admin'");
            if ($adminCount['count'] <= 1) {
                throw new Exception('最後のadministratorユーザーはDeleteできません。');
            }
        }

        $result = $this->db->delete('users', 'id = ?', [$userId]);

        if (!$result) {
            throw new Exception('ユーザーのDeleteに失敗しました。');
        }

        return ['message' => 'The user was deleted.'];
    }

    /**
     * ランダムパスワードを生成
     */
    private function generateRandomPassword($length = 12)
    {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#$%^&*()-_';
        $password = '';

        for ($i = 0; $i < $length; $i++) {
            $password .= $chars[random_int(0, strlen($chars) - 1)];
        }

        return $password;
    }
}
