/**
 * Usersモジュール
 */
const Users = (function () {
    // 全ユーザーデータ
    let allUsers = [];

    // Edit中のユーザーID
    let editingUserId = null;

    // filter条subject
    let filters = {
        username: "",
        role: "",
        department: ""
    };

    function canManageUsers() {
        return !!(typeof Auth !== 'undefined' && typeof Auth.isAdmin === 'function' && Auth.isAdmin());
    }

    function applyUserPermissions() {
        const canManage = canManageUsers();
        const readonlyNote = document.getElementById('users-readonly-note');
        const newUserButton = document.getElementById('btn-new-user');
        const saveButton = document.getElementById('btn-save-user');

        if (readonlyNote) {
            readonlyNote.style.display = canManage ? 'none' : 'block';
        }
        if (newUserButton) {
            newUserButton.style.display = canManage ? '' : 'none';
        }
        if (saveButton) {
            saveButton.style.display = canManage ? '' : 'none';
        }
        ['btn-export-users-csv-template', 'btn-import-users-csv'].forEach((id) => {
            const el = document.getElementById(id);
            if (el) {
                el.style.display = canManage ? '' : 'none';
            }
        });

        [
            'user-username',
            'user-email',
            'user-fullname',
            'user-department',
            'user-departments',
            'user-transfer-effective-date',
            'user-role',
            'user-password',
            'btn-generate-password',
            'btn-toggle-password'
        ].forEach((id) => {
            const el = document.getElementById(id);
            if (el) {
                el.disabled = !canManage;
            }
        });
    }

    /**
     * User listを読み込んでdisplay
     */
    async function loadUsers() {
        try {
            applyUserPermissions();
            const users = await API.call('users');
            allUsers = users;

            // Departmentfilterをupdate
            updateDepartmentFilter();

            // User listをdisplay
            displayUsers();
        } catch (error) {
            console.error('ユーザー読み込みError:', error);
            alert('User listの読み込みに失敗しました: ' + error.message);
        }
    }

    /**
     * Departmentfilterの選択肢をupdate
     */
    function updateDepartmentFilter() {
        const departmentSelect = document.getElementById('filter-user-department');
        const userDepartmentSelect = document.getElementById('user-department');
        const userDepartmentsSelect = document.getElementById('user-departments');

        // Department一覧を取得（なければAPIから読み込む）
        const loadDepartments = async () => {
            try {
                const departments = await API.call('departments');

                // filter用セレクトボックスをupdate
                departmentSelect.innerHTML = '<option value="">All departments</option>';
                departments.forEach(dept => {
                    const option = document.createElement('option');
                    option.value = dept.id;
                    option.textContent = dept.name;
                    departmentSelect.appendChild(option);
                });

                // ユーザーEdit用セレクトボックスをupdate
                userDepartmentSelect.innerHTML = '<option value="">選択してください</option>';
                if (userDepartmentsSelect) {
                    userDepartmentsSelect.innerHTML = '';
                }
                departments.forEach(dept => {
                    const option = document.createElement('option');
                    option.value = dept.id;
                    option.textContent = dept.name;
                    userDepartmentSelect.appendChild(option);

                    if (userDepartmentsSelect) {
                        const membershipOption = document.createElement('option');
                        membershipOption.value = dept.id;
                        membershipOption.textContent = dept.name;
                        userDepartmentsSelect.appendChild(membershipOption);
                    }
                });

                window.AppMultiPicker?.refresh('user-departments', {
                    searchPlaceholder: 'Organization nameで絞り込み',
                    hintText: '所属させたい組織をチェックで追加します。'
                });
            } catch (error) {
                console.error('Department読み込みError:', error);
            }
        };

        loadDepartments();
    }

    /**
     * filter条subjectに基づいてユーザーをフィルタリング
     */
    function filterUsers() {
        // filter条subjectがすべて空の場合はすべてのユーザーをdisplay
        if (!filters.username && !filters.role && !filters.department) {
            return allUsers;
        }

        return allUsers.filter(user => {
            // ユーザー名filter（部分一致）
            if (filters.username && !user.username.toLowerCase().includes(filters.username.toLowerCase())) {
                return false;
            }

            // authorityfilter
            if (filters.role && user.role !== filters.role) {
                return false;
            }

            // Departmentfilter
            if (filters.department) {
                const departmentIds = Array.isArray(user.department_ids) ? user.department_ids.map(String) : [];
                if (!departmentIds.includes(String(filters.department))) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * User listを画面にdisplay
     */
    function displayUsers() {
        const usersList = document.getElementById('users-list');
        const noUsersMessage = document.getElementById('no-users-message');

        // フィルタリング
        const filteredUsers = filterUsers();

        // リストをClear
        usersList.innerHTML = '';

        // ユーザーが0subjectの場合
        if (filteredUsers.length === 0) {
            noUsersMessage.style.display = 'block';
            return;
        } else {
            noUsersMessage.style.display = 'none';
        }

        // ユーザーをdisplay
        filteredUsers.forEach(user => {
            const row = document.createElement('tr');
            const canManage = canManageUsers();

            // authorityに応じたdisplayクラスを設定
            let roleClass;
            let roleLabel;
            switch (user.role) {
                case 'admin':
                    roleClass = 'bg-danger text-white';
                    roleLabel = 'administrator';
                    break;
                case 'editor':
                    roleClass = 'bg-success text-white';
                    roleLabel = 'editor';
                    break;
                default:
                    roleClass = 'bg-info text-white';
                    roleLabel = 'View者';
            }

            row.innerHTML = `
                <td>${user.id}</td>
                <td>${escapeHtml(user.username)}</td>
                <td>${escapeHtml(user.email)}</td>
                <td>${escapeHtml(user.full_name || '')}</td>
                <td>${formatDepartmentCell(user)}</td>
                <td><span class="badge ${roleClass}">${roleLabel}</span></td>
                <td>${formatDate(user.created_at)}</td>
                <td>
                    ${canManage ? `
                        <button class="btn btn-sm btn-outline-primary edit-user" data-id="${user.id}">
                            <i class="fas fa-edit"></i> Edit
                        </button>
                        <button class="btn btn-sm btn-outline-danger delete-user" data-id="${user.id}">
                            <i class="fas fa-trash"></i> Delete
                        </button>
                    ` : '<span class="text-muted">Viewのみ</span>'}
                </td>
            `;

            usersList.appendChild(row);

            row.querySelector('.edit-user')?.addEventListener('click', () => {
                openUserModal(user.id);
            });

            row.querySelector('.delete-user')?.addEventListener('click', () => {
                confirmDeleteUser(user.id, user.username);
            });
        });
    }

    /**
     * User creation/edit modalを開く
     */
    async function openUserModal(userId = null) {
        if (!canManageUsers()) {
            return;
        }

        // modalの要素を取得
        const modal = document.getElementById('user-modal');
        const modalTitle = document.getElementById('user-modal-title');
        const form = document.getElementById('user-form');
        const passwordField = document.getElementById('password-field');
        const generatedPasswordArea = document.getElementById('generated-password-area');
        const transferDateInput = document.getElementById('user-transfer-effective-date');

        // フォームをリセット
        form.reset();
        generatedPasswordArea.style.display = 'none';
        if (transferDateInput) {
            transferDateInput.value = todayYmd();
        }
        renderDepartmentHistory([]);

        if (userId) {
            // 既存ユーザーのEdit
            try {
                editingUserId = userId;
                modalTitle.textContent = 'ユーザーEdit';

                // ユーザー情報を取得
                const user = await API.call(`users/${userId}`);

                // フォームに値を設定
                document.getElementById('user-username').value = user.username;
                document.getElementById('user-email').value = user.email;
                document.getElementById('user-fullname').value = user.full_name || '';
                document.getElementById('user-department').value = user.department_id || '';
                setMultiSelectValues(document.getElementById('user-departments'), user.department_ids || []);
                window.AppMultiPicker?.refresh('user-departments');
                document.getElementById('user-role').value = user.role;
                document.getElementById('user-password').value = '';
                if (transferDateInput) {
                    transferDateInput.value = todayYmd();
                }
                renderDepartmentHistory(user.department_memberships || []);

                // パスワードフィールドの説明文を変更
                passwordField.querySelector('.form-text').textContent = '変更しない場合は空欄にしてください。';
            } catch (error) {
                console.error('ユーザー情報取得Error:', error);
                alert('ユーザー情報の取得に失敗しました: ' + error.message);
                return;
            }
        } else {
            // new user作成
            editingUserId = null;
            modalTitle.textContent = 'new user';
            renderDepartmentHistory([]);
            setMultiSelectValues(document.getElementById('user-departments'), []);
            window.AppMultiPicker?.refresh('user-departments');

            // パスワードフィールドの説明文をデフォルトに戻す
            passwordField.querySelector('.form-text').textContent = 'For new users, leave it blank and it will be automatically generated.';
        }

        // modalをdisplay
        const bsModal = new bootstrap.Modal(modal);
        bsModal.show();
    }

    /**
     * ランダムパスワードを生成
     */
    function generateRandomPassword(length = 12) {
        const charset = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#$%^&*()-_";
        let password = "";

        for (let i = 0; i < length; i++) {
            const randomIndex = Math.floor(Math.random() * charset.length);
            password += charset[randomIndex];
        }

        return password;
    }

    /**
     * パスワードのdisplay/非displayを切り替え
     */
    function togglePasswordVisibility() {
        const passwordInput = document.getElementById('user-password');
        const toggleButton = document.getElementById('btn-toggle-password');

        if (passwordInput.type === 'password') {
            passwordInput.type = 'text';
            toggleButton.innerHTML = '<i class="fas fa-eye-slash"></i>';
        } else {
            passwordInput.type = 'password';
            toggleButton.innerHTML = '<i class="fas fa-eye"></i>';
        }
    }

    /**
     * ユーザーをSave
     */
    async function saveUser() {
        if (!canManageUsers()) {
            alert('ユーザーの追加・Editはadministratorのみ実行できます。');
            return;
        }

        // フォームから値を取得
        const userData = {
            username: document.getElementById('user-username').value,
            email: document.getElementById('user-email').value,
            full_name: document.getElementById('user-fullname').value,
            department_id: document.getElementById('user-department').value || null,
            department_ids: getMultiSelectValues(document.getElementById('user-departments')),
            primary_department_id: document.getElementById('user-department').value || null,
            role: document.getElementById('user-role').value,
            password: document.getElementById('user-password').value || null,
            transfer_effective_date: document.getElementById('user-transfer-effective-date').value || null
        };

        if (userData.department_id && !userData.department_ids.includes(String(userData.department_id))) {
            userData.department_ids.unshift(String(userData.department_id));
        }

        if (!userData.primary_department_id && userData.department_ids.length > 0) {
            userData.primary_department_id = userData.department_ids[0];
            userData.department_id = userData.primary_department_id;
        }

        // バリデーション
        if (!userData.username || !userData.email) {
            alert('ユーザーコードとメールアドレスは必須です。');
            return;
        }

        try {
            let response;

            if (editingUserId) {
                // 既存ユーザーのupdate
                response = await API.call(`users/${editingUserId}`, 'PUT', userData);
                showToast(response.message || 'ユーザー情報をupdateしました。');
            } else {
                // new userの作成
                response = await API.call('users', 'POST', userData);

                // automatic generationされたパスワードがあればdisplay
                if (response.generated_password) {
                    document.getElementById('generated-password-text').textContent = response.generated_password;
                    document.getElementById('generated-password-area').style.display = 'block';
                }

                showToast('新規The user was created.');
            }

            // modalを閉じない（パスワードdisplayのため）
            if (!response.generated_password) {
                // automatic generationパスワードがない場合はmodalをclose
                bootstrap.Modal.getInstance(document.getElementById('user-modal')).hide();
            }

            // User listを再読み込み
            loadUsers();
        } catch (error) {
            console.error('ユーザーSaveError:', error);
            alert('ユーザーのSaveに失敗しました: ' + error.message);
        }
    }

    /**
     * ユーザーDeleteのconfirmation
     */
    function confirmDeleteUser(userId, username) {
        if (!canManageUsers()) {
            alert('ユーザーのDeleteはadministratorのみ実行できます。');
            return;
        }

        if (!confirm(`ユーザー "${username}" をDeleteします。この操作は元に戻せません。よろしいですか？`)) {
            return;
        }

        deleteUser(userId);
    }

    /**
     * ユーザーをDelete
     */
    async function deleteUser(userId) {
        if (!canManageUsers()) {
            alert('ユーザーのDeleteはadministratorのみ実行できます。');
            return;
        }

        try {
            const response = await API.call(`users/${userId}`, 'DELETE');
            showToast(response.message || 'The user was deleted.');

            // User listを再読み込み
            loadUsers();
        } catch (error) {
            console.error('ユーザーDeleteError:', error);
            alert('ユーザーのDeleteに失敗しました: ' + error.message);
        }
    }

    /**
     * filter条subjectのupdate
     */
    function updateFilters() {
        filters.username = document.getElementById('filter-username').value.trim();
        filters.role = document.getElementById('filter-user-role').value;
        filters.department = document.getElementById('filter-user-department').value;

        // User listをupdate
        displayUsers();
    }

    /**
     * filterをClear
     */
    function clearFilters() {
        // filter入力をリセット
        document.getElementById('filter-username').value = '';
        document.getElementById('filter-user-role').value = '';
        document.getElementById('filter-user-department').value = '';

        // filter条subjectをリセット
        filters = {
            username: "",
            role: "",
            department: ""
        };

        // User listをupdate
        displayUsers();
    }

    /**
     * 日付をフォーマット
     */
    function formatDate(dateString) {
        const date = new Date(dateString);
        return date.toLocaleDateString('ja-JP', {
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit'
        });
    }

    function todayYmd() {
        const now = new Date();
        const yyyy = now.getFullYear();
        const mm = String(now.getMonth() + 1).padStart(2, '0');
        const dd = String(now.getDate()).padStart(2, '0');
        return `${yyyy}-${mm}-${dd}`;
    }

    function renderDepartmentHistory(history) {
        const container = document.getElementById('user-department-history');
        if (!container) {
            return;
        }

        const rows = Array.isArray(history) ? history : [];
        if (!rows.length) {
            container.innerHTML = '<div class="list-group-item text-muted">No history.</div>';
            return;
        }

        container.innerHTML = rows.map((row) => {
            const term = row.effective_to
                ? `${row.effective_from || '-'} 〜 ${row.effective_to}`
                : `${row.effective_from || '-'} 〜 現在`;
            return `
                <div class="list-group-item d-flex justify-content-between align-items-center">
                    <div>
                        <div class="fw-bold">${escapeHtml(row.department_name || `組織#${row.department_id || '-'}`)}</div>
                        <div class="small text-muted">${escapeHtml(term)}</div>
                    </div>
                    <div class="d-flex gap-1">
                        ${Number(row.is_primary || 0) === 1 ? '<span class="badge bg-dark">主所属</span>' : ''}
                        ${Number(row.is_current || 0) === 1
                    ? '<span class="badge bg-primary">現在</span>'
                    : '<span class="badge bg-light text-dark border">履歴</span>'}
                    </div>
                </div>
            `;
        }).join('');
    }

    function getMultiSelectValues(select) {
        if (!select) {
            return [];
        }
        return Array.from(select.selectedOptions || []).map((option) => option.value).filter(Boolean);
    }

    function setMultiSelectValues(select, values) {
        if (!select) {
            return;
        }
        const selected = new Set((Array.isArray(values) ? values : []).map((value) => String(value)));
        Array.from(select.options || []).forEach((option) => {
            option.selected = selected.has(String(option.value));
        });
    }

    function formatDepartmentCell(user) {
        const names = Array.isArray(user.department_names) ? user.department_names.filter(Boolean) : [];
        const primary = user.primary_department_name || user.department_name || '';
        if (!names.length) {
            return escapeHtml(primary);
        }
        if (names.length === 1) {
            return escapeHtml(names[0]);
        }

        const orderedNames = [primary, ...names.filter((name) => name && name !== primary)].filter(Boolean);
        return `
            <div class="fw-semibold">${escapeHtml(orderedNames[0] || '')}</div>
            <div class="small text-muted">${escapeHtml(orderedNames.slice(1).join(', '))}</div>
        `;
    }

    async function exportUsersCsvTemplate() {
        if (!canManageUsers()) {
            alert('CSV template出力はadministratorのみ実行できます。');
            return;
        }
        try {
            await CsvTools.downloadTemplate('users');
        } catch (error) {
            alert('ユーザーCSV templateの出力に失敗しました: ' + error.message);
        }
    }

    async function importUsersCsv(file) {
        if (!canManageUsers()) {
            alert('CSV importはadministratorのみ実行できます。');
            return;
        }
        try {
            const result = await CsvTools.importFile('users', file);
            if (result.generated_password_csv) {
                CsvTools.downloadTextFile('users_generated_passwords.csv', result.generated_password_csv);
            }
            alert(CsvTools.buildImportSummary(result) || 'ユーザーCSVを取り込みました。');
            await loadUsers();
        } catch (error) {
            alert('ユーザーCSVの取込に失敗しました: ' + error.message);
        }
    }

    /**
     * HTMLエスケープ
     */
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

    /**
     * トースト通知をdisplay
     */
    function showToast(message) {
        // Bootstrap 5 トーストdisplay用のコード
        const toastContainer = document.getElementById('toast-container');
        if (!toastContainer) {
            // トーストコンテナがなければ作成
            const container = document.createElement('div');
            container.id = 'toast-container';
            container.className = 'position-fixed bottom-0 end-0 p-3';
            container.style.zIndex = '5';
            document.body.appendChild(container);
        }

        const id = 'toast-' + Date.now();
        const toastHtml = `
            <div id="${id}" class="toast" role="alert" aria-live="assertive" aria-atomic="true">
                <div class="toast-header">
                    <strong class="me-auto">通知</strong>
                    <button type="button" class="btn-close" data-bs-dismiss="toast" aria-label="Close"></button>
                </div>
                <div class="toast-body">
                    ${message}
                </div>
            </div>
        `;

        document.getElementById('toast-container').insertAdjacentHTML('beforeend', toastHtml);
        const toastElement = document.getElementById(id);
        const toast = new bootstrap.Toast(toastElement, { delay: 3000 });
        toast.show();

        // 一定時間後に要素をDelete
        setTimeout(() => {
            toastElement.remove();
        }, 3500);
    }

    // イベントリスナー登録
    function setupEventListeners() {
        // UsersLinkのクリックイベント
        const navUsers = document.getElementById('nav-users');
        if (navUsers) {
            navUsers.addEventListener('click', (e) => {
                e.preventDefault();
                window.resetEditorWorkspace?.();
                window.setAppScreenMode?.('users');
                document.getElementById('projects-container').style.display = 'none';
                document.getElementById('departments-container').style.display = 'none';
                document.getElementById('project-editor-container').style.display = 'none';
                document.getElementById('users-container').style.display = 'block';
                const planBoard = document.getElementById('plan-board-container');
                if (planBoard) {
                    planBoard.style.display = 'none';
                }
                const dashboard = document.getElementById('dashboard-container');
                if (dashboard) {
                    dashboard.style.display = 'none';
                }
                const skills = document.getElementById('skills-container');
                if (skills) {
                    skills.style.display = 'none';
                }
                const notifications = document.getElementById('notifications-container');
                if (notifications) {
                    notifications.style.display = 'none';
                }
                const systemSettings = document.getElementById('system-settings-container');
                if (systemSettings) {
                    systemSettings.style.display = 'none';
                }
                loadUsers();
            });
        }

        applyUserPermissions();

        // new userボタン
        document.getElementById('btn-new-user').addEventListener('click', () => {
            openUserModal();
        });

        const exportCsvBtn = document.getElementById('btn-export-users-csv-template');
        if (exportCsvBtn) {
            exportCsvBtn.addEventListener('click', () => {
                exportUsersCsvTemplate();
            });
        }

        const importCsvBtn = document.getElementById('btn-import-users-csv');
        const importCsvInput = document.getElementById('users-csv-file');
        if (importCsvBtn && importCsvInput) {
            importCsvBtn.addEventListener('click', () => {
                importCsvInput.value = '';
                importCsvInput.click();
            });
            importCsvInput.addEventListener('change', async () => {
                const file = importCsvInput.files && importCsvInput.files[0] ? importCsvInput.files[0] : null;
                if (!file) {
                    return;
                }
                await importUsersCsv(file);
                importCsvInput.value = '';
            });
        }

        // filter関連イベントリスナー
        document.getElementById('filter-username').addEventListener('input', debounce(updateFilters, 300));
        document.getElementById('filter-user-role').addEventListener('change', updateFilters);
        document.getElementById('filter-user-department').addEventListener('change', updateFilters);
        document.getElementById('btn-clear-user-filters').addEventListener('click', clearFilters);

        // パスワードautomatic generationボタン
        document.getElementById('btn-generate-password').addEventListener('click', () => {
            const passwordInput = document.getElementById('user-password');
            passwordInput.value = generateRandomPassword();
            passwordInput.type = 'text'; // パスワードをdisplay
            document.getElementById('btn-toggle-password').innerHTML = '<i class="fas fa-eye-slash"></i>';
        });

        // パスワードdisplay切替ボタン
        document.getElementById('btn-toggle-password').addEventListener('click', togglePasswordVisibility);

        // ユーザーSaveボタン
        document.getElementById('btn-save-user').addEventListener('click', saveUser);

        const primaryDepartment = document.getElementById('user-department');
        if (primaryDepartment) {
            primaryDepartment.addEventListener('change', (event) => {
                const membershipSelect = document.getElementById('user-departments');
                const selectedId = event.target.value;
                if (!membershipSelect || !selectedId) {
                    return;
                }
                const current = new Set(getMultiSelectValues(membershipSelect));
                current.add(String(selectedId));
                setMultiSelectValues(membershipSelect, Array.from(current));
                window.AppMultiPicker?.refresh('user-departments');
            });
        }
    }

    /**
     * デバウンス関数
     * 連続した呼び出しを一定時間後の1回にまとめる
     */
    function debounce(func, delay) {
        let timeout;
        return function () {
            const context = this;
            const args = arguments;
            clearTimeout(timeout);
            timeout = setTimeout(() => func.apply(context, args), delay);
        };
    }

    // 公開API
    return {
        loadUsers,
        openUserModal,
        setupEventListeners
    };
})();
