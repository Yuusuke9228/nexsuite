const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const {
    createElementStub,
    loadAuthModule,
    loadUsersModule,
    loadDepartmentsModule,
    loadSkillsModule,
    loadDashboardModule,
    loadPlanBoardModule,
    loadNotificationsModule,
    loadEditorModule,
    loadSystemSettingsModule,
    loadProjectsModule,
    loadKnowledgeHooks
} = require('./helpers/frontend-loader');

function createAuthStub({ isAdmin = false, canEdit = false } = {}) {
    return {
        isAdmin() {
            return isAdmin;
        },
        canEdit() {
            return canEdit;
        },
        getCurrentUser() {
            return null;
        },
        logout() {}
    };
}

function createResettableContainer() {
    const element = createElementStub();
    let html = '';
    Object.defineProperty(element, 'innerHTML', {
        get() {
            return html;
        },
        set(value) {
            html = value;
            if (value === '') {
                element.children = [];
            }
        }
    });
    return element;
}

function createInteractStub() {
    function createChain() {
        return {
            unset() {
                return this;
            },
            draggable() {
                return this;
            },
            resizable() {
                return this;
            }
        };
    }

    function interact() {
        return createChain();
    }

    interact.modifiers = {
        restrictRect() {
            return {};
        },
        restrictEdges() {
            return {};
        },
        restrictSize() {
            return {};
        }
    };

    return interact;
}

function loadApiModule({ responder, initialStorage = {} } = {}) {
    const source = fs.readFileSync(path.join(process.cwd(), 'js/api.js'), 'utf8');
    const storageState = new Map(Object.entries(initialStorage));
    const requests = [];

    class FakeFormData {
        constructor() {
            this.items = [];
        }

        append(name, value, filename) {
            this.items.push([String(name), value, filename]);
        }

        get(name) {
            const entry = this.items.find(([key]) => key === String(name));
            return entry ? entry[1] : null;
        }
    }

    class FakeXHR {
        constructor() {
            this.headers = {};
            this.listeners = {};
            this.responseText = '';
            this.status = 0;
            this.timeout = 0;
            this.uploadProgressListener = null;
            this.upload = {
                addEventListener: (type, listener) => {
                    if (type === 'progress') {
                        this.uploadProgressListener = listener;
                    }
                }
            };
        }

        addEventListener(type, listener) {
            this.listeners[type] = listener;
        }

        open(method, url) {
            this.method = method;
            this.url = url;
        }

        setRequestHeader(name, value) {
            this.headers[name] = value;
        }

        send(formData) {
            requests.push({
                method: this.method,
                url: this.url,
                headers: { ...this.headers },
                formData
            });

            const response = responder ? responder({
                method: this.method,
                url: this.url,
                headers: { ...this.headers },
                formData,
                requests
            }) : { status: 200, body: {} };

            if (response?.type === 'error') {
                this.listeners.error?.();
                return;
            }
            if (response?.type === 'timeout') {
                this.listeners.timeout?.();
                return;
            }
            if (response?.type === 'abort') {
                this.listeners.abort?.();
                return;
            }

            const progressSteps = Array.isArray(response?.progressSteps) ? response.progressSteps : [];
            const total = Number(response?.total || 0);
            progressSteps.forEach((loaded) => {
                this.uploadProgressListener?.({
                    lengthComputable: total > 0,
                    loaded,
                    total
                });
            });

            this.status = Number(response?.status || 200);
            this.responseText = typeof response?.body === 'string'
                ? response.body
                : JSON.stringify(response?.body ?? {});
            this.listeners.load?.();
        }
    }

    const localStorage = {
        getItem(key) {
            return storageState.has(key) ? storageState.get(key) : null;
        },
        setItem(key, value) {
            storageState.set(key, String(value));
        },
        removeItem(key) {
            storageState.delete(key);
        }
    };

    const sandbox = {
        console,
        XMLHttpRequest: FakeXHR,
        FormData: FakeFormData,
        window: {
            location: {
                pathname: '/index.html'
            },
            localStorage,
            crypto: {
                randomUUID() {
                    return 'upload_test_uuid_0001';
                }
            }
        },
        localStorage,
        setTimeout,
        clearTimeout
    };

    vm.runInNewContext(`${source}\nthis.__api__ = API;`, sandbox, { filename: 'js/api.js' });

    return {
        api: sandbox.__api__,
        requests,
        storageState
    };
}

function createEditorElements(overrides = {}) {
    return {
        'steps-list': createResettableContainer(),
        'step-ai-status': createElementStub({ textContent: '' }),
        'step-ai-meta': createElementStub({ textContent: '' }),
        'step-ai-log': createElementStub({ textContent: '' }),
        'step-ai-preview-summary': createElementStub({ textContent: '' }),
        'step-ai-preview-diff': createResettableContainer(),
        'step-ai-preview-list': createResettableContainer(),
        'step-ai-apply-mode': createElementStub({ value: 'replace' }),
        'btn-ai-step-apply': createElementStub({ disabled: true }),
        'subtitle-list': createResettableContainer(),
        'subtitle-language': createElementStub({ value: 'ja' }),
        'subtitle-start': createElementStub({ value: '0.0' }),
        'subtitle-end': createElementStub({ value: '1.5' }),
        'subtitle-text': createElementStub({ value: '' }),
        'timeline-ruler': createResettableContainer(),
        'timeline-tracks': createResettableContainer(),
        'timeline-seek': createElementStub(),
        'timeline-seek-label': createElementStub(),
        'btn-undo': createElementStub(),
        'btn-redo': createElementStub(),
        'selected-media-name': createElementStub(),
        'selected-media-summary': createElementStub(),
        'selected-media-type-label': createElementStub(),
        ...overrides
    };
}

function createEditorContext({ elements: elementOverrides = {}, apiCall, projectId = 77, apiOverrides = {} } = {}) {
    const elements = createEditorElements(elementOverrides);
    const requests = [];
    const api = {
        async call(endpoint, method = 'GET', payload) {
            requests.push({ endpoint, method, payload });
            if (apiCall) {
                return apiCall(endpoint, method, payload);
            }
            return [];
        },
        clearToken() {},
        setToken() {},
        async uploadFile() {
            return {};
        },
        async uploadChunkedFile() {
            return {};
        },
        ...apiOverrides
    };

    const { module, sandbox } = loadEditorModule({
        elements,
        globals: {
            API: api,
            Projects: {
                getCurrentProjectId() {
                    return projectId;
                }
            },
            interact: createInteractStub()
        }
    });

    return { module, elements, requests, sandbox };
}

// Auth.updateUserInfo がadministratorログイン時にMenudisplayとadministratorUI切替を行うことをconfirmationする。
test('Auth.updateUserInfo shows user info and admin-only controls', () => {
    const adminOnly = [createElementStub({ style: { display: 'none' } }), createElementStub({ style: { display: 'none' } })];
    const elements = {
        username: createElementStub(),
        'user-menu': createElementStub({ style: { display: 'none' } }),
        'notification-menu': createElementStub({ style: { display: 'none' } }),
        'login-container': createElementStub({ style: { display: 'flex' } }),
        __querySelectorAll: {
            '.admin-only': adminOnly
        }
    };

    const { module } = loadAuthModule({ elements });
    module.__test.__setCurrentUser({ id: 3, username: 'sample_admin', role: 'admin' });
    module.__test.updateUserInfo();

    assert.equal(elements.username.textContent, 'sample_admin');
    assert.equal(elements['user-menu'].style.display, 'block');
    assert.equal(elements['notification-menu'].style.display, 'block');
    assert.equal(elements['login-container'].style.display, 'none');
    assert.equal(adminOnly[0].style.display, 'block');
    assert.equal(module.isAdmin(), true);
    assert.equal(module.canEdit(), true);
    assert.equal(module.getUserId(), 3);
});

// Users.applyUserPermissions がadministrator以外をView専用Statusへ切り替えることをconfirmationする。
test('Users.applyUserPermissions locks the screen for non-admin roles', () => {
    const elements = {
        'users-readonly-note': createElementStub({ style: { display: 'none' } }),
        'btn-new-user': createElementStub({ style: { display: '' } }),
        'btn-save-user': createElementStub({ style: { display: '' } }),
        'btn-export-users-csv-template': createElementStub({ style: { display: '' } }),
        'btn-import-users-csv': createElementStub({ style: { display: '' } }),
        'user-username': createElementStub(),
        'user-email': createElementStub(),
        'user-fullname': createElementStub(),
        'user-department': createElementStub(),
        'user-departments': createElementStub(),
        'user-transfer-effective-date': createElementStub(),
        'user-role': createElementStub(),
        'user-password': createElementStub(),
        'btn-generate-password': createElementStub(),
        'btn-toggle-password': createElementStub()
    };

    const { module } = loadUsersModule({
        elements,
        globals: {
            Auth: createAuthStub({ isAdmin: false })
        }
    });

    module.__test.applyUserPermissions();

    assert.equal(elements['users-readonly-note'].style.display, 'block');
    assert.equal(elements['btn-new-user'].style.display, 'none');
    assert.equal(elements['btn-save-user'].style.display, 'none');
    assert.equal(elements['btn-export-users-csv-template'].style.display, 'none');
    assert.equal(elements['btn-import-users-csv'].style.display, 'none');
    assert.equal(elements['user-username'].disabled, true);
    assert.equal(elements['user-departments'].disabled, true);
    assert.equal(elements['btn-generate-password'].disabled, true);
});

// Users.saveUser が主所属と複数所属をまとめてSave payload に含めることをconfirmationする。
test('Users.saveUser includes primary and multiple department memberships', async () => {
    const requests = [];
    const elements = {
        'user-username': createElementStub({ value: 'multi_user' }),
        'user-email': createElementStub({ value: 'multi@example.local' }),
        'user-fullname': createElementStub({ value: '複数所属ユーザー' }),
        'user-department': createElementStub({ value: '5' }),
        'user-departments': createElementStub({ selectedOptions: [{ value: '2' }, { value: '5' }] }),
        'user-transfer-effective-date': createElementStub({ value: '2026-03-16' }),
        'user-role': createElementStub({ value: 'editor' }),
        'user-password': createElementStub({ value: '' }),
        'generated-password-text': createElementStub(),
        'generated-password-area': createElementStub({ style: { display: 'none' } }),
        'user-modal': createElementStub(),
        'toast-container': createElementStub({ insertAdjacentHTML() {} }),
        'users-list': createResettableContainer(),
        'no-users-message': createElementStub({ style: { display: 'none' } }),
        'filter-user-department': createElementStub(),
        'filter-username': createElementStub({ value: '' }),
        'filter-user-role': createElementStub({ value: '' })
    };

    const { module } = loadUsersModule({
        elements,
        globals: {
            Auth: createAuthStub({ isAdmin: true }),
            setTimeout() {
                return 0;
            },
            API: {
                async call(endpoint, method = 'GET', payload) {
                    requests.push({ endpoint, method, payload });
                    if (endpoint === 'users' && method === 'POST') {
                        return { message: 'ok' };
                    }
                    if (endpoint === 'departments') {
                        return [];
                    }
                    if (endpoint === 'users' && method === 'GET') {
                        return [];
                    }
                    return [];
                }
            }
        }
    });

    await module.__test.saveUser();

    const request = requests.find((entry) => entry.endpoint === 'users' && entry.method === 'POST');
    assert.ok(request, 'create request should be sent');
    assert.equal(request.payload.primary_department_id, '5');
    assert.deepEqual(Array.from(request.payload.department_ids), ['2', '5']);
    assert.equal(request.payload.department_id, '5');
});

// Departments.applyDepartmentPermissions がeditorにTask typeEditだけを許可することをconfirmationする。
test('Departments.applyDepartmentPermissions keeps task controls enabled for editors', () => {
    const elements = {
        'departments-readonly-note': createElementStub({ style: { display: 'none' } }),
        'btn-seed-hierarchy': createElementStub({ style: { display: '' } }),
        'btn-new-department': createElementStub({ style: { display: '' } }),
        'btn-new-approval-route': createElementStub({ style: { display: '' } }),
        'btn-save-company-approval-setting': createElementStub({ style: { display: '' } }),
        'btn-save-department': createElementStub({ style: { display: '' } }),
        'btn-add-approval-route-step': createElementStub({ style: { display: '' } }),
        'btn-save-approval-route': createElementStub({ style: { display: '' } }),
        'btn-export-departments-csv-template': createElementStub({ style: { display: '' } }),
        'btn-import-departments-csv': createElementStub({ style: { display: '' } }),
        'btn-new-task': createElementStub({ style: { display: 'none' } }),
        'btn-save-task': createElementStub({ style: { display: 'none' } }),
        'company-default-approval-required': createElementStub(),
        'department-name': createElementStub(),
        'department-parent': createElementStub(),
        'department-description': createElementStub(),
        'department-approval-route': createElementStub(),
        'approval-route-name': createElementStub(),
        'approval-route-description': createElementStub(),
        'approval-route-active': createElementStub(),
        'task-name': createElementStub(),
        'task-description': createElementStub()
    };

    const { module } = loadDepartmentsModule({
        elements,
        globals: {
            Auth: createAuthStub({ isAdmin: false, canEdit: true })
        }
    });

    module.__test.applyDepartmentPermissions();

    assert.equal(elements['departments-readonly-note'].style.display, 'block');
    assert.match(elements['departments-readonly-note'].textContent, /Task typeはeditorも/);
    assert.equal(elements['btn-new-department'].style.display, 'none');
    assert.equal(elements['btn-export-departments-csv-template'].style.display, 'none');
    assert.equal(elements['btn-import-departments-csv'].style.display, 'none');
    assert.equal(elements['btn-new-task'].style.display, '');
    assert.equal(elements['department-name'].disabled, true);
    assert.equal(elements['task-name'].disabled, false);
});

// Skills.applyCsvImportPermissions がCSV入出力をadministratorのみに限定することをconfirmationする。
test('Skills.applyCsvImportPermissions keeps CSV controls admin-only', () => {
    const elements = {
        'btn-export-skill-csv-template': createElementStub({ style: { display: 'none' }, disabled: true, ariaLabel: 'Skill CSV template output' }),
        'btn-import-skill-csv': createElementStub({ style: { display: 'none' }, disabled: true, ariaLabel: 'Skill CSV import' })
    };

    const adminModule = loadSkillsModule({
        elements,
        globals: {
            Auth: createAuthStub({ isAdmin: true, canEdit: true })
        }
    }).module;

    adminModule.__test.applyCsvImportPermissions();
    assert.equal(elements['btn-export-skill-csv-template'].style.display, '');
    assert.equal(elements['btn-import-skill-csv'].style.display, '');
    assert.equal(elements['btn-export-skill-csv-template'].disabled, false);
    assert.equal(elements['btn-import-skill-csv'].disabled, false);

    const viewerElements = {
        'btn-export-skill-csv-template': createElementStub({ style: { display: '' }, disabled: false, ariaLabel: 'Skill CSV template output' }),
        'btn-import-skill-csv': createElementStub({ style: { display: '' }, disabled: false, ariaLabel: 'Skill CSV import' })
    };

    const viewerModule = loadSkillsModule({
        elements: viewerElements,
        globals: {
            Auth: createAuthStub({ isAdmin: false, canEdit: true })
        }
    }).module;

    viewerModule.__test.applyCsvImportPermissions();
    assert.equal(viewerElements['btn-export-skill-csv-template'].style.display, '');
    assert.equal(viewerElements['btn-import-skill-csv'].style.display, '');
    assert.equal(viewerElements['btn-export-skill-csv-template'].disabled, true);
    assert.equal(viewerElements['btn-import-skill-csv'].disabled, true);
});

// Skills.getRelatedDepartmentScope が現在組織と親子組織をBatch input向けに正しく並べることをconfirmationする。
test('Skills.getRelatedDepartmentScope returns self parent and child departments in stable order', () => {
    const { module } = loadSkillsModule();
    const scope = module.__test.getRelatedDepartmentScope([
        { id: 1, name: '本部', parent_id: null },
        { id: 2, name: '製造部', parent_id: 1 },
        { id: 3, name: 'Assembly', parent_id: 2 },
        { id: 4, name: 'Inspection', parent_id: 2 },
        { id: 5, name: '検査', parent_id: 3 }
    ], 3, { includeParents: true, includeChildren: true });

    assert.equal(
        JSON.stringify(scope.map((row) => [row.id, row.relation, row.depth])),
        JSON.stringify([
            [3, 'self', 0],
            [2, 'parent', 1],
            [1, 'parent', 2],
            [5, 'child', 1]
        ])
    );
    assert.equal(module.__test.formatBulkRelationLabel('parent', 2), 'parent organization（2階層上）');
});

// Skills.resolveSkillDepartmentSelection がHuman resources development screenを開いた時に自組織を優先して選ぶことをconfirmationする。
test('Skills.resolveSkillDepartmentSelection prefers the current user department on initial open', () => {
    const { module } = loadSkillsModule();
    const selected = module.__test.resolveSkillDepartmentSelection(
        [
            { id: 9, name: 'Assembly' },
            { id: 20, name: 'Packaging' }
        ],
        '20',
        9,
        true
    );

    assert.equal(selected, '9');
});

// Skills.sanitizeBulkAcquiredCount がBatch inputセルの数値を安全に正規化することをconfirmationする。
test('Skills.sanitizeBulkAcquiredCount normalizes invalid values to non-negative integers', () => {
    const { module } = loadSkillsModule();

    assert.equal(module.__test.sanitizeBulkAcquiredCount('12'), 12);
    assert.equal(module.__test.sanitizeBulkAcquiredCount('-5'), 0);
    assert.equal(module.__test.sanitizeBulkAcquiredCount('abc'), 0);
});

// Skills.buildBulkSectionMarkup がlarge項目をグループdisplayのまま左固定できる rowSpan 付きで描画することをconfirmationする。
test('Skills.buildBulkSectionMarkup keeps grouped sticky category cells in bulk input markup', () => {
    const { module } = loadSkillsModule({
        globals: {
            Auth: createAuthStub({ canEdit: true })
        }
    });

    const markup = module.__test.buildBulkSectionMarkup({
        id: 9,
        name: 'Assembly',
        relation: 'self',
        depth: 0,
        status: 'ready',
        map: {
            title: 'Assembly スキルマップ',
            version_month: '2026-03',
            categories: [
                {
                    name: '切替作業',
                    items: [
                        { id: 101, name: '条subject切換', description: '', difficulty: 3, target_count: 3 },
                        { id: 102, name: '試験換装', description: '', difficulty: 4, target_count: 4 }
                    ]
                }
            ]
        },
        analytics: {
            users: [
                {
                    id: 201,
                    full_name: 'Demo Member',
                    department_name: 'Assembly',
                    skills: []
                }
            ]
        }
    });

    assert.match(markup, /rowspan="2"/);
    assert.equal((markup.match(/<td class="skill-bulk-sticky-category"/g) || []).length, 1);
    assert.match(markup, /切替作業/);
});

// Dashboard.renderDashboard が主要指標と一覧領域を描画することをconfirmationする。
test('Dashboard.renderDashboard populates summary and table sections', () => {
    const elements = {
        'ds-total-projects': createElementStub(),
        'ds-published-projects': createElementStub(),
        'ds-view-coverage-rate': createElementStub(),
        'ds-completion-rate': createElementStub(),
        'ds-avg-watch-seconds': createElementStub(),
        'ds-avg-quiz-score': createElementStub(),
        'dashboard-daily-list': createElementStub(),
        'dashboard-top-projects-body': createElementStub(),
        'dashboard-viewer-stats-body': createElementStub(),
        'dashboard-department-stats-body': createElementStub(),
        'dashboard-recent-events-body': createElementStub()
    };

    const { module } = loadDashboardModule({
        elements,
        globals: {
            Auth: createAuthStub({ isAdmin: true })
        }
    });

    module.__test.renderDashboard({
        summary: {
            total_projects: 12,
            published_projects: 8,
            view_coverage_rate: 76.5,
            completion_rate: 55.25,
            avg_watch_seconds: 88,
            avg_quiz_score: 91.2
        },
        daily_trend: [{ day: '2026-03-10', open_count: 5, complete_count: 2, completion_rate: 40, avg_quiz_score: 82.5 }],
        top_projects: [{ title: '安全Steps', department_name: '営業', open_count: 30, completion_rate: 66.6, avg_quiz_score: 93.2 }],
        viewer_stats: [{ viewer_label: '田中', open_count: 4, completion_rate: 75, avg_quiz_score: 88, last_activity_at: '2026-03-10 09:30:00' }],
        department_stats: [{ department_name: '営業', project_count: 5, open_count: 20, completion_rate: 70 }],
        recent_events: [{ created_at: '2026-03-10 10:00:00', viewer_label: '田中', event_type: 'quiz_submit', project_title: '安全Steps', score: 95 }]
    });

    assert.equal(elements['ds-total-projects'].textContent, '12');
    assert.equal(elements['ds-published-projects'].textContent, '8');
    assert.equal(elements['ds-view-coverage-rate'].textContent, '76.5%');
    assert.equal(elements['ds-completion-rate'].textContent, '55.3%');
    assert.equal(elements['ds-avg-watch-seconds'].textContent, '88s');
    assert.equal(elements['ds-avg-quiz-score'].textContent, '91.2点');
    assert.match(elements['dashboard-top-projects-body'].innerHTML, /安全Steps/);
    assert.match(elements['dashboard-recent-events-body'].innerHTML, /クイズ提出/);
    assert.equal(module.__test.formatEventValue({ event_type: 'quiz_submit', score: 80 }), '80.0点');
});

// PlanBoard の日付正規化と日width計算がgantt display向けに動作することをconfirmationする。
test('PlanBoard normalization fills missing dates and width breakpoints', () => {
    const { module } = loadPlanBoardModule();
    const normalized = module.__test.normalizePlan({
        title: '新規計画',
        status: 'blocked',
        created_at: '2026-03-01 09:00:00',
        due_date: ''
    });

    assert.equal(Number.isNaN(normalized._start?.getTime?.()), false);
    assert.equal(Number.isNaN(normalized._end?.getTime?.()), false);
    assert.equal(module.__test.defaultDurationDays('blocked'), 14);
    assert.equal(module.__test.computeDayWidth(20), 28);
    assert.equal(module.__test.computeDayWidth(80), 12);
    assert.equal(module.__test.computeDayWidth(160), 8);

    const sheet = module.__test.buildPlanListSheet([{ title: '新規計画', department_name: '営業', priority: 'high', status: 'planned' }]);
    assert.equal(sheet.name, '計画一覧');
    assert.equal(sheet.rows[2][0].value, 'Title');
    assert.equal(sheet.rows[3][0].value, '新規計画');
});

// NotificationBell の未読フィルタとバッジdisplayが通知画面に反映されることをconfirmationする。
test('NotificationBell renders unread filter and badge counts', () => {
    const elements = {
        'notification-menu': createElementStub({ style: { display: 'none' } }),
        'notification-count': createElementStub({ style: { display: 'none' } }),
        'notifications-page-table-body': createElementStub(),
        'notifications-page-empty': createElementStub({ style: { display: 'none' } }),
        'notification-page-filter': createElementStub({ value: 'unread' })
    };

    const { module } = loadNotificationsModule({
        elements,
        globals: {
            Auth: {
                getCurrentUser() {
                    return { id: 1, role: 'viewer' };
                }
            }
        }
    });

    module.__test.renderBadge(4);
    assert.equal(elements['notification-menu'].style.display, 'block');
    assert.equal(elements['notification-count'].style.display, 'inline-flex');
    assert.equal(elements['notification-count'].textContent, '4');

    module.__test.renderNotificationCenter([
        { id: 1, source: 'app', kind: 'approval_pending', title: '承認待ち', message: 'confirmationしてください', read_at: null, created_at: '2026-03-10 10:00:00' },
        { id: 2, source: 'learning', kind: 'learning_reminder', title: '学習期限', message: '受講してください', read_at: '2026-03-10 11:00:00', created_at: '2026-03-10 09:00:00' }
    ]);

    assert.match(elements['notifications-page-table-body'].innerHTML, /承認待ち/);
    assert.doesNotMatch(elements['notifications-page-table-body'].innerHTML, /学習期限/);
    assert.equal(module.__test.formatKind({ source: 'learning', kind: 'learning_reminder' }), '学習');
});

// SystemSettings のSummarydisplayとSTTフォーム反映がadministrator向けに正しく動くことをconfirmationする。
test('SystemSettings helpers render summary and populate STT fields', () => {
    const elements = {
        'system-settings-summary': createElementStub(),
        'system-openai-api-key': createElementStub(),
        'system-openai-stt-model': createElementStub(),
        'system-openai-stt-endpoint': createElementStub(),
        'system-local-stt-model': createElementStub(),
        'system-local-stt-compute-type': createElementStub(),
        'system-faster-whisper-command': createElementStub(),
        'system-whisper-cli-command': createElementStub(),
        'system-local-translation-command': createElementStub(),
        'system-settings-container': createElementStub({ style: { display: 'block' } }),
        'nav-system-settings': createElementStub({ classList: { add() {}, remove() {} } })
    };

    const { module } = loadSystemSettingsModule({
        elements,
        globals: {
            Auth: createAuthStub({ isAdmin: true })
        }
    });
    module.__test.renderSummary({
        config_source: 'local',
        app_url: 'http://localhost/app',
        app_base_path: '/app',
        allowed_origins: '*',
        upload_dir: '/tmp/uploads',
        local_config_path: '/tmp/config.local.php',
        sso_metadata_url: 'http://localhost/meta',
        sso_acs_url: 'http://localhost/acs'
    });
    module.__test.fillSttForm({
        openai_api_key: 'sk-test',
        openai_stt_model: 'gpt-4o-transcribe',
        openai_stt_endpoint: 'https://example.local/stt',
        local_stt_model: 'small',
        local_stt_compute_type: 'int8',
        faster_whisper_command: 'python3 scripts/local_stt_faster_whisper.py',
        whisper_cli_command: 'whisper',
        local_translation_command: 'python3 scripts/local_translate_subtitles.py'
    });

    assert.match(elements['system-settings-summary'].innerHTML, /設定ソース/);
    assert.match(elements['system-settings-summary'].innerHTML, /http:\/\/localhost\/app/);
    assert.equal(elements['system-openai-api-key'].value, 'sk-test');
    assert.equal(elements['system-openai-stt-model'].value, 'gpt-4o-transcribe');
    assert.equal(elements['system-openai-stt-endpoint'].value, 'https://example.local/stt');
    assert.equal(elements['system-local-stt-model'].value, 'small');
    assert.equal(elements['system-local-stt-compute-type'].value, 'int8');
    assert.equal(elements['system-faster-whisper-command'].value, 'python3 scripts/local_stt_faster_whisper.py');
    assert.equal(elements['system-whisper-cli-command'].value, 'whisper');
    assert.equal(elements['system-local-translation-command'].value, 'python3 scripts/local_translate_subtitles.py');
    assert.equal(module.__test.canUse(), true);
});

// Projects のVisibilityヘルパーが特定組織のsubject数displayと入力欄の切替を正しく行うことをconfirmationする。
test('Projects visibility helpers handle selected departments', () => {
    const elements = {
        'project-visibility': createElementStub({ value: 'selected_departments' }),
        'project-access-users-group': createElementStub({ style: { display: 'none' } }),
        'project-access-users': createElementStub({ disabled: false }),
        'project-access-departments-group': createElementStub({ style: { display: 'none' } }),
        'project-access-departments': createElementStub({ disabled: false })
    };

    const { module } = loadProjectsModule({ elements });

    assert.equal(
        module.__test.formatProjectVisibility({ visibility: 'selected_departments', access_department_count: 2 }),
        'specific organization 2 departments'
    );

    module.__test.syncProjectAccessUserFieldVisibility();
    assert.equal(elements['project-access-users-group'].style.display, 'none');
    assert.equal(elements['project-access-departments-group'].style.display, 'block');
    assert.equal(elements['project-access-departments'].disabled, false);

    elements['project-visibility'].value = 'selected_users';
    module.__test.syncProjectAccessUserFieldVisibility();
    assert.equal(elements['project-access-users-group'].style.display, 'block');
    assert.equal(elements['project-access-departments-group'].style.display, 'none');
});

// knowledge.js のVisibilityヘルパーが特定組織のsubject数displayと入力欄の切替を正しく行うことをconfirmationする。
test('Knowledge visibility helpers handle selected departments', () => {
    const elements = {
        'knowledge-visibility': createElementStub({ value: 'selected_departments' }),
        'knowledge-access-users-group': createElementStub({ hidden: true }),
        'knowledge-access-users': createElementStub({ disabled: false }),
        'knowledge-access-departments-group': createElementStub({ hidden: true }),
        'knowledge-access-departments': createElementStub({ disabled: false })
    };

    const { hooks } = loadKnowledgeHooks({ elements });
    hooks.__setCurrentUser({ role: 'editor' });

    assert.equal(
        hooks.formatVisibilityLabel({ visibility: 'selected_departments', access_department_count: 3 }),
        'specific organization 3 departments'
    );

    hooks.syncAccessUserFieldVisibility();
    assert.equal(elements['knowledge-access-users-group'].hidden, true);
    assert.equal(elements['knowledge-access-departments-group'].hidden, false);
    assert.equal(elements['knowledge-access-departments'].disabled, false);

    elements['knowledge-visibility'].value = 'selected_users';
    hooks.syncAccessUserFieldVisibility();
    assert.equal(elements['knowledge-access-users-group'].hidden, false);
    assert.equal(elements['knowledge-access-departments-group'].hidden, true);
});

test('Knowledge attachment preview helpers classify common inline viewer formats', () => {
    const { hooks } = loadKnowledgeHooks();

    assert.equal(hooks.getAttachmentExtension({ file_name: 'movie.MOV' }), 'mov');
    assert.equal(hooks.getAttachmentExtension({ file_path: '/uploads/knowledge_assets/asset_4/report.final.xlsx?download=1' }), 'xlsx');
    assert.equal(hooks.getAttachmentPreviewKind({ file_name: 'movie.MOV', mime_type: 'video/quicktime' }), 'video');
    assert.equal(hooks.getAttachmentPreviewKind({ file_name: 'photo.HEIC', mime_type: 'image/heic' }), 'image');
    assert.equal(hooks.getAttachmentPreviewKind({ file_name: 'sheet.xlsx', mime_type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }), 'spreadsheet');
    assert.equal(hooks.getAttachmentPreviewKind({ mime_type: 'application/vnd.ms-excel' }), 'spreadsheet');
    assert.equal(hooks.getAttachmentPreviewKind({ file_name: 'manual.docx', mime_type: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' }), 'docx');
    assert.equal(hooks.getAttachmentPreviewKind({ file_name: 'slides.pptx', mime_type: 'application/vnd.openxmlformats-officedocument.presentationml.presentation' }), 'pptx');
    assert.equal(hooks.getAttachmentPreviewKind({ file_name: 'guide.pdf', mime_type: 'application/pdf' }), 'pdf');
    assert.deepEqual(
        Array.from(hooks.getAttachmentKindsFromAsset({
            attachment_extensions: 'xlsx,pdf,png,pdf',
            attachment_mime_types: 'application/pdf,image/png'
        })),
        ['spreadsheet', 'pdf', 'image']
    );
});

test('Knowledge recommendations only allow company-wide or current department items', () => {
    const { hooks } = loadKnowledgeHooks();

    hooks.__setCurrentUser({
        id: 9,
        username: 'editor01',
        role: 'editor',
        primary_department_id: 4,
        department_ids: [4, 7]
    });

    assert.deepEqual(Array.from(hooks.getCurrentUserDepartmentIds()), ['4', '7']);
    assert.equal(hooks.isRecommendationAllowedByScope({ visibility: 'company', department_id: 99 }), true);
    assert.equal(hooks.isRecommendationAllowedByScope({ visibility: 'department', department_id: 4 }), true);
    assert.equal(hooks.isRecommendationAllowedByScope({ visibility: 'department', department_id: 11 }), false);
    assert.equal(hooks.isRecommendationAllowedByScope({ visibility: 'selected_users', department_id: 4 }), false);
    assert.equal(hooks.isRecommendationAllowedByScope({ visibility: 'selected_departments', department_id: 4 }), false);
});

test('Projects task picker only keeps task types for the selected department', async () => {
    const elements = {
        'project-task': createElementStub()
    };

    const { module } = loadProjectsModule({
        elements,
        globals: {
            API: {
                async call(endpoint) {
                    assert.equal(endpoint, 'departments/2/tasks');
                    return [
                        { id: 9, department_id: 2, name: '検品' },
                        { id: 10, department_id: 5, name: '他Departmentタスク' },
                        { id: 11, department_id: 2, name: '梱包' }
                    ];
                }
            }
        }
    });

    await module.__test.loadTasksForProject('2', '11');

    assert.deepEqual(
        elements['project-task'].options.map((option) => [String(option.value), option.textContent, !!option.selected]),
        [
            ['9', '検品', false],
            ['11', '梱包', true]
        ]
    );
});

// Projects.buildProjectPayloadFromForm がSave時にDefault languageとEdit中languageを含めることをconfirmationする。
test('Projects project payload includes default and current content languages', () => {
    const elements = {
        'project-title': createElementStub({ value: 'Safety manual' }),
        'project-description': createElementStub({ value: 'English description' }),
        'project-department': createElementStub({ value: '2' }),
        'project-task': createElementStub({ value: '9' }),
        'project-default-language': createElementStub({ value: 'ja' }),
        'project-visibility': createElementStub({ value: 'department' }),
        'project-access-users': createElementStub({ selectedOptions: [] }),
        'project-access-departments': createElementStub({ selectedOptions: [] }),
        'project-status': createElementStub({ value: 'draft' }),
        'project-tags': createElementStub({ value: 'safety,training' }),
        'project-is-template': createElementStub({ checked: false }),
        'project-template-category': createElementStub({ value: '' }),
        'project-approval-required': createElementStub({ checked: false }),
        'project-detailed-description': createElementStub({ value: '<p>detail</p>' })
    };

    const { module } = loadProjectsModule({ elements });
    const payload = module.__test.buildProjectPayloadFromForm();

    assert.equal(payload.default_language, 'ja');
    assert.equal(payload.content_language_code, 'en');
    assert.equal(payload.department_id, '2');
    assert.equal(payload.task_type_id, '9');
});

// knowledge.js の buildAssetPayloadFromForm がSave時にDefault languageとEdit中languageを含めることをconfirmationする。
test('Knowledge task picker only keeps task types for the selected department', async () => {
    const elements = {
        'knowledge-task-type': createElementStub()
    };

    const { hooks } = loadKnowledgeHooks({
        elements,
        globals: {
            API: {
                async call(endpoint) {
                    assert.equal(endpoint, 'departments/4/tasks');
                    return [
                        { id: 12, department_id: 4, name: '立上げ' },
                        { id: 13, department_id: 9, name: '他Departmentタスク' },
                        { id: 14, department_id: 4, name: '点検' }
                    ];
                }
            }
        }
    });

    await hooks.loadKnowledgeTasksForDepartment('4', '12');

    assert.deepEqual(
        elements['knowledge-task-type'].options.map((option) => [String(option.value), option.textContent, !!option.selected]),
        [
            ['12', '立上げ', true],
            ['14', '点検', false]
        ]
    );
});

test('Knowledge department tree hides organizations with zero matching assets', () => {
    const elements = {
        'knowledge-directory-panel': createElementStub({ style: {} }),
        'knowledge-department-tree': createElementStub(),
        'knowledge-tree-selection-label': createElementStub()
    };

    const { hooks } = loadKnowledgeHooks({ elements });
    hooks.__setState({
        departments: [
            { id: 4, name: '工程管理部', parent_id: null },
            { id: 15, name: 'Help', parent_id: null },
            { id: 24, name: '工程管理', parent_id: null }
        ],
        assets: [
            { id: 1, department_id: 15, title: 'Help資産' }
        ],
        selectedDepartmentId: ''
    });

    hooks.renderDepartmentTree();

    assert.equal(elements['knowledge-directory-panel'].style.display, 'block');
    assert.equal(elements['knowledge-department-tree'].children.length, 1);
    assert.match(elements['knowledge-department-tree'].children[0].innerHTML, /Help/);
});

test('Knowledge asset payload includes default and current content languages', () => {
    const elements = {
        'knowledge-title': createElementStub({ value: 'Knowledge note' }),
        'knowledge-type': createElementStub({ value: 'document' }),
        'knowledge-status': createElementStub({ value: 'published' }),
        'knowledge-visibility': createElementStub({ value: 'department' }),
        'knowledge-default-language': createElementStub({ value: 'ja' }),
        'knowledge-access-users': createElementStub({ selectedOptions: [] }),
        'knowledge-access-departments': createElementStub({ selectedOptions: [] }),
        'knowledge-department': createElementStub({ value: '4' }),
        'knowledge-task-type': createElementStub({ value: '12' }),
        'knowledge-linked-project': createElementStub({ value: '30' }),
        'knowledge-tags': createElementStub({ value: 'ops,qa' }),
        'knowledge-summary': createElementStub({ value: 'English summary' }),
        'knowledge-body': createElementStub({ value: '<p>body</p>' }),
        'knowledge-body-editor': createElementStub({ innerHTML: '<p>body</p>' })
    };

    const { hooks } = loadKnowledgeHooks({ elements });
    const payload = hooks.buildAssetPayloadFromForm();

    assert.equal(payload.default_language, 'ja');
    assert.equal(payload.content_language_code, 'en');
    assert.equal(payload.department_id, '4');
    assert.equal(payload.linked_project_id, '30');
});

test('Knowledge saveAsset uploads a selected attachment in the same flow and stays in edit mode', async () => {
    class FakeFormData {
        constructor() {
            this.values = new Map();
        }

        append(key, value) {
            this.values.set(key, value);
        }

        get(key) {
            return this.values.get(key);
        }
    }

    const attachmentFile = {
        name: 'guide.pdf',
        size: 2048,
        type: 'application/pdf'
    };
    const elements = {
        'knowledge-title': createElementStub({ value: 'Knowledge note' }),
        'knowledge-type': createElementStub({ value: 'document' }),
        'knowledge-status': createElementStub({ value: 'published' }),
        'knowledge-visibility': createElementStub({ value: 'department' }),
        'knowledge-default-language': createElementStub({ value: 'en' }),
        'knowledge-current-language-label': createElementStub(),
        'knowledge-current-language-help': createElementStub(),
        'knowledge-access-users': createElementStub({ selectedOptions: [] }),
        'knowledge-access-departments': createElementStub({ selectedOptions: [] }),
        'knowledge-access-users-group': createElementStub({ hidden: true }),
        'knowledge-access-departments-group': createElementStub({ hidden: true }),
        'knowledge-department': createElementStub({ value: '4' }),
        'knowledge-task-type': createElementStub({ value: '12' }),
        'knowledge-linked-project': createElementStub({ value: '30' }),
        'knowledge-tags': createElementStub({ value: 'ops,qa' }),
        'knowledge-summary': createElementStub({ value: 'English summary' }),
        'knowledge-body': createElementStub({ value: '<p>body</p>' }),
        'knowledge-body-editor': createElementStub({ innerHTML: '<p>body</p>' }),
        'knowledge-attachment-file': createElementStub({ files: [attachmentFile] }),
        'knowledge-attachment-upload': createElementStub(),
        'knowledge-attachment-note': createElementStub(),
        'knowledge-attachment-list': createElementStub(),
        'knowledge-browser-screen': createElementStub({ hidden: true }),
        'knowledge-view-screen': createElementStub({ hidden: true }),
        'knowledge-editor-screen': createElementStub({ hidden: false }),
        'knowledge-editor-screen-title': createElementStub(),
        'knowledge-view-empty': createElementStub(),
        'knowledge-view-card': createElementStub(),
        'knowledge-view-edit': createElementStub(),
        'knowledge-view-screen-title': createElementStub(),
        'knowledge-view-kicker': createElementStub(),
        'knowledge-view-title': createElementStub(),
        'knowledge-view-summary': createElementStub(),
        'knowledge-view-body': createElementStub(),
        'knowledge-view-chips': createElementStub(),
        'knowledge-view-meta': createElementStub(),
        'knowledge-view-tags': createElementStub(),
        'knowledge-view-attachments-section': createElementStub({ hidden: true }),
        'knowledge-view-attachments': createElementStub(),
        'knowledge-recommendations-section': createElementStub({ hidden: true }),
        'knowledge-recommendation-list': createElementStub(),
        'knowledge-related-project-section': createElementStub({ hidden: true }),
        'knowledge-related-project-card': createElementStub(),
        'knowledge-asset-list': createElementStub(),
        'knowledge-list-count': createElementStub(),
        'knowledge-filter-summary': createElementStub()
    };
    const requests = [];
    const uploadRequests = [];
    const savedAsset = {
        id: 10,
        title: 'Knowledge note',
        asset_type: 'document',
        status: 'published',
        visibility: 'department',
        department_id: '4',
        task_type_id: '12',
        linked_project_id: '30',
        tags: 'ops,qa',
        summary: 'English summary',
        body_markdown: '<p>body</p>',
        default_language: 'en',
        content_language: 'en',
        available_languages: ['ja', 'en'],
        access_user_ids: [],
        access_department_ids: [],
        attachments: [
            {
                id: 501,
                file_name: 'guide.pdf',
                file_path: '/uploads/knowledge_assets/asset_10/guide.pdf',
                file_size: 2048,
                created_at: '2026-03-17 10:00:00'
            }
        ]
    };

    const { hooks } = loadKnowledgeHooks({
        elements,
        globals: {
            FormData: FakeFormData,
            API: {
                async call(endpoint, method = 'GET', payload = null) {
                    requests.push({ endpoint, method, payload });
                    if (endpoint === 'knowledge' && method === 'POST') {
                        return { id: 10 };
                    }
                    if (endpoint === 'knowledge/10' && method === 'GET') {
                        return savedAsset;
                    }
                    if (endpoint === 'knowledge' && method === 'GET') {
                        return [];
                    }
                    if (endpoint === 'projects' && method === 'GET') {
                        return [];
                    }
                    return [];
                },
                clearToken() {},
                setToken() {},
                async uploadFile(endpoint, formData) {
                    uploadRequests.push({
                        endpoint,
                        assetId: formData.get('asset_id'),
                        fileName: formData.get('file')?.name || ''
                    });
                    return {};
                }
            }
        }
    });
    hooks.__setCurrentUser({ id: 3, username: 'sample_admin', role: 'admin', department_id: 4 });

    await hooks.saveAsset({ stayOnEditor: true, syncRoute: false });

    assert.deepEqual(
        requests.map((request) => `${request.method}:${request.endpoint}`),
        ['POST:knowledge', 'GET:knowledge/10', 'GET:knowledge', 'GET:projects', 'GET:departments/4/tasks']
    );
    assert.deepEqual(uploadRequests, [{
        endpoint: 'knowledge-files',
        assetId: 10,
        fileName: 'guide.pdf'
    }]);
    assert.equal(elements['knowledge-editor-screen'].hidden, false);
    assert.equal(elements['knowledge-view-screen'].hidden, true);
    assert.equal(elements['knowledge-attachment-file'].value, '');
    assert.equal(elements['knowledge-attachment-list'].children[0].innerHTML.includes('guide.pdf'), true);
});

// Editor.renderSubtitles がSubtitles一覧を開始時刻順に描画することをconfirmationする。
test('Editor.renderSubtitles sorts subtitle rows by start time', () => {
    const { module, elements } = createEditorContext();
    module.__test.__setState({
        mediaList: [{ id: 1, file_type: 'video', file_name: 'clip.mp4', duration: 20 }],
        selectedMediaId: 1,
        subtitleList: [
            { id: 2, language_code: 'en', start_time: 12, end_time: 15, subtitle_text: 'Later' },
            { id: 1, language_code: 'ja', start_time: 1, end_time: 3, subtitle_text: 'First' }
        ]
    });

    module.__test.renderSubtitles();

    assert.equal(elements['subtitle-list'].children.length, 2);
    assert.match(elements['subtitle-list'].children[0].textContent, /^ja 0:01-0:03 First$/);
    assert.match(elements['subtitle-list'].children[1].textContent, /^en 0:12-0:15 Later$/);
});

// Editor.selectSubtitle が選択したSubtitlesをフォームへ反映し、選択Statusを保持することをconfirmationする。
test('Editor.selectSubtitle fills the subtitle form for the selected row', () => {
    const { module, elements } = createEditorContext();
    module.__test.__setState({
        mediaList: [{ id: 1, file_type: 'video', file_name: 'clip.mp4', duration: 20 }],
        selectedMediaId: 1,
        subtitleList: [
            { id: 10, language_code: 'ja', start_time: 2.2, end_time: 4.8, subtitle_text: 'confirmationしてください' }
        ]
    });

    module.__test.selectSubtitle(10);

    assert.equal(elements['subtitle-start'].value, '2.2');
    assert.equal(elements['subtitle-end'].value, '4.8');
    assert.equal(elements['subtitle-text'].value, 'confirmationしてください');
    assert.equal(elements['subtitle-language'].value, 'ja');
    assert.equal(module.__test.__getState().selectedSubtitleId, 10);
    assert.equal(elements['timeline-tracks'].children.length, 3);
});

// Editor.saveSubtitleFromForm がend時刻の補正を行い、作成後に開始時刻順へ並べ直すことをconfirmationする。
test('Editor.saveSubtitleFromForm normalizes invalid end times and keeps subtitles sorted', async () => {
    const { module, elements, requests } = createEditorContext({
        apiCall(endpoint, method, payload) {
            if (endpoint === 'subtitles' && method === 'POST') {
                return { id: 33, ...payload };
            }
            return [];
        }
    });
    module.__test.__setState({
        mediaList: [{ id: 1, file_type: 'video', file_name: 'clip.mp4', duration: 20 }],
        selectedMediaId: 1,
        subtitleList: [
            { id: 99, language_code: 'ja', start_time: 8, end_time: 10, subtitle_text: '後ろ' }
        ]
    });
    elements['subtitle-language'].value = 'ja';
    elements['subtitle-start'].value = '5.0';
    elements['subtitle-end'].value = '4.0';
    elements['subtitle-text'].value = '追加Subtitles';

    await module.__test.saveSubtitleFromForm();

    assert.equal(requests.length, 1);
    assert.equal(requests[0].endpoint, 'subtitles');
    assert.equal(requests[0].method, 'POST');
    assert.equal(requests[0].payload.end_time, 6.5);
    assert.deepEqual(
        module.__test.__getState().subtitleList.map((subtitle) => subtitle.id),
        [33, 99]
    );
    assert.equal(module.__test.__getState().selectedSubtitleId, 33);
});

// Editor.runAiProcedureAnalysis が動画優先でAI解析APIを呼び、StepsとSubtitlesを反映することをconfirmationする。
test('Editor.runAiProcedureAnalysis requests AI draft generation and updates step/subtitle lists', async () => {
    const { module, elements, requests } = createEditorContext({
        apiCall(endpoint, method, payload) {
            if (endpoint === 'ai-procedure/77/project' && method === 'POST') {
                return {
                    step_count: 2,
                    subtitle_count: 2,
                    steps: [
                        { id: 501, step_time: 1.0, step_text: '最初にsubjectをconfirmationする' },
                        { id: 502, step_time: 6.5, step_text: '次に設定を反映する' }
                    ],
                    subtitles: [
                        { id: 601, language_code: 'ja', start_time: 1.0, end_time: 3.1, subtitle_text: '最初にsubjectをconfirmationする' },
                        { id: 602, language_code: 'ja', start_time: 6.5, end_time: 9.0, subtitle_text: '次に設定を反映する' }
                    ]
                };
            }
            return [];
        }
    });
    module.__test.__setState({
        mediaList: [
            { id: 1, file_type: 'image', file_name: 'still.png', duration: 10 },
            { id: 2, file_type: 'video', file_name: 'clip.mp4', duration: 15 }
        ],
        selectedMediaId: 1,
        stepsList: [],
        subtitleList: []
    });
    elements['subtitle-language'].value = 'ja';

    const response = await module.__test.runAiProcedureAnalysis({ overwriteSteps: true });

    assert.equal(requests.length, 1);
    assert.equal(requests[0].endpoint, 'ai-procedure/77/project');
    assert.equal(requests[0].method, 'POST');
    assert.equal(requests[0].payload.media_id, 2);
    assert.equal(requests[0].payload.language_code, 'ja');
    assert.equal(requests[0].payload.overwrite_steps, true);
    assert.equal(response.step_count, 2);
    assert.equal(module.__test.__getState().stepsList.length, 2);
    assert.equal(module.__test.__getState().subtitleList.length, 2);
    assert.match(elements['steps-list'].children[0].innerHTML, /最初にsubjectをconfirmationする/);
});

// Editor.runAiProcedurePreview / applyAiProcedurePreview がプレビュー→反映の順でAPIを呼ぶことをconfirmationする。
test('Editor AI preview flow renders candidates then applies by analysis id', async () => {
    const { module, elements, requests } = createEditorContext({
        apiCall(endpoint, method, payload) {
            if (endpoint === 'ai-procedure/77/preview' && method === 'POST') {
                return {
                    success: true,
                    analysis_id: 9001,
                    video_type: 'desktop_operation',
                    analysis_mode: 'screen_driven',
                    status: 'ok',
                    can_apply: true,
                    pipeline_route: 'B:speech+visual',
                    step_count: 2,
                    review_candidate_count: 1,
                    subtitle_count: 1,
                    main_steps: [
                        { step_time: 1.2, title: 'subject画面を開く', description: 'subject画面をdisplayしてsubjectを選択します。', confidence: 0.82, source_mode: 'screen_driven', requires_review: 0 },
                        { step_time: 6.0, title: 'ContentをSaveする', description: '入力ContentをconfirmationしてSaveします。', confidence: 0.78, source_mode: 'mixed', requires_review: 0 }
                    ],
                    review_candidates: [
                        { step_time: 9.2, title: '操作subjectをconfirmationする', description: 'UI根拠不足', confidence: 0.37, source_mode: 'mixed', requires_review: 1, review_reasons: ['low_confidence', 'insufficient_ui_evidence'] }
                    ],
                    subtitle_candidates: [
                        { start: 1.2, end: 2.8, text: 'subject画面を開きます' }
                    ],
                    logs: {
                        audio: { source: 'stt', segment_count: 4, filtered_count: 3, excluded_count: 1 }
                    }
                };
            }
            if (endpoint === 'ai-procedure/77/apply' && method === 'POST') {
                return {
                    success: true,
                    step_count: 2,
                    subtitle_count: 1,
                    steps: [
                        { id: 1, step_time: 1.2, step_text: 'subject画面を開く：subject画面をdisplayしてsubjectを選択します。', ai_title: 'subject画面を開く', ai_description: 'subject画面をdisplayしてsubjectを選択します。', ai_requires_review: 0 },
                        { id: 2, step_time: 6.0, step_text: 'ContentをSaveする：入力ContentをconfirmationしてSaveします。', ai_title: 'ContentをSaveする', ai_description: '入力ContentをconfirmationしてSaveします。', ai_requires_review: 1 }
                    ],
                    subtitles: [
                        { id: 10, language_code: 'ja', start_time: 1.2, end_time: 2.8, subtitle_text: 'subject画面を開きます' }
                    ]
                };
            }
            return [];
        }
    });

    module.__test.__setState({
        mediaList: [
            { id: 2, file_type: 'video', file_name: 'clip.mp4', duration: 15 }
        ],
        selectedMediaId: 2,
        stepsList: [{ id: 99, step_time: 0.4, step_text: '既存Steps' }],
        subtitleList: []
    });
    elements['subtitle-language'].value = 'ja';
    elements['step-ai-apply-mode'].value = 'append';

    const preview = await module.__test.runAiProcedurePreview();
    assert.equal(preview.analysis_id, 9001);
    assert.match(elements['step-ai-preview-summary'].textContent, /main steps 2/);
    assert.match(elements['step-ai-preview-summary'].textContent, /needs review 1/);
    assert.equal(elements['btn-ai-step-apply'].disabled, false);

    const applied = await module.__test.applyAiProcedurePreview();
    assert.equal(applied.step_count, 2);
    assert.equal(requests[0].endpoint, 'ai-procedure/77/preview');
    assert.equal(requests[1].endpoint, 'ai-procedure/77/apply');
    assert.equal(requests[1].payload.analysis_id, 9001);
    assert.equal(requests[1].payload.apply_mode, 'append');
    assert.equal(module.__test.__getState().stepsList.length, 2);
    assert.equal(module.__test.__getState().subtitleList.length, 1);
});

// Editor.runAiProcedurePreview が insufficient_evidence の場合に自動反映を無効化することをconfirmationする。
test('Editor AI preview disables apply when status is insufficient_evidence', async () => {
    const { module, elements, requests } = createEditorContext({
        apiCall(endpoint, method) {
            if (endpoint === 'ai-procedure/77/preview' && method === 'POST') {
                return {
                    success: true,
                    analysis_id: 9010,
                    video_type: 'desktop_operation',
                    analysis_mode: 'screen_driven',
                    status: 'insufficient_evidence',
                    message: 'Reliable steps could not be generated automatically because the UI wording and operation targets did not provide enough evidence.',
                    can_apply: false,
                    step_count: 0,
                    review_candidate_count: 1,
                    main_steps: [],
                    review_candidates: [
                        { step_time: 4.0, title: 'subject画面をconfirmationする', description: 'UI文言が不足', confidence: 0.32, requires_review: 1 }
                    ],
                    subtitle_candidates: []
                };
            }
            return [];
        }
    });

    module.__test.__setState({
        mediaList: [{ id: 2, file_type: 'video', file_name: 'clip.mp4', duration: 15 }],
        selectedMediaId: 2,
        stepsList: []
    });

    await module.__test.runAiProcedurePreview();
    assert.equal(requests[0].endpoint, 'ai-procedure/77/preview');
    assert.equal(elements['btn-ai-step-apply'].disabled, true);
    assert.match(elements['step-ai-preview-summary'].textContent, /main steps 0/);
    assert.match(elements['step-ai-preview-summary'].textContent, /needs review 1/);
});

// Editor.runRealStt が選択中が画像でも最初の動画へフォールバックしてSTTを実行することをconfirmationする。
test('Editor.runRealStt falls back to the first video media when needed', async () => {
    const { module, elements, requests } = createEditorContext({
        apiCall(endpoint, method, payload) {
            if (endpoint === 'stt/77/project' && method === 'POST') {
                return [
                    { id: 201, language_code: payload.language_code, start_time: 0, end_time: 2, subtitle_text: '自動Subtitles' }
                ];
            }
            return [];
        }
    });
    module.__test.__setState({
        mediaList: [
            { id: 1, file_type: 'image', file_name: 'still.png', duration: 10 },
            { id: 2, file_type: 'video', file_name: 'clip.mp4', duration: 12 }
        ],
        selectedMediaId: 1,
        subtitleList: []
    });
    elements['subtitle-language'].value = 'en';

    await module.__test.runRealStt();

    assert.equal(requests.length, 1);
    assert.equal(requests[0].endpoint, 'stt/77/project');
    assert.equal(requests[0].payload.media_id, 2);
    assert.equal(requests[0].payload.language_code, 'en');
    assert.equal(module.__test.__getState().subtitleList[0].subtitle_text, '自動Subtitles');
    assert.equal(module.__test.__getState().selectedSubtitleId, null);
});

// Editor.uploadMedia が動画で分割Uploadを使い、progressバーをupdateして完了後にUIを戻すことをconfirmationする。
test('Editor.uploadMedia uses chunked upload for video files and restores the upload UI', async () => {
    const progressBar = createElementStub({ style: { width: '0%' }, textContent: '' });
    const uploadProgress = createElementStub({ style: { display: 'none' } });
    const uploadForm = createElementStub({
        resetCalled: false,
        reset() {
            this.resetCalled = true;
        }
    });
    const fileInput = createElementStub({ disabled: false });
    const submitButton = createElementStub({ disabled: false });

    const { module } = createEditorContext({
        elements: {
            'upload-progress': uploadProgress,
            'media-file': fileInput,
            'media-upload-form': uploadForm,
            __querySelector: {
                '#upload-progress .progress-bar': progressBar,
                '#media-upload-form button[type="submit"]': submitButton
            }
        },
        apiOverrides: {
            async uploadChunkedFile(endpoint, file, payload, onProgress) {
                assert.equal(endpoint, 'media');
                assert.equal(file.name, 'training.mp4');
                assert.equal(payload.project_id, 77);
                onProgress(35);
                onProgress(100);
                return {
                    id: 501,
                    file_name: file.name,
                    file_type: 'video',
                    file_path: '/uploads/project_77/training.mp4',
                    duration: 12
                };
            }
        }
    });

    module.__test.__setState({ mediaList: [] });
    await module.__test.uploadMedia({
        name: 'training.mp4',
        type: 'video/mp4',
        size: 12 * 1024 * 1024
    });

    assert.equal(uploadForm.resetCalled, true);
    assert.equal(uploadProgress.style.display, 'none');
    assert.equal(progressBar.style.width, '0%');
    assert.equal(progressBar.textContent, '');
    assert.equal(fileInput.disabled, false);
    assert.equal(submitButton.disabled, false);
    assert.equal(module.__test.__getState().mediaList[0].id, 501);
});

test('Editor media edit helpers compute edited timeline durations with slow and freeze segments', () => {
    const { module } = createEditorContext();
    const media = {
        id: 1,
        file_type: 'video',
        file_name: 'clip.mp4',
        duration: 10,
        source_duration: 10,
        edit_plan_json: JSON.stringify({
            version: 1,
            segments: [
                { kind: 'source', source_start: 0, source_end: 4, playback_rate: 1 },
                { kind: 'source', source_start: 4, source_end: 6, playback_rate: 0.5 },
                { kind: 'freeze', source_time: 6, duration: 2 }
            ]
        })
    };

    const timeline = module.__test.getMediaTimelineSegments(media);

    assert.equal(timeline.length, 3);
    assert.equal(module.__test.getMediaEditedDuration(media), 10);
    assert.equal(timeline[1].timeline_start, 4);
    assert.equal(timeline[1].timeline_end, 8);
    assert.equal(timeline[2].timeline_start, 8);
    assert.equal(timeline[2].timeline_end, 10);

    const mapping = module.__test.getPlaybackMappingAtEditedTime(media, 5);
    assert.equal(mapping.freeze, false);
    assert.equal(mapping.playbackRate, 0.5);
    assert.equal(mapping.sourceTime, 4.5);
});

test('Editor media edit helpers slice an edited range into reusable segments', () => {
    const { module } = createEditorContext();
    const media = {
        id: 2,
        file_type: 'video',
        file_name: 'clip.mp4',
        duration: 12,
        source_duration: 12,
        edit_plan_json: JSON.stringify({
            version: 1,
            segments: [
                { kind: 'source', source_start: 0, source_end: 4, playback_rate: 1 },
                { kind: 'source', source_start: 4, source_end: 8, playback_rate: 0.5 },
                { kind: 'freeze', source_time: 8, duration: 1.5 }
            ]
        })
    };

    const sliced = module.__test.sliceMediaPlanByEditedRange(media, 11, 13);

    assert.equal(sliced.length, 2);
    assert.equal(sliced[0].kind, 'source');
    assert.equal(sliced[0].source_start, 7.5);
    assert.equal(sliced[0].source_end, 8);
    assert.equal(sliced[0].playback_rate, 0.5);
    assert.equal(sliced[0].label, '0.50x');
    assert.equal(sliced[1].kind, 'freeze');
    assert.equal(sliced[1].source_time, 8);
    assert.equal(sliced[1].duration, 1);
    assert.equal(sliced[1].label, 'Freeze 1.5 sec');
});

test('Editor media edit helpers compute drag reorder insertion indexes on the timeline', () => {
    const { module } = createEditorContext();
    const media = {
        id: 3,
        file_type: 'video',
        file_name: 'clip.mp4',
        duration: 6,
        source_duration: 6,
        edit_plan_json: JSON.stringify({
            version: 1,
            segments: [
                { kind: 'source', source_start: 0, source_end: 2, playback_rate: 1, label: 'A' },
                { kind: 'source', source_start: 2, source_end: 4, playback_rate: 1, label: 'B' },
                { kind: 'source', source_start: 4, source_end: 6, playback_rate: 1, label: 'C' }
            ]
        })
    };

    assert.equal(module.__test.getMediaPlanInsertIndexForEditedTime(media, 0, 5.5), 2);
    assert.equal(module.__test.getMediaPlanInsertIndexForEditedTime(media, 2, 0.5), 0);
});

test('Editor media edit helpers reorder clip segments for drag and drop editing', () => {
    const { module } = createEditorContext();
    const plan = {
        version: 1,
        segments: [
            { kind: 'source', source_start: 0, source_end: 2, playback_rate: 1, label: 'A' },
            { kind: 'source', source_start: 2, source_end: 4, playback_rate: 1, label: 'B' },
            { kind: 'freeze', source_time: 4, duration: 1, label: '静止 1.0秒' }
        ]
    };

    const reordered = module.__test.reorderMediaPlanSegments(plan, 0, 2);

    assert.equal(
        reordered.segments.map((segment) => segment.label).join('|'),
        'B|静止 1.0秒|A'
    );
    assert.equal(plan.segments[0].label, 'A');
});

test('Editor element helpers support transparent backgrounds and rgba color normalization', () => {
    const { module } = createEditorContext();

    assert.equal(module.__test.isTransparentBackgroundValue('transparent'), true);
    assert.equal(module.__test.isTransparentBackgroundValue('rgba(0, 0, 0, 0)'), true);
    assert.equal(module.__test.isTransparentBackgroundValue('#ffffff'), false);
    assert.equal(module.__test.normalizeHexColor('rgba(0, 123, 255, 0.5)', '#000000'), '#007bff');
    assert.equal(module.__test.normalizeHexColor('#abc', '#000000'), '#aabbcc');
    assert.equal(
        module.__test.getElementVisibleColorValue({ element_type: 'rectangle', border_color: '#ff0000' }),
        '#ff0000'
    );
    assert.equal(
        module.__test.getElementVisibleColorValue({ element_type: 'circle', color: '#00ff00' }),
        '#00ff00'
    );
});

test('Editor element helpers convert timeline drag positions into start and end times', () => {
    const { module } = createEditorContext();

    module.__test.__setState({ timelineSecondWidth: 50 });

    const primary = module.__test.getElementTimingFromTimelinePixels(180, 125);
    assert.equal(primary.start_time, 2);
    assert.equal(primary.end_time, 4.5);

    const minWidth = module.__test.getElementTimingFromTimelinePixels(60, 5);
    assert.equal(minWidth.start_time, 0);
    assert.equal(minWidth.end_time, 0.4);
});

test('Editor waveform helper skips automatic loading for very large videos', () => {
    const { module } = createEditorContext();

    assert.equal(module.__test.shouldAutoloadWaveformForMedia({
        id: 1,
        file_type: 'video',
        file_size: 8 * 1024 * 1024,
        duration: 90
    }), true);
    assert.equal(module.__test.shouldAutoloadWaveformForMedia({
        id: 2,
        file_type: 'video',
        file_size: 80 * 1024 * 1024,
        duration: 90
    }), false);
    assert.equal(module.__test.shouldAutoloadWaveformForMedia({
        id: 3,
        file_type: 'video',
        file_size: 4 * 1024 * 1024,
        duration: 600
    }), false);
});

test('Editor playback helper defers original loading for long or heavy videos until proxy is ready', () => {
    const { module } = createEditorContext();

    assert.equal(module.__test.shouldDeferVideoPlayback({
        id: 10,
        file_type: 'video',
        file_size: 80 * 1024 * 1024,
        source_duration: 620,
        editor_proxy_ready: false,
        editor_defer_load: true
    }), true);
    assert.equal(module.__test.shouldDeferVideoPlayback({
        id: 11,
        file_type: 'video',
        file_size: 80 * 1024 * 1024,
        source_duration: 620,
        editor_proxy_ready: true,
        editor_defer_load: true
    }), false);
    assert.equal(module.__test.shouldDeferVideoPlayback({
        id: 12,
        file_type: 'video',
        file_size: 8 * 1024 * 1024,
        source_duration: 90,
        editor_proxy_ready: false,
        editor_defer_load: false
    }), false);
});

test('Editor playback helper prefers lightweight editor proxy when available', () => {
    const { module } = createEditorContext();

    assert.equal(
        module.__test.getMediaPlaybackPath({
            id: 1,
            file_type: 'video',
            file_path: '/uploads/project_1/original.mov',
            editor_file_path: '/uploads/project_1/original.editor-proxy.mp4'
        }),
        '/uploads/project_1/original.editor-proxy.mp4'
    );
    assert.equal(
        module.__test.getMediaPlaybackPath({
            id: 2,
            file_type: 'video',
            file_path: '/uploads/project_1/original.mov'
        }),
        '/uploads/project_1/original.mov'
    );
});

// API.uploadChunkedFile が受信済みチャンクをスキップして途中から再開できることをconfirmationする。
test('API.uploadChunkedFile resumes from received chunks and only uploads the remainder', async () => {
    const uploadedChunkIndexes = [];
    const progressValues = [];
    const { api, requests, storageState } = loadApiModule({
        responder({ url, formData }) {
            if (url.includes('action=status')) {
                return {
                    status: 200,
                    body: {
                        upload_id: formData.get('upload_id'),
                        exists: true,
                        file_name: 'long-training.mp4',
                        file_size: 32 * 1024 * 1024,
                        project_id: 88,
                        total_chunks: 4,
                        chunk_size: 8 * 1024 * 1024,
                        received_chunks: [0, 1],
                        received_count: 2,
                        recommended_chunk_size: 8 * 1024 * 1024,
                        max_file_size: 4 * 1024 * 1024 * 1024
                    }
                };
            }

            if (url.includes('action=chunk')) {
                uploadedChunkIndexes.push(Number(formData.get('chunk_index')));
                return {
                    status: 200,
                    total: 8 * 1024 * 1024,
                    progressSteps: [4 * 1024 * 1024, 8 * 1024 * 1024],
                    body: { ok: true }
                };
            }

            if (url.includes('action=complete')) {
                return {
                    status: 200,
                    body: {
                        id: 901,
                        file_name: 'long-training.mp4',
                        file_type: 'video',
                        file_path: '/uploads/project_88/long-training.mp4',
                        duration: 1200
                    }
                };
            }

            throw new Error(`Unhandled URL: ${url}`);
        }
    });

    const result = await api.uploadChunkedFile('media', {
        name: 'long-training.mp4',
        type: 'video/mp4',
        size: 32 * 1024 * 1024,
        lastModified: 77,
        slice(start, end) {
            return { start, end, size: end - start };
        }
    }, {
        project_id: 88
    }, (percent) => {
        progressValues.push(percent);
    });

    assert.equal(result.id, 901);
    assert.deepEqual(uploadedChunkIndexes, [2, 3]);
    assert.equal(requests.filter((entry) => entry.url.includes('action=status')).length, 1);
    assert.equal(requests.filter((entry) => entry.url.includes('action=complete')).length, 1);
    assert.equal(storageState.size, 0);
    assert.ok(progressValues.some((value) => value >= 50));
    assert.equal(progressValues.at(-1), 100);
});

// API.uploadChunkedFile が失敗時にUploadStatusを保持し、破棄せずに再開案内を返すことをconfirmationする。
test('API.uploadChunkedFile preserves resumable state when a chunk upload fails', async () => {
    let chunkAttemptCount = 0;
    const { api, requests, storageState } = loadApiModule({
        responder({ url }) {
            if (url.includes('action=status')) {
                return {
                    status: 200,
                    body: {
                        upload_id: 'upload_test_uuid_0001',
                        exists: false,
                        received_chunks: [],
                        recommended_chunk_size: 8 * 1024 * 1024,
                        max_file_size: 4 * 1024 * 1024 * 1024
                    }
                };
            }

            if (url.includes('action=chunk')) {
                chunkAttemptCount += 1;
                return {
                    status: 500,
                    body: {
                        error: '一時的な通信Errorです。'
                    }
                };
            }

            throw new Error(`Unhandled URL: ${url}`);
        }
    });

    await assert.rejects(async () => {
        await api.uploadChunkedFile('media', {
            name: 'retryable.mp4',
            type: 'video/mp4',
            size: 16 * 1024 * 1024,
            lastModified: 78,
            slice(start, end) {
                return { start, end, size: end - start };
            }
        }, {
            project_id: 99
        });
    }, /再実行すると続きから再開します/);

    assert.equal(chunkAttemptCount, 5);
    assert.equal(requests.some((entry) => entry.url.includes('action=cancel')), false);
    assert.equal(storageState.size, 1);
});

// i18n 基盤が翻訳キー登録とキー指定属性の両方を扱えるよう拡張されていることをconfirmationする。
test('AppI18n source includes keyed translation APIs and selectors', () => {
    const source = fs.readFileSync(path.join(process.cwd(), 'js/i18n.js'), 'utf8');

    assert.match(source, /registerTranslations/);
    assert.match(source, /t\(key, params = \{\}, fallback = ''\)/);
    assert.match(source, /\[data-i18n\]/);
    assert.match(source, /characterData:\s*true/);
    assert.match(source, /contenteditable/);
    assert.doesNotMatch(source, /fallback \|\| key/);
});

// install 画面が静的labelと動的メッセージの両方を翻訳キー経由にしていることをconfirmationする。
test('Install screen wires translated labels and runtime messages', () => {
    const html = fs.readFileSync(path.join(process.cwd(), 'install.php'), 'utf8');
    const script = fs.readFileSync(path.join(process.cwd(), 'js/install.js'), 'utf8');

    assert.match(html, /data-i18n="install.heading"/);
    assert.match(html, /data-i18n-placeholder="install.placeholder.dbSocket"/);
    assert.match(script, /install\.message\.connectionSuccess/);
    assert.match(script, /t\('install\.status\.configExists'/);
    assert.match(script, /t\('install\.defaultAdminName'/);
});

// 長文ページと共有ページが翻訳キーを持ち、共有画面の動的文言も翻訳ヘルパーを通ることをconfirmationする。
test('Admin manual and shared view declare keyed translations for long-form content', () => {
    const adminManual = fs.readFileSync(path.join(process.cwd(), 'admin-manual.html'), 'utf8');
    const sharedView = fs.readFileSync(path.join(process.cwd(), 'share.html'), 'utf8');
    const adminManualEn = fs.readFileSync(path.join(process.cwd(), 'locales/pages/admin-manual/en.html'), 'utf8');

    assert.match(adminManual, /id="admin-manual-page-root"/);
    assert.match(adminManual, /loadFragment\(language\)/);
    assert.match(adminManualEn, /data-i18n="adminManual\.cover\.title"/);
    assert.match(adminManualEn, /data-i18n-html="adminManual\.day1\.note"/);
    assert.match(adminManualEn, /Review/);
    assert.match(sharedView, /data-i18n="share\.loading\.text"/);
    assert.match(sharedView, /t\('share\.video\.play'/);
    assert.match(sharedView, /'share\.error\.invalidLink'/);
});

// language切替時にEdit中のmanualとknowledgeを再取得して、翻訳済みTitleやBodyへ切り替えることをconfirmationする。
test('Editor screens refetch translated content on app language changes', () => {
    const projectsSource = fs.readFileSync(path.join(process.cwd(), 'js/projects.js'), 'utf8');
    const knowledgeSource = fs.readFileSync(path.join(process.cwd(), 'js/knowledge.js'), 'utf8');

    assert.match(projectsSource, /editorContainer && editorContainer\.style\.display !== 'none' && currentProjectId/);
    assert.match(projectsSource, /await openProjectEditor\(currentProjectId, \{ syncRoute: false \}\)/);
    assert.match(knowledgeSource, /if \(currentScreen === 'edit' && selectedAssetId\)/);
    assert.match(knowledgeSource, /await startEditSelectedAsset\(\{ syncRoute: false \}\)/);
});

// manualEditには素材取り込みとクイズ作成欄が見える位置にあり、knowledge側にもクイズ作成場所の案内があることをconfirmationする。
test('Manual and knowledge editors expose media import and quiz guidance in discoverable places', () => {
    const manualHtml = fs.readFileSync(path.join(process.cwd(), 'index.html'), 'utf8');
    const knowledgeHtml = fs.readFileSync(path.join(process.cwd(), 'knowledge.html'), 'utf8');

    assert.match(manualHtml, /id="media-upload-card"/);
    assert.match(manualHtml, /Import material/);
    assert.match(manualHtml, /id="quiz-form"/);
    assert.match(manualHtml, /Understanding level check \(quiz\)/);
    assert.match(knowledgeHtml, /Create knowledge-check quizzes on the manual side/);
    assert.match(knowledgeHtml, /id="knowledge-markdown-preview"[^>]*data-i18n-ignore="1"/);
});

test('Knowledge attachment action uses a non-submit button to avoid nested form submission', () => {
    const knowledgeHtml = fs.readFileSync(path.join(process.cwd(), 'knowledge.html'), 'utf8');

    assert.match(knowledgeHtml, /<div id="knowledge-attachment-form" class="row g-2 align-items-end">/);
    assert.match(knowledgeHtml, /<button[^>]*type="button"[^>]*id="knowledge-attachment-upload"[^>]*>/);
});

test('Project editor exposes QR label PDF action from share options', () => {
    const manualHtml = fs.readFileSync(path.join(process.cwd(), 'index.html'), 'utf8');
    const projectsSource = fs.readFileSync(path.join(process.cwd(), 'js/projects.js'), 'utf8');

    assert.match(manualHtml, /id="btn-download-qr-label"/);
    assert.match(manualHtml, /QR label PDF/);
    assert.match(projectsSource, /function downloadQrLabelPdf\(\)/);
    assert.match(projectsSource, /openProjectDownload\('qr-label'\)/);
});

test('AppI18n source includes locale catalogs, dialog translation shims, and formatters', () => {
    const source = fs.readFileSync(path.join(process.cwd(), 'js/i18n.js'), 'utf8');

    assert.match(source, /locales\/ui\/\$\{encodeURIComponent\(language\)\}\.json/);
    assert.match(source, /params\.get\('lang'\)/);
    assert.match(source, /window\.alert = \(message\)/);
    assert.match(source, /setMissingMode/);
    assert.match(source, /formatDate/);
    assert.match(source, /formatFileSize/);
    assert.match(source, /'vi'/);
    assert.match(source, /'th'/);
    assert.match(source, /'id'/);
    assert.match(source, /'zh-CN'/);
    assert.match(source, /'es'/);
    assert.doesNotMatch(source, /fallback\s*\|\|\s*key/);
});

test('Locale catalog files include shared runtime translations for all supported languages', () => {
    const uiDir = path.join(process.cwd(), 'locales', 'ui');
    const languages = ['ja', 'en', 'vi', 'th', 'id', 'zh-CN', 'es'];
    const catalogs = Object.fromEntries(
        languages.map((language) => [
            language,
            JSON.parse(fs.readFileSync(path.join(uiDir, `${language}.json`), 'utf8'))
        ])
    );
    const ja = catalogs.ja;
    const en = catalogs.en;

    assert.equal(ja.exact['The request is invalid.'], 'リクエストは無効です。');
    assert.equal(en.exact['The request is invalid.'], 'The request is invalid.');
    assert.equal(en.exact['ffmpeg was not found.'], 'ffmpeg was not found.');
    assert.equal(en.keys['i18n.missing.key'], '[MISSING: {key}]');
    languages.forEach((language) => {
        assert.equal(catalogs[language].fallback, 'ja');
        assert.equal(typeof catalogs[language].keys['common.terms'], 'string');
        assert.equal(typeof catalogs[language].exact['The request is invalid.'], 'string');
    });
});

test('Home, help, and knowledge screens key search and filter text for live language switching', () => {
    const indexHtml = fs.readFileSync(path.join(process.cwd(), 'index.html'), 'utf8');
    const helpHtml = fs.readFileSync(path.join(process.cwd(), 'help.html'), 'utf8');
    const knowledgeHtml = fs.readFileSync(path.join(process.cwd(), 'knowledge.html'), 'utf8');
    const viewHtml = fs.readFileSync(path.join(process.cwd(), 'view.html'), 'utf8');
    const knowledgeSource = fs.readFileSync(path.join(process.cwd(), 'js/knowledge.js'), 'utf8');
    const departmentsSource = fs.readFileSync(path.join(process.cwd(), 'js/departments.js'), 'utf8');
    const ja = JSON.parse(fs.readFileSync(path.join(process.cwd(), 'locales/ui/ja.json'), 'utf8'));
    const en = JSON.parse(fs.readFileSync(path.join(process.cwd(), 'locales/ui/en.json'), 'utf8'));

    assert.match(indexHtml, /data-i18n="home\.filters\.title"/);
    assert.match(indexHtml, /data-i18n-placeholder="home\.filters\.task\.placeholder"/);
    assert.match(indexHtml, /data-i18n="common\.terms"/);
    assert.match(indexHtml, /data-i18n-html="skills\.quickWorkflow\.html"/);
    assert.match(helpHtml, /id="help-page-root"/);
    assert.match(helpHtml, /loadHelpFragment/);
    assert.match(knowledgeHtml, /data-i18n="knowledge\.browser\.filter\.title"/);
    assert.match(knowledgeHtml, /data-i18n-placeholder="knowledge\.browser\.filter\.placeholder"/);
    assert.match(knowledgeHtml, /data-i18n="knowledge\.editor\.title"/);
    assert.match(knowledgeHtml, /data-i18n-aria-label="knowledge\.editor\.bodyTools"/);
    assert.match(viewHtml, /data-i18n="view\.loadingBody"/);
    assert.match(viewHtml, /data-i18n="view\.relatedContent"/);
    assert.match(knowledgeSource, /knowledge\.multiselect\.searchPlaceholder/);
    assert.match(knowledgeSource, /common\.expandDepartment/);
    assert.match(departmentsSource, /departments\.approvalStep\.placeholder/);
    assert.equal(ja.keys['help.search.placeholder'], '機能またはアクションで検索する');
    assert.equal(en.keys['help.search.placeholder'], 'Search by feature or action');
    assert.equal(en.keys['common.terms'], 'Terms of Service');
    assert.equal(en.keys['common.help'], 'Help');
    assert.equal(en.keys['view.backHome'], 'Back to home');
    assert.equal(en.keys['skills.quickWorkflow.html'].includes('Quick workflow:'), true);
});

test('Help and terms screens load locale-specific page fragments for long-form content', () => {
    const helpHtml = fs.readFileSync(path.join(process.cwd(), 'help.html'), 'utf8');
    const termsHtml = fs.readFileSync(path.join(process.cwd(), 'terms.html'), 'utf8');
    const helpEn = fs.readFileSync(path.join(process.cwd(), 'locales/pages/help/en.html'), 'utf8');
    const termsEn = fs.readFileSync(path.join(process.cwd(), 'locales/pages/terms/en.html'), 'utf8');
    const helpVi = fs.readFileSync(path.join(process.cwd(), 'locales/pages/help/vi.html'), 'utf8');
    const termsVi = fs.readFileSync(path.join(process.cwd(), 'locales/pages/terms/vi.html'), 'utf8');
    const stripHtml = (html) => Array.from(html.matchAll(/>([^<]+)</g))
        .map((match) => String(match[1] || '').trim())
        .filter(Boolean)
        .join(' ');
    const helpVisibleText = stripHtml(helpEn);
    const termsVisibleText = stripHtml(termsEn);
    const helpViVisibleText = stripHtml(helpVi);
    const termsViVisibleText = stripHtml(termsVi);

    assert.match(helpHtml, /loadHelpFragment/);
    assert.match(helpHtml, /locales\/pages\/help\/\$\{encodeURIComponent\(target\)\}\.html/);
    assert.match(helpHtml, /window\.addEventListener\('app-language-changed'/);
    assert.match(termsHtml, /loadTermsFragment/);
    assert.match(termsHtml, /locales\/pages\/terms\/\$\{encodeURIComponent\(target\)\}\.html/);
    assert.doesNotMatch(helpEn, /data-i18n=/);
    assert.match(helpVisibleText, /How to use this help/);
    assert.doesNotMatch(helpVisibleText, /[ぁ-んァ-ン一-龯]/);
    assert.match(termsVisibleText, /Terms of Service/);
    assert.doesNotMatch(termsVisibleText, /[ぁ-んァ-ン一-龯]/);
    assert.ok(helpViVisibleText.length > 100);
    assert.ok(termsViVisibleText.length > 100);
    [
        'Help / 完全操作manual',
        'Search by feature or action',
        'Terms of Service',
        '第1条（Applicable）'
    ].forEach((phrase) => {
        assert.doesNotMatch(helpViVisibleText, new RegExp(phrase.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')));
        assert.doesNotMatch(termsViVisibleText, new RegExp(phrase.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')));
    });
});
