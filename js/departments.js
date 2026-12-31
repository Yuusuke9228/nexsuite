/**
 * 組織とTask type管理モジュール
 */
const Departments = (function () {
    // 現在選択されているDepartmentID
    let currentDepartmentId = null;
    let allDepartments = [];
    let collapsedDepartmentIds = new Set();
    let approvalRoutes = [];
    let approverCandidates = [];
    let companyApprovalSettings = null;
    let editingRouteId = null;

    // Edit中のDepartment/Task typeID
    let editingDepartmentId = null;
    let editingTaskId = null;
    const t = (key, params = {}, fallback = '') => window.AppI18n?.t?.(key, params, fallback) || fallback || key;

    function translateDepartmentsTree() {
        window.AppI18n?.translateTree?.(document.getElementById('departments-container') || document.body);
    }

    function canManageDepartments() {
        return !!(typeof Auth !== 'undefined' && typeof Auth.isAdmin === 'function' && Auth.isAdmin());
    }

    function canManageTaskTypes() {
        return !!(typeof Auth !== 'undefined' && typeof Auth.canEdit === 'function' && Auth.canEdit());
    }

    function applyDepartmentPermissions() {
        const canManage = canManageDepartments();
        const canManageTasks = canManageTaskTypes();
        const readonlyNote = document.getElementById('departments-readonly-note');

        if (readonlyNote) {
            if (canManage) {
                readonlyNote.style.display = 'none';
                readonlyNote.textContent = '';
            } else if (canManageTasks) {
                readonlyNote.style.display = 'block';
                readonlyNote.textContent = '組織本体、Approval route、会社設定の変更はadministratorのみです。Task typeはeditorも追加・Edit・Deleteできます。';
            } else {
                readonlyNote.style.display = 'block';
                readonlyNote.textContent = 'この画面はView専用です。組織、Task type、Approval routeの追加・Edit・Deleteはできません。';
            }
        }

        [
            'btn-export-departments-csv-template',
            'btn-import-departments-csv',
            'btn-seed-hierarchy',
            'btn-new-department',
            'btn-new-approval-route',
            'btn-save-company-approval-setting',
            'btn-save-department',
            'btn-add-approval-route-step',
            'btn-save-approval-route'
        ].forEach((id) => {
            const el = document.getElementById(id);
            if (el) {
                el.style.display = canManage ? '' : 'none';
            }
        });

        ['btn-new-task', 'btn-save-task'].forEach((id) => {
            const el = document.getElementById(id);
            if (el) {
                el.style.display = canManageTasks ? '' : 'none';
            }
        });

        [
            'company-default-approval-required',
            'department-name',
            'department-parent',
            'department-description',
            'department-approval-route',
            'approval-route-name',
            'approval-route-description',
            'approval-route-active'
        ].forEach((id) => {
            const el = document.getElementById(id);
            if (el) {
                el.disabled = !canManage;
            }
        });

        ['task-name', 'task-description'].forEach((id) => {
            const el = document.getElementById(id);
            if (el) {
                el.disabled = !canManageTasks;
            }
        });
    }

    /**
     * 組織一覧を読み込んでdisplay
     */
    async function loadDepartments() {
        try {
            applyDepartmentPermissions();
            const [departments] = await Promise.all([
                API.call('departments'),
                loadCompanyApprovalSettings(),
                loadApprovalRoutes()
            ]);
            allDepartments = Array.isArray(departments) ? departments : [];
            const existingIds = new Set(allDepartments.map((dept) => String(dept.id)));
            collapsedDepartmentIds = new Set(
                Array.from(collapsedDepartmentIds).filter((id) => existingIds.has(String(id)))
            );
            displayDepartments(allDepartments);

            const hasSelection = !!(currentDepartmentId && existingIds.has(String(currentDepartmentId)));
            if (hasSelection) {
                document.getElementById('no-department-selected').style.display = 'none';
                document.getElementById('tasks-container').style.display = 'block';
                loadTasks(currentDepartmentId);
                loadDepartmentProgress(currentDepartmentId);
            } else {
                currentDepartmentId = null;
                document.getElementById('no-department-selected').style.display = 'block';
                document.getElementById('tasks-container').style.display = 'none';
                renderDepartmentProgress(null);
            }
            updateSkillMapExportPanel();
            translateDepartmentsTree();
        } catch (error) {
            console.error('組織読み込みError:', error);
            alert('組織の読み込みに失敗しました: ' + error.message);
        }
    }

    async function loadCompanyApprovalSettings() {
        try {
            companyApprovalSettings = await API.call('approval-settings');
            renderCompanyApprovalSettings();
        } catch (error) {
            console.warn('承認会社設定の読み込みに失敗:', error);
        }
    }

    function renderCompanyApprovalSettings() {
        const checkbox = document.getElementById('company-default-approval-required');
        const meta = document.getElementById('company-approval-setting-meta');
        if (!checkbox || !meta) {
            return;
        }

        const enabled = Number(companyApprovalSettings?.default_approval_required || 0) === 1;
        checkbox.checked = enabled;
        const updatedAt = companyApprovalSettings?.updated_at || '';
        const updatedBy = companyApprovalSettings?.updated_by_name || '-';
        meta.textContent = `現在: ${enabled ? 'ON' : 'OFF'} / update者: ${updatedBy}${updatedAt ? ` / update日時: ${updatedAt}` : ''}`;
    }

    async function saveCompanyApprovalSettings() {
        if (!canManageDepartments()) {
            alert('会社設定のupdateはadministratorのみ実行できます。');
            return;
        }

        const checkbox = document.getElementById('company-default-approval-required');
        if (!checkbox) {
            return;
        }

        try {
            const result = await API.call('approval-settings', 'PUT', {
                default_approval_required: checkbox.checked ? 1 : 0
            });
            companyApprovalSettings = result.settings || null;
            renderCompanyApprovalSettings();
            alert('会社デフォルト承認設定をSaveしました。');
        } catch (error) {
            alert('会社設定のSaveに失敗しました: ' + error.message);
        }
    }

    async function loadApprovalRoutes() {
        try {
            const routes = await API.call('approval-routes', 'GET', { include_inactive: 1 });
            approvalRoutes = Array.isArray(routes) ? routes : [];
            if (canManageDepartments()) {
                try {
                    const users = await API.call('approval-routes/0/approvers');
                    approverCandidates = Array.isArray(users) ? users : [];
                } catch (error) {
                    approverCandidates = [];
                }
            } else {
                approverCandidates = [];
            }
            renderApprovalRoutes();
            translateDepartmentsTree();
        } catch (error) {
            console.warn('Approval routeの読み込みに失敗:', error);
            approvalRoutes = [];
            approverCandidates = [];
            renderApprovalRoutes();
            translateDepartmentsTree();
        }
    }

    function renderApprovalRoutes() {
        const container = document.getElementById('approval-routes-list');
        if (!container) {
            return;
        }
        const canManage = canManageDepartments();

        if (!approvalRoutes.length) {
            container.innerHTML = '<div class="text-muted">Approval routeがありません。必要に応じてNewしてください。</div>';
            return;
        }

        container.innerHTML = approvalRoutes.map((route) => {
            const steps = Array.isArray(route.steps) ? route.steps : [];
            const stepText = steps.map((step) => {
                if (step.approver_type === 'user') {
                    return `${step.step_order}. ${step.step_name || 'ユーザー承認'} (${step.approver_user_name || 'Not set'})`;
                }
                return `${step.step_order}. ${step.step_name || 'administrator承認'} (administrator)`;
            }).join(' / ');

            return `
                <div class="list-group-item">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="fw-bold">${escapeHtml(route.name)}</div>
                            <div class="small text-muted">${escapeHtml(route.description || '説明なし')}</div>
                            <div class="small mt-1">${escapeHtml(stepText || 'ステップなし')}</div>
                            <div class="small text-muted mt-1">割当組織: ${Number(route.department_count || 0)} / ${Number(route.is_active || 0) === 1 ? '有効' : '無効'}</div>
                        </div>
                        ${canManage ? `
                            <div class="d-flex gap-1">
                                <button class="btn btn-sm btn-outline-primary edit-approval-route" data-id="${route.id}">
                                    <i class="fas fa-edit"></i>
                                </button>
                                <button class="btn btn-sm btn-outline-danger delete-approval-route" data-id="${route.id}">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </div>
                        ` : ''}
                    </div>
                </div>
            `;
        }).join('');

        container.querySelectorAll('.edit-approval-route').forEach((button) => {
            button.addEventListener('click', () => {
                const route = approvalRoutes.find((item) => String(item.id) === String(button.dataset.id));
                if (route) {
                    openApprovalRouteModal(route);
                }
            });
        });

        container.querySelectorAll('.delete-approval-route').forEach((button) => {
            button.addEventListener('click', async () => {
                const route = approvalRoutes.find((item) => String(item.id) === String(button.dataset.id));
                if (!route) {
                    return;
                }
                if (!confirm(`Approval route「${route.name}」をDeleteしますか？`)) {
                    return;
                }
                try {
                    await API.call(`approval-routes/${route.id}`, 'DELETE');
                    await loadApprovalRoutes();
                    await loadDepartments();
                } catch (error) {
                    alert('Approval routeのDeleteに失敗しました: ' + error.message);
                }
            });
        });
    }

    /**
     * 組織一覧を画面にdisplay
     */
    function displayDepartments(departments) {
        const departmentsList = document.getElementById('departments-list');
        const canManage = canManageDepartments();
        departmentsList.innerHTML = '';

        if (departments.length === 0) {
            departmentsList.innerHTML = `<li class="list-group-item text-center">${t('departments.empty', {}, 'No departments are available')}</li>`;
            return;
        }

        const treeItems = buildDepartmentTree(departments);
        const byId = new Map(treeItems.map((dept) => [String(dept.id), dept]));
        ensureSelectedNodeVisible(byId);

        treeItems.forEach((dept) => {
            if (!isTreeNodeVisible(dept, byId)) {
                return;
            }

            const hasChildren = dept._childCount > 0;
            const isCollapsed = hasChildren && collapsedDepartmentIds.has(String(dept.id));
            const item = document.createElement('li');
            item.className = 'list-group-item d-flex justify-content-between align-items-center department-tree-item';
            item.dataset.departmentId = String(dept.id);
            if (dept.id == currentDepartmentId) {
                item.classList.add('active');
            }

            item.innerHTML = `
                <span class="department-tree-main d-flex align-items-center flex-grow-1">
                    <span class="department-tree-guides">${renderTreeGuides(dept)}</span>
                    ${hasChildren ? `
                        <button type="button" class="department-tree-toggle" data-id="${dept.id}" aria-label="${isCollapsed ? t('common.expandDepartment', {}, 'Expand department') : t('common.collapseDepartment', {}, 'Collapse department')}">
                            <i class="fas ${isCollapsed ? 'fa-caret-right' : 'fa-caret-down'}"></i>
                        </button>
                    ` : '<span class="department-tree-toggle placeholder"></span>'}
                    <span class="department-tree-node ${hasChildren ? 'is-parent' : 'is-leaf'}"></span>
                    <span class="d-flex flex-column min-w-0">
                        <strong class="department-tree-name">${escapeHtml(dept.name)}</strong>
                        ${hasChildren ? `<small class="department-tree-meta">${t('departments.tree.childrenCount', { count: dept._childCount }, `子組織: ${dept._childCount}`)}</small>` : ''}
                        <small class="department-tree-meta">${t('departments.tree.approvalRoute', { name: escapeHtml(dept.approval_route_name || t('departments.tree.defaultRoute', {}, 'Default')) }, `Approval route: ${escapeHtml(dept.approval_route_name || 'Default')}`)}</small>
                    </span>
                </span>
                ${canManage ? `
                    <div class="department-tree-actions">
                        <button class="btn btn-sm btn-outline-primary edit-department" data-id="${dept.id}">
                            <i class="fas fa-edit"></i>
                        </button>
                        <button class="btn btn-sm btn-outline-danger delete-department" data-id="${dept.id}">
                            <i class="fas fa-trash"></i>
                        </button>
                    </div>
                ` : ''}
            `;

            departmentsList.appendChild(item);

            // 組織選択イベント
            item.addEventListener('click', (e) => {
                if (!e.target.closest('button')) {
                    selectDepartment(dept.id);
                }
            });

            const toggleButton = item.querySelector('.department-tree-toggle[data-id]');
            if (toggleButton) {
                toggleButton.addEventListener('click', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    toggleDepartmentCollapse(dept.id);
                });
            }

            // Editボタンイベント
            item.querySelector('.edit-department')?.addEventListener('click', () => {
                openDepartmentModal(dept);
            });

            item.querySelector('.delete-department')?.addEventListener('click', () => {
                confirmDeleteDepartment(dept.id, dept.name);
            });
        });
    }

    /**
     * 組織を選択
     */
    function selectDepartment(departmentId) {
        currentDepartmentId = departmentId;

        // 選択Statusのupdate
        const items = document.querySelectorAll('#departments-list .list-group-item');
        items.forEach(item => {
            item.classList.toggle('active', String(item.dataset.departmentId || '') === String(departmentId));
        });

        // Task typeをdisplay
        loadTasks(departmentId);
        loadDepartmentProgress(departmentId);

        // Task typeコンテナをdisplay
        document.getElementById('no-department-selected').style.display = 'none';
        document.getElementById('tasks-container').style.display = 'block';
        updateSkillMapExportPanel();
    }

    function buildDepartmentTree(departments) {
        const ROOT_KEY = '__root__';
        const byId = new Map();
        const children = new Map();
        const ordered = [];

        departments.forEach((dept) => {
            byId.set(String(dept.id), dept);
        });

        departments.forEach((dept) => {
            const rawParent = dept.parent_id === null || dept.parent_id === undefined || dept.parent_id === '' ? null : String(dept.parent_id);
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

    function renderTreeGuides(dept) {
        const ancestorGuides = Array.isArray(dept._ancestorHasNext)
            ? dept._ancestorHasNext.map((hasNext) =>
                `<span class="department-tree-guide ${hasNext ? 'is-vertical' : ''}"></span>`
            ).join('')
            : '';
        if (!dept._depth) {
            return ancestorGuides;
        }
        return `${ancestorGuides}<span class="department-tree-guide is-branch ${dept._isLast ? 'is-last' : 'is-middle'}"></span>`;
    }

    function isTreeNodeVisible(dept, byId) {
        let parentId = dept.parent_id;
        const seen = new Set();
        while (parentId !== null && parentId !== undefined && parentId !== '') {
            const parentKey = String(parentId);
            if (seen.has(parentKey)) {
                break;
            }
            seen.add(parentKey);
            if (collapsedDepartmentIds.has(parentKey)) {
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

    function ensureSelectedNodeVisible(byId) {
        if (!currentDepartmentId) {
            return;
        }

        const selected = byId.get(String(currentDepartmentId));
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
            collapsedDepartmentIds.delete(parentKey);
            const parent = byId.get(parentKey);
            if (!parent) {
                break;
            }
            parentId = parent.parent_id;
        }
    }

    function toggleDepartmentCollapse(departmentId) {
        const key = String(departmentId);
        if (collapsedDepartmentIds.has(key)) {
            collapsedDepartmentIds.delete(key);
        } else {
            collapsedDepartmentIds.add(key);
        }
        displayDepartments(allDepartments);
    }

    async function loadTasks(departmentId) {
        if (!departmentId) return;

        try {
            const tasks = await API.call(`departments/${departmentId}/tasks`);
            console.log('API response:', tasks); // デバッグ用ログ
            console.log('Type of tasks:', typeof tasks); // 型のconfirmation
            console.log('Is Array?', Array.isArray(tasks)); // 配列かどうか

            displayTasks(tasks);
        } catch (error) {
            console.error('Task type読み込みError:', error);
            alert('Task typeの読み込みに失敗しました: ' + error.message);
        }
    }

    async function loadDepartmentProgress(departmentId) {
        if (!departmentId) {
            renderDepartmentProgress(null);
            return;
        }

        try {
            const progress = await API.call(`departments/${departmentId}/progress`);
            renderDepartmentProgress(progress);
        } catch (error) {
            console.error('組織progressの読み込みError:', error);
            renderDepartmentProgress(null, error.message || '組織progressの読み込みに失敗しました。');
        }
    }

    function setText(id, value) {
        const el = document.getElementById(id);
        if (el) {
            el.textContent = value;
        }
    }

    function setProgressBar(id, value) {
        const el = document.getElementById(id);
        if (!el) {
            return;
        }
        const raw = Number(value);
        const safe = Number.isFinite(raw) ? Math.max(0, Math.min(100, raw)) : 0;
        el.style.width = `${safe}%`;
        el.setAttribute('aria-valuenow', safe.toFixed(1));
    }

    function formatRate(value) {
        const n = Number(value);
        return `${(Number.isFinite(n) ? n : 0).toFixed(1)}%`;
    }

    function formatNumber(value) {
        const n = Number(value);
        if (!Number.isFinite(n)) {
            return '0';
        }
        return Math.round(n).toLocaleString('ja-JP');
    }

    function resetDepartmentProgressNumbers() {
        setText('department-progress-scope', '未選択');
        setText('dept-kpi-education-rate', '0.0%');
        setText('dept-kpi-manual-rate', '0.0%');
        setText('dept-learning-rate', '0.0%');
        setText('dept-ojt-rate', '0.0%');
        setText('dept-skill-rate', '0.0%');
        setText('dept-manual-publish-rate', '0.0%');
        setText('dept-manual-plan-rate', '0.0%');
        setText('dept-stat-users', '0');
        setText('dept-stat-learning-total', '0');
        setText('dept-stat-ojt-total', '0');
        setText('dept-stat-project-total', '0');
        setProgressBar('dept-kpi-education-bar', 0);
        setProgressBar('dept-kpi-manual-bar', 0);
        setProgressBar('dept-learning-bar', 0);
        setProgressBar('dept-ojt-bar', 0);
        setProgressBar('dept-skill-bar', 0);
        setProgressBar('dept-manual-publish-bar', 0);
        setProgressBar('dept-manual-plan-bar', 0);
        const monthlyBody = document.getElementById('department-progress-monthly-body');
        if (monthlyBody) {
            monthlyBody.innerHTML = '<tr><td colspan="3" class="text-center text-muted">データなし</td></tr>';
        }
    }

    function renderDepartmentProgress(data, errorMessage = '') {
        const empty = document.getElementById('department-progress-empty');
        const content = document.getElementById('department-progress-content');
        if (!empty || !content) {
            return;
        }

        if (!data) {
            empty.style.display = 'block';
            empty.textContent = errorMessage || '左側から組織を選択してください';
            content.style.display = 'none';
            resetDepartmentProgressNumbers();
            return;
        }

        empty.style.display = 'none';
        content.style.display = 'block';

        const departmentName = data?.department?.name || '-';
        const scopeCount = Number(data?.scope?.department_count || 1);
        const childCount = Math.max(0, scopeCount - 1);
        setText(
            'department-progress-scope',
            childCount > 0 ? `${departmentName} + 子組織${childCount}` : departmentName
        );

        const educationRate = Number(data?.education?.overall_rate || 0);
        const manualRate = Number(data?.manuals?.overall_rate || 0);
        const learningRate = Number(data?.education?.learning_rate || 0);
        const ojtRate = Number(data?.education?.ojt_rate || 0);
        const skillRate = Number(data?.education?.skill_rate || 0);
        const publishRate = Number(data?.manuals?.publish_rate || 0);
        const planRate = Number(data?.manuals?.plan_done_rate || 0);

        setText('dept-kpi-education-rate', formatRate(educationRate));
        setText('dept-kpi-manual-rate', formatRate(manualRate));
        setText('dept-learning-rate', formatRate(learningRate));
        setText('dept-ojt-rate', formatRate(ojtRate));
        setText('dept-skill-rate', formatRate(skillRate));
        setText('dept-manual-publish-rate', formatRate(publishRate));
        setText('dept-manual-plan-rate', formatRate(planRate));

        setProgressBar('dept-kpi-education-bar', educationRate);
        setProgressBar('dept-kpi-manual-bar', manualRate);
        setProgressBar('dept-learning-bar', learningRate);
        setProgressBar('dept-ojt-bar', ojtRate);
        setProgressBar('dept-skill-bar', skillRate);
        setProgressBar('dept-manual-publish-bar', publishRate);
        setProgressBar('dept-manual-plan-bar', planRate);

        setText('dept-stat-users', formatNumber(data?.education?.active_user_count || 0));
        setText('dept-stat-learning-total', formatNumber(data?.education?.learning?.total_assignments || 0));
        setText('dept-stat-ojt-total', formatNumber(data?.education?.ojt?.total_tasks || 0));
        setText('dept-stat-project-total', formatNumber(data?.manuals?.projects?.total_count || 0));

        const monthly = Array.isArray(data?.manuals?.monthly) ? data.manuals.monthly : [];
        const monthlyBody = document.getElementById('department-progress-monthly-body');
        if (monthlyBody) {
            if (!monthly.length) {
                monthlyBody.innerHTML = '<tr><td colspan="3" class="text-center text-muted">データなし</td></tr>';
            } else {
                monthlyBody.innerHTML = monthly.map((row) => `
                    <tr>
                        <td>${escapeHtml(row.month || '-')}</td>
                        <td>${formatNumber(row.created_count || 0)}</td>
                        <td>${formatNumber(row.published_count || 0)}</td>
                    </tr>
                `).join('');
            }
        }
    }

    function currentMonthValue() {
        const now = new Date();
        const year = now.getFullYear();
        const month = String(now.getMonth() + 1).padStart(2, '0');
        return `${year}-${month}`;
    }

    function normalizeMonthValue(value) {
        const text = String(value || '').trim();
        return /^\d{4}-(0[1-9]|1[0-2])$/.test(text) ? text : '';
    }

    function selectedDepartment() {
        return allDepartments.find((dept) => String(dept.id) === String(currentDepartmentId)) || null;
    }

    function updateSkillMapExportPanel() {
        const monthInput = document.getElementById('department-skillmap-month');
        const button = document.getElementById('btn-department-skillmap-export');
        const target = document.getElementById('department-skillmap-target');
        const meta = document.getElementById('department-skillmap-meta');
        if (!monthInput || !button || !target || !meta) {
            return;
        }

        if (!normalizeMonthValue(monthInput.value)) {
            monthInput.value = currentMonthValue();
        }

        const dept = selectedDepartment();
        const hasSelection = !!dept;
        button.disabled = !hasSelection;
        target.textContent = hasSelection ? (dept.name || `組織ID:${dept.id}`) : '未選択';
        meta.textContent = hasSelection
            ? `subject年月 ${monthInput.value} の所属ユーザーで出力します。`
            : '左側ツリーで組織を選択してください。';
    }

    async function exportSelectedDepartmentSkillMap() {
        const dept = selectedDepartment();
        if (!dept) {
            alert('左側の組織ツリーからsubject組織を選択してください。');
            return;
        }

        const monthInput = document.getElementById('department-skillmap-month');
        const meta = document.getElementById('department-skillmap-meta');
        const asOfMonth = normalizeMonthValue(monthInput?.value || '');
        if (!asOfMonth) {
            alert('subject年月は YYYY-MM 形式で指定してください。');
            if (monthInput) {
                monthInput.focus();
            }
            return;
        }

        try {
            if (typeof Skills === 'undefined' || typeof Skills.exportDepartmentSkillMapExcel !== 'function') {
                throw new Error('スキルマップ出力モジュールの初期化に失敗しました。ページを再読み込みしてください。');
            }

            const result = await Skills.exportDepartmentSkillMapExcel({
                departmentId: Number(dept.id),
                asOfMonth,
                includeProgressSheet: true
            });
            if (meta) {
                meta.textContent = `出力完了: ${result.departmentName} / ${result.asOfMonth} / subjectユーザー ${Number(result.userCount || 0)} 名`;
            }
        } catch (error) {
            alert('スキルマップのExcel出力に失敗しました: ' + (error.message || error));
        }
    }

    async function exportDepartmentsCsvTemplate() {
        if (!canManageDepartments()) {
            alert('CSV template出力はadministratorのみ実行できます。');
            return;
        }
        try {
            await CsvTools.downloadTemplate('departments');
        } catch (error) {
            alert('組織CSV templateの出力に失敗しました: ' + error.message);
        }
    }

    async function importDepartmentsCsv(file) {
        if (!canManageDepartments()) {
            alert('CSV importはadministratorのみ実行できます。');
            return;
        }
        try {
            const result = await CsvTools.importFile('departments', file);
            alert(CsvTools.buildImportSummary(result) || '組織CSVを取り込みました。');
            await loadDepartments();
        } catch (error) {
            alert('組織CSVの取込に失敗しました: ' + error.message);
        }
    }

    /**
     * Task type一覧を画面にdisplay
     */
    function displayTasks(tasks) {
        const tasksList = document.getElementById('tasks-list');
        const canManage = canManageTaskTypes();
        tasksList.innerHTML = '';

        // 入力チェックを追加
        if (!tasks || !Array.isArray(tasks)) {
            console.error('無効なタスクデータ:', tasks);
            tasksList.innerHTML = '<li class="list-group-item text-center">Task typeデータの形式が不正です</li>';
            return;
        }

        if (tasks.length === 0) {
            tasksList.innerHTML = '<li class="list-group-item text-center">Task typeがありません</li>';
            return;
        }

        tasks.forEach(task => {
            const item = document.createElement('li');
            item.className = 'list-group-item d-flex justify-content-between align-items-center';

            item.innerHTML = `
                <span>${escapeHtml(task.name)}</span>
                ${canManage ? `
                    <div>
                        <button class="btn btn-sm btn-outline-primary edit-task" data-id="${task.id}">
                            <i class="fas fa-edit"></i>
                        </button>
                        <button class="btn btn-sm btn-outline-danger delete-task" data-id="${task.id}">
                            <i class="fas fa-trash"></i>
                        </button>
                    </div>
                ` : ''}
            `;

            tasksList.appendChild(item);

            // Editボタンイベント
            item.querySelector('.edit-task')?.addEventListener('click', () => {
                openTaskModal(task);
            });

            item.querySelector('.delete-task')?.addEventListener('click', () => {
                confirmDeleteTask(task.id, task.name);
            });
        });
    }

    /**
     * parent organizationの候補を読み込み
     */
    async function populateDepartmentParentOptions(selectedParentId = null, excludeDepartmentId = null) {
        const parentSelect = document.getElementById('department-parent');
        if (!parentSelect) {
            return;
        }

        parentSelect.innerHTML = '<option value="">None (top level)</option>';
        try {
            const departments = await API.call('departments');
            const blockedIds = collectBlockedParentIds(departments, excludeDepartmentId);
            const treeItems = buildDepartmentTree(departments);

            treeItems.forEach((dept) => {
                if (blockedIds.has(String(dept.id))) {
                    return;
                }
                const option = document.createElement('option');
                option.value = dept.id;
                const indent = '　'.repeat(Math.max(0, dept._depth));
                option.textContent = `${indent}${dept.name}`;
                parentSelect.appendChild(option);
            });
            if (selectedParentId) {
                parentSelect.value = String(selectedParentId);
            }
        } catch (error) {
            console.error('parent organization候補の読み込みError:', error);
        }
    }

    function populateDepartmentApprovalRouteOptions(selectedRouteId = null) {
        const select = document.getElementById('department-approval-route');
        if (!select) {
            return;
        }

        select.innerHTML = '<option value="">Unspecified (default route for administrator approval)</option>';
        approvalRoutes.forEach((route) => {
            const option = document.createElement('option');
            option.value = route.id;
            option.textContent = Number(route.is_active || 0) === 1
                ? route.name
                : `${route.name}（無効）`;
            select.appendChild(option);
        });

        if (selectedRouteId) {
            select.value = String(selectedRouteId);
        }
    }

    function collectBlockedParentIds(departments, excludeDepartmentId = null) {
        const blocked = new Set();
        if (!excludeDepartmentId) {
            return blocked;
        }

        blocked.add(String(excludeDepartmentId));
        let changed = true;
        while (changed) {
            changed = false;
            departments.forEach((dept) => {
                const parentKey = dept.parent_id === null || dept.parent_id === undefined || dept.parent_id === ''
                    ? null
                    : String(dept.parent_id);
                if (!parentKey || !blocked.has(parentKey)) {
                    return;
                }
                const idKey = String(dept.id);
                if (!blocked.has(idKey)) {
                    blocked.add(idKey);
                    changed = true;
                }
            });
        }

        return blocked;
    }

    function openApprovalRouteModal(route = null) {
        const modal = document.getElementById('approval-route-modal');
        const title = document.getElementById('approval-route-modal-title');
        const idInput = document.getElementById('approval-route-id');
        const nameInput = document.getElementById('approval-route-name');
        const descInput = document.getElementById('approval-route-description');
        const activeInput = document.getElementById('approval-route-active');
        const stepsContainer = document.getElementById('approval-route-steps');

        if (!modal || !title || !idInput || !nameInput || !descInput || !activeInput || !stepsContainer) {
            return;
        }

        stepsContainer.innerHTML = '';

        if (route) {
            editingRouteId = route.id;
            title.textContent = 'Approval routeEdit';
            idInput.value = String(route.id);
            nameInput.value = route.name || '';
            descInput.value = route.description || '';
            activeInput.checked = Number(route.is_active || 0) === 1;
            const steps = Array.isArray(route.steps) ? route.steps : [];
            if (steps.length) {
                steps.forEach((step) => addApprovalRouteStepRow(step));
            } else {
                addApprovalRouteStepRow({});
            }
        } else {
            editingRouteId = null;
            title.textContent = 'New approval route';
            idInput.value = '';
            nameInput.value = '';
            descInput.value = '';
            activeInput.checked = true;
            addApprovalRouteStepRow({});
        }

        const bsModal = new bootstrap.Modal(modal);
        bsModal.show();
    }

    function addApprovalRouteStepRow(step = {}) {
        const container = document.getElementById('approval-route-steps');
        if (!container) {
            return;
        }

        const wrapper = document.createElement('div');
        wrapper.className = 'border rounded p-2 approval-route-step-row';
        wrapper.innerHTML = `
            <div class="row g-2 align-items-end">
                <div class="col-md-2">
                    <label class="form-label small">順序</label>
                    <input type="text" class="form-control form-control-sm approval-step-order" value="1" readonly>
                </div>
                <div class="col-md-4">
                    <label class="form-label small">ステップ名</label>
                    <input type="text" class="form-control form-control-sm approval-step-name" placeholder="${t('departments.approvalStep.placeholder', {}, 'Example: Department manager approval')}">
                </div>
                <div class="col-md-3">
                    <label class="form-label small">承認者タイプ</label>
                    <select class="form-select form-select-sm approval-step-type">
                        <option value="admin">administrator</option>
                        <option value="user">特定ユーザー</option>
                    </select>
                </div>
                <div class="col-md-3 approval-step-user-wrap">
                    <label class="form-label small">承認ユーザー</label>
                    <select class="form-select form-select-sm approval-step-user">
                        <option value="">選択してください</option>
                    </select>
                </div>
                <div class="col-12 text-end">
                    <button type="button" class="btn btn-sm btn-outline-danger approval-step-remove">
                        <i class="fas fa-trash"></i> ステップDelete
                    </button>
                </div>
            </div>
        `;

        container.appendChild(wrapper);

        const nameInput = wrapper.querySelector('.approval-step-name');
        const typeSelect = wrapper.querySelector('.approval-step-type');
        const userSelect = wrapper.querySelector('.approval-step-user');
        const userWrap = wrapper.querySelector('.approval-step-user-wrap');
        const removeBtn = wrapper.querySelector('.approval-step-remove');

        approverCandidates.forEach((user) => {
            const option = document.createElement('option');
            option.value = user.id;
            option.textContent = `${user.username}${user.full_name ? ` (${user.full_name})` : ''} / ${user.role}`;
            userSelect.appendChild(option);
        });

        nameInput.value = step.step_name || '';
        typeSelect.value = step.approver_type || 'admin';
        if (step.approver_user_id) {
            userSelect.value = String(step.approver_user_id);
        }

        const refreshVisibility = () => {
            userWrap.style.display = typeSelect.value === 'user' ? 'block' : 'none';
            if (typeSelect.value !== 'user') {
                userSelect.value = '';
            }
        };
        typeSelect.addEventListener('change', refreshVisibility);
        refreshVisibility();

        removeBtn.addEventListener('click', () => {
            wrapper.remove();
            reindexApprovalRouteSteps();
        });

        reindexApprovalRouteSteps();
    }

    function reindexApprovalRouteSteps() {
        const rows = document.querySelectorAll('.approval-route-step-row');
        rows.forEach((row, index) => {
            const orderInput = row.querySelector('.approval-step-order');
            if (orderInput) {
                orderInput.value = String(index + 1);
            }
        });
    }

    async function saveApprovalRoute() {
        if (!canManageDepartments()) {
            alert('Approval routeの追加・Editはadministratorのみ実行できます。');
            return;
        }

        const name = (document.getElementById('approval-route-name')?.value || '').trim();
        const description = (document.getElementById('approval-route-description')?.value || '').trim();
        const isActive = document.getElementById('approval-route-active')?.checked ? 1 : 0;
        const routeId = editingRouteId;

        if (!name) {
            alert('route nameを入力してください。');
            return;
        }

        const rows = Array.from(document.querySelectorAll('.approval-route-step-row'));
        if (!rows.length) {
            alert('Approval stepを1subject以上設定してください。');
            return;
        }

        const steps = [];
        for (let i = 0; i < rows.length; i += 1) {
            const row = rows[i];
            const type = row.querySelector('.approval-step-type')?.value || 'admin';
            const stepName = (row.querySelector('.approval-step-name')?.value || '').trim();
            const userIdRaw = row.querySelector('.approval-step-user')?.value || '';

            if (type === 'user' && !userIdRaw) {
                alert(`ステップ${i + 1}は承認ユーザーを選択してください。`);
                return;
            }

            steps.push({
                step_name: stepName || null,
                approver_type: type,
                approver_user_id: type === 'user' ? Number(userIdRaw) : null
            });
        }

        const payload = { name, description, is_active: isActive, steps };
        try {
            if (routeId) {
                await API.call(`approval-routes/${routeId}`, 'PUT', payload);
            } else {
                await API.call('approval-routes', 'POST', payload);
            }

            bootstrap.Modal.getInstance(document.getElementById('approval-route-modal')).hide();
            await loadApprovalRoutes();
            await loadDepartments();
        } catch (error) {
            alert('Approval routeのSaveに失敗しました: ' + error.message);
        }
    }

    /**
     * 組織作成/Editmodalを開く
     */
    async function openDepartmentModal(department = null) {
        if (!canManageDepartments()) {
            return;
        }

        const modal = document.getElementById('department-modal');
        const title = document.getElementById('department-modal-title');
        const nameInput = document.getElementById('department-name');
        const descInput = document.getElementById('department-description');
        const parentSelect = document.getElementById('department-parent');
        const routeSelect = document.getElementById('department-approval-route');

        if (department) {
            // Editmode
            title.textContent = '組織Edit';
            nameInput.value = department.name;
            descInput.value = department.description || '';
            editingDepartmentId = department.id;
            await populateDepartmentParentOptions(department.parent_id || null, department.id);
            populateDepartmentApprovalRouteOptions(department.approval_route_id || null);
            if (parentSelect) {
                parentSelect.value = department.parent_id ? String(department.parent_id) : '';
            }
            if (routeSelect) {
                routeSelect.value = department.approval_route_id ? String(department.approval_route_id) : '';
            }
        } else {
            // Newmode
            title.textContent = 'new organization';
            nameInput.value = '';
            descInput.value = '';
            editingDepartmentId = null;
            await populateDepartmentParentOptions(null, null);
            populateDepartmentApprovalRouteOptions(null);
            if (parentSelect) {
                parentSelect.value = '';
            }
            if (routeSelect) {
                routeSelect.value = '';
            }
        }

        // modalをdisplay
        const bsModal = new bootstrap.Modal(modal);
        bsModal.show();
    }

    /**
     * Work type creation/edit modalを開く
     */
    function openTaskModal(task = null) {
        if (!canManageTaskTypes()) {
            return;
        }

        if (!currentDepartmentId) {
            alert('組織を選択してください。');
            return;
        }

        const modal = document.getElementById('task-modal');
        const title = document.getElementById('task-modal-title');
        const nameInput = document.getElementById('task-name');
        const descInput = document.getElementById('task-description');

        if (task) {
            // Editmode
            title.textContent = 'Task typeEdit';
            nameInput.value = task.name;
            descInput.value = task.description || '';
            editingTaskId = task.id;
        } else {
            // Newmode
            title.textContent = '新規Task type';
            nameInput.value = '';
            descInput.value = '';
            editingTaskId = null;
        }

        // modalをdisplay
        const bsModal = new bootstrap.Modal(modal);
        bsModal.show();
    }

    /**
     * 組織Deleteのconfirmation
     */
    function confirmDeleteDepartment(departmentId, departmentName) {
        if (!canManageDepartments()) {
            alert('組織のDeleteはadministratorのみ実行できます。');
            return;
        }

        const modal = document.getElementById('confirm-modal');
        const title = document.getElementById('confirm-modal-title');
        const body = document.getElementById('confirm-modal-body');
        const confirmBtn = document.getElementById('btn-confirm');

        title.textContent = '組織Deleteのconfirmation';
        body.textContent = `組織「${departmentName}」をDeleteします。関連するすべてのTask typeもDeleteされます。よろしいですか？`;

        // confirmationボタンのイベントリスナーをClear
        confirmBtn.replaceWith(confirmBtn.cloneNode(true));
        document.getElementById('btn-confirm').addEventListener('click', async () => {
            try {
                await API.call(`departments/${departmentId}`, 'DELETE');
                bootstrap.Modal.getInstance(modal).hide();
                if (currentDepartmentId == departmentId) {
                    currentDepartmentId = null;
                    document.getElementById('no-department-selected').style.display = 'block';
                    document.getElementById('tasks-container').style.display = 'none';
                    renderDepartmentProgress(null);
                }
                loadDepartments();
            } catch (error) {
                console.error('組織DeleteError:', error);
                alert('組織のDeleteに失敗しました: ' + error.message);
            }
        });

        // modalをdisplay
        const bsModal = new bootstrap.Modal(modal);
        bsModal.show();
    }

    /**
     * Task typeDeleteのconfirmation
     */
    function confirmDeleteTask(taskId, taskName) {
        if (!canManageTaskTypes()) {
            alert('Task typeのDeleteはadministratorまたはeditorのみ実行できます。');
            return;
        }

        const modal = document.getElementById('confirm-modal');
        const title = document.getElementById('confirm-modal-title');
        const body = document.getElementById('confirm-modal-body');
        const confirmBtn = document.getElementById('btn-confirm');

        title.textContent = 'Task typeDeleteのconfirmation';
        body.textContent = `Task type「${taskName}」をDeleteします。よろしいですか？`;

        // confirmationボタンのイベントリスナーをClear
        confirmBtn.replaceWith(confirmBtn.cloneNode(true));
        document.getElementById('btn-confirm').addEventListener('click', async () => {
            try {
                await API.call(`tasks/${taskId}`, 'DELETE');
                bootstrap.Modal.getInstance(modal).hide();
                loadTasks(currentDepartmentId);
            } catch (error) {
                console.error('Task typeDeleteError:', error);
                alert('Task typeのDeleteに失敗しました: ' + error.message);
            }
        });

        // modalをdisplay
        const bsModal = new bootstrap.Modal(modal);
        bsModal.show();
    }

    /**
     * 組織をSave
     */
    async function saveDepartment() {
        if (!canManageDepartments()) {
            alert('組織の追加・Editはadministratorのみ実行できます。');
            return;
        }

        const nameInput = document.getElementById('department-name');
        const descInput = document.getElementById('department-description');
        const parentSelect = document.getElementById('department-parent');
        const routeSelect = document.getElementById('department-approval-route');

        // バリデーション
        if (!nameInput.value.trim()) {
            alert('Organization nameを入力してください。');
            return;
        }

        const data = {
            name: nameInput.value.trim(),
            description: descInput.value.trim(),
            parent_id: parentSelect && parentSelect.value ? Number(parentSelect.value) : null,
            approval_route_id: routeSelect && routeSelect.value ? Number(routeSelect.value) : null
        };

        try {
            if (editingDepartmentId) {
                // update
                await API.call(`departments/${editingDepartmentId}`, 'PUT', data);
            } else {
                // New
                await API.call('departments', 'POST', data);
            }

            // modalをclose
            bootstrap.Modal.getInstance(document.getElementById('department-modal')).hide();

            // 組織一覧を再読み込み
            loadDepartments();
        } catch (error) {
            console.error('組織SaveError:', error);
            alert('組織のSaveに失敗しました: ' + error.message);
        }
    }

    /**
     * Task typeをSave
     */
    async function saveTask() {
        if (!canManageTaskTypes()) {
            alert('Task typeの追加・Editはadministratorまたはeditorのみ実行できます。');
            return;
        }

        const nameInput = document.getElementById('task-name');
        const descInput = document.getElementById('task-description');

        // バリデーション
        if (!nameInput.value.trim()) {
            alert('work type nameを入力してください。');
            return;
        }

        if (!currentDepartmentId) {
            alert('組織を選択してください。');
            return;
        }

        const data = {
            name: nameInput.value.trim(),
            description: descInput.value.trim(),
            department_id: currentDepartmentId
        };

        try {
            if (editingTaskId) {
                // update
                await API.call(`tasks/${editingTaskId}`, 'PUT', data);
            } else {
                // New
                await API.call('tasks', 'POST', data);
            }

            // modalをclose
            bootstrap.Modal.getInstance(document.getElementById('task-modal')).hide();

            // Task type一覧を再読み込み
            loadTasks(currentDepartmentId);
        } catch (error) {
            console.error('Task typeSaveError:', error);
            alert('Task typeのSaveに失敗しました: ' + error.message);
        }
    }

    /**
     * HTMLエスケープ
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

    // イベントリスナー登録
    function setupEventListeners() {
        // ナビゲーションのDepartmentsLink
        document.getElementById('nav-departments').addEventListener('click', (e) => {
            e.preventDefault();
            window.resetEditorWorkspace?.();
            window.setAppScreenMode?.('departments');
            document.getElementById('projects-container').style.display = 'none';
            document.getElementById('departments-container').style.display = 'block';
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
            loadDepartments();
            updateSkillMapExportPanel();
            translateDepartmentsTree();
        });

        // new organizationボタン
        document.getElementById('btn-new-department').addEventListener('click', () => {
            openDepartmentModal();
        });

        const exportCsvBtn = document.getElementById('btn-export-departments-csv-template');
        if (exportCsvBtn) {
            exportCsvBtn.addEventListener('click', () => {
                exportDepartmentsCsvTemplate();
            });
        }

        const importCsvBtn = document.getElementById('btn-import-departments-csv');
        const importCsvInput = document.getElementById('departments-csv-file');
        if (importCsvBtn && importCsvInput) {
            importCsvBtn.addEventListener('click', () => {
                importCsvInput.value = '';
                importCsvInput.click();
            });
            importCsvInput.addEventListener('change', async () => {
                const file = importCsvInput.files && importCsvInput.files[0] ? importCsvInput.files[0] : null;
                if (!file) {
                    return;
                }
                await importDepartmentsCsv(file);
                importCsvInput.value = '';
            });
        }

        // 新規Task typeボタン
        document.getElementById('btn-new-task').addEventListener('click', () => {
            openTaskModal();
        });

        // 組織Saveボタン
        document.getElementById('btn-save-department').addEventListener('click', () => {
            saveDepartment();
        });

        // Task typeSaveボタン
        document.getElementById('btn-save-task').addEventListener('click', () => {
            saveTask();
        });

        const saveCompanySettingBtn = document.getElementById('btn-save-company-approval-setting');
        if (saveCompanySettingBtn) {
            saveCompanySettingBtn.addEventListener('click', () => {
                saveCompanyApprovalSettings();
            });
        }

        const newRouteBtn = document.getElementById('btn-new-approval-route');
        if (newRouteBtn) {
            newRouteBtn.addEventListener('click', () => {
                openApprovalRouteModal();
            });
        }

        const addRouteStepBtn = document.getElementById('btn-add-approval-route-step');
        if (addRouteStepBtn) {
            addRouteStepBtn.addEventListener('click', () => {
                addApprovalRouteStepRow({});
            });
        }

        const saveRouteBtn = document.getElementById('btn-save-approval-route');
        if (saveRouteBtn) {
            saveRouteBtn.addEventListener('click', () => {
                saveApprovalRoute();
            });
        }

        const skillMapMonth = document.getElementById('department-skillmap-month');
        if (skillMapMonth) {
            if (!normalizeMonthValue(skillMapMonth.value)) {
                skillMapMonth.value = currentMonthValue();
            }
            skillMapMonth.addEventListener('change', () => {
                updateSkillMapExportPanel();
            translateDepartmentsTree();
            });
        }

        const exportSkillMapBtn = document.getElementById('btn-department-skillmap-export');
        if (exportSkillMapBtn) {
            exportSkillMapBtn.addEventListener('click', async () => {
                await exportSelectedDepartmentSkillMap();
            });
        }

        window.addEventListener('app-language-changed', async () => {
            const container = document.getElementById('departments-container');
            if (container && container.style.display !== 'none') {
                await loadDepartments();
            } else {
                translateDepartmentsTree();
            }
        });
    }

    // 公開API
    return {
        loadDepartments,
        setupEventListeners
    };
})();
