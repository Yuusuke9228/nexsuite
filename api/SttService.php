<?php
// SttService.php - 実音声STT連携サービス
require_once __DIR__ . '/AccessControl.php';

class SttService
{
    private $db;
    private $accessControl;

    public function __construct($db)
    {
        $this->db = $db;
        $this->accessControl = new AccessControl($db);
    }

    public function transcribeProjectMedia($projectId, $mediaId, $languageCode, $userId)
    {
        if (!$this->accessControl->canManageProject($userId, $projectId)) {
            throw new Exception('このmanualのSTTを実行するauthorityがありません。');
        }

        $media = $this->db->fetchRow("SELECT * FROM media_files WHERE id = ? AND project_id = ?", [$mediaId, $projectId]);
        if (!$media || $media['file_type'] !== 'video') {
            throw new Exception('STTsubjectの動画メディアが見つかりません。');
        }

        $localPath = $this->toLocalPath($media['file_path']);
        if (!$localPath || !file_exists($localPath)) {
            throw new Exception('動画ファイルが見つかりません。');
        }

        $segments = [];

        if (defined('FASTER_WHISPER_COMMAND') && trim(strval(FASTER_WHISPER_COMMAND)) !== '') {
            $segments = $this->transcribeByFasterWhisper($localPath, $languageCode);
        } elseif (defined('OPENAI_API_KEY') && OPENAI_API_KEY) {
            $segments = $this->transcribeByOpenAI($localPath, $languageCode);
        } elseif (defined('WHISPER_CLI_COMMAND') && WHISPER_CLI_COMMAND) {
            $segments = $this->transcribeByCli($localPath, $languageCode);
        } else {
            throw new Exception('STT設定がありません。faster-whisper commandまたはローカル Whisper CLI を設定してください。');
        }

        if (empty($segments)) {
            throw new Exception('STTresultが空でした。');
        }

        $this->db->delete('project_subtitles', 'project_id = ? AND language_code = ? AND source_type = ?', [$projectId, $languageCode, 'auto_stub']);

        $created = [];
        foreach ($segments as $seg) {
            if (!isset($seg['start'], $seg['end'], $seg['text'])) {
                continue;
            }
            $id = $this->db->insert('project_subtitles', [
                'project_id' => intval($projectId),
                'language_code' => $languageCode ?: 'ja',
                'start_time' => floatval($seg['start']),
                'end_time' => max(floatval($seg['end']), floatval($seg['start']) + 0.2),
                'subtitle_text' => trim($seg['text']),
                'source_type' => 'auto_stub',
                'created_by' => $userId
            ]);
            $created[] = $this->db->fetchRow("SELECT * FROM project_subtitles WHERE id = ?", [$id]);
        }

        return $created;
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

    private function transcribeByOpenAI($filePath, $languageCode)
    {
        $endpoint = defined('OPENAI_STT_ENDPOINT') && OPENAI_STT_ENDPOINT
            ? OPENAI_STT_ENDPOINT
            : 'https://api.openai.com/v1/audio/transcriptions';
        $model = defined('OPENAI_STT_MODEL') && OPENAI_STT_MODEL
            ? OPENAI_STT_MODEL
            : 'whisper-1';

        $ch = curl_init($endpoint);
        $cfile = new CURLFile($filePath);
        $payload = [
            'file' => $cfile,
            'model' => $model,
            'response_format' => 'verbose_json',
            'language' => $languageCode ?: 'ja'
        ];

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . OPENAI_API_KEY
            ],
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_TIMEOUT => 600
        ]);

        $response = curl_exec($ch);
        if ($response === false) {
            throw new Exception('OpenAI STT通信に失敗しました: ' . curl_error($ch));
        }
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $data = json_decode($response, true);
        if ($status >= 300) {
            $msg = $data['error']['message'] ?? 'OpenAI STTError';
            throw new Exception($msg);
        }

        if (!empty($data['segments']) && is_array($data['segments'])) {
            return array_map(function ($seg) {
                return [
                    'start' => $seg['start'] ?? 0,
                    'end' => $seg['end'] ?? ($seg['start'] ?? 0) + 2,
                    'text' => $seg['text'] ?? ''
                ];
            }, $data['segments']);
        }

        if (!empty($data['text'])) {
            return [[
                'start' => 0,
                'end' => 10,
                'text' => $data['text']
            ]];
        }

        return [];
    }

    private function transcribeByCli($filePath, $languageCode)
    {
        $tmpDir = sys_get_temp_dir() . '/video_manual_stt_' . uniqid();
        mkdir($tmpDir, 0755, true);
        $cmd = WHISPER_CLI_COMMAND . ' ' . escapeshellarg($filePath) . ' --language ' . escapeshellarg($languageCode ?: 'ja') . ' --output_format json --output_dir ' . escapeshellarg($tmpDir);
        exec($cmd, $out, $code);
        if ($code !== 0) {
            throw new Exception('CLI STT実行に失敗しました。');
        }

        $jsonFiles = glob($tmpDir . '/*.json');
        if (empty($jsonFiles)) {
            return [];
        }
        $data = json_decode(file_get_contents($jsonFiles[0]), true);
        if (empty($data['segments'])) {
            return [];
        }
        return array_map(function ($seg) {
            return [
                'start' => $seg['start'] ?? 0,
                'end' => $seg['end'] ?? ($seg['start'] ?? 0) + 2,
                'text' => $seg['text'] ?? ''
            ];
        }, $data['segments']);
    }

    private function transcribeByFasterWhisper($filePath, $languageCode)
    {
        $tmpDir = sys_get_temp_dir() . '/video_manual_faster_whisper_' . uniqid('', true);
        if (!@mkdir($tmpDir, 0755, true) && !is_dir($tmpDir)) {
            throw new Exception('ローカルSTT用の一時ディレクトリを作成できませんでした。');
        }

        $outputPath = $tmpDir . '/segments.json';
        $model = defined('LOCAL_STT_MODEL') ? trim(strval(LOCAL_STT_MODEL)) : 'small';
        $computeType = defined('LOCAL_STT_COMPUTE_TYPE') ? trim(strval(LOCAL_STT_COMPUTE_TYPE)) : 'int8';
        $normalizedLanguage = $this->normalizeLanguageCode($languageCode ?: 'ja');
        $command = trim(strval(FASTER_WHISPER_COMMAND))
            . ' --file ' . escapeshellarg($filePath)
            . ' --output ' . escapeshellarg($outputPath)
            . ' --language ' . escapeshellarg($normalizedLanguage)
            . ' --model ' . escapeshellarg($model)
            . ' --compute-type ' . escapeshellarg($computeType);

        exec($command . ' 2>&1', $outputLines, $exitCode);
        $stderr = trim(implode("\n", $outputLines));
        if ($exitCode !== 0) {
            $this->cleanupTmpDir($tmpDir);
            throw new Exception($stderr !== '' ? $stderr : 'Failed to run faster-whisper.');
        }

        $raw = is_file($outputPath) ? file_get_contents($outputPath) : '';
        $data = json_decode(strval($raw), true);
        $this->cleanupTmpDir($tmpDir);
        if (!is_array($data) || empty($data['segments']) || !is_array($data['segments'])) {
            return [];
        }

        return array_map(function ($seg) {
            return [
                'start' => $seg['start'] ?? 0,
                'end' => $seg['end'] ?? ($seg['start'] ?? 0) + 2,
                'text' => $seg['text'] ?? ''
            ];
        }, $data['segments']);
    }

    private function normalizeLanguageCode($languageCode)
    {
        $value = strtolower(trim(str_replace('_', '-', strval($languageCode))));
        if ($value === '') {
            return 'ja';
        }
        if (strpos($value, 'zh') === 0) {
            return 'zh';
        }
        return preg_replace('/-.+$/', '', $value) ?: 'ja';
    }

    private function cleanupTmpDir(string $tmpDir): void
    {
        @unlink($tmpDir . '/segments.json');
        @rmdir($tmpDir);
    }
}
