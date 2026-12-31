/**
 * アプリケーションのメイン初期化処理
 */
let hasSyncedAppRoute = false;
let appRouteSyncSuppressed = false;

document.addEventListener('DOMContentLoaded', function () {
    const params = new URLSearchParams(window.location.search);
    const editId = params.get('edit');
    const requestedScreen = params.get('screen');
    let isFullscreenMode = params.get('fullscreen') === '1';

    if (isFullscreenMode && !editId) {
        clearEditorRouteState();
        isFullscreenMode = false;
    }

    // 認証モジュールの初期化
    const isAuthenticated = (typeof Auth !== 'undefined' && typeof Auth.init === 'function')
        ? Auth.init()
        : false;

    // イベントリスナーの設定
    const setupPairs = [
        ['Auth', () => (typeof Auth !== 'undefined' ? Auth : null)],
        ['Projects', () => (typeof Projects !== 'undefined' ? Projects : null)],
        ['Departments', () => (typeof Departments !== 'undefined' ? Departments : null)],
        ['Editor', () => (typeof Editor !== 'undefined' ? Editor : null)],
        ['Users', () => (typeof Users !== 'undefined' ? Users : null)],
        ['PlanBoard', () => (typeof PlanBoard !== 'undefined' ? PlanBoard : null)],
        ['Dashboard', () => (typeof Dashboard !== "undefined" ? Dashboard : null)],
        ['NotificationBell', () => (typeof NotificationBell !== "undefined" ? NotificationBell : null)],
        ['Skills', () => (typeof Skills !== "undefined" ? Skills : null)],
        ['SkillResources', () => (typeof SkillResources !== "undefined" ? SkillResources : null)]
    ];
    setupPairs.forEach(([name, resolver]) => {
        try {
            const moduleRef = resolver();
            if (moduleRef && typeof moduleRef.setupEventListeners === 'function') {
                moduleRef.setupEventListeners();
            }
        } catch (error) {
            console.error(`${name}.setupEventListeners に失敗しました:`, error);
        }
    });

    // administratorauthorityチェック（UsersMenuのdisplay制御）
    function updateAdminFeatures() {
        const currentUser = (typeof Auth !== 'undefined' && typeof Auth.getCurrentUser === 'function')
            ? Auth.getCurrentUser()
            : null;
        if (currentUser && currentUser.role === 'admin') {
            // administratorauthorityを持つ場合、administrator用機能をdisplay
            document.querySelectorAll('.admin-only').forEach(el => {
                el.style.display = 'block';
            });
        } else {
            // administratorauthorityがない場合は非display
            document.querySelectorAll('.admin-only').forEach(el => {
                el.style.display = 'none';
            });
        }
    }

    // 認証Status変更時にadministratorauthorityチェックを実行
    window.addEventListener('auth-state-changed', updateAdminFeatures);

    // 初期Statusでも実行
    updateAdminFeatures();

    // 認証済みの場合はmanual一覧をdisplay
    if (isAuthenticated) {
        setProjectListWideMode(true, { historyMode: 'replace' });
        if (typeof Projects !== 'undefined' && typeof Projects.loadProjects === 'function') {
            Projects.loadProjects();
        }
        document.getElementById('projects-container').style.display = 'block';

        if (editId && typeof Projects !== 'undefined' && typeof Projects.openProjectEditor === 'function') {
            Projects.openProjectEditor(editId, { fullscreen: isFullscreenMode });
        } else if (requestedScreen) {
            applyIndexRouteFromLocation({ syncRoute: false });
        }
    } else {
        setFullscreenEditorMode(false);
        if (editId || isFullscreenMode) {
            clearEditorRouteState();
        }
        // 未認証の場合はLogin screenをdisplay
        document.getElementById('login-container').style.display = 'flex';
    }

    // カスタムイベントの生成
    window.dispatchEvent(new Event('app-loaded'));

    window.addEventListener('popstate', () => {
        if (!isAuthenticated) {
            return;
        }
        applyIndexRouteFromLocation({ syncRoute: false }).catch((error) => {
            console.warn('画面履歴の復元に失敗しました', error);
        });
    });

    if (document.body.classList.contains('fullscreen-editor')) {
        addFullscreenAssistButton();
    }
});

// すべてのコンテナを非displayにする関数
function hideAllContainers() {
    resetEditorWorkspace();
    const containers = [
        'projects-container',
        'departments-container',
        'project-editor-container',
        'users-container',
        'plan-board-container',
        'dashboard-container',
        'skills-container',
        'skill-resources-container',
        'notifications-container',
        'system-settings-container',
        'login-container'
    ];

    containers.forEach(containerId => {
        const container = document.getElementById(containerId);
        if (container) {
            container.style.display = 'none';
        }
    });
}

// グローバルに公開する
window.hideAllContainers = hideAllContainers;

function resetEditorWorkspace() {
    document.body.classList.remove('editor-workspace');
    document.body.classList.remove('project-list-mode');
    document.body.classList.remove('app-shell-wide');
    document.body.classList.remove('screen-projects');
    document.body.classList.remove('screen-plan-board');
    document.body.classList.remove('screen-notifications');
    document.body.classList.remove('screen-dashboard');
    document.body.classList.remove('screen-skills');
    document.body.classList.remove('screen-departments');
    document.body.classList.remove('screen-users');
    document.body.classList.remove('screen-settings');
    document.body.classList.remove('screen-editor');
    document.querySelector('.container.mt-4')?.classList.remove('editor-workspace-container');
    document.querySelector('.container.mt-4')?.classList.remove('project-list-container');
    document.querySelector('.container.mt-4')?.classList.remove('app-shell-container');
}

window.resetEditorWorkspace = resetEditorWorkspace;

function setAppScreenMode(mode, options = {}) {
    const body = document.body;
    const container = document.querySelector('.container.mt-4');
    const screenClasses = [
        'screen-projects',
        'screen-plan-board',
        'screen-notifications',
        'screen-dashboard',
        'screen-skills',
        'screen-skill-resources',
        'screen-departments',
        'screen-users',
        'screen-settings',
        'screen-editor'
    ];

    body.classList.remove(...screenClasses);
    body.classList.remove('app-shell-wide');
    container?.classList.remove('app-shell-container');

    if (!mode) {
        return;
    }

    const normalized = String(mode).trim();
    if (!normalized) {
        return;
    }

    body.classList.add(`screen-${normalized}`);
    if (normalized !== 'login') {
        body.classList.add('app-shell-wide');
        container?.classList.add('app-shell-container');
    }

    syncAppRouteWithScreen(normalized, options);
}

window.setAppScreenMode = setAppScreenMode;

function setProjectListWideMode(enabled, options = {}) {
    const isEnabled = !!enabled;
    document.body.classList.toggle('project-list-mode', isEnabled);
    document.querySelector('.container.mt-4')?.classList.toggle('project-list-container', isEnabled);
    if (isEnabled) {
        setAppScreenMode('projects', options);
    }
}

window.setProjectListWideMode = setProjectListWideMode;

function setFullscreenEditorMode(enabled) {
    document.body.classList.toggle('fullscreen-editor', !!enabled);

    const button = document.getElementById('btn-enter-browser-fullscreen');
    if (!enabled) {
        if (button) {
            button.remove();
        }
        return;
    }

    if (!button) {
        try {
            window.moveTo(0, 0);
            window.resizeTo(window.screen.availWidth, window.screen.availHeight);
        } catch (error) {
            console.warn('window maximize failed', error);
        }
        addFullscreenAssistButton();
    }
}

function clearEditorRouteState() {
    const url = new URL(window.location.href);
    let changed = false;

    ['edit', 'fullscreen'].forEach((key) => {
        if (url.searchParams.has(key)) {
            url.searchParams.delete(key);
            changed = true;
        }
    });

    if (!changed) {
        return;
    }

    const query = url.searchParams.toString();
    const nextUrl = `${url.pathname}${query ? `?${query}` : ''}${url.hash}`;
    window.history.replaceState({}, document.title, nextUrl);
}

function showSafeStartScreen(forceLogin = false) {
    setFullscreenEditorMode(false);
    clearEditorRouteState();
    hideAllContainers();

    const hasUser = typeof Auth !== 'undefined'
        && typeof Auth.getCurrentUser === 'function'
        && !!Auth.getCurrentUser();
    const targetId = forceLogin || !hasUser ? 'login-container' : 'projects-container';
    setProjectListWideMode(targetId === 'projects-container');
    const target = document.getElementById(targetId);
    if (target) {
        target.style.display = targetId === 'login-container' ? 'flex' : 'block';
    }
}

window.setFullscreenEditorMode = setFullscreenEditorMode;
window.clearEditorRouteState = clearEditorRouteState;
window.showSafeStartScreen = showSafeStartScreen;

function openRequestedScreen(screen, options = {}) {
    if (String(screen || '').trim() === 'projects') {
        setProjectListWideMode(true, options.syncRoute === false ? { syncRoute: false } : {});
        return;
    }

    const routes = {
        skills: 'nav-skills',
        departments: 'nav-departments',
        users: 'nav-users',
        dashboard: 'nav-dashboard',
        notifications: 'btn-open-notification-center',
        settings: 'nav-system-settings'
    };

    if (String(screen || '').trim() === 'skill-resources') {
        window.requestAnimationFrame(() => {
            const shouldSuppressRouteSync = options.syncRoute === false;
            if (shouldSuppressRouteSync) {
                appRouteSyncSuppressed = true;
            }
            try {
                window.SkillResources?.showFromLocation?.();
            } finally {
                if (shouldSuppressRouteSync) {
                    appRouteSyncSuppressed = false;
                    hasSyncedAppRoute = true;
                }
            }
        });
        return;
    }

    const targetId = routes[String(screen || '').trim()];
    if (!targetId) {
        return;
    }

    const trigger = document.getElementById(targetId);
    if (!trigger) {
        return;
    }

    window.requestAnimationFrame(() => {
        const shouldSuppressRouteSync = options.syncRoute === false;
        if (shouldSuppressRouteSync) {
            appRouteSyncSuppressed = true;
        }
        try {
            trigger.click();
        } finally {
            if (shouldSuppressRouteSync) {
                appRouteSyncSuppressed = false;
                hasSyncedAppRoute = true;
            }
        }
    });
}

function syncAppRouteWithScreen(mode, options = {}) {
    const normalized = String(mode || '').trim();
    if (!normalized || normalized === 'editor' || normalized === 'login' || appRouteSyncSuppressed) {
        return;
    }

    const url = new URL(window.location.href);
    url.searchParams.delete('edit');
    url.searchParams.delete('fullscreen');
    url.searchParams.set('screen', normalized);

    const nextUrl = `${url.pathname}${url.search}${url.hash}`;
    const currentUrl = `${url.pathname}${window.location.search}${window.location.hash}`;
    if (nextUrl === currentUrl) {
        hasSyncedAppRoute = true;
        return;
    }

    const useReplace = options.syncRoute === false
        || options.historyMode === 'replace'
        || !hasSyncedAppRoute;
    if (useReplace) {
        window.history.replaceState({}, document.title, nextUrl);
    } else {
        window.history.pushState({}, document.title, nextUrl);
    }
    hasSyncedAppRoute = true;
}

async function applyIndexRouteFromLocation(options = {}) {
    const params = new URLSearchParams(window.location.search);
    const requestedScreen = String(params.get('screen') || 'projects').trim() || 'projects';
    const editId = params.get('edit');
    const isFullscreenMode = params.get('fullscreen') === '1';

    if (editId && typeof Projects !== 'undefined' && typeof Projects.openProjectEditor === 'function') {
        await Projects.openProjectEditor(editId, { fullscreen: isFullscreenMode });
        return;
    }

    if (requestedScreen === 'projects') {
        window.resetEditorWorkspace?.();
        hideAllContainers();
        const projectsContainer = document.getElementById('projects-container');
        if (projectsContainer) {
            projectsContainer.style.display = 'block';
        }
        setProjectListWideMode(true, { syncRoute: false });
        if (typeof Projects !== 'undefined' && typeof Projects.loadProjects === 'function') {
            await Projects.loadProjects();
        }
        hasSyncedAppRoute = true;
        return;
    }

    openRequestedScreen(requestedScreen, options);
    hasSyncedAppRoute = true;
}

function addFullscreenAssistButton() {
    if (document.getElementById('btn-enter-browser-fullscreen')) {
        return;
    }
    const button = document.createElement('button');
    button.id = 'btn-enter-browser-fullscreen';
    button.className = 'btn btn-danger position-fixed';
    button.style.right = '16px';
    button.style.bottom = '16px';
    button.style.zIndex = '9999';
    button.textContent = '全画面display';
    button.addEventListener('click', async () => {
        try {
            if (!document.fullscreenElement) {
                await document.documentElement.requestFullscreen();
                button.textContent = '全画面解除';
            } else {
                await document.exitFullscreen();
                button.textContent = '全画面display';
            }
        } catch (error) {
            alert('Failed to enter fullscreen mode. Check your browser settings.');
        }
    });
    document.body.appendChild(button);
}
