<?php
// KnowledgeAsset.php - knowledge asset management

require_once __DIR__ . '/UserDepartmentResolver.php';
require_once __DIR__ . '/KnowledgeSearch.php';

class KnowledgeAsset
{
    private $db;
    private $departmentResolver;

    private $allowedTypes = ['video_manual', 'procedure', 'policy', 'training', 'checklist', 'qa', 'document', 'note'];
    private $allowedStatuses = ['draft', 'published', 'archived'];
    private $allowedVisibility = ['private', 'department', 'selected_users', 'selected_departments', 'company'];

    public function __construct($db)
    {
        $this->db = $db;
        $this->departmentResolver = new UserDepartmentResolver($db);
        $this->ensureSchema();
    }

    private function ensureSchema()
    {
        $this->db->query("
            CREATE TABLE IF NOT EXISTS knowledge_assets (
                id INT AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(255) NOT NULL,
                asset_type ENUM('video_manual', 'procedure', 'policy', 'training', 'checklist', 'qa', 'document', 'note') NOT NULL DEFAULT 'document',
                summary TEXT NULL,
                body_markdown LONGTEXT NULL,
                department_id INT NULL,
                task_type_id INT NULL,
                linked_project_id INT NULL,
                status ENUM('draft', 'published', 'archived') NOT NULL DEFAULT 'draft',
                visibility ENUM('private', 'department', 'selected_users', 'selected_departments', 'company') NOT NULL DEFAULT 'department',
                default_language VARCHAR(16) NOT NULL DEFAULT 'ja',
                tags TEXT NULL,
                created_by INT NOT NULL,
                updated_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
                FOREIGN KEY (task_type_id) REFERENCES task_types(id) ON DELETE SET NULL,
                FOREIGN KEY (linked_project_id) REFERENCES projects(id) ON DELETE SET NULL,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");
        $this->db->query("ALTER TABLE knowledge_assets ADD COLUMN IF NOT EXISTS default_language VARCHAR(16) NOT NULL DEFAULT 'ja' AFTER visibility");
        $this->db->query("ALTER TABLE knowledge_assets MODIFY COLUMN visibility ENUM('private','department','selected_users','selected_departments','company') NOT NULL DEFAULT 'department'");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS knowledge_asset_attachments (
                id INT AUTO_INCREMENT PRIMARY KEY,
                asset_id INT NOT NULL,
                file_name VARCHAR(255) NOT NULL,
                file_path VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) NULL,
                file_size BIGINT NOT NULL DEFAULT 0,
                uploaded_by INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (asset_id) REFERENCES knowledge_assets(id) ON DELETE CASCADE,
                FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE CASCADE
            )
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS knowledge_asset_versions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                asset_id INT NOT NULL,
                version_no INT NOT NULL,
                snapshot_json LONGTEXT NOT NULL,
                change_note VARCHAR(255) NULL,
                changed_by INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (asset_id) REFERENCES knowledge_assets(id) ON DELETE CASCADE,
                FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE CASCADE,
                UNIQUE KEY uniq_asset_version (asset_id, version_no)
            )
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS knowledge_asset_access_users (
                asset_id INT NOT NULL,
                user_id INT NOT NULL,
                granted_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (asset_id, user_id),
                FOREIGN KEY (asset_id) REFERENCES knowledge_assets(id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");
        $this->db->query("
            CREATE TABLE IF NOT EXISTS knowledge_asset_access_departments (
                asset_id INT NOT NULL,
                department_id INT NOT NULL,
                granted_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (asset_id, department_id),
                FOREIGN KEY (asset_id) REFERENCES knowledge_assets(id) ON DELETE CASCADE,
                FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE,
                FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");
        $this->db->query("
            CREATE TABLE IF NOT EXISTS knowledge_asset_translations (
                id INT AUTO_INCREMENT PRIMARY KEY,
                asset_id INT NOT NULL,
                language_code VARCHAR(16) NOT NULL,
                title VARCHAR(255) NOT NULL,
                summary TEXT NULL,
                body_markdown LONGTEXT NULL,
                created_by INT NULL,
                updated_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_knowledge_asset_translation (asset_id, language_code),
                FOREIGN KEY (asset_id) REFERENCES knowledge_assets(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");

        $this->db->query("CREATE INDEX IF NOT EXISTS idx_knowledge_assets_status ON knowledge_assets(status)");
        $this->db->query("CREATE INDEX IF NOT EXISTS idx_knowledge_assets_type ON knowledge_assets(asset_type)");
        $this->db->query("CREATE INDEX IF NOT EXISTS idx_knowledge_assets_department ON knowledge_assets(department_id)");
        $this->db->query("CREATE INDEX IF NOT EXISTS idx_knowledge_assets_updated ON knowledge_assets(updated_at)");
        $this->db->query("CREATE INDEX IF NOT EXISTS idx_knowledge_attachment_asset ON knowledge_asset_attachments(asset_id)");
        $this->db->query("CREATE INDEX IF NOT EXISTS idx_knowledge_version_asset ON knowledge_asset_versions(asset_id, version_no)");
        $this->db->query("CREATE INDEX IF NOT EXISTS idx_knowledge_access_user ON knowledge_asset_access_users(user_id)");
        $this->db->query("CREATE INDEX IF NOT EXISTS idx_knowledge_access_department ON knowledge_asset_access_departments(department_id)");
    }

    private function getAttachmentPublicRoot(): string
    {
        $uploadRoot = defined('UPLOAD_DIR') ? rtrim(strval(UPLOAD_DIR), '/\\') : dirname(__DIR__) . '/uploads';
        return $uploadRoot . '/knowledge_assets';
    }

    private function getAttachmentFallbackRoot(): string
    {
        return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'video-manual-app-knowledge-assets';
    }

    private function ensureWritableDirectory(string $dir): bool
    {
        if (is_dir($dir)) {
            return is_writable($dir);
        }

        return @mkdir($dir, 0755, true) || is_dir($dir);
    }

    private function moveIncomingFile(string $tmpPath, string $targetPath): bool
    {
        if (@move_uploaded_file($tmpPath, $targetPath)) {
            return true;
        }

        if (PHP_SAPI === 'cli') {
            if (@rename($tmpPath, $targetPath)) {
                return true;
            }
            if (@copy($tmpPath, $targetPath)) {
                @unlink($tmpPath);
                return true;
            }
        }

        return false;
    }

    private function toWebPath($localPath)
    {
        if (!$localPath) {
            return null;
        }

        $baseDir = str_replace('\\', '/', dirname(__DIR__));
        $normalized = str_replace('\\', '/', strval($localPath));
        if (strpos($normalized, $baseDir) === 0) {
            $relative = substr($normalized, strlen($baseDir));
            $basePath = defined('APP_BASE_PATH') ? rtrim(APP_BASE_PATH, '/') : '';
            return $basePath . $relative;
        }

        return strval($localPath);
    }

    private function buildAttachmentDownloadUrl($attachmentId): string
    {
        $basePath = defined('APP_BASE_PATH') ? rtrim(APP_BASE_PATH, '/') : '';
        return $basePath . '/api/api.php?type=knowledge-files&id=' . intval($attachmentId) . '&action=download';
    }

    private function toClientAttachmentPath(array $attachment): string
    {
        $storedPath = strval($attachment['file_path'] ?? '');
        if ($storedPath === '') {
            return $this->buildAttachmentDownloadUrl($attachment['id'] ?? 0);
        }

        $localPath = $this->toLocalPath($storedPath);
        $publicRoot = str_replace('\\', '/', $this->getAttachmentPublicRoot());
        $normalizedLocal = str_replace('\\', '/', strval($localPath));

        if (
            $normalizedLocal !== ''
            && strpos($normalizedLocal, $publicRoot) === 0
            && file_exists($localPath)
        ) {
            return $storedPath;
        }

        return $this->buildAttachmentDownloadUrl($attachment['id'] ?? 0);
    }

    private function hydrateAttachmentForResponse(array $attachment): array
    {
        if (!empty($attachment['id'])) {
            $attachment['file_path'] = $this->toClientAttachmentPath($attachment);
        }
        return $attachment;
    }

    private function hydrateAttachmentsForResponse(array $attachments): array
    {
        return array_map(function ($attachment) {
            return is_array($attachment) ? $this->hydrateAttachmentForResponse($attachment) : $attachment;
        }, $attachments);
    }

    private function resolveAttachmentStorage(int $assetId, string $newFileName): array
    {
        $publicAssetDir = $this->getAttachmentPublicRoot() . '/asset_' . intval($assetId);
        if ($this->ensureWritableDirectory($publicAssetDir) && is_writable($publicAssetDir)) {
            $targetPath = rtrim($publicAssetDir, '/\\') . DIRECTORY_SEPARATOR . $newFileName;
            return [
                'target_path' => $targetPath,
                'stored_path' => $this->toWebPath($targetPath)
            ];
        }

        $publicCandidates = @glob($this->getAttachmentPublicRoot() . '/asset_*', GLOB_ONLYDIR) ?: [];
        foreach ($publicCandidates as $candidateDir) {
            if (!is_dir($candidateDir) || !is_writable($candidateDir)) {
                continue;
            }

            $targetPath = rtrim($candidateDir, '/\\') . DIRECTORY_SEPARATOR . $newFileName;
            return [
                'target_path' => $targetPath,
                'stored_path' => $this->toWebPath($targetPath)
            ];
        }

        $fallbackDir = $this->getAttachmentFallbackRoot() . DIRECTORY_SEPARATOR . 'asset_' . intval($assetId);
        if ($this->ensureWritableDirectory($fallbackDir) && is_writable($fallbackDir)) {
            $targetPath = rtrim($fallbackDir, '/\\') . DIRECTORY_SEPARATOR . $newFileName;
            return [
                'target_path' => $targetPath,
                'stored_path' => $targetPath
            ];
        }

        throw new Exception('AttachmentsSave先を準備できません。uploads/knowledge_assets の書き込みauthorityをconfirmationしてください。');
    }

    private function getUser($userId)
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

    private function getTranslationRows($assetId)
    {
        return $this->db->fetchAll(
            "SELECT language_code, title, summary, body_markdown
             FROM knowledge_asset_translations
             WHERE asset_id = ?
             ORDER BY language_code ASC",
            [intval($assetId)]
        ) ?: [];
    }

    private function upsertTranslation($assetId, $languageCode, array $localizedData, $userId)
    {
        $assetId = intval($assetId);
        if ($assetId <= 0) {
            return;
        }

        $language = $this->normalizeLanguageCode($languageCode);
        $title = trim(strval($localizedData['title'] ?? ''));
        if ($title === '') {
            return;
        }

        $payload = [
            'title' => $title,
            'summary' => array_key_exists('summary', $localizedData) ? $localizedData['summary'] : null,
            'body_markdown' => array_key_exists('body_markdown', $localizedData) ? $localizedData['body_markdown'] : null,
            'updated_by' => $userId ? intval($userId) : null
        ];

        $existing = $this->db->fetchRow(
            "SELECT id FROM knowledge_asset_translations WHERE asset_id = ? AND language_code = ?",
            [$assetId, $language]
        );

        if ($existing) {
            $this->db->update('knowledge_asset_translations', $payload, 'asset_id = ? AND language_code = ?', [$assetId, $language]);
            return;
        }

        $payload['asset_id'] = $assetId;
        $payload['language_code'] = $language;
        $payload['created_by'] = $userId ? intval($userId) : null;
        $this->db->insert('knowledge_asset_translations', $payload);
    }

    private function applyTranslations(array $assets, $languageCode)
    {
        if (!$assets) {
            return [];
        }

        $targetLanguage = $this->normalizeLanguageCode($languageCode ?: '');
        $assetIds = [];
        foreach ($assets as $asset) {
            $assetIds[] = intval($asset['id'] ?? 0);
        }
        $assetIds = array_values(array_filter(array_unique($assetIds)));
        if (empty($assetIds)) {
            return $assets;
        }

        $placeholders = implode(',', array_fill(0, count($assetIds), '?'));
        $rows = $this->db->fetchAll(
            "SELECT asset_id, language_code, title, summary, body_markdown
             FROM knowledge_asset_translations
             WHERE asset_id IN ({$placeholders}) AND language_code = ?",
            array_merge($assetIds, [$targetLanguage])
        ) ?: [];

        $translationMap = [];
        foreach ($rows as $row) {
            $translationMap[intval($row['asset_id'])] = $row;
        }

        foreach ($assets as &$asset) {
            $defaultLanguage = $this->normalizeLanguageCode($asset['default_language'] ?? 'ja');
            $asset['default_language'] = $defaultLanguage;
            $asset['content_language'] = $defaultLanguage;
            if ($targetLanguage !== $defaultLanguage && isset($translationMap[intval($asset['id'] ?? 0)])) {
                $translation = $translationMap[intval($asset['id'] ?? 0)];
                $asset['title'] = $translation['title'];
                $asset['summary'] = $translation['summary'];
                $asset['body_markdown'] = $translation['body_markdown'];
                $asset['content_language'] = $targetLanguage;
            }
        }
        unset($asset);

        return $assets;
    }

    private function buildAvailableLanguages($assetId, $defaultLanguage)
    {
        $languages = [$this->normalizeLanguageCode($defaultLanguage ?: 'ja')];

        foreach ($this->getTranslationRows($assetId) as $translation) {
            if (!empty($translation['language_code'])) {
                $languages[] = $this->normalizeLanguageCode($translation['language_code']);
            }
        }

        $languages = array_values(array_unique(array_filter($languages)));
        sort($languages, SORT_NATURAL);
        return $languages;
    }

    private function getAssetRow($assetId)
    {
        $asset = $this->db->fetchRow("SELECT * FROM knowledge_assets WHERE id = ?", [intval($assetId)]);
        if (!$asset) {
            throw new Exception('knowledge資産が見つかりません。');
        }
        return $asset;
    }

    private function normalizeType($type)
    {
        return in_array($type, $this->allowedTypes, true) ? $type : 'document';
    }

    private function normalizeStatus($status)
    {
        return in_array($status, $this->allowedStatuses, true) ? $status : 'draft';
    }

    private function normalizeVisibility($visibility)
    {
        return in_array($visibility, $this->allowedVisibility, true) ? $visibility : 'department';
    }

    private function normalizeDepartmentId($departmentId, $user, $useUserDefault = false)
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

    private function getAccessUserIds($assetId)
    {
        $rows = $this->db->fetchAll(
            "SELECT user_id FROM knowledge_asset_access_users WHERE asset_id = ? ORDER BY user_id ASC",
            [intval($assetId)]
        ) ?: [];

        return array_map(function ($row) {
            return intval($row['user_id'] ?? 0);
        }, $rows);
    }

    private function getAccessUsers($assetId)
    {
        $rows = $this->db->fetchAll(
            "SELECT u.id, u.username, u.full_name, u.department_id, d.name AS department_name
             FROM knowledge_asset_access_users kau
             INNER JOIN users u ON u.id = kau.user_id
             LEFT JOIN departments d ON d.id = u.department_id
             WHERE kau.asset_id = ?
             ORDER BY COALESCE(d.name, ''), u.username",
            [intval($assetId)]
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

    private function getAccessDepartmentIds($assetId)
    {
        $rows = $this->db->fetchAll(
            "SELECT department_id FROM knowledge_asset_access_departments WHERE asset_id = ? ORDER BY department_id ASC",
            [intval($assetId)]
        ) ?: [];

        return array_map(function ($row) {
            return intval($row['department_id'] ?? 0);
        }, $rows);
    }

    private function getAccessDepartments($assetId)
    {
        return $this->db->fetchAll(
            "SELECT d.id, d.name, d.parent_id
             FROM knowledge_asset_access_departments kad
             INNER JOIN departments d ON d.id = kad.department_id
             WHERE kad.asset_id = ?
             ORDER BY COALESCE(d.name, ''), d.id ASC",
            [intval($assetId)]
        ) ?: [];
    }

    private function syncAccessUsers($assetId, $visibility, $userIds, $actorUserId)
    {
        $this->db->delete('knowledge_asset_access_users', 'asset_id = ?', [intval($assetId)]);

        if ($visibility !== 'selected_users' || empty($userIds)) {
            return;
        }

        foreach ($userIds as $userId) {
            $this->db->insert('knowledge_asset_access_users', [
                'asset_id' => intval($assetId),
                'user_id' => intval($userId),
                'granted_by' => $actorUserId ? intval($actorUserId) : null
            ]);
        }
    }

    private function syncAccessDepartments($assetId, $visibility, $departmentIds, $actorUserId)
    {
        $this->db->delete('knowledge_asset_access_departments', 'asset_id = ?', [intval($assetId)]);

        if ($visibility !== 'selected_departments' || empty($departmentIds)) {
            return;
        }

        foreach ($departmentIds as $departmentId) {
            $this->db->insert('knowledge_asset_access_departments', [
                'asset_id' => intval($assetId),
                'department_id' => intval($departmentId),
                'granted_by' => $actorUserId ? intval($actorUserId) : null
            ]);
        }
    }

    private function isExplicitViewer($assetId, $userId)
    {
        if (!$userId) {
            return false;
        }

        $row = $this->db->fetchRow(
            "SELECT 1 FROM knowledge_asset_access_users WHERE asset_id = ? AND user_id = ? LIMIT 1",
            [intval($assetId), intval($userId)]
        );

        return !!$row;
    }

    private function isExplicitDepartmentViewer($assetId, $departmentIds)
    {
        if (!is_array($departmentIds) || empty($departmentIds)) {
            return false;
        }

        foreach ($departmentIds as $departmentId) {
            $row = $this->db->fetchRow(
                "SELECT 1 FROM knowledge_asset_access_departments WHERE asset_id = ? AND department_id = ? LIMIT 1",
                [intval($assetId), intval($departmentId)]
            );
            if ($row) {
                return true;
            }
        }

        return false;
    }

    private function canManageAssetForUser($userId, $user, $asset)
    {
        if (!$userId || !$user) {
            return false;
        }

        if (($user['role'] ?? '') === 'admin') {
            return true;
        }

        if (intval($asset['created_by'] ?? 0) === intval($userId)) {
            return true;
        }

        if (($user['role'] ?? '') === 'editor' && $this->userHasDepartment($user, $asset['department_id'] ?? null)) {
            return true;
        }

        return false;
    }

    public function canViewAsset($userId, $asset)
    {
        $visibility = $this->normalizeVisibility($asset['visibility'] ?? 'department');

        if (!$userId) {
            return ($asset['status'] ?? '') === 'published' && $visibility === 'company';
        }

        $user = $this->getUser($userId);
        if (!$user) {
            return false;
        }

        if ($this->canManageAssetForUser($userId, $user, $asset)) {
            return true;
        }

        if (($asset['status'] ?? '') !== 'published') {
            return false;
        }

        if ($visibility === 'company') {
            return true;
        }

        if ($visibility === 'department') {
            return $this->userHasDepartment($user, $asset['department_id'] ?? null);
        }

        if ($visibility === 'selected_users') {
            return $this->isExplicitViewer($asset['id'] ?? 0, $userId);
        }

        if ($visibility === 'selected_departments') {
            return $this->isExplicitDepartmentViewer($asset['id'] ?? 0, $this->getUserDepartmentIds($user));
        }

        return false;
    }

    private function canManageAsset($userId, $asset)
    {
        $user = $this->getUser($userId);
        if (!$user) {
            return false;
        }
        return $this->canManageAssetForUser($userId, $user, $asset);
    }

    public function listAssets($userId, $filters = [], $languageCode = null)
    {
        $user = $this->getUser($userId);
        $conditions = [];
        $targetLanguage = $this->normalizeLanguageCode($languageCode ?: '');
        $params = [$targetLanguage];

        if ($user && ($user['role'] ?? '') === 'admin') {
            // admin sees all
        } elseif ($user) {
            $departmentIds = $this->getUserDepartmentIds($user);
            if (empty($departmentIds)) {
                $departmentIds = [0];
            }
            $departmentPlaceholders = implode(',', array_fill(0, count($departmentIds), '?'));
            $editorDepartmentSql = "a.department_id IS NOT NULL AND a.department_id IN ({$departmentPlaceholders})";
            $viewerDepartmentSql = "a.visibility = 'department' AND a.department_id IS NOT NULL AND a.department_id IN ({$departmentPlaceholders})";
            $selectedDepartmentSql = "a.visibility = 'selected_departments' AND EXISTS (
                            SELECT 1
                            FROM knowledge_asset_access_departments kad
                            WHERE kad.asset_id = a.id
                              AND kad.department_id IN ({$departmentPlaceholders})
                        )";
            $conditions[] = "(
                a.created_by = ?
                OR (? = 'editor' AND {$editorDepartmentSql})
                OR (
                    a.status = 'published'
                    AND (
                        a.visibility = 'company'
                        OR ({$viewerDepartmentSql})
                        OR (a.visibility = 'selected_users' AND EXISTS (
                            SELECT 1
                            FROM knowledge_asset_access_users kau
                            WHERE kau.asset_id = a.id
                              AND kau.user_id = ?
                        ))
                        OR ({$selectedDepartmentSql})
                    )
                )
            )";
            $params[] = intval($userId);
            $params[] = $user['role'] ?? '';
            foreach ($departmentIds as $departmentId) {
                $params[] = $departmentId;
            }
            foreach ($departmentIds as $departmentId) {
                $params[] = $departmentId;
            }
            $params[] = intval($userId);
            foreach ($departmentIds as $departmentId) {
                $params[] = $departmentId;
            }
        } else {
            $conditions[] = "(a.status = 'published' AND a.visibility = 'company')";
        }

        if (!empty($filters['q'])) {
            $ocr = defined('OCR_CLI_COMMAND') && OCR_CLI_COMMAND !== '';
            $ocrClause = '';
            if ($ocr) {
                new KnowledgeSearch($this->db);
                $ocrClause = "OR EXISTS (SELECT 1 FROM knowledge_attachment_ocr o
                    WHERE o.asset_id=a.id AND o.status='completed' AND o.extracted_text LIKE ?)";
            }
            $conditions[] = "(
                a.title LIKE ?
                OR a.summary LIKE ?
                OR a.body_markdown LIKE ?
                OR a.tags LIKE ?
                OR kat.title LIKE ?
                OR kat.summary LIKE ?
                OR kat.body_markdown LIKE ?
                $ocrClause
            )";
            $keyword = '%' . trim($filters['q']) . '%';
            if ($ocr) $params[] = $keyword;
            $params[] = $keyword;
            $params[] = $keyword;
            $params[] = $keyword;
            $params[] = $keyword;
            $params[] = $keyword;
            $params[] = $keyword;
            $params[] = $keyword;
        }

        if (!empty($filters['asset_type']) && in_array($filters['asset_type'], $this->allowedTypes, true)) {
            $conditions[] = "a.asset_type = ?";
            $params[] = $filters['asset_type'];
        }

        if (!empty($filters['status']) && in_array($filters['status'], $this->allowedStatuses, true)) {
            $conditions[] = "a.status = ?";
            $params[] = $filters['status'];
        }

        if (!empty($filters['department_id'])) {
            $conditions[] = "a.department_id = ?";
            $params[] = intval($filters['department_id']);
        }

        $sql = "
            SELECT a.*, d.name AS department_name, t.name AS task_name,
                   COALESCE(NULLIF(TRIM(c.full_name), ''), c.username) AS creator_name,
                   COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS updated_by_name,
                   (
                       SELECT COUNT(*)
                       FROM knowledge_asset_access_users kau
                       WHERE kau.asset_id = a.id
                   ) AS access_user_count,
                   (
                       SELECT COUNT(*)
                       FROM knowledge_asset_access_departments kad
                       WHERE kad.asset_id = a.id
                   ) AS access_department_count,
                   (
                       SELECT COUNT(*)
                       FROM knowledge_asset_attachments katt
                       WHERE katt.asset_id = a.id
                   ) AS attachment_count,
                   (
                       SELECT GROUP_CONCAT(
                           LOWER(
                               CASE
                                   WHEN LOCATE('.', katt.file_name) > 0 THEN SUBSTRING_INDEX(katt.file_name, '.', -1)
                                   ELSE ''
                               END
                           )
                           ORDER BY katt.created_at DESC SEPARATOR ','
                       )
                       FROM knowledge_asset_attachments katt
                       WHERE katt.asset_id = a.id
                   ) AS attachment_extensions,
                   (
                       SELECT GROUP_CONCAT(
                           LOWER(COALESCE(NULLIF(TRIM(katt.mime_type), ''), ''))
                           ORDER BY katt.created_at DESC SEPARATOR ','
                       )
                       FROM knowledge_asset_attachments katt
                       WHERE katt.asset_id = a.id
                   ) AS attachment_mime_types
            FROM knowledge_assets a
            LEFT JOIN departments d ON d.id = a.department_id
            LEFT JOIN task_types t ON t.id = a.task_type_id
            LEFT JOIN users c ON c.id = a.created_by
            LEFT JOIN users u ON u.id = a.updated_by
            LEFT JOIN knowledge_asset_translations kat
                ON kat.asset_id = a.id
               AND kat.language_code = ?
        ";

        if (!empty($conditions)) {
            $sql .= " WHERE " . implode(" AND ", $conditions);
        }

        $sql .= " ORDER BY a.updated_at DESC LIMIT 500";

        $assets = $this->db->fetchAll($sql, $params) ?: [];
        return $this->applyTranslations($assets, $targetLanguage);
    }

    public function countAccessibleByTaskTypeIds(array $taskTypeIds, $userId)
    {
        $normalizedIds = array_values(array_unique(array_filter(array_map('intval', $taskTypeIds), function ($id) {
            return $id > 0;
        })));
        if (empty($normalizedIds)) {
            return [];
        }

        $user = $this->getUser($userId);
        $conditions = [];
        $params = [];

        if ($user && ($user['role'] ?? '') === 'admin') {
            // admin sees all
        } elseif ($user) {
            $departmentIds = $this->getUserDepartmentIds($user);
            if (empty($departmentIds)) {
                $departmentIds = [0];
            }
            $departmentPlaceholders = implode(',', array_fill(0, count($departmentIds), '?'));
            $editorDepartmentSql = "a.department_id IS NOT NULL AND a.department_id IN ({$departmentPlaceholders})";
            $viewerDepartmentSql = "a.visibility = 'department' AND a.department_id IS NOT NULL AND a.department_id IN ({$departmentPlaceholders})";
            $selectedDepartmentSql = "a.visibility = 'selected_departments' AND EXISTS (
                            SELECT 1
                            FROM knowledge_asset_access_departments kad
                            WHERE kad.asset_id = a.id
                              AND kad.department_id IN ({$departmentPlaceholders})
                        )";
            $conditions[] = "(
                a.created_by = ?
                OR (? = 'editor' AND {$editorDepartmentSql})
                OR (
                    a.status = 'published'
                    AND (
                        a.visibility = 'company'
                        OR ({$viewerDepartmentSql})
                        OR (a.visibility = 'selected_users' AND EXISTS (
                            SELECT 1
                            FROM knowledge_asset_access_users kau
                            WHERE kau.asset_id = a.id
                              AND kau.user_id = ?
                        ))
                        OR ({$selectedDepartmentSql})
                    )
                )
            )";
            $params[] = intval($userId);
            $params[] = $user['role'] ?? '';
            foreach ($departmentIds as $departmentId) {
                $params[] = $departmentId;
            }
            foreach ($departmentIds as $departmentId) {
                $params[] = $departmentId;
            }
            $params[] = intval($userId);
            foreach ($departmentIds as $departmentId) {
                $params[] = $departmentId;
            }
        } else {
            $conditions[] = "(a.status = 'published' AND a.visibility = 'company')";
        }

        $placeholders = implode(',', array_fill(0, count($normalizedIds), '?'));
        $conditions[] = "a.task_type_id IN ({$placeholders})";
        $params = array_merge($params, $normalizedIds);

        $sql = "
            SELECT a.task_type_id, COUNT(*) AS total
            FROM knowledge_assets a
        ";
        if (!empty($conditions)) {
            $sql .= " WHERE " . implode(" AND ", $conditions);
        }
        $sql .= " GROUP BY a.task_type_id";

        $rows = $this->db->fetchAll($sql, $params) ?: [];
        $counts = [];
        foreach ($rows as $row) {
            $counts[intval($row['task_type_id'] ?? 0)] = intval($row['total'] ?? 0);
        }

        return $counts;
    }

    public function getAccessibleAssetsByTaskTypeIds(array $taskTypeIds, $userId, $languageCode = null, array $options = [])
    {
        $normalizedIds = array_values(array_unique(array_filter(array_map('intval', $taskTypeIds), function ($id) {
            return $id > 0;
        })));
        if (empty($normalizedIds)) {
            return [];
        }

        $user = $this->getUser($userId);
        $conditions = [];
        $targetLanguage = $this->normalizeLanguageCode($languageCode ?: '');
        $params = [$targetLanguage];

        if ($user && ($user['role'] ?? '') === 'admin') {
            // admin sees all
        } elseif ($user) {
            $departmentIds = $this->getUserDepartmentIds($user);
            if (empty($departmentIds)) {
                $departmentIds = [0];
            }
            $departmentPlaceholders = implode(',', array_fill(0, count($departmentIds), '?'));
            $editorDepartmentSql = "a.department_id IS NOT NULL AND a.department_id IN ({$departmentPlaceholders})";
            $viewerDepartmentSql = "a.visibility = 'department' AND a.department_id IS NOT NULL AND a.department_id IN ({$departmentPlaceholders})";
            $selectedDepartmentSql = "a.visibility = 'selected_departments' AND EXISTS (
                            SELECT 1
                            FROM knowledge_asset_access_departments kad
                            WHERE kad.asset_id = a.id
                              AND kad.department_id IN ({$departmentPlaceholders})
                        )";
            $conditions[] = "(
                a.created_by = ?
                OR (? = 'editor' AND {$editorDepartmentSql})
                OR (
                    a.status = 'published'
                    AND (
                        a.visibility = 'company'
                        OR ({$viewerDepartmentSql})
                        OR (a.visibility = 'selected_users' AND EXISTS (
                            SELECT 1
                            FROM knowledge_asset_access_users kau
                            WHERE kau.asset_id = a.id
                              AND kau.user_id = ?
                        ))
                        OR ({$selectedDepartmentSql})
                    )
                )
            )";
            $params[] = intval($userId);
            $params[] = $user['role'] ?? '';
            foreach ($departmentIds as $departmentId) {
                $params[] = $departmentId;
            }
            foreach ($departmentIds as $departmentId) {
                $params[] = $departmentId;
            }
            $params[] = intval($userId);
            foreach ($departmentIds as $departmentId) {
                $params[] = $departmentId;
            }
        } else {
            $conditions[] = "(a.status = 'published' AND a.visibility = 'company')";
        }

        $placeholders = implode(',', array_fill(0, count($normalizedIds), '?'));
        $conditions[] = "a.task_type_id IN ({$placeholders})";
        $params = array_merge($params, $normalizedIds);
        $limit = max(1, min(300, intval($options['limit'] ?? 120)));

        $sql = "
            SELECT a.*, d.name AS department_name, t.name AS task_name,
                   COALESCE(NULLIF(TRIM(c.full_name), ''), c.username) AS creator_name,
                   COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS updated_by_name,
                   (
                       SELECT COUNT(*)
                       FROM knowledge_asset_access_users kau
                       WHERE kau.asset_id = a.id
                   ) AS access_user_count,
                   (
                       SELECT COUNT(*)
                       FROM knowledge_asset_access_departments kad
                       WHERE kad.asset_id = a.id
                   ) AS access_department_count,
                   (
                       SELECT COUNT(*)
                       FROM knowledge_asset_attachments katt
                       WHERE katt.asset_id = a.id
                   ) AS attachment_count,
                   (
                       SELECT GROUP_CONCAT(
                           LOWER(
                               CASE
                                   WHEN LOCATE('.', katt.file_name) > 0 THEN SUBSTRING_INDEX(katt.file_name, '.', -1)
                                   ELSE ''
                               END
                           )
                           ORDER BY katt.created_at DESC SEPARATOR ','
                       )
                       FROM knowledge_asset_attachments katt
                       WHERE katt.asset_id = a.id
                   ) AS attachment_extensions,
                   (
                       SELECT GROUP_CONCAT(
                           LOWER(COALESCE(NULLIF(TRIM(katt.mime_type), ''), ''))
                           ORDER BY katt.created_at DESC SEPARATOR ','
                       )
                       FROM knowledge_asset_attachments katt
                       WHERE katt.asset_id = a.id
                   ) AS attachment_mime_types
            FROM knowledge_assets a
            LEFT JOIN departments d ON d.id = a.department_id
            LEFT JOIN task_types t ON t.id = a.task_type_id
            LEFT JOIN users c ON c.id = a.created_by
            LEFT JOIN users u ON u.id = a.updated_by
            LEFT JOIN knowledge_asset_translations kat
                ON kat.asset_id = a.id
               AND kat.language_code = ?
        ";
        if (!empty($conditions)) {
            $sql .= " WHERE " . implode(" AND ", $conditions);
        }
        $sql .= " ORDER BY a.updated_at DESC, a.id DESC LIMIT {$limit}";

        $assets = $this->db->fetchAll($sql, $params) ?: [];
        return $this->applyTranslations($assets, $targetLanguage);
    }

    public function getAsset($assetId, $userId, $languageCode = null)
    {
        $asset = $this->db->fetchRow("
            SELECT a.*, d.name AS department_name, t.name AS task_name,
                   COALESCE(NULLIF(TRIM(c.full_name), ''), c.username) AS creator_name,
                   COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS updated_by_name
            FROM knowledge_assets a
            LEFT JOIN departments d ON d.id = a.department_id
            LEFT JOIN task_types t ON t.id = a.task_type_id
            LEFT JOIN users c ON c.id = a.created_by
            LEFT JOIN users u ON u.id = a.updated_by
            WHERE a.id = ?
        ", [intval($assetId)]);

        if (!$asset) {
            throw new Exception('knowledge資産が見つかりません。');
        }

        if (!$this->canViewAsset($userId, $asset)) {
            throw new Exception('このknowledge資産をViewするauthorityがありません。');
        }

        $asset['attachments'] = $this->hydrateAttachmentsForResponse($this->db->fetchAll(
            "SELECT * FROM knowledge_asset_attachments WHERE asset_id = ? ORDER BY created_at DESC",
            [intval($assetId)]
        ) ?: []);

        $asset['versions'] = $this->db->fetchAll("
            SELECT v.id, v.asset_id, v.version_no, v.change_note, v.changed_by, v.created_at,
                   COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS changed_by_name
            FROM knowledge_asset_versions v
            LEFT JOIN users u ON u.id = v.changed_by
            WHERE v.asset_id = ?
            ORDER BY v.version_no DESC
            LIMIT 30
        ", [intval($assetId)]) ?: [];

        $asset['access_user_ids'] = $this->getAccessUserIds($assetId);
        $asset['access_users'] = $this->getAccessUsers($assetId);
        $asset['access_user_count'] = count($asset['access_user_ids']);
        $asset['access_department_ids'] = $this->getAccessDepartmentIds($assetId);
        $asset['access_departments'] = $this->getAccessDepartments($assetId);
        $asset['access_department_count'] = count($asset['access_department_ids']);
        $asset['translations'] = $this->getTranslationRows($assetId);
        $asset['available_languages'] = $this->buildAvailableLanguages(
            $assetId,
            $asset['default_language'] ?? 'ja'
        );

        $translated = $this->applyTranslations([$asset], $languageCode);
        return $translated[0];
    }

    public function createAsset($data, $userId)
    {
        $user = $this->getUser($userId);
        if (!$user || ($user['role'] ?? '') === 'viewer') {
            throw new Exception('knowledge資産を作成するauthorityがありません。');
        }

        $title = trim($data['title'] ?? '');
        if ($title === '') {
            throw new Exception('Titleは必須です。');
        }

        $contentLanguage = $this->normalizeLanguageCode($data['content_language_code'] ?? 'ja');
        $defaultLanguage = $this->normalizeLanguageCode($data['default_language'] ?? $contentLanguage);
        $visibility = $this->normalizeVisibility($data['visibility'] ?? 'department');
        $departmentId = $this->normalizeDepartmentId($data['department_id'] ?? null, $user, true);

        if ($contentLanguage !== $defaultLanguage) {
            throw new Exception('New時のDefault languageは現在入力しているlanguageと同じにしてください。別languageは作成後に追加してください。');
        }

        if ($visibility === 'department' && !$departmentId) {
            throw new Exception('Department内公開を選ぶ場合はDepartmentを設定してください。');
        }

        if (!empty($data['task_type_id'])) {
            $taskType = $this->db->fetchRow("SELECT id FROM task_types WHERE id = ?", [intval($data['task_type_id'])]);
            if (!$taskType) {
                throw new Exception('指定されたTask typeが存在しません。');
            }
        }

        $accessUserIds = $this->normalizeTargetUserIds($data['access_user_ids'] ?? [], $user, $departmentId);
        if ($visibility === 'selected_users' && empty($accessUserIds)) {
            throw new Exception('特定ユーザー公開を選ぶ場合は公開subjectユーザーを指定してください。');
        }
        $accessDepartmentIds = $this->normalizeTargetDepartmentIds($data['access_department_ids'] ?? []);
        if ($visibility === 'selected_departments' && empty($accessDepartmentIds)) {
            throw new Exception('特定組織公開を選ぶ場合は公開subject組織を指定してください。');
        }

        $payload = [
            'title' => $title,
            'asset_type' => $this->normalizeType($data['asset_type'] ?? 'document'),
            'summary' => isset($data['summary']) ? trim((string)$data['summary']) : null,
            'body_markdown' => $data['body_markdown'] ?? null,
            'department_id' => $departmentId,
            'task_type_id' => !empty($data['task_type_id']) ? intval($data['task_type_id']) : null,
            'linked_project_id' => !empty($data['linked_project_id']) ? intval($data['linked_project_id']) : null,
            'status' => $this->normalizeStatus($data['status'] ?? 'draft'),
            'visibility' => $visibility,
            'default_language' => $defaultLanguage,
            'tags' => isset($data['tags']) ? trim((string)$data['tags']) : '',
            'created_by' => intval($userId),
            'updated_by' => intval($userId)
        ];

        $this->db->beginTransaction();
        try {
            $assetId = $this->db->insert('knowledge_assets', $payload);
            if (!$assetId) {
                throw new Exception('knowledge資産の作成に失敗しました。');
            }

            if ($contentLanguage !== $defaultLanguage) {
                $this->upsertTranslation($assetId, $contentLanguage, [
                    'title' => $title,
                    'summary' => $payload['summary'],
                    'body_markdown' => $payload['body_markdown']
                ], $userId);
            }

            $this->syncAccessUsers($assetId, $visibility, $accessUserIds, $userId);
            $this->syncAccessDepartments($assetId, $visibility, $accessDepartmentIds, $userId);
            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollback();
            throw $e;
        }

        return $this->getAsset($assetId, $userId, $contentLanguage);
    }

    public function updateAsset($assetId, $data, $userId)
    {
        $asset = $this->getAssetRow($assetId);
        $user = $this->getUser($userId);
        if (!$this->canManageAssetForUser($userId, $user, $asset)) {
            throw new Exception('このknowledge資産をupdateするauthorityがありません。');
        }

        $defaultLanguage = $this->normalizeLanguageCode($asset['default_language'] ?? 'ja');
        $contentLanguage = $this->normalizeLanguageCode($data['content_language_code'] ?? $defaultLanguage, $defaultLanguage);
        $payload = [];
        if (array_key_exists('title', $data)) {
            $title = trim((string)$data['title']);
            if ($title === '') {
                throw new Exception('Titleは必須です。');
            }
            $payload['title'] = $title;
        }
        if (array_key_exists('asset_type', $data)) {
            $payload['asset_type'] = $this->normalizeType($data['asset_type']);
        }
        if (array_key_exists('summary', $data)) {
            $payload['summary'] = trim((string)$data['summary']);
        }
        if (array_key_exists('body_markdown', $data)) {
            $payload['body_markdown'] = $data['body_markdown'];
        }
        if (array_key_exists('department_id', $data)) {
            $payload['department_id'] = $this->normalizeDepartmentId($data['department_id'], $user, false);
        } else {
            $payload['department_id'] = $asset['department_id'] !== null && $asset['department_id'] !== '' ? intval($asset['department_id']) : null;
        }
        if (array_key_exists('task_type_id', $data)) {
            $payload['task_type_id'] = $data['task_type_id'] !== null && $data['task_type_id'] !== '' ? intval($data['task_type_id']) : null;
        }
        if (array_key_exists('linked_project_id', $data)) {
            $payload['linked_project_id'] = $data['linked_project_id'] !== null && $data['linked_project_id'] !== '' ? intval($data['linked_project_id']) : null;
        }
        if (array_key_exists('status', $data)) {
            $payload['status'] = $this->normalizeStatus($data['status']);
        }
        if (array_key_exists('visibility', $data)) {
            $payload['visibility'] = $this->normalizeVisibility($data['visibility']);
        } else {
            $payload['visibility'] = $this->normalizeVisibility($asset['visibility'] ?? 'department');
        }
        if (array_key_exists('tags', $data)) {
            $payload['tags'] = trim((string)$data['tags']);
        }

        if (!empty($payload['task_type_id'])) {
            $taskType = $this->db->fetchRow("SELECT id FROM task_types WHERE id = ?", [intval($payload['task_type_id'])]);
            if (!$taskType) {
                throw new Exception('指定されたTask typeが存在しません。');
            }
        }

        if (($payload['visibility'] ?? 'department') === 'department' && empty($payload['department_id'])) {
            throw new Exception('Department内公開を選ぶ場合はDepartmentを設定してください。');
        }

        $accessUserIds = $this->normalizeTargetUserIds(
            $data['access_user_ids'] ?? $this->getAccessUserIds($assetId),
            $user,
            $payload['department_id'] ?? null
        );
        if (($payload['visibility'] ?? 'department') === 'selected_users' && empty($accessUserIds)) {
            throw new Exception('特定ユーザー公開を選ぶ場合は公開subjectユーザーを指定してください。');
        }
        $accessDepartmentIds = $this->normalizeTargetDepartmentIds(
            $data['access_department_ids'] ?? $this->getAccessDepartmentIds($assetId)
        );
        if (($payload['visibility'] ?? 'department') === 'selected_departments' && empty($accessDepartmentIds)) {
            throw new Exception('特定組織公開を選ぶ場合は公開subject組織を指定してください。');
        }

        $localizedData = [
            'title' => trim(strval($data['title'] ?? $asset['title'] ?? '')),
            'summary' => array_key_exists('summary', $data) ? trim((string)$data['summary']) : ($asset['summary'] ?? null),
            'body_markdown' => array_key_exists('body_markdown', $data) ? $data['body_markdown'] : ($asset['body_markdown'] ?? null)
        ];

        if ($contentLanguage !== $defaultLanguage) {
            unset($payload['title'], $payload['summary'], $payload['body_markdown']);
        }

        if (empty($payload)) {
            if ($contentLanguage === $defaultLanguage) {
                throw new Exception('updateデータがありません。');
            }
        }

        $payload['updated_by'] = intval($userId);
        unset($data['content_language_code']);
        $payload['default_language'] = $defaultLanguage;

        $this->db->beginTransaction();
        try {
            $this->snapshotVersion($assetId, $userId, $data['change_note'] ?? null);
            if (!empty($payload)) {
                $result = $this->db->update('knowledge_assets', $payload, 'id = ?', [intval($assetId)]);
                if (!$result) {
                    throw new Exception('knowledge資産のupdateに失敗しました。');
                }
            }

            if ($contentLanguage !== $defaultLanguage) {
                $this->upsertTranslation($assetId, $contentLanguage, $localizedData, $userId);
            }

            $this->syncAccessUsers($assetId, $payload['visibility'], $accessUserIds, $userId);
            $this->syncAccessDepartments($assetId, $payload['visibility'], $accessDepartmentIds, $userId);
            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollback();
            throw $e;
        }

        return $this->getAsset($assetId, $userId, $contentLanguage);
    }

    public function deleteAsset($assetId, $userId)
    {
        $asset = $this->getAssetRow($assetId);
        if (!$this->canManageAsset($userId, $asset)) {
            throw new Exception('このknowledge資産をDeleteするauthorityがありません。');
        }

        $attachments = $this->db->fetchAll(
            "SELECT id, file_path FROM knowledge_asset_attachments WHERE asset_id = ?",
            [intval($assetId)]
        ) ?: [];

        $this->db->beginTransaction();
        try {
            $this->db->delete('knowledge_asset_attachments', 'asset_id = ?', [intval($assetId)]);
            $this->db->delete('knowledge_asset_versions', 'asset_id = ?', [intval($assetId)]);
            $this->db->delete('knowledge_asset_access_users', 'asset_id = ?', [intval($assetId)]);
            $this->db->delete('knowledge_asset_access_departments', 'asset_id = ?', [intval($assetId)]);
            $deleted = $this->db->delete('knowledge_assets', 'id = ?', [intval($assetId)]);

            if (!$deleted) {
                throw new Exception('knowledge資産のDeleteに失敗しました。');
            }

            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollback();
            throw $e;
        }

        foreach ($attachments as $attachment) {
            $local = $this->toLocalPath($attachment['file_path']);
            if ($local && file_exists($local)) {
                @unlink($local);
            }
        }

        return ['message' => 'knowledge資産をDeleteしました。'];
    }

    private function snapshotVersion($assetId, $userId, $changeNote = null)
    {
        $asset = $this->db->fetchRow("SELECT * FROM knowledge_assets WHERE id = ?", [intval($assetId)]);
        if (!$asset) {
            return;
        }

        $asset['attachments'] = $this->db->fetchAll(
            "SELECT id, file_name, file_path, mime_type, file_size, created_at FROM knowledge_asset_attachments WHERE asset_id = ? ORDER BY id ASC",
            [intval($assetId)]
        ) ?: [];
        $asset['access_user_ids'] = $this->getAccessUserIds($assetId);
        $asset['access_users'] = $this->getAccessUsers($assetId);

        $lastVersion = $this->db->fetchRow(
            "SELECT COALESCE(MAX(version_no), 0) AS max_version FROM knowledge_asset_versions WHERE asset_id = ?",
            [intval($assetId)]
        );
        $nextVersionNo = intval($lastVersion['max_version'] ?? 0) + 1;

        $this->db->insert('knowledge_asset_versions', [
            'asset_id' => intval($assetId),
            'version_no' => $nextVersionNo,
            'snapshot_json' => json_encode($asset, JSON_UNESCAPED_UNICODE),
            'change_note' => $changeNote ? trim((string)$changeNote) : null,
            'changed_by' => intval($userId)
        ]);
    }

    public function uploadAttachment($file, $assetId, $userId)
    {
        $asset = $this->getAssetRow($assetId);
        if (!$this->canManageAsset($userId, $asset)) {
            throw new Exception('このknowledge資産に添付するauthorityがありません。');
        }

        if (!isset($file['error']) || intval($file['error']) !== 0) {
            throw new Exception('AttachmentsのFailed to upload。');
        }

        $maxSize = defined('MAX_FILE_SIZE') ? intval(MAX_FILE_SIZE) : 100 * 1024 * 1024;
        if (intval($file['size']) > $maxSize) {
            throw new Exception('Attachmentsサイズがlargeきすぎます。');
        }

        $originalName = $file['name'] ?? 'attachment';
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $allowedExtensions = ['pdf','txt','csv','md','docx','xlsx','pptx','jpg','jpeg','png','webp','mp4','webm'];
        if (!in_array($extension, $allowedExtensions, true)) {
            throw new Exception('このファイル形式は添付できません。');
        }

        $newFileName = 'asset_' . bin2hex(random_bytes(20)) . ($extension ? '.' . $extension : '');
        $storage = $this->resolveAttachmentStorage(intval($assetId), $newFileName);
        $targetPath = $storage['target_path'];
        if (!$this->moveIncomingFile(strval($file['tmp_name'] ?? ''), $targetPath)) {
            error_log('Knowledge attachment save failed: target=' . $targetPath . ' tmp=' . strval($file['tmp_name'] ?? ''));
            throw new Exception('AttachmentsのSaveに失敗しました。');
        }

        $attachmentId = $this->db->insert('knowledge_asset_attachments', [
            'asset_id' => intval($assetId),
            'file_name' => $originalName,
            'file_path' => $storage['stored_path'],
            'mime_type' => $file['type'] ?? null,
            'file_size' => intval($file['size']),
            'uploaded_by' => intval($userId)
        ]);

        if ($attachmentId && defined('OCR_CLI_COMMAND') && OCR_CLI_COMMAND !== ''
            && in_array($extension, ['png','jpg','jpeg','webp'], true)
            && in_array(mime_content_type($targetPath), ['image/png','image/jpeg','image/webp'], true)) {
            try {
                (new KnowledgeSearch($this->db))->extractAndStoreAttachmentText($attachmentId);
            } catch (Throwable $error) {
                error_log('OCR failed for attachment ' . (int)$attachmentId);
            }
        }
        $attachment = $this->db->fetchRow("SELECT * FROM knowledge_asset_attachments WHERE id = ?", [$attachmentId]);
        return $attachment ? $this->hydrateAttachmentForResponse($attachment) : null;
    }

    public function getAttachmentsByAsset($assetId, $userId)
    {
        $asset = $this->getAssetRow($assetId);
        if (!$this->canViewAsset($userId, $asset)) {
            throw new Exception('この添付一覧をViewするauthorityがありません。');
        }

        return $this->hydrateAttachmentsForResponse($this->db->fetchAll(
            "SELECT * FROM knowledge_asset_attachments WHERE asset_id = ? ORDER BY created_at DESC",
            [intval($assetId)]
        ) ?: []);
    }

    public function downloadAttachment($attachmentId, $userId): void
    {
        $attachment = $this->db->fetchRow("
            SELECT att.*, a.id AS asset_id, a.created_by, a.department_id, a.status, a.visibility
            FROM knowledge_asset_attachments att
            JOIN knowledge_assets a ON a.id = att.asset_id
            WHERE att.id = ?
        ", [intval($attachmentId)]);

        if (!$attachment) {
            throw new Exception('Attachmentsが見つかりません。');
        }

        if (!$this->canViewAsset($userId, $attachment)) {
            throw new Exception('このAttachmentsをViewするauthorityがありません。');
        }

        $localPath = $this->toLocalPath($attachment['file_path'] ?? null);
        if (!$localPath || !file_exists($localPath)) {
            throw new Exception('Attachmentsが見つかりません。');
        }

        while (ob_get_level() > 0) {
            @ob_end_clean();
        }

        header_remove('Content-Type');
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . strval(filesize($localPath) ?: 0));
        header('X-Content-Type-Options: nosniff');
        header(
            'Content-Disposition: attachment; filename*=UTF-8\'\'' . rawurlencode(strval($attachment['file_name'] ?? basename($localPath)))
        );

        readfile($localPath);
        exit;
    }

    public function deleteAttachment($attachmentId, $userId)
    {
        $attachment = $this->db->fetchRow("
            SELECT att.*, a.created_by, a.department_id
            FROM knowledge_asset_attachments att
            JOIN knowledge_assets a ON a.id = att.asset_id
            WHERE att.id = ?
        ", [intval($attachmentId)]);

        if (!$attachment) {
            throw new Exception('Attachmentsが見つかりません。');
        }

        if (!$this->canManageAsset($userId, $attachment)) {
            throw new Exception('このAttachmentsをDeleteするauthorityがありません。');
        }

        $local = $this->toLocalPath($attachment['file_path']);
        $deleted = $this->db->delete('knowledge_asset_attachments', 'id = ?', [intval($attachmentId)]);
        if (!$deleted) {
            throw new Exception('AttachmentsのDeleteに失敗しました。');
        }

        if ($local && file_exists($local)) {
            @unlink($local);
        }

        return ['message' => 'AttachmentsをDeleteしました。'];
    }

    private function toLocalPath($storedPath)
    {
        if (!$storedPath) {
            return null;
        }

        if (strpos($storedPath, '/') === 0 && strpos($storedPath, '/uploads/') === false && file_exists($storedPath)) {
            return $storedPath;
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
}
