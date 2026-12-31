<?php
// ViewingLog.php - Viewログとレポート
require_once __DIR__ . '/AccessControl.php';

class ViewingLog
{
    private $db;
    private $accessControl;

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

    private function applyProjectTitleTranslations(array $rows, $languageCode, $idKey = 'project_id', $titleKey = 'title')
    {
        if (!$rows) {
            return [];
        }

        $language = $this->normalizeLanguageCode($languageCode ?: 'ja');
        if ($language === 'ja') {
            return $rows;
        }

        $projectIds = [];
        foreach ($rows as $row) {
            $projectId = intval($row[$idKey] ?? 0);
            if ($projectId > 0) {
                $projectIds[] = $projectId;
            }
        }
        $projectIds = array_values(array_unique($projectIds));
        if (!$projectIds) {
            return $rows;
        }

        $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
        $translations = $this->db->fetchAll(
            "SELECT project_id, title FROM project_content_translations WHERE project_id IN ({$placeholders}) AND language_code = ?",
            array_merge($projectIds, [$language])
        ) ?: [];

        $translationMap = [];
        foreach ($translations as $translation) {
            $translationMap[intval($translation['project_id'])] = $translation['title'] ?? '';
        }

        foreach ($rows as &$row) {
            $projectId = intval($row[$idKey] ?? 0);
            if ($projectId > 0 && !empty($translationMap[$projectId])) {
                $row[$titleKey] = $translationMap[$projectId];
            }
        }
        unset($row);

        return $rows;
    }

    public function __construct($db)
    {
        $this->db = $db;
        $this->accessControl = new AccessControl($db);
        $this->ensureTable();
    }

    private function ensureTable()
    {
        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_view_logs (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                viewer_user_id INT NULL,
                viewer_name VARCHAR(100) NULL,
                event_type ENUM('open', 'progress', 'complete', 'quiz_submit') NOT NULL,
                watch_seconds FLOAT DEFAULT 0,
                score FLOAT DEFAULT NULL,
                payload_json TEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (viewer_user_id) REFERENCES users(id) ON DELETE SET NULL
            )
        ");
    }

    private function canAnonymousLog($projectId, $sharedKey = null)
    {
        if ($sharedKey) {
            $row = $this->db->fetchRow(
                "SELECT s.id FROM project_shares s JOIN projects p ON p.id=s.project_id
                 WHERE s.project_id = ? AND s.share_key = ? AND s.expiry_date > NOW()
                 AND p.status='published' AND (p.approval_required=0 OR p.approval_status='approved')",
                [intval($projectId), $sharedKey]
            );
            if ($row) {
                return true;
            }
        }

        return false;
    }

    public function create($data, $userId = null)
    {
        if (empty($data['project_id']) || empty($data['event_type'])) {
            throw new Exception('ログの必須項目が不足しています。');
        }

        $projectId = intval($data['project_id']);
        $eventType = $data['event_type'];
        if (!in_array($eventType, ['open', 'progress', 'complete', 'quiz_submit'], true)) {
            throw new Exception('ログTypeが不正です。');
        }

        $viewerUserId = $userId ? intval($userId) : null;

        if ($viewerUserId) {
            if (!$this->accessControl->canViewProject($viewerUserId, $projectId)) {
                throw new Exception('このmanualに対するログ記録authorityがありません。');
            }
        } else {
            $sharedKey = isset($data['shared_key']) ? trim((string)$data['shared_key']) : null;
            if (!$this->canAnonymousLog($projectId, $sharedKey)) {
                throw new Exception('匿名ログ記録が許可されていません。');
            }
        }

        $id = $this->db->insert('project_view_logs', [
            'project_id' => $projectId,
            'viewer_user_id' => $viewerUserId ?: null,
            'viewer_name' => $data['viewer_name'] ?? null,
            'event_type' => $eventType,
            'watch_seconds' => isset($data['watch_seconds']) ? floatval($data['watch_seconds']) : 0,
            'score' => isset($data['score']) ? floatval($data['score']) : null,
            'payload_json' => isset($data['payload']) ? json_encode($data['payload'], JSON_UNESCAPED_UNICODE) : null
        ]);

        return $this->db->fetchRow("SELECT * FROM project_view_logs WHERE id = ?", [$id]);
    }

    public function getByProject($projectId, $userId)
    {
        if (!$this->accessControl->canManageProject($userId, $projectId)) {
            throw new Exception('このmanualのログをViewするauthorityがありません。');
        }

        return $this->db->fetchAll(
            "SELECT * FROM project_view_logs WHERE project_id = ? ORDER BY created_at DESC LIMIT 500",
            [$projectId]
        );
    }

    public function getReport($projectId, $userId)
    {
        if (!$this->accessControl->canManageProject($userId, $projectId)) {
            throw new Exception('このmanualのレポートをViewするauthorityがありません。');
        }

        $summary = $this->db->fetchRow("
            SELECT
                COUNT(*) AS total_events,
                SUM(CASE WHEN event_type = 'open' THEN 1 ELSE 0 END) AS open_count,
                SUM(CASE WHEN event_type = 'complete' THEN 1 ELSE 0 END) AS complete_count,
                AVG(CASE WHEN event_type = 'quiz_submit' THEN score END) AS avg_quiz_score,
                AVG(NULLIF(watch_seconds, 0)) AS avg_watch_seconds
            FROM project_view_logs
            WHERE project_id = ?
        ", [$projectId]);

        $daily = $this->db->fetchAll("
            SELECT DATE(created_at) AS day, COUNT(*) AS events
            FROM project_view_logs
            WHERE project_id = ?
            GROUP BY DATE(created_at)
            ORDER BY day DESC
            LIMIT 30
        ", [$projectId]);

        return [
            'summary' => $summary,
            'daily' => $daily
        ];
    }

    public function getDashboardOverview($userId, $days = 30, $languageCode = null)
    {
        $user = $this->accessControl->getUser($userId);
        if (!$user || $user['role'] !== 'admin') {
            throw new Exception('運用ダッシュボードはadministratorのみViewできます。');
        }

        $days = max(1, min(180, intval($days)));
        $from = date('Y-m-d H:i:s', strtotime('-' . $days . ' days'));

        $summary = $this->db->fetchRow("
            SELECT
                COUNT(DISTINCT p.id) AS total_projects,
                COUNT(DISTINCT CASE WHEN p.status = 'published' THEN p.id ELSE NULL END) AS published_projects,
                SUM(CASE WHEN l.event_type = 'open' THEN 1 ELSE 0 END) AS open_events,
                SUM(CASE WHEN l.event_type = 'complete' THEN 1 ELSE 0 END) AS complete_events,
                AVG(CASE WHEN l.event_type = 'quiz_submit' THEN l.score END) AS avg_quiz_score,
                AVG(CASE WHEN l.watch_seconds > 0 THEN l.watch_seconds END) AS avg_watch_seconds,
                COUNT(DISTINCT CASE
                    WHEN l.event_type = 'open' THEN COALESCE(CONCAT('u:', l.viewer_user_id), CONCAT('n:', l.viewer_name), CONCAT('a:', l.id))
                    ELSE NULL
                END) AS unique_viewers
            FROM projects p
            LEFT JOIN project_view_logs l
                ON l.project_id = p.id
               AND l.created_at >= ?
        ", [$from]) ?: [];

        $viewedProjectsRow = $this->db->fetchRow("
            SELECT COUNT(DISTINCT p.id) AS viewed_projects
            FROM projects p
            INNER JOIN project_view_logs l
                ON l.project_id = p.id
               AND l.event_type = 'open'
               AND l.created_at >= ?
            WHERE p.status = 'published'
        ", [$from]) ?: [];

        $publishedProjects = $this->asInt($summary['published_projects'] ?? 0);
        $openEvents = $this->asInt($summary['open_events'] ?? 0);
        $completeEvents = $this->asInt($summary['complete_events'] ?? 0);
        $viewedProjects = $this->asInt($viewedProjectsRow['viewed_projects'] ?? 0);

        $summaryNormalized = [
            'period_days' => $days,
            'from' => $from,
            'total_projects' => $this->asInt($summary['total_projects'] ?? 0),
            'published_projects' => $publishedProjects,
            'viewed_projects' => $viewedProjects,
            'open_events' => $openEvents,
            'complete_events' => $completeEvents,
            'unique_viewers' => $this->asInt($summary['unique_viewers'] ?? 0),
            'completion_rate' => $openEvents > 0 ? round(($completeEvents / $openEvents) * 100, 1) : 0.0,
            'view_coverage_rate' => $publishedProjects > 0 ? round(($viewedProjects / $publishedProjects) * 100, 1) : 0.0,
            'avg_quiz_score' => $this->asFloat($summary['avg_quiz_score'] ?? null),
            'avg_watch_seconds' => $this->asFloat($summary['avg_watch_seconds'] ?? null)
        ];

        $projectRows = $this->db->fetchAll("
            SELECT
                p.id,
                p.title,
                COALESCE(d.name, 'Not set') AS department_name,
                SUM(CASE WHEN l.event_type = 'open' THEN 1 ELSE 0 END) AS open_count,
                SUM(CASE WHEN l.event_type = 'complete' THEN 1 ELSE 0 END) AS complete_count,
                AVG(CASE WHEN l.event_type = 'quiz_submit' THEN l.score END) AS avg_quiz_score,
                MAX(l.created_at) AS last_activity_at
            FROM projects p
            LEFT JOIN departments d ON d.id = p.department_id
            LEFT JOIN project_view_logs l
                ON l.project_id = p.id
               AND l.created_at >= ?
            GROUP BY p.id, p.title, d.name
            HAVING open_count > 0 OR complete_count > 0 OR avg_quiz_score IS NOT NULL
            ORDER BY open_count DESC, complete_count DESC, p.updated_at DESC
            LIMIT 20
        ", [$from]) ?: [];

        $topProjects = array_map(function ($row) {
            $openCount = $this->asInt($row['open_count'] ?? 0);
            $completeCount = $this->asInt($row['complete_count'] ?? 0);
            return [
                'project_id' => $this->asInt($row['id'] ?? 0),
                'title' => $row['title'] ?? '',
                'department_name' => $row['department_name'] ?? 'Not set',
                'open_count' => $openCount,
                'complete_count' => $completeCount,
                'completion_rate' => $openCount > 0 ? round(($completeCount / $openCount) * 100, 1) : 0.0,
                'avg_quiz_score' => $this->asFloat($row['avg_quiz_score'] ?? null),
                'last_activity_at' => $row['last_activity_at'] ?? null
            ];
        }, $projectRows);
        $topProjects = $this->applyProjectTitleTranslations($topProjects, $languageCode, 'project_id', 'title');

        $viewerRows = $this->db->fetchAll("
            SELECT
                l.viewer_user_id,
                COALESCE(u.username, NULLIF(l.viewer_name, ''), '匿名') AS viewer_label,
                SUM(CASE WHEN l.event_type = 'open' THEN 1 ELSE 0 END) AS open_count,
                SUM(CASE WHEN l.event_type = 'complete' THEN 1 ELSE 0 END) AS complete_count,
                AVG(CASE WHEN l.event_type = 'quiz_submit' THEN l.score END) AS avg_quiz_score,
                MAX(l.created_at) AS last_activity_at
            FROM project_view_logs l
            LEFT JOIN users u ON u.id = l.viewer_user_id
            WHERE l.created_at >= ?
            GROUP BY l.viewer_user_id, l.viewer_name, u.username
            ORDER BY open_count DESC, complete_count DESC, last_activity_at DESC
            LIMIT 30
        ", [$from]) ?: [];

        $viewerStats = array_map(function ($row) {
            $openCount = $this->asInt($row['open_count'] ?? 0);
            $completeCount = $this->asInt($row['complete_count'] ?? 0);
            return [
                'viewer_user_id' => $row['viewer_user_id'] !== null ? $this->asInt($row['viewer_user_id']) : null,
                'viewer_label' => $row['viewer_label'] ?? '匿名',
                'open_count' => $openCount,
                'complete_count' => $completeCount,
                'completion_rate' => $openCount > 0 ? round(($completeCount / $openCount) * 100, 1) : 0.0,
                'avg_quiz_score' => $this->asFloat($row['avg_quiz_score'] ?? null),
                'last_activity_at' => $row['last_activity_at'] ?? null
            ];
        }, $viewerRows);

        $departmentRows = $this->db->fetchAll("
            SELECT
                COALESCE(d.name, 'Not set') AS department_name,
                COUNT(DISTINCT p.id) AS project_count,
                SUM(CASE WHEN l.event_type = 'open' THEN 1 ELSE 0 END) AS open_count,
                SUM(CASE WHEN l.event_type = 'complete' THEN 1 ELSE 0 END) AS complete_count,
                AVG(CASE WHEN l.event_type = 'quiz_submit' THEN l.score END) AS avg_quiz_score
            FROM projects p
            LEFT JOIN departments d ON d.id = p.department_id
            LEFT JOIN project_view_logs l
                ON l.project_id = p.id
               AND l.created_at >= ?
            GROUP BY COALESCE(d.name, 'Not set')
            ORDER BY open_count DESC, project_count DESC
            LIMIT 20
        ", [$from]) ?: [];

        $departmentStats = array_map(function ($row) {
            $openCount = $this->asInt($row['open_count'] ?? 0);
            $completeCount = $this->asInt($row['complete_count'] ?? 0);
            return [
                'department_name' => $row['department_name'] ?? 'Not set',
                'project_count' => $this->asInt($row['project_count'] ?? 0),
                'open_count' => $openCount,
                'complete_count' => $completeCount,
                'completion_rate' => $openCount > 0 ? round(($completeCount / $openCount) * 100, 1) : 0.0,
                'avg_quiz_score' => $this->asFloat($row['avg_quiz_score'] ?? null)
            ];
        }, $departmentRows);

        $dailyRows = $this->db->fetchAll("
            SELECT
                DATE(created_at) AS day,
                SUM(CASE WHEN event_type = 'open' THEN 1 ELSE 0 END) AS open_count,
                SUM(CASE WHEN event_type = 'complete' THEN 1 ELSE 0 END) AS complete_count,
                AVG(CASE WHEN event_type = 'quiz_submit' THEN score END) AS avg_quiz_score
            FROM project_view_logs
            WHERE created_at >= ?
            GROUP BY DATE(created_at)
            ORDER BY day ASC
        ", [$from]) ?: [];

        $dailyTrend = array_map(function ($row) {
            $openCount = $this->asInt($row['open_count'] ?? 0);
            $completeCount = $this->asInt($row['complete_count'] ?? 0);
            return [
                'day' => $row['day'],
                'open_count' => $openCount,
                'complete_count' => $completeCount,
                'completion_rate' => $openCount > 0 ? round(($completeCount / $openCount) * 100, 1) : 0.0,
                'avg_quiz_score' => $this->asFloat($row['avg_quiz_score'] ?? null)
            ];
        }, $dailyRows);

        $recentRows = $this->db->fetchAll("
            SELECT
                l.id,
                l.created_at,
                l.event_type,
                l.watch_seconds,
                l.score,
                p.id AS project_id,
                p.title AS project_title,
                COALESCE(u.username, NULLIF(l.viewer_name, ''), '匿名') AS viewer_label
            FROM project_view_logs l
            INNER JOIN projects p ON p.id = l.project_id
            LEFT JOIN users u ON u.id = l.viewer_user_id
            WHERE l.created_at >= ?
            ORDER BY l.created_at DESC
            LIMIT 50
        ", [$from]) ?: [];

        $recentEvents = array_map(function ($row) {
            return [
                'id' => $this->asInt($row['id'] ?? 0),
                'created_at' => $row['created_at'] ?? null,
                'event_type' => $row['event_type'] ?? '',
                'watch_seconds' => $this->asFloat($row['watch_seconds'] ?? null),
                'score' => $this->asFloat($row['score'] ?? null),
                'project_id' => $this->asInt($row['project_id'] ?? 0),
                'project_title' => $row['project_title'] ?? '',
                'viewer_label' => $row['viewer_label'] ?? '匿名'
            ];
        }, $recentRows);
        $recentEvents = $this->applyProjectTitleTranslations($recentEvents, $languageCode, 'project_id', 'project_title');

        return [
            'summary' => $summaryNormalized,
            'top_projects' => $topProjects,
            'viewer_stats' => $viewerStats,
            'department_stats' => $departmentStats,
            'daily_trend' => $dailyTrend,
            'recent_events' => $recentEvents
        ];
    }

    private function asInt($value)
    {
        return $value !== null ? intval($value) : 0;
    }

    private function asFloat($value)
    {
        return $value !== null ? round(floatval($value), 1) : null;
    }
}
