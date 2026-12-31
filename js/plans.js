/**
 * Creation plan gantt管理
 */
const PlanBoard = (function () {
    let plans = [];
    let departments = [];
    let editingPlanId = null;

    const STATUS_ORDER = ['planned', 'in_progress', 'blocked', 'done'];
    const STATUS_LABEL = {
        planned: '予定',
        in_progress: '進行中',
        blocked: '保留',
        done: '完了'
    };
    const PRIORITY_LABEL = {
        high: '高',
        medium: '中',
        low: '低'
    };

    function showBoard() {
        window.resetEditorWorkspace?.();
        window.setAppScreenMode?.('plan-board');
        hideContainersForBoard();
        const container = document.getElementById('plan-board-container');
        if (container) {
            container.style.display = 'block';
        }
        loadBoard();
    }

    function hideContainersForBoard() {
        const ids = [
            'projects-container',
            'departments-container',
            'project-editor-container',
            'users-container',
            'dashboard-container',
            'skills-container',
            'notifications-container',
            'system-settings-container'
        ];
        ids.forEach((id) => {
            const element = document.getElementById(id);
            if (element) {
                element.style.display = 'none';
            }
        });
    }

    async function loadBoard() {
        const error = document.getElementById('plan-board-error');
        if (error) {
            error.style.display = 'none';
        }

        try {
            const results = await Promise.all([
                API.call('plans'),
                API.call('departments')
            ]);
            plans = Array.isArray(results[0]) ? results[0] : [];
            departments = Array.isArray(results[1]) ? results[1] : [];

            renderDepartmentOptions();
            renderBoard();
        } catch (err) {
            if (error) {
                error.textContent = '作成計画の読み込みに失敗しました: ' + (err.message || err);
                error.style.display = 'block';
            }
        }
    }

    function renderDepartmentOptions() {
        const select = document.getElementById('plan-board-department');
        if (!select) {
            return;
        }
        const currentValue = select.value;
        select.innerHTML = '<option value="">Not set</option>';
        departments.forEach((department) => {
            const option = document.createElement('option');
            option.value = department.id;
            option.textContent = department.name;
            select.appendChild(option);
        });
        if (currentValue) {
            select.value = currentValue;
        }
    }

    function renderBoard() {
        renderGantt(plans);
        renderTable(plans);
    }

    function normalizePlan(plan) {
        const createdDate = parseDate(plan.created_at);
        const startDate = parseDate(plan.start_date) || createdDate || startOfDay(new Date());
        let endDate = parseDate(plan.due_date);
        if (!endDate) {
            endDate = addDays(startDate, defaultDurationDays(plan.status));
        }
        if (endDate < startDate) {
            endDate = new Date(startDate);
        }
        return {
            ...plan,
            _start: startDate,
            _end: endDate
        };
    }

    function renderGantt(sourcePlans) {
        const empty = document.getElementById('plan-gantt-empty');
        const scroll = document.getElementById('plan-gantt-scroll');
        const header = document.getElementById('plan-gantt-header');
        const body = document.getElementById('plan-gantt-body');

        if (!header || !body || !empty || !scroll) {
            return;
        }

        const normalized = sourcePlans.map(normalizePlan);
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
        normalized.forEach((plan) => {
            if (plan._start < minStart) minStart = plan._start;
            if (plan._end > maxEnd) maxEnd = plan._end;
        });

        const timelineStart = addDays(minStart, -2);
        const timelineEnd = addDays(maxEnd, 2);
        const dayCount = daysBetween(timelineStart, timelineEnd) + 1;
        const dayWidth = computeDayWidth(dayCount);
        const trackWidth = dayCount * dayWidth;

        renderGanttHeader(header, timelineStart, dayCount, dayWidth, trackWidth);
        renderGanttBody(body, normalized, timelineStart, dayCount, dayWidth, trackWidth);
    }

    function renderGanttHeader(header, timelineStart, dayCount, dayWidth, trackWidth) {
        const monthCells = [];
        let cursor = new Date(timelineStart);
        while (true) {
            const monthStart = new Date(cursor.getFullYear(), cursor.getMonth(), 1);
            const nextMonthStart = new Date(cursor.getFullYear(), cursor.getMonth() + 1, 1);
            const segStart = cursor > monthStart ? cursor : monthStart;
            const segEnd = addDays(nextMonthStart, -1);
            const segmentEnd = segEnd.getTime() > addDays(timelineStart, dayCount - 1).getTime()
                ? addDays(timelineStart, dayCount - 1)
                : segEnd;
            const widthDays = daysBetween(segStart, segmentEnd) + 1;
            monthCells.push(`<div class="plan-gantt-month-cell" style="width:${widthDays * dayWidth}px">${segStart.getFullYear()}-${String(segStart.getMonth() + 1).padStart(2, '0')}</div>`);
            cursor = addDays(segmentEnd, 1);
            if (cursor > addDays(timelineStart, dayCount - 1)) {
                break;
            }
        }

        const dayCells = [];
        for (let i = 0; i < dayCount; i++) {
            const date = addDays(timelineStart, i);
            const isWeekend = date.getDay() === 0 || date.getDay() === 6;
            const showLabel = i % 7 === 0 || i === dayCount - 1;
            dayCells.push(`
                <div class="plan-gantt-day-cell ${isWeekend ? 'is-weekend' : ''}" style="width:${dayWidth}px">
                    ${showLabel ? `${String(date.getMonth() + 1).padStart(2, '0')}/${String(date.getDate()).padStart(2, '0')}` : ''}
                </div>
            `);
        }

        header.innerHTML = `
            <div class="plan-gantt-header-main">
                <div class="plan-gantt-label-header">計画 / 期間</div>
                <div class="plan-gantt-timeline-header" style="width:${trackWidth}px">
                    <div class="plan-gantt-month-row">${monthCells.join('')}</div>
                    <div class="plan-gantt-day-row">${dayCells.join('')}</div>
                </div>
            </div>
        `;
    }

    function renderGanttBody(body, normalizedPlans, timelineStart, dayCount, dayWidth, trackWidth) {
        const today = startOfDay(new Date());
        const todayOffset = daysBetween(timelineStart, today);
        const showTodayLine = todayOffset >= 0 && todayOffset < dayCount;

        body.innerHTML = normalizedPlans.map((plan) => {
            const left = daysBetween(timelineStart, plan._start) * dayWidth;
            const width = (daysBetween(plan._start, plan._end) + 1) * dayWidth;
            const status = String(plan.status || 'planned');
            const priority = String(plan.priority || 'medium');
            const periodLabel = `${formatDate(plan._start)} 〜 ${formatDate(plan._end)}`;
            return `
                <div class="plan-gantt-row" data-id="${plan.id}">
                    <button type="button" class="plan-gantt-label plan-gantt-edit" data-id="${plan.id}">
                        <span class="plan-gantt-title">${escapeHtml(plan.title || '')}</span>
                        <span class="plan-gantt-meta">${escapeHtml(periodLabel)} / ${escapeHtml(STATUS_LABEL[status] || status)}</span>
                    </button>
                    <div class="plan-gantt-track" style="width:${trackWidth}px; background-size:${dayWidth}px 100%;">
                        ${showTodayLine ? `<div class="plan-gantt-today" style="left:${todayOffset * dayWidth}px"></div>` : ''}
                        <div class="plan-gantt-bar status-${status} priority-${priority}" style="left:${left}px; width:${Math.max(dayWidth, width)}px;">
                            <span class="plan-gantt-bar-text">${escapeHtml(plan.title || '')}</span>
                        </div>
                    </div>
                </div>
            `;
        }).join('');

        body.querySelectorAll('.plan-gantt-edit').forEach((button) => {
            button.addEventListener('click', () => {
                const id = parseInt(button.dataset.id, 10);
                beginEdit(id);
            });
        });
    }

    function renderTable(sourcePlans) {
        const tbody = document.getElementById('plan-board-table-body');
        if (!tbody) {
            return;
        }
        if (!sourcePlans.length) {
            tbody.innerHTML = '<tr><td colspan="7" class="text-muted">計画がありません。</td></tr>';
            return;
        }

        tbody.innerHTML = sourcePlans.map((plan) => {
            const status = String(plan.status || 'planned');
            const priority = String(plan.priority || 'medium');
            return `
                <tr data-id="${plan.id}">
                    <td>${escapeHtml(plan.title || '')}</td>
                    <td>${escapeHtml(plan.department_name || 'Not set')}</td>
                    <td>${escapeHtml(PRIORITY_LABEL[priority] || priority)}</td>
                    <td><span class="badge bg-light text-dark border">${escapeHtml(STATUS_LABEL[status] || status)}</span></td>
                    <td>${escapeHtml(plan.start_date || '-')}</td>
                    <td>${escapeHtml(plan.due_date || '-')}</td>
                    <td class="d-flex gap-1">
                        <button type="button" class="btn btn-sm btn-outline-primary plan-board-edit" data-id="${plan.id}">Edit</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary plan-board-status" data-id="${plan.id}">Status</button>
                        <button type="button" class="btn btn-sm btn-outline-danger plan-board-delete" data-id="${plan.id}">Delete</button>
                    </td>
                </tr>
            `;
        }).join('');

        tbody.querySelectorAll('.plan-board-edit').forEach((button) => {
            button.addEventListener('click', () => beginEdit(parseInt(button.dataset.id, 10)));
        });
        tbody.querySelectorAll('.plan-board-status').forEach((button) => {
            button.addEventListener('click', () => cycleStatus(parseInt(button.dataset.id, 10)));
        });
        tbody.querySelectorAll('.plan-board-delete').forEach((button) => {
            button.addEventListener('click', () => removePlan(parseInt(button.dataset.id, 10)));
        });
    }

    async function savePlan(event) {
        event.preventDefault();
        const title = document.getElementById('plan-board-title').value.trim();
        if (!title) {
            alert('Enter a title.');
            return;
        }

        const payload = {
            title,
            department_id: valueOrNull(document.getElementById('plan-board-department').value),
            priority: document.getElementById('plan-board-priority').value,
            status: document.getElementById('plan-board-status').value,
            start_date: valueOrNull(document.getElementById('plan-board-start-date').value),
            due_date: valueOrNull(document.getElementById('plan-board-due-date').value),
            note: valueOrNull(document.getElementById('plan-board-note').value.trim())
        };

        if (payload.start_date && payload.due_date && payload.start_date > payload.due_date) {
            alert('Set the start date on or before the due date.');
            return;
        }

        try {
            if (editingPlanId) {
                await API.call(`plans/${editingPlanId}`, 'PUT', payload);
            } else {
                await API.call('plans', 'POST', payload);
            }
            resetForm();
            await loadBoard();
        } catch (err) {
            alert('計画のSaveに失敗しました: ' + (err.message || err));
        }
    }

    function beginEdit(planId) {
        const plan = plans.find((item) => Number(item.id) === Number(planId));
        if (!plan) {
            return;
        }
        editingPlanId = Number(plan.id);
        document.getElementById('plan-board-editing-id').value = String(plan.id);
        document.getElementById('plan-board-title').value = plan.title || '';
        document.getElementById('plan-board-department').value = plan.department_id || '';
        document.getElementById('plan-board-priority').value = plan.priority || 'medium';
        document.getElementById('plan-board-status').value = plan.status || 'planned';
        document.getElementById('plan-board-start-date').value = plan.start_date || '';
        document.getElementById('plan-board-due-date').value = plan.due_date || '';
        document.getElementById('plan-board-note').value = plan.note || '';
        document.getElementById('btn-plan-board-save').textContent = 'update';
        document.getElementById('btn-plan-board-cancel').style.display = 'block';
    }

    async function cycleStatus(planId) {
        const plan = plans.find((item) => Number(item.id) === Number(planId));
        if (!plan) {
            return;
        }
        const currentIndex = STATUS_ORDER.indexOf(plan.status);
        const next = STATUS_ORDER[(currentIndex + 1) % STATUS_ORDER.length];
        try {
            await API.call(`plans/${planId}`, 'PUT', { status: next });
            await loadBoard();
        } catch (err) {
            alert('Statusupdateに失敗しました: ' + (err.message || err));
        }
    }

    async function removePlan(planId) {
        const plan = plans.find((item) => Number(item.id) === Number(planId));
        if (!plan) {
            return;
        }
        if (!confirm(`計画「${plan.title}」をDeleteします。よろしいですか？`)) {
            return;
        }
        try {
            await API.call(`plans/${planId}`, 'DELETE');
            if (editingPlanId && Number(editingPlanId) === Number(planId)) {
                resetForm();
            }
            await loadBoard();
        } catch (err) {
            alert('Deleteに失敗しました: ' + (err.message || err));
        }
    }

    function resetForm() {
        editingPlanId = null;
        const form = document.getElementById('plan-board-form');
        if (form) {
            form.reset();
        }
        document.getElementById('plan-board-editing-id').value = '';
        document.getElementById('plan-board-priority').value = 'medium';
        document.getElementById('plan-board-status').value = 'planned';
        document.getElementById('btn-plan-board-save').textContent = 'Save';
        document.getElementById('btn-plan-board-cancel').style.display = 'none';
    }

    async function exportBoardExcel() {
        if (!plans.length) {
            alert('出力subjectの計画がありません。');
            return;
        }

        const normalized = plans.map(normalizePlan).sort((a, b) => a._start.getTime() - b._start.getTime());
        const sheets = [
            buildPlanListSheet(plans),
            buildPlanGanttSheet(normalized)
        ];
        const filename = `plan-board_${buildExportStamp()}.xlsx`;
        downloadExcelWorkbook(filename, sheets);
    }

    function buildPlanListSheet(sourcePlans) {
        const rows = [
            [excelCell('作成計画一覧', 'sTitle', 'String', 6)],
            [],
            [excelCell('Title', 'sHeader'), excelCell('組織', 'sHeader'), excelCell('優先', 'sHeader'), excelCell('Status', 'sHeader'), excelCell('開始', 'sHeader'), excelCell('期限', 'sHeader'), excelCell('memo', 'sHeader')]
        ];
        sourcePlans.forEach((plan) => {
            rows.push([
                excelCell(plan?.title || ''),
                excelCell(plan?.department_name || 'Not set'),
                excelCell(PRIORITY_LABEL[String(plan?.priority || 'medium')] || String(plan?.priority || 'medium')),
                excelCell(STATUS_LABEL[String(plan?.status || 'planned')] || String(plan?.status || 'planned')),
                excelCell(plan?.start_date || '-'),
                excelCell(plan?.due_date || '-'),
                excelCell(plan?.note || '')
            ]);
        });
        return {
            name: '計画一覧',
            columns: [260, 140, 80, 90, 90, 90, 360],
            rows
        };
    }

    function buildPlanGanttSheet(normalizedPlans) {
        if (!normalizedPlans.length) {
            return {
                name: 'ガント',
                columns: [320],
                rows: [
                    [excelCell('Creation plan gantt', 'sTitle')],
                    [],
                    [excelCell('displaysubjectの計画がありません。')]
                ]
            };
        }

        let minStart = normalizedPlans[0]._start;
        let maxEnd = normalizedPlans[0]._end;
        normalizedPlans.forEach((plan) => {
            if (plan._start < minStart) minStart = plan._start;
            if (plan._end > maxEnd) maxEnd = plan._end;
        });

        const timelineStart = addDays(minStart, -1);
        const totalDays = daysBetween(timelineStart, addDays(maxEnd, 1)) + 1;
        const maxDays = 180;
        const dayCount = Math.min(totalDays, maxDays);
        const timelineEnd = addDays(timelineStart, dayCount - 1);

        const rows = [];
        rows.push([excelCell('Creation plan gantt', 'sTitle', 'String', dayCount + 4)]);
        rows.push([excelCell(`期間: ${formatDate(timelineStart)} 〜 ${formatDate(timelineEnd)}${totalDays > maxDays ? '（以降は省略）' : ''}`, 'sSection', 'String', dayCount + 4)]);
        rows.push([]);

        const header = [
            excelCell('計画', 'sHeader'),
            excelCell('組織', 'sHeader'),
            excelCell('Status', 'sHeader'),
            excelCell('優先', 'sHeader'),
            excelCell('progress', 'sHeader')
        ];
        for (let i = 0; i < dayCount; i += 1) {
            const day = addDays(timelineStart, i);
            header.push(excelCell(`${String(day.getMonth() + 1).padStart(2, '0')}/${String(day.getDate()).padStart(2, '0')}`, 'sHeaderCenter'));
        }
        rows.push(header);

        normalizedPlans.forEach((plan) => {
            const statusKey = String(plan?.status || 'planned');
            const style = ganttStyleByStatus(statusKey);
            const line = [
                excelCell(plan?.title || ''),
                excelCell(plan?.department_name || 'Not set'),
                excelCell(STATUS_LABEL[statusKey] || statusKey),
                excelCell(PRIORITY_LABEL[String(plan?.priority || 'medium')] || String(plan?.priority || 'medium')),
                excelCell(statusKey === 'done' ? 100 : (statusKey === 'in_progress' ? 50 : 0), 'sNumber', 'Number')
            ];
            for (let i = 0; i < dayCount; i += 1) {
                const day = addDays(timelineStart, i);
                const active = day >= plan._start && day <= plan._end;
                line.push(active ? excelCell('■', style) : excelCell('', 'sCellCenter'));
            }
            rows.push(line);
        });

        return {
            name: 'ガント',
            columns: [260, 130, 90, 70, 70, ...Array.from({ length: dayCount }, () => 22)],
            rows
        };
    }

    function ganttStyleByStatus(status) {
        if (status === 'in_progress') return 'sBarProgress';
        if (status === 'blocked') return 'sBarBlocked';
        if (status === 'done') return 'sBarDone';
        return 'sBarPlanned';
    }

    function setupEventListeners() {
        const nav = document.getElementById('nav-plan-board');
        if (nav) {
            nav.addEventListener('click', (event) => {
                event.preventDefault();
                showBoard();
            });
        }

        const openButton = document.getElementById('btn-open-plan-board');
        if (openButton) {
            openButton.addEventListener('click', () => {
                showBoard();
            });
        }

        const form = document.getElementById('plan-board-form');
        if (form) {
            form.addEventListener('submit', savePlan);
        }

        const cancel = document.getElementById('btn-plan-board-cancel');
        if (cancel) {
            cancel.addEventListener('click', () => {
                resetForm();
            });
        }

        const refresh = document.getElementById('btn-plan-board-refresh');
        if (refresh) {
            refresh.addEventListener('click', () => {
                loadBoard();
            });
        }

        const exportBtn = document.getElementById('btn-plan-board-export-excel');
        if (exportBtn) {
            exportBtn.addEventListener('click', async () => {
                try {
                    await exportBoardExcel();
                } catch (error) {
                    alert('作成計画のExcel出力に失敗しました: ' + (error.message || error));
                }
            });
        }
    }

    function parseDate(value) {
        if (!value) {
            return null;
        }
        const normalized = String(value).includes('T') ? String(value) : String(value).replace(' ', 'T');
        const date = new Date(normalized);
        if (Number.isNaN(date.getTime())) {
            if (/^\d{4}-\d{2}-\d{2}$/.test(String(value))) {
                const fromDate = new Date(`${value}T00:00:00`);
                return Number.isNaN(fromDate.getTime()) ? null : fromDate;
            }
            return null;
        }
        return startOfDay(date);
    }

    function startOfDay(date) {
        const value = new Date(date);
        value.setHours(0, 0, 0, 0);
        return value;
    }

    function addDays(date, days) {
        const value = new Date(date);
        value.setDate(value.getDate() + Number(days || 0));
        return startOfDay(value);
    }

    function daysBetween(fromDate, toDate) {
        const from = startOfDay(fromDate).getTime();
        const to = startOfDay(toDate).getTime();
        return Math.round((to - from) / 86400000);
    }

    function defaultDurationDays(status) {
        switch (status) {
            case 'in_progress':
                return 7;
            case 'blocked':
                return 14;
            case 'done':
                return 1;
            default:
                return 10;
        }
    }

    function computeDayWidth(dayCount) {
        if (dayCount <= 31) return 28;
        if (dayCount <= 62) return 18;
        if (dayCount <= 124) return 12;
        return 8;
    }

    function formatDate(value) {
        if (!(value instanceof Date) || Number.isNaN(value.getTime())) {
            return '-';
        }
        const y = value.getFullYear();
        const m = String(value.getMonth() + 1).padStart(2, '0');
        const d = String(value.getDate()).padStart(2, '0');
        return `${y}-${m}-${d}`;
    }

    function valueOrNull(value) {
        return value === '' || value === undefined ? null : value;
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

    function buildExportStamp() {
        const now = new Date();
        const yyyy = now.getFullYear();
        const mm = String(now.getMonth() + 1).padStart(2, '0');
        const dd = String(now.getDate()).padStart(2, '0');
        const hh = String(now.getHours()).padStart(2, '0');
        const mi = String(now.getMinutes()).padStart(2, '0');
        return `${yyyy}${mm}${dd}_${hh}${mi}`;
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
            }
        };
        return styles[String(id || 'sCell')] || styles.sCell;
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
        showBoard,
        loadBoard
    };
})();
