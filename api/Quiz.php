<?php
// Quiz.php - 理解度チェック管理
require_once __DIR__ . '/AccessControl.php';

class Quiz
{
    private $db;
    private $accessControl;

    public function __construct($db)
    {
        $this->db = $db;
        $this->accessControl = new AccessControl($db);
        $this->ensureTable();
    }

    private function ensureTable()
    {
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
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
            )
        ");
    }

    public function getByProject($projectId, $userId = null)
    {
        if (!$this->accessControl->canViewProject($userId, $projectId)) {
            throw new Exception('このmanualのクイズをViewするauthorityがありません。');
        }

        return $this->db->fetchAll("SELECT * FROM project_quizzes WHERE project_id = ? ORDER BY sort_order ASC, id ASC", [$projectId]);
    }

    public function create($data, $userId)
    {
        $required = ['project_id', 'question', 'choice_a', 'choice_b', 'correct_choice'];
        foreach ($required as $field) {
            if (empty($data[$field])) {
                throw new Exception('クイズ作成に必要な項目が不足しています。');
            }
        }

        if (!$this->accessControl->canManageProject($userId, $data['project_id'])) {
            throw new Exception('このmanualのクイズをEditするauthorityがありません。');
        }

        $id = $this->db->insert('project_quizzes', [
            'project_id' => intval($data['project_id']),
            'question' => trim($data['question']),
            'choice_a' => trim($data['choice_a']),
            'choice_b' => trim($data['choice_b']),
            'choice_c' => isset($data['choice_c']) ? trim($data['choice_c']) : null,
            'choice_d' => isset($data['choice_d']) ? trim($data['choice_d']) : null,
            'correct_choice' => strtoupper($data['correct_choice']),
            'explanation' => $data['explanation'] ?? null,
            'sort_order' => isset($data['sort_order']) ? intval($data['sort_order']) : 0,
            'created_by' => $userId
        ]);

        return $this->db->fetchRow("SELECT * FROM project_quizzes WHERE id = ?", [$id]);
    }

    public function update($id, $data, $userId)
    {
        $existing = $this->db->fetchRow("SELECT id, project_id FROM project_quizzes WHERE id = ?", [$id]);
        if (!$existing) {
            throw new Exception('クイズが見つかりません。');
        }

        if (!$this->accessControl->canManageProject($userId, $existing['project_id'])) {
            throw new Exception('このクイズをEditするauthorityがありません。');
        }

        $payload = [];
        foreach (['question', 'choice_a', 'choice_b', 'choice_c', 'choice_d', 'correct_choice', 'explanation', 'sort_order'] as $key) {
            if (isset($data[$key])) {
                $payload[$key] = $key === 'correct_choice' ? strtoupper($data[$key]) : $data[$key];
            }
        }
        if (!$payload) {
            throw new Exception('updateデータがありません。');
        }

        $this->db->update('project_quizzes', $payload, 'id = ?', [$id]);
        return $this->db->fetchRow("SELECT * FROM project_quizzes WHERE id = ?", [$id]);
    }

    public function delete($id, $userId)
    {
        $existing = $this->db->fetchRow("SELECT id, project_id FROM project_quizzes WHERE id = ?", [$id]);
        if (!$existing) {
            throw new Exception('クイズが見つかりません。');
        }

        if (!$this->accessControl->canManageProject($userId, $existing['project_id'])) {
            throw new Exception('このクイズをDeleteするauthorityがありません。');
        }

        $this->db->delete('project_quizzes', 'id = ?', [$id]);
        return ['message' => 'The quiz was deleted.'];
    }
}
