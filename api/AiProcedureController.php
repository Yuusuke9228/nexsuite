<?php

require_once __DIR__ . '/AiProcedureService.php';

class AiProcedureController
{
    private $service;

    public function __construct($db)
    {
        $this->service = new AiProcedureService($db);
    }

    public function handle(string $method, $resourceId, $action, array $data, int $userId): array
    {
        if ($method === 'POST' && $resourceId && $action === 'project') {
            $mediaId = intval($data['media_id'] ?? 0);
            $languageCode = $data['language_code'] ?? 'ja';
            $overwriteSteps = !array_key_exists('overwrite_steps', $data ?: []) || !empty($data['overwrite_steps']);
            return $this->service->generateProjectDraft(intval($resourceId), $userId, $languageCode, $mediaId, $overwriteSteps);
        }

        if ($method === 'POST' && $resourceId && $action === 'preview') {
            $mediaId = intval($data['media_id'] ?? 0);
            $languageCode = $data['language_code'] ?? 'ja';
            return $this->service->previewProjectDraft(intval($resourceId), $userId, $languageCode, $mediaId);
        }

        if ($method === 'POST' && $resourceId && $action === 'apply') {
            $analysisId = intval($data['analysis_id'] ?? 0);
            $applyMode = strval($data['apply_mode'] ?? 'replace');
            $overwriteSubtitles = !array_key_exists('overwrite_subtitles', $data ?: []) || !empty($data['overwrite_subtitles']);
            return $this->service->applyProjectDraft(intval($resourceId), $userId, $analysisId, $applyMode, $overwriteSubtitles);
        }

        if ($method === 'GET' && intval($resourceId) > 0 && $action === 'logs') {
            $limit = isset($_GET['limit']) ? intval($_GET['limit']) : 20;
            return $this->service->listProjectLogs(intval($resourceId), $userId, $limit);
        }

        if ($method === 'GET' && strval($resourceId) === 'admin' && $action === 'logs') {
            $limit = isset($_GET['limit']) ? intval($_GET['limit']) : 50;
            return $this->service->listAdminLogs($userId, $limit);
        }

        throw new Exception('The request is invalid.');
    }
}
