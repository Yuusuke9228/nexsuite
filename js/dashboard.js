/**
 * administrator向け運用ダッシュボード
 */
const Dashboard = (function () {
    let currentDays = 30;

    function getCurrentLocale() {
        const language = window.AppI18n?.getContentLanguage?.() || window.AppI18n?.getLanguage?.() || 'ja';
        if (language === 'en') return 'en-US';
        if (language === 'ko') return 'ko-KR';
        if (language === 'zh-CN') return 'zh-CN';
        return 'ja-JP';
    }

    function translateDashboardTree() {
        window.AppI18n?.translateTree?.(document.getElementById('dashboard-container') || document.body);
    }

    function canUseDashboard() {
        return !!(typeof Auth !== 'undefined' && typeof Auth.isAdmin === 'function' && Auth.isAdmin());
    }

    function showDashboard() {
        if (!canUseDashboard()) {
            alert('運用ダッシュボードはadministratorのみ利用できます。');
            return;
        }

        window.resetEditorWorkspace?.();
        window.setAppScreenMode?.('dashboard');

        [
            'projects-container',
            'departments-container',
            'project-editor-container',
            'users-container',
            'plan-board-container',
            'skills-container',
            'notifications-container',
            'system-settings-container'
        ].forEach((id) => {
            const element = document.getElementById(id);
            if (element) {
                element.style.display = 'none';
            }
        });

        const dashboard = document.getElementById('dashboard-container');
        if (dashboard) {
            dashboard.style.display = 'block';
        }

        loadDashboard(currentDays);
    }

    async function loadDashboard(days = 30) {
        if (!canUseDashboard()) {
            return;
        }

        currentDays = Math.max(1, parseInt(days, 10) || 30);
        const loading = document.getElementById('dashboard-loading');
        const error = document.getElementById('dashboard-error');
        const content = document.getElementById('dashboard-content');

        if (loading) loading.style.display = 'block';
        if (error) error.style.display = 'none';
        if (content) content.style.display = 'none';

        try {
            const [reportData, aiLogs] = await Promise.all([
                API.call('reports/dashboard/overview', 'GET', { days: currentDays }),
                API.call('ai-procedure/admin/logs', 'GET', { limit: 30 }).catch(() => [])
            ]);
            renderDashboard(reportData || {}, Array.isArray(aiLogs) ? aiLogs : []);
            translateDashboardTree();
            if (content) content.style.display = 'block';
        } catch (err) {
            if (error) {
                error.textContent = 'ダッシュボードの読み込みに失敗しました: ' + (err.message || err);
                error.style.display = 'block';
                translateDashboardTree();
            }
        } finally {
            if (loading) loading.style.display = 'none';
        }
    }

    function renderDashboard(data, aiLogs = []) {
        const summary = data.summary || {};
        setText('ds-total-projects', formatNumber(summary.total_projects));
        setText('ds-published-projects', formatNumber(summary.published_projects));
        setText('ds-view-coverage-rate', formatPercent(summary.view_coverage_rate));
        setText('ds-completion-rate', formatPercent(summary.completion_rate));
        setText('ds-avg-watch-seconds', formatSeconds(summary.avg_watch_seconds));
        setText('ds-avg-quiz-score', summary.avg_quiz_score !== null && summary.avg_quiz_score !== undefined
            ? `${Number(summary.avg_quiz_score).toFixed(1)}点`
            : '-');

        renderDailyTrend(data.daily_trend || []);
        renderTopProjects(data.top_projects || []);
        renderViewerStats(data.viewer_stats || []);
        renderDepartmentStats(data.department_stats || []);
        renderRecentEvents(data.recent_events || []);
        renderAiLogs(aiLogs);
    }

    function renderDailyTrend(rows) {
        const container = document.getElementById('dashboard-daily-list');
        if (!container) return;

        if (!rows.length) {
            container.innerHTML = '<div class="text-muted">期間内のログがありません。</div>';
            return;
        }

        container.innerHTML = rows.map((row) => `
            <div class="dashboard-daily-row d-flex justify-content-between align-items-start gap-3 py-2 border-bottom">
                <div>
                    <div class="fw-semibold">${escapeHtml(formatDate(row.day))}</div>
                    <div class="small text-muted">quiz average ${formatQuizScore(row.avg_quiz_score)}</div>
                </div>
                <div class="text-end small">
                    <div>View ${formatNumber(row.open_count)}</div>
                    <div>完了 ${formatNumber(row.complete_count)}</div>
                    <div>${formatPercent(row.completion_rate)}</div>
                </div>
            </div>
        `).join('');
    }

    function renderTopProjects(rows) {
        const body = document.getElementById('dashboard-top-projects-body');
        if (!body) return;

        if (!rows.length) {
            body.innerHTML = '<tr><td colspan="5" class="text-muted text-center">データがありません。</td></tr>';
            return;
        }

        body.innerHTML = rows.map((row) => `
            <tr>
                <td>${escapeHtml(row.title || '-')}</td>
                <td>${escapeHtml(row.department_name || 'Not set')}</td>
                <td>${formatNumber(row.open_count)}</td>
                <td>${formatPercent(row.completion_rate)}</td>
                <td>${formatQuizScore(row.avg_quiz_score)}</td>
            </tr>
        `).join('');
    }

    function renderViewerStats(rows) {
        const body = document.getElementById('dashboard-viewer-stats-body');
        if (!body) return;

        if (!rows.length) {
            body.innerHTML = '<tr><td colspan="5" class="text-muted text-center">データがありません。</td></tr>';
            return;
        }

        body.innerHTML = rows.map((row) => `
            <tr>
                <td>${escapeHtml(row.viewer_label || '匿名')}</td>
                <td>${formatNumber(row.open_count)}</td>
                <td>${formatPercent(row.completion_rate)}</td>
                <td>${formatQuizScore(row.avg_quiz_score)}</td>
                <td>${escapeHtml(formatDateTime(row.last_activity_at))}</td>
            </tr>
        `).join('');
    }

    function renderDepartmentStats(rows) {
        const body = document.getElementById('dashboard-department-stats-body');
        if (!body) return;

        if (!rows.length) {
            body.innerHTML = '<tr><td colspan="4" class="text-muted text-center">データがありません。</td></tr>';
            return;
        }

        body.innerHTML = rows.map((row) => `
            <tr>
                <td>${escapeHtml(row.department_name || 'Not set')}</td>
                <td>${formatNumber(row.project_count)}</td>
                <td>${formatNumber(row.open_count)}</td>
                <td>${formatPercent(row.completion_rate)}</td>
            </tr>
        `).join('');
    }

    function renderRecentEvents(rows) {
        const body = document.getElementById('dashboard-recent-events-body');
        if (!body) return;

        if (!rows.length) {
            body.innerHTML = '<tr><td colspan="5" class="text-muted text-center">イベントがありません。</td></tr>';
            return;
        }

        body.innerHTML = rows.map((row) => `
            <tr>
                <td>${escapeHtml(formatDateTime(row.created_at))}</td>
                <td>${escapeHtml(row.viewer_label || '匿名')}</td>
                <td>${escapeHtml(formatEventType(row))}</td>
                <td>${escapeHtml(row.project_title || '-')}</td>
                <td>${escapeHtml(formatEventValue(row))}</td>
            </tr>
        `).join('');
    }

    function renderAiLogs(rows) {
        const body = document.getElementById('dashboard-ai-logs-body');
        if (!body) return;

        if (!rows.length) {
            body.innerHTML = '<tr><td colspan="6" class="text-muted text-center">AI analysis logはありません。</td></tr>';
            return;
        }

        body.innerHTML = rows.map((row) => `
            <tr>
                <td>${escapeHtml(formatDateTime(row.created_at))}</td>
                <td>${escapeHtml(row.project_title || `#${row.project_id || '-'}`)}</td>
                <td>${escapeHtml(row.video_type || '-')}</td>
                <td>${escapeHtml(row.analysis_mode || '-')}</td>
                <td>${escapeHtml(row.pipeline_route || '-')}</td>
                <td>${row.status === 'success' ? '<span class="badge text-bg-success">成功</span>' : '<span class="badge text-bg-danger">失敗</span>'}</td>
            </tr>
        `).join('');
    }

    function formatEventType(row) {
        const type = String(row?.event_type || '');
        const labels = {
            open: 'View開始',
            complete: '完了',
            quiz_submit: 'クイズ提出'
        };
        return labels[type] || type || '-';
    }

    function formatEventValue(row) {
        const type = String(row?.event_type || '');
        if (type === 'quiz_submit') {
            return row?.score !== null && row?.score !== undefined ? `${Number(row.score).toFixed(1)}点` : '-';
        }
        if (row?.watch_seconds !== null && row?.watch_seconds !== undefined && Number(row.watch_seconds) > 0) {
            return `${Math.round(Number(row.watch_seconds))}秒`;
        }
        return '-';
    }

    function setText(id, value) {
        const element = document.getElementById(id);
        if (element) {
            element.textContent = value;
        }
    }

    function formatNumber(value) {
        return Number(value || 0).toLocaleString(getCurrentLocale());
    }

    function formatPercent(value) {
        return `${Number(value || 0).toFixed(1)}%`;
    }

    function formatSeconds(value) {
        return `${Math.round(Number(value || 0))}s`;
    }

    function formatQuizScore(value) {
        if (value === null || value === undefined) {
            return '-';
        }
        const score = Number(value).toFixed(1);
        return getCurrentLocale() === 'ja-JP' ? `${score}点` : score;
    }

    function formatDate(value) {
        if (!value) return '-';
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) {
            return String(value);
        }
        return date.toLocaleDateString(getCurrentLocale(), { month: 'numeric', day: 'numeric' });
    }

    function formatDateTime(value) {
        if (!value) return '-';
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) {
            return String(value);
        }
        return date.toLocaleString(getCurrentLocale(), {
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit'
        });
    }

    function escapeHtml(value) {
        return String(value || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function setupEventListeners() {
        const nav = document.getElementById('nav-dashboard');
        if (nav) {
            nav.addEventListener('click', (e) => {
                e.preventDefault();
                showDashboard();
            });
        }

        const refresh = document.getElementById('btn-refresh-dashboard');
        if (refresh) {
            refresh.addEventListener('click', () => {
                loadDashboard(currentDays);
            });
        }

        const days = document.getElementById('dashboard-days');
        if (days) {
            days.addEventListener('change', () => {
                const value = parseInt(days.value, 10) || 30;
                loadDashboard(value);
            });
        }

        window.addEventListener('app-language-changed', () => {
            const dashboard = document.getElementById('dashboard-container');
            if (dashboard && dashboard.style.display !== 'none') {
                loadDashboard(currentDays);
            } else {
                translateDashboardTree();
            }
        });
    }

    return {
        loadDashboard,
        setupEventListeners,
        showDashboard
    };
})();
