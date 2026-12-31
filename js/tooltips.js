(function () {
    const TOOLTIP_SELECTORS = [
        '[data-bs-toggle="tooltip"]',
        'button[title]',
        'a[title]',
        '[role="button"][title]',
        '.workspace-action-btn[aria-label]',
        '.action-icon-btn[aria-label]'
    ];

    let observer = null;

    function collectTooltipTargets(scope = document) {
        if (!(scope instanceof Element) && scope !== document) {
            return [];
        }

        const targets = new Set();
        const selectors = TOOLTIP_SELECTORS.join(', ');

        if (scope instanceof Element && scope.matches(selectors)) {
            targets.add(scope);
        }

        scope.querySelectorAll?.(selectors).forEach((element) => {
            targets.add(element);
        });

        return Array.from(targets);
    }

    function prepareTooltipTarget(element) {
        if (!(element instanceof Element)) {
            return false;
        }

        const label = element.getAttribute('title')
            || element.getAttribute('data-bs-original-title')
            || element.getAttribute('aria-label');

        if (!label) {
            return false;
        }

        if (!element.getAttribute('title')) {
            element.setAttribute('title', label);
        }
        if (!element.getAttribute('data-bs-toggle')) {
            element.setAttribute('data-bs-toggle', 'tooltip');
        }
        if (!element.getAttribute('data-bs-placement')) {
            element.setAttribute('data-bs-placement', 'top');
        }

        return true;
    }

    function initTooltip(element) {
        if (typeof bootstrap === 'undefined' || !bootstrap.Tooltip) {
            return null;
        }

        if (!prepareTooltipTarget(element)) {
            return null;
        }

        const existing = bootstrap.Tooltip.getInstance(element);
        if (existing) {
            return existing;
        }

        return new bootstrap.Tooltip(element, {
            container: 'body',
            boundary: 'window',
            trigger: 'hover focus'
        });
    }

    function refreshTooltips(scope = document) {
        collectTooltipTargets(scope).forEach((element) => {
            initTooltip(element);
        });
    }

    function observeTooltips() {
        if (observer || typeof MutationObserver === 'undefined' || !document.body) {
            return;
        }

        observer = new MutationObserver((mutations) => {
            mutations.forEach((mutation) => {
                mutation.addedNodes.forEach((node) => {
                    refreshTooltips(node);
                });
            });
        });

        observer.observe(document.body, {
            subtree: true,
            childList: true
        });
    }

    window.AppTooltips = {
        init: initTooltip,
        refresh: refreshTooltips
    };

    document.addEventListener('DOMContentLoaded', () => {
        refreshTooltips(document);
        observeTooltips();
    });
})();
