<?php
// CsvTransfer.php - CSV template export / import for admin bulk operations

class CsvTransfer
{
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    public function exportTemplate($target, $actorUserId)
    {
        $this->assertAdmin($actorUserId);
        $normalizedTarget = $this->normalizeTarget($target);

        switch ($normalizedTarget) {
            case 'users':
                return [
                    'target' => 'users',
                    'filename' => 'users_import_template.csv',
                    'csv' => $this->buildCsv([
                        ['# ユーザーCSV template'],
                        ['# 先頭が # の行は取込時に無視されます。列説明としてEditして構いません。'],
                        ['# primary_department_name は主所属Organization nameです。ID は不要です。'],
                        ['# department_names は所属Organization nameを | 区切りで入力します。主所属も含めてください。'],
                        ['# 旧形式の department_name だけでも取り込めます。'],
                        ['# role は admin / editor / viewer を入力します。'],
                        ['# is_active は 1/0, true/false, yes/no, 有効/無効 を入力できます。'],
                        ['# password はNew時のみ空欄可です。空欄ならautomatic generationされます。既存update時の空欄は変更なしです。'],
                        ['# transfer_effective_date は YYYY-MM-DD 形式です。組織変更時の反映日になります。'],
                        ['username', 'email', 'full_name', 'primary_department_name', 'department_names', 'department_name', 'role', 'is_active', 'password', 'transfer_effective_date']
                    ])
                ];

            case 'departments':
                return [
                    'target' => 'departments',
                    'filename' => 'departments_import_template.csv',
                    'csv' => $this->buildCsv([
                        ['# 組織CSV template'],
                        ['# 先頭が # の行は取込時に無視されます。列説明としてEditして構いません。'],
                        ['# name は一意のOrganization nameです。同名が既にあればupdate、なければNewします。'],
                        ['# parent_name はparent organization名です。ID は不要です。空欄なら最上位組織です。'],
                        ['# approval_route_name はApproval route名です。空欄ならDefaultのままです。'],
                        ['name', 'description', 'parent_name', 'approval_route_name']
                    ])
                ];

            case 'skill-maps':
                return [
                    'target' => 'skill-maps',
                    'filename' => 'skill_maps_import_template.csv',
                    'csv' => $this->buildCsv([
                        ['# スキルマップCSV template'],
                        ['# 先頭が # の行は取込時に無視されます。列説明としてEditして構いません。'],
                        ['# department_name はOrganization nameを入力します。ID は不要です。'],
                        ['# version_month は YYYY-MM 形式です。同じ組織・年月があればupdate、なければNewします。'],
                        ['# category_name と item_name でカテゴリとsmall項目を表します。difficulty は 1-5、target_count は 0-999 です。'],
                        ['# 同じ map（department_name + version_month）の行を複数並べると、カテゴリ・small項目をまとめてupdateできます。'],
                        ['department_name', 'version_month', 'map_title', 'status', 'is_current', 'note', 'category_name', 'category_sort_order', 'item_name', 'item_description', 'difficulty', 'target_count', 'item_sort_order']
                    ])
                ];
        }

        throw new Exception('未対応のCSV templateです。');
    }

    public function importFile($target, $file, $actorUserId)
    {
        $this->assertAdmin($actorUserId);
        $normalizedTarget = $this->normalizeTarget($target);
        $rows = $this->parseUploadedCsv($file);

        switch ($normalizedTarget) {
            case 'users':
                $this->assertRequiredHeaders($rows['headers'], ['username', 'email', 'full_name', 'role', 'is_active', 'password', 'transfer_effective_date']);
                return $this->importUsers($rows['rows'], $actorUserId);
            case 'departments':
                $this->assertRequiredHeaders($rows['headers'], ['name', 'description', 'parent_name', 'approval_route_name']);
                return $this->importDepartments($rows['rows'], $actorUserId);
            case 'skill-maps':
                $this->assertRequiredHeaders($rows['headers'], ['department_name', 'version_month', 'map_title', 'status', 'is_current', 'note', 'category_name', 'category_sort_order', 'item_name', 'item_description', 'difficulty', 'target_count', 'item_sort_order']);
                return $this->importSkillMaps($rows['rows'], $actorUserId);
        }

        throw new Exception('未対応のCSV importsubjectです。');
    }

    private function assertAdmin($actorUserId)
    {
        $user = $this->db->fetchRow(
            "SELECT id, role, IFNULL(is_active, 1) AS is_active FROM users WHERE id = ?",
            [intval($actorUserId)]
        );
        if (!$user || intval($user['is_active'] ?? 0) !== 1 || ($user['role'] ?? '') !== 'admin') {
            throw new Exception('CSV入出力はadministratorのみ実行できます。');
        }
    }

    private function normalizeTarget($target)
    {
        $value = strtolower(trim(strval($target ?? '')));
        if ($value === 'skill_maps') {
            $value = 'skill-maps';
        }
        if (!in_array($value, ['users', 'departments', 'skill-maps'], true)) {
            throw new Exception('CSVsubjectが不正です。');
        }
        return $value;
    }

    private function buildCsv($rows)
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($stream, $row, ',', '"', '');
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        return $csv !== false ? $csv : '';
    }

    private function parseUploadedCsv($file)
    {
        if (!is_array($file) || intval($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new Exception('CSVSelect a file.');
        }

        $tmpName = $file['tmp_name'] ?? '';
        if ($tmpName === '' || !is_readable($tmpName)) {
            throw new Exception('CSVファイルの読み込みに失敗しました。');
        }

        $content = file_get_contents($tmpName);
        if ($content === false) {
            throw new Exception('CSVファイルの読み込みに失敗しました。');
        }

        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $content);
        rewind($stream);

        $headers = null;
        $rows = [];
        $lineNumber = 0;

        while (($data = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            $lineNumber++;
            if ($data === [null]) {
                continue;
            }

            $hasValue = false;
            foreach ($data as $value) {
                if (trim((string)$value) !== '') {
                    $hasValue = true;
                    break;
                }
            }
            if (!$hasValue) {
                continue;
            }

            $firstCell = trim((string)($data[0] ?? ''));
            if ($firstCell !== '' && strpos($firstCell, '#') === 0) {
                continue;
            }

            if ($headers === null) {
                $headers = array_map(function ($value) {
                    return trim((string)$value);
                }, $data);
                continue;
            }

            $row = ['_line' => $lineNumber];
            foreach ($headers as $index => $header) {
                if ($header === '') {
                    continue;
                }
                $row[$header] = trim((string)($data[$index] ?? ''));
            }
            $rows[] = $row;
        }

        fclose($stream);

        if ($headers === null) {
            throw new Exception('CSVのヘッダー行が見つかりません。');
        }

        return [
            'headers' => $headers,
            'rows' => $rows
        ];
    }

    private function assertRequiredHeaders($headers, $requiredHeaders)
    {
        $headerMap = array_fill_keys($headers, true);
        $missing = [];
        foreach ($requiredHeaders as $header) {
            if (!isset($headerMap[$header])) {
                $missing[] = $header;
            }
        }
        if (!empty($missing)) {
            throw new Exception('CSVヘッダーが不足しています: ' . implode(', ', $missing));
        }
    }

    private function resolveDepartmentIdByName($name, $allowBlank = true)
    {
        $value = trim(strval($name ?? ''));
        if ($value === '') {
            if ($allowBlank) {
                return null;
            }
            throw new Exception('Organization nameが未入力です。');
        }

        $row = $this->db->fetchRow("SELECT id FROM departments WHERE name = ?", [$value]);
        if (!$row) {
            throw new Exception('指定されたOrganization nameが存在しません: ' . $value);
        }

        return intval($row['id']);
    }

    private function resolveApprovalRouteIdByName($name)
    {
        $value = trim(strval($name ?? ''));
        if ($value === '') {
            return null;
        }

        $row = $this->db->fetchRow("SELECT id FROM approval_routes WHERE name = ?", [$value]);
        if (!$row) {
            throw new Exception('指定されたApproval route名が存在しません: ' . $value);
        }

        return intval($row['id']);
    }

    private function normalizeRole($value)
    {
        $role = strtolower(trim(strval($value ?? 'viewer')));
        $map = [
            'administrator' => 'admin',
            'editor' => 'editor',
            'View者' => 'viewer'
        ];
        if (isset($map[$value])) {
            return $map[$value];
        }
        if (!in_array($role, ['admin', 'editor', 'viewer'], true)) {
            throw new Exception('role は admin / editor / viewer を指定してください。');
        }
        return $role;
    }

    private function normalizeBoolean($value, $default = null)
    {
        $text = strtolower(trim(strval($value ?? '')));
        if ($text === '') {
            return $default;
        }

        $truthy = ['1', 'true', 'yes', 'on', 'enabled', 'active', '有効', 'はい'];
        $falsy = ['0', 'false', 'no', 'off', 'disabled', 'inactive', '無効', 'いいえ'];

        if (in_array($text, $truthy, true)) {
            return 1;
        }
        if (in_array($text, $falsy, true)) {
            return 0;
        }

        throw new Exception('真偽値は 1/0, true/false, yes/no, 有効/無効 で指定してください。');
    }

    private function normalizeDifficulty($value)
    {
        $number = intval($value);
        if ($number < 1) {
            $number = 1;
        }
        if ($number > 5) {
            $number = 5;
        }
        return $number;
    }

    private function normalizeTargetCount($value)
    {
        $number = intval($value);
        if ($number < 0) {
            $number = 0;
        }
        if ($number > 999) {
            $number = 999;
        }
        return $number;
    }

    private function normalizeSortOrder($value, $defaultValue)
    {
        $text = trim(strval($value ?? ''));
        if ($text === '') {
            return intval($defaultValue);
        }
        return max(0, intval($value));
    }

    private function buildGeneratedPasswordCsv($rows)
    {
        if (empty($rows)) {
            return null;
        }

        $csvRows = [
            ['username', 'generated_password']
        ];
        foreach ($rows as $row) {
            $csvRows[] = [
                $row['username'],
                $row['generated_password']
            ];
        }
        return $this->buildCsv($csvRows);
    }

    private function importUsers($rows, $actorUserId)
    {
        $userManager = new UserManager($this->db);
        $summary = [
            'target' => 'users',
            'processed_count' => 0,
            'created_count' => 0,
            'updated_count' => 0,
            'generated_passwords' => []
        ];

        foreach ($rows as $row) {
            $line = intval($row['_line'] ?? 0);
            $username = trim(strval($row['username'] ?? ''));
            $email = trim(strval($row['email'] ?? ''));

            if ($username === '') {
                throw new Exception("行 {$line}: username は必須です。");
            }
            if ($email === '') {
                throw new Exception("行 {$line}: email は必須です。");
            }

            $payload = [
                'username' => $username,
                'email' => $email,
                'full_name' => trim(strval($row['full_name'] ?? '')) ?: null,
                'role' => $this->normalizeRole($row['role'] ?? 'viewer'),
                'is_active' => $this->normalizeBoolean($row['is_active'] ?? '1', 1),
                'transfer_effective_date' => trim(strval($row['transfer_effective_date'] ?? '')) ?: date('Y-m-d')
            ];

            $departmentNames = trim(strval($row['department_names'] ?? ''));
            $legacyDepartmentName = trim(strval($row['department_name'] ?? ''));
            $primaryDepartmentName = trim(strval($row['primary_department_name'] ?? ''));
            $resolvedDepartmentIds = [];

            if ($departmentNames !== '') {
                $parts = preg_split('/\s*\|\s*/', $departmentNames) ?: [];
                foreach ($parts as $name) {
                    $name = trim(strval($name));
                    if ($name === '') {
                        continue;
                    }
                    $resolvedDepartmentIds[] = $this->resolveDepartmentIdByName($name, false);
                }
            }

            if (empty($resolvedDepartmentIds) && $legacyDepartmentName !== '') {
                $resolvedDepartmentIds[] = $this->resolveDepartmentIdByName($legacyDepartmentName, false);
            }

            if ($primaryDepartmentName !== '') {
                $payload['primary_department_id'] = $this->resolveDepartmentIdByName($primaryDepartmentName, false);
                if (!in_array($payload['primary_department_id'], $resolvedDepartmentIds, true)) {
                    $resolvedDepartmentIds[] = $payload['primary_department_id'];
                }
            }

            if (!empty($resolvedDepartmentIds)) {
                $payload['department_ids'] = array_values(array_unique(array_map('intval', $resolvedDepartmentIds)));
                if (empty($payload['primary_department_id'])) {
                    $payload['primary_department_id'] = intval($payload['department_ids'][0]);
                }
                $payload['department_id'] = intval($payload['primary_department_id']);
            } else {
                $payload['department_id'] = null;
            }

            $password = trim(strval($row['password'] ?? ''));
            if ($password !== '') {
                $payload['password'] = $password;
            }

            $existing = $this->db->fetchRow("SELECT id FROM users WHERE username = ?", [$username]);
            if ($existing) {
                $userManager->updateUser(intval($existing['id']), $payload, $actorUserId);
                $summary['updated_count']++;
            } else {
                $result = $userManager->createUser($payload, $actorUserId);
                if (!empty($result['generated_password'])) {
                    $summary['generated_passwords'][] = [
                        'username' => $username,
                        'generated_password' => $result['generated_password']
                    ];
                }
                $summary['created_count']++;
            }

            $summary['processed_count']++;
        }

        $summary['message'] = 'ユーザーCSVを取り込みました。';
        $summary['generated_password_csv'] = $this->buildGeneratedPasswordCsv($summary['generated_passwords']);
        return $summary;
    }

    private function importDepartments($rows, $actorUserId)
    {
        $departmentManager = new Department($this->db);
        $summary = [
            'target' => 'departments',
            'processed_count' => 0,
            'created_count' => 0,
            'updated_count' => 0
        ];

        $pending = array_values($rows);
        while (!empty($pending)) {
            $nextPending = [];
            $processedInPass = 0;

            foreach ($pending as $row) {
                $line = intval($row['_line'] ?? 0);
                $name = trim(strval($row['name'] ?? ''));
                $parentName = trim(strval($row['parent_name'] ?? ''));

                if ($name === '') {
                    throw new Exception("行 {$line}: name は必須です。");
                }

                if ($parentName !== '' && !$this->db->fetchRow("SELECT id FROM departments WHERE name = ?", [$parentName])) {
                    $nextPending[] = $row;
                    continue;
                }

                $payload = [
                    'description' => trim(strval($row['description'] ?? '')) ?: null,
                    'parent_id' => $parentName !== '' ? $this->resolveDepartmentIdByName($parentName, false) : null,
                    'approval_route_id' => $this->resolveApprovalRouteIdByName($row['approval_route_name'] ?? '')
                ];

                $existing = $this->db->fetchRow("SELECT id FROM departments WHERE name = ?", [$name]);
                if ($existing) {
                    $departmentManager->updateDepartment(intval($existing['id']), $payload);
                    $summary['updated_count']++;
                } else {
                    $payload['name'] = $name;
                    $departmentManager->createDepartment($payload);
                    $summary['created_count']++;
                }

                $processedInPass++;
                $summary['processed_count']++;
            }

            if ($processedInPass === 0) {
                $names = array_map(function ($row) {
                    return trim(strval($row['name'] ?? ''));
                }, $nextPending);
                throw new Exception('parent organizationが見つからないため取り込めない行があります: ' . implode(', ', $names));
            }

            $pending = $nextPending;
        }

        $summary['message'] = '組織CSVを取り込みました。';
        return $summary;
    }

    private function importSkillMaps($rows, $actorUserId)
    {
        $skillMap = new SkillMap($this->db);
        $groups = [];

        foreach ($rows as $row) {
            $line = intval($row['_line'] ?? 0);
            $departmentName = trim(strval($row['department_name'] ?? ''));
            $versionMonth = trim(strval($row['version_month'] ?? ''));
            if ($departmentName === '') {
                throw new Exception("行 {$line}: department_name は必須です。");
            }
            if ($versionMonth === '') {
                throw new Exception("行 {$line}: version_month は必須です。");
            }

            $key = strtolower($departmentName) . '|' . $versionMonth;
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'department_name' => $departmentName,
                    'version_month' => $versionMonth,
                    'rows' => []
                ];
            }
            $groups[$key]['rows'][] = $row;
        }

        $summary = [
            'target' => 'skill-maps',
            'processed_count' => 0,
            'created_count' => 0,
            'updated_count' => 0,
            'item_sync_count' => 0
        ];

        foreach ($groups as $group) {
            $departmentId = $this->resolveDepartmentIdByName($group['department_name'], false);
            $firstRow = $group['rows'][0];

            $mapPayload = [
                'department_id' => $departmentId,
                'version_month' => $group['version_month']
            ];
            if (trim(strval($firstRow['map_title'] ?? '')) !== '') {
                $mapPayload['title'] = trim(strval($firstRow['map_title']));
            }
            if (trim(strval($firstRow['status'] ?? '')) !== '') {
                $mapPayload['status'] = trim(strval($firstRow['status']));
            }
            if (trim(strval($firstRow['note'] ?? '')) !== '') {
                $mapPayload['note'] = trim(strval($firstRow['note']));
            }
            $isCurrent = $this->normalizeBoolean($firstRow['is_current'] ?? '', null);
            if ($isCurrent !== null) {
                $mapPayload['is_current'] = $isCurrent;
            }

            $existing = $this->db->fetchRow(
                "SELECT id FROM skill_maps WHERE department_id = ? AND version_month = ?",
                [$departmentId, $group['version_month']]
            );

            if ($existing) {
                $mapId = intval($existing['id']);
                $updatePayload = $mapPayload;
                unset($updatePayload['department_id']);
                $skillMap->updateMap($mapId, $updatePayload, $actorUserId);
                $summary['updated_count']++;
            } else {
                $created = $skillMap->createMap($mapPayload, $actorUserId);
                $mapId = intval($created['map']['id'] ?? 0);
                $summary['created_count']++;
            }

            $categories = [];
            foreach ($group['rows'] as $rowIndex => $row) {
                $categoryName = trim(strval($row['category_name'] ?? ''));
                $itemName = trim(strval($row['item_name'] ?? ''));

                if ($categoryName === '' && $itemName === '') {
                    continue;
                }
                if ($categoryName === '') {
                    throw new Exception('スキルマップのカテゴリ名が未入力です。組織: ' . $group['department_name'] . ' / 年月: ' . $group['version_month']);
                }

                if (!isset($categories[$categoryName])) {
                    $categories[$categoryName] = [
                        'name' => $categoryName,
                        'sort_order' => $this->normalizeSortOrder($row['category_sort_order'] ?? '', count($categories) + 1),
                        'items' => []
                    ];
                }

                if ($itemName === '') {
                    continue;
                }

                $categories[$categoryName]['items'][] = [
                    'name' => $itemName,
                    'description' => trim(strval($row['item_description'] ?? '')) ?: null,
                    'difficulty' => $this->normalizeDifficulty($row['difficulty'] ?? 1),
                    'target_count' => $this->normalizeTargetCount($row['target_count'] ?? 1),
                    'sort_order' => $this->normalizeSortOrder($row['item_sort_order'] ?? '', $rowIndex + 1)
                ];
            }

            if (!empty($categories)) {
                $skillMap->saveMapItems($mapId, [
                    'categories' => array_values($categories)
                ], $actorUserId);
                $summary['item_sync_count']++;
            }

            $summary['processed_count']++;
        }

        $summary['message'] = 'スキルマップCSVを取り込みました。';
        return $summary;
    }
}
