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
            ['設定ソース', app.config_source || '-'],
            ['アプリURL', app.app_url || '-'],
            ['ベースパス', app.app_base_path || '/'],
            ['許可オリジン', app.allowed_origins || '*'],
            ['Upload先', app.upload_dir || '-'],
            ['設定ファイル', app.local_config_path || '-'],
            ['SSO Metadata URL', app.sso_metadata_url || '-'],
            ['SSO ACS URL', app.sso_acs_url || '-']
        ];

        container.innerHTML = items.map(([label, value]) => `
            <div class="system-settings-summary-item">
                <span class="system-settings-summary-label">${escapeHtml(label)}</span>
                <span class="system-settings-summary-value">${escapeHtml(value)}</span>
            </div>
        `).join('');
    }

    function fillSttForm(stt) {
        document.getElementById('system-openai-api-key').value = stt.openai_api_key || '';
        document.getElementById('system-openai-stt-model').value = stt.openai_stt_model || 'whisper-1';
        document.getElementById('system-openai-stt-endpoint').value = stt.openai_stt_endpoint || 'https://api.openai.com/v1/audio/transcriptions';
        document.getElementById('system-local-stt-model').value = stt.local_stt_model || 'small';
        document.getElementById('system-local-stt-compute-type').value = stt.local_stt_compute_type || 'int8';
        document.getElementById('system-faster-whisper-command').value = stt.faster_whisper_command || '';
        document.getElementById('system-whisper-cli-command').value = stt.whisper_cli_command || '';
        document.getElementById('system-local-translation-command').value = stt.local_translation_command || '';
    }

    function fillSsoForm(sso) {
        document.getElementById('system-sso-enabled').checked = Number(sso.enabled || 0) === 1;
        document.getElementById('system-sso-header-mode-enabled').checked = Number(sso.header_mode_enabled || 0) === 1;
        document.getElementById('system-sso-provider-name').value = sso.provider_name || '';
        document.getElementById('system-sso-default-role').value = sso.default_role || 'viewer';
        document.getElementById('system-sso-saml-issuer').value = sso.saml_issuer || '';
        document.getElementById('system-sso-saml-entrypoint-url').value = sso.saml_entrypoint_url || '';
        document.getElementById('system-sso-saml-certificate').value = sso.saml_certificate || '';
        document.getElementById('system-sso-trusted-header-email').value = sso.trusted_header_email || 'X-SSO-Email';
        document.getElementById('system-sso-trusted-header-name').value = sso.trusted_header_name || 'X-SSO-Name';
        document.getElementById('system-sso-trusted-header-external-id').value = sso.trusted_header_external_id || 'X-SSO-External-Id';
        document.getElementById('system-sso-trusted-header-issuer').value = sso.trusted_header_issuer || 'X-SSO-Issuer';
        document.getElementById('system-sso-auto-provision').checked = Number(sso.auto_provision || 0) === 1;
    }

    function renderScimTokens(tokens) {
        const body = document.getElementById('system-scim-token-list');
        if (!body) {
            return;
        }

        if (!tokens || !tokens.length) {
            body.innerHTML = '<tr><td colspan="5" class="text-center text-muted">トークンはまだissueされていません。</td></tr>';
            return;
        }

        body.innerHTML = tokens.map((token) => `
            <tr>
                <td>${escapeHtml(token.label || '-')}</td>
                <td>${escapeHtml(formatDateTime(token.expires_at))}</td>
                <td>${escapeHtml(formatDateTime(token.last_used_at))}</td>
                <td>${Number(token.enabled || 0) === 1 ? '<span class="badge bg-success">有効</span>' : '<span class="badge bg-secondary">無効</span>'}</td>
                <td>
                    <button type="button" class="btn btn-sm btn-outline-danger btn-revoke-scim-token" data-token-id="${escapeHtml(token.id)}" ${Number(token.enabled || 0) === 1 ? '' : 'disabled'}>
                        無効化
                    </button>
                </td>
            </tr>
        `).join('');
    }

    async function loadSettings() {
        if (!canUse()) {
            return;
        }

        const [system, sso, scimTokens] = await Promise.all([
            requestJson(resolveApiUrl('system-settings', { _ts: Date.now() })),
            requestJson(resolveApiUrl('sso', { action: 'config', _ts: Date.now() })),
            requestJson(resolveApiUrl('sso', { action: 'scim-tokens', _ts: Date.now() }))
        ]);

        lastBundle = {
            app: system.app || {},
            stt: system.stt || {},
            sso: sso || {},
            scim_tokens: scimTokens || []
        };

        renderSummary(lastBundle.app);
        fillSttForm(lastBundle.stt);
        fillSsoForm(lastBundle.sso);
        renderScimTokens(lastBundle.scim_tokens);
    }

    async function saveSttSettings() {
        const payload = {
            openai_api_key: document.getElementById('system-openai-api-key').value.trim(),
            openai_stt_model: document.getElementById('system-openai-stt-model').value.trim(),
            openai_stt_endpoint: document.getElementById('system-openai-stt-endpoint').value.trim(),
            local_stt_model: document.getElementById('system-local-stt-model').value.trim(),
            local_stt_compute_type: document.getElementById('system-local-stt-compute-type').value.trim(),
            faster_whisper_command: document.getElementById('system-faster-whisper-command').value.trim(),
            whisper_cli_command: document.getElementById('system-whisper-cli-command').value.trim(),
            local_translation_command: document.getElementById('system-local-translation-command').value.trim()
        };

        const result = await requestJson(resolveApiUrl('system-settings'), 'PUT', payload);
        fillSttForm(result.stt || payload);
        showAlert('system-stt-alert', result.message || 'STT設定をSaveしました。');
    }

    async function saveSsoSettings() {
        const payload = {
            enabled: document.getElementById('system-sso-enabled').checked ? 1 : 0,
            header_mode_enabled: document.getElementById('system-sso-header-mode-enabled').checked ? 1 : 0,
            provider_name: document.getElementById('system-sso-provider-name').value.trim(),
            default_role: document.getElementById('system-sso-default-role').value,
            saml_issuer: document.getElementById('system-sso-saml-issuer').value.trim(),
            saml_entrypoint_url: document.getElementById('system-sso-saml-entrypoint-url').value.trim(),
            saml_certificate: document.getElementById('system-sso-saml-certificate').value.trim(),
            trusted_header_email: document.getElementById('system-sso-trusted-header-email').value.trim(),
            trusted_header_name: document.getElementById('system-sso-trusted-header-name').value.trim(),
            trusted_header_external_id: document.getElementById('system-sso-trusted-header-external-id').value.trim(),
            trusted_header_issuer: document.getElementById('system-sso-trusted-header-issuer').value.trim(),
            auto_provision: document.getElementById('system-sso-auto-provision').checked ? 1 : 0
        };

        const result = await requestJson(resolveApiUrl('sso', { action: 'config' }), 'PUT', payload);
        fillSsoForm(result || payload);
        showAlert('system-sso-alert', 'SSO設定をSaveしました。');
    }

    async function createScimToken() {
        const payload = {
            label: document.getElementById('system-scim-token-label').value.trim() || 'SCIM Token',
            expires_at: document.getElementById('system-scim-token-expiry').value || null
        };

        const result = await requestJson(resolveApiUrl('sso', { action: 'scim-tokens' }), 'POST', payload);
        document.getElementById('system-scim-token-label').value = 'SCIM Token';
        document.getElementById('system-scim-token-expiry').value = '';
        showAlert('system-scim-alert', `SCIMトークンをissueしました: ${result.token}`);
        await loadSettings();
    }

    async function revokeScimToken(tokenId) {
        await requestJson(resolveApiUrl('sso', { id: tokenId, action: 'scim-tokens' }), 'DELETE');
        showAlert('system-scim-alert', 'The SCIM token was revoked.');
        await loadSettings();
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
                showAlert('system-sso-alert', error.message, true);
            });
        }
    }

    function bindEvents() {
        document.getElementById('nav-system-settings')?.addEventListener('click', (event) => {
            event.preventDefault();
            showSystemSettings().catch((error) => {
                showAlert('system-sso-alert', error.message, true);
            });
        });

        document.getElementById('btn-system-settings-refresh')?.addEventListener('click', async () => {
            try {
                await loadSettings();
            } catch (error) {
                showAlert('system-sso-alert', error.message, true);
            }
        });

        document.getElementById('btn-save-stt-settings')?.addEventListener('click', async () => {
            try {
                await saveSttSettings();
            } catch (error) {
                showAlert('system-stt-alert', error.message, true);
            }
        });

        document.getElementById('btn-save-sso-settings')?.addEventListener('click', async () => {
            try {
                await saveSsoSettings();
            } catch (error) {
                showAlert('system-sso-alert', error.message, true);
            }
        });

        document.getElementById('btn-create-scim-token')?.addEventListener('click', async () => {
            try {
                await createScimToken();
            } catch (error) {
                showAlert('system-scim-alert', error.message, true);
            }
        });

        document.getElementById('system-scim-token-list')?.addEventListener('click', async (event) => {
            const button = event.target.closest('.btn-revoke-scim-token');
            if (!button) {
                return;
            }
            try {
                await revokeScimToken(button.dataset.tokenId);
            } catch (error) {
                showAlert('system-scim-alert', error.message, true);
            }
        });

        document.getElementById('btn-logout')?.addEventListener('click', () => {
            hideContainer();
        });

        window.addEventListener('app-loaded', maybeOpenRequestedScreen);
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
