<?php
// LearningManager.php - Course deadline、リマインド、未受講アラート管理

class LearningManager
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
            CREATE TABLE IF NOT EXISTS learning_assignments (
                id INT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                user_id INT NOT NULL,
                assigned_by INT NOT NULL,
                due_date DATE NOT NULL,
                required_score FLOAT NULL,
                status ENUM('not_started', 'in_progress', 'completed', 'overdue') NOT NULL DEFAULT 'not_started',
                last_quiz_score FLOAT NULL,
                completed_at DATETIME NULL,
                last_activity_at DATETIME NULL,
                remind_every_days INT NOT NULL DEFAULT 3,
                last_reminded_at DATETIME NULL,
                next_remind_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_learning_project_user (project_id, user_id),
                INDEX idx_learning_user_due (user_id, due_date),
                INDEX idx_learning_project (project_id),
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (assigned_by) REFERENCES users(id) ON DELETE CASCADE
            )
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS learning_notifications (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                assignment_id INT NOT NULL,
                user_id INT NOT NULL,
                project_id INT NOT NULL,
                kind ENUM('reminder', 'overdue', 'completion') NOT NULL DEFAULT 'reminder',
                title VARCHAR(255) NOT NULL,
                message TEXT NOT NULL,
                sent_at DATETIME NULL,
                read_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_learning_notice_user (user_id, read_at, created_at),
                FOREIGN KEY (assignment_id) REFERENCES learning_assignments(id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
            )
        ");
    }

    private function isAdmin($userId)
    {
        if (!$userId) {
            return false;
        }
        $row = $this->db->fetchRow("SELECT role FROM users WHERE id = ?", [$userId]);
        return $row && $row['role'] === 'admin';
    }

    private function refreshOverdueStatuses($userId = null)
    {
        $params = [];
        $sql = "
            UPDATE learning_assignments
            SET status = 'overdue'
            WHERE status <> 'completed'
              AND due_date < CURDATE()
        ";
        if ($userId) {
            $sql .= " AND user_id = ?";
            $params[] = intval($userId);
        }
        $this->db->query($sql, $params);
    }

    private function resolveUserIds($payload)
    {
        $userIds = [];

        if (!empty($payload['user_ids']) && is_array($payload['user_ids'])) {
            foreach ($payload['user_ids'] as $id) {
                $n = intval($id);
                if ($n > 0) {
                    $userIds[$n] = true;
                }
            }
        }

        if (empty($userIds) && !empty($payload['department_id'])) {
            $rows = $this->db->fetchAll(
                "SELECT id FROM users WHERE department_id = ? AND IFNULL(is_active, 1) = 1",
                [intval($payload['department_id'])]
            );
            foreach ($rows as $row) {
                $uid = intval($row['id']);
                if ($uid > 0) {
                    $userIds[$uid] = true;
                }
            }
        }

        return array_keys($userIds);
    }

    public function assign($payload, $assignedBy)
    {
        if (!$this->isAdmin($assignedBy)) {
            throw new Exception('Only administrators can assign learning tasks.');
        }

        $projectId = intval($payload['project_id'] ?? 0);
        $dueDate = trim(strval($payload['due_date'] ?? ''));
        if ($projectId <= 0 || $dueDate === '') {
            throw new Exception('project_id と due_date は必須です。');
        }

        $project = $this->db->fetchRow("SELECT id, title FROM projects WHERE id = ?", [$projectId]);
        if (!$project) {
            throw new Exception('subjectThe manual could not be found.');
        }

        $userIds = $this->resolveUserIds($payload);
        if (empty($userIds)) {
            throw new Exception('割当subjectユーザーが見つかりません。');
        }

        $requiredScore = array_key_exists('required_score', $payload) && $payload['required_score'] !== '' && $payload['required_score'] !== null
            ? floatval($payload['required_score'])
            : null;
        $remindEveryDays = intval($payload['remind_every_days'] ?? 3);
        if ($remindEveryDays < 1) {
            $remindEveryDays = 1;
        }
        if ($remindEveryDays > 30) {
            $remindEveryDays = 30;
        }

        $created = 0;
        $updated = 0;

        foreach ($userIds as $uid) {
            $exists = $this->db->fetchRow(
                "SELECT id, status FROM learning_assignments WHERE project_id = ? AND user_id = ?",
                [$projectId, $uid]
            );

            if ($exists) {
                $newStatus = $exists['status'] === 'completed' ? 'completed' : 'not_started';
                $this->db->update('learning_assignments', [
                    'assigned_by' => intval($assignedBy),
                    'due_date' => $dueDate,
                    'required_score' => $requiredScore,
                    'status' => $newStatus,
                    'remind_every_days' => $remindEveryDays,
                    'next_remind_at' => date('Y-m-d H:i:s')
                ], 'id = ?', [intval($exists['id'])]);
                $updated++;
            } else {
                $this->db->insert('learning_assignments', [
                    'project_id' => $projectId,
                    'user_id' => intval($uid),
                    'assigned_by' => intval($assignedBy),
                    'due_date' => $dueDate,
                    'required_score' => $requiredScore,
                    'status' => 'not_started',
                    'remind_every_days' => $remindEveryDays,
                    'next_remind_at' => date('Y-m-d H:i:s')
                ]);
                $created++;
            }
        }

        return [
            'message' => '受講割当をSaveしました。',
            'project_id' => $projectId,
            'project_title' => $project['title'],
            'assigned_user_count' => count($userIds),
            'created_count' => $created,
            'updated_count' => $updated
        ];
    }

    public function updateAssignment($assignmentId, $payload, $updatedBy)
    {
        if (!$this->isAdmin($updatedBy)) {
            throw new Exception('受講割当のupdateはadministratorのみ実行できます。');
        }

        $assignment = $this->db->fetchRow("SELECT * FROM learning_assignments WHERE id = ?", [intval($assignmentId)]);
        if (!$assignment) {
            throw new Exception('受講割当が見つかりません。');
        }

        $update = [];
        foreach (['due_date', 'required_score', 'status', 'remind_every_days'] as $field) {
            if (array_key_exists($field, $payload)) {
                $value = $payload[$field];
                if ($value === '') {
                    $value = null;
                }
                $update[$field] = $value;
            }
        }
        if (isset($update['remind_every_days'])) {
            $days = intval($update['remind_every_days']);
            if ($days < 1) {
                $days = 1;
            }
            if ($days > 30) {
                $days = 30;
            }
            $update['remind_every_days'] = $days;
        }

        if (empty($update)) {
            throw new Exception('updatesubjectがありません。');
        }

        $this->db->update('learning_assignments', $update, 'id = ?', [intval($assignmentId)]);

        return $this->db->fetchRow("
            SELECT la.*, p.title AS project_title, u.username
            FROM learning_assignments la
            JOIN projects p ON p.id = la.project_id
            JOIN users u ON u.id = la.user_id
            WHERE la.id = ?
        ", [intval($assignmentId)]);
    }

    public function deleteAssignment($assignmentId, $deletedBy)
    {
        if (!$this->isAdmin($deletedBy)) {
            throw new Exception('受講割当のDeleteはadministratorのみ実行できます。');
        }
        $this->db->delete('learning_assignments', 'id = ?', [intval($assignmentId)]);
        return ['message' => 'The learning assignment was deleted.'];
    }

    public function getAssignments($requestUserId, $query = [])
    {
        $this->refreshOverdueStatuses($this->isAdmin($requestUserId) ? null : $requestUserId);

        $isAdmin = $this->isAdmin($requestUserId);
        $where = [];
        $params = [];

        if (!$isAdmin) {
            $where[] = 'la.user_id = ?';
            $params[] = intval($requestUserId);
        } else if (!empty($query['user_id'])) {
            $where[] = 'la.user_id = ?';
            $params[] = intval($query['user_id']);
        }

        if (!empty($query['project_id'])) {
            $where[] = 'la.project_id = ?';
            $params[] = intval($query['project_id']);
        }
        if (!empty($query['status'])) {
            $where[] = 'la.status = ?';
            $params[] = $query['status'];
        }

        $sql = "
            SELECT la.*,
                   p.title AS project_title,
                   p.status AS project_status,
                   u.username,
                   u.full_name,
                   d.name AS department_name
            FROM learning_assignments la
            JOIN projects p ON p.id = la.project_id
            JOIN users u ON u.id = la.user_id
            LEFT JOIN departments d ON d.id = u.department_id
        ";
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= " ORDER BY la.due_date ASC, la.id DESC";

        return $this->db->fetchAll($sql, $params);
    }

    public function getProjectSummary($projectId, $requestUserId)
    {
        if (!$this->isAdmin($requestUserId)) {
            throw new Exception('受講サマリーはadministratorのみViewできます。');
        }

        $this->refreshOverdueStatuses();

        $summary = $this->db->fetchRow("
            SELECT
                COUNT(*) AS total_count,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed_count,
                SUM(CASE WHEN status = 'overdue' THEN 1 ELSE 0 END) AS overdue_count,
                SUM(CASE WHEN status IN ('not_started', 'in_progress') THEN 1 ELSE 0 END) AS pending_count
            FROM learning_assignments
            WHERE project_id = ?
        ", [intval($projectId)]);

        $members = $this->db->fetchAll("
            SELECT la.id, la.user_id, la.status, la.due_date, la.required_score, la.last_quiz_score, la.completed_at,
                   u.username, u.full_name, d.name AS department_name
            FROM learning_assignments la
            JOIN users u ON u.id = la.user_id
            LEFT JOIN departments d ON d.id = u.department_id
            WHERE la.project_id = ?
            ORDER BY FIELD(la.status, 'overdue', 'not_started', 'in_progress', 'completed'), la.due_date ASC
        ", [intval($projectId)]);

        return [
            'summary' => [
                'total_count' => intval($summary['total_count'] ?? 0),
                'completed_count' => intval($summary['completed_count'] ?? 0),
                'overdue_count' => intval($summary['overdue_count'] ?? 0),
                'pending_count' => intval($summary['pending_count'] ?? 0)
            ],
            'members' => $members
        ];
    }

    public function getUserAlerts($userId)
    {
        $this->refreshOverdueStatuses($userId);

        $dueSoon = $this->db->fetchAll("
            SELECT la.id, la.project_id, la.due_date, la.status, p.title AS project_title
            FROM learning_assignments la
            JOIN projects p ON p.id = la.project_id
            WHERE la.user_id = ?
              AND la.status <> 'completed'
              AND la.due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 3 DAY)
            ORDER BY la.due_date ASC
        ", [intval($userId)]);

        $overdue = $this->db->fetchAll("
            SELECT la.id, la.project_id, la.due_date, la.status, p.title AS project_title
            FROM learning_assignments la
            JOIN projects p ON p.id = la.project_id
            WHERE la.user_id = ?
              AND la.status = 'overdue'
            ORDER BY la.due_date ASC
        ", [intval($userId)]);

        $notifications = $this->db->fetchAll("
            SELECT id, assignment_id, project_id, kind, title, message, sent_at, read_at, created_at
            FROM learning_notifications
            WHERE user_id = ?
            ORDER BY created_at DESC
            LIMIT 20
        ", [intval($userId)]);

        return [
            'counts' => [
                'due_soon' => count($dueSoon),
                'overdue' => count($overdue),
                'unread_notifications' => count(array_filter($notifications, function ($item) {
                    return empty($item['read_at']);
                }))
            ],
            'due_soon' => $dueSoon,
            'overdue' => $overdue,
            'notifications' => $notifications
        ];
    }

    public function markNotificationRead($notificationId, $userId)
    {
        $this->db->update('learning_notifications', [
            'read_at' => date('Y-m-d H:i:s')
        ], 'id = ? AND user_id = ?', [intval($notificationId), intval($userId)]);
        return ['message' => 'The notification was marked as read.'];
    }

    public function dispatchReminders($triggeredBy)
    {
        if (!$this->isAdmin($triggeredBy)) {
            throw new Exception('リマインド送信はadministratorのみ実行できます。');
        }

        $this->refreshOverdueStatuses();

        $targets = $this->db->fetchAll("
            SELECT la.*, p.title AS project_title, u.username
            FROM learning_assignments la
            JOIN projects p ON p.id = la.project_id
            JOIN users u ON u.id = la.user_id
            WHERE la.status <> 'completed'
              AND (
                    la.status = 'overdue'
                    OR la.due_date <= DATE_ADD(CURDATE(), INTERVAL 2 DAY)
              )
              AND (la.next_remind_at IS NULL OR la.next_remind_at <= NOW())
            ORDER BY la.due_date ASC
            LIMIT 1000
        ");

        $created = 0;
        foreach ($targets as $assignment) {
            $isOverdue = $assignment['status'] === 'overdue';
            $title = $isOverdue ? 'Course deadlineを超過しています' : 'Course deadlineが近づいています';
            $message = $isOverdue
                ? sprintf('「%s」のCourse deadline(%s)を過ぎています。至急受講してください。', $assignment['project_title'], $assignment['due_date'])
                : sprintf('「%s」のCourse deadlineは %s です。期限内の受講をお願いします。', $assignment['project_title'], $assignment['due_date']);

            $this->db->insert('learning_notifications', [
                'assignment_id' => intval($assignment['id']),
                'user_id' => intval($assignment['user_id']),
                'project_id' => intval($assignment['project_id']),
                'kind' => $isOverdue ? 'overdue' : 'reminder',
                'title' => $title,
                'message' => $message,
                'sent_at' => date('Y-m-d H:i:s')
            ]);

            $days = intval($assignment['remind_every_days'] ?? 3);
            if ($days < 1) {
                $days = 1;
            }
            $this->db->update('learning_assignments', [
                'last_reminded_at' => date('Y-m-d H:i:s'),
                'next_remind_at' => date('Y-m-d H:i:s', strtotime('+' . $days . ' day'))
            ], 'id = ?', [intval($assignment['id'])]);
            $created++;
        }

        return [
            'message' => 'リマインドを作成しました。',
            'created_count' => $created
        ];
    }

    public function applyLogEvent($payload, $authenticatedUserId = null)
    {
        $projectId = intval($payload['project_id'] ?? 0);
        if ($projectId <= 0) {
            return ['updated' => false];
        }

        $viewerUserId = intval($payload['viewer_user_id'] ?? 0);
        if ($viewerUserId <= 0 && $authenticatedUserId) {
            $viewerUserId = intval($authenticatedUserId);
        }
        if ($viewerUserId <= 0) {
            return ['updated' => false];
        }

        $assignment = $this->db->fetchRow(
            "SELECT * FROM learning_assignments WHERE project_id = ? AND user_id = ?",
            [$projectId, $viewerUserId]
        );
        if (!$assignment) {
            return ['updated' => false];
        }

        $eventType = $payload['event_type'] ?? '';
        $update = [
            'last_activity_at' => date('Y-m-d H:i:s')
        ];

        if ($eventType === 'complete') {
            $update['status'] = 'completed';
            $update['completed_at'] = date('Y-m-d H:i:s');
        } else if ($eventType === 'quiz_submit') {
            $score = isset($payload['score']) ? floatval($payload['score']) : null;
            $update['last_quiz_score'] = $score;
            $requiredScore = $assignment['required_score'] !== null ? floatval($assignment['required_score']) : null;
            if ($requiredScore !== null && $score !== null && $score >= $requiredScore) {
                $update['status'] = 'completed';
                $update['completed_at'] = date('Y-m-d H:i:s');
                $this->db->insert('learning_notifications', [
                    'assignment_id' => intval($assignment['id']),
                    'user_id' => $viewerUserId,
                    'project_id' => $projectId,
                    'kind' => 'completion',
                    'title' => '受講を完了しました',
                    'message' => '理解度チェックの合格条subjectを満たしたため、受講完了として記録されました。',
                    'sent_at' => date('Y-m-d H:i:s')
                ]);
            } else if ($assignment['status'] !== 'completed') {
                $update['status'] = 'in_progress';
            }
        } else if (in_array($eventType, ['open', 'progress'], true) && $assignment['status'] !== 'completed') {
            $update['status'] = 'in_progress';
        }

        $this->db->update('learning_assignments', $update, 'id = ?', [intval($assignment['id'])]);
        $this->refreshOverdueStatuses($viewerUserId);

        return ['updated' => true];
    }
}
