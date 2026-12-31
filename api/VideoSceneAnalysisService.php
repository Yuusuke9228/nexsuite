<?php

class VideoSceneAnalysisService
{
    private static $ffmpegBinary = null;
    private static $ffprobeBinary = null;
    private static $nativeAnalyzerBinary = null;

    public function analyze(string $localVideoPath, int $maxFrames = 18): array
    {
        $ffmpeg = $this->resolveFfmpegBinary();
        $ffprobe = $this->resolveFfprobeBinary($ffmpeg);

        $result = [
            'available' => false,
            'ffmpeg' => $ffmpeg,
            'ffprobe' => $ffprobe,
            'duration' => 0.0,
            'scene_hints' => [],
            'frame_samples' => [],
            'visual_events' => [],
            'motion_score' => 0.0,
            'metrics_engine' => 'native_unavailable',
            'ui_density' => 0.0,
            'text_density' => 0.0,
            'errors' => []
        ];

        if (!$ffmpeg) {
            $result['errors'][] = ['stage' => 'visual.ffmpeg', 'message' => 'ffmpeg was not found.'];
            return $result;
        }

        if (!$ffprobe) {
            $result['errors'][] = ['stage' => 'visual.ffprobe', 'message' => 'ffprobe was not found.'];
            return $result;
        }

        $duration = $this->probeDuration($ffprobe, $localVideoPath);
        if ($duration <= 0) {
            $result['errors'][] = ['stage' => 'visual.probe', 'message' => 'The video duration could not be determined.'];
            return $result;
        }

        $sceneHints = $this->detectSceneHints($ffmpeg, $localVideoPath);

        $coarseScan = $this->extractFramesByFps($ffmpeg, $localVideoPath, 2.0, 'coarse');
        $coarseMetrics = $this->attachFrameMetricsWithFallback($coarseScan);
        if (!empty($coarseMetrics['error'])) {
            $result['errors'][] = $coarseMetrics['error'];
        }
        $coarseSamples = $coarseMetrics['samples'];

        $focusWindows = $this->buildFocusWindows($coarseSamples, $sceneHints, $duration);
        $fineScan = $this->extractFocusedFrames($ffmpeg, $localVideoPath, $focusWindows, 10.0);
        $mergedSamples = $this->mergeFrameSamples($coarseScan, $fineScan);
        $mergedMetrics = $this->attachFrameMetricsWithFallback($mergedSamples);
        if (!empty($mergedMetrics['error'])) {
            $result['errors'][] = $mergedMetrics['error'];
        }
        $samplesWithMetrics = $this->finalizeFrameWeights($mergedMetrics['samples']);

        $representativeSamples = $this->selectRepresentativeSamples($samplesWithMetrics, $duration, $maxFrames);
        $visualEvents = $this->buildVisualEvents($samplesWithMetrics);
        $motionScore = $this->averageMetric($samplesWithMetrics, 'delta');
        $uiDensity = $this->averageMetric($samplesWithMetrics, 'ui_block_score');
        $textDensity = $this->averageMetric($samplesWithMetrics, 'text_region_score');

        $result['available'] = !empty($representativeSamples);
        $result['duration'] = round($duration, 3);
        $result['scene_hints'] = $this->collectSceneHints($samplesWithMetrics, $sceneHints);
        $result['frame_samples'] = $representativeSamples;
        $result['visual_events'] = $visualEvents;
        $result['motion_score'] = round($motionScore, 4);
        $result['metrics_engine'] = strval($mergedMetrics['engine'] ?? 'native_unavailable');
        $result['ui_density'] = round($uiDensity, 4);
        $result['text_density'] = round($textDensity, 4);

        return $result;
    }

    private function probeDuration(string $ffprobe, string $localVideoPath): float
    {
        $command = escapeshellarg($ffprobe)
            . ' -v error -show_entries format=duration'
            . ' -of default=noprint_wrappers=1:nokey=1 '
            . escapeshellarg($localVideoPath)
            . ' 2>/dev/null';
        $value = trim(strval(@shell_exec($command)));
        return max(0.0, floatval($value));
    }

    private function detectSceneHints(string $ffmpeg, string $localVideoPath, float $threshold = 0.24): array
    {
        $filter = "select='gt(scene,{$threshold})',showinfo";
        $command = escapeshellarg($ffmpeg)
            . ' -hide_banner -t 1800 -i ' . escapeshellarg($localVideoPath)
            . ' -filter:v ' . escapeshellarg($filter)
            . ' -an -f null - 2>&1';

        exec($command, $lines, $exitCode);
        if (!is_array($lines) || empty($lines)) {
            return [];
        }

        $times = [];
        foreach ($lines as $line) {
            if (preg_match('/pts_time:([0-9]+(?:\.[0-9]+)?)/', strval($line), $matches)) {
                $times[] = round(floatval($matches[1]), 2);
            }
        }

        sort($times);
        $deduped = [];
        $last = null;
        foreach ($times as $time) {
            if ($last === null || ($time - $last) >= 0.7) {
                $deduped[] = $time;
                $last = $time;
            }
            if (count($deduped) >= 240) {
                break;
            }
        }

        return $deduped;
    }

    private function extractFramesByFps(string $ffmpeg, string $localVideoPath, float $fps, string $label): array
    {
        $tmpDir = sys_get_temp_dir() . '/video_manual_visual_' . $label . '_' . uniqid('', true);
        @mkdir($tmpDir, 0755, true);

        $pattern = $tmpDir . '/frame_%05d.jpg';
        $filter = 'fps=' . number_format($fps, 3, '.', '') . ',scale=960:-1';
        $command = escapeshellarg($ffmpeg)
            . ' -hide_banner -loglevel error -i ' . escapeshellarg($localVideoPath)
            . ' -vf ' . escapeshellarg($filter)
            . ' -q:v 3 -y ' . escapeshellarg($pattern)
            . ' 2>/dev/null';

        exec($command, $lines, $exitCode);
        if ($exitCode !== 0) {
            return [];
        }

        $paths = glob($tmpDir . '/frame_*.jpg') ?: [];
        sort($paths, SORT_NATURAL);

        $samples = [];
        foreach ($paths as $index => $path) {
            $time = round($index / max(0.1, $fps), 3);
            $samples[] = [
                'time' => $time,
                'frame_path' => $path,
                'delta' => 0.0,
                'brightness' => 0.0,
                'edge_density' => 0.0,
                'text_region_score' => 0.0,
                'ui_block_score' => 0.0,
                'ocr_weight' => 0.0
            ];
        }

        return $samples;
    }

    private function extractFocusedFrames(string $ffmpeg, string $localVideoPath, array $windows, float $fps): array
    {
        if (empty($windows)) {
            return [];
        }

        $times = [];
        foreach ($windows as $window) {
            $start = max(0.0, floatval($window['start'] ?? 0.0));
            $end = max($start, floatval($window['end'] ?? $start));
            for ($time = $start; $time <= ($end + 0.001); $time += (1.0 / max(1.0, $fps))) {
                $times[] = round($time, 3);
            }
        }

        sort($times);
        $deduped = [];
        $last = null;
        foreach ($times as $time) {
            if ($last === null || abs($time - $last) >= 0.08) {
                $deduped[] = $time;
                $last = $time;
            }
            if (count($deduped) >= 240) {
                break;
            }
        }

        return $this->extractFrameSamplesAtTimes($ffmpeg, $localVideoPath, $deduped, 'focused');
    }

    private function extractFrameSamplesAtTimes(string $ffmpeg, string $localVideoPath, array $times, string $label): array
    {
        if (empty($times)) {
            return [];
        }

        $tmpDir = sys_get_temp_dir() . '/video_manual_visual_' . $label . '_' . uniqid('', true);
        @mkdir($tmpDir, 0755, true);

        $samples = [];
        foreach ($times as $index => $time) {
            $path = $tmpDir . '/frame_' . str_pad(strval($index), 5, '0', STR_PAD_LEFT) . '.jpg';
            $command = escapeshellarg($ffmpeg)
                . ' -hide_banner -loglevel error -ss ' . escapeshellarg(number_format(floatval($time), 3, '.', ''))
                . ' -i ' . escapeshellarg($localVideoPath)
                . ' -frames:v 1 -vf ' . escapeshellarg('scale=960:-1')
                . ' -q:v 3 -y ' . escapeshellarg($path)
                . ' 2>/dev/null';
            exec($command, $lines, $exitCode);
            if ($exitCode !== 0 || !is_file($path)) {
                continue;
            }

            $samples[] = [
                'time' => round(floatval($time), 3),
                'frame_path' => $path,
                'delta' => 0.0,
                'brightness' => 0.0,
                'edge_density' => 0.0,
                'text_region_score' => 0.0,
                'ui_block_score' => 0.0,
                'ocr_weight' => 0.0
            ];
        }

        return $samples;
    }

    private function buildFocusWindows(array $samples, array $sceneHints, float $duration): array
    {
        $windows = [];
        foreach ($samples as $sample) {
            $delta = floatval($sample['delta'] ?? 0.0);
            if ($delta < 0.16) {
                continue;
            }
            $time = floatval($sample['time'] ?? 0.0);
            $radius = $delta >= 0.30 ? 1.0 : 0.75;
            $windows[] = [
                'start' => max(0.0, $time - $radius),
                'end' => min($duration, $time + $radius)
            ];
        }

        foreach ($sceneHints as $hint) {
            $time = floatval($hint);
            $windows[] = [
                'start' => max(0.0, $time - 0.8),
                'end' => min($duration, $time + 0.8)
            ];
        }

        usort($windows, static function (array $a, array $b): int {
            return floatval($a['start'] ?? 0) <=> floatval($b['start'] ?? 0);
        });

        $merged = [];
        foreach ($windows as $window) {
            if (empty($merged)) {
                $merged[] = $window;
                continue;
            }
            $lastIndex = count($merged) - 1;
            if (floatval($window['start']) <= (floatval($merged[$lastIndex]['end']) + 0.4)) {
                $merged[$lastIndex]['end'] = max(floatval($merged[$lastIndex]['end']), floatval($window['end']));
                continue;
            }
            $merged[] = $window;
            if (count($merged) >= 24) {
                break;
            }
        }

        return $merged;
    }

    private function mergeFrameSamples(array ...$groups): array
    {
        $all = [];
        foreach ($groups as $group) {
            foreach ($group as $sample) {
                $path = strval($sample['frame_path'] ?? '');
                if ($path === '' || !is_file($path)) {
                    continue;
                }
                $all[] = $sample;
            }
        }

        usort($all, static function (array $a, array $b): int {
            return floatval($a['time'] ?? 0) <=> floatval($b['time'] ?? 0);
        });

        $deduped = [];
        $last = null;
        foreach ($all as $sample) {
            $time = floatval($sample['time'] ?? 0);
            if ($last === null || abs($time - $last) >= 0.06) {
                $deduped[] = $sample;
                $last = $time;
            }
        }

        return $deduped;
    }

    private function attachFrameMetricsWithFallback(array $samples): array
    {
        $native = $this->attachFrameMetricsNative($samples);
        if ($native !== null) {
            return [
                'samples' => $native,
                'engine' => 'native_cpp',
                'error' => null
            ];
        }

        return [
            'samples' => $this->attachFrameMetricsPhp($samples),
            'engine' => function_exists('imagecreatefromjpeg') ? 'php_gd_real' : 'none',
            'error' => [
                'stage' => 'visual.native',
                'message' => 'The OpenCV native analyzer was unavailable, so the pipeline fell back to the PHP image analyzer.'
            ]
        ];
    }

    private function attachFrameMetricsNative(array $samples): ?array
    {
        if (empty($samples)) {
            return [];
        }

        $binary = $this->resolveNativeAnalyzerBinary();
        if (!$binary) {
            return null;
        }

        $command = escapeshellarg($binary);
        foreach ($samples as $sample) {
            $path = strval($sample['frame_path'] ?? '');
            if ($path === '' || !is_file($path)) {
                return null;
            }
            $command .= ' ' . escapeshellarg($path);
        }
        $command .= ' 2>/dev/null';

        $lines = [];
        exec($command, $lines, $exitCode);
        if ($exitCode !== 0 || empty($lines)) {
            return null;
        }

        $parsed = [];
        foreach ($lines as $line) {
            $parts = preg_split('/\t/', trim(strval($line)));
            if (!is_array($parts) || count($parts) < 7) {
                continue;
            }
            $index = intval($parts[0]);
            $parsed[$index] = [
                'brightness' => round(max(0.0, min(1.0, floatval($parts[1]))), 4),
                'edge_density' => round(max(0.0, min(1.0, floatval($parts[2]))), 4),
                'delta' => round(max(0.0, min(1.0, floatval($parts[3]))), 4),
                'text_region_score' => round(max(0.0, min(1.0, floatval($parts[4]))), 4),
                'ui_block_score' => round(max(0.0, min(1.0, floatval($parts[5]))), 4),
                'read_ok' => intval($parts[6]) === 1
            ];
        }

        if (count($parsed) < count($samples)) {
            return null;
        }

        foreach ($samples as $index => $sample) {
            $metric = $parsed[$index] ?? null;
            if (!is_array($metric) || empty($metric['read_ok'])) {
                return null;
            }
            $samples[$index]['delta'] = floatval($metric['delta']);
            $samples[$index]['brightness'] = floatval($metric['brightness']);
            $samples[$index]['edge_density'] = floatval($metric['edge_density']);
            $samples[$index]['text_region_score'] = floatval($metric['text_region_score']);
            $samples[$index]['ui_block_score'] = floatval($metric['ui_block_score']);
        }

        return $samples;
    }

    private function attachFrameMetricsPhp(array $samples): array
    {
        if (empty($samples)) {
            return [];
        }

        $previous = null;
        foreach ($samples as $index => $sample) {
            $signature = $this->makeFrameSignature(strval($sample['frame_path'] ?? ''));
            if ($signature === null) {
                continue;
            }

            $delta = 0.0;
            if ($previous !== null) {
                $delta = $this->computeSignatureDelta($previous, $signature);
            }

            $samples[$index]['brightness'] = round(floatval($signature['brightness'] ?? 0.0), 4);
            $samples[$index]['edge_density'] = round(floatval($signature['edge_density'] ?? 0.0), 4);
            $samples[$index]['text_region_score'] = round(floatval($signature['text_region_score'] ?? 0.0), 4);
            $samples[$index]['ui_block_score'] = round(floatval($signature['ui_block_score'] ?? 0.0), 4);
            $samples[$index]['delta'] = round($delta, 4);
            $previous = $signature;
        }

        return $samples;
    }

    private function makeFrameSignature(string $path): ?array
    {
        if (!is_file($path) || !function_exists('imagecreatefromjpeg')) {
            return null;
        }

        $image = @imagecreatefromjpeg($path);
        if (!$image) {
            return null;
        }

        $width = 160;
        $height = 90;
        $canvas = imagecreatetruecolor($width, $height);
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
        imagedestroy($image);

        $vector = [];
        $brightnessTotal = 0.0;
        $edgeTotal = 0.0;
        $textLike = 0.0;
        $uiLike = 0.0;

        for ($y = 0; $y < $height; $y += 1) {
            for ($x = 0; $x < $width; $x += 1) {
                $rgb = imagecolorat($canvas, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $gray = (0.299 * $r) + (0.587 * $g) + (0.114 * $b);
                $brightnessTotal += $gray;
                $vector[] = $gray;

                if ($x > 0) {
                    $prevRgb = imagecolorat($canvas, $x - 1, $y);
                    $prevGray = (0.299 * (($prevRgb >> 16) & 0xFF))
                        + (0.587 * (($prevRgb >> 8) & 0xFF))
                        + (0.114 * ($prevRgb & 0xFF));
                    $edgeTotal += abs($gray - $prevGray);
                }

                if ($gray < 180 && $gray > 50) {
                    $textLike += 1.0;
                }
                if (($x % 20) === 0 || ($y % 14) === 0) {
                    $uiLike += 0.4;
                }
            }
        }
        imagedestroy($canvas);

        $count = max(1, count($vector));
        return [
            'vector' => $vector,
            'brightness' => $brightnessTotal / (255.0 * $count),
            'edge_density' => min(1.0, $edgeTotal / max(1.0, 255.0 * $count)),
            'text_region_score' => min(1.0, ($textLike / $count) * 1.4),
            'ui_block_score' => min(1.0, ($uiLike / $count) * 10.0)
        ];
    }

    private function computeSignatureDelta(array $a, array $b): float
    {
        $vecA = $a['vector'] ?? [];
        $vecB = $b['vector'] ?? [];
        if (!is_array($vecA) || !is_array($vecB) || empty($vecA) || empty($vecB)) {
            return 0.0;
        }

        $length = min(count($vecA), count($vecB));
        $sum = 0.0;
        $hotBlocks = 0;
        for ($i = 0; $i < $length; $i += 1) {
            $diff = abs(floatval($vecA[$i]) - floatval($vecB[$i])) / 255.0;
            $sum += $diff;
            if ($diff >= 0.12) {
                $hotBlocks += 1;
            }
        }

        $avg = $sum / max(1, $length);
        $activity = $hotBlocks / max(1, $length);
        $uiDelta = abs(floatval($a['ui_block_score'] ?? 0) - floatval($b['ui_block_score'] ?? 0));
        $textDelta = abs(floatval($a['text_region_score'] ?? 0) - floatval($b['text_region_score'] ?? 0));

        return min(1.0, ($avg * 0.55) + ($activity * 0.25) + ($uiDelta * 0.12) + ($textDelta * 0.08));
    }

    private function finalizeFrameWeights(array $samples): array
    {
        foreach ($samples as $index => $sample) {
            $delta = floatval($sample['delta'] ?? 0.0);
            $textScore = floatval($sample['text_region_score'] ?? 0.0);
            $uiScore = floatval($sample['ui_block_score'] ?? 0.0);
            $edge = floatval($sample['edge_density'] ?? 0.0);
            $stability = max(0.0, 1.0 - min(1.0, $delta * 1.25));

            $samples[$index]['ocr_weight'] = round(
                min(1.0, ($textScore * 0.45) + ($uiScore * 0.32) + ($stability * 0.18) + ($edge * 0.05)),
                4
            );
        }

        return $samples;
    }

    private function selectRepresentativeSamples(array $samples, float $duration, int $maxFrames): array
    {
        if (empty($samples)) {
            return [];
        }

        $targetCount = max($maxFrames, intval(min(72, max(28, ceil($duration * 0.55)))));
        $bucketWidth = max(0.75, $duration / max(1, $targetCount));
        $buckets = [];
        foreach ($samples as $sample) {
            $bucket = intval(floor(floatval($sample['time'] ?? 0) / $bucketWidth));
            $sample['selection_score'] = round(
                (floatval($sample['ocr_weight'] ?? 0.0) * 0.55)
                + (min(1.0, floatval($sample['delta'] ?? 0.0) * 1.3) * 0.20)
                + (floatval($sample['text_region_score'] ?? 0.0) * 0.15)
                + (floatval($sample['ui_block_score'] ?? 0.0) * 0.10),
                4
            );
            if (!isset($buckets[$bucket]) || floatval($sample['selection_score']) > floatval($buckets[$bucket]['selection_score'])) {
                $buckets[$bucket] = $sample;
            }
        }

        $picked = array_values($buckets);
        usort($picked, static function (array $a, array $b): int {
            return floatval($a['time'] ?? 0) <=> floatval($b['time'] ?? 0);
        });

        if (count($picked) <= $targetCount) {
            return $picked;
        }

        return array_slice($picked, 0, $targetCount);
    }

    private function buildVisualEvents(array $samples): array
    {
        $events = [];
        foreach ($samples as $sample) {
            $delta = floatval($sample['delta'] ?? 0.0);
            if ($delta < 0.16) {
                continue;
            }
            $events[] = [
                'time' => round(floatval($sample['time'] ?? 0), 2),
                'type' => $delta >= 0.28 ? 'ui_transition' : 'ui_change',
                'score' => round(min(1.0, $delta), 3),
                'ui_block_score' => round(floatval($sample['ui_block_score'] ?? 0), 3),
                'text_region_score' => round(floatval($sample['text_region_score'] ?? 0), 3)
            ];
        }

        return $events;
    }

    private function collectSceneHints(array $samples, array $ffmpegHints): array
    {
        $times = [];
        foreach ($ffmpegHints as $hint) {
            $times[] = round(floatval($hint), 2);
        }
        foreach ($samples as $sample) {
            if (floatval($sample['delta'] ?? 0.0) >= 0.18) {
                $times[] = round(floatval($sample['time'] ?? 0), 2);
            }
        }

        sort($times);
        $deduped = [];
        $last = null;
        foreach ($times as $time) {
            if ($last === null || abs($time - $last) >= 0.6) {
                $deduped[] = $time;
                $last = $time;
            }
            if (count($deduped) >= 240) {
                break;
            }
        }

        return $deduped;
    }

    private function averageMetric(array $samples, string $key): float
    {
        if (empty($samples)) {
            return 0.0;
        }
        $sum = 0.0;
        foreach ($samples as $sample) {
            $sum += floatval($sample[$key] ?? 0.0);
        }
        return min(1.0, $sum / max(1, count($samples)));
    }

    private function resolveNativeAnalyzerBinary(): ?string
    {
        if (self::$nativeAnalyzerBinary !== null) {
            return self::$nativeAnalyzerBinary !== '' ? self::$nativeAnalyzerBinary : null;
        }

        $candidates = [];
        if (defined('VIDEO_MOTION_ANALYZER_BINARY') && trim(strval(VIDEO_MOTION_ANALYZER_BINARY)) !== '') {
            $candidates[] = trim(strval(VIDEO_MOTION_ANALYZER_BINARY));
        }
        $candidates[] = dirname(__DIR__) . '/bin/video_motion_analyzer';
        $candidates[] = '/usr/local/bin/video_motion_analyzer';
        $candidates[] = '/usr/bin/video_motion_analyzer';

        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_file($candidate) && is_executable($candidate)) {
                self::$nativeAnalyzerBinary = $candidate;
                return self::$nativeAnalyzerBinary;
            }
        }

        $resolved = trim(strval(@shell_exec('command -v video_motion_analyzer 2>/dev/null')));
        self::$nativeAnalyzerBinary = $resolved;
        return self::$nativeAnalyzerBinary !== '' ? self::$nativeAnalyzerBinary : null;
    }

    private function resolveFfmpegBinary(): ?string
    {
        if (self::$ffmpegBinary !== null) {
            return self::$ffmpegBinary !== '' ? self::$ffmpegBinary : null;
        }

        $candidates = [];
        if (defined('FFMPEG_BINARY') && trim(strval(FFMPEG_BINARY)) !== '') {
            $candidates[] = trim(strval(FFMPEG_BINARY));
        }
        $candidates = array_merge($candidates, ['/opt/homebrew/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/usr/bin/ffmpeg']);

        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_file($candidate) && is_executable($candidate)) {
                self::$ffmpegBinary = $candidate;
                return self::$ffmpegBinary;
            }
        }

        $resolved = trim(strval(@shell_exec('command -v ffmpeg 2>/dev/null')));
        self::$ffmpegBinary = $resolved;
        return self::$ffmpegBinary !== '' ? self::$ffmpegBinary : null;
    }

    private function resolveFfprobeBinary(?string $ffmpegBinary): ?string
    {
        if (self::$ffprobeBinary !== null) {
            return self::$ffprobeBinary !== '' ? self::$ffprobeBinary : null;
        }

        $candidates = ['/opt/homebrew/bin/ffprobe', '/usr/local/bin/ffprobe', '/usr/bin/ffprobe'];
        if ($ffmpegBinary) {
            $candidates[] = dirname($ffmpegBinary) . '/ffprobe';
        }

        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_file($candidate) && is_executable($candidate)) {
                self::$ffprobeBinary = $candidate;
                return self::$ffprobeBinary;
            }
        }

        $resolved = trim(strval(@shell_exec('command -v ffprobe 2>/dev/null')));
        self::$ffprobeBinary = $resolved;
        return self::$ffprobeBinary !== '' ? self::$ffprobeBinary : null;
    }
}
