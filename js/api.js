/**
 * APIとの通信を行うモジュール
 */
const API = (function () {
    const DEFAULT_UPLOAD_CHUNK_SIZE = 8 * 1024 * 1024;
    const MIN_UPLOAD_CHUNK_SIZE = 256 * 1024;
    const CHUNK_RETRY_LIMIT = 5;
    const COMPLETE_RETRY_LIMIT = 3;
    const UPLOAD_REQUEST_TIMEOUT_MS = 10 * 60 * 1000;
    const UPLOAD_SESSION_STORAGE_PREFIX = 'video-manual-upload-v2';

    function getCurrentLanguageHeader() {
        const language = window.AppI18n?.getContentLanguage?.() || window.AppI18n?.getLanguage?.() || '';
        return String(language || '').trim();
    }

    function resolveBasePath() {
        const path = window.location.pathname;
        const normalized = path.endsWith('/') ? path.slice(0, -1) : path;
        const last = normalized.substring(normalized.lastIndexOf('/') + 1);
        return last.includes('.') ? normalized.replace(/\/[^/]*$/, '') : normalized;
    }

    const API_ROOT = `${resolveBasePath()}/api/api.php`;

    // 認証トークン
    let token = null;

    function buildEndpointUrl(endpoint, extraQuery = null) {
        let url;
        if (endpoint.includes('/')) {
            const parts = endpoint.split('/');
            if (parts.length === 3) {
                url = `${API_ROOT}?type=${parts[0]}&id=${parts[1]}&action=${parts[2]}`;
            } else {
                url = `${API_ROOT}?type=${parts[0]}&id=${parts[1]}`;
            }
        } else {
            url = `${API_ROOT}?type=${endpoint}`;
        }

        if (extraQuery && typeof extraQuery === 'object') {
            Object.entries(extraQuery).forEach(([key, value]) => {
                if (value !== undefined && value !== null && value !== '') {
                    url += `&${encodeURIComponent(key)}=${encodeURIComponent(value)}`;
                }
            });
        }

        return url;
    }

    function parseResponse(rawText, fallbackMessage) {
        if (!rawText) {
            return {};
        }

        try {
            return JSON.parse(rawText);
        } catch (error) {
            throw new Error(`${fallbackMessage}: ${rawText.slice(0, 120)}`);
        }
    }

    function normalizeChunkSize(value) {
        const parsed = Number(value);
        if (!Number.isFinite(parsed) || parsed <= 0) {
            return 0;
        }

        const aligned = Math.floor(parsed / MIN_UPLOAD_CHUNK_SIZE) * MIN_UPLOAD_CHUNK_SIZE;
        return Math.max(MIN_UPLOAD_CHUNK_SIZE, aligned || MIN_UPLOAD_CHUNK_SIZE);
    }

    function chooseChunkSize(fileSize, recommendedChunkSize = 0) {
        const normalizedRecommended = normalizeChunkSize(recommendedChunkSize);
        if (normalizedRecommended > 0) {
            return normalizedRecommended;
        }

        if (fileSize >= 512 * 1024 * 1024) {
            return DEFAULT_UPLOAD_CHUNK_SIZE;
        }
        if (fileSize >= 128 * 1024 * 1024) {
            return 4 * 1024 * 1024;
        }
        if (fileSize >= 32 * 1024 * 1024) {
            return 2 * 1024 * 1024;
        }
        return DEFAULT_UPLOAD_CHUNK_SIZE;
    }

    function getUploadChunkBounds(fileSize, chunkSize, chunkIndex) {
        const start = chunkIndex * chunkSize;
        const end = Math.min(fileSize, start + chunkSize);
        return { start, end };
    }

    function isValidUploadId(uploadId) {
        return /^[A-Za-z0-9_-]{8,120}$/.test(String(uploadId || '').trim());
    }

    function getStorage() {
        try {
            if (typeof window !== 'undefined' && window.localStorage) {
                return window.localStorage;
            }
        } catch (_) {
            return null;
        }
        return null;
    }

    function buildUploadSessionKey(endpoint, file, fields = {}) {
        const projectId = String(fields.project_id || '');
        const fingerprint = [
            UPLOAD_SESSION_STORAGE_PREFIX,
            API_ROOT,
            endpoint,
            projectId,
            file?.name || '',
            file?.size || 0,
            file?.lastModified || 0
        ];
        return fingerprint.map((part) => encodeURIComponent(String(part))).join('|');
    }

    function loadUploadSession(sessionKey) {
        const storage = getStorage();
        if (!storage || !sessionKey) {
            return null;
        }

        try {
            const raw = storage.getItem(sessionKey);
            if (!raw) {
                return null;
            }
            const parsed = JSON.parse(raw);
            return parsed && typeof parsed === 'object' ? parsed : null;
        } catch (_) {
            return null;
        }
    }

    function saveUploadSession(sessionKey, session) {
        const storage = getStorage();
        if (!storage || !sessionKey || !session || typeof session !== 'object') {
            return;
        }

        try {
            storage.setItem(sessionKey, JSON.stringify({
                ...session,
                updated_at: Date.now()
            }));
        } catch (_) {
            // ignore storage quota or privacy-mode failures
        }
    }

    function clearUploadSession(sessionKey) {
        const storage = getStorage();
        if (!storage || !sessionKey) {
            return;
        }

        try {
            storage.removeItem(sessionKey);
        } catch (_) {
            // ignore
        }
    }

    function reportUploadProgress(progressCallback, completedBytes, fileSize, forcePercent = null) {
        if (!progressCallback || fileSize <= 0) {
            return;
        }

        const percent = forcePercent !== null
            ? forcePercent
            : Math.min(99, Math.max(0, Math.round((completedBytes / fileSize) * 100)));
        progressCallback(percent);
    }

    async function fetchChunkUploadStatus(endpoint, uploadId) {
        const formData = new FormData();
        formData.append('upload_id', uploadId);
        return sendFormData(buildEndpointUrl(endpoint, { action: 'status' }), formData);
    }

    async function retryAsync(fn, attempts, delayStepMs = 400) {
        let lastError = null;
        for (let attempt = 1; attempt <= attempts; attempt += 1) {
            try {
                return await fn(attempt);
            } catch (error) {
                lastError = error;
                if (attempt >= attempts) {
                    break;
                }
                await sleep(delayStepMs * attempt);
            }
        }
        throw lastError || new Error('The operation failed.');
    }

    function sendFormData(url, formData, progressCallback = null) {
        return new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            xhr.timeout = UPLOAD_REQUEST_TIMEOUT_MS;

            if (progressCallback && typeof progressCallback === 'function') {
                xhr.upload.addEventListener('progress', (event) => {
                    if (event.lengthComputable) {
                        progressCallback(event.loaded, event.total);
                    }
                });
            }

            xhr.addEventListener('load', () => {
                const rawText = xhr.responseText || '';
                if (xhr.status >= 200 && xhr.status < 300) {
                    try {
                        resolve(parseResponse(rawText, 'Failed to parse the response.'));
                    } catch (error) {
                        reject(error);
                    }
                    return;
                }

                try {
                    const parsed = rawText ? JSON.parse(rawText) : {};
                    reject(new Error(parsed.error || parsed.message || rawText.trim() || 'File upload failed.'));
                } catch (_) {
                    reject(new Error(rawText.trim() || 'File upload failed.'));
                }
            });

            xhr.addEventListener('error', () => {
                reject(new Error('A network error occurred.'));
            });

            xhr.addEventListener('timeout', () => {
                reject(new Error('The upload timed out. Check the connection and try again.'));
            });

            xhr.addEventListener('abort', () => {
                reject(new Error('The upload was canceled.'));
            });

            xhr.open('POST', url);

            const currentLanguage = getCurrentLanguageHeader();
            if (currentLanguage) {
                xhr.setRequestHeader('X-App-Language', currentLanguage);
            }
            if (token) {
                xhr.setRequestHeader('Authorization', `Bearer ${token}`);
            }

            xhr.send(formData);
        });
    }

    function createUploadId() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID().replace(/[^A-Za-z0-9_-]/g, '_');
        }
        return `upload_${Date.now()}_${Math.random().toString(36).slice(2, 12)}`;
    }

    function sleep(ms) {
        return new Promise((resolve) => setTimeout(resolve, ms));
    }

    /**
     * APIコールを実行
     * @param {string} endpoint - APIエンドポイント
     * @param {string} method - HTTPメソッド（GET, POST, PUT, DELETE）
     * @param {Object} data - 送信データ
     * @returns {Promise} APIレスポンス
     */
    async function call(endpoint, method = 'GET', data = null) {
        let url = buildEndpointUrl(endpoint);

        if (method === 'GET' && data && typeof data === 'object') {
            const params = new URLSearchParams();
            Object.keys(data).forEach((key) => {
                if (data[key] !== undefined && data[key] !== null && data[key] !== '') {
                    params.append(key, data[key]);
                }
            });
            const query = params.toString();
            if (query) {
                url += `&${query}`;
            }
        }

        if (method === 'GET') {
            const separator = url.includes('?') ? '&' : '?';
            url += `${separator}_ts=${Date.now()}`;
        }

        const options = {
            method,
            headers: {
                'Content-Type': 'application/json'
            }
        };

        const currentLanguage = getCurrentLanguageHeader();
        if (currentLanguage) {
            options.headers['X-App-Language'] = currentLanguage;
        }

        if (method === 'GET') {
            options.cache = 'no-store';
        }

        // 認証トークンがあれば設定
        if (token) {
            options.headers['Authorization'] = `Bearer ${token}`;
        }

        // リクエストボディの設定
        if (data && method !== 'GET') {
            options.body = JSON.stringify(data);
        }

        try {
            const response = await fetch(url, options);
            const raw = await response.text();
            let responseData = {};

            if (raw) {
                try {
                    responseData = JSON.parse(raw);
                } catch (parseError) {
                    if (!response.ok) {
                        throw new Error(raw.trim() || 'The API request failed.');
                    }
                    throw new Error(`Failed to parse the server response: ${raw.slice(0, 120)}`);
                }
            }

            if (!response.ok) {
                throw new Error(responseData.error || responseData.message || 'The API request failed.');
            }

            return responseData;
        } catch (error) {
            console.error('API呼び出しError:', error);
            throw error;
        }
    }

    /**
     * ファイルUpload用APIコール
     * @param {string} endpoint - APIエンドポイント
     * @param {FormData} formData - フォームデータ（ファイル含む）
     * @param {function} progressCallback - progressコールバック関数
     * @returns {Promise} APIレスポンス
     */
    async function uploadFile(endpoint, formData, progressCallback = null) {
        try {
            return await sendFormData(buildEndpointUrl(endpoint), formData, (loaded, total) => {
                if (progressCallback && total > 0) {
                    const percentComplete = Math.round((loaded / total) * 100);
                    progressCallback(percentComplete);
                }
            });
        } catch (error) {
            console.error('ファイルUploadError:', error);
            throw error;
        }
    }

    async function uploadChunkedFile(endpoint, file, fields = {}, progressCallback = null) {
        if (!file || typeof file.size !== 'number') {
            throw new Error('The file to upload could not be found.');
        }

        const sessionKey = buildUploadSessionKey(endpoint, file, fields);
        let session = loadUploadSession(sessionKey) || {};
        let uploadId = isValidUploadId(session.upload_id) ? session.upload_id : createUploadId();
        const chunkUrl = buildEndpointUrl(endpoint, { action: 'chunk' });
        const completeUrl = buildEndpointUrl(endpoint, { action: 'complete' });

        let status = null;
        try {
            status = await fetchChunkUploadStatus(endpoint, uploadId);
        } catch (_) {
            if (session.upload_id) {
                uploadId = createUploadId();
                session = {};
                try {
                    status = await fetchChunkUploadStatus(endpoint, uploadId);
                } catch (_) {
                    status = null;
                }
            } else {
                status = null;
            }
        }

        const uploadMatchesCurrentFile = status
            && status.exists
            && Number(status.file_size || 0) === Number(file.size || 0)
            && String(status.file_name || '') === String(file.name || '')
            && Number(status.project_id || fields.project_id || 0) === Number(fields.project_id || status.project_id || 0);

        if (status && status.exists && !uploadMatchesCurrentFile) {
            uploadId = createUploadId();
            status = await fetchChunkUploadStatus(endpoint, uploadId).catch(() => null);
        }

        const recommendedChunkSize = Number(status?.chunk_size || status?.recommended_chunk_size || session.chunk_size || DEFAULT_UPLOAD_CHUNK_SIZE);
        const chunkSize = chooseChunkSize(file.size, recommendedChunkSize);
        const totalChunks = status && status.exists && Number(status.total_chunks) > 0
            ? Number(status.total_chunks)
            : Math.max(1, Math.ceil(file.size / chunkSize));
        const receivedChunkSet = new Set(Array.isArray(status?.received_chunks) ? status.received_chunks.map((index) => Number(index)) : []);

        if (Number(status?.max_file_size || 0) > 0 && file.size > Number(status.max_file_size)) {
            throw new Error(`ファイルサイズがlargeきすぎます。最large${Math.floor(Number(status.max_file_size) / 1024 / 1024)}MBまでです。`);
        }

        session = {
            upload_id: uploadId,
            endpoint,
            project_id: fields.project_id || '',
            file_name: file.name,
            file_size: file.size,
            file_last_modified: file.lastModified || 0,
            total_chunks: totalChunks,
            chunk_size: chunkSize
        };
        saveUploadSession(sessionKey, session);

        const payloadBase = {
            ...fields,
            upload_id: uploadId,
            file_name: file.name,
            file_type: file.type || '',
            file_size: String(file.size),
            total_chunks: String(totalChunks),
            chunk_size: String(chunkSize)
        };

        let completedBytes = 0;
        for (let chunkIndex = 0; chunkIndex < totalChunks; chunkIndex += 1) {
            const { start, end } = getUploadChunkBounds(file.size, chunkSize, chunkIndex);
            const chunkLength = Math.max(0, end - start);
            if (receivedChunkSet.has(chunkIndex)) {
                completedBytes += chunkLength;
            }
        }
        reportUploadProgress(progressCallback, completedBytes, file.size);

        try {
            for (let chunkIndex = 0; chunkIndex < totalChunks; chunkIndex += 1) {
                const { start, end } = getUploadChunkBounds(file.size, chunkSize, chunkIndex);
                const chunkLength = Math.max(0, end - start);
                if (receivedChunkSet.has(chunkIndex)) {
                    continue;
                }
                if (chunkLength <= 0) {
                    continue;
                }

                const chunkBlob = file.slice(start, end, file.type || 'application/octet-stream');

                await retryAsync(async () => {
                    const formData = new FormData();
                    Object.entries(payloadBase).forEach(([key, value]) => {
                        if (value !== undefined && value !== null) {
                            formData.append(key, value);
                        }
                    });
                    formData.append('chunk_index', String(chunkIndex));
                    formData.append('file', chunkBlob, `${file.name}.part`);

                    await sendFormData(chunkUrl, formData, (loaded, total) => {
                        const chunkLoaded = total > 0 ? Math.min(total, loaded) : loaded;
                        reportUploadProgress(progressCallback, completedBytes + chunkLoaded, file.size);
                    });
                }, CHUNK_RETRY_LIMIT, 450);

                completedBytes += chunkLength;
                receivedChunkSet.add(chunkIndex);
                saveUploadSession(sessionKey, {
                    ...session,
                    received_count: receivedChunkSet.size
                });
                reportUploadProgress(progressCallback, completedBytes, file.size);
            }

            const completeFormData = new FormData();
            Object.entries(payloadBase).forEach(([key, value]) => {
                if (value !== undefined && value !== null) {
                    completeFormData.append(key, value);
                }
            });

            const result = await retryAsync(() => sendFormData(completeUrl, completeFormData), COMPLETE_RETRY_LIMIT, 600);
            clearUploadSession(sessionKey);
            reportUploadProgress(progressCallback, file.size, file.size, 100);
            return result;
        } catch (error) {
            saveUploadSession(sessionKey, {
                ...session,
                received_count: receivedChunkSet.size,
                last_error: String(error?.message || '')
            });

            const message = String(error?.message || 'Failed to upload。');
            if (message.includes('再実行すると続きから再開します。')) {
                throw error;
            }
            throw new Error(`${message} 途中までのUploadは保持しています。再実行すると続きから再開します。`);
        }
    }

    /**
     * 認証トークンを設定
     * @param {string} newToken - 認証トークン
     */
    function setToken(newToken) {
        token = newToken;
    }

    /**
     * 認証トークンをClear
     */
    function clearToken() {
        if (token && typeof fetch === 'function') {
            fetch(buildEndpointUrl('logout'), {
                method: 'POST', keepalive: true, headers: {Authorization: 'Bearer ' + token}
            }).catch(() => {});
        }
        token = null;
    }


    // API拡張 - ベースURLを取得するメソッド
    function getBaseUrl() {
        return API_ROOT;
    }

    // 公開API
    return {
        call,
        uploadFile,
        uploadChunkedFile,
        setToken,
        clearToken,
        getBaseUrl
    };
})();
