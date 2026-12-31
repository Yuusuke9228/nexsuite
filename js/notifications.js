/**
 * 通知ベル管理モジュール
 */
const NotificationBell = (function () {
    let pollTimer = null;
    let latestItems = [];
    let pageItems = [];

    function getElements() {
        return {
            menu: document.getElementById('notification-menu'),
            dropdownToggle: document.getElementById('notification-dropdown'),
            badge: document.getElementById('notification-count'),
            list: document.getElementById('notification-list'),
            empty: document.getElementById('notification-empty'),
            readAll: document.getElementById('btn-notification-read-all'),
            openCenter: document.getElementById('btn-open-notification-center'),
            pageContainer: document.getElementById('notifications-container'),
            pageFilter: document.getElementById('notification-page-filter'),
            pageRefresh: document.getElementById('btn-notification-refresh'),
            pageReadAll: document.getElementById('btn-notification-read-all-page'),
            pageError: document.getElementById('notifications-page-error'),
            pageBody: document.getElementById('notifications-page-table-body'),
            pageEmpty: document.getElementById('notifications-page-empty')
        };
    }

    function canUse() {
        return !!(typeof Auth !== 'undefined' && typeof Auth.getCurrentUser === 'function' && Auth.getCurrentUser());
    }

    function startPolling() {
        stopPolling();
        if (!canUse()) {
            return;
        }
        loadNotifications();
        pollTimer = setInterval(loadNotifications, 60000);
    }

    function stopPolling() {
        if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    async function loadNotifications() {
        if (!canUse()) {
            return;
        }

        const els = getElements();
        if (!els.menu || !els.badge || !els.list) {
            return;
        }

        try {
            const res = await API.call('notifications', 'GET', { limit: 20 });
            latestItems = Array.isArray(res?.items) ? res.items : [];
            renderBadge(Number(res?.unread_count || 0));
            renderList(latestItems);
            if (isCenterVisible()) {
                await loadNotificationCenter(true);
            }
        } catch (error) {
            console.warn('通知の読み込みに失敗:', error);
        }
    }

    function renderBadge(count) {
        const { menu, badge } = getElements();
        if (!menu || !badge) {
            return;
        }

        if (!canUse()) {
            menu.style.display = 'none';
            return;
        }

        menu.style.display = 'block';
        if (count > 0) {
            badge.style.display = 'inline-flex';
            badge.textContent = String(Math.min(99, count));
        } else {
            badge.style.display = 'none';
            badge.textContent = '0';
        }
    }

    function renderList(items) {
        const { list, empty } = getElements();
        if (!list || !empty) {
            return;
        }

        if (!items.length) {
            list.innerHTML = '';
            empty.style.display = 'block';
            return;
        }

        empty.style.display = 'none';
        list.innerHTML = items.map((item) => {
            const unreadClass = item.read_at ? '' : ' unread';
            const link = item.link_url ? ` data-link="${escapeHtml(item.link_url)}"` : '';
            return `
                <button type="button" class="dropdown-item notification-item${unreadClass}" data-id="${Number(item.id || 0)}" data-source="${escapeHtml(item.source || 'app')}"${link}>
                    <div class="notification-item-title">${escapeHtml(item.title || '通知')}</div>
                    <div class="notification-item-body">${escapeHtml(item.message || '')}</div>
                    <div class="notification-item-time">${escapeHtml(formatDateTime(item.created_at))}</div>
                </button>
            `;
        }).join('');

        list.querySelectorAll('.notification-item').forEach((button) => {
            button.addEventListener('click', async () => {
                const id = Number(button.dataset.id || 0);
                const source = button.dataset.source || 'app';
                const link = button.dataset.link || '';
                if (id > 0) {
                    await markRead(id, source, true);
                }
                if (link) {
                    openLink(link);
                }
                await loadNotifications();
            });
        });
    }

    function renderNotificationCenter(items) {
        const els = getElements();
        const body = els.pageBody;
        const empty = els.pageEmpty;
        if (!body || !empty) {
            return;
        }

        const mode = els.pageFilter ? els.pageFilter.value : 'all';
        const rows = (items || []).filter((item) => (mode === 'unread' ? !item.read_at : true));

        if (!rows.length) {
            body.innerHTML = '';
            empty.style.display = 'block';
            return;
        }

        empty.style.display = 'none';
        body.innerHTML = rows.map((item) => {
            const unread = item.read_at ? '' : 'notification-row-unread';
            const state = item.read_at
                ? '<span class="badge text-bg-light border">既読</span>'
                : '<span class="badge text-bg-primary">未読</span>';
            const linkBtn = item.link_url
                ? `<button type="button" class="btn btn-sm btn-outline-primary notification-page-open" data-id="${Number(item.id || 0)}" data-source="${escapeHtml(item.source || 'app')}" data-link="${escapeHtml(item.link_url)}">開く</button>`
                : '';
            const readBtn = item.read_at
                ? '<button type="button" class="btn btn-sm btn-outline-secondary" disabled>既読済</button>'
                : `<button type="button" class="btn btn-sm btn-outline-secondary notification-page-read" data-id="${Number(item.id || 0)}" data-source="${escapeHtml(item.source || 'app')}">既読</button>`;
            return `
                <tr class="${unread}">
                    <td>${state}</td>
                    <td>${escapeHtml(formatDateTime(item.created_at, true))}</td>
                    <td><span class="badge text-bg-light border">${escapeHtml(formatKind(item))}</span></td>
                    <td>${escapeHtml(item.title || '通知')}</td>
                    <td>${escapeHtml(item.message || '')}</td>
                    <td class="d-flex gap-1">
                        ${readBtn}
                        ${linkBtn}
                    </td>
                </tr>
            `;
        }).join('');

        body.querySelectorAll('.notification-page-read').forEach((button) => {
            button.addEventListener('click', async () => {
                const id = Number(button.dataset.id || 0);
                const source = button.dataset.source || 'app';
                if (id > 0) {
                    await markRead(id, source);
                }
            });
        });

        body.querySelectorAll('.notification-page-open').forEach((button) => {
            button.addEventListener('click', async () => {
                const id = Number(button.dataset.id || 0);
                const source = button.dataset.source || 'app';
                const link = button.dataset.link || '';
                if (id > 0) {
                    await markRead(id, source, true);
                }
                if (link) {
                    openLink(link);
                }
                await loadNotificationCenter(true);
                await loadNotifications();
            });
        });
    }

    function isCenterVisible() {
        const { pageContainer } = getElements();
        return !!(pageContainer && pageContainer.style.display !== 'none');
    }

    async function loadNotificationCenter(silent = false) {
        if (!canUse()) {
            return;
        }
        const els = getElements();
        if (!els.pageBody) {
            return;
        }
        if (els.pageError && !silent) {
            els.pageError.style.display = 'none';
        }

        try {
            const res = await API.call('notifications', 'GET', { limit: 100 });
            pageItems = Array.isArray(res?.items) ? res.items : [];
            renderNotificationCenter(pageItems);
            renderBadge(Number(res?.unread_count || 0));
        } catch (error) {
            if (els.pageError) {
                els.pageError.textContent = 'Notification listの読み込みに失敗しました: ' + (error.message || error);
                els.pageError.style.display = 'block';
            } else {
                console.warn('Notification listの読み込みに失敗:', error);
            }
        }
    }

    function hideNonNotificationContainers() {
        window.resetEditorWorkspace?.();
        window.setAppScreenMode?.('notifications');
        const ids = [
            'projects-container',
            'departments-container',
            'project-editor-container',
            'users-container',
            'plan-board-container',
            'dashboard-container',
            'skills-container',
            'system-settings-container',
            'login-container'
        ];
        ids.forEach((id) => {
            const element = document.getElementById(id);
            if (element) {
                element.style.display = 'none';
            }
        });
    }

    function showNotificationCenter() {
        if (!canUse()) {
            return;
        }

        const { pageContainer, dropdownToggle } = getElements();
        if (!pageContainer) {
            return;
        }

        hideNonNotificationContainers();
        pageContainer.style.display = 'block';
        if (dropdownToggle) {
            bootstrap.Dropdown.getInstance(dropdownToggle)?.hide();
        }
        loadNotificationCenter();
    }

    function openLink(link) {
        if (!link) {
            return;
        }
        if (/^https?:\/\//i.test(link)) {
            window.open(link, '_blank', 'noopener');
            return;
        }
        window.location.href = link;
    }

    async function markRead(id, source, skipReload) {
        try {
            await API.call(`notifications/${id}/read`, 'POST', { source });
            if (!skipReload) {
                await loadNotifications();
                if (isCenterVisible()) {
                    await loadNotificationCenter(true);
                }
            }
        } catch (error) {
            console.warn('通知既読化に失敗:', error);
        }
    }

    async function markAllRead() {
        try {
            await API.call('notifications/read-all', 'POST');
            await loadNotifications();
            if (isCenterVisible()) {
                await loadNotificationCenter(true);
            }
        } catch (error) {
            alert('Failed to mark the notification as read: ' + (error.message || error));
        }
    }

    function formatDateTime(value, withYear = false) {
        if (!value) {
            return '-';
        }
        const date = new Date(String(value).replace(' ', 'T'));
        if (Number.isNaN(date.getTime())) {
            return String(value);
        }
        const option = {
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit'
        };
        if (withYear) {
            option.year = 'numeric';
        }
        return date.toLocaleString('ja-JP', option);
    }

    function formatKind(item) {
        const source = String(item?.source || 'app');
        const kind = String(item?.kind || 'info');
        if (source === 'learning') {
            return '学習';
        }
        if (kind.includes('approval')) {
            return '承認';
        }
        if (kind.includes('plan')) {
            return '計画';
        }
        if (kind.includes('reminder')) {
            return 'リマインド';
        }
        return '通知';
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
        const {
            readAll,
            openCenter,
            pageFilter,
            pageRefresh,
            pageReadAll,
            pageContainer
        } = getElements();
        if (readAll) {
            readAll.addEventListener('click', async (e) => {
                e.preventDefault();
                await markAllRead();
            });
        }
        if (openCenter) {
            openCenter.addEventListener('click', (e) => {
                e.preventDefault();
                showNotificationCenter();
            });
        }
        if (pageFilter) {
            pageFilter.addEventListener('change', () => {
                renderNotificationCenter(pageItems);
            });
        }
        if (pageRefresh) {
            pageRefresh.addEventListener('click', async () => {
                await loadNotificationCenter();
            });
        }
        if (pageReadAll) {
            pageReadAll.addEventListener('click', async () => {
                await markAllRead();
            });
        }

        window.addEventListener('auth-state-changed', () => {
            if (canUse()) {
                startPolling();
            } else {
                stopPolling();
                const els = getElements();
                if (els.menu) {
                    els.menu.style.display = 'none';
                }
                if (pageContainer) {
                    pageContainer.style.display = 'none';
                }
            }
        });

        if (canUse()) {
            startPolling();
        }
    }

    return {
        setupEventListeners,
        loadNotifications,
        startPolling,
        stopPolling,
        showNotificationCenter,
        loadNotificationCenter
    };
})();
