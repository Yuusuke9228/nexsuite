<?php
// api.php - REST API endpoint

require_once 'config.php';
require_once 'I18n.php';
require_once 'Database.php';
require_once 'MigrationManager.php';
require_once 'Auth.php';
require_once 'SessionStore.php';
require_once 'AccessControl.php';
require_once 'Project.php';
require_once 'Media.php';
require_once 'Element.php';
require_once 'Department.php';
require_once 'UserManager.php';
require_once 'Step.php';
require_once 'Subtitle.php';
require_once 'Quiz.php';
require_once 'ViewingLog.php';
require_once 'TemplateManager.php';
require_once 'Ops.php';
require_once 'SttService.php';
require_once 'AiProcedureService.php';
require_once 'AiProcedureController.php';
require_once 'SampleSeeder.php';
require_once 'KnowledgeAsset.php';
require_once 'AuditTrail.php';
require_once 'LearningManager.php';
require_once 'EnterpriseIdentity.php';
require_once 'ApprovalFlow.php';
require_once 'NotificationCenter.php';
require_once 'SkillMap.php';
require_once 'SystemSettings.php';
require_once 'CsvTransfer.php';

if (!AppConfig::isLocalConfigPresent() || !AppConfig::hasInstallLock()) {
    http_response_code(503);
    exit;
}
// Configure CORS headers.
$allowedOrigins = defined('ALLOWED_ORIGINS') ? ALLOWED_ORIGINS : '*';
$requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($allowedOrigins === '*' || $allowedOrigins === '') {
    header('Access-Control-Allow-Origin: *');
} else {
    $origins = array_map('trim', explode(',', $allowedOrigins));
    if ($requestOrigin && in_array($requestOrigin, $origins, true)) {
        header('Access-Control-Allow-Origin: ' . $requestOrigin);
        header('Vary: Origin');
    }
}

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-App-Language, Accept-Language');
ob_start();

// Handle OPTIONS preflight requests.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('HTTP/1.1 200 OK');
    exit();
}

// Process the request using URL parameters.
$resourceType = isset($_GET['type']) ? $_GET['type'] : '';
$resourceId = isset($_GET['id']) ? $_GET['id'] : null;
$action = isset($_GET['action']) ? $_GET['action'] : null;
$routeKeyword = !$action && $resourceId !== null && !is_numeric(strval($resourceId)) ? strval($resourceId) : null;

if (in_array($resourceType, ['register', 'samples', 'sso', 'scim', 'download'], true)) {
    http_response_code(404);
    exit;
}
// Read the request body.
$requestBody = file_get_contents('php://input');
$data = json_decode($requestBody, true);

function getRequestedLanguageCode(?array $payload = null): ?string
{
    $payloadLanguage = is_array($payload) ? ($payload['content_language_code'] ?? '') : '';
    $candidate = $_GET['language_code'] ?? ($payloadLanguage ?: ($_SERVER['HTTP_X_APP_LANGUAGE'] ?? ''));
    $candidate = trim(str_replace('_', '-', strval($candidate)));
    if ($candidate === '') {
        return null;
    }
    return substr($candidate, 0, 16);
}

$resolvedLocale = AppLocale::resolve($data);
$translator = new AppTranslator($resolvedLocale);
header('Content-Language: ' . $resolvedLocale);

try {
    // Resolve the database connection.
    $db = Database::getInstance();
    $sessions = new SessionStore($db->pdo());

    // Require authentication except for the explicitly public endpoints.
    $auth = new Auth($db);
    $auditTrail = new AuditTrail($db);
    if ($resourceType !== 'media' || !in_array($action, ['chunk', 'status'], true)) {
        $enterpriseIdentityBootstrap = new EnterpriseIdentity($db);
        $approvalBootstrap = new ApprovalFlow($db);
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Service unavailable']);
    $rawBootResponse = ob_get_clean();
    echo $rawBootResponse;
    exit;
}

// Public endpoints that do not require authentication.
$isPublicShareRead = $resourceType === 'share' && $_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId;
$isPublicDownloadByShare = $resourceType === 'download' && $_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET['shared_key']);
$isPublicLogIngest = $resourceType === 'logs' && $_SERVER['REQUEST_METHOD'] === 'POST';
$isPublicSsoMetadata = $resourceType === 'sso' && $_SERVER['REQUEST_METHOD'] === 'GET' && (($action ?: $routeKeyword) === 'metadata');
$isPublicSsoLogin = $resourceType === 'sso' && $_SERVER['REQUEST_METHOD'] === 'POST' && (($action ?: $routeKeyword) === 'login');
$isScimRequest = $resourceType === 'scim';
$skipAuth = in_array($resourceType, ['login'], true)
    || $isPublicShareRead
    || $isPublicDownloadByShare
    || $isPublicLogIngest
    || $isPublicSsoMetadata
    || $isPublicSsoLogin
    || $isScimRequest;

if (!$skipAuth) {
    $token = getBearerToken();
    if (!$token || !$auth->validateToken($token) || !$sessions->active($token)) {
        http_response_code(401);
        echo json_encode(
            ['error' => $translator->translate('Authentication is required.')],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        exit();
    }

    // Resolve the current user ID.
    $userId = $auth->getUserIdFromToken($token);
} else {
    $userId = null;
    if ($isPublicLogIngest) {
        $token = getBearerToken();
        if ($token && $auth->validateToken($token) && $sessions->active($token)) {
            $userId = $auth->getUserIdFromToken($token);
        }
    }
}

if ((!$skipAuth || $userId !== null) && (!$userId || !$db->fetchRow('SELECT id FROM users WHERE id = ? AND is_active = 1', [$userId]))) {
    http_response_code(401);
    exit;
}
// Endpoint routing.
try {
    $reading = $_SERVER['REQUEST_METHOD'] === 'GET';
    if (!$reading && $resourceType === 'departments' && !$auth->isAdmin($userId)) {
        http_response_code(403);
        echo json_encode(['error'=>'Only administrators can modify departments.']);
        exit;
    }
    if (!$reading && in_array($resourceType, ['plans','worktasks','narrations','media','elements','steps','quizzes','subtitles','stt','ai-procedure','templates','knowledge','knowledge-files'], true)
        && !$auth->canEdit($userId)) {
        http_response_code(403);
        exit;
    }
    if (in_array($resourceType, ['worktasks','narrations'], true) || ($resourceType === 'bookmarks' && !$reading)) {
        $access = new AccessControl($db);
        $projectId = $resourceId;
        if ($resourceType === 'worktasks' && !$reading) {
            $projectId = $_SERVER['REQUEST_METHOD'] === 'POST'
                ? ($data['project_id'] ?? null)
                : ($db->fetchRow('SELECT project_id FROM project_tasks WHERE id=?', [$resourceId])['project_id'] ?? null);
        } elseif ($resourceType === 'narrations' && !$reading) {
            $projectId = $_POST['project_id'] ?? null;
        }
        if (!filter_var($projectId, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]])
            || !(($reading || $resourceType === 'bookmarks')
                ? $access->canViewProject($userId, $projectId)
                : $access->canManageProject($userId, $projectId))) {
            http_response_code(403);
            exit;
        }
    }
    switch ($resourceType) {
        case 'logout':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                exit;
            }
            $sessions->logout($token);
            echo '{"success":true}';
            break;
        case 'login':
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $username = $data['username'] ?? '';
                $password = $data['password'] ?? '';

                if (empty($username) || empty($password)) {
                    throw new Exception('Enter the username and password.');
                }

                if (!is_string($username) || !is_string($password)) throw new Exception('Invalid login.');
                if (!$sessions->allowLogin($username)) {
                    http_response_code(429);
                    header('Retry-After: 300');
                    echo '{"error":"Please wait before trying again."}';
                    exit;
                }
                $result = $auth->login($username, $password);
                $sessions->register($result['token'], (int)$result['user']['id']);

                try {
                    $learning = new LearningManager($db);
                    $loginUserId = intval($result['user']['id'] ?? 0);
                    if (($result['user']['role'] ?? '') === 'admin') {
                        $result['learning_reminders'] = $learning->dispatchReminders($loginUserId);
                    }
                    $result['learning_alerts'] = $learning->getUserAlerts($loginUserId);
                } catch (Exception $learningError) {
                    error_log('Learning bootstrap failed: ' . $learningError->getMessage());
                }
                echo json_encode($result);
            } else {
                throw new Exception('The HTTP method is invalid.');
            }
            break;

        case 'register':
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $result = $auth->register($data);
                echo json_encode($result);
            } else {
                throw new Exception('The HTTP method is invalid.');
            }
            break;

        case 'departments':
            $department = new Department($db);

            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                if ($resourceId && $action === 'tasks') {
                    // Return the task type list with an explicit branch.
                    error_log("Fetching tasks for department ID: $resourceId");
                    $result = $department->getTasksByDepartment($resourceId);

                } elseif ($resourceId && $action === 'progress') {
                    // Return department progress for learning and manuals.
                    $result = $department->getDepartmentProgress($resourceId);
                } elseif ($resourceId) {
                    // Return department detail.
                    $result = $department->getDepartment($resourceId);
                } else {
                    // Return the department list.
                    $result = $department->getAllDepartments();
                }
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $auth->isAdmin($userId)) {
                $result = $department->createDepartment($data);
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId && $auth->isAdmin($userId)) {
                $result = $department->updateDepartment($resourceId, $data);
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId && $auth->isAdmin($userId)) {
                $result = $department->deleteDepartment($resourceId);
                echo json_encode($result);
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'tasks':
            $department = new Department($db);

            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                if ($resourceId) {
                    if ($action === 'tasks') {
                        $result = $department->getTasksByDepartment($resourceId);
                    } else {
                        $result = $department->getTask($resourceId);
                    }
                } else {
                    $result = $department->getAllTasks();
                }
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $auth->canEdit($userId)) {
                $result = $department->createTask($data);
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId && $auth->canEdit($userId)) {
                $result = $department->updateTask($resourceId, $data);
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId && $auth->canEdit($userId)) {
                $result = $department->deleteTask($resourceId);
                echo json_encode($result);
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'projects':
            if ($_SERVER['REQUEST_METHOD'] !== 'GET' && !$auth->canEdit($userId)) {
                throw new Exception('Editor permission required.');
            }
            $project = new Project($db);
            $languageCode = getRequestedLanguageCode($data);

            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                if ($resourceId) {
                    $result = $project->getProject($resourceId, $userId, $languageCode);
                } else {
                    $result = $project->getAllProjects($userId, $languageCode);
                }
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $data['created_by'] = $userId;
                $result = $project->createProject($data);
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId) {
                $result = $project->updateProject($resourceId, $data, $userId);
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                if (!$auth->isAdmin($userId)) {
                    throw new Exception('Only administrators can delete manuals.');
                }
                $result = $project->deleteProject($resourceId, $userId);
                echo json_encode($result);
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'media':
            $media = new Media($db);
            $access = new AccessControl($db);

            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                if ($resourceId) {
                    $row = $db->fetchRow("SELECT project_id FROM media_files WHERE id = ?", [$resourceId]);
                    if (!$row) {
                        throw new Exception('The media file could not be found.');
                    }
                    if (!$access->canViewProject($userId, $row['project_id'])) {
                        throw new Exception('You do not have permission to view this media item.');
                    }
                    $result = $media->getMedia($resourceId);
                } else if (isset($_GET['project_id'])) {
                    if (!$access->canViewProject($userId, $_GET['project_id'])) {
                        throw new Exception('You do not have permission to view the media for this manual.');
                    }
                    $result = $media->getMediaByProject($_GET['project_id']);
                } else {
                    throw new Exception('A manual ID is required.');
                }
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                if (in_array($action, ['chunk','status','complete','cancel'], true)) {
                    $transferLock = $media->lockTransfer($_POST['upload_id'] ?? '');
                }
                if ($action === 'chunk') {
                    if (!isset($_FILES['file'])) {
                        throw new Exception('The chunked upload part could not be found.');
                    }
                    $result = $media->uploadMediaChunk($_FILES['file'], $_POST, $userId);
                } else if ($action === 'status') {
                    $result = $media->getChunkUploadStatus($_POST, $userId);
                } else if ($action === 'complete') {
                    $result = $media->completeChunkUpload($_POST, $userId);
                } else if ($action === 'cancel') {
                    $result = $media->cancelChunkUpload($_POST, $userId);
                } else {
                    if (!isset($_FILES['file'])) {
                        $contentLength = intval($_SERVER['CONTENT_LENGTH'] ?? 0);
                        if ($contentLength > 0) {
                            throw new Exception('The file exceeded the server upload limit and could not be received. Retry large videos with chunked upload.');
                        }
                        throw new Exception('No file was uploaded.');
                    }

                    $projectId = $_POST['project_id'] ?? null;
                    if (!$projectId) {
                        throw new Exception('A manual ID is required.');
                    }

                    $result = $media->uploadMedia($_FILES['file'], $projectId, $userId);
                }
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                $result = $media->deleteMedia($resourceId, $userId);
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId) {
                $result = $media->updateMedia($resourceId, is_array($data) ? $data : [], $userId);
                echo json_encode($result);
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'elements':
            $element = new Element($db);
            $access = new AccessControl($db);

            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                if ($resourceId) {
                    $row = $db->fetchRow("SELECT project_id FROM elements WHERE id = ?", [$resourceId]);
                    if (!$row) {
                        throw new Exception('The element could not be found.');
                    }
                    if (!$access->canViewProject($userId, $row['project_id'])) {
                        throw new Exception('You do not have permission to view this element.');
                    }
                    $result = $element->getElement($resourceId);
                } else if (isset($_GET['project_id'])) {
                    if (!$access->canViewProject($userId, $_GET['project_id'])) {
                        throw new Exception('You do not have permission to view the elements for this manual.');
                    }
                    $result = $element->getElementsByProject($_GET['project_id']);
                } else {
                    throw new Exception('A manual ID is required.');
                }
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $data['created_by'] = $userId;
                $result = $element->createElement($data);
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId) {
                $result = $element->updateElement($resourceId, $data, $userId);
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                $result = $element->deleteElement($resourceId, $userId);
                echo json_encode($result);
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'steps':
            $step = new Step($db);

            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                if ($resourceId && $action === 'project') {
                    $result = $step->getStepsByProject($resourceId, $userId);
                    echo json_encode($result);
                } else {
                    throw new Exception('A manual ID is required.');
                }
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $result = $step->createStep($data, $userId);
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId) {
                $result = $step->updateStep($resourceId, $data, $userId);
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                $result = $step->deleteStep($resourceId, $userId);
                echo json_encode($result);
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'subtitles':
            $subtitle = new Subtitle($db);

            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId && $action === 'project') {
                echo json_encode($subtitle->getByProject($resourceId, $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resourceId && $action === 'auto') {
                $languageCode = $data['language_code'] ?? 'ja';
                echo json_encode($subtitle->autoGenerateStub($resourceId, $userId, $languageCode));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resourceId && $action === 'translate') {
                $sourceLanguageCode = $data['source_language_code'] ?? 'ja';
                $targetLanguageCode = $data['target_language_code'] ?? 'en';
                $overwrite = !array_key_exists('overwrite', $data ?: []) || !empty($data['overwrite']);
                echo json_encode($subtitle->translateProjectSubtitles($resourceId, $userId, $sourceLanguageCode, $targetLanguageCode, $overwrite));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                echo json_encode($subtitle->create($data, $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId) {
                echo json_encode($subtitle->update($resourceId, $data, $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                echo json_encode($subtitle->delete($resourceId, $userId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'stt':
            $stt = new SttService($db);
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resourceId && $action === 'project') {
                $mediaId = intval($data['media_id'] ?? 0);
                $languageCode = $data['language_code'] ?? 'ja';
                echo json_encode($stt->transcribeProjectMedia($resourceId, $mediaId, $languageCode, $userId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'ai-procedure':
            $aiProcedureController = new AiProcedureController($db);
            echo json_encode($aiProcedureController->handle($_SERVER['REQUEST_METHOD'], $resourceId, $action, $data ?: [], intval($userId)));
            break;

        case 'quizzes':
            $quiz = new Quiz($db);

            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId && $action === 'project') {
                echo json_encode($quiz->getByProject($resourceId, $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                echo json_encode($quiz->create($data, $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId) {
                echo json_encode($quiz->update($resourceId, $data, $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                echo json_encode($quiz->delete($resourceId, $userId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'logs':
            $log = new ViewingLog($db);

            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId && $action === 'project') {
                echo json_encode($log->getByProject($resourceId, $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                unset($data['viewer_user_id']);
                $result = $log->create($data, $userId);
                try {
                    $learning = new LearningManager($db);
                    $learning->applyLogEvent($data ?: [], $userId);
                } catch (Exception $e) {
                    error_log('learning applyLogEvent failed: ' . $e->getMessage());
                }
                echo json_encode($result);
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'reports':
            $log = new ViewingLog($db);
            $languageCode = getRequestedLanguageCode($data);

            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId === 'dashboard' && $action === 'overview') {
                $days = isset($_GET['days']) ? intval($_GET['days']) : 30;
                echo json_encode($log->getDashboardOverview($userId, $days, $languageCode));
            } else if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId && $action === 'project') {
                echo json_encode($log->getReport($resourceId, $userId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'versions':
            $project = new Project($db);
            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId && $action === 'project') {
                $access = new AccessControl($db);
                if (!$access->canManageProject($userId, $resourceId)) {
                    throw new Exception('You do not have permission to view the history for this manual.');
                }
                echo json_encode($project->getVersions($resourceId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'knowledge':
            $knowledge = new KnowledgeAsset($db);
            $languageCode = getRequestedLanguageCode($data);

            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                if ($resourceId) {
                    echo json_encode($knowledge->getAsset($resourceId, $userId, $languageCode));
                } else {
                    echo json_encode($knowledge->listAssets($userId, $_GET, $languageCode));
                }
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                echo json_encode($knowledge->createAsset($data, $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId) {
                echo json_encode($knowledge->updateAsset($resourceId, $data, $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                echo json_encode($knowledge->deleteAsset($resourceId, $userId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'knowledge-files':
            $knowledge = new KnowledgeAsset($db);

            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId && $action === 'asset') {
                echo json_encode($knowledge->getAttachmentsByAsset($resourceId, $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId && $action === 'download') {
                $knowledge->downloadAttachment($resourceId, $userId);
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                if (!isset($_FILES['file'])) {
                    throw new Exception('An attachment file is required.');
                }
                $assetId = intval($_POST['asset_id'] ?? 0);
                if (!$assetId) {
                    throw new Exception('asset_id is required.');
                }
                echo json_encode($knowledge->uploadAttachment($_FILES['file'], $assetId, $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                echo json_encode($knowledge->deleteAttachment($resourceId, $userId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'plans':
            if (!$reading && !$auth->isAdmin($userId) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
                if (!$db->fetchRow('SELECT id FROM manual_plans WHERE id=? AND created_by=?', [$resourceId, $userId])) {
                    http_response_code(403);
                    exit;
                }
            }
            $ops = new Ops($db);
            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                echo json_encode($ops->getPlans($_GET));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                echo json_encode($ops->createPlan($data, $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId) {
                echo json_encode($ops->updatePlan($resourceId, $data));
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                echo json_encode($ops->deletePlan($resourceId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'worktasks':
            $ops = new Ops($db);
            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId && $action === 'project') {
                echo json_encode($ops->getTasks($resourceId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                echo json_encode($ops->createTask($data, $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId) {
                echo json_encode($ops->updateTask($resourceId, $data));
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                echo json_encode($ops->deleteTask($resourceId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'bookmarks':
            $ops = new Ops($db);
            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                $access = new AccessControl($db);
                echo json_encode(array_values(array_filter($ops->getBookmarks($userId),
                    fn($row) => $access->canViewProject($userId, $row['project_id']))));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resourceId) {
                echo json_encode($ops->toggleBookmark($resourceId, $userId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'narrations':
            $ops = new Ops($db);
            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId && $action === 'project') {
                echo json_encode($ops->getNarrations($resourceId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                if (!isset($_FILES['file'])) {
                    throw new Exception('An audio file is required.');
                }
                $projectId = $_POST['project_id'] ?? null;
                if (!$projectId) {
                    throw new Exception('A manual ID is required.');
                }
                $lang = $_POST['language_code'] ?? 'ja';
                echo json_encode($ops->uploadNarration($_FILES['file'], $projectId, $userId, $lang));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'templates':
            $templateManager = new TemplateManager($db);
            $access = new AccessControl($db);
            if (!$reading && (!$resourceId || !$access->canViewProject($userId, $resourceId))) {
                http_response_code(403);
                exit;
            }

            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                echo json_encode(array_values(array_filter($templateManager->getTemplates(),
                    fn($row) => $access->canViewProject($userId, $row['id']))));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resourceId && $action === 'instantiate') {
                $departmentId = intval($data['department_id'] ?? 0);
                $titlePrefix = $data['title_prefix'] ?? '';
                echo json_encode($templateManager->instantiate($resourceId, $departmentId, $userId, $titlePrefix));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resourceId && $action === 'distribute') {
                $departmentIds = $data['department_ids'] ?? [];
                $titlePrefix = $data['title_prefix'] ?? '';
                echo json_encode($templateManager->distribute($resourceId, $departmentIds, $userId, $titlePrefix));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'samples':
            $seeder = new SampleSeeder($db);
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($action === 'manual' || $resourceId === 'manual')) {
                echo json_encode($seeder->createSampleManual($userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($action === 'help-pack' || $resourceId === 'help-pack')) {
                if (!$auth->isAdmin($userId)) {
                    throw new Exception('Only administrators can create the help operations sample.');
                }
                echo json_encode($seeder->createHelpPack($userId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'learning':
            $learning = new LearningManager($db);
            $learningAction = $action ?: $routeKeyword;

            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $learningAction === 'alerts') {
                echo json_encode($learning->getUserAlerts($userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId && $action === 'summary') {
                echo json_encode($learning->getProjectSummary($resourceId, $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                echo json_encode($learning->getAssignments($userId, $_GET));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $learningAction === 'assign') {
                echo json_encode($learning->assign($data ?: [], $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $learningAction === 'reminders') {
                echo json_encode($learning->dispatchReminders($userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resourceId && $action === 'read') {
                echo json_encode($learning->markNotificationRead($resourceId, $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId) {
                echo json_encode($learning->updateAssignment($resourceId, $data ?: [], $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                echo json_encode($learning->deleteAssignment($resourceId, $userId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'approval-settings':
            $approvalFlow = new ApprovalFlow($db);

            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                echo json_encode($approvalFlow->getCompanySettings());
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT') {
                if (!$auth->isAdmin($userId)) {
                    throw new Exception('Only administrators can access this resource.');
                }
                echo json_encode($approvalFlow->updateCompanySettings($data ?: [], $userId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'approval-routes':
            $approvalFlow = new ApprovalFlow($db);

            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'approvers') {
                if (!$auth->isAdmin($userId)) {
                    throw new Exception('Only administrators can access this resource.');
                }
                echo json_encode($approvalFlow->getApproverCandidates());
            } else if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId) {
                echo json_encode($approvalFlow->getRoute($resourceId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                echo json_encode($approvalFlow->listRoutes($_GET));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                if (!$auth->isAdmin($userId)) {
                    throw new Exception('Only administrators can access this resource.');
                }
                echo json_encode($approvalFlow->createRoute($data ?: [], $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId) {
                if (!$auth->isAdmin($userId)) {
                    throw new Exception('Only administrators can access this resource.');
                }
                echo json_encode($approvalFlow->updateRoute($resourceId, $data ?: []));
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                if (!$auth->isAdmin($userId)) {
                    throw new Exception('Only administrators can access this resource.');
                }
                echo json_encode($approvalFlow->deleteRoute($resourceId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'approvals':
            $project = new Project($db);

            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId && $action === 'history') {
                echo json_encode($project->getApprovalHistory($resourceId, $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                echo json_encode($project->getApprovalQueue($userId, $_GET));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resourceId && $action === 'submit') {
                echo json_encode($project->submitApprovalRequest($resourceId, $userId, $data ?: []));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resourceId && $action === 'approve') {
                echo json_encode($project->reviewApprovalRequest($resourceId, $userId, 'approve', $data ?: []));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resourceId && $action === 'reject') {
                echo json_encode($project->reviewApprovalRequest($resourceId, $userId, 'reject', $data ?: []));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'notifications':
            $notificationCenter = new NotificationCenter($db);
            $notificationAction = $action ?: $routeKeyword;

            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $notificationAction === 'count') {
                echo json_encode([
                    'unread_count' => $notificationCenter->getUnreadCount($userId)
                ]);
            } else if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                echo json_encode($notificationCenter->listForUser($userId, $_GET));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resourceId && $action === 'read') {
                $source = $data['source'] ?? ($_GET['source'] ?? 'app');
                echo json_encode($notificationCenter->markRead($resourceId, $userId, $source));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $notificationAction === 'read-all') {
                echo json_encode($notificationCenter->markAllRead($userId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'system-settings':
            if (!$auth->isAdmin($userId)) {
                http_response_code(403);
                echo json_encode(['error' => 'Only administrators can access this resource.']);
                break;
            }

            $systemSettings = new SystemSettings($db);

            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                echo json_encode([
                    'app' => $systemSettings->getAppSummary(),
                    'stt' => $systemSettings->getSpeechToTextSettings()
                ]);
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT') {
                http_response_code(405);
                echo json_encode(['error'=>'Configure integrations on the server.']);
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'csv-template':
            $csvTransfer = new CsvTransfer($db);
            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                echo json_encode($csvTransfer->exportTemplate($_GET['target'] ?? '', $userId), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'csv-import':
            $csvTransfer = new CsvTransfer($db);
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                echo json_encode(
                    $csvTransfer->importFile($_POST['target'] ?? '', $_FILES['file'] ?? null, $userId),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                );
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'skill-maps':
            $skillMap = new SkillMap($db);
            $languageCode = getRequestedLanguageCode($data);

            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId && $action === 'items') {
                echo json_encode($skillMap->getMapItems($resourceId, $userId, $languageCode));
            } else if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId && $action === 'resources') {
                echo json_encode($skillMap->getCategoryResources($resourceId, intval($_GET['category_id'] ?? 0), $userId, $languageCode));
            } else if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId && $action === 'history') {
                echo json_encode($skillMap->getHistory($resourceId, $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId) {
                echo json_encode($skillMap->getMap($resourceId, $userId, $languageCode, $_GET['as_of_month'] ?? null));
            } else if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                echo json_encode($skillMap->listMaps($_GET, $userId, $languageCode));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resourceId && $action === 'items') {
                echo json_encode($skillMap->saveMapItems($resourceId, $data ?: [], $userId, $languageCode));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resourceId && $action === 'snapshot') {
                echo json_encode($skillMap->createSnapshot($resourceId, $data ?: [], $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resourceId && $action === 'sync-task-types') {
                echo json_encode($skillMap->syncItemsToTaskTypes($resourceId, $data ?: [], $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                echo json_encode($skillMap->createMap($data ?: [], $userId, $languageCode));
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId) {
                echo json_encode($skillMap->updateMap($resourceId, $data ?: [], $userId, $languageCode));
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                echo json_encode($skillMap->deleteMap($resourceId, $userId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'skill-progress':
            $skillMap = new SkillMap($db);
            $languageCode = getRequestedLanguageCode($data);

            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'profile') {
                echo json_encode($skillMap->getUserSkillProfile($_GET, $userId, $languageCode));
            } else if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                echo json_encode($skillMap->getProgressDashboard($_GET, $userId, $languageCode));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'bulk') {
                echo json_encode($skillMap->bulkUpsertUserProgress($data ?: [], $userId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                echo json_encode($skillMap->upsertUserProgress($data ?: [], $userId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'ojt-plans':
            $skillMap = new SkillMap($db);
            $languageCode = getRequestedLanguageCode($data);

            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                echo json_encode($skillMap->listOjtPlans($_GET, $userId, $languageCode));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                echo json_encode($skillMap->createOjtPlan($data ?: [], $userId, $languageCode));
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId) {
                echo json_encode($skillMap->updateOjtPlan($resourceId, $data ?: [], $userId, $languageCode));
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                echo json_encode($skillMap->deleteOjtPlan($resourceId, $userId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'ojt-tasks':
            $skillMap = new SkillMap($db);
            $languageCode = getRequestedLanguageCode($data);

            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                echo json_encode($skillMap->listOjtTasks($_GET, $userId, $languageCode));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                echo json_encode($skillMap->createOjtTask($data ?: [], $userId, $languageCode));
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId) {
                echo json_encode($skillMap->updateOjtTask($resourceId, $data ?: [], $userId, $languageCode));
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                echo json_encode($skillMap->deleteOjtTask($resourceId, $userId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;
        case 'sso':
            $identity = new EnterpriseIdentity($db);
            $ssoAction = $action ?: $routeKeyword;

            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $ssoAction === 'metadata') {
                header('Content-Type: application/samlmetadata+xml; charset=UTF-8');
                echo $identity->getSamlMetadataXml();
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ssoAction === 'login') {
                $ssoHeaders = function_exists('getallheaders') ? getallheaders() : $_SERVER;
                $result = $identity->loginWithTrustedHeaders($ssoHeaders, $auth);
                try {
                    $seeder = new SampleSeeder($db);
                    $result['bootstrap'] = $seeder->ensureLoginBootstrap(intval($result['user']['id'] ?? 0));
                } catch (Exception $seedError) {
                    error_log('SSO bootstrap seed failed: ' . $seedError->getMessage());
                }
                try {
                    $learning = new LearningManager($db);
                    $ssoUserId = intval($result['user']['id'] ?? 0);
                    if (($result['user']['role'] ?? '') === 'admin') {
                        $result['learning_reminders'] = $learning->dispatchReminders($ssoUserId);
                    }
                    $result['learning_alerts'] = $learning->getUserAlerts($ssoUserId);
                } catch (Exception $learningError) {
                    error_log('SSO learning bootstrap failed: ' . $learningError->getMessage());
                }
                echo json_encode($result);
            } else {
                if (!$auth->isAdmin($userId)) {
                    http_response_code(403);
                    echo json_encode(['error' => 'Only administrators can access this resource.']);
                    break;
                }

                if ($_SERVER['REQUEST_METHOD'] === 'GET' && $ssoAction === 'config') {
                    echo json_encode($identity->getSsoConfig());
                } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $ssoAction === 'config') {
                    echo json_encode($identity->updateSsoConfig($data ?: [], $userId));
                } else if ($_SERVER['REQUEST_METHOD'] === 'GET' && $ssoAction === 'scim-tokens') {
                    echo json_encode($identity->listScimTokens());
                } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ssoAction === 'scim-tokens') {
                    $label = $data['label'] ?? 'SCIM Token';
                    $expiresAt = $data['expires_at'] ?? null;
                    echo json_encode($identity->issueScimToken($label, $expiresAt, $userId));
                } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId && $ssoAction === 'scim-tokens') {
                    echo json_encode($identity->revokeScimToken($resourceId));
                } else {
                    throw new Exception('The request is invalid.');
                }
            }
            break;

        case 'scim':
            $identity = new EnterpriseIdentity($db);
            $scimToken = getBearerToken();
            $scimAuth = $identity->authenticateScimToken($scimToken);
            if (!$scimAuth) {
                http_response_code(401);
                echo json_encode(['error' => 'The SCIM token is invalid.']);
                break;
            }
            header('Content-Type: application/scim+json; charset=UTF-8');

            $scimAction = strtolower(strval($action ?: 'users'));
            if ($scimAction !== 'users') {
                throw new Exception('Only Users resources are supported for SCIM.');
            }

            if ($_SERVER['REQUEST_METHOD'] === 'GET' && !$resourceId) {
                echo json_encode($identity->listScimUsers($_GET));
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$resourceId) {
                echo json_encode($identity->createScimUser($data ?: []));
            } else if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId) {
                echo json_encode($identity->getScimUser($resourceId));
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId) {
                echo json_encode($identity->updateScimUser($resourceId, $data ?: [], false));
            } else if ($_SERVER['REQUEST_METHOD'] === 'PATCH' && $resourceId) {
                echo json_encode($identity->updateScimUser($resourceId, $data ?: [], true));
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                echo json_encode($identity->deactivateScimUser($resourceId));
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'audit':
            if (!$auth->isAdmin($userId)) {
                http_response_code(403);
                echo json_encode(['error' => 'Only administrators can access this resource.']);
                break;
            }
            if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
                throw new Exception('The request is invalid.');
            }

            if ($action === 'verify') {
                $limit = isset($_GET['limit']) ? intval($_GET['limit']) : 5000;
                echo json_encode($auditTrail->verifyIntegrity($limit));
            } else {
                echo json_encode($auditTrail->getLogs($_GET));
            }
            break;

        case 'share':
            $project = new Project($db);
            $languageCode = getRequestedLanguageCode($data);

            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId) {
                // View via a shared link without authentication.
                $result = $project->getSharedProject($resourceId, $languageCode);
                $pid = (int)$result['id'];
                setcookie('nx_share_'.$pid, $resourceId, [
                    'path'=>"/uploads/project_{$pid}/", 'secure'=>(bool)SESSION_COOKIE_SECURE,
                    'httponly'=>true, 'samesite'=>'Strict', 'expires'=>time()+3600
                ]);
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resourceId) {
                // Create a shared link.
                $result = $project->generateShareLink($resourceId, $userId);
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                // Delete a shared link.
                $result = $project->removeShareLink($resourceId, $userId);
                echo json_encode($result);
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        case 'download':
            $project = new Project($db);
            $languageCode = getRequestedLanguageCode($data);

            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $resourceId) {
                // Ensure the shared key was provided.
                $sharedKey = isset($_GET['shared_key']) ? $_GET['shared_key'] : null;
                $format = strtolower(trim(strval($_GET['format'] ?? 'zip')));

                try {
                    while (ob_get_level() > 0) {
                        ob_end_flush();
                    }
                    if ($format === 'html') {
                        header('Content-Type: text/html; charset=utf-8');
                        $project->downloadProjectAsHTML($resourceId, $sharedKey, $languageCode);
                    } elseif ($format === 'qr-label') {
                        header('Content-Type: text/html; charset=utf-8');
                        $project->downloadProjectQrLabelSheet($resourceId, $sharedKey, $languageCode);
                    } else {
                        $project->downloadProjectAsZip($resourceId, $sharedKey, $languageCode);
                    }
                    exit;
                } catch (Exception $e) {
                    // Render the error as HTML.
                    header('Content-Type: text/html; charset=utf-8');
                    echo '<!DOCTYPE html><html><head><title>Error</title></head><body>';
                    echo '<h1>Download error</h1>';
                    echo '<p>' . htmlspecialchars($e->getMessage()) . '</p>';
                    echo '<p><a href="javascript:history.back()">Go back</a></p>';
                    echo '</body></html>';
                    exit;
                }
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        // Additional user-related routes.

        case 'users':
            $userManager = new UserManager($db);
            $userScope = strtolower(trim(strval($_GET['scope'] ?? '')));

            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $userScope === 'assignable') {
                echo json_encode($userManager->getAssignableUsers($userId));
                break;
            }

            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                if ($resourceId) {
                    // Return a specific user.
                    $result = $userManager->getUser($resourceId);
                } else {
                    // Return the user list.
                    $result = $userManager->getAllUsers();
                }
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                if (!$auth->isAdmin($userId)) {
                    http_response_code(403);
                    echo json_encode(['error' => 'Only administrators can access this resource.']);
                    break;
                }
                // Create a new user.
                $result = $userManager->createUser($data, $userId);
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $resourceId) {
                if (!$auth->isAdmin($userId)) {
                    http_response_code(403);
                    echo json_encode(['error' => 'Only administrators can access this resource.']);
                    break;
                }
                // Update the user.
                $result = $userManager->updateUser($resourceId, $data, $userId);
                echo json_encode($result);
            } else if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $resourceId) {
                if (!$auth->isAdmin($userId)) {
                    http_response_code(403);
                    echo json_encode(['error' => 'Only administrators can access this resource.']);
                    break;
                }
                // Delete the user.
                $result = $userManager->deleteUser($resourceId);
                echo json_encode($result);
            } else {
                throw new Exception('The request is invalid.');
            }
            break;

        default:
            http_response_code(404);
            echo json_encode(
                ['error' => $translator->translate('The resource could not be found.')],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            break;
    }
} catch (Exception $e) {
    http_response_code($e instanceof MediaStorageFull ? 507 : 400);
    echo json_encode(
        ['error' => $translator->translate($e instanceof PDOException ? 'Database error' : $e->getMessage())],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
}

$rawResponse = ob_get_clean();
$rawResponse = $translator->localizeJsonString($rawResponse);
$statusCode = http_response_code();

$isMutationRequest = in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT', 'PATCH', 'DELETE'], true);
$skipAuditByType = in_array($resourceType, ['logs', 'download'], true);
$shouldWriteAudit = $isMutationRequest && !$skipAuditByType && isset($auditTrail) && $auditTrail instanceof AuditTrail;

if ($shouldWriteAudit) {
    try {
        $actorSource = 'anonymous';
        if ($resourceType === 'scim') {
            $actorSource = 'scim';
        } else if ($userId) {
            $actorSource = 'user';
        }

        $auditRequestBody = $data;
        if (($auditRequestBody === null || $auditRequestBody === []) && !empty($_POST)) {
            $auditRequestBody = $_POST;
        }
        if (!empty($_FILES)) {
            if (!is_array($auditRequestBody)) {
                $auditRequestBody = [];
            }
            $auditRequestBody['_files'] = array_keys($_FILES);
        }

        $responsePayloadForAudit = decodeAuditResponse($rawResponse);

        $auditTrail->logHttpMutation([
            'actor_user_id' => $userId,
            'actor_source' => $actorSource,
            'http_method' => $_SERVER['REQUEST_METHOD'],
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'action_name' => $action,
            'request_body' => [],
            'response_body' => [],
            'status_code' => $statusCode,
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null
        ]);
    } catch (Exception $auditError) {
        error_log('audit log failed: ' . $auditError->getMessage());
    }
}

echo $rawResponse;

// Helper that extracts the Bearer token.
function getBearerToken()
{
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    if (!$headers && !empty($_SERVER)) {
        $headers = $_SERVER;
    }
    $headerValue = $headers['Authorization'] ?? ($headers['authorization'] ?? null);
    if (!$headerValue) {
        $headerValue = $headers['HTTP_AUTHORIZATION'] ?? null;
    }
    if ($headerValue) {
        if (preg_match('/Bearer\s(\S+)/', $headerValue, $matches)) {
            return $matches[1];
        }
    }
    return null;
}

function decodeAuditResponse($raw)
{
    $trimmed = trim(strval($raw));
    if ($trimmed === '') {
        return null;
    }
    $decoded = json_decode($trimmed, true);
    if (json_last_error() === JSON_ERROR_NONE) {
        return $decoded;
    }
    return ['raw' => substr($trimmed, 0, 4000)];
}

function redactSensitiveData($value)
{
    $sensitiveKeys = [
        'password', 'token', 'token_hash', 'authorization', 'secret',
        'saml_certificate', 'csrf', 'api_key'
    ];

    if (is_array($value)) {
        $masked = [];
        foreach ($value as $key => $item) {
            $keyName = strtolower(strval($key));
            $isSensitive = false;
            foreach ($sensitiveKeys as $sensitiveKey) {
                if (strpos($keyName, $sensitiveKey) !== false) {
                    $isSensitive = true;
                    break;
                }
            }
            $masked[$key] = $isSensitive ? '***' : redactSensitiveData($item);
        }
        return $masked;
    }

    return $value;
}
