<?php

class VideoOcrService
{
    private static $tesseractBinary = null;
    private static $pythonBinary = null;
    private static $ocrHelperScript = null;

    public function analyze(array $frameSamples, string $languageCode = 'ja', array $options = []): array
    {
        $videoType = strval($options['video_type'] ?? 'desktop_operation');
        $projectTitle = trim(strval($options['project_title'] ?? ''));

        $result = [
            'available' => false,
            'engine' => 'none',
            'binary' => null,
            'python' => null,
            'segments' => [],
            'stable_terms' => [],
            'density' => 0.0,
            'quality' => [
                'average_confidence' => 0.0,
                'average_japanese_ratio' => 0.0,
                'average_dictionary_ratio' => 0.0,
                'average_noise_ratio' => 0.0
            ],
            'errors' => []
        ];

        $tesseract = $this->resolveTesseractBinary();
        $python = $this->resolvePythonBinary();
        $helper = $this->resolveOcrHelperScript();
        $result['binary'] = $tesseract;
        $result['python'] = $python;

        if (!$tesseract) {
            $result['errors'][] = [
                'stage' => 'ocr.binary',
                'message' => 'Tesseract was not found, so OCR was skipped.'
            ];
            return $result;
        }

        if (!$python || !$helper || !is_file($helper)) {
            $result['errors'][] = [
                'stage' => 'ocr.helper',
                'message' => 'The OCR preprocessing helper could not be started.'
            ];
            return $result;
        }

        $candidates = $this->pickCandidateFrames($frameSamples, $videoType);
        if (empty($candidates)) {
            $result['errors'][] = [
                'stage' => 'ocr.frames',
                'message' => 'No frames are available for OCR.'
            ];
            return $result;
        }

        $ocrLang = $this->resolveTesseractLanguage($languageCode);
        $helperResult = $this->runHelper($python, $helper, $candidates, $ocrLang, $videoType, $projectTitle, $tesseract);
        if (!$helperResult['ok']) {
            $result['errors'][] = [
                'stage' => 'ocr.process',
                'message' => strval($helperResult['error'] ?? 'OCR execution failed.')
            ];
            return $result;
        }

        $payload = is_array($helperResult['payload'] ?? null) ? $helperResult['payload'] : [];
        $result['engine'] = strval($payload['engine'] ?? 'tesseract');
        foreach ((array)($payload['errors'] ?? []) as $error) {
            $result['errors'][] = [
                'stage' => 'ocr.engine',
                'message' => strval($error)
            ];
        }

        $segments = [];
        $quality = [
            'confidence' => [],
            'jp_ratio' => [],
            'dictionary_ratio' => [],
            'noise_ratio' => []
        ];

        $frameLookup = [];
        foreach ($candidates as $frame) {
            $frameLookup[strval($frame['frame_path'] ?? '')] = $frame;
        }

        foreach ((array)($payload['frames'] ?? []) as $frameResult) {
            if (!is_array($frameResult) || empty($frameResult['read_ok'])) {
                continue;
            }
            $path = strval($frameResult['path'] ?? '');
            $frame = $frameLookup[$path] ?? null;
            if (!is_array($frame)) {
                continue;
            }

            $text = trim(strval($frameResult['text'] ?? ''));
            $confidence = round(floatval($frameResult['quality']['score'] ?? 0.0), 4);
            if ($text === '' || $confidence < 0.20) {
                continue;
            }

            $segments[] = [
                'time' => round(floatval($frame['time'] ?? 0), 2),
                'text' => $text,
                'confidence' => $confidence,
                'terms' => array_values(array_filter((array)($frameResult['terms'] ?? []), static function ($term): bool {
                    return trim(strval($term)) !== '';
                })),
                'regions' => array_values((array)($frameResult['regions'] ?? [])),
                'screen_state_hint' => strval($frameResult['screen_state_hint'] ?? 'unknown'),
                'source' => 'ocr'
            ];

            $quality['confidence'][] = $confidence;
            $quality['jp_ratio'][] = floatval($frameResult['quality']['jp_ratio'] ?? 0.0);
            $quality['dictionary_ratio'][] = floatval($frameResult['quality']['dictionary_ratio'] ?? 0.0);
            $quality['noise_ratio'][] = floatval($frameResult['quality']['noise_ratio'] ?? 1.0);
        }

        usort($segments, static function (array $a, array $b): int {
            return floatval($a['time'] ?? 0) <=> floatval($b['time'] ?? 0);
        });

        $segments = $this->dedupeSegments($segments);
        $result['available'] = !empty($segments);
        $result['segments'] = $segments;
        $result['stable_terms'] = array_values((array)($payload['stable_terms'] ?? $this->buildStableTerms($segments, $projectTitle)));
        $result['density'] = !empty($frameSamples) ? round(count($segments) / max(1, count($frameSamples)), 4) : 0.0;
        $result['quality'] = [
            'average_confidence' => round($this->average($quality['confidence']), 4),
            'average_japanese_ratio' => round($this->average($quality['jp_ratio']), 4),
            'average_dictionary_ratio' => round($this->average($quality['dictionary_ratio']), 4),
            'average_noise_ratio' => round($this->average($quality['noise_ratio']), 4)
        ];

        return $result;
    }

    private function pickCandidateFrames(array $frameSamples, string $videoType): array
    {
        if (empty($frameSamples)) {
            return [];
        }

        $targetCount = $videoType === 'desktop_operation' ? 10 : 8;
        $bucketCount = $videoType === 'desktop_operation' ? 10 : 8;

        $samples = [];
        foreach ($frameSamples as $sample) {
            $weight = floatval($sample['ocr_weight'] ?? 0.0);
            $ui = floatval($sample['ui_block_score'] ?? 0.0);
            $text = floatval($sample['text_region_score'] ?? 0.0);
            $delta = floatval($sample['delta'] ?? 0.0);
            $score = ($weight * 0.50) + ($ui * 0.20) + ($text * 0.20) + ((1.0 - min(1.0, $delta * 1.2)) * 0.10);
            $sample['ocr_candidate_score'] = round($score, 4);
            $samples[] = $sample;
        }

        usort($samples, static function (array $a, array $b): int {
            return floatval($a['time'] ?? 0) <=> floatval($b['time'] ?? 0);
        });

        $duration = max(1.0, floatval(end($samples)['time'] ?? 1.0));
        $bucketWidth = max(0.7, $duration / max(1, $bucketCount));
        $bucketed = [];
        foreach ($samples as $sample) {
            $bucket = intval(floor(floatval($sample['time'] ?? 0) / $bucketWidth));
            if (!isset($bucketed[$bucket]) || floatval($sample['ocr_candidate_score']) > floatval($bucketed[$bucket]['ocr_candidate_score'])) {
                $bucketed[$bucket] = $sample;
            }
        }

        $selected = array_values($bucketed);
        usort($selected, static function (array $a, array $b): int {
            return floatval($b['ocr_candidate_score'] ?? 0) <=> floatval($a['ocr_candidate_score'] ?? 0);
        });
        $selected = array_slice($selected, 0, $targetCount);
        usort($selected, static function (array $a, array $b): int {
            return floatval($a['time'] ?? 0) <=> floatval($b['time'] ?? 0);
        });
        return $selected;
    }

    private function runHelper(
        string $python,
        string $helper,
        array $frames,
        string $ocrLang,
        string $videoType,
        string $projectTitle,
        string $tesseract
    ): array {
        $command = escapeshellarg($python)
            . ' ' . escapeshellarg($helper)
            . ' --engine auto'
            . ' --lang ' . escapeshellarg($ocrLang)
            . ' --video-type ' . escapeshellarg($videoType)
            . ' --project-title ' . escapeshellarg($projectTitle)
            . ' --tesseract-bin ' . escapeshellarg($tesseract);

        foreach ($frames as $frame) {
            $path = strval($frame['frame_path'] ?? '');
            if ($path === '' || !is_file($path)) {
                continue;
            }
            $command .= ' ' . escapeshellarg($path);
        }
        $command .= ' 2>/dev/null';

        $output = @shell_exec($command);
        $payload = json_decode(strval($output), true);
        if (!is_array($payload)) {
            return [
                'ok' => false,
                'error' => 'The OCR helper output could not be parsed.'
            ];
        }
        if (!empty($payload['error'])) {
            return [
                'ok' => false,
                'error' => strval($payload['error'])
            ];
        }
        return [
            'ok' => true,
            'payload' => $payload
        ];
    }

    private function dedupeSegments(array $segments): array
    {
        $deduped = [];
        $seen = [];
        foreach ($segments as $segment) {
            $key = preg_replace('/[\s\p{P}\p{S}]+/u', '', mb_strtolower(strval($segment['text'] ?? ''), 'UTF-8'));
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $deduped[] = $segment;
        }
        return $deduped;
    }

    private function buildStableTerms(array $segments, string $projectTitle): array
    {
        $scores = [];
        foreach ($this->extractTerms($projectTitle) as $term) {
            $scores[$term] = ($scores[$term] ?? 0) + 2;
        }
        foreach ($segments as $segment) {
            foreach ((array)($segment['terms'] ?? []) as $term) {
                $term = trim(strval($term));
                if ($term === '') {
                    continue;
                }
                $scores[$term] = ($scores[$term] ?? 0) + 1;
            }
        }
        arsort($scores);
        return array_slice(array_keys($scores), 0, 12);
    }

    private function extractTerms(string $text): array
    {
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', $text) ?: [];
        $terms = [];
        foreach ($tokens as $token) {
            $token = trim(strval($token));
            if ($token === '' || mb_strlen($token, 'UTF-8') < 2) {
                continue;
            }
            $terms[] = $token;
        }
        return array_values(array_unique($terms));
    }

    private function average(array $values): float
    {
        if (empty($values)) {
            return 0.0;
        }
        return array_sum($values) / max(1, count($values));
    }

    private function resolveTesseractLanguage(string $languageCode): string
    {
        $code = strtolower(trim(str_replace('_', '-', $languageCode)));
        if ($code === 'ja' || strpos($code, 'ja-') === 0) {
            return 'jpn+eng';
        }
        if (strpos($code, 'zh') === 0) {
            return 'chi_sim+eng';
        }
        return 'eng';
    }

    private function resolveTesseractBinary(): ?string
    {
        if (self::$tesseractBinary !== null) {
            return self::$tesseractBinary !== '' ? self::$tesseractBinary : null;
        }

        $candidates = ['/opt/homebrew/bin/tesseract', '/usr/local/bin/tesseract', '/usr/bin/tesseract'];
        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                self::$tesseractBinary = $candidate;
                return self::$tesseractBinary;
            }
        }

        $resolved = trim(strval(@shell_exec('command -v tesseract 2>/dev/null')));
        self::$tesseractBinary = $resolved;
        return self::$tesseractBinary !== '' ? self::$tesseractBinary : null;
    }

    private function resolvePythonBinary(): ?string
    {
        if (self::$pythonBinary !== null) {
            return self::$pythonBinary !== '' ? self::$pythonBinary : null;
        }

        $candidates = [];
        if (defined('AI_PYTHON_BIN') && trim(strval(AI_PYTHON_BIN)) !== '') {
            $candidates[] = trim(strval(AI_PYTHON_BIN));
        }
        $candidates[] = dirname(__DIR__) . '/.venv-ocr/bin/python3';
        $candidates[] = dirname(__DIR__) . '/.venv-ocr/bin/python';
        $candidates[] = '/usr/bin/python3';
        $candidates[] = '/usr/local/bin/python3';

        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_file($candidate) && is_executable($candidate)) {
                self::$pythonBinary = $candidate;
                return self::$pythonBinary;
            }
        }

        $resolved = trim(strval(@shell_exec('command -v python3 2>/dev/null')));
        self::$pythonBinary = $resolved;
        return self::$pythonBinary !== '' ? self::$pythonBinary : null;
    }

    private function resolveOcrHelperScript(): ?string
    {
        if (self::$ocrHelperScript !== null) {
            return self::$ocrHelperScript !== '' ? self::$ocrHelperScript : null;
        }
        $preferred = dirname(__DIR__) . '/scripts/video_ocr_regions_pil.py';
        if (is_file($preferred)) {
            self::$ocrHelperScript = $preferred;
            return self::$ocrHelperScript;
        }
        $path = dirname(__DIR__) . '/scripts/video_ocr_regions.py';
        self::$ocrHelperScript = is_file($path) ? $path : '';
        return self::$ocrHelperScript !== '' ? self::$ocrHelperScript : null;
    }
}
