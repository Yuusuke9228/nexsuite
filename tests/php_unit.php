<?php
declare(strict_types=1);

require_once __DIR__ . '/../api/AccessControl.php';
require_once __DIR__ . '/../api/I18n.php';
require_once __DIR__ . '/../api/Project.php';
require_once __DIR__ . '/../api/KnowledgeAsset.php';
require_once __DIR__ . '/../api/ApprovalFlow.php';
require_once __DIR__ . '/../api/UserManager.php';
require_once __DIR__ . '/../api/Department.php';
require_once __DIR__ . '/../api/SkillMap.php';
require_once __DIR__ . '/../api/CsvTransfer.php';
require_once __DIR__ . '/../api/Auth.php';
require_once __DIR__ . '/../api/NotificationCenter.php';
require_once __DIR__ . '/../api/Ops.php';
require_once __DIR__ . '/../api/LearningManager.php';
require_once __DIR__ . '/../api/Media.php';
require_once __DIR__ . '/../api/Subtitle.php';
require_once __DIR__ . '/../api/SttService.php';
require_once __DIR__ . '/../api/AiProcedureService.php';
require_once __DIR__ . '/../api/ProcedureSynthesisService.php';
require_once __DIR__ . '/../api/SubtitleCorrectionService.php';
require_once __DIR__ . '/../api/DomainVideoLexicon.php';
require_once __DIR__ . '/../api/KnowledgeSearch.php';
require_once __DIR__ . '/../api/SampleSeeder.php';

if (!defined('CSRF_TOKEN_SECRET')) {
    define('CSRF_TOKEN_SECRET', 'unit-test-secret');
}
if (!defined('MAX_FILE_SIZE')) {
    define('MAX_FILE_SIZE', 1024 * 1024 * 1024);
}
if (!defined('ALLOWED_VIDEO_TYPES')) {
    define('ALLOWED_VIDEO_TYPES', ['video/mp4', 'video/webm', 'video/ogg']);
}
if (!defined('ALLOWED_IMAGE_TYPES')) {
    define('ALLOWED_IMAGE_TYPES', ['image/jpeg', 'image/png', 'image/gif', 'image/svg+xml']);
}
if (!defined('UPLOAD_TMP_DIR')) {
    define('UPLOAD_TMP_DIR', rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'video-manual-app-chunks' . DIRECTORY_SEPARATOR);
}
if (!defined('UPLOAD_CHUNK_TTL')) {
    define('UPLOAD_CHUNK_TTL', 24 * 60 * 60);
}
if (!defined('APP_URL')) {
    define('APP_URL', 'http://localhost');
}
if (!defined('APP_BASE_PATH')) {
    define('APP_BASE_PATH', '');
}

final class FakeStatement
{
    public function execute(array $params = []): bool
    {
        return true;
    }
}

final class FakeDb
{
    public array $queries = [];
    public array $insertCalls = [];
    public array $updateCalls = [];
    public array $deleteCalls = [];
    public array $transactions = [];

    private array $fetchRowHandlers = [];
    private array $fetchAllHandlers = [];
    private array $insertHandlers = [];
    private int $nextInsertId = 1;

    public function setNextInsertId(int $nextInsertId): void
    {
        $this->nextInsertId = $nextInsertId;
    }

    public function whenFetchRow(callable $matcher, $resolver): void
    {
        $this->fetchRowHandlers[] = ['matcher' => $matcher, 'resolver' => $resolver];
    }

    public function whenFetchRowContains(string $needle, $resolver): void
    {
        $this->whenFetchRow(
            static fn(string $sql, array $params): bool => str_contains($sql, $needle),
            $resolver
        );
    }

    public function whenFetchAll(callable $matcher, $resolver): void
    {
        $this->fetchAllHandlers[] = ['matcher' => $matcher, 'resolver' => $resolver];
    }

    public function whenFetchAllContains(string $needle, $resolver): void
    {
        $this->whenFetchAll(
            static fn(string $sql, array $params): bool => str_contains($sql, $needle),
            $resolver
        );
    }

    public function whenInsert(string $table, callable $resolver): void
    {
        $this->insertHandlers[$table] = $resolver;
    }

    public function query(string $sql, array $params = [])
    {
        $this->queries[] = ['type' => 'query', 'sql' => $sql, 'params' => $params];
        return new FakeStatement();
    }

    public function fetchRow(string $sql, array $params = [])
    {
        $this->queries[] = ['type' => 'fetchRow', 'sql' => $sql, 'params' => $params];
        return $this->resolve($this->fetchRowHandlers, $sql, $params, false);
    }

    public function fetchAll(string $sql, array $params = [])
    {
        $this->queries[] = ['type' => 'fetchAll', 'sql' => $sql, 'params' => $params];
        return $this->resolve($this->fetchAllHandlers, $sql, $params, []);
    }

    public function insert(string $table, array $data)
    {
        $this->insertCalls[] = ['table' => $table, 'data' => $data];
        if (isset($this->insertHandlers[$table])) {
            return ($this->insertHandlers[$table])($data, $this);
        }
        return $this->nextInsertId++;
    }

    public function update(string $table, array $data, string $whereClause, array $params = [])
    {
        $this->updateCalls[] = [
            'table' => $table,
            'data' => $data,
            'where' => $whereClause,
            'params' => $params
        ];
        return true;
    }

    public function delete(string $table, string $whereClause, array $params = [])
    {
        $this->deleteCalls[] = [
            'table' => $table,
            'where' => $whereClause,
            'params' => $params
        ];
        return true;
    }

    public function beginTransaction(): void
    {
        $this->transactions[] = 'begin';
    }

    public function commit(): void
    {
        $this->transactions[] = 'commit';
    }

    public function rollback(): void
    {
        $this->transactions[] = 'rollback';
    }

    private function resolve(array $handlers, string $sql, array $params, $default)
    {
        foreach ($handlers as $handler) {
            if (($handler['matcher'])($sql, $params)) {
                $resolver = $handler['resolver'];
                return is_callable($resolver) ? $resolver($sql, $params, $this) : $resolver;
            }
        }
        return $default;
    }
}

final class TestProject extends Project
{
    public array $snapshot = ['id' => 0];

    public function getProject($projectId, $userId = null, $languageCode = null)
    {
        return $this->snapshot + ['id' => intval($projectId)];
    }
}

final class TestKnowledgeAsset extends KnowledgeAsset
{
    public array $assetResponse = [];

    public function getAsset($assetId, $userId, $languageCode = null)
    {
        return $this->assetResponse + ['id' => intval($assetId)];
    }
}

final class TestSampleSeeder extends SampleSeeder
{
    public int $bootstrapRuns = 0;
    public array $bootstrapResult = [
        'initialized' => true,
        'help_pack' => ['initialized' => true],
        'starter_templates' => ['created_count' => 2, 'template_project_ids' => [11, 12]],
        'sample_manual' => ['created' => true, 'project_id' => 30]
    ];

    protected function runLoginBootstrapSeed($userId)
    {
        $this->bootstrapRuns++;
        return $this->bootstrapResult;
    }
}

final class TestAiProcedureService extends AiProcedureService
{
    public array $mockSegments = [];
    public array $mockSceneHints = [];

    protected function transcribeSegments($projectId, $mediaId, $languageCode, $userId)
    {
        return $this->mockSegments;
    }

    protected function detectSceneHintsForMedia(array $media): array
    {
        return $this->mockSceneHints;
    }
}

final class TestRunner
{
    private array $tests = [];

    public function test(string $name, callable $callback): void
    {
        $this->tests[] = ['name' => $name, 'callback' => $callback];
    }

    public function run(): int
    {
        $failures = 0;

        foreach ($this->tests as $test) {
            try {
                $test['callback']();
                echo "[PASS] {$test['name']}\n";
            } catch (Throwable $error) {
                $failures++;
                echo "[FAIL] {$test['name']}\n";
                echo "       {$error->getMessage()}\n";
            }
        }

        $total = count($this->tests);
        echo "\nPHP unit summary: " . ($total - $failures) . "/{$total} passed\n";

        return $failures === 0 ? 0 : 1;
    }
}

function assertTrueCondition(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assertSameValue($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . ' expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true)
        );
    }
}

function assertCountValue(int $expectedCount, array $actual, string $message): void
{
    assertSameValue($expectedCount, count($actual), $message);
}

function assertThrowsMessage(callable $callback, string $messagePart, string $message): void
{
    try {
        $callback();
    } catch (Throwable $error) {
        if (str_contains($error->getMessage(), $messagePart)) {
            return;
        }
        throw new RuntimeException($message . ' actual=' . $error->getMessage());
    }

    throw new RuntimeException($message . ' exception was not thrown');
}

function findInsertCalls(FakeDb $db, string $table): array
{
    return array_values(array_filter(
        $db->insertCalls,
        static fn(array $entry): bool => $entry['table'] === $table
    ));
}

function createUploadedCsv(array $rows): array
{
    $path = tempnam(sys_get_temp_dir(), 'csv-test-');
    $stream = fopen($path, 'w');
    fwrite($stream, "\xEF\xBB\xBF");
    foreach ($rows as $row) {
        fputcsv($stream, $row, ',', '"', '');
    }
    fclose($stream);

    return [
        'name' => 'import.csv',
        'type' => 'text/csv',
        'tmp_name' => $path,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($path) ?: 0
    ];
}

function cleanupUploadedCsv(array $file): void
{
    $path = strval($file['tmp_name'] ?? '');
    if ($path !== '' && file_exists($path)) {
        unlink($path);
    }
}

function createUploadedFile(string $name, string $type, string $contents): array
{
    $path = tempnam(sys_get_temp_dir(), 'upload-test-');
    file_put_contents($path, $contents);

    return [
        'name' => $name,
        'type' => $type,
        'tmp_name' => $path,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($path) ?: 0
    ];
}

function cleanupUploadedFile(array $file): void
{
    $path = strval($file['tmp_name'] ?? '');
    if ($path !== '' && file_exists($path)) {
        unlink($path);
    }
}

function registerAdminActor(FakeDb $db, int $userId = 999, int $departmentId = 1): void
{
    $db->whenFetchRow(
        static function (string $sql, array $params) use ($userId): bool {
            return str_contains($sql, 'FROM users WHERE id = ?')
                && count($params) === 1
                && intval($params[0]) === $userId;
        },
        static function () use ($userId, $departmentId): array {
            return [
                'id' => $userId,
                'username' => 'admin',
                'email' => 'admin@example.local',
                'role' => 'admin',
                'department_id' => $departmentId,
                'is_active' => 1
            ];
        }
    );
}

function createFixtureFile(string $relativePath, string $contents): string
{
    $path = dirname(__DIR__) . '/' . ltrim($relativePath, '/');
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    file_put_contents($path, $contents);
    return $path;
}

function cleanupFixtureFile(string $path): void
{
    clearstatcache(true, $path);
    if ($path !== '' && file_exists($path)) {
        @unlink($path);
    }
}

$runner = new TestRunner();

// AccessControl::canViewProject が特定組織公開で所属組織ユーザーにViewを許可することをconfirmationする。
$runner->test('AccessControl allows selected department viewers', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'FROM projects WHERE id = ?',
        ['id' => 10, 'created_by' => 99, 'department_id' => 2, 'status' => 'published', 'visibility' => 'selected_departments', 'approval_required' => 0, 'approval_status' => 'approved']
    );
    $db->whenFetchRowContains(
        'FROM users WHERE id = ?',
        static fn(string $sql, array $params): array => ['id' => intval($params[0]), 'role' => 'viewer', 'department_id' => 5]
    );
    $db->whenFetchRowContains('FROM project_access_departments', [1]);

    $access = new AccessControl($db);
    assertTrueCondition($access->canViewProject(2, 10), 'selected_departments should allow matching department viewers');
});

// AccessControl::canViewProject が特定組織公開でもsubject外組織のユーザーを拒否することをconfirmationする。
$runner->test('AccessControl rejects users outside selected departments', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'FROM projects WHERE id = ?',
        ['id' => 11, 'created_by' => 99, 'department_id' => 2, 'status' => 'published', 'visibility' => 'selected_departments', 'approval_required' => 0, 'approval_status' => 'approved']
    );
    $db->whenFetchRowContains(
        'FROM users WHERE id = ?',
        static fn(string $sql, array $params): array => ['id' => intval($params[0]), 'role' => 'viewer', 'department_id' => 8]
    );
    $db->whenFetchRowContains('FROM project_access_departments', false);

    $access = new AccessControl($db);
    assertTrueCondition(!$access->canViewProject(2, 11), 'selected_departments should block non-target departments');
});

// AccessControl::canViewProject が複数所属ユーザーのいずれか一致する組織でViewを許可することをconfirmationする。
$runner->test('AccessControl allows viewers through secondary memberships', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'FROM projects WHERE id = ?',
        ['id' => 12, 'created_by' => 99, 'department_id' => 2, 'status' => 'published', 'visibility' => 'selected_departments', 'approval_required' => 0, 'approval_status' => 'approved']
    );
    $db->whenFetchRowContains(
        'FROM users WHERE id = ?',
        static fn(string $sql, array $params): array => ['id' => intval($params[0]), 'role' => 'viewer', 'department_id' => 1]
    );
    $db->whenFetchAllContains(
        'FROM user_department_memberships m',
        [['user_id' => 2, 'department_id' => 1, 'department_name' => '総務', 'is_primary' => 1], ['user_id' => 2, 'department_id' => 5, 'department_name' => 'Assembly', 'is_primary' => 0]]
    );
    $db->whenFetchRowContains('FROM project_access_departments', [1]);

    $access = new AccessControl($db);
    assertTrueCondition($access->canViewProject(2, 12), 'selected_departments should allow users who have a matching secondary department');
});

// Project::createProject が特定組織公開でアクセス組織の中間テーブルを同期することをconfirmationする。
$runner->test('Project creates selected department access rows', function (): void {
    $db = new FakeDb();
    $db->setNextInsertId(55);
    $db->whenFetchRowContains(
        'FROM users WHERE id = ?',
        ['id' => 7, 'role' => 'editor', 'department_id' => 2, 'is_active' => 1]
    );
    $db->whenFetchRowContains(
        'SELECT id FROM departments WHERE id = ?',
        static fn(string $sql, array $params): array => ['id' => intval($params[0])]
    );
    $db->whenFetchAllContains(
        'SELECT id FROM departments WHERE id IN',
        static fn(string $sql, array $params): array => array_map(static fn($id): array => ['id' => intval($id)], $params)
    );

    $project = new Project($db);
    $result = $project->createProject([
        'title' => '複数組織共有manual',
        'created_by' => 7,
        'department_id' => 2,
        'visibility' => 'selected_departments',
        'access_department_ids' => [4, 3, 4],
        'approval_required' => 0
    ]);

    assertSameValue(55, $result['id'], 'project id should come from the fake database');

    $accessRows = findInsertCalls($db, 'project_access_departments');
    assertCountValue(2, $accessRows, 'two unique access departments should be inserted');
    assertSameValue([3, 4], array_map(static fn(array $row): int => $row['data']['department_id'], $accessRows), 'department ids should be normalized and sorted');
});

// Project::createProject が特定組織公開でsubject組織未指定を拒否することをconfirmationする。
$runner->test('Project requires target departments for selected department visibility', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'FROM users WHERE id = ?',
        ['id' => 7, 'role' => 'editor', 'department_id' => 2, 'is_active' => 1]
    );
    $db->whenFetchRowContains(
        'SELECT id FROM departments WHERE id = ?',
        static fn(string $sql, array $params): array => ['id' => intval($params[0])]
    );

    $project = new Project($db);
    assertThrowsMessage(
        static fn() => $project->createProject([
            'title' => '不正な公開設定',
            'created_by' => 7,
            'department_id' => 2,
            'visibility' => 'selected_departments',
            'access_department_ids' => [],
            'approval_required' => 0
        ]),
        '公開subject組織を指定',
        'selected_departments should require at least one target department'
    );
});

// Project::getAllProjects が特定組織公開を一覧SQLに含めることをconfirmationする。
$runner->test('Project listing query includes selected department visibility checks', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'FROM users WHERE id = ?',
        ['id' => 5, 'role' => 'viewer', 'department_id' => 9, 'is_active' => 1]
    );
    $db->whenFetchAllContains('FROM projects p', function (string $sql, array $params): array {
        assertTrueCondition(str_contains($sql, "p.visibility = 'selected_departments'"), 'project list SQL should include selected_departments visibility');
        assertSameValue([5, 'viewer', 9, 5, 9, 5, 9], $params, 'project list SQL parameters should include viewer context and department scope');
        return [['id' => 1, 'title' => 'View可能manual']];
    });
    $db->whenFetchAllContains('FROM media_files m', []);

    $project = new Project($db);
    $rows = $project->getAllProjects(5);

    assertSameValue('View可能manual', $rows[0]['title'], 'project list should return rows from the main query');
});

// KnowledgeAsset::createAsset が特定組織公開でアクセス組織の中間テーブルを同期することをconfirmationする。
$runner->test('KnowledgeAsset creates selected department access rows', function (): void {
    $db = new FakeDb();
    $db->setNextInsertId(88);
    $db->whenFetchRowContains(
        'FROM users WHERE id = ?',
        ['id' => 7, 'role' => 'editor', 'department_id' => 2, 'is_active' => 1]
    );
    $db->whenFetchRowContains(
        'SELECT id FROM departments WHERE id = ?',
        static fn(string $sql, array $params): array => ['id' => intval($params[0])]
    );
    $db->whenFetchAllContains(
        'SELECT id FROM departments WHERE id IN',
        static fn(string $sql, array $params): array => array_map(static fn($id): array => ['id' => intval($id)], $params)
    );

    $asset = new TestKnowledgeAsset($db);
    $result = $asset->createAsset([
        'title' => '共有knowledge',
        'department_id' => 2,
        'visibility' => 'selected_departments',
        'access_department_ids' => [4, 3, 4]
    ], 7);

    assertSameValue(88, $result['id'], 'knowledge asset id should come from the fake database');

    $accessRows = findInsertCalls($db, 'knowledge_asset_access_departments');
    assertCountValue(2, $accessRows, 'two unique knowledge access departments should be inserted');
    assertSameValue([3, 4], array_map(static fn(array $row): int => $row['data']['department_id'], $accessRows), 'knowledge access departments should be normalized and sorted');
});

// KnowledgeAsset::createAsset が特定組織公開でsubject組織未指定を拒否することをconfirmationする。
$runner->test('KnowledgeAsset requires target departments for selected department visibility', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'FROM users WHERE id = ?',
        ['id' => 7, 'role' => 'editor', 'department_id' => 2, 'is_active' => 1]
    );
    $db->whenFetchRowContains(
        'SELECT id FROM departments WHERE id = ?',
        static fn(string $sql, array $params): array => ['id' => intval($params[0])]
    );

    $asset = new TestKnowledgeAsset($db);
    assertThrowsMessage(
        static fn() => $asset->createAsset([
            'title' => '不正なknowledge',
            'department_id' => 2,
            'visibility' => 'selected_departments',
            'access_department_ids' => []
        ], 7),
        '公開subject組織を指定',
        'selected_departments should require at least one target department for knowledge assets'
    );
});

// KnowledgeAsset::listAssets が特定組織公開を一覧SQLに含めることをconfirmationする。
$runner->test('KnowledgeAsset listing query includes selected department visibility checks', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'FROM users WHERE id = ?',
        ['id' => 4, 'role' => 'viewer', 'department_id' => 12, 'is_active' => 1]
    );
    $db->whenFetchAllContains('FROM knowledge_assets a', function (string $sql, array $params): array {
        assertTrueCondition(str_contains($sql, "a.visibility = 'selected_departments'"), 'knowledge list SQL should include selected_departments visibility');
        assertSameValue(['ja', 4, 'viewer', 12, 12, 4, 12], $params, 'knowledge list SQL parameters should include language, viewer context, and department scope');
        return [['id' => 3, 'title' => 'View可能knowledge']];
    });

    $asset = new KnowledgeAsset($db);
    $rows = $asset->listAssets(4);

    assertSameValue('View可能knowledge', $rows[0]['title'], 'knowledge list should return rows from the main query');
});

// KnowledgeAsset::getAsset が特定組織公開のアクセス組織情報を詳細レスポンスへ含めることをconfirmationする。
$runner->test('KnowledgeAsset detail returns selected department metadata', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'FROM knowledge_assets a',
        ['id' => 5, 'title' => '詳細knowledge', 'created_by' => 9, 'department_id' => 1, 'status' => 'published', 'visibility' => 'selected_departments']
    );
    $db->whenFetchRowContains(
        'FROM users WHERE id = ?',
        ['id' => 4, 'role' => 'viewer', 'department_id' => 12, 'is_active' => 1]
    );
    $db->whenFetchRowContains('FROM knowledge_asset_access_departments', [1]);
    $db->whenFetchAllContains('FROM knowledge_asset_attachments', []);
    $db->whenFetchAllContains('FROM knowledge_asset_versions', []);
    $db->whenFetchAllContains('SELECT user_id FROM knowledge_asset_access_users', []);
    $db->whenFetchAllContains('FROM knowledge_asset_access_users kau', []);
    $db->whenFetchAllContains(
        'SELECT department_id FROM knowledge_asset_access_departments',
        [['department_id' => 12]]
    );
    $db->whenFetchAllContains(
        'FROM knowledge_asset_access_departments kad',
        [['id' => 12, 'name' => '営業', 'parent_id' => null]]
    );

    $asset = new KnowledgeAsset($db);
    $row = $asset->getAsset(5, 4);

    assertSameValue(1, $row['access_department_count'], 'knowledge detail should include access department count');
    assertSameValue('営業', $row['access_departments'][0]['name'], 'knowledge detail should include access department names');
});

// Project::getProject が要求languageの翻訳を優先して返すことをconfirmationする。
$runner->test('Project detail applies translated content for the requested language', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'FROM projects p',
        ['id' => 11, 'title' => 'EnglishTitle', 'description' => 'English説明', 'detailed_description' => 'English詳細', 'default_language' => 'ja']
    );
    $db->whenFetchAllContains('SELECT * FROM media_files WHERE project_id = ?', []);
    $db->whenFetchAllContains('SELECT * FROM elements WHERE project_id = ?', []);
    $db->whenFetchAllContains('SELECT * FROM project_steps WHERE project_id = ?', []);
    $db->whenFetchAllContains('SELECT * FROM project_subtitles WHERE project_id = ?', []);
    $db->whenFetchAllContains('SELECT * FROM project_quizzes WHERE project_id = ?', []);
    $db->whenFetchAllContains('SELECT * FROM project_narrations WHERE project_id = ?', []);
    $db->whenFetchAllContains('SELECT user_id FROM project_access_users', []);
    $db->whenFetchAllContains('FROM project_access_users pau', []);
    $db->whenFetchAllContains('SELECT department_id FROM project_access_departments', []);
    $db->whenFetchAllContains('FROM project_access_departments pad', []);
    $db->whenFetchAll(
        static function (string $sql, array $params): bool {
            return str_contains($sql, 'FROM project_content_translations') && str_contains($sql, 'WHERE project_id = ?');
        },
        [['language_code' => 'en', 'title' => 'English title', 'description' => 'English description', 'detailed_description' => 'English detail']]
    );
    $db->whenFetchAll(
        static function (string $sql, array $params): bool {
            return str_contains($sql, 'FROM project_content_translations') && str_contains($sql, 'WHERE project_id IN');
        },
        [['project_id' => 11, 'language_code' => 'en', 'title' => 'English title', 'description' => 'English description', 'detailed_description' => 'English detail']]
    );

    $project = new Project($db);
    $row = $project->getProject(11, null, 'en');

    assertSameValue('English title', $row['title'], 'project title should come from the requested translation');
    assertSameValue('English description', $row['description'], 'project description should come from the requested translation');
    assertSameValue('en', $row['content_language'], 'project content language should reflect the applied translation');
    assertSameValue(['en', 'ja'], $row['available_languages'], 'project should expose available translated languages');
});

// KnowledgeAsset::createAsset がNew時にDefault languageと入力languageの不一致を拒否することをconfirmationする。
$runner->test('KnowledgeAsset rejects mismatched default and content languages on create', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'FROM users WHERE id = ?',
        ['id' => 7, 'role' => 'editor', 'department_id' => 2, 'is_active' => 1]
    );
    $db->whenFetchRowContains(
        'SELECT id FROM departments WHERE id = ?',
        static fn(string $sql, array $params): array => ['id' => intval($params[0])]
    );

    $asset = new TestKnowledgeAsset($db);
    assertThrowsMessage(
        static fn() => $asset->createAsset([
            'title' => 'English knowledge',
            'summary' => 'English summary',
            'body_markdown' => 'English body',
            'department_id' => 2,
            'visibility' => 'department',
            'default_language' => 'ja',
            'content_language_code' => 'en'
        ], 7),
        'Default language',
        'create should reject a different default language from the editing language'
    );
});

// KnowledgeAsset::updateAsset がDefault language以外のEditContentを翻訳テーブルへSaveすることをconfirmationする。
$runner->test('KnowledgeAsset stores translated content rows when updating a non-default language', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'SELECT * FROM knowledge_assets WHERE id = ?',
        ['id' => 92, 'title' => 'EnglishTitle', 'summary' => 'EnglishSummary', 'body_markdown' => 'EnglishBody', 'default_language' => 'ja', 'created_by' => 7, 'department_id' => 2, 'visibility' => 'department', 'status' => 'draft']
    );
    $db->whenFetchRowContains(
        'FROM users WHERE id = ?',
        ['id' => 7, 'role' => 'editor', 'department_id' => 2, 'is_active' => 1]
    );
    $db->whenFetchRowContains(
        'SELECT id FROM knowledge_asset_translations WHERE asset_id = ? AND language_code = ?',
        false
    );
    $db->whenFetchAllContains('SELECT user_id FROM knowledge_asset_access_users', []);
    $db->whenFetchAllContains('FROM knowledge_asset_access_users kau', []);
    $db->whenFetchAllContains('SELECT department_id FROM knowledge_asset_access_departments', []);
    $db->whenFetchAllContains('SELECT id, file_name, file_path, mime_type, file_size, created_at FROM knowledge_asset_attachments', []);
    $db->whenFetchRowContains('SELECT COALESCE(MAX(version_no), 0) AS max_version FROM knowledge_asset_versions', ['max_version' => 0]);

    $asset = new TestKnowledgeAsset($db);
    $asset->updateAsset(92, [
        'title' => 'English knowledge',
        'summary' => 'English summary',
        'body_markdown' => 'English body',
        'content_language_code' => 'en'
    ], 7);

    $translationRows = findInsertCalls($db, 'knowledge_asset_translations');
    assertCountValue(1, $translationRows, 'one translation row should be stored when editing a non-default language');
    assertSameValue('en', $translationRows[0]['data']['language_code'], 'translation row should keep the selected language code');
    assertSameValue('English knowledge', $translationRows[0]['data']['title'], 'translation row should store the localized title');
});

// KnowledgeAsset::getAsset が要求languageに応じて翻訳済みのTitleとBodyを返すことをconfirmationする。
$runner->test('KnowledgeAsset detail applies translated content for the requested language', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'FROM knowledge_assets a',
        ['id' => 21, 'title' => 'Englishknowledge', 'summary' => 'EnglishSummary', 'body_markdown' => 'EnglishBody', 'default_language' => 'ja', 'created_by' => 9, 'status' => 'published', 'visibility' => 'company']
    );
    $db->whenFetchRowContains(
        'FROM users WHERE id = ?',
        ['id' => 4, 'role' => 'viewer', 'department_id' => 12, 'is_active' => 1]
    );
    $db->whenFetchAllContains('FROM knowledge_asset_attachments', []);
    $db->whenFetchAllContains('FROM knowledge_asset_versions', []);
    $db->whenFetchAllContains('SELECT user_id FROM knowledge_asset_access_users', []);
    $db->whenFetchAllContains('FROM knowledge_asset_access_users kau', []);
    $db->whenFetchAllContains('SELECT department_id FROM knowledge_asset_access_departments', []);
    $db->whenFetchAllContains('FROM knowledge_asset_access_departments kad', []);
    $db->whenFetchAll(
        static function (string $sql, array $params): bool {
            return str_contains($sql, 'FROM knowledge_asset_translations') && str_contains($sql, 'WHERE asset_id = ?');
        },
        [['language_code' => 'en', 'title' => 'English knowledge', 'summary' => 'English summary', 'body_markdown' => 'English body']]
    );
    $db->whenFetchAll(
        static function (string $sql, array $params): bool {
            return str_contains($sql, 'FROM knowledge_asset_translations') && str_contains($sql, 'WHERE asset_id IN');
        },
        [['asset_id' => 21, 'language_code' => 'en', 'title' => 'English knowledge', 'summary' => 'English summary', 'body_markdown' => 'English body']]
    );

    $asset = new KnowledgeAsset($db);
    $row = $asset->getAsset(21, 4, 'en');

    assertSameValue('English knowledge', $row['title'], 'knowledge title should come from the requested translation');
    assertSameValue('English summary', $row['summary'], 'knowledge summary should come from the requested translation');
    assertSameValue('English body', $row['body_markdown'], 'knowledge body should come from the requested translation');
    assertSameValue('en', $row['content_language'], 'knowledge content language should reflect the applied translation');
    assertSameValue(['en', 'ja'], $row['available_languages'], 'knowledge should expose available translated languages');
});

// CsvTransfer::exportTemplate が名称ベース入力と説明行を含むテンプレートを返すことをconfirmationする。
$runner->test('CsvTransfer exports templates with explanatory comment rows', function (): void {
    $db = new FakeDb();
    registerAdminActor($db);

    $transfer = new CsvTransfer($db);
    $result = $transfer->exportTemplate('departments', 999);

    assertSameValue('departments', $result['target'], 'template target should match departments');
    assertTrueCondition(str_contains($result['csv'], '# 組織CSV template'), 'template should include comment title row');
    assertTrueCondition(str_contains($result['csv'], 'parent_name'), 'template should include parent_name column');
    assertTrueCondition(str_contains($result['csv'], 'ID は不要です'), 'template should explain that IDs are not required');
});

// CsvTransfer::importFile がユーザーCSVのコメント行を無視しつつNewとupdateを処理することをconfirmationする。
$runner->test('CsvTransfer imports users from CSV with create and update flows', function (): void {
    $db = new FakeDb();
    registerAdminActor($db);

    $departmentsByName = [
        '営業' => 10,
        'サポート' => 20
    ];
    $existingUsers = [
        'existing_user' => [
            'id' => 77,
            'username' => 'existing_user',
            'email' => 'existing@example.local',
            'department_id' => 10,
            'role' => 'viewer',
            'is_active' => 1
        ]
    ];

    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT * FROM users WHERE id = ?'),
        static function (string $sql, array $params) use (&$existingUsers) {
            foreach ($existingUsers as $row) {
                if (intval($row['id']) === intval($params[0] ?? 0)) {
                    return $row;
                }
            }
            return false;
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM departments WHERE name = ?'),
        static function (string $sql, array $params) use (&$departmentsByName) {
            $id = $departmentsByName[strval($params[0] ?? '')] ?? null;
            return $id ? ['id' => $id] : false;
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM departments WHERE id = ?'),
        static function (string $sql, array $params) use (&$departmentsByName) {
            $id = intval($params[0] ?? 0);
            return in_array($id, array_values($departmentsByName), true) ? ['id' => $id] : false;
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM users WHERE username = ? AND id != ?'),
        false
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM users WHERE email = ? AND id != ?'),
        false
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM users WHERE username = ?'),
        static function (string $sql, array $params) use (&$existingUsers) {
            $user = $existingUsers[strval($params[0] ?? '')] ?? null;
            return $user ? ['id' => $user['id']] : false;
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM users WHERE email = ?'),
        false
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM user_department_memberships WHERE user_id = ? AND department_id = ? AND effective_to IS NULL'),
        false
    );
    $db->whenInsert('users', static function (array $data): int {
        return 101;
    });

    $upload = createUploadedCsv([
        ['# ユーザーCSV template'],
        ['username', 'email', 'full_name', 'department_name', 'role', 'is_active', 'password', 'transfer_effective_date'],
        ['new_user', 'new@example.local', 'new user', 'サポート', 'editor', '1', '', '2026-03-01'],
        ['existing_user', 'existing@example.local', 'updateユーザー', '営業', 'viewer', '0', '', '2026-03-05']
    ]);

    try {
        $transfer = new CsvTransfer($db);
        $result = $transfer->importFile('users', $upload, 999);

        assertSameValue(2, $result['processed_count'], 'user import should process two data rows');
        assertSameValue(1, $result['created_count'], 'user import should create one user');
        assertSameValue(1, $result['updated_count'], 'user import should update one user');
        assertTrueCondition(str_contains(strval($result['generated_password_csv']), 'new_user'), 'generated password CSV should include created username');

        $userInserts = findInsertCalls($db, 'users');
        assertCountValue(1, $userInserts, 'one user row should be inserted');
        assertSameValue(20, $userInserts[0]['data']['department_id'], 'created user should resolve department by name');

        $userUpdates = array_values(array_filter(
            $db->updateCalls,
            static fn(array $entry): bool => $entry['table'] === 'users'
        ));
        assertCountValue(1, $userUpdates, 'one user row should be updated');
        assertSameValue(0, $userUpdates[0]['data']['is_active'], 'updated user should parse boolean flags from CSV');
    } finally {
        cleanupUploadedCsv($upload);
    }
});

// UserManager::createUser が主所属と複数所属を同時に登録できることをconfirmationする。
$runner->test('UserManager creates users with multiple current department memberships', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains('SELECT id FROM users WHERE username = ?', false);
    $db->whenFetchRowContains('SELECT id FROM users WHERE email = ?', false);
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM departments WHERE id = ?'),
        static fn(string $sql, array $params): array => ['id' => intval($params[0] ?? 0)]
    );
    $db->setNextInsertId(501);

    $userManager = new UserManager($db);
    $result = $userManager->createUser([
        'username' => 'multi_membership',
        'email' => 'multi-membership@example.local',
        'full_name' => '複数所属',
        'department_ids' => [2, 5],
        'primary_department_id' => 5,
        'role' => 'editor',
        'password' => 'Secret123!',
        'transfer_effective_date' => '2026-03-16'
    ], 999);

    assertSameValue(501, $result['id'], 'user id should be returned');

    $userInserts = findInsertCalls($db, 'users');
    assertCountValue(1, $userInserts, 'one user should be inserted');
    assertSameValue(5, $userInserts[0]['data']['department_id'], 'primary department should be stored on users table');

    $membershipInserts = findInsertCalls($db, 'user_department_memberships');
    assertCountValue(2, $membershipInserts, 'two current memberships should be created');
    assertSameValue([2, 5], array_map(static fn(array $row): int => intval($row['data']['department_id']), $membershipInserts), 'membership rows should contain both departments');
    assertSameValue([0, 1], array_map(static fn(array $row): int => intval($row['data']['is_primary']), $membershipInserts), 'only the primary department should carry the primary flag');
});

// CsvTransfer::importFile がparent organization名を使って組織CSVを順不同でも解決できることをconfirmationする。
$runner->test('CsvTransfer imports departments using parent names instead of IDs', function (): void {
    $db = new FakeDb();
    registerAdminActor($db);

    $departmentsByName = [
        '総務' => ['id' => 10, 'name' => '総務', 'description' => '旧総務', 'parent_id' => null]
    ];
    $nextDepartmentId = 20;

    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM departments WHERE name = ?'),
        static function (string $sql, array $params) use (&$departmentsByName) {
            $row = $departmentsByName[strval($params[0] ?? '')] ?? null;
            return $row ? ['id' => $row['id']] : false;
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT * FROM departments WHERE id = ?'),
        static function (string $sql, array $params) use (&$departmentsByName) {
            $id = intval($params[0] ?? 0);
            foreach ($departmentsByName as $row) {
                if (intval($row['id']) === $id) {
                    return $row;
                }
            }
            return false;
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT parent_id FROM departments WHERE id = ?'),
        static function (string $sql, array $params) use (&$departmentsByName) {
            $id = intval($params[0] ?? 0);
            foreach ($departmentsByName as $row) {
                if (intval($row['id']) === $id) {
                    return ['parent_id' => $row['parent_id']];
                }
            }
            return false;
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM departments WHERE id = ?'),
        static function (string $sql, array $params) use (&$departmentsByName) {
            $id = intval($params[0] ?? 0);
            foreach ($departmentsByName as $row) {
                if (intval($row['id']) === $id) {
                    return ['id' => $id];
                }
            }
            return false;
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM approval_routes WHERE name = ?'),
        static function (string $sql, array $params) {
            return ($params[0] ?? '') === '標準承認' ? ['id' => 7] : false;
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id, is_active FROM approval_routes WHERE id = ?'),
        static function (string $sql, array $params) {
            return intval($params[0] ?? 0) === 7 ? ['id' => 7, 'is_active' => 1] : false;
        }
    );
    $db->whenInsert('departments', static function (array $data) use (&$departmentsByName, &$nextDepartmentId): int {
        $id = $nextDepartmentId++;
        $departmentsByName[strval($data['name'])] = [
            'id' => $id,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'parent_id' => $data['parent_id'] ?? null
        ];
        return $id;
    });

    $upload = createUploadedCsv([
        ['# 組織CSV template'],
        ['name', 'description', 'parent_name', 'approval_route_name'],
        ['営業東', '営業東チーム', '営業', ''],
        ['営業', '営業本部', '', '標準承認'],
        ['総務', '総務update', '', '']
    ]);

    try {
        $transfer = new CsvTransfer($db);
        $result = $transfer->importFile('departments', $upload, 999);

        assertSameValue(3, $result['processed_count'], 'department import should process all data rows');
        assertSameValue(2, $result['created_count'], 'department import should create two departments');
        assertSameValue(1, $result['updated_count'], 'department import should update one department');

        $departmentInserts = findInsertCalls($db, 'departments');
        assertCountValue(2, $departmentInserts, 'two new departments should be inserted');
        assertSameValue('営業', $departmentInserts[0]['data']['name'], 'parent department should be inserted before child dependency resolves');
        assertSameValue($departmentsByName['営業']['id'], $departmentInserts[1]['data']['parent_id'], 'child department should resolve parent by name');

        $departmentUpdates = array_values(array_filter(
            $db->updateCalls,
            static fn(array $entry): bool => $entry['table'] === 'departments'
        ));
        assertCountValue(1, $departmentUpdates, 'one existing department should be updated');
        assertSameValue('総務update', $departmentUpdates[0]['data']['description'], 'existing department should update description from CSV');
    } finally {
        cleanupUploadedCsv($upload);
    }
});

// CsvTransfer::importFile がスキルマップCSVをOrganization nameベースで取り込み、カテゴリと項目をまとめて反映することをconfirmationする。
$runner->test('CsvTransfer imports skill maps and syncs grouped items', function (): void {
    $db = new FakeDb();
    registerAdminActor($db);

    $departmentsByName = [
        '営業' => ['id' => 3, 'name' => '営業'],
        'Help' => ['id' => 999, 'name' => 'Help']
    ];
    $skillMaps = [];
    $snapshots = [];
    $skillCategories = [];
    $skillItems = [];
    $nextMapId = 40;
    $nextSnapshotId = 70;
    $nextCategoryId = 90;
    $nextItemId = 120;

    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, "SELECT id FROM departments WHERE name = 'Help' LIMIT 1"),
        ['id' => 999]
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM skill_maps WHERE department_id = ? LIMIT 1'),
        static function (string $sql, array $params) {
            return intval($params[0] ?? 0) === 999 ? ['id' => 1] : false;
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM ojt_plans WHERE department_id = ? AND title = ? LIMIT 1'),
        static function (string $sql, array $params) {
            return intval($params[0] ?? 0) === 999 ? ['id' => 2] : false;
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM departments WHERE name = ?'),
        static function (string $sql, array $params) use (&$departmentsByName) {
            $row = $departmentsByName[strval($params[0] ?? '')] ?? null;
            return $row ? ['id' => $row['id']] : false;
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id, name FROM departments WHERE id = ?'),
        static function (string $sql, array $params) use (&$departmentsByName) {
            $id = intval($params[0] ?? 0);
            foreach ($departmentsByName as $row) {
                if (intval($row['id']) === $id) {
                    return $row;
                }
            }
            return false;
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM skill_maps WHERE department_id = ? AND version_month = ?'),
        static function (string $sql, array $params) use (&$skillMaps) {
            foreach ($skillMaps as $map) {
                if (intval($map['department_id']) === intval($params[0] ?? 0)
                    && strval($map['version_month']) === strval($params[1] ?? '')) {
                    return ['id' => $map['id']];
                }
            }
            return false;
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM skill_maps sm'),
        static function (string $sql, array $params) use (&$skillMaps, &$departmentsByName) {
            $mapId = intval($params[0] ?? 0);
            foreach ($skillMaps as $map) {
                if (intval($map['id']) === $mapId) {
                    $departmentName = '';
                    foreach ($departmentsByName as $row) {
                        if (intval($row['id']) === intval($map['department_id'])) {
                            $departmentName = $row['name'];
                            break;
                        }
                    }
                    return $map + [
                        'department_name' => $departmentName,
                        'created_by_name' => 'admin'
                    ];
                }
            }
            return false;
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM skill_map_snapshots WHERE skill_map_id = ? AND snapshot_month = ?'),
        static function (string $sql, array $params) use (&$snapshots) {
            $key = intval($params[0] ?? 0) . '|' . strval($params[1] ?? '');
            return isset($snapshots[$key]) ? ['id' => $snapshots[$key]['id']] : false;
        }
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM skill_map_categories'),
        static function (string $sql, array $params) use (&$skillCategories) {
            $mapId = intval($params[0] ?? 0);
            return array_values(array_filter(
                $skillCategories,
                static fn(array $row): bool => intval($row['skill_map_id']) === $mapId
            ));
        }
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM skill_map_items'),
        static function (string $sql, array $params) use (&$skillItems) {
            $mapId = intval($params[0] ?? 0);
            return array_values(array_filter(
                $skillItems,
                static fn(array $row): bool => intval($row['skill_map_id']) === $mapId
            ));
        }
    );
    $db->whenInsert('skill_maps', static function (array $data) use (&$skillMaps, &$nextMapId): int {
        $id = $nextMapId++;
        $skillMaps[$id] = [
            'id' => $id,
            'department_id' => intval($data['department_id']),
            'title' => $data['title'],
            'version_month' => $data['version_month'],
            'status' => $data['status'],
            'is_current' => intval($data['is_current']),
            'note' => $data['note'],
            'created_by' => intval($data['created_by'])
        ];
        return $id;
    });
    $db->whenInsert('skill_map_snapshots', static function (array $data) use (&$snapshots, &$nextSnapshotId): int {
        $id = $nextSnapshotId++;
        $snapshots[intval($data['skill_map_id']) . '|' . strval($data['snapshot_month'])] = [
            'id' => $id,
            'skill_map_id' => intval($data['skill_map_id']),
            'snapshot_month' => $data['snapshot_month']
        ];
        return $id;
    });
    $db->whenInsert('skill_map_categories', static function (array $data) use (&$skillCategories, &$nextCategoryId): int {
        $id = $nextCategoryId++;
        $skillCategories[$id] = [
            'id' => $id,
            'skill_map_id' => intval($data['skill_map_id']),
            'name' => $data['name'],
            'sort_order' => intval($data['sort_order'])
        ];
        return $id;
    });
    $db->whenInsert('skill_map_items', static function (array $data) use (&$skillItems, &$nextItemId): int {
        $id = $nextItemId++;
        $skillItems[$id] = [
            'id' => $id,
            'skill_map_id' => intval($data['skill_map_id']),
            'category_id' => intval($data['category_id']),
            'name' => $data['name'],
            'description' => $data['description'],
            'difficulty' => intval($data['difficulty']),
            'target_count' => intval($data['target_count']),
            'sort_order' => intval($data['sort_order'])
        ];
        return $id;
    });

    $upload = createUploadedCsv([
        ['# スキルマップCSV template'],
        ['department_name', 'version_month', 'map_title', 'status', 'is_current', 'note', 'category_name', 'category_sort_order', 'item_name', 'item_description', 'difficulty', 'target_count', 'item_sort_order'],
        ['営業', '2026-03', '営業スキル', 'active', '1', '共有用', '基礎', '1', '接客', '', '7', '1200', '1'],
        ['営業', '2026-03', '営業スキル', 'active', '1', '共有用', '基礎', '1', '報告', '日報記入', '0', '-1', '2']
    ]);

    try {
        $transfer = new CsvTransfer($db);
        $result = $transfer->importFile('skill-maps', $upload, 999);

        assertSameValue(1, $result['processed_count'], 'skill map import should group rows by department and month');
        assertSameValue(1, $result['created_count'], 'skill map import should create one map');
        assertSameValue(0, $result['updated_count'], 'skill map import should not update existing maps in this scenario');
        assertSameValue(1, $result['item_sync_count'], 'skill map import should sync grouped items once');

        $categoryInserts = findInsertCalls($db, 'skill_map_categories');
        $itemInserts = findInsertCalls($db, 'skill_map_items');
        assertCountValue(1, $categoryInserts, 'one skill category should be inserted');
        assertCountValue(2, $itemInserts, 'two skill items should be inserted');
        assertSameValue(5, $itemInserts[0]['data']['difficulty'], 'difficulty should be clamped to the supported upper bound');
        assertSameValue(999, $itemInserts[0]['data']['target_count'], 'target_count should be clamped to the supported upper bound');
        assertSameValue(1, $itemInserts[1]['data']['difficulty'], 'difficulty should be clamped to the supported lower bound');
        assertSameValue(0, $itemInserts[1]['data']['target_count'], 'target_count should be clamped to the supported lower bound');
    } finally {
        cleanupUploadedCsv($upload);
    }
});

// SkillMap::bulkUpsertUserProgress がBatch inputの変更をまとめてupdateし、既存行はupdate・未登録行は追加することをconfirmationする。
$runner->test('SkillMap createMap clones the selected map into a new month', function (): void {
    $db = new FakeDb();
    $db->setNextInsertId(61);
    registerAdminActor($db, 999, 1);
    $db->whenFetchRowContains("SELECT id FROM departments WHERE name = 'Help' LIMIT 1", ['id' => 1]);
    $db->whenFetchRowContains('SELECT id FROM skill_maps WHERE department_id = ? LIMIT 1', ['id' => 77]);
    $db->whenFetchRowContains('SELECT id FROM ojt_plans WHERE department_id = ? AND title = ? LIMIT 1', ['id' => 88]);
    $db->whenFetchRowContains('SELECT id, name FROM departments WHERE id = ?', ['id' => 3, 'name' => '製造1課']);
    $db->whenFetchRowContains('SELECT id FROM skill_maps WHERE department_id = ? AND version_month = ?', false);
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM skill_maps sm') && intval($params[0] ?? 0) === 50,
        [
            'id' => 50,
            'department_id' => 3,
            'title' => '製造1課 スキルマップ 2026-03',
            'version_month' => '2026-03',
            'status' => 'active',
            'default_language' => 'ja',
            'note' => null,
            'department_name' => '製造1課',
            'created_by_name' => 'admin'
        ]
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM skill_maps sm') && intval($params[0] ?? 0) === 61,
        [
            'id' => 61,
            'department_id' => 3,
            'title' => '製造1課 スキルマップ 2026-04',
            'version_month' => '2026-04',
            'status' => 'active',
            'default_language' => 'ja',
            'note' => null,
            'department_name' => '製造1課',
            'created_by_name' => 'admin'
        ]
    );
    $db->whenFetchRowContains('SELECT id FROM skill_map_snapshots WHERE skill_map_id = ? AND snapshot_month = ?', false);
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM skill_map_categories') && intval($params[0] ?? 0) === 50,
        [
            ['id' => 801, 'skill_map_id' => 50, 'name' => '基礎', 'sort_order' => 1]
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM skill_map_items') && intval($params[0] ?? 0) === 50,
        [
            [
                'id' => 901,
                'skill_map_id' => 50,
                'category_id' => 801,
                'name' => '段取',
                'description' => '',
                'difficulty' => 2,
                'target_count' => 3,
                'sort_order' => 1
            ]
        ]
    );

    $skillMap = new SkillMap($db);
    $result = $skillMap->createMap([
        'department_id' => 3,
        'title' => '製造1課 スキルマップ 2026-04',
        'version_month' => '2026-04',
        'is_current' => 1,
        'clone_from_map_id' => 50
    ], 999);

    assertSameValue(['begin', 'commit'], $db->transactions, 'cloned month creation should commit in one transaction');
    assertSameValue('スキルマップを作成しました。', $result['message'], 'createMap should report success');
    assertCountValue(1, findInsertCalls($db, 'skill_map_categories'), 'cloned month should copy categories');
    assertCountValue(1, findInsertCalls($db, 'skill_map_items'), 'cloned month should copy items');
});

$runner->test('SkillMap updateMap rejects changing an existing month', function (): void {
    $db = new FakeDb();
    registerAdminActor($db, 999, 1);
    $db->whenFetchRowContains("SELECT id FROM departments WHERE name = 'Help' LIMIT 1", ['id' => 1]);
    $db->whenFetchRowContains('SELECT id FROM skill_maps WHERE department_id = ? LIMIT 1', ['id' => 77]);
    $db->whenFetchRowContains('SELECT id FROM ojt_plans WHERE department_id = ? AND title = ? LIMIT 1', ['id' => 88]);
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM skill_maps sm') && intval($params[0] ?? 0) === 60,
        [
            'id' => 60,
            'department_id' => 3,
            'title' => '製造1課 スキルマップ 2026-03',
            'version_month' => '2026-03',
            'status' => 'active',
            'default_language' => 'ja',
            'note' => null,
            'department_name' => '製造1課',
            'created_by_name' => 'admin'
        ]
    );

    $skillMap = new SkillMap($db);
    assertThrowsMessage(
        static fn() => $skillMap->updateMap(60, ['version_month' => '2026-04'], 999),
        '年月は変更できません',
        'updateMap should prevent repurposing an old month as a new month'
    );
});

// SkillMap::bulkUpsertUserProgress がBatch inputの変更をまとめてupdateし、既存行はupdate・未登録行は追加することをconfirmationする。
$runner->test('SkillMap bulkUpsertUserProgress saves multiple progress cells in one transaction', function (): void {
    $db = new FakeDb();
    registerAdminActor($db, 999, 1);
    $db->whenFetchRowContains("SELECT id FROM departments WHERE name = 'Help' LIMIT 1", ['id' => 1]);
    $db->whenFetchRowContains('SELECT id FROM skill_maps WHERE department_id = ? LIMIT 1', ['id' => 77]);
    $db->whenFetchRowContains('SELECT id FROM ojt_plans WHERE department_id = ? AND title = ? LIMIT 1', ['id' => 88]);

    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id, department_id FROM users WHERE id IN'),
        [
            ['id' => 10, 'department_id' => 3],
            ['id' => 11, 'department_id' => 3]
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT i.id, sm.department_id') && str_contains($sql, 'WHERE i.id IN'),
        [
            ['id' => 101, 'department_id' => 3],
            ['id' => 102, 'department_id' => 3]
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id, user_id, skill_item_id') && str_contains($sql, 'FROM user_skill_progress'),
        [
            ['id' => 500, 'user_id' => 10, 'skill_item_id' => 101]
        ]
    );

    $skillMap = new SkillMap($db);
    $result = $skillMap->bulkUpsertUserProgress([
        'entries' => [
            ['user_id' => 10, 'skill_item_id' => 101, 'acquired_count' => 3],
            ['user_id' => 11, 'skill_item_id' => 102, 'acquired_count' => 2]
        ]
    ], 999);

    assertSameValue(2, $result['updated_count'], 'bulk update should report all saved cells');
    assertSameValue(['begin', 'commit'], $db->transactions, 'bulk update should commit one transaction');
    assertCountValue(1, $db->updateCalls, 'existing progress row should be updated once');
    $progressInserts = findInsertCalls($db, 'user_skill_progress');
    $snapshotInserts = findInsertCalls($db, 'user_skill_progress_snapshots');
    assertCountValue(1, $progressInserts, 'new progress row should be inserted once');
    assertSameValue(2, $progressInserts[0]['data']['acquired_count'], 'new progress row should keep the provided count');
    assertCountValue(2, $snapshotInserts, 'bulk update should record one monthly snapshot per saved cell');
});

// SkillMap::bulkUpsertUserProgress が複数所属ユーザーについて副所属のスキルマップupdateも受け付けることをconfirmationする。
$runner->test('SkillMap bulkUpsertUserProgress accepts secondary department memberships', function (): void {
    $db = new FakeDb();
    registerAdminActor($db, 999, 1);
    $db->whenFetchRowContains("SELECT id FROM departments WHERE name = 'Help' LIMIT 1", ['id' => 1]);
    $db->whenFetchRowContains('SELECT id FROM skill_maps WHERE department_id = ? LIMIT 1', ['id' => 77]);
    $db->whenFetchRowContains('SELECT id FROM ojt_plans WHERE department_id = ? AND title = ? LIMIT 1', ['id' => 88]);

    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id, department_id FROM users WHERE id IN'),
        [
            ['id' => 31, 'department_id' => 9]
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT user_id, department_id') && str_contains($sql, 'FROM user_department_memberships'),
        [
            ['user_id' => 31, 'department_id' => 9],
            ['user_id' => 31, 'department_id' => 20]
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT i.id, sm.department_id') && str_contains($sql, 'WHERE i.id IN'),
        [
            ['id' => 301, 'department_id' => 20]
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id, user_id, skill_item_id') && str_contains($sql, 'FROM user_skill_progress'),
        []
    );

    $skillMap = new SkillMap($db);
    $result = $skillMap->bulkUpsertUserProgress([
        'entries' => [
            ['user_id' => 31, 'skill_item_id' => 301, 'acquired_count' => 2]
        ]
    ], 999);

    assertSameValue(1, $result['updated_count'], 'bulk update should accept a secondary department membership');
    assertSameValue(['begin', 'commit'], $db->transactions, 'secondary department update should commit');
    $progressInserts = findInsertCalls($db, 'user_skill_progress');
    assertCountValue(1, $progressInserts, 'secondary department update should insert progress when no prior row exists');
});

// SkillMap::bulkUpsertUserProgress が組織不一致の入力をロールバックして拒否することをconfirmationする。
$runner->test('SkillMap bulkUpsertUserProgress rejects mismatched user departments', function (): void {
    $db = new FakeDb();
    registerAdminActor($db, 999, 1);
    $db->whenFetchRowContains("SELECT id FROM departments WHERE name = 'Help' LIMIT 1", ['id' => 1]);
    $db->whenFetchRowContains('SELECT id FROM skill_maps WHERE department_id = ? LIMIT 1', ['id' => 77]);
    $db->whenFetchRowContains('SELECT id FROM ojt_plans WHERE department_id = ? AND title = ? LIMIT 1', ['id' => 88]);

    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id, department_id FROM users WHERE id IN'),
        [
            ['id' => 20, 'department_id' => 4]
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT i.id, sm.department_id') && str_contains($sql, 'WHERE i.id IN'),
        [
            ['id' => 201, 'department_id' => 3]
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id, user_id, skill_item_id') && str_contains($sql, 'FROM user_skill_progress'),
        []
    );

    $skillMap = new SkillMap($db);
    assertThrowsMessage(
        static fn() => $skillMap->bulkUpsertUserProgress([
            'entries' => [
                ['user_id' => 20, 'skill_item_id' => 201, 'acquired_count' => 1]
            ]
        ], 999),
        '一致しません',
        'bulk update should reject cross-department assignments'
    );

    assertSameValue(['begin', 'rollback'], $db->transactions, 'failed bulk update should rollback the transaction');
});

// SkillMap::getProgressDashboard が複数所属ユーザーを副所属の組織ダッシュボードにもdisplayすることをconfirmationする。
$runner->test('SkillMap getProgressDashboard includes users through secondary department memberships', function (): void {
    $db = new FakeDb();
    registerAdminActor($db, 999, 1);
    $db->whenFetchRowContains("SELECT id FROM departments WHERE name = 'Help' LIMIT 1", ['id' => 1]);
    $db->whenFetchRowContains('SELECT id FROM skill_maps WHERE department_id = ? LIMIT 1', ['id' => 77]);
    $db->whenFetchRowContains('SELECT id FROM ojt_plans WHERE department_id = ? AND title = ? LIMIT 1', ['id' => 88]);
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM skill_maps sm') && intval($params[0] ?? 0) === 55,
        [
            'id' => 55,
            'department_id' => 20,
            'title' => 'Packaging スキルマップ',
            'version_month' => '2026-03',
            'status' => 'active',
            'default_language' => 'ja',
            'department_name' => 'Packaging',
            'created_by_name' => 'admin'
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM skill_map_items i') && str_contains($sql, 'WHERE i.skill_map_id = ?'),
        [
            [
                'id' => 401,
                'name' => '条subject切換',
                'description' => '',
                'difficulty' => 3,
                'target_count' => 3,
                'sort_order' => 1,
                'category_id' => 71,
                'category_name' => '切替作業'
            ]
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM user_department_memberships m') && str_contains($sql, 'JOIN users u ON u.id = m.user_id'),
        [
            [
                'id' => 31,
                'username' => 'demo-member',
                'full_name' => 'Demo Member',
                'role' => 'viewer',
                'department_id' => 20,
                'department_name' => 'Packaging'
            ]
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM user_skill_progress usp'),
        []
    );

    $skillMap = new SkillMap($db);
    $result = $skillMap->getProgressDashboard([
        'map_id' => 55,
        'department_id' => 20
    ], 999);

    assertSameValue(1, $result['summary']['user_count'], 'dashboard should include users from secondary memberships');
    assertSameValue('demo-member', $result['users'][0]['username'], 'dashboard should return the secondary membership user');
    assertSameValue('Packaging', $result['users'][0]['department_name'], 'dashboard should label the selected department');
});

// SkillMap::getProgressDashboard が指定年月に対して直近過去のスキルマップとprogressスナップショットを引き継ぐことをconfirmationする。
$runner->test('SkillMap getProgressDashboard inherits latest prior map and progress snapshot for as-of month', function (): void {
    $db = new FakeDb();
    registerAdminActor($db, 999, 1);
    $db->whenFetchRowContains("SELECT id FROM departments WHERE name = 'Help' LIMIT 1", ['id' => 1]);
    $db->whenFetchRowContains('SELECT id FROM skill_maps WHERE department_id = ? LIMIT 1', ['id' => 77]);
    $db->whenFetchRowContains('SELECT id FROM ojt_plans WHERE department_id = ? AND title = ? LIMIT 1', ['id' => 88]);
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM skill_maps sm') && str_contains($sql, 'WHERE sm.id = ?') && intval($params[0] ?? 0) === 55,
        [
            'id' => 55,
            'department_id' => 20,
            'title' => 'Packaging スキルマップ 2026-04',
            'version_month' => '2026-04',
            'status' => 'active',
            'default_language' => 'ja',
            'department_name' => 'Packaging',
            'created_by_name' => 'admin'
        ]
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'WHERE sm.department_id = ? AND sm.version_month <= ?'),
        [
            'id' => 44,
            'department_id' => 20,
            'title' => 'Packaging スキルマップ 2026-02',
            'version_month' => '2026-02',
            'status' => 'active',
            'default_language' => 'ja',
            'department_name' => 'Packaging',
            'created_by_name' => 'admin'
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM skill_map_items i') && str_contains($sql, 'WHERE i.skill_map_id = ?'),
        [
            [
                'id' => 501,
                'name' => '段取替え',
                'description' => '',
                'difficulty' => 3,
                'target_count' => 3,
                'sort_order' => 1,
                'category_id' => 81,
                'category_name' => '基礎'
            ]
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM user_department_memberships m') && str_contains($sql, 'JOIN users u ON u.id = m.user_id'),
        [
            [
                'id' => 91,
                'username' => 'tanaka',
                'full_name' => 'Example User',
                'role' => 'viewer',
                'department_id' => 20,
                'department_name' => 'Packaging'
            ]
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM user_skill_progress_snapshots s'),
        [
            [
                'user_id' => 91,
                'skill_item_id' => 501,
                'acquired_count' => 2,
                'level' => 0,
                'note' => '',
                'updated_at' => '2026-02-20 09:00:00',
                'snapshot_month' => '2026-02'
            ]
        ]
    );

    $skillMap = new SkillMap($db);
    $result = $skillMap->getProgressDashboard([
        'map_id' => 55,
        'department_id' => 20,
        'as_of_month' => '2026-03'
    ], 999);

    assertSameValue(44, $result['map']['id'], 'as-of dashboard should switch to the latest prior map');
    assertSameValue('2026-02', $result['map']['version_month'], 'as-of dashboard should inherit the prior map month');
    assertSameValue(true, $result['map']['is_inherited'], 'as-of dashboard should report inherited map usage');
    assertSameValue(2, $result['users'][0]['total_acquired'], 'as-of dashboard should use the latest prior progress snapshot');
    assertSameValue(66.7, $result['users'][0]['completion_rate'], 'completion rate should be computed from the inherited snapshot');
});

$runner->test('SkillMap getCategoryResourceSummaries matches category names to task types for related resources', function (): void {
    $db = new FakeDb();
    registerAdminActor($db, 999, 9);
    $db->whenFetchRowContains("SELECT id FROM departments WHERE name = 'Help' LIMIT 1", ['id' => 1]);
    $db->whenFetchRowContains('SELECT id FROM skill_maps WHERE department_id = ? LIMIT 1', ['id' => 77]);
    $db->whenFetchRowContains('SELECT id FROM ojt_plans WHERE department_id = ? AND title = ? LIMIT 1', ['id' => 88]);
    $db->whenFetchRowContains('SELECT name FROM departments WHERE id = ?', ['name' => 'Assembly']);
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM skill_maps sm') && intval($params[0] ?? 0) === 2,
        [
            'id' => 2,
            'department_id' => 9,
            'title' => 'Assembly スキルマップ',
            'version_month' => '2026-03',
            'status' => 'active',
            'default_language' => 'ja',
            'department_name' => 'Assembly',
            'created_by_name' => 'admin'
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM user_department_memberships m') && str_contains($sql, 'm.user_id IN'),
        [
            [
                'user_id' => 999,
                'department_id' => 9,
                'department_name' => 'Assembly',
                'is_primary' => 1
            ]
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM skill_map_categories') && str_contains($sql, 'WHERE skill_map_id = ?'),
        [
            ['id' => 7, 'skill_map_id' => 2, 'name' => '稼働前準備', 'sort_order' => 3]
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM skill_map_items') && str_contains($sql, 'WHERE skill_map_id = ?'),
        [
            [
                'id' => 19,
                'skill_map_id' => 2,
                'category_id' => 7,
                'name' => '仕掛け、機械稼働',
                'description' => '',
                'difficulty' => 2,
                'target_count' => 1,
                'sort_order' => 1
            ]
        ]
    );
    $db->whenFetchAllContains(
        'SELECT id, parent_id, name FROM departments',
        [
            ['id' => 1, 'parent_id' => null, 'name' => '製造部'],
            ['id' => 9, 'parent_id' => 1, 'name' => 'Assembly']
        ]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM task_types tt') && str_contains($sql, 'WHERE tt.department_id IN'),
        [
            ['id' => 16, 'name' => '稼働前準備', 'department_id' => 9, 'department_name' => 'Assembly']
        ]
    );
    $db->whenFetchAllContains(
        'SELECT p.task_type_id, COUNT(*) AS total',
        [
            ['task_type_id' => 16, 'total' => 1]
        ]
    );
    $db->whenFetchAllContains(
        'SELECT a.task_type_id, COUNT(*) AS total',
        [
            ['task_type_id' => 16, 'total' => 2]
        ]
    );

    $skillMap = new SkillMap($db);
    $summaries = $skillMap->getCategoryResourceSummaries(2, 999, 'ja');
    $target = null;
    foreach ($summaries as $summary) {
        if (($summary['name'] ?? '') === '稼働前準備') {
            $target = $summary;
            break;
        }
    }

    assertTrueCondition(is_array($target), 'resource summary should include the matching category');
    assertSameValue(1, $target['task_type_count'], 'category-name matching should resolve the task type');
    assertSameValue([16], $target['task_type_ids'], 'resolved task type should be included in the summary');
    assertSameValue(1, $target['project_count'], 'matching task type should contribute manual counts');
    assertSameValue(2, $target['knowledge_count'], 'matching task type should contribute knowledge counts');
    assertSameValue(3, $target['total_count'], 'total related resources should sum manuals and knowledge');
});

// Auth::login がトークンissueとauthority判定ヘルパーを正しく処理することをconfirmationする。
$runner->test('Auth login issues a valid token and role helpers work', function (): void {
    $db = new FakeDb();
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM users WHERE username = ?'),
        static function (string $sql, array $params): array {
            return [
                'id' => 4,
                'username' => 'editor_user',
                'password' => password_hash('Secret123!', PASSWORD_DEFAULT),
                'email' => 'editor@example.local',
                'full_name' => 'editor',
                'role' => 'editor',
                'is_active' => 1
            ];
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT role FROM users WHERE id = ?'),
        static function (string $sql, array $params): array {
            $id = intval($params[0] ?? 0);
            if ($id === 4) {
                return ['role' => 'editor'];
            }
            if ($id === 9) {
                return ['role' => 'admin'];
            }
            return ['role' => 'viewer'];
        }
    );

    $auth = new Auth($db);
    $result = $auth->login('editor_user', 'Secret123!');

    assertSameValue('editor_user', $result['user']['username'], 'login should return the matched user');
    assertTrueCondition($auth->validateToken($result['token']), 'issued token should be valid');
    assertSameValue(4, $auth->getUserIdFromToken($result['token']), 'token payload should contain the user id');
    assertTrueCondition($auth->canEdit(4), 'editor should be allowed to edit');
    assertTrueCondition($auth->isAdmin(9), 'admin helper should recognize admin roles');
});

// ApprovalFlow::resolveRouteWithSteps がルートNot set時にadministrator承認へフォールバックすることをconfirmationする。
$runner->test('ApprovalFlow falls back to admin approval when no route is assigned', function (): void {
    $db = new FakeDb();
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM departments d'),
        false
    );

    $flow = new ApprovalFlow($db);
    $result = $flow->resolveRouteWithSteps(15);

    assertSameValue(null, $result['route_id'], 'fallback should not return a concrete route id');
    assertSameValue('admin', $result['steps'][0]['approver_type'], 'fallback should require admin approval');
});

// ApprovalFlow::isUserStepApprover がadministratorまたは指定ユーザーの承認可否を正しく返すことをconfirmationする。
$runner->test('ApprovalFlow detects whether the current user can approve a step', function (): void {
    $db = new FakeDb();
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id, role FROM users WHERE id = ? AND is_active = 1'),
        static function (string $sql, array $params) {
            $id = intval($params[0] ?? 0);
            if ($id === 1) {
                return ['id' => 1, 'role' => 'admin'];
            }
            if ($id === 2) {
                return ['id' => 2, 'role' => 'viewer'];
            }
            if ($id === 3) {
                return ['id' => 3, 'role' => 'editor'];
            }
            return false;
        }
    );

    $flow = new ApprovalFlow($db);
    assertTrueCondition($flow->isUserStepApprover(1, ['approver_type' => 'user', 'approver_user_id' => 2]), 'admin should be able to approve any step');
    assertTrueCondition($flow->isUserStepApprover(2, ['approver_type' => 'user', 'approver_user_id' => 2]), 'assigned user should be able to approve a user step');
    assertTrueCondition(!$flow->isUserStepApprover(3, ['approver_type' => 'admin', 'approver_user_id' => null]), 'non-admin should not approve admin-only steps');
});

// NotificationCenter::listForUser がアプリ通知と学習通知を統合して並べ替えることをconfirmationする。
$runner->test('NotificationCenter merges app and learning notifications for the user feed', function (): void {
    $db = new FakeDb();
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'COUNT(*) AS cnt FROM app_notifications'),
        ['cnt' => 2]
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'COUNT(*) AS cnt FROM learning_notifications'),
        ['cnt' => 1]
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM app_notifications'),
        [
            ['id' => 5, 'kind' => 'approval_pending', 'title' => '承認待ち', 'message' => 'confirmationしてください', 'link_url' => 'index.html?id=1', 'payload_json' => null, 'read_at' => null, 'created_at' => '2026-03-11 09:00:00'],
            ['id' => 4, 'kind' => 'plan_notice', 'title' => '計画update', 'message' => 'updateがあります', 'link_url' => null, 'payload_json' => null, 'read_at' => '2026-03-10 09:00:00', 'created_at' => '2026-03-10 08:00:00']
        ]
    );
    $db->whenFetchAll(
        static function (string $sql, array $params): bool {
            return str_contains($sql, 'FROM learning_notifications')
                && !str_contains($sql, 'COUNT(*) AS cnt');
        },
        [
            ['id' => 9, 'kind' => 'reminder', 'title' => 'Course deadline', 'message' => '受講してください', 'project_id' => 88, 'read_at' => null, 'created_at' => '2026-03-12 10:00:00']
        ]
    );

    $center = new NotificationCenter($db);
    $result = $center->listForUser(3, ['limit' => 10]);

    assertSameValue(3, $result['unread_count'], 'merged unread count should sum both notification sources');
    assertSameValue('Course deadline', $result['items'][0]['title'], 'latest notification should be sorted to the front');
    assertSameValue('view.html?id=88', $result['items'][0]['link_url'], 'learning notifications should link to the viewer page');
});

// NotificationCenter::markAllRead が両通知テーブルを既読化することをconfirmationする。
$runner->test('NotificationCenter marks all app and learning notifications as read', function (): void {
    $db = new FakeDb();
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'COUNT(*) AS cnt FROM app_notifications'),
        ['cnt' => 0]
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'COUNT(*) AS cnt FROM learning_notifications'),
        ['cnt' => 0]
    );

    $center = new NotificationCenter($db);
    $result = $center->markAllRead(7);

    assertSameValue(0, $result['unread_count'], 'unread count should be zero after markAllRead');
    assertTrueCondition(
        count(array_filter($db->queries, static fn(array $entry): bool => str_contains($entry['sql'], 'UPDATE app_notifications SET read_at'))) === 1,
        'app notification table should be updated'
    );
    assertTrueCondition(
        count(array_filter($db->queries, static fn(array $entry): bool => str_contains($entry['sql'], 'UPDATE learning_notifications SET read_at'))) === 1,
        'learning notification table should be updated'
    );
});

// Ops::toggleBookmark がBookmarkの追加と解除を切り替えることをconfirmationする。
$runner->test('Ops toggles project bookmarks on and off', function (): void {
    $db = new FakeDb();
    $bookmarkExists = false;
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM project_bookmarks WHERE project_id = ? AND user_id = ?'),
        static function () use (&$bookmarkExists) {
            return $bookmarkExists ? ['id' => 1] : false;
        }
    );
    $db->whenInsert('project_bookmarks', static function (array $data) use (&$bookmarkExists): int {
        $bookmarkExists = true;
        return 1;
    });

    $ops = new Ops($db);
    $first = $ops->toggleBookmark(10, 3);
    $second = $ops->toggleBookmark(10, 3);

    assertSameValue(true, $first['bookmarked'], 'first toggle should add a bookmark');
    assertSameValue(false, $second['bookmarked'], 'second toggle should remove the bookmark');
    assertCountValue(1, findInsertCalls($db, 'project_bookmarks'), 'one bookmark row should be inserted');
    assertTrueCondition(
        count(array_filter($db->deleteCalls, static fn(array $entry): bool => $entry['table'] === 'project_bookmarks')) === 1,
        'bookmark delete should be issued on second toggle'
    );
});

// LearningManager::assign がDepartment指定の一括割当とリマインド日数の補正を行うことをconfirmationする。
$runner->test('LearningManager assigns by department and clamps reminder intervals', function (): void {
    $db = new FakeDb();
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT role FROM users WHERE id = ?'),
        ['role' => 'admin']
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id, title FROM projects WHERE id = ?'),
        ['id' => 50, 'title' => '安全教育']
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM users WHERE department_id = ?'),
        [
            ['id' => 11],
            ['id' => 12]
        ]
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM learning_assignments WHERE project_id = ? AND user_id = ?'),
        false
    );

    $manager = new LearningManager($db);
    $result = $manager->assign([
        'project_id' => 50,
        'department_id' => 9,
        'due_date' => '2026-03-31',
        'required_score' => 80,
        'remind_every_days' => 99
    ], 1);

    assertSameValue(2, $result['assigned_user_count'], 'department assignment should expand to two active users');
    assertSameValue(2, $result['created_count'], 'both assignments should be newly created');
    $assignmentInserts = findInsertCalls($db, 'learning_assignments');
    assertCountValue(2, $assignmentInserts, 'two learning assignments should be inserted');
    assertSameValue(30, $assignmentInserts[0]['data']['remind_every_days'], 'reminder interval should be clamped to 30 days');
});

// LearningManager::applyLogEvent が合格スコア時に受講完了と完了通知を反映することをconfirmationする。
$runner->test('LearningManager completes assignments when quiz score meets the threshold', function (): void {
    $db = new FakeDb();
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM learning_assignments WHERE project_id = ? AND user_id = ?'),
        [
            'id' => 99,
            'project_id' => 50,
            'user_id' => 11,
            'required_score' => 80,
            'status' => 'in_progress'
        ]
    );

    $manager = new LearningManager($db);
    $result = $manager->applyLogEvent([
        'project_id' => 50,
        'viewer_user_id' => 11,
        'event_type' => 'quiz_submit',
        'score' => 92
    ]);

    assertSameValue(true, $result['updated'], 'learning progress should be updated for matched assignments');
    $assignmentUpdates = array_values(array_filter(
        $db->updateCalls,
        static fn(array $entry): bool => $entry['table'] === 'learning_assignments'
    ));
    assertCountValue(1, $assignmentUpdates, 'assignment should be updated once');
    assertSameValue('completed', $assignmentUpdates[0]['data']['status'], 'passing score should mark the assignment completed');
    assertCountValue(1, findInsertCalls($db, 'learning_notifications'), 'completion notification should be inserted');
});

// Media::uploadMedia がauthorityのないView者からのUploadを拒否することをconfirmationする。
$runner->test('Media upload rejects viewers without edit permission', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'SELECT * FROM projects WHERE id = ?',
        ['id' => 20, 'created_by' => 9]
    );
    $db->whenFetchRowContains(
        'SELECT role FROM users WHERE id = ?',
        ['role' => 'viewer']
    );

    $media = new Media($db);
    assertThrowsMessage(
        static fn() => $media->uploadMedia([
            'name' => 'sample.mp4',
            'size' => 1024,
            'tmp_name' => __FILE__,
            'type' => 'video/mp4',
            'error' => UPLOAD_ERR_OK
        ], 20, 7),
        'authorityがありません',
        'viewer should not upload media to another user project'
    );
});

// Media::uploadMedia がサポート外のMIMEタイプをSave前に拒否することをconfirmationする。
$runner->test('Media upload rejects unsupported mime types before saving files', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'SELECT * FROM projects WHERE id = ?',
        ['id' => 21, 'created_by' => 7]
    );

    $media = new Media($db);
    assertThrowsMessage(
        static fn() => $media->uploadMedia([
            'name' => 'sample.bin',
            'size' => 512,
            'tmp_name' => __FILE__,
            'type' => 'application/octet-stream',
            'error' => UPLOAD_ERR_OK
        ], 21, 7),
        'サポートされていません',
        'unsupported mime types should be rejected before move_uploaded_file'
    );
});

// Media::getMediaByProject が欠損した一般manual動画をサンプル動画へ置き換えないことをconfirmationする。
$runner->test('Media does not replace missing user uploads with fallback samples', function (): void {
    $db = new FakeDb();
    $db->whenFetchAllContains(
        'SELECT * FROM media_files WHERE project_id = ? ORDER BY created_at',
        [[
            'id' => 44,
            'project_id' => 71,
            'file_name' => '新規登録.mp4',
            'file_path' => '/uploads/project_71/missing.mp4',
            'file_type' => 'video',
            'file_size' => 1234
        ]]
    );
    $db->whenFetchRowContains('SELECT title FROM projects WHERE id = ?', ['title' => '勤怠システム　新規登録']);

    $media = new Media($db);
    $result = $media->getMediaByProject(71);

    assertSameValue([], $result, 'missing user uploads should be omitted instead of replaced with help samples');
});

// Media::deleteMedia がDelete前の実ファイルを退避領域へSaveしてからDBDeleteすることをconfirmationする。
$runner->test('Media delete archives the original file before removing its database rows', function (): void {
    $db = new FakeDb();
    $projectId = 90;
    $mediaId = 50;
    $originalRelativePath = '/uploads/project_90/delete-me-user-manual.bin';
    $originalLocalPath = dirname(__DIR__) . $originalRelativePath;
    $archiveGlob = dirname(__DIR__) . '/tmp/quarantine/deleted_media/project_90/media_50_*';

    @mkdir(dirname($originalLocalPath), 0755, true);
    file_put_contents($originalLocalPath, 'delete me safely');

    $db->whenFetchRowContains(
        'FROM media_files m',
        [
            'id' => $mediaId,
            'project_id' => $projectId,
            'file_name' => 'delete-me-user-manual.bin',
            'file_path' => $originalRelativePath,
            'file_type' => 'video',
            'file_size' => 16,
            'duration' => 10,
            'created_by' => 7,
            'project_creator' => 7
        ]
    );

    $media = new Media($db);
    $result = $media->deleteMedia($mediaId, 7);

    $archivedFiles = glob($archiveGlob) ?: [];
    $archivedPayloads = array_values(array_filter(
        $archivedFiles,
        static fn(string $path): bool => !str_ends_with($path, '.json')
    ));
    $manifestFiles = array_values(array_filter(
        $archivedFiles,
        static fn(string $path): bool => str_ends_with($path, '.json')
    ));

    try {
        assertSameValue(
            'メディアファイルがDeleteされました。Deleteファイルは退避領域へSaveしました。',
            $result['message'] ?? '',
            'delete result should mention the archive copy'
        );
        assertTrueCondition(!file_exists($originalLocalPath), 'original file should be moved out of the uploads directory');
        assertCountValue(1, $archivedPayloads, 'one archived media file should be created');
        assertCountValue(1, $manifestFiles, 'one archive manifest should be created');
        assertSameValue('delete me safely', strval(file_get_contents($archivedPayloads[0])), 'archived file should preserve the original bytes');

        $manifest = json_decode(strval(file_get_contents($manifestFiles[0])), true);
        assertSameValue($mediaId, intval($manifest['media_id'] ?? 0), 'manifest should keep the original media id');
        assertSameValue($projectId, intval($manifest['project_id'] ?? 0), 'manifest should keep the project id');
        assertSameValue(7, intval($manifest['deleted_by'] ?? 0), 'manifest should record who deleted the media');
        assertTrueCondition(
            count(array_filter($db->deleteCalls, static fn(array $entry): bool => $entry['table'] === 'timeline')) === 1,
            'timeline rows should be deleted once'
        );
        assertTrueCondition(
            count(array_filter($db->deleteCalls, static fn(array $entry): bool => $entry['table'] === 'media_files')) === 1,
            'media row should be deleted once'
        );
    } finally {
        cleanupFixtureFile($originalLocalPath);
        foreach ($archivedFiles as $path) {
            cleanupFixtureFile($path);
        }
        @rmdir(dirname($manifestFiles[0] ?? ($archivedPayloads[0] ?? '')));
    }
});

// Media::uploadMediaChunk と completeChunkUpload が分割動画を結合してSaveできることをconfirmationする。
$runner->test('Media chunk upload assembles split files into a saved media record', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'SELECT * FROM projects WHERE id = ?',
        ['id' => 22, 'created_by' => 7]
    );

    $media = new Media($db);
    $uploadId = 'chunktest_assembly_01';
    $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
    $chunk1 = createUploadedFile('part1.bin', 'image/png', substr($bytes, 0, 40));
    $chunk2 = createUploadedFile('part2.bin', 'image/png', substr($bytes, 40));

    try {
        $media->uploadMediaChunk($chunk1, [
            'chunk_size' => 40,
            'project_id' => 22,
            'upload_id' => $uploadId,
            'chunk_index' => 0,
            'total_chunks' => 2,
            'file_name' => 'sample.png',
            'file_type' => 'image/png',
            'file_size' => strlen($bytes)
        ], 7);
        $media->uploadMediaChunk($chunk2, [
            'chunk_size' => 40,
            'project_id' => 22,
            'upload_id' => $uploadId,
            'chunk_index' => 1,
            'total_chunks' => 2,
            'file_name' => 'sample.png',
            'file_type' => 'image/png',
            'file_size' => strlen($bytes)
        ], 7);

        $result = $media->completeChunkUpload(['upload_id' => $uploadId], 7);
        $localPath = dirname(__DIR__) . '/' . ltrim(strval($result['file_path'] ?? ''), '/');

        assertSameValue('image', $result['file_type'], 'assembled PNG should be stored as image');
        assertTrueCondition(file_exists($localPath), 'assembled media file should exist on disk');
        assertSameValue($bytes, file_get_contents($localPath), 'assembled file should contain the chunk sequence');
        assertCountValue(1, findInsertCalls($db, 'media_files'), 'media_files should be inserted once after assembly');
        assertCountValue(1, findInsertCalls($db, 'timeline'), 'timeline should be inserted once after assembly');
        assertTrueCondition(!is_dir(UPLOAD_TMP_DIR . '/' . $uploadId), 'temporary chunk directory should be removed after completion');

        cleanupFixtureFile($localPath);
    } finally {
        cleanupUploadedFile($chunk1);
        cleanupUploadedFile($chunk2);
        @rmdir(UPLOAD_TMP_DIR . '/' . $uploadId);
    }
});

// Media::getChunkUploadStatus が受信済みチャンク一覧と推奨チャンクサイズを返すことをconfirmationする。
$runner->test('Media chunk upload status returns received chunks for resumable uploads', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'SELECT * FROM projects WHERE id = ?',
        ['id' => 23, 'created_by' => 7]
    );

    $media = new Media($db);
    $uploadId = 'chunktest_status_01';
    $chunk = createUploadedFile('status-part.bin', 'video/mp4', 'ABCDEFGH');

    try {
        $media->uploadMediaChunk($chunk, [
            'project_id' => 23,
            'upload_id' => $uploadId,
            'chunk_index' => 0,
            'total_chunks' => 3,
            'chunk_size' => 8,
            'file_name' => 'status.mp4',
            'file_type' => 'video/mp4',
            'file_size' => 24
        ], 7);

        $status = $media->getChunkUploadStatus(['upload_id' => $uploadId], 7);

        assertSameValue(true, $status['exists'], 'status should report an existing upload');
        assertSameValue([0], $status['received_chunks'], 'received chunks should include the uploaded index');
        assertSameValue(1, $status['received_count'], 'received chunk count should match the uploaded chunk');
        assertTrueCondition(intval($status['recommended_chunk_size'] ?? 0) > 0, 'recommended chunk size should be returned');
        assertSameValue(8, intval($status['chunk_size'] ?? 0), 'stored chunk size should be preserved');
    } finally {
        cleanupUploadedFile($chunk);
        cleanupFixtureFile(UPLOAD_TMP_DIR . '/' . $uploadId . '/chunk_000000.part');
        cleanupFixtureFile(UPLOAD_TMP_DIR . '/' . $uploadId . '/meta.json');
        @rmdir(UPLOAD_TMP_DIR . '/' . $uploadId);
    }
});

// Media::cancelChunkUpload が途中まで受信した一時チャンクを破棄できることをconfirmationする。
$runner->test('Media cancel chunk upload removes temporary chunk files', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'SELECT * FROM projects WHERE id = ?',
        ['id' => 23, 'created_by' => 7]
    );

    $media = new Media($db);
    $uploadId = 'chunktest_cancel_01';
    $chunk = createUploadedFile('part1.bin', 'video/mp4', 'AAAAA');

    try {
        $media->uploadMediaChunk($chunk, [
            'chunk_size' => 5,
            'project_id' => 23,
            'upload_id' => $uploadId,
            'chunk_index' => 0,
            'total_chunks' => 2,
            'file_name' => 'sample.mp4',
            'file_type' => 'video/mp4',
            'file_size' => 10
        ], 7);

        $result = $media->cancelChunkUpload(['upload_id' => $uploadId], 7);
        assertSameValue('分割Uploadを破棄しました。', $result['message'], 'cancel should acknowledge cleanup');
        assertTrueCondition(!is_dir(UPLOAD_TMP_DIR . '/' . $uploadId), 'temporary chunk directory should be deleted');
    } finally {
        cleanupUploadedFile($chunk);
        @rmdir(UPLOAD_TMP_DIR . '/' . $uploadId);
    }
});

// Subtitle::autoGenerateStub がSteps時刻から自動Subtitles下地を生成することをconfirmationする。
$runner->test('Subtitle auto stub generation follows step timing', function (): void {
    $db = new FakeDb();
    registerAdminActor($db, 7, 2);
    $db->whenFetchRowContains(
        'FROM projects WHERE id = ?',
        ['id' => 30, 'created_by' => 9, 'department_id' => 2, 'status' => 'draft', 'visibility' => 'department', 'approval_required' => 0, 'approval_status' => 'approved']
    );
    $db->whenFetchAllContains(
        'SELECT step_time, step_text FROM project_steps WHERE project_id = ? ORDER BY step_time ASC',
        [
            ['step_time' => 0.0, 'step_text' => '開始'],
            ['step_time' => 5.0, 'step_text' => 'confirmation']
        ]
    );

    $subtitleRows = [];
    $nextSubtitleId = 90;
    $db->whenInsert('project_subtitles', static function (array $data) use (&$subtitleRows, &$nextSubtitleId): int {
        $id = $nextSubtitleId++;
        $subtitleRows[$id] = ['id' => $id] + $data;
        return $id;
    });
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT * FROM project_subtitles WHERE id = ?'),
        static function (string $sql, array $params) use (&$subtitleRows) {
            return $subtitleRows[intval($params[0] ?? 0)] ?? false;
        }
    );

    $subtitle = new Subtitle($db);
    $result = $subtitle->autoGenerateStub(30, 7, 'ja');

    assertCountValue(2, $result, 'two subtitles should be generated from two steps');
    assertSameValue('開始', $result[0]['subtitle_text'], 'first subtitle text should come from the first step');
    assertSameValue(4.8, $result[0]['end_time'], 'first subtitle end should stop shortly before the next step');
    assertSameValue(7.8, $result[1]['end_time'], 'last subtitle should fall back to the stub default duration minus lead-out');
    assertTrueCondition(
        count(array_filter(
            $db->deleteCalls,
            static fn(array $entry): bool => $entry['table'] === 'project_subtitles' && $entry['params'] === [30, 'auto_stub']
        )) === 1,
        'existing auto_stub subtitles should be cleared before regeneration'
    );
});

// AiProcedureService::buildStepCandidatesFromSegments がSubtitlesセグメントを実務向けステップへ統合することをconfirmationする。
$runner->test('AiProcedureService builds concise ordered step candidates from transcript segments', function (): void {
    $segments = [
        ['start' => 0.0, 'end' => 1.8, 'text' => 'えーと 作業subjectをconfirmationします'],
        ['start' => 2.0, 'end' => 3.9, 'text' => '異常がないかを見ます。'],
        ['start' => 6.2, 'end' => 7.4, 'text' => '次に 設定値を入力します'],
        ['start' => 7.6, 'end' => 9.0, 'text' => 'Saveボタンを押します。']
    ];
    $sceneHints = [5.9];

    $steps = AiProcedureService::buildStepCandidatesFromSegments($segments, $sceneHints);

    assertTrueCondition(count($steps) >= 2, 'segments should be grouped into at least two practical steps');
    assertSameValue(0.0, $steps[0]['step_time'], 'first step should start from the first segment');
    assertTrueCondition(
        str_contains($steps[0]['step_text'], '作業subjectをconfirmationします'),
        'first step text should keep the main instruction'
    );
    assertTrueCondition(
        str_contains($steps[count($steps) - 1]['step_text'], 'Saveボタンを押します'),
        'last step should include the final operation wording'
    );
});

// AiProcedureService::generateProjectDraft が既存Stepsを上書きし、StepsとSubtitlesを返すことをconfirmationする。
$runner->test('AiProcedureService generates and stores AI step drafts for a project', function (): void {
    $db = new FakeDb();
    registerAdminActor($db, 7, 2);

    $db->whenFetchRowContains(
        'FROM projects WHERE id = ?',
        ['id' => 55, 'created_by' => 9, 'department_id' => 2, 'status' => 'draft', 'visibility' => 'department', 'approval_required' => 0, 'approval_status' => 'approved']
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT * FROM media_files WHERE id = ? AND project_id = ?'),
        ['id' => 501, 'project_id' => 55, 'file_type' => 'video', 'file_path' => '/uploads/help_samples/help_ops_03_editor.mp4']
    );
    $db->whenFetchRowContains(
        'SELECT COALESCE(MAX(sort_order), 0) AS max_order FROM project_steps WHERE project_id = ?',
        ['max_order' => 0]
    );

    $stepRows = [];
    $nextStepId = 900;
    $db->whenInsert('project_steps', static function (array $data) use (&$stepRows, &$nextStepId): int {
        $id = $nextStepId++;
        $stepRows[$id] = ['id' => $id] + $data;
        return $id;
    });
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT * FROM project_steps WHERE id = ?'),
        static function (string $sql, array $params) use (&$stepRows) {
            return $stepRows[intval($params[0] ?? 0)] ?? false;
        }
    );
    $db->whenFetchAllContains(
        'SELECT * FROM project_steps WHERE project_id = ? ORDER BY sort_order ASC, step_time ASC, id ASC',
        static function (string $sql, array $params) use (&$stepRows): array {
            $rows = array_values($stepRows);
            usort($rows, static fn(array $a, array $b): int => (intval($a['sort_order']) <=> intval($b['sort_order'])));
            return $rows;
        }
    );
    $db->whenFetchAllContains(
        'SELECT * FROM project_subtitles WHERE project_id = ? ORDER BY language_code, start_time, id',
        [
            ['id' => 701, 'project_id' => 55, 'language_code' => 'ja', 'start_time' => 0.0, 'end_time' => 2.2, 'subtitle_text' => 'subjectをconfirmationします'],
            ['id' => 702, 'project_id' => 55, 'language_code' => 'ja', 'start_time' => 4.0, 'end_time' => 5.8, 'subtitle_text' => '設定値を入力してSaveします']
        ]
    );

    $service = new TestAiProcedureService($db);
    $service->mockSegments = [
        ['start' => 0.0, 'end' => 2.2, 'text' => 'subjectをconfirmationします'],
        ['start' => 4.0, 'end' => 5.8, 'text' => '設定値を入力してSaveします']
    ];
    $service->mockSceneHints = [3.9];

    $result = $service->generateProjectDraft(55, 7, 'ja', 501, true);

    assertSameValue(501, $result['media_id'], 'selected video id should be echoed in the response');
    assertTrueCondition(intval($result['step_count']) >= 2, 'at least two steps should be drafted from separated segments');
    assertSameValue(2, count($result['subtitles']), 'response should include project subtitles for editor refresh');
    assertTrueCondition(
        count(array_filter(
            $db->deleteCalls,
            static fn(array $entry): bool => $entry['table'] === 'project_steps' && $entry['params'] === [55]
        )) === 1,
        'overwrite mode should clear existing project steps before insert'
    );
    assertSameValue(7, intval($db->insertCalls[0]['data']['created_by'] ?? 0), 'created_by should record the operator id');
});

// ProcedureSynthesisService が締め定型句だけの発話をSteps化しないことをconfirmationする。
$runner->test('ProcedureSynthesisService excludes boilerplate-only transcript blocks', function (): void {
    $service = new ProcedureSynthesisService();
    $result = $service->synthesize([
        'video_type' => 'lecture_or_explanation',
        'analysis_mode' => 'audio_driven',
        'transcript_segments' => [
            ['start' => 1.0, 'end' => 2.5, 'text' => 'ご視聴ありがとうございました'],
            ['start' => 2.7, 'end' => 3.4, 'text' => '以上です']
        ],
        'filtered_transcript_segments' => [
            ['start' => 1.0, 'end' => 2.5, 'text' => 'ご視聴ありがとうございました'],
            ['start' => 2.7, 'end' => 3.4, 'text' => '以上です']
        ],
        'scene_analysis' => ['scene_hints' => [1.0], 'frame_samples' => []],
        'action_events' => [],
        'ocr_segments' => []
    ]);

    assertSameValue(0, count($result['steps'] ?? []), 'boilerplate-only transcript should not become procedure steps');
});

// ProcedureSynthesisService がPC操作向けの実務Titleを生成できることをconfirmationする。
$runner->test('ProcedureSynthesisService builds concrete desktop operation titles', function (): void {
    $service = new ProcedureSynthesisService();
    $result = $service->synthesize([
        'video_type' => 'desktop_operation',
        'analysis_mode' => 'screen_driven',
        'transcript_segments' => [
            ['start' => 0.8, 'end' => 2.1, 'text' => '顧客一覧画面を開いてsubjectを選択します'],
            ['start' => 2.3, 'end' => 4.1, 'text' => 'Contentを入力してSaveします']
        ],
        'filtered_transcript_segments' => [
            ['start' => 0.8, 'end' => 2.1, 'text' => '顧客一覧画面を開いてsubjectを選択します'],
            ['start' => 2.3, 'end' => 4.1, 'text' => 'Contentを入力してSaveします']
        ],
        'scene_analysis' => [
            'scene_hints' => [0.8, 2.5],
            'frame_samples' => [
                ['time' => 0.9, 'delta' => 0.3, 'thumbnail_path' => '/uploads/project_1/ai_thumbs/a.jpg'],
                ['time' => 2.7, 'delta' => 0.4, 'thumbnail_path' => '/uploads/project_1/ai_thumbs/b.jpg']
            ]
        ],
        'action_events' => [
            ['time' => 2.6, 'score' => 0.7, 'type' => 'state_change']
        ],
        'ocr_segments' => [
            ['time' => 0.9, 'text' => '顧客一覧 Save', 'confidence' => 0.75]
        ]
    ]);

    assertTrueCondition(count($result['steps'] ?? []) >= 1, 'desktop sample should produce at least one step');
    $firstTitle = strval($result['steps'][0]['title'] ?? '');
    assertTrueCondition(
        (mb_strpos($firstTitle, '開く', 0, 'UTF-8') !== false)
        || (mb_strpos($firstTitle, '選択', 0, 'UTF-8') !== false)
        || (mb_strpos($firstTitle, '入力', 0, 'UTF-8') !== false),
        'desktop title should include actionable verb'
    );
});

// desktop_operation では現場作業語の候補を main_steps に採用しないことをconfirmationする。
$runner->test('ProcedureSynthesisService keeps field vocabulary out of desktop main steps', function (): void {
    $service = new ProcedureSynthesisService();
    $result = $service->synthesize([
        'video_type' => 'desktop_operation',
        'analysis_mode' => 'mixed',
        'project_title' => '郵便物・荷物受入記録',
        'transcript_segments' => [
            ['start' => 1.0, 'end' => 3.0, 'text' => '作業subjectをconfirmationして所定位置で固定Statusと安全confirmationを行います']
        ],
        'filtered_transcript_segments' => [
            ['start' => 1.0, 'end' => 3.0, 'text' => '作業subjectをconfirmationして所定位置で固定Statusと安全confirmationを行います']
        ],
        'scene_analysis' => [
            'scene_hints' => [1.0],
            'frame_samples' => [
                ['time' => 1.1, 'delta' => 0.33]
            ]
        ],
        'action_events' => [],
        'ocr_segments' => []
    ]);

    $main = is_array($result['main_steps'] ?? null) ? $result['main_steps'] : [];
    $joined = implode(' ', array_map(static function (array $step): string {
        return trim(strval(($step['title'] ?? '') . ' ' . ($step['description'] ?? '')));
    }, $main));

    assertSameValue(0, count($main), 'desktop main steps should reject generic field-like candidates');
    assertTrueCondition(mb_strpos($joined, '所定位置', 0, 'UTF-8') === false, 'desktop main steps must not contain field phrase 所定位置');
    assertTrueCondition(mb_strpos($joined, '固定Status', 0, 'UTF-8') === false, 'desktop main steps must not contain field phrase 固定Status');
    assertTrueCondition(mb_strpos($joined, '安全confirmation', 0, 'UTF-8') === false, 'desktop main steps must not contain field phrase 安全confirmation');
});

// desktop_operation では UI語を含まない抽象候補を main_steps へ採用しないことをconfirmationする。
$runner->test('ProcedureSynthesisService rejects abstract desktop candidates without UI terms', function (): void {
    $service = new ProcedureSynthesisService();
    $result = $service->synthesize([
        'video_type' => 'desktop_operation',
        'analysis_mode' => 'audio_driven',
        'project_title' => '日常業務',
        'transcript_segments' => [
            ['start' => 2.0, 'end' => 4.4, 'text' => '必要な処理を実施してsubjectのStatusをconfirmationします']
        ],
        'filtered_transcript_segments' => [
            ['start' => 2.0, 'end' => 4.4, 'text' => '必要な処理を実施してsubjectのStatusをconfirmationします']
        ],
        'scene_analysis' => [
            'scene_hints' => [2.0],
            'frame_samples' => [
                ['time' => 2.1, 'delta' => 0.30]
            ]
        ],
        'action_events' => [],
        'ocr_segments' => []
    ]);

    assertSameValue(0, count($result['main_steps'] ?? []), 'abstract desktop text without UI evidence should not be auto-adopted');
    assertTrueCondition(count($result['review_candidates'] ?? []) >= 1, 'abstract desktop candidate should remain as review candidate');
});

// low confidence 候補を main_steps へ採用せず review_candidates に分離することをconfirmationする。
$runner->test('ProcedureSynthesisService routes low confidence candidates to review list', function (): void {
    $service = new ProcedureSynthesisService();
    $result = $service->synthesize([
        'video_type' => 'desktop_operation',
        'analysis_mode' => 'screen_driven',
        'project_title' => '郵便物受入',
        'transcript_segments' => [
            ['start' => 0.5, 'end' => 1.2, 'text' => 'Save']
        ],
        'filtered_transcript_segments' => [
            ['start' => 0.5, 'end' => 1.2, 'text' => 'Save']
        ],
        'scene_analysis' => [
            'scene_hints' => [0.5],
            'frame_samples' => [
                ['time' => 0.6, 'delta' => 0.02]
            ]
        ],
        'action_events' => [],
        'ocr_segments' => []
    ]);

    $main = is_array($result['main_steps'] ?? null) ? $result['main_steps'] : [];
    $review = is_array($result['review_candidates'] ?? null) ? $result['review_candidates'] : [];
    $hasLowConfidenceReason = false;
    foreach ($review as $candidate) {
        $reasons = is_array($candidate['review_reasons'] ?? null) ? $candidate['review_reasons'] : [];
        if (in_array('low_confidence', $reasons, true)) {
            $hasLowConfidenceReason = true;
            break;
        }
    }

    assertSameValue(0, count($main), 'low confidence candidates should not enter main steps');
    assertTrueCondition(!empty($review), 'low confidence candidates should be available in review list');
    assertTrueCondition($hasLowConfidenceReason, 'review candidate should include low_confidence reason');
});

// desktop_operation でOCR語がある場合はUI語彙をTitleへ優先反映することをconfirmationする。
$runner->test('ProcedureSynthesisService prioritizes OCR UI terms for desktop titles', function (): void {
    $service = new ProcedureSynthesisService();
    $result = $service->synthesize([
        'video_type' => 'desktop_operation',
        'analysis_mode' => 'screen_driven',
        'project_title' => '日常業務 郵便物・荷物受入記録',
        'transcript_segments' => [
            ['start' => 0.5, 'end' => 2.0, 'text' => '郵便物と荷物の受入記録画面を開いて入力します'],
            ['start' => 2.2, 'end' => 4.0, 'text' => '入力後に登録してSaveします']
        ],
        'filtered_transcript_segments' => [
            ['start' => 0.5, 'end' => 2.0, 'text' => '郵便物と荷物の受入記録画面を開いて入力します'],
            ['start' => 2.2, 'end' => 4.0, 'text' => '入力後に登録してSaveします']
        ],
        'scene_analysis' => [
            'scene_hints' => [0.5, 2.2],
            'frame_samples' => [
                ['time' => 0.6, 'delta' => 0.42],
                ['time' => 2.3, 'delta' => 0.47]
            ]
        ],
        'action_events' => [],
        'ocr_segments' => [
            ['time' => 0.7, 'text' => '郵便物 荷物 受入記録 一覧 Save 登録', 'confidence' => 0.84]
        ]
    ]);

    $main = is_array($result['main_steps'] ?? null) ? $result['main_steps'] : [];
    assertTrueCondition(!empty($main), 'desktop OCR-rich sample should produce main steps');
    $title = strval($main[0]['title'] ?? '');
    $containsUiWord = (mb_strpos($title, '郵便物', 0, 'UTF-8') !== false)
        || (mb_strpos($title, '荷物', 0, 'UTF-8') !== false)
        || (mb_strpos($title, '受入記録', 0, 'UTF-8') !== false);
    assertTrueCondition($containsUiWord, 'desktop title should include OCR-derived UI vocabulary');
});

// desktop_operation の受入記録系案subjectで main_steps が具体的な業務フローになることをconfirmationする。
$runner->test('ProcedureSynthesisService builds concrete fallback desktop flow for record entry projects', function (): void {
    $service = new ProcedureSynthesisService();
    $result = $service->synthesize([
        'video_type' => 'desktop_operation',
        'analysis_mode' => 'screen_driven',
        'project_title' => '日常業務 郵便物・荷物受入記録',
        'transcript_segments' => [],
        'filtered_transcript_segments' => [],
        'scene_analysis' => [
            'duration' => 60.0,
            'scene_hints' => [2.0, 18.0, 40.0],
            'frame_samples' => [
                ['time' => 2.0, 'delta' => 0.05, 'thumbnail_path' => '/uploads/project_1/ai_thumbs/a.jpg'],
                ['time' => 18.0, 'delta' => 0.07, 'thumbnail_path' => '/uploads/project_1/ai_thumbs/b.jpg'],
                ['time' => 40.0, 'delta' => 0.06, 'thumbnail_path' => '/uploads/project_1/ai_thumbs/c.jpg']
            ],
            'visual_events' => [],
            'ui_density' => 0.56,
            'text_density' => 0.64
        ],
        'action_events' => [],
        'ocr_segments' => [
            ['time' => 2.1, 'text' => '荷物 受入 一覧', 'confidence' => 0.46, 'screen_state_hint' => 'unknown', 'terms' => ['荷物', '受入', '一覧']]
        ],
        'ocr_stable_terms' => ['荷物', '受入', '一覧']
    ]);

    $titles = array_map(static function (array $step): string {
        return strval($step['title'] ?? '');
    }, (array)($result['main_steps'] ?? []));

    assertSameValue('ok', strval($result['status'] ?? ''), 'record entry desktop sample should reach ok status');
    assertTrueCondition(in_array('郵便物・荷物受入記録画面を開く', $titles, true), 'desktop flow should include opening the record screen');
    assertTrueCondition(in_array('subject記録を選択する', $titles, true), 'desktop flow should include selecting target record');
    assertTrueCondition(in_array('郵便物・荷物受入記録の項目を入力する', $titles, true), 'desktop flow should include editing record fields');
    assertTrueCondition(in_array('Saveresultをconfirmationする', $titles, true), 'desktop flow should include confirming save result');
});

// desktop_operation の印刷案subjectで印刷フローが main_steps に乗ることをconfirmationする。
$runner->test('ProcedureSynthesisService builds concrete fallback desktop flow for print projects', function (): void {
    $service = new ProcedureSynthesisService();
    $result = $service->synthesize([
        'video_type' => 'desktop_operation',
        'analysis_mode' => 'screen_driven',
        'project_title' => '勤怠システム 出勤簿作成 印刷',
        'transcript_segments' => [],
        'filtered_transcript_segments' => [],
        'scene_analysis' => [
            'duration' => 67.0,
            'scene_hints' => [4.0, 20.0, 52.0],
            'frame_samples' => [
                ['time' => 4.0, 'delta' => 0.08],
                ['time' => 20.0, 'delta' => 0.09],
                ['time' => 52.0, 'delta' => 0.08]
            ],
            'visual_events' => [],
            'ui_density' => 0.51,
            'text_density' => 0.59
        ],
        'action_events' => [],
        'ocr_segments' => [
            ['time' => 4.2, 'text' => '出勤簿 期間 一覧 印刷', 'confidence' => 0.44, 'screen_state_hint' => 'print', 'terms' => ['出勤簿', '期間', '一覧', '印刷']]
        ],
        'ocr_stable_terms' => ['出勤簿', '期間', '一覧', '印刷']
    ]);

    $titles = array_map(static function (array $step): string {
        return strval($step['title'] ?? '');
    }, (array)($result['main_steps'] ?? []));

    assertSameValue('ok', strval($result['status'] ?? ''), 'print desktop sample should reach ok status');
    assertTrueCondition(in_array('出勤簿画面を開く', $titles, true), 'print flow should include opening the screen');
    assertTrueCondition(in_array('subject期間を選択する', $titles, true), 'print flow should include selecting period');
    assertTrueCondition(in_array('出勤簿を作成する', $titles, true), 'print flow should include creating the report');
    assertTrueCondition(in_array('出勤簿を印刷する', $titles, true), 'print flow should include printing the report');
});

// desktop_operation で根拠不足の場合は insufficient_evidence を返すことをconfirmationする。
$runner->test('ProcedureSynthesisService returns insufficient_evidence for weak desktop evidence', function (): void {
    $service = new ProcedureSynthesisService();
    $result = $service->synthesize([
        'video_type' => 'desktop_operation',
        'analysis_mode' => 'mixed',
        'project_title' => '日常業務',
        'transcript_segments' => [],
        'filtered_transcript_segments' => [],
        'scene_analysis' => ['scene_hints' => [], 'frame_samples' => []],
        'action_events' => [],
        'ocr_segments' => []
    ]);

    assertSameValue('insufficient_evidence', strval($result['status'] ?? ''), 'desktop weak evidence should return insufficient_evidence');
    assertSameValue(0, count($result['main_steps'] ?? []), 'insufficient_evidence should not include main steps');
    assertTrueCondition(
        str_contains(strval($result['message'] ?? ''), 'evidence'),
        'insufficient_evidence response should include human-readable reason'
    );
});

// field_work の玉揚げ動画で、機台回収フローが main_steps に乗ることをconfirmationする。
$runner->test('ProcedureSynthesisService builds concrete machine-line doffing steps for field videos', function (): void {
    $service = new ProcedureSynthesisService();
    $result = $service->synthesize([
        'video_type' => 'field_work',
        'analysis_mode' => 'screen_driven',
        'project_title' => 'Assembly上段玉揚げ',
        'domain_category' => 'machine_line_doffing',
        'domain_terms' => ['Assembly', '玉揚げ', '上段'],
        'transcript_segments' => [],
        'filtered_transcript_segments' => [],
        'scene_analysis' => [
            'duration' => 32.0,
            'scene_hints' => [1.0, 11.0, 21.0, 29.0],
            'frame_samples' => [
                ['time' => 1.0, 'delta' => 0.12, 'thumbnail_path' => '/uploads/project_34/ai_thumbs/1.jpg'],
                ['time' => 11.2, 'delta' => 0.24, 'thumbnail_path' => '/uploads/project_34/ai_thumbs/2.jpg'],
                ['time' => 21.1, 'delta' => 0.28, 'thumbnail_path' => '/uploads/project_34/ai_thumbs/3.jpg'],
                ['time' => 29.0, 'delta' => 0.18, 'thumbnail_path' => '/uploads/project_34/ai_thumbs/4.jpg'],
            ],
            'visual_events' => [],
        ],
        'action_events' => [
            ['time' => 1.0, 'type' => 'machine_position_check', 'score' => 0.79],
            ['time' => 11.2, 'type' => 'bobbin_remove', 'score' => 0.84],
            ['time' => 21.1, 'type' => 'carrier_align', 'score' => 0.81],
            ['time' => 29.0, 'type' => 'line_finish_check', 'score' => 0.76],
        ],
        'ocr_segments' => [],
    ]);

    $titles = array_map(static function (array $step): string {
        return strval($step['title'] ?? '');
    }, (array)($result['main_steps'] ?? []));

    assertSameValue('ok', strval($result['status'] ?? ''), 'machine-line doffing sample should reach ok status');
    assertTrueCondition(in_array('玉を回収ケースへ取り外す', $titles, true), 'field flow should include removing bobbins');
    assertTrueCondition(in_array('取り残しと機台Statusをconfirmationする', $titles, true), 'field flow should include post-check step');
});

// field_work のヘギ移動動画で、搬送フローが main_steps に乗ることをconfirmationする。
$runner->test('ProcedureSynthesisService builds concrete hegi transport steps for field videos', function (): void {
    $service = new ProcedureSynthesisService();
    $result = $service->synthesize([
        'video_type' => 'field_work',
        'analysis_mode' => 'screen_driven',
        'project_title' => '上段ヘギ移動',
        'domain_category' => 'hegi_transport',
        'domain_terms' => ['ヘギ', '移動', '上段'],
        'transcript_segments' => [],
        'filtered_transcript_segments' => [],
        'scene_analysis' => [
            'duration' => 24.0,
            'scene_hints' => [0.8, 7.2, 15.4, 21.6],
            'frame_samples' => [
                ['time' => 0.8, 'delta' => 0.10],
                ['time' => 7.2, 'delta' => 0.20],
                ['time' => 15.4, 'delta' => 0.26],
                ['time' => 21.6, 'delta' => 0.14],
            ],
            'visual_events' => [],
        ],
        'action_events' => [
            ['time' => 0.8, 'type' => 'hegi_prepare', 'score' => 0.76],
            ['time' => 7.2, 'type' => 'hegi_load', 'score' => 0.82],
            ['time' => 15.4, 'type' => 'hegi_move', 'score' => 0.84],
            ['time' => 21.6, 'type' => 'hegi_check', 'score' => 0.77],
        ],
        'ocr_segments' => [],
    ]);

    $titles = array_map(static function (array $step): string {
        return strval($step['title'] ?? '');
    }, (array)($result['main_steps'] ?? []));

    assertSameValue('ok', strval($result['status'] ?? ''), 'hegi transport sample should reach ok status');
    assertTrueCondition(in_array('ヘギを台車または搬送位置へ載せる', $titles, true), 'field flow should include loading the hegi');
    assertTrueCondition(in_array('ヘギを次工程へ移動する', $titles, true), 'field flow should include transport step');
});

// はた結び動画で、糸結びフローが main_steps に乗ることをconfirmationする。
$runner->test('ProcedureSynthesisService builds concrete yarn-knotting steps for textile instruction videos', function (): void {
    $service = new ProcedureSynthesisService();
    $result = $service->synthesize([
        'video_type' => 'field_work',
        'analysis_mode' => 'mixed',
        'project_title' => 'はた結び',
        'domain_category' => 'yarn_knotting',
        'domain_terms' => ['はた結び', '糸', '結び目', '元の糸', '継ぎ足す糸'],
        'transcript_segments' => [
            ['start' => 0.6, 'end' => 2.4, 'text' => '元の糸と継ぎ足す糸を重ねてはた結びします'],
        ],
        'filtered_transcript_segments' => [
            ['start' => 0.6, 'end' => 2.4, 'text' => '元の糸と継ぎ足す糸を重ねてはた結びします'],
        ],
        'scene_analysis' => [
            'duration' => 12.0,
            'scene_hints' => [0.5, 3.0, 6.0, 9.2],
            'frame_samples' => [
                ['time' => 0.5, 'delta' => 0.14],
                ['time' => 3.0, 'delta' => 0.21],
                ['time' => 6.0, 'delta' => 0.29],
                ['time' => 9.2, 'delta' => 0.18],
            ],
            'visual_events' => [],
        ],
        'action_events' => [
            ['time' => 0.5, 'type' => 'thread_prepare', 'score' => 0.79],
            ['time' => 3.0, 'type' => 'thread_overlap', 'score' => 0.84],
            ['time' => 6.0, 'type' => 'thread_tie', 'score' => 0.88],
            ['time' => 9.2, 'type' => 'thread_check', 'score' => 0.83],
        ],
        'ocr_segments' => [
            ['time' => 0.7, 'text' => '元の糸 継ぎ足す糸 はた結び', 'confidence' => 0.72, 'terms' => ['元の糸', '継ぎ足す糸', 'はた結び']],
        ],
    ]);

    $titles = array_map(static function (array $step): string {
        return strval($step['title'] ?? '');
    }, (array)($result['main_steps'] ?? []));

    assertSameValue('ok', strval($result['status'] ?? ''), 'yarn-knotting sample should reach ok status');
    assertTrueCondition(in_array('はた結びで糸を結ぶ', $titles, true), 'textile flow should include the knotting step');
    assertTrueCondition(in_array('結び目と糸の通りをconfirmationする', $titles, true), 'textile flow should include result check');
});

// machine_operation で操作盤フローが main_steps に乗ることをconfirmationする。
$runner->test('ProcedureSynthesisService builds machine-operation panel steps', function (): void {
    $service = new ProcedureSynthesisService();
    $result = $service->synthesize([
        'video_type' => 'machine_operation',
        'analysis_mode' => 'mixed',
        'project_title' => '設備起動 操作盤',
        'domain_category' => 'machine_panel_operation',
        'domain_terms' => ['操作盤', 'ランプ', '起動', 'Stop', '設定'],
        'transcript_segments' => [
            ['start' => 1.0, 'end' => 2.2, 'text' => '操作盤で設定をconfirmationして起動します'],
        ],
        'filtered_transcript_segments' => [
            ['start' => 1.0, 'end' => 2.2, 'text' => '操作盤で設定をconfirmationして起動します'],
        ],
        'scene_analysis' => [
            'duration' => 18.0,
            'scene_hints' => [1.0, 5.0, 10.5, 15.4],
            'frame_samples' => [
                ['time' => 1.0, 'delta' => 0.12],
                ['time' => 5.0, 'delta' => 0.19],
                ['time' => 10.5, 'delta' => 0.28],
                ['time' => 15.4, 'delta' => 0.16],
            ],
            'visual_events' => [],
        ],
        'action_events' => [
            ['time' => 1.0, 'type' => 'panel_precheck', 'score' => 0.77],
            ['time' => 5.0, 'type' => 'panel_setting', 'score' => 0.82],
            ['time' => 10.5, 'type' => 'panel_start_stop', 'score' => 0.85],
            ['time' => 15.4, 'type' => 'panel_indicator_check', 'score' => 0.83],
        ],
        'ocr_segments' => [
            ['time' => 1.3, 'text' => '操作盤 起動 ランプ', 'confidence' => 0.70, 'terms' => ['操作盤', '起動', 'ランプ']],
        ],
    ]);

    $titles = array_map(static function (array $step): string {
        return strval($step['title'] ?? '');
    }, (array)($result['main_steps'] ?? []));

    assertSameValue('ok', strval($result['status'] ?? ''), 'machine panel sample should reach ok status');
    assertTrueCondition(in_array('起動またはStop操作を行う', $titles, true), 'machine flow should include start/stop step');
    assertTrueCondition(in_array('ランプやdisplayをconfirmationする', $titles, true), 'machine flow should include indicator check');
});

// DomainVideoLexicon が外部JSONの会社プロファイルと辞書を読み込めることをconfirmationする。
$runner->test('DomainVideoLexicon loads company profiles and detects profile-specific context', function (): void {
    $profiles = DomainVideoLexicon::getCompanyProfiles();
    assertTrueCondition(isset($profiles['quality_demo']), 'quality_demo profile should be loaded from config');
    assertTrueCondition(isset($profiles['factory_demo']), 'factory_demo profile should be loaded from config');

    $detected = DomainVideoLexicon::detectCompanyProfile('DemoQuality 検品工程', ['整経 仕上げ']);
    assertSameValue('quality_demo', $detected, 'company profile detection should use external config terms');

    $contextTerms = DomainVideoLexicon::buildContextTerms('荷受 伝票confirmation', ['label 数量 在庫'], 'shipping_demo');
    assertTrueCondition(in_array('荷受', $contextTerms, true), 'context terms should include logistics term');
    assertTrueCondition(in_array('伝票', $contextTerms, true), 'context terms should include screen/business terms');
});

// SubtitleCorrectionService が専門語補正とStepsアライメントを返すことをconfirmationする。
$runner->test('SubtitleCorrectionService corrects domain terms and aligns subtitles to steps', function (): void {
    $service = new SubtitleCorrectionService();
    $result = $service->generate([
        'project_title' => 'はた結び',
        'video_type' => 'field_work',
        'company_profile' => 'factory_demo',
        'domain_category' => 'yarn_knotting',
        'domain_terms' => ['はた結び', '糸', '結び目'],
        'transcript_segments' => [
            ['start' => 0.6, 'end' => 2.4, 'text' => '元の糸と継ぎ足す糸を重ねて旗結びします'],
        ],
        'ocr_segments' => [
            ['time' => 0.8, 'text' => '元の糸 継ぎ足す糸 はた結び', 'terms' => ['元の糸', '継ぎ足す糸', 'はた結び']],
        ],
        'main_steps' => [
            [
                'step_time' => 0.5,
                'title' => 'はた結びで糸を結ぶ',
                'description' => 'はた結びのStepsで糸を結びます。',
                'evidence' => ['screen_state' => 'yarn_knotting', 'ocr_terms' => ['はた結び', '糸']],
                'confidence' => 0.88,
            ],
        ],
    ]);

    $subtitles = (array)($result['subtitle_candidates'] ?? []);
    assertSameValue(1, count($subtitles), 'subtitle service should generate one corrected subtitle');
    assertSameValue('元の糸と継ぎ足す糸を重ねてはた結びします', strval($subtitles[0]['text'] ?? ''), 'subtitle should normalize domain wording');
    assertSameValue(0, intval($subtitles[0]['speaker_action_alignment']['aligned_step_index'] ?? -1), 'subtitle should align to the nearest step');
});

// AiProcedureService::applyProjectDraft がAIメタ情報付きでSteps・Subtitlesを反映することをconfirmationする。
$runner->test('AiProcedureService applies preview analysis with ai metadata and subtitles', function (): void {
    $db = new FakeDb();
    registerAdminActor($db, 7, 2);
    $db->whenFetchRowContains(
        'FROM projects WHERE id = ?',
        ['id' => 88, 'created_by' => 9, 'department_id' => 2, 'status' => 'draft', 'visibility' => 'department', 'approval_required' => 0, 'approval_status' => 'approved']
    );
    $db->whenFetchRowContains(
        'SELECT * FROM project_ai_analysis_logs WHERE id = ? AND project_id = ?',
        [
            'id' => 3001,
            'project_id' => 88,
            'status' => 'success',
            'result_json' => json_encode([
                'video_type' => 'machine_operation',
                'analysis_mode' => 'mixed',
                'transcription_source' => 'stt',
                'pipeline_route' => 'B:speech+visual',
                'language_code' => 'ja',
                'steps' => [
                    [
                        'step_time' => 1.2,
                        'title' => '操作盤を設定する',
                        'description' => '操作盤で条subjectを設定しdisplayをconfirmationします。',
                        'step_text' => '操作盤を設定する：操作盤で条subjectを設定しdisplayをconfirmationします。',
                        'requires_review' => 0,
                        'confidence' => 0.81,
                        'source_mode' => 'mixed',
                        'thumbnail_path' => '/uploads/project_88/ai_thumbs/a.jpg',
                        'speech_confidence' => 0.7,
                        'visual_confidence' => 0.8,
                        'ocr_confidence' => 0.6,
                        'action_confidence' => 0.8
                    ]
                ],
                'subtitle_candidates' => [
                    ['start' => 1.2, 'end' => 2.8, 'text' => '操作盤を設定します']
                ]
            ], JSON_UNESCAPED_UNICODE)
        ]
    );
    $db->whenFetchRowContains(
        'SELECT COALESCE(MAX(sort_order), 0) AS max_order FROM project_steps WHERE project_id = ?',
        ['max_order' => 0]
    );
    $db->whenFetchAllContains(
        'SELECT * FROM project_steps WHERE project_id = ? ORDER BY sort_order ASC, step_time ASC, id ASC',
        []
    );
    $db->whenFetchAllContains(
        'SELECT * FROM project_subtitles WHERE project_id = ? ORDER BY language_code, start_time, id',
        []
    );

    $service = new AiProcedureService($db);
    $result = $service->applyProjectDraft(88, 7, 3001, 'replace', true);

    assertTrueCondition(!empty($result['success']), 'apply result should be successful');
    assertTrueCondition(
        count(array_filter(
            $db->deleteCalls,
            static fn(array $entry): bool => $entry['table'] === 'project_steps' && $entry['params'] === [88]
        )) === 1,
        'replace mode should delete previous project steps'
    );
    $stepInsert = array_values(array_filter($db->insertCalls, static fn(array $call): bool => $call['table'] === 'project_steps'));
    assertSameValue(1, count($stepInsert), 'one step should be inserted from analysis result');
    assertSameValue('操作盤を設定する', strval($stepInsert[0]['data']['ai_title'] ?? ''), 'ai_title should be stored');
    assertSameValue(0, intval($stepInsert[0]['data']['ai_requires_review'] ?? -1), 'ai_requires_review should be stored');
    $subtitleInsert = array_values(array_filter($db->insertCalls, static fn(array $call): bool => $call['table'] === 'project_subtitles'));
    assertSameValue(1, count($subtitleInsert), 'subtitle candidates should be inserted');
});

// AiProcedureService::applyProjectDraft が insufficient_evidence のresultを反映しないことをconfirmationする。
$runner->test('AiProcedureService rejects apply when analysis status is insufficient_evidence', function (): void {
    $db = new FakeDb();
    registerAdminActor($db, 7, 2);
    $db->whenFetchRowContains(
        'FROM projects WHERE id = ?',
        ['id' => 89, 'created_by' => 9, 'department_id' => 2, 'status' => 'draft', 'visibility' => 'department', 'approval_required' => 0, 'approval_status' => 'approved']
    );
    $db->whenFetchRowContains(
        'SELECT * FROM project_ai_analysis_logs WHERE id = ? AND project_id = ?',
        [
            'id' => 3002,
            'project_id' => 89,
            'status' => 'success',
            'result_json' => json_encode([
                'status' => 'insufficient_evidence',
                'message' => 'Reliable steps could not be generated automatically because the UI wording and operation targets did not provide enough evidence.',
                'can_apply' => false,
                'main_steps' => [],
                'review_candidates' => [
                    ['title' => 'subject画面をconfirmationする', 'confidence' => 0.35, 'review_reasons' => ['low_confidence']]
                ]
            ], JSON_UNESCAPED_UNICODE)
        ]
    );

    $service = new AiProcedureService($db);
    assertThrowsMessage(
        static fn() => $service->applyProjectDraft(89, 7, 3002, 'replace', true),
        'evidence',
        'insufficient_evidence analyses must never be auto-applied'
    );
});

// SttService::transcribeProjectMedia が設定未投入時に明示的な設定Errorを返すことをconfirmationする。
$runner->test('SttService reports missing configuration when local video exists', function (): void {
    $db = new FakeDb();
    registerAdminActor($db, 7, 2);
    $db->whenFetchRowContains(
        'FROM projects WHERE id = ?',
        ['id' => 40, 'created_by' => 9, 'department_id' => 2, 'status' => 'draft', 'visibility' => 'department', 'approval_required' => 0, 'approval_status' => 'approved']
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT * FROM media_files WHERE id = ? AND project_id = ?'),
        ['id' => 5, 'project_id' => 40, 'file_type' => 'video', 'file_path' => '/uploads/project_40/unit_test_stt.mp4']
    );

    $filePath = createFixtureFile('uploads/project_40/unit_test_stt.mp4', 'fake-video-data');
    try {
        $service = new SttService($db);
        assertThrowsMessage(
            static fn() => $service->transcribeProjectMedia(40, 5, 'ja', 7),
            'STT設定がありません',
            'missing STT settings should be reported before external calls'
        );
    } finally {
        cleanupFixtureFile($filePath);
    }
});

// KnowledgeAsset::uploadAttachment が危険な拡張子をSave前に拒否することをconfirmationする。
$runner->test('Knowledge attachments reject blocked executable extensions', function (): void {
    $db = new FakeDb();
    registerAdminActor($db, 7, 2);
    $db->whenFetchRowContains(
        'SELECT * FROM knowledge_assets WHERE id = ?',
        ['id' => 60, 'created_by' => 9, 'department_id' => 2, 'status' => 'draft', 'visibility' => 'department']
    );

    $asset = new KnowledgeAsset($db);
    assertThrowsMessage(
        static fn() => $asset->uploadAttachment([
            'name' => 'dangerous.php',
            'type' => 'application/x-php',
            'tmp_name' => __FILE__,
            'error' => UPLOAD_ERR_OK,
            'size' => 128
        ], 60, 7),
        '添付できません',
        'blocked extensions should not reach move_uploaded_file'
    );
});

// KnowledgeAsset::uploadAttachment が CLI テスト環境でもAttachmentsをSaveし、DB レコードを返すことをconfirmationする。
$runner->test('Knowledge attachments save files in CLI environments', function (): void {
    $db = new FakeDb();
    registerAdminActor($db, 7, 2);
    $db->whenFetchRowContains(
        'SELECT * FROM knowledge_assets WHERE id = ?',
        ['id' => 60, 'created_by' => 9, 'department_id' => 2, 'status' => 'draft', 'visibility' => 'department']
    );
    $db->whenFetchRow(
        static function (string $sql, array $params): bool {
            return str_contains($sql, 'SELECT * FROM knowledge_asset_attachments WHERE id = ?');
        },
        static function (string $sql, array $params, FakeDb $db): array {
            $insert = $db->insertCalls[array_key_last($db->insertCalls)] ?? ['data' => []];
            return ['id' => intval($params[0] ?? 1)] + $insert['data'];
        }
    );

    $uploaded = createUploadedFile('guide.txt', 'text/plain', 'knowledge attachment');
    $asset = new KnowledgeAsset($db);
    $result = null;
    $savedPath = '';

    try {
        $result = $asset->uploadAttachment($uploaded, 60, 7);
        $savedPath = dirname(__DIR__) . strval($db->insertCalls[0]['data']['file_path'] ?? '');

        assertSameValue('guide.txt', $result['file_name'], 'attachment response should keep the original file name');
        assertTrueCondition(file_exists($savedPath), 'saved attachment file should exist on disk');
        assertSameValue(
            'guide.txt',
            $db->insertCalls[0]['data']['file_name'] ?? '',
            'attachment insert should store the original file name'
        );
    } finally {
        cleanupUploadedFile($uploaded);
        cleanupFixtureFile($savedPath);
    }
});

// KnowledgeAsset::getAttachmentsByAsset が非公開ローカルパスの添付を保護付きダウンロード URL へ変換することをconfirmationする。
$runner->test('Knowledge attachments expose download urls for non-public local files', function (): void {
    $db = new FakeDb();
    registerAdminActor($db, 7, 2);
    $db->whenFetchRowContains(
        'SELECT * FROM knowledge_assets WHERE id = ?',
        ['id' => 60, 'created_by' => 9, 'department_id' => 2, 'status' => 'published', 'visibility' => 'department']
    );

    $localPath = createFixtureFile('tmp/unit_knowledge_private_attachment.txt', 'protected attachment');
    $db->whenFetchAllContains(
        'SELECT * FROM knowledge_asset_attachments WHERE asset_id = ?',
        [[
            'id' => 8,
            'asset_id' => 60,
            'file_name' => 'private.txt',
            'file_path' => $localPath,
            'mime_type' => 'text/plain',
            'file_size' => filesize($localPath) ?: 0,
            'created_at' => '2026-03-17 07:50:00'
        ]]
    );

    try {
        $asset = new KnowledgeAsset($db);
        $attachments = $asset->getAttachmentsByAsset(60, 7);

        assertSameValue(
            '/api/api.php?type=knowledge-files&id=8&action=download',
            $attachments[0]['file_path'] ?? '',
            'non-public local attachment should be exposed through the download endpoint'
        );
    } finally {
        cleanupFixtureFile($localPath);
    }
});

// KnowledgeAsset::deleteAttachment がローカル実ファイルとDBレコードを一緒にDeleteすることをconfirmationする。
$runner->test('Knowledge attachments delete the stored file and database row', function (): void {
    $db = new FakeDb();
    registerAdminActor($db, 7, 2);
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM knowledge_asset_attachments att'),
        [
            'id' => 8,
            'asset_id' => 60,
            'file_name' => 'memo.txt',
            'file_path' => '/uploads/knowledge_assets/asset_60/unit_test_delete.txt',
            'created_by' => 9,
            'department_id' => 2
        ]
    );

    $filePath = createFixtureFile('uploads/knowledge_assets/asset_60/unit_test_delete.txt', 'delete target');
    try {
        $asset = new KnowledgeAsset($db);
        $result = $asset->deleteAttachment(8, 7);

        assertSameValue('AttachmentsをDeleteしました。', $result['message'], 'deleteAttachment should report success');
        clearstatcache(true, $filePath);
        $remainingFiles = scandir(dirname($filePath)) ?: [];
        assertTrueCondition(
            !in_array(basename($filePath), $remainingFiles, true),
            'physical attachment file should be removed'
        );
        assertTrueCondition(
            count(array_filter(
                $db->deleteCalls,
                static fn(array $entry): bool => $entry['table'] === 'knowledge_asset_attachments' && $entry['params'] === [8]
            )) === 1,
            'attachment row should be deleted from the database'
        );
    } finally {
        cleanupFixtureFile($filePath);
    }
});

// Project::generateShareLink が共有URLとproject_sharesレコードを生成することをconfirmationする。
$runner->test('Project share link generation creates a public viewer URL', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'SELECT * FROM projects WHERE id = ?',
        ['id' => 70, 'title' => '共有manual', 'created_by' => 7, 'status'=>'published']
    );
    $db->whenFetchRowContains('SELECT id FROM project_shares WHERE project_id = ?', false);

    $project = new Project($db);
    $result = $project->generateShareLink(70, 7);

    assertTrueCondition(str_starts_with($result['share_url'], 'http://localhost/view.html?id=70&key='), 'share URL should point to the viewer screen');
    assertCountValue(1, findInsertCalls($db, 'project_shares'), 'a share row should be inserted when none exists');
});

// Project::getSharedProject が共有キーから本体・メディア・要素をまとめて返すことをconfirmationする。
$runner->test('Project shared fetch returns project data with media and elements', function (): void {
    $db = new FakeDb();
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM project_shares ps') && str_contains($sql, 'JOIN projects p'),
        ['share_key' => 'share-key', 'project_id' => 70, 'title' => '共有manual', 'expiry_date' => '2099-01-01 00:00:00']
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM projects p') && !str_contains($sql, 'project_shares'),
        ['id' => 70, 'title' => '共有manual', 'creator_name' => 'admin', 'status'=>'published']
    );
    $fixturePath = createFixtureFile('uploads/project_70/share_clip.mp4', 'fake shared media');
    try {
        $db->whenFetchAllContains(
            'SELECT * FROM media_files WHERE project_id = ?',
            [[
                'id' => 1,
                'project_id' => 70,
                'file_name' => 'clip.mp4',
                'file_path' => '/uploads/project_70/share_clip.mp4',
                'file_type' => 'video'
            ]]
        );
        $db->whenFetchAllContains(
            'SELECT * FROM elements WHERE project_id = ?',
            [['id' => 2, 'element_type' => 'text', 'content' => '注意']]
        );

        $project = new Project($db);
        $result = $project->getSharedProject('share-key');

        assertSameValue('共有manual', $result['title'], 'shared project title should be returned');
        assertSameValue('clip.mp4', $result['media'][0]['file_name'], 'shared project should include media');
        assertSameValue('share-key', $result['share_info']['share_key'], 'shared project should include share metadata');
    } finally {
        cleanupFixtureFile($fixturePath);
    }
});

// Project::getSharedProject が欠損メディアを除外し、警告情報を返すことをconfirmationする。
$runner->test('Project shared fetch flags missing media files without returning stale rows', function (): void {
    $db = new FakeDb();
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM project_shares ps') && str_contains($sql, 'JOIN projects p'),
        ['share_key' => 'share-missing', 'project_id' => 71, 'title' => '欠損manual', 'expiry_date' => '2099-01-01 00:00:00']
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM projects p') && !str_contains($sql, 'project_shares'),
        ['id' => 71, 'title' => '欠損manual', 'creator_name' => 'admin', 'status'=>'published']
    );
    $db->whenFetchRowContains('SELECT title FROM projects WHERE id = ?', ['title' => '欠損manual']);
    $db->whenFetchAllContains(
        'SELECT * FROM media_files WHERE project_id = ?',
        [[
            'id' => 7,
            'project_id' => 71,
            'file_name' => 'missing.mp4',
            'file_path' => '/uploads/project_71/missing.mp4',
            'file_type' => 'video'
        ]]
    );
    $db->whenFetchAllContains('SELECT * FROM elements WHERE project_id = ?', []);

    $project = new Project($db);
    $result = $project->getSharedProject('share-missing');

    assertSameValue([], $result['media'], 'missing media rows should not be returned to the viewer');
    assertSameValue(1, intval($result['missing_media_count'] ?? 0), 'viewer payload should report one missing media row');
    assertSameValue('missing.mp4', $result['missing_media_files'][0]['file_name'] ?? '', 'missing file name should be exposed for diagnostics');
});

// Project::downloadProjectAsHTML が共有キー経由のダウンロードHTMLを生成できることをconfirmationする。
$runner->test('Project HTML download renders exported markup for shared projects', function (): void {
    $db = new FakeDb();
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT ps.project_id') && str_contains($sql, 'project_shares ps'),
        ['project_id' => 70]
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM projects p') && !str_contains($sql, 'project_shares'),
        ['id' => 70, 'title' => '共有manual', 'description' => '説明文', 'creator_name' => 'admin']
    );
    $db->whenFetchAllContains('SELECT * FROM media_files WHERE project_id = ?', []);
    $db->whenFetchAllContains('SELECT * FROM elements WHERE project_id = ?', []);

    $project = new Project($db);
    ob_start();
    $project->downloadProjectAsHTML(70, 'share-key');
    $html = ob_get_clean();

    assertTrueCondition(str_contains($html, '<title>共有manual - manual</title>'), 'downloaded HTML should contain the project title');
    assertTrueCondition(str_contains($html, '説明文'), 'downloaded HTML should include the project description');
});

// Project::downloadProjectQrLabelSheet がA4 4面のQRlabelHTMLを生成できることをconfirmationする。
$runner->test('Project QR label download renders printable label sheet with metadata', function (): void {
    $db = new FakeDb();
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT ps.project_id') && str_contains($sql, 'project_shares ps'),
        ['project_id' => 70]
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM projects p') && !str_contains($sql, 'project_shares'),
        [
            'id' => 70,
            'title' => '機械点検manual',
            'description' => '説明文',
            'department_name' => '製造部',
            'task_name' => '点検',
            'creator_name' => 'admin'
        ]
    );
    $db->whenFetchAllContains('SELECT * FROM media_files WHERE project_id = ?', []);
    $db->whenFetchAllContains('SELECT * FROM elements WHERE project_id = ?', []);

    $project = new Project($db);
    ob_start();
    $project->downloadProjectQrLabelSheet(70, 'share-key');
    $html = ob_get_clean();

    assertTrueCondition(str_contains($html, '<title>機械点検manual - QRlabel印刷</title>'), 'qr label html should contain print title');
    assertTrueCondition(str_contains($html, '機械貼付用QRlabel'), 'qr label html should contain label heading');
    assertTrueCondition(str_contains($html, '製造部'), 'qr label html should include department name');
    assertTrueCondition(str_contains($html, '点検'), 'qr label html should include task type');
    assertTrueCondition(substr_count($html, 'class="qr-label-card"') === 4, 'qr label sheet should render four labels on one A4 sheet');
});

// KnowledgeSearch::searchAssetIds がFULLTEXT失敗時にLIKE検索へフォールバックすることをconfirmationする。
$runner->test('KnowledgeSearch falls back to LIKE queries when mysql fulltext returns false', function (): void {
    $db = new FakeDb();
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'COALESCE(MATCH(a.title'),
        false
    );
    $db->whenFetchAll(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT DISTINCT a.id'),
        [
            ['id' => 7],
            ['id' => 7],
            ['id' => 9]
        ]
    );

    $search = new KnowledgeSearch($db);
    $result = $search->searchAssetIds('安全 Steps', 20);

    assertSameValue([7, 9], $result, 'fallback search should return unique ids in query order');
});

// KnowledgeSearch::extractAndStoreAttachmentText がText添付を抽出してOCRテーブルへ反映することをconfirmationする。
$runner->test('KnowledgeSearch extracts plain text attachments and updates OCR rows', function (): void {
    $db = new FakeDb();
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'FROM knowledge_asset_attachments att'),
        [
            'id' => 11,
            'asset_id' => 40,
            'file_name' => 'manual.txt',
            'file_path' => '/uploads/knowledge_assets/asset_40/unit_test_search.txt',
            'mime_type' => 'text/plain'
        ]
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT * FROM knowledge_attachment_ocr WHERE attachment_id = ?'),
        false
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM knowledge_attachment_ocr WHERE attachment_id = ?'),
        static function (string $sql, array $params, FakeDb $db) {
            $insertCalls = findInsertCalls($db, 'knowledge_attachment_ocr');
            if (empty($insertCalls)) {
                return false;
            }
            return ['id' => 301];
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id, attachment_id, asset_id, status, engine, error_message, updated_at'),
        static function (string $sql, array $params, FakeDb $db): array {
            $updateCalls = array_values(array_filter(
                $db->updateCalls,
                static fn(array $entry): bool => $entry['table'] === 'knowledge_attachment_ocr'
            ));
            $latest = !empty($updateCalls)
                ? end($updateCalls)['data']
                : findInsertCalls($db, 'knowledge_attachment_ocr')[0]['data'];
            return [
                'id' => 301,
                'attachment_id' => 11,
                'asset_id' => 40,
                'status' => $latest['status'],
                'engine' => $latest['engine'],
                'error_message' => $latest['error_message'],
                'updated_at' => '2026-03-13 10:00:00'
            ];
        }
    );
    $db->whenInsert('knowledge_attachment_ocr', static function (array $data): int {
        return 301;
    });

    $filePath = createFixtureFile('uploads/knowledge_assets/asset_40/unit_test_search.txt', "安全Stepsの要点\n復唱");
    try {
        $search = new KnowledgeSearch($db);
        $result = $search->extractAndStoreAttachmentText(11);

        assertSameValue('completed', $result['status'], 'text attachments should be marked completed');
        $ocrUpdates = array_values(array_filter(
            $db->updateCalls,
            static fn(array $entry): bool => $entry['table'] === 'knowledge_attachment_ocr'
        ));
        assertCountValue(1, $ocrUpdates, 'OCR row should be updated from pending to completed');
        assertSameValue('builtin-text', $ocrUpdates[0]['data']['engine'], 'plain text extraction should use the builtin-text engine label');
        assertTrueCondition(
            str_contains($ocrUpdates[0]['data']['extracted_text'], '安全Stepsの要点'),
            'extracted text should include the original attachment contents'
        );
    } finally {
        cleanupFixtureFile($filePath);
    }
});

// Department::seedDemoHierarchy が既存の工程管理部を再利用し、工程管理の重複parent organizationを作らないことをconfirmationする。
$runner->test('Department seed hierarchy reuses 工程管理部 instead of creating duplicate 工程管理', function (): void {
    $db = new FakeDb();
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM departments WHERE name = ? ORDER BY id ASC LIMIT 1'),
        static function (string $sql, array $params) {
            $name = strval($params[0] ?? '');
            if ($name === '工程管理部') {
                return ['id' => 4];
            }
            if ($name === '製造部') {
                return ['id' => 1];
            }
            return false;
        }
    );
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM departments WHERE name = ? AND parent_id'),
        false
    );

    $department = new Department($db);
    $result = $department->seedDemoHierarchy();

    $departmentInserts = findInsertCalls($db, 'departments');
    $insertedNames = array_map(static fn(array $entry): string => strval($entry['data']['name'] ?? ''), $departmentInserts);

    assertTrueCondition(!in_array('工程管理', $insertedNames, true), 'duplicate 工程管理 parent should not be inserted when 工程管理部 exists');
    assertSameValue(9, intval($result['created_count'] ?? 0), 'only child departments should be created under the reused parents');
});

// SampleSeeder::findOrCreateDepartment が工程管理と工程管理部を同一Departmentとして扱うことをconfirmationする。
$runner->test('SampleSeeder reuses 工程管理部 when sample data asks for 工程管理', function (): void {
    $db = new FakeDb();
    $db->whenFetchRow(
        static fn(string $sql, array $params): bool => str_contains($sql, 'SELECT id FROM departments WHERE name = ? ORDER BY id ASC LIMIT 1'),
        static function (string $sql, array $params) {
            return strval($params[0] ?? '') === '工程管理部' ? ['id' => 4] : false;
        }
    );

    $seeder = new SampleSeeder($db);
    $method = new ReflectionMethod(SampleSeeder::class, 'findOrCreateDepartment');
    $departmentId = $method->invoke($seeder, '工程管理');

    assertSameValue(4, intval($departmentId), 'sample seeder should map 工程管理 to the existing 工程管理部');
    assertCountValue(0, findInsertCalls($db, 'departments'), 'sample seeder should not insert a duplicate department row');
});

// SampleSeeder::ensureLoginBootstrap が有効フラグなしでは自動投入を再実行しないことをconfirmationする。
$runner->test('SampleSeeder skips login bootstrap unless setup marked it pending', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1',
        false
    );

    $seeder = new TestSampleSeeder($db);
    $result = $seeder->ensureLoginBootstrap(9);

    assertSameValue(0, $seeder->bootstrapRuns, 'bootstrap should not run when no pending flag exists');
    assertTrueCondition(!empty($result['skipped']), 'bootstrap should report it was skipped');
    assertSameValue('not_enabled', $result['reason'], 'missing setting should disable automatic seeding');
});

// SampleSeeder::ensureLoginBootstrap がpendingStatusで一度だけ実行され、完了StatusをSaveすることをconfirmationする。
$runner->test('SampleSeeder runs login bootstrap once and stores completed state', function (): void {
    $db = new FakeDb();
    $db->whenFetchRowContains(
        'SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1',
        ['setting_value' => 'pending']
    );

    $seeder = new TestSampleSeeder($db);
    $result = $seeder->ensureLoginBootstrap(15);

    assertSameValue(1, $seeder->bootstrapRuns, 'bootstrap should run exactly once when pending');
    assertTrueCondition(empty($result['skipped']), 'bootstrap should not be reported as skipped when it runs');

    $stateWrites = array_values(array_filter(
        $db->queries,
        static fn(array $entry): bool => $entry['type'] === 'query'
            && str_contains($entry['sql'], 'INSERT INTO system_settings (setting_key, setting_value, updated_by)')
    ));
    assertCountValue(1, $stateWrites, 'completed state should be persisted once');
    assertSameValue('sample_login_bootstrap_state', $stateWrites[0]['params'][0], 'bootstrap state key should be stored');
    assertSameValue('completed', $stateWrites[0]['params'][1], 'bootstrap should mark the state as completed');
    assertSameValue(15, $stateWrites[0]['params'][2], 'bootstrap completion should record the updating user');
});

$runner->test('AppLocale resolves locale from headers and falls back to supported languages', function (): void {
    $_GET = [];
    $_SERVER['HTTP_X_APP_LANGUAGE'] = 'en-US';
    assertSameValue('en', AppLocale::resolve([]), 'locale should normalize X-App-Language header values');

    $_SERVER['HTTP_X_APP_LANGUAGE'] = 'th-TH';
    $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'ja-JP,ja;q=0.9,en;q=0.8';
    assertSameValue('th', AppLocale::resolve([]), 'locale should use the explicit supported X-App-Language value before Accept-Language');

    unset($_SERVER['HTTP_X_APP_LANGUAGE']);
    $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'zh-CN,zh;q=0.9,en;q=0.8';
    assertSameValue('zh-CN', AppLocale::resolve([]), 'locale should fall back to the first supported Accept-Language value');
});

$runner->test('AppTranslator localizes API payload message fields recursively', function (): void {
    $translator = new AppTranslator('en');
    $payload = [
        'message' => 'The department was created.',
        'errors' => [
            ['stage' => 'visual.ffmpeg', 'message' => 'ffmpeg was not found.']
        ],
        'failure' => [
            'message' => 'Reliable steps could not be generated automatically because the UI wording and operation targets did not provide enough evidence.'
        ],
        'title' => 'EnglishTitle'
    ];

    $localized = $translator->localizePayload($payload);
    assertSameValue('The department was created.', $localized['message'], 'top-level message should be localized');
    assertSameValue('ffmpeg was not found.', $localized['errors'][0]['message'], 'nested error message should be localized');
    assertSameValue(
        'Reliable steps could not be generated automatically because the UI wording and operation targets did not provide enough evidence.',
        $localized['failure']['message'],
        'nested failure message should be localized'
    );
    assertSameValue('EnglishTitle', $localized['title'], 'non-message fields should remain untouched');
});

exit($runner->run());
