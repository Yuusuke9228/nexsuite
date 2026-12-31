/**
* Knowledge screen
 */
(function () {
    const TOKEN_KEY = 'video_manual_token';
    const USER_KEY = 'video_manual_user';
    const ROOT_KEY = '__root__';

    let currentUser = null;
    let currentScreen = 'browser';
    let currentAsset = null;
    let readyForNewAsset = false;
    let selectedAssetId = null;
    let editorAssetId = null;
    let editorMode = 'new';
    let assets = [];
    let assignableUsers = [];
    let departments = [];
    let projects = [];
    let hasLoadedProjects = false;
    let selectedDepartmentId = '';
    let collapsedKnowledgeDepartmentIds = new Set();
    let isApplyingEditorState = false;
    let knowledgeTaskRequestToken = 0;
    let currentAttachmentPreviewId = null;
    let currentAttachmentPreviewObjectUrl = null;
    let attachmentPreviewRequestToken = 0;

    const canWrite = () => !!(currentUser && (currentUser.role === 'admin' || currentUser.role === 'editor'));
    const t = (key, params = {}, fallback = '') => window.AppI18n?.t?.(key, params, fallback) || fallback || key;
    const translateText = (value) => window.AppI18n?.translateText?.(value) || value;

    function scrollKnowledgeWorkspaceTop() {
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function getCurrentContentLanguage() {
        const fromI18n = window.AppI18n?.getContentLanguage?.();
        if (fromI18n) {
            return fromI18n;
        }
        try {
            const params = new URLSearchParams(window.location.search || '');
            const queryLang = params.get('lang') || params.get('locale') || '';
            if (queryLang) {
                return queryLang;
            }
        } catch (_) {
            // no-op
        }
        return 'ja';
    }

    function resolveIndexUrlWithLanguage() {
        const lang = getCurrentContentLanguage();
        return `index.html?lang=${encodeURIComponent(lang)}`;
    }

    function resolveIndexScreenUrl(screen) {
        const lang = getCurrentContentLanguage();
        const target = String(screen || '').trim();
        if (!target) {
            return `index.html?lang=${encodeURIComponent(lang)}`;
        }
        return `index.html?screen=${encodeURIComponent(target)}&lang=${encodeURIComponent(lang)}`;
    }

    function getCurrentUserDepartmentIds() {
        if (!currentUser) {
            return [];
        }

        const candidates = [
            currentUser.primary_department_id,
            currentUser.department_id,
            ...(Array.isArray(currentUser.department_ids) ? currentUser.department_ids : [])
        ];

        return Array.from(new Set(
            candidates
                .map((value) => String(value || '').trim())
                .filter(Boolean)
        ));
    }

    function getSupportedContentLanguages() {
        return window.AppI18n?.getSupportedLanguages?.() || ['ja', 'en', 'vi', 'th', 'id', 'zh-CN', 'es'];
    }

    function getLanguageDisplayName(code) {
        const labels = {
            ja: '日本語',
            en: 'English',
            vi: 'Tiếng Việt',
            th: 'ไทย',
            id: 'Bahasa Indonesia',
            'zh-CN': '简体中文',
            es: 'Español'
        };
        return labels[String(code || '').trim()] || String(code || 'ja');
    }

    function getKnowledgeEditorHeading(title = '') {
        const locale = getCurrentContentLanguage();
        const safeTitle = String(title || '').trim();
        const templates = {
            ja: { newItem: 'knowledgeNew', edit: 'Knowledge Editor: {title}' },
            en: { newItem: 'New Knowledge', edit: 'Edit Knowledge: {title}' },
            'zh-CN': { newItem: 'new knowledge', edit: 'Edit knowledge: {title}' },
            ko: { newItem: '새 지식', edit: '지식 편집: {title}' }
        };
        const labels = templates[locale] || templates.ja;
        return safeTitle ? labels.edit.replace('{title}', safeTitle) : labels.newItem;
    }

    function getKnowledgeLanguageQuery() {
        return { language_code: getCurrentContentLanguage() };
    }

    function populateKnowledgeDefaultLanguageOptions(selectedLanguage = null, disabled = false) {
        const select = document.getElementById('knowledge-default-language');
        if (!select) {
            return;
        }

        const target = selectedLanguage || getCurrentContentLanguage();
        select.innerHTML = '';
        getSupportedContentLanguages().forEach((language) => {
            const option = document.createElement('option');
            option.value = language;
            option.textContent = getLanguageDisplayName(language);
            option.selected = language === target;
            select.appendChild(option);
        });
        select.value = target;
        select.disabled = !!disabled;
    }

    function updateKnowledgeLanguageMeta(asset = null) {
        const currentLabel = document.getElementById('knowledge-current-language-label');
        const help = document.getElementById('knowledge-current-language-help');
        const currentLanguage = getCurrentContentLanguage();
        const templates = {
            ja: {
                newItem: 'For new content, the current display language is saved as the default language. Default language is set at creation time.',
                current: 'Currently displaying {current} Content. Available: {available}',
                fallback: 'The current displayContent is {loaded}. When you save it, it will be registered as the {current} version. Available: {available}'
            },
            en: {
                newItem: 'New knowledge items use the current display language as the default content language. The default language can only be set at creation time.',
                current: 'You are viewing the {current} content. Available: {available}',
                fallback: 'The current content is {loaded}. Saving now will store the {current} version. Available: {available}'
            },
            'zh-CN': {
                newItem: 'Save the content language for the new construction period. Black language is only available at the time of construction.',
                current: 'The current content is {current}. Available words: {available}',
                fallback: 'Current content {loaded}. Currently Save meeting registration {current} version. Available words: {available}'
            },
            ko: {
                newItem: '새로 만들 때 현재 표시 언어를 기본 콘텐츠 언어로 저장합니다. 기본 언어는 생성 시에만 설정할 수 있습니다.',
                current: '현재 {current} 내용을 표시하고 있습니다. 사용 가능 언어: {available}',
                fallback: '현재 표시 중인 내용은 {loaded}입니다. 지금 저장하면 {current} 버전으로 등록됩니다. 사용 가능 언어: {available}'
            }
        };
        const locale = templates[currentLanguage] ? currentLanguage : 'ja';
        const formatTemplate = (template, values) => Object.keys(values).reduce(
            (result, key) => result.replaceAll(`{${key}}`, values[key]),
            template
        );
        if (currentLabel) {
            currentLabel.textContent = getLanguageDisplayName(currentLanguage);
        }
        if (!help) {
            return;
        }

        if (!asset) {
            help.textContent = templates[locale].newItem;
            return;
        }

        const loadedLanguage = asset.content_language || asset.default_language || 'ja';
        const availableLanguages = Array.isArray(asset.available_languages) && asset.available_languages.length
            ? asset.available_languages.map(getLanguageDisplayName).join(', ')
            : getLanguageDisplayName(asset.default_language || 'ja');

        if (loadedLanguage === currentLanguage) {
            help.textContent = formatTemplate(templates[locale].current, {
                current: getLanguageDisplayName(currentLanguage),
                available: availableLanguages
            });
            return;
        }

        help.textContent = formatTemplate(templates[locale].fallback, {
            loaded: getLanguageDisplayName(loadedLanguage),
            current: getLanguageDisplayName(currentLanguage),
            available: availableLanguages
        });
    }

    document.addEventListener('DOMContentLoaded', async () => {
        if (!initAuth()) {
            return;
        }
        const newAction = document.getElementById('knowledge-new-asset');
        bindEvents();
        refreshKnowledgeTooltips(document);
        applyEditability();
        setScreenMode('browser', { syncRoute: false });
        await loadReferenceData();
        await loadAssets();
        await applyRouteFromLocation({ syncRoute: false });
        readyForNewAsset = true;
        if (newAction) newAction.disabled = !canWrite();
        window.addEventListener('popstate', () => {
            applyRouteFromLocation({ syncRoute: false }).catch((error) => {
                console.warn('Knowledge screen history restoration failed', error);
            });
        });
    });

    function initAuth() {
        const token = localStorage.getItem(TOKEN_KEY);
        const userRaw = localStorage.getItem(USER_KEY);
        if (!token || !userRaw) {
            window.location.href = resolveIndexUrlWithLanguage();
            return false;
        }

        API.setToken(token);

        try {
            currentUser = JSON.parse(userRaw);
            const menu = document.getElementById('knowledge-user-menu');
            const username = document.getElementById('knowledge-username');
            if (menu && username) {
                username.textContent = currentUser.full_name || currentUser.username || 'user';
                menu.style.display = 'block';
            }
            document.querySelectorAll('.admin-only').forEach((el) => {
                el.style.display = currentUser.role === 'admin' ? 'block' : 'none';
            });
        } catch (error) {
            console.warn('Failed to load user information', error);
            window.location.href = resolveIndexUrlWithLanguage();
            return false;
        }

        return true;
    }

    function bindEvents() {
        document.getElementById('nav-projects-link')?.addEventListener('click', (e) => {
            e.preventDefault();
            window.location.href = resolveIndexScreenUrl('projects');
        });
        document.getElementById('nav-skills-link')?.addEventListener('click', (e) => {
            e.preventDefault();
            window.location.href = resolveIndexScreenUrl('skills');
        });
        document.getElementById('nav-departments-link')?.addEventListener('click', (e) => {
            e.preventDefault();
            window.location.href = resolveIndexScreenUrl('departments');
        });
        document.getElementById('nav-users-link')?.addEventListener('click', (e) => {
            e.preventDefault();
            window.location.href = resolveIndexScreenUrl('users');
        });
        document.getElementById('nav-dashboard-link')?.addEventListener('click', (e) => {
            e.preventDefault();
            window.location.href = resolveIndexScreenUrl('dashboard');
        });
        document.getElementById('nav-system-settings-link')?.addEventListener('click', (e) => {
            e.preventDefault();
            window.location.href = resolveIndexScreenUrl('settings');
        });

        document.getElementById('knowledge-btn-logout')?.addEventListener('click', (e) => {
            e.preventDefault();
            localStorage.removeItem(TOKEN_KEY);
            localStorage.removeItem(USER_KEY);
            API.clearToken();
            window.location.href = resolveIndexUrlWithLanguage();
        });

        document.getElementById('knowledge-new-asset')?.addEventListener('click', async () => {
            await startNewAsset();
        });

        document.getElementById('knowledge-back-to-browser')?.addEventListener('click', () => {
            setScreenMode('browser', { historyMode: 'replace' });
        });
        document.getElementById('knowledge-view-back-browser-dock')?.addEventListener('click', () => {
            setScreenMode('browser', { historyMode: 'replace' });
        });
        document.getElementById('knowledge-view-scroll-top-dock')?.addEventListener('click', () => {
            scrollKnowledgeWorkspaceTop();
        });

        document.getElementById('knowledge-view-edit')?.addEventListener('click', async () => {
            await startEditSelectedAsset();
        });
        document.getElementById('knowledge-view-edit-dock')?.addEventListener('click', async () => {
            await startEditSelectedAsset();
        });

        document.getElementById('knowledge-editor-back-browser')?.addEventListener('click', () => {
            setScreenMode('browser', { historyMode: 'replace' });
        });
        document.getElementById('knowledge-editor-back-browser-dock')?.addEventListener('click', () => {
            setScreenMode('browser', { historyMode: 'replace' });
        });
        document.getElementById('knowledge-editor-scroll-top-dock')?.addEventListener('click', () => {
            scrollKnowledgeWorkspaceTop();
        });

        document.getElementById('knowledge-editor-back-view')?.addEventListener('click', () => {
            if (currentAsset) {
                setScreenMode('view', { historyMode: 'replace' });
                return;
            }
            setScreenMode('browser', { historyMode: 'replace' });
        });
        document.getElementById('knowledge-editor-back-view-dock')?.addEventListener('click', () => {
            if (currentAsset) {
                setScreenMode('view', { historyMode: 'replace' });
                return;
            }
            setScreenMode('browser', { historyMode: 'replace' });
        });

        document.getElementById('knowledge-asset-form')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            await saveAsset();
        });

        document.getElementById('knowledge-delete-asset')?.addEventListener('click', async () => {
            await deleteAsset();
        });
        document.getElementById('knowledge-delete-asset-dock')?.addEventListener('click', async () => {
            await deleteAsset();
        });

        document.getElementById('knowledge-editor-toolbar')?.addEventListener('click', (e) => {
            const button = e.target.closest('button');
            if (!button) {
                return;
            }
            handleToolbarAction(button);
        });

        document.getElementById('knowledge-attachment-upload')?.addEventListener('click', async () => {
            await uploadAttachment();
        });
        document.getElementById('knowledge-attachment-file')?.addEventListener('change', () => {
            updateAttachmentNote(currentAsset?.attachments || []);
            applyEditability();
        });

        document.getElementById('knowledge-clear-filters')?.addEventListener('click', async () => {
            clearFilters();
            await loadAssets();
        });

        document.getElementById('knowledge-reset-tree')?.addEventListener('click', () => {
            setDepartmentFilter('');
        });

        const debouncedLoad = debounce(() => loadAssets(), 250);
        ['knowledge-filter-q', 'knowledge-filter-type', 'knowledge-filter-status'].forEach((id) => {
            const el = document.getElementById(id);
            if (!el) {
                return;
            }
            el.addEventListener('input', debouncedLoad);
            el.addEventListener('change', () => loadAssets());
        });

        const previewTargets = [
            'knowledge-title',
            'knowledge-summary',
            'knowledge-type',
            'knowledge-status',
            'knowledge-visibility',
            'knowledge-tags'
        ];
        previewTargets.forEach((id) => {
            const el = document.getElementById(id);
            if (!el) {
                return;
            }
            el.addEventListener('input', updateDraftPreview);
            el.addEventListener('change', updateDraftPreview);
        });

        const editor = document.getElementById('knowledge-body-editor');
        editor?.addEventListener('input', handleEditorInput);
        editor?.addEventListener('blur', syncEditorStorage);

        document.getElementById('knowledge-visibility')?.addEventListener('change', () => {
            syncAccessUserFieldVisibility();
            updateDraftPreview();
        });
        document.getElementById('knowledge-department')?.addEventListener('change', async (event) => {
            await loadKnowledgeTasksForDepartment(event.target.value || '');
            updateDraftPreview();
        });

        ['knowledge-access-users', 'knowledge-access-departments'].forEach((id) => {
            document.getElementById(id)?.addEventListener('change', updateDraftPreview);
        });

        window.addEventListener('app-language-changed', async () => {
            updateKnowledgeLanguageMeta(currentAsset);
            const editorTitle = document.getElementById('knowledge-editor-screen-title');
            if (editorTitle) {
                editorTitle.textContent = getKnowledgeEditorHeading(currentAsset?.title || '');
            }
            hasLoadedProjects = false;

            if (currentScreen === 'browser' || currentScreen === 'view') {
                await loadAssets();
            }

            if (currentScreen === 'view' && selectedAssetId) {
                await openAsset(selectedAssetId, { syncRoute: false });
                return;
            }

            if (currentScreen === 'edit' && editorMode === 'edit' && selectedAssetId) {
                await openAsset(selectedAssetId, { syncRoute: false });
                await startEditSelectedAsset({ syncRoute: false });
            }
        });
    }

    async function applyRouteFromLocation() {
        const params = new URLSearchParams(window.location.search);
        const assetId = params.get('asset');
        const mode = params.get('mode');

        if (mode === 'new' && canWrite()) {
            await startNewAsset({ syncRoute: false });
            return;
        }

        if (!assetId) {
            setScreenMode('browser', { syncRoute: false });
            return;
        }

        await openAsset(assetId, { syncRoute: false });

        if (mode === 'edit' && canWrite()) {
            await startEditSelectedAsset({ syncRoute: false });
        }
    }

    async function loadReferenceData() {
        try {
            departments = await API.call('departments');
        } catch (error) {
            departments = [];
        }

        try {
            assignableUsers = await API.call('users', 'GET', { scope: 'assignable' });
        } catch (error) {
            assignableUsers = [];
        }

        const editDept = document.getElementById('knowledge-department');
        const taskSelect = document.getElementById('knowledge-task-type');
        const accessUserSelect = document.getElementById('knowledge-access-users');
        const accessDepartmentSelect = document.getElementById('knowledge-access-departments');

        if (editDept) {
            editDept.innerHTML = '<option value="">Not set</option>';
        }
        if (taskSelect) {
            taskSelect.innerHTML = '<option value="">Not set</option>';
        }
        if (accessUserSelect) {
            populateAccessUserOptions(accessUserSelect, [], assignableUsers);
        }
        if (accessDepartmentSelect) {
            populateAccessDepartmentOptions(accessDepartmentSelect, [], departments);
        }

        departments.forEach((dept) => {
            if (!editDept) {
                return;
            }
            const option = document.createElement('option');
            option.value = dept.id;
            option.textContent = dept.name;
            editDept.appendChild(option);
        });

        await loadKnowledgeTasksForDepartment(editDept?.value || '');

        renderDepartmentTree();
        syncAccessUserFieldVisibility();
    }

    async function loadKnowledgeTasksForDepartment(departmentId, selectedTaskId = null) {
        const select = document.getElementById('knowledge-task-type');
        if (!select) {
            return;
        }

        const requestToken = ++knowledgeTaskRequestToken;
        const normalizedDepartmentId = String(departmentId || '');
        select.innerHTML = '<option value="">Not set</option>';

        if (!normalizedDepartmentId) {
            return;
        }

        try {
            const tasks = await API.call(`departments/${normalizedDepartmentId}/tasks`);
            if (requestToken !== knowledgeTaskRequestToken) {
                return;
            }

            tasks.forEach((task) => {
                if (String(task.department_id || '') !== normalizedDepartmentId) {
                    return;
                }
                const option = document.createElement('option');
                option.value = task.id;
                option.textContent = task.name;
                if (selectedTaskId && String(task.id) === String(selectedTaskId)) {
                    option.selected = true;
                }
                select.appendChild(option);
            });
        } catch (_) {
            if (requestToken !== knowledgeTaskRequestToken) {
                return;
            }
// Task acquisition is not required
        }
    }

    async function ensureProjectsLoaded() {
        if (hasLoadedProjects) {
            return;
        }
        hasLoadedProjects = true;
        try {
            projects = await API.call('projects', 'GET', getKnowledgeLanguageQuery());
        } catch (error) {
            projects = [];
        }
    }

    async function loadAssets() {
        try {
            assets = await API.call('knowledge', 'GET', getQueryFilters());
            renderDepartmentTree();
            renderAssetCards();
            updateFilterSummary();
            renderRecommendations();
        } catch (error) {
            showError(`Failed to load knowledge: ${error.message}`);
        }
    }

    function getQueryFilters() {
        return {
            q: document.getElementById('knowledge-filter-q')?.value.trim() || '',
            asset_type: document.getElementById('knowledge-filter-type')?.value || '',
            status: document.getElementById('knowledge-filter-status')?.value || '',
            language_code: getCurrentContentLanguage()
        };
    }

    function clearFilters() {
        const q = document.getElementById('knowledge-filter-q');
        const type = document.getElementById('knowledge-filter-type');
        const status = document.getElementById('knowledge-filter-status');
        if (q) q.value = '';
        if (type) type.value = '';
        if (status) status.value = '';
        selectedDepartmentId = '';
        collapsedKnowledgeDepartmentIds = new Set();
    }

    function populateAccessUserOptions(select, selectedIds = [], users = assignableUsers) {
        if (!select) {
            return;
        }

        const selectedSet = new Set((selectedIds || []).map((id) => String(id)));
        select.innerHTML = '';

        if (!Array.isArray(users) || !users.length) {
            const option = document.createElement('option');
            option.value = '';
            option.textContent = 'There are no users to select';
            option.disabled = true;
            select.appendChild(option);
            return;
        }

        users.forEach((user) => {
            const option = document.createElement('option');
            option.value = String(user.id);
            option.textContent = `${user.full_name || user.username} (${user.department_name || 'DepartmentNot set'})`;
            option.selected = selectedSet.has(String(user.id));
            select.appendChild(option);
        });
    }

    function getSelectedAccessUserIds() {
        const select = document.getElementById('knowledge-access-users');
        if (!select) {
            return [];
        }
        return Array.from(select.selectedOptions || [])
            .map((option) => Number(option.value || 0))
            .filter((value) => value > 0);
    }

    function populateAccessDepartmentOptions(select, selectedIds = [], list = departments) {
        if (!select) {
            return;
        }

        const selectedSet = new Set((selectedIds || []).map((id) => String(id)));
        select.innerHTML = '';

        if (!Array.isArray(list) || !list.length) {
            const option = document.createElement('option');
            option.value = '';
            option.textContent = t('knowledge.departments.empty', {}, 'No departments are available for selection');
            option.disabled = true;
            select.appendChild(option);
            return;
        }

        list.forEach((department) => {
            const option = document.createElement('option');
            option.value = String(department.id);
            option.textContent = department.name || `Department ${department.id}`;
            option.selected = selectedSet.has(String(department.id));
            select.appendChild(option);
        });

        window.AppMultiPicker?.refresh(select, {
            searchPlaceholder: t('knowledge.multiselect.searchPlaceholder', {}, 'Search target departments'),
            hintText: t('knowledge.multiselect.hint', {}, 'Check the departments you want to publish to.')
        });
    }

    function getSelectedAccessDepartmentIds() {
        const select = document.getElementById('knowledge-access-departments');
        if (!select) {
            return [];
        }
        return Array.from(select.selectedOptions || [])
            .map((option) => Number(option.value || 0))
            .filter((value) => value > 0);
    }

    function syncAccessUserFieldVisibility() {
        const userGroup = document.getElementById('knowledge-access-users-group');
        const userSelect = document.getElementById('knowledge-access-users');
        const departmentGroup = document.getElementById('knowledge-access-departments-group');
        const departmentSelect = document.getElementById('knowledge-access-departments');
        const visibility = document.getElementById('knowledge-visibility')?.value || 'department';
        const userEnabled = visibility === 'selected_users';
        const departmentEnabled = visibility === 'selected_departments';

        if (userGroup) {
            userGroup.hidden = !userEnabled;
        }
        if (userSelect) {
            userSelect.disabled = !userEnabled || !canWrite();
        }
        if (departmentGroup) {
            departmentGroup.hidden = !departmentEnabled;
        }
        if (departmentSelect) {
            departmentSelect.disabled = !departmentEnabled || !canWrite();
        }
        window.AppMultiPicker?.refresh(departmentSelect);
    }

    function getFilteredAssets(options = {}) {
        const ignoreDepartment = !!options.ignoreDepartment;
        const departmentDescendants = !ignoreDepartment && selectedDepartmentId
            ? getDepartmentDescendants(selectedDepartmentId)
            : null;

        return assets.filter((asset) => {
            if (!ignoreDepartment && selectedDepartmentId && !departmentFilterMatches(asset.department_id, selectedDepartmentId, departmentDescendants)) {
                return false;
            }
            return true;
        });
    }

    function renderAssetCards() {
        const container = document.getElementById('knowledge-asset-list');
        const count = document.getElementById('knowledge-list-count');
        if (!container || !count) {
            return;
        }

        const filteredAssets = getFilteredAssets();
        count.textContent = `${filteredAssets.length}subject`;
        container.innerHTML = '';

        if (!filteredAssets.length) {
            container.innerHTML = `<div class="knowledge-list-empty"> <i class="fas fa-folder-open"></i> There is no knowledge matching the <div> article subject. </div> </div>`;
            return;
        }

        filteredAssets.forEach((asset) => {
            const card = document.createElement('article');
            card.className = `knowledge-browser-card${String(selectedAssetId || '') === String(asset.id) ? ' is-current' : ''}`;
            card.innerHTML = `
                <div class="knowledge-browser-card-top">
                    <div class="knowledge-browser-card-title">
                        <span class="knowledge-asset-icon"><i class="fas ${getAssetTypeIcon(asset.asset_type)}"></i></span>
                        <span>${escapeHtml(asset.title || 'Untitled')}</span>
                    </div>
                    <span class="knowledge-asset-date">${escapeHtml(formatDate(asset.updated_at))}</span>
                </div>
                <div class="knowledge-asset-badges">
                    <span class="knowledge-inline-badge">${escapeHtml(getAssetTypeLabel(asset.asset_type))}</span>
                    <span class="knowledge-inline-badge">${escapeHtml(getStatusLabel(asset.status))}</span>
                    <span class="knowledge-inline-badge">${escapeHtml(formatVisibilityLabel(asset))}</span>
                    <span class="knowledge-inline-badge">${escapeHtml(asset.department_name || 'DepartmentNot set')}</span>
                </div>
                <p class="knowledge-browser-card-summary">${escapeHtml((asset.summary || '').trim() || 'No summary.')}</p>
                <div class="knowledge-browser-card-actions">
                    <div class="knowledge-browser-card-meta-icons">
                        ${buildAttachmentIndicatorMarkup(asset)}
                    </div>
                    <div class="knowledge-browser-card-action-buttons">
                        <button type="button" class="btn btn-sm btn-outline-secondary action-icon-btn knowledge-open-view" aria-label="${t('common.view', {}, 'View')}" title="${t('common.view', {}, 'View')}" data-bs-toggle="tooltip" data-bs-placement="top"><i class="fas fa-eye"></i><span class="visually-hidden">${t('common.view', {}, 'View')}</span></button>
                        ${canWrite() ? `<button type="button" class="btn btn-sm btn-primary action-icon-btn knowledge-open-edit" aria-label="${t('common.edit', {}, 'Edit')}" title="${t('common.edit', {}, 'Edit')}" data-bs-toggle="tooltip" data-bs-placement="top"><i class="fas fa-edit"></i><span class="visually-hidden">${t('common.edit', {}, 'Edit')}</span></button>` : ''}
                    </div>
                </div>
            `;

            card.querySelector('.knowledge-open-view')?.addEventListener('click', () => {
                openAsset(asset.id);
            });
            card.querySelector('.knowledge-open-edit')?.addEventListener('click', async () => {
                await openAsset(asset.id, { syncRoute: false });
                await startEditSelectedAsset();
            });

            container.appendChild(card);
        });

        refreshKnowledgeTooltips(container);
    }

    function refreshKnowledgeTooltips(scope = document) {
        if (typeof bootstrap === 'undefined' || !scope) {
            return;
        }
        scope.querySelectorAll('[data-bs-toggle="tooltip"]').forEach((element) => {
            const existing = bootstrap.Tooltip.getInstance(element);
            if (existing) {
                existing.dispose();
            }
            new bootstrap.Tooltip(element, {
                container: 'body',
                trigger: 'hover focus'
            });
        });
    }

    async function openAsset(assetId, options = {}) {
        try {
            const asset = await API.call(`knowledge/${assetId}`, 'GET', getKnowledgeLanguageQuery());
            currentAsset = asset;
            selectedAssetId = asset.id;
            renderAssetCards();
            renderViewState();
            renderRecommendations();
            setScreenMode('view', options);
        } catch (error) {
            showError(`Failed to load the knowledge item: ${error.message}`);
        }
    }

    function renderViewState() {
        const empty = document.getElementById('knowledge-view-empty');
        const card = document.getElementById('knowledge-view-card');
        const editButton = document.getElementById('knowledge-view-edit');
        const viewTitle = document.getElementById('knowledge-view-screen-title');

        if (!empty || !card || !editButton || !viewTitle) {
            return;
        }

        editButton.disabled = !canWrite() || !currentAsset;

        if (!currentAsset) {
            empty.hidden = false;
            card.hidden = true;
            viewTitle.textContent = t('knowledge.view.title', {}, 'Knowledge view');
            resetAttachmentPreviewState();
            return;
        }

        empty.hidden = true;
        card.hidden = false;
        viewTitle.textContent = currentAsset.title || t('knowledge.view.title', {}, 'Knowledge view');

        document.getElementById('knowledge-view-kicker').textContent = `${getAssetTypeLabel(currentAsset.asset_type)} / ${getStatusLabel(currentAsset.status)}`;
        document.getElementById('knowledge-view-title').textContent = currentAsset.title || 'Untitled';
        document.getElementById('knowledge-view-summary').textContent = (currentAsset.summary || '').trim() || 'Summary is not registered.';

        renderViewChips(currentAsset);
        renderViewMeta(currentAsset);
        renderViewTags(currentAsset.tags || '');

        const body = document.getElementById('knowledge-view-body');
        const html = renderStoredBodyAsHtml(currentAsset.body_markdown || '');
        body.innerHTML = html || '<p class="text-muted">Body is missing. </p>';

        renderViewAttachments(currentAsset.attachments || []);
    }

    function renderViewChips(asset) {
        const container = document.getElementById('knowledge-view-chips');
        if (!container) {
            return;
        }

        const chips = [
            { icon: 'fa-earth-asia', label: formatVisibilityLabel(asset) },
            { icon: 'fa-building', label: asset.department_name || 'DepartmentNot set' },
            { icon: 'fa-user', label: asset.creator_name || 'Author unknown' }
        ];

        container.innerHTML = chips.map((chip) => `
            <span class="knowledge-chip">
                <i class="fas ${chip.icon}"></i>
                <span>${escapeHtml(chip.label)}</span>
            </span>
        `).join('');
    }

    function renderViewMeta(asset) {
        const container = document.getElementById('knowledge-view-meta');
        if (!container) {
            return;
        }

        const items = [
            { label: 'Visibility', value: escapeHtml(formatVisibilityLabel(asset)) },
            { label: 'Department', value: escapeHtml(asset.department_name || 'Not set') },
            { label: 'Task type', value: escapeHtml(asset.task_name || 'Not set') },
            { label: 'Author', value: escapeHtml(asset.creator_name || 'not clear') },
            { label: 'updater', value: escapeHtml(asset.updated_by_name || asset.creator_name || 'not clear') },
            { label: 'update date and time', value: escapeHtml(formatDate(asset.updated_at) || 'not clear') }
        ];

        if (String(asset.visibility || '') === 'selected_users') {
            const names = Array.isArray(asset.access_users)
                ? asset.access_users.map((user) => user.full_name || user.username).filter(Boolean)
                : [];
            items.push({
                label: 'View permission',
                value: escapeHtml(names.length ? names.join(', ') : 'Not set')
            });
        }

        if (String(asset.visibility || '') === 'selected_departments') {
            const names = Array.isArray(asset.access_departments)
                ? asset.access_departments.map((department) => department.name).filter(Boolean)
                : [];
            items.push({
                label: 'View Permitted Organization',
                value: escapeHtml(names.length ? names.join(', ') : 'Not set')
            });
        }

        if (asset.linked_project_id) {
            items.push({
                label: 'Related manuals',
                value: `<a href="view.html?id=${Number(asset.linked_project_id)}" target="_blank" rel="noopener noreferrer">manual #${Number(asset.linked_project_id)}</a>`
            });
        }

        container.innerHTML = items.map((item) => `
            <div class="knowledge-meta-card">
                <div class="knowledge-meta-label">${item.label}</div>
                <div class="knowledge-meta-value">${item.value}</div>
            </div>
        `).join('');
    }

    function renderViewTags(tagsRaw) {
        const container = document.getElementById('knowledge-view-tags');
        if (!container) {
            return;
        }
        const tags = splitTags(tagsRaw);
        container.hidden = !tags.length;
        container.innerHTML = tags.map((tag) => `<span class="knowledge-tag">#${escapeHtml(tag)}</span>`).join('');
    }

    function revokeAttachmentPreviewObjectUrl() {
        if (currentAttachmentPreviewObjectUrl) {
            try {
                window.URL.revokeObjectURL(currentAttachmentPreviewObjectUrl);
            } catch (_) {
                // noop
            }
            currentAttachmentPreviewObjectUrl = null;
        }
    }

    function resetAttachmentPreviewState(message = 'Select an attachment from the list to preview it here.') {
        currentAttachmentPreviewId = null;
        attachmentPreviewRequestToken += 1;
        revokeAttachmentPreviewObjectUrl();

        const panel = document.getElementById('knowledge-attachment-preview-panel');
        const name = document.getElementById('knowledge-attachment-preview-name');
        const meta = document.getElementById('knowledge-attachment-preview-meta');
        const content = document.getElementById('knowledge-attachment-preview-content');
        const openNew = document.getElementById('knowledge-attachment-open-new');
        const download = document.getElementById('knowledge-attachment-download-btn');

        document.querySelectorAll('.knowledge-view-attachment').forEach((item) => {
            item.classList.remove('is-active');
        });

        if (panel) {
            panel.hidden = true;
        }
        if (name) {
            name.textContent = 'Attachment preview';
        }
        if (meta) {
            meta.textContent = 'You can confirm the attached content on this screen.';
        }
        if (content) {
            content.innerHTML = `<div class="knowledge-attachment-preview-empty">${escapeHtml(message)}</div>`;
        }
        if (openNew) {
            openNew.href = '#';
            openNew.setAttribute('aria-disabled', 'true');
        }
        if (download) {
            download.disabled = true;
        }
    }

    function getAttachmentFileLabel(attachment) {
        const fileName = String(attachment?.file_name || '').trim();
        if (fileName) {
            return fileName;
        }

        const filePath = String(attachment?.file_path || '').trim();
        if (!filePath) {
            return '';
        }

        try {
            const parsed = new URL(filePath, window.location.origin);
            const pathname = decodeURIComponent(parsed.pathname || '');
            return pathname.split('/').pop() || '';
        } catch (_) {
            return decodeURIComponent(filePath.split('?')[0].split('#')[0].split('/').pop() || '');
        }
    }

    function getAttachmentExtension(attachment) {
        const name = getAttachmentFileLabel(attachment);
        const dot = name.lastIndexOf('.');
        return dot >= 0 ? name.slice(dot + 1).toLowerCase() : '';
    }

    function getAttachmentMimeType(attachment) {
        return String(attachment?.mime_type || '').trim().toLowerCase();
    }

    function getAttachmentPreviewKind(attachment) {
        const extension = getAttachmentExtension(attachment);
        const mime = getAttachmentMimeType(attachment);

        if (
            mime.startsWith('image/')
            || ['jpg', 'jpeg', 'png', 'gif', 'svg', 'webp', 'bmp', 'heic', 'heif'].includes(extension)
        ) {
            return 'image';
        }
        if (mime === 'application/pdf' || extension === 'pdf') {
            return 'pdf';
        }
        if (mime.startsWith('video/') || ['mp4', 'webm', 'ogg', 'ogv', 'mov', 'm4v', '3gp', '3g2'].includes(extension)) {
            return 'video';
        }
        if (mime.startsWith('audio/') || ['mp3', 'wav', 'aac', 'm4a', 'oga', 'ogg'].includes(extension)) {
            return 'audio';
        }
        if (
            ['csv', 'tsv', 'xls', 'xlsx'].includes(extension)
            || mime.includes('spreadsheet')
            || mime.includes('excel')
            || mime === 'text/csv'
            || mime === 'text/tab-separated-values'
        ) {
            return 'spreadsheet';
        }
        if (
            extension === 'docx'
            || mime.includes('wordprocessingml.document')
            || mime.includes('msword')
        ) {
            return 'docx';
        }
        if (
            extension === 'pptx'
            || mime.includes('presentationml.presentation')
            || mime.includes('mspowerpoint')
            || mime.includes('powerpoint')
        ) {
            return 'pptx';
        }
        if (mime.startsWith('text/') || ['txt', 'md', 'json', 'xml', 'yaml', 'yml', 'log', 'ini', 'sql'].includes(extension)) {
            return 'text';
        }
        return 'generic';
    }

    function getAttachmentTypeMeta(kind) {
        switch (String(kind || 'generic')) {
            case 'image':
                return { icon: 'fa-image', label: 'image' };
            case 'pdf':
                return { icon: 'fa-file-pdf', label: 'PDF' };
            case 'video':
                return { icon: 'fa-file-video', label: 'movie' };
            case 'audio':
                return { icon: 'fa-file-audio', label: 'audio' };
            case 'spreadsheet':
                return { icon: 'fa-file-excel', label: 'spreadsheet' };
            case 'docx':
                return { icon: 'fa-file-word', label: 'Word' };
            case 'pptx':
                return { icon: 'fa-file-powerpoint', label: 'PowerPoint' };
            case 'text':
                return { icon: 'fa-file-lines', label: 'Text' };
            default:
                return { icon: 'fa-paperclip', label: 'attached' };
        }
    }

    function getNormalizedSearchTokens(value) {
        return Array.from(new Set(
            String(value || '')
                .toLowerCase()
                .replace(/[^\p{L}\p{N}]+/gu, ' ')
                .split(/\s+/)
                .map((token) => token.trim())
                .filter((token) => token.length >= 2)
        ));
    }

    function countSharedValues(leftValues, rightValues) {
        const rightSet = new Set((rightValues || []).map((value) => String(value || '').trim()).filter(Boolean));
        if (!rightSet.size) {
            return 0;
        }

        let shared = 0;
        (leftValues || []).forEach((value) => {
            if (rightSet.has(String(value || '').trim())) {
                shared += 1;
            }
        });
        return shared;
    }

    function isRecommendationAllowedByScope(item) {
        const visibility = String(item?.visibility || '');
        if (visibility === 'company') {
            return true;
        }

        if (visibility !== 'department') {
            return false;
        }

        const departmentId = String(item?.department_id || '').trim();
        if (!departmentId) {
            return false;
        }

        return getCurrentUserDepartmentIds().includes(departmentId);
    }

    function computeKnowledgeRecommendationScore(asset, currentTags, currentTitleTokens, currentSummaryTokens) {
        let score = 0;

        if (String(asset.department_id || '') === String(currentAsset.department_id || '')) score += 24;
        if (String(asset.task_type_id || '') === String(currentAsset.task_type_id || '')) score += 18;
        if (String(asset.asset_type || '') === String(currentAsset.asset_type || '')) score += 10;
        if (String(asset.linked_project_id || '') && String(asset.linked_project_id || '') === String(currentAsset.linked_project_id || '')) score += 12;
        if (String(asset.visibility || '') === 'company') score += 4;

        const sharedTags = countSharedValues(splitTags(asset.tags || '').map((tag) => tag.toLowerCase()), Array.from(currentTags));
        score += sharedTags * 8;

        const titleOverlap = countSharedValues(getNormalizedSearchTokens(asset.title || ''), currentTitleTokens);
        score += Math.min(titleOverlap, 4) * 4;

        const summaryOverlap = countSharedValues(getNormalizedSearchTokens(asset.summary || ''), currentSummaryTokens);
        score += Math.min(summaryOverlap, 4) * 2;

        return score;
    }

    function computeProjectRecommendationScore(project, currentTags, currentTitleTokens, currentSummaryTokens) {
        let score = 0;

        if (String(currentAsset.linked_project_id || '') === String(project.id || '')) score += 120;
        if (String(project.department_id || '') === String(currentAsset.department_id || '')) score += 24;
        if (String(project.task_type_id || '') === String(currentAsset.task_type_id || '')) score += 18;
        if (String(project.visibility || '') === 'company') score += 4;

        const sharedTags = countSharedValues(splitTags(project.tags || '').map((tag) => tag.toLowerCase()), Array.from(currentTags));
        score += sharedTags * 8;

        const titleOverlap = countSharedValues(getNormalizedSearchTokens(project.title || ''), currentTitleTokens);
        score += Math.min(titleOverlap, 4) * 4;

        const descriptionOverlap = countSharedValues(
            getNormalizedSearchTokens(project.description || ''),
            [...currentTitleTokens, ...currentSummaryTokens]
        );
        score += Math.min(descriptionOverlap, 4) * 2;

        return score;
    }

    function getAttachmentKindsFromAsset(asset) {
        const seen = new Set();
        const orderedKinds = [];

        const pushKind = (kind) => {
            const normalized = String(kind || '').trim();
            if (!normalized || normalized === 'generic' || seen.has(normalized)) {
                return;
            }
            seen.add(normalized);
            orderedKinds.push(normalized);
        };

        if (Array.isArray(asset?.attachments)) {
            asset.attachments.forEach((attachment) => {
                pushKind(getAttachmentPreviewKind(attachment));
            });
        }

        const extensions = String(asset?.attachment_extensions || '')
            .split(',')
            .map((value) => value.trim())
            .filter(Boolean);
        extensions.forEach((extension) => {
            pushKind(getAttachmentPreviewKind({ file_name: `attachment.${extension}` }));
        });

        const mimeTypes = String(asset?.attachment_mime_types || '')
            .split(',')
            .map((value) => value.trim())
            .filter(Boolean);
        mimeTypes.forEach((mime) => {
            pushKind(getAttachmentPreviewKind({ mime_type: mime }));
        });

        return orderedKinds;
    }

    function buildAttachmentIndicatorMarkup(asset) {
        const attachmentCount = Number(asset?.attachment_count || (Array.isArray(asset?.attachments) ? asset.attachments.length : 0));
        if (attachmentCount <= 0) {
            return '';
        }

        const kinds = getAttachmentKindsFromAsset(asset);
        const visibleKinds = kinds.slice(0, 5);
        const overflowCount = Math.max(0, kinds.length - visibleKinds.length);

        return `
            <div class="knowledge-browser-card-attachments" aria-label="AttachmentsType">
                <span class="knowledge-browser-card-attachment-icon is-presence" title="Attachments (${attachmentCount} items)" aria-label="Attachments ${attachmentCount} items" data-bs-toggle="tooltip" data-bs-placement="top">
                    <i class="fas fa-paperclip"></i>
                </span>
                <div class="knowledge-browser-card-attachment-icons">
                    ${visibleKinds.map((kind) => {
                        const meta = getAttachmentTypeMeta(kind);
                        return `
                            <span class="knowledge-browser-card-attachment-icon" title="${escapeHtml(meta.label)}" aria-label="${escapeHtml(meta.label)}" data-bs-toggle="tooltip" data-bs-placement="top">
                                <i class="fas ${meta.icon}"></i>
                            </span>
                        `;
                    }).join('')}
                    ${overflowCount > 0 ? `<span class="knowledge-browser-card-attachment-more">+${overflowCount}</span>` : ''}
                </div>
            </div>
        `;
    }

    function setAttachmentPreviewSelection(attachmentId) {
        document.querySelectorAll('.knowledge-view-attachment').forEach((item) => {
            item.classList.toggle('is-active', String(item.dataset.attachmentId || '') === String(attachmentId || ''));
        });
    }

    async function fetchAttachmentBlob(attachment) {
        const url = String(attachment?.file_path || '').trim();
        if (!url) {
            throw new Error('Failed to confirm Attachments URL.');
        }

        const token = localStorage.getItem(TOKEN_KEY) || '';
        const response = await fetch(url, {
            headers: token && isProtectedAttachmentPath(url) ? { Authorization: `Bearer ${token}` } : {}
        });

        if (!response.ok) {
            const raw = await response.text();
            let message = raw.trim() || 'Failed to get Attachments.';
            try {
                const parsed = JSON.parse(raw);
                message = parsed.error || parsed.message || message;
            } catch (_) {
                // ignore
            }
            throw new Error(message);
        }

        return await response.blob();
    }

    function renderAttachmentPreviewFallback(attachment, message) {
        const content = document.getElementById('knowledge-attachment-preview-content');
        if (!content) {
            return;
        }
        content.innerHTML = `
            <div class="knowledge-attachment-preview-fallback">
                <div>${escapeHtml(message)}</div>
                <div class="small text-muted">You can open the original file in another window or download it.</div>
            </div>
        `;
    }

    function renderDelimitedSpreadsheetPreview(text, delimiter = ',') {
        const content = document.getElementById('knowledge-attachment-preview-content');
        if (!content) {
            return;
        }

        const rows = String(text || '')
            .split(/\r?\n/)
            .filter((line) => line.length > 0)
            .map((line) => line.split(delimiter));

        if (!rows.length) {
            renderAttachmentPreviewFallback(null, 'Unable to read spreadsheet data.');
            return;
        }

        content.innerHTML = `
            <div class="knowledge-attachment-sheet-html">
                <table>
                    <tbody>
                        ${rows.map((row) => `
                            <tr>${row.map((cell) => `<td>${escapeHtml(cell)}</td>`).join('')}</tr>
                        `).join('')}
                    </tbody>
                </table>
            </div>
        `;
    }

    async function renderSpreadsheetAttachmentPreview(blob, attachment = null) {
        if (!window.XLSX) {
            throw new Error('Failed to load the spreadsheet preview library.');
        }

        const extension = getAttachmentExtension(attachment);
        if (extension === 'csv' || extension === 'tsv' || blob.type === 'text/csv' || blob.type === 'text/tab-separated-values') {
            const text = await blob.text();
            renderDelimitedSpreadsheetPreview(text, extension === 'tsv' || blob.type === 'text/tab-separated-values' ? '\t' : ',');
            return;
        }

        const buffer = await blob.arrayBuffer();
        let workbook = null;
        try {
            workbook = window.XLSX.read(buffer, { type: 'array' });
        } catch (_) {
            throw new Error('Could not read the spreadsheet sheet structure.');
        }
        const content = document.getElementById('knowledge-attachment-preview-content');
        if (!content) {
            return;
        }

        const sheets = workbook.SheetNames || [];
        if (!sheets.length) {
            renderAttachmentPreviewFallback(null, 'Could not read the sheet.');
            return;
        }

        content.innerHTML = `
            <div class="knowledge-sheet-tabs">
                ${sheets.map((sheetName, index) => `
                    <button type="button" class="knowledge-sheet-tab${index === 0 ? ' is-active' : ''}" data-sheet-tab="${escapeHtml(sheetName)}">
                        ${escapeHtml(sheetName)}
                    </button>
                `).join('')}
            </div>
            <div class="knowledge-sheet-panels">
                ${sheets.map((sheetName, index) => {
                    const sheet = workbook.Sheets?.[sheetName];
                    let sheetHtml = '<div class="knowledge-attachment-preview-fallback">Could not read the sheet content.</div>';
                    if (sheet && typeof sheet === 'object' && sheet['!ref']) {
                        try {
                            sheetHtml = window.XLSX.utils.sheet_to_html(sheet, {
                                editable: false,
                                id: `sheet-${index}`
                            });
                        } catch (_) {
                            sheetHtml = '<div class="knowledge-attachment-preview-fallback">Could not read the sheet content.</div>';
                        }
                    }
                    return `
                    <section class="knowledge-sheet-panel" data-sheet-panel="${escapeHtml(sheetName)}" ${index === 0 ? '' : 'hidden'}>
                        <div class="knowledge-attachment-sheet-html">
                            ${sheetHtml}
                        </div>
                    </section>
                `;
                }).join('')}
            </div>
        `;

        const tabs = Array.from(content.querySelectorAll('[data-sheet-tab]'));
        const panels = Array.from(content.querySelectorAll('[data-sheet-panel]'));
        tabs.forEach((tab) => {
            tab.addEventListener('click', () => {
                const targetName = String(tab.dataset.sheetTab || '');
                tabs.forEach((entry) => {
                    entry.classList.toggle('is-active', entry === tab);
                });
                panels.forEach((panel) => {
                    panel.hidden = String(panel.dataset.sheetPanel || '') !== targetName;
                });
            });
        });
    }

    async function renderTextAttachmentPreview(blob) {
        const content = document.getElementById('knowledge-attachment-preview-content');
        if (!content) {
            return;
        }
        const text = await blob.text();
        content.innerHTML = `<pre class="knowledge-attachment-preview-text">${escapeHtml(text || 'The content is empty.')}</pre>`;
    }

    async function renderDocxAttachmentPreview(blob) {
        if (!window.mammoth) {
            throw new Error('Failed to load the Word preview library.');
        }
        const buffer = await blob.arrayBuffer();
        const result = await window.mammoth.convertToHtml({ arrayBuffer: buffer });
        const content = document.getElementById('knowledge-attachment-preview-content');
        if (!content) {
            return;
        }
        content.innerHTML = `<div class="knowledge-attachment-office-html">${DOMPurify.sanitize(result.value, {USE_PROFILES:{html:true}, FORBID_TAGS:['style','form','input','img'], FORBID_ATTR:['style']})}</div>`;
    }

    async function renderPptxAttachmentPreview(blob) {
        if (!window.JSZip) {
            throw new Error('Failed to load the PowerPoint preview library.');
        }
        const zip = await window.JSZip.loadAsync(await blob.arrayBuffer());
        const slideNames = Object.keys(zip.files)
            .filter((name) => /^ppt\/slides\/slide\d+\.xml$/i.test(name))
            .sort((a, b) => {
                const aNo = Number((a.match(/slide(\d+)\.xml/i) || [])[1] || 0);
                const bNo = Number((b.match(/slide(\d+)\.xml/i) || [])[1] || 0);
                return aNo - bNo;
            });

        const slides = [];
        for (const name of slideNames) {
            const xml = await zip.files[name].async('text');
            const parsed = new DOMParser().parseFromString(xml, 'application/xml');
            const texts = Array.from(parsed.getElementsByTagName('a:t'))
                .map((node) => String(node.textContent || '').trim())
                .filter(Boolean);
            slides.push(texts);
        }

        const content = document.getElementById('knowledge-attachment-preview-content');
        if (!content) {
            return;
        }

        if (!slides.length) {
            renderAttachmentPreviewFallback(null, 'Slide content could not be read.');
            return;
        }

        content.innerHTML = slides.map((lines, index) => `
            <section class="knowledge-attachment-slide-block">
                <h4>Slide ${index + 1}</h4>
                <div class="knowledge-attachment-preview-text">${escapeHtml(lines.join('\n') || 'Could not extract the text.')}</div>
            </section>
        `).join('');
    }

    async function openAttachmentInNewWindow(attachment) {
        if (!attachment) {
            return;
        }

        if (!isProtectedAttachmentPath(attachment.file_path)) {
            window.open(attachment.file_path, '_blank', 'noopener');
            return;
        }

        const blob = await fetchAttachmentBlob(attachment);
        const objectUrl = window.URL.createObjectURL(blob);
        window.open(objectUrl, '_blank', 'noopener');
        window.setTimeout(() => {
            try {
                window.URL.revokeObjectURL(objectUrl);
            } catch (_) {
                // noop
            }
        }, 60 * 1000);
    }

    async function triggerAttachmentDownload(attachment) {
        if (!attachment) {
            return;
        }
        if (isProtectedAttachmentPath(attachment.file_path)) {
            await downloadProtectedAttachment(attachment);
            return;
        }
        const link = document.createElement('a');
        link.href = attachment.file_path;
        link.download = getAttachmentFileLabel(attachment) || 'attachment';
        document.body.appendChild(link);
        link.click();
        link.remove();
    }

    async function previewAttachment(attachment) {
        if (!attachment) {
            resetAttachmentPreviewState();
            return;
        }

        const requestToken = ++attachmentPreviewRequestToken;
        const panel = document.getElementById('knowledge-attachment-preview-panel');
        const name = document.getElementById('knowledge-attachment-preview-name');
        const meta = document.getElementById('knowledge-attachment-preview-meta');
        const content = document.getElementById('knowledge-attachment-preview-content');
        const openNew = document.getElementById('knowledge-attachment-open-new');
        const download = document.getElementById('knowledge-attachment-download-btn');

        currentAttachmentPreviewId = attachment.id;
        setAttachmentPreviewSelection(attachment.id);
        revokeAttachmentPreviewObjectUrl();

        if (panel) {
            panel.hidden = false;
        }
        if (name) {
            name.textContent = getAttachmentFileLabel(attachment) || 'Attachment preview';
        }
        if (meta) {
            meta.textContent = `${formatSize(attachment.file_size)} / ${formatDate(attachment.created_at)}`;
        }
        if (content) {
            content.innerHTML = '<div class="knowledge-attachment-preview-empty">Preparing the preview...</div>';
        }
        if (openNew) {
            openNew.href = '#';
            openNew.setAttribute('aria-disabled', 'true');
        }
        if (download) {
            download.disabled = false;
            download.onclick = async () => {
                await triggerAttachmentDownload(attachment);
            };
        }

        try {
            const kind = getAttachmentPreviewKind(attachment);
            const needsBlob = isProtectedAttachmentPath(attachment.file_path)
                || ['text', 'spreadsheet', 'docx', 'pptx'].includes(kind);
            const blob = needsBlob ? await fetchAttachmentBlob(attachment) : null;
            if (requestToken !== attachmentPreviewRequestToken) {
                return;
            }

            let previewUrl = attachment.file_path;
            if (blob && ['image', 'pdf', 'video', 'audio'].includes(kind)) {
                previewUrl = window.URL.createObjectURL(blob);
                currentAttachmentPreviewObjectUrl = previewUrl;
            }

            if (openNew) {
                openNew.removeAttribute('aria-disabled');
                openNew.href = previewUrl || attachment.file_path || '#';
                openNew.onclick = async (event) => {
                    event.preventDefault();
                    await openAttachmentInNewWindow(attachment);
                };
            }

            if (!content) {
                return;
            }

            switch (kind) {
                case 'image':
                    content.innerHTML = `<img class="knowledge-attachment-preview-image" src="${escapeHtml(previewUrl)}" alt="${escapeHtml(getAttachmentFileLabel(attachment) || 'Attached image')}">`;
                    break;
                case 'pdf':
                    content.innerHTML = `<iframe class="knowledge-attachment-preview-frame" src="${escapeHtml(previewUrl)}#toolbar=1&navpanes=0"></iframe>`;
                    break;
                case 'video':
                    content.innerHTML = `<video class="knowledge-attachment-preview-video" src="${escapeHtml(previewUrl)}" controls playsinline></video>`;
                    break;
                case 'audio':
                    content.innerHTML = `<audio class="knowledge-attachment-preview-audio" src="${escapeHtml(previewUrl)}" controls></audio>`;
                    break;
                case 'text':
                    await renderTextAttachmentPreview(blob || await fetchAttachmentBlob(attachment));
                    break;
                case 'spreadsheet':
                    await renderSpreadsheetAttachmentPreview(blob || await fetchAttachmentBlob(attachment), attachment);
                    break;
                case 'docx':
                    await renderDocxAttachmentPreview(blob || await fetchAttachmentBlob(attachment));
                    break;
                case 'pptx':
                    await renderPptxAttachmentPreview(blob || await fetchAttachmentBlob(attachment));
                    break;
                default:
                    renderAttachmentPreviewFallback(attachment, 'This format is not available for in-browser preview.'); break; } } catch (error) { if (requestToken !== attachmentPreviewRequestToken) { return; } renderAttachmentPreviewFallback(attachment, `Failed to display preview: ${error.message}`); } } function renderViewAttachments(attachments) { const section = document.getElementById('knowledge-view-attachments-section');
        const list = document.getElementById('knowledge-view-attachments');
        if (!section || !list) {
            return;
        }

        if (!attachments.length) {
            section.hidden = true;
            list.innerHTML = '';
            resetAttachmentPreviewState('There are no attachments.');
            return;
        }

        section.hidden = false;
        list.innerHTML = '';
        attachments.forEach((att) => {
            const item = document.createElement('div');
            item.className = 'list-group-item knowledge-view-attachment';
            item.dataset.attachmentId = String(att.id || '');
            item.innerHTML = `
                <div class="knowledge-view-attachment-main">
                    <div class="fw-semibold">${escapeHtml(getAttachmentFileLabel(att) || 'Attachments')}</div> <div class="small text-muted">${escapeHtml(formatSize(att.file_size))} / ${escapeHtml(formatDate(att.created_at))}</div> </div> <div class="knowledge-view-attachment-actions"> <button type="button" class="btn btn-sm btn-outline-primary knowledge-attachment-preview-trigger">display</button> <button type="button" class="btn btn-sm btn-outline-secondary knowledge-attachment-open-trigger">Separate window</button> <button type="button" class="btn btn-sm btn-outline-secondary knowledge-attachment-download-trigger">Download</button> </div> `; item.querySelector('.knowledge-attachment-preview-trigger')?.addEventListener('click', async () => {
                await previewAttachment(att);
            });
            item.querySelector('.knowledge-attachment-open-trigger')?.addEventListener('click', async () => {
                await openAttachmentInNewWindow(att);
            });
            item.querySelector('.knowledge-attachment-download-trigger')?.addEventListener('click', async () => {
                await triggerAttachmentDownload(att);
            });
            item.addEventListener('dblclick', async () => {
                await previewAttachment(att);
            });
            list.appendChild(item);
        });

        const initialAttachment = attachments.find((att) => String(att.id || '') === String(currentAttachmentPreviewId || '')) || attachments[0]; previewAttachment(initialAttachment).catch((error) => { renderAttachmentPreviewFallback(initialAttachment, `Failed to display preview: ${error.message}`); }); } async function renderRecommendations() { renderKnowledgeRecommendations(); await renderRelatedProjects(); } function renderKnowledgeRecommendations() { const section = document.getElementById('knowledge-recommendations-section');
        const container = document.getElementById('knowledge-recommendation-list');
        if (!section || !container) {
            return;
        }

        if (!currentAsset) {
            section.hidden = true;
            container.innerHTML = '';
            return;
        }

        const currentTags = new Set(splitTags(currentAsset.tags || '').map((tag) => tag.toLowerCase()));
        const currentTitleTokens = getNormalizedSearchTokens(currentAsset.title || '');
        const currentSummaryTokens = getNormalizedSearchTokens(currentAsset.summary || '');
        const recommended = assets
            .filter((asset) => String(asset.id) !== String(currentAsset.id))
            .filter((asset) => isRecommendationAllowedByScope(asset))
            .map((asset) => {
                return {
                    asset,
                    score: computeKnowledgeRecommendationScore(asset, currentTags, currentTitleTokens, currentSummaryTokens)
                };
            })
            .filter((item) => item.score > 0)
            .sort((a, b) => b.score - a.score || compareDateDesc(a.asset.updated_at, b.asset.updated_at))
            .slice(0, 4);

        if (!recommended.length) {
            section.hidden = true;
            container.innerHTML = '';
            return;
        }

        section.hidden = false;
        container.innerHTML = '';
        recommended.forEach(({ asset, score }) => {
            const card = document.createElement('button');
            card.type = 'button';
            card.className = 'knowledge-recommend-card'; card.innerHTML = ` <div class="knowledge-recommend-card-top"> <span class="knowledge-inline-badge">${escapeHtml(getAssetTypeLabel(asset.asset_type))}</span> <span class="knowledge-inline-badge">Match ${Math.max(1, score)}</span> </div> <strong>${escapeHtml(asset.title ||'Untitled')}</strong>
                <p>${escapeHtml((asset.summary || '').trim() || 'No summary.')}</p>
                <span class="knowledge-recommend-card-meta">${escapeHtml(asset.department_name || 'DepartmentNot set')}</span>
            `;
            card.addEventListener('click', () => {
                openAsset(asset.id);
            });
            container.appendChild(card);
        });
    }

    async function renderRelatedProjects() {
        const section = document.getElementById('knowledge-related-project-section');
        const container = document.getElementById('knowledge-related-project-card');
        if (!section || !container) {
            return;
        }

        if (!currentAsset) {
            section.hidden = true;
            container.innerHTML = '';
            return;
        }

        await ensureProjectsLoaded();
        const currentTags = new Set(splitTags(currentAsset.tags || '').map((tag) => tag.toLowerCase()));
        const currentTitleTokens = getNormalizedSearchTokens(currentAsset.title || '');
        const currentSummaryTokens = getNormalizedSearchTokens(currentAsset.summary || '');
        const ranked = projects
            .filter((project) => isRecommendationAllowedByScope(project))
            .map((project) => {
                return {
                    project,
                    score: computeProjectRecommendationScore(project, currentTags, currentTitleTokens, currentSummaryTokens)
                };
            })
            .filter((item) => item.score > 0)
            .sort((a, b) => b.score - a.score || compareDateDesc(a.project.updated_at, b.project.updated_at))
            .slice(0, 3);

        if (!ranked.length) {
            section.hidden = true;
            container.innerHTML = '';
            return;
        }

        section.hidden = false;
        container.innerHTML = ranked.map(({ project }) => `
            <a class="knowledge-link-card-item" href="view.html?id=${Number(project.id)}" target="_blank" rel="noopener noreferrer">
                <span class="knowledge-inline-badge">${escapeHtml(project.department_name || 'DepartmentNot set')}</span>
                <strong>${escapeHtml(project.title || 'Untitled')}</strong>
                <p>${escapeHtml((project.description || '').trim() || 'No description.')}</p>
            </a>
        `).join('');
    }

    async function startEditSelectedAsset(options = {}) {
        if (!canWrite()) {
            showError('You do not have permission to edit.');
            return;
        }
        if (!selectedAssetId) {
            showError('Select a knowledge item first.');
            return;
        }
        if (!currentAsset || String(currentAsset.id) !== String(selectedAssetId)) {
            await openAsset(selectedAssetId, { syncRoute: false });
        }
        if (!currentAsset) {
            return;
        }

        editorMode = 'edit';
        editorAssetId = currentAsset.id;
        await populateEditor(currentAsset);
        setScreenMode('edit', options);
        applyEditability();
    }

    async function startNewAsset(options = {}) {
        if (!canWrite()) {
            showError('You do not have permission to edit.');
            return;
        }
        editorMode = 'new';
        editorAssetId = null;
        await resetEditorForm();
        setScreenMode('edit', options);
        applyEditability();
    }

    async function saveAsset(options = {}) {
        if (!canWrite()) {
            showError('You do not have permission to edit.');
            return;
        }

        const payload = buildAssetPayloadFromForm();
        const attachmentFile = options.uploadSelectedAttachment === false ? null : getSelectedAttachmentFile();
        const shouldUploadAttachment = !!attachmentFile;
        const shouldStayOnEditor = options.stayOnEditor === true || shouldUploadAttachment;
        const screenOptions = options.syncRoute === false ? { syncRoute: false } : {};

        if (!payload.title) {
            showError('Enter a title.');
            return;
        }

        if (editorMode === 'new' && payload.default_language !== payload.content_language_code) {
            showError('For new items, keep the default language the same as the current display language. Add other languages after creation by switching languages.');
            return;
        }

        if (payload.visibility === 'department' && !payload.department_id) {
            showError('Select a department when using department-only visibility.');
            return;
        }

        if (payload.visibility === 'selected_users' && payload.access_user_ids.length === 0) {
            showError('Select allowed users when using specific-user visibility.');
            return;
        }

        if (payload.visibility === 'selected_departments' && payload.access_department_ids.length === 0) {
            showError('Select allowed departments when using specific-department visibility.');
            return;
        }

        try {
            let saved;
            if (editorMode === 'edit' && editorAssetId) {
                saved = await API.call(`knowledge/${editorAssetId}`, 'PUT', payload);
            } else {
                saved = await API.call('knowledge', 'POST', payload);
            }

            editorMode = 'edit';
            editorAssetId = saved.id;
            let uploadError = null;

            if (shouldUploadAttachment) {
                try {
                    await uploadAttachmentFile(saved.id, attachmentFile);
                    clearSelectedAttachment();
                } catch (error) {
                    uploadError = error;
                }
            }

            const asset = await API.call(`knowledge/${saved.id}`, 'GET', getKnowledgeLanguageQuery());
            currentAsset = asset;
            selectedAssetId = asset.id;
            await loadAssets();
            await populateEditor(asset);
            renderViewState();
            renderRecommendations();
            setScreenMode(shouldStayOnEditor ? 'edit' : 'view', screenOptions); if (uploadError) { showError(`Save completed but attachment Failed to upload: ${uploadError.message}`); } } catch (error) { showError(`Save failed: ${error.message}`); } } function buildAssetPayloadFromForm() { return { title: document.getElementById('knowledge-title').value.trim(),
            asset_type: document.getElementById('knowledge-type').value,
            status: document.getElementById('knowledge-status').value,
            visibility: document.getElementById('knowledge-visibility').value,
            default_language: document.getElementById('knowledge-default-language')?.value || getCurrentContentLanguage(),
            content_language_code: getCurrentContentLanguage(),
            access_user_ids: getSelectedAccessUserIds(),
            access_department_ids: getSelectedAccessDepartmentIds(),
            department_id: document.getElementById('knowledge-department').value || null,
            task_type_id: document.getElementById('knowledge-task-type').value || null,
            linked_project_id: document.getElementById('knowledge-linked-project').value || null,
            tags: document.getElementById('knowledge-tags').value.trim(),
            summary: document.getElementById('knowledge-summary').value.trim(),
            body_markdown: getEditorStorageValue()
        };
    }

    async function deleteAsset() {
        if (!editorAssetId) {
            return;
        }
        if (!canWrite()) {
            showError('You do not have permission to delete.');
            return;
        }
        if (!window.confirm('Delete this knowledge asset?')) {
            return;
        }

        try {
            await API.call(`knowledge/${editorAssetId}`, 'DELETE');
            if (String(selectedAssetId || '') === String(editorAssetId)) {
                selectedAssetId = null;
                currentAsset = null;
            }
            editorAssetId = null;
            editorMode = 'new';
            await resetEditorForm();
            await loadAssets();
            renderViewState();
            setScreenMode('browser'); } catch (error) { showError(`Delete failed: ${error.message}`); } } function getSelectedAttachmentFile() { return document.getElementById('knowledge-attachment-file')?.files?.[0] || null;
    }

    function clearSelectedAttachment() {
        const input = document.getElementById('knowledge-attachment-file');
        if (!input) {
            return;
        }

        input.value = '';
        if (Array.isArray(input.files)) {
            input.files = [];
        }
    }

    async function uploadAttachmentFile(assetId, file) {
        const formData = new FormData();
        formData.append('file', file);
        formData.append('asset_id', assetId);
        await API.uploadFile('knowledge-files', formData);
    }

    async function uploadAttachment() {
        if (!canWrite()) {
            showError('You do not have permission to manage attachments.');
            return;
        }

        if (!getSelectedAttachmentFile()) {
            showError('Select a file to attach.');
            return;
        }

        await saveAsset({ stayOnEditor: true });
    }

    async function populateEditor(asset) {
        document.getElementById('knowledge-editor-screen-title').textContent = getKnowledgeEditorHeading(asset.title || 'Untitled');
        document.getElementById('knowledge-title').value = asset.title || '';
        populateKnowledgeDefaultLanguageOptions(asset.default_language || 'ja', true);
        updateKnowledgeLanguageMeta(asset);
        document.getElementById('knowledge-type').value = asset.asset_type || 'document';
        document.getElementById('knowledge-status').value = asset.status || 'draft';
        document.getElementById('knowledge-visibility').value = asset.visibility || 'department';
        document.getElementById('knowledge-department').value = asset.department_id || '';
        await loadKnowledgeTasksForDepartment(asset.department_id || '', asset.task_type_id || '');
        document.getElementById('knowledge-linked-project').value = asset.linked_project_id || '';
        populateAccessUserOptions(
            document.getElementById('knowledge-access-users'),
            Array.isArray(asset.access_user_ids) ? asset.access_user_ids : [],
            assignableUsers
        );
        populateAccessDepartmentOptions(
            document.getElementById('knowledge-access-departments'),
            Array.isArray(asset.access_department_ids) ? asset.access_department_ids : [],
            departments
        );
        document.getElementById('knowledge-tags').value = asset.tags || '';
        document.getElementById('knowledge-summary').value = asset.summary || '';
        setEditorContent(asset.body_markdown || '');
        renderAttachments(asset.attachments || []);
        updateAttachmentNote(asset.attachments || []);
        syncAccessUserFieldVisibility();
        updateDraftPreview();
    }

    async function resetEditorForm() {
        document.getElementById('knowledge-editor-screen-title').textContent = getKnowledgeEditorHeading();
        document.getElementById('knowledge-asset-form').reset();
        populateKnowledgeDefaultLanguageOptions(getCurrentContentLanguage(), false);
        updateKnowledgeLanguageMeta(null);
        document.getElementById('knowledge-status').value = 'draft';
        document.getElementById('knowledge-visibility').value = 'department';
        document.getElementById('knowledge-type').value = 'document';
        document.getElementById('knowledge-department').value = selectedDepartmentId || currentUser?.department_id || '';
        await loadKnowledgeTasksForDepartment(document.getElementById('knowledge-department').value || '');
        document.getElementById('knowledge-linked-project').value = '';
        populateAccessUserOptions(document.getElementById('knowledge-access-users'), [], assignableUsers);
        populateAccessDepartmentOptions(document.getElementById('knowledge-access-departments'), [], departments);
        setEditorContent('');
        renderAttachments([]);
        updateAttachmentNote([]);
        syncAccessUserFieldVisibility();
        updateDraftPreview();
    }

    function renderAttachments(attachments) {
        const list = document.getElementById('knowledge-attachment-list');
        if (!list) {
            return;
        }
        list.innerHTML = '';
        if (!attachments.length) {
            list.innerHTML = '<div class="knowledge-attachment-empty">There are no attachments.</div>';
            return;
        }

        attachments.forEach((att) => {
            const item = document.createElement('div');
            item.className = 'list-group-item d-flex justify-content-between align-items-center';
            item.innerHTML = `
                <div class="me-2">
                    <a href="${escapeHtml(att.file_path)}" target="_blank" rel="noopener noreferrer">${escapeHtml(att.file_name)}</a>
                    <div class="small text-muted">${escapeHtml(formatSize(att.file_size))} / ${escapeHtml(formatDate(att.created_at))}</div>
                </div>
                <button class="btn btn-sm btn-outline-danger" ${canWrite() && editorMode === 'edit' ? '' : 'disabled'} data-id="${att.id}">Delete</button>
            `;
            const link = item.querySelector('a');
            if (link && isProtectedAttachmentPath(att.file_path)) {
                link.addEventListener('click', async (event) => {
                    event.preventDefault();
                    await downloadProtectedAttachment(att);
                });
            }
            item.querySelector('button')?.addEventListener('click', async () => {
                if (!window.confirm('Delete this attachment?')) {
                    return;
                }
                try {
                    await API.call(`knowledge-files/${att.id}`, 'DELETE');
                    if (editorAssetId) {
                        const asset = await API.call(`knowledge/${editorAssetId}`, 'GET', getKnowledgeLanguageQuery()); currentAsset = asset; await populateEditor(asset); renderViewState(); renderRecommendations(); await loadAssets(); } } catch (error) { showError(`Attachment Delete failed: ${error.message}`); } }); list.appendChild(item); }); } function updateAttachmentNote(attachments) { const note = document.getElementById('knowledge-attachment-note');
        if (!note) {
            return;
        }

        const selectedFile = getSelectedAttachmentFile();
        if (selectedFile) {
            note.textContent = editorMode === 'edit'&& editorAssetId ? `Save and attach "${selectedFile.name}" with the current content. `: `Register "${selectedFile.name}" together with the body. `; return; } if (editorMode ==='edit'&& editorAssetId) { note.textContent = attachments.length ? `There are currently ${attachments.length} attachments. You can also manage replacement files and supplemental PDFs here. ` :'There are no attachments for this knowledge item yet. Add the materials you need.';
            return;
        }

        note.textContent = 'You can register the description and file together. When you choose a file, it uploads together on save.';
    }

    function applyEditability() {
        const editable = canWrite();
        const formIds = [
            'knowledge-title', 'knowledge-type', 'knowledge-status', 'knowledge-visibility',
            'knowledge-department', 'knowledge-task-type', 'knowledge-linked-project', 'knowledge-access-users',
            'knowledge-access-departments',
            'knowledge-tags', 'knowledge-summary', 'knowledge-save-btn', 'knowledge-save-btn-dock'
        ];
        formIds.forEach((id) => {
            const el = document.getElementById(id);
            if (!el) {
                return;
            }
            el.disabled = !editable;
        });

        const bodyInput = document.getElementById('knowledge-body');
        if (bodyInput) {
            bodyInput.disabled = !editable;
        }

        const editor = document.getElementById('knowledge-body-editor');
        if (editor) {
            if (editor.isContentEditable !== editable) editor.contentEditable = editable ? 'true' : 'false';
            editor.classList.toggle('bg-light', !editable);
        }

        document.querySelectorAll('#knowledge-editor-toolbar button').forEach((button) => {
            button.disabled = !editable;
        });

        const newButton = document.getElementById('knowledge-new-asset');
        if (newButton) {
            newButton.disabled = !readyForNewAsset || !editable;
        }

        const viewEditButton = document.getElementById('knowledge-view-edit');
        if (viewEditButton) {
            viewEditButton.disabled = !editable || !currentAsset;
        }

        ['knowledge-delete-asset', 'knowledge-delete-asset-dock'].forEach((id) => {
            const button = document.getElementById(id);
            if (button) {
                button.disabled = !editable || editorMode !== 'edit' || !editorAssetId;
            }
        });

        const uploadButton = document.getElementById('knowledge-attachment-upload');
        if (uploadButton) {
            const hasSelectedFile = !!getSelectedAttachmentFile();
            uploadButton.disabled = !editable || !hasSelectedFile;
            uploadButton.textContent = hasSelectedFile ? 'Save and upload' : 'Upload';
        }

        ['knowledge-editor-back-view', 'knowledge-editor-back-view-dock'].forEach((id) => {
            const button = document.getElementById(id);
            if (button) {
                button.disabled = !currentAsset || editorMode === 'new';
            }
        });

        syncAccessUserFieldVisibility();
    }

    function handleToolbarAction(button) {
        if (!canWrite()) {
            return;
        }

        const editor = document.getElementById('knowledge-body-editor');
        if (!editor) {
            return;
        }
        editor.focus();

        const command = button.dataset.command || '';
        const block = button.dataset.block || '';
        const action = button.dataset.action || '';

        if (command) {
            document.execCommand(command, false, null);
        } else if (block) {
            document.execCommand('formatBlock', false, block);
        } else if (action === 'link') {
            const input = window.prompt('Enter the destination URL.', 'https://');
            if (!input) {
                return;
            }
            const href = normalizeLink(input.trim());
            if (!href) {
                showError('Check the link URL.');
                return;
            }
            document.execCommand('createLink', false, href);
        } else if (action === 'clear-format') {
            document.execCommand('removeFormat', false, null);
            document.execCommand('unlink', false, null);
        }

        handleEditorInput();
    }

    function handleEditorInput() {
        if (isApplyingEditorState) {
            return;
        }
        syncEditorStorage();
        updateDraftPreview();
    }

    function syncEditorStorage() {
        const editor = document.getElementById('knowledge-body-editor');
        const bodyInput = document.getElementById('knowledge-body');
        if (!editor || !bodyInput) {
            return '';
        }
        const sanitizedHtml = sanitizeHtml(normalizeEditorHtml(editor.innerHTML));
        bodyInput.value = sanitizedHtml;
        return sanitizedHtml;
    }

    function getEditorStorageValue() {
        return syncEditorStorage();
    }

    function setEditorContent(content) {
        const editor = document.getElementById('knowledge-body-editor');
        const bodyInput = document.getElementById('knowledge-body');
        if (!editor || !bodyInput) {
            return;
        }
        const html = renderStoredBodyAsHtml(content);
        isApplyingEditorState = true;
        editor.innerHTML = html;
        bodyInput.value = html;
        isApplyingEditorState = false;
        updateDraftPreview();
    }

    function updateDraftPreview() {
        const preview = document.getElementById('knowledge-markdown-preview');
        if (!preview) {
            return;
        }

        const title = document.getElementById('knowledge-title')?.value.trim() || 'No title entered';
        const summary = document.getElementById('knowledge-summary')?.value.trim() || 'The summary preview will appear here.';
        const bodyHtml = renderStoredBodyAsHtml(document.getElementById('knowledge-body')?.value || '');
        const chips = [
            getAssetTypeLabel(document.getElementById('knowledge-type')?.value || 'document'),
            getStatusLabel(document.getElementById('knowledge-status')?.value || 'draft'),
            formatVisibilityLabel({
                visibility: document.getElementById('knowledge-visibility')?.value || 'department',
                access_user_count: getSelectedAccessUserIds().length,
                access_department_count: getSelectedAccessDepartmentIds().length
            })
        ];

        preview.innerHTML = `
            <article class="knowledge-draft-preview">
                <div class="knowledge-asset-badges">
                    ${chips.map((chip) => `<span class="knowledge-inline-badge">${escapeHtml(chip)}</span>`).join('')}
                </div>
                <h2>${escapeHtml(title)}</h2>
                <p class="knowledge-draft-preview-summary">${escapeHtml(summary)}</p>
                <div class="knowledge-draft-preview-body markdown-content">
                    ${bodyHtml || '<p class="text-muted">The body preview will appear here.</p>'}
                </div>
            </article>
        `;
    }

    function setScreenMode(mode, options = {}) {
        const normalized = ['browser', 'view', 'edit'].includes(String(mode || '')) ? String(mode) : 'browser';
        currentScreen = normalized;

        document.getElementById('knowledge-browser-screen')?.toggleAttribute('hidden', normalized !== 'browser');
        document.getElementById('knowledge-view-screen')?.toggleAttribute('hidden', normalized !== 'view');
        document.getElementById('knowledge-editor-screen')?.toggleAttribute('hidden', normalized !== 'edit');

        document.body.classList.remove('knowledge-mode-browser', 'knowledge-mode-view', 'knowledge-mode-edit');
        document.body.classList.add(`knowledge-mode-${normalized}`);

        if (options.syncRoute !== false) {
            syncRouteWithState(options);
        }

        applyEditability();
    }

    function buildKnowledgeRouteUrl() {
        const url = new URL(window.location.href);
        url.searchParams.delete('asset');
        url.searchParams.delete('mode');

        if (currentScreen === 'view' && currentAsset) {
            url.searchParams.set('asset', String(currentAsset.id));
        } else if (currentScreen === 'edit') {
            if (editorMode === 'edit' && editorAssetId) {
                url.searchParams.set('asset', String(editorAssetId));
                url.searchParams.set('mode', 'edit');
            } else {
                url.searchParams.set('mode', 'new');
            }
        }

        return `${url.pathname}${url.search}${url.hash}`;
    }

    function syncRouteWithState(options = {}) {
        if (!window.history || (typeof window.history.pushState !== 'function' && typeof window.history.replaceState !== 'function')) {
            return;
        }

        const nextUrl = buildKnowledgeRouteUrl();
        const currentLocation = new URL(window.location.href);
        const currentUrl = `${currentLocation.pathname}${currentLocation.search}${currentLocation.hash}`;
        if (nextUrl === currentUrl) {
            return;
        }

        const historyMode = options.historyMode === 'replace' ? 'replace' : 'push';
        if (historyMode === 'replace') {
            window.history.replaceState({}, document.title, nextUrl);
            return;
        }

        window.history.pushState({}, document.title, nextUrl);
    }

    function renderStoredBodyAsHtml(content) {
        const raw = String(content || '').trim();
        if (!raw) {
            return '';
        }
        if (looksLikeHtml(raw)) {
            return sanitizeHtml(raw);
        }
        if (typeof marked !== 'undefined' && typeof marked.parse === 'function') {
            return sanitizeHtml(marked.parse(raw));
        }
        return sanitizeHtml(`<p>${escapeHtml(raw).replace(/\n/g, '<br>')}</p>`);
    }

    function looksLikeHtml(content) {
        return /<\s*[a-zA-Z][^>]*>/.test(content);
    }

    function normalizeEditorHtml(html) {
        const textOnly = stripHtml(html).replace(/\u00a0/g, ' ').trim();
        if (!textOnly) {
            return '';
        }
        return String(html || '').trim();
    }

    function stripHtml(input) {
        const parser = new DOMParser();
        const doc = parser.parseFromString(`<div>${input || ''}</div>`, 'text/html');
        return doc.body.textContent || '';
    }

    function sanitizeHtml(input) {
        const parser = new DOMParser();
        const doc = parser.parseFromString(`<div>${input || ''}</div>`, 'text/html');
        const wrapper = doc.body.firstElementChild;
        if (!wrapper) {
            return '';
        }

        const allowedTags = new Set([
            'A', 'B', 'BLOCKQUOTE', 'BR', 'CODE', 'DIV', 'EM', 'H1', 'H2', 'H3', 'H4', 'HR',
            'I', 'LI', 'OL', 'P', 'PRE', 'STRONG', 'TABLE', 'TBODY', 'TD', 'TH', 'THEAD', 'TR', 'U', 'UL'
        ]);
        const droppedTags = new Set(['SCRIPT', 'STYLE', 'IFRAME', 'OBJECT', 'EMBED', 'FORM', 'INPUT', 'BUTTON', 'TEXTAREA', 'SELECT']);
        const allowedAttributes = {
            A: new Set(['href', 'target', 'rel']),
            TD: new Set(['colspan', 'rowspan']),
            TH: new Set(['colspan', 'rowspan'])
        };

        sanitizeNode(wrapper);
        return wrapper.innerHTML.trim();

        function sanitizeNode(node) {
            Array.from(node.childNodes).forEach((child) => {
                if (child.nodeType === Node.TEXT_NODE) {
                    return;
                }
                if (child.nodeType !== Node.ELEMENT_NODE) {
                    child.remove();
                    return;
                }

                const tag = child.tagName.toUpperCase();
                if (droppedTags.has(tag)) {
                    child.remove();
                    return;
                }

                if (!allowedTags.has(tag)) {
                    const fragment = doc.createDocumentFragment();
                    while (child.firstChild) {
                        fragment.appendChild(child.firstChild);
                    }
                    child.replaceWith(fragment);
                    sanitizeNode(node);
                    return;
                }

                Array.from(child.attributes).forEach((attr) => {
                    const isAllowed = allowedAttributes[tag] && allowedAttributes[tag].has(attr.name.toLowerCase());
                    if (!isAllowed) {
                        child.removeAttribute(attr.name);
                    }
                });

                if (tag === 'A') {
                    const href = normalizeLink(child.getAttribute('href') || '');
                    if (!href) {
                        const fragment = doc.createDocumentFragment();
                        while (child.firstChild) {
                            fragment.appendChild(child.firstChild);
                        }
                        child.replaceWith(fragment);
                        sanitizeNode(node);
                        return;
                    }
                    child.setAttribute('href', href);
                    child.setAttribute('target', '_blank');
                    child.setAttribute('rel', 'noopener noreferrer');
                }

                sanitizeNode(child);
            });
        }
    }

    function buildDepartmentTree(list) {
        const byId = new Map();
        const children = new Map();
        const ordered = [];

        list.forEach((dept) => {
            byId.set(String(dept.id || ''), dept);
        });

        list.forEach((dept) => {
            const rawParent = dept.parent_id === null || dept.parent_id === undefined || dept.parent_id === ''
                ? null
                : String(dept.parent_id);
            const parentKey = rawParent && byId.has(rawParent) ? rawParent : ROOT_KEY;
            if (!children.has(parentKey)) {
                children.set(parentKey, []);
            }
            children.get(parentKey).push(dept);
        });

        children.forEach((items) => {
            items.sort((a, b) => String(a.name || '').localeCompare(String(b.name || ''), 'ja'));
        });

        const pushed = new Set();
        const walk = (parentKey, depth, chain = new Set(), ancestorHasNext = []) => {
            const items = children.get(parentKey) || [];
            items.forEach((dept, index) => {
                const id = String(dept.id || '');
                if (!id || chain.has(id) || pushed.has(id)) {
                    return;
                }
                const isLast = index === items.length - 1;
                const childItems = children.get(id) || [];
                ordered.push({
                    ...dept,
                    _depth: depth,
                    _childCount: childItems.length,
                    _isLast: isLast,
                    _ancestorHasNext: ancestorHasNext
                });
                pushed.add(id);
                const nextChain = new Set(chain);
                nextChain.add(id);
                walk(id, depth + 1, nextChain, [...ancestorHasNext, !isLast]);
            });
        };

        walk(ROOT_KEY, 0);

        list.forEach((dept) => {
            const id = String(dept.id || '');
            if (id && !pushed.has(id)) {
                const childItems = children.get(id) || [];
                ordered.push({
                    ...dept,
                    _depth: 0,
                    _childCount: childItems.length,
                    _isLast: true,
                    _ancestorHasNext: []
                });
            }
        });

        return ordered;
    }

    function buildDepartmentChildrenMap(list) {
        const byId = new Map();
        const children = new Map();

        list.forEach((department) => {
            byId.set(String(department.id || ''), department);
        });

        list.forEach((department) => {
            const id = String(department.id || '');
            if (!id) {
                return;
            }
            const rawParent = department.parent_id === null || department.parent_id === undefined || department.parent_id === ''
                ? null
                : String(department.parent_id);
            const parentKey = rawParent && byId.has(rawParent) ? rawParent : ROOT_KEY;
            if (!children.has(parentKey)) {
                children.set(parentKey, []);
            }
            children.get(parentKey).push(id);
        });

        return { byId, children };
    }

    function getDepartmentDescendants(departmentId) {
        const target = String(departmentId || '');
        if (!target) {
            return new Set();
        }

        const { children } = buildDepartmentChildrenMap(departments);
        const stack = [target];
        const visited = new Set();

        while (stack.length) {
            const current = stack.pop();
            if (visited.has(current)) {
                continue;
            }
            visited.add(current);
            const childIds = children.get(current) || [];
            childIds.forEach((childId) => stack.push(childId));
        }

        return visited;
    }

    function departmentFilterMatches(assetDepartmentId, departmentFilterId, descendantIds = null) {
        const target = String(departmentFilterId || '');
        if (!target) {
            return true;
        }
        const assetDept = String(assetDepartmentId || '');
        if (!assetDept) {
            return false;
        }
        const allowedIds = descendantIds || getDepartmentDescendants(target);
        return allowedIds.has(assetDept);
    }

    function renderTreeGuides(department) {
        const ancestorGuides = Array.isArray(department._ancestorHasNext)
            ? department._ancestorHasNext.map((hasNext) => `<span class="project-tree-guide ${hasNext ? 'is-vertical' : ''}"></span>`).join('')
            : '';
        if (!department._depth) {
            return ancestorGuides;
        }
        return `${ancestorGuides}<span class="project-tree-guide is-branch ${department._isLast ? 'is-last' : 'is-middle'}"></span>`;
    }

    function isTreeNodeVisible(department, byId) {
        let parentId = department.parent_id;
        const seen = new Set();

        while (parentId !== null && parentId !== undefined && parentId !== '') {
            const parentKey = String(parentId);
            if (seen.has(parentKey)) {
                break;
            }
            seen.add(parentKey);
            if (collapsedKnowledgeDepartmentIds.has(parentKey)) {
                return false;
            }
            const parent = byId.get(parentKey);
            if (!parent) {
                break;
            }
            parentId = parent.parent_id;
        }

        return true;
    }

    function ensureTreeSelectionVisible(byId) {
        if (!selectedDepartmentId) {
            return;
        }

        const selected = byId.get(String(selectedDepartmentId));
        if (!selected) {
            return;
        }

        let parentId = selected.parent_id;
        const seen = new Set();
        while (parentId !== null && parentId !== undefined && parentId !== '') {
            const parentKey = String(parentId);
            if (seen.has(parentKey)) {
                break;
            }
            seen.add(parentKey);
            collapsedKnowledgeDepartmentIds.delete(parentKey);
            const parent = byId.get(parentKey);
            if (!parent) {
                break;
            }
            parentId = parent.parent_id;
        }
    }

    function toggleDepartmentCollapse(departmentId) {
        const key = String(departmentId || '');
        if (!key) {
            return;
        }
        if (collapsedKnowledgeDepartmentIds.has(key)) {
            collapsedKnowledgeDepartmentIds.delete(key);
        } else {
            collapsedKnowledgeDepartmentIds.add(key);
        }
        renderDepartmentTree();
    }

    function setDepartmentFilter(departmentId = '') {
        selectedDepartmentId = String(departmentId || '');
        renderDepartmentTree();
        renderAssetCards();
        updateFilterSummary();
    }

    function renderDepartmentTree() {
        const panel = document.getElementById('knowledge-directory-panel');
        const container = document.getElementById('knowledge-department-tree');
        const selection = document.getElementById('knowledge-tree-selection-label');

        if (!panel || !container || !selection) {
            return;
        }

        if (!departments.length) {
            panel.style.display = 'none';
            container.innerHTML = '';
            return;
        }

        panel.style.display = 'block';

        const baseAssets = getFilteredAssets({ ignoreDepartment: true });
        const directCounts = new Map();
        baseAssets.forEach((asset) => {
            const departmentId = String(asset.department_id || '');
            if (!departmentId) {
                return;
            }
            directCounts.set(departmentId, Number(directCounts.get(departmentId) || 0) + 1);
        });

        const treeItems = buildDepartmentTree(departments);
        const byId = new Map(treeItems.map((dept) => [String(dept.id), dept]));
        const { children } = buildDepartmentChildrenMap(departments);
        const totalCounts = new Map();

        const sumCounts = (departmentId) => {
            const key = String(departmentId || '');
            if (!key) {
                return 0;
            }
            if (totalCounts.has(key)) {
                return totalCounts.get(key);
            }
            let total = Number(directCounts.get(key) || 0);
            const childIds = children.get(key) || [];
            childIds.forEach((childId) => {
                total += sumCounts(childId);
            });
            totalCounts.set(key, total);
            return total;
        };

        treeItems.forEach((dept) => {
            dept._assetCountTotal = sumCounts(dept.id);
        });

        const visibleDepartmentIds = new Set(
            treeItems
                .filter((dept) => Number(dept._assetCountTotal || 0) > 0)
                .map((dept) => String(dept.id || ''))
                .filter(Boolean)
        );

        if (selectedDepartmentId && !visibleDepartmentIds.has(String(selectedDepartmentId))) {
            selectedDepartmentId = '';
        }

        selection.textContent = getDepartmentNameById(selectedDepartmentId) || t('home.filters.department.all', {}, 'All departments');

        if (!visibleDepartmentIds.size) {
            panel.style.display = 'none';
            container.innerHTML = '';
            return;
        }

        ensureTreeSelectionVisible(byId);
        container.innerHTML = '';

        treeItems.forEach((department) => {
            if (!visibleDepartmentIds.has(String(department.id || ''))) {
                return;
            }
            if (!isTreeNodeVisible(department, byId)) {
                return;
            }

            const id = String(department.id || '');
            const hasChildren = department._childCount > 0;
            const isCollapsed = hasChildren && collapsedKnowledgeDepartmentIds.has(id);
            const isActive = selectedDepartmentId === id;
            const item = document.createElement('div');
            item.className = `project-tree-item${isActive ? ' is-active' : ''}${Number(department._assetCountTotal || 0) === 0 ? ' is-empty' : ''}`;
            item.dataset.departmentId = id;
            item.innerHTML = `
                <div class="project-tree-main">
                    <span class="project-tree-guides">${renderTreeGuides(department)}</span>
                    ${hasChildren ? `
                        <button type="button" class="project-tree-toggle" data-id="${id}" aria-label="${isCollapsed ? t('common.expandDepartment', {}, 'Expand department') : t('common.collapseDepartment', {}, 'Collapse department')}">
                            <i class="fas ${isCollapsed ? 'fa-caret-right' : 'fa-caret-down'}"></i>
                        </button>
                    ` : '<span class="project-tree-toggle placeholder"></span>'}
                    <button type="button" class="project-tree-select" data-id="${id}">
                        <span class="project-tree-node"><i class="fas fa-building"></i></span>
                        <span class="project-tree-name">${escapeHtml(department.name || '')}</span>
                    </button>
                </div>
                <span class="project-tree-count">${Number(department._assetCountTotal || 0)}</span>
            `;

            item.querySelector('.project-tree-toggle[data-id]')?.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                toggleDepartmentCollapse(id);
            });
            item.querySelector('.project-tree-select[data-id]')?.addEventListener('click', () => {
                setDepartmentFilter(id);
            });

            container.appendChild(item);
        });
    }

    function updateFilterSummary() {
        const summary = document.getElementById('knowledge-filter-summary');
        if (!summary) {
            return;
        }

        const parts = [];
        parts.push(getDepartmentNameById(selectedDepartmentId) || t('home.filters.department.all', {}, 'All departments'));
        const typeValue = document.getElementById('knowledge-filter-type')?.value || '';
        const statusValue = document.getElementById('knowledge-filter-status')?.value || '';
        const keyword = document.getElementById('knowledge-filter-q')?.value.trim() || '';

        if (typeValue) {
            parts.push(getAssetTypeLabel(typeValue));
        }
        if (statusValue) {
            parts.push(getStatusLabel(statusValue));
        }
        if (keyword) {
            parts.push(`"${keyword}"`);
        }

        summary.textContent = `Showing ${getFilteredAssets().length} items matching ${parts.join(' / ')}`;
    }

    function normalizeLink(input) {
        if (!input) {
            return '';
        }
        const value = input.trim();
        if (/^(https?:|mailto:|tel:|#)/i.test(value)) {
            return value;
        }
        if (/^[\w.-]+\.[a-z]{2,}/i.test(value)) {
            return `https://${value}`;
        }
        return '';
    }

    function splitTags(value) {
        return String(value || '')
            .split(',')
            .map((item) => item.trim())
            .filter(Boolean);
    }

    function compareDateDesc(a, b) {
        return new Date(b || 0).getTime() - new Date(a || 0).getTime();
    }

    function getDepartmentNameById(departmentId) {
        const target = String(departmentId || '');
        if (!target) {
            return '';
        }
        const department = departments.find((item) => String(item.id) === target);
        return department ? department.name : '';
    }

    function getAssetTypeIcon(type) {
        switch (String(type || 'document')) {
            case 'procedure':
                return 'fa-list-check';
            case 'policy':
                return 'fa-scale-balanced';
            case 'training':
                return 'fa-graduation-cap';
            case 'checklist':
                return 'fa-square-check';
            case 'qa':
                return 'fa-circle-question';
            case 'note':
                return 'fa-note-sticky';
            case 'video_manual':
                return 'fa-clapperboard';
            default:
                return 'fa-file-lines';
        }
    }

    function getAssetTypeLabel(type) {
        switch (String(type || 'document')) {
            case 'procedure':
                return 'Steps book';
            case 'policy':
                return 'Regulations';
            case 'training':
                return 'educational materials';
            case 'checklist':
                return 'checklist';
            case 'qa':
                return 'FAQ';
            case 'note':
                return 'knowledgememo';
            case 'video_manual':
                return 'Video manual linked';
            default:
                return 'document';
        }
    }

    function getStatusLabel(status) {
        switch (String(status || 'draft')) {
            case 'published':
                return 'public';
            case 'archived':
                return 'archive';
            default:
                return 'draft';
        }
    }

    function getVisibilityLabel(visibility) {
        switch (String(visibility || 'department')) {
            case 'private':
                return 'Author only';
            case 'selected_users':
                return 'specific user';
            case 'selected_departments':
                return 'specific organization';
            case 'company':
                return 'Company-wide';
            default:
                return 'Within Department';
        }
    }

    function formatVisibilityLabel(asset) {
        const baseLabel = getVisibilityLabel(asset?.visibility);
        if (String(asset?.visibility || '') === 'selected_users') {
            const count = Number(asset?.access_user_count || (Array.isArray(asset?.access_user_ids) ? asset.access_user_ids.length : 0));
            return count > 0 ? `${baseLabel} ${count} users` : baseLabel;
        }

        if (String(asset?.visibility || '') === 'selected_departments') {
            const count = Number(asset?.access_department_count || (Array.isArray(asset?.access_department_ids) ? asset.access_department_ids.length : 0));
            return count > 0 ? `${baseLabel} ${count} departments` : baseLabel;
        }
        return baseLabel;
    }

    function isProtectedAttachmentPath(path) {
        const value = String(path || '');
        return value.includes('type=knowledge-files') && value.includes('action=download');
    }

    async function downloadProtectedAttachment(attachment) {
        try {
            const blob = await fetchAttachmentBlob(attachment);
            const objectUrl = window.URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = objectUrl;
            link.download = attachment?.file_name || 'attachment';
            document.body.appendChild(link);
            link.click();
            link.remove();
            window.URL.revokeObjectURL(objectUrl);
        } catch (error) {
            showError(`Failed to download the attachment: ${error.message}`);
        }
    }

    function showError(message) {
        window.alert(message);
    }

    function formatDate(value) {
        if (!value) {
            return '';
        }
        try {
            return new Date(value).toLocaleString('ja-JP');
        } catch (_) {
            return value;
        }
    }

    function formatSize(bytes) {
        const value = Number(bytes || 0);
        if (value < 1024) return `${value} B`;
        if (value < 1024 * 1024) return `${Math.round(value / 1024)} KB`;
        if (value < 1024 * 1024 * 1024) return `${(value / (1024 * 1024)).toFixed(1)} MB`;
        return `${(value / (1024 * 1024 * 1024)).toFixed(1)} GB`;
    }

    function escapeHtml(str) {
        if (str === null || str === undefined) {
            return '';
        }
        return str
            .toString()
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function debounce(fn, wait) {
        let timer = null;
        return function (...args) {
            clearTimeout(timer);
            timer = setTimeout(() => fn.apply(this, args), wait);
        };
    }
})();
