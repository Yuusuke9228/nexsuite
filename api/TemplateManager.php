<?php
// TemplateManager.php - テンプレート化と一括配信

class TemplateManager
{
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
        $this->ensureSchema();
    }

    private function ensureSchema()
    {
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS tags TEXT");
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS is_template TINYINT(1) DEFAULT 0");
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS template_category VARCHAR(100) NULL");
        $this->db->query("ALTER TABLE projects ADD COLUMN IF NOT EXISTS source_template_id INT NULL");
        $this->db->query("
            CREATE TABLE IF NOT EXISTS template_distributions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                template_project_id INT NOT NULL,
                distributed_project_id INT NOT NULL,
                department_id INT NOT NULL,
                created_by INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (template_project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (distributed_project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
            )
        ");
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
    }

    public function getTemplates()
    {
        return $this->db->fetchAll("
            SELECT p.*, d.name AS department_name, u.username AS creator_name
            FROM projects p
            LEFT JOIN departments d ON d.id = p.department_id
            LEFT JOIN users u ON u.id = p.created_by
            WHERE p.is_template = 1
            ORDER BY p.updated_at DESC
        ");
    }

    private function cloneProject($templateId, $departmentId, $userId, $titlePrefix = '')
    {
        $template = $this->db->fetchRow("SELECT * FROM projects WHERE id = ? AND is_template = 1", [$templateId]);
        if (!$template) {
            throw new Exception('テンプレートが見つかりません。');
        }

        $newProjectId = $this->db->insert('projects', [
            'title' => trim(($titlePrefix ? $titlePrefix . ' ' : '') . $template['title']),
            'description' => $template['description'],
            'detailed_description' => $template['detailed_description'],
            'tags' => $template['tags'] ?? '',
            'department_id' => intval($departmentId),
            'task_type_id' => $template['task_type_id'],
            'created_by' => $userId,
            'status' => 'draft',
            'is_template' => 0,
            'template_category' => $template['template_category'],
            'source_template_id' => intval($template['id'])
        ]);

        $elements = $this->db->fetchAll("SELECT * FROM elements WHERE project_id = ?", [$templateId]);
        foreach ($elements as $el) {
            unset($el['id']);
            $el['project_id'] = $newProjectId;
            $el['created_by'] = $userId;
            $this->db->insert('elements', $el);
        }

        $steps = $this->db->fetchAll("SELECT * FROM project_steps WHERE project_id = ?", [$templateId]);
        foreach ($steps as $step) {
            unset($step['id']);
            $step['project_id'] = $newProjectId;
            $step['created_by'] = $userId;
            $this->db->insert('project_steps', $step);
        }

        $subtitles = $this->db->fetchAll("SELECT * FROM project_subtitles WHERE project_id = ?", [$templateId]);
        foreach ($subtitles as $sub) {
            unset($sub['id']);
            $sub['project_id'] = $newProjectId;
            $sub['created_by'] = $userId;
            $this->db->insert('project_subtitles', $sub);
        }

        $quizzes = $this->db->fetchAll("SELECT * FROM project_quizzes WHERE project_id = ?", [$templateId]);
        foreach ($quizzes as $quiz) {
            unset($quiz['id']);
            $quiz['project_id'] = $newProjectId;
            $quiz['created_by'] = $userId;
            $this->db->insert('project_quizzes', $quiz);
        }

        return $newProjectId;
    }

    public function instantiate($templateId, $departmentId, $userId, $titlePrefix = '')
    {
        $projectId = $this->cloneProject($templateId, $departmentId, $userId, $titlePrefix);
        return ['project_id' => $projectId, 'message' => 'A manual was created from the template.'];
    }

    public function distribute($templateId, $departmentIds, $userId, $titlePrefix = '')
    {
        if (empty($departmentIds) || !is_array($departmentIds)) {
            throw new Exception('配信先Departmentを指定してください。');
        }

        $results = [];
        foreach ($departmentIds as $departmentId) {
            $newProjectId = $this->cloneProject($templateId, intval($departmentId), $userId, $titlePrefix);
            $this->db->insert('template_distributions', [
                'template_project_id' => intval($templateId),
                'distributed_project_id' => intval($newProjectId),
                'department_id' => intval($departmentId),
                'created_by' => $userId
            ]);
            $results[] = ['department_id' => intval($departmentId), 'project_id' => intval($newProjectId)];
        }

        return ['distributed' => $results, 'message' => 'The template was distributed to the selected departments.'];
    }
}
