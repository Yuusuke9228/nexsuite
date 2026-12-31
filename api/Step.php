<?php
// Step.php - manualStepsステップ管理クラス

class Step
{
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
        $this->ensureTable();
    }

    private function ensureTable()
    {
        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_steps (
                id INT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                step_time FLOAT NOT NULL DEFAULT 0,
                step_text TEXT NOT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                created_by INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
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
    }

    private function getProject($projectId)
    {
        $project = $this->db->fetchRow("SELECT * FROM projects WHERE id = ?", [$projectId]);
        if (!$project) {
            throw new Exception('The manual could not be found.');
        }
        return $project;
    }

    private function canManage($userId, $project)
    {
        return (new AccessControl($this->db))->canManageProject($userId, $project['id']);
    }

    private function canView($userId, $project)
    {
        return (new AccessControl($this->db))->canViewProject($userId, $project['id']);
    }

    public function getStepsByProject($projectId, $userId)
    {
        $project = $this->getProject($projectId);
        if (!$this->canView($userId, $project)) {
            throw new Exception('このmanualのStepsをViewするauthorityがありません。');
        }

        return $this->db->fetchAll(
            "SELECT * FROM project_steps WHERE project_id = ? ORDER BY sort_order ASC, step_time ASC, id ASC",
            [$projectId]
        );
    }

    public function createStep($data, $userId)
    {
        if (empty($data['project_id']) || empty($data['step_text'])) {
            throw new Exception('manualIDと説明文は必須です。');
        }

        $project = $this->getProject($data['project_id']);
        if (!$this->canManage($userId, $project)) {
            throw new Exception('このmanualにStepsを追加するauthorityがありません。');
        }

        $last = $this->db->fetchRow("SELECT COALESCE(MAX(sort_order), 0) AS max_order FROM project_steps WHERE project_id = ?", [$data['project_id']]);
        $payload = [
            'project_id' => intval($data['project_id']),
            'step_time' => isset($data['step_time']) ? floatval($data['step_time']) : 0,
            'step_text' => trim($data['step_text']),
            'sort_order' => isset($data['sort_order']) ? intval($data['sort_order']) : intval($last['max_order']) + 1,
            'created_by' => $userId
        ];
        if (array_key_exists('ai_title', $data)) {
            $payload['ai_title'] = trim(strval($data['ai_title'] ?? ''));
        }
        if (array_key_exists('ai_description', $data)) {
            $payload['ai_description'] = trim(strval($data['ai_description'] ?? ''));
        }
        if (array_key_exists('ai_requires_review', $data) || array_key_exists('requires_review', $data)) {
            $payload['ai_requires_review'] = !empty($data['ai_requires_review']) || !empty($data['requires_review']) ? 1 : 0;
        }
        if (array_key_exists('ai_confidence', $data)) {
            $payload['ai_confidence'] = floatval($data['ai_confidence']);
        }
        if (array_key_exists('ai_video_type', $data)) {
            $payload['ai_video_type'] = trim(strval($data['ai_video_type'] ?? ''));
        }
        if (array_key_exists('ai_source_mode', $data)) {
            $payload['ai_source_mode'] = trim(strval($data['ai_source_mode'] ?? ''));
        }
        if (array_key_exists('ai_thumbnail_path', $data)) {
            $payload['ai_thumbnail_path'] = trim(strval($data['ai_thumbnail_path'] ?? ''));
        }
        if (array_key_exists('ai_meta_json', $data)) {
            $payload['ai_meta_json'] = is_string($data['ai_meta_json'])
                ? $data['ai_meta_json']
                : json_encode($data['ai_meta_json'], JSON_UNESCAPED_UNICODE);
        }

        $stepId = $this->db->insert('project_steps', $payload);
        if (!$stepId) {
            throw new Exception('Stepsの作成に失敗しました。');
        }

        return $this->db->fetchRow("SELECT * FROM project_steps WHERE id = ?", [$stepId]);
    }

    public function updateStep($stepId, $data, $userId)
    {
        $step = $this->db->fetchRow("SELECT * FROM project_steps WHERE id = ?", [$stepId]);
        if (!$step) {
            throw new Exception('Stepsが見つかりません。');
        }

        $project = $this->getProject($step['project_id']);
        if (!$this->canManage($userId, $project)) {
            throw new Exception('このStepsをupdateするauthorityがありません。');
        }

        $payload = [];
        if (isset($data['step_text'])) {
            $payload['step_text'] = trim($data['step_text']);
        }
        if (isset($data['step_time'])) {
            $payload['step_time'] = floatval($data['step_time']);
        }
        if (isset($data['sort_order'])) {
            $payload['sort_order'] = intval($data['sort_order']);
        }
        if (array_key_exists('ai_title', $data)) {
            $payload['ai_title'] = trim(strval($data['ai_title'] ?? ''));
        }
        if (array_key_exists('ai_description', $data)) {
            $payload['ai_description'] = trim(strval($data['ai_description'] ?? ''));
        }
        if (array_key_exists('ai_requires_review', $data) || array_key_exists('requires_review', $data)) {
            $payload['ai_requires_review'] = !empty($data['ai_requires_review']) || !empty($data['requires_review']) ? 1 : 0;
        }
        if (array_key_exists('ai_confidence', $data)) {
            $payload['ai_confidence'] = floatval($data['ai_confidence']);
        }
        if (array_key_exists('ai_video_type', $data)) {
            $payload['ai_video_type'] = trim(strval($data['ai_video_type'] ?? ''));
        }
        if (array_key_exists('ai_source_mode', $data)) {
            $payload['ai_source_mode'] = trim(strval($data['ai_source_mode'] ?? ''));
        }
        if (array_key_exists('ai_thumbnail_path', $data)) {
            $payload['ai_thumbnail_path'] = trim(strval($data['ai_thumbnail_path'] ?? ''));
        }
        if (array_key_exists('ai_meta_json', $data)) {
            $payload['ai_meta_json'] = is_string($data['ai_meta_json'])
                ? $data['ai_meta_json']
                : json_encode($data['ai_meta_json'], JSON_UNESCAPED_UNICODE);
        }

        if (empty($payload)) {
            throw new Exception('updateデータがありません。');
        }

        $this->db->update('project_steps', $payload, 'id = ?', [$stepId]);
        return $this->db->fetchRow("SELECT * FROM project_steps WHERE id = ?", [$stepId]);
    }

    public function deleteStep($stepId, $userId)
    {
        $step = $this->db->fetchRow("SELECT * FROM project_steps WHERE id = ?", [$stepId]);
        if (!$step) {
            throw new Exception('Stepsが見つかりません。');
        }

        $project = $this->getProject($step['project_id']);
        if (!$this->canManage($userId, $project)) {
            throw new Exception('このStepsをDeleteするauthorityがありません。');
        }

        $this->db->delete('project_steps', 'id = ?', [$stepId]);
        return ['message' => 'The step was deleted.'];
    }
}
