/**
 * スキルlarge項目に紐づくRelated materials（manual / knowledge）displayモジュール
 */
const SkillResources = (function () {
    async function showFromLocation() {
        window.resetEditorWorkspace?.();
        window.setAppScreenMode?.('skill-resources');
        hideOtherContainers();

        const container = document.getElementById('skill-resources-container');
        if (container) {
            container.style.display = 'block';
        }

        const params = new URLSearchParams(window.location.search);
        const mapId = Number(params.get('map_id') || 0) || 0;
        const categoryId = Number(params.get('category_id') || 0) || 0;
        if (mapId <= 0 || categoryId <= 0) {
            renderError('必要なパラメータが不足しています。スキルマップ画面から開き直してください。');
            return;
        }

        await loadResources(mapId, categoryId);
    }

    function setupEventListeners() {
        document.getElementById('btn-skill-resources-reload')?.addEventListener('click', async () => {
            await showFromLocation();
        });

        document.getElementById('btn-skill-resources-back')?.addEventListener('click', (event) => {
            event.preventDefault();
            if (window.opener && !window.opener.closed) {
                window.close();
                return;
            }
            if (typeof Skills !== 'undefined' && typeof Skills.showSkills === 'function') {
                Skills.showSkills();
            }
        });

        window.addEventListener('app-language-changed', async () => {
            const container = document.getElementById('skill-resources-container');
            if (container && container.style.display !== 'none') {
                await showFromLocation();
            }
        });
    }

    async function loadResources(mapId, categoryId) {
        setLoading(true);
        clearError();

        try {
            const payload = await API.call(`skill-maps/${mapId}/resources`, 'GET', {
                category_id: categoryId,
                language_code: getCurrentContentLanguage()
            });
            render(payload || {});
        } catch (error) {
            renderError(`Related materialsの読み込みに失敗しました: ${error.message || error}`);
        } finally {
            setLoading(false);
        }
    }

    function render(payload) {
        const content = document.getElementById('skill-resources-content');
        if (content) {
            content.style.display = 'block';
        }

        const map = payload?.map || {};
        const category = payload?.category || {};
        const projects = Array.isArray(payload?.projects) ? payload.projects : [];
        const knowledgeAssets = Array.isArray(payload?.knowledge_assets) ? payload.knowledge_assets : [];
        const taskTypes = Array.isArray(category?.task_types) ? category.task_types : [];

        setText('skill-resources-category-title', category?.name || 'Related materials');
        setText(
            'skill-resources-map-meta',
            `${map?.department_name || '組織Not set'} / ${map?.title || 'スキルマップ'} / ${map?.version_month || '-'}`
        );

        setText('skill-resources-total-count', String(projects.length + knowledgeAssets.length));
        setText('skill-resources-project-count', String(projects.length));
        setText('skill-resources-knowledge-count', String(knowledgeAssets.length));
        setText('skill-resources-task-count', String(taskTypes.length));
        setText('skill-resources-project-count-badge', String(projects.length));
        setText('skill-resources-knowledge-count-badge', String(knowledgeAssets.length));

        renderTaskTypes(taskTypes);
        renderProjects(projects);
        renderKnowledgeAssets(knowledgeAssets);
    }

    function renderTaskTypes(taskTypes) {
        const container = document.getElementById('skill-resources-task-type-list');
        if (!container) {
            return;
        }

        if (!taskTypes.length) {
            container.innerHTML = '<span class="text-muted small">一致するTask typeはまだありません。small項目名と同名のTask typeを登録するとRelated materialsを拾えるようになります。</span>';
            return;
        }

        container.innerHTML = taskTypes
            .map((taskType) => `<span class="badge rounded-pill text-bg-light skill-resource-task-chip">${escapeHtml(taskType?.name || '')}</span>`)
            .join('');
    }

    function renderProjects(projects) {
        const container = document.getElementById('skill-resources-project-list');
        if (!container) {
            return;
        }

        if (!projects.length) {
            container.innerHTML = '<div class="text-muted small">Related manualsはありません。</div>';
            return;
        }

        container.innerHTML = projects.map((project) => `
            <a class="list-group-item list-group-item-action skill-resource-list-item" href="view.html?id=${Number(project.id)}" target="_blank" rel="noopener noreferrer">
                <div class="skill-resource-list-head">
                    <strong>${escapeHtml(project.title || '無題')}</strong>
                    <span class="badge rounded-pill bg-primary-subtle text-primary-emphasis">${escapeHtml(getProjectStatusLabel(project.status))}</span>
                </div>
                <div class="skill-resource-list-meta">
                    <span>${escapeHtml(project.department_name || '組織Not set')}</span>
                    <span>${escapeHtml(project.task_name || 'Task typeNot set')}</span>
                    <span>${escapeHtml(project.creator_name || '-')}</span>
                </div>
                <div class="skill-resource-list-summary">${escapeHtml((project.description || '').trim() || '説明はありません。')}</div>
            </a>
        `).join('');
    }

    function renderKnowledgeAssets(knowledgeAssets) {
        const container = document.getElementById('skill-resources-knowledge-list');
        if (!container) {
            return;
        }

        if (!knowledgeAssets.length) {
            container.innerHTML = '<div class="text-muted small">Related knowledgeはありません。</div>';
            return;
        }

        container.innerHTML = knowledgeAssets.map((asset) => `
            <a class="list-group-item list-group-item-action skill-resource-list-item" href="knowledge.html?asset=${Number(asset.id)}" target="_blank" rel="noopener noreferrer">
                <div class="skill-resource-list-head">
                    <strong>${escapeHtml(asset.title || '無題')}</strong>
                    <span class="badge rounded-pill bg-success-subtle text-success-emphasis">${escapeHtml(getKnowledgeTypeLabel(asset.asset_type))}</span>
                </div>
                <div class="skill-resource-list-meta">
                    <span>${escapeHtml(asset.department_name || '組織Not set')}</span>
                    <span>${escapeHtml(asset.task_name || 'Task typeNot set')}</span>
                    <span>${escapeHtml(asset.updated_by_name || asset.creator_name || '-')}</span>
                </div>
                <div class="skill-resource-list-summary">${escapeHtml((asset.summary || '').trim() || 'Summaryはありません。')}</div>
            </a>
        `).join('');
    }

    function getCurrentContentLanguage() {
        return window.AppI18n?.getContentLanguage?.() || window.AppI18n?.getLanguage?.() || 'ja';
    }

    function getProjectStatusLabel(status) {
        switch (String(status || 'draft')) {
            case 'published':
                return '公開';
            case 'archived':
                return 'アーカイブ';
            default:
                return '下書き';
        }
    }

    function getKnowledgeTypeLabel(type) {
        switch (String(type || 'document')) {
            case 'video_manual':
                return '動画manual';
            case 'procedure':
                return 'Steps';
            case 'policy':
                return '規程';
            case 'training':
                return '教育';
            case 'checklist':
                return 'チェック';
            case 'qa':
                return 'Q&A';
            case 'note':
                return 'memo';
            default:
                return 'ドキュメント';
        }
    }

    function hideOtherContainers() {
        [
            'projects-container',
            'departments-container',
            'project-editor-container',
            'users-container',
            'plan-board-container',
            'dashboard-container',
            'skills-container',
            'notifications-container',
            'system-settings-container',
            'login-container'
        ].forEach((id) => {
            const el = document.getElementById(id);
            if (el) {
                el.style.display = 'none';
            }
        });
    }

    function setLoading(loading) {
        const loadingEl = document.getElementById('skill-resources-loading');
        const content = document.getElementById('skill-resources-content');
        if (loadingEl) {
            loadingEl.style.display = loading ? 'block' : 'none';
        }
        if (content && loading) {
            content.style.display = 'none';
        }
    }

    function renderError(message) {
        const content = document.getElementById('skill-resources-content');
        if (content) {
            content.style.display = 'none';
        }
        const errorEl = document.getElementById('skill-resources-error');
        if (errorEl) {
            errorEl.textContent = message;
            errorEl.style.display = 'block';
        } else {
            window.alert(message);
        }
    }

    function clearError() {
        const errorEl = document.getElementById('skill-resources-error');
        if (errorEl) {
            errorEl.textContent = '';
            errorEl.style.display = 'none';
        }
    }

    function setText(id, value) {
        const el = document.getElementById(id);
        if (el) {
            el.textContent = value;
        }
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
        showFromLocation
    };
})();
