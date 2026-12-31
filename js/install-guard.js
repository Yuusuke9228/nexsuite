(function () {
    function resolveBasePath() {
        const path = window.location.pathname;
        const normalized = path.endsWith('/') ? path.slice(0, -1) : path;
        const last = normalized.substring(normalized.lastIndexOf('/') + 1);
        return last.includes('.') ? normalized.replace(/\/[^/]*$/, '') : normalized;
    }

    function resolveSetupUrl() {
        return `${resolveBasePath()}/api/setup.php`;
    }

    function resolvePageUrl(fileName) {
        return `${resolveBasePath()}/${fileName}`;
    }

    function currentPageName() {
        const path = window.location.pathname;
        const last = path.substring(path.lastIndexOf('/') + 1);
        return last || 'index.html';
    }

    let latestStatus = null;
    const ready = fetch(`${resolveSetupUrl()}?action=status&_ts=${Date.now()}`, {
        cache: 'no-store',
        headers: {
            'Accept': 'application/json'
        }
    })
        .then(async (response) => {
            if (!response.ok) {
                return null;
            }

            latestStatus = await response.json();
            const pageName = currentPageName();

            if (latestStatus && latestStatus.installed === false && pageName !== 'install.php') {
                window.location.replace(resolvePageUrl('install.php'));
            } else if (latestStatus && latestStatus.installed === true && pageName === 'install.php') {
                window.location.replace(resolvePageUrl('index.html'));
            }

            return latestStatus;
        })
        .catch(() => null);

    window.AppSetupGuard = {
        awaitReady() {
            return ready;
        },
        getStatus() {
            return latestStatus;
        },
        resolveSetupUrl,
        resolvePageUrl
    };
})();
