/**
* Video manual editor module
 */
const Editor = (function () {
// manual data
    let projectData = null;

// media list
    let mediaList = [];

// element list
    let elementsList = [];
    let stepsList = [];
    let taskList = [];
    let subtitleList = [];
    let quizList = [];
    let narrationList = [];
    let versionList = [];
    let aiPreviewResult = null;
    let selectedSubtitleId = null;
    let selectedQuizId = null;
    let historyStates = [];
    let historyIndex = -1;
    let isApplyingHistory = false;
    let audioEnvelopePoints = [];
    let audioCtx = null;
    let audioSource = null;
    let audioGainNode = null;
    let audioHighpass = null;
    let audioLowpass = null;
    let audioNodesConnected = false;

// Currently selected element ID
    let selectedElementId = null;

// Currently selected media ID
    let selectedMediaId = null;

// Current preview reproductionStatus
    let isPlaying = false;

// Current reproduction time (seconds)
    let currentTime = 0;

// timer ID
    let playbackTimer = null;

// Width (pixels) of timeline per second
    const DEFAULT_TIMELINE_SECOND_WIDTH = 50;
    const TIMELINE_LABEL_WIDTH = 80;
    const TIMELINE_ITEM_MIN_WIDTH = 20;
    const MAX_AUTOMATIC_WAVEFORM_FILE_SIZE = 24 * 1024 * 1024;
    const MAX_AUTOMATIC_WAVEFORM_DURATION = 180;
    const WAVEFORM_IDLE_DELAY_MS = 240;
    const DEFERRED_PLAYBACK_POLL_INTERVAL_MS = 1800;
    let timelineSecondWidth = DEFAULT_TIMELINE_SECOND_WIDTH;
    let projectDuration = 10;
    let editMarkIn = null;
    let editMarkOut = null;
    let playbackStartedAt = 0;
    let timelineContextState = null;
    let editingElementId = null;
    let isSavingInlineElementEdit = false;
    let waveformLoadTimer = null;
    let waveformRequestToken = 0;
    let previewLoadRequestToken = 0;
    let previewRuntimeMessage = '';
    const waveformCache = new Map();

    function tr(text) {
        return window.AppI18n?.translateText?.(text) || text;
    }

    function getMediaSourceDuration(media) {
        return Math.max(0.1, parseFloat(media?.source_duration ?? media?.duration ?? 10) || 10);
    }

    function getMediaPlaybackPath(media) {
        if (!media) {
            return '';
        }
        return String(media.editor_file_path || media.file_path || '').trim();
    }

    function shouldDeferVideoPlayback(media) {
        return !!(media
            && media.file_type === 'video'
            && media.editor_proxy_ready !== true
            && media.editor_defer_load === true);
    }

    function clearDeferredPreviewLoad(invalidateRequest = true) {
        if (invalidateRequest) {
            previewLoadRequestToken += 1;
        }
    }

    function setPreviewRuntimeMessage(message = '') {
        previewRuntimeMessage = String(message || '').trim();
        updateEditorHud();
    }

    function syncMediaRecord(updatedMedia) {
        if (!updatedMedia || updatedMedia.id == null) {
            return updatedMedia;
        }
        let resolved = updatedMedia;
        mediaList = mediaList.map((media) => {
            if (String(media.id) !== String(updatedMedia.id)) {
                return media;
            }
            resolved = { ...media, ...updatedMedia };
            return resolved;
        });
        return resolved;
    }

    function resetPreviewSurface() {
        const videoContainer = document.getElementById('video-container');
        const imageContainer = document.getElementById('image-container');
        const videoElement = document.getElementById('preview-video');
        const imageElement = document.getElementById('preview-image');

        if (videoElement) {
            videoElement.pause?.();
            videoElement.src = '';
        }
        if (imageElement) {
            imageElement.src = '';
        }
        if (videoContainer) {
            videoContainer.style.display = 'none';
        }
        if (imageContainer) {
            imageContainer.style.display = 'none';
        }
    }

    function loadMediaIntoPreview(media) {
        const videoContainer = document.getElementById('video-container');
        const imageContainer = document.getElementById('image-container');
        const videoElement = document.getElementById('preview-video');
        const imageElement = document.getElementById('preview-image');

        clearDeferredPreviewLoad();
        resetPreviewSurface();

        if (!media) {
            setPreviewRuntimeMessage('');
            renderWaveformPlaceholder('Select a video to display the waveform');
            return;
        }

        if (media.file_type === 'video') {
            const requestToken = previewLoadRequestToken;
            const isHeavyOriginal = shouldDeferVideoPlayback(media);
            setPreviewRuntimeMessage('');
            if (videoElement) {
                videoElement.preload = isHeavyOriginal ? 'none' : 'metadata';
                videoElement.playbackRate = 1;
                const playbackPath = getMediaPlaybackPath(media);
                setTimeout(() => {
                    if (requestToken !== previewLoadRequestToken || String(selectedMediaId) !== String(media.id)) {
                        return;
                    }
                    videoElement.src = playbackPath;
                    videoElement.load?.();
                }, 0);
            }
            if (videoContainer) {
                videoContainer.style.display = 'block';
            }
            renderWaveformPlaceholder(isHeavyOriginal ? 'Preparing long videos with lightweight loading...' : 'Loading waveform...');
            return;
        }

        setPreviewRuntimeMessage('');
        if (imageElement) {
            imageElement.src = media.file_path;
        }
        if (imageContainer) {
            imageContainer.style.display = 'block';
        }
        renderWaveformPlaceholder('Waveforms are not displayed in image materials');
    }

    function buildDefaultMediaEditPlan(duration) {
        const safeDuration = getSafePositiveNumber(duration, 10);
        return {
            version: 1,
            segments: [
                {
                    kind: 'source',
                    source_start: 0,
                    source_end: safeDuration,
                    playback_rate: 1
                }
            ]
        };
    }

    function getSafePositiveNumber(value, fallback = 0.1, minimum = 0.1) {
        const parsed = parseFloat(value);
        if (!Number.isFinite(parsed)) {
            return fallback;
        }
        return Math.max(minimum, parsed);
    }

    function getFiniteNumber(value, fallback = 0) {
        const parsed = parseFloat(value);
        return Number.isFinite(parsed) ? parsed : fallback;
    }

    function roundTimelineValue(value) {
        return Math.round(getFiniteNumber(value, 0) * 10) / 10;
    }

    function isTransparentBackgroundValue(value) {
        const normalized = String(value || '').trim().toLowerCase();
        return !normalized || normalized === 'transparent' || normalized === 'none'
            || normalized === 'rgba(0,0,0,0)' || normalized === 'rgba(0, 0, 0, 0)';
    }

    function normalizeHexColor(value, fallback = '#ffffff') {
        const raw = String(value || '').trim();
        if (/^#[0-9a-f]{6}$/i.test(raw)) {
            return raw.toLowerCase();
        }
        if (/^#[0-9a-f]{3}$/i.test(raw)) {
            return `#${raw.slice(1).split('').map((char) => char + char).join('')}`.toLowerCase();
        }
        const rgbMatch = raw.match(/^rgba?\((\d+)\s*,\s*(\d+)\s*,\s*(\d+)/i);
        if (rgbMatch) {
            const toHex = (number) => Math.max(0, Math.min(255, parseInt(number, 10) || 0)).toString(16).padStart(2, '0');
            return `#${toHex(rgbMatch[1])}${toHex(rgbMatch[2])}${toHex(rgbMatch[3])}`;
        }
        return fallback;
    }

    function getElementBackgroundValue(element, fallback = '#ffffff') {
        const background = element?.background;
        if (isTransparentBackgroundValue(background)) {
            return 'transparent';
        }
        const normalized = String(background || '').trim();
        if (/^#[0-9a-f]{3,6}$/i.test(normalized) || /^rgba?\(/i.test(normalized)) {
            return normalized;
        }
        return normalizeHexColor(background, fallback);
    }

    function getElementVisibleColorValue(element) {
        if (!element || typeof element !== 'object') {
            return '#000000';
        }
        if (element.element_type === 'rectangle' || element.element_type === 'circle') {
            return normalizeHexColor(element.border_color || element.color, '#0d6efd');
        }
        return normalizeHexColor(element.color, '#000000');
    }

    function buildElementFormData(element) {
        const transparentBackground = document.getElementById('element-background-transparent')?.checked;
        const rawStartTime = getFiniteNumber(document.getElementById('element-start-time').value, 0);
        const rawEndTime = getFiniteNumber(document.getElementById('element-end-time').value, rawStartTime + 1);
        const formData = {
            content: document.getElementById('element-content').value,
            color: normalizeHexColor(document.getElementById('element-color').value, '#000000'),
            background: transparentBackground ? 'transparent' : normalizeHexColor(document.getElementById('element-background').value, '#ffffff'),
            font_size: Math.max(8, parseInt(document.getElementById('element-font-size').value, 10) || 16),
            width: Math.max(20, parseInt(document.getElementById('element-width').value, 10) || 100),
            height: Math.max(20, parseInt(document.getElementById('element-height').value, 10) || 100),
            start_time: roundTimelineValue(Math.max(0, rawStartTime)),
            end_time: roundTimelineValue(Math.max(rawStartTime + 0.1, rawEndTime)),
            opacity: Math.max(0, Math.min(1, getFiniteNumber(document.getElementById('element-opacity').value, 1))),
            z_index: Math.max(0, parseInt(document.getElementById('element-z-index').value, 10) || 10)
        };

        if (element?.element_type === 'rectangle' || element?.element_type === 'circle') {
            formData.border_color = formData.color;
            if (transparentBackground || element.border_width || element.border_color) {
                formData.border_width = Math.max(1, parseInt(element.border_width, 10) || 4);
            }
        }

        return formData;
    }

    function syncElementBackgroundControls(backgroundValue = 'transparent') {
        const backgroundInput = document.getElementById('element-background');
        const transparentInput = document.getElementById('element-background-transparent');
        if (!backgroundInput || !transparentInput) {
            return;
        }
        const transparent = isTransparentBackgroundValue(backgroundValue);
        transparentInput.checked = transparent;
        backgroundInput.disabled = transparent;
        backgroundInput.value = normalizeHexColor(backgroundValue, '#ffffff');
    }

    function getElementTimingFromTimelinePixels(leftPx, widthPx) {
        const safeLeft = Math.max(TIMELINE_LABEL_WIDTH, getFiniteNumber(leftPx, TIMELINE_LABEL_WIDTH));
        const safeWidth = Math.max(TIMELINE_ITEM_MIN_WIDTH, getFiniteNumber(widthPx, TIMELINE_ITEM_MIN_WIDTH));
        const start = Math.max(0, (safeLeft - TIMELINE_LABEL_WIDTH) / timelineSecondWidth);
        const end = Math.max(start + 0.1, start + (safeWidth / timelineSecondWidth));
        return {
            start_time: roundTimelineValue(start),
            end_time: roundTimelineValue(end)
        };
    }

    function getWaveformCacheKey(media) {
        return media ? `${media.id || 'media'}:${media.file_path || ''}` : '';
    }

    function shouldAutoloadWaveformForMedia(media) {
        if (!media || media.file_type !== 'video') {
            return false;
        }
        const fileSize = Number(media.file_size || 0);
        const duration = Number(media.source_duration || media.duration || 0);
        if (fileSize > 0 && fileSize > MAX_AUTOMATIC_WAVEFORM_FILE_SIZE) {
            return false;
        }
        if (duration > 0 && duration > MAX_AUTOMATIC_WAVEFORM_DURATION) {
            return false;
        }
        return true;
    }

    function normalizeMediaEditPlan(media) {
        if (!media || media.file_type !== 'video') {
            return buildDefaultMediaEditPlan(10);
        }

        let plan = media.__editPlan;
        if (!plan) {
            if (typeof media.edit_plan_json === 'string' && media.edit_plan_json.trim()) {
                try {
                    plan = JSON.parse(media.edit_plan_json);
                } catch (_) {
                    plan = null;
                }
            } else if (media.edit_plan_json && typeof media.edit_plan_json === 'object') {
                plan = media.edit_plan_json;
            }
        }

        const sourceDuration = getMediaSourceDuration(media);
        const normalizedSegments = [];
        const rawSegments = Array.isArray(plan?.segments) ? plan.segments : [];
        rawSegments.forEach((segment) => {
            if (!segment || typeof segment !== 'object') {
                return;
            }
            if (segment.kind === 'freeze') {
                normalizedSegments.push({
                    kind: 'freeze',
                    source_time: Math.min(sourceDuration, Math.max(0, parseFloat(segment.source_time ?? 0) || 0)),
                    duration: getSafePositiveNumber(segment.duration, 1, 0.05),
                    label: segment.label ? String(segment.label) : null
                });
                return;
            }

            const sourceStart = Math.min(sourceDuration, Math.max(0, parseFloat(segment.source_start ?? 0) || 0));
            const sourceEnd = Math.min(sourceDuration, Math.max(sourceStart + 0.01, parseFloat(segment.source_end ?? sourceDuration) || sourceDuration));
            if (sourceEnd <= sourceStart) {
                return;
            }
            normalizedSegments.push({
                kind: 'source',
                source_start: sourceStart,
                source_end: sourceEnd,
                playback_rate: getSafePositiveNumber(segment.playback_rate, 1, 0.1),
                label: segment.label ? String(segment.label) : null
            });
        });

        const finalPlan = {
            version: 1,
            segments: normalizedSegments.length ? normalizedSegments : buildDefaultMediaEditPlan(sourceDuration).segments
        };
        media.__editPlan = finalPlan;
        media.edit_plan_json = JSON.stringify(finalPlan);
        media.source_duration = sourceDuration;
        media.edited_duration = computeEditedDurationFromPlan(finalPlan);
        return finalPlan;
    }

    function cloneMediaEditPlan(plan) {
        return JSON.parse(JSON.stringify(plan || buildDefaultMediaEditPlan(10)));
    }

    function computeEditedDurationFromPlan(plan) {
        return (Array.isArray(plan?.segments) ? plan.segments : []).reduce((total, segment) => {
            if (!segment || typeof segment !== 'object') {
                return total;
            }
            if (segment.kind === 'freeze') {
                return total + getSafePositiveNumber(segment.duration, 0.5, 0.05);
            }
            const sourceStart = parseFloat(segment.source_start ?? 0) || 0;
            const sourceEnd = parseFloat(segment.source_end ?? 0) || 0;
            const rate = getSafePositiveNumber(segment.playback_rate, 1, 0.1);
            return total + Math.max(0, sourceEnd - sourceStart) / rate;
        }, 0) || 0.1;
    }

    function getMediaTimelineSegments(media) {
        const plan = normalizeMediaEditPlan(media);
        let cursor = 0;
        return plan.segments.map((segment, index) => {
            if (segment.kind === 'freeze') {
                const duration = getSafePositiveNumber(segment.duration, 1, 0.05);
                const timelineSegment = {
                    index,
                    kind: 'freeze',
                    source_time: parseFloat(segment.source_time ?? 0) || 0,
                    duration,
                    label: segment.label || `Freeze ${duration.toFixed(1)} sec`,
                    timeline_start: cursor,
                    timeline_end: cursor + duration
                };
                cursor += duration;
                return timelineSegment;
            }

            const sourceStart = parseFloat(segment.source_start ?? 0) || 0;
            const sourceEnd = parseFloat(segment.source_end ?? sourceStart) || sourceStart;
            const playbackRate = getSafePositiveNumber(segment.playback_rate, 1, 0.1);
            const duration = Math.max(0, sourceEnd - sourceStart) / playbackRate;
            const timelineSegment = {
                index,
                kind: 'source',
                source_start: sourceStart,
                source_end: sourceEnd,
                playback_rate: playbackRate,
                label: segment.label || (playbackRate === 1 ? 'Constant velocity' : `${playbackRate.toFixed(2)}x`),
                timeline_start: cursor,
                timeline_end: cursor + duration
            };
            cursor += duration;
            return timelineSegment;
        });
    }

    function getMediaEditedDuration(media) {
        if (!media || media.file_type !== 'video') {
            return Math.max(0.1, parseFloat(media?.duration ?? 10) || 10);
        }
        const plan = normalizeMediaEditPlan(media);
        const duration = computeEditedDurationFromPlan(plan);
        media.edited_duration = duration;
        return duration;
    }

    function getPlaybackMappingAtEditedTime(media, editedTime) {
        const segments = getMediaTimelineSegments(media);
        if (!segments.length) {
            return null;
        }

        const duration = getMediaEditedDuration(media);
        const safeTime = Math.max(0, Math.min(Number.isFinite(editedTime) ? editedTime : 0, duration));
        let active = segments[segments.length - 1];
        for (const segment of segments) {
            if (safeTime < segment.timeline_end || Math.abs(safeTime - segment.timeline_end) < 0.0001) {
                active = segment;
                break;
            }
        }

        if (active.kind === 'freeze') {
            return {
                segment: active,
                sourceTime: active.source_time,
                playbackRate: 0,
                editedTime: safeTime,
                freeze: true
            };
        }

        return {
            segment: active,
            sourceTime: active.source_start + ((safeTime - active.timeline_start) * active.playback_rate),
            playbackRate: active.playback_rate,
            editedTime: safeTime,
            freeze: false
        };
    }

    function sliceMediaPlanByEditedRange(media, startTime, endTime) {
        const start = Math.max(0, Math.min(startTime, endTime));
        const end = Math.max(start, endTime);
        return getMediaTimelineSegments(media).flatMap((segment) => {
            const overlapStart = Math.max(start, segment.timeline_start);
            const overlapEnd = Math.min(end, segment.timeline_end);
            if (overlapEnd <= overlapStart + 0.0001) {
                return [];
            }

            if (segment.kind === 'freeze') {
                return [{
                    kind: 'freeze',
                    source_time: segment.source_time,
                    duration: overlapEnd - overlapStart,
                    label: segment.label || null
                }];
            }

            const sourceStart = segment.source_start + ((overlapStart - segment.timeline_start) * segment.playback_rate);
            const sourceEnd = segment.source_start + ((overlapEnd - segment.timeline_start) * segment.playback_rate);
            return [{
                kind: 'source',
                source_start: sourceStart,
                source_end: sourceEnd,
                playback_rate: segment.playback_rate,
                label: segment.label || null
            }];
        });
    }

    function setMediaEditPlan(media, plan) {
        const normalizedPlan = {
            version: 1,
            segments: Array.isArray(plan?.segments) ? plan.segments : []
        };
        media.__editPlan = cloneMediaEditPlan(normalizedPlan);
        media.edit_plan_json = JSON.stringify(media.__editPlan);
        media.edited_duration = computeEditedDurationFromPlan(media.__editPlan);
        return media.__editPlan;
    }

    async function persistMediaEditPlan(media, plan) {
        if (!media || media.file_type !== 'video') {
            return;
        }
        setMediaEditPlan(media, plan);
        const payload = {
            source_duration: getMediaSourceDuration(media),
            edited_duration: computeEditedDurationFromPlan(media.__editPlan),
            edit_plan_json: media.__editPlan
        };
        const updated = await API.call(`media/${media.id}`, 'PUT', payload);
        Object.assign(media, updated || {});
        media.__editPlan = null;
        normalizeMediaEditPlan(media);
    }

    function getSelectedVideoMedia() {
        const media = getMediaById(selectedMediaId);
        return media && media.file_type === 'video' ? media : null;
    }

    function updateEditRangeLabels() {
        const inEl = document.getElementById('edit-mark-in-label');
        const outEl = document.getElementById('edit-mark-out-label');
        if (inEl) {
            inEl.textContent = editMarkIn === null ? 'Not set' : formatTime(editMarkIn);
        }
        if (outEl) {
            outEl.textContent = editMarkOut === null ? 'Not set' : formatTime(editMarkOut);
        }
    }

    function getNormalizedEditSelectionRange() {
        if (editMarkIn === null || editMarkOut === null) {
            throw new Error('Set both the IN and OUT points.');
        }
        const start = Math.min(editMarkIn, editMarkOut);
        const end = Math.max(editMarkIn, editMarkOut);
        if (end - start < 0.05) {
            throw new Error('The edit range is too short.');
        }
        return { start, end };
    }

    function closeTimelineContextMenu(options = {}) {
        const clearState = options.clearState !== false;
        const menu = document.getElementById('timeline-context-menu');
        if (menu) {
            menu.hidden = true;
        }
        if (clearState) {
            timelineContextState = null;
        }
    }

    function openTimelineContextMenu(state) {
        const menu = document.getElementById('timeline-context-menu');
        if (!menu || !state) {
            return;
        }

        timelineContextState = state;
        const title = document.getElementById('timeline-context-title');
        if (title) {
            title.textContent = `Edit timeline ${formatTime(state.editedTime)}`;
        }

        menu.querySelectorAll('[data-needs-range]').forEach((button) => {
            button.disabled = editMarkIn === null || editMarkOut === null;
        });

        menu.hidden = false;
        const viewportPadding = 12;
        const rect = menu.getBoundingClientRect();
        const left = Math.min(
            Math.max(viewportPadding, state.clientX || 0),
            Math.max(viewportPadding, window.innerWidth - rect.width - viewportPadding)
        );
        const top = Math.min(
            Math.max(viewportPadding, state.clientY || 0),
            Math.max(viewportPadding, window.innerHeight - rect.height - viewportPadding)
        );
        menu.style.left = `${left}px`;
        menu.style.top = `${top}px`;
    }

    function getMediaPlanInsertIndexForEditedTime(media, dragIndex, editedTime) {
        const segments = getMediaTimelineSegments(media).filter((segment) => segment.index !== dragIndex);
        const duration = getMediaEditedDuration(media);
        const safeTime = Math.max(0, Math.min(Number.isFinite(editedTime) ? editedTime : 0, duration));
        for (let i = 0; i < segments.length; i += 1) {
            const midpoint = (segments[i].timeline_start + segments[i].timeline_end) / 2;
            if (safeTime < midpoint) {
                return i;
            }
        }
        return segments.length;
    }

    function reorderMediaPlanSegments(plan, fromIndex, toIndex) {
        const segments = Array.isArray(plan?.segments) ? cloneMediaEditPlan(plan).segments : [];
        if (fromIndex < 0 || fromIndex >= segments.length) {
            return { version: 1, segments };
        }
        const [moved] = segments.splice(fromIndex, 1);
        const boundedIndex = Math.max(0, Math.min(Number.isFinite(toIndex) ? toIndex : 0, segments.length));
        segments.splice(boundedIndex, 0, moved);
        return {
            version: 1,
            segments
        };
    }

    function showTimelineDropIndicator(leftPx) {
        const indicator = document.getElementById('timeline-media-drop-indicator');
        if (!indicator) {
            return;
        }
        indicator.hidden = false;
        indicator.style.left = `${Math.max(TIMELINE_LABEL_WIDTH, leftPx)}px`;
    }

    function hideTimelineDropIndicator() {
        const indicator = document.getElementById('timeline-media-drop-indicator');
        if (indicator) {
            indicator.hidden = true;
        }
    }

    /**
* Initialize editor
     */
    function init(project) {
// manualSave data
        projectData = project;

// Save media list
        mediaList = project.media || [];
        mediaList.forEach((media) => normalizeMediaEditPlan(media));

// Save element list
        elementsList = project.elements || [];

// Initialize selection status
        selectedMediaId = null;
        selectedElementId = null;
        currentTime = 0;
        timelineSecondWidth = DEFAULT_TIMELINE_SECOND_WIDTH;
        editMarkIn = null;
        editMarkOut = null;

// Initialize preview
        initPreview();

// Initialize timeline
        initTimeline();

// display media list
        displayMediaList();

// display element list
        displayElements();

// Initialize drag and drop function
        initDragAndDrop();
        loadSteps();
        loadManagementData();

        document.getElementById('btn-delete-element').disabled = true;
        document.getElementById('element-properties').style.display = 'none';
        document.getElementById('users-container').style.display = 'none';
        updateTimelineZoomUi();
        updateEditRangeLabels();
        updateSeekBarUi();
        updateElementsVisibility();
        quizList = Array.isArray(project.quizzes) ? project.quizzes : [];
        selectedSubtitleId = null;
        selectedQuizId = null;
        renderQuizzes();
        resetQuizForm();
        historyStates = [];
        historyIndex = -1;
        recordHistorySnapshot();
        setupAudioEditor();
        resetAiPreviewUi();
        setStepAiStatus(tr('動画を選択して実行すると、手順と字幕の下地をまとめて作成します。'), 'muted');
    }

    function snapshotState() {
        return {
            elements: JSON.parse(JSON.stringify(elementsList)),
            subtitles: JSON.parse(JSON.stringify(subtitleList)),
            selectedElementId,
            selectedSubtitleId
        };
    }

    function recordHistorySnapshot() {
        if (isApplyingHistory) return;
        const snap = snapshotState();
        const serialized = JSON.stringify(snap);
        if (historyIndex >= 0 && JSON.stringify(historyStates[historyIndex]) === serialized) {
            return;
        }
        historyStates = historyStates.slice(0, historyIndex + 1);
        historyStates.push(JSON.parse(serialized));
        historyIndex = historyStates.length - 1;
        updateUndoRedoButtons();
    }

    function updateUndoRedoButtons() {
        const undoBtn = document.getElementById('btn-undo');
        const redoBtn = document.getElementById('btn-redo');
        if (undoBtn) undoBtn.disabled = historyIndex <= 0;
        if (redoBtn) redoBtn.disabled = historyIndex >= historyStates.length - 1;
    }

    async function undoHistory() {
        if (historyIndex <= 0) return;
        historyIndex -= 1;
        await applyHistoryState(historyStates[historyIndex]);
        updateUndoRedoButtons();
    }

    async function redoHistory() {
        if (historyIndex >= historyStates.length - 1) return;
        historyIndex += 1;
        await applyHistoryState(historyStates[historyIndex]);
        updateUndoRedoButtons();
    }

    async function applyHistoryState(state) {
        isApplyingHistory = true;
        try {
            await replaceElementsAndSubtitles(state.elements || [], state.subtitles || []);
            selectedElementId = null;
            selectedSubtitleId = null;
            displayElements();
            renderSubtitles();
            initTimeline();
        } finally {
            isApplyingHistory = false;
        }
    }

    async function replaceElementsAndSubtitles(targetElements, targetSubtitles) {
        const currentElements = [...elementsList];
        for (const element of currentElements) {
            try {
                await API.call(`elements/${element.id}`, 'DELETE');
            } catch (error) {
                console.warn('Element Delete failed (History Applicable):', error);
            }
        }

        const newElements = [];
        for (const element of targetElements) {
            const payload = { ...element };
            delete payload.id;
            payload.project_id = Projects.getCurrentProjectId();
            const created = await API.call('elements', 'POST', payload);
            newElements.push({ ...payload, id: created.id });
        }
        elementsList = newElements;

        const currentSubtitles = [...subtitleList];
        for (const subtitle of currentSubtitles) {
            try {
                await API.call(`subtitles/${subtitle.id}`, 'DELETE');
            } catch (error) {
                console.warn('SubtitlesDelete failed (History Applicable):', error);
            }
        }

        const newSubtitles = [];
        for (const subtitle of targetSubtitles) {
            const payload = { ...subtitle };
            delete payload.id;
            payload.project_id = Projects.getCurrentProjectId();
            const created = await API.call('subtitles', 'POST', payload);
            newSubtitles.push(created);
        }
        subtitleList = newSubtitles;
    }

    async function loadSteps() {
        const projectId = Projects.getCurrentProjectId();
        if (!projectId) return;

        try {
            stepsList = await API.call(`steps/${projectId}/project`);
        } catch (error) {
            console.error('Steps loading error:', error);
            stepsList = [];
        }
        renderSteps();
    }

    async function loadManagementData() {
        const projectId = Projects.getCurrentProjectId();
        if (!projectId) return;
        try {
            const [tasks, subtitles, quizzes, narrations, versions] = await Promise.all([
                API.call(`worktasks/${projectId}/project`),
                API.call(`subtitles/${projectId}/project`),
                API.call(`quizzes/${projectId}/project`),
                API.call(`narrations/${projectId}/project`),
                API.call(`versions/${projectId}/project`)
            ]);
            taskList = tasks || [];
            subtitleList = subtitles || [];
            quizList = quizzes || [];
            narrationList = narrations || [];
            versionList = versions || [];
        } catch (error) {
            console.error('Management information reading error:', error);
        }
        renderTasks();
        renderSubtitles();
        renderQuizzes();
        renderNarrations();
        renderVersions();
        if (!selectedQuizId) {
            resetQuizForm();
        }
        initTimeline();
        recordHistorySnapshot();
    }

    function renderTasks() {
        const container = document.getElementById('task-list');
        if (!container) return;
        container.innerHTML = '';
        if (!taskList.length) {
            container.innerHTML = '<div class="text-muted">There are no tasks. </div>';
            return;
        }
        taskList.forEach(task => {
            const item = document.createElement('div');
            item.className = 'list-group-item d-flex justify-content-between align-items-center';
            item.innerHTML = `
                <div>${escapeHtml(task.instruction)} <span class="small text-muted">(${escapeHtml(task.status)})</span></div>
                <button class="btn btn-sm btn-outline-secondary task-status" data-id="${task.id}">Change status</button>
            `;
            container.appendChild(item);
        });
        container.querySelectorAll('.task-status').forEach(btn => btn.addEventListener('click', async () => {
            const status = prompt('todo/doing/done', 'doing');
            if (!status) return;
            await API.call(`worktasks/${btn.dataset.id}`, 'PUT', { status });
            await refreshTasks();
        }));
    }

    async function refreshTasks() {
        const projectId = Projects.getCurrentProjectId();
        taskList = await API.call(`worktasks/${projectId}/project`);
        renderTasks();
    }

    function renderSubtitles() {
        const container = document.getElementById('subtitle-list');
        if (!container) return;
        container.innerHTML = '';
        if (!subtitleList.length) {
            container.innerHTML = '<div class="text-muted">Subtitles not yet available. </div>';
            selectedSubtitleId = null;
            return;
        }
        subtitleList
            .slice()
            .sort((a, b) => parseFloat(a.start_time) - parseFloat(b.start_time))
            .forEach(sub => {
            const item = document.createElement('div');
            item.className = `list-group-item ${String(sub.id) === String(selectedSubtitleId) ? 'active' : ''}`;
            item.dataset.id = sub.id;
            item.textContent = `${sub.language_code} ${formatTime(sub.start_time)}-${formatTime(sub.end_time)} ${sub.subtitle_text}`;
            item.addEventListener('click', () => selectSubtitle(sub.id));
            container.appendChild(item);
        });
    }

    function selectSubtitle(subtitleId) {
        const subtitle = subtitleList.find(sub => String(sub.id) === String(subtitleId));
        if (!subtitle) return;
        selectedSubtitleId = subtitle.id;
        document.getElementById('subtitle-start').value = parseFloat(subtitle.start_time || 0).toFixed(1);
        document.getElementById('subtitle-end').value = parseFloat(subtitle.end_time || 0).toFixed(1);
        document.getElementById('subtitle-text').value = subtitle.subtitle_text || '';
        document.getElementById('subtitle-language').value = subtitle.language_code || 'ja';
        renderSubtitles();
        initTimeline();
    }

    async function saveSubtitleFromForm() {
        const projectId = Projects.getCurrentProjectId();
        const payload = {
            project_id: projectId,
            language_code: document.getElementById('subtitle-language').value.trim() || 'ja',
            start_time: parseFloat(document.getElementById('subtitle-start').value) || 0,
            end_time: parseFloat(document.getElementById('subtitle-end').value) || 0,
            subtitle_text: document.getElementById('subtitle-text').value.trim()
        };
        if (!payload.subtitle_text) {
            throw new Error('Enter the subtitle text.');
        }
        if (payload.end_time <= payload.start_time) {
            payload.end_time = payload.start_time + 1.5;
        }

        let saved;
        if (selectedSubtitleId) {
            saved = await API.call(`subtitles/${selectedSubtitleId}`, 'PUT', payload);
            subtitleList = subtitleList.map(sub => String(sub.id) === String(selectedSubtitleId) ? saved : sub);
        } else {
            saved = await API.call('subtitles', 'POST', payload);
            subtitleList.push(saved);
            selectedSubtitleId = saved.id;
        }
        subtitleList.sort((a, b) => parseFloat(a.start_time) - parseFloat(b.start_time));
        renderSubtitles();
        initTimeline();
        recordHistorySnapshot();
    }

    async function deleteSelectedSubtitle() {
        if (!selectedSubtitleId) {
            alert('Select the subtitle to delete.');
            return;
        }
        if (!confirm('Delete this subtitle?')) return;
        await API.call(`subtitles/${selectedSubtitleId}`, 'DELETE');
        subtitleList = subtitleList.filter(sub => String(sub.id) !== String(selectedSubtitleId));
        selectedSubtitleId = null;
        document.getElementById('subtitle-form').reset();
        renderSubtitles();
        initTimeline();
        recordHistorySnapshot();
    }

    function getNextQuizSortOrder() {
        return quizList.reduce((max, quiz) => Math.max(max, Number(quiz.sort_order || 0)), -1) + 1;
    }

    function resetQuizForm(options = {}) {
        const form = document.getElementById('quiz-form');
        if (!form) return;
        form.reset();
        selectedQuizId = null;
        const idInput = document.getElementById('quiz-id');
        if (idInput) {
            idInput.value = '';
        }
        const correctChoice = document.getElementById('quiz-correct-choice');
        if (correctChoice) {
            correctChoice.value = 'A';
        }
        const sortOrder = document.getElementById('quiz-sort-order');
        if (sortOrder) {
            const nextOrder = options.sortOrder !== undefined ? options.sortOrder : getNextQuizSortOrder();
            sortOrder.value = String(Math.max(0, Number(nextOrder) || 0));
        }
        renderQuizzes();
    }

    function renderQuizzes() {
        const container = document.getElementById('quiz-list');
        if (!container) return;
        container.innerHTML = '';
        if (!quizList.length) {
            container.innerHTML = '<div class="text-muted">No issues yet. Please add using the form above. </div>';
            return;
        }

        quizList
            .slice()
            .sort((a, b) => {
                const orderDiff = Number(a.sort_order || 0) - Number(b.sort_order || 0);
                return orderDiff !== 0 ? orderDiff : Number(a.id || 0) - Number(b.id || 0);
            })
            .forEach((quiz, index) => {
                const item = document.createElement('button');
                item.type = 'button';
                item.className = `list-group-item list-group-item-action ${String(quiz.id) === String(selectedQuizId) ? 'active' : ''}`;
                item.dataset.id = String(quiz.id);
                item.innerHTML = `
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="fw-semibold">Q${index + 1}. ${escapeHtml(quiz.question || '')}</div>
                            <div class="small ${String(quiz.id) === String(selectedQuizId) ? 'text-white-50' : 'text-muted'}">
                                correct answer ${escapeHtml(quiz.correct_choice || 'A')} / display order ${Number(quiz.sort_order || 0)}
                            </div>
                        </div>
                        <span class="badge ${String(quiz.id) === String(selectedQuizId) ? 'text-bg-light' : 'text-bg-secondary'}">Edit</span>
                    </div>
                `;
                item.addEventListener('click', () => selectQuiz(quiz.id));
                container.appendChild(item);
            });
    }

    function selectQuiz(quizId) {
        const quiz = quizList.find((entry) => String(entry.id) === String(quizId));
        if (!quiz) return;
        selectedQuizId = quiz.id;
        document.getElementById('quiz-id').value = String(quiz.id);
        document.getElementById('quiz-question').value = quiz.question || '';
        document.getElementById('quiz-choice-a').value = quiz.choice_a || '';
        document.getElementById('quiz-choice-b').value = quiz.choice_b || '';
        document.getElementById('quiz-choice-c').value = quiz.choice_c || '';
        document.getElementById('quiz-choice-d').value = quiz.choice_d || '';
        document.getElementById('quiz-correct-choice').value = (quiz.correct_choice || 'A').toUpperCase();
        document.getElementById('quiz-sort-order').value = String(Number(quiz.sort_order || 0));
        document.getElementById('quiz-explanation').value = quiz.explanation || '';
        renderQuizzes();
    }

    async function saveQuizFromForm() {
        const projectId = Projects.getCurrentProjectId();
        const payload = {
            project_id: projectId,
            question: document.getElementById('quiz-question').value.trim(),
            choice_a: document.getElementById('quiz-choice-a').value.trim(),
            choice_b: document.getElementById('quiz-choice-b').value.trim(),
            choice_c: document.getElementById('quiz-choice-c').value.trim() || null,
            choice_d: document.getElementById('quiz-choice-d').value.trim() || null,
            correct_choice: (document.getElementById('quiz-correct-choice').value || 'A').toUpperCase(),
            explanation: document.getElementById('quiz-explanation').value.trim() || null,
            sort_order: parseInt(document.getElementById('quiz-sort-order').value || '0', 10) || 0
        };

        if (!payload.question) {
            throw new Error('Enter the question text.');
        }
        if (!payload.choice_a || !payload.choice_b) {
            throw new Error('Choices A and B are required.');
        }
        if (payload.correct_choice === 'C' && !payload.choice_c) {
            throw new Error('Enter choice C when C is the correct answer.');
        }
        if (payload.correct_choice === 'D' && !payload.choice_d) {
            throw new Error('Enter choice D when D is the correct answer.');
        }

        let saved;
        if (selectedQuizId) {
            saved = await API.call(`quizzes/${selectedQuizId}`, 'PUT', payload);
            quizList = quizList.map((quiz) => String(quiz.id) === String(selectedQuizId) ? saved : quiz);
        } else {
            saved = await API.call('quizzes', 'POST', payload);
            quizList.push(saved);
        }

        selectedQuizId = saved.id;
        renderQuizzes();
        selectQuiz(saved.id);
    }

    async function deleteSelectedQuiz() {
        if (!selectedQuizId) {
            alert('Select the quiz item to delete.');
            return;
        }
        if (!confirm('Delete this quiz item?')) return;
        await API.call(`quizzes/${selectedQuizId}`, 'DELETE');
        quizList = quizList.filter((quiz) => String(quiz.id) !== String(selectedQuizId));
        resetQuizForm();
    }

    async function runAiProcedureAnalysis(options = {}) {
        const projectId = Projects.getCurrentProjectId();
        if (!projectId) {
            throw new Error('The manual has not been saved yet.');
        }

        const selectedMedia = getMediaById(selectedMediaId);
        let targetMedia = selectedMedia && selectedMedia.file_type === 'video' ? selectedMedia : null;
        if (!targetMedia) {
            targetMedia = mediaList.find((media) => media.file_type === 'video') || null;
        }
        if (!targetMedia) {
            throw new Error('No video media is available for AI analysis.');
        }

        const response = await API.call(`ai-procedure/${projectId}/project`, 'POST', {
            media_id: targetMedia.id,
            language_code: document.getElementById('subtitle-language').value.trim() || 'ja',
            overwrite_steps: options.overwriteSteps !== false
        });

        if (Array.isArray(response?.steps)) {
            stepsList = response.steps.slice().sort((a, b) => parseFloat(a.step_time || 0) - parseFloat(b.step_time || 0));
        } else {
            await loadSteps();
        }

        if (Array.isArray(response?.subtitles)) {
            subtitleList = response.subtitles.slice();
        } else {
            subtitleList = await API.call(`subtitles/${projectId}/project`);
        }

        selectedSubtitleId = null;
        renderSteps();
        renderSubtitles();
        initTimeline();
        recordHistorySnapshot();

        return response;
    }

    async function runRealStt() {
        const selectedMedia = getMediaById(selectedMediaId);
        let targetMedia = selectedMedia && selectedMedia.file_type === 'video' ? selectedMedia : null;
        if (!targetMedia) {
            targetMedia = mediaList.find(media => media.file_type === 'video');
        }
        if (!targetMedia) {
            throw new Error('No video is available for STT.');
        }
        const lang = document.getElementById('subtitle-language').value.trim() || 'ja';
        subtitleList = await API.call(`stt/${Projects.getCurrentProjectId()}/project`, 'POST', {
            media_id: targetMedia.id,
            language_code: lang
        });
        selectedSubtitleId = null;
        renderSubtitles();
        initTimeline();
        recordHistorySnapshot();
    }

    async function translateSubtitlesLocally() {
        const projectId = Projects.getCurrentProjectId();
        if (!projectId) {
            throw new Error('The manual has not been saved yet.');
        }

        const sourceLanguageCode = document.getElementById('subtitle-language').value.trim() || 'ja';
        const targetLanguageCode = document.getElementById('subtitle-translate-target-language')?.value.trim() || 'en';
        if (!targetLanguageCode) {
            throw new Error('Enter the target translation language.');
        }

        const response = await API.call(`subtitles/${projectId}/translate`, 'POST', {
            source_language_code: sourceLanguageCode,
            target_language_code: targetLanguageCode,
            overwrite: true
        });
        subtitleList = Array.isArray(response?.subtitles) ? response.subtitles : subtitleList;
        selectedSubtitleId = null;
        renderSubtitles();
        initTimeline();
        recordHistorySnapshot();
        return response;
    }

    function renderNarrations() {
        const container = document.getElementById('narration-list');
        if (!container) return;
        container.innerHTML = '';
        if (!narrationList.length) {
            container.innerHTML = '<div class="text-muted">Narration audio is not registered. </div>';
            return;
        }
        narrationList.forEach(nar => {
            const item = document.createElement('div');
            item.className = 'list-group-item';
            item.innerHTML = `${escapeHtml(nar.language_code)}: <a href="${escapeHtml(nar.file_path)}" target="_blank">${escapeHtml(nar.file_name)}</a>`;
            container.appendChild(item);
        });
    }

    function renderVersions() {
        const container = document.getElementById('version-list');
        if (!container) return;
        container.innerHTML = '';
        if (!versionList.length) {
            container.innerHTML = '<div class="text-muted">No history yet. </div>';
            return;
        }
        versionList.slice(0, 20).forEach(v => {
            const item = document.createElement('div');
            item.className = 'list-group-item';
            item.textContent = `${new Date(v.created_at).toLocaleString()} / ${v.changed_by_name || 'Unknown'} / ${v.change_note || 'Update'}`;
            container.appendChild(item);
        });
    }

    function renderSteps() {
        const container = document.getElementById('steps-list');
        if (!container) return;

        container.innerHTML = '';
        if (!stepsList.length) {
            container.innerHTML = `<div class="text-muted">${escapeHtml(tr('手順はまだありません。説明を追加してください。'))}</div>`;
            return;
        }

        stepsList.forEach((step, index) => {
            const title = (step.ai_title || step.step_text || '').trim();
            const description = (step.ai_description || '').trim();
            const requiresReview = Number(step.ai_requires_review || 0) === 1;
            const confidence = Number(step.ai_confidence || 0);
            const videoType = formatAiSourceTag(step.ai_video_type || '');
            const sourceMode = formatAiSourceTag(step.ai_source_mode || '');
            const thumbnailPath = (step.ai_thumbnail_path || '').trim();
            const item = document.createElement('div');
            item.className = 'list-group-item step-item';
            item.innerHTML = `
                <div class="step-main">
                    <button type="button" class="btn btn-sm btn-outline-secondary step-jump" data-time="${step.step_time}">
                        ${formatTime(step.step_time)}
                    </button>
                    <div class="d-flex flex-column gap-1">
                        <span class="step-text">${index + 1}. ${escapeHtml(title || step.step_text)}</span>
                        ${description ? `<span class="text-muted">${escapeHtml(description)}</span>` : ''}
                        <div class="d-flex flex-wrap gap-1">
                            ${requiresReview ? `<span class="badge text-bg-warning">${escapeHtml(tr('要確認'))}</span>` : `<span class="badge text-bg-success">${escapeHtml(tr('承認想定'))}</span>`}
                            ${confidence > 0 ? `<span class="badge text-bg-light">${escapeHtml(tr('信頼度'))} ${confidence.toFixed(2)}</span>` : ''}
                            ${videoType ? `<span class="badge text-bg-light">${escapeHtml(videoType)}</span>` : ''}
                            ${sourceMode ? `<span class="badge text-bg-light">${escapeHtml(sourceMode)}</span>` : ''}
                        </div>
                    </div>
                </div>
                <div class="d-flex gap-1">
                    ${thumbnailPath ? `<a href="${escapeHtml(thumbnailPath)}" target="_blank" class="btn btn-sm btn-outline-secondary">${escapeHtml(tr('画像'))}</a>` : ''}
                    <button type="button" class="btn btn-sm ${requiresReview ? 'btn-warning' : 'btn-outline-warning'} step-review" data-id="${step.id}" data-review="${requiresReview ? 1 : 0}">${escapeHtml(tr('要確認'))}</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary step-edit" data-id="${step.id}">${escapeHtml(tr('編集'))}</button>
                    <button type="button" class="btn btn-sm btn-outline-danger step-delete" data-id="${step.id}">${escapeHtml(tr('消去'))}</button>
                </div>
            `;
            container.appendChild(item);
        });

        container.querySelectorAll('.step-jump').forEach(btn => {
            btn.addEventListener('click', () => {
                seekToTime(parseFloat(btn.dataset.time) || 0);
            });
        });

        container.querySelectorAll('.step-edit').forEach(btn => {
            btn.addEventListener('click', async () => {
                try {
                    await editStep(parseInt(btn.dataset.id, 10));
                } catch (error) {
                    console.error('StepsEditError:', error);
                    alert('Failed to edit the step: ' + error.message);
                }
            });
        });

        container.querySelectorAll('.step-review').forEach(btn => {
            btn.addEventListener('click', async () => {
                try {
                    const stepId = parseInt(btn.dataset.id, 10);
                    const nextReview = String(btn.dataset.review) === '1' ? 0 : 1;
                    const updated = await API.call(`steps/${stepId}`, 'PUT', {
                        ai_requires_review: nextReview
                    });
                    const target = stepsList.find((step) => String(step.id) === String(stepId));
                    if (target) {
                        Object.assign(target, updated || {});
                    }
                    renderSteps();
                } catch (error) {
                    alert('Failed to update the review flag: ' + error.message);
                }
            });
        });

        container.querySelectorAll('.step-delete').forEach(btn => {
            btn.addEventListener('click', async () => {
                try {
                    await deleteStep(parseInt(btn.dataset.id, 10));
                } catch (error) {
                    console.error('StepsDeleteError:', error);
                    alert('Failed to delete the step: ' + error.message);
                }
            });
        });
    }

    function setStepAiStatus(message = '', tone = 'muted') {
        const status = document.getElementById('step-ai-status');
        if (!status) {
            return;
        }
        status.textContent = String(message || '').trim();
        status.classList.remove('text-muted', 'text-success', 'text-danger');
        switch (tone) {
            case 'success':
                status.classList.add('text-success');
                break;
            case 'danger':
                status.classList.add('text-danger');
                break;
            default:
                status.classList.add('text-muted');
                break;
        }
    }

    function formatAiModeLabel(value) {
        if (value === 'audio_driven') return tr('音声主導');
        if (value === 'screen_driven') return tr('画面主導');
        return tr('混合');
    }

    function formatAiSourceTag(value) {
        const normalized = String(value || '').trim();
        if (!normalized) return '';
        if (normalized === 'desktop_operation') return tr('デスクトップ操作');
        if (normalized === 'screen_driven') return tr('画面主導');
        if (normalized === 'audio_driven') return tr('音声主導');
        if (normalized === 'mixed') return tr('混合');
        return normalized;
    }

    function resetAiPreviewUi() {
        aiPreviewResult = null;
        const summary = document.getElementById('step-ai-preview-summary');
        const diff = document.getElementById('step-ai-preview-diff');
        const list = document.getElementById('step-ai-preview-list');
        const log = document.getElementById('step-ai-log');
        const meta = document.getElementById('step-ai-meta');
        const applyButton = document.getElementById('btn-ai-step-apply');
        if (summary) summary.textContent = tr('まだプレビューは作成されていません。');
        if (diff) diff.innerHTML = '';
        if (list) list.innerHTML = '';
        if (log) log.textContent = tr('まだ解析していません。');
        if (meta) meta.textContent = tr('動画タイプ: 未解析 / 解析モード: -');
        if (applyButton) applyButton.disabled = true;
    }

    function renderAiLog(payload) {
        const log = document.getElementById('step-ai-log');
        if (!log) return;
        const pretty = {
            video_type: payload?.video_type || 'mixed',
            video_type_confidence: payload?.video_type_confidence ?? 0,
            analysis_mode: payload?.analysis_mode || 'mixed',
            pipeline_route: payload?.pipeline_route || '',
            transcription_source: payload?.transcription_source || '',
            silent_video: !!payload?.silent_video,
            logs: payload?.logs || {},
            errors: payload?.errors || [],
            failure: payload?.failure || null
        };
        log.textContent = JSON.stringify(pretty, null, 2);
    }

    function renderAiPreviewDiff(mainSteps, reviewSteps) {
        const container = document.getElementById('step-ai-preview-diff');
        if (!container) return;

        const existing = new Set(
            stepsList.map((step) => String((step.ai_title || step.step_text || '').trim()).toLowerCase()).filter(Boolean)
        );
        let addedCount = 0;
        mainSteps.forEach((step) => {
            const key = String((step.title || step.step_text || '').trim()).toLowerCase();
            if (key && !existing.has(key)) {
                addedCount += 1;
            }
        });

        container.innerHTML = `
            <div class="text-muted">
                ${escapeHtml(tr('差分'))}: ${escapeHtml(tr('既存'))} ${stepsList.length}${escapeHtml(tr('件'))} / ${escapeHtml(tr('主要候補'))} ${mainSteps.length}${escapeHtml(tr('件'))} / ${escapeHtml(tr('要確認候補'))} ${reviewSteps.length}${escapeHtml(tr('件'))} / ${escapeHtml(tr('追加候補'))} ${addedCount}${escapeHtml(tr('件'))}
            </div>
        `;
    }

    function renderAiPreview(payload) {
        aiPreviewResult = payload || null;
        const summary = document.getElementById('step-ai-preview-summary');
        const list = document.getElementById('step-ai-preview-list');
        const meta = document.getElementById('step-ai-meta');
        const applyButton = document.getElementById('btn-ai-step-apply');
        if (!summary || !list || !meta) {
            return;
        }

        const mainSteps = Array.isArray(payload?.main_steps) ? payload.main_steps : (Array.isArray(payload?.steps) ? payload.steps : []);
        const reviewCandidates = Array.isArray(payload?.review_candidates) ? payload.review_candidates : [];
        const subtitleCandidates = Array.isArray(payload?.subtitle_candidates) ? payload.subtitle_candidates : [];
        const status = String(payload?.status || (mainSteps.length ? 'ok' : 'insufficient_evidence'));
        const statusMessage = String(payload?.message || '').trim();
        const modeLabel = formatAiModeLabel(payload?.analysis_mode || 'mixed');
        const typeLabel = payload?.video_type || 'mixed';
        meta.textContent = `${tr('動画タイプ')}: ${typeLabel} / ${tr('解析モード')}: ${modeLabel} / ${tr('状態')}: ${status}${statusMessage ? ` (${statusMessage})` : ''}`;
        summary.textContent = `${tr('プレビュー候補')}: ${tr('主要手順')} ${mainSteps.length} / ${tr('要確認')} ${reviewCandidates.length} / ${tr('字幕')} ${subtitleCandidates.length} / ${tr('経路')} ${payload?.pipeline_route || '-'}`;

        renderAiPreviewDiff(mainSteps, reviewCandidates);
        renderAiLog(payload);

        list.innerHTML = '';
        if (!mainSteps.length && !reviewCandidates.length) {
            list.innerHTML = `<div class="text-muted">${escapeHtml(tr('候補はありません。'))}</div>`;
            if (applyButton) applyButton.disabled = true;
            return;
        }

        const renderCandidateSection = (label, steps, defaultReview) => {
            if (!steps.length) return;
            const section = document.createElement('div');
            section.className = 'list-group-item active-subtle border-0 fw-semibold';
            section.textContent = label;
            list.appendChild(section);
            steps.forEach((step, index) => {
                const confidence = Number(step?.confidence || 0);
                const requiresReview = defaultReview || Number(step?.requires_review || 0) === 1;
                const sourceMode = formatAiModeLabel(step?.source_mode || payload?.analysis_mode || 'mixed');
                const reason = Array.isArray(step?.review_reasons)
                    ? step.review_reasons.join(', ')
                    : (step?.review_reason || '');
                const item = document.createElement('div');
                item.className = 'list-group-item';
                item.innerHTML = `
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="fw-semibold">${index + 1}. ${escapeHtml(step?.title || step?.step_text || '')}</div>
                            <div class="text-muted">${escapeHtml(step?.description || '')}</div>
                            <div class="d-flex flex-wrap gap-1 mt-1">
                                ${requiresReview ? `<span class="badge text-bg-warning">${escapeHtml(tr('要確認'))}</span>` : `<span class="badge text-bg-success">${escapeHtml(tr('提案'))}</span>`}
                                <span class="badge text-bg-light">${sourceMode}</span>
                                <span class="badge text-bg-light">${escapeHtml(tr('信頼度'))} ${confidence.toFixed(2)}</span>
                                ${reason ? `<span class="badge text-bg-light">${escapeHtml(tr('理由'))}: ${escapeHtml(reason)}</span>` : ''}
                            </div>
                        </div>
                        <div class="text-end">
                            <div class="small text-muted">${formatTime(step?.step_time || 0)}</div>
                            ${step?.thumbnail_path ? `<a href="${escapeHtml(step.thumbnail_path)}" target="_blank" class="btn btn-sm btn-outline-secondary mt-1">${escapeHtml(tr('画像'))}</a>` : ''}
                        </div>
                    </div>
                `;
                list.appendChild(item);
            });
        };
        renderCandidateSection(tr('主要手順候補'), mainSteps, false);
        renderCandidateSection(tr('要確認候補（自動反映されません）'), reviewCandidates, true);

        if (applyButton) {
            applyButton.disabled = !payload?.analysis_id || payload?.can_apply === false || status === 'insufficient_evidence' || !mainSteps.length;
        }
    }

    async function runAiProcedurePreview() {
        const projectId = Projects.getCurrentProjectId();
        if (!projectId) {
            throw new Error('The manual has not been saved yet.');
        }

        const selectedMedia = getMediaById(selectedMediaId);
        let targetMedia = selectedMedia && selectedMedia.file_type === 'video' ? selectedMedia : null;
        if (!targetMedia) {
            targetMedia = mediaList.find((media) => media.file_type === 'video') || null;
        }
        if (!targetMedia) {
            throw new Error('No video media is available for AI analysis.');
        }

        const response = await API.call(`ai-procedure/${projectId}/preview`, 'POST', {
            media_id: targetMedia.id,
            language_code: document.getElementById('subtitle-language').value.trim() || 'ja'
        });

        renderAiPreview(response);
        return response;
    }

    async function applyAiProcedurePreview() {
        const projectId = Projects.getCurrentProjectId();
        if (!projectId) {
            throw new Error('The manual has not been saved yet.');
        }
        if (!aiPreviewResult?.analysis_id) {
            throw new Error('Run the preview first.');
        }
        if (String(aiPreviewResult?.status || 'ok') === 'insufficient_evidence' || aiPreviewResult?.can_apply === false) {
            throw new Error(String(aiPreviewResult?.message || 'Due to insufficient evidence, it cannot be reflected automatically. Please manually edit the candidates that require confirmation.'));
        }

        const applyMode = document.getElementById('step-ai-apply-mode')?.value || 'replace';
        const response = await API.call(`ai-procedure/${projectId}/apply`, 'POST', {
            analysis_id: aiPreviewResult.analysis_id,
            apply_mode: applyMode,
            overwrite_subtitles: true
        });

        if (Array.isArray(response?.steps)) {
            stepsList = response.steps.slice().sort((a, b) => parseFloat(a.step_time || 0) - parseFloat(b.step_time || 0));
        } else {
            await loadSteps();
        }
        if (Array.isArray(response?.subtitles)) {
            subtitleList = response.subtitles.slice();
        } else {
            subtitleList = await API.call(`subtitles/${projectId}/project`);
        }
        selectedSubtitleId = null;
        renderSteps();
        renderSubtitles();
        initTimeline();
        recordHistorySnapshot();
        return response;
    }

    async function addStep(stepTime, stepText) {
        const projectId = Projects.getCurrentProjectId();
        const payload = {
            project_id: projectId,
            step_time: stepTime,
            step_text: stepText
        };

        const created = await API.call('steps', 'POST', payload);
        stepsList.push(created);
        stepsList.sort((a, b) => a.step_time - b.step_time);
        renderSteps();
    }

    async function editStep(stepId) {
        const step = stepsList.find(item => item.id == stepId);
        if (!step) return;

        const currentTitle = (step.ai_title || step.step_text || '').trim();
        const currentDescription = (step.ai_description || '').trim();
        const newTitle = prompt('Edit the step title', currentTitle);
        if (newTitle === null) return;
        const newDescription = prompt('Edit the step description', currentDescription);
        if (newDescription === null) return;

        const newTimeRaw = prompt('Enter the time in seconds', String(step.step_time));
        if (newTimeRaw === null) return;

        const newTime = parseFloat(newTimeRaw);
        if (Number.isNaN(newTime) || newTime < 0) {
            alert('Enter a number greater than or equal to 0 for the time.');
            return;
        }

        const updated = await API.call(`steps/${stepId}`, 'PUT', {
            step_text: `${newTitle.trim()}${newDescription.trim() ? `：${newDescription.trim()}` : ''}`.trim(),
            ai_title: newTitle.trim(),
            ai_description: newDescription.trim(),
            step_time: newTime
        });

        Object.assign(step, updated);
        stepsList.sort((a, b) => a.step_time - b.step_time);
        renderSteps();
    }

    async function deleteStep(stepId) {
        if (!confirm('Delete this step?')) return;

        await API.call(`steps/${stepId}`, 'DELETE');
        stepsList = stepsList.filter(step => step.id != stepId);
        renderSteps();
    }

    /**
* Initialize preview part
     */
    function initPreview() {
        const videoElement = document.getElementById('preview-video');
        const imageElement = document.getElementById('preview-image');

        if (!videoElement || !imageElement) {
            return;
        }

        videoElement.preload = 'metadata';
        resetPreviewSurface();
        setPreviewRuntimeMessage('');

// display if the first media is present
        if (mediaList.length > 0) {
            const firstMedia = mediaList[0];
            selectedMediaId = firstMedia.id;
            loadMediaIntoPreview(firstMedia);
        }
    }

    /**
* Initialize timeline
     */
    function initTimeline() {
        closeTimelineContextMenu();
        projectDuration = getProjectDuration();

// Generate timeline ruler
        const ruler = document.getElementById('timeline-ruler');
        ruler.innerHTML = '';
        ruler.style.width = `${projectDuration * timelineSecondWidth}px`;

// Create a scale every second
        for (let i = 0; i <= projectDuration; i++) {
            const mark = document.createElement('div');
            mark.className = 'timeline-mark';
            mark.style.left = `${i * timelineSecondWidth}px`;
            mark.textContent = formatTime(i);
            ruler.appendChild(mark);
        }

// Generate timeline track
        const tracksContainer = document.getElementById('timeline-tracks');
        tracksContainer.innerHTML = '';

// media track
        const mediaTrack = document.createElement('div');
        mediaTrack.className = 'timeline-track';
        mediaTrack.innerHTML = '<div class="timeline-track-label">Media</div>';
        mediaTrack.style.width = `${projectDuration * timelineSecondWidth + TIMELINE_LABEL_WIDTH}px`;
        const dropIndicator = document.createElement('div');
        dropIndicator.className = 'timeline-drop-indicator';
        dropIndicator.id = 'timeline-media-drop-indicator';
        dropIndicator.hidden = true;
        mediaTrack.appendChild(dropIndicator);
        tracksContainer.appendChild(mediaTrack);

// display of media items
        mediaList.forEach(media => {
            if (media.file_type === 'video') {
                getMediaTimelineSegments(media).forEach((segment, index) => {
                    const item = document.createElement('div');
                    item.className = `timeline-item media ${segment.kind === 'freeze' ? 'freeze' : ''}`;
                    if (String(selectedMediaId) === String(media.id)) {
                        item.classList.add('is-draggable');
                    }
                    item.dataset.id = media.id;
                    item.dataset.type = 'media';
                    item.dataset.segmentIndex = String(segment.index);
                    item.dataset.segmentKind = segment.kind;
                    item.dataset.baseLeft = `${segment.timeline_start * timelineSecondWidth + TIMELINE_LABEL_WIDTH}`;
                    item.textContent = index === 0
                        ? `${media.file_name} / ${segment.label}`
                        : segment.label;
                    item.style.left = `${segment.timeline_start * timelineSecondWidth + TIMELINE_LABEL_WIDTH}px`;
                    item.style.width = `${Math.max((segment.timeline_end - segment.timeline_start) * timelineSecondWidth, TIMELINE_ITEM_MIN_WIDTH)}px`;

                    mediaTrack.appendChild(item);
                    item.addEventListener('click', () => {
                        selectMedia(media.id);
                        seekToTime(segment.timeline_start);
                    });
                    item.addEventListener('contextmenu', (event) => {
                        event.preventDefault();
                        if (String(selectedMediaId) !== String(media.id)) {
                            selectMedia(media.id);
                        }
                        const itemRect = item.getBoundingClientRect();
                        const relativeX = Math.max(0, Math.min(itemRect.width, event.clientX - itemRect.left));
                        const ratio = itemRect.width > 0 ? relativeX / itemRect.width : 0.5;
                        const targetTime = segment.timeline_start + ((segment.timeline_end - segment.timeline_start) * ratio);
                        seekToTime(targetTime);
                        openTimelineContextMenu({
                            mediaId: media.id,
                            segmentIndex: segment.index,
                            editedTime: targetTime,
                            clientX: event.clientX,
                            clientY: event.clientY
                        });
                    });
                });
            } else {
                const startTime = 0;
                const endTime = media.duration || 10;
                const item = document.createElement('div');
                item.className = 'timeline-item media';
                item.dataset.id = media.id;
                item.dataset.type = 'media';
                item.textContent = media.file_name;
                item.style.left = `${startTime * timelineSecondWidth + TIMELINE_LABEL_WIDTH}px`;
                item.style.width = `${(endTime - startTime) * timelineSecondWidth}px`;

                mediaTrack.appendChild(item);
                item.addEventListener('click', () => {
                    selectMedia(media.id);
                });
            }
        });

// element track
        const elementsTrack = document.createElement('div');
        elementsTrack.className = 'timeline-track';
        elementsTrack.innerHTML = '<div class="timeline-track-label">element</div>';
        elementsTrack.style.width = `${projectDuration * timelineSecondWidth + TIMELINE_LABEL_WIDTH}px`;
        tracksContainer.appendChild(elementsTrack);

// element item display
        elementsList.forEach(element => {
            const startTime = element.start_time || 0;
            const endTime = element.end_time || 10;

            const item = document.createElement('div');
            item.className = `timeline-item ${element.element_type}`;
            item.dataset.id = element.id;
            item.dataset.type = 'element';
            item.textContent = getElementName(element);
            item.style.left = `${startTime * timelineSecondWidth + TIMELINE_LABEL_WIDTH}px`;
            item.style.width = `${Math.max((endTime - startTime) * timelineSecondWidth, TIMELINE_ITEM_MIN_WIDTH)}px`;

            elementsTrack.appendChild(item);

// click event
            item.addEventListener('click', () => {
                selectElement(element.id);
                seekToTime(startTime);
            });
        });

        const subtitlesTrack = document.createElement('div');
        subtitlesTrack.className = 'timeline-track';
        subtitlesTrack.innerHTML = '<div class="timeline-track-label">Subtitles</div>';
        subtitlesTrack.style.width = `${projectDuration * timelineSecondWidth + TIMELINE_LABEL_WIDTH}px`;
        tracksContainer.appendChild(subtitlesTrack);

        subtitleList.forEach(subtitle => {
            const startTime = parseFloat(subtitle.start_time || 0);
            const endTime = parseFloat(subtitle.end_time || (startTime + 1.5));
            const item = document.createElement('div');
            item.className = 'timeline-item subtitle';
            item.dataset.id = subtitle.id;
            item.dataset.type = 'subtitle';
            item.textContent = subtitle.subtitle_text || '(Subtitles)';
            item.style.left = `${startTime * timelineSecondWidth + TIMELINE_LABEL_WIDTH}px`;
            item.style.width = `${Math.max((endTime - startTime) * timelineSecondWidth, TIMELINE_ITEM_MIN_WIDTH)}px`;
            if (String(subtitle.id) === String(selectedSubtitleId)) {
                item.classList.add('selected');
            }
            item.addEventListener('click', () => {
                selectSubtitle(subtitle.id);
                seekToTime(startTime);
            });
            subtitlesTrack.appendChild(item);
        });

        initSubtitleTimelineInteractions();
        initMediaTimelineInteractions();
        initElementTimelineInteractions();

        updateSeekBarUi();
    }

    function initSubtitleTimelineInteractions() {
        if (typeof interact !== 'function') {
            return;
        }
        interact('.timeline-item.subtitle').unset();
        interact('.timeline-item.subtitle')
            .draggable({
                inertia: false,
                listeners: {
                    move(event) {
                        const target = event.target;
                        const parent = target.parentElement;
                        const minLeft = TIMELINE_LABEL_WIDTH;
                        const maxLeft = parent.clientWidth - TIMELINE_ITEM_MIN_WIDTH;
                        const left = parseFloat(target.style.left) || minLeft;
                        const next = Math.min(maxLeft, Math.max(minLeft, left + event.dx));
                        target.style.left = `${next}px`;
                    },
                    end: async (event) => {
                        const target = event.target;
                        const subtitleId = target.dataset.id;
                        const subtitle = subtitleList.find(sub => String(sub.id) === String(subtitleId));
                        if (!subtitle) return;
                        const leftPx = parseFloat(target.style.left) - TIMELINE_LABEL_WIDTH;
                        const widthPx = parseFloat(target.style.width);
                        const start = Math.max(0, leftPx / timelineSecondWidth);
                        const end = Math.max(start + 0.1, start + widthPx / timelineSecondWidth);
                        try {
                            const updated = await API.call(`subtitles/${subtitleId}`, 'PUT', { start_time: start, end_time: end });
                            subtitle.start_time = updated.start_time;
                            subtitle.end_time = updated.end_time;
                            selectSubtitle(subtitleId);
                            recordHistorySnapshot();
                        } catch (error) {
                            console.error('Subtitles drag update failure:', error);
                            initTimeline();
                        }
                    }
                }
            })
            .resizable({
                edges: { left: true, right: true, top: false, bottom: false },
                listeners: {
                    move(event) {
                        const target = event.target;
                        let width = parseFloat(target.style.width) || TIMELINE_ITEM_MIN_WIDTH;
                        let left = parseFloat(target.style.left) || TIMELINE_LABEL_WIDTH;
                        width += event.deltaRect.width;
                        left += event.deltaRect.left;
                        if (width < TIMELINE_ITEM_MIN_WIDTH) width = TIMELINE_ITEM_MIN_WIDTH;
                        if (left < TIMELINE_LABEL_WIDTH) left = TIMELINE_LABEL_WIDTH;
                        target.style.width = `${width}px`;
                        target.style.left = `${left}px`;
                    },
                    end: async (event) => {
                        const target = event.target;
                        const subtitleId = target.dataset.id;
                        const subtitle = subtitleList.find(sub => String(sub.id) === String(subtitleId));
                        if (!subtitle) return;
                        const leftPx = parseFloat(target.style.left) - TIMELINE_LABEL_WIDTH;
                        const widthPx = parseFloat(target.style.width);
                        const start = Math.max(0, leftPx / timelineSecondWidth);
                        const end = Math.max(start + 0.1, start + widthPx / timelineSecondWidth);
                        try {
                            const updated = await API.call(`subtitles/${subtitleId}`, 'PUT', { start_time: start, end_time: end });
                            subtitle.start_time = updated.start_time;
                            subtitle.end_time = updated.end_time;
                            selectSubtitle(subtitleId);
                            recordHistorySnapshot();
                        } catch (error) {
                            console.error('Subtitles resize update failed:', error);
                            initTimeline();
                        }
                    }
                }
            });
    }

    function initMediaTimelineInteractions() {
        if (typeof interact !== 'function') {
            return;
        }

        interact('.timeline-item.media.is-draggable').unset();
        interact('.timeline-item.media.is-draggable')
            .draggable({
                inertia: false,
                listeners: {
                    start(event) {
                        closeTimelineContextMenu();
                        event.target.classList.add('is-dragging');
                        event.target.dataset.dragOffsetX = '0';
                    },
                    move(event) {
                        const target = event.target;
                        const parent = target.parentElement;
                        const originLeft = parseFloat(target.dataset.baseLeft || target.style.left) || TIMELINE_LABEL_WIDTH;
                        const dragOffsetX = (parseFloat(target.dataset.dragOffsetX || '0') || 0) + event.dx;
                        const maxLeft = Math.max(
                            TIMELINE_LABEL_WIDTH,
                            parent.clientWidth - (parseFloat(target.style.width) || TIMELINE_ITEM_MIN_WIDTH)
                        );
                        const nextLeft = Math.min(maxLeft, Math.max(TIMELINE_LABEL_WIDTH, originLeft + dragOffsetX));
                        target.dataset.dragOffsetX = String(nextLeft - originLeft);
                        target.style.left = `${nextLeft}px`;
                        showTimelineDropIndicator(nextLeft + ((parseFloat(target.style.width) || TIMELINE_ITEM_MIN_WIDTH) / 2));
                    },
                    end: async (event) => {
                        const target = event.target;
                        target.classList.remove('is-dragging');
                        hideTimelineDropIndicator();

                        const mediaId = target.dataset.id;
                        const media = getMediaById(mediaId);
                        const dragIndex = parseInt(target.dataset.segmentIndex || '-1', 10);
                        const widthPx = parseFloat(target.style.width) || TIMELINE_ITEM_MIN_WIDTH;
                        const leftPx = parseFloat(target.style.left) || parseFloat(target.dataset.baseLeft || String(TIMELINE_LABEL_WIDTH));
                        target.style.left = target.dataset.baseLeft ? `${parseFloat(target.dataset.baseLeft)}px` : target.style.left;
                        delete target.dataset.dragOffsetX;

                        if (!media || media.file_type !== 'video' || dragIndex < 0) {
                            initTimeline();
                            return;
                        }

                        const editedTime = Math.max(0, (leftPx + (widthPx / 2) - TIMELINE_LABEL_WIDTH) / timelineSecondWidth);
                        const plan = cloneMediaEditPlan(normalizeMediaEditPlan(media));
                        const insertIndex = getMediaPlanInsertIndexForEditedTime(media, dragIndex, editedTime);
                        const reordered = reorderMediaPlanSegments(plan, dragIndex, insertIndex);
                        if (JSON.stringify(plan.segments) === JSON.stringify(reordered.segments)) {
                            initTimeline();
                            return;
                        }

                        try {
                            await persistMediaEditPlan(media, reordered);
                        } catch (error) {
                            console.error('Video clip sorting failed:', error);
                            alert('Failed to reorder the video clips: ' + error.message);
                        }
                        projectDuration = getProjectDuration();
                        initTimeline();
                        seekToTime(Math.min(currentTime, projectDuration));
                    }
                }
            });
    }

    function initElementTimelineInteractions() {
        if (typeof interact !== 'function') {
            return;
        }

        interact('.timeline-item[data-type="element"]').unset();
        interact('.timeline-item[data-type="element"]')
            .draggable({
                inertia: false,
                listeners: {
                    move(event) {
                        const target = event.target;
                        const parent = target.parentElement;
                        const minLeft = TIMELINE_LABEL_WIDTH;
                        const width = parseFloat(target.style.width) || TIMELINE_ITEM_MIN_WIDTH;
                        const maxLeft = Math.max(minLeft, parent.clientWidth - width);
                        const left = parseFloat(target.style.left) || minLeft;
                        const next = Math.min(maxLeft, Math.max(minLeft, left + event.dx));
                        target.style.left = `${next}px`;
                    },
                    end: async (event) => {
                        const target = event.target;
                        const elementId = target.dataset.id;
                        const leftPx = parseFloat(target.style.left);
                        const widthPx = parseFloat(target.style.width);
                        await persistElementTimelineChange(elementId, leftPx, widthPx);
                    }
                }
            })
            .resizable({
                edges: { left: true, right: true, top: false, bottom: false },
                listeners: {
                    move(event) {
                        const target = event.target;
                        let width = parseFloat(target.style.width) || TIMELINE_ITEM_MIN_WIDTH;
                        let left = parseFloat(target.style.left) || TIMELINE_LABEL_WIDTH;
                        width += event.deltaRect.width;
                        left += event.deltaRect.left;
                        if (width < TIMELINE_ITEM_MIN_WIDTH) {
                            width = TIMELINE_ITEM_MIN_WIDTH;
                        }
                        if (left < TIMELINE_LABEL_WIDTH) {
                            width -= (TIMELINE_LABEL_WIDTH - left);
                            left = TIMELINE_LABEL_WIDTH;
                        }
                        target.style.width = `${Math.max(TIMELINE_ITEM_MIN_WIDTH, width)}px`;
                        target.style.left = `${left}px`;
                    },
                    end: async (event) => {
                        const target = event.target;
                        const elementId = target.dataset.id;
                        const leftPx = parseFloat(target.style.left);
                        const widthPx = parseFloat(target.style.width);
                        await persistElementTimelineChange(elementId, leftPx, widthPx);
                    }
                }
            });
    }

    function getProjectDuration() {
        let maxEndTime = 10;

        mediaList.forEach(media => {
            const mediaDuration = media.file_type === 'video'
                ? getMediaEditedDuration(media)
                : (media.duration || 10);
            if (mediaDuration && mediaDuration > maxEndTime) {
                maxEndTime = mediaDuration;
            }
        });

        elementsList.forEach(element => {
            if (element.end_time && element.end_time > maxEndTime) {
                maxEndTime = element.end_time;
            }
        });
        subtitleList.forEach(subtitle => {
            if (subtitle.end_time && subtitle.end_time > maxEndTime) {
                maxEndTime = subtitle.end_time;
            }
        });

        return Math.ceil(maxEndTime);
    }

    /**
* Media list display
     */
    function displayMediaList() {
        const container = document.getElementById('media-list');
        if (!container) return;
        container.innerHTML = '';

        if (mediaList.length === 0) {
            container.innerHTML = '<div class="editor-media-browser-empty text-center text-muted">No media. Please add files from import at the top of the material list. </div>';
            updateEditorHud();
            return;
        }

        mediaList.forEach(media => {
            const mediaItem = document.createElement('div');
            mediaItem.className = `editor-media-card ${media.id === selectedMediaId ? 'is-selected' : ''}`;
            mediaItem.dataset.id = String(media.id);

            let thumbnailContent;
            if (media.file_type === 'video') {
                thumbnailContent = `
                    <div class="editor-media-card-video-placeholder" aria-hidden="true">
                        <i class="fas fa-film"></i>
                    </div>
                `;
            } else {
                thumbnailContent = `<img src="${media.file_path}" alt="${escapeHtml(media.file_name)}">`;
            }

            const typeLabel = media.file_type === 'video' ? 'movie' : 'image';
            const durationLabel = media.file_type === 'video'
                ? `${formatTime(getMediaEditedDuration(media))}After editing`
                : 'Still image';
            const selectButtonClass = media.id === selectedMediaId ? 'btn-primary' : 'btn-outline-primary';

            mediaItem.innerHTML = `
                <div class="editor-media-card-visual" data-id="${media.id}">
                    ${thumbnailContent}
                    <div class="editor-media-card-badge">${typeLabel}</div>
                </div>
                <div class="editor-media-card-body">
                    <div class="editor-media-card-title">${escapeHtml(media.file_name)}</div>
                    <div class="editor-media-card-meta">
                        <span>${typeLabel}</span>
                        <span>${durationLabel}</span>
                    </div>
                    <div class="editor-media-card-actions">
                        <button type="button" class="btn btn-sm ${selectButtonClass} media-select" data-id="${media.id}">Open</button>
                        <button type="button" class="btn btn-sm btn-outline-danger media-delete" data-id="${media.id}">Delete</button>
                    </div>
                </div>
            `;

            container.appendChild(mediaItem);

            mediaItem.querySelector('.editor-media-card-visual').addEventListener('click', () => {
                selectMedia(media.id);
            });
            mediaItem.querySelector('.media-select').addEventListener('click', () => {
                selectMedia(media.id);
            });
            mediaItem.querySelector('.media-delete').addEventListener('click', (e) => {
                e.stopPropagation();
                confirmDeleteMedia(media.id, media.file_name);
            });
        });

        updateEditorHud();
    }

    /**
* element display
     */
    function displayElements() {
        const container = document.getElementById('elements-container');
        container.innerHTML = '';

        console.log('Element display start, quantity:', elementsList.length);

        elementsList.forEach(element => {
// Display only the elements corresponding to the selected media
// (TODO: Display based on time if multiple media is supported)

            const elementDiv = document.createElement('div');
            elementDiv.className = `element ${element.element_type}`;
            elementDiv.dataset.id = element.id;
            elementDiv.style.zIndex = element.z_index || 10;

// Set position and size (set default values ​​to avoid undefined)
            elementDiv.style.left = `${element.position_x !== undefined ? element.position_x : 10}%`;
            elementDiv.style.top = `${element.position_y !== undefined ? element.position_y : 10}%`;
            elementDiv.style.width = `${element.width || 100}px`;
            elementDiv.style.height = `${element.height || 100}px`;

            console.log(`Element render: id=${element.id}, type=${element.element_type}, x=${elementDiv.style.left}, y=${elementDiv.style.top}`);

// Set rotation
            if (element.rotation) {
                elementDiv.style.transform = `rotate(${element.rotation}deg)`;
            }

// Set styles according to element type
            switch (element.element_type) {
                case 'text':
                    elementDiv.textContent = element.content || 'Text';
                    elementDiv.style.color = element.color || '#000000';
                    elementDiv.style.backgroundColor = getElementBackgroundValue(element, '#ffffff');
                    elementDiv.style.fontSize = `${element.font_size || 16}px`;
                    elementDiv.style.fontFamily = element.font_family || 'sans-serif';
                    if ((element.background || '').includes('rgba(0,0,0')) {
                        elementDiv.classList.add('caption');
                    }
                    elementDiv.setAttribute('role', 'textbox');
                    elementDiv.tabIndex = 0;
                    break;

                case 'rectangle':
                    elementDiv.style.backgroundColor = getElementBackgroundValue(element, '#007bff');
                    elementDiv.style.borderWidth = element.border_width ? `${element.border_width}px` : '0';
                    elementDiv.style.borderColor = element.border_color || element.color || 'transparent';
                    break;

                case 'circle':
                    elementDiv.style.backgroundColor = getElementBackgroundValue(element, '#dc3545');
                    elementDiv.style.borderWidth = element.border_width ? `${element.border_width}px` : '0';
                    elementDiv.style.borderColor = element.border_color || element.color || 'transparent';
                    break;

                case 'arrow':
                    elementDiv.style.backgroundColor = element.color || '#dc3545';
                    elementDiv.style.height = `${element.height || 2}px`;
                    elementDiv.style.width = `${element.width || 100}px`;

// Since the pseudo-element for Arrow is defined in the style sheet, set the color.
                    const arrowColor = element.color || '#dc3545';
                    elementDiv.style.setProperty('--arrow-color', arrowColor);
                    break;

                case 'image':
                    if (element.content) {
                        const safeAlt = escapeHtml(element.content.split('/').pop());
                        elementDiv.innerHTML = `<img src="${escapeHtml(element.content)}" alt="${safeAlt}">`;
                    }
                    break;
            }

// Transparency settings
            if (element.opacity !== undefined && element.opacity !== null) {
                elementDiv.style.opacity = element.opacity;
            }

// Setting selection status
            if (element.id === selectedElementId) {
                elementDiv.classList.add('selected');
            }

            container.appendChild(elementDiv);

// click event
            elementDiv.addEventListener('click', (e) => {
                e.stopPropagation();
                selectElement(element.id);
            });
            if (element.element_type === 'text') {
                elementDiv.addEventListener('dblclick', (e) => {
                    e.stopPropagation();
                    startInlineTextEditing(element.id);
                });
                elementDiv.addEventListener('blur', () => {
                    if (String(editingElementId) === String(element.id)) {
                        void finishInlineTextEditing({ save: true });
                    }
                });
                elementDiv.addEventListener('keydown', (event) => {
                    if (String(editingElementId) !== String(element.id)) {
                        return;
                    }
                    if (event.key === 'Escape') {
                        event.preventDefault();
                        void finishInlineTextEditing({ save: false });
                        return;
                    }
                    if (event.key === 'Enter' && !event.shiftKey) {
                        event.preventDefault();
                        void finishInlineTextEditing({ save: true });
                    }
                });
                elementDiv.addEventListener('input', () => {
                    if (String(editingElementId) === String(element.id)) {
                        syncElementContentFieldValue(elementDiv.textContent || '');
                    }
                });
            }
        });

// Background click event (deselect)
        container.addEventListener('click', (e) => {
            if (e.target === container) {
                deselectElement();
            }
        });

// Reinitialize drag and drop
        initDragAndDrop();
    }

    /**
* Initialize drag and drop function
     */
    function initDragAndDrop() {
// Clear existing settings
        interact('.element').unset();

// Enabling dragging and transforming elements using interact.js
        interact('.element')
            .draggable({
                inertia: false, // Disable inertia for more precise positioning.
                ignoreFrom: '.is-editing, [contenteditable="true"]',
                modifiers: [
                    interact.modifiers.restrictRect({
                        restriction: 'parent',
                        endOnly: true
                    })
                ],
                autoScroll: true,
                listeners: {
                    start: function (event) {
// Style when dragging starts, etc.
                        event.target.classList.add('dragging');
                        console.log('Start dragging:', event.target.dataset.id);
                    },
                    move: dragMoveListener,
                    end: function (event) {
// Reset style at drag end
                        event.target.classList.remove('dragging');

                        const elementId = event.target.dataset.id;
                        const element = getElementById(elementId);
                        if (element) {
// Update location information
                            updateElementPosition(elementId, element);
                        }
                        console.log('drag end:', elementId);
                    }
                }
            })
            .resizable({
                ignoreFrom: '.is-editing, [contenteditable="true"]',
                edges: { left: true, right: true, bottom: true, top: true },
                listeners: {
                    start: function (event) {
                        event.target.classList.add('resizing');
                        console.log('Start resizing:', event.target.dataset.id);
                    },
                    move: resizeMoveListener,
                    end: function (event) {
                        event.target.classList.remove('resizing');

                        const elementId = event.target.dataset.id;
                        const element = getElementById(elementId);
                        if (element) {
// Update size information
                            updateElementSize(elementId, element);
                        }
                        console.log('Resize end:', elementId);
                    }
                },
                modifiers: [
                    interact.modifiers.restrictEdges({
                        outer: 'parent'
                    }),
                    interact.modifiers.restrictSize({
                        min: { width: 20, height: 20 }
                    })
                ]
            });

        console.log('Drag and drop function initialization completed');
    }

    /**
* drag move event listener
     */
    function dragMoveListener(event) {
        const target = event.target;

// Calculate position relative to parent element
        const parent = target.parentElement;
        const parentRect = parent.getBoundingClientRect();

// Current position (percentage)
        const x = parseFloat(target.style.left) || 0;
        const y = parseFloat(target.style.top) || 0;

// Movement amount (converted from pixels to percentage)
        const deltaX = (event.dx / parentRect.width) * 100;
        const deltaY = (event.dy / parentRect.height) * 100;

// New position (percentage)
        const newX = x + deltaX;
        const newY = y + deltaY;

// update style
        target.style.left = `${newX}%`;
        target.style.top = `${newY}%`;

// debug log
        console.log(`Position updated: x=${newX}%, y=${newY}%, dx=${deltaX}%, dy=${deltaY}%`);
    }


    /**
* Resize move event listener
     */
    function resizeMoveListener(event) {
        const target = event.target;

// Current size and position
        let x = parseFloat(target.style.left) || 0;
        let y = parseFloat(target.style.top) || 0;
        let width = parseFloat(target.style.width) || 100;
        let height = parseFloat(target.style.height) || 100;

// parent element size
        const parent = target.parentElement;
        const parentRect = parent.getBoundingClientRect();

// Calculate change amount in pixels
        const deltaX = event.deltaRect.left;
        const deltaY = event.deltaRect.top;
        const deltaWidth = event.deltaRect.width;
        const deltaHeight = event.deltaRect.height;

// Convert position change amount to percentage
        const deltaXPercent = deltaX / parentRect.width * 100;
        const deltaYPercent = deltaY / parentRect.height * 100;

// Set new position and size
        target.style.width = `${width + deltaWidth}px`;
        target.style.height = `${height + deltaHeight}px`;
        target.style.left = `${x + deltaXPercent}%`;
        target.style.top = `${y + deltaYPercent}%`;
    }

    /**
* Select media
     */
    function selectMedia(mediaId) {
        closeTimelineContextMenu();
        stopPlaybackTimer();
        const videoElement = document.getElementById('preview-video');
        if (videoElement && typeof videoElement.pause === 'function') {
            videoElement.pause();
        }
        currentTime = 0;
        isPlaying = false;

        selectedMediaId = mediaId;

// Update the selected status of the media list
        const thumbnails = document.querySelectorAll('.media-thumbnail');
        thumbnails.forEach(thumbnail => {
            if (thumbnail.dataset.id == mediaId) {
                thumbnail.classList.add('selected');
            } else {
                thumbnail.classList.remove('selected');
            }
        });
        const mediaCards = document.querySelectorAll('.editor-media-card');
        mediaCards.forEach(card => {
            card.classList.toggle('is-selected', card.dataset.id == mediaId);
        });
        const mediaSelectButtons = document.querySelectorAll('.media-select');
        mediaSelectButtons.forEach(button => {
            const isSelected = button.dataset.id == mediaId;
            button.classList.toggle('btn-primary', isSelected);
            button.classList.toggle('btn-outline-primary', !isSelected);
        });

// Update timeline selection Status
        const timelineItems = document.querySelectorAll('.timeline-item');
        timelineItems.forEach(item => {
            if (item.dataset.type === 'media' && item.dataset.id == mediaId) {
                item.classList.add('selected');
            } else if (item.dataset.type === 'media') {
                item.classList.remove('selected');
            }
        });

// display selected media
        const media = getMediaById(mediaId);
        if (media) {
            loadMediaIntoPreview(media);
        }
        projectDuration = getProjectDuration();
        editMarkIn = null;
        editMarkOut = null;
        updateEditRangeLabels();
        updateElementsVisibility();
        scheduleWaveformLoadForSelectedMedia();
        initTimeline();
        seekToTime(0);
        updateEditorHud();
    }

    function setupAudioEditor() {
        const video = document.getElementById('preview-video');
        if (!video) return;

        if (!audioCtx) {
            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (!AudioContextClass) return;
            audioCtx = new AudioContextClass();
            audioSource = audioCtx.createMediaElementSource(video);
            audioGainNode = audioCtx.createGain();
            audioHighpass = audioCtx.createBiquadFilter();
            audioHighpass.type = 'highpass';
            audioHighpass.frequency.value = 120;
            audioLowpass = audioCtx.createBiquadFilter();
            audioLowpass.type = 'lowpass';
            audioLowpass.frequency.value = 6000;
        }

        connectAudioNodes();
        scheduleWaveformLoadForSelectedMedia();
        renderAudioEnvelopeList();
    }

    function connectAudioNodes() {
        if (!audioCtx || audioNodesConnected) return;
        try {
            audioSource.connect(audioGainNode);
            audioGainNode.connect(audioCtx.destination);
            audioNodesConnected = true;
        } catch (error) {
            console.warn('audio nodes connect error', error);
        }
    }

    function reconnectForNoiseReduction(enabled) {
        if (!audioCtx || !audioNodesConnected) return;
        try {
            audioSource.disconnect();
            audioGainNode.disconnect();
            audioHighpass.disconnect();
            audioLowpass.disconnect();
        } catch (_) {}

        if (enabled) {
            audioSource.connect(audioHighpass);
            audioHighpass.connect(audioLowpass);
            audioLowpass.connect(audioGainNode);
            audioGainNode.connect(audioCtx.destination);
        } else {
            audioSource.connect(audioGainNode);
            audioGainNode.connect(audioCtx.destination);
        }
    }

    function renderWaveformPlaceholder(message) {
        const canvas = document.getElementById('audio-waveform');
        if (!canvas) return;
        const ctx = canvas.getContext('2d');
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        ctx.fillStyle = '#111';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.fillStyle = '#8f9aa6';
        ctx.font = '14px sans-serif';
        ctx.fillText(message, 16, 28);
    }

    function buildWaveformPeaks(audioBuffer, sampleCount = 240) {
        const data = audioBuffer.getChannelData(0);
        const peaks = new Float32Array(sampleCount);
        const step = Math.max(1, Math.floor(data.length / sampleCount));
        for (let i = 0; i < sampleCount; i += 1) {
            const start = i * step;
            const end = Math.min(data.length, start + step);
            let max = 0;
            for (let j = start; j < end; j += 1) {
                const value = Math.abs(data[j] || 0);
                if (value > max) {
                    max = value;
                }
            }
            peaks[i] = max;
        }
        return peaks;
    }

    function scheduleWaveformLoadForSelectedMedia(options = {}) {
        const media = getMediaById(selectedMediaId);
        if (!media || media.file_type !== 'video' || !audioCtx) {
            renderWaveformPlaceholder('Select a video to display the waveform');
            return;
        }

        if (waveformLoadTimer) {
            clearTimeout(waveformLoadTimer);
            waveformLoadTimer = null;
        }

        const cacheKey = getWaveformCacheKey(media);
        if (cacheKey && waveformCache.has(cacheKey)) {
            drawWaveformFromPeaks(waveformCache.get(cacheKey));
            return;
        }

        if (shouldDeferVideoPlayback(media)) {
            renderWaveformPlaceholder('Because it is a long video, waveforms are loaded only when necessary.');
            return;
        }

        if (options.force !== true && !shouldAutoloadWaveformForMedia(media)) {
            renderWaveformPlaceholder('Large video waveforms omit automatic generation');
            return;
        }

        renderWaveformPlaceholder('Loading waveform...');
        waveformLoadTimer = setTimeout(() => {
            waveformLoadTimer = null;
            void loadAudioWaveformForSelectedMedia();
        }, WAVEFORM_IDLE_DELAY_MS);
    }

    async function loadAudioWaveformForSelectedMedia() {
        const media = getMediaById(selectedMediaId);
        if (!media || media.file_type !== 'video' || !audioCtx) {
            renderWaveformPlaceholder('Select a video to display the waveform');
            return;
        }

        const cacheKey = getWaveformCacheKey(media);
        if (cacheKey && waveformCache.has(cacheKey)) {
            drawWaveformFromPeaks(waveformCache.get(cacheKey));
            return;
        }

        const requestToken = ++waveformRequestToken;
        renderWaveformPlaceholder('Loading waveform...');
        try {
            const response = await fetch(getMediaPlaybackPath(media), { cache: 'force-cache' });
            const arr = await response.arrayBuffer();
            if (requestToken !== waveformRequestToken || String(selectedMediaId) !== String(media.id)) {
                return;
            }
            const audioBuffer = await audioCtx.decodeAudioData(arr.slice(0));
            const peaks = buildWaveformPeaks(audioBuffer);
            if (cacheKey) {
                waveformCache.set(cacheKey, peaks);
            }
            if (requestToken !== waveformRequestToken || String(selectedMediaId) !== String(media.id)) {
                return;
            }
            drawWaveformFromPeaks(peaks);
        } catch (error) {
            renderWaveformPlaceholder('Failed to read waveform');
        }
    }

    function drawWaveformFromPeaks(peaks) {
        const canvas = document.getElementById('audio-waveform');
        if (!canvas || !peaks) return;
        const ctx = canvas.getContext('2d');
        const width = canvas.width;
        const height = canvas.height;
        ctx.clearRect(0, 0, width, height);
        ctx.fillStyle = '#101418';
        ctx.fillRect(0, 0, width, height);

        ctx.strokeStyle = '#44d2ff';
        ctx.lineWidth = 1;
        const centerY = height / 2;
        for (let i = 0; i < peaks.length; i += 1) {
            const value = Math.max(0.02, Math.min(1, Number(peaks[i] || 0)));
            const x = (i / Math.max(1, peaks.length - 1)) * width;
            const barHeight = value * (height * 0.45);
            ctx.beginPath();
            ctx.moveTo(x, centerY - barHeight);
            ctx.lineTo(x, centerY + barHeight);
            ctx.stroke();
        }
    }

    function getEnvelopeGainAt(time) {
        if (!audioEnvelopePoints.length) return 1;
        const sorted = audioEnvelopePoints.slice().sort((a, b) => a.time - b.time);
        if (time <= sorted[0].time) return sorted[0].gain;
        if (time >= sorted[sorted.length - 1].time) return sorted[sorted.length - 1].gain;
        for (let i = 0; i < sorted.length - 1; i++) {
            const a = sorted[i];
            const b = sorted[i + 1];
            if (time >= a.time && time <= b.time) {
                const t = (time - a.time) / Math.max(0.0001, (b.time - a.time));
                return a.gain + (b.gain - a.gain) * t;
            }
        }
        return 1;
    }

    function applyAudioGainAtCurrentTime() {
        if (!audioGainNode) return;
        const master = parseFloat(document.getElementById('audio-master-gain')?.value || '1');
        const envelopeGain = getEnvelopeGainAt(currentTime);
        audioGainNode.gain.value = Math.max(0, Math.min(2, master * envelopeGain));
    }

    function renderAudioEnvelopeList() {
        const container = document.getElementById('audio-envelope-list');
        if (!container) return;
        container.innerHTML = '';
        if (!audioEnvelopePoints.length) {
            container.innerHTML = '<div class="text-muted">There is no volume point. </div>';
            return;
        }
        audioEnvelopePoints
            .slice()
            .sort((a, b) => a.time - b.time)
            .forEach((point, index) => {
                const item = document.createElement('div');
                item.className = 'list-group-item d-flex justify-content-between align-items-center';
                item.innerHTML = `<span>${formatTime(point.time)} / gain ${point.gain.toFixed(2)}</span>
                    <button class="btn btn-sm btn-outline-danger" data-index="${index}">Delete</button>`;
                item.querySelector('button').addEventListener('click', () => {
                    audioEnvelopePoints.splice(index, 1);
                    renderAudioEnvelopeList();
                    applyAudioGainAtCurrentTime();
                });
                container.appendChild(item);
            });
    }

    /**
* Select element
     */
    function selectElement(elementId) {
        if (editingElementId && String(editingElementId) !== String(elementId)) {
            void finishInlineTextEditing({ save: true });
        }
        selectedElementId = elementId;

// Update element display selection Status
        const elementDivs = document.querySelectorAll('.element');
        elementDivs.forEach(div => {
            if (div.dataset.id == elementId) {
                div.classList.add('selected');
            } else {
                div.classList.remove('selected');
            }
        });

// Update timeline selection Status
        const timelineItems = document.querySelectorAll('.timeline-item');
        timelineItems.forEach(item => {
            if (item.dataset.type === 'element' && item.dataset.id == elementId) {
                item.classList.add('selected');
            } else if (item.dataset.type === 'element') {
                item.classList.remove('selected');
            }
        });

// Enable Delete button
        document.getElementById('btn-delete-element').disabled = false;

// display properties panel
        showElementProperties(elementId);
    }

    /**
* Deselect elements
     */
    function deselectElement() {
        if (editingElementId) {
            void finishInlineTextEditing({ save: true });
        }
        selectedElementId = null;

// Update element display selection Status
        const elementDivs = document.querySelectorAll('.element');
        elementDivs.forEach(div => {
            div.classList.remove('selected');
        });

// Update timeline selection Status
        const timelineItems = document.querySelectorAll('.timeline-item');
        timelineItems.forEach(item => {
            if (item.dataset.type === 'element') {
                item.classList.remove('selected');
            }
        });

// Disable Delete button
        document.getElementById('btn-delete-element').disabled = true;

// Non-display properties panel
        document.getElementById('element-properties').style.display = 'none';
    }

    /**
*display Element properties
     */
    function showElementProperties(elementId) {
        const element = getElementById(elementId);
        if (!element) return;

        const propertiesPanel = document.getElementById('element-properties');
        propertiesPanel.style.display = 'block';

// Set values ​​on form
        document.getElementById('element-content').value = element.content || '';
        document.getElementById('element-color').value = getElementVisibleColorValue(element);
        syncElementBackgroundControls(getElementBackgroundValue(element, '#ffffff'));
        document.getElementById('element-font-size').value = element.font_size || 16;
        document.getElementById('element-width').value = element.width || 100;
        document.getElementById('element-height').value = element.height || 100;
        document.getElementById('element-start-time').value = element.start_time || 0;
        document.getElementById('element-end-time').value = element.end_time || 10;
        document.getElementById('element-opacity').value = element.opacity !== undefined ? element.opacity : 1;
        document.getElementById('element-z-index').value = element.z_index || 10;

// Switch field display/non-display depending on element type
        const contentField = document.getElementById('element-content').parentNode;
        const colorField = document.getElementById('element-color').parentNode;
        const backgroundField = document.getElementById('element-background').parentNode;
        const fontSizeField = document.getElementById('element-font-size').parentNode;

// display all by default
        contentField.style.display = 'block';
        colorField.style.display = 'block';
        backgroundField.style.display = 'block';
        fontSizeField.style.display = 'block';

// Make non-display by element type
        switch (element.element_type) {
            case 'text':
// All display
                break;

            case 'rectangle':
            case 'circle':
// Text and font size are non-display
                contentField.style.display = 'none';
                fontSizeField.style.display = 'none';
                break;

            case 'arrow':
// Text, background, and font size are non-display
                contentField.style.display = 'none';
                backgroundField.style.display = 'none';
                fontSizeField.style.display = 'none';
                break;
        }
    }
    /**
* Update Element properties
     */
    async function updateElementProperties() {
        if (!selectedElementId) return;

        const element = getElementById(selectedElementId);
        if (!element) return;

// Get value from form
        const formData = buildElementFormData(element);

        try {
// Update elements via API
            await API.call(`elements/${selectedElementId}`, 'PUT', formData);

// Local data also updated
            Object.assign(element, formData);

// update display
            displayElements();
            initTimeline();
            selectElement(selectedElementId);
            recordHistorySnapshot();
        } catch (error) {
            console.error('Element updateError:', error);
            alert('Failed to update the element: ' + error.message);
        }
    }

    /**
* Update element position information
     */
    async function updateElementPosition(elementId, element) {
        const elementDiv = document.querySelector(`.element[data-id="${elementId}"]`);
        if (!elementDiv) return;

// Get current position (percentage)
        const positionX = parseFloat(elementDiv.style.left);
        const positionY = parseFloat(elementDiv.style.top);

        console.log(`Saved position: id=${elementId}, x=${positionX}%, y=${positionY}%`);

        try {
// Update elements via API
            await API.call(`elements/${elementId}`, 'PUT', {
                position_x: positionX,
                position_y: positionY
            });

// Local data also updated
            element.position_x = positionX;
            element.position_y = positionY;

            console.log(`Position update succeeded: id=${elementId}`);
            recordHistorySnapshot();
        } catch (error) {
            console.error('Element position updateError:', error);

// Return to original position in case of error
            elementDiv.style.left = `${element.position_x}%`;
            elementDiv.style.top = `${element.position_y}%`;

            alert('Failed to update the element position: ' + error.message);
        }
    }

    /**
* Update element size information
     */
    async function updateElementSize(elementId, element) {
        const elementDiv = document.querySelector(`.element[data-id="${elementId}"]`);
        if (!elementDiv) return;

// Get current size (pixels)
        const width = parseInt(elementDiv.style.width);
        const height = parseInt(elementDiv.style.height);

        try {
// Update elements via API
            await API.call(`elements/${elementId}`, 'PUT', {
                width: width,
                height: height
            });

// Local data also updated
            element.width = width;
            element.height = height;

// Also update the property panel (if selected)
            if (selectedElementId === elementId) {
                document.getElementById('element-width').value = width;
                document.getElementById('element-height').value = height;
            }
            recordHistorySnapshot();
        } catch (error) {
            console.error('Element size updateError:', error);

// In case of error, return to original size
            elementDiv.style.width = `${element.width}px`;
            elementDiv.style.height = `${element.height}px`;
        }
    }

    async function persistElementTimelineChange(elementId, leftPx, widthPx) {
        const element = getElementById(elementId);
        if (!element) {
            initTimeline();
            return;
        }

        const nextTiming = getElementTimingFromTimelinePixels(leftPx, widthPx);
        if (roundTimelineValue(element.start_time || 0) === nextTiming.start_time
            && roundTimelineValue(element.end_time || 10) === nextTiming.end_time) {
            initTimeline();
            return;
        }

        try {
            const updated = await API.call(`elements/${elementId}`, 'PUT', nextTiming);
            element.start_time = updated.start_time ?? nextTiming.start_time;
            element.end_time = updated.end_time ?? nextTiming.end_time;
            if (selectedElementId == elementId) {
                document.getElementById('element-start-time').value = element.start_time;
                document.getElementById('element-end-time').value = element.end_time;
            }
            recordHistorySnapshot();
            initTimeline();
            selectElement(elementId);
        } catch (error) {
            console.error('Element timeline updateError:', error);
            initTimeline();
            alert('Failed to update the element timing: ' + error.message);
        }
    }

    function getSelectedElementDom() {
        if (!selectedElementId) {
            return null;
        }
        return document.querySelector(`.element[data-id="${selectedElementId}"]`);
    }

    function syncElementContentFieldValue(value) {
        const input = document.getElementById('element-content');
        if (input) {
            input.value = value;
        }
    }

    async function startInlineTextEditing(elementId) {
        const element = getElementById(elementId);
        if (!element || element.element_type !== 'text') {
            return;
        }
        if (editingElementId && String(editingElementId) !== String(elementId)) {
            await finishInlineTextEditing({ save: true });
        }

        selectElement(elementId);
        const elementDiv = document.querySelector(`.element[data-id="${elementId}"]`);
        if (!elementDiv) {
            return;
        }
        editingElementId = elementId;
        elementDiv.classList.add('is-editing');
        elementDiv.setAttribute('contenteditable', 'plaintext-only');
        elementDiv.focus();
        document.execCommand?.('selectAll', false, null);
        syncElementContentFieldValue(elementDiv.textContent || '');
    }

    async function finishInlineTextEditing({ save = true } = {}) {
        if (!editingElementId || isSavingInlineElementEdit) {
            return;
        }
        const elementId = editingElementId;
        const element = getElementById(elementId);
        const elementDiv = document.querySelector(`.element[data-id="${elementId}"]`);
        editingElementId = null;
        if (!element || !elementDiv) {
            return;
        }

        const previousContent = String(element.content || '');
        const nextContent = String(elementDiv.textContent || '').replace(/\u00a0/g, ' ').trimEnd();
        elementDiv.classList.remove('is-editing');
        elementDiv.removeAttribute('contenteditable');
        syncElementContentFieldValue(save ? nextContent : previousContent);

        if (!save || nextContent === previousContent) {
            elementDiv.textContent = save ? nextContent : previousContent;
            return;
        }

        try {
            isSavingInlineElementEdit = true;
            const updated = await API.call(`elements/${elementId}`, 'PUT', { content: nextContent });
            element.content = updated.content ?? nextContent;
            elementDiv.textContent = element.content;
            initTimeline();
            selectElement(elementId);
            recordHistorySnapshot();
        } catch (error) {
            console.error('Direct EditSave of Text element failed:', error);
            elementDiv.textContent = previousContent;
            syncElementContentFieldValue(previousContent);
            alert('Failed to update the text: ' + error.message);
        } finally {
            isSavingInlineElementEdit = false;
        }
    }

    /**
* Added new Text element
     */
    async function addTextElement() {
        if (!selectedMediaId) {
            alert('Select media first.');
            return;
        }

        const data = {
            project_id: Projects.getCurrentProjectId(),
            element_type: 'text',
            content: 'Enter text',
            position_x: 40, // Default X position (percentage).
            position_y: 40, // Default Y position (percentage).
            width: 220,
            height: 56,
            color: '#000000',
            background: 'transparent',
            font_size: 28,
            start_time: roundTimelineValue(Math.max(0, currentTime)),
            end_time: roundTimelineValue(Math.max(currentTime + 3, Math.min(projectDuration, currentTime + 5)))
        };

        try {
            const response = await API.call('elements', 'POST', data);

// Add to element list
            data.id = response.id;
            elementsList.push(data);

// update display
            displayElements();
            initTimeline();
            recordHistorySnapshot();

// Select new element
            selectElement(data.id);
            await startInlineTextEditing(data.id);
        } catch (error) {
            console.error('Element creation Error:', error);
            alert('Failed to create the element: ' + error.message);
        }
    }

    /**
* Add new rectangle element
     */
    async function addRectangleElement() {
        if (!selectedMediaId) {
            alert('Select media first.');
            return;
        }

        const data = {
            project_id: Projects.getCurrentProjectId(),
            element_type: 'rectangle',
            position_x: 30,
            position_y: 30,
            width: 100,
            height: 60,
            background: 'transparent',
            border_width: 4,
            border_color: '#0d6efd',
            start_time: roundTimelineValue(Math.max(0, currentTime)),
            end_time: roundTimelineValue(Math.max(currentTime + 2, Math.min(projectDuration, currentTime + 4)))
        };

        try {
            const response = await API.call('elements', 'POST', data);

// Add to element list
            data.id = response.id;
            elementsList.push(data);

// update display
            displayElements();
            initTimeline();
            recordHistorySnapshot();

// Select new element
            selectElement(data.id);
        } catch (error) {
            console.error('Element creation Error:', error);
            alert('Failed to create the element: ' + error.message);
        }
    }

    /**
* Added new Circle element
     */
    async function addCircleElement() {
        if (!selectedMediaId) {
            alert('Select media first.');
            return;
        }

        const data = {
            project_id: Projects.getCurrentProjectId(),
            element_type: 'circle',
            position_x: 40,
            position_y: 40,
            width: 50,
            height: 50,
            background: 'transparent',
            border_width: 4,
            border_color: '#dc3545',
            start_time: roundTimelineValue(Math.max(0, currentTime)),
            end_time: roundTimelineValue(Math.max(currentTime + 2, Math.min(projectDuration, currentTime + 4)))
        };

        try {
            const response = await API.call('elements', 'POST', data);

// Add to element list
            data.id = response.id;
            elementsList.push(data);

// update display
            displayElements();
            initTimeline();
            recordHistorySnapshot();

// Select new element
            selectElement(data.id);
        } catch (error) {
            console.error('Element creation Error:', error);
            alert('Failed to create the element: ' + error.message);
        }
    }

    /**
* Added new Arrow element
     */
    async function addArrowElement() {
        if (!selectedMediaId) {
            alert('Select media first.');
            return;
        }

        const data = {
            project_id: Projects.getCurrentProjectId(),
            element_type: 'arrow',
            position_x: 25,
            position_y: 50,
            width: 100,
            height: 2,
            color: '#dc3545',
            start_time: roundTimelineValue(Math.max(0, currentTime)),
            end_time: roundTimelineValue(Math.max(currentTime + 2, Math.min(projectDuration, currentTime + 4)))
        };

        try {
            const response = await API.call('elements', 'POST', data);

// Add to element list
            data.id = response.id;
            elementsList.push(data);

// update display
            displayElements();
            initTimeline();
            recordHistorySnapshot();

// Select new element
            selectElement(data.id);
        } catch (error) {
            console.error('Element creation Error:', error);
            alert('Failed to create the element: ' + error.message);
        }
    }

    /**
* Added explanatory Caption
     */
    async function addCaptionElement() {
        if (!selectedMediaId) {
            alert('Select media first.');
            return;
        }

        const data = {
            project_id: Projects.getCurrentProjectId(),
            element_type: 'text',
            content: 'Enter description caption here',
            position_x: 8,
            position_y: 78,
            width: 520,
            height: 48,
            color: '#ffffff',
            background: 'rgba(0,0,0,0.75)',
            font_size: 24,
            opacity: 1,
            z_index: 50,
            start_time: Math.max(0, currentTime),
            end_time: Math.min(projectDuration, currentTime + 4)
        };

        try {
            const response = await API.call('elements', 'POST', data);
            data.id = response.id;
            elementsList.push(data);
            displayElements();
            initTimeline();
            selectElement(data.id);
            await startInlineTextEditing(data.id);
        } catch (error) {
            console.error('Caption creation Error:', error);
            alert('Failed to create the caption: ' + error.message);
        }
    }

    /**
* Added image overlay
     */
    async function addImageOverlayElement() {
        const imageMedia = mediaList.filter(media => media.file_type === 'image');
        if (imageMedia.length === 0) {
            alert('Upload a still image first.');
            return;
        }

        const choices = imageMedia.map((media, index) => `${index + 1}: ${media.file_name}`).join('\n');
        const answer = prompt(`Enter the number of the still image to insert\n${choices}`, '1');
        if (answer === null) return;

        const selectedIndex = parseInt(answer, 10) - 1;
        if (Number.isNaN(selectedIndex) || selectedIndex < 0 || selectedIndex >= imageMedia.length) {
            alert('Enter a valid number.');
            return;
        }

        const picked = imageMedia[selectedIndex];
        const data = {
            project_id: Projects.getCurrentProjectId(),
            element_type: 'image',
            content: picked.file_path,
            position_x: 18,
            position_y: 18,
            width: 320,
            height: 180,
            opacity: 1,
            z_index: 30,
            start_time: Math.max(0, currentTime),
            end_time: Math.min(projectDuration, currentTime + 5)
        };

        try {
            const response = await API.call('elements', 'POST', data);
            data.id = response.id;
            elementsList.push(data);
            displayElements();
            initTimeline();
            selectElement(data.id);
        } catch (error) {
            console.error('Image overlay creation error:', error);
            alert('Failed to create the still-image overlay: ' + error.message);
        }
    }

    async function deleteElement() {
        if (!selectedElementId) return;

        if (!confirm('Delete this element?')) {
            return;
        }

        try {
            await API.call(`elements/${selectedElementId}`, 'DELETE');

            const index = elementsList.findIndex((el) => el.id == selectedElementId);
            if (index !== -1) {
                elementsList.splice(index, 1);
            }

            deselectElement();
            displayElements();
            initTimeline();
            recordHistorySnapshot();

            alert('The element was deleted.');
        } catch (error) {
            console.error('Element delete error:', error);
            alert('Failed to delete the element: ' + error.message);
        }
    }

    async function duplicateSelectedElement() {
        if (!selectedElementId) {
            alert('Select an element to duplicate.');
            return;
        }
        const source = getElementById(selectedElementId);
        if (!source) return;

        const payload = {
            project_id: Projects.getCurrentProjectId(),
            element_type: source.element_type,
            content: source.content || '',
            position_x: (parseFloat(source.position_x || 0) + 2),
            position_y: (parseFloat(source.position_y || 0) + 2),
            width: source.width || 100,
            height: source.height || 50,
            rotation: source.rotation || 0,
            color: source.color || null,
            background: source.background || null,
            font_size: source.font_size || null,
            font_family: source.font_family || null,
            border_width: source.border_width || null,
            border_color: source.border_color || null,
            opacity: source.opacity !== undefined ? source.opacity : 1,
            start_time: source.start_time || 0,
            end_time: source.end_time || 10,
            z_index: (source.z_index || 10) + 1
        };

        const response = await API.call('elements', 'POST', payload);
        payload.id = response.id;
        elementsList.push(payload);
        displayElements();
        initTimeline();
        selectElement(payload.id);
        recordHistorySnapshot();
    }

    async function adjustLayer(delta) {
        if (!selectedElementId) {
            alert('Select an element to change its layer order.');
            return;
        }
        const element = getElementById(selectedElementId);
        if (!element) return;
        const next = Math.max(0, parseInt(element.z_index || 10, 10) + delta);
        await API.call(`elements/${selectedElementId}`, 'PUT', { z_index: next });
        element.z_index = next;
        displayElements();
        initTimeline();
        selectElement(selectedElementId);
        recordHistorySnapshot();
    }

    function confirmDeleteMedia(mediaId, fileName) {
        const warnings = [];
        if (selectedMediaId == mediaId) {
            warnings.push('This media is currently displayed.');
        }
        if (mediaList.length <= 1) {
            warnings.push('Deleting this media will leave the manual without any media.');
        }

        const warningText = warnings.length ? `\n${warnings.join('\n')}` : '';
        if (!confirm(`Delete media "${fileName}"?${warningText}\nThe deleted file will be moved to the archive area. Continue?`)) {
            return;
        }

        deleteMedia(mediaId);
    }

    async function deleteMedia(mediaId) {
        try {
            const response = await API.call(`media/${mediaId}`, 'DELETE');

            const index = mediaList.findIndex((media) => media.id == mediaId);
            if (index !== -1) {
                mediaList.splice(index, 1);
            }

            displayMediaList();
            initTimeline();

            if (selectedMediaId == mediaId) {
                selectedMediaId = null;

                if (mediaList.length > 0) {
                    selectMedia(mediaList[0].id);
                } else {
                    document.getElementById('video-container').style.display = 'none';
                    document.getElementById('image-container').style.display = 'none';
                    document.getElementById('preview-video').src = '';
                    document.getElementById('preview-image').src = '';
                    updateEditorHud();
                }
            } else {
                updateEditorHud();
            }

            alert(response?.message || 'The media item was deleted.');
        } catch (error) {
            console.error('Media delete error:', error);
            alert('Failed to delete the media item: ' + error.message);
        }
    }

    async function uploadMedia(file) {
        const projectId = Projects.getCurrentProjectId();
        if (!projectId) {
            alert('The manual could not be found.');
            return;
        }

        const progressBar = document.querySelector('#upload-progress .progress-bar');
        const fileInput = document.getElementById('media-file');
        const submitButton = document.querySelector('#media-upload-form button[type="submit"]');
        document.getElementById('upload-progress').style.display = 'block';
        progressBar.style.width = '0%';
        progressBar.textContent = '0%';
        if (fileInput) fileInput.disabled = true;
        if (submitButton) submitButton.disabled = true;

        try {
            const useChunkedUpload = typeof API.uploadChunkedFile === 'function'
                && (String(file.type || '').startsWith('video/') || file.size > 8 * 1024 * 1024);

            if (useChunkedUpload) {
                progressBar.textContent = 'Resumable 0%';
            }

            const response = useChunkedUpload
                ? await API.uploadChunkedFile('media', file, { project_id: projectId }, (percent) => {
                    progressBar.style.width = `${percent}%`;
                    progressBar.textContent = useChunkedUpload ? `Resumable ${percent}%` : `${percent}%`;
                })
                : await API.uploadFile('media', (() => {
                    const formData = new FormData();
                    formData.append('file', file);
                    formData.append('project_id', projectId);
                    return formData;
                })(), (percent) => {
                    progressBar.style.width = `${percent}%`;
                    progressBar.textContent = `${percent}%`;
                });

            const newMedia = {
                id: response.id,
                project_id: projectId,
                file_name: response.file_name,
                file_type: response.file_type,
                file_path: response.file_path,
                duration: response.duration,
                source_duration: response.source_duration,
                edited_duration: response.edited_duration,
                edit_plan_json: response.edit_plan_json
            };
            normalizeMediaEditPlan(newMedia);

            mediaList.push(newMedia);
            displayMediaList();
            initTimeline();
            selectMedia(newMedia.id);
            document.getElementById('media-upload-form').reset();

            alert('The media file was uploaded.');
        } catch (error) {
            console.error('Upload error:', error);
            alert('Failed to upload: ' + error.message);
        } finally {
            document.getElementById('upload-progress').style.display = 'none';
            progressBar.style.width = '0%';
            progressBar.textContent = '';
            if (fileInput) fileInput.disabled = false;
            if (submitButton) submitButton.disabled = false;
        }
    }

    function playPreview() {
        if (!selectedMediaId) return;

        const media = getMediaById(selectedMediaId);
        if (!media) return;

        if (media.file_type === 'video') {
            const video = document.getElementById('preview-video');
            if (!String(video?.src || '').trim()) {
                loadMediaIntoPreview(media);
                setPreviewRuntimeMessage('Loading the video now. You can play it shortly.');
                return;
            }
            stopPlaybackTimer();
            playbackStartedAt = Date.now();
            const syncPlayback = () => {
                const selected = getSelectedVideoMedia();
                if (!selected || !isPlaying) {
                    return;
                }
                const mapping = getPlaybackMappingAtEditedTime(selected, currentTime);
                if (!mapping) {
                    pausePreview();
                    return;
                }

                if (mapping.freeze) {
                    if (!video.paused) {
                        video.pause();
                    }
                    video.playbackRate = 1;
                    if (Math.abs((video.currentTime || 0) - mapping.sourceTime) > 0.04) {
                        video.currentTime = mapping.sourceTime;
                    }
                    currentTime = Math.min(getMediaEditedDuration(selected), currentTime + 0.05);
                } else {
                    video.playbackRate = mapping.playbackRate;
                    if (Math.abs((video.currentTime || 0) - mapping.sourceTime) > 0.25) {
                        video.currentTime = mapping.sourceTime;
                    }
                    if (video.paused) {
                        video.play().catch(() => {});
                    }
                    const segment = mapping.segment;
                    const sourceNow = Math.min(segment.source_end, Math.max(segment.source_start, video.currentTime || mapping.sourceTime));
                    currentTime = segment.timeline_start + ((sourceNow - segment.source_start) / segment.playback_rate);
                    if (sourceNow >= segment.source_end - 0.04) {
                        currentTime = Math.min(getMediaEditedDuration(selected), segment.timeline_end + 0.001);
                    }
                }

                if (currentTime >= getMediaEditedDuration(selected) - 0.001) {
                    pausePreview();
                    currentTime = getMediaEditedDuration(selected);
                }
                updateElementsVisibility();
            };
            seekToTime(currentTime);
            isPlaying = true;
            syncPlayback();
            playbackTimer = setInterval(syncPlayback, 50);
        } else if (media.file_type === 'image') {
            startPlaybackTimer();
        }
    }

    function pausePreview() {
        if (!selectedMediaId) return;

        const media = getMediaById(selectedMediaId);
        if (!media) return;

        if (media.file_type === 'video') {
            const video = document.getElementById('preview-video');
            video.pause();
            video.playbackRate = 1;
        } else if (media.file_type === 'image') {
            stopPlaybackTimer();
        }

        stopPlaybackTimer();
        isPlaying = false;
        updateSeekBarUi();
    }

    function stopPreview() {
        if (!selectedMediaId) return;

        const media = getMediaById(selectedMediaId);
        if (!media) return;

        if (media.file_type === 'video') {
            const video = document.getElementById('preview-video');
            video.pause();
            video.currentTime = 0;
            video.playbackRate = 1;
            currentTime = 0;
        } else if (media.file_type === 'image') {
            stopPlaybackTimer();
            currentTime = 0;
        }

        stopPlaybackTimer();
        isPlaying = false;
        updateElementsVisibility();
        updateSeekBarUi();
    }

    function startPlaybackTimer() {
        stopPlaybackTimer();

        playbackTimer = setInterval(() => {
            currentTime += 0.1;

            const media = getMediaById(selectedMediaId);
            const mediaDuration = media?.file_type === 'video'
                ? getMediaEditedDuration(media)
                : (media?.duration || projectDuration);
            if (media && mediaDuration && currentTime >= mediaDuration) {
                stopPlaybackTimer();
                currentTime = 0;
            }

            updateElementsVisibility();
            updateSeekBarUi();
        }, 100);

        isPlaying = true;
    }

    function stopPlaybackTimer() {
        if (playbackTimer) {
            clearInterval(playbackTimer);
            playbackTimer = null;
        }
    }

    function updateElementsVisibility() {
        elementsList.forEach((element) => {
            const elementDiv = document.querySelector(`.element[data-id="${element.id}"]`);
            if (!elementDiv) return;

            const startTime = element.start_time || 0;
            const endTime = element.end_time || 10;

            if (currentTime >= startTime && currentTime <= endTime) {
                elementDiv.style.display = 'block';
            } else {
                elementDiv.style.display = 'none';
            }
        });
        applyAudioGainAtCurrentTime();
        updateSeekBarUi();
    }

    function seekToTime(targetTime) {
        currentTime = Math.min(Math.max(targetTime, 0), projectDuration);

        const media = getMediaById(selectedMediaId);
        if (media && media.file_type === 'video') {
            const video = document.getElementById('preview-video');
            const mapping = video ? getPlaybackMappingAtEditedTime(media, currentTime) : null;
            if (video && mapping) {
                video.currentTime = mapping.sourceTime;
                video.playbackRate = mapping.freeze ? 1 : mapping.playbackRate;
            }
        }

        updateElementsVisibility();
        const stepTimeInput = document.getElementById('step-time');
        if (stepTimeInput) {
            stepTimeInput.value = currentTime.toFixed(1);
        }
    }

    function updateSeekBarUi() {
        const seek = document.getElementById('timeline-seek');
        const label = document.getElementById('timeline-seek-label');
        if (seek && label) {
            seek.max = projectDuration.toString();
            seek.value = Math.min(currentTime, projectDuration).toString();
            label.textContent = `${formatTime(currentTime)} / ${formatTime(projectDuration)}`;
        }
        updateEditorHud();
    }

    function updateTimelineZoomUi() {
        const input = document.getElementById('timeline-zoom');
        const label = document.getElementById('timeline-zoom-label');
        if (input) {
            input.value = String(timelineSecondWidth);
        }
        if (label) {
            label.textContent = `${timelineSecondWidth} px / sec`;
        }
    }

    function updateEditorHud() {
        const currentLabel = `${formatTime(currentTime)} / ${formatTime(projectDuration)}`; const currentTimeEl = document.getElementById('editor-current-time'); if (currentTimeEl) { currentTimeEl.textContent = currentLabel; } const selectedMedia = getMediaById(selectedMediaId) || mediaList[0] || null; const nameEl = document.getElementById('selected-media-name'); const summaryEl = document.getElementById('selected-media-summary'); const typeEl = document.getElementById('selected-media-type-label'); const editedDurationEl = document.getElementById('selected-media-edited-duration'); if (!selectedMedia) { if (nameEl) nameEl.textContent = 'No material yet'; if (summaryEl) summaryEl.textContent = 'When you add a video or image from the top of the material list, the type, number of seconds, and number of Subtitlessubjects will be displayed here. '; if (typeEl) typeEl.textContent = 'Material not selected'; if (editedDurationEl) editedDurationEl.textContent = formatTime(projectDuration); previewRuntimeMessage = ''; return; } const typeLabel = selectedMedia.file_type === 'video' ? 'Video' : 'Image'; const sourceDurationLabel = selectedMedia.file_type === 'video' ? formatTime(getMediaSourceDuration(selectedMedia)) : 'Still image'; const editedDurationLabel = selectedMedia.file_type === 'video' ? formatTime(getMediaEditedDuration(selectedMedia)) : 'Still image'; const subtitleCount = subtitleList.length; const elementCount = elementsList.length; const segmentCount = selectedMedia.file_type === 'video' ? getMediaTimelineSegments(selectedMedia).length : 1; const summary = selectedMedia.file_type === 'video' ?`${typeLabel} / Source ${sourceDurationLabel} / After editing ${editedDurationLabel} / Clips ${segmentCount} / Subtitles ${subtitleCount}subject / Annotations ${elementCount}subject`
            : `${typeLabel} / ${sourceDurationLabel} / Subtitles ${subtitleCount}subject / Annotations ${elementCount}subject`;
        const summaryWithRuntime = previewRuntimeMessage ? `${summary} / ${previewRuntimeMessage}`: summary; if (nameEl) nameEl.textContent = selectedMedia.file_name || 'NameNot set'; if (summaryEl) summaryEl.textContent = summaryWithRuntime; if (typeEl) typeEl.textContent = typeLabel; if (editedDurationEl) editedDurationEl.textContent = editedDurationLabel; updateEditRangeLabels(); } function seekRelative(delta) { seekToTime((currentTime || 0) + delta); } function applyCurrentTimeToStep() { const input = document.getElementById('step-time'); if (input) { input.value = currentTime.toFixed(1); } } function applyCurrentTimeToSubtitleStart() { const start = document.getElementById('subtitle-start'); if (!start) return; start.value = currentTime.toFixed(1); const end = document.getElementById('subtitle-end'); if (end && parseFloat(end.value || '0') <= currentTime) { end.value = Math.min(projectDuration, currentTime + 1.5).toFixed(1); } } function applyCurrentTimeToSubtitleEnd() { const end = document.getElementById('subtitle-end'); if (!end) return; const startValue = parseFloat(document.getElementById('subtitle-start')?.value || '0'); const target = Math.max(currentTime, startValue + 0.1); end.value = target.toFixed(1); } function prepareSubtitleAtCurrentTime() { selectedSubtitleId = null; const langInput = document.getElementById('subtitle-language'); const textInput = document.getElementById('subtitle-text'); const startInput = document.getElementById('subtitle-start'); const endInput = document.getElementById('subtitle-end'); if (startInput) { startInput.value = currentTime.toFixed(1); } if (endInput) { endInput.value = Math.min(projectDuration, currentTime + 1.5).toFixed(1); } if (langInput && !langInput.value.trim()) { langInput.value = 'ja'; } renderSubtitles(); initTimeline(); if (textInput) { textInput.focus(); } } function markEditPoint(kind) { if (kind === 'in') { editMarkIn = currentTime; } else { editMarkOut = currentTime; } updateEditRangeLabels(); } async function handleTimelineContextAction(action) { const state = timelineContextState; closeTimelineContextMenu({ clearState: false }); if (!state) { return; } const media = getMediaById(state.mediaId); if (!media) { timelineContextState = null; return; } if (String(selectedMediaId) !== String(media.id)) { selectMedia(media.id); } seekToTime(state.editedTime); switch (action) { case 'mark-in-here': markEditPoint('in'); break; case 'mark-out-here': markEditPoint('out'); break; case 'split-here': await splitClipAtCurrentTime(); break; case 'delete-selection': await deleteClipRange(); break; case 'trim-selection': await trimClipToSelection(); break; case 'slow-selection': await applySlowMotionToSelection(); break; case 'freeze-here': await insertFreezeFrameAtCurrentTime(); break; default: break; } timelineContextState = null; } async function splitClipAtCurrentTime() { const media = getSelectedVideoMedia(); if (!media) { alert('Select a video clip.'); return; } const before = sliceMediaPlanByEditedRange(media, 0, currentTime); const after = sliceMediaPlanByEditedRange(media, currentTime, getMediaEditedDuration(media)); if (!before.length || !after.length) { alert('You cannot cut at the edge of the clip.'); return; } await persistMediaEditPlan(media, { version: 1, segments: [...before, ...after] }); projectDuration = getProjectDuration(); initTimeline(); updateSeekBarUi(); } async function deleteClipRange() { const media = getSelectedVideoMedia(); if (!media) { alert('Select a video clip.'); return; } const { start, end } = getNormalizedEditSelectionRange(); const before = sliceMediaPlanByEditedRange(media, 0, start); const after = sliceMediaPlanByEditedRange(media, end, getMediaEditedDuration(media)); if (!before.length && !after.length) { alert('You cannot remove the entire clip. Leave at least a small portion.'); return; } await persistMediaEditPlan(media, { version: 1, segments: [...before, ...after] }); projectDuration = getProjectDuration(); seekToTime(start); initTimeline(); } async function trimClipToSelection() { const media = getSelectedVideoMedia(); if (!media) { alert('Select a video clip.'); return; } const { start, end } = getNormalizedEditSelectionRange(); const kept = sliceMediaPlanByEditedRange(media, start, end); await persistMediaEditPlan(media, { version: 1, segments: kept }); projectDuration = getProjectDuration(); seekToTime(0); initTimeline(); } async function applySlowMotionToSelection() { const media = getSelectedVideoMedia(); if (!media) { alert('Select a video clip.'); return; } const rawRate = prompt('Enter the slow-play speed (example: 0.5)', '0.5'); if (rawRate === null) { return; } const rate = parseFloat(rawRate); if (!Number.isFinite(rate) || rate <= 0 || rate > 1) { alert('Enter a value greater than 0 and less than or equal to 1.'); return; } const { start, end } = getNormalizedEditSelectionRange(); const before = sliceMediaPlanByEditedRange(media, 0, start); const middle = sliceMediaPlanByEditedRange(media, start, end).map((segment) => { if (segment.kind !== 'source') { return segment; } return { ...segment, playback_rate: rate, label:`${rate.toFixed(2)}x`
            };
        });
        const after = sliceMediaPlanByEditedRange(media, end, getMediaEditedDuration(media));
        await persistMediaEditPlan(media, { version: 1, segments: [...before, ...middle, ...after] });
        projectDuration = getProjectDuration();
        initTimeline();
        seekToTime(start);
    }

    async function insertFreezeFrameAtCurrentTime() {
        const media = getSelectedVideoMedia();
        if (!media) {
            alert('Select a video clip.');
            return;
        }
        const rawDuration = prompt('Enter the freeze duration in seconds', '2');
        if (rawDuration === null) {
            return;
        }
        const freezeDuration = parseFloat(rawDuration);
        if (!Number.isFinite(freezeDuration) || freezeDuration <= 0) {
            alert('Enter a value greater than 0 seconds.');
            return;
        }
        const mapping = getPlaybackMappingAtEditedTime(media, currentTime);
        if (!mapping) {
            return;
        }
        const before = sliceMediaPlanByEditedRange(media, 0, currentTime);
        const after = sliceMediaPlanByEditedRange(media, currentTime, getMediaEditedDuration(media));
        await persistMediaEditPlan(media, {
            version: 1,
            segments: [
                ...before,
                {
                    kind: 'freeze',
                    source_time: mapping.sourceTime,
                    duration: freezeDuration,
                    label: `Freeze ${freezeDuration.toFixed(1)} sec`
                },
                ...after
            ]
        });
        projectDuration = getProjectDuration();
        initTimeline();
        seekToTime(currentTime);
    }

    async function resetSelectedMediaEdits() {
        const media = getSelectedVideoMedia();
        if (!media) {
            alert('Select a video clip.');
            return;
        }
        if (!confirm('Reset the cut, slow, and freeze edits for this video?')) {
            return;
        }
        await persistMediaEditPlan(media, buildDefaultMediaEditPlan(getMediaSourceDuration(media)));
        editMarkIn = null;
        editMarkOut = null;
        updateEditRangeLabels();
        projectDuration = getProjectDuration();
        seekToTime(0);
        initTimeline();
    }

    function getElementById(elementId) {
        return elementsList.find((el) => el.id == elementId);
    }

    function getMediaById(mediaId) {
        return mediaList.find((media) => media.id == mediaId);
    }

    function getElementName(element) {
        switch (element.element_type) {
            case 'text':
                return element.content ? truncateString(element.content, 10) : 'Text';
            case 'rectangle':
                return 'Rectangle';
            case 'circle':
                return 'Circle';
            case 'arrow':
                return 'Arrow';
            case 'image':
                return 'Image';
            default:
                return element.element_type;
        }
    }

    function truncateString(str, maxLength) {
        if (str.length <= maxLength) return str;
        return str.substring(0, maxLength) + '...';
    }

    function formatTime(seconds) {
        const minutes = Math.floor(seconds / 60);
        const secs = Math.floor(seconds % 60);
        return `${minutes}:${secs.toString().padStart(2, '0')}`;
    }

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

    function setupEventListeners() {
        document.getElementById('media-upload-form').addEventListener('submit', function (e) {
            e.preventDefault();
            const fileInput = document.getElementById('media-file');
            if (fileInput.files.length > 0) {
                uploadMedia(fileInput.files[0]);
            } else {
                alert('Select a file.');
            }
        });

        document.getElementById('element-properties-form').addEventListener('submit', function (e) {
            e.preventDefault();
            updateElementProperties();
        });
        document.getElementById('element-background-transparent')?.addEventListener('change', (event) => {
            syncElementBackgroundControls(event.target.checked ? 'transparent' : document.getElementById('element-background')?.value);
            void updateElementProperties();
        });
        ['element-color', 'element-background'].forEach((id) => {
            document.getElementById(id)?.addEventListener('change', () => {
                void updateElementProperties();
            });
        });

        document.getElementById('btn-add-text').addEventListener('click', () => {
            addTextElement();
        });
        document.getElementById('btn-add-rectangle').addEventListener('click', () => {
            addRectangleElement();
        });
        document.getElementById('btn-add-circle').addEventListener('click', () => {
            addCircleElement();
        });
        document.getElementById('btn-add-arrow').addEventListener('click', () => {
            addArrowElement();
        });
        document.getElementById('btn-add-caption').addEventListener('click', () => {
            addCaptionElement();
        });
        document.getElementById('btn-add-image-overlay').addEventListener('click', () => {
            addImageOverlayElement();
        });
        document.getElementById('btn-duplicate-element').addEventListener('click', async () => {
            try {
                await duplicateSelectedElement();
            } catch (error) {
                alert('Failed to duplicate the element: ' + error.message);
            }
        });
        document.getElementById('btn-bring-front').addEventListener('click', async () => {
            try {
                await adjustLayer(1);
            } catch (error) {
                alert('Failed to bring the element forward: ' + error.message);
            }
        });
        document.getElementById('btn-send-back').addEventListener('click', async () => {
            try {
                await adjustLayer(-1);
            } catch (error) {
                alert('Failed to send the element backward: ' + error.message);
            }
        });
        document.getElementById('btn-undo').addEventListener('click', async () => {
            try {
                await undoHistory();
            } catch (error) {
                alert('Undo failed: ' + error.message);
            }
        });
        document.getElementById('btn-redo').addEventListener('click', async () => {
            try {
                await redoHistory();
            } catch (error) {
                alert('Redo failed: ' + error.message);
            }
        });

        document.getElementById('btn-delete-element').addEventListener('click', () => {
            deleteElement();
        });

        document.getElementById('btn-play').addEventListener('click', () => {
            playPreview();
        });
        document.getElementById('btn-pause').addEventListener('click', () => {
            pausePreview();
        });
        document.getElementById('btn-stop').addEventListener('click', () => {
            stopPreview();
        });
        document.getElementById('btn-seek-back-large')?.addEventListener('click', () => seekRelative(-5));
        document.getElementById('btn-seek-back-small')?.addEventListener('click', () => seekRelative(-1));
        document.getElementById('btn-seek-forward-small')?.addEventListener('click', () => seekRelative(1));
        document.getElementById('btn-seek-forward-large')?.addEventListener('click', () => seekRelative(5));

        document.querySelectorAll('[data-editor-action]').forEach((button) => {
            button.addEventListener('click', async () => {
                const action = button.dataset.editorAction;
                try {
                    switch (action) {
                        case 'play':
                            playPreview();
                            break;
                        case 'pause':
                            pausePreview();
                            break;
                        case 'stop':
                            stopPreview();
                            break;
                        case 'seek-back-large':
                            seekRelative(-5);
                            break;
                        case 'seek-back-small':
                            seekRelative(-1);
                            break;
                        case 'seek-forward-small':
                            seekRelative(1);
                            break;
                        case 'seek-forward-large':
                            seekRelative(5);
                            break;
                        case 'mark-in':
                            markEditPoint('in');
                            break;
                        case 'mark-out':
                            markEditPoint('out');
                            break;
                        case 'split':
                            await splitClipAtCurrentTime();
                            break;
                        case 'delete-range':
                            await deleteClipRange();
                            break;
                        case 'trim-to-range':
                            await trimClipToSelection();
                            break;
                        case 'slow-range':
                            await applySlowMotionToSelection();
                            break;
                        case 'freeze':
                            await insertFreezeFrameAtCurrentTime();
                            break;
                        case 'reset-edits':
                            await resetSelectedMediaEdits();
                            break;
                        default:
                            break;
                    }
                } catch (error) {
                    alert(error.message || 'The video editing action failed.');
                }
            });
        });

        document.querySelectorAll('[data-timeline-action]').forEach((button) => {
            button.addEventListener('click', async (event) => {
                event.preventDefault();
                try {
                    await handleTimelineContextAction(button.dataset.timelineAction);
                } catch (error) {
                    timelineContextState = null;
                    alert(error.message || 'The timeline edit failed.');
                }
            });
        });

        document.addEventListener('click', (event) => {
            const menu = document.getElementById('timeline-context-menu');
            if (menu && !menu.hidden && !menu.contains(event.target)) {
                closeTimelineContextMenu();
            }
        });
        document.addEventListener('contextmenu', (event) => {
            const menu = document.getElementById('timeline-context-menu');
            if (!menu || menu.hidden) {
                return;
            }
            if (!menu.contains(event.target) && !event.target.closest('.timeline-item.media')) {
                closeTimelineContextMenu();
            }
        });
        document.getElementById('timeline-container')?.addEventListener('scroll', () => {
            closeTimelineContextMenu();
        });
        window.addEventListener('resize', () => {
            closeTimelineContextMenu();
        });

        const quickMap = [
            ['quick-add-text', 'btn-add-text'],
            ['quick-add-caption', 'btn-add-caption'],
            ['quick-add-arrow', 'btn-add-arrow'],
            ['quick-add-rectangle', 'btn-add-rectangle'],
            ['quick-add-circle', 'btn-add-circle'],
            ['quick-add-image-overlay', 'btn-add-image-overlay'],
            ['quick-duplicate', 'btn-duplicate-element'],
            ['quick-front', 'btn-bring-front'],
            ['quick-back', 'btn-send-back'],
            ['quick-delete', 'btn-delete-element'],
            ['quick-undo', 'btn-undo'],
            ['quick-redo', 'btn-redo']
        ];
        quickMap.forEach(([quickId, mainId]) => {
            const quick = document.getElementById(quickId);
            const main = document.getElementById(mainId);
            if (quick && main) {
                quick.addEventListener('click', () => main.click());
            }
        });

        document.getElementById('timeline-seek').addEventListener('input', (e) => {
            seekToTime(parseFloat(e.target.value) || 0);
        });
        document.getElementById('timeline-zoom')?.addEventListener('input', (e) => {
            const value = parseInt(e.target.value || String(DEFAULT_TIMELINE_SECOND_WIDTH), 10);
            timelineSecondWidth = Number.isNaN(value) ? DEFAULT_TIMELINE_SECOND_WIDTH : value;
            updateTimelineZoomUi();
            initTimeline();
        });
        document.getElementById('btn-fit-timeline')?.addEventListener('click', () => {
            timelineSecondWidth = DEFAULT_TIMELINE_SECOND_WIDTH;
            updateTimelineZoomUi();
            initTimeline();
        });
        document.getElementById('btn-step-time-current')?.addEventListener('click', () => {
            applyCurrentTimeToStep();
        });

        document.getElementById('step-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            const stepTime = parseFloat(document.getElementById('step-time').value) || 0;
            const stepText = document.getElementById('step-text').value.trim();
            if (!stepText) return;

            try {
                await addStep(stepTime, stepText);
                document.getElementById('step-text').value = '';
                document.getElementById('step-time').value = currentTime.toFixed(1);
            } catch (error) {
                console.error('Step add error:', error);
                alert('Failed to add the step: ' + error.message);
            }
        });

        document.getElementById('btn-ai-step-analysis')?.addEventListener('click', async () => {
            const button = document.getElementById('btn-ai-step-analysis');
            const currentLanguage = document.getElementById('subtitle-language').value.trim() || 'ja';
            const currentLanguageSubtitles = subtitleList.filter((subtitle) => (subtitle.language_code || 'ja') === currentLanguage);
            try {
                if (button) {
                    button.disabled = true;
                }
                setStepAiStatus(tr('AI手順解析プレビューを実行中です。動画の長さによっては数分かかります。'), 'muted');
                const response = await runAiProcedurePreview();
                if (!response?.success) {
                    const reason = response?.failure?.message || tr('解析候補を作成できませんでした。');
                    setStepAiStatus(`${tr('AI解析に失敗しました')}: ${reason}`, 'danger');
                    alert(`${tr('AI手順解析に失敗しました')}: ${reason}`);
                    return;
                }
                const status = String(response?.status || 'ok');
                const stepCount = Number(response?.step_count || response?.main_steps?.length || response?.steps?.length || 0);
                const reviewCount = Number(response?.review_candidate_count || response?.review_candidates?.length || 0);
                const subtitleCount = Number(response?.subtitle_count || response?.subtitle_candidates?.length || 0);
                const transcriptSource = response?.transcription_source === 'existing_subtitles' ? tr('既存字幕') : tr('実音声STT');
                const modeLabel = formatAiModeLabel(response?.analysis_mode || 'mixed');
                if (status === 'insufficient_evidence') {
                    const reason = String(response?.message || tr('十分な根拠がなく、信頼できる手順を自動生成できませんでした。'));
                    setStepAiStatus(`${tr('自動反映を停止しました')}: ${reason} (${tr('要確認候補')}: ${reviewCount})`, 'danger');
                    return;
                }
                setStepAiStatus(`${tr('プレビュー準備完了')}: ${tr('手順')} ${stepCount} / ${tr('要確認')} ${reviewCount} / ${tr('字幕')} ${subtitleCount} (${tr(transcriptSource)} / ${modeLabel})`, 'success');

                if ((stepsList.length > 0 || currentLanguageSubtitles.length > 0) && (document.getElementById('step-ai-apply-mode')?.value || 'replace') === 'replace') {
                    alert(tr('プレビューが準備できました。現在は「既存手順を置換」が選択されています。差分を確認してから「解析結果を反映」を押してください。'));
                }
            } catch (error) {
                setStepAiStatus(`${tr('AI解析に失敗しました')}: ${error.message}`, 'danger');
                alert(`${tr('AI手順解析に失敗しました')}: ${error.message}`);
            } finally {
                if (button) {
                    button.disabled = false;
                }
            }
        });
        document.getElementById('btn-ai-step-apply')?.addEventListener('click', async () => {
            const button = document.getElementById('btn-ai-step-apply');
            try {
                if (button) button.disabled = true;
                setStepAiStatus(tr('AI解析結果を反映しています...'), 'muted');
                const response = await applyAiProcedurePreview();
                const stepCount = Number(response?.step_count || stepsList.length || 0);
                const subtitleCount = Number(response?.subtitle_count || subtitleList.length || 0);
                setStepAiStatus(`${tr('AI解析結果を反映しました')}。${tr('手順')} ${stepCount} / ${tr('字幕')} ${subtitleCount}`, 'success');
                alert(`${tr('AI手順解析結果を反映しました')}。${tr('手順')} ${stepCount}、${tr('字幕')} ${subtitleCount}。${tr('必要に応じて編集してください。')}`);
                resetAiPreviewUi();
            } catch (error) {
                setStepAiStatus(`${tr('結果の反映に失敗しました')}: ${error.message}`, 'danger');
                alert(`${tr('AI解析結果の反映に失敗しました')}: ${error.message}`);
            } finally {
                if (button && aiPreviewResult?.analysis_id && aiPreviewResult?.can_apply !== false && String(aiPreviewResult?.status || 'ok') !== 'insufficient_evidence') {
                    button.disabled = false;
                }
            }
        });

        document.getElementById('task-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            const instruction = document.getElementById('task-instruction').value.trim();
            if (!instruction) return;
            try {
                await API.call('worktasks', 'POST', {
                    project_id: Projects.getCurrentProjectId(),
                    instruction,
                    due_date: document.getElementById('task-due-date').value || null
                });
                document.getElementById('task-form').reset();
                await refreshTasks();
            } catch (error) {
                alert('Failed to add the task: ' + error.message);
            }
        });

        document.getElementById('btn-auto-subtitle').addEventListener('click', async () => {
            try {
                const lang = document.getElementById('subtitle-language').value.trim() || 'ja';
                subtitleList = await API.call(`subtitles/${Projects.getCurrentProjectId()}/auto`, 'POST', { language_code: lang });
                renderSubtitles();
                alert('The subtitle draft was generated.');
            } catch (error) {
                alert('Failed to generate subtitles: ' + error.message);
            }
        });
        document.getElementById('btn-run-stt').addEventListener('click', async () => {
            try {
                await runRealStt();
                alert('Subtitle generation from the real audio STT has completed.');
            } catch (error) {
                alert('Real-audio STT failed: ' + error.message);
            }
        });
        document.getElementById('btn-translate-subtitles')?.addEventListener('click', async () => {
            try {
                const response = await translateSubtitlesLocally();
                alert(`Local translation completed. ${response?.translated_count || 0} subtitles were added.`);
            } catch (error) {
                alert('The local translation failed: ' + error.message);
            }
        });
        ['btn-subtitle-start-from-current', 'btn-subtitle-start-from-current-inline'].forEach((id) => {
            document.getElementById(id)?.addEventListener('click', () => applyCurrentTimeToSubtitleStart());
        });
        ['btn-subtitle-end-from-current', 'btn-subtitle-end-from-current-inline'].forEach((id) => {
            document.getElementById(id)?.addEventListener('click', () => applyCurrentTimeToSubtitleEnd());
        });
        document.getElementById('btn-subtitle-new-at-current')?.addEventListener('click', () => {
            prepareSubtitleAtCurrentTime();
        });
        document.addEventListener('subtitle-overlay-select', (event) => {
            const subtitleId = String(event?.detail?.subtitleId || '').trim();
            if (!subtitleId) {
                return;
            }
            const subtitle = subtitleList.find((sub) => String(sub.id) === subtitleId);
            if (!subtitle) {
                return;
            }
            selectedSubtitleId = subtitle.id;
            const startInput = document.getElementById('subtitle-start');
            const endInput = document.getElementById('subtitle-end');
            const textInput = document.getElementById('subtitle-text');
            const languageInput = document.getElementById('subtitle-language');
            if (startInput) {
                startInput.value = parseFloat(subtitle.start_time || 0).toFixed(1);
            }
            if (endInput) {
                endInput.value = parseFloat(subtitle.end_time || 0).toFixed(1);
            }
            if (textInput) {
                textInput.value = subtitle.subtitle_text || '';
            }
            if (languageInput) {
                languageInput.value = subtitle.language_code || 'ja';
            }
            renderSubtitles();
            initTimeline();
        });
        document.getElementById('subtitle-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                await saveSubtitleFromForm();
            } catch (error) {
                alert('Failed to save the subtitles: ' + error.message);
            }
        });
        document.getElementById('btn-delete-subtitle').addEventListener('click', async () => {
            try {
                await deleteSelectedSubtitle();
            } catch (error) {
                alert('Failed to delete the subtitles: ' + error.message);
            }
        });
        document.getElementById('quiz-form')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                await saveQuizFromForm();
            } catch (error) {
                alert('Failed to save the quiz: ' + error.message);
            }
        });
        document.getElementById('btn-delete-quiz')?.addEventListener('click', async () => {
            try {
                await deleteSelectedQuiz();
            } catch (error) {
                alert('Failed to delete the quiz: ' + error.message);
            }
        });
        document.getElementById('btn-reset-quiz')?.addEventListener('click', () => {
            resetQuizForm();
        });
        document.getElementById('btn-new-quiz')?.addEventListener('click', () => {
            resetQuizForm({ sortOrder: getNextQuizSortOrder() });
        });
        document.getElementById('audio-master-gain').addEventListener('input', () => {
            applyAudioGainAtCurrentTime();
        });
        document.getElementById('audio-noise-reduction').addEventListener('change', (e) => {
            reconnectForNoiseReduction(e.target.checked);
        });
        document.getElementById('audio-waveform')?.addEventListener('click', () => {
            scheduleWaveformLoadForSelectedMedia({ force: true });
        });
        document.getElementById('btn-add-envelope-point').addEventListener('click', () => {
            const gain = parseFloat(document.getElementById('audio-master-gain').value || '1');
            audioEnvelopePoints.push({ time: currentTime, gain });
            renderAudioEnvelopeList();
            applyAudioGainAtCurrentTime();
        });
        document.getElementById('btn-clear-envelope').addEventListener('click', () => {
            audioEnvelopePoints = [];
            renderAudioEnvelopeList();
            applyAudioGainAtCurrentTime();
        });

        document.getElementById('narration-upload-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            const fileInput = document.getElementById('narration-file');
            if (!fileInput.files.length) {
                alert('Select an audio file.');
                return;
            }
            const formData = new FormData();
            formData.append('file', fileInput.files[0]);
            formData.append('project_id', Projects.getCurrentProjectId());
            formData.append('language_code', document.getElementById('narration-language').value.trim() || 'ja');
            try {
                await API.uploadFile('narrations', formData);
                document.getElementById('narration-upload-form').reset();
                narrationList = await API.call(`narrations/${Projects.getCurrentProjectId()}/project`);
                renderNarrations();
                alert('The narration file was uploaded.');
            } catch (error) {
                alert('Failed to upload the narration file: ' + error.message);
            }
        });

        document.getElementById('btn-load-report').addEventListener('click', async () => {
            try {
                const report = await API.call(`reports/${Projects.getCurrentProjectId()}/project`);
                const s = report.summary || {};
                document.getElementById('report-container').innerHTML = `
                    <div class="alert alert-light border">
                        <div>Views started: ${s.open_count || 0}</div>
                        <div>Completed: ${s.complete_count || 0}</div>
                        <div>Average watch seconds: ${Math.round(s.avg_watch_seconds || 0)}</div>
                        <div>Average quiz score: ${Math.round(s.avg_quiz_score || 0)}</div>
                    </div>
                `;
            } catch (error) {
                alert('Failed to fetch the report: ' + error.message);
            }
        });

        document.getElementById('btn-distribute-template').addEventListener('click', async () => {
            try {
                const project = await API.call(`projects/${Projects.getCurrentProjectId()}`);
                if (Number(project.is_template || 0) !== 1) {
                    alert('Bulk distribution is only available for templates. Enable "Use as template" and save first.');
                    return;
                }
                const input = prompt('Enter the destination department IDs separated by commas (example: 1,2,3)', '');
                if (!input) return;
                const ids = input.split(',').map(v => parseInt(v.trim(), 10)).filter(v => !Number.isNaN(v));
                if (!ids.length) return;
                await API.call(`templates/${project.id}/distribute`, 'POST', { department_ids: ids, title_prefix: 'delivery' });
                alert('The template was distributed to the selected departments.');
            } catch (error) {
                alert('Bulk distribution failed: ' + error.message);
            }
        });

        document.addEventListener('keydown', async (e) => {
            const targetTag = (e.target && e.target.tagName) ? e.target.tagName.toLowerCase() : '';
            if (targetTag === 'input' || targetTag === 'textarea' || targetTag === 'select' || e.target?.isContentEditable) return;

            if (e.code === 'Space') {
                e.preventDefault();
                if (isPlaying) {
                    pausePreview();
                } else {
                    playPreview();
                }
            }
            if (e.key === 'Delete' || e.key === 'Backspace') {
                if (selectedElementId) {
                    e.preventDefault();
                    await deleteElement();
                }
            }
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'd') {
                e.preventDefault();
                await duplicateSelectedElement();
            }
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z') {
                e.preventDefault();
                await undoHistory();
            }
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'y') {
                e.preventDefault();
                await redoHistory();
            }
            if (e.key === '[') {
                e.preventDefault();
                await adjustLayer(-1);
            }
            if (e.key === ']') {
                e.preventDefault();
                await adjustLayer(1);
            }
        });
    }

// Public API
    return {
        init,
        setupEventListeners
    };
})();
