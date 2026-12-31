<?php
// Ops.php - 計画表、タスク、Bookmark、ナレーション管理

class Ops
{
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
        $this->ensureTables();
    }

    private function ensureTables()
    {
        $this->db->query("
            CREATE TABLE IF NOT EXISTS manual_plans (
                id INT AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(255) NOT NULL,
                department_id INT NULL,
                priority ENUM('low', 'medium', 'high') DEFAULT 'medium',
                status ENUM('planned', 'in_progress', 'done', 'blocked') DEFAULT 'planned',
                start_date DATE NULL,
                due_date DATE NULL,
                note TEXT NULL,
                created_by INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )
        ");
        $hasStartDate = $this->db->fetchRow("SHOW COLUMNS FROM manual_plans LIKE 'start_date'");
        if (!$hasStartDate) {
            $this->db->query("ALTER TABLE manual_plans ADD COLUMN start_date DATE NULL AFTER status");
        }
        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_tasks (
                id INT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                instruction TEXT NOT NULL,
                assigned_to INT NULL,
                status ENUM('todo', 'doing', 'done') DEFAULT 'todo',
                due_date DATE NULL,
                created_by INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )
        ");
        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_bookmarks (
                id INT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                user_id INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_project_user (project_id, user_id)
            )
        ");
        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_narrations (
                id INT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                language_code VARCHAR(10) NOT NULL DEFAULT 'ja',
                file_name VARCHAR(255) NOT NULL,
                file_path VARCHAR(255) NOT NULL,
                file_size INT NOT NULL DEFAULT 0,
                created_by INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )
        ");
    }

    public function getPlans($filters = [])
    {
        $where = [];
        $params = [];

        if (!empty($filters['department_id'])) {
            $where[] = "p.department_id = ?";
            $params[] = intval($filters['department_id']);
        }

        $sql = "
            SELECT p.*, d.name AS department_name, u.username AS creator_name
            FROM manual_plans p
            LEFT JOIN departments d ON d.id = p.department_id
            LEFT JOIN users u ON u.id = p.created_by
        ";

        if ($where) {
            $sql .= " WHERE " . implode(' AND ', $where);
        }

        $sql .= " ORDER BY FIELD(p.status, 'in_progress', 'planned', 'blocked', 'done'), p.due_date IS NULL, p.due_date ASC, p.created_at DESC";

        return $this->db->fetchAll($sql, $params);
    }

    public function createPlan($data, $userId)
    {
        if (empty($data['title'])) {
            throw new Exception('計画Titleは必須です。');
        }
        $id = $this->db->insert('manual_plans', [
            'title' => trim($data['title']),
            'department_id' => $data['department_id'] ?: null,
            'priority' => $data['priority'] ?? 'medium',
            'status' => $data['status'] ?? 'planned',
            'start_date' => $data['start_date'] ?? null,
            'due_date' => $data['due_date'] ?? null,
            'note' => $data['note'] ?? null,
            'created_by' => $userId
        ]);
        return $this->db->fetchRow("SELECT * FROM manual_plans WHERE id = ?", [$id]);
    }

    public function updatePlan($id, $data)
    {
        $payload = [];
        foreach (['title', 'department_id', 'priority', 'status', 'start_date', 'due_date', 'note'] as $key) {
            if (array_key_exists($key, $data)) {
                $payload[$key] = $data[$key] === '' ? null : $data[$key];
            }
        }
        $this->db->update('manual_plans', $payload, 'id = ?', [$id]);
        return $this->db->fetchRow("SELECT * FROM manual_plans WHERE id = ?", [$id]);
    }

    public function deletePlan($id)
    {
        $this->db->delete('manual_plans', 'id = ?', [$id]);
        return ['message' => 'The plan was deleted.'];
    }

    public function getTasks($projectId)
    {
        return $this->db->fetchAll("
            SELECT t.*, u.username AS assigned_name, c.username AS creator_name
            FROM project_tasks t
            LEFT JOIN users u ON u.id = t.assigned_to
            LEFT JOIN users c ON c.id = t.created_by
            WHERE t.project_id = ?
            ORDER BY FIELD(t.status, 'todo', 'doing', 'done'), t.created_at DESC
        ", [$projectId]);
    }

    public function createTask($data, $userId)
    {
        if (empty($data['project_id']) || empty($data['instruction'])) {
            throw new Exception('manualIDとtask instructionsは必須です。');
        }
        $id = $this->db->insert('project_tasks', [
            'project_id' => intval($data['project_id']),
            'instruction' => trim($data['instruction']),
            'assigned_to' => $data['assigned_to'] ?: null,
            'status' => $data['status'] ?? 'todo',
            'due_date' => $data['due_date'] ?? null,
            'created_by' => $userId
        ]);
        return $this->db->fetchRow("SELECT * FROM project_tasks WHERE id = ?", [$id]);
    }

    public function updateTask($id, $data)
    {
        $payload = [];
        foreach (['instruction', 'assigned_to', 'status', 'due_date'] as $key) {
            if (array_key_exists($key, $data)) {
                $payload[$key] = $data[$key] === '' ? null : $data[$key];
            }
        }
        $this->db->update('project_tasks', $payload, 'id = ?', [$id]);
        return $this->db->fetchRow("SELECT * FROM project_tasks WHERE id = ?", [$id]);
    }

    public function deleteTask($id)
    {
        $this->db->delete('project_tasks', 'id = ?', [$id]);
        return ['message' => 'The task was deleted.'];
    }

    public function toggleBookmark($projectId, $userId)
    {
        $exists = $this->db->fetchRow("SELECT id FROM project_bookmarks WHERE project_id = ? AND user_id = ?", [$projectId, $userId]);
        if ($exists) {
            $this->db->delete('project_bookmarks', 'project_id = ? AND user_id = ?', [$projectId, $userId]);
            return ['bookmarked' => false];
        }
        $this->db->insert('project_bookmarks', [
            'project_id' => intval($projectId),
            'user_id' => intval($userId)
        ]);
        return ['bookmarked' => true];
    }

    public function getBookmarks($userId)
    {
        return $this->db->fetchAll("
            SELECT b.project_id, p.title, p.status, p.updated_at
            FROM project_bookmarks b
            JOIN projects p ON p.id = b.project_id
            WHERE b.user_id = ?
            ORDER BY b.created_at DESC
        ", [$userId]);
    }

    public function getNarrations($projectId)
    {
        return $this->db->fetchAll("SELECT * FROM project_narrations WHERE project_id = ? ORDER BY created_at DESC", [$projectId]);
    }

    public function uploadNarration($file, $projectId, $userId, $languageCode = 'ja')
    {
        if ($file['error'] !== 0) {
            throw new Exception('ナレーションファイルのFailed to upload。');
        }
        $allowed = ['audio/mpeg', 'audio/mp3', 'audio/wav', 'audio/x-wav', 'audio/mp4', 'audio/aac', 'audio/webm', 'audio/ogg'];
        if (!in_array($file['type'], $allowed)) {
            throw new Exception('音声ファイル形式が未対応です。');
        }

        $fileName = $file['name'];
        $projectId = (int)$projectId;
        $fileExt = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $types = ['mp3'=>['audio/mpeg'], 'wav'=>['audio/x-wav','audio/wav'],
            'm4a'=>['audio/mp4','video/mp4','audio/x-m4a'], 'aac'=>['audio/aac','audio/x-hx-aac-adts'],
            'webm'=>['audio/webm','video/webm'], 'ogg'=>['audio/ogg','application/ogg']];
        if (!in_array(mime_content_type($file['tmp_name']), $types[$fileExt] ?? [], true)) {
            throw new Exception('Unsupported narration format.');
        }
        $newFileName = 'narration_' . bin2hex(random_bytes(20)) . '.' . $fileExt;
        $uploadDir = dirname(__DIR__) . '/uploads/project_' . $projectId . '/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }
        $target = $uploadDir . $newFileName;
        if (!move_uploaded_file($file['tmp_name'], $target)) {
            throw new Exception('ナレーションファイルのSaveに失敗しました。');
        }

        $basePath = defined('APP_BASE_PATH') ? rtrim(APP_BASE_PATH, '/') : '';
        $webPath = $basePath . '/uploads/project_' . $projectId . '/' . $newFileName;
        $id = $this->db->insert('project_narrations', [
            'project_id' => intval($projectId),
            'language_code' => $languageCode ?: 'ja',
            'file_name' => $fileName,
            'file_path' => $webPath,
            'file_size' => intval($file['size']),
            'created_by' => $userId
        ]);
        return $this->db->fetchRow("SELECT * FROM project_narrations WHERE id = ?", [$id]);
    }
}
