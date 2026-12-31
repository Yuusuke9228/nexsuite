-- 実行前に対象データベースを選択してください。

-- 部署テーブル
CREATE TABLE IF NOT EXISTS departments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    description TEXT,
    parent_id INT NULL,
    approval_route_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

-- 作業タイプテーブル
CREATE TABLE IF NOT EXISTS task_types (
    id INT AUTO_INCREMENT PRIMARY KEY,
    department_id INT,
    name VARCHAR(100) NOT NULL,
    description TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE
);

-- ユーザーテーブル
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    email VARCHAR(100) NOT NULL UNIQUE,
    full_name VARCHAR(100),
    department_id INT,
    role ENUM('admin', 'editor', 'viewer') DEFAULT 'viewer',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (department_id) REFERENCES departments(id)
);

CREATE TABLE IF NOT EXISTS schema_migrations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    version VARCHAR(64) NOT NULL UNIQUE,
    migration_name VARCHAR(255) NOT NULL,
    checksum CHAR(40) NOT NULL DEFAULT '',
    applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- 承認フロー会社設定
CREATE TABLE IF NOT EXISTS approval_company_settings (
    id TINYINT PRIMARY KEY,
    default_approval_required TINYINT(1) NOT NULL DEFAULT 0,
    updated_by INT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
);

INSERT INTO approval_company_settings (id, default_approval_required)
SELECT 1, 0 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM approval_company_settings WHERE id = 1);

CREATE TABLE IF NOT EXISTS system_settings (
    setting_key VARCHAR(120) PRIMARY KEY,
    setting_value LONGTEXT NULL,
    updated_by INT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
);

-- 承認ルート定義
CREATE TABLE IF NOT EXISTS approval_routes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    description TEXT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS approval_route_steps (
    id INT AUTO_INCREMENT PRIMARY KEY,
    route_id INT NOT NULL,
    step_order INT NOT NULL,
    step_name VARCHAR(120) NULL,
    approver_type ENUM('admin', 'user') NOT NULL DEFAULT 'admin',
    approver_user_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (route_id) REFERENCES approval_routes(id) ON DELETE CASCADE,
    FOREIGN KEY (approver_user_id) REFERENCES users(id) ON DELETE SET NULL,
    UNIQUE KEY uniq_route_step_order (route_id, step_order)
);

CREATE INDEX idx_departments_parent_id ON departments(parent_id);
CREATE INDEX idx_departments_approval_route_id ON departments(approval_route_id);

-- プロジェクトテーブル
CREATE TABLE IF NOT EXISTS projects (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    description TEXT,
    department_id INT,
    task_type_id INT,
    created_by INT NOT NULL,
    status ENUM('draft', 'published', 'archived') DEFAULT 'draft',
    visibility ENUM('private', 'department', 'selected_users', 'selected_departments', 'company') NOT NULL DEFAULT 'department',
    default_language VARCHAR(16) NOT NULL DEFAULT 'ja',
    approval_required TINYINT(1) NOT NULL DEFAULT 0,
    approval_status ENUM('not_required', 'draft', 'pending', 'approved', 'rejected') NOT NULL DEFAULT 'not_required',
    approval_requested_by INT NULL,
    approval_requested_at DATETIME NULL,
    approval_reviewed_by INT NULL,
    approval_reviewed_at DATETIME NULL,
    approval_comment TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (department_id) REFERENCES departments(id),
    FOREIGN KEY (task_type_id) REFERENCES task_types(id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    FOREIGN KEY (approval_requested_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (approval_reviewed_by) REFERENCES users(id) ON DELETE SET NULL
);

-- メディアファイルテーブル
CREATE TABLE IF NOT EXISTS media_files (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    file_name VARCHAR(255) NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    file_type ENUM('video', 'image') NOT NULL,
    file_size BIGINT UNSIGNED NOT NULL,
    duration FLOAT DEFAULT NULL,
    source_duration FLOAT DEFAULT NULL,
    edited_duration FLOAT DEFAULT NULL,
    edit_plan_json LONGTEXT NULL,
    created_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id)
);

-- エレメントテーブル (テキスト、図形など)
CREATE TABLE IF NOT EXISTS elements (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    element_type ENUM('text', 'rectangle', 'circle', 'arrow', 'image') NOT NULL,
    content TEXT,
    position_x FLOAT NOT NULL,
    position_y FLOAT NOT NULL,
    width FLOAT,
    height FLOAT,
    rotation FLOAT DEFAULT 0,
    color VARCHAR(30),
    background VARCHAR(30),
    font_size INT,
    font_family VARCHAR(100),
    border_width INT,
    border_color VARCHAR(30),
    opacity FLOAT DEFAULT 1,
    start_time FLOAT,
    end_time FLOAT,
    z_index INT DEFAULT 0,
    created_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id)
);

-- タイムラインテーブル
CREATE TABLE IF NOT EXISTS timeline (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    media_id INT,
    element_id INT,
    start_time FLOAT NOT NULL,
    end_time FLOAT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (media_id) REFERENCES media_files(id) ON DELETE CASCADE,
    FOREIGN KEY (element_id) REFERENCES elements(id) ON DELETE CASCADE
);

-- 共有リンク管理テーブル
CREATE TABLE IF NOT EXISTS project_shares (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    share_key VARCHAR(64) NOT NULL UNIQUE,
    created_by INT NOT NULL,
    expiry_date DATETIME NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id)
);

-- インデックス追加
CREATE INDEX idx_project_shares_key ON project_shares(share_key);

CREATE INDEX idx_project_shares_project ON project_shares(project_id);

-- 手順ステップ管理テーブル
CREATE TABLE IF NOT EXISTS project_steps (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    step_time FLOAT NOT NULL DEFAULT 0,
    step_text TEXT NOT NULL,
    ai_title VARCHAR(255) NULL,
    ai_description TEXT NULL,
    ai_requires_review TINYINT(1) NOT NULL DEFAULT 0,
    ai_confidence FLOAT NOT NULL DEFAULT 0,
    ai_video_type VARCHAR(64) NULL,
    ai_source_mode VARCHAR(32) NULL,
    ai_thumbnail_path VARCHAR(255) NULL,
    ai_meta_json LONGTEXT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    created_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
);

CREATE INDEX idx_project_steps_project_time ON project_steps(project_id, sort_order, step_time);

CREATE TABLE IF NOT EXISTS project_ai_analysis_logs (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    media_id INT NOT NULL,
    video_type VARCHAR(64) NOT NULL DEFAULT 'mixed',
    analysis_mode VARCHAR(32) NOT NULL DEFAULT 'mixed',
    pipeline_route VARCHAR(120) NOT NULL DEFAULT '',
    status ENUM('success', 'failed') NOT NULL DEFAULT 'success',
    error_stage VARCHAR(80) NULL,
    error_message TEXT NULL,
    sources_json LONGTEXT NULL,
    result_json LONGTEXT NULL,
    created_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ai_logs_project_created (project_id, created_at),
    INDEX idx_ai_logs_status (status, created_at),
    INDEX idx_ai_logs_creator (created_by, created_at),
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
);

-- projects テーブルに説明テキスト用のフィールドを追加
ALTER TABLE
    projects
ADD
    COLUMN detailed_description TEXT
AFTER
    description;

ALTER TABLE
    projects
ADD
    COLUMN tags TEXT
AFTER
    detailed_description;

ALTER TABLE
    projects
ADD
    COLUMN is_template TINYINT(1) DEFAULT 0
AFTER
    tags;

ALTER TABLE
    projects
ADD
    COLUMN template_category VARCHAR(100) NULL
AFTER
    is_template;

ALTER TABLE
    projects
ADD
    COLUMN source_template_id INT NULL
AFTER
    template_category;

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
);

CREATE INDEX idx_subtitles_project_lang_time ON project_subtitles(project_id, language_code, start_time);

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
);

CREATE INDEX idx_quizzes_project_order ON project_quizzes(project_id, sort_order);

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
);

CREATE INDEX idx_view_logs_project_created ON project_view_logs(project_id, created_at);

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
);

CREATE TABLE IF NOT EXISTS project_versions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    changed_by INT NOT NULL,
    change_note VARCHAR(255) DEFAULT NULL,
    snapshot_json LONGTEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS project_approval_requests (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    requested_by INT NOT NULL,
    route_id INT NULL,
    current_step_order INT NOT NULL DEFAULT 1,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    request_comment TEXT NULL,
    review_comment TEXT NULL,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE INDEX idx_project_approval_project ON project_approval_requests(project_id);
CREATE INDEX idx_project_approval_status ON project_approval_requests(status);
CREATE INDEX idx_project_approval_created ON project_approval_requests(created_at);
CREATE INDEX idx_project_approval_route ON project_approval_requests(route_id);

CREATE TABLE IF NOT EXISTS project_approval_request_steps (
    id INT AUTO_INCREMENT PRIMARY KEY,
    request_id INT NOT NULL,
    project_id INT NOT NULL,
    step_order INT NOT NULL,
    step_name VARCHAR(120) NULL,
    approver_type ENUM('admin', 'user') NOT NULL DEFAULT 'admin',
    approver_user_id INT NULL,
    status ENUM('pending', 'approved', 'rejected', 'skipped') NOT NULL DEFAULT 'pending',
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    review_comment TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (request_id) REFERENCES project_approval_requests(id) ON DELETE CASCADE,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (approver_user_id) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL,
    UNIQUE KEY uniq_request_step (request_id, step_order)
);

CREATE TABLE IF NOT EXISTS knowledge_assets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    asset_type ENUM('video_manual', 'procedure', 'policy', 'training', 'checklist', 'qa', 'document', 'note') NOT NULL DEFAULT 'document',
    summary TEXT NULL,
    body_markdown LONGTEXT NULL,
    department_id INT NULL,
    task_type_id INT NULL,
    linked_project_id INT NULL,
    status ENUM('draft', 'published', 'archived') NOT NULL DEFAULT 'draft',
    visibility ENUM('private', 'department', 'selected_users', 'selected_departments', 'company') NOT NULL DEFAULT 'department',
    default_language VARCHAR(16) NOT NULL DEFAULT 'ja',
    tags TEXT NULL,
    created_by INT NOT NULL,
    updated_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
    FOREIGN KEY (task_type_id) REFERENCES task_types(id) ON DELETE SET NULL,
    FOREIGN KEY (linked_project_id) REFERENCES projects(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE INDEX idx_knowledge_assets_status ON knowledge_assets(status);
CREATE INDEX idx_knowledge_assets_type ON knowledge_assets(asset_type);
CREATE INDEX idx_knowledge_assets_department ON knowledge_assets(department_id);
CREATE INDEX idx_knowledge_assets_updated ON knowledge_assets(updated_at);

CREATE TABLE IF NOT EXISTS knowledge_asset_attachments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    asset_id INT NOT NULL,
    file_name VARCHAR(255) NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NULL,
    file_size BIGINT NOT NULL DEFAULT 0,
    uploaded_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (asset_id) REFERENCES knowledge_assets(id) ON DELETE CASCADE,
    FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE CASCADE
);

CREATE INDEX idx_knowledge_attachment_asset ON knowledge_asset_attachments(asset_id);

CREATE TABLE IF NOT EXISTS knowledge_asset_versions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    asset_id INT NOT NULL,
    version_no INT NOT NULL,
    snapshot_json LONGTEXT NOT NULL,
    change_note VARCHAR(255) NULL,
    changed_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (asset_id) REFERENCES knowledge_assets(id) ON DELETE CASCADE,
    FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE KEY uniq_asset_version (asset_id, version_no)
);

CREATE TABLE IF NOT EXISTS project_access_users (
    project_id INT NOT NULL,
    user_id INT NOT NULL,
    granted_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (project_id, user_id),
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE INDEX idx_project_access_user ON project_access_users(user_id);

CREATE TABLE IF NOT EXISTS project_content_translations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    language_code VARCHAR(16) NOT NULL,
    title VARCHAR(255) NOT NULL,
    description TEXT NULL,
    detailed_description LONGTEXT NULL,
    created_by INT NULL,
    updated_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_project_content_translation (project_id, language_code),
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS knowledge_asset_access_users (
    asset_id INT NOT NULL,
    user_id INT NOT NULL,
    granted_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (asset_id, user_id),
    FOREIGN KEY (asset_id) REFERENCES knowledge_assets(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE INDEX idx_knowledge_access_user ON knowledge_asset_access_users(user_id);

CREATE TABLE IF NOT EXISTS knowledge_asset_translations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    asset_id INT NOT NULL,
    language_code VARCHAR(16) NOT NULL,
    title VARCHAR(255) NOT NULL,
    summary TEXT NULL,
    body_markdown LONGTEXT NULL,
    created_by INT NULL,
    updated_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_knowledge_asset_translation (asset_id, language_code),
    FOREIGN KEY (asset_id) REFERENCES knowledge_assets(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS project_access_departments (
    project_id INT NOT NULL,
    department_id INT NOT NULL,
    granted_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (project_id, department_id),
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE,
    FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE INDEX idx_project_access_department ON project_access_departments(department_id);

CREATE TABLE IF NOT EXISTS knowledge_asset_access_departments (
    asset_id INT NOT NULL,
    department_id INT NOT NULL,
    granted_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (asset_id, department_id),
    FOREIGN KEY (asset_id) REFERENCES knowledge_assets(id) ON DELETE CASCADE,
    FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE,
    FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE INDEX idx_knowledge_access_department ON knowledge_asset_access_departments(department_id);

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
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS project_tasks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    instruction TEXT NOT NULL,
    assigned_to INT NULL,
    status ENUM('todo', 'doing', 'done') DEFAULT 'todo',
    due_date DATE NULL,
    created_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (assigned_to) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS project_bookmarks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    user_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_project_user (project_id, user_id),
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS project_narrations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    language_code VARCHAR(10) NOT NULL DEFAULT 'ja',
    file_name VARCHAR(255) NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    file_size INT NOT NULL DEFAULT 0,
    created_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS sso_settings (
    id INT PRIMARY KEY,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    provider_name VARCHAR(100) NOT NULL DEFAULT 'Enterprise IdP',
    saml_issuer VARCHAR(255) NULL,
    saml_entrypoint_url VARCHAR(512) NULL,
    saml_certificate TEXT NULL,
    header_mode_enabled TINYINT(1) NOT NULL DEFAULT 1,
    trusted_header_email VARCHAR(100) NOT NULL DEFAULT 'X-SSO-Email',
    trusted_header_name VARCHAR(100) NOT NULL DEFAULT 'X-SSO-Name',
    trusted_header_external_id VARCHAR(100) NOT NULL DEFAULT 'X-SSO-External-Id',
    trusted_header_issuer VARCHAR(100) NOT NULL DEFAULT 'X-SSO-Issuer',
    default_role ENUM('admin', 'editor', 'viewer') NOT NULL DEFAULT 'viewer',
    auto_provision TINYINT(1) NOT NULL DEFAULT 1,
    updated_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
);

INSERT INTO sso_settings (id) VALUES (1)
ON DUPLICATE KEY UPDATE id = id;

CREATE TABLE IF NOT EXISTS sso_identities (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    issuer VARCHAR(255) NOT NULL,
    external_id VARCHAR(255) NOT NULL,
    email VARCHAR(255) NULL,
    last_login_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_sso_identity (issuer, external_id),
    INDEX idx_sso_user (user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS scim_tokens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    label VARCHAR(120) NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    expires_at DATETIME NULL,
    last_used_at DATETIME NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
);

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
);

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
);

CREATE TABLE IF NOT EXISTS audit_logs (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    actor_user_id INT NULL,
    actor_source ENUM('user', 'scim', 'system', 'anonymous') NOT NULL DEFAULT 'user',
    http_method VARCHAR(10) NOT NULL,
    resource_type VARCHAR(64) NULL,
    resource_id VARCHAR(128) NULL,
    action_name VARCHAR(128) NULL,
    request_json LONGTEXT NULL,
    response_json LONGTEXT NULL,
    status_code INT NOT NULL DEFAULT 200,
    ip_address VARCHAR(64) NULL,
    user_agent VARCHAR(255) NULL,
    prev_hash CHAR(64) NOT NULL,
    entry_hash CHAR(64) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_audit_created (created_at),
    INDEX idx_audit_actor (actor_user_id),
    INDEX idx_audit_resource (resource_type, resource_id),
    FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
);
