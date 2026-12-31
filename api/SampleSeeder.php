<?php
// SampleSeeder.php - サンプル動画/manualの生成

class SampleSeeder
{
    private const LOGIN_BOOTSTRAP_STATE_KEY = 'sample_login_bootstrap_state';
    private const LOGIN_BOOTSTRAP_STATE_PENDING = 'pending';
    private const LOGIN_BOOTSTRAP_STATE_COMPLETED = 'completed';

    private $db;

    public function __construct($db)
    {
        $this->db = $db;
        $this->ensureSchema();
    }

    private function ensureSchema()
    {
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS default_language VARCHAR(16) NOT NULL DEFAULT 'ja' AFTER visibility");
        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_steps (
                id INT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                step_time FLOAT NOT NULL DEFAULT 0,
                step_text TEXT NOT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                created_by INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )
        ");
        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_subtitles (
                id INT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                language_code VARCHAR(10) NOT NULL DEFAULT 'ja',
                start_time FLOAT NOT NULL,
                end_time FLOAT NOT NULL,
                subtitle_text TEXT NOT NULL,
                source_type ENUM('manual', 'auto_stub') DEFAULT 'manual',
                created_by INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )
        ");
        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_quizzes (
                id INT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                question TEXT NOT NULL,
                choice_a VARCHAR(255) NOT NULL,
                choice_b VARCHAR(255) NOT NULL,
                choice_c VARCHAR(255) DEFAULT NULL,
                choice_d VARCHAR(255) DEFAULT NULL,
                correct_choice ENUM('A', 'B', 'C', 'D') NOT NULL,
                explanation TEXT,
                sort_order INT DEFAULT 0,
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

    public function createSampleManual($userId)
    {
        $result = $this->ensureStarterSampleManual($userId);
        return [
            'project_id' => intval($result['project_id']),
            'message' => $result['created'] ? 'サンプルmanualを作成しました。' : 'サンプルmanualをupdateしました。'
        ];
    }

    public function ensureLoginBootstrap($userId)
    {
        $userId = intval($userId);
        if ($userId <= 0) {
            return [
                'initialized' => false,
                'skipped' => true,
                'reason' => 'invalid_user'
            ];
        }

        $bootstrapState = $this->getLoginBootstrapState();
        if ($bootstrapState !== self::LOGIN_BOOTSTRAP_STATE_PENDING) {
            return [
                'initialized' => false,
                'skipped' => true,
                'reason' => $bootstrapState === self::LOGIN_BOOTSTRAP_STATE_COMPLETED
                    ? 'already_completed'
                    : 'not_enabled'
            ];
        }

        $result = $this->runLoginBootstrapSeed($userId);
        $result['skipped'] = false;
        $this->setLoginBootstrapState(self::LOGIN_BOOTSTRAP_STATE_COMPLETED, $userId);
        return $result;
    }

    protected function runLoginBootstrapSeed($userId)
    {
        $helpResult = $this->ensureInitialHelpPack($userId);
        $templateResult = $this->ensureStarterTemplates($userId);
        $sampleResult = $this->ensureStarterSampleManual($userId);

        $initialized = !empty($helpResult['initialized'])
            || intval($templateResult['created_count'] ?? 0) > 0
            || !empty($sampleResult['created']);

        return [
            'initialized' => $initialized,
            'help_pack' => $helpResult,
            'starter_templates' => [
                'created_count' => intval($templateResult['created_count'] ?? 0),
                'template_project_ids' => array_map('intval', $templateResult['template_project_ids'] ?? [])
            ],
            'sample_manual' => [
                'created' => !empty($sampleResult['created']),
                'project_id' => intval($sampleResult['project_id'] ?? 0)
            ]
        ];
    }

    private function getLoginBootstrapState()
    {
        $this->ensureSystemSettingsSchema();

        $row = $this->db->fetchRow(
            "SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1",
            [self::LOGIN_BOOTSTRAP_STATE_KEY]
        );

        return $row ? trim(strval($row['setting_value'] ?? '')) : '';
    }

    private function setLoginBootstrapState($state, $updatedBy = null)
    {
        $this->ensureSystemSettingsSchema();

        $this->db->query("
            INSERT INTO system_settings (setting_key, setting_value, updated_by)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE
                setting_value = VALUES(setting_value),
                updated_by = VALUES(updated_by),
                updated_at = CURRENT_TIMESTAMP
        ", [
            self::LOGIN_BOOTSTRAP_STATE_KEY,
            strval($state),
            $updatedBy === null ? null : intval($updatedBy)
        ]);
    }

    private function ensureSystemSettingsSchema()
    {
        if (!class_exists('SystemSettings')) {
            require_once __DIR__ . '/SystemSettings.php';
        }

        new SystemSettings($this->db);
    }

    private function ensureStarterTemplates($userId)
    {
        $createdCount = 0;
        $templateProjectIds = [];

        foreach ($this->getStarterTemplateDefinitions() as $index => $definition) {
            $departmentId = $this->findOrCreateDepartment($definition['department_name']);
            $taskTypeId = $this->findOrCreateTaskType($departmentId, $definition['task_type_name']);

            $project = $this->ensureProjectByTitle([
                'title' => $definition['title'],
                'description' => $definition['description'],
                'detailed_description' => $definition['detailed_description'],
                'department_id' => $departmentId,
                'task_type_id' => $taskTypeId,
                'status' => 'published',
                'tags' => $definition['tags'],
                'is_template' => 1,
                'template_category' => $definition['template_category'],
                'created_by' => intval($userId)
            ]);

            if ($project['created']) {
                $createdCount++;
            }

            $templateProjectIds[] = intval($project['id']);

            if ($project['created'] || !$this->projectHasGuideContent($project['id'])) {
                $this->replaceProjectGuideContent($project['id'], $definition['operations'], intval($userId));
            }

            $translation = $this->getStarterTemplateTranslation($definition['title']);
            if ($translation) {
                $this->upsertProjectTranslation($project['id'], 'en', [
                    'title' => $translation['title'],
                    'description' => $translation['description'],
                    'detailed_description' => $translation['detailed_description']
                ], intval($userId));
                $this->replaceProjectSubtitlesForLanguage($project['id'], $translation['operations'], intval($userId), 'en');
            }

            $imagePath = $this->resolveStarterImagePath($index);
            $imageName = $imagePath ? basename($imagePath) : null;
            if ($imagePath && ($project['created'] || !$this->projectHasMediaFile($project['id'], $imageName))) {
                $this->upsertProjectStaticMedia(
                    $project['id'],
                    $imageName,
                    $this->toWebPath($imagePath),
                    'image',
                    0,
                    10,
                    intval($userId)
                );
            }
        }

        return [
            'created_count' => $createdCount,
            'template_project_ids' => $templateProjectIds
        ];
    }

    private function ensureStarterSampleManual($userId)
    {
        $departmentId = $this->findOrCreateDepartment('製造部');
        $taskTypeId = $this->findOrCreateTaskType($departmentId, '設備立上げ');

        $project = $this->ensureProjectByTitle([
            'title' => 'サンプル: 設備立上げmanual',
            'description' => '初めての操作でも分かるサンプルmanualです。',
            'detailed_description' => "## 目的\n設備立上げの流れを学習するためのサンプルです。\n\n## 学習ポイント\n- 安全confirmation\n- 電源投入\n- 異常音チェック",
            'department_id' => $departmentId,
            'task_type_id' => $taskTypeId,
            'status' => 'published',
            'tags' => 'サンプル, 初心者, 立上げ',
            'is_template' => 0,
            'template_category' => null,
            'created_by' => intval($userId)
        ]);

        $videoPath = $this->findSampleVideoPath();
        if ($videoPath && ($project['created'] || !$this->projectHasMediaFile($project['id'], 'sample_video.mp4'))) {
            $this->upsertProjectStaticMedia(
                $project['id'],
                'sample_video.mp4',
                $videoPath,
                'video',
                0,
                12,
                intval($userId)
            );
        }

        $sampleImage1 = dirname(__DIR__) . '/samples/sample_step_1.svg';
        if (file_exists($sampleImage1) && ($project['created'] || !$this->projectHasMediaFile($project['id'], 'sample_step_1.svg'))) {
            $this->upsertProjectStaticMedia(
                $project['id'],
                'sample_step_1.svg',
                $this->toWebPath($sampleImage1),
                'image',
                0,
                10,
                intval($userId)
            );
        }

        $sampleImage2 = dirname(__DIR__) . '/samples/sample_step_2.svg';
        if (file_exists($sampleImage2) && ($project['created'] || !$this->projectHasMediaFile($project['id'], 'sample_step_2.svg'))) {
            $this->upsertProjectStaticMedia(
                $project['id'],
                'sample_step_2.svg',
                $this->toWebPath($sampleImage2),
                'image',
                0,
                10,
                intval($userId)
            );
        }

        if ($project['created'] || !$this->projectHasGuideContent($project['id'])) {
            $this->replaceProjectGuideContent($project['id'], [
                '保護具を着用する',
                '主電源をONにする',
                '異常音がないかconfirmationする'
            ], intval($userId));
        }

        $translation = $this->getStarterSampleManualTranslation();
        $this->upsertProjectTranslation($project['id'], 'en', [
            'title' => $translation['title'],
            'description' => $translation['description'],
            'detailed_description' => $translation['detailed_description']
        ], intval($userId));
        $this->replaceProjectSubtitlesForLanguage($project['id'], $translation['operations'], intval($userId), 'en');

        return [
            'created' => !empty($project['created']),
            'project_id' => intval($project['id'])
        ];
    }

    public function ensureInitialHelpPack($userId)
    {
        $definitions = $this->getHelpProjectDefinitions();
        if (empty($definitions)) {
            return ['initialized' => false];
        }

        $titles = array_map(function ($definition) {
            return $definition['title'];
        }, $definitions);

        $placeholders = implode(',', array_fill(0, count($titles), '?'));
        $rows = $this->db->fetchAll(
            "SELECT p.title, d.name AS department_name
             FROM projects p
             LEFT JOIN departments d ON d.id = p.department_id
             WHERE p.title IN ($placeholders)",
            $titles
        ) ?: [];

        if (count($rows) !== count($titles)) {
            $this->createHelpPack($userId);
            return ['initialized' => true, 'reason' => 'missing_projects'];
        }

        foreach ($rows as $row) {
            if (($row['department_name'] ?? '') !== 'Help') {
                $this->createHelpPack($userId);
                return ['initialized' => true, 'reason' => 'department_mismatch'];
            }
        }

        return ['initialized' => false];
    }

    public function createHelpPack($userId)
    {
        if (!class_exists('Department')) {
            require_once __DIR__ . '/Department.php';
        }
        if (!class_exists('KnowledgeAsset')) {
            require_once __DIR__ . '/KnowledgeAsset.php';
        }

        $departmentApi = new Department($this->db);
        $seedResult = $departmentApi->seedDemoHierarchy();
        new KnowledgeAsset($this->db); // テーブル自動作成

        $departmentMap = $this->collectDepartments([
            '工程管理',
            '生産管理',
            '物流',
            '検査',
            'Help',
            '製造部',
            'Assembly',
            'Inspection',
            '加工',
            '検品',
            '仕上げ',
            '準備'
        ]);

        $helpDepartmentId = $departmentMap['Help'] ?? $this->findOrCreateDepartment('Help');
        $departmentMap['Help'] = $helpDepartmentId;
        $helpTaskId = $this->findOrCreateTaskType($helpDepartmentId, 'Help運用');

        $usersResult = $this->ensureSampleUsers($departmentMap);
        $projectsResult = $this->ensureHelpProjects($userId, $helpDepartmentId, $helpTaskId);
        $assetsResult = $this->ensureHelpKnowledgeAssets($projectsResult['projects'], $userId, $helpDepartmentId, $usersResult['users']);

        return [
            'message' => 'Help運用サンプルを作成しました。',
            'department_created_count' => intval($seedResult['created_count'] ?? 0),
            'sample_users_created_count' => intval($usersResult['created_count']),
            'help_projects_created_count' => intval($projectsResult['created_count']),
            'help_assets_created_count' => intval($assetsResult['created_count']),
            'help_project_ids' => array_map(function ($project) {
                return intval($project['id']);
            }, $projectsResult['projects']),
            'sample_users' => array_map(function ($user) {
                return [
                    'username' => $user['username'],
                    'password' => $user['password'],
                    'role' => $user['role'],
                    'department_id' => $user['department_id']
                ];
            }, $usersResult['users'])
        ];
    }

    private function ensureHelpProjects($userId, $departmentId, $taskTypeId)
    {
        $createdCount = 0;
        $projects = [];

        foreach ($this->getHelpProjectDefinitions() as $index => $definition) {
            $duration = max(30, intval(count($definition['operations']) * 6));
            $video = $this->ensureGuideVideoFile($definition['slug'], $duration, 440 + ($index * 40));
            $detail = $this->buildHelpMarkdown($definition['operations']);
            $translation = $this->getHelpProjectTranslation($definition['slug']);
            $translatedOperations = $translation['operations'] ?? $definition['operations'];

            $project = $this->ensureProjectByTitle([
                'title' => $definition['title'],
                'description' => $definition['summary'],
                'detailed_description' => $detail,
                'department_id' => $departmentId,
                'task_type_id' => $taskTypeId,
                'status' => 'published',
                'tags' => $definition['tags'],
                'created_by' => $userId,
                'update_if_exists' => true
            ]);

            if ($project['created']) {
                $createdCount++;
            }

            if ($video) {
                $this->upsertProjectVideoMedia($project['id'], $video, $userId);
            }

            $this->replaceProjectGuideContent($project['id'], $definition['operations'], $userId);
            if ($translation) {
                $this->upsertProjectTranslation($project['id'], 'en', [
                    'title' => $translation['title'],
                    'description' => $translation['summary'],
                    'detailed_description' => $this->buildHelpMarkdown($translatedOperations, 'en')
                ], intval($userId));
                $this->replaceProjectSubtitlesForLanguage($project['id'], $translatedOperations, intval($userId), 'en');
            }

            $projects[] = [
                'id' => intval($project['id']),
                'title' => $definition['title'],
                'translated_title' => $translation['title'] ?? $definition['title'],
                'slug' => $definition['slug']
            ];
        }

        return [
            'created_count' => $createdCount,
            'projects' => $projects
        ];
    }

    private function ensureHelpKnowledgeAssets($projects, $userId, $departmentId, $sampleUsers)
    {
        $createdCount = 0;

        $usersBody = [];
        $usersBodyEn = [];
        foreach ($sampleUsers as $user) {

            $line = $user['username'];
            $usersBody[] = $line;
            $usersBodyEn[] = $line;
        }

        $orgAsset = $this->upsertKnowledgeAssetByTitle([
            'title' => '組織運用Help（サンプル）',
            'asset_type' => 'policy',
            'summary' => '組織階層、ロール別authority、サンプルユーザーでの運用confirmationSteps',
            'body_markdown' => "## 目的\n組織配下での動画manual運用を短時間でconfirmationするためのガイドです。\n\n## 推奨confirmationSteps\n1. administratorでログインしてユーザー/Departmentをconfirmation\n2. editorでログインしてmanualupdateをconfirmation\n3. View者でログインしてView専用authorityをconfirmation\n\n## サンプルユーザー\n" . implode("\n", $usersBody),
            'department_id' => $departmentId,
            'linked_project_id' => null,
            'status' => 'published',
            'visibility' => 'company',
            'tags' => 'Help, 組織, authority, サンプル',
            'created_by' => $userId,
            'updated_by' => $userId
        ]);
        if ($orgAsset['created']) {
            $createdCount++;
        }
        $this->upsertKnowledgeAssetTranslation($orgAsset['id'], 'en', [
            'title' => 'Department operations help (Sample)',
            'summary' => 'Guide to review department hierarchy, role permissions, and sample-user operations.',
            'body_markdown' => "## Purpose
Quick guide for reviewing how video manual operations work across departments.

## Recommended checks
1. Sign in as an admin and review users and departments
2. Sign in as an editor and confirm manual updates
3. Sign in as a viewer and confirm view-only permissions

## Sample users
" . implode("
", $usersBodyEn)
        ], intval($userId));

        foreach ($projects as $project) {
            $asset = $this->upsertKnowledgeAssetByTitle([
                'title' => '操作動画manual: ' . $project['title'],
                'asset_type' => 'video_manual',
                'summary' => 'HelpMenuに沿った操作動画manual',
                'body_markdown' => "この資産は動画manualと連携しています。\n\n- manualID: `" . intval($project['id']) . "`\n- View画面からreproduction・Stepsconfirmationが可能です。",
                'department_id' => $departmentId,
                'linked_project_id' => intval($project['id']),
                'status' => 'published',
                'visibility' => 'company',
                'tags' => 'Help, 動画manual, サンプル',
                'created_by' => $userId,
                'updated_by' => $userId
            ]);
            if ($asset['created']) {
                $createdCount++;
            }
            $this->upsertKnowledgeAssetTranslation($asset['id'], 'en', [
                'title' => 'How-to video manual: ' . ($project['translated_title'] ?? $project['title']),
                'summary' => 'Operation video manual aligned with the help menu',
                'body_markdown' => "This asset is linked to a video manual.

- Manual ID: `" . intval($project['id']) . "`
- You can play it and review the steps from the view screen."
            ], intval($userId));
        }

        return ['created_count' => $createdCount];
    }

    private function upsertProjectTranslation($projectId, $languageCode, array $localizedData, $userId)
    {
        $projectId = intval($projectId);
        if ($projectId <= 0) {
            return;
        }

        $languageCode = substr(trim(str_replace('_', '-', strval($languageCode ?: 'ja'))), 0, 16);
        $title = trim(strval($localizedData['title'] ?? ''));
        if ($title === '') {
            return;
        }

        $payload = [
            'title' => $title,
            'description' => array_key_exists('description', $localizedData) ? $localizedData['description'] : null,
            'detailed_description' => array_key_exists('detailed_description', $localizedData) ? $localizedData['detailed_description'] : null,
            'updated_by' => intval($userId)
        ];

        $existing = $this->db->fetchRow(
            "SELECT id FROM project_content_translations WHERE project_id = ? AND language_code = ?",
            [$projectId, $languageCode]
        );
        if ($existing) {
            $this->db->update('project_content_translations', $payload, 'project_id = ? AND language_code = ?', [$projectId, $languageCode]);
            return;
        }

        $payload['project_id'] = $projectId;
        $payload['language_code'] = $languageCode;
        $payload['created_by'] = intval($userId);
        $this->db->insert('project_content_translations', $payload);
    }

    private function upsertKnowledgeAssetTranslation($assetId, $languageCode, array $localizedData, $userId)
    {
        $assetId = intval($assetId);
        if ($assetId <= 0) {
            return;
        }

        $languageCode = substr(trim(str_replace('_', '-', strval($languageCode ?: 'ja'))), 0, 16);
        $title = trim(strval($localizedData['title'] ?? ''));
        if ($title === '') {
            return;
        }

        $payload = [
            'title' => $title,
            'summary' => array_key_exists('summary', $localizedData) ? $localizedData['summary'] : null,
            'body_markdown' => array_key_exists('body_markdown', $localizedData) ? $localizedData['body_markdown'] : null,
            'updated_by' => intval($userId)
        ];

        $existing = $this->db->fetchRow(
            "SELECT id FROM knowledge_asset_translations WHERE asset_id = ? AND language_code = ?",
            [$assetId, $languageCode]
        );
        if ($existing) {
            $this->db->update('knowledge_asset_translations', $payload, 'asset_id = ? AND language_code = ?', [$assetId, $languageCode]);
            return;
        }

        $payload['asset_id'] = $assetId;
        $payload['language_code'] = $languageCode;
        $payload['created_by'] = intval($userId);
        $this->db->insert('knowledge_asset_translations', $payload);
    }

    private function replaceProjectSubtitlesForLanguage($projectId, $operations, $userId, $languageCode = 'ja')
    {
        $projectId = intval($projectId);
        if ($projectId <= 0) {
            return;
        }

        $languageCode = substr(trim(str_replace('_', '-', strval($languageCode ?: 'ja'))), 0, 16);
        $this->db->delete('project_subtitles', 'project_id = ? AND language_code = ?', [$projectId, $languageCode]);

        $interval = 6.0;
        foreach ($operations as $index => $text) {
            $start = floatval($index) * $interval;
            $this->db->insert('project_subtitles', [
                'project_id' => $projectId,
                'language_code' => $languageCode,
                'start_time' => $start + 0.2,
                'end_time' => $start + 5.5,
                'subtitle_text' => $text,
                'source_type' => 'manual',
                'created_by' => intval($userId)
            ]);
        }
    }

    private function replaceProjectGuideContent($projectId, $operations, $userId)
    {
        $this->db->delete('project_steps', 'project_id = ?', [intval($projectId)]);
        $this->db->delete('project_subtitles', 'project_id = ?', [intval($projectId)]);
        $this->db->delete('project_quizzes', 'project_id = ?', [intval($projectId)]);

        $interval = 6.0;
        foreach ($operations as $index => $text) {
            $start = floatval($index) * $interval;
            $this->db->insert('project_steps', [
                'project_id' => intval($projectId),
                'step_time' => $start,
                'step_text' => $text,
                'sort_order' => $index + 1,
                'created_by' => intval($userId)
            ]);
            $this->db->insert('project_subtitles', [
                'project_id' => intval($projectId),
                'language_code' => 'ja',
                'start_time' => $start + 0.2,
                'end_time' => $start + 5.5,
                'subtitle_text' => $text,
                'source_type' => 'manual',
                'created_by' => intval($userId)
            ]);
        }

        $this->db->insert('project_quizzes', [
            'project_id' => intval($projectId),
            'question' => 'この動画manualで最初にconfirmationすべきことは何ですか？',
            'choice_a' => 'authorityとsubject画面',
            'choice_b' => 'ブラウザのテーマcolor',
            'choice_c' => 'PCの壁紙',
            'choice_d' => '特にconfirmation不要',
            'correct_choice' => 'A',
            'explanation' => 'ロールに応じて使える機能が異なるため、subject画面とauthorityのconfirmationが先です。',
            'sort_order' => 1,
            'created_by' => intval($userId)
        ]);
    }

    private function ensureSampleUsers($departmentMap)
    {
        $definitions = [
            [
                'username' => 'sample_admin',
                'full_name' => 'サンプルadministrator',
                'email' => 'sample_admin@example.local',
                'role' => 'admin',
                'department' => null,
                'password' => bin2hex(random_bytes(24))
            ],
            [
                'username' => 'sample_editor_help',
                'full_name' => 'サンプルeditor（Help）',
                'email' => 'sample_editor_help@example.local',
                'role' => 'editor',
                'department' => 'Help',
                'password' => bin2hex(random_bytes(24))
            ],
            [
                'username' => 'sample_editor_mfg',
                'full_name' => 'サンプルeditor（製造）',
                'email' => 'sample_editor_mfg@example.local',
                'role' => 'editor',
                'department' => '製造部',
                'password' => bin2hex(random_bytes(24))
            ],
            [
                'username' => 'sample_editor_qc',
                'full_name' => 'サンプルeditor（検査）',
                'email' => 'sample_editor_qc@example.local',
                'role' => 'editor',
                'department' => '検査',
                'password' => bin2hex(random_bytes(24))
            ],
            [
                'username' => 'sample_viewer_logistics',
                'full_name' => 'サンプルView者（物流）',
                'email' => 'sample_viewer_logistics@example.local',
                'role' => 'viewer',
                'department' => '物流',
                'password' => bin2hex(random_bytes(24))
            ],
            [
                'username' => 'sample_viewer_assembly',
                'full_name' => 'サンプルView者（Assembly）',
                'email' => 'sample_viewer_assembly@example.local',
                'role' => 'viewer',
                'department' => 'Assembly',
                'password' => bin2hex(random_bytes(24))
            ]
        ];

        $createdCount = 0;
        $users = [];

        foreach ($definitions as $definition) {
            $departmentName = $definition['department'];
            $departmentId = $departmentName && isset($departmentMap[$departmentName]) ? intval($departmentMap[$departmentName]) : null;
            $result = $this->upsertSampleUser(
                $definition['username'],
                $definition['email'],
                $definition['full_name'],
                $definition['role'],
                $departmentId,
                $definition['password']
            );
            if ($result['created']) {
                $createdCount++;
            }
            $users[] = [
                'id' => intval($result['id']),
                'username' => $definition['username'],
                'password' => $definition['password'],
                'role' => $definition['role'],
                'department_id' => $departmentId
            ];
        }

        return [
            'created_count' => $createdCount,
            'users' => $users
        ];
    }

    private function upsertSampleUser($username, $preferredEmail, $fullName, $role, $departmentId, $plainPassword)
    {
        $existing = $this->db->fetchRow("SELECT id, email FROM users WHERE username = ?", [$username]);
        $passwordHash = password_hash($plainPassword, PASSWORD_DEFAULT);

        if ($existing) {
            $email = !empty($existing['email']) ? $existing['email'] : $this->findAvailableEmail($preferredEmail, intval($existing['id']));
            $this->db->update('users', [
                'email' => $email,
                'full_name' => $fullName,
                'role' => $role,
                'department_id' => $departmentId,
                'password' => $passwordHash
            ], 'id = ?', [intval($existing['id'])]);

            return ['id' => intval($existing['id']), 'created' => false];
        }

        $email = $this->findAvailableEmail($preferredEmail);
        $userId = $this->db->insert('users', [
            'username' => $username,
            'email' => $email,
            'full_name' => $fullName,
            'role' => $role,
            'department_id' => $departmentId,
            'password' => $passwordHash
        ]);

        return ['id' => intval($userId), 'created' => true];
    }

    private function findAvailableEmail($baseEmail, $excludeUserId = null)
    {
        $email = $baseEmail;
        $counter = 1;

        while (true) {
            if ($excludeUserId) {
                $row = $this->db->fetchRow("SELECT id FROM users WHERE email = ? AND id != ?", [$email, intval($excludeUserId)]);
            } else {
                $row = $this->db->fetchRow("SELECT id FROM users WHERE email = ?", [$email]);
            }

            if (!$row) {
                return $email;
            }

            $parts = explode('@', $baseEmail);
            $local = $parts[0];
            $domain = isset($parts[1]) ? $parts[1] : 'example.local';
            $email = $local . '+' . $counter . '@' . $domain;
            $counter++;
        }
    }

    private function upsertKnowledgeAssetByTitle($payload)
    {
        if (!array_key_exists('default_language', $payload)) {
            $payload['default_language'] = 'ja';
        }

        $existing = $this->db->fetchRow("SELECT id FROM knowledge_assets WHERE title = ?", [$payload['title']]);
        if ($existing) {
            $updatePayload = $payload;
            unset($updatePayload['created_by']);
            $this->db->update('knowledge_assets', $updatePayload, 'id = ?', [intval($existing['id'])]);
            return ['id' => intval($existing['id']), 'created' => false];
        }

        $assetId = $this->db->insert('knowledge_assets', $payload);
        return ['id' => intval($assetId), 'created' => true];
    }

    private function upsertProjectVideoMedia($projectId, $videoMeta, $userId)
    {
        $existing = $this->db->fetchRow(
            "SELECT id FROM media_files WHERE project_id = ? AND file_name = ?",
            [intval($projectId), $videoMeta['file_name']]
        );

        $payload = [
            'project_id' => intval($projectId),
            'file_name' => $videoMeta['file_name'],
            'file_path' => $videoMeta['file_path'],
            'file_type' => 'video',
            'file_size' => intval($videoMeta['file_size']),
            'duration' => floatval($videoMeta['duration']),
            'created_by' => intval($userId)
        ];

        if ($existing) {
            $this->db->update('media_files', $payload, 'id = ?', [intval($existing['id'])]);
            return intval($existing['id']);
        }

        return intval($this->db->insert('media_files', $payload));
    }

    private function upsertProjectStaticMedia($projectId, $fileName, $filePath, $fileType, $fileSize, $duration, $userId)
    {
        $existing = $this->db->fetchRow(
            "SELECT id FROM media_files WHERE project_id = ? AND file_name = ?",
            [intval($projectId), $fileName]
        );

        $payload = [
            'project_id' => intval($projectId),
            'file_name' => $fileName,
            'file_path' => $filePath,
            'file_type' => $fileType,
            'file_size' => intval($fileSize),
            'duration' => floatval($duration),
            'created_by' => intval($userId)
        ];

        if ($existing) {
            $this->db->update('media_files', $payload, 'id = ?', [intval($existing['id'])]);
            return intval($existing['id']);
        }

        return intval($this->db->insert('media_files', $payload));
    }

    private function ensureProjectByTitle($payload)
    {
        $existing = $this->db->fetchRow("SELECT id FROM projects WHERE title = ?", [$payload['title']]);

        $projectData = [
            'description' => $payload['description'],
            'detailed_description' => $payload['detailed_description'],
            'department_id' => $payload['department_id'],
            'task_type_id' => $payload['task_type_id'],
            'status' => $payload['status'],
            'default_language' => $payload['default_language'] ?? 'ja',
            'tags' => $payload['tags'],
            'is_template' => intval($payload['is_template'] ?? 0),
            'template_category' => $payload['template_category'] ?? null,
            'source_template_id' => $payload['source_template_id'] ?? null
        ];

        if ($existing) {
            if (!empty($payload['update_if_exists'])) {
                $this->db->update('projects', $projectData, 'id = ?', [intval($existing['id'])]);
            }
            return ['id' => intval($existing['id']), 'created' => false];
        }

        $projectData['title'] = $payload['title'];
        $projectData['created_by'] = intval($payload['created_by']);
        $projectId = $this->db->insert('projects', $projectData);
        return ['id' => intval($projectId), 'created' => true];
    }

    private function projectHasGuideContent($projectId)
    {
        $row = $this->db->fetchRow(
            "SELECT COUNT(*) AS step_count FROM project_steps WHERE project_id = ?",
            [intval($projectId)]
        );
        return $row && intval($row['step_count']) > 0;
    }

    private function projectHasMediaFile($projectId, $fileName)
    {
        if (!$fileName) {
            return false;
        }
        $row = $this->db->fetchRow(
            "SELECT id FROM media_files WHERE project_id = ? AND file_name = ? LIMIT 1",
            [intval($projectId), $fileName]
        );
        return (bool)$row;
    }

    private function buildHelpMarkdown($operations, $language = 'ja')
    {
        if ($language === 'en') {
            $lines = [
                "## Video manual overview",
                "This sample video manual helps you learn the main operations in the help menu.",
                "",
                "## Included operations"
            ];
            foreach ($operations as $index => $operation) {
                $lines[] = ($index + 1) . '. ' . $operation;
            }
            $lines[] = "";
            $lines[] = "## Learning points";
            $lines[] = "- Operation limits by role";
            $lines[] = "- When to use the edit screen versus the view screen";
            $lines[] = "- Practical flow for sharing and linking knowledge assets";
            return implode("\n", $lines);
        }

        $lines = [
            "## 動画manualOverview",
            "HelpMenuの主要操作を学習するためのサンプル動画manualです。",
            "",
            "## 収録操作"
        ];
        foreach ($operations as $index => $operation) {
            $lines[] = ($index + 1) . '. ' . $operation;
        }
        $lines[] = "";
        $lines[] = "## 学習ポイント";
        $lines[] = "- ロールごとの操作制限";
        $lines[] = "- Edit画面とView画面の使い分け";
        $lines[] = "- 共有とknowledge連携の実務フロー";

        return implode("\n", $lines);
    }

    private function getStarterSampleManualTranslation()
    {
        return [
            'title' => 'Sample: Equipment setup manual',
            'description' => 'A sample manual that even first-time operators can follow.',
            'detailed_description' => "## Purpose\nThis sample helps operators learn the flow for equipment startup.\n\n## Learning points\n- Safety check\n- Power on\n- Abnormal noise check",
            'operations' => [
                'Put on protective equipment',
                'Turn on the main power',
                'Check for abnormal noise'
            ]
        ];
    }

    private function getStarterTemplateTranslation($title)
    {
        $translations = [
            'テンプレート: 新人教育スタートアップ' => [
                'title' => 'Template: New hire training startup',
                'description' => 'Standard template for initial onboarding.',
                'detailed_description' => "## Purpose\nTemplate for standardizing initial training in a short time.\n\n## How to use\n1. Edit the steps to match the target equipment\n2. Add safety cautions first\n3. Check understanding with a quiz before publishing",
                'operations' => [
                    'Explain the purpose of the task at the beginning',
                    'Turn the pre-work safety check into a checklist',
                    'Show the basic steps with numbers',
                    'Add notes for easy-to-miss points',
                    'Set at least one knowledge-check quiz'
                ]
            ],
            'テンプレート: 日常点検チェック' => [
                'title' => 'Template: Daily inspection checklist',
                'description' => 'Template for sharing daily inspection work.',
                'detailed_description' => "## Purpose\nTemplate for aligning inspection quality.\n\n## How to use\n1. Replace inspection items for each piece of equipment\n2. Update the contact list for abnormal situations\n3. Add the procedure for completion records",
                'operations' => [
                    'Confirm the equipment is stopped before starting the inspection',
                    'Review the acceptance criteria for each measurement point',
                    'Guide the escalation flow when an abnormal value is found',
                    'Record the inspection result',
                    'Register the next inspection schedule'
                ]
            ],
            'テンプレート: トラブル一次対応' => [
                'title' => 'Template: First response for trouble',
                'description' => 'Template for initial response when trouble occurs.',
                'detailed_description' => "## Purpose\nTemplate for reducing variation in the first response.\n\n## How to use\n1. Clearly state the stop conditions for the target equipment\n2. Keep the first-response contact flow up to date\n3. Always document the restart conditions",
                'operations' => [
                    'Secure safety first',
                    'Check the stop conditions and stop the equipment',
                    'Contact the relevant people for the first response',
                    'Record the primary investigation result',
                    'Register a recurrence-prevention task after recovery'
                ]
            ]
        ];

        return $translations[$title] ?? null;
    }

    private function getHelpProjectTranslation($slug)
    {
        $translations = [
            'help_ops_01_basic' => [
                'title' => 'Help Operation Video 01: Basic operations and navigation',
                'summary' => 'Video for learning the basics of sign-in, screen layout, search, and moving through the help tree.',
                'operations' => [
                    'Sign in and confirm the current role',
                    'Open the manual list from the top navigation',
                    'Filter the manual list',
                    'Open Help in a separate tab',
                    'Find an item from the Help sidebar search',
                    'Jump to the target section from the help tree'
                ]
            ],
            'help_ops_02_project' => [
                'title' => 'Help Operation Video 02: Manual creation, editing, and deletion',
                'summary' => 'Operational flow from new creation to updates and administrator deletion.',
                'operations' => [
                    'Create a new manual and save it as a draft',
                    'Set the department and task type',
                    'Enter the detailed description and tags, then switch it to published',
                    'Open the edit screen from the card list',
                    'Delete directly from the list card as an administrator',
                    'Confirm that the list updates immediately after deletion'
                ]
            ],
            'help_ops_03_editor' => [
                'title' => 'Help Operation Video 03: Media editing, subtitles, and quiz',
                'summary' => 'Walk through the main features of the video editing screen.',
                'operations' => [
                    'Upload a video and play the preview',
                    'Add overlay elements such as text and shapes',
                    'Adjust the display range on the timeline',
                    'Enter subtitles manually or generate them automatically',
                    'Add a knowledge-check quiz',
                    'Save the change history and track version differences'
                ]
            ],
            'help_ops_04_share' => [
                'title' => 'Help Operation Video 04: Share, view, and download',
                'summary' => 'Flow for issuing a share link, viewing, using on mobile, and exporting.',
                'operations' => [
                    'Generate a share link',
                    'Copy the link and share it with stakeholders',
                    'Confirm the expiration date',
                    'Check steps, subtitles, and quizzes on the view screen',
                    'Check usability on a smartphone screen',
                    'Run the HTML download'
                ]
            ],
            'help_ops_05_knowledge' => [
                'title' => 'Help Operation Video 05: Knowledge asset management',
                'summary' => 'Flow for searching and updating knowledge assets including paper procedures and business documents.',
                'operations' => [
                    'Run full-text and tag search from the knowledge list',
                    'Create a new knowledge asset',
                    'Update the Markdown body and summary',
                    'Attach a document and run OCR processing',
                    'Switch visibility between department-wide and company-wide',
                    'Link the video manual and the knowledge asset'
                ]
            ],
            'help_ops_06_admin' => [
                'title' => 'Help Operation Video 06: Administrative functions (departments, users, operations)',
                'summary' => 'Overview of department management, user management, and operation management features.',
                'operations' => [
                    'Manage the department hierarchy and task types',
                    'Register users as administrators, editors, or viewers',
                    'Manage scheduled work from the planning board',
                    'Add manual tasks and update their progress',
                    'Review viewing reports and improve operations',
                    'Reference troubleshooting from Help'
                ]
            ]
        ];

        return $translations[$slug] ?? null;
    }

    private function ensureGuideVideoFile($slug, $duration, $frequency)
    {
        $targetDir = dirname(__DIR__) . '/uploads/help_samples';
        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0755, true);
        }

        $targetFile = $targetDir . '/' . $slug . '.mp4';
        if (file_exists($targetFile) && filesize($targetFile) > 1024) {
            return [
                'file_name' => basename($targetFile),
                'file_path' => $this->toWebPath($targetFile),
                'file_size' => filesize($targetFile),
                'duration' => intval($duration)
            ];
        }

        $ffmpeg = trim((string)shell_exec('command -v ffmpeg 2>/dev/null'));
        if ($ffmpeg !== '') {
            $safeDuration = max(12, intval($duration));
            $safeFreq = max(220, intval($frequency));
            $command = $ffmpeg .
                " -y -f lavfi -i color=c=0x12263A:s=1280x720:d=" . $safeDuration .
                " -f lavfi -i sine=frequency=" . $safeFreq . ":sample_rate=44100:d=" . $safeDuration .
                " -filter_complex " . escapeshellarg("[1:a]volume=0.28[a]") .
                " -map 0:v -map [a] -c:v libx264 -pix_fmt yuv420p -c:a aac -b:a 128k " .
                escapeshellarg($targetFile) .
                " -hide_banner -loglevel error 2>&1";

            $output = [];
            $returnCode = 1;
            @exec($command, $output, $returnCode);
            if ($returnCode === 0 && file_exists($targetFile) && filesize($targetFile) > 1024) {
                return [
                    'file_name' => basename($targetFile),
                    'file_path' => $this->toWebPath($targetFile),
                    'file_size' => filesize($targetFile),
                    'duration' => intval($safeDuration)
                ];
            }
        }

        $fallbackPath = $this->findSampleVideoPath();
        if (!$fallbackPath) {
            return null;
        }

        return [
            'file_name' => $slug . '.mp4',
            'file_path' => $fallbackPath,
            'file_size' => 0,
            'duration' => intval($duration)
        ];
    }

    private function getStarterTemplateDefinitions()
    {
        return [
            [
                'title' => 'テンプレート: 新人教育スタートアップ',
                'description' => '新人向け初回教育に使う標準テンプレート。',
                'detailed_description' => "## 目的\n初回教育を短時間で標準化するためのテンプレートです。\n\n## 利用Steps\n1. subject設備に合わせてStepsをEdit\n2. 安全注意を最優先で追記\n3. 公開前にクイズで理解度confirmation",
                'department_name' => 'Help',
                'task_type_name' => '教育テンプレート',
                'template_category' => '教育',
                'tags' => 'テンプレート, 新人教育, 標準',
                'operations' => [
                    'subject作業の目的を冒頭で説明する',
                    '作業前の安全confirmationをチェックリスト化する',
                    '基本StepsをNumbered listでdisplayする',
                    'ミスしやすいポイントを注記する',
                    '理解度confirmationクイズを1問以上設定する'
                ]
            ],
            [
                'title' => 'テンプレート: 日常点検チェック',
                'description' => '日常点検業務の共有に使うテンプレート。',
                'detailed_description' => "## 目的\n点検品質を揃えるためのテンプレートです。\n\n## 利用Steps\n1. 点検項目を設備ごとに置換\n2. 異常時の連絡先をupdate\n3. 完了記録の運用Stepsを追記",
                'department_name' => '検査',
                'task_type_name' => '点検テンプレート',
                'template_category' => '点検',
                'tags' => 'テンプレート, 点検, 日常',
                'operations' => [
                    '点検開始前に設備StopStatusをconfirmationする',
                    '計測ポイントごとに判定基準をconfirmationする',
                    '異常値を検出した場合のエスカレーションを案内する',
                    '点検resultを記録する',
                    '次回点検予定を登録する'
                ]
            ],
            [
                'title' => 'テンプレート: トラブル一次対応',
                'description' => '異常発生時の初動対応に使うテンプレート。',
                'detailed_description' => "## 目的\n初動対応のばらつきを抑えるためのテンプレートです。\n\n## 利用Steps\n1. subject設備のStop条subjectを明記\n2. 初動連絡フローを最新化\n3. 再開条subjectを必ず記載",
                'department_name' => '工程管理',
                'task_type_name' => '異常対応テンプレート',
                'template_category' => '異常対応',
                'tags' => 'テンプレート, 異常対応, 初動',
                'operations' => [
                    '安全確保を最優先で実施する',
                    '設備Stop条subjectをconfirmationしてStop操作する',
                    '関係者へ初動連絡する',
                    '一次切り分けresultを記録する',
                    '復旧後の再発防止タスクを登録する'
                ]
            ]
        ];
    }

    private function getHelpProjectDefinitions()
    {
        return [
            [
                'slug' => 'help_ops_01_basic',
                'title' => 'Help操作動画 01: 基本操作とナビゲーション',
                'summary' => 'ログイン、画面構成、検索、Helpツリー移動の基本操作を学ぶ動画。',
                'tags' => 'Help, 基本操作, ナビゲーション',
                'operations' => [
                    'ログインしてロールをconfirmationする',
                    'Homeナビゲーションからmanual一覧を開く',
                    'manual一覧のfilterで絞り込む',
                    'Helpを別タブで開く',
                    'Helpのサイドバー検索で項目を探す',
                    'Helpツリーからsubjectセクションへジャンプする'
                ]
            ],
            [
                'slug' => 'help_ops_02_project',
                'title' => 'Help操作動画 02: manual作成・Edit・Delete',
                'summary' => 'Newからupdate、administratorDeleteまでの運用フロー。',
                'tags' => 'Help, manual, Delete',
                'operations' => [
                    'New manualを作成し下書きSaveする',
                    'DepartmentとTask typeを設定する',
                    'Detailed descriptionとタグを入力して公開に切り替える',
                    'カード一覧からEdit画面を開く',
                    'administratorのみ一覧カードから直接Deleteする',
                    'Delete後に一覧へ即時反映されることをconfirmationする'
                ]
            ],
            [
                'slug' => 'help_ops_03_editor',
                'title' => 'Help操作動画 03: メディアEdit・Subtitles・クイズ',
                'summary' => '動画Edit画面の主要機能を通しでconfirmationする。',
                'tags' => 'Help, Edit, Subtitles, クイズ',
                'operations' => [
                    '動画をUploadしてプレビューreproductionする',
                    'Textや図形のオーバーレイ要素を追加する',
                    'タイムラインでdisplay区間を調整する',
                    'Subtitlesを手動入力またはautomatic generationする',
                    '理解度confirmationクイズを追加する',
                    'Change historyをSaveしてバージョン差分を追跡する'
                ]
            ],
            [
                'slug' => 'help_ops_04_share',
                'title' => 'Help操作動画 04: 共有・View・ダウンロード',
                'summary' => 'shared linkissue、View画面、スマホ利用、出力の流れ。',
                'tags' => 'Help, 共有, View, ダウンロード',
                'operations' => [
                    'shared linkを生成する',
                    'Linkをcopyして関係者へ共有する',
                    'date of expiryをconfirmationする',
                    'View画面でSteps・Subtitles・クイズをconfirmationする',
                    'スマホ画面で操作性をチェックする',
                    'HTMLダウンロードを実行する'
                ]
            ],
            [
                'slug' => 'help_ops_05_knowledge',
                'title' => 'Help操作動画 05: knowledge資産管理',
                'summary' => '紙Steps書・業務資料を含むknowledgeの検索とupdateフロー。',
                'tags' => 'Help, knowledge, OCR, authority',
                'operations' => [
                    'Knowledge listで全文検索とタグ検索を実行する',
                    '新規knowledge資産を作成する',
                    'MarkdownBodyとSummaryをupdateする',
                    '資料を添付してOCR処理を実行する',
                    'VisibilityをDepartment公開/全社公開で切り替える',
                    '動画manualとknowledge資産を関連付ける'
                ]
            ],
            [
                'slug' => 'help_ops_06_admin',
                'title' => 'Help操作動画 06: 管理機能（Department・ユーザー・運用）',
                'summary' => 'Departments、Users、運用管理機能の全体像。',
                'tags' => 'Help, administrator, 組織, ユーザー',
                'operations' => [
                    'Department階層とTask typeを管理する',
                    'ユーザーをadministrator/editor/View者で登録する',
                    '作成計画表で整備予定を管理する',
                    'manualタスクを追加してprogressをupdateする',
                    'Viewレポートをconfirmationして運用改善する',
                    'トラブルシューティングをHelpから参照する'
                ]
            ]
        ];
    }

    private function findOrCreateTaskType($departmentId, $name)
    {
        if (!$departmentId) {
            return null;
        }

        $row = $this->db->fetchRow(
            "SELECT id FROM task_types WHERE department_id = ? AND name = ?",
            [intval($departmentId), $name]
        );
        if ($row) {
            return intval($row['id']);
        }

        return intval($this->db->insert('task_types', [
            'department_id' => intval($departmentId),
            'name' => $name,
            'description' => $name . '（サンプル）'
        ]));
    }

    private function collectDepartments($names)
    {
        $map = [];
        foreach ($names as $name) {
            $row = $this->findDepartmentByAliases($name);
            if (!$row) {
                $rowId = $this->findOrCreateDepartment($name);
                $map[$name] = intval($rowId);
            } else {
                $map[$name] = intval($row['id']);
            }
        }
        return $map;
    }

    private function findOrCreateDepartment($name)
    {
        $row = $this->findDepartmentByAliases($name);
        if ($row) {
            return intval($row['id']);
        }
        $canonicalName = $this->getCanonicalDepartmentName($name);
        return intval($this->db->insert('departments', [
            'name' => $canonicalName,
            'description' => $canonicalName . '（サンプル）'
        ]));
    }

    private function findDepartmentByAliases($name)
    {
        foreach ($this->getDepartmentNameAliases($name) as $alias) {
            $row = $this->db->fetchRow("SELECT id FROM departments WHERE name = ? ORDER BY id ASC LIMIT 1", [$alias]);
            if ($row) {
                return $row;
            }
        }
        return false;
    }

    private function getCanonicalDepartmentName($name)
    {
        $normalized = trim(strval($name));
        if ($normalized === '工程管理' || $normalized === '工程管理部') {
            return '工程管理部';
        }
        return $normalized;
    }

    private function getDepartmentNameAliases($name)
    {
        $canonical = $this->getCanonicalDepartmentName($name);
        if ($canonical === '工程管理部') {
            return ['工程管理部', '工程管理'];
        }
        return [$canonical];
    }

    private function findSampleVideoPath()
    {
        $files = glob(dirname(__DIR__) . '/uploads/project_*/*.mp4');
        if (!$files || empty($files[0])) {
            return null;
        }
        $file = $files[0];
        return $this->toWebPath($file);
    }

    private function resolveStarterImagePath($index)
    {
        $paths = [
            dirname(__DIR__) . '/samples/sample_step_1.svg',
            dirname(__DIR__) . '/samples/sample_step_2.svg'
        ];

        $candidate = $paths[$index % count($paths)];
        if (!file_exists($candidate)) {
            return null;
        }

        return $candidate;
    }

    private function toWebPath($absolutePath)
    {
        $root = dirname(__DIR__);
        $relative = str_replace($root, '', $absolutePath);
        return rtrim(defined('APP_BASE_PATH') ? APP_BASE_PATH : '', '/') . $relative;
    }
}
