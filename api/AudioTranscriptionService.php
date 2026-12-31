<?php

require_once __DIR__ . '/SttService.php';
require_once __DIR__ . '/DomainVideoLexicon.php';

class AudioTranscriptionService
{
    private $db;
    private $boilerplatePatterns = [
        '/ご視聴ありがとうございました/u',
        '/ご覧いただきありがとうございました/u',
        '/以上です/u',
        '/よろしくお願いします/u',
        '/それでは失礼します/u',
        '/参考になれば幸いです/u'
    ];

    public function __construct($db)
    {
        $this->db = $db;
    }

    public function analyze(int $projectId, int $mediaId, string $languageCode, int $userId, string $localVideoPath, array $context = []): array
    {
        $languageCode = $this->normalizeLanguageCode($languageCode);
        $projectTitle = trim(strval($context['project_title'] ?? ''));
        $existingSubtitles = is_array($context['existing_subtitles'] ?? null) ? $context['existing_subtitles'] : [];
        $companyProfile = trim(strval($context['company_profile'] ?? ''));
        $contextTerms = $this->buildDomainContextTerms($projectTitle, $existingSubtitles, $companyProfile);
        $result = [
            'source' => 'none',
            'speech_available' => false,
            'silent_video' => false,
            'segments' => [],
            'filtered_segments' => [],
            'excluded_segments' => [],
            'domain_terms' => [],
            'company_profile' => $companyProfile,
            'errors' => [],
            'stage' => 'audio.init'
        ];

        $sttSegments = [];
        $sttError = null;
        if (defined('FASTER_WHISPER_COMMAND') && trim(strval(FASTER_WHISPER_COMMAND)) !== '') {
            try {
                $sttSegments = $this->transcribeByFasterWhisper($localVideoPath, $languageCode);
                if (!empty($sttSegments)) {
                    $result['source'] = 'stt';
                    $result['speech_available'] = true;
                }
            } catch (Exception $error) {
                $sttError = $error;
                $result['errors'][] = [
                    'stage' => 'audio.stt',
                    'message' => $error->getMessage()
                ];
                if (mb_strpos($error->getMessage(), '音声トラック', 0, 'UTF-8') !== false
                    || mb_strpos(strtolower($error->getMessage()), 'no audio', 0, 'UTF-8') !== false) {
                    $result['silent_video'] = true;
                }
            }
        } else {
            $result['errors'][] = [
                'stage' => 'audio.stt',
                'message' => 'STT was skipped because the faster-whisper command is not configured.'
            ];
        }

        $fallbackSubtitles = [];
        if (empty($sttSegments)) {
            $fallbackSubtitles = $this->fetchExistingSubtitles($projectId, $languageCode);
            if (empty($fallbackSubtitles)) {
                $fallbackSubtitles = $this->fetchExistingSubtitles($projectId, '');
            }
            if (!empty($fallbackSubtitles)) {
                $result['source'] = 'existing_subtitles';
            } elseif ($sttError !== null) {
                $result['errors'][] = [
                    'stage' => 'audio.fallback',
                    'message' => 'Audio information could not be used because no existing subtitles were found either.'
                ];
            }
        }

        $segments = !empty($sttSegments) ? $sttSegments : $fallbackSubtitles;
        $result['segments'] = $segments;

        foreach ($segments as $segment) {
            $text = trim(strval($segment['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $normalized = $this->normalizeText($text, $contextTerms);
            if ($normalized === '') {
                continue;
            }

            $entry = [
                'start' => round(max(0.0, floatval($segment['start'] ?? 0)), 3),
                'end' => round(max(0.2, floatval($segment['end'] ?? (($segment['start'] ?? 0) + 0.2))), 3),
                'text' => $normalized
            ];

            if ($this->isBoilerplate($normalized)) {
                $result['excluded_segments'][] = $entry;
                continue;
            }

            $result['filtered_segments'][] = $entry;
        }

        $domainTerms = [];
        foreach ($result['filtered_segments'] as $segment) {
            foreach (DomainVideoLexicon::extractMatchedTerms(strval($segment['text'] ?? '')) as $term) {
                $domainTerms[$term] = true;
            }
        }
        $result['domain_terms'] = array_keys($domainTerms);
        $result['stage'] = 'audio.complete';
        return $result;
    }

    private function fetchExistingSubtitles(int $projectId, string $languageCode): array
    {
        if ($languageCode !== '') {
            $rows = $this->db->fetchAll(
                "SELECT start_time AS start, end_time AS end, subtitle_text AS text
                 FROM project_subtitles
                 WHERE project_id = ? AND language_code = ?
                 ORDER BY start_time, id",
                [$projectId, $languageCode]
            );
        } else {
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

    private function transcribeByFasterWhisper(string $filePath, string $languageCode): array
    {
        $tmpDir = sys_get_temp_dir() . '/video_manual_multi_audio_' . uniqid('', true);
        if (!@mkdir($tmpDir, 0755, true) && !is_dir($tmpDir)) {
            throw new Exception('The temporary directory for audio analysis could not be created.');
        }

        $outputPath = $tmpDir . '/segments.json';
        $model = defined('LOCAL_STT_MODEL') ? trim(strval(LOCAL_STT_MODEL)) : 'small';
        $computeType = defined('LOCAL_STT_COMPUTE_TYPE') ? trim(strval(LOCAL_STT_COMPUTE_TYPE)) : 'int8';

        $command = trim(strval(FASTER_WHISPER_COMMAND))
            . ' --file ' . escapeshellarg($filePath)
            . ' --output ' . escapeshellarg($outputPath)
            . ' --language ' . escapeshellarg($languageCode)
            . ' --model ' . escapeshellarg($model)
            . ' --compute-type ' . escapeshellarg($computeType);

        exec($command . ' 2>&1', $outputLines, $exitCode);
        $stderr = trim(implode("\n", is_array($outputLines) ? $outputLines : []));

        if ($exitCode !== 0) {
            $this->cleanupTmp($tmpDir);
            throw new Exception($stderr !== '' ? $stderr : 'Failed to run faster-whisper.');
        }

        $raw = is_file($outputPath) ? file_get_contents($outputPath) : '';
        $data = json_decode(strval($raw), true);
        $this->cleanupTmp($tmpDir);

        if (!is_array($data) || !is_array($data['segments'] ?? null)) {
            return [];
        }

        $segments = [];
        foreach ($data['segments'] as $segment) {
            $text = trim(strval($segment['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $start = floatval($segment['start'] ?? 0);
            $end = floatval($segment['end'] ?? ($start + 1.2));
            if ($end <= $start) {
                $end = $start + 0.4;
            }
            $segments[] = [
                'start' => round(max(0.0, $start), 3),
                'end' => round(max(0.2, $end), 3),
                'text' => $text
            ];
        }

        return $segments;
    }

    private function cleanupTmp(string $tmpDir): void
    {
        @unlink($tmpDir . '/segments.json');
        @rmdir($tmpDir);
    }

    private function normalizeLanguageCode(string $value): string
    {
        $code = strtolower(trim(str_replace('_', '-', $value)));
        if ($code === '') {
            return 'ja';
        }
        if (strpos($code, 'zh') === 0) {
            return 'zh';
        }
        return preg_replace('/-.+$/', '', $code) ?: 'ja';
    }

    private function normalizeText(string $text, array $contextTerms = []): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $text));
        if ($value === '') {
            return '';
        }
        $value = preg_replace('/^(えーと|えっと|あのー?|そのー?|ええと|はい|では|それでは)\s*/u', '', $value);
        $value = preg_replace('/^[、。,.!！?？\s]+/u', '', strval($value));
        $value = DomainVideoLexicon::normalizeText($value, $contextTerms);
        return trim(strval($value));
    }

    private function buildDomainContextTerms(string $projectTitle, array $existingSubtitles, string $companyProfile = ''): array
    {
        $subtitleTexts = [];
        foreach ($existingSubtitles as $subtitle) {
            $subtitleTexts[] = strval($subtitle['text'] ?? $subtitle['subtitle_text'] ?? '');
        }
        return DomainVideoLexicon::buildContextTerms($projectTitle, $subtitleTexts, $companyProfile);
    }

    private function isBoilerplate(string $text): bool
    {
        foreach ($this->boilerplatePatterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }
        return false;
    }
}
