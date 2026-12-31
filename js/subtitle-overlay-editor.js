(function () {
    const layer = document.getElementById('subtitle-overlay-layer');
    const display = document.getElementById('subtitle-overlay-display');
    const subtitleList = document.getElementById('subtitle-list');
    const subtitleForm = document.getElementById('subtitle-form');
    const subtitleTextInput = document.getElementById('subtitle-text');
    const subtitleStartInput = document.getElementById('subtitle-start');
    const subtitleEndInput = document.getElementById('subtitle-end');
    const timelineSeek = document.getElementById('timeline-seek');
    const subtitleLanguageInput = document.getElementById('subtitle-language');
    const previewVideo = document.getElementById('preview-video');

    if (!layer || !display || !subtitleList || !subtitleForm || !subtitleTextInput) {
        return;
    }

    const state = {
        editing: false,
        composing: false,
        creating: false,
        editingSubtitleId: null,
        lastLinkedRowId: null,
        cachedSubtitleId: null,
        activeSubtitleId: null
    };

    function t(key, fallback) {
        return window.AppI18n?.t?.(key, {}, fallback) || fallback;
    }

    function parseClock(value) {
        const raw = String(value || '').trim();
        if (!raw) {
            return Number.NaN;
        }
        const parts = raw.split(':').map((part) => Number(part));
        if (parts.some((part) => Number.isNaN(part))) {
            return Number.NaN;
        }
        if (parts.length === 2) {
            return (parts[0] * 60) + parts[1];
        }
        if (parts.length === 3) {
            return (parts[0] * 3600) + (parts[1] * 60) + parts[2];
        }
        return Number.NaN;
    }

    function formatClock(value) {
        const seconds = Math.max(0, Number(value || 0));
        const total = Math.floor(seconds);
        const h = Math.floor(total / 3600);
        const m = Math.floor((total % 3600) / 60);
        const s = total % 60;
        if (h > 0) {
            return `${h}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
        }
        return `${m}:${String(s).padStart(2, '0')}`;
    }

    function parseSubtitleRow(row) {
        const id = String(row.dataset.id || '').trim();
        const rawText = String(row.textContent || '').trim();
        if (!id || !rawText) {
            return null;
        }

        const pattern = /^([a-zA-Z-]+)\s+(\d{1,2}:\d{2}(?::\d{2})?)-(\d{1,2}:\d{2}(?::\d{2})?)\s*([\s\S]*)$/;
        const matched = rawText.match(pattern);
        if (!matched) {
            return null;
        }

        const language = matched[1];
        const start = parseClock(matched[2]);
        const end = parseClock(matched[3]);
        const text = String(matched[4] || '').trim();
        if (!Number.isFinite(start) || !Number.isFinite(end) || end < start) {
            return null;
        }

        return {
            id,
            row,
            language,
            start,
            end,
            text
        };
    }

    function readSubtitles() {
        return Array.from(subtitleList.querySelectorAll('.list-group-item'))
            .map((row) => parseSubtitleRow(row))
            .filter(Boolean)
            .sort((a, b) => a.start - b.start);
    }

    function getCurrentTime() {
        const seekValue = parseFloat(String(timelineSeek?.value || ''));
        if (Number.isFinite(seekValue)) {
            return seekValue;
        }
        const videoValue = parseFloat(String(previewVideo?.currentTime || ''));
        if (Number.isFinite(videoValue)) {
            return videoValue;
        }
        return 0;
    }

    function getPreferredLanguage() {
        return String(subtitleLanguageInput?.value || '').trim().toLowerCase();
    }

    function getSelectedSubtitleId() {
        return subtitleList.querySelector('.list-group-item.active')?.dataset?.id || null;
    }

    function findActiveSubtitle(subtitles, time, preferredLanguage) {
        const active = subtitles.filter((subtitle) => time >= subtitle.start && time <= subtitle.end);
        if (!active.length) {
            return null;
        }
        const preferred = preferredLanguage
            ? active.find((subtitle) => subtitle.language.toLowerCase() === preferredLanguage)
            : null;
        if (preferred) {
            return preferred;
        }
        return active.sort((a, b) => (a.end - a.start) - (b.end - b.start))[0];
    }

    function findById(subtitles, subtitleId) {
        if (!subtitleId) {
            return null;
        }
        return subtitles.find((subtitle) => String(subtitle.id) === String(subtitleId)) || null;
    }

    function updateLinkedRow(subtitleId) {
        if (state.lastLinkedRowId && String(state.lastLinkedRowId) !== String(subtitleId)) {
            subtitleList.querySelector(`.list-group-item[data-id="${CSS.escape(String(state.lastLinkedRowId))}"]`)
                ?.classList?.remove('subtitle-overlay-linked');
        }
        if (!subtitleId) {
            state.lastLinkedRowId = null;
            return;
        }
        subtitleList.querySelector(`.list-group-item[data-id="${CSS.escape(String(subtitleId))}"]`)
            ?.classList?.add('subtitle-overlay-linked');
        state.lastLinkedRowId = String(subtitleId);
    }

    function setDisplayText(text, options = {}) {
        display.textContent = text || '';
        display.classList.toggle('is-empty', !!options.empty);
        display.classList.toggle('is-inactive', !!options.inactive);
    }

    function insertSubtitleAtCurrentPositionAndEdit() {
        if (state.editing || state.creating) {
            return;
        }
        state.creating = true;

        if (previewVideo && !previewVideo.paused) {
            previewVideo.pause();
        }

        const currentTime = Math.max(0, getCurrentTime());
        if (subtitleStartInput) {
            subtitleStartInput.value = currentTime.toFixed(1);
        }
        if (subtitleEndInput) {
            subtitleEndInput.value = Math.max(currentTime + 1.5, currentTime + 0.1).toFixed(1);
        }
        if (subtitleLanguageInput && !String(subtitleLanguageInput.value || '').trim()) {
            const preferredLanguage = String(window.AppI18n?.getContentLanguage?.() || window.AppI18n?.getLanguage?.() || 'ja').trim();
            subtitleLanguageInput.value = preferredLanguage || 'ja';
        }

        subtitleTextInput.value = t('editor.subtitle.overlay.newSubtitle', 'New subtitle');
        subtitleTextInput.dispatchEvent(new Event('input', { bubbles: true }));
        subtitleForm.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));

        const tryActivateOverlayEditor = () => {
            refreshOverlay();
            if (display.dataset.editable === '1' && display.dataset.subtitleId) {
                startEditing();
            }
        };

        window.setTimeout(() => {
            state.creating = false;
            tryActivateOverlayEditor();
        }, 180);
        window.setTimeout(tryActivateOverlayEditor, 360);
    }

    function getDraftSubtitleForSelected(selectedId) {
        if (!selectedId) {
            return null;
        }
        const text = String(subtitleTextInput?.value || '');
        const start = parseFloat(String(subtitleStartInput?.value || ''));
        const end = parseFloat(String(subtitleEndInput?.value || ''));
        const language = String(subtitleLanguageInput?.value || '').trim();
        if (!Number.isFinite(start) || !Number.isFinite(end) || end < start || !language) {
            return null;
        }
        return {
            id: String(selectedId),
            row: null,
            language,
            start,
            end,
            text
        };
    }

    function overwriteSubtitleRowPreview(subtitleId, subtitleDraft) {
        if (!subtitleId || !subtitleDraft) {
            return;
        }
        const row = subtitleList.querySelector(`.list-group-item[data-id="${CSS.escape(String(subtitleId))}"]`);
        if (!row) {
            return;
        }
        row.textContent = `${subtitleDraft.language} ${formatClock(subtitleDraft.start)}-${formatClock(subtitleDraft.end)} ${subtitleDraft.text}`;
    }

    function stopEditing(save = false) {
        if (!state.editing) {
            return;
        }
        display.classList.remove('is-editing');
        display.contentEditable = 'false';

        const subtitleId = state.editingSubtitleId;
        const editedText = String(display.textContent || '').replace(/\r/g, '');
        state.editing = false;
        state.composing = false;
        state.editingSubtitleId = null;

        if (!save || !subtitleId) {
            refreshOverlay();
            return;
        }

        const currentRow = findById(readSubtitles(), subtitleId);
        const fallbackStart = Number(currentRow?.start || 0);
        const fallbackEnd = Number(currentRow?.end || Math.max(fallbackStart + 1.5, fallbackStart));
        const start = Number.isFinite(parseFloat(String(subtitleStartInput?.value || '')))
            ? parseFloat(String(subtitleStartInput?.value || ''))
            : fallbackStart;
        const end = Number.isFinite(parseFloat(String(subtitleEndInput?.value || '')))
            ? parseFloat(String(subtitleEndInput?.value || ''))
            : fallbackEnd;
        const draft = {
            id: String(subtitleId),
            language: String(subtitleLanguageInput?.value || currentRow?.language || 'ja').trim() || 'ja',
            start,
            end: end >= start ? end : (start + 1.5),
            text: editedText
        };

        overwriteSubtitleRowPreview(subtitleId, draft);
        subtitleTextInput.value = editedText;
        subtitleTextInput.dispatchEvent(new Event('input', { bubbles: true }));
        subtitleForm.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));

        window.setTimeout(() => {
            refreshOverlay();
        }, 140);
    }

    function startEditing() {
        const subtitleId = display.dataset.subtitleId;
        if (!subtitleId || display.dataset.editable !== '1') {
            return;
        }

        if (previewVideo && !previewVideo.paused) {
            previewVideo.pause();
        }
        state.editing = true;
        state.composing = false;
        state.editingSubtitleId = subtitleId;
        document.dispatchEvent(new CustomEvent('subtitle-overlay-select', {
            detail: {
                subtitleId
            }
        }));
        display.contentEditable = 'plaintext-only';
        display.classList.add('is-editing');
        display.focus();

        const selection = window.getSelection();
        if (selection) {
            const range = document.createRange();
            range.selectNodeContents(display);
            range.collapse(false);
            selection.removeAllRanges();
            selection.addRange(range);
        }
    }

    function renderOverlay(target, options = {}) {
        if (!target) {
            display.dataset.subtitleId = '';
            display.dataset.editable = '0';
            setDisplayText(
                t('editor.subtitle.overlay.empty', 'No subtitle at the current position. Click here to insert and edit a subtitle.'),
                { empty: true, inactive: false }
            );
            updateLinkedRow(null);
            return;
        }

        display.dataset.subtitleId = String(target.id);
        display.dataset.editable = options.editable ? '1' : '0';
        setDisplayText(target.text, { empty: false, inactive: !!options.inactive });
        updateLinkedRow(target.id);
    }

    function refreshOverlay() {
        if (state.editing) {
            return;
        }

        const subtitles = readSubtitles();
        if (!subtitles.length) {
            renderOverlay(null);
            state.cachedSubtitleId = null;
            return;
        }

        const currentTime = getCurrentTime();
        const preferredLanguage = getPreferredLanguage();
        const selectedId = getSelectedSubtitleId();
        const draft = getDraftSubtitleForSelected(selectedId);
        const active = findActiveSubtitle(subtitles, currentTime, preferredLanguage);
        let effectiveActive = active;

        if (draft && active && String(active.id) === String(draft.id)) {
            effectiveActive = { ...active, ...draft };
        }
        const target = effectiveActive || null;

        state.activeSubtitleId = target ? String(target.id) : null;
        const editable = !!target;
        renderOverlay(target, { inactive: false, editable });
        state.cachedSubtitleId = target ? String(target.id) : null;
    }

    display.addEventListener('click', () => {
        const subtitleId = display.dataset.subtitleId;
        if (state.editing) {
            return;
        }
        if (!subtitleId) {
            insertSubtitleAtCurrentPositionAndEdit();
            return;
        }
        if (display.dataset.editable === '1') {
            startEditing();
        }
    });

    display.addEventListener('dblclick', () => {
        if (!state.editing) {
            startEditing();
        }
    });

    display.addEventListener('keydown', (event) => {
        if (!state.editing) {
            if (event.key === 'Enter') {
                event.preventDefault();
                startEditing();
            }
            return;
        }
        if (event.key === 'Escape') {
            event.preventDefault();
            stopEditing(false);
            return;
        }
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && !state.composing) {
            event.preventDefault();
            stopEditing(true);
        }
    });

    display.addEventListener('compositionstart', () => {
        state.composing = true;
    });

    display.addEventListener('compositionend', () => {
        state.composing = false;
    });

    display.addEventListener('blur', () => {
        if (state.editing && !state.composing) {
            stopEditing(true);
        }
    });

    subtitleList.addEventListener('click', () => {
        window.setTimeout(refreshOverlay, 0);
    });
    subtitleForm.addEventListener('submit', () => {
        window.setTimeout(refreshOverlay, 120);
    });
    subtitleTextInput.addEventListener('input', refreshOverlay);
    subtitleStartInput?.addEventListener('input', refreshOverlay);
    subtitleEndInput?.addEventListener('input', refreshOverlay);
    subtitleLanguageInput?.addEventListener('input', refreshOverlay);
    timelineSeek?.addEventListener('input', refreshOverlay);
    previewVideo?.addEventListener('timeupdate', refreshOverlay);
    subtitleLanguageInput?.addEventListener('change', refreshOverlay);
    window.addEventListener('app-language-changed', refreshOverlay);

    const listObserver = new MutationObserver(() => {
        refreshOverlay();
    });
    listObserver.observe(subtitleList, {
        childList: true,
        subtree: true,
        characterData: true
    });

    layer.style.display = 'flex';
    refreshOverlay();
})();
