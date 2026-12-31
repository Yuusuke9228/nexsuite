/**
* Manuals module (with filter function)
 */
const Projects = (function () {
// Current manualID
    let currentProjectId = null;
    let currentProject = null;
    let companyApprovalDefaultRequired = false;
    let isApplyingProjectDetailEditorState = false;

// For manual data save
    let allProjects = [];
    let allDepartments = [];
    let assignableUsers = [];
    let projectTaskRequestToken = 0;

// filter articlesubject
    let filters = {
        department: "",
        task: "",
        title: "",
        keyword: "",
        tags: "",
        templateOnly: ""
    };
    let plans = [];
    let learningAlertSummary = {
        dueSoon: 0,
        overdue: 0
    };
    let approvalQueueCount = 0;
    let collapsedProjectDepartmentIds = new Set();

    function isAuthError(error) {
        const message = String(error?.message || '');
        return Number(error?.status) === 401 || message.includes('Authentication required');
    }

    function isMissingProjectError(error) {
        const message = String(error?.message || '');
        return Number(error?.status) === 404
            || message.includes('manual not found')
            || message.includes('Resource not found');
    }

    function getCurrentContentLanguage() {
        return window.AppI18n?.getContentLanguage?.() || 'ja';
    }

    function getSupportedContentLanguages() {
        return window.AppI18n?.getSupportedLanguages?.() || ['ja', 'en', 'vi', 'th', 'id', 'zh-CN', 'es'];
    }

    function t(key, params = {}, fallback = '') {
        return window.AppI18n?.t?.(key, params, fallback || '') || fallback || '';
    }

    function translateText(value) {
        return window.AppI18n?.translateText?.(value) || value;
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

    function populateProjectCurrentLanguageOptions(project = null) {
        const select = document.getElementById('project-current-language');
        if (!select) {
            return;
        }

        const supported = getSupportedContentLanguages();
        const currentLanguage = getCurrentContentLanguage();
        const available = project && Array.isArray(project.available_languages) && project.available_languages.length
            ? project.available_languages
            : [];
        const options = Array.from(new Set([
            ...supported,
            ...available,
            project?.default_language || '',
            currentLanguage
        ].filter(Boolean)));

        select.innerHTML = '';
        options.forEach((language) => {
            const option = document.createElement('option');
            option.value = language;
            option.textContent = getLanguageDisplayName(language);
            select.appendChild(option);
        });

        if (!options.includes(currentLanguage)) {
            const option = document.createElement('option');
            option.value = currentLanguage;
            option.textContent = getLanguageDisplayName(currentLanguage);
            select.appendChild(option);
        }

        select.value = currentLanguage;
        select.disabled = false;
    }

    function getProjectEditorHeading(title = '') {
        const locale = getCurrentContentLanguage();
        const safeTitle = String(title || '').trim();
        const templates = {
            ja: { newItem: '新規マニュアル', edit: 'マニュアル編集: {title}' },
            en: { newItem: 'New Manual', edit: 'Edit Manual: {title}' },
            'zh-CN': { newItem: '新建手册', edit: '编辑手册: {title}' }
        };
        const labels = templates[locale] || templates.ja;
        return safeTitle ? labels.edit.replace('{title}', safeTitle) : labels.newItem;
    }

    function getProjectLanguageQuery() {
        return { language_code: getCurrentContentLanguage() };
    }

    async function fetchProjectsForLanguage() {
        return API.call('projects', 'GET', getProjectLanguageQuery());
    }

    async function fetchProjectForLanguage(projectId) {
        return API.call(`projects/${projectId}`, 'GET', getProjectLanguageQuery());
    }

    function populateProjectDefaultLanguageOptions(selectedLanguage = null, disabled = false) {
        const select = document.getElementById('project-default-language');
        if (!select) {
            return;
        }

        const target = selectedLanguage || getCurrentContentLanguage();
        const languages = getSupportedContentLanguages();
        select.innerHTML = '';
        languages.forEach((language) => {
            const option = document.createElement('option');
            option.value = language;
            option.textContent = getLanguageDisplayName(language);
            option.selected = language === target;
            select.appendChild(option);
        });
        select.value = target;
        select.disabled = !!disabled;
    }

    function updateProjectLanguageMeta(project = null) {
        const currentLanguageSelect = document.getElementById('project-current-language');
        const currentLanguageHelp = document.getElementById('project-current-language-help');
        const currentLanguage = getCurrentContentLanguage();
        const templates = {
            ja: {
                newItem: '新規作成時は、現在の表示言語が既定言語として保存されます。既定言語は作成時に設定してください。',
                current: '現在は {current} の内容を編集中です。利用可能: {available}',
                fallback: '現在表示中の内容は {loaded} です。このまま保存すると {current} 版として登録されます。利用可能: {available}'
            },
            en: {
                newItem: 'New manuals use the current display language as the default content language. The default language can only be set at creation time.',
                current: 'You are viewing the {current} content. Available: {available}',
                fallback: 'The current content is {loaded}. Saving now will store the {current} version. Available: {available}'
            },
            'zh-CN': {
                newItem: '新建时会将当前显示语言保存为默认语言。默认语言只能在创建时设置。',
                current: '当前正在编辑 {current} 内容。可用语言: {available}',
                fallback: '当前显示的是 {loaded} 内容。保存后会登记为 {current} 版本。可用语言: {available}'
            }
        };
        const locale = templates[currentLanguage] ? currentLanguage : 'ja';
        const formatTemplate = (template, values) => Object.keys(values).reduce(
            (result, key) => result.replaceAll(`{${key}}`, values[key]),
            template
        );
        if (currentLanguageSelect) {
            if (!currentLanguageSelect.querySelector(`option[value="${currentLanguage}"]`)) {
                const option = document.createElement('option');
                option.value = currentLanguage;
                option.textContent = getLanguageDisplayName(currentLanguage);
                currentLanguageSelect.appendChild(option);
            }
            currentLanguageSelect.value = currentLanguage;
        }
        if (!currentLanguageHelp) {
            return;
        }

        if (!project) {
            currentLanguageHelp.textContent = templates[locale].newItem;
            return;
        }

        const loadedLanguage = project.content_language || project.default_language || 'ja';
        const availableLanguages = Array.isArray(project.available_languages) && project.available_languages.length
            ? project.available_languages.map(getLanguageDisplayName).join(', ')
            : getLanguageDisplayName(project.default_language || 'ja');

        if (loadedLanguage === currentLanguage) {
            currentLanguageHelp.textContent = formatTemplate(templates[locale].current, {
                current: getLanguageDisplayName(currentLanguage),
                available: availableLanguages
            });
            return;
        }

        currentLanguageHelp.textContent = formatTemplate(templates[locale].fallback, {
            loaded: getLanguageDisplayName(loadedLanguage),
            current: getLanguageDisplayName(currentLanguage),
            available: availableLanguages
        });
    }

    async function returnToProjectList(message = '') {
        currentProjectId = null;
        currentProject = null;
        setProjectDeleteActionVisibility(false);
        setEditorWorkspaceMode(false);
        if (typeof window.setProjectListWideMode === 'function') {
            window.setProjectListWideMode(true);
        }

        if (typeof window.showSafeStartScreen === 'function') {
            window.showSafeStartScreen(false);
        } else {
            document.getElementById('project-editor-container').style.display = 'none';
            document.getElementById('projects-container').style.display = 'block';
        }

        await loadProjects();

        if (message) {
            showToast(message);
        }
    }

    function showProjectEditorShell(fullscreenMode = false) {
        document.getElementById('projects-container').style.display = 'none';
        document.getElementById('project-editor-container').style.display = 'block';
        setEditorWorkspaceMode(true);
        if (typeof window.setProjectListWideMode === 'function') {
            window.setProjectListWideMode(false);
        }
        if (typeof window.setAppScreenMode === 'function') {
            window.setAppScreenMode('editor');
        }
        const planBoard = document.getElementById('plan-board-container');
        if (planBoard) {
            planBoard.style.display = 'none';
        }
        const dashboard = document.getElementById('dashboard-container');
        if (dashboard) {
            dashboard.style.display = 'none';
        }
        const notifications = document.getElementById('notifications-container');
        if (notifications) {
            notifications.style.display = 'none';
        }
        const systemSettings = document.getElementById('system-settings-container');
        if (systemSettings) {
            systemSettings.style.display = 'none';
        }
        if (typeof window.setFullscreenEditorMode === 'function') {
            window.setFullscreenEditorMode(!!fullscreenMode);
        }
        scrollEditorViewportToTop();
        window.requestAnimationFrame(() => {
            scrollEditorViewportToTop();
        });
    }

    function scrollEditorViewportToTop() {
        const rootScroller = document.scrollingElement;
        if (rootScroller) {
            rootScroller.scrollTop = 0;
        }
        document.documentElement.scrollTop = 0;
        document.body.scrollTop = 0;
        window.scrollTo({ top: 0, left: 0, behavior: 'auto' });
        const editorContainer = document.getElementById('project-editor-container');
        if (editorContainer) {
            editorContainer.scrollTop = 0;
        }
    }

    function setEditorWorkspaceMode(enabled) {
        document.body.classList.toggle('editor-workspace', !!enabled);
        const container = document.querySelector('.container.mt-4');
        if (container) {
            container.classList.toggle('editor-workspace-container', !!enabled);
        }
    }

    function updateProjectEditorModeBadge(project = null) {
        const badge = document.getElementById('project-editor-mode-badge');
        if (!badge) {
            return;
        }

        if (!project) {
            badge.className = 'badge text-bg-light';
            badge.textContent = '編集中';
            return;
        }

        const statusMap = {
            draft: ['text-bg-secondary', '下書き'],
            published: ['text-bg-success', '公開中'],
            archived: ['text-bg-dark', 'アーカイブ']
        };
        const [klass, label] = statusMap[String(project.status || 'draft')] || ['text-bg-light', '編集中'];
        badge.className = `badge ${klass}`;
        badge.textContent = `${label} / 保存済み`;
    }

    function setProjectEditorSurfaceState(hasSavedProject) {
        const emptyState = document.getElementById('editor-empty-state');
        const editorContainer = document.getElementById('editor-container');
        const inspector = document.getElementById('editor-inspector-container');
        const mediaUploadCard = document.getElementById('media-upload-card');

        if (emptyState) {
            emptyState.style.display = hasSavedProject ? 'none' : 'block';
        }
        if (editorContainer) {
            editorContainer.style.display = hasSavedProject ? 'block' : 'none';
        }
        if (inspector) {
            inspector.style.display = hasSavedProject ? 'block' : 'none';
        }
        if (mediaUploadCard) {
            mediaUploadCard.style.display = hasSavedProject ? 'block' : 'none';
        }

        updateProjectEditorModeBadge(hasSavedProject ? currentProject : null);
    }

    function setProjectDeleteActionVisibility(visible) {
        ['btn-delete-project', 'btn-delete-project-header', 'btn-delete-project-dock'].forEach((id) => {
            const button = document.getElementById(id);
            if (button) {
                button.style.display = visible ? 'inline-flex' : 'none';
            }
        });
    }

    function initProjectDetailEditor() {
        const toolbar = document.getElementById('project-detailed-description-toolbar');
        const editor = document.getElementById('project-detailed-description-editor');
        if (!toolbar || !editor) {
            return;
        }

        toolbar.addEventListener('click', (e) => {
            const button = e.target.closest('button');
            if (!button) {
                return;
            }
            handleProjectDetailToolbarAction(button);
        });

        editor.addEventListener('input', handleProjectDetailInput);
        editor.addEventListener('blur', syncProjectDetailStorage);
        setProjectDetailedDescriptionContent('');
    }

    function handleProjectDetailToolbarAction(button) {
        const editor = document.getElementById('project-detailed-description-editor');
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
            const href = normalizeProjectDetailLink(input.trim());
            if (!href) {
                alert('Check the link URL.');
                return;
            }
            document.execCommand('createLink', false, href);
        } else if (action === 'clear-format') {
            document.execCommand('removeFormat', false, null);
            document.execCommand('unlink', false, null);
        }

        handleProjectDetailInput();
    }

    function handleProjectDetailInput() {
        if (isApplyingProjectDetailEditorState) {
            return;
        }
        const html = syncProjectDetailStorage();
        updateProjectDetailPreview(html);
    }

    function syncProjectDetailStorage() {
        const editor = document.getElementById('project-detailed-description-editor');
        const hidden = document.getElementById('project-detailed-description');
        if (!editor || !hidden) {
            return '';
        }

        const sanitizedHtml = sanitizeProjectDetailHtml(normalizeProjectDetailEditorHtml(editor.innerHTML));
        hidden.value = sanitizedHtml;
        return sanitizedHtml;
    }

    function setProjectDetailedDescriptionContent(content) {
        const editor = document.getElementById('project-detailed-description-editor');
        const hidden = document.getElementById('project-detailed-description');
        if (!editor || !hidden) {
            return;
        }

        const html = renderProjectDetailContent(content);
        isApplyingProjectDetailEditorState = true;
        editor.innerHTML = html;
        hidden.value = html;
        isApplyingProjectDetailEditorState = false;
        updateProjectDetailPreview(html);
    }

    function updateProjectDetailPreview(html) {
        const preview = document.getElementById('project-detailed-description-preview');
        if (!preview) {
            return;
        }
        if (!String(html || '').trim()) {
            preview.innerHTML = '<p class="text-muted mb-0">As you type, the formatting results will appear here.</p>';
            return;
        }
        preview.innerHTML = html;
    }

    function renderProjectDetailContent(content) {
        const raw = String(content || '').trim();
        if (!raw) {
            return '';
        }
        if (looksLikeProjectDetailHtml(raw)) {
            return sanitizeProjectDetailHtml(raw);
        }
        if (typeof marked !== 'undefined' && typeof marked.parse === 'function') {
            return sanitizeProjectDetailHtml(marked.parse(raw));
        }
        return sanitizeProjectDetailHtml(`<p>${escapeHtml(raw).replace(/\n/g, '<br>')}</p>`);
    }

    function looksLikeProjectDetailHtml(content) {
        return /<\s*[a-zA-Z][^>]*>/.test(content);
    }

    function normalizeProjectDetailEditorHtml(html) {
        const textOnly = stripProjectDetailHtml(html).replace(/\u00a0/g, ' ').trim();
        if (!textOnly) {
            return '';
        }
        return String(html || '').trim();
    }

    function stripProjectDetailHtml(input) {
        const parser = new DOMParser();
        const doc = parser.parseFromString(`<div>${input || ''}</div>`, 'text/html');
        return doc.body.textContent || '';
    }

    function sanitizeProjectDetailHtml(input) {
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
                    const href = normalizeProjectDetailLink(child.getAttribute('href') || '');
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

    function normalizeProjectDetailLink(input) {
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

    /**
* Load and display manual list
     */
    async function loadProjects() {
        try {
            const [projects, departments] = await Promise.all([
                fetchProjectsForLanguage(),
                API.call('departments').catch(() => []),
                loadCompanyApprovalDefault()
            ]);
            allProjects = projects; // Store every manual.
            allDepartments = Array.isArray(departments) ? departments : [];

// filter select box update
            updateFilterOptions();

            // manualdisplay
            displayProjects();
            loadPlans();
            loadLearningAlerts();
            loadApprovalQueue();
        } catch (error) {
            if (isAuthError(error)) {
                if (typeof Auth !== 'undefined' && typeof Auth.logout === 'function') {
                    Auth.logout();
                }
                return;
            }
            console.error('manual loading Error:', error);
            alert('Failed to load the manual: ' + error.message);
        }
    }

    async function loadCompanyApprovalDefault() {
        try {
            const settings = await API.call('approval-settings');
            companyApprovalDefaultRequired = Number(settings?.default_approval_required || 0) === 1;
        } catch (error) {
            companyApprovalDefaultRequired = false;
        }
    }

    /**
* Update filter selection box options
     */
    function updateFilterOptions() {
        const allDepartmentsLabel = t('home.filters.department.all', {}, 'All departments');
        const notSetLabel = translateText('Not set');
        const departmentOptions = [];
        const seen = new Set();
        const existingIds = new Set(allDepartments.map((department) => String(department.id || '')));

        collapsedProjectDepartmentIds = new Set(
            Array.from(collapsedProjectDepartmentIds).filter((id) => existingIds.has(String(id)))
        );

        allDepartments.forEach((department) => {
            const id = String(department.id || '');
            if (!id || seen.has(id)) {
                return;
            }
            seen.add(id);
            departmentOptions.push({ id, name: department.name || `Department ${id}` });
        });

        if (!departmentOptions.length) {
            allProjects.forEach((project) => {
                const id = String(project.department_id || '');
                const name = project.department_name || '';
                if (!id || !name || seen.has(id)) {
                    return;
                }
                seen.add(id);
                departmentOptions.push({ id, name });
            });
        }

        const filterDepartment = document.getElementById('filter-department');
        const planDepartment = document.getElementById('plan-department');
        const planDepartmentFilter = document.getElementById('plan-department-filter');

        if (filterDepartment) {
            const keep = filterDepartment.value;
            filterDepartment.innerHTML = `<option value="">${escapeHtml(allDepartmentsLabel)}</option>`;
            departmentOptions.forEach((department) => {
                const option = document.createElement('option');
                option.value = department.id;
                option.textContent = department.name;
                filterDepartment.appendChild(option);
            });
            if (keep && Array.from(filterDepartment.options).some((o) => o.value === keep)) {
                filterDepartment.value = keep;
            }
        }

        if (planDepartment) {
            const keep = planDepartment.value;
            planDepartment.innerHTML = `<option value="">${escapeHtml(notSetLabel)}</option>`;
            departmentOptions.forEach((department) => {
                const option = document.createElement('option');
                option.value = department.id;
                option.textContent = department.name;
                planDepartment.appendChild(option);
            });
            if (keep && Array.from(planDepartment.options).some((o) => o.value === keep)) {
                planDepartment.value = keep;
            }
        }

        if (planDepartmentFilter) {
            const keep = planDepartmentFilter.value;
            planDepartmentFilter.innerHTML = `<option value="">${escapeHtml(allDepartmentsLabel)}</option>`;
            departmentOptions.forEach((department) => {
                const option = document.createElement('option');
                option.value = department.id;
                option.textContent = department.name;
                planDepartmentFilter.appendChild(option);
            });
            if (keep && Array.from(planDepartmentFilter.options).some((o) => o.value === keep)) {
                planDepartmentFilter.value = keep;
            }
        }

        renderProjectDepartmentTree();
    }

    function buildProjectDepartmentTree(departments) {
        const ROOT_KEY = '__root__';
        const byId = new Map();
        const children = new Map();
        const ordered = [];

        departments.forEach((dept) => {
            byId.set(String(dept.id), dept);
        });

        departments.forEach((dept) => {
            const rawParent = dept.parent_id === null || dept.parent_id === undefined || dept.parent_id === ''
                ? null
                : String(dept.parent_id);
            const parentKey = rawParent && byId.has(rawParent) ? rawParent : ROOT_KEY;
            if (!children.has(parentKey)) {
                children.set(parentKey, []);
            }
            children.get(parentKey).push(dept);
        });

        children.forEach((list) => {
            list.sort((a, b) => String(a.name || '').localeCompare(String(b.name || ''), 'ja'));
        });

        const pushed = new Set();
        const walk = (parentKey, depth, chain = new Set(), ancestorHasNext = []) => {
            const list = children.get(parentKey) || [];
            list.forEach((dept, index) => {
                const id = String(dept.id);
                if (chain.has(id) || pushed.has(id)) {
                    return;
                }
                const isLast = index === list.length - 1;
                const childList = children.get(id) || [];
                ordered.push({
                    ...dept,
                    _depth: depth,
                    _childCount: childList.length,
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

        departments.forEach((dept) => {
            const id = String(dept.id);
            if (!pushed.has(id)) {
                const childList = children.get(id) || [];
                ordered.push({
                    ...dept,
                    _depth: 0,
                    _childCount: childList.length,
                    _isLast: true,
                    _ancestorHasNext: []
                });
                pushed.add(id);
            }
        });

        return ordered;
    }

    function buildProjectDepartmentChildrenMap(departments) {
        const byId = new Map();
        const children = new Map();

        departments.forEach((department) => {
            byId.set(String(department.id || ''), department);
        });

        departments.forEach((department) => {
            const id = String(department.id || '');
            if (!id) {
                return;
            }
            const rawParent = department.parent_id === null || department.parent_id === undefined || department.parent_id === ''
                ? null
                : String(department.parent_id);
            const parentKey = rawParent && byId.has(rawParent) ? rawParent : '__root__';
            if (!children.has(parentKey)) {
                children.set(parentKey, []);
            }
            children.get(parentKey).push(id);
        });

        return { byId, children };
    }

    function getProjectDepartmentDescendants(departmentId) {
        const target = String(departmentId || '');
        if (!target) {
            return new Set();
        }

        const { children } = buildProjectDepartmentChildrenMap(allDepartments);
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

    function departmentFilterMatches(projectDepartmentId, departmentFilterId, descendantIds = null) {
        const target = String(departmentFilterId || '');
        if (!target) {
            return true;
        }
        const projectDept = String(projectDepartmentId || '');
        if (!projectDept) {
            return false;
        }
        const allowedIds = descendantIds || getProjectDepartmentDescendants(target);
        return allowedIds.has(projectDept);
    }

    function renderProjectTreeGuides(dept) {
        const ancestorGuides = Array.isArray(dept._ancestorHasNext)
            ? dept._ancestorHasNext.map((hasNext) =>
                `<span class="project-tree-guide ${hasNext ? 'is-vertical' : ''}"></span>`
            ).join('')
            : '';
        if (!dept._depth) {
            return ancestorGuides;
        }
        return `${ancestorGuides}<span class="project-tree-guide is-branch ${dept._isLast ? 'is-last' : 'is-middle'}"></span>`;
    }

    function isProjectTreeNodeVisible(dept, byId) {
        let parentId = dept.parent_id;
        const seen = new Set();

        while (parentId !== null && parentId !== undefined && parentId !== '') {
            const parentKey = String(parentId);
            if (seen.has(parentKey)) {
                break;
            }
            seen.add(parentKey);
            if (collapsedProjectDepartmentIds.has(parentKey)) {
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

    function ensureProjectTreeSelectionVisible(byId) {
        if (!filters.department) {
            return;
        }

        const selected = byId.get(String(filters.department));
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
            collapsedProjectDepartmentIds.delete(parentKey);
            const parent = byId.get(parentKey);
            if (!parent) {
                break;
            }
            parentId = parent.parent_id;
        }
    }

    function toggleProjectDepartmentCollapse(departmentId) {
        const key = String(departmentId || '');
        if (!key) {
            return;
        }
        if (collapsedProjectDepartmentIds.has(key)) {
            collapsedProjectDepartmentIds.delete(key);
        } else {
            collapsedProjectDepartmentIds.add(key);
        }
        renderProjectDepartmentTree();
    }

    function setProjectDepartmentFilter(departmentId = '') {
        const value = String(departmentId || '');
        filters.department = value;

        const filterDepartment = document.getElementById('filter-department');
        if (filterDepartment) {
            filterDepartment.value = value;
        }

        displayProjects();
        renderProjectDepartmentTree();
    }

    function renderProjectDepartmentTree() {
        const panel = document.getElementById('project-directory-panel');
        const container = document.getElementById('project-department-tree');
        const selection = document.getElementById('project-tree-selection-label');
        const allDepartmentsLabel = t('home.filters.department.all', {}, 'All departments');

        if (!panel || !container || !selection) {
            return;
        }

        if (!allDepartments.length) {
            panel.style.display = 'none';
            container.innerHTML = '';
            selection.textContent = allDepartmentsLabel;
            return;
        }

        const baseProjects = filterProjects({ ignoreDepartment: true });
        const directCounts = new Map();
        baseProjects.forEach((project) => {
            const departmentId = String(project.department_id || '');
            if (!departmentId) {
                return;
            }
            directCounts.set(departmentId, Number(directCounts.get(departmentId) || 0) + 1);
        });

        const treeItems = buildProjectDepartmentTree(allDepartments);
        const byId = new Map(treeItems.map((department) => [String(department.id), department]));
        const { children } = buildProjectDepartmentChildrenMap(allDepartments);
        const totalCounts = new Map();
        const countVisibleIds = new Set();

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

        treeItems.forEach((department) => {
            const id = String(department.id || '');
            const total = sumCounts(id);
            department._projectCountTotal = total;
            if (total > 0) {
                countVisibleIds.add(id);
            }
        });

        if (filters.department) {
            let currentId = String(filters.department);
            while (currentId) {
                countVisibleIds.add(currentId);
                const current = byId.get(currentId);
                currentId = current && current.parent_id !== null && current.parent_id !== undefined && current.parent_id !== ''
                    ? String(current.parent_id)
                    : '';
            }
        }

        const visibleTreeItems = treeItems.filter((department) => countVisibleIds.has(String(department.id || '')));
        if (!visibleTreeItems.length) {
            panel.style.display = 'none';
            container.innerHTML = '';
            selection.textContent = getDepartmentNameById(filters.department) || allDepartmentsLabel;
            return;
        }

        ensureProjectTreeSelectionVisible(byId);
        container.innerHTML = '';

        visibleTreeItems.forEach((department) => {
            if (!isProjectTreeNodeVisible(department, byId)) {
                return;
            }

            const id = String(department.id || '');
            const hasChildren = department._childCount > 0;
            const isCollapsed = hasChildren && collapsedProjectDepartmentIds.has(id);
            const isActive = String(filters.department || '') === id;
            const item = document.createElement('div');
            item.className = `project-tree-item${isActive ? ' is-active' : ''}`;
            item.dataset.departmentId = id;
            item.innerHTML = `
                <div class="project-tree-main">
                    <span class="project-tree-guides">${renderProjectTreeGuides(department)}</span>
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
                <span class="project-tree-count">${Number(department._projectCountTotal || 0)}</span>
            `;
            container.appendChild(item);

            const toggleButton = item.querySelector('.project-tree-toggle[data-id]');
            if (toggleButton) {
                toggleButton.addEventListener('click', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    toggleProjectDepartmentCollapse(id);
                });
            }

            const selectButton = item.querySelector('.project-tree-select[data-id]');
            if (selectButton) {
                selectButton.addEventListener('click', () => {
                    setProjectDepartmentFilter(id);
                });
            }
        });

        selection.textContent = getDepartmentNameById(filters.department) || allDepartmentsLabel;
        panel.style.display = 'block';
    }

    /**
* filter manual based on subject
     */
    function filterProjects(options = {}) {
        const ignoreDepartment = !!options.ignoreDepartment;
        const departmentDescendants = !ignoreDepartment && filters.department
            ? getProjectDepartmentDescendants(filters.department)
            : null;

// If all filter subjects are empty, display all manuals
        if ((ignoreDepartment || !filters.department) && !filters.task && !filters.title && !filters.keyword && !filters.tags && filters.templateOnly === "") {
            return allProjects;
        }

        return allProjects.filter(project => {
            // Departmentfilter
            if (!ignoreDepartment && filters.department && !departmentFilterMatches(project.department_id, filters.department, departmentDescendants)) {
                return false;
            }

// Working Contentfilter (partial match)
            if (filters.task && !(project.task_name && project.task_name.toLowerCase().includes(filters.task.toLowerCase()))) {
                return false;
            }

// manual name filter (partial match)
            if (filters.title && !project.title.toLowerCase().includes(filters.title.toLowerCase())) {
                return false;
            }

            if (filters.templateOnly !== "") {
                const flag = String(project.is_template || 0);
                if (flag !== String(filters.templateOnly)) {
                    return false;
                }
            }

            if (filters.tags) {
                const tags = (project.tags || '').toLowerCase();
                if (!tags.includes(filters.tags.toLowerCase())) {
                    return false;
                }
            }

            if (filters.keyword) {
                const text = [
                    project.title || '',
                    project.description || '',
                    project.detailed_description || '',
                    project.step_texts || ''
                ].join(' ').toLowerCase();
                if (!text.includes(filters.keyword.toLowerCase())) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
* Updated manual subject number display
     */
    function updateProjectCount(count) {
        const badge = document.getElementById('projects-count-badge');
        if (badge) {
            badge.textContent = count;
        }
        updateProjectHomeDashboard(count);
    }

    function setElementText(id, value) {
        const node = document.getElementById(id);
        if (node) {
            node.textContent = translateText(value);
        }
    }

    function getDepartmentNameById(departmentId) {
        const target = String(departmentId || '');
        if (!target) {
            return '';
        }
        const department = allDepartments.find((item) => String(item.id) === target);
        return department ? String(department.name || '') : '';
    }

    function buildFilterSummaryText() {
        const parts = [];
        const departmentName = getDepartmentNameById(filters.department);

        if (departmentName) {
            parts.push(`組織: ${departmentName}`);
        }
        if (filters.task) {
            parts.push(`作業内容: ${filters.task}`);
        }
        if (filters.title) {
            parts.push(`タイトル: ${filters.title}`);
        }
        if (filters.keyword) {
            parts.push(`全文検索: ${filters.keyword}`);
        }
        if (filters.tags) {
            parts.push(`タグ: ${filters.tags}`);
        }
        if (filters.templateOnly === '1') {
            parts.push('テンプレートのみ');
        } else if (filters.templateOnly === '0') {
            parts.push('通常マニュアルのみ');
        }

        if (!parts.length) {
            return 'すべてのマニュアルを表示しています';
        }

        return parts.join(' / ');
    }

    function buildPlanSummaryText() {
        if (!plans.length) {
            return '計画はまだありません';
        }

        const inProgress = plans.filter((plan) => String(plan.status) === 'in_progress').length;
        const blocked = plans.filter((plan) => String(plan.status) === 'blocked').length;
        const planned = plans.filter((plan) => String(plan.status) === 'planned').length;
        const fragments = [`合計 ${plans.length} 件`];

        if (inProgress) {
            fragments.push(`進行中 ${inProgress}`);
        }
        if (blocked) {
            fragments.push(`保留 ${blocked}`);
        } else if (planned) {
            fragments.push(`予定 ${planned}`);
        }

        return fragments.join(' / ');
    }

    function buildPlanStatNote() {
        if (!plans.length) {
            return '登録後にここへ反映されます';
        }

        const done = plans.filter((plan) => String(plan.status) === 'done').length;
        const inProgress = plans.filter((plan) => String(plan.status) === 'in_progress').length;

        if (done && inProgress) {
            return `進行中 ${inProgress} / 完了 ${done}`;
        }
        if (inProgress) {
            return `進行中 ${inProgress}`;
        }
        if (done) {
            return `完了 ${done}`;
        }
        return '進行中を含む';
    }

    function updateProjectHomeDashboard(filteredCount = null) {
        const totalProjects = allProjects.length;
        const visibleCount = typeof filteredCount === 'number' ? filteredCount : filterProjects().length;
        const publishedCount = allProjects.filter((project) => String(project.status) === 'published').length;
        const draftCount = allProjects.filter((project) => String(project.status) === 'draft').length;
        const templateCount = allProjects.filter((project) => Number(project.is_template || 0) === 1).length;
        const learningAttention = Number(learningAlertSummary.dueSoon || 0) + Number(learningAlertSummary.overdue || 0);
        const totalAttention = learningAttention + Number(approvalQueueCount || 0);
        const filterSummary = buildFilterSummaryText();

        setElementText('home-stat-total', String(totalProjects));
        setElementText('home-stat-published', String(publishedCount));
        setElementText('home-stat-draft', String(draftCount));
        setElementText('home-stat-template', String(templateCount));
        setElementText('home-stat-plans', String(plans.length));
        setElementText('home-stat-attention', String(totalAttention));
        setElementText('home-stat-plans-note', buildPlanStatNote());
        setElementText('home-stat-attention-note', `${translateText("学習対応")} ${learningAttention} / ${translateText("承認待ち")} ${approvalQueueCount}`);
        setElementText('filter-summary-text', filterSummary);
        setElementText('projects-filter-summary', filterSummary);
        setElementText('plan-summary-text', buildPlanSummaryText());

        if (visibleCount !== totalProjects) {
            setElementText('home-stat-total-note', `絞り込み ${visibleCount} 件`);
        } else if (totalProjects === 0) {
            setElementText('home-stat-total-note', '未登録');
        } else {
            setElementText('home-stat-total-note', '登録済み');
        }
    }

    function getPlanStatusMeta(status) {
        switch (String(status || 'planned')) {
            case 'in_progress':
                return { label: '進行中', className: 'text-bg-primary' };
            case 'blocked':
                return { label: '保留', className: 'text-bg-danger' };
            case 'done':
                return { label: '完了', className: 'text-bg-success' };
            default:
                return { label: '予定', className: 'text-bg-secondary' };
        }
    }

    function getPlanPriorityMeta(priority) {
        switch (String(priority || 'medium')) {
            case 'high':
                return { label: 'priority high', className: 'plan-pill plan-pill-high' };
            case 'low':
                return { label: 'priority low', className: 'plan-pill plan-pill-low' };
            default:
                return { label: 'priority medium', className: 'plan-pill plan-pill-medium' };
        }
    }

    function renderProjectPreview(project) {
        const mediaPath = project.preview_media_path ? escapeHtml(project.preview_media_path) : '';
        const mediaType = (project.preview_media_type || '').toLowerCase();

        if (mediaPath && mediaType === 'image') {
            return `
                <img src="${mediaPath}" alt="${escapeHtml(project.title)} thumbnail" class="project-preview-image" loading="lazy">
                <span class="project-preview-chip">IMAGE</span>
            `;
        }

        if (mediaPath && mediaType === 'video') {
            return `
                <video class="project-preview-video" muted playsinline preload="none" data-src="${mediaPath}"></video>
                <span class="project-preview-chip">VIDEO</span>
            `;
        }

        return `
            <div class="project-preview-fallback d-flex align-items-center justify-content-center">
                <i class="fas fa-film fa-3x text-muted"></i>
            </div>
            <span class="project-preview-chip">NO MEDIA</span>
        `;
    }

    function setupProjectPreview(card) {
        const video = card.querySelector('.project-preview-video');
        if (!video) {
            return;
        }

        const ensureVideoSource = () => {
            if (video.dataset.loaded === '1') {
                return;
            }
            const source = String(video.dataset.src || '').trim();
            if (!source) {
                return;
            }
            video.src = source;
            video.dataset.loaded = '1';
            if (typeof video.load === 'function') {
                video.load();
            }
        };

        const freezePreview = () => {
            try {
                if (Number.isFinite(video.duration) && video.duration > 0) {
                    const target = Math.min(1, Math.max(video.duration * 0.2, 0.15));
                    video.currentTime = target;
                }
            } catch (error) {
// Ignored when metadata is undefined
            }
            video.pause();
        };

        video.addEventListener('loadedmetadata', freezePreview, { once: true });
        video.addEventListener('seeked', () => video.pause());
        if (video.readyState >= 1) {
            freezePreview();
        }

        card.addEventListener('mouseenter', () => {
            ensureVideoSource();
            video.play().catch(() => { });
        });
        card.addEventListener('mouseleave', () => {
            freezePreview();
        });
    }

    /**
* Display manual list on screen
     */
    function displayProjects() {
        const projectsList = document.getElementById('projects-list');
        const noProjectsMessage = document.getElementById('no-projects-message');
        const isAdmin = !!(typeof Auth !== 'undefined' && typeof Auth.isAdmin === 'function' && Auth.isAdmin());

// filtering
        const filteredProjects = filterProjects();

// Update of subject number display
        updateProjectCount(filteredProjects.length);

// Clear list
        projectsList.innerHTML = '';

// If manual is 0subject
        if (filteredProjects.length === 0) {
            projectsList.style.display = 'none';
            noProjectsMessage.style.display = 'block';
            return;
        }

// If there is a manual
        projectsList.style.display = 'flex';
        noProjectsMessage.style.display = 'none';

// display manual
        filteredProjects.forEach(project => {
            const card = document.createElement('div');
            card.className = 'col-sm-6 col-xxl-4';
            card.innerHTML = `
                <div class="card project-card h-100">
                    <div class="card-img-top project-media-cover">
                        ${renderProjectPreview(project)}
                        <div class="project-preview-overlay"></div>
                    </div>
                    <div class="card-body">
                        <div class="project-card-header">
                            <div class="project-card-heading">
                                <span class="project-card-kicker">${project.department_name ? escapeHtml(project.department_name) : escapeHtml(translateText('Not set'))}</span>
                                <h5 class="card-title">${escapeHtml(project.title)}</h5>
                            </div>
                            <span class="badge ${getStatusBadgeClass(project.status)} project-status-badge">${getStatusLabel(project.status)}</span>
                        </div>
                        ${renderProjectMetaBadges(project)}
                        <p class="card-text project-description">${project.description ? escapeHtml(project.description) : 'No description.'}</p>
                        <div class="project-card-meta-row">
                            <span class="project-card-meta"><i class="fas fa-user"></i> ${escapeHtml(project.creator_name)}</span>
                            ${renderApprovalBadge(project)}
                        </div>
                    </div>
                    <div class="card-footer project-card-actions">
                        <a href="view.html?id=${project.id}" class="btn btn-info btn-sm action-icon-btn" aria-label="View" title="View" data-bs-toggle="tooltip" data-bs-placement="top">
                            <i class="fas fa-eye"></i><span class="visually-hidden">View</span>
                        </a>
                        <button class="btn btn-outline-secondary btn-sm action-icon-btn add-media-project" data-id="${project.id}" aria-label="Add media" title="Add media" data-bs-toggle="tooltip" data-bs-placement="top">
                            <i class="fas fa-plus"></i><span class="visually-hidden">Add media</span>
                        </button>
                        <button class="btn btn-primary btn-sm action-icon-btn edit-project" data-id="${project.id}" aria-label="Edit" title="Edit" data-bs-toggle="tooltip" data-bs-placement="top">
                            <i class="fas fa-edit"></i><span class="visually-hidden">Edit</span>
                        </button>
                        ${isAdmin ? `
                        <button class="btn btn-danger btn-sm action-icon-btn delete-project-inline" data-id="${project.id}" data-title="${escapeHtml(project.title)}" aria-label="Delete" title="Delete" data-bs-toggle="tooltip" data-bs-placement="top">
                            <i class="fas fa-trash"></i><span class="visually-hidden">Delete</span>
                        </button>` : ''}
                    </div>
                </div>
            `;

            projectsList.appendChild(card);
            setupProjectPreview(card);

// Add event listener to Edit button
            card.querySelector('.edit-project').addEventListener('click', () => {
                openProjectEditor(project.id);
            });

            const addMediaBtn = card.querySelector('.add-media-project');
            if (addMediaBtn) {
                addMediaBtn.addEventListener('click', () => {
                    openProjectEditor(project.id, { focusMedia: true });
                });
            }

            if (isAdmin) {
                const delBtn = card.querySelector('.delete-project-inline');
                if (delBtn) {
                    delBtn.addEventListener('click', async () => {
                        await deleteProjectById(project.id, project.title);
                    });
                }
            }
        });

        refreshProjectActionTooltips(projectsList);
    }

    function refreshProjectActionTooltips(scope = document) {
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

    /**
* Get badge class according to manualStatus
     */
    function getStatusBadgeClass(status) {
        switch (status) {
            case 'published':
                return 'bg-success';
            case 'draft':
                return 'bg-warning text-dark';
            case 'archived':
                return 'bg-secondary';
            default:
                return 'bg-light text-dark';
        }
    }

    /**
* Get label of manualStatus
     */
    function getStatusLabel(status) {
        switch (status) {
            case 'published':
                return 'public';
            case 'draft':
                return 'draft';
            case 'archived':
                return 'archive';
            default:
                return status;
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

    function formatProjectVisibility(project) {
        const baseLabel = getVisibilityLabel(project?.visibility);
        if (String(project?.visibility || '') === 'selected_users') {
            const count = Number(project?.access_user_count || 0);
            return count > 0 ? `${baseLabel} ${count} users` : baseLabel;
        }
        if (String(project?.visibility || '') === 'selected_departments') {
            const count = Number(project?.access_department_count || 0);
            return count > 0 ? `${baseLabel} ${count} departments` : baseLabel;
        }
        return baseLabel;
    }

    function getApprovalStatusMeta(project) {
        const required = Number(project.approval_required || 0) === 1;
        if (!required) {
            return { label: 'No approval required', className: 'bg-light text-dark' };
        }
        switch (project.approval_status) {
            case 'approved':
                return { label: 'approved', className: 'bg-success' };
            case 'pending':
                return { label: 'Waiting for approval', className: 'bg-warning text-dark' };
            case 'rejected':
                return { label: 'remand', className: 'bg-danger' };
            case 'draft':
                return { label: 'Not yet applied', className: 'bg-secondary' };
            default:
                return { label: 'No approval required', className: 'bg-light text-dark' };
        }
    }

    function renderApprovalBadge(project) {
        const meta = getApprovalStatusMeta(project || {});
        return `<span class="badge ${meta.className}">${escapeHtml(meta.label)}</span>`;
    }

    function splitTags(rawTags) {
        if (!rawTags) {
            return [];
        }
        return String(rawTags)
            .split(/[,\n、]+/)
            .map((tag) => tag.trim())
            .filter((tag) => tag.length > 0);
    }

    function renderProjectMetaBadges(project) {
        const tags = splitTags(project.tags);
        const badges = [];

        if (project.task_name) {
            badges.push(`<span class="meta-chip chip-task"><i class="fas fa-screwdriver-wrench"></i> Task type: ${escapeHtml(project.task_name)}</span>`);
        }
        badges.push(`<span class="meta-chip chip-template"><i class="fas fa-shield-halved"></i> ${escapeHtml(formatProjectVisibility(project))}</span>`);
        tags.slice(0, 5).forEach((tag) => {
            badges.push(`<span class="meta-chip chip-tag"><i class="fas fa-hashtag"></i> ${escapeHtml(tag)}</span>`);
        });
        if (Number(project.is_template || 0) === 1) {
            const category = project.template_category ? escapeHtml(project.template_category) : 'No classification';
            badges.push(`<span class="meta-chip chip-template"><i class="fas fa-layer-group"></i> Template category: ${category}</span>`);
        } else if (project.template_category) {
            badges.push(`<span class="meta-chip chip-template"><i class="fas fa-layer-group"></i> Reference category: ${escapeHtml(project.template_category)}</span>`);
        }

        if (!badges.length) {
            return '';
        }
        return `<div class="project-meta-badges">${badges.join('')}</div>`;
    }

    /**
* filter article subject update
     */
    function updateFilters() {
        filters.department = document.getElementById('filter-department').value;
        filters.task = document.getElementById('filter-task').value.trim();
        filters.title = document.getElementById('filter-title').value.trim();
        filters.keyword = document.getElementById('filter-keyword').value.trim();
        filters.tags = document.getElementById('filter-tags').value.trim();
        filters.templateOnly = document.getElementById('filter-template-only').value;

// update manualdisplay
        displayProjects();
        renderProjectDepartmentTree();
    }

    /**
*Clear filter
     */
    function clearFilters() {
// Reset filter input
        document.getElementById('filter-department').value = '';
        document.getElementById('filter-task').value = '';
        document.getElementById('filter-title').value = '';
        document.getElementById('filter-keyword').value = '';
        document.getElementById('filter-tags').value = '';
        document.getElementById('filter-template-only').value = '';

// Reset filter subject
        filters = {
            department: "",
            task: "",
            title: "",
            keyword: "",
            tags: "",
            templateOnly: ""
        };

// update manualdisplay
        displayProjects();
        renderProjectDepartmentTree();
    }

    /**
*Open manual editor
    */
    async function openProjectEditor(projectId = null, options = {}) {
        const fullscreenMode = !!(options && options.fullscreen);

        try {
            await Promise.all([
                loadDepartmentsForProject(),
                loadAssignableUsersForProject()
            ]);
        } catch (error) {
            if (isAuthError(error)) {
                Auth.logout();
                return false;
            }
            console.error('manual preparation Error:', error);
            alert('Failed to prepare the editor screen: ' + error.message);
            await returnToProjectList();
            return false;
        }

// Shared card is not displayed in initial status
        document.getElementById('share-options-card').style.display = 'none';
        const learningCard = document.getElementById('learning-assignment-card');
        if (learningCard) {
            learningCard.style.display = 'none';
        }

        if (projectId) {
// Edit existing manual
            try {
                const project = await fetchProjectForLanguage(projectId);
                currentProjectId = projectId;
                currentProject = project;
                showProjectEditorShell(fullscreenMode);
                setProjectEditorSurfaceState(true);
                populateProjectCurrentLanguageOptions(project);
                displayProjectData(project);
                await refreshApprovalPanel(project);

// display editor
                setProjectDeleteActionVisibility(Auth.isAdmin());
                if (learningCard && Auth.isAdmin()) {
                    learningCard.style.display = 'block';
                    await initLearningAssignmentPanel(project);
                }

// Confirm and display shared status
                await checkShareStatus();

// Editor initialization
                Editor.init(project);
                if (options && options.focusMedia) {
                    setTimeout(() => {
                        focusMediaUploadArea();
                    }, 100);
                }
                return true;
            } catch (error) {
                if (isAuthError(error)) {
                    Auth.logout();
                    return false;
                }
                if (isMissingProjectError(error)) {
                    await returnToProjectList('The specified manual was not found, so it has been returned to the list.');
                    return false;
                }
                console.error('manual loading Error:', error);
                await returnToProjectList();
                alert('Failed to load the manual: ' + error.message);
                return false;
            }
        } else {
// Create new manual
            showProjectEditorShell(fullscreenMode);
            currentProjectId = null;
            currentProject = null;
            document.getElementById('project-editor-title').textContent = getProjectEditorHeading();
            document.getElementById('project-form').reset();
            setProjectDetailedDescriptionContent('');
            setProjectEditorSurfaceState(false);
            document.getElementById('project-task').innerHTML = `<option value="">${escapeHtml(translateText('Please select'))}</option>`;
            document.getElementById('project-visibility').value = 'department';
            populateProjectDefaultLanguageOptions(getCurrentContentLanguage(), false);
            populateProjectCurrentLanguageOptions(null);
            updateProjectLanguageMeta(null);
            const defaultLanguageSelect = document.getElementById('project-default-language');
            if (defaultLanguageSelect) {
                defaultLanguageSelect.disabled = false;
            }
            const currentLanguageSelect = document.getElementById('project-current-language');
            if (currentLanguageSelect) {
                currentLanguageSelect.disabled = false;
            }
            populateProjectAccessUserOptions([]);
            populateProjectAccessDepartmentOptions([]);
            syncProjectAccessUserFieldVisibility();
            const approvalCheckbox = document.getElementById('project-approval-required');
            if (approvalCheckbox) {
                approvalCheckbox.checked = !!companyApprovalDefaultRequired;
            }
            updateApprovalPanelForUnsaved();

// Non-display editor
            setProjectDeleteActionVisibility(false);
            if (learningCard) {
                learningCard.style.display = 'none';
            }
            return true;
        }
    }

    /**
* display manual data on form
     */
    function displayProjectData(project) {
        document.getElementById('project-editor-title').textContent = getProjectEditorHeading(project.title);
        document.getElementById('project-title').value = project.title;
        document.getElementById('project-description').value = project.description || '';
        setProjectDetailedDescriptionContent(project.detailed_description || '');
        populateProjectDefaultLanguageOptions(project.default_language || 'ja', true);
        populateProjectCurrentLanguageOptions(project);
        updateProjectLanguageMeta(project);
        document.getElementById('project-tags').value = project.tags || '';
        document.getElementById('project-is-template').checked = Number(project.is_template || 0) === 1;
        document.getElementById('project-template-category').value = project.template_category || '';

        document.getElementById('project-visibility').value = project.visibility || 'department';
        populateProjectAccessUserOptions(Array.isArray(project.access_user_ids) ? project.access_user_ids : []);
        populateProjectAccessDepartmentOptions(Array.isArray(project.access_department_ids) ? project.access_department_ids : []);
        syncProjectAccessUserFieldVisibility();
        document.getElementById('project-status').value = project.status;
        const approvalRequired = Number(project.approval_required || 0) === 1;
        const approvalCheckbox = document.getElementById('project-approval-required');
        if (approvalCheckbox) {
            approvalCheckbox.checked = approvalRequired;
        }
        updateProjectEditorModeBadge(project);

// Select Department and Task type
        if (project.department_id) {
            document.getElementById('project-department').value = project.department_id;
            loadTasksForProject(project.department_id, project.task_type_id);
        } else {
            document.getElementById('project-task').innerHTML = `<option value="">${escapeHtml(translateText('Please select'))}</option>`;
        }
    }

    /**
* close manual editor
     */
    function closeProjectEditor(shouldReload = true) {
        setProjectDeleteActionVisibility(false);
        if (typeof window.setFullscreenEditorMode === 'function') {
            window.setFullscreenEditorMode(false);
        }
        if (typeof window.clearEditorRouteState === 'function') {
            window.clearEditorRouteState();
        }
        setEditorWorkspaceMode(false);
        if (typeof window.setProjectListWideMode === 'function') {
            window.setProjectListWideMode(true);
        }
        document.getElementById('project-editor-container').style.display = 'none';
        document.getElementById('projects-container').style.display = 'block';
        const notifications = document.getElementById('notifications-container');
        if (notifications) {
            notifications.style.display = 'none';
        }
        currentProject = null;
        if (shouldReload) {
            loadProjects();
        }
    }

    function focusMediaUploadArea() {
        const card = document.getElementById('media-upload-card');
        if (!card) {
            return;
        }
        card.scrollIntoView({ behavior: 'smooth', block: 'start' });
        card.classList.add('border', 'border-primary');
        setTimeout(() => {
            card.classList.remove('border', 'border-primary');
        }, 1500);
    }

    /**
* Load Department list for manual
     */
    async function loadDepartmentsForProject() {
        try {
            const departments = await API.call('departments');
            allDepartments = Array.isArray(departments) ? departments : [];
            const select = document.getElementById('project-department');
            select.innerHTML = `<option value="">${escapeHtml(translateText('Please select'))}</option>`;

            allDepartments.forEach(dept => {
                const option = document.createElement('option');
                option.value = dept.id;
                option.textContent = dept.name;
                select.appendChild(option);
            });

            populateProjectAccessDepartmentOptions(getSelectedProjectAccessDepartmentIds());
        } catch (error) {
            if (isAuthError(error)) {
                throw error;
            }
            console.error('Department loading error:', error);
            throw error;
        }
    }

    async function loadAssignableUsersForProject(selectedIds = []) {
        try {
            assignableUsers = await API.call('users', 'GET', { scope: 'assignable' });
        } catch (error) {
            assignableUsers = [];
        }

        populateProjectAccessUserOptions(selectedIds);
    }

    function populateProjectAccessUserOptions(selectedIds = []) {
        const select = document.getElementById('project-access-users');
        if (!select) {
            return;
        }

        const selectedSet = new Set((selectedIds || []).map((id) => String(id)));
        select.innerHTML = '';

        if (!Array.isArray(assignableUsers) || !assignableUsers.length) {
            const option = document.createElement('option');
            option.value = '';
            option.textContent = translateText('There are no users to select');
            option.disabled = true;
            select.appendChild(option);
            return;
        }

        assignableUsers.forEach((user) => {
            const option = document.createElement('option');
            option.value = String(user.id);
            option.textContent = `${user.full_name || user.username} (${user.department_name || translateText('Not set')})`;
            option.selected = selectedSet.has(String(user.id));
            select.appendChild(option);
        });
    }

    function getSelectedProjectAccessUserIds() {
        const select = document.getElementById('project-access-users');
        if (!select) {
            return [];
        }
        return Array.from(select.selectedOptions || [])
            .map((option) => Number(option.value || 0))
            .filter((value) => value > 0);
    }

    function populateProjectAccessDepartmentOptions(selectedIds = []) {
        const select = document.getElementById('project-access-departments');
        if (!select) {
            return;
        }

        const selectedSet = new Set((selectedIds || []).map((id) => String(id)));
        select.innerHTML = '';

        if (!Array.isArray(allDepartments) || !allDepartments.length) {
            const option = document.createElement('option');
            option.value = '';
            option.textContent = translateText('No departments are available for selection');
            option.disabled = true;
            select.appendChild(option);
            return;
        }

        allDepartments.forEach((department) => {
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

    function getSelectedProjectAccessDepartmentIds() {
        const select = document.getElementById('project-access-departments');
        if (!select) {
            return [];
        }
        return Array.from(select.selectedOptions || [])
            .map((option) => Number(option.value || 0))
            .filter((value) => value > 0);
    }

    function syncProjectAccessUserFieldVisibility() {
        const userGroup = document.getElementById('project-access-users-group');
        const userSelect = document.getElementById('project-access-users');
        const departmentGroup = document.getElementById('project-access-departments-group');
        const departmentSelect = document.getElementById('project-access-departments');
        const visibility = document.getElementById('project-visibility')?.value || 'department';
        const showUsers = visibility === 'selected_users';
        const showDepartments = visibility === 'selected_departments';

        if (userGroup) {
            userGroup.style.display = showUsers ? 'block' : 'none';
        }
        if (userSelect) {
            userSelect.disabled = !showUsers;
        }
        if (departmentGroup) {
            departmentGroup.style.display = showDepartments ? 'block' : 'none';
        }
        if (departmentSelect) {
            departmentSelect.disabled = !showDepartments;
        }
        window.AppMultiPicker?.refresh(departmentSelect);
    }

    async function loadLearningAlerts() {
        const container = document.getElementById('learning-alerts-container');
        if (!container) {
            return;
        }
        if (!Auth.getCurrentUser()) {
            learningAlertSummary = { dueSoon: 0, overdue: 0 };
            container.style.display = 'none';
            container.innerHTML = '';
            updateProjectHomeDashboard();
            return;
        }

        try {
            const result = await API.call('learning/alerts');
            const dueSoon = Array.isArray(result.due_soon) ? result.due_soon : [];
            const overdue = Array.isArray(result.overdue) ? result.overdue : [];
            const hasAlerts = dueSoon.length > 0 || overdue.length > 0;
            learningAlertSummary = {
                dueSoon: dueSoon.length,
                overdue: overdue.length
            };
            updateProjectHomeDashboard();

            if (!hasAlerts) {
                container.style.display = 'none';
                container.innerHTML = '';
                return;
            }

            const renderItems = (items, badgeClass) => items.map((item) => `
                <li class="list-group-item d-flex justify-content-between align-items-center">
                    <a href="view.html?id=${Number(item.project_id || 0)}" target="_blank" rel="noopener noreferrer">${escapeHtml(item.project_title || '')}</a>
                    <span class="badge ${badgeClass}">${escapeHtml(item.due_date || '')}</span>
                </li>
            `).join('');

            container.innerHTML = `
                <div class="home-signal-card signal-learning">
                    <div class="home-signal-head">
                        <div>
                            <div class="home-signal-kicker">Learning Alert</div>
                            <div class="home-signal-title"><i class="fas fa-bell text-warning"></i> Learning alerts</div>
                        </div>
                        <button class="btn btn-sm btn-outline-secondary" id="btn-refresh-learning-alerts">
                            <i class="fas fa-rotate"></i> update
                        </button>
                    </div>
                    <div class="home-signal-body">
                        <p class="home-signal-copy">You can review due-soon and overdue learning items together here.</p>
                        ${overdue.length ? `
                            <div class="home-signal-section-title text-danger">Overdue (${overdue.length})</div>
                            <ul class="list-group mb-3">${renderItems(overdue, 'bg-danger')}</ul>
                        ` : ''}
                        ${dueSoon.length ? `
                            <div class="home-signal-section-title text-warning">Due soon (${dueSoon.length})</div>
                            <ul class="list-group">${renderItems(dueSoon, 'bg-warning text-dark')}</ul>
                        ` : ''}
                    </div>
                </div>
            `;
            container.style.display = 'block';

            const refresh = document.getElementById('btn-refresh-learning-alerts');
            if (refresh) {
                refresh.addEventListener('click', () => {
                    loadLearningAlerts();
                });
            }
        } catch (error) {
            learningAlertSummary = { dueSoon: 0, overdue: 0 };
            updateProjectHomeDashboard();
            console.warn('learning alerts load failed', error);
        }
    }

    async function loadApprovalQueue() {
        const container = document.getElementById('approval-queue-container');
        if (!container) {
            return;
        }
        if (!Auth.getCurrentUser()) {
            approvalQueueCount = 0;
            container.style.display = 'none';
            container.innerHTML = '';
            updateProjectHomeDashboard();
            return;
        }

        try {
            const queue = await API.call('approvals', 'GET', { status: 'pending' });
            const rows = Array.isArray(queue) ? queue : [];
            approvalQueueCount = rows.length;
            updateProjectHomeDashboard();
            if (!rows.length) {
                container.style.display = 'none';
                container.innerHTML = '';
                return;
            }

            container.innerHTML = `
                <div class="home-signal-card signal-approval">
                    <div class="home-signal-head">
                        <div>
                            <div class="home-signal-kicker">Approval Queue</div>
                            <div class="home-signal-title"><i class="fas fa-user-check text-warning"></i> Waiting for approval (${rows.length})</div>
                        </div>
                        <button class="btn btn-sm btn-outline-secondary" id="btn-refresh-approval-queue">
                            <i class="fas fa-rotate"></i> update
                        </button>
                    </div>
                    <div class="home-signal-body">
                        <p class="home-signal-copy">Open stalled approval items directly from here.</p>
                        <div class="list-group list-group-flush">
                            ${rows.slice(0, 8).map((row) => `
                                <button class="list-group-item list-group-item-action text-start approval-queue-item" data-id="${Number(row.id || 0)}">
                                    <div class="fw-bold">${escapeHtml(row.title || '')}</div>
                                    <div class="small text-muted">
                                        ${escapeHtml(row.department_name || translateText('Not set'))} / ${escapeHtml(translateText('Requester'))}: ${escapeHtml(row.requested_by_name || row.creator_name || '-')}
                                        ${row.route_name ? ` / Route: ${escapeHtml(row.route_name)}` : ''}
                                    </div>
                                    <div class="small text-muted">
                                        ${row.current_step ? `Current step ${Number(row.current_step)}: ${escapeHtml(row.current_step_name || '-')}` : ''}
                                        ${row.approver_type === 'user' && row.approver_user_name ? ` / Assignee: ${escapeHtml(row.approver_user_name)}` : ''}
                                    </div>
                                </button>
                            `).join('')}
                        </div>
                    </div>
                </div>
            `;
            container.style.display = 'block';

            const refresh = document.getElementById('btn-refresh-approval-queue');
            if (refresh) {
                refresh.addEventListener('click', () => loadApprovalQueue());
            }
            container.querySelectorAll('.approval-queue-item').forEach((item) => {
                item.addEventListener('click', () => {
                    const id = Number(item.dataset.id || 0);
                    if (id > 0) {
                        openProjectEditor(id);
                    }
                });
            });
        } catch (error) {
            approvalQueueCount = 0;
            updateProjectHomeDashboard();
            console.warn('approval queue load failed', error);
        }
    }

    function updateApprovalPanelForUnsaved() {
        const card = document.getElementById('approval-workflow-card');
        const checkbox = document.getElementById('project-approval-required');
        const badge = document.getElementById('approval-status-badge');
        const meta = document.getElementById('approval-meta-text');
        const history = document.getElementById('approval-history-list');
        const submitBtn = document.getElementById('btn-submit-approval');
        const adminActions = document.getElementById('approval-admin-actions');

        if (!card || !checkbox || !badge || !meta || !history || !submitBtn) {
            return;
        }

        if (!checkbox.checked) {
            card.style.display = 'none';
            return;
        }

        card.style.display = 'block';
        badge.className = 'badge bg-secondary';
        badge.textContent = translateText('Unsaved');
        meta.textContent = 'You can submit an approval request after manualSave.';
        history.textContent = 'No history.';
        submitBtn.disabled = true;
        if (adminActions) {
            adminActions.style.display = 'none';
        }
    }

    async function refreshApprovalPanel(project) {
        const card = document.getElementById('approval-workflow-card');
        const checkbox = document.getElementById('project-approval-required');
        const badge = document.getElementById('approval-status-badge');
        const meta = document.getElementById('approval-meta-text');
        const submitBtn = document.getElementById('btn-submit-approval');
        const adminActions = document.getElementById('approval-admin-actions');
        const approveBtn = document.getElementById('btn-approve-project');
        const rejectBtn = document.getElementById('btn-reject-project');

        if (!card || !checkbox || !badge || !meta || !submitBtn) {
            return;
        }

        if (!checkbox.checked) {
            card.style.display = 'none';
            return;
        }

        card.style.display = 'block';

        if (!project || !currentProjectId) {
            updateApprovalPanelForUnsaved();
            return;
        }

        const statusMeta = getApprovalStatusMeta(project);
        badge.className = `badge ${statusMeta.className}`;
        badge.textContent = statusMeta.label;

        const requestedAt = project.approval_requested_at ? `Requested: ${formatDate(project.approval_requested_at)}` : 'Requested: -';
        const reviewedAt = project.approval_reviewed_at ? `Reviewed: ${formatDate(project.approval_reviewed_at)}` : 'Reviewed: -';
        const routeName = project.department_approval_route_name ? `Route: ${project.department_approval_route_name}` : 'Route: Default (administrator approval)';
        const currentStep = project.approval_current_step_order
            ? `Current step ${Number(project.approval_current_step_order)}: ${project.approval_current_step_name || '-'}`
            : 'Current step: -';
        const comment = project.approval_comment ? `Comment: ${project.approval_comment}` : 'Comment: None';
        meta.textContent = `${routeName} / ${currentStep} / ${requestedAt} / ${reviewedAt} / ${comment}`;

        submitBtn.disabled = project.approval_status === 'pending';
        const canReview = Number(project.approval_can_review || 0) === 1;
        if (adminActions) {
            adminActions.style.display = canReview ? 'block' : 'none';
        }
        if (approveBtn) {
            approveBtn.disabled = !(canReview && project.approval_status === 'pending');
        }
        if (rejectBtn) {
            rejectBtn.disabled = !(canReview && project.approval_status === 'pending');
        }

        await loadApprovalHistory(currentProjectId);
    }

    async function loadApprovalHistory(projectId) {
        const container = document.getElementById('approval-history-list');
        if (!container || !projectId) {
            return;
        }

        try {
            const rows = await API.call(`approvals/${projectId}/history`);
            if (!Array.isArray(rows) || rows.length === 0) {
                container.textContent = 'No history.';
                return;
            }

            const grouped = new Map();
            rows.forEach((row) => {
                const key = String(row.request_id || '');
                if (!grouped.has(key)) {
                    grouped.set(key, {
                        request_id: row.request_id,
                        request_status: row.request_status,
                        request_comment: row.request_comment,
                        request_review_comment: row.request_review_comment,
                        request_created_at: row.request_created_at,
                        request_reviewed_at: row.request_reviewed_at,
                        requested_by_name: row.requested_by_name,
                        reviewed_by_name: row.reviewed_by_name,
                        steps: []
                    });
                }
                if (row.step_order !== null && row.step_order !== undefined) {
                    grouped.get(key).steps.push({
                        step_order: row.step_order,
                        step_name: row.step_name,
                        status: row.status,
                        approver_type: row.approver_type,
                        approver_user_name: row.approver_user_name,
                        reviewed_at: row.reviewed_at,
                        review_comment: row.review_comment,
                        step_reviewed_by_name: row.step_reviewed_by_name
                    });
                }
            });

            const requests = Array.from(grouped.values()).slice(0, 8);
            container.innerHTML = requests.map((req) => {
                const stepsHtml = req.steps.map((step) => {
                    const approverLabel = step.approver_type === 'user'
                        ? `${escapeHtml(translateText('User'))}: ${escapeHtml(step.approver_user_name || translateText('Not set'))}`
                        : 'administrator';
                    return `
                        <div class="ps-2 border-start mb-1">
                            <div><span class="badge bg-light text-dark border">${escapeHtml(step.status || '')}</span> Step${Number(step.step_order || 0)}: ${escapeHtml(step.step_name || '-')} (${approverLabel})</div>
                            <div class="text-muted">${escapeHtml(step.reviewed_at || '')}${step.step_reviewed_by_name ? ` / Handled by: ${escapeHtml(step.step_reviewed_by_name)}` : ''}</div>
                            ${step.review_comment ? `<div class="text-muted">${escapeHtml(step.review_comment)}</div>` : ''}
                        </div>
                    `;
                }).join('');

                return `
                    <div class="mb-2">
                        <div>
                            <span class="badge bg-secondary">${escapeHtml(req.request_status || '')}</span>
                            <span class="ms-1">${escapeHtml(req.request_created_at || '')} / Requested by: ${escapeHtml(req.requested_by_name || '-')}</span>
                        </div>
                        ${req.request_comment ? `<div class="text-muted">Request comment: ${escapeHtml(req.request_comment)}</div>` : ''}
                        ${stepsHtml}
                        ${req.request_review_comment ? `<div class="text-muted">Final comment: ${escapeHtml(req.request_review_comment)}</div>` : ''}
                    </div>
                `;
            }).join('');
        } catch (error) {
            container.textContent = 'Failed to retrieve history.';
        }
    }

    async function submitApprovalForCurrentProject() {
        if (!currentProjectId) {
            alert('Save the manual first.');
            return;
        }
        const checkbox = document.getElementById('project-approval-required');
        if (!checkbox || !checkbox.checked) {
            alert('The approval flow is disabled. Enable it and save the manual first.');
            return;
        }

        const comment = (document.getElementById('approval-request-comment')?.value || '').trim();
        try {
            await API.call(`approvals/${currentProjectId}/submit`, 'POST', { comment });
            showToast('Submit approval request has been made');
            const refreshed = await fetchProjectForLanguage(currentProjectId);
            currentProject = refreshed;
            await refreshApprovalPanel(refreshed);
            await loadProjects();
        } catch (error) {
            alert('Failed to submit the approval request: ' + error.message);
        }
    }

    async function reviewApprovalForCurrentProject(decision) {
        if (!currentProjectId) {
            return;
        }
        const comment = (document.getElementById('approval-review-comment')?.value || '').trim();
        const action = decision === 'approve' ? 'approve' : 'reject';
        try {
            await API.call(`approvals/${currentProjectId}/${action}`, 'POST', { comment });
            showToast(action === 'approve' ? 'Approved' : 'I remanded');
            const refreshed = await fetchProjectForLanguage(currentProjectId);
            currentProject = refreshed;
            displayProjectData(refreshed);
            await refreshApprovalPanel(refreshed);
            await loadProjects();
        } catch (error) {
            alert(`Failed to process the approval: ${error.message}`);
        }
    }

    async function initLearningAssignmentPanel(project) {
        if (!Auth.isAdmin()) {
            return;
        }

        const deptSelect = document.getElementById('learning-assign-department');
        const dueInput = document.getElementById('learning-due-date');
        const scoreInput = document.getElementById('learning-required-score');
        const remindInput = document.getElementById('learning-remind-every');
        const summary = document.getElementById('learning-project-summary');

        if (!deptSelect || !dueInput || !scoreInput || !remindInput || !summary) {
            return;
        }

        try {
            const departments = await API.call('departments');
            deptSelect.innerHTML = '<option value="">Assign to manual organization</option>';
            departments.forEach((dept) => {
                const option = document.createElement('option');
                option.value = dept.id;
                option.textContent = dept.name;
                if (project.department_id && String(project.department_id) === String(dept.id)) {
                    option.selected = true;
                }
                deptSelect.appendChild(option);
            });
        } catch (error) {
            console.warn('learning department load failed', error);
        }

        if (!dueInput.value) {
            const d = new Date();
            d.setDate(d.getDate() + 14);
            dueInput.value = d.toISOString().slice(0, 10);
        }
        if (!remindInput.value) {
            remindInput.value = '3';
        }
        scoreInput.value = scoreInput.value || '';

        await loadLearningProjectSummary(project.id);
    }

    async function loadLearningProjectSummary(projectId) {
        const summary = document.getElementById('learning-project-summary');
        if (!summary || !Auth.isAdmin()) {
            return;
        }

        try {
            const result = await API.call(`learning/${projectId}/summary`);
            const s = result.summary || {};
            const members = Array.isArray(result.members) ? result.members : [];
            summary.innerHTML = `
                <div class="fw-bold mb-1">Learning status</div>
                <div class="mb-2">
                    Total: ${Number(s.total_count || 0)} / Done: ${Number(s.completed_count || 0)} / Overdue: ${Number(s.overdue_count || 0)} / Pending: ${Number(s.pending_count || 0)}
                </div>
                <div class="small">
                    ${members.slice(0, 8).map((m) => `${escapeHtml(m.username)} (${escapeHtml(m.status)})`).join(' / ')}
                    ${members.length > 8 ? ' ...' : ''}
                </div>
            `;
        } catch (error) {
            summary.textContent = 'Failed to obtain course summary.';
        }
    }

    async function assignLearningForCurrentProject() {
        if (!Auth.isAdmin()) {
            alert('Only administrators can assign learning tasks.');
            return;
        }
        if (!currentProjectId) {
            alert('Save the manual first.');
            return;
        }

        const dueDate = document.getElementById('learning-due-date')?.value || '';
        const departmentId = document.getElementById('learning-assign-department')?.value || '';
        const requiredScore = document.getElementById('learning-required-score')?.value || '';
        const remindEvery = document.getElementById('learning-remind-every')?.value || '3';
        const fallbackDepartment = document.getElementById('project-department')?.value || '';
        const targetDepartment = departmentId || fallbackDepartment;

        if (!dueDate) {
            alert('Enter the learning due date.');
            return;
        }
        if (!targetDepartment) {
            alert('Select the target department for the assignment.');
            return;
        }

        try {
            const result = await API.call('learning/assign', 'POST', {
                project_id: currentProjectId,
                department_id: targetDepartment,
                due_date: dueDate,
                required_score: requiredScore === '' ? null : Number(requiredScore),
                remind_every_days: Number(remindEvery || 3)
            });
            showToast(`Saved the learning assignment (${Number(result.assigned_user_count || 0)} users)`);
            await loadLearningProjectSummary(currentProjectId);
            await loadLearningAlerts();
        } catch (error) {
            alert('Failed to assign the learning task: ' + error.message);
        }
    }

    /**
* Load the Task type list corresponding to Department
     */
    async function loadTasksForProject(departmentId, selectedTaskId = null) {
        const select = document.getElementById('project-task');
        if (!select) {
            return;
        }

        const normalizedDepartmentId = String(departmentId || '');
        const requestToken = ++projectTaskRequestToken;
        if (!departmentId) {
            select.innerHTML = `<option value="">${escapeHtml(translateText('Please select'))}</option>`;
            return;
        }

        try {
            const tasks = await API.call(`departments/${departmentId}/tasks`);
            if (requestToken !== projectTaskRequestToken) {
                return;
            }

            select.innerHTML = `<option value="">${escapeHtml(translateText('Please select'))}</option>`;

            tasks.forEach(task => {
                if (String(task.department_id || '') !== normalizedDepartmentId) {
                    return;
                }
                const option = document.createElement('option');
                option.value = task.id;
                option.textContent = task.name;
                if (selectedTaskId && task.id == selectedTaskId) {
                    option.selected = true;
                }
                select.appendChild(option);
            });
        } catch (error) {
            if (requestToken !== projectTaskRequestToken) {
                return;
            }
            console.error('Task type loading error:', error);
            alert('Failed to load the task type list: ' + error.message);
        }
    }

    /**
*Save manual
     */
    function buildProjectPayloadFromForm() {
        const formData = {
            title: document.getElementById('project-title').value,
            description: document.getElementById('project-description').value,
            department_id: document.getElementById('project-department').value || null,
            task_type_id: document.getElementById('project-task').value || null,
            default_language: document.getElementById('project-default-language')?.value || getCurrentContentLanguage(),
            content_language_code: getCurrentContentLanguage(),
            visibility: document.getElementById('project-visibility').value || 'department',
            access_user_ids: getSelectedProjectAccessUserIds(),
            access_department_ids: getSelectedProjectAccessDepartmentIds(),
            status: document.getElementById('project-status').value,
            tags: document.getElementById('project-tags').value || '',
            is_template: document.getElementById('project-is-template').checked ? 1 : 0,
            template_category: document.getElementById('project-template-category').value || null,
            approval_required: document.getElementById('project-approval-required')?.checked ? 1 : 0
        };

        formData.detailed_description = document.getElementById('project-detailed-description')?.value || '';
        return formData;
    }

    async function saveProject() {
        syncProjectDetailStorage();

// Get form data
        const formData = buildProjectPayloadFromForm();

// validation
        if (!formData.title) {
            alert('Enter a title.');
            return;
        }

        if (!currentProjectId && formData.default_language !== formData.content_language_code) {
            alert('For new items, keep the default language the same as the current display language. Add other languages after creation by switching languages.');
            return;
        }

        if (formData.visibility === 'department' && !formData.department_id) {
            alert('Select a department when using department-only visibility.');
            return;
        }

        if (formData.visibility === 'selected_users' && formData.access_user_ids.length === 0) {
            alert('Select allowed users when using specific-user visibility.');
            return;
        }

        if (formData.visibility === 'selected_departments' && formData.access_department_ids.length === 0) {
            alert('Select allowed departments when using specific-department visibility.');
            return;
        }

        if (Number(formData.approval_required || 0) === 1 && formData.status === 'published' && !Auth.isAdmin()) {
            formData.status = 'draft';
            document.getElementById('project-status').value = 'draft';
            showToast('Since Approval flow is enabled, I switched to draft when saving. Please submit approval request after saving.');
        }

        try {
            let response;

            if (currentProjectId) {
// Existing manualupdate
                response = await API.call(`projects/${currentProjectId}`, 'PUT', formData);
                showToast('The manual has been updated');
            } else {
// Create new manual
                response = await API.call('projects', 'POST', formData);
                currentProjectId = response.id;
                showToast('I created a manual');

// display editor
                setProjectEditorSurfaceState(true);
                setProjectDeleteActionVisibility(Auth.isAdmin());
                document.getElementById('share-options-card').style.display = 'block';

// Editor initialization
                const project = await fetchProjectForLanguage(currentProjectId);
                currentProject = project;
                Editor.init(project);
            }

            if (currentProjectId) {
                const refreshedProject = await fetchProjectForLanguage(currentProjectId);
                currentProject = refreshedProject;
                displayProjectData(refreshedProject);
                await refreshApprovalPanel(refreshedProject);
            }
        } catch (error) {
            console.error('manualSaveError:', error);
            alert('Failed to save the manual: ' + error.message);
        }
    }

    /**
*Delete manual
     */
    async function deleteProject() {
        if (!currentProjectId) return;
        const title = document.getElementById('project-title')?.value || '';
        await deleteProjectById(currentProjectId, title);
    }

    async function deleteProjectById(projectId, projectTitle = '') {
        if (!Auth.isAdmin()) {
            alert('Only administrators can delete manuals.');
            return false;
        }

        const label = projectTitle ? `「${projectTitle}」` : `ID:${projectId}`;
        if (!confirm(`Delete ${label}? This action cannot be undone.`)) {
            return false;
        }

        try {
            await API.call(`projects/${projectId}`, 'DELETE');
            showToast('I deleted the manual');
            allProjects = allProjects.filter((project) => String(project.id) !== String(projectId));
            updateFilterOptions();
            displayProjects();

            if (currentProjectId && String(currentProjectId) === String(projectId)) {
                currentProjectId = null;
                closeProjectEditor(false);
            }

            await loadProjects();
            return true;
        } catch (error) {
            console.error('manualDeleteError:', error);
            alert('Failed to delete the manual: ' + error.message);
            return false;
        }
    }

    /**
* updated shared linkdisplay
 */
    async function checkShareStatus() {
        try {
// Confirmation if there is an existing shared link
            const project = await fetchProjectForLanguage(currentProjectId);
            const shareCard = document.getElementById('share-options-card');
            const shareLinkContainer = document.getElementById('share-link-container');
            const generateButton = document.getElementById('btn-generate-share');

            shareCard.style.display = 'block';

            if (project.share_info) {
// Display any shared information
                shareLinkContainer.style.display = 'block';
                document.getElementById('share-link').value = project.share_info.share_url;
                document.getElementById('share-link-expiry').textContent = `date of expiry: ${formatDate(project.share_info.expiry_date)}`;
                generateButton.style.display = 'none';
            } else {
// No display if no shared information
                shareLinkContainer.style.display = 'none';
                generateButton.style.display = 'block';
            }
        } catch (error) {
            console.error('Shared information acquisition Error:', error);
        }
    }

    /**
* Date format
     */
    function formatDate(dateString) {
        const date = new Date(dateString);
        return date.toLocaleString('ja-JP', {
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit'
        });
    }

    /**
* Generate shared link
     */
    async function generateShareLink() {
        if (!currentProjectId) return;

        try {
            const response = await API.call(`share/${currentProjectId}`, 'POST');

// update shared linkdisplay
            document.getElementById('share-link-container').style.display = 'block';
            document.getElementById('share-link').value = response.share_url;
            document.getElementById('share-link-expiry').textContent = `date of expiry: ${formatDate(response.expiry_date)}`;
            document.getElementById('btn-generate-share').style.display = 'none';

// success message
            showToast('Generated shared link');
        } catch (error) {
            console.error('Share link generationError:', error);
            alert('Failed to generate the share link: ' + error.message);
        }
    }

    /**
*copy shared link
     */
    function copyShareLink() {
        const shareLink = document.getElementById('share-link');
        shareLink.select();
        document.execCommand('copy');

// copy success message
        showToast('I copied the shared link');
    }

    /**
* Stop sharing
     */
    async function removeShareLink() {
        if (!currentProjectId) return;

        if (!confirm('Deleting the share link will prevent anyone with the link from accessing it. Continue?')) {
            return;
        }

        try {
            await API.call(`share/${currentProjectId}`, 'DELETE');

// update shared linkdisplay
            document.getElementById('share-link-container').style.display = 'none';
            document.getElementById('btn-generate-share').style.display = 'block';

// success message
            showToast('Stopped sharing');
        } catch (error) {
            console.error('shared linkDeleteError:', error);
            alert('Failed to delete the share link: ' + error.message);
        }
    }

    /**
* Download as HTML
     */
    function downloadAsHTML() {
        openProjectDownload('html');
    }

    function downloadQrLabelPdf() {
        openProjectDownload('qr-label');
    }

    function openProjectDownload(format = 'zip') {
        if (!currentProjectId) return;

        const normalizedFormat = String(format || 'zip').trim() || 'zip';
        let sharedKey = '';
        const shareLink = document.getElementById('share-link');

        if (shareLink && shareLink.value) {
            try {
                const parsed = new URL(shareLink.value, window.location.origin);
                sharedKey = parsed.searchParams.get('key') || '';
            } catch (error) {
                sharedKey = '';
            }
        }

        let downloadUrl = `${API.getBaseUrl()}?type=download&id=${currentProjectId}`;
        downloadUrl += `&language_code=${encodeURIComponent(getCurrentContentLanguage())}`;
        downloadUrl += `&format=${encodeURIComponent(normalizedFormat)}`;

        if (sharedKey) {
            downloadUrl += `&shared_key=${sharedKey}`;
        } else {
            generateTempShareKeyAndDownload(currentProjectId, normalizedFormat);
            return;
        }

        window.open(downloadUrl, '_blank');
    }

    /**
* Generate and download a temporary shared key
     */
    async function generateTempShareKeyAndDownload(projectId, format = 'html') {
        try {
            const response = await API.call(`share/${projectId}`, 'POST');
            const downloadUrl = `${API.getBaseUrl()}?type=download&id=${projectId}&shared_key=${response.share_key}&language_code=${encodeURIComponent(getCurrentContentLanguage())}&format=${encodeURIComponent(format)}`;
            window.open(downloadUrl, '_blank');
            document.getElementById('share-link-container').style.display = 'block';
            document.getElementById('share-link').value = response.share_url;
            document.getElementById('share-link-expiry').textContent = `date of expiry: ${formatDate(response.expiry_date)}`;
            document.getElementById('btn-generate-share').style.display = 'none';
        } catch (error) {
            console.error('Shared key generation Error:', error);
            alert('An error occurred while preparing the download: ' + error.message);
        }
    }

    /**
* display toast notification
     */
    function showToast(message) {
// Code for Bootstrap 5 toast display
        const toastContainer = document.getElementById('toast-container');
        if (!toastContainer) {
// Create a toast container if it doesn't exist
            const container = document.createElement('div');
            container.id = 'toast-container';
            container.className = 'position-fixed bottom-0 end-0 p-3';
            container.style.zIndex = '5';
            document.body.appendChild(container);
        }

        const id = 'toast-' + Date.now();
        const toastHtml = `
        <div id="${id}" class="toast" role="alert" aria-live="assertive" aria-atomic="true">
            <div class="toast-header">
                <strong class="me-auto">Notification</strong>
                <button type="button" class="btn-close" data-bs-dismiss="toast" aria-label="Close"></button>
            </div>
            <div class="toast-body">
                ${message}
            </div>
        </div>
    `;

        document.getElementById('toast-container').insertAdjacentHTML('beforeend', toastHtml);
        const toastElement = document.getElementById(id);
        const toast = new bootstrap.Toast(toastElement, { delay: 3000 });
        toast.show();

// Delete element after a certain amount of time
        setTimeout(() => {
            toastElement.remove();
        }, 3500);
    }

// Event listener registration (code added after openProjectEditor function)
    function setupShareEventListeners() {
// Share link generation button
        document.getElementById('btn-generate-share').addEventListener('click', generateShareLink);

// shared link copy button
        document.getElementById('btn-copy-link').addEventListener('click', copyShareLink);

// Stop sharing button
        document.getElementById('btn-remove-share').addEventListener('click', removeShareLink);

// HTML download button
        document.getElementById('btn-download-html').addEventListener('click', downloadAsHTML);

// QR label PDF button
        document.getElementById('btn-download-qr-label').addEventListener('click', downloadQrLabelPdf);
    }

    /**
* Get current manualID
     */
    function getCurrentProjectId() {
        return currentProjectId;
    }

    /**
*HTML escape
     */
    function escapeHtml(str) {
        if (!str) return '';
        return str
            .toString()
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    // Event listener registration
    function setupEventListeners() {
        document.getElementById('btn-new-project').addEventListener('click', () => {
            createNewVideoManual();
        });
        document.getElementById('btn-new-from-template').addEventListener('click', () => {
            createFromTemplate();
        });
        const templatePanelBtn = document.getElementById('btn-open-template-panel');
        if (templatePanelBtn) {
            templatePanelBtn.addEventListener('click', () => {
                openTemplatePanel();
            });
        }
        const sampleBtn = document.getElementById('btn-create-sample');
        if (sampleBtn) {
            sampleBtn.addEventListener('click', () => {
                createSampleProject();
            });
        }
        const helpPackBtn = document.getElementById('btn-create-help-pack');
        if (helpPackBtn) {
            helpPackBtn.addEventListener('click', () => {
                createHelpPack();
            });
        }

        document.getElementById('btn-back-to-projects').addEventListener('click', () => {
            closeProjectEditor();
        });
        document.getElementById('btn-open-fullscreen-editor').addEventListener('click', () => {
            openFullscreenEditorWindow();
        });
        initProjectDetailEditor();

        document.getElementById('project-department').addEventListener('change', (e) => {
            const departmentId = e.target.value;
            loadTasksForProject(departmentId);
        });
        document.getElementById('project-visibility').addEventListener('change', () => {
            syncProjectAccessUserFieldVisibility();
        });
        document.getElementById('project-default-language')?.addEventListener('change', async (event) => {
            const selected = String(event.target?.value || '').trim();
            if (!selected || currentProjectId) {
                return;
            }
            if (selected !== getCurrentContentLanguage()) {
                await window.AppI18n?.setLanguage?.(selected);
            }
        });
        document.getElementById('project-current-language')?.addEventListener('change', async (event) => {
            const selected = String(event.target?.value || '').trim();
            if (!selected || selected === getCurrentContentLanguage()) {
                return;
            }
            await window.AppI18n?.setLanguage?.(selected);
        });

        document.getElementById('project-form').addEventListener('submit', (e) => {
            e.preventDefault();
            saveProject();
        });

        document.getElementById('btn-delete-project').addEventListener('click', () => {
            deleteProject();
        });
        document.getElementById('btn-delete-project-header')?.addEventListener('click', () => {
            deleteProject();
        });
        document.getElementById('btn-delete-project-dock')?.addEventListener('click', () => {
            deleteProject();
        });
        document.getElementById('btn-back-to-projects-dock')?.addEventListener('click', () => {
            closeProjectEditor();
        });
        document.getElementById('btn-scroll-top-project-dock')?.addEventListener('click', () => {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        });

        document.getElementById('nav-projects').addEventListener('click', (e) => {
            e.preventDefault();
            setEditorWorkspaceMode(false);
            if (typeof window.setProjectListWideMode === 'function') {
                window.setProjectListWideMode(true);
            }
            document.getElementById('projects-container').style.display = 'block';
            document.getElementById('departments-container').style.display = 'none';
            document.getElementById('project-editor-container').style.display = 'none';
            document.getElementById('users-container').style.display = 'none';
            const planBoard = document.getElementById('plan-board-container');
            if (planBoard) {
                planBoard.style.display = 'none';
            }
            const dashboard = document.getElementById('dashboard-container');
            if (dashboard) {
                dashboard.style.display = 'none';
            }
            const skills = document.getElementById('skills-container');
            if (skills) {
                skills.style.display = 'none';
            }
            const notifications = document.getElementById('notifications-container');
            if (notifications) {
                notifications.style.display = 'none';
            }
            const systemSettings = document.getElementById('system-settings-container');
            if (systemSettings) {
                systemSettings.style.display = 'none';
            }
            loadProjects();
        });

        document.getElementById('btn-generate-share').addEventListener('click', (e) => {
            e.preventDefault();
            generateShareLink();
        });
        document.getElementById('btn-copy-link').addEventListener('click', (e) => {
            e.preventDefault();
            copyShareLink();
        });
        document.getElementById('btn-remove-share').addEventListener('click', (e) => {
            e.preventDefault();
            removeShareLink();
        });
        document.getElementById('btn-download-html').addEventListener('click', (e) => {
            e.preventDefault();
            downloadAsHTML();
        });
        const qrLabelButton = document.getElementById('btn-download-qr-label');
        if (qrLabelButton) {
            qrLabelButton.addEventListener('click', (e) => {
                e.preventDefault();
                downloadQrLabelPdf();
            });
        }

        document.getElementById('filter-department').addEventListener('change', updateFilters);
        document.getElementById('filter-template-only').addEventListener('change', updateFilters);
        const planDepartmentFilter = document.getElementById('plan-department-filter');
        if (planDepartmentFilter) {
            planDepartmentFilter.addEventListener('change', () => {
                loadPlans();
            });
        }

        const taskInput = document.getElementById('filter-task');
        const titleInput = document.getElementById('filter-title');
        let taskTimeout;
        taskInput.addEventListener('input', () => {
            clearTimeout(taskTimeout);
            taskTimeout = setTimeout(() => {
                updateFilters();
            }, 300);
        });
        let titleTimeout;
        titleInput.addEventListener('input', () => {
            clearTimeout(titleTimeout);
            titleTimeout = setTimeout(() => {
                updateFilters();
            }, 300);
        });
        let keywordTimeout;
        document.getElementById('filter-keyword').addEventListener('input', () => {
            clearTimeout(keywordTimeout);
            keywordTimeout = setTimeout(updateFilters, 300);
        });
        let tagsTimeout;
        document.getElementById('filter-tags').addEventListener('input', () => {
            clearTimeout(tagsTimeout);
            tagsTimeout = setTimeout(updateFilters, 300);
        });

        document.getElementById('btn-clear-filters').addEventListener('click', clearFilters);
        const resetTreeFilterBtn = document.getElementById('btn-reset-tree-filter');
        if (resetTreeFilterBtn) {
            resetTreeFilterBtn.addEventListener('click', () => {
                setProjectDepartmentFilter('');
            });
        }
        document.getElementById('plan-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            await createPlan();
        });
        const assignLearningBtn = document.getElementById('btn-assign-learning');
        if (assignLearningBtn) {
            assignLearningBtn.addEventListener('click', async () => {
                await assignLearningForCurrentProject();
            });
        }
        const approvalRequired = document.getElementById('project-approval-required');
        if (approvalRequired) {
            approvalRequired.addEventListener('change', () => {
                if (!currentProjectId) {
                    updateApprovalPanelForUnsaved();
                    return;
                }
                refreshApprovalPanel(currentProject);
            });
        }
        const submitApprovalBtn = document.getElementById('btn-submit-approval');
        if (submitApprovalBtn) {
            submitApprovalBtn.addEventListener('click', async () => {
                await submitApprovalForCurrentProject();
            });
        }
        const approveBtn = document.getElementById('btn-approve-project');
        if (approveBtn) {
            approveBtn.addEventListener('click', async () => {
                await reviewApprovalForCurrentProject('approve');
            });
        }
        const rejectBtn = document.getElementById('btn-reject-project');
        if (rejectBtn) {
            rejectBtn.addEventListener('click', async () => {
                await reviewApprovalForCurrentProject('reject');
            });
        }
        window.addEventListener('app-language-changed', async () => {
            populateProjectCurrentLanguageOptions(currentProject);
            updateProjectLanguageMeta(currentProject);
            const editorTitle = document.getElementById('project-editor-title');
            if (editorTitle) {
                editorTitle.textContent = getProjectEditorHeading(currentProject?.title || '');
            }
            const editorContainer = document.getElementById('project-editor-container');
            if (editorContainer && editorContainer.style.display !== 'none' && currentProjectId) {
                await openProjectEditor(currentProjectId, { syncRoute: false });
                return;
            }
            const projectsContainer = document.getElementById('projects-container');
            if (projectsContainer && projectsContainer.style.display !== 'none') {
                await loadProjects();
            }
        });
    }

    function openFullscreenEditorWindow() {
        if (!currentProjectId) {
            alert('Save the existing manual before opening it.');
            return;
        }
        const url = `index.html?edit=${currentProjectId}&fullscreen=1`;
        const features = [
            'toolbar=no',
            'location=no',
            'directories=no',
            'status=no',
            'menubar=no',
            'scrollbars=yes',
            'resizable=yes',
            'left=0',
            'top=0',
            `width=${window.screen.availWidth}`,
            `height=${window.screen.availHeight}`
        ].join(',');
        const win = window.open(url, '_blank', features);
        if (!win) {
            alert('Could not open a new window. Check the popup settings.');
        }
    }

    async function loadPlans() {
        try {
            const params = {};
            const planDepartmentFilter = document.getElementById('plan-department-filter');
            if (planDepartmentFilter && planDepartmentFilter.value) {
                params.department_id = planDepartmentFilter.value;
            }
            plans = await API.call('plans', 'GET', params);
            renderPlans();
        } catch (error) {
            console.error('Load plan error:', error);
        }
    }

    function renderPlans() {
        const container = document.getElementById('plan-list');
        if (!container) return;

        container.innerHTML = '';
        if (!plans.length) {
            container.innerHTML = '<div class="home-empty-note">There are no plans yet.</div>';
            updateProjectHomeDashboard();
            return;
        }

        plans.forEach((plan) => {
            const statusMeta = getPlanStatusMeta(plan.status);
            const priorityMeta = getPlanPriorityMeta(plan.priority);
            const item = document.createElement('div');
            item.className = 'list-group-item plan-list-item';
            item.innerHTML = `
                <div class="plan-list-item-main">
                    <div class="plan-list-item-header">
                        <strong class="plan-list-item-title">${escapeHtml(plan.title)}</strong>
                        <div class="plan-list-item-badges">
                            <span class="badge rounded-pill ${statusMeta.className}">${statusMeta.label}</span>
                            <span class="${priorityMeta.className}">${priorityMeta.label}</span>
                        </div>
                    </div>
                    <div class="plan-list-item-meta">
                        <span><i class="fas fa-building"></i> ${escapeHtml(plan.department_name || translateText('Not set'))}</span>
                        <span><i class="fas fa-calendar-day"></i> Start ${escapeHtml(plan.start_date || '-')}</span>
                        <span><i class="fas fa-flag-checkered"></i> Due ${escapeHtml(plan.due_date || '-')}</span>
                    </div>
                </div>
                <div class="d-flex gap-1 plan-list-item-actions">
                    <button class="btn btn-sm btn-outline-secondary plan-status" data-id="${plan.id}">Change status</button>
                    <button class="btn btn-sm btn-outline-danger plan-del" data-id="${plan.id}">Delete</button>
                </div>
            `;
            container.appendChild(item);
        });
        updateProjectHomeDashboard();
        container.querySelectorAll('.plan-del').forEach((btn) => btn.addEventListener('click', async () => {
            await API.call(`plans/${btn.dataset.id}`, 'DELETE');
            loadPlans();
        }));
        container.querySelectorAll('.plan-status').forEach((btn) => btn.addEventListener('click', async () => {
            const status = prompt('planned/in_progress/blocked/done', 'in_progress');
            if (!status) return;
            await API.call(`plans/${btn.dataset.id}`, 'PUT', { status });
            loadPlans();
        }));
    }

    async function createPlan() {
        const payload = {
            title: document.getElementById('plan-title').value.trim(),
            department_id: document.getElementById('plan-department')?.value || null,
            priority: document.getElementById('plan-priority').value,
            status: document.getElementById('plan-status').value,
            start_date: document.getElementById('plan-start-date').value || null,
            due_date: document.getElementById('plan-due-date').value || null
        };
        if (!payload.title) return;
        if (payload.start_date && payload.due_date && payload.start_date > payload.due_date) {
            alert('Set the start date on or before the due date.');
            return;
        }
        await API.call('plans', 'POST', payload);
        document.getElementById('plan-form').reset();
        loadPlans();
    }

    async function createNewVideoManual() {
        try {
            await openProjectEditor();
        } catch (error) {
            alert('Failed to add the new manual: ' + error.message);
        }
    }

    async function openTemplatePanel() {
        const container = document.getElementById('template-panel-list');
        const modalElement = document.getElementById('template-panel-modal');
        if (!container || !modalElement) {
            return;
        }

        container.innerHTML = '<div class="text-muted">Loading...</div>';
        const modal = new bootstrap.Modal(modalElement);
        modal.show();

        try {
            const templates = await API.call('templates');
            if (!Array.isArray(templates) || templates.length === 0) {
                container.innerHTML = '<div class="text-muted">There is no template. Please turn on "Treat as template" in the existing manualEdit and save. </div>'; return; } container.innerHTML = templates.map((template) => ` <div class="list-group-item">
                    <div class="d-flex justify-content-between align-items-center gap-2">
                        <div>
                            <div class="fw-bold">${escapeHtml(template.title || '')}</div>
                            <div class="small text-muted">${escapeHtml(template.template_category || 'Uncategorized')}</div> </div> <div class="d-flex gap-1">
                            <button class="btn btn-sm btn-outline-primary template-panel-edit" data-id="${template.id}">
                                <i class="fas fa-edit"></i> Edit
                            </button>
                            <button class="btn btn-sm btn-primary template-panel-use" data-id="${template.id}" data-dept="${template.department_id || ''}">
                                <i class="fas fa-clone"></i> Create with this template </button> </div> </div> </div> `).join(''); container.querySelectorAll('.template-panel-edit').forEach((button) => { button.addEventListener('click', () => { modal.hide(); openProjectEditor(Number(button.dataset.id || 0)); }); }); container.querySelectorAll('.template-panel-use').forEach((button) => { button.addEventListener('click', async () => { const templateId = Number(button.dataset.id || 0); const deptDefault = button.dataset.dept || '1'; const dept = prompt('Enter the destination department ID', String(deptDefault)); if (!dept) return; try { await API.call(`templates/${templateId}/instantiate`, 'POST', { department_id: parseInt(dept, 10), title_prefix: 'Template Applicable' }); showToast('Created from template'); modal.hide(); loadProjects(); } catch (error) { alert('Failed to apply the template: ' + error.message); } }); }); } catch (error) { container.innerHTML = `<div class="text-danger">Failed to load template: ${escapeHtml(error.message || '')}</div>`; } } async function createFromTemplate() { try { const templates = await API.call('templates'); if (!templates.length) { alert('No templates are available. Enable"Use as template" in the manual editor first.');
                return;
            }
            const choices = templates.map((t, i) => `${i + 1}: ${t.title} (${t.template_category || 'Uncategorized'})`).join('\n');
            const idx = prompt(`Enter the template number\n${choices}`, '1');
            if (idx === null) return;
            const template = templates[parseInt(idx, 10) - 1];
            if (!template) return;
            const dept = prompt('Enter the destination department ID', String(template.department_id || '1'));
            if (!dept) return;
            await API.call(`templates/${template.id}/instantiate`, 'POST', { department_id: parseInt(dept, 10), title_prefix: 'Template Applicable' }); showToast('Created from template'); loadProjects(); } catch (error) { alert('Failed to create the template: ' + error.message); } } async function createSampleProject() { try { await API.call('samples/manual', 'POST'); showToast('Created sample Stepsmanual'); loadProjects(); } catch (error) { alert('Failed to create the sample data: ' + error.message); } } async function createHelpPack() { if (!Auth.isAdmin()) { alert('Only administrators can create the help operations sample.'); return; } if (!confirm('Create the department hierarchy, sample users, and help video manual. Continue?')) { return; } try { const result = await API.call('samples/help-pack', 'POST'); showToast('Help production sample has been created'); await loadProjects(); const users = Array.isArray(result.sample_users) ? result.sample_users : []; const userLines = users.map((user) =>`- ${user.username} / ${user.password} (${user.role})`).join('\n');
            const summary = [
                result.message || 'Completed', `Departments added: ${result.department_created_count || 0}`, `Video manuals: ${result.help_projects_created_count || 0}`, `Knowledge assets: ${result.help_assets_created_count || 0}`, users.length ? '\nSample users\n' + userLines : ''
            ].join('\n');

            alert(summary);
        } catch (error) {
            alert('Failed to create the help operations sample: ' + error.message);
        }
    }

// Public API
    return {
        loadProjects,
        openProjectEditor,
        closeProjectEditor,
        getCurrentProjectId,
        setupEventListeners
    };
})();
