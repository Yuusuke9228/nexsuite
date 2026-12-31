/**
 * Training（スキルマップ / acquisition analysis / OJT計画）モジュール
 */
const Skills = (function () {
    const feedback = (key, fallback) => window.AppI18n?.t?.('skills.feedback.' + key, {}, fallback) || fallback;
    let departments = [];
    let maps = [];
    let currentDepartmentId = null;
    let currentMap = null;
    let progressData = null;

    let ojtPlans = [];
    let currentPlanId = null;
    let currentPlanTasks = [];
    let members = [];
    let progressAsOfMonth = '';
    let selectedAnalysisUserId = null;

    let progressTargetUserId = null;
    let bulkSections = [];
    let bulkDirtyEntries = new Map();

    function getPreferredSkillDepartmentId() {
        const user = (typeof Auth !== 'undefined' && typeof Auth.getCurrentUser === 'function') ? Auth.getCurrentUser() : null;
        const candidates = [
            user?.primary_department_id,
            user?.department_id,
            ...(Array.isArray(user?.department_ids) ? user.department_ids : [])
        ];
        for (const candidate of candidates) {
            const normalized = Number(candidate || 0);
            if (normalized > 0) {
                return normalized;
            }
        }
        return null;
    }

    function resolveSkillDepartmentSelection(list, previousValue = '', preferredDepartmentId = null, forcePreferred = false) {
        const all = Array.isArray(list) ? list : [];
        const normalizedPrevious = String(previousValue || '').trim();
        const normalizedPreferred = String(preferredDepartmentId || '').trim();
        const availableIds = new Set(all.map((department) => String(department?.id || '').trim()).filter(Boolean));

        if (forcePreferred && normalizedPreferred && availableIds.has(normalizedPreferred)) {
            return normalizedPreferred;
        }
        if (normalizedPrevious && availableIds.has(normalizedPrevious)) {
            return normalizedPrevious;
        }
        if (normalizedPreferred && availableIds.has(normalizedPreferred)) {
            return normalizedPreferred;
        }
        return all.length ? String(all[0].id) : '';
    }

    function isSkillDepartmentAccessError(error) {
        const message = String(error?.message || error || '');
        return /authority|Viewするauthority|Editするauthority/.test(message);
    }

    async function restorePreferredSkillDepartmentAfterError(error) {
        if (Auth?.isAdmin?.() || !isSkillDepartmentAccessError(error)) {
            return false;
        }

        const preferredDepartmentId = getPreferredSkillDepartmentId();
        const select = document.getElementById('skill-department-filter');
        if (!preferredDepartmentId || !select) {
            return false;
        }

        const preferredValue = String(preferredDepartmentId);
        if (!Array.from(select.options || []).some((option) => option.value === preferredValue)) {
            return false;
        }

        if (String(select.value || '') === preferredValue && Number(currentDepartmentId || 0) === preferredDepartmentId) {
            return false;
        }

        currentDepartmentId = preferredDepartmentId;
        currentMap = null;
        currentPlanId = null;
        select.value = preferredValue;
        await loadMaps();
        await loadOjtPlans();
        showToast('authorityのある自組織へ戻しました。');
        return true;
    }

    function translateSkillsTree() {
        window.AppI18n?.translateTree?.(document.getElementById('skills-container') || document.body);
    }

    function canWrite() {
        const user = (typeof Auth !== 'undefined' && typeof Auth.getCurrentUser === 'function') ? Auth.getCurrentUser() : null;
        const role = String(user?.role || '');
        return role === 'admin' || role === 'editor';
    }

    function canManageCsvImports() {
        return !!(typeof Auth !== 'undefined' && typeof Auth.isAdmin === 'function' && Auth.isAdmin());
    }

    function getSelectedAsOfMonth() {
        const input = document.getElementById('skill-analysis-month');
        const month = normalizeMonth(input?.value || progressAsOfMonth || currentMap?.version_month || '');
        if (input && month && input.value !== month) {
            input.value = month;
        }
        if (month) {
            progressAsOfMonth = month;
            return month;
        }
        const fallback = formatMonthInput(new Date());
        if (input) {
            input.value = fallback;
        }
        progressAsOfMonth = fallback;
        return fallback;
    }

    function applyCsvImportPermissions() {
        const canManage = canManageCsvImports();
        ['btn-export-skill-csv-template', 'btn-import-skill-csv'].forEach((id) => {
            const el = document.getElementById(id);
            if (el) {
                el.style.display = '';
                el.disabled = !canManage;
                const defaultTitle = el.ariaLabel || el.title || '';
                el.title = canManage ? defaultTitle : 'administratorのみ実行できます';
            }
        });
    }

    function showSkills() {
        window.resetEditorWorkspace?.();
        window.setAppScreenMode?.('skills');
        hideOtherContainers();
        const container = document.getElementById('skills-container');
        if (container) {
            container.style.display = 'block';
        }
        applyCsvImportPermissions();
        loadBootstrap({ forcePreferredDepartment: true });
    }

    function hideOtherContainers() {
        const ids = [
            'projects-container',
            'departments-container',
            'project-editor-container',
            'users-container',
            'plan-board-container',
            'dashboard-container',
            'skill-resources-container',
            'notifications-container',
            'system-settings-container'
        ];
        ids.forEach((id) => {
            const el = document.getElementById(id);
            if (el) {
                el.style.display = 'none';
            }
        });
    }

    async function loadBootstrap(options = {}) {
        try {
            applyCsvImportPermissions();
            await loadDepartments(!!options.forcePreferredDepartment);
            await loadMaps();
            await loadOjtPlans();
            translateSkillsTree();
        } catch (error) {
            alert((feedback('load', 'Could not load data')) + ': ' + (error.message || error));
        }
    }

    async function loadDepartments(forcePreferredDepartment = false) {
        departments = await API.call('departments');
        if (!Array.isArray(departments)) {
            departments = [];
        }

        const select = document.getElementById('skill-department-filter');
        if (!select) {
            return;
        }

        const prev = select.value;
        select.innerHTML = '';
        departments.forEach((department) => {
            const option = document.createElement('option');
            option.value = String(department.id);
            option.textContent = department.name;
            select.appendChild(option);
        });

        const preferredDepartmentId = getPreferredSkillDepartmentId();
        select.value = resolveSkillDepartmentSelection(
            departments,
            prev,
            preferredDepartmentId,
            forcePreferredDepartment
        );

        currentDepartmentId = Number(select.value || 0) || null;
    }

    async function loadMaps() {
        const filter = document.getElementById('skill-department-filter');
        currentDepartmentId = Number(filter?.value || currentDepartmentId || 0) || null;

        const query = {};
        if (currentDepartmentId) {
            query.department_id = currentDepartmentId;
        }

        try {
            maps = await API.call('skill-maps', 'GET', query);
        } catch (error) {
            const restored = await restorePreferredSkillDepartmentAfterError(error);
            if (restored) {
                return;
            }
            throw error;
        }
        if (!Array.isArray(maps)) {
            maps = [];
        }

        renderMapList();

        if (!maps.length) {
            currentMap = null;
            renderMapDetail(null);
            renderProgress(null);
            populateSkillItemOptions([]);
            await loadBulkProgressScope();
            return;
        }

        const found = currentMap ? maps.find((m) => Number(m.id) === Number(currentMap.id)) : null;
        const pick = found || maps.find((m) => Number(m.is_current || 0) === 1) || maps[0];
        await selectMap(Number(pick.id));
    }

    function renderMapList() {
        const list = document.getElementById('skill-map-list');
        const empty = document.getElementById('skill-map-empty');
        if (!list || !empty) {
            return;
        }

        list.innerHTML = '';
        if (!maps.length) {
            empty.style.display = 'block';
            return;
        }

        empty.style.display = 'none';
        maps.forEach((map) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'list-group-item list-group-item-action skill-map-row';
            if (currentMap && Number(currentMap.id) === Number(map.id)) {
                button.classList.add('active');
            }
            button.innerHTML = `
                <div class="d-flex justify-content-between align-items-center">
                    <strong>${escapeHtml(map.title || '')}</strong>
                    <span class="badge bg-light text-dark">${escapeHtml(map.version_month || '-')}</span>
                </div>
                <div class="small mt-1">項目 ${Number(map.item_count || 0)} / ${Number(map.department_name ? 1 : 0)}組織</div>
            `;
            button.addEventListener('click', async () => {
                await selectMap(Number(map.id));
            });
            list.appendChild(button);
        });
        translateSkillsTree();
    }

    async function selectMap(mapId) {
        if (!mapId) {
            return;
        }
        try {
            currentMap = await API.call(`skill-maps/${mapId}`);
            progressAsOfMonth = normalizeMonth(progressAsOfMonth || currentMap?.version_month || '') || formatMonthInput(new Date());
            members = Array.isArray(currentMap?.members) ? currentMap.members : [];
            renderMapList();
            renderMapDetail(currentMap);
            await loadProgress();
            await loadBulkProgressScope();
            await loadOjtPlans();
            translateSkillsTree();
        } catch (error) {
            alert((feedback('load', 'Could not load data')) + ': ' + (error.message || error));
        }
    }

    function renderMapDetail(map) {
        const title = document.getElementById('skill-map-title');
        const month = document.getElementById('skill-map-version-month');
        const status = document.getElementById('skill-map-status');
        const note = document.getElementById('skill-map-note');
        const current = document.getElementById('skill-map-current');
        const guidance = document.getElementById('skill-map-guidance');
        const saveMapBtn = document.getElementById('btn-save-skill-map');
        const deleteMapBtn = document.getElementById('btn-delete-skill-map');

        if (!title || !month || !status || !note || !current) {
            return;
        }

        if (!map) {
            title.value = '';
            month.value = formatMonthInput(new Date());
            month.disabled = false;
            status.value = 'active';
            note.value = '';
            current.checked = true;
            renderCategoryEditor([]);
            renderHistory([]);
            if (guidance) {
                guidance.textContent = '新しい月は「New skill map」で作成します。年月を変えて過去版を転用するのではなく、新しい版を増やしてください。';
            }
            if (saveMapBtn) saveMapBtn.disabled = true;
            if (deleteMapBtn) deleteMapBtn.disabled = true;
            return;
        }

        title.value = map.title || '';
        month.value = map.version_month || formatMonthInput(new Date());
        month.disabled = true;
        const analyticsMonthInput = document.getElementById('skill-analysis-month');
        if (analyticsMonthInput && !normalizeMonth(analyticsMonthInput.value || '')) {
            analyticsMonthInput.value = map.version_month || formatMonthInput(new Date());
        }
        status.value = map.status || 'active';
        note.value = map.note || '';
        current.checked = Number(map.is_current || 0) === 1;
        renderCategoryEditor(Array.isArray(map.categories) ? map.categories : []);
        renderHistory(Array.isArray(map.history) ? map.history : []);
        if (guidance) {
            guidance.textContent = `display中は ${map.version_month || '-'} 版です。新しい月へupdateしたい場合は「New skill map」でこの版をDuplicateして、次月版としてSaveしてください。`;
        }

        const writable = canWrite();
        if (saveMapBtn) saveMapBtn.disabled = !writable;
        if (deleteMapBtn) deleteMapBtn.disabled = !writable;
        translateSkillsTree();
    }

    function renderCategoryEditor(categories) {
        const container = document.getElementById('skill-categories-editor');
        if (!container) {
            return;
        }

        container.innerHTML = '';
        if (!categories.length) {
            container.innerHTML = '<div class="text-muted small">カテゴリを追加してください。</div>';
            return;
        }

        categories.forEach((category, index) => {
            container.appendChild(buildCategoryCard(category, index));
        });
    }

    function buildCategoryCard(category, categoryIndex) {
        const wrapper = document.createElement('div');
        wrapper.className = 'card mb-3 skill-category-card';
        wrapper.dataset.categoryId = String(category.id || '');
        const resourceSummary = category?.resource_summary || null;
        const canOpenResourcePage = Number(currentMap?.id || 0) > 0 && Number(category?.id || 0) > 0;
        const resourceButtonLabel = resourceSummary
            ? `Related materials ${Number(resourceSummary.total_count || 0)}`
            : 'Related materials 0';
        const resourceButtonTitle = resourceSummary
            ? `manual ${Number(resourceSummary.project_count || 0)} / knowledge ${Number(resourceSummary.knowledge_count || 0)} / Task type ${Number(resourceSummary.task_type_count || 0)}`
            : 'Save済みのlarge項目でRelated materialsをconfirmationできます';
        wrapper.innerHTML = `
            <div class="card-header d-flex justify-content-between align-items-center gap-2">
                <div class="d-flex align-items-center gap-2 flex-grow-1">
                    <span class="text-muted small">large項目</span>
                    <input type="text" class="form-control form-control-sm skill-category-name" value="${escapeHtml(category.name || '')}" placeholder="例: 動画manual運用">
                </div>
                <div class="d-flex align-items-center gap-2">
                    <button type="button" class="btn btn-sm btn-outline-info skill-category-resource-link" ${canOpenResourcePage ? '' : 'disabled'} title="${escapeHtml(resourceButtonTitle)}">
                        <i class="fas fa-book-bookmark"></i> ${escapeHtml(resourceButtonLabel)}
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-danger skill-category-remove"><i class="fas fa-trash"></i></button>
                </div>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-2">
                        <thead>
                            <tr>
                                <th style="min-width: 180px;">small項目</th>
                                <th style="width: 90px;">難易度</th>
                                <th style="width: 110px;">習得計数</th>
                                <th>説明</th>
                                <th style="width: 60px;">Delete</th>
                            </tr>
                        </thead>
                        <tbody class="skill-items-body"></tbody>
                    </table>
                </div>
                <button type="button" class="btn btn-sm btn-outline-secondary skill-item-add"><i class="fas fa-plus"></i> small項目追加</button>
            </div>
        `;

        const body = wrapper.querySelector('.skill-items-body');
        const items = Array.isArray(category.items) ? category.items : [];
        if (items.length) {
            items.forEach((item, itemIndex) => body.appendChild(buildItemRow(item, itemIndex)));
        }

        wrapper.querySelector('.skill-item-add').addEventListener('click', () => {
            body.appendChild(buildItemRow({ difficulty: 1, target_count: 1 }, body.children.length));
        });

        wrapper.querySelector('.skill-category-resource-link')?.addEventListener('click', () => {
            openCategoryResourceTab(category);
        });

        wrapper.querySelector('.skill-category-remove').addEventListener('click', () => {
            wrapper.remove();
        });

        return wrapper;
    }

    function buildItemRow(item, itemIndex) {
        const row = document.createElement('tr');
        row.dataset.itemId = String(item.id || '');
        row.innerHTML = `
            <td>
                <input type="text" class="form-control form-control-sm skill-item-name" value="${escapeHtml(item.name || '')}" placeholder="例: Subtitles設定">
            </td>
            <td>
                <select class="form-select form-select-sm skill-item-difficulty">
                    ${[1, 2, 3, 4, 5].map((n) => `<option value="${n}" ${Number(item.difficulty || 1) === n ? 'selected' : ''}>${n}</option>`).join('')}
                </select>
            </td>
            <td>
                <input type="number" class="form-control form-control-sm skill-item-target" value="${Number(item.target_count || 1)}" min="0" max="999" step="1">
            </td>
            <td>
                <input type="text" class="form-control form-control-sm skill-item-description" value="${escapeHtml(item.description || '')}" placeholder="運用memoや評価基準">
            </td>
            <td>
                <button type="button" class="btn btn-sm btn-outline-danger skill-item-remove"><i class="fas fa-times"></i></button>
            </td>
        `;

        row.querySelector('.skill-item-remove').addEventListener('click', () => row.remove());
        return row;
    }

    function openCategoryResourceTab(category) {
        const mapId = Number(currentMap?.id || 0) || 0;
        const categoryId = Number(category?.id || 0) || 0;
        if (mapId <= 0 || categoryId <= 0) {
            alert(feedback('materials', 'Save the category first.'));
            return;
        }

        const url = new URL(window.location.href);
        url.searchParams.delete('edit');
        url.searchParams.delete('fullscreen');
        url.searchParams.set('screen', 'skill-resources');
        url.searchParams.set('map_id', String(mapId));
        url.searchParams.set('category_id', String(categoryId));
        window.open(url.toString(), '_blank', 'noopener');
    }

    function collectCategories() {
        const container = document.getElementById('skill-categories-editor');
        if (!container) {
            return [];
        }

        const cards = Array.from(container.querySelectorAll('.skill-category-card'));
        const categories = [];

        cards.forEach((card, cIndex) => {
            const name = (card.querySelector('.skill-category-name')?.value || '').trim();
            if (!name) {
                return;
            }

            const items = [];
            card.querySelectorAll('.skill-items-body tr').forEach((row, iIndex) => {
                const itemName = (row.querySelector('.skill-item-name')?.value || '').trim();
                if (!itemName) {
                    return;
                }
                items.push({
                    id: Number(row.dataset.itemId || 0) || null,
                    name: itemName,
                    difficulty: Number(row.querySelector('.skill-item-difficulty')?.value || 1),
                    target_count: Number(row.querySelector('.skill-item-target')?.value || 0),
                    description: (row.querySelector('.skill-item-description')?.value || '').trim() || null,
                    sort_order: iIndex + 1
                });
            });

            categories.push({
                id: Number(card.dataset.categoryId || 0) || null,
                name,
                sort_order: cIndex + 1,
                items
            });
        });

        return categories;
    }

    function renderHistory(history) {
        const list = document.getElementById('skill-map-history-list');
        if (!list) {
            return;
        }

        if (!history.length) {
            list.innerHTML = '<div class="text-muted">履歴はまだありません。</div>';
            return;
        }

        list.innerHTML = history.map((row) => `
            <div class="list-group-item d-flex justify-content-between align-items-center">
                <div>
                    <strong>${escapeHtml(row.snapshot_month || '-')}</strong>
                    <div class="small text-muted">${escapeHtml(row.created_by_name || '-')} / ${escapeHtml(formatDateTime(row.created_at))}</div>
                </div>
            </div>
        `).join('');
    }

    async function saveMapMeta() {
        if (!currentMap || !canWrite()) {
            return;
        }

        try {
            const payload = {
                title: document.getElementById('skill-map-title')?.value?.trim(),
                version_month: document.getElementById('skill-map-version-month')?.value || null,
                status: document.getElementById('skill-map-status')?.value || 'active',
                note: document.getElementById('skill-map-note')?.value?.trim() || null,
                is_current: document.getElementById('skill-map-current')?.checked ? 1 : 0
            };
            const res = await API.call(`skill-maps/${currentMap.id}`, 'PUT', payload);
            if (res?.message) {
                showToast(res.message);
            }
            await loadMaps();
        } catch (error) {
            alert((feedback('save', 'Could not save changes')) + ': ' + (error.message || error));
        }
    }

    async function saveMapItems() {
        if (!currentMap || !canWrite()) {
            return;
        }

        const categories = collectCategories();
        if (!categories.length) {
            alert(feedback('category', 'Add at least one category.'));
            return;
        }

        try {
            const res = await API.call(`skill-maps/${currentMap.id}/items`, 'POST', { categories });
            if (res?.message) {
                showToast(res.message);
            }
            await selectMap(currentMap.id);
        } catch (error) {
            alert((feedback('save', 'Could not save changes')) + ': ' + (error.message || error));
        }
    }

    async function createMap() {
        if (!canWrite()) {
            alert(feedback('write', 'Only administrators and editors can make changes.'));
            return;
        }

        const defaultMonth = currentMap?.version_month
            ? nextMonth(currentMap.version_month)
            : formatMonthInput(new Date());
        const month = prompt('作成するsubject年月を入力してください (YYYY-MM)', defaultMonth);
        if (month === null) {
            return;
        }
        const normalizedMonth = normalizeMonth(month);
        if (!normalizedMonth) {
            alert(feedback('month', 'Use YYYY-MM.'));
            return;
        }

        const title = prompt(
            '新しいスキルマップ名を入力してください',
            `${selectedDepartmentName()} スキルマップ ${normalizedMonth}`
        );
        if (!title) {
            return;
        }

        try {
            const payload = {
                department_id: currentDepartmentId,
                title: title.trim(),
                version_month: normalizedMonth,
                status: 'active',
                is_current: 1,
                clone_from_map_id: Number(currentMap?.id || 0) || null
            };
            const res = await API.call('skill-maps', 'POST', payload);
            if (res?.message) {
                showToast(res.message);
            }
            await loadMaps();
        } catch (error) {
            alert((feedback('save', 'Could not save changes')) + ': ' + (error.message || error));
        }
    }

    async function deleteCurrentMap() {
        if (!currentMap || !canWrite()) {
            return;
        }
        if (!confirm(`スキルマップ「${currentMap.title}」をDeleteしますか？`)) {
            return;
        }

        try {
            const res = await API.call(`skill-maps/${currentMap.id}`, 'DELETE');
            if (res?.message) {
                showToast(res.message);
            }
            currentMap = null;
            await loadMaps();
        } catch (error) {
            alert((feedback('remove', 'Could not delete the item')) + ': ' + (error.message || error));
        }
    }

    async function createSnapshot() {
        if (!currentMap || !canWrite()) {
            return;
        }

        const month = prompt('履歴年月 (YYYY-MM)', document.getElementById('skill-map-version-month')?.value || formatMonthInput(new Date()));
        if (!month) {
            return;
        }

        try {
            const res = await API.call(`skill-maps/${currentMap.id}/snapshot`, 'POST', { snapshot_month: month });
            if (res?.message) {
                showToast(res.message);
            }
            await selectMap(currentMap.id);
        } catch (error) {
            alert((feedback('save', 'Could not save changes')) + ': ' + (error.message || error));
        }
    }

    async function syncToTaskTypes() {
        if (!currentMap || !canWrite()) {
            return;
        }

        if (!confirm('現在のSkill itemを組織のTask typeに転送しますか？（重複名は自動スキップ）')) {
            return;
        }

        try {
            const res = await API.call(`skill-maps/${currentMap.id}/sync-task-types`, 'POST', {
                department_id: currentDepartmentId
            });
            showToast(`転送完了: 追加 ${Number(res?.created_count || 0)} / 既存 ${Number(res?.skipped_count || 0)}`);
        } catch (error) {
            alert((feedback('export', 'Export failed')) + ': ' + (error.message || error));
        }
    }

    async function loadProgress() {
        if (!currentMap) {
            renderProgress(null);
            renderUserSkillProfile(null);
            return;
        }

        try {
            const asOfMonth = getSelectedAsOfMonth();
            progressData = await API.call('skill-progress', 'GET', {
                map_id: currentMap.id,
                department_id: currentDepartmentId,
                as_of_month: asOfMonth
            });
            renderProgress(progressData);
            populateSkillItemOptions(progressData?.items || []);
            populateMemberOptions(progressData?.users || []);
            await loadUserSkillProfile(selectedAnalysisUserId || progressData?.users?.[0]?.id || 0);
        } catch (error) {
            console.error('acquisition analysisの読み込みに失敗:', error);
            renderProgress(null);
            renderUserSkillProfile(null);
        }
    }

    function readBulkScopeOptions() {
        return {
            includeParents: !!document.getElementById('skill-bulk-include-parents')?.checked,
            includeChildren: !!document.getElementById('skill-bulk-include-children')?.checked
        };
    }

    function hasBulkDirtyChanges() {
        return bulkDirtyEntries.size > 0;
    }

    function confirmDiscardBulkChanges() {
        if (!hasBulkDirtyChanges()) {
            return true;
        }
        return confirm('Batch inputにUnsavedの変更があります。破棄してReloadしますか？');
    }

    function getRelatedDepartmentScope(list, departmentId, options = {}) {
        const includeParents = options.includeParents !== false;
        const includeChildren = options.includeChildren !== false;
        const all = Array.isArray(list) ? list : [];
        const currentId = Number(departmentId || 0);
        if (!currentId) {
            return [];
        }

        const byId = new Map();
        const childrenMap = new Map();
        all.forEach((department) => {
            const id = Number(department?.id || 0);
            if (!id) {
                return;
            }
            byId.set(id, department);
            const parentId = Number(department?.parent_id || 0);
            if (parentId > 0) {
                if (!childrenMap.has(parentId)) {
                    childrenMap.set(parentId, []);
                }
                childrenMap.get(parentId).push(department);
            }
        });

        const scope = [];
        const seen = new Set();
        const pushDepartment = (department, relation, depth) => {
            const id = Number(department?.id || 0);
            if (!id || seen.has(id)) {
                return;
            }
            seen.add(id);
            scope.push({
                id,
                name: department?.name || '組織',
                parent_id: Number(department?.parent_id || 0) || null,
                relation,
                depth: Number(depth || 0)
            });
        };

        const current = byId.get(currentId);
        if (!current) {
            return [];
        }

        pushDepartment(current, 'self', 0);

        if (includeParents) {
            let cursor = Number(current?.parent_id || 0);
            let depth = 1;
            while (cursor > 0 && byId.has(cursor)) {
                const department = byId.get(cursor);
                pushDepartment(department, 'parent', depth);
                cursor = Number(department?.parent_id || 0);
                depth += 1;
            }
        }

        if (includeChildren) {
            const queue = [{ id: currentId, depth: 1 }];
            while (queue.length) {
                const node = queue.shift();
                (childrenMap.get(Number(node?.id || 0)) || []).forEach((child) => {
                    const childId = Number(child?.id || 0);
                    if (!childId || seen.has(childId)) {
                        return;
                    }
                    pushDepartment(child, 'child', Number(node?.depth || 1));
                    queue.push({ id: childId, depth: Number(node?.depth || 1) + 1 });
                });
            }
        }

        return scope;
    }

    function formatBulkRelationLabel(relation, depth = 0) {
        if (relation === 'self') {
            return '現在の組織';
        }
        if (relation === 'parent') {
            return depth > 1 ? `parent organization（${depth}階層上）` : 'parent organization';
        }
        if (relation === 'child') {
            return depth > 1 ? `子組織（${depth}階層下）` : '子組織';
        }
        return '関連組織';
    }

    function sanitizeBulkAcquiredCount(value) {
        const normalized = Number.parseInt(String(value ?? '').trim(), 10);
        if (!Number.isFinite(normalized) || normalized < 0) {
            return 0;
        }
        return normalized;
    }

    async function loadBulkProgressScope() {
        const container = document.getElementById('skill-bulk-sections');
        if (!container) {
            return;
        }

        if (!currentDepartmentId) {
            bulkSections = [];
            bulkDirtyEntries = new Map();
            renderBulkScope([]);
            return;
        }

        container.innerHTML = '<div class="skill-bulk-empty">関連組織のスキルと所属ユーザーを読み込んでいます。</div>';

        const scope = getRelatedDepartmentScope(departments, currentDepartmentId, readBulkScopeOptions());
        const sections = await Promise.all(scope.map(async (department) => {
            try {
                const mapList = await API.call('skill-maps', 'GET', { department_id: department.id });
                const list = Array.isArray(mapList) ? mapList : [];
                const selectedMap = list.find((row) => Number(row?.is_current || 0) === 1) || list[0] || null;
                if (!selectedMap) {
                    return {
                        ...department,
                        status: 'no_map'
                    };
                }

                const [mapDetail, analytics] = await Promise.all([
                    (currentMap && Number(currentMap.id) === Number(selectedMap.id)) ? Promise.resolve(currentMap) : API.call(`skill-maps/${selectedMap.id}`),
                    (currentMap && Number(currentMap.id) === Number(selectedMap.id) && progressData)
                        ? Promise.resolve(progressData)
                        : API.call('skill-progress', 'GET', {
                            map_id: selectedMap.id,
                            department_id: department.id
                        })
                ]);

                return {
                    ...department,
                    status: 'ready',
                    map: mapDetail,
                    analytics
                };
            } catch (error) {
                return {
                    ...department,
                    status: 'error',
                    errorMessage: error?.message || String(error)
                };
            }
        }));

        bulkSections = sections;
        bulkDirtyEntries = new Map();
        renderBulkScope(sections);
    }

    function renderBulkScope(sections) {
        const container = document.getElementById('skill-bulk-sections');
        const summary = document.getElementById('skill-bulk-summary');
        if (!container || !summary) {
            return;
        }

        const rows = Array.isArray(sections) ? sections : [];
        if (!rows.length) {
            container.innerHTML = '<div class="skill-bulk-empty">subject組織を選択すると、関連組織のスキルBatch input表がdisplayされます。</div>';
            summary.textContent = '関連組織のスキルBatch input';
            updateBulkDirtySummary();
            translateSkillsTree();
            return;
        }

        const readySections = rows.filter((row) => row.status === 'ready');
        const totalUsers = readySections.reduce((sum, section) => {
            return sum + Number(Array.isArray(section?.analytics?.users) ? section.analytics.users.length : 0);
        }, 0);
        const totalItems = readySections.reduce((sum, section) => {
            const categories = Array.isArray(section?.map?.categories) ? section.map.categories : [];
            return sum + categories.reduce((itemSum, category) => itemSum + Number(Array.isArray(category?.items) ? category.items.length : 0), 0);
        }, 0);

        summary.textContent = `${rows.length}組織 / ${totalUsers}ユーザー / ${totalItems}Skill item`;
        container.innerHTML = rows.map((section) => buildBulkSectionMarkup(section)).join('');
        bindBulkSectionEvents();
        syncBulkSectionScrollbars();
        updateBulkDirtySummary();
        translateSkillsTree();
    }

    function buildBulkSectionMarkup(section) {
        const relationLabel = formatBulkRelationLabel(section?.relation, section?.depth);
        const title = escapeHtml(section?.name || '組織');
        const writable = canWrite();

        if (section?.status === 'error') {
            return `
                <section class="skill-bulk-section">
                    <div class="skill-bulk-section-header">
                        <div>
                            <div class="skill-bulk-section-title">
                                <span class="badge bg-light text-danger border">${escapeHtml(relationLabel)}</span>
                                <h3>${title}</h3>
                            </div>
                        </div>
                    </div>
                    <div class="skill-bulk-error">読み込みに失敗しました: ${escapeHtml(section?.errorMessage || '不明なError')}</div>
                </section>
            `;
        }

        if (section?.status === 'no_map') {
            return `
                <section class="skill-bulk-section">
                    <div class="skill-bulk-section-header">
                        <div>
                            <div class="skill-bulk-section-title">
                                <span class="badge bg-light text-secondary border">${escapeHtml(relationLabel)}</span>
                                <h3>${title}</h3>
                            </div>
                            <div class="skill-bulk-meta">
                                <span class="badge bg-light text-dark border">スキルマップ未作成</span>
                            </div>
                        </div>
                    </div>
                    <div class="skill-bulk-empty">この組織には現行スキルマップがありません。先にスキルマップを作成してください。</div>
                </section>
            `;
        }

        const users = Array.isArray(section?.analytics?.users) ? section.analytics.users : [];
        const categories = Array.isArray(section?.map?.categories) ? section.map.categories : [];
        const valueMap = {};
        users.forEach((user) => {
            (Array.isArray(user?.skills) ? user.skills : []).forEach((skill) => {
                valueMap[`${Number(user?.id || 0)}:${Number(skill?.item_id || 0)}`] = Number(skill?.acquired_count || 0);
            });
        });

        const memberPills = users.length
            ? `<div class="skill-bulk-members">${users.map((user) => `
                <span class="skill-bulk-member-pill">
                    <strong>${escapeHtml(user?.full_name || user?.username || '-')}</strong>
                    <span>${escapeHtml(user?.department_name || section?.name || '')}</span>
                </span>
            `).join('')}</div>`
            : '<div class="small text-muted mt-2">所属ユーザーがまだいません。</div>';

        const headerUsers = users.length ? users.map((user) => `
            <th>
                <div class="skill-bulk-user-head">
                    <strong>${escapeHtml(user?.full_name || user?.username || '-')}</strong>
                    <span>${escapeHtml(user?.department_name || section?.name || '')}</span>
                </div>
            </th>
        `).join('') : '<th class="text-muted text-center">ユーザー</th>';

        const rows = categories.map((category) => {
            const items = Array.isArray(category?.items) ? category.items : [];
            if (!items.length) {
                return `
                    <tr>
                        <td class="skill-bulk-sticky-category">
                            <div class="skill-bulk-category-cell">
                                <strong>${escapeHtml(category?.name || 'カテゴリ')}</strong>
                            </div>
                        </td>
                        <td class="skill-bulk-sticky skill-bulk-item-cell">
                            <strong>small項目Not set</strong>
                            <small>このlarge項目にはまだsmall項目がありません。</small>
                        </td>
                        <td class="skill-bulk-sticky-2 text-center">-</td>
                        <td class="skill-bulk-sticky-3 text-center">-</td>
                        <td class="skill-bulk-sticky-4">
                            <div class="skill-bulk-actions">
                                <button type="button" class="btn btn-sm btn-outline-secondary" disabled>全員=目標</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" disabled>全員=0</button>
                            </div>
                        </td>
                        <td class="text-muted text-center">ユーザーなし</td>
                    </tr>
                `;
            }

            const itemRows = items.map((item, itemIndex) => {
                const target = Number(item?.target_count || 0);
                const userCells = users.length
                    ? users.map((user) => {
                        const value = Number(valueMap[`${Number(user?.id || 0)}:${Number(item?.id || 0)}`] || 0);
                        const doneClass = target > 0 && value >= target ? ' is-complete' : '';
                        return `
                            <td>
                                <input
                                    type="number"
                                    class="form-control form-control-sm skill-bulk-cell${doneClass}"
                                    min="0"
                                    max="999"
                                    value="${value}"
                                    data-user-id="${Number(user?.id || 0)}"
                                    data-item-id="${Number(item?.id || 0)}"
                                    data-original="${value}"
                                    data-target="${target}"
                                    ${writable ? '' : 'disabled'}
                                >
                            </td>
                        `;
                    }).join('')
                    : '<td class="text-muted">ユーザーなし</td>';

                return `
                    <tr>
                        ${itemIndex === 0 ? `
                            <td class="skill-bulk-sticky-category" rowspan="${items.length}">
                                <div class="skill-bulk-category-cell">
                                    <strong>${escapeHtml(category?.name || 'カテゴリ')}</strong>
                                </div>
                            </td>
                        ` : ''}
                        <td class="skill-bulk-sticky skill-bulk-item-cell">
                            <strong>${escapeHtml(item?.name || '-')}</strong>
                            <small>${escapeHtml(item?.description || '評価memoNot set')}</small>
                        </td>
                        <td class="skill-bulk-sticky-2 text-center">${Number(item?.difficulty || 1)}</td>
                        <td class="skill-bulk-sticky-3 text-center">${target}</td>
                        <td class="skill-bulk-sticky-4">
                            <div class="skill-bulk-actions">
                                <button type="button" class="btn btn-sm btn-outline-secondary skill-bulk-fill-row" data-fill="target" data-target-count="${target}" ${writable ? '' : 'disabled'}>
                                    全員=目標
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-secondary skill-bulk-fill-row" data-fill="zero" ${writable ? '' : 'disabled'}>
                                    全員=0
                                </button>
                            </div>
                        </td>
                        ${userCells}
                    </tr>
                `;
            }).join('');
            return itemRows;
        }).join('');

        return `
            <section class="skill-bulk-section" data-department-id="${Number(section?.id || 0)}">
                <div class="skill-bulk-section-header">
                    <div>
                        <div class="skill-bulk-section-title">
                            <span class="badge bg-light text-primary border">${escapeHtml(relationLabel)}</span>
                            <h3>${title}</h3>
                        </div>
                        <div class="skill-bulk-meta">
                            <span class="badge bg-light text-dark border">${escapeHtml(section?.map?.title || 'スキルマップ')}</span>
                            <span class="badge bg-light text-dark border">${escapeHtml(section?.map?.version_month || '-')}</span>
                            <span class="badge bg-light text-dark border">${users.length} ユーザー</span>
                        </div>
                        ${memberPills}
                    </div>
                </div>
                <div class="skill-bulk-section-body">
                    ${categories.length ? `
                        <div class="skill-bulk-scroll-meta">
                            <span>横スクロール対応</span>
                            <small>表の上バーと右バーで移動できます。</small>
                        </div>
                        <div class="skill-bulk-scrollbar" data-skill-bulk-scrollbar>
                            <div class="skill-bulk-scrollbar-inner" data-skill-bulk-scrollbar-inner></div>
                        </div>
                        <div class="skill-bulk-table-wrap">
                            <table class="table table-sm align-middle skill-bulk-table">
                                <thead>
                                    <tr>
                                        <th class="skill-bulk-sticky-category">large項目</th>
                                        <th class="skill-bulk-sticky">small項目</th>
                                        <th class="skill-bulk-sticky-2 text-center">難易度</th>
                                        <th class="skill-bulk-sticky-3 text-center">目標</th>
                                        <th class="skill-bulk-sticky-4">一括反映</th>
                                        ${headerUsers}
                                    </tr>
                                </thead>
                                <tbody>${rows}</tbody>
                            </table>
                        </div>
                    ` : '<div class="skill-bulk-empty">Skill itemがありません。</div>'}
                </div>
            </section>
        `;
    }

    function bindBulkSectionEvents() {
        const container = document.getElementById('skill-bulk-sections');
        if (!container) {
            return;
        }

        container.querySelectorAll('.skill-bulk-cell').forEach((input) => {
            input.addEventListener('input', () => {
                syncBulkCellState(input);
            });
            input.addEventListener('change', () => {
                syncBulkCellState(input);
            });
        });

        container.querySelectorAll('.skill-bulk-fill-row').forEach((button) => {
            button.addEventListener('click', () => {
                const row = button.closest('tr');
                if (!row) {
                    return;
                }
                const fillValue = button.dataset.fill === 'target'
                    ? sanitizeBulkAcquiredCount(button.dataset.targetCount)
                    : 0;
                row.querySelectorAll('.skill-bulk-cell').forEach((input) => {
                    input.value = String(fillValue);
                    syncBulkCellState(input);
                });
            });
        });
    }

    function syncBulkSectionScrollbars() {
        const container = document.getElementById('skill-bulk-sections');
        if (!container) {
            return;
        }

        container.querySelectorAll('.skill-bulk-section').forEach((section) => {
            const wrap = section.querySelector('.skill-bulk-table-wrap');
            const scrollbar = section.querySelector('[data-skill-bulk-scrollbar]');
            const scrollbarInner = section.querySelector('[data-skill-bulk-scrollbar-inner]');
            const table = wrap?.querySelector('.skill-bulk-table');
            if (!wrap || !scrollbar || !scrollbarInner || !table) {
                return;
            }

            const tableWidth = Math.max(table.scrollWidth, wrap.scrollWidth, wrap.clientWidth);
            scrollbarInner.style.width = `${tableWidth}px`;

            if (wrap.dataset.scrollSyncBound === '1') {
                return;
            }
            wrap.dataset.scrollSyncBound = '1';

            let syncingX = false;
            const syncHorizontalScroll = (source, target) => {
                if (syncingX) {
                    return;
                }
                syncingX = true;
                target.scrollLeft = source.scrollLeft;
                requestAnimationFrame(() => {
                    syncingX = false;
                });
            };

            wrap.addEventListener('scroll', () => syncHorizontalScroll(wrap, scrollbar));
            scrollbar.addEventListener('scroll', () => syncHorizontalScroll(scrollbar, wrap));

            let pointerActive = false;
            let pointerStartX = 0;
            let pointerStartLeft = 0;
            const interactiveSelector = 'input, button, select, textarea, label, a';

            wrap.addEventListener('pointerdown', (event) => {
                if (event.pointerType !== 'mouse' || event.target.closest(interactiveSelector)) {
                    return;
                }
                pointerActive = true;
                pointerStartX = event.clientX;
                pointerStartLeft = wrap.scrollLeft;
                wrap.classList.add('is-grabbing');
            });

            wrap.addEventListener('pointermove', (event) => {
                if (!pointerActive) {
                    return;
                }
                wrap.scrollLeft = pointerStartLeft - (event.clientX - pointerStartX);
            });

            ['pointerup', 'pointercancel', 'pointerleave'].forEach((type) => {
                wrap.addEventListener(type, () => {
                    pointerActive = false;
                    wrap.classList.remove('is-grabbing');
                });
            });
        });
    }

    function syncBulkCellState(input) {
        if (!input) {
            return;
        }

        const userId = Number(input.dataset.userId || 0);
        const itemId = Number(input.dataset.itemId || 0);
        if (!userId || !itemId) {
            return;
        }

        const normalized = sanitizeBulkAcquiredCount(input.value);
        input.value = String(normalized);

        const original = sanitizeBulkAcquiredCount(input.dataset.original);
        const target = sanitizeBulkAcquiredCount(input.dataset.target);
        const key = `${userId}:${itemId}`;

        input.classList.toggle('is-dirty', normalized !== original);
        input.classList.toggle('is-complete', target > 0 && normalized >= target);

        if (normalized !== original) {
            bulkDirtyEntries.set(key, {
                user_id: userId,
                skill_item_id: itemId,
                acquired_count: normalized
            });
        } else {
            bulkDirtyEntries.delete(key);
        }

        updateBulkDirtySummary();
    }

    function updateBulkDirtySummary() {
        const count = bulkDirtyEntries.size;
        ['skill-bulk-unsaved-count', 'skill-bulk-unsaved-count-floating'].forEach((id) => {
            setText(id, String(count));
        });

        ['btn-save-skill-bulk', 'btn-save-skill-bulk-floating'].forEach((id) => {
            const button = document.getElementById(id);
            if (button) {
                button.disabled = !canWrite() || count === 0;
            }
        });
        ['btn-skill-bulk-reset', 'btn-skill-bulk-reset-floating'].forEach((id) => {
            const button = document.getElementById(id);
            if (button) {
                button.disabled = count === 0;
            }
        });
    }

    function resetBulkChanges() {
        const container = document.getElementById('skill-bulk-sections');
        if (!container || !hasBulkDirtyChanges()) {
            return;
        }

        container.querySelectorAll('.skill-bulk-cell').forEach((input) => {
            input.value = String(sanitizeBulkAcquiredCount(input.dataset.original));
            syncBulkCellState(input);
        });
        bulkDirtyEntries = new Map();
        updateBulkDirtySummary();
    }

    async function saveBulkProgress() {
        if (!canWrite()) {
            alert(feedback('write', 'Only administrators and editors can make changes.'));
            return;
        }

        const entries = Array.from(bulkDirtyEntries.values());
        if (!entries.length) {
            showToast('変更はありません。');
            return;
        }

        const saveButtons = ['btn-save-skill-bulk', 'btn-save-skill-bulk-floating']
            .map((id) => document.getElementById(id))
            .filter(Boolean);
        const originalLabels = new Map(saveButtons.map((button) => [button.id, button.innerHTML]));
        saveButtons.forEach((button) => {
            button.disabled = true;
            button.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Save中';
        });

        try {
            const result = await API.call('skill-progress/0/bulk', 'POST', { entries });
            const container = document.getElementById('skill-bulk-sections');
            if (container) {
                container.querySelectorAll('.skill-bulk-cell').forEach((input) => {
                    const key = `${Number(input.dataset.userId || 0)}:${Number(input.dataset.itemId || 0)}`;
                    const saved = bulkDirtyEntries.get(key);
                    if (!saved) {
                        return;
                    }
                    const value = sanitizeBulkAcquiredCount(saved.acquired_count);
                    input.dataset.original = String(value);
                    input.classList.remove('is-dirty');
                });
            }
            bulkDirtyEntries = new Map();
            updateBulkDirtySummary();
            showToast(`${Number(result?.updated_count || entries.length)}subjectの習得状況をupdateしました。`);
            if (currentMap) {
                await loadProgress();
            }
            if (selectedAnalysisUserId) {
                await loadUserSkillProfile(selectedAnalysisUserId);
            }
        } catch (error) {
            alert((feedback('save', 'Could not save changes')) + ': ' + (error.message || error));
        } finally {
            saveButtons.forEach((button) => {
                button.innerHTML = originalLabels.get(button.id) || button.innerHTML;
            });
            updateBulkDirtySummary();
        }
    }

    function renderProgress(data) {
        const contextText = document.getElementById('skill-analytics-context');
        if (contextText) {
            if (!data?.map) {
                contextText.textContent = 'When you select a target year and month, the skill map and learning status that are valid as of that month will be displayed.';
            } else if (data?.map?.is_inherited) {
                contextText.textContent = `${data.as_of_month || '-'} 時点は ${data.map.version_month || '-'} 版「${data.map.title || ''}」を引き継いでdisplayしています。`;
            } else {
                contextText.textContent = `${data.as_of_month || data.map.version_month || '-'} 時点の版「${data.map.title || ''}」をdisplayしています。`;
            }
        }

        setText('skill-summary-user-count', String(Number(data?.summary?.user_count || 0)));
        setText('skill-summary-item-count', String(Number(data?.summary?.item_count || 0)));
        setText('skill-summary-completion-rate', `${Number(data?.summary?.overall_completion_rate || 0).toFixed(1)}%`);

        const body = document.getElementById('skill-users-table-body');
        const matrixHead = document.getElementById('skill-matrix-table-head');
        const matrixBody = document.getElementById('skill-matrix-table-body');

        if (!body || !matrixHead || !matrixBody) {
            translateSkillsTree();
            return;
        }

        if (!data || !Array.isArray(data.users) || !data.users.length) {
            body.innerHTML = '<tr><td colspan="6" class="text-muted">subjectユーザーがいません。</td></tr>';
            matrixHead.innerHTML = '<th>ユーザー</th>';
            matrixBody.innerHTML = '';
            translateSkillsTree();
            return;
        }

        body.innerHTML = data.users.map((user) => `
            <tr class="${Number(selectedAnalysisUserId || 0) === Number(user.id || 0) ? 'table-primary' : ''}">
                <td>${escapeHtml(user.username || '')}</td>
                <td>${escapeHtml(user.full_name || '')}</td>
                <td>${escapeHtml(user.role || '')}</td>
                <td>${Number(user.total_acquired || 0)} / ${Number(user.total_target || 0)}</td>
                <td><span class="badge bg-light text-dark border">${Number(user.completion_rate || 0).toFixed(1)}%</span></td>
                <td class="d-flex gap-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary skill-open-profile" data-user-id="${Number(user.id || 0)}">分析</button>
                    <button type="button" class="btn btn-sm btn-outline-primary skill-open-progress" data-user-id="${Number(user.id || 0)}">入力</button>
                </td>
            </tr>
        `).join('');

        body.querySelectorAll('.skill-open-profile').forEach((button) => {
            button.addEventListener('click', async () => {
                await loadUserSkillProfile(Number(button.dataset.userId || 0));
                renderProgress(progressData);
            });
        });
        body.querySelectorAll('.skill-open-progress').forEach((button) => {
            button.addEventListener('click', () => {
                openProgressModal(Number(button.dataset.userId || 0));
            });
        });

        const items = Array.isArray(data.items) ? data.items : [];
        matrixHead.innerHTML = '<th>ユーザー</th>' + items.map((item) => {
            return `<th title="目標:${Number(item.target_count || 0)}">${escapeHtml(shortText(item.name, 14))}</th>`;
        }).join('');

        matrixBody.innerHTML = data.users.map((user) => {
            const cells = items.map((item) => {
                const skill = (user.skills || []).find((s) => Number(s.item_id) === Number(item.id));
                const acquired = Number(skill?.acquired_count || 0);
                const target = Number(skill?.target_count || item.target_count || 0);
                const ok = target > 0 ? acquired >= target : acquired > 0;
                return `<td class="${ok ? 'text-success' : 'text-muted'}">${acquired}/${target}</td>`;
            }).join('');
            return `<tr><td>${escapeHtml(user.username || '')}</td>${cells}</tr>`;
        }).join('');
        translateSkillsTree();
    }

    async function loadUserSkillProfile(userId) {
        const normalizedUserId = Number(userId || 0);
        if (!normalizedUserId) {
            selectedAnalysisUserId = null;
            renderUserSkillProfile(null);
            return;
        }

        selectedAnalysisUserId = normalizedUserId;
        try {
            const profile = await API.call('skill-progress/0/profile', 'GET', {
                user_id: normalizedUserId,
                as_of_month: getSelectedAsOfMonth()
            });
            renderUserSkillProfile(profile);
        } catch (error) {
            console.warn('Personal skill analysisの読み込みに失敗:', error);
            renderUserSkillProfile(null, error?.message || String(error));
        }
    }

    function renderUserSkillProfile(profile, errorMessage = '') {
        const panel = document.getElementById('skill-user-profile-panel');
        if (!panel) {
            return;
        }

        if (errorMessage) {
            panel.innerHTML = `<div class="text-danger">${escapeHtml(errorMessage)}</div>`;
            return;
        }

        if (!profile?.user) {
            panel.innerHTML = '<div class="text-muted">When you select a user, the organization to which they belong and their skill map progress will be displayed.</div>';
            return;
        }

        const departments = Array.isArray(profile.departments) ? profile.departments : [];
        panel.innerHTML = `
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
                <div>
                    <div class="fw-semibold">${escapeHtml(profile.user.full_name || profile.user.username || '-')}</div>
                    <div class="small text-muted">${escapeHtml(profile.user.username || '')} / ${escapeHtml(profile.user.role || '')}</div>
                </div>
                <span class="badge bg-light text-dark border">${escapeHtml(profile.as_of_month || '-')} 時点</span>
            </div>
            ${departments.length ? departments.map((department) => `
                <div class="border rounded p-3 mb-2">
                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                        <div>
                            <div class="fw-semibold">${escapeHtml(department.department_name || '組織')}</div>
                            <div class="small text-muted">
                                ${department.is_primary ? '主所属' : '所属'}
                                ${department.map ? ` / ${escapeHtml(department.map.version_month || '-')} 版 ${department.map.is_inherited ? 'を継承' : ''}` : ' / スキルマップ未作成'}
                            </div>
                        </div>
                        ${department.map ? `<span class="badge bg-light text-dark border">${escapeHtml(department.map.title || 'スキルマップ')}</span>` : ''}
                    </div>
                    <div class="small mt-2">
                        項目 ${Number(department.summary?.item_count || 0)} /
                        習得 ${Number(department.summary?.total_acquired || 0)} / ${Number(department.summary?.total_target || 0)} /
                        Achievement rate ${Number(department.summary?.completion_rate || 0).toFixed(1)}% /
                        未達 ${Number(department.summary?.missing_count || 0)}
                    </div>
                </div>
            `).join('') : '<div class="text-muted">この時点で参照可能な所属組織はありません。</div>'}
        `;
    }

    function openProgressModal(userId) {
        if (!progressData || !Array.isArray(progressData.users)) {
            return;
        }

        const user = progressData.users.find((row) => Number(row.id) === Number(userId));
        if (!user) {
            return;
        }

        progressTargetUserId = Number(user.id);
        setText('skill-progress-user-label', `${user.username}${user.full_name ? ` (${user.full_name})` : ''}`);

        const itemSelect = document.getElementById('skill-progress-item-select');
        if (itemSelect && itemSelect.options.length) {
            itemSelect.selectedIndex = 0;
            applyProgressItemPreset(user, Number(itemSelect.value || 0));
            itemSelect.onchange = () => {
                applyProgressItemPreset(user, Number(itemSelect.value || 0));
            };
        }

        const modalElement = document.getElementById('skill-progress-modal');
        if (modalElement) {
            new bootstrap.Modal(modalElement).show();
        }
    }

    function applyProgressItemPreset(user, itemId) {
        const skill = (user.skills || []).find((row) => Number(row.item_id) === Number(itemId));
        document.getElementById('skill-progress-acquired').value = Number(skill?.acquired_count || 0);
        document.getElementById('skill-progress-level').value = String(Number(skill?.level || 0));
        document.getElementById('skill-progress-note').value = skill?.note || '';
    }

    async function saveProgress() {
        if (!canWrite()) {
            return;
        }

        const userId = Number(progressTargetUserId || 0);
        const itemId = Number(document.getElementById('skill-progress-item-select')?.value || 0);
        if (!userId || !itemId) {
            alert(feedback('member', 'Select a user and a skill.'));
            return;
        }

        const payload = {
            user_id: userId,
            skill_item_id: itemId,
            acquired_count: Number(document.getElementById('skill-progress-acquired')?.value || 0),
            level: Number(document.getElementById('skill-progress-level')?.value || 0),
            note: document.getElementById('skill-progress-note')?.value?.trim() || null
        };

        try {
            const res = await API.call('skill-progress', 'POST', payload);
            if (res?.message) {
                showToast(res.message);
            }
            bootstrap.Modal.getInstance(document.getElementById('skill-progress-modal'))?.hide();
            await loadProgress();
            await loadUserSkillProfile(userId);
        } catch (error) {
            alert((feedback('save', 'Could not save changes')) + ': ' + (error.message || error));
        }
    }

    function populateSkillItemOptions(items) {
        const select = document.getElementById('skill-progress-item-select');
        const taskSelect = document.getElementById('ojt-task-skill-item');

        [select, taskSelect].forEach((target) => {
            if (!target) {
                return;
            }
            const keep = target.value;
            target.innerHTML = '<option value="">選択してください</option>';
            items.forEach((item) => {
                const option = document.createElement('option');
                option.value = String(item.id);
                option.textContent = `${item.category_name || '-'} / ${item.name} (目標:${item.target_count})`;
                target.appendChild(option);
            });
            if (keep && Array.from(target.options).some((o) => o.value === keep)) {
                target.value = keep;
            }
        });
    }

    function populateMemberOptions(users) {
        const selects = [
            document.getElementById('ojt-plan-owner'),
            document.getElementById('ojt-task-assigned-user')
        ];
        selects.forEach((select) => {
            if (!select) {
                return;
            }
            const keep = select.value;
            select.innerHTML = '<option value="">Not set</option>';
            users.forEach((user) => {
                const option = document.createElement('option');
                option.value = String(user.id);
                option.textContent = `${user.username}${user.full_name ? ` (${user.full_name})` : ''}`;
                select.appendChild(option);
            });
            if (keep && Array.from(select.options).some((o) => o.value === keep)) {
                select.value = keep;
            }
        });
    }

    async function loadOjtPlans() {
        const query = {};
        if (currentDepartmentId) {
            query.department_id = currentDepartmentId;
        }

        try {
            ojtPlans = await API.call('ojt-plans', 'GET', query);
            if (!Array.isArray(ojtPlans)) {
                ojtPlans = [];
            }
            renderOjtPlanList();
            translateSkillsTree();

            if (!ojtPlans.length) {
                currentPlanId = null;
                renderOjtTasks(null, []);
                return;
            }

            if (!currentPlanId || !ojtPlans.some((plan) => Number(plan.id) === Number(currentPlanId))) {
                currentPlanId = Number(ojtPlans[0].id);
            }

            await loadOjtTasks(currentPlanId);
        } catch (error) {
            console.warn('OJT計画読み込み失敗:', error);
        }
    }

    function renderOjtPlanList() {
        const list = document.getElementById('ojt-plans-list');
        if (!list) {
            return;
        }

        if (!ojtPlans.length) {
            list.innerHTML = '<div class="text-muted">OJT計画がありません。</div>';
            return;
        }

        list.innerHTML = ojtPlans.map((plan) => {
            const activeClass = Number(plan.id) === Number(currentPlanId) ? ' active' : '';
            return `
                <button type="button" class="list-group-item list-group-item-action ojt-plan-row${activeClass}" data-id="${Number(plan.id)}">
                    <div class="d-flex justify-content-between align-items-center">
                        <strong>${escapeHtml(plan.title || '')}</strong>
                        <span class="badge bg-light text-dark">${escapeHtml(plan.status || '')}</span>
                    </div>
                    <div class="small text-muted mt-1">${escapeHtml(plan.start_date || '-')} 〜 ${escapeHtml(plan.due_date || '-')} / タスク${Number(plan.task_count || 0)}</div>
                </button>
            `;
        }).join('');

        list.querySelectorAll('.ojt-plan-row').forEach((button) => {
            button.addEventListener('click', async () => {
                currentPlanId = Number(button.dataset.id || 0);
                renderOjtPlanList();
                await loadOjtTasks(currentPlanId);
            });
        });
        translateSkillsTree();
    }

    async function loadOjtTasks(planId) {
        if (!planId) {
            renderOjtTasks(null, []);
            return;
        }

        try {
            const res = await API.call('ojt-tasks', 'GET', { plan_id: planId });
            currentPlanTasks = Array.isArray(res?.tasks) ? res.tasks : [];
            renderOjtTasks(res?.plan || null, currentPlanTasks);
        } catch (error) {
            console.warn('OJTタスク読み込み失敗:', error);
            renderOjtTasks(null, []);
        }
    }

    function renderOjtTasks(plan, tasks) {
        const label = document.getElementById('ojt-current-plan-label');
        if (label) {
            label.textContent = plan ? `${plan.title} (${plan.start_date || '-'} 〜 ${plan.due_date || '-'})` : '計画未選択';
        }

        const body = document.getElementById('ojt-tasks-table-body');
        if (body) {
            if (!plan || !tasks.length) {
                body.innerHTML = '<tr><td colspan="8" class="text-muted">タスクがありません。</td></tr>';
            } else {
                body.innerHTML = tasks.map((task) => `
                    <tr>
                        <td>${escapeHtml(task.title || '')}</td>
                        <td>${escapeHtml(task.assigned_name || '-')}</td>
                        <td>${escapeHtml(task.skill_item_name || '-')}</td>
                        <td>${escapeHtml(task.start_date || '-')}</td>
                        <td>${escapeHtml(task.due_date || '-')}</td>
                        <td>
                            <input type="number" class="form-control form-control-sm ojt-task-progress" data-id="${Number(task.id)}" value="${Number(task.progress || 0)}" min="0" max="100">
                        </td>
                        <td>
                            <select class="form-select form-select-sm ojt-task-status" data-id="${Number(task.id)}">
                                ${['planned', 'in_progress', 'blocked', 'done'].map((s) => `<option value="${s}" ${task.status === s ? 'selected' : ''}>${s}</option>`).join('')}
                            </select>
                        </td>
                        <td>
                            <button type="button" class="btn btn-sm btn-outline-primary ojt-task-save" data-id="${Number(task.id)}">update</button>
                            <button type="button" class="btn btn-sm btn-outline-danger ojt-task-delete" data-id="${Number(task.id)}">Delete</button>
                        </td>
                    </tr>
                `).join('');

                body.querySelectorAll('.ojt-task-save').forEach((button) => {
                    button.addEventListener('click', async () => {
                        const id = Number(button.dataset.id || 0);
                        const progress = Number(body.querySelector(`.ojt-task-progress[data-id="${id}"]`)?.value || 0);
                        const status = body.querySelector(`.ojt-task-status[data-id="${id}"]`)?.value || 'planned';
                        await updateOjtTask(id, { progress, status });
                    });
                });

                body.querySelectorAll('.ojt-task-delete').forEach((button) => {
                    button.addEventListener('click', async () => {
                        const id = Number(button.dataset.id || 0);
                        if (!confirm('このOJTタスクをDeleteしますか？')) {
                            return;
                        }
                        try {
                            await API.call(`ojt-tasks/${id}`, 'DELETE');
                            await loadOjtTasks(currentPlanId);
                            await loadOjtPlans();
                        } catch (error) {
                            alert((feedback('remove', 'Could not delete the item')) + ': ' + (error.message || error));
                        }
                    });
                });
            }
        }

        renderOjtGantt(tasks || []);
        translateSkillsTree();
    }

    function renderOjtGantt(tasks) {
        const empty = document.getElementById('ojt-gantt-empty');
        const scroll = document.getElementById('ojt-gantt-scroll');
        const header = document.getElementById('ojt-gantt-header');
        const body = document.getElementById('ojt-gantt-body');

        if (!empty || !scroll || !header || !body) {
            return;
        }

        const normalized = tasks
            .map((task) => normalizeTaskDateRange(task))
            .filter((task) => task._start && task._end);

        if (!normalized.length) {
            empty.style.display = 'block';
            scroll.style.display = 'none';
            header.innerHTML = '';
            body.innerHTML = '';
            return;
        }

        empty.style.display = 'none';
        scroll.style.display = 'block';

        let minStart = normalized[0]._start;
        let maxEnd = normalized[0]._end;
        normalized.forEach((task) => {
            if (task._start < minStart) minStart = task._start;
            if (task._end > maxEnd) maxEnd = task._end;
        });

        const timelineStart = addDays(minStart, -2);
        const timelineEnd = addDays(maxEnd, 2);
        const dayCount = daysBetween(timelineStart, timelineEnd) + 1;
        const dayWidth = dayCount <= 31 ? 24 : (dayCount <= 62 ? 16 : 10);
        const trackWidth = dayCount * dayWidth;

        const days = [];
        for (let i = 0; i < dayCount; i += 1) {
            const d = addDays(timelineStart, i);
            days.push(`<div class="plan-gantt-day-cell" style="width:${dayWidth}px">${i % 7 === 0 ? `${pad(d.getMonth() + 1)}/${pad(d.getDate())}` : ''}</div>`);
        }

        header.innerHTML = `
            <div class="plan-gantt-header-main">
                <div class="plan-gantt-label-header">OJTタスク</div>
                <div class="plan-gantt-timeline-header" style="width:${trackWidth}px">
                    <div class="plan-gantt-day-row">${days.join('')}</div>
                </div>
            </div>
        `;

        body.innerHTML = normalized.map((task) => {
            const left = daysBetween(timelineStart, task._start) * dayWidth;
            const width = (daysBetween(task._start, task._end) + 1) * dayWidth;
            return `
                <div class="plan-gantt-row">
                    <div class="plan-gantt-label">
                        <span class="plan-gantt-title">${escapeHtml(task.title || '')}</span>
                        <span class="plan-gantt-meta">${escapeHtml(task.start_date || '-')} 〜 ${escapeHtml(task.due_date || '-')} / ${escapeHtml(task.status || '')}</span>
                    </div>
                    <div class="plan-gantt-track" style="width:${trackWidth}px; background-size:${dayWidth}px 100%;">
                        <div class="plan-gantt-bar status-${escapeHtml(task.status || 'planned')}" style="left:${left}px; width:${Math.max(dayWidth, width)}px;">
                            <span class="plan-gantt-bar-text">${escapeHtml(task.title || '')} (${Number(task.progress || 0)}%)</span>
                        </div>
                    </div>
                </div>
            `;
        }).join('');
    }

    function normalizeTaskDateRange(task) {
        const start = parseDate(task.start_date) || parseDate(task.created_at) || startOfDay(new Date());
        let end = parseDate(task.due_date) || addDays(start, 3);
        if (end < start) {
            end = new Date(start);
        }
        return { ...task, _start: start, _end: end };
    }

    async function saveOjtPlan(event) {
        event.preventDefault();
        if (!canWrite()) {
            alert(feedback('write', 'Only administrators and editors can make changes.'));
            return;
        }

        const payload = {
            department_id: currentDepartmentId,
            title: document.getElementById('ojt-plan-title')?.value?.trim(),
            owner_user_id: Number(document.getElementById('ojt-plan-owner')?.value || 0) || null,
            start_date: document.getElementById('ojt-plan-start')?.value || null,
            due_date: document.getElementById('ojt-plan-due')?.value || null,
            priority: document.getElementById('ojt-plan-priority')?.value || 'medium',
            status: document.getElementById('ojt-plan-status')?.value || 'planned',
            note: document.getElementById('ojt-plan-note')?.value?.trim() || null
        };

        if (!payload.title) {
            alert(feedback('title', 'Enter a title.'));
            return;
        }

        try {
            const res = await API.call('ojt-plans', 'POST', payload);
            if (res?.message) {
                showToast(res.message);
            }
            document.getElementById('ojt-plan-form')?.reset();
            await loadOjtPlans();
        } catch (error) {
            alert((feedback('save', 'Could not save changes')) + ': ' + (error.message || error));
        }
    }

    async function saveOjtTask(event) {
        event.preventDefault();
        if (!canWrite()) {
            alert(feedback('write', 'Only administrators and editors can make changes.'));
            return;
        }
        if (!currentPlanId) {
            alert(feedback('plan', 'Select an OJT plan first.'));
            return;
        }

        const payload = {
            plan_id: currentPlanId,
            title: document.getElementById('ojt-task-title')?.value?.trim(),
            assigned_user_id: Number(document.getElementById('ojt-task-assigned-user')?.value || 0) || null,
            skill_item_id: Number(document.getElementById('ojt-task-skill-item')?.value || 0) || null,
            start_date: document.getElementById('ojt-task-start')?.value || null,
            due_date: document.getElementById('ojt-task-due')?.value || null,
            progress: Number(document.getElementById('ojt-task-progress')?.value || 0),
            status: document.getElementById('ojt-task-status')?.value || 'planned',
            note: document.getElementById('ojt-task-note')?.value?.trim() || null
        };

        if (!payload.title) {
            alert(feedback('title', 'Enter a title.'));
            return;
        }

        try {
            const res = await API.call('ojt-tasks', 'POST', payload);
            if (res?.message) {
                showToast(res.message);
            }
            document.getElementById('ojt-task-form')?.reset();
            await loadOjtTasks(currentPlanId);
            await loadOjtPlans();
        } catch (error) {
            alert((feedback('save', 'Could not save changes')) + ': ' + (error.message || error));
        }
    }

    async function updateOjtTask(taskId, payload) {
        try {
            await API.call(`ojt-tasks/${taskId}`, 'PUT', payload);
            await loadOjtTasks(currentPlanId);
            await loadOjtPlans();
        } catch (error) {
            alert((feedback('save', 'Could not save changes')) + ': ' + (error.message || error));
        }
    }

    async function exportSkillMapExcel() {
        if (!currentMap || !currentMap.id) {
            alert(feedback('map', 'Select a skill map first.'));
            return;
        }

        const asOfMonth = askExportMonth(
            document.getElementById('skill-map-version-month')?.value || currentMap.version_month
        );
        if (!asOfMonth) {
            return;
        }

        await exportSkillMapExcelByDepartment({
            departmentId: currentDepartmentId,
            asOfMonth,
            mapId: currentMap.id,
            includeProgressSheet: true
        });
        showToast(`スキルマップをExcel出力しました（subject年月: ${asOfMonth}）。`);
    }

    async function exportSkillMapExcelByDepartment(options = {}) {
        const departmentId = Number(options?.departmentId || currentDepartmentId || 0) || null;
        if (!departmentId) {
            throw new Error('subject組織を選択してください。');
        }

        const asOfMonth = normalizeMonth(options?.asOfMonth || '');
        if (!asOfMonth) {
            throw new Error('subject年月は YYYY-MM 形式で指定してください。');
        }

        let mapId = Number(options?.mapId || 0) || null;
        let mapSummary = null;
        if (!mapId) {
            const mapList = await API.call('skill-maps', 'GET', { department_id: departmentId });
            const list = Array.isArray(mapList) ? mapList : [];
            mapSummary = list.find((map) => Number(map?.is_current || 0) === 1) || list[0] || null;
            mapId = Number(mapSummary?.id || 0) || null;
        }

        if (!mapId) {
            throw new Error('選択した組織にスキルマップがありません。先に作成してください。');
        }

        const mapDetail = await API.call(`skill-maps/${mapId}`, 'GET', { as_of_month: asOfMonth });
        const analytics = await API.call('skill-progress', 'GET', {
            map_id: mapId,
            department_id: departmentId,
            as_of_month: asOfMonth
        });

        const departmentName = resolveDepartmentName(
            departmentId,
            mapDetail?.department_name || mapSummary?.department_name || '組織'
        );
        const skillSheet = buildSkillMapSheet(mapDetail, analytics, asOfMonth, { departmentName });
        const sheets = [skillSheet];
        if (options?.includeProgressSheet !== false) {
            sheets.push(buildSkillProgressSheet(analytics, asOfMonth));
        }
        const stamp = buildExportStamp();
        const filename = `skill-map_${sanitizeFileName(departmentName)}_${asOfMonth}_${stamp}.xlsx`;
        downloadExcelWorkbook(filename, sheets);

        return {
            departmentId,
            departmentName,
            mapId,
            asOfMonth,
            userCount: Array.isArray(analytics?.users) ? analytics.users.length : 0
        };
    }

    async function exportSkillAnalyticsExcel() {
        if (!currentMap || !currentMap.id) {
            alert(feedback('map', 'Select a skill map first.'));
            return;
        }

        const asOfMonth = askExportMonth(
            document.getElementById('skill-map-version-month')?.value || currentMap.version_month
        );
        if (!asOfMonth) {
            return;
        }

        const analytics = await API.call('skill-progress', 'GET', {
            map_id: currentMap.id,
            department_id: currentDepartmentId,
            as_of_month: asOfMonth
        });

        const sheets = buildSkillAnalyticsSheets(analytics, asOfMonth);
        const stamp = buildExportStamp();
        const filename = `skill-analytics_${sanitizeFileName(currentMap.title || 'analytics')}_${asOfMonth}_${stamp}.xlsx`;
        downloadExcelWorkbook(filename, sheets);
        showToast(`ユーザー別分析をExcel出力しました（subject年月: ${asOfMonth}）。`);
    }

    async function exportOjtPlanExcel() {
        if (!currentPlanId) {
            alert(feedback('plan', 'Select an OJT plan first.'));
            return;
        }

        const res = await API.call('ojt-tasks', 'GET', { plan_id: currentPlanId });
        const plan = res?.plan || ojtPlans.find((p) => Number(p.id) === Number(currentPlanId)) || null;
        const tasks = Array.isArray(res?.tasks) ? res.tasks : [];

        const sheets = [
            buildOjtPlanSummarySheet(plan, tasks),
            buildOjtGanttSheet(plan, tasks)
        ];
        const stamp = buildExportStamp();
        const filename = `ojt-plan_${sanitizeFileName(plan?.title || 'plan')}_${stamp}.xlsx`;
        downloadExcelWorkbook(filename, sheets);
        showToast('OJT計画をExcel出力しました。');
    }

    function askExportMonth(defaultValue) {
        const fallback = normalizeMonth(defaultValue) || formatMonthInput(new Date());
        const input = prompt('出力subject年月を入力してください (YYYY-MM)', fallback);
        if (input === null) {
            return null;
        }
        const month = normalizeMonth(input);
        if (!month) {
            alert(feedback('month', 'Use YYYY-MM.'));
            return null;
        }
        return month;
    }

    function normalizeMonth(value) {
        const month = String(value || '').trim();
        if (/^\d{4}-(0[1-9]|1[0-2])$/.test(month)) {
            return month;
        }
        return '';
    }

    function nextMonth(value) {
        const normalized = normalizeMonth(value);
        if (!normalized) {
            return formatMonthInput(new Date());
        }
        const [yearText, monthText] = normalized.split('-');
        const date = new Date(Number(yearText), Number(monthText) - 1, 1);
        date.setMonth(date.getMonth() + 1);
        return formatMonthInput(date);
    }

    function buildSkillMapSheet(mapDetail, analytics, asOfMonth, options = {}) {
        const categories = Array.isArray(mapDetail?.categories) ? mapDetail.categories : [];
        const users = Array.isArray(analytics?.users) ? analytics.users : [];
        const userNames = users.map((user) => String(user?.full_name || user?.username || '-'));
        const departmentName = String(options?.departmentName || selectedDepartmentName() || '組織');
        const userStartCol = 4;
        const maxColIndex = userStartCol + userNames.length;
        const rows = [];
        const merges = [];
        const symbolLegend = [
            '＜スキル＞',
            '☆：速くできる & 教えることができる（5.5点）',
            '◎：教えることができる（3点）',
            '◇：自分一人で速くできる（2.5点）',
            '〇：自分一人でできる（2点）',
            '●：自分一人でできるが遅い（1.5点）',
            '△：補助があればできる（1点）',
            '×：出来ない（0点）'
        ].join('\n');

        rows.push([
            excelCell('＜スキルマップ＞', 'sTemplateTitle'),
            excelCell(''),
            excelCell(''),
            excelCell(`職場名：${departmentName}（${asOfMonth || '-'}）`, 'sTemplateWorkplace')
        ]);
        merges.push({ s: { r: 0, c: 0 }, e: { r: 0, c: 2 } });
        merges.push({ s: { r: 0, c: 3 }, e: { r: 0, c: maxColIndex } });
        rows.push([]);
        rows.push([
            excelCell(symbolLegend, 'sLegend'),
            excelCell(''),
            excelCell(''),
            excelCell('難易度', 'sTemplateHeaderCenter'),
            ...userNames.map((name) => excelCell(name, 'sTemplateHeaderCenter')),
            excelCell('MAXポイント', 'sTemplateHeaderCenter')
        ]);
        merges.push({ s: { r: 2, c: 0 }, e: { r: 2, c: 2 } });

        const userSkillMap = {};
        users.forEach((user) => {
            const map = {};
            (user?.skills || []).forEach((skill) => {
                map[Number(skill?.item_id || 0)] = skill;
            });
            userSkillMap[Number(user?.id || 0)] = map;
        });

        categories.forEach((category) => {
            const items = Array.isArray(category?.items) && category.items.length
                ? category.items
                : [{ id: 0, name: '-', description: '', difficulty: 0, target_count: 0 }];
            const categoryStart = rows.length;
            items.forEach((item, index) => {
                const rowIndex = rows.length;
                const row = [
                    excelCell(index === 0 ? String(category?.name || '') : '', index === 0 ? 'sCategory' : 'sCell'),
                    excelCell(item?.name || '-', 'sSkillItem'),
                    excelCell(''),
                    excelCell(Number(item?.difficulty || 0), 'sDifficulty', 'Number')
                ];
                users.forEach((user) => {
                    const skill = userSkillMap[Number(user?.id || 0)]?.[Number(item?.id || 0)] || null;
                    const acquired = Number(skill?.acquired_count || 0);
                    const target = Number(item?.target_count || 0);
                    const symbol = skillSymbolFromCounts(acquired, target);
                    row.push(excelCell(symbol, skillSymbolStyle(symbol)));
                });
                row.push(excelCell('☆', 'sMaxPoint'));
                rows.push(row);
                merges.push({ s: { r: rowIndex, c: 1 }, e: { r: rowIndex, c: 2 } });
            });
            const categoryEnd = rows.length - 1;
            if (categoryEnd > categoryStart) {
                merges.push({ s: { r: categoryStart, c: 0 }, e: { r: categoryEnd, c: 0 } });
            }
        });

        rows.push([]);
        const summaryRowIndex = rows.length;
        const summary = [
            excelCell('個人別Achievement rate(%)', 'sSummary'),
            excelCell(''),
            excelCell(''),
            excelCell('')
        ];
        users.forEach((user) => {
            summary.push(excelCell(Number(user?.completion_rate || 0), 'sSummaryNumber', 'Number'));
        });
        summary.push(excelCell(Number(analytics?.summary?.overall_completion_rate || 0), 'sSummaryNumber', 'Number'));
        rows.push(summary);
        merges.push({ s: { r: summaryRowIndex, c: 0 }, e: { r: summaryRowIndex, c: 3 } });

        return {
            name: 'スキルマップ',
            columns: [120, 280, 80, 72, ...userNames.map(() => 44), 90],
            rows,
            merges
        };
    }

    function buildSkillProgressSheet(analytics, asOfMonth) {
        const users = Array.isArray(analytics?.users) ? analytics.users : [];
        const items = Array.isArray(analytics?.items) ? analytics.items : [];
        const header = [
            excelCell(`習得状況（${asOfMonth || '-'}時点所属）`, 'sTitle', 'String', Math.max(4, items.length + 4)),
        ];
        const rows = [header, []];

        rows.push([
            excelCell('ユーザー名', 'sHeader'),
            excelCell('氏名', 'sHeader'),
            excelCell('authority', 'sHeader'),
            excelCell('Achievement rate(%)', 'sHeader'),
            excelCell('習得/目標', 'sHeader'),
            ...items.map((item) => excelCell(`${item?.name || ''} (${Number(item?.target_count || 0)})`, 'sHeader'))
        ]);

        users.forEach((user) => {
            const skillMap = {};
            (user.skills || []).forEach((skill) => {
                skillMap[Number(skill.item_id || 0)] = skill;
            });
            rows.push([
                excelCell(user?.username || ''),
                excelCell(user?.full_name || ''),
                excelCell(user?.role || ''),
                excelCell(Number(user?.completion_rate || 0), 'sPercent', 'Number'),
                excelCell(`${Number(user?.total_acquired || 0)}/${Number(user?.total_target || 0)}`),
                ...items.map((item) => {
                    const skill = skillMap[Number(item.id || 0)];
                    const acquired = Number(skill?.acquired_count || 0);
                    const target = Number(item?.target_count || 0);
                    return excelCell(`${acquired}/${target}`);
                })
            ]);
        });

        return {
            name: '習得状況',
            columns: [120, 120, 80, 90, 100, ...items.map(() => 110)],
            rows
        };
    }

    function buildSkillAnalyticsSheets(analytics, asOfMonth) {
        const users = Array.isArray(analytics?.users) ? analytics.users : [];
        const items = Array.isArray(analytics?.items) ? analytics.items : [];
        const summaryRows = [
            [excelCell(`ユーザー別分析（${asOfMonth || '-'}）`, 'sTitle', 'String', 5)],
            [excelCell('subjectユーザー', 'sHeader'), excelCell(Number(analytics?.summary?.user_count || 0), 'sNumber', 'Number')],
            [excelCell('Skill item', 'sHeader'), excelCell(Number(analytics?.summary?.item_count || 0), 'sNumber', 'Number')],
            [excelCell('組織全体習得率(%)', 'sHeader'), excelCell(Number(analytics?.summary?.overall_completion_rate || 0), 'sPercent', 'Number')],
            [],
            [excelCell('ユーザー名', 'sHeader'), excelCell('氏名', 'sHeader'), excelCell('authority', 'sHeader'), excelCell('Achievement rate(%)', 'sHeader'), excelCell('習得', 'sHeader'), excelCell('不足スキル(先頭8subject)', 'sHeader')]
        ];
        users.forEach((user) => {
            summaryRows.push([
                excelCell(user?.username || ''),
                excelCell(user?.full_name || ''),
                excelCell(user?.role || ''),
                excelCell(Number(user?.completion_rate || 0), 'sPercent', 'Number'),
                excelCell(`${Number(user?.total_acquired || 0)}/${Number(user?.total_target || 0)}`),
                excelCell(Array.isArray(user?.missing_skills) ? user.missing_skills.join(' / ') : '')
            ]);
        });

        const matrixRows = [
            [excelCell(`習得マトリクス（${asOfMonth || '-'}）`, 'sTitle', 'String', Math.max(0, items.length))],
            [],
            [excelCell('ユーザー', 'sHeader'), ...items.map((item) => excelCell(`${item?.name || ''} (${Number(item?.target_count || 0)})`, 'sHeader'))]
        ];
        users.forEach((user) => {
            const skillMap = {};
            (user.skills || []).forEach((skill) => {
                skillMap[Number(skill.item_id || 0)] = skill;
            });
            matrixRows.push([
                excelCell(user?.username || ''),
                ...items.map((item) => {
                    const skill = skillMap[Number(item.id || 0)];
                    const acquired = Number(skill?.acquired_count || 0);
                    const target = Number(item?.target_count || 0);
                    const done = target > 0 && acquired >= target;
                    return excelCell(`${acquired}/${target}`, done ? 'sDone' : 'sCell');
                })
            ]);
        });

        return [
            {
                name: 'ユーザー分析',
                columns: [120, 120, 80, 90, 90, 360],
                rows: summaryRows
            },
            {
                name: '習得マトリクス',
                columns: [120, ...items.map(() => 110)],
                rows: matrixRows
            }
        ];
    }

    function buildOjtPlanSummarySheet(plan, tasks) {
        const rows = [
            [excelCell(`OJT計画一覧: ${plan?.title || ''}`, 'sTitle', 'String', 7)],
            [excelCell('組織', 'sHeader'), excelCell(plan?.department_name || selectedDepartmentName())],
            [excelCell('責任者', 'sHeader'), excelCell(plan?.owner_name || '-')],
            [excelCell('start date', 'sHeader'), excelCell(plan?.start_date || '')],
            [excelCell('Due date', 'sHeader'), excelCell(plan?.due_date || '')],
            [excelCell('Status', 'sHeader'), excelCell(formatPlanStatus(plan?.status))],
            [excelCell('priority', 'sHeader'), excelCell(formatPriority(plan?.priority))],
            [excelCell('memo', 'sHeader'), excelCell(plan?.note || '')],
            [],
            [excelCell('タスク', 'sHeader'), excelCell('担当者', 'sHeader'), excelCell('紐付スキル', 'sHeader'), excelCell('start date', 'sHeader'), excelCell('Due date', 'sHeader'), excelCell('progress(%)', 'sHeader'), excelCell('Status', 'sHeader'), excelCell('memo', 'sHeader')]
        ];

        (tasks || []).forEach((task) => {
            rows.push([
                excelCell(task?.title || ''),
                excelCell(task?.assigned_name || ''),
                excelCell(task?.skill_item_name || ''),
                excelCell(task?.start_date || ''),
                excelCell(task?.due_date || ''),
                excelCell(Number(task?.progress || 0), 'sNumber', 'Number'),
                excelCell(formatPlanStatus(task?.status || 'planned')),
                excelCell(task?.note || '')
            ]);
        });

        return {
            name: 'OJT計画一覧',
            columns: [220, 120, 180, 90, 90, 80, 90, 260],
            rows
        };
    }

    function buildOjtGanttSheet(plan, tasks) {
        const normalized = (tasks || [])
            .map((task) => normalizeTaskDateRange(task))
            .filter((task) => task._start && task._end)
            .sort((a, b) => a._start.getTime() - b._start.getTime());

        if (!normalized.length) {
            return {
                name: 'OJTガント',
                columns: [240, 140, 100, 80],
                rows: [
                    [excelCell(`OJTガント: ${plan?.title || ''}`, 'sTitle', 'String', 4)],
                    [],
                    [excelCell('displaysubjectのタスクがありません。', 'sCell')]
                ]
            };
        }

        let minStart = normalized[0]._start;
        let maxEnd = normalized[0]._end;
        normalized.forEach((task) => {
            if (task._start < minStart) minStart = task._start;
            if (task._end > maxEnd) maxEnd = task._end;
        });

        const timelineStart = addDays(minStart, -1);
        const totalDays = daysBetween(timelineStart, addDays(maxEnd, 1)) + 1;
        const maxDays = 180;
        const dayCount = Math.min(totalDays, maxDays);
        const timelineEnd = addDays(timelineStart, dayCount - 1);

        const rows = [];
        rows.push([excelCell(`OJTガント: ${plan?.title || ''}`, 'sTitle', 'String', dayCount + 3)]);
        rows.push([excelCell(`期間: ${formatDate(timelineStart)} 〜 ${formatDate(timelineEnd)}${totalDays > maxDays ? '（以降は省略）' : ''}`, 'sSection', 'String', dayCount + 3)]);
        rows.push([]);

        const dayHeader = [
            excelCell('タスク', 'sHeader'),
            excelCell('担当者', 'sHeader'),
            excelCell('Status', 'sHeader'),
            excelCell('progress', 'sHeader')
        ];
        for (let i = 0; i < dayCount; i += 1) {
            const day = addDays(timelineStart, i);
            dayHeader.push(excelCell(`${pad(day.getMonth() + 1)}/${pad(day.getDate())}`, 'sHeaderCenter'));
        }
        rows.push(dayHeader);

        normalized.forEach((task) => {
            const statusStyle = ganttStyleByStatus(task?.status || 'planned');
            const line = [
                excelCell(task?.title || ''),
                excelCell(task?.assigned_name || '-'),
                excelCell(formatPlanStatus(task?.status || 'planned')),
                excelCell(Number(task?.progress || 0), 'sNumber', 'Number')
            ];
            for (let i = 0; i < dayCount; i += 1) {
                const day = addDays(timelineStart, i);
                const active = day >= task._start && day <= task._end;
                if (active) {
                    line.push(excelCell('■', statusStyle));
                } else {
                    line.push(excelCell('', 'sCellCenter'));
                }
            }
            rows.push(line);
        });

        return {
            name: 'OJTガント',
            columns: [240, 130, 90, 70, ...Array.from({ length: dayCount }, () => 22)],
            rows
        };
    }

    function formatPlanStatus(status) {
        const key = String(status || 'planned');
        if (key === 'planned') return '予定';
        if (key === 'in_progress') return '進行中';
        if (key === 'blocked') return '保留';
        if (key === 'done') return '完了';
        return key;
    }

    function formatPriority(priority) {
        const key = String(priority || 'medium');
        if (key === 'high') return '高';
        if (key === 'medium') return '中';
        if (key === 'low') return '低';
        return key;
    }

    function ganttStyleByStatus(status) {
        if (status === 'in_progress') return 'sBarProgress';
        if (status === 'blocked') return 'sBarBlocked';
        if (status === 'done') return 'sBarDone';
        return 'sBarPlanned';
    }

    function skillSymbolFromCounts(acquired, target) {
        const a = Math.max(0, Number(acquired || 0));
        const t = Math.max(0, Number(target || 0));
        if (t <= 0) {
            return a > 0 ? '〇' : '×';
        }
        const ratio = a / t;
        if (ratio >= 1.5) return '☆';
        if (ratio >= 1.0) return '◎';
        if (ratio >= 0.85) return '◇';
        if (ratio >= 0.6) return '〇';
        if (ratio >= 0.4) return '●';
        if (ratio > 0) return '△';
        return '×';
    }

    function skillPointFromSymbol(symbol) {
        const mark = String(symbol || '×');
        if (mark === '☆') return 5.5;
        if (mark === '◎') return 3;
        if (mark === '◇') return 2.5;
        if (mark === '〇') return 2;
        if (mark === '●') return 1.5;
        if (mark === '△') return 1;
        return 0;
    }

    function skillSymbolStyle(symbol) {
        const mark = String(symbol || '×');
        if (mark === '☆') return 'sRankStar';
        if (mark === '◎') return 'sRankGreat';
        if (mark === '◇') return 'sRankGood';
        if (mark === '〇') return 'sRankNormal';
        if (mark === '●') return 'sRankSlow';
        if (mark === '△') return 'sRankAssist';
        return 'sRankNone';
    }

    function addCategory() {
        const container = document.getElementById('skill-categories-editor');
        if (!container) {
            return;
        }
        const blank = buildCategoryCard({
            id: null,
            name: '',
            items: [{ id: null, name: '', difficulty: 1, target_count: 1, description: '' }]
        }, container.children.length);
        if (container.querySelector('.text-muted.small')) {
            container.innerHTML = '';
        }
        container.appendChild(blank);
    }

    function selectedDepartmentName() {
        const selected = departments.find((d) => Number(d.id) === Number(currentDepartmentId));
        return selected?.name || '組織';
    }

    function resolveDepartmentName(departmentId, fallback = '組織') {
        const selected = departments.find((d) => Number(d.id) === Number(departmentId));
        return selected?.name || fallback;
    }

    async function exportSkillCsvTemplate() {
        if (!canManageCsvImports()) {
            alert(feedback('admin', 'Only administrators can import or export CSV files.'));
            return;
        }

        try {
            await CsvTools.downloadTemplate('skill-maps');
        } catch (error) {
            alert((feedback('export', 'Export failed')) + ': ' + (error.message || error));
        }
    }

    async function importSkillCsv(file) {
        if (!canManageCsvImports()) {
            alert(feedback('admin', 'Only administrators can import or export CSV files.'));
            return;
        }

        try {
            const result = await CsvTools.importFile('skill-maps', file);
            alert(CsvTools.buildImportSummary(result));
            await loadBootstrap();
        } catch (error) {
            alert((feedback('import', 'Import failed')) + ': ' + (error.message || error));
        }
    }

    function setupEventListeners() {
        const nav = document.getElementById('nav-skills');
        if (nav) {
            nav.addEventListener('click', (e) => {
                e.preventDefault();
                showSkills();
            });
        }

        const depFilter = document.getElementById('skill-department-filter');
        if (depFilter) {
            depFilter.addEventListener('change', async () => {
                if (!confirmDiscardBulkChanges()) {
                    depFilter.value = String(currentDepartmentId || '');
                    return;
                }
                currentDepartmentId = Number(depFilter.value || 0) || null;
                currentMap = null;
                currentPlanId = null;
                try {
                    await loadMaps();
                    await loadOjtPlans();
                } catch (error) {
                    const restored = await restorePreferredSkillDepartmentAfterError(error);
                    if (!restored) {
                        alert((feedback('load', 'Could not load data')) + ': ' + (error.message || error));
                    }
                }
            });
        }

        const analyticsMonth = document.getElementById('skill-analysis-month');
        if (analyticsMonth) {
            analyticsMonth.addEventListener('change', async () => {
                const normalized = normalizeMonth(analyticsMonth.value || '');
                if (!normalized) {
                    analyticsMonth.value = getSelectedAsOfMonth();
                    return;
                }
                progressAsOfMonth = normalized;
                if (currentMap) {
                    await loadProgress();
                }
            });
        }

        const refresh = document.getElementById('btn-skill-refresh');
        if (refresh) {
            refresh.addEventListener('click', async () => {
                await loadBootstrap();
            });
        }

        const exportCsvBtn = document.getElementById('btn-export-skill-csv-template');
        if (exportCsvBtn) {
            exportCsvBtn.addEventListener('click', async () => {
                await exportSkillCsvTemplate();
            });
        }

        const importCsvBtn = document.getElementById('btn-import-skill-csv');
        const importCsvInput = document.getElementById('skill-csv-file');
        if (importCsvBtn && importCsvInput) {
            importCsvBtn.addEventListener('click', () => {
                importCsvInput.click();
            });
            importCsvInput.addEventListener('change', async () => {
                const file = importCsvInput.files?.[0];
                if (!file) {
                    return;
                }
                await importSkillCsv(file);
                importCsvInput.value = '';
            });
        }

        const newMap = document.getElementById('btn-new-skill-map');
        if (newMap) {
            newMap.addEventListener('click', async () => {
                await createMap();
            });
        }

        const saveMap = document.getElementById('btn-save-skill-map');
        if (saveMap) {
            saveMap.addEventListener('click', async () => {
                await saveMapMeta();
            });
        }

        const deleteMap = document.getElementById('btn-delete-skill-map');
        if (deleteMap) {
            deleteMap.addEventListener('click', async () => {
                await deleteCurrentMap();
            });
        }

        const addCategoryBtn = document.getElementById('btn-add-skill-category');
        if (addCategoryBtn) {
            addCategoryBtn.addEventListener('click', () => {
                addCategory();
            });
        }

        const saveItems = document.getElementById('btn-save-skill-items');
        if (saveItems) {
            saveItems.addEventListener('click', async () => {
                await saveMapItems();
            });
        }

        const snapshotBtn = document.getElementById('btn-create-skill-snapshot');
        if (snapshotBtn) {
            snapshotBtn.addEventListener('click', async () => {
                await createSnapshot();
            });
        }

        const syncBtn = document.getElementById('btn-sync-skill-task-types');
        if (syncBtn) {
            syncBtn.addEventListener('click', async () => {
                await syncToTaskTypes();
            });
        }

        const exportSkillBtn = document.getElementById('btn-export-skill-map');
        if (exportSkillBtn) {
            exportSkillBtn.addEventListener('click', async () => {
                try {
                    await exportSkillMapExcel();
                } catch (error) {
                    alert((feedback('export', 'Export failed')) + ': ' + (error.message || error));
                }
            });
        }

        const exportAnalyticsBtn = document.getElementById('btn-export-skill-analytics');
        if (exportAnalyticsBtn) {
            exportAnalyticsBtn.addEventListener('click', async () => {
                try {
                    await exportSkillAnalyticsExcel();
                } catch (error) {
                    alert((feedback('export', 'Export failed')) + ': ' + (error.message || error));
                }
            });
        }

        const saveProgressBtn = document.getElementById('btn-save-skill-progress');
        if (saveProgressBtn) {
            saveProgressBtn.addEventListener('click', async () => {
                await saveProgress();
            });
        }

        const bulkReloadBtn = document.getElementById('btn-skill-bulk-reload');
        if (bulkReloadBtn) {
            bulkReloadBtn.addEventListener('click', async () => {
                if (!confirmDiscardBulkChanges()) {
                    return;
                }
                await loadBulkProgressScope();
            });
        }

        const bulkResetBtn = document.getElementById('btn-skill-bulk-reset');
        if (bulkResetBtn) {
            bulkResetBtn.addEventListener('click', () => {
                resetBulkChanges();
            });
        }
        const bulkResetDockBtn = document.getElementById('btn-skill-bulk-reset-floating');
        if (bulkResetDockBtn) {
            bulkResetDockBtn.addEventListener('click', () => {
                resetBulkChanges();
            });
        }

        const bulkSaveBtn = document.getElementById('btn-save-skill-bulk');
        if (bulkSaveBtn) {
            bulkSaveBtn.addEventListener('click', async () => {
                await saveBulkProgress();
            });
        }
        const bulkSaveDockBtn = document.getElementById('btn-save-skill-bulk-floating');
        if (bulkSaveDockBtn) {
            bulkSaveDockBtn.addEventListener('click', async () => {
                await saveBulkProgress();
            });
        }

        ['skill-bulk-include-parents', 'skill-bulk-include-children'].forEach((id) => {
            const checkbox = document.getElementById(id);
            if (!checkbox) {
                return;
            }
            checkbox.addEventListener('change', async () => {
                if (!confirmDiscardBulkChanges()) {
                    checkbox.checked = !checkbox.checked;
                    return;
                }
                await loadBulkProgressScope();
            });
        });

        window.addEventListener('resize', () => {
            syncBulkSectionScrollbars();
        });

        const ojtPlanForm = document.getElementById('ojt-plan-form');
        if (ojtPlanForm) {
            ojtPlanForm.addEventListener('submit', saveOjtPlan);
        }

        const ojtTaskForm = document.getElementById('ojt-task-form');
        if (ojtTaskForm) {
            ojtTaskForm.addEventListener('submit', saveOjtTask);
        }

        const exportOjtBtn = document.getElementById('btn-export-ojt-plan');
        if (exportOjtBtn) {
            exportOjtBtn.addEventListener('click', async () => {
                try {
                    await exportOjtPlanExcel();
                } catch (error) {
                    alert((feedback('export', 'Export failed')) + ': ' + (error.message || error));
                }
            });
        }

        window.addEventListener('app-language-changed', async () => {
            const container = document.getElementById('skills-container');
            if (container && container.style.display !== 'none') {
                await loadBootstrap();
            } else {
                translateSkillsTree();
            }
        });

    }

    function showToast(message) {
        const containerId = 'toast-container';
        let container = document.getElementById(containerId);
        if (!container) {
            container = document.createElement('div');
            container.id = containerId;
            container.className = 'position-fixed bottom-0 end-0 p-3';
            container.style.zIndex = '1080';
            document.body.appendChild(container);
        }

        const id = 'toast-' + Date.now();
        container.insertAdjacentHTML('beforeend', `
            <div id="${id}" class="toast" role="alert" aria-live="assertive" aria-atomic="true">
                <div class="toast-header">
                    <strong class="me-auto">通知</strong>
                    <button type="button" class="btn-close" data-bs-dismiss="toast" aria-label="Close"></button>
                </div>
                <div class="toast-body">${escapeHtml(message)}</div>
            </div>
        `);

        const element = document.getElementById(id);
        if (element) {
            const toast = new bootstrap.Toast(element, { delay: 2800 });
            toast.show();
            setTimeout(() => element.remove(), 3500);
        }
    }

    function setText(id, value) {
        const el = document.getElementById(id);
        if (el) {
            el.textContent = value;
        }
    }

    function formatMonthInput(date) {
        return `${date.getFullYear()}-${pad(date.getMonth() + 1)}`;
    }

    function formatDateTime(value) {
        if (!value) {
            return '-';
        }
        const date = new Date(String(value).replace(' ', 'T'));
        if (Number.isNaN(date.getTime())) {
            return String(value);
        }
        return date.toLocaleString('ja-JP', {
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit'
        });
    }

    function parseDate(value) {
        if (!value) {
            return null;
        }
        const date = new Date(String(value).includes('T') ? String(value) : `${value}T00:00:00`);
        if (Number.isNaN(date.getTime())) {
            return null;
        }
        return startOfDay(date);
    }

    function startOfDay(date) {
        const d = new Date(date);
        d.setHours(0, 0, 0, 0);
        return d;
    }

    function addDays(date, days) {
        const d = new Date(date);
        d.setDate(d.getDate() + Number(days || 0));
        return startOfDay(d);
    }

    function daysBetween(a, b) {
        return Math.round((startOfDay(b).getTime() - startOfDay(a).getTime()) / 86400000);
    }

    function pad(value) {
        return String(value).padStart(2, '0');
    }

    function shortText(value, maxLen) {
        const str = String(value || '');
        if (str.length <= maxLen) {
            return str;
        }
        return str.slice(0, Math.max(1, maxLen - 1)) + '…';
    }

    function sanitizeFileName(value) {
        return String(value || 'export')
            .replace(/[\\/:*?"<>|]/g, '_')
            .replace(/\s+/g, '_')
            .slice(0, 80);
    }

    function excelCell(value, style = 'sCell', type = null, mergeAcross = 0) {
        const isNumber = type === 'Number' || (!type && typeof value === 'number' && Number.isFinite(value));
        return {
            value: value ?? '',
            style,
            type: isNumber ? 'Number' : 'String',
            mergeAcross: Number(mergeAcross || 0)
        };
    }

    function ensureXlsxLibrary() {
        if (typeof XLSX === 'undefined') {
            throw new Error('XLSXライブラリの読み込みに失敗しました。ページを再読み込みしてください。');
        }
    }

    function sanitizeSheetName(value, fallback) {
        const name = String(value || fallback || 'Sheet')
            .replace(/[\\/*?:[\]]/g, '_')
            .trim();
        return (name || 'Sheet').slice(0, 31);
    }

    function downloadExcelWorkbook(filename, sheets) {
        ensureXlsxLibrary();
        const workbook = XLSX.utils.book_new();
        const safeSheets = (Array.isArray(sheets) ? sheets : []).filter(Boolean);
        safeSheets.forEach((sheet, index) => {
            const ws = buildWorksheetFromSheet(sheet);
            const name = sanitizeSheetName(sheet?.name, `Sheet${index + 1}`);
            XLSX.utils.book_append_sheet(workbook, ws, name);
        });
        XLSX.writeFile(workbook, filename, {
            bookType: 'xlsx',
            compression: true
        });
    }

    function buildWorksheetFromSheet(sheet) {
        const ws = {};
        const rows = Array.isArray(sheet?.rows) ? sheet.rows : [];
        const merges = [];
        let maxRow = 0;
        let maxCol = 0;

        rows.forEach((row, rowIndex) => {
            maxRow = Math.max(maxRow, rowIndex);
            if (!Array.isArray(row)) {
                return;
            }
            row.forEach((cell, colIndex) => {
                maxCol = Math.max(maxCol, colIndex);
                const payload = (cell && typeof cell === 'object' && !Array.isArray(cell))
                    ? cell
                    : excelCell(cell ?? '');
                const cellAddress = XLSX.utils.encode_cell({ r: rowIndex, c: colIndex });
                const isNumber = payload.type === 'Number';
                const rawValue = payload.value ?? '';
                const cellValue = isNumber ? Number(rawValue || 0) : String(rawValue);
                const hasValue = isNumber ? Number.isFinite(cellValue) : cellValue !== '';
                const style = styleById(payload.style);
                if (hasValue || style || Number(payload.mergeAcross || 0) > 0) {
                    ws[cellAddress] = {
                        t: isNumber ? 'n' : 's',
                        v: isNumber ? (Number.isFinite(cellValue) ? cellValue : 0) : cellValue
                    };
                    if (style) {
                        ws[cellAddress].s = style;
                    }
                }
                if (Number(payload.mergeAcross || 0) > 0) {
                    merges.push({
                        s: { r: rowIndex, c: colIndex },
                        e: { r: rowIndex, c: colIndex + Number(payload.mergeAcross || 0) }
                    });
                }
            });
        });

        (Array.isArray(sheet?.merges) ? sheet.merges : []).forEach((range) => {
            if (range && range.s && range.e) {
                merges.push(range);
            }
        });

        if (maxRow === 0 && maxCol === 0 && !ws.A1) {
            ws.A1 = { t: 's', v: '' };
        }
        ws['!ref'] = XLSX.utils.encode_range({
            s: { r: 0, c: 0 },
            e: { r: Math.max(0, maxRow), c: Math.max(0, maxCol) }
        });
        if (merges.length) {
            ws['!merges'] = merges;
        }
        const columns = Array.isArray(sheet?.columns) ? sheet.columns : [];
        if (columns.length) {
            ws['!cols'] = columns.map((width) => ({
                wch: Math.max(6, Math.round(Number(width || 90) / 7))
            }));
        }
        return ws;
    }

    function styleById(id) {
        const border = {
            top: { style: 'thin', color: { rgb: 'D9DFE7' } },
            bottom: { style: 'thin', color: { rgb: 'D9DFE7' } },
            left: { style: 'thin', color: { rgb: 'D9DFE7' } },
            right: { style: 'thin', color: { rgb: 'D9DFE7' } }
        };
        const base = {
            font: { name: 'Meiryo', sz: 10, color: { rgb: '1F2933' } },
            alignment: { vertical: 'center' },
            border
        };
        const styles = {
            sCell: base,
            sCellCenter: { ...base, alignment: { vertical: 'center', horizontal: 'center' } },
            sHeader: {
                ...base,
                font: { ...base.font, bold: true, color: { rgb: '17324D' } },
                fill: { fgColor: { rgb: 'E7EDF5' } }
            },
            sHeaderCenter: {
                ...base,
                font: { ...base.font, bold: true, sz: 9, color: { rgb: '17324D' } },
                alignment: { vertical: 'center', horizontal: 'center' },
                fill: { fgColor: { rgb: 'E7EDF5' } }
            },
            sTemplateHeaderCenter: {
                ...base,
                font: { ...base.font, bold: true, sz: 9, color: { rgb: '5A4208' } },
                alignment: { vertical: 'center', horizontal: 'center' },
                fill: { fgColor: { rgb: 'FDF3D4' } }
            },
            sTitle: {
                ...base,
                font: { ...base.font, bold: true, sz: 14, color: { rgb: '0F3057' } },
                fill: { fgColor: { rgb: 'EAF2FF' } }
            },
            sSection: {
                ...base,
                font: { ...base.font, bold: true, color: { rgb: '1C4A7E' } },
                fill: { fgColor: { rgb: 'F1F6FD' } }
            },
            sNumber: { ...base, alignment: { vertical: 'center', horizontal: 'right' }, numFmt: '0' },
            sPercent: { ...base, alignment: { vertical: 'center', horizontal: 'right' }, numFmt: '0.0' },
            sDone: {
                ...base,
                alignment: { vertical: 'center', horizontal: 'center' },
                font: { ...base.font, bold: true, color: { rgb: '0A6A2A' } },
                fill: { fgColor: { rgb: 'E6F4EA' } }
            },
            sBarPlanned: {
                ...base,
                alignment: { vertical: 'center', horizontal: 'center' },
                font: { ...base.font, bold: true, sz: 9, color: { rgb: 'FFFFFF' } },
                fill: { fgColor: { rgb: '6C7F95' } }
            },
            sBarProgress: {
                ...base,
                alignment: { vertical: 'center', horizontal: 'center' },
                font: { ...base.font, bold: true, sz: 9, color: { rgb: 'FFFFFF' } },
                fill: { fgColor: { rgb: '2F75B5' } }
            },
            sBarBlocked: {
                ...base,
                alignment: { vertical: 'center', horizontal: 'center' },
                font: { ...base.font, bold: true, sz: 9, color: { rgb: 'FFFFFF' } },
                fill: { fgColor: { rgb: 'C0504D' } }
            },
            sBarDone: {
                ...base,
                alignment: { vertical: 'center', horizontal: 'center' },
                font: { ...base.font, bold: true, sz: 9, color: { rgb: 'FFFFFF' } },
                fill: { fgColor: { rgb: '3C8D40' } }
            },
            sTemplateTitle: {
                ...base,
                font: { ...base.font, bold: true, sz: 14, color: { rgb: '1F2933' } },
                alignment: { vertical: 'center', horizontal: 'left' }
            },
            sTemplateWorkplace: {
                ...base,
                font: { ...base.font, bold: true, sz: 12, color: { rgb: '1F2933' } },
                alignment: { vertical: 'center', horizontal: 'left' }
            },
            sLegend: {
                ...base,
                alignment: { vertical: 'top', horizontal: 'left', wrapText: true },
                font: { ...base.font, sz: 10 },
                fill: { fgColor: { rgb: 'F8FBFF' } }
            },
            sCategory: {
                ...base,
                alignment: { vertical: 'center', horizontal: 'center', wrapText: true },
                font: { ...base.font, bold: true },
                fill: { fgColor: { rgb: 'F2F5FA' } }
            },
            sSkillItem: { ...base, alignment: { vertical: 'center', horizontal: 'left', wrapText: true } },
            sSkillDesc: { ...base, alignment: { vertical: 'center', horizontal: 'left', wrapText: true }, font: { ...base.font, sz: 9 } },
            sDifficulty: { ...base, alignment: { vertical: 'center', horizontal: 'center' }, numFmt: '0', fill: { fgColor: { rgb: 'EEF3FA' } } },
            sMaxPoint: {
                ...base,
                alignment: { vertical: 'center', horizontal: 'center' },
                font: { ...base.font, bold: true, color: { rgb: '0F5A2B' } },
                fill: { fgColor: { rgb: 'EAF7ED' } }
            },
            sSummary: {
                ...base,
                alignment: { vertical: 'center', horizontal: 'center' },
                font: { ...base.font, bold: true },
                fill: { fgColor: { rgb: 'E7EDF5' } }
            },
            sSummaryNumber: {
                ...base,
                alignment: { vertical: 'center', horizontal: 'right' },
                font: { ...base.font, bold: true },
                fill: { fgColor: { rgb: 'F2F6FB' } },
                numFmt: '0.0'
            },
            sRankStar: { ...base, alignment: { vertical: 'center', horizontal: 'center' }, font: { ...base.font, bold: true, color: { rgb: 'B07D00' } }, fill: { fgColor: { rgb: 'FFF4CC' } } },
            sRankGreat: { ...base, alignment: { vertical: 'center', horizontal: 'center' }, font: { ...base.font, bold: true, color: { rgb: '1F6A8A' } }, fill: { fgColor: { rgb: 'DFF2FF' } } },
            sRankGood: { ...base, alignment: { vertical: 'center', horizontal: 'center' }, font: { ...base.font, bold: true, color: { rgb: '226B28' } }, fill: { fgColor: { rgb: 'E7F7E7' } } },
            sRankNormal: { ...base, alignment: { vertical: 'center', horizontal: 'center' }, font: { ...base.font, bold: true, color: { rgb: '2E5C88' } } },
            sRankSlow: { ...base, alignment: { vertical: 'center', horizontal: 'center' }, font: { ...base.font, bold: true, color: { rgb: '8D5A00' } } },
            sRankAssist: { ...base, alignment: { vertical: 'center', horizontal: 'center' }, font: { ...base.font, bold: true, color: { rgb: '915A0A' } }, fill: { fgColor: { rgb: 'FFF1E0' } } },
            sRankNone: { ...base, alignment: { vertical: 'center', horizontal: 'center' }, font: { ...base.font, color: { rgb: '8B97A6' } } }
        };
        return styles[String(id || 'sCell')] || styles.sCell;
    }

    function formatDate(date) {
        if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
            return '-';
        }
        return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
    }

    function buildExportStamp() {
        const now = new Date();
        const yyyy = now.getFullYear();
        const mm = pad(now.getMonth() + 1);
        const dd = pad(now.getDate());
        const hh = pad(now.getHours());
        const mi = pad(now.getMinutes());
        return `${yyyy}${mm}${dd}_${hh}${mi}`;
    }

    function escapeHtml(value) {
        return String(value || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    return {
        setupEventListeners,
        showSkills,
        exportDepartmentSkillMapExcel: exportSkillMapExcelByDepartment
    };
})();
