<?php

require_once __DIR__ . '/AccessControl.php';
require_once __DIR__ . '/SttService.php';
require_once __DIR__ . '/VideoTypeClassifierService.php';
require_once __DIR__ . '/AudioTranscriptionService.php';
require_once __DIR__ . '/VideoSceneAnalysisService.php';
require_once __DIR__ . '/VideoActionAnalysisService.php';
require_once __DIR__ . '/VideoOcrService.php';
require_once __DIR__ . '/ProcedureSynthesisService.php';
require_once __DIR__ . '/SubtitleCorrectionService.php';
require_once __DIR__ . '/DomainVideoLexicon.php';

class AiProcedureService
{
    private $db;
    private $accessControl;
    private $sttService;
    private $videoTypeClassifier;
    private $audioService;
    private $sceneService;
    private $actionService;
    private $ocrService;
    private $synthesisService;
    private $subtitleCorrectionService;
    private $lastTranscriptSource = 'stt';
    private static $ffmpegBinary = null;

    public function __construct($db)
    {
        $this->db = $db;
        $this->accessControl = new AccessControl($db);
        $this->sttService = new SttService($db);
        $this->videoTypeClassifier = new VideoTypeClassifierService();
        $this->audioService = new AudioTranscriptionService($db);
        $this->sceneService = new VideoSceneAnalysisService();
        $this->actionService = new VideoActionAnalysisService();
        $this->ocrService = new VideoOcrService();
        $this->synthesisService = new ProcedureSynthesisService();
        $this->subtitleCorrectionService = new SubtitleCorrectionService();
        $this->ensureAnalysisSchema();
    }

    private function ensureAnalysisSchema(): void
    {
        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_ai_analysis_logs (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                media_id INT NOT NULL,
                video_type VARCHAR(64) NOT NULL DEFAULT 'mixed',
                analysis_mode VARCHAR(32) NOT NULL DEFAULT 'mixed',
                pipeline_route VARCHAR(120) NOT NULL DEFAULT '',
                status ENUM('success','failed') NOT NULL DEFAULT 'success',
                error_stage VARCHAR(80) NULL,
                error_message TEXT NULL,
                sources_json LONGTEXT NULL,
                result_json LONGTEXT NULL,
                created_by INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_ai_logs_project_created (project_id, created_at),
                INDEX idx_ai_logs_status (status, created_at),
                INDEX idx_ai_logs_creator (created_by, created_at)
            )
        ");
        $this->db->query("ALTER TABLE project_steps ADD COLUMN IF NOT EXISTS ai_title VARCHAR(255) NULL AFTER step_text");
        $this->db->query("ALTER TABLE project_steps ADD COLUMN IF NOT EXISTS ai_description TEXT NULL AFTER ai_title");
        $this->db->query("ALTER TABLE project_steps ADD COLUMN IF NOT EXISTS ai_requires_review TINYINT(1) NOT NULL DEFAULT 0 AFTER ai_description");
        $this->db->query("ALTER TABLE project_steps ADD COLUMN IF NOT EXISTS ai_confidence FLOAT NOT NULL DEFAULT 0 AFTER ai_requires_review");
        $this->db->query("ALTER TABLE project_steps ADD COLUMN IF NOT EXISTS ai_video_type VARCHAR(64) NULL AFTER ai_confidence");
        $this->db->query("ALTER TABLE project_steps ADD COLUMN IF NOT EXISTS ai_source_mode VARCHAR(32) NULL AFTER ai_video_type");
        $this->db->query("ALTER TABLE project_steps ADD COLUMN IF NOT EXISTS ai_thumbnail_path VARCHAR(255) NULL AFTER ai_source_mode");
        $this->db->query("ALTER TABLE project_steps ADD COLUMN IF NOT EXISTS ai_meta_json LONGTEXT NULL AFTER ai_thumbnail_path");
        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_ai_correction_memory (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                target_type ENUM('step','subtitle') NOT NULL,
                target_id INT NULL,
                original_text TEXT NULL,
                corrected_text TEXT NULL,
                correction_kind VARCHAR(64) NOT NULL DEFAULT 'manual_edit',
                created_by INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_ai_memory_project (project_id, target_type, created_at)
            )
        ");
        $this->db->query("
            CREATE TABLE IF NOT EXISTS project_ai_failure_mining (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                media_id INT NOT NULL,
                video_type VARCHAR(64) NOT NULL DEFAULT 'mixed',
                failure_code VARCHAR(80) NOT NULL,
                detail_json LONGTEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_ai_failure_project (project_id, created_at)
            )
        ");
    }

    public function previewProjectDraft($projectId, $userId, $languageCode = 'ja', $mediaId = 0): array
    {
        $projectId = intval($projectId);
        $userId = intval($userId);
        $mediaId = intval($mediaId);
        $languageCode = $this->normalizeLanguageCode($languageCode);

        if (!$this->accessControl->canManageProject($userId, $projectId)) {
            throw new Exception('You do not have permission to run AI step analysis for this manual.');
        }

        $media = $this->resolveTargetMedia($projectId, $mediaId);
        return $this->runMultiModalAnalysis($projectId, intval($media['id']), $media, $userId, $languageCode);
    }

    public function applyProjectDraft($projectId, $userId, $analysisId, $applyMode = 'replace', $overwriteSubtitles = true): array
    {
        $projectId = intval($projectId);
        $userId = intval($userId);
        $analysisId = intval($analysisId);
        $applyMode = $this->normalizeApplyMode($applyMode);
        $overwriteSubtitles = boolval($overwriteSubtitles);

        if ($analysisId <= 0) {
            throw new Exception('The analysis result ID is invalid.');
        }
        if (!$this->accessControl->canManageProject($userId, $projectId)) {
            throw new Exception('You do not have permission to apply AI step analysis for this manual.');
        }

        $logRow = $this->loadAnalysisLog($analysisId, $projectId);
        if (!$logRow) {
            throw new Exception('The analysis result log could not be found. Run the preview again.');
        }
        if (strval($logRow['status'] ?? '') !== 'success') {
            throw new Exception('Failed analysis results cannot be applied.');
        }

        $result = json_decode(strval($logRow['result_json'] ?? ''), true);
        if (!is_array($result)) {
            throw new Exception('Failed to load the analysis result.');
        }

        $status = strtolower(trim(strval($result['status'] ?? 'ok')));
        $canApply = !array_key_exists('can_apply', $result) || !empty($result['can_apply']);
        if ($status === 'insufficient_evidence' || !$canApply) {
            throw new Exception(strval($result['message'] ?? 'This analysis result cannot be applied automatically because the supporting evidence is insufficient.'));
        }

        $steps = is_array($result['main_steps'] ?? null) ? $result['main_steps'] : (is_array($result['steps'] ?? null) ? $result['steps'] : []);
        $subtitleCandidates = is_array($result['subtitle_candidates'] ?? null) ? $result['subtitle_candidates'] : [];
        $languageCode = $this->normalizeLanguageCode(strval($result['language_code'] ?? 'ja'));
        if (empty($steps)) {
            throw new Exception('There are no applicable step candidates to apply.');
        }

        if ($applyMode === 'replace') {
            $this->db->delete('project_steps', 'project_id = ?', [$projectId]);
        }
        $maxOrderRow = $this->db->fetchRow(
            "SELECT COALESCE(MAX(sort_order), 0) AS max_order FROM project_steps WHERE project_id = ?",
            [$projectId]
        );
        $nextSortOrder = intval($maxOrderRow['max_order'] ?? 0) + 1;

        foreach ($steps as $step) {
            $title = trim(strval($step['title'] ?? ''));
            $description = trim(strval($step['description'] ?? ''));
            $stepText = trim(strval($step['step_text'] ?? ''));
            if ($title !== '' && $description !== '') {
                $stepText = $title . '：' . $description;
            } elseif ($title !== '') {
                $stepText = $title;
            }
            if ($stepText === '') {
                continue;
            }

            $meta = [
                'speech_confidence' => round(floatval($step['speech_confidence'] ?? 0), 3),
                'visual_confidence' => round(floatval($step['visual_confidence'] ?? 0), 3),
                'ocr_confidence' => round(floatval($step['ocr_confidence'] ?? 0), 3),
                'action_confidence' => round(floatval($step['action_confidence'] ?? 0), 3),
                'evidence' => $step['evidence'] ?? []
            ];

            $this->db->insert('project_steps', [
                'project_id' => $projectId,
                'step_time' => floatval($step['step_time'] ?? 0),
                'step_text' => $stepText,
                'ai_title' => $title !== '' ? $title : null,
                'ai_description' => $description !== '' ? $description : null,
                'ai_requires_review' => !empty($step['requires_review']) ? 1 : 0,
                'ai_confidence' => floatval($step['confidence'] ?? 0),
                'ai_video_type' => strval($result['video_type'] ?? 'mixed'),
                'ai_source_mode' => strval($step['source_mode'] ?? ($result['analysis_mode'] ?? 'mixed')),
                'ai_thumbnail_path' => strval($step['thumbnail_path'] ?? ''),
                'ai_meta_json' => json_encode($meta, JSON_UNESCAPED_UNICODE),
                'sort_order' => $nextSortOrder,
                'created_by' => $userId
            ]);
            $nextSortOrder += 1;
        }

        if ($overwriteSubtitles && !empty($subtitleCandidates)) {
            if ($applyMode === 'replace') {
                $this->db->delete(
                    'project_subtitles',
                    'project_id = ? AND language_code = ? AND source_type = ?',
                    [$projectId, $languageCode, 'auto_stub']
                );
            }

            foreach ($subtitleCandidates as $segment) {
                $text = trim(strval($segment['text'] ?? ''));
                if ($text === '') {
                    continue;
                }
                $start = max(0.0, floatval($segment['start'] ?? 0));
                $end = max($start + 0.2, floatval($segment['end'] ?? ($start + 1.4)));
                $this->db->insert('project_subtitles', [
                    'project_id' => $projectId,
                    'language_code' => $languageCode,
                    'start_time' => $start,
                    'end_time' => $end,
                    'subtitle_text' => $text,
                    'source_type' => 'auto_stub',
                    'created_by' => $userId
                ]);
            }
        }

        return [
            'success' => true,
            'analysis_id' => $analysisId,
            'video_type' => strval($result['video_type'] ?? 'mixed'),
            'analysis_mode' => strval($result['analysis_mode'] ?? 'mixed'),
            'transcription_source' => strval($result['transcription_source'] ?? 'unknown'),
            'pipeline_route' => strval($result['pipeline_route'] ?? ''),
            'step_count' => count($steps),
            'subtitle_count' => count($subtitleCandidates),
            'steps' => $this->db->fetchAll(
                "SELECT * FROM project_steps WHERE project_id = ? ORDER BY sort_order ASC, step_time ASC, id ASC",
                [$projectId]
            ),
            'subtitles' => $this->db->fetchAll(
                "SELECT * FROM project_subtitles WHERE project_id = ? ORDER BY language_code, start_time, id",
                [$projectId]
            )
        ];
    }

    public function listProjectLogs($projectId, $userId, $limit = 20): array
    {
        $projectId = intval($projectId);
        $userId = intval($userId);
        $limit = max(1, min(200, intval($limit)));

        if (!$this->accessControl->canManageProject($userId, $projectId)) {
            throw new Exception('You do not have permission to view this analysis log.');
        }

        return $this->db->fetchAll(
            "SELECT id, project_id, media_id, video_type, analysis_mode, pipeline_route, status, error_stage, error_message, created_by, created_at
             FROM project_ai_analysis_logs
             WHERE project_id = ?
             ORDER BY id DESC
             LIMIT {$limit}",
            [$projectId]
        ) ?: [];
    }

    public function listAdminLogs($userId, $limit = 50): array
    {
        $userId = intval($userId);
        $limit = max(1, min(200, intval($limit)));
        if (!$this->userIsAdmin($userId)) {
            throw new Exception('Only administrators can view the AI analysis log list.');
        }

        return $this->db->fetchAll(
            "SELECT l.id, l.project_id, l.media_id, l.video_type, l.analysis_mode, l.pipeline_route, l.status,
                    l.error_stage, l.error_message, l.created_by, l.created_at, p.title AS project_title
             FROM project_ai_analysis_logs l
             LEFT JOIN projects p ON p.id = l.project_id
             ORDER BY l.id DESC
             LIMIT {$limit}"
        ) ?: [];
    }

    private function runMultiModalAnalysis(int $projectId, int $mediaId, array $media, int $userId, string $languageCode): array
    {
        $localVideoPath = $this->toLocalPath($media['file_path'] ?? '');
        if (!$localVideoPath || !is_file($localVideoPath)) {
            $response = $this->buildFailureResponse(
                $projectId,
                $mediaId,
                $userId,
                'input.video',
                '動画ファイルが見つかりません。',
                [],
                $languageCode
            );
            return $response;
        }

        $projectRow = $this->db->fetchRow("SELECT title FROM projects WHERE id = ?", [$projectId]);
        $projectTitle = trim(strval($projectRow['title'] ?? ''));
        $existingSubtitles = $this->fetchExistingSubtitleSegments($projectId, $languageCode);
        $companyProfile = DomainVideoLexicon::detectCompanyProfile($projectTitle, [
            implode(' ', array_map(static function (array $segment): string {
                return strval($segment['text'] ?? $segment['subtitle_text'] ?? '');
            }, $existingSubtitles))
        ]);

        $audio = $this->audioService->analyze($projectId, $mediaId, $languageCode, $userId, $localVideoPath, [
            'project_title' => $projectTitle,
            'existing_subtitles' => $existingSubtitles,
            'company_profile' => $companyProfile
        ]);
        $scene = $this->sceneService->analyze($localVideoPath, 20);
        $scene = $this->persistFrameThumbnails($projectId, $mediaId, $scene);

        $ocr = $this->ocrService->analyze($scene['frame_samples'] ?? [], $languageCode, [
            'project_title' => $projectTitle
        ]);
        $classification = $this->videoTypeClassifier->classify([
            'transcript_segments' => $audio['filtered_segments'] ?? [],
            'ocr_segments' => $ocr['segments'] ?? [],
            'existing_subtitles' => $existingSubtitles,
            'project_title' => $projectTitle,
            'domain_terms' => $audio['domain_terms'] ?? [],
            'company_profile' => $companyProfile,
            'speech_count' => count($audio['filtered_segments'] ?? []),
            'subtitle_count' => count($existingSubtitles),
            'motion_score' => floatval($scene['motion_score'] ?? 0),
            'ocr_density' => floatval($ocr['density'] ?? 0),
            'ui_density' => floatval($scene['ui_density'] ?? 0),
            'text_density' => floatval($scene['text_density'] ?? 0)
        ]);

        $action = $this->actionService->analyze($scene, strval($classification['video_type'] ?? 'mixed'), [
            'project_title' => $projectTitle,
            'ocr_segments' => $ocr['segments'] ?? [],
            'transcript_segments' => $audio['filtered_segments'] ?? [],
            'existing_subtitles' => $existingSubtitles,
            'domain_terms' => $audio['domain_terms'] ?? [],
            'company_profile' => $companyProfile
        ]);

        $synthesis = $this->synthesisService->synthesize([
            'video_type' => strval($classification['video_type'] ?? 'mixed'),
            'analysis_mode' => strval($classification['analysis_mode'] ?? 'mixed'),
            'domain_category' => strval($classification['domain_category'] ?? ''),
            'domain_terms' => $classification['domain_terms'] ?? [],
            'company_profile' => strval($classification['company_profile'] ?? $companyProfile),
            'transcript_segments' => $audio['segments'] ?? [],
            'filtered_transcript_segments' => $audio['filtered_segments'] ?? [],
            'existing_subtitles' => $existingSubtitles,
            'scene_analysis' => $scene,
            'action_events' => $action['events'] ?? [],
            'ocr_segments' => $ocr['segments'] ?? [],
            'project_title' => $projectTitle,
            'ocr_stable_terms' => $ocr['stable_terms'] ?? []
        ]);

        $analysisStatus = strval($synthesis['status'] ?? 'ok');
        $analysisMessage = trim(strval($synthesis['message'] ?? ''));
        $mainSteps = is_array($synthesis['main_steps'] ?? null) ? $synthesis['main_steps'] : (is_array($synthesis['steps'] ?? null) ? $synthesis['steps'] : []);
        $reviewCandidates = is_array($synthesis['review_candidates'] ?? null) ? $synthesis['review_candidates'] : [];
        $route = strval($synthesis['route'] ?? 'F:no_usable_signal');

        $subtitleResult = $this->subtitleCorrectionService->generate([
            'project_title' => $projectTitle,
            'video_type' => strval($classification['video_type'] ?? 'mixed'),
            'company_profile' => strval($classification['company_profile'] ?? $companyProfile),
            'domain_category' => strval($synthesis['domain_category'] ?? $classification['domain_category'] ?? ''),
            'domain_terms' => $classification['domain_terms'] ?? [],
            'transcript_segments' => $audio['segments'] ?? [],
            'existing_subtitles' => $existingSubtitles,
            'ocr_segments' => $ocr['segments'] ?? [],
            'main_steps' => $mainSteps
        ]);
        $subtitles = is_array($subtitleResult['subtitle_candidates'] ?? null) ? $subtitleResult['subtitle_candidates'] : [];

        $errors = $this->mergeErrors($audio['errors'] ?? [], $scene['errors'] ?? [], $ocr['errors'] ?? []);
        if (empty($mainSteps) && $analysisStatus !== 'insufficient_evidence') {
            $failure = $this->buildFailureResponse(
                $projectId,
                $mediaId,
                $userId,
                'synthesis.empty',
                'Steps候補を生成できませんでした。Video typeや素材をconfirmationしてください。',
                [
                    'video_type' => $classification['video_type'] ?? 'mixed',
                    'analysis_mode' => $classification['analysis_mode'] ?? 'mixed',
                    'pipeline_route' => $route,
                    'errors' => $errors
                ],
                $languageCode
            );
            return $failure;
        }

        $canApply = !empty($mainSteps) && $analysisStatus === 'ok';
        $resultPayload = [
            'project_id' => $projectId,
            'media_id' => $mediaId,
            'language_code' => $languageCode,
            'video_type' => strval($classification['video_type'] ?? 'mixed'),
            'video_type_confidence' => floatval($classification['confidence'] ?? 0),
            'video_type_reasons' => $classification['reasons'] ?? [],
            'company_profile' => strval($classification['company_profile'] ?? $companyProfile),
            'business_category' => strval($synthesis['domain_category'] ?? $classification['domain_category'] ?? ''),
            'analysis_mode' => strval($classification['analysis_mode'] ?? 'mixed'),
            'status' => $analysisStatus,
            'message' => $analysisMessage,
            'can_apply' => $canApply,
            'pipeline_route' => $route,
            'transcription_source' => strval($audio['source'] ?? 'unknown'),
            'speech_available' => !empty($audio['speech_available']),
            'silent_video' => !empty($audio['silent_video']),
            'steps' => $mainSteps,
            'main_steps' => $mainSteps,
            'review_candidates' => $reviewCandidates,
            'subtitle_candidates' => $subtitles,
            'errors' => $errors,
            'logs' => [
                'audio' => [
                    'source' => $audio['source'] ?? 'none',
                    'segment_count' => count($audio['segments'] ?? []),
                    'filtered_count' => count($audio['filtered_segments'] ?? []),
                    'excluded_count' => count($audio['excluded_segments'] ?? []),
                    'domain_terms' => $audio['domain_terms'] ?? [],
                    'company_profile' => strval($classification['company_profile'] ?? $companyProfile)
                ],
                'visual' => [
                    'frame_count' => count($scene['frame_samples'] ?? []),
                    'scene_hint_count' => count($scene['scene_hints'] ?? []),
                    'motion_score' => floatval($scene['motion_score'] ?? 0),
                    'metrics_engine' => strval($scene['metrics_engine'] ?? 'php_fallback'),
                    'ui_density' => floatval($scene['ui_density'] ?? 0),
                    'text_density' => floatval($scene['text_density'] ?? 0)
                ],
                'ocr' => [
                    'available' => !empty($ocr['available']),
                    'engine' => strval($ocr['engine'] ?? 'none'),
                    'segment_count' => count($ocr['segments'] ?? []),
                    'density' => floatval($ocr['density'] ?? 0),
                    'stable_terms' => $ocr['stable_terms'] ?? [],
                    'quality' => $ocr['quality'] ?? []
                ],
                'action' => [
                    'event_count' => count($action['events'] ?? []),
                    'dominant_action' => $action['dominant_action'] ?? 'state_change',
                    'summary' => $action['summary'] ?? []
                ],
                'synthesis' => [
                    'status' => $analysisStatus,
                    'message' => $analysisMessage,
                    'main_step_count' => count($mainSteps),
                    'review_candidate_count' => count($reviewCandidates),
                    'step_confidence_threshold' => floatval($synthesis['step_confidence_threshold'] ?? 0)
                ],
                'subtitles' => [
                    'count' => count($subtitles),
                    'generated_by' => 'SubtitleCorrectionService'
                ]
            ]
        ];

        $logId = $this->insertAnalysisLog($projectId, $mediaId, $userId, [
            'video_type' => $resultPayload['video_type'],
            'analysis_mode' => $resultPayload['analysis_mode'],
            'pipeline_route' => $resultPayload['pipeline_route'],
            'status' => 'success',
            'error_stage' => null,
            'error_message' => null,
            'sources' => $resultPayload['logs'],
            'result' => $resultPayload
        ]);

        $resultPayload['success'] = true;
        $resultPayload['analysis_id'] = intval($logId);
        $resultPayload['step_count'] = count($mainSteps);
        $resultPayload['review_candidate_count'] = count($reviewCandidates);
        $resultPayload['subtitle_count'] = count($subtitles);
        return $resultPayload;
    }

    private function fetchExistingSubtitleSegments(int $projectId, string $languageCode): array
    {
        $rows = $this->db->fetchAll(
            "SELECT start_time AS start, end_time AS end, subtitle_text AS text
             FROM project_subtitles
             WHERE project_id = ? AND language_code = ?
             ORDER BY start_time, id",
            [$projectId, $languageCode]
        );
        if (!is_array($rows) || empty($rows)) {
            $rows = $this->db->fetchAll(
                "SELECT start_time AS start, end_time AS end, subtitle_text AS text
                 FROM project_subtitles
                 WHERE project_id = ?
                 ORDER BY start_time, id",
                [$projectId]
            );
        }
        return is_array($rows) ? $rows : [];
    }

    private function persistFrameThumbnails(int $projectId, int $mediaId, array $scene): array
    {
        $samples = is_array($scene['frame_samples'] ?? null) ? $scene['frame_samples'] : [];
        if (empty($samples)) {
            return $scene;
        }

        foreach ($samples as $index => $sample) {
            $localFramePath = strval($sample['frame_path'] ?? '');
            if ($localFramePath === '' || !is_file($localFramePath)) {
                continue;
            }
            $time = round(floatval($sample['time'] ?? 0), 2);
            $thumb = $this->copyThumbnailIntoProject($projectId, $mediaId, $localFramePath, $time, $index);
            if ($thumb !== null) {
                $samples[$index]['thumbnail_path'] = $thumb;
            }
        }
        $scene['frame_samples'] = $samples;
        return $scene;
    }

    private function copyThumbnailIntoProject(int $projectId, int $mediaId, string $localFramePath, float $time, int $index): ?string
    {
        $projectDir = dirname(__DIR__) . '/uploads/project_' . $projectId . '/ai_thumbs';
        if (!is_dir($projectDir) && !@mkdir($projectDir, 0755, true) && !is_dir($projectDir)) {
            return null;
        }
        @chmod($projectDir, 0755);

        $hashSeed = $projectId . ':' . $mediaId . ':' . $time . ':' . $index . ':' . basename($localFramePath);
        $name = 'ai_' . md5($hashSeed) . '.jpg';
        $destPath = $projectDir . '/' . $name;
        if (!@copy($localFramePath, $destPath)) {
            return null;
        }
        @chmod($destPath, 0644);

        return $this->localPathToWebPath($destPath);
    }

    private function localPathToWebPath(string $localPath): string
    {
        $root = rtrim(dirname(__DIR__), '/');
        if (strpos($localPath, $root) === 0) {
            $relative = substr($localPath, strlen($root));
            $base = rtrim(defined('APP_BASE_PATH') ? APP_BASE_PATH : '', '/');
            return ($base !== '' ? $base : '') . $relative;
        }
        return $localPath;
    }

    private function insertAnalysisLog(int $projectId, int $mediaId, int $userId, array $payload): int
    {
        return intval($this->db->insert('project_ai_analysis_logs', [
            'project_id' => $projectId,
            'media_id' => $mediaId,
            'video_type' => strval($payload['video_type'] ?? 'mixed'),
            'analysis_mode' => strval($payload['analysis_mode'] ?? 'mixed'),
            'pipeline_route' => strval($payload['pipeline_route'] ?? ''),
            'status' => strval($payload['status'] ?? 'success'),
            'error_stage' => $payload['error_stage'] !== null ? strval($payload['error_stage']) : null,
            'error_message' => $payload['error_message'] !== null ? strval($payload['error_message']) : null,
            'sources_json' => json_encode($payload['sources'] ?? [], JSON_UNESCAPED_UNICODE),
            'result_json' => json_encode($payload['result'] ?? [], JSON_UNESCAPED_UNICODE),
            'created_by' => $userId
        ]));
    }

    private function loadAnalysisLog(int $analysisId, int $projectId): ?array
    {
        $row = $this->db->fetchRow(
            "SELECT * FROM project_ai_analysis_logs WHERE id = ? AND project_id = ?",
            [$analysisId, $projectId]
        );
        return is_array($row) ? $row : null;
    }

    private function normalizeApplyMode(string $mode): string
    {
        $value = strtolower(trim($mode));
        return $value === 'append' ? 'append' : 'replace';
    }

    private function userIsAdmin(int $userId): bool
    {
        $row = $this->db->fetchRow("SELECT role FROM users WHERE id = ?", [$userId]);
        return is_array($row) && strval($row['role'] ?? '') === 'admin';
    }

    private function mergeErrors(...$groups): array
    {
        $all = [];
        foreach ($groups as $group) {
            if (!is_array($group)) {
                continue;
            }
            foreach ($group as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $all[] = [
                    'stage' => strval($item['stage'] ?? 'unknown'),
                    'message' => strval($item['message'] ?? '')
                ];
            }
        }
        return $all;
    }

    private function buildFailureResponse(
        int $projectId,
        int $mediaId,
        int $userId,
        string $stage,
        string $message,
        array $extras,
        string $languageCode
    ): array {
        $payload = [
            'project_id' => $projectId,
            'media_id' => $mediaId,
            'language_code' => $languageCode,
            'video_type' => strval($extras['video_type'] ?? 'mixed'),
            'analysis_mode' => strval($extras['analysis_mode'] ?? 'mixed'),
            'pipeline_route' => strval($extras['pipeline_route'] ?? 'F:no_usable_signal'),
            'transcription_source' => strval($extras['transcription_source'] ?? 'none'),
            'speech_available' => false,
            'step_count' => 0,
            'subtitle_count' => 0,
            'steps' => [],
            'subtitle_candidates' => [],
            'errors' => $extras['errors'] ?? [],
            'failure' => [
                'stage' => $stage,
                'message' => $message
            ]
        ];

        $logId = $this->insertAnalysisLog($projectId, $mediaId, $userId, [
            'video_type' => $payload['video_type'],
            'analysis_mode' => $payload['analysis_mode'],
            'pipeline_route' => $payload['pipeline_route'],
            'status' => 'failed',
            'error_stage' => $stage,
            'error_message' => $message,
            'sources' => ['errors' => $payload['errors']],
            'result' => $payload
        ]);

        $payload['success'] = false;
        $payload['analysis_id'] = intval($logId);
        return $payload;
    }

    public function generateProjectDraft($projectId, $userId, $languageCode = 'ja', $mediaId = 0, $overwriteSteps = true)
    {
        $projectId = intval($projectId);
        $userId = intval($userId);
        $mediaId = intval($mediaId);
        $languageCode = $this->normalizeLanguageCode($languageCode);
        $overwriteSteps = boolval($overwriteSteps);

        if (!$this->accessControl->canManageProject($userId, $projectId)) {
            throw new Exception('You do not have permission to run AI step analysis for this manual.');
        }

        $media = $this->resolveTargetMedia($projectId, $mediaId);
        $segments = $this->transcribeSegments($projectId, intval($media['id']), $languageCode, $userId);
        if (!is_array($segments) || empty($segments)) {
            throw new Exception('The subtitle segments required for AI step analysis could not be retrieved.');
        }

        $sceneHints = $this->detectSceneHintsForMedia($media);
        $stepDrafts = self::buildStepCandidatesFromSegments($segments, $sceneHints);
        if (empty($stepDrafts)) {
            throw new Exception('AI step candidates could not be generated. Check the audio quality or the video content.');
        }

        if ($overwriteSteps) {
            $this->db->delete('project_steps', 'project_id = ?', [$projectId]);
        }

        $maxOrderRow = $this->db->fetchRow(
            "SELECT COALESCE(MAX(sort_order), 0) AS max_order FROM project_steps WHERE project_id = ?",
            [$projectId]
        );
        $nextSortOrder = intval($maxOrderRow['max_order'] ?? 0) + 1;

        $createdSteps = [];
        foreach ($stepDrafts as $draft) {
            $stepText = trim(strval($draft['step_text'] ?? ''));
            if ($stepText === '') {
                continue;
            }

            $stepId = $this->db->insert('project_steps', [
                'project_id' => $projectId,
                'step_time' => floatval($draft['step_time'] ?? 0),
                'step_text' => $stepText,
                'sort_order' => $nextSortOrder,
                'created_by' => $userId
            ]);
            $nextSortOrder += 1;

            $row = $this->db->fetchRow("SELECT * FROM project_steps WHERE id = ?", [$stepId]);
            if ($row) {
                $createdSteps[] = $row;
            }
        }

        return [
            'media_id' => intval($media['id']),
            'language_code' => $languageCode,
            'transcription_source' => $this->lastTranscriptSource,
            'subtitle_count' => count($segments),
            'step_count' => count($createdSteps),
            'scene_hint_count' => count($sceneHints),
            'steps' => $this->db->fetchAll(
                "SELECT * FROM project_steps WHERE project_id = ? ORDER BY sort_order ASC, step_time ASC, id ASC",
                [$projectId]
            ),
            'subtitles' => $this->db->fetchAll(
                "SELECT * FROM project_subtitles WHERE project_id = ? ORDER BY language_code, start_time, id",
                [$projectId]
            )
        ];
    }

    protected function transcribeSegments($projectId, $mediaId, $languageCode, $userId)
    {
        try {
            $segments = $this->sttService->transcribeProjectMedia($projectId, $mediaId, $languageCode, $userId);
            $this->lastTranscriptSource = 'stt';
            return $segments;
        } catch (Exception $error) {
            $fallback = $this->db->fetchAll(
                "SELECT start_time AS start, end_time AS end, subtitle_text AS text
                 FROM project_subtitles
                 WHERE project_id = ? AND language_code = ?
                 ORDER BY start_time, id",
                [$projectId, $languageCode]
            );
            if (!is_array($fallback) || empty($fallback)) {
                $fallback = $this->db->fetchAll(
                    "SELECT start_time AS start, end_time AS end, subtitle_text AS text
                     FROM project_subtitles
                     WHERE project_id = ?
                     ORDER BY start_time, id",
                    [$projectId]
                );
            }
            if (is_array($fallback) && !empty($fallback)) {
                $this->lastTranscriptSource = 'existing_subtitles';
                return $fallback;
            }

            throw $error;
        }
    }

    protected function detectSceneHintsForMedia(array $media): array
    {
        $localPath = $this->toLocalPath($media['file_path'] ?? '');
        if (!$localPath || !is_file($localPath)) {
            return [];
        }
        return self::detectSceneHintsFromLocalVideo($localPath);
    }

    private function resolveTargetMedia(int $projectId, int $mediaId): array
    {
        $target = null;
        if ($mediaId > 0) {
            $target = $this->db->fetchRow(
                "SELECT * FROM media_files WHERE id = ? AND project_id = ?",
                [$mediaId, $projectId]
            );
            if (!$target) {
                throw new Exception('The specified video media item could not be found.');
            }
        } else {
            $target = $this->db->fetchRow(
                "SELECT * FROM media_files WHERE project_id = ? AND file_type = ? ORDER BY id ASC LIMIT 1",
                [$projectId, 'video']
            );
            if (!$target) {
                throw new Exception('No video media is available for AI step analysis.');
            }
        }

        if (strval($target['file_type'] ?? '') !== 'video') {
            throw new Exception('AI step analysis supports video media only.');
        }
        return $target;
    }

    private function normalizeLanguageCode($languageCode): string
    {
        $value = strtolower(trim(str_replace('_', '-', strval($languageCode ?: 'ja'))));
        if ($value === '') {
            return 'ja';
        }
        if (strpos($value, 'zh') === 0) {
            return 'zh';
        }
        return preg_replace('/-.+$/', '', $value) ?: 'ja';
    }

    private function toLocalPath($webPath)
    {
        if (!$webPath) {
            return null;
        }

        if (strpos($webPath, '/') === 0) {
            $basePath = defined('APP_BASE_PATH') ? rtrim(APP_BASE_PATH, '/') : '';
            $trimmed = $webPath;
            if ($basePath !== '' && strpos($webPath, $basePath . '/') === 0) {
                $trimmed = substr($webPath, strlen($basePath));
            }
            return dirname(__DIR__) . $trimmed;
        }

        return $webPath;
    }

    public static function detectSceneHintsFromLocalVideo(string $localPath, float $threshold = 0.35): array
    {
        if (!is_file($localPath)) {
            return [];
        }
        $ffmpeg = self::resolveFfmpegBinary();
        if (!$ffmpeg) {
            return [];
        }

        $safeThreshold = max(0.05, min(0.95, floatval($threshold)));
        $filter = "select='gt(scene,{$safeThreshold})',showinfo";
        $command = escapeshellarg($ffmpeg)
            . ' -hide_banner -t 1800 -i ' . escapeshellarg($localPath)
            . ' -filter:v ' . escapeshellarg($filter)
            . ' -an -f null - 2>&1';

        exec($command, $outputLines, $exitCode);
        if (!is_array($outputLines) || empty($outputLines)) {
            return [];
        }

        $times = [];
        foreach ($outputLines as $line) {
            if (preg_match('/pts_time:([0-9]+(?:\.[0-9]+)?)/', strval($line), $match)) {
                $times[] = round(floatval($match[1]), 1);
            }
        }
        if (empty($times)) {
            return [];
        }

        sort($times);
        $deduped = [];
        $last = null;
        foreach ($times as $time) {
            if ($last === null || ($time - $last) >= 0.8) {
                $deduped[] = $time;
                $last = $time;
            }
            if (count($deduped) >= 300) {
                break;
            }
        }
        return $deduped;
    }

    public static function buildStepCandidatesFromSegments(array $segments, array $sceneHints = []): array
    {
        $normalizedSegments = [];
        foreach ($segments as $segment) {
            $entry = self::normalizeSegmentEntry($segment);
            if ($entry !== null) {
                $normalizedSegments[] = $entry;
            }
        }
        if (empty($normalizedSegments)) {
            return [];
        }

        usort($normalizedSegments, static function (array $a, array $b): int {
            if ($a['start'] === $b['start']) {
                return $a['end'] <=> $b['end'];
            }
            return $a['start'] <=> $b['start'];
        });

        $sceneHints = array_values(array_unique(array_map(static function ($value): float {
            return round(max(0, floatval($value)), 1);
        }, $sceneHints)));
        sort($sceneHints);

        $candidates = [];
        $buffer = null;

        foreach ($normalizedSegments as $segment) {
            if ($buffer === null) {
                $buffer = [
                    'start' => $segment['start'],
                    'end' => $segment['end'],
                    'texts' => [$segment['text']]
                ];
                continue;
            }

            $bufferText = self::joinTranscriptTexts($buffer['texts']);
            $bufferChars = self::textLength($bufferText);
            $bufferDuration = $buffer['end'] - $buffer['start'];
            $gap = $segment['start'] - $buffer['end'];
            $splitByGap = $gap >= 1.15;
            $splitByLength = $bufferChars >= 56 || $bufferDuration >= 9.5;
            $splitBySentence = $bufferChars >= 18 && self::endsWithSentenceDelimiter($bufferText);
            $splitByScene = self::hasSceneTransition($sceneHints, $buffer['start'], $segment['start']);

            if ($splitByGap || $splitByLength || $splitBySentence || $splitByScene) {
                $candidates[] = self::finalizeStepCandidate($buffer);
                $buffer = [
                    'start' => $segment['start'],
                    'end' => $segment['end'],
                    'texts' => [$segment['text']]
                ];
                continue;
            }

            $buffer['end'] = max($buffer['end'], $segment['end']);
            $buffer['texts'][] = $segment['text'];
        }

        if ($buffer !== null) {
            $candidates[] = self::finalizeStepCandidate($buffer);
        }

        if (empty($candidates)) {
            return [];
        }

        $refined = [];
        foreach ($candidates as $candidate) {
            $text = trim(strval($candidate['step_text'] ?? ''));
            if ($text === '') {
                continue;
            }

            $lastIndex = count($refined) - 1;
            if ($lastIndex >= 0 && self::textLength($text) <= 7) {
                $prev = $refined[$lastIndex];
                $refined[$lastIndex]['step_text'] = self::trimStepText(
                    trim(strval($prev['step_text'])) . ' ' . $text
                );
                continue;
            }

            $normalized = self::normalizeComparableText($text);
            $prevNormalized = $lastIndex >= 0 ? self::normalizeComparableText(strval($refined[$lastIndex]['step_text'])) : '';
            if ($normalized !== '' && $normalized === $prevNormalized) {
                continue;
            }

            $refined[] = [
                'step_time' => round(max(0, floatval($candidate['step_time'] ?? 0)), 1),
                'step_text' => $text
            ];
        }

        if (count($refined) > 24) {
            $picked = [];
            $maxIndex = count($refined) - 1;
            for ($i = 0; $i < 24; $i += 1) {
                $position = intval(round(($i / 23) * $maxIndex));
                $picked[] = $refined[$position];
            }
            $refined = $picked;
        }

        return $refined;
    }

    private static function normalizeSegmentEntry($segment): ?array
    {
        if (!is_array($segment)) {
            return null;
        }

        $start = floatval($segment['start_time'] ?? $segment['start'] ?? 0);
        $end = floatval($segment['end_time'] ?? $segment['end'] ?? ($start + 0.2));
        $text = self::normalizeSubtitleText(strval($segment['subtitle_text'] ?? $segment['text'] ?? ''));
        if ($text === '') {
            return null;
        }
        if ($end <= $start) {
            $end = $start + 0.4;
        }

        return [
            'start' => max(0, round($start, 3)),
            'end' => max(0.2, round($end, 3)),
            'text' => $text
        ];
    }

    private static function normalizeSubtitleText(string $text): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $text));
        if ($value === '') {
            return '';
        }

        $value = preg_replace('/^(えーと|えっと|あのー?|そのー?|ええと|では|それでは|はい、?|はい。|まずは)\s*/u', '', $value);
        $value = preg_replace('/^[、。,.!！?？\s]+/u', '', strval($value));
        return trim(strval($value));
    }

    private static function finalizeStepCandidate(array $buffer): array
    {
        $text = self::joinTranscriptTexts($buffer['texts'] ?? []);
        $stepText = self::trimStepText($text);
        return [
            'step_time' => round(max(0, floatval($buffer['start'] ?? 0)), 1),
            'step_text' => $stepText
        ];
    }

    private static function joinTranscriptTexts(array $texts): string
    {
        $chunks = [];
        foreach ($texts as $text) {
            $clean = self::normalizeSubtitleText(strval($text));
            if ($clean !== '') {
                $chunks[] = $clean;
            }
        }

        if (empty($chunks)) {
            return '';
        }

        $joined = implode(' ', $chunks);
        $joined = preg_replace('/\s+/u', ' ', $joined);
        return trim(strval($joined));
    }

    private static function trimStepText(string $text): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $text));
        if ($value === '') {
            return '';
        }

        if (self::textLength($value) <= 72) {
            return $value;
        }

        $head = function_exists('mb_substr') ? mb_substr($value, 0, 72, 'UTF-8') : substr($value, 0, 72);
        $match = [];
        if (preg_match('/^(.{20,72}?)[。.!?！？]/u', $value, $match)) {
            return trim(strval($match[1]));
        }
        return rtrim(strval($head)) . '…';
    }

    private static function textLength(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }
        return strlen($value);
    }

    private static function normalizeComparableText(string $value): string
    {
        $normalized = strtolower(trim($value));
        $normalized = preg_replace('/[\s\p{P}\p{S}]+/u', '', $normalized);
        return strval($normalized);
    }

    private static function endsWithSentenceDelimiter(string $value): bool
    {
        return preg_match('/[。.!?！？]\s*$/u', $value) === 1;
    }

    private static function hasSceneTransition(array $sceneHints, float $start, float $end): bool
    {
        if ($end <= $start || empty($sceneHints)) {
            return false;
        }
        foreach ($sceneHints as $hint) {
            if ($hint >= ($start + 0.5) && $hint <= ($end - 0.2)) {
                return true;
            }
        }
        return false;
    }

    private static function resolveFfmpegBinary(): ?string
    {
        if (self::$ffmpegBinary !== null) {
            return self::$ffmpegBinary;
        }

        $candidates = [];
        if (defined('FFMPEG_BINARY') && trim(strval(FFMPEG_BINARY)) !== '') {
            $candidates[] = trim(strval(FFMPEG_BINARY));
        }
        $candidates = array_merge($candidates, [
            '/opt/homebrew/bin/ffmpeg',
            '/usr/local/bin/ffmpeg',
            '/usr/bin/ffmpeg'
        ]);

        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_file($candidate) && is_executable($candidate)) {
                self::$ffmpegBinary = $candidate;
                return self::$ffmpegBinary;
            }
        }

        $resolved = trim(strval(@shell_exec('command -v ffmpeg 2>/dev/null')));
        self::$ffmpegBinary = $resolved !== '' ? $resolved : '';
        return self::$ffmpegBinary !== '' ? self::$ffmpegBinary : null;
    }
}
