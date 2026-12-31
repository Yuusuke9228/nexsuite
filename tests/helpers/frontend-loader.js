const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function createClassList() {
    return {
        add() {},
        remove() {},
        toggle() {},
        contains() {
            return false;
        }
    };
}

function createElementStub(overrides = {}) {
    const element = {
        style: {},
        hidden: false,
        disabled: false,
        value: '',
        checked: false,
        innerHTML: '',
        textContent: '',
        children: [],
        options: [],
        selectedOptions: [],
        classList: createClassList(),
        dataset: {},
        files: [],
        appendChild(child) {
            this.children.push(child);
            this.options.push(child);
            return child;
        },
        reset() {},
        click() {},
        addEventListener() {},
        removeEventListener() {},
        querySelector() {
            return null;
        },
        querySelectorAll() {
            return [];
        },
        closest() {
            return null;
        },
        setAttribute() {},
        removeAttribute() {},
        toggleAttribute(name, force) {
            this[name] = force === undefined ? !this[name] : !!force;
        },
        ...overrides
    };

    if (!Array.isArray(element.options)) {
        element.options = [];
    }
    if (!Array.isArray(element.children)) {
        element.children = [];
    }
    if (!Array.isArray(element.selectedOptions)) {
        element.selectedOptions = [];
    }

    return element;
}

function createDocument(elements = {}) {
    return {
        body: createElementStub(),
        getElementById(id) {
            return Object.prototype.hasOwnProperty.call(elements, id) ? elements[id] : null;
        },
        createElement(tagName = 'div') {
            return createElementStub({ tagName: String(tagName).toUpperCase() });
        },
        querySelector(selector) {
            if (typeof elements.__querySelector === 'function') {
                return elements.__querySelector(selector);
            }
            const map = elements.__querySelector || {};
            return Object.prototype.hasOwnProperty.call(map, selector) ? map[selector] : null;
        },
        querySelectorAll() {
            const selector = arguments[0];
            if (typeof elements.__querySelectorAll === 'function') {
                return elements.__querySelectorAll(selector);
            }
            const map = elements.__querySelectorAll || {};
            return Object.prototype.hasOwnProperty.call(map, selector) ? map[selector] : [];
        },
        addEventListener() {}
    };
}

function createSandbox(elements = {}, extraGlobals = {}) {
    const document = createDocument(elements);
    class FakeEvent {
        constructor(type) {
            this.type = type;
        }
    }
    class FakeDOMParser {
        parseFromString(input) {
            const html = String(input || '');
            const textContent = html.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
            return {
                body: {
                    textContent
                }
            };
        }
    }
    const defaultI18n = {
        getContentLanguage() {
            return 'en';
        },
        getSupportedLanguages() {
            return ['ja', 'en', 'vi', 'th', 'id', 'zh-CN', 'es'];
        },
        translateText(value) {
            return require('../../locales/ui/en.json').exact[value] || value;
        },
        translateTree() {}
    };
    const sandbox = {
        console,
        document,
        window: {
            resetEditorWorkspace() {},
            setAppScreenMode() {},
            setProjectListWideMode() {},
            showSafeStartScreen() {},
            setFullscreenEditorMode() {},
            clearEditorRouteState() {},
            hideAllContainers() {},
            addEventListener() {},
            dispatchEvent() {},
            open() {},
            location: {
                href: 'http://localhost/index.html',
                origin: 'http://localhost',
                search: ''
            },
            AppI18n: defaultI18n
        },
        localStorage: {
            getItem() {
                return null;
            },
            setItem() {},
            removeItem() {}
        },
        API: {
            async call() {
                return [];
            },
            clearToken() {},
            setToken() {},
            async uploadFile() {
                return {};
            }
        },
        Auth: {
            isAdmin() {
                return false;
            },
            canEdit() {
                return false;
            },
            getCurrentUser() {
                return null;
            },
            logout() {}
        },
        bootstrap: {
            Modal: {
                getInstance() {
                    return {
                        hide() {}
                    };
                }
            },
            Dropdown: {
                getInstance() {
                    return {
                        hide() {}
                    };
                }
            },
            Toast: function () {
                return {
                    show() {}
                };
            }
        },
        confirm() {
            return true;
        },
        alert() {},
        setTimeout,
        clearTimeout,
        URL,
        URLSearchParams,
        Event: FakeEvent,
        DOMParser: FakeDOMParser,
        AppI18n: defaultI18n,
        ...extraGlobals
    };

    if (!sandbox.window.AppI18n) {
        sandbox.window.AppI18n = sandbox.AppI18n || defaultI18n;
    }
    if (!sandbox.AppI18n) {
        sandbox.AppI18n = sandbox.window.AppI18n;
    }

    sandbox.global = sandbox;
    sandbox.globalThis = sandbox;

    return { sandbox, document };
}

function evaluateModule(filePath, transformedSource, sandbox) {
    vm.runInNewContext(transformedSource, sandbox, {
        filename: filePath
    });
}

function loadUsersModule(options = {}) {
    const filePath = path.join(process.cwd(), 'js/users.js');
    const source = fs.readFileSync(filePath, 'utf8');
    const transformed = source.replace(
        /return\s*\{\s*loadUsers,\s*openUserModal,\s*setupEventListeners\s*\};/,
        `return {
        loadUsers,
        openUserModal,
        setupEventListeners,
        __test: {
            canManageUsers,
            applyUserPermissions,
            saveUser,
            formatDepartmentCell
        }
    };`
    );
    const { sandbox, document } = createSandbox(options.elements, options.globals);
    evaluateModule(filePath, `${transformed}\nglobalThis.__unitModule = Users;`, sandbox);
    return { module: sandbox.__unitModule, document };
}

function loadAuthModule(options = {}) {
    const filePath = path.join(process.cwd(), 'js/auth.js');
    const source = fs.readFileSync(filePath, 'utf8');
    const transformed = source.replace(
        /return\s*\{\s*init,\s*login,\s*register,\s*logout,\s*getCurrentUser,\s*isAdmin,\s*canEdit,\s*getUserId,\s*setupEventListeners\s*\};/,
        `return {
        init,
        login,
        register,
        logout,
        getCurrentUser,
        isAdmin,
        canEdit,
        getUserId,
        setupEventListeners,
        __test: {
            updateUserInfo,
            __setCurrentUser(value) {
                currentUser = value;
            }
        }
    };`
    );
    const { sandbox, document } = createSandbox(options.elements, options.globals);
    evaluateModule(filePath, `${transformed}\nglobalThis.__unitModule = Auth;`, sandbox);
    return { module: sandbox.__unitModule, document, sandbox };
}

function loadDepartmentsModule(options = {}) {
    const filePath = path.join(process.cwd(), 'js/departments.js');
    const source = fs.readFileSync(filePath, 'utf8');
    const transformed = source.replace(
        /return\s*\{\s*loadDepartments,\s*setupEventListeners\s*\};/,
        `return {
        loadDepartments,
        setupEventListeners,
        __test: {
            canManageDepartments,
            canManageTaskTypes,
            applyDepartmentPermissions
        }
    };`
    );
    const { sandbox, document } = createSandbox(options.elements, options.globals);
    evaluateModule(filePath, `${transformed}\nglobalThis.__unitModule = Departments;`, sandbox);
    return { module: sandbox.__unitModule, document };
}

function loadSkillsModule(options = {}) {
    const filePath = path.join(process.cwd(), 'js/skills.js');
    const source = fs.readFileSync(filePath, 'utf8');
    const transformed = source.replace(
        /return\s*\{\s*setupEventListeners,\s*showSkills,\s*exportDepartmentSkillMapExcel: exportSkillMapExcelByDepartment\s*\};/,
        `return {
        setupEventListeners,
        showSkills,
        exportDepartmentSkillMapExcel: exportSkillMapExcelByDepartment,
        __test: {
            canManageCsvImports,
            applyCsvImportPermissions,
            resolveSkillDepartmentSelection,
            getRelatedDepartmentScope,
            formatBulkRelationLabel,
            sanitizeBulkAcquiredCount,
            buildBulkSectionMarkup
        }
    };`
    );
    const { sandbox, document } = createSandbox(options.elements, options.globals);
    evaluateModule(filePath, `${transformed}\nglobalThis.__unitModule = Skills;`, sandbox);
    return { module: sandbox.__unitModule, document };
}

function loadDashboardModule(options = {}) {
    const filePath = path.join(process.cwd(), 'js/dashboard.js');
    const source = fs.readFileSync(filePath, 'utf8');
    const transformed = source.replace(
        /return\s*\{\s*loadDashboard,\s*setupEventListeners,\s*showDashboard\s*\};/,
        `return {
        loadDashboard,
        setupEventListeners,
        showDashboard,
        __test: {
            canUseDashboard,
            renderDashboard,
            formatEventType,
            formatEventValue
        }
    };`
    );
    const { sandbox, document } = createSandbox(options.elements, options.globals);
    evaluateModule(filePath, `${transformed}\nglobalThis.__unitModule = Dashboard;`, sandbox);
    return { module: sandbox.__unitModule, document };
}

function loadPlanBoardModule(options = {}) {
    const filePath = path.join(process.cwd(), 'js/plans.js');
    const source = fs.readFileSync(filePath, 'utf8');
    const transformed = source.replace(
        /return\s*\{\s*setupEventListeners,\s*showBoard,\s*loadBoard\s*\};/,
        `return {
        setupEventListeners,
        showBoard,
        loadBoard,
        __test: {
            normalizePlan,
            computeDayWidth,
            defaultDurationDays,
            buildPlanListSheet
        }
    };`
    );
    const { sandbox, document } = createSandbox(options.elements, options.globals);
    evaluateModule(filePath, `${transformed}\nglobalThis.__unitModule = PlanBoard;`, sandbox);
    return { module: sandbox.__unitModule, document };
}

function loadNotificationsModule(options = {}) {
    const filePath = path.join(process.cwd(), 'js/notifications.js');
    const source = fs.readFileSync(filePath, 'utf8');
    const transformed = source.replace(
        /return\s*\{\s*setupEventListeners,\s*loadNotifications,\s*startPolling,\s*stopPolling,\s*showNotificationCenter,\s*loadNotificationCenter\s*\};/,
        `return {
        setupEventListeners,
        loadNotifications,
        startPolling,
        stopPolling,
        showNotificationCenter,
        loadNotificationCenter,
        __test: {
            canUse,
            renderBadge,
            renderNotificationCenter,
            formatKind
        }
    };`
    );
    const { sandbox, document } = createSandbox(options.elements, options.globals);
    evaluateModule(filePath, `${transformed}\nglobalThis.__unitModule = NotificationBell;`, sandbox);
    return { module: sandbox.__unitModule, document };
}

function loadEditorModule(options = {}) {
    const filePath = path.join(process.cwd(), 'js/editor.js');
    const source = fs.readFileSync(filePath, 'utf8');
    const transformed = source.replace(
        /return\s*\{\s*init,\s*setupEventListeners\s*\};/,
        `return {
        init,
        setupEventListeners,
        __test: {
            uploadMedia,
            renderSubtitles,
            renderSteps,
            selectSubtitle,
            saveSubtitleFromForm,
            runAiProcedureAnalysis,
            runAiProcedurePreview,
            applyAiProcedurePreview,
            runRealStt,
            formatTime,
            buildDefaultMediaEditPlan,
            getMediaPlaybackPath,
            normalizeMediaEditPlan,
            getMediaTimelineSegments,
            getMediaEditedDuration,
            getPlaybackMappingAtEditedTime,
            sliceMediaPlanByEditedRange,
            getMediaPlanInsertIndexForEditedTime,
            reorderMediaPlanSegments,
            isTransparentBackgroundValue,
            normalizeHexColor,
            getElementVisibleColorValue,
            getElementTimingFromTimelinePixels,
            shouldAutoloadWaveformForMedia,
            shouldDeferVideoPlayback,
            __setState(value) {
                projectData = value.projectData ?? projectData;
                mediaList = value.mediaList ?? mediaList;
                elementsList = value.elementsList ?? elementsList;
                stepsList = value.stepsList ?? stepsList;
                subtitleList = value.subtitleList ?? subtitleList;
                selectedMediaId = value.selectedMediaId ?? selectedMediaId;
                selectedSubtitleId = value.selectedSubtitleId ?? selectedSubtitleId;
                historyStates = value.historyStates ?? historyStates;
                historyIndex = value.historyIndex ?? historyIndex;
                timelineSecondWidth = value.timelineSecondWidth ?? timelineSecondWidth;
            },
            __getState() {
                return {
                    mediaList,
                    elementsList,
                    stepsList,
                    subtitleList,
                    selectedMediaId,
                    selectedSubtitleId
                };
            }
        }
    };`
    );
    const { sandbox, document } = createSandbox(options.elements, options.globals);
    evaluateModule(filePath, `${transformed}\nglobalThis.__unitModule = Editor;`, sandbox);
    return { module: sandbox.__unitModule, document, sandbox };
}

function loadSystemSettingsModule(options = {}) {
    const filePath = path.join(process.cwd(), 'js/system-settings.js');
    const source = fs.readFileSync(filePath, 'utf8');
    const transformed = source.replace(
        /window\.SystemSettings = \{\s*setupEventListeners,\s*showSystemSettings,\s*loadSettings\(\)\s*\{\s*return loadSettings\(\);\s*\},\s*getState\(\)\s*\{\s*return lastBundle;\s*\}\s*\};/,
        `window.SystemSettings = {
        setupEventListeners,
        showSystemSettings,
        loadSettings() {
            return loadSettings();
        },
        getState() {
            return lastBundle;
        },
        __test: {
            canUse,
            hideContainer,
            renderSummary,
            fillSttForm,
            formatDateTime
        }
    };`
    );
    const { sandbox, document } = createSandbox(options.elements, options.globals);
    evaluateModule(filePath, `${transformed}\nglobalThis.__unitModule = window.SystemSettings;`, sandbox);
    return { module: sandbox.__unitModule, document, sandbox };
}

function loadProjectsModule(options = {}) {
    const filePath = path.join(process.cwd(), 'js/projects.js');
    const source = fs.readFileSync(filePath, 'utf8');
    const transformed = source.replace(
        /return\s*\{\s*loadProjects,\s*openProjectEditor,\s*closeProjectEditor,\s*getCurrentProjectId,\s*setupEventListeners\s*\};/,
        `return {
        loadProjects,
        openProjectEditor,
        closeProjectEditor,
        getCurrentProjectId,
        setupEventListeners,
        __test: {
            buildProjectPayloadFromForm,
            saveProject,
            loadTasksForProject,
            getVisibilityLabel,
            formatProjectVisibility,
            syncProjectAccessUserFieldVisibility,
            updateProjectLanguageMeta
        }
    };`
    );
    const { sandbox, document } = createSandbox(options.elements, options.globals);
    evaluateModule(filePath, `${transformed}\nglobalThis.__unitModule = Projects;`, sandbox);
    return { module: sandbox.__unitModule, document };
}

function loadKnowledgeHooks(options = {}) {
    const filePath = path.join(process.cwd(), 'js/knowledge.js');
    const source = fs.readFileSync(filePath, 'utf8');
    const transformed = source.replace(
        /\}\)\(\);\s*$/,
        `globalThis.__knowledgeTestHooks = {
    buildAssetPayloadFromForm,
    saveAsset,
    loadKnowledgeTasksForDepartment,
    renderDepartmentTree,
    getVisibilityLabel,
    formatVisibilityLabel,
    getAttachmentExtension,
    getAttachmentPreviewKind,
    getAttachmentKindsFromAsset,
    getCurrentUserDepartmentIds,
    isRecommendationAllowedByScope,
    syncAccessUserFieldVisibility,
    updateKnowledgeLanguageMeta,
    __setCurrentUser(value) {
        currentUser = value;
    },
    __setState(value) {
        departments = value.departments ?? departments;
        assets = value.assets ?? assets;
        selectedDepartmentId = value.selectedDepartmentId ?? selectedDepartmentId;
        collapsedKnowledgeDepartmentIds = value.collapsedKnowledgeDepartmentIds ?? collapsedKnowledgeDepartmentIds;
    }
};
})();`
    );
    const { sandbox, document } = createSandbox(options.elements, options.globals);
    evaluateModule(filePath, transformed, sandbox);
    return { hooks: sandbox.__knowledgeTestHooks, document };
}

module.exports = {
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
};
