(function () {
    function t(key, params = {}, fallback = '') {
        return window.AppI18n?.t?.(key, params, fallback || key) || fallback || key;
    }

    function resolveSetupUrl() {
        if (window.AppSetupGuard && typeof window.AppSetupGuard.resolveSetupUrl === 'function') {
            return window.AppSetupGuard.resolveSetupUrl();
        }
        return 'api/setup.php';
    }

    function resolveIndexUrl() {
        if (window.AppSetupGuard && typeof window.AppSetupGuard.resolvePageUrl === 'function') {
            return window.AppSetupGuard.resolvePageUrl('index.html');
        }
        return 'index.html';
    }

    async function request(action, method = 'GET', data = null) {
        const options = {
            method,
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            }
        };

        if (data && method !== 'GET') {
            options.body = JSON.stringify(data);
        }
        if (method === 'GET') {
            options.cache = 'no-store';
        }

        const response = await fetch(`${resolveSetupUrl()}?action=${encodeURIComponent(action)}&_ts=${Date.now()}`, options);
        const payload = await response.json();

        if (!response.ok) {
            throw new Error(payload.error || t('install.error.request', {}, 'Setup request failed.'));
        }

        return payload;
    }

    function showAlert(message, isError = false) {
        const alert = document.getElementById('install-alert');
        alert.className = `alert ${isError ? 'alert-danger' : 'alert-success'}`;
        alert.textContent = message;
        alert.style.display = 'block';
    }

    function clearAlert() {
        const alert = document.getElementById('install-alert');
        alert.style.display = 'none';
        alert.textContent = '';
    }

    function computeDefaults() {
        const url = new URL(window.location.href);
        const basePath = url.pathname.replace(/\/install\.php$/, '').replace(/\/$/, '');
        const appUrl = `${url.origin}${basePath}`;

        document.getElementById('app-url').value = appUrl;
        document.getElementById('app-base-path').value = basePath;
        document.getElementById('allowed-origins').value = url.origin;
        document.getElementById('session-cookie-secure').checked = url.protocol === 'https:';
    }

    function syncAdminDefaultName() {
        const input = document.getElementById('admin-full-name');
        if (!input) {
            return;
        }
        const knownDefaults = ['administrator', 'Administrator', '管理员', '관리자'];
        const current = String(input.value || '').trim();
        if (current && !knownDefaults.includes(current)) {
            return;
        }
        input.value = t('install.defaultAdminName', {}, 'administrator');
    }

    function collectPayload() {
        return {
            db_host: document.getElementById('db-host').value.trim(),
            db_port: Number(document.getElementById('db-port').value || 3306),
            db_socket: document.getElementById('db-socket').value.trim(),
            db_name: document.getElementById('db-name').value.trim(),
            db_user: document.getElementById('db-user').value.trim(),
            db_pass: document.getElementById('db-pass').value,
            db_charset: document.getElementById('db-charset').value.trim(),
            app_url: document.getElementById('app-url').value.trim(),
            app_base_path: document.getElementById('app-base-path').value.trim(),
            allowed_origins: document.getElementById('allowed-origins').value.trim(),
            session_cookie_secure: document.getElementById('session-cookie-secure').checked ? 1 : 0,
            admin_username: document.getElementById('admin-username').value.trim(),
            admin_email: document.getElementById('admin-email').value.trim(),
            admin_full_name: document.getElementById('admin-full-name').value.trim(),
            admin_password: document.getElementById('admin-password').value,
            admin_password_confirm: document.getElementById('admin-password-confirm').value,
            openai_api_key: document.getElementById('openai-api-key').value.trim(),
            openai_stt_model: document.getElementById('openai-stt-model').value.trim(),
            openai_stt_endpoint: document.getElementById('openai-stt-endpoint').value.trim(),
            whisper_cli_command: document.getElementById('whisper-cli-command').value.trim()
        };
    }

    async function init() {
        computeDefaults();
        syncAdminDefaultName();

        const status = await request('status');
        if (status.installed) {
            window.location.replace(resolveIndexUrl());
            return;
        }

        const installStatus = document.getElementById('install-status');
        installStatus.textContent = status.config_local_exists
            ? t('install.status.configExists', {}, 'The config file already exists, but the app is not installed yet. Continue to complete the setup.')
            : t('install.status.notInstalled', {}, 'The app is not installed yet. Configure the database and the initial administrator.');
    }

    document.addEventListener('DOMContentLoaded', () => {
        init().catch((error) => {
            showAlert(error.message, true);
        });

        window.addEventListener('app-language-changed', () => {
            syncAdminDefaultName();
        });

        document.getElementById('btn-test-db').addEventListener('click', async () => {
            clearAlert();
            try {
                const result = await request('test-connection', 'POST', collectPayload());
                showAlert(t('install.message.connectionSuccess', {
                    databaseExists: result.database_exists
                        ? t('install.common.exists', {}, 'Yes')
                        : t('install.common.notExists', {}, 'No'),
                    tableCount: Number(result.table_count || 0)
                }, 'Connection test succeeded. DB exists: {databaseExists} / Tables: {tableCount}'));
            } catch (error) {
                showAlert(error.message, true);
            }
        });

        document.getElementById('install-form').addEventListener('submit', async (event) => {
            event.preventDefault();
            clearAlert();
            try {
                const result = await request('install', 'POST', collectPayload());
                showAlert(result.message || t('install.message.completed', {}, 'Setup completed.'));
                window.setTimeout(() => {
                    window.location.replace(resolveIndexUrl());
                }, 800);
            } catch (error) {
                showAlert(error.message, true);
            }
        });
    });
})();
