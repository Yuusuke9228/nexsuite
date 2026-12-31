const AppI18n = (function () {
    const STORAGE_KEY = 'video_manual_language';
    const MISSING_MODE_STORAGE_KEY = 'video_manual_i18n_missing';
    const SUPPORTED_LANGUAGES = ['ja', 'en', 'vi', 'th', 'id', 'zh-CN', 'es'];
    const KEYED_TRANSLATION_SELECTOR = [
        '[data-i18n]',
        '[data-i18n-html]',
        '[data-i18n-placeholder]',
        '[data-i18n-title]',
        '[data-i18n-aria-label]',
        '[data-i18n-alt]',
        '[data-i18n-value]'
    ].join(', ');
    const KEY_PATTERN = /^[a-z0-9]+(?:[._-][a-z0-9_-]+){1,}$/i;

    const translationRegistry = {};
    const catalogs = {};
    const catalogLoaders = {};
    let jaKeyBackfillMap = new Map();

    let currentLanguage = 'ja';
    let missingMode = false;
    let observer = null;
    let selectorRoot = null;
    let dialogShimInstalled = false;
    let nativeDialogs = null;

    function interpolate(template, params = {}) {
        return String(template || '').replace(/\{([a-zA-Z0-9_]+)\}/g, (match, key) => {
            if (!Object.prototype.hasOwnProperty.call(params, key)) {
                return match;
            }
            const value = params[key];
            return value === null || value === undefined ? '' : String(value);
        });
    }

    function normalizeLanguage(language) {
        const raw = String(language || '').trim();
        if (!raw) {
            return 'ja';
        }
        const normalized = raw.replace(/_/g, '-');
        if (SUPPORTED_LANGUAGES.includes(normalized)) {
            return normalized;
        }
        const lower = normalized.toLowerCase();
        if (lower.startsWith('ja')) return 'ja';
        if (lower.startsWith('en')) return 'en';
        if (lower.startsWith('vi')) return 'vi';
        if (lower.startsWith('th')) return 'th';
        if (lower.startsWith('id')) return 'id';
        if (lower.startsWith('es')) return 'es';
        if (lower === 'zh' || lower.startsWith('zh-')) return 'zh-CN';
        return 'ja';
    }

    function getStoredLanguage() {
        try {
            const stored = localStorage.getItem(STORAGE_KEY);
            return stored ? normalizeLanguage(stored) : null;
        } catch (_) {
            return 'ja';
        }
    }

    function getStoredMissingMode() {
        try {
            return localStorage.getItem(MISSING_MODE_STORAGE_KEY) === '1';
        } catch (_) {
            return false;
        }
    }

    function getNavigatorLanguage() {
        return normalizeLanguage(navigator.language || navigator.userLanguage || 'ja');
    }

    function getQueryLanguage() {
        try {
            const params = new URLSearchParams(window.location.search || '');
            const raw = params.get('lang')
                || params.get('locale')
                || params.get('language')
                || '';
            if (!raw) {
                return '';
            }
            return normalizeLanguage(raw);
        } catch (_) {
            return '';
        }
    }

    function resolveCatalogPath(language) {
        const path = window.location?.pathname || '';
        const normalized = path.endsWith('/') ? path.slice(0, -1) : path;
        const lastSlash = normalized.lastIndexOf('/');
        const basePath = lastSlash >= 0 ? normalized.slice(0, lastSlash) : '';
        return `${basePath}/locales/ui/${encodeURIComponent(language)}.json`;
    }

    function buildReverseExactMap(exactEntries = {}) {
        const reverse = new Map();
        Object.entries(exactEntries).forEach(([source, translated]) => {
            const sourceText = String(source || '').trim();
            const translatedText = String(translated || '').trim();
            if (sourceText) {
                reverse.set(sourceText, sourceText);
            }
            if (translatedText && !reverse.has(translatedText)) {
                reverse.set(translatedText, sourceText || translatedText);
            }
        });
        return reverse;
    }

    function normalizeCatalogPayload(language, payload) {
        const keys = payload?.keys && typeof payload.keys === 'object' ? payload.keys : {};
        const exact = payload?.exact && typeof payload.exact === 'object' ? payload.exact : {};
        return {
            locale: normalizeLanguage(payload?.locale || language),
            fallback: normalizeLanguage(payload?.fallback || 'ja'),
            keys,
            exact,
            reverseExact: buildReverseExactMap(exact)
        };
    }

    function getCatalog(language) {
        return catalogs[normalizeLanguage(language)] || null;
    }

    function rebuildJaKeyBackfillMap() {
        const jaCatalog = getCatalog('ja');
        const jaKeys = jaCatalog?.keys && typeof jaCatalog.keys === 'object'
            ? jaCatalog.keys
            : {};
        const map = new Map();

        Object.entries(jaKeys).forEach(([key, jaTextRaw]) => {
            const jaText = String(jaTextRaw || '').trim();
            if (!jaText) {
                return;
            }
            Object.values(catalogs).forEach((catalog) => {
                const translated = String(catalog?.keys?.[key] || '').trim();
                if (!translated || translated === jaText) {
                    return;
                }
                if (translated.length <= 2) {
                    return;
                }
                if (/^\{.+\}$/.test(translated)) {
                    return;
                }
                if (!map.has(translated)) {
                    map.set(translated, jaText);
                }
            });
        });

        jaKeyBackfillMap = map;
    }

    function applyJaKeyBackfill(text) {
        const source = String(text || '');
        if (!source || !/[A-Za-z]/.test(source) || !jaKeyBackfillMap.size) {
            return source;
        }
        const normalized = source.trim();
        if (!normalized) {
            return source;
        }
        const replaced = jaKeyBackfillMap.get(normalized);
        return replaced || source;
    }

    function resolveCanonicalExactKey(text, language) {
        const normalized = String(text || '').trim();
        if (!normalized) {
            return '';
        }

        const isJapaneseLike = (value) => /[\u3040-\u30ff\u3400-\u9fff]/u.test(String(value || ''));

        const preferred = getCatalog(language);
        if (preferred?.reverseExact?.has(normalized)) {
            const candidate = preferred.reverseExact.get(normalized);
            if (language !== 'ja' || isJapaneseLike(candidate)) {
                return candidate;
            }
        }

        const jaCatalog = getCatalog('ja');
        if (jaCatalog?.reverseExact?.has(normalized)) {
            const candidate = jaCatalog.reverseExact.get(normalized);
            if (language !== 'ja' || isJapaneseLike(candidate)) {
                return candidate;
            }
        }

        for (const catalog of Object.values(catalogs)) {
            if (catalog?.reverseExact?.has(normalized)) {
                const candidate = catalog.reverseExact.get(normalized);
                if (language !== 'ja' || isJapaneseLike(candidate)) {
                    return candidate;
                }
            }
        }

        return '';
    }

    function shouldMarkMissingText(text) {
        if (!missingMode || currentLanguage === 'ja') {
            return false;
        }
        const value = String(text || '').trim();
        if (!value || value.startsWith('[MISSING:')) {
            return false;
        }
        return /[\u3040-\u30ff\u3400-\u9fff]/u.test(value);
    }

    function formatMissingKeyLabel(key) {
        const template = getCatalog(currentLanguage)?.keys?.['i18n.missing.key']
            || getCatalog('en')?.keys?.['i18n.missing.key']
            || '[MISSING: {key}]';
        return interpolate(template, {
            key,
            clave: key,
            cle: key
        });
    }

    function isKeyLikeFallback(value, key = '') {
        const normalized = String(value || '').trim();
        if (!normalized) {
            return false;
        }
        if (normalized === key) {
            return true;
        }
        return KEY_PATTERN.test(normalized);
    }

    function isUnsafeTranslationValue(value, key = '') {
        return isKeyLikeFallback(value, key);
    }

    function translateValue(value, language = currentLanguage) {
        const source = String(value || '');
        const trimmed = source.trim();
        if (!trimmed) {
            return source;
        }

        const targetCatalog = getCatalog(language);
        const canonical = resolveCanonicalExactKey(trimmed, language);

        const translated =
            targetCatalog?.exact?.[trimmed]
            ?? (canonical ? targetCatalog?.exact?.[canonical] : undefined);

        if (language === 'ja') {
            if (canonical) {
                const canonicalTranslated = targetCatalog?.exact?.[canonical];
                if (
                    typeof canonicalTranslated === 'string'
                    && canonicalTranslated.trim()
                    && canonicalTranslated !== canonical
                    && !isUnsafeTranslationValue(canonicalTranslated, canonical)
                ) {
                    return source.replace(trimmed, canonicalTranslated);
                }
                return source.replace(trimmed, canonical);
            }
            if (
                typeof translated === 'string'
                && /[\u3040-\u30ff\u3400-\u9fff]/u.test(translated)
                && !isUnsafeTranslationValue(translated, trimmed)
            ) {
                return source.replace(trimmed, translated);
            }
            const backfilled = applyJaKeyBackfill(trimmed);
            if (backfilled !== trimmed) {
                return source.replace(trimmed, backfilled);
            }
            return source;
        }

        if (typeof translated === 'string' && !isUnsafeTranslationValue(translated, trimmed)) {
            return source.replace(trimmed, translated);
        }

        if (shouldMarkMissingText(trimmed)) {
            return source.replace(trimmed, `[MISSING: ${trimmed}]`);
        }

        return source;
    }

    function resolveRegisteredKey(key, language) {
        const entry = translationRegistry[key];
        if (!entry) {
            return undefined;
        }
        return entry[language] ?? undefined;
    }

    function resolveCatalogKey(key, language) {
        return getCatalog(language)?.keys?.[key];
    }

    function getKeyTranslation(key, language = currentLanguage, params = {}, fallback = '') {
        const registeredCurrent = resolveRegisteredKey(key, language);
        const catalogCurrent = resolveCatalogKey(key, language);
        const registeredJa = resolveRegisteredKey(key, 'ja');
        const catalogJa = resolveCatalogKey(key, 'ja');
        const hasDirect = typeof registeredCurrent !== 'undefined' || typeof catalogCurrent !== 'undefined';

        const safeFallback = fallback && !isKeyLikeFallback(fallback, key)
            ? interpolate(fallback, params)
            : '';

        if (hasDirect) {
            const raw = interpolate(catalogCurrent ?? registeredCurrent ?? '', params);
            if (!isUnsafeTranslationValue(raw, key)) {
                return raw;
            }
        }

        if (safeFallback) {
            return translateValue(safeFallback, language);
        }

        const jaRaw = catalogJa ?? registeredJa;
        if (typeof jaRaw === 'undefined' || jaRaw === null || jaRaw === '') {
            if (missingMode && language !== 'ja') {
                return formatMissingKeyLabel(key);
            }
            return '';
        }

        const raw = interpolate(jaRaw, params);
        if (isUnsafeTranslationValue(raw, key)) {
            if (safeFallback) {
                return translateValue(safeFallback, language);
            }
            if (missingMode && language !== 'ja') {
                return formatMissingKeyLabel(key);
            }
            return '';
        }
        if (language !== 'ja') {
            return translateValue(raw, language);
        }
        return raw;
    }

    function translateKey(key, params = {}, fallback = '') {
        return getKeyTranslation(key, currentLanguage, params, fallback);
    }

    async function loadCatalog(language) {
        const normalized = normalizeLanguage(language);
        if (catalogs[normalized]) {
            return catalogs[normalized];
        }
        if (catalogLoaders[normalized]) {
            return catalogLoaders[normalized];
        }

        catalogLoaders[normalized] = fetch(resolveCatalogPath(normalized), {
            cache: 'no-store',
            headers: {
                Accept: 'application/json'
            }
        }).then(async (response) => {
            if (!response.ok) {
                throw new Error(`catalog fetch failed: ${normalized}`);
            }
            const payload = await response.json();
            catalogs[normalized] = normalizeCatalogPayload(normalized, payload);
            rebuildJaKeyBackfillMap();
            return catalogs[normalized];
        }).catch((error) => {
            console.warn('locale catalog load failed', normalized, error);
            catalogs[normalized] = normalizeCatalogPayload(normalized, {});
            rebuildJaKeyBackfillMap();
            return catalogs[normalized];
        }).finally(() => {
            delete catalogLoaders[normalized];
        });

        return catalogLoaders[normalized];
    }

    async function ensureEssentialCatalogs(language) {
        const normalized = normalizeLanguage(language);
        const required = new Set(['ja', 'en', normalized]);
        await Promise.all(Array.from(required).map((code) => loadCatalog(code)));
    }

    function preloadRemainingCatalogs(language) {
        const normalized = normalizeLanguage(language);
        const required = new Set(['ja', 'en', normalized]);
        const remaining = SUPPORTED_LANGUAGES.filter((code) => !required.has(code));
        Promise.all(remaining.map((code) => loadCatalog(code))).catch(() => {
            // best effort preload
        });
    }

    function translateRuntimeMessage(value, language = currentLanguage) {
        const original = String(value ?? '');
        if (!original.trim()) {
            return original;
        }

        if (original.includes('\n')) {
            return original.split('\n').map((line) => translateRuntimeMessage(line, language)).join('\n');
        }

        const segmented = original.match(/^(.+?)([:：])\s*(.+)$/);
        if (segmented) {
            return `${translateValue(segmented[1], language)}${segmented[2]} ${translateRuntimeMessage(segmented[3], language)}`.trim();
        }

        return translateValue(original, language);
    }

    function installDialogTranslations() {
        if (dialogShimInstalled || typeof window === 'undefined') {
            return;
        }

        nativeDialogs = {
            alert: window.alert ? window.alert.bind(window) : null,
            confirm: window.confirm ? window.confirm.bind(window) : null,
            prompt: window.prompt ? window.prompt.bind(window) : null
        };

        if (nativeDialogs.alert) {
            window.alert = (message) => nativeDialogs.alert(translateRuntimeMessage(message));
        }
        if (nativeDialogs.confirm) {
            window.confirm = (message) => nativeDialogs.confirm(translateRuntimeMessage(message));
        }
        if (nativeDialogs.prompt) {
            window.prompt = (message, defaultValue = '') => nativeDialogs.prompt(
                translateRuntimeMessage(message),
                defaultValue
            );
        }

        dialogShimInstalled = true;
    }

    function formatDate(value, options = {}) {
        return new Intl.DateTimeFormat(currentLanguage, options).format(new Date(value));
    }

    function formatTime(value, options = {}) {
        return new Intl.DateTimeFormat(currentLanguage, {
            hour: 'numeric',
            minute: '2-digit',
            ...options
        }).format(new Date(value));
    }

    function formatNumber(value, options = {}) {
        return new Intl.NumberFormat(currentLanguage, options).format(Number(value || 0));
    }

    function formatPercent(value, options = {}) {
        return new Intl.NumberFormat(currentLanguage, {
            style: 'percent',
            maximumFractionDigits: 1,
            ...options
        }).format(Number(value || 0));
    }

    function formatFileSize(bytes, options = {}) {
        const units = ['B', 'KB', 'MB', 'GB', 'TB'];
        let size = Math.max(0, Number(bytes || 0));
        let unitIndex = 0;
        while (size >= 1024 && unitIndex < units.length - 1) {
            size /= 1024;
            unitIndex += 1;
        }
        return `${formatNumber(size, { maximumFractionDigits: size >= 10 ? 0 : 1, ...options })} ${units[unitIndex]}`;
    }

    function formatDuration(seconds) {
        const totalSeconds = Math.max(0, Math.round(Number(seconds || 0)));
        const hours = Math.floor(totalSeconds / 3600);
        const minutes = Math.floor((totalSeconds % 3600) / 60);
        const secs = totalSeconds % 60;
        if (hours > 0) {
            return `${hours}:${String(minutes).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
        }
        return `${minutes}:${String(secs).padStart(2, '0')}`;
    }

    function getKeyedTextSelector() {
        return KEYED_TRANSLATION_SELECTOR;
    }

    function isKeyTranslatedElement(element) {
        if (!element || !(element instanceof Element)) {
            return false;
        }
        return element.matches(getKeyedTextSelector());
    }

    function applyKeyTranslation(element, datasetKey, target, options = {}) {
        if (!element || !(element instanceof Element)) {
            return;
        }
        const key = element.dataset?.[datasetKey];
        if (!key) {
            return;
        }
        const originalDatasetKey = `i18nOriginal${datasetKey}`;
        if (typeof element.dataset[originalDatasetKey] === 'undefined') {
            if (target === 'html') {
                element.dataset[originalDatasetKey] = element.innerHTML;
            } else if (target === 'value') {
                element.dataset[originalDatasetKey] = element.value || '';
            } else if (target.startsWith('attr:')) {
                element.dataset[originalDatasetKey] = element.getAttribute(target.slice(5)) || '';
            } else {
                element.dataset[originalDatasetKey] = element.textContent || '';
            }
        }
        const translated = translateKey(
            key,
            options.params || {},
            options.fallback || element.dataset[originalDatasetKey] || ''
        );

        if (target === 'html') {
            element.innerHTML = translated;
            return;
        }
        if (target === 'value') {
            element.value = translated;
            return;
        }
        if (target.startsWith('attr:')) {
            element.setAttribute(target.slice(5), translated);
            return;
        }
        element.textContent = translated;
    }

    function translateKeyedElements(root) {
        if (!root || !(root instanceof Element)) {
            return;
        }

        const elements = isKeyTranslatedElement(root)
            ? [root, ...root.querySelectorAll(getKeyedTextSelector())]
            : Array.from(root.querySelectorAll(getKeyedTextSelector()));

        elements.forEach((element) => {
            if (!(element instanceof Element) || element.dataset.i18nIgnore === '1') {
                return;
            }
            applyKeyTranslation(element, 'i18n', 'text');
            applyKeyTranslation(element, 'i18nHtml', 'html');
            applyKeyTranslation(element, 'i18nPlaceholder', 'attr:placeholder');
            applyKeyTranslation(element, 'i18nTitle', 'attr:title');
            applyKeyTranslation(element, 'i18nAriaLabel', 'attr:aria-label');
            applyKeyTranslation(element, 'i18nAlt', 'attr:alt');
            applyKeyTranslation(element, 'i18nValue', 'value');
        });
    }

    function translateElementAttributes(root) {
        const elements = root.querySelectorAll ? [root, ...root.querySelectorAll('*')] : [root];
        elements.forEach((element) => {
            if (!(element instanceof Element) || element.dataset.i18nIgnore === '1') {
                return;
            }

            const explicitAttrKeys = {
                placeholder: 'i18nPlaceholder',
                title: 'i18nTitle',
                'aria-label': 'i18nAriaLabel',
                alt: 'i18nAlt',
                value: 'i18nValue'
            };

            ['placeholder', 'title', 'aria-label', 'data-placeholder', 'alt'].forEach((attrName) => {
                if (explicitAttrKeys[attrName] && element.dataset?.[explicitAttrKeys[attrName]]) {
                    return;
                }
                if (!element.hasAttribute(attrName)) {
                    return;
                }
                const key = `i18nOriginal${attrName.replace(/[^a-z0-9]/gi, '')}`;
                if (!element.dataset[key]) {
                    element.dataset[key] = element.getAttribute(attrName) || '';
                }
                element.setAttribute(attrName, translateValue(element.dataset[key], currentLanguage));
            });
        });
    }

    function shouldTranslateTextNode(node) {
        if (!node || node.nodeType !== Node.TEXT_NODE) {
            return false;
        }
        const parent = node.parentElement;
        if (!parent) {
            return false;
        }
        if (parent.closest('[data-i18n-ignore="1"]')) {
            return false;
        }
        if (parent.isContentEditable || parent.closest('[contenteditable="true"], [contenteditable=""], [contenteditable]')) {
            return false;
        }
        if (parent.closest(getKeyedTextSelector())) {
            return false;
        }
        if (['SCRIPT', 'STYLE', 'TEXTAREA'].includes(parent.tagName)) {
            return false;
        }
        return !!node.nodeValue && !!node.nodeValue.trim();
    }

    function translateTextNode(node, forceOriginal = false) {
        if (!shouldTranslateTextNode(node)) {
            return;
        }
        if (forceOriginal || typeof node.__i18nOriginalText === 'undefined') {
            node.__i18nOriginalText = node.nodeValue;
        }
        node.nodeValue = translateValue(node.__i18nOriginalText, currentLanguage);
        node.__i18nLastRenderedLanguage = currentLanguage;
        node.__i18nLastRenderedValue = node.nodeValue;
    }

    function translateTextNodes(root) {
        const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
            acceptNode(node) {
                return shouldTranslateTextNode(node) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT;
            }
        });

        let node = walker.nextNode();
        while (node) {
            translateTextNode(node);
            node = walker.nextNode();
        }
    }

    function refreshSelectorLabels() {
        if (!selectorRoot) {
            return;
        }
        const label = selectorRoot.querySelector('label');
        const select = selectorRoot.querySelector('select');
        const stableLanguageLabels = {
            ja: '日本語',
            en: 'English',
            vi: 'Tiếng Việt',
            th: 'ไทย',
            id: 'Bahasa Indonesia',
            'zh-CN': '简体中文',
            es: 'Español'
        };
        if (label) {
            label.textContent = translateKey('common.language', {}, currentLanguage === 'ja' ? '表示言語' : 'Language');
        }
        if (select) {
            Array.from(select.options).forEach((option) => {
                const key = `common.languages.${option.value}`;
                option.textContent = translateKey(
                    key,
                    {},
                    stableLanguageLabels[option.value] || option.dataset.fallbackLabel || option.value
                );
            });
            select.value = currentLanguage;
        }
    }

    function translateDocument(root = document.documentElement) {
        if (!root) {
            return;
        }
        document.documentElement.lang = currentLanguage;
        translateKeyedElements(root);
        translateTextNodes(root);
        translateElementAttributes(root);
        refreshSelectorLabels();
    }

    function ensureObserver() {
        if (observer || !document.body) {
            return;
        }

        observer = new MutationObserver((mutations) => {
            mutations.forEach((mutation) => {
                if (mutation.type === 'characterData') {
                    if (
                        mutation.target?.__i18nLastRenderedLanguage === currentLanguage &&
                        mutation.target?.__i18nLastRenderedValue === mutation.target?.nodeValue
                    ) {
                        return;
                    }
                    translateTextNode(mutation.target, true);
                    return;
                }
                mutation.addedNodes.forEach((node) => {
                    if (node.nodeType === Node.ELEMENT_NODE) {
                        translateDocument(node);
                    }
                });
            });
        });

        observer.observe(document.body, {
            childList: true,
            subtree: true,
            characterData: true
        });
    }

    function buildSelector() {
        if (selectorRoot) {
            return selectorRoot;
        }

        const wrapper = document.createElement('div');
        wrapper.className = 'app-language-switcher d-flex align-items-center gap-2';
        wrapper.dataset.i18nIgnore = '1';
        wrapper.style.minWidth = '230px';

        const label = document.createElement('label');
        label.className = 'small text-muted mb-0';
        label.setAttribute('for', 'app-language-select');
        label.textContent = 'Language';

        const select = document.createElement('select');
        select.className = 'form-select form-select-sm';
        select.id = 'app-language-select';
        select.style.maxWidth = '150px';
        select.addEventListener('change', () => {
            setLanguage(select.value);
        });

        const labelFallbacks = {
            ja: '日本語',
            en: 'English',
            vi: 'Tiếng Việt',
            th: 'ไทย',
            id: 'Bahasa Indonesia',
            'zh-CN': '简体中文',
            es: 'Español'
        };

        SUPPORTED_LANGUAGES.forEach((language) => {
            const option = document.createElement('option');
            option.value = language;
            option.dataset.fallbackLabel = labelFallbacks[language] || language;
            option.textContent = option.dataset.fallbackLabel;
            select.appendChild(option);
        });

        wrapper.appendChild(label);
        wrapper.appendChild(select);
        selectorRoot = wrapper;
        return wrapper;
    }

    function mountSelector() {
        const selector = buildSelector();
        const select = selector.querySelector('select');
        if (select) {
            select.value = currentLanguage;
        }

        if (selector.parentElement) {
            refreshSelectorLabels();
            return;
        }

        const navList = document.querySelector('.app-navbar .navbar-nav.ms-auto');
        if (navList) {
            const item = document.createElement('li');
            item.className = 'nav-item d-flex align-items-center ms-lg-3';
            item.dataset.i18nIgnore = '1';
            item.appendChild(selector);
            navList.insertBefore(item, navList.firstChild || null);
            refreshSelectorLabels();
            return;
        }

        const fallback = document.createElement('div');
        fallback.dataset.i18nIgnore = '1';
        fallback.style.position = 'fixed';
        fallback.style.top = '12px';
        fallback.style.right = '12px';
        fallback.style.zIndex = '1100';
        fallback.appendChild(selector);
        document.body.appendChild(fallback);
        refreshSelectorLabels();
    }

    function setMissingMode(enabled, options = {}) {
        missingMode = !!enabled;
        try {
            localStorage.setItem(MISSING_MODE_STORAGE_KEY, missingMode ? '1' : '0');
        } catch (_) {
            // no-op
        }
        translateDocument();
        if (!options.silent) {
            window.dispatchEvent(new CustomEvent('app-language-missing-mode-changed', {
                detail: { enabled: missingMode }
            }));
        }
    }

    async function setLanguage(language, options = {}) {
        currentLanguage = normalizeLanguage(language);
        try {
            localStorage.setItem(STORAGE_KEY, currentLanguage);
        } catch (_) {
            // no-op
        }

        await ensureEssentialCatalogs(currentLanguage);
        preloadRemainingCatalogs(currentLanguage);

        translateDocument();
        if (!options.silent) {
            window.dispatchEvent(new CustomEvent('app-language-changed', {
                detail: { language: currentLanguage }
            }));
        }
    }

    function registerTranslations(entries = {}) {
        Object.keys(entries).forEach((key) => {
            translationRegistry[key] = {
                ...(translationRegistry[key] || {}),
                ...(entries[key] || {})
            };
        });
        if (document.documentElement) {
            translateDocument();
        }
    }

    async function init() {
        const queryLanguage = getQueryLanguage();
        currentLanguage = normalizeLanguage(queryLanguage || getStoredLanguage() || getNavigatorLanguage());
        try {
            localStorage.setItem(STORAGE_KEY, currentLanguage);
        } catch (_) {
            // no-op
        }
        missingMode = getStoredMissingMode()
            || new URLSearchParams(window.location.search || '').get('i18nMissing') === '1';

        installDialogTranslations();
        await ensureEssentialCatalogs(currentLanguage);
        preloadRemainingCatalogs(currentLanguage);
        mountSelector();
        translateDocument();
        ensureObserver();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => {
            init().catch((error) => {
                console.warn('i18n init failed', error);
            });
        });
    } else {
        init().catch((error) => {
            console.warn('i18n init failed', error);
        });
    }

    return {
        getLanguage() {
            return currentLanguage;
        },
        getContentLanguage() {
            return currentLanguage;
        },
        getSupportedLanguages() {
            return SUPPORTED_LANGUAGES.slice();
        },
        isMissingModeEnabled() {
            return missingMode;
        },
        setLanguage,
        setMissingMode,
        registerTranslations,
        t(key, params = {}, fallback = '') {
            return translateKey(key, params, fallback);
        },
        translateText(value) {
            return translateValue(value, currentLanguage);
        },
        translateRuntimeMessage(value) {
            return translateRuntimeMessage(value, currentLanguage);
        },
        translateTree(root) {
            translateDocument(root || document.body);
        },
        formatDate,
        formatTime,
        formatNumber,
        formatPercent,
        formatFileSize,
        formatDuration,
        async preloadLanguage(language) {
            return loadCatalog(language);
        }
    };
})();

window.AppI18n = AppI18n;
window.t = window.AppI18n.t.bind(window.AppI18n);
