<?php
// NotificationCenter.php - アプリ通知（承認/運用）統合

class NotificationCenter
{
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
        $this->ensureSchema();
    }

    private function ensureSchema()
    {
        $this->db->query("
            CREATE TABLE IF NOT EXISTS app_notifications (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                kind VARCHAR(40) NOT NULL DEFAULT 'info',
                title VARCHAR(255) NOT NULL,
                message TEXT NOT NULL,
                link_url VARCHAR(255) NULL,
                payload_json LONGTEXT NULL,
                read_at DATETIME NULL,
                created_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_app_notice_user_read_created (user_id, read_at, created_at),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");

        // 既存環境向け: learning_notifications が無い場合もNotification listが壊れないように作成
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
                INDEX idx_learning_notice_user (user_id, read_at, created_at)
            )
        ");
    }

    public function create($userId, $kind, $title, $message, $linkUrl = null, $payload = null, $createdBy = null)
    {
        $targetUserId = intval($userId);
        if ($targetUserId <= 0) {
            return null;
        }

        $id = $this->db->insert('app_notifications', [
            'user_id' => $targetUserId,
            'kind' => trim(strval($kind ?: 'info')),
            'title' => trim(strval($title ?: '通知')),
            'message' => trim(strval($message ?: '')),
            'link_url' => $linkUrl ? trim(strval($linkUrl)) : null,
            'payload_json' => $payload !== null ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null,
            'created_by' => $createdBy ? intval($createdBy) : null
        ]);

        return intval($id ?: 0);
    }

    public function notifyUsers($userIds, $kind, $title, $message, $linkUrl = null, $payload = null, $createdBy = null)
    {
        $unique = [];
        foreach ((array)$userIds as $id) {
            $n = intval($id);
            if ($n > 0) {
                $unique[$n] = true;
            }
        }

        $created = 0;
        foreach (array_keys($unique) as $userId) {
            $id = $this->create($userId, $kind, $title, $message, $linkUrl, $payload, $createdBy);
            if ($id) {
                $created++;
            }
        }

        return $created;
    }

    public function getUnreadCount($userId)
    {
        $uid = intval($userId);
        if ($uid <= 0) {
            return 0;
        }

        $app = $this->db->fetchRow(
            "SELECT COUNT(*) AS cnt FROM app_notifications WHERE user_id = ? AND read_at IS NULL",
            [$uid]
        );
        $learning = $this->db->fetchRow(
            "SELECT COUNT(*) AS cnt FROM learning_notifications WHERE user_id = ? AND read_at IS NULL",
            [$uid]
        );

        return intval($app['cnt'] ?? 0) + intval($learning['cnt'] ?? 0);
    }

    public function listForUser($userId, $query = [])
    {
        $uid = intval($userId);
        if ($uid <= 0) {
            return [
                'unread_count' => 0,
                'items' => []
            ];
        }

        $limit = intval($query['limit'] ?? 30);
        if ($limit < 1) {
            $limit = 1;
        }
        if ($limit > 100) {
            $limit = 100;
        }

        $appRows = $this->db->fetchAll(
            "SELECT id, kind, title, message, link_url, payload_json, read_at, created_at
             FROM app_notifications
             WHERE user_id = ?
             ORDER BY created_at DESC
             LIMIT {$limit}",
            [$uid]
        ) ?: [];

        $learningRows = $this->db->fetchAll(
            "SELECT id, kind, title, message, project_id, read_at, created_at
             FROM learning_notifications
             WHERE user_id = ?
             ORDER BY created_at DESC
             LIMIT {$limit}",
            [$uid]
        ) ?: [];

        $items = [];
        foreach ($appRows as $row) {
            $items[] = [
                'id' => intval($row['id']),
                'source' => 'app',
                'kind' => $row['kind'] ?? 'info',
                'title' => $row['title'] ?? '通知',
                'message' => $row['message'] ?? '',
                'link_url' => $row['link_url'] ?? null,
                'read_at' => $row['read_at'] ?? null,
                'created_at' => $row['created_at'] ?? null
            ];
        }

        foreach ($learningRows as $row) {
            $projectId = intval($row['project_id'] ?? 0);
            $items[] = [
                'id' => intval($row['id']),
                'source' => 'learning',
                'kind' => 'learning_' . ($row['kind'] ?? 'notice'),
                'title' => $row['title'] ?? '受講通知',
                'message' => $row['message'] ?? '',
                'link_url' => $projectId > 0 ? ('view.html?id=' . $projectId) : null,
                'read_at' => $row['read_at'] ?? null,
                'created_at' => $row['created_at'] ?? null
            ];
        }

        usort($items, function ($a, $b) {
            return strcmp(strval($b['created_at'] ?? ''), strval($a['created_at'] ?? ''));
        });

        if (count($items) > $limit) {
            $items = array_slice($items, 0, $limit);
        }

        return [
            'unread_count' => $this->getUnreadCount($uid),
            'items' => $items
        ];
    }

    public function markRead($notificationId, $userId, $source = 'app')
    {
        $uid = intval($userId);
        $id = intval($notificationId);
        if ($uid <= 0 || $id <= 0) {
            throw new Exception('通知IDが不正です。');
        }

        $sourceName = strtolower(trim(strval($source ?: 'app')));
        $now = date('Y-m-d H:i:s');

        if ($sourceName === 'learning') {
            $this->db->update('learning_notifications', [
                'read_at' => $now
            ], 'id = ? AND user_id = ?', [$id, $uid]);
        } else {
            $this->db->update('app_notifications', [
                'read_at' => $now
            ], 'id = ? AND user_id = ?', [$id, $uid]);
        }

        return [
            'message' => 'The notification was marked as read.',
            'unread_count' => $this->getUnreadCount($uid)
        ];
    }

    public function markAllRead($userId)
    {
        $uid = intval($userId);
        if ($uid <= 0) {
            throw new Exception('ユーザーが不正です。');
        }

        $now = date('Y-m-d H:i:s');
        $this->db->query("UPDATE app_notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL", [$now, $uid]);
        $this->db->query("UPDATE learning_notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL", [$now, $uid]);

        return [
            'message' => 'すべてのThe notification was marked as read.',
            'unread_count' => $this->getUnreadCount($uid)
        ];
    }
}
