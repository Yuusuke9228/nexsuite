<?php
// Subtitle.php - Subtitles管理クラス
require_once __DIR__ . '/AccessControl.php';
require_once __DIR__ . '/LocalTranslationService.php';

class Subtitle
{
    private $db;
    private $accessControl;
    private $translationService;

    public function __construct($db)
    {
        $this->db = $db;
        $this->accessControl = new AccessControl($db);
        $this->translationService = new LocalTranslationService();
        $this->ensureTable();
    }

    private function ensureTable()
    {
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
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
            )
        ");
    }

    public function getByProject($projectId, $userId = null)
    {
        if (!$this->accessControl->canViewProject($userId, $projectId)) {
            throw new Exception('このmanualのSubtitlesをViewするauthorityがありません。');
        }

        return $this->db->fetchAll(
            "SELECT * FROM project_subtitles WHERE project_id = ? ORDER BY language_code, start_time, id",
            [$projectId]
        );
    }

    public function create($data, $userId)
    {
        if (empty($data['project_id']) || !isset($data['start_time']) || !isset($data['end_time']) || empty($data['subtitle_text'])) {
            throw new Exception('Subtitlesデータが不足しています。');
        }

        if (!$this->accessControl->canManageProject($userId, $data['project_id'])) {
            throw new Exception('このmanualのSubtitlesをEditするauthorityがありません。');
        }

        $id = $this->db->insert('project_subtitles', [
            'project_id' => intval($data['project_id']),
            'language_code' => $data['language_code'] ?? 'ja',
            'start_time' => floatval($data['start_time']),
            'end_time' => floatval($data['end_time']),
            'subtitle_text' => trim($data['subtitle_text']),
            'source_type' => $data['source_type'] ?? 'manual',
            'created_by' => $userId
        ]);

        return $this->db->fetchRow("SELECT * FROM project_subtitles WHERE id = ?", [$id]);
    }

    public function update($id, $data, $userId)
    {
        $existing = $this->db->fetchRow("SELECT id, project_id FROM project_subtitles WHERE id = ?", [$id]);
        if (!$existing) {
            throw new Exception('Subtitlesが見つかりません。');
        }

        if (!$this->accessControl->canManageProject($userId, $existing['project_id'])) {
            throw new Exception('このSubtitlesをEditするauthorityがありません。');
        }

        $payload = [];
        foreach (['language_code', 'start_time', 'end_time', 'subtitle_text', 'source_type'] as $key) {
            if (isset($data[$key])) {
                $payload[$key] = $data[$key];
            }
        }
        if (!$payload) {
            throw new Exception('updateデータがありません。');
        }

        $this->db->update('project_subtitles', $payload, 'id = ?', [$id]);
        return $this->db->fetchRow("SELECT * FROM project_subtitles WHERE id = ?", [$id]);
    }

    public function delete($id, $userId)
    {
        $existing = $this->db->fetchRow("SELECT id, project_id FROM project_subtitles WHERE id = ?", [$id]);
        if (!$existing) {
            throw new Exception('Subtitlesが見つかりません。');
        }

        if (!$this->accessControl->canManageProject($userId, $existing['project_id'])) {
            throw new Exception('このSubtitlesをDeleteするauthorityがありません。');
        }

        $this->db->delete('project_subtitles', 'id = ?', [$id]);
        return ['message' => 'The subtitle was deleted.'];
    }

    public function autoGenerateStub($projectId, $userId, $languageCode = 'ja')
    {
        if (!$this->accessControl->canManageProject($userId, $projectId)) {
            throw new Exception('このmanualのSubtitlesをautomatic generationするauthorityがありません。');
        }

        $steps = $this->db->fetchAll("SELECT step_time, step_text FROM project_steps WHERE project_id = ? ORDER BY step_time ASC", [$projectId]);
        if (empty($steps)) {
            throw new Exception('自動Subtitles下地を生成するにはStepsステップが必要です。');
        }

        $this->db->delete('project_subtitles', 'project_id = ? AND source_type = ?', [$projectId, 'auto_stub']);

        $created = [];
        foreach ($steps as $index => $step) {
            $start = floatval($step['step_time']);
            $nextStart = isset($steps[$index + 1]) ? floatval($steps[$index + 1]['step_time']) : $start + 3;
            $end = max($start + 1.5, $nextStart - 0.2);

            $id = $this->db->insert('project_subtitles', [
                'project_id' => intval($projectId),
                'language_code' => $languageCode,
                'start_time' => $start,
                'end_time' => $end,
                'subtitle_text' => trim($step['step_text']),
                'source_type' => 'auto_stub',
                'created_by' => $userId
            ]);
            $created[] = $this->db->fetchRow("SELECT * FROM project_subtitles WHERE id = ?", [$id]);
        }

        return $created;
    }

    public function translateProjectSubtitles($projectId, $userId, $sourceLanguageCode, $targetLanguageCode, $overwrite = true)
    {
        if (!$this->accessControl->canManageProject($userId, $projectId)) {
            throw new Exception('このmanualのSubtitlesを翻訳するauthorityがありません。');
        }

        $sourceLanguageCode = trim(strval($sourceLanguageCode ?: 'ja'));
        $targetLanguageCode = trim(strval($targetLanguageCode ?: 'en'));
        if ($sourceLanguageCode === '' || $targetLanguageCode === '') {
            throw new Exception('翻訳元languageとTranslation targetlanguageを指定してください。');
        }
        if (strcasecmp($sourceLanguageCode, $targetLanguageCode) === 0) {
            throw new Exception('翻訳元とlanguage先が同じです。');
        }

        $sourceRows = $this->db->fetchAll(
            "SELECT * FROM project_subtitles WHERE project_id = ? AND language_code = ? ORDER BY start_time, id",
            [$projectId, $sourceLanguageCode]
        ) ?: [];
        if (empty($sourceRows)) {
            throw new Exception('翻訳元Subtitlesが見つかりません。');
        }

        $translatedTexts = $this->translationService->translateTexts(
            array_map(static fn($row) => strval($row['subtitle_text'] ?? ''), $sourceRows),
            $sourceLanguageCode,
            $targetLanguageCode
        );

        if ($overwrite) {
            $this->db->delete(
                'project_subtitles',
                'project_id = ? AND language_code = ? AND source_type = ?',
                [$projectId, $targetLanguageCode, 'auto_stub']
            );
        }

        foreach ($sourceRows as $index => $row) {
            $text = trim(strval($translatedTexts[$index] ?? ''));
            if ($text === '') {
                $text = trim(strval($row['subtitle_text'] ?? ''));
            }
            $this->db->insert('project_subtitles', [
                'project_id' => intval($projectId),
                'language_code' => $targetLanguageCode,
                'start_time' => floatval($row['start_time'] ?? 0),
                'end_time' => floatval($row['end_time'] ?? 0),
                'subtitle_text' => $text,
                'source_type' => 'auto_stub',
                'created_by' => $userId
            ]);
        }

        return [
            'translated_count' => count($sourceRows),
            'target_language_code' => $targetLanguageCode,
            'subtitles' => $this->getByProject($projectId, $userId)
        ];
    }
}
