<?php http_response_code(503); exit('Run php scripts/manage.php install from the server terminal.'); ?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="utf-8"/>
<meta content="width=device-width, initial-scale=1.0" name="viewport"/>
<title data-i18n="install.pageTitle">First time setup - NexSuite</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet"/>
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet"/>
<link href="favicon.svg?v=20260310" rel="icon" type="image/svg+xml"/>
<link href="css/style.css" rel="stylesheet"/>
<script src="js/install-guard.js?v=20260313b"></script>
<script src="js/i18n.js?v=20260409a"></script>
<style>
        body.install-page {
            min-height: 100vh;
            background:
                radial-gradient(circle at top left, rgba(191, 92, 123, 0.16), transparent 30%),
                linear-gradient(180deg, #f5f7fb 0%, #eef3f8 100%);
        }

        .install-shell {
            max-width: 1180px;
        }

        .install-card {
            border: 1px solid #dce3ec;
            border-radius: 22px;
            box-shadow: 0 22px 44px rgba(21, 35, 52, 0.08);
        }
    </style>
</head>
<body class="install-page">
<div class="container install-shell py-4 py-lg-5">
<div class="workspace-header workspace-header-rose mb-4">
<div class="workspace-header-copy">
<span class="workspace-kicker" data-i18n="install.kicker">Install</span>
<div class="workspace-heading">
<span class="workspace-header-icon"><i class="fas fa-wand-magic-sparkles"></i></span>
<h1 data-i18n="install.heading">First time setup</h1>
</div>
</div>
<div class="workspace-header-actions">
<span class="small text-white-50" data-i18n="install.status.checking" id="install-status">Confirming installation status...</span>
</div>
</div>
<div id="install-page-copy-root"></div>
<div class="alert alert-danger" id="install-alert" style="display:none;"></div>
<form class="row g-4" id="install-form">
<div class="col-lg-6">
<div class="card install-card h-100">
<div class="card-header" data-i18n="install.section.database">database connection</div>
<div class="card-body">
<div class="row g-3">
<div class="col-md-8">
<label class="form-label" data-i18n="install.field.dbHost" for="db-host">DB host</label>
<input class="form-control" id="db-host" required="" type="text" value="localhost"/>
</div>
<div class="col-md-4">
<label class="form-label" data-i18n="install.field.port" for="db-port">port</label>
<input class="form-control" id="db-port" required="" type="number" value="3306"/>
</div>
</div>
<div class="mt-3">
<label class="form-label" data-i18n="install.field.dbSocket" for="db-socket">DB socket</label>
<input class="form-control" data-i18n-placeholder="install.placeholder.dbSocket" id="db-socket" placeholder="/path/to/mysql.sock" type="text"/>
</div>
<div class="row g-3 mt-1">
<div class="col-md-6">
<label class="form-label" data-i18n="install.field.dbName" for="db-name">DB name</label>
<input class="form-control" id="db-name" required="" type="text" value="video_manual_app"/>
</div>
<div class="col-md-6">
<label class="form-label" data-i18n="install.field.charset" for="db-charset">character code</label>
<input class="form-control" id="db-charset" required="" type="text" value="utf8mb4"/>
</div>
</div>
<div class="row g-3 mt-1">
<div class="col-md-6">
<label class="form-label" data-i18n="install.field.dbUser" for="db-user">DB user</label>
<input class="form-control" id="db-user" required="" type="text"/>
</div>
<div class="col-md-6">
<label class="form-label" data-i18n="install.field.dbPassword" for="db-pass">DB password</label>
<input class="form-control" id="db-pass" type="password"/>
</div>
</div>
<button class="btn btn-outline-secondary mt-4" id="btn-test-db" type="button">
<i class="fas fa-plug me-2"></i><span data-i18n="install.action.testConnection">Connection test</span>
</button>
</div>
</div>
</div>
<div class="col-lg-6">
<div class="card install-card h-100">
<div class="card-header" data-i18n="install.section.app">App basic settings</div>
<div class="card-body">
<div class="mb-3">
<label class="form-label" data-i18n="install.field.appUrl" for="app-url">App URL</label>
<input class="form-control" id="app-url" required="" type="url"/>
</div>
<div class="mb-3">
<label class="form-label" data-i18n="install.field.basePath" for="app-base-path">base path</label>
<input class="form-control" data-i18n-placeholder="install.placeholder.basePath" id="app-base-path" placeholder="/video-manual-app" type="text"/>
</div>
<div class="mb-3">
<label class="form-label" data-i18n="install.field.allowedOrigins" for="allowed-origins">allowed origins</label>
<input class="form-control" data-i18n-placeholder="install.placeholder.allowedOrigins" id="allowed-origins" placeholder="https://example.com" type="text"/>
</div>
<div class="form-check form-switch">
<input class="form-check-input" id="session-cookie-secure" type="checkbox"/>
<label class="form-check-label" data-i18n="install.option.secureCookie" for="session-cookie-secure">Enable Secure Cookie for HTTPS environment</label>
</div>
</div>
</div>
</div>
<div class="col-lg-6">
<div class="card install-card h-100">
<div class="card-header" data-i18n="install.section.admin">Initial administrator</div>
<div class="card-body">
<div class="row g-3">
<div class="col-md-6">
<label class="form-label" data-i18n="install.field.username" for="admin-username">username</label>
<input class="form-control" id="admin-username" required="" type="text" value="admin"/>
</div>
<div class="col-md-6">
<label class="form-label" data-i18n="install.field.fullName" for="admin-full-name">full name</label>
<input class="form-control" id="admin-full-name" type="text" value="administrator"/>
</div>
</div>
<div class="mt-3">
<label class="form-label" data-i18n="install.field.email" for="admin-email">email address</label>
<input class="form-control" id="admin-email" required="" type="email"/>
</div>
<div class="row g-3 mt-1">
<div class="col-md-6">
<label class="form-label" data-i18n="install.field.password" for="admin-password">password</label>
<input class="form-control" id="admin-password" required="" type="password"/>
</div>
<div class="col-md-6">
<label class="form-label" data-i18n="install.field.passwordConfirm" for="admin-password-confirm">password confirmation</label>
<input class="form-control" id="admin-password-confirm" required="" type="password"/>
</div>
</div>
</div>
</div>
</div>
<div class="col-lg-6">
<div class="card install-card h-100">
<div class="card-header" data-i18n="install.section.externalApi">External API (any)</div>
<div class="card-body">
<div class="mb-3">
<label class="form-label" for="openai-api-key">OpenAI API Key</label>
<input class="form-control" id="openai-api-key" type="password"/>
</div>
<div class="row g-3">
<div class="col-md-6">
<label class="form-label" data-i18n="install.field.sttModel" for="openai-stt-model">STT model</label>
<input class="form-control" id="openai-stt-model" type="text" value="whisper-1"/>
</div>
<div class="col-md-6">
<label class="form-label" data-i18n="install.field.whisperCommand" for="whisper-cli-command">Whisper CLI commands</label>
<input class="form-control" id="whisper-cli-command" placeholder="whisper" type="text"/>
</div>
</div>
<div class="mt-3">
<label class="form-label" for="openai-stt-endpoint">OpenAI STT Endpoint</label>
<input class="form-control" id="openai-stt-endpoint" type="url" value="https://api.openai.com/v1/audio/transcriptions"/>
</div>
</div>
</div>
</div>
<div class="col-12 d-flex justify-content-end gap-2">
<button class="btn btn-primary btn-lg" type="submit">
<i class="fas fa-rocket me-2"></i><span data-i18n="install.action.startSetup">Start setup</span>
</button>
</div>
</form>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    (function () {
        const root = document.getElementById('install-page-copy-root');
        let currentLanguage = null;

        function normalizeLanguage(language) {
            const value = String(language || 'ja').trim().replace(/_/g, '-');
            if (!value) return 'ja';
            const lower = value.toLowerCase();
            if (lower.startsWith('en')) return 'en';
            if (lower.startsWith('vi')) return 'vi';
            if (lower.startsWith('th')) return 'th';
            if (lower.startsWith('id')) return 'id';
            if (lower === 'zh' || lower.startsWith('zh-')) return 'zh-CN';
            if (lower.startsWith('es')) return 'es';
            return 'ja';
        }

        async function loadInstallFragment(language) {
            const target = normalizeLanguage(language);
            const response = await fetch(`locales/pages/install/${encodeURIComponent(target)}.html`, {
                cache: 'no-store',
                headers: { Accept: 'text/html' }
            });
            if (!response.ok) {
                if (target !== 'ja') {
                    return loadInstallFragment('ja');
                }
                return '';
            }
            return response.text();
        }

        async function renderInstallCopy(force = false) {
            if (!root) {
                return;
            }
            const nextLanguage = normalizeLanguage(window.AppI18n?.getLanguage?.() || document.documentElement.lang || 'ja');
            if (!force && nextLanguage === currentLanguage && root.childElementCount > 0) {
                return;
            }
            currentLanguage = nextLanguage;
            root.innerHTML = await loadInstallFragment(nextLanguage);
            window.AppI18n?.translateTree?.(root);
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', () => {
                void renderInstallCopy(true);
            }, { once: true });
        } else {
            void renderInstallCopy(true);
        }

        window.addEventListener('app-language-changed', () => {
            void renderInstallCopy(true);
        });
    })();
</script>
<script src="js/tooltips.js?v=20260313b"></script>
<script src="js/install.js?v=20260313b"></script>
</body>
</html>
