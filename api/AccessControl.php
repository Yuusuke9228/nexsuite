<?php
// AccessControl.php - manual permission checks

require_once __DIR__ . '/UserDepartmentResolver.php';

class AccessControl
{
    private $db;
    private $departmentResolver;

    public function __construct($db)
    {
        $this->db = $db;
        $this->departmentResolver = new UserDepartmentResolver($db);
    }

    public function getUser($userId)
    {
        if (!$userId) {
            return null;
        }
        $user = $this->db->fetchRow("SELECT id, role, department_id FROM users WHERE id = ?", [intval($userId)]);
        if (!$user) {
            return null;
        }
        $rows = $this->departmentResolver->hydrateUsers([$user]);
        return $rows[0] ?? $user;
    }

    public function getProject($projectId)
    {
        $project = $this->db->fetchRow(
            "SELECT id, created_by, department_id, status, visibility, approval_required, approval_status FROM projects WHERE id = ?",
            [intval($projectId)]
        );
        if (!$project) {
            throw new Exception('The manual could not be found.');
        }
        return $project;
    }

    private function isProjectPendingApprover($projectId, $userId)
    {
        if (!$userId) {
            return false;
        }

        $approvalStep = $this->db->fetchRow("
            SELECT s.id
            FROM project_approval_requests r
            INNER JOIN project_approval_request_steps s ON s.request_id = r.id
            WHERE r.project_id = ?
              AND r.status = 'pending'
              AND s.status = 'pending'
              AND s.approver_type = 'user'
              AND s.approver_user_id = ?
            ORDER BY r.id DESC, s.step_order ASC
            LIMIT 1
        ", [intval($projectId), intval($userId)]);

        return !!$approvalStep;
    }

    private function isProjectExplicitViewer($projectId, $userId)
    {
        if (!$userId) {
            return false;
        }

        $row = $this->db->fetchRow(
            "SELECT 1 FROM project_access_users WHERE project_id = ? AND user_id = ? LIMIT 1",
            [intval($projectId), intval($userId)]
        );

        return !!$row;
    }

    private function userHasProjectDepartment(array $user, $projectDepartmentId)
    {
        $projectDepartmentId = intval($projectDepartmentId ?? 0);
        if ($projectDepartmentId <= 0) {
            return false;
        }

        foreach (($user['department_ids'] ?? []) as $departmentId) {
            if (intval($departmentId) === $projectDepartmentId) {
                return true;
            }
        }
        return false;
    }

    private function isProjectDepartmentViewer($projectId, $departmentIds)
    {
        if (!is_array($departmentIds) || empty($departmentIds)) {
            return false;
        }

        foreach ($departmentIds as $departmentId) {
            $row = $this->db->fetchRow(
                "SELECT 1 FROM project_access_departments WHERE project_id = ? AND department_id = ? LIMIT 1",
                [intval($projectId), intval($departmentId)]
            );
            if ($row) {
                return true;
            }
        }

        return false;
    }

    public function canViewProject($userId, $projectId)
    {
        $project = $this->getProject($projectId);
        $visibility = strval($project['visibility'] ?? 'department');
        $isApproved = intval($project['approval_required'] ?? 0) !== 1 || (($project['approval_status'] ?? '') === 'approved');

        if (!$userId) {
            return $project['status'] === 'published' && $isApproved && $visibility === 'company';
        }

        $user = $this->getUser($userId);
        if (!$user) {
            return false;
        }

        if ($user['role'] === 'admin') {
            return true;
        }

        if (intval($project['created_by']) === intval($userId)) {
            return true;
        }

        if ($user['role'] === 'editor' && $this->userHasProjectDepartment($user, $project['department_id'] ?? null)) {
            return true;
        }

        if ($this->isProjectPendingApprover($projectId, $userId)) {
            return true;
        }

        if ($project['status'] !== 'published' || !$isApproved) {
            return false;
        }

        if ($visibility === 'company') {
            return true;
        }

        if ($visibility === 'department') {
            return $this->userHasProjectDepartment($user, $project['department_id'] ?? null);
        }

        if ($visibility === 'selected_users') {
            return $this->isProjectExplicitViewer($projectId, $userId);
        }

        if ($visibility === 'selected_departments') {
            return $this->isProjectDepartmentViewer($projectId, $user['department_ids'] ?? []);
        }

        return false;
    }

    public function canManageProject($userId, $projectId)
    {
        if (!$userId) {
            return false;
        }

        $user = $this->getUser($userId);
        if (!$user) {
            return false;
        }

        $project = $this->getProject($projectId);

        if ($user['role'] === 'admin') {
            return true;
        }

        if (intval($project['created_by']) === intval($userId)) {
            return true;
        }

        if ($user['role'] === 'editor' && $this->userHasProjectDepartment($user, $project['department_id'] ?? null)) {
            return true;
        }

        return false;
    }
}
