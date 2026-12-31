(function () {
    const TOKEN_KEY = 'video_manual_token';
    let initialized = false;
    let lastBundle = null;

    function resolveApiUrl(type, params = {}) {
        const base = typeof API !== 'undefined' && typeof API.getBaseUrl === 'function'
            ? API.getBaseUrl()
            : 'api/api.php';
        const url = new URL(base, window.location.origin);
        url.searchParams.set('type', type);
        Object.keys(params).forEach((key) => {
            if (params[key] !== undefined && params[key] !== null && params[key] !== '') {
                url.searchParams.set(key, params[key]);
            }
        });
        return url.toString();
    }

    async function requestJson(url, method = 'GET', data = null) {
        const headers = {
            'Content-Type': 'application/json'
        };
        const token = localStorage.getItem(TOKEN_KEY);
        if (token) {
            headers['Authorization'] = `Bearer ${token}`;
        }

        const options = {
            method,
            headers
        };

        if (data && method !== 'GET') {
            options.body = JSON.stringify(data);
        }
        if (method === 'GET') {
            options.cache = 'no-store';
        }

        const response = await fetch(url, options);
        const raw = await response.text();
        let parsed = {};

        if (raw) {
            try {
                parsed = JSON.parse(raw);
            } catch (error) {
                throw new Error(raw.trim() || 'Failed to parse the response.。');
            }
        }

        if (!response.ok) {
            throw new Error(parsed.error || parsed.message || 'リクエストに失敗しました。');
        }

        return parsed;
    }

    function canUse() {
        return typeof Auth !== 'undefined'
            && typeof Auth.isAdmin === 'function'
            && !!Auth.isAdmin();
    }

    function hideContainer() {
        const container = document.getElementById('system-settings-container');
        if (container) {
            container.style.display = 'none';
        }
        document.body.classList.remove('screen-settings');
        document.getElementById('nav-system-settings')?.classList.remove('active');
    }

    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function formatDateTime(value) {
        if (!value) {
            return 'Not set';
        }

        const date = new Date(value.replace(' ', 'T'));
        if (Number.isNaN(date.getTime())) {
            return value;
        }

        return new Intl.DateTimeFormat('ja-JP', {
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit'
        }).format(date);
    }

    function showAlert(id, message, isError = false) {
        const el = document.getElementById(id);
        if (!el) {
            return;
        }
        el.className = `alert ${isError ? 'alert-danger' : 'alert-success'}`;
        el.textContent = message;
        el.style.display = 'block';
        window.setTimeout(() => {
            el.style.display = 'none';
        }, 5000);
    }

    function renderSummary(app) {
        const container = document.getElementById('system-settings-summary');
        if (!container) {
            return;
        }

        const items = [
            ['Configuration', app.config_source || '-'],
            ['URL', app.app_url || '-'],
            ['Base path', app.app_base_path || '/'],
            ['Local STT', lastBundle?.stt?.local_enabled ? lastBundle.stt.local_stt_model : 'Off'],
            ['External STT', lastBundle?.stt?.external_enabled ? 'On' : 'Off']
        ];

        container.innerHTML = items.map(([label, value]) => `
            <div class="system-settings-summary-item">
                <span class="system-settings-summary-label">${escapeHtml(label)}</span>
                <span class="system-settings-summary-value">${escapeHtml(value)}</span>
            </div>
        `).join('');
    }

    async function loadSettings() {
        if (!canUse()) return;
        lastBundle = await requestJson(resolveApiUrl('system-settings', { _ts: Date.now() }));
        renderSummary(lastBundle.app);
    }

    async function showSystemSettings() {
        if (!canUse()) {
            return;
        }

        window.hideAllContainers?.();
        document.getElementById('system-settings-container').style.display = 'block';
        window.setAppScreenMode?.('settings');
        document.body.classList.add('screen-settings');
        document.getElementById('nav-system-settings')?.classList.add('active');
        await loadSettings();
    }

    function wrapGlobals() {
        if (typeof window.hideAllContainers === 'function' && !window.__systemSettingsHideWrapped) {
            const originalHideAll = window.hideAllContainers;
            window.hideAllContainers = function () {
                hideContainer();
                return originalHideAll.apply(this, arguments);
            };
            window.__systemSettingsHideWrapped = true;
        }

        if (typeof window.setAppScreenMode === 'function' && !window.__systemSettingsModeWrapped) {
            const originalSetAppScreenMode = window.setAppScreenMode;
            window.setAppScreenMode = function (mode) {
                document.body.classList.remove('screen-settings');
                return originalSetAppScreenMode.apply(this, arguments);
            };
            window.__systemSettingsModeWrapped = true;
        }

        if (typeof Auth !== 'undefined' && typeof Auth.logout === 'function' && !window.__systemSettingsLogoutWrapped) {
            const originalLogout = Auth.logout;
            Auth.logout = function () {
                hideContainer();
                return originalLogout.apply(this, arguments);
            };
            window.__systemSettingsLogoutWrapped = true;
        }
    }

    function maybeOpenRequestedScreen() {
        const params = new URLSearchParams(window.location.search);
        if (params.get('screen') === 'settings' && canUse()) {
            showSystemSettings().catch((error) => {
                showAlert('system-stt-alert', error.message, true);
            });
        }
    }

    function bindEvents() {
        document.getElementById('nav-system-settings')?.addEventListener('click', (event) => {
            event.preventDefault();
            showSystemSettings().catch((error) => {
                showAlert('system-stt-alert', error.message, true);
            });
        });

        document.getElementById('btn-system-settings-refresh')?.addEventListener('click', async () => {
            try {
                await loadSettings();
            } catch (error) {
                showAlert('system-stt-alert', error.message, true);
            }
        });

    }

    function setupEventListeners() {
        if (initialized) {
            return;
        }
        initialized = true;
        wrapGlobals();
        bindEvents();
    }

    document.addEventListener('DOMContentLoaded', setupEventListeners);

    window.SystemSettings = {
        setupEventListeners,
        showSystemSettings,
        loadSettings() {
            return loadSettings();
        },
        getState() {
            return lastBundle;
        }
    };
})();
