<?php

require_once __DIR__ . '/DomainVideoLexicon.php';

class VideoActionAnalysisService
{
    public function analyze(array $sceneAnalysis, string $videoType, array $context = []): array
    {
        $frames = is_array($sceneAnalysis['frame_samples'] ?? null) ? $sceneAnalysis['frame_samples'] : [];
        $visualEvents = is_array($sceneAnalysis['visual_events'] ?? null) ? $sceneAnalysis['visual_events'] : [];
        $projectTitle = trim(strval($context['project_title'] ?? ''));
        $ocrText = $this->collectText($context['ocr_segments'] ?? [], 'text');
        $speechText = $this->collectText($context['transcript_segments'] ?? [], 'text');
        $subtitleText = $this->collectText($context['existing_subtitles'] ?? [], 'text');
        $domainTerms = is_array($context['domain_terms'] ?? null) ? $context['domain_terms'] : [];

        $category = DomainVideoLexicon::detectCategory($videoType, $projectTitle, [
            implode(' ', $domainTerms),
            $ocrText,
            $speechText,
            $subtitleText
        ]);

        $signals = $this->buildFrameSignals($frames);
        $events = array_merge(
            $this->buildBaseEvents($signals, $visualEvents, $videoType),
            $this->buildCategoryEvents($signals, $category, $projectTitle, $videoType, $speechText, $ocrText)
        );

        usort($events, static function (array $a, array $b): int {
            $timeCompare = floatval($a['time'] ?? 0) <=> floatval($b['time'] ?? 0);
            if ($timeCompare !== 0) {
                return $timeCompare;
            }
            return floatval($b['score'] ?? 0) <=> floatval($a['score'] ?? 0);
        });

        $deduped = [];
        $lastTimeByType = [];
        foreach ($events as $event) {
            $type = strval($event['type'] ?? 'state_change');
            $time = floatval($event['time'] ?? 0);
            if (isset($lastTimeByType[$type]) && abs($time - $lastTimeByType[$type]) < 1.0) {
                continue;
            }
            $lastTimeByType[$type] = $time;
            $deduped[] = $event;
            if (count($deduped) >= 160) {
                break;
            }
        }

        return [
            'events' => $deduped,
            'dominant_action' => $this->resolveDominantAction($videoType, $category),
            'summary' => $this->buildSummary($signals, $deduped, $category, $projectTitle),
            'category' => strval($category['category'] ?? ''),
            'matched_terms' => array_values(array_unique(array_merge((array)($category['matched_terms'] ?? []), $domainTerms)))
        ];
    }

    private function collectText(array $rows, string $field): string
    {
        $parts = [];
        foreach ($rows as $row) {
            $value = trim(strval($row[$field] ?? ''));
            if ($value !== '') {
                $parts[] = $value;
            }
        }
        return trim(implode(' ', $parts));
    }

    private function buildFrameSignals(array $frames): array
    {
        $signals = [];
        foreach ($frames as $frame) {
            $path = strval($frame['frame_path'] ?? '');
            $profile = $this->analyzeFrameProfile($path);
            $signals[] = [
                'time' => round(floatval($frame['time'] ?? 0), 2),
                'delta' => round(floatval($frame['delta'] ?? 0), 4),
                'brightness' => round(floatval($frame['brightness'] ?? 0), 4),
                'edge_density' => round(floatval($frame['edge_density'] ?? 0), 4),
                'ui_block_score' => round(floatval($frame['ui_block_score'] ?? 0), 4),
                'text_region_score' => round(floatval($frame['text_region_score'] ?? 0), 4),
                'blue_ratio' => round(floatval($profile['blue_ratio'] ?? 0), 4),
                'skin_ratio' => round(floatval($profile['skin_ratio'] ?? 0), 4),
                'bright_ratio' => round(floatval($profile['bright_ratio'] ?? 0), 4),
                'red_ratio' => round(floatval($profile['red_ratio'] ?? 0), 4),
                'green_ratio' => round(floatval($profile['green_ratio'] ?? 0), 4),
                'yellow_ratio' => round(floatval($profile['yellow_ratio'] ?? 0), 4),
                'blue_center_x' => round(floatval($profile['blue_center_x'] ?? 0.5), 4),
                'hand_center_x' => round(floatval($profile['hand_center_x'] ?? 0.5), 4),
                'read_ok' => !empty($profile['read_ok'])
            ];
        }
        return $signals;
    }

    private function analyzeFrameProfile(string $path): array
    {
        if ($path === '' || !is_file($path)) {
            return ['read_ok' => false];
        }

        $image = null;
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (($extension === 'jpg' || $extension === 'jpeg') && function_exists('imagecreatefromjpeg')) {
            $image = @imagecreatefromjpeg($path);
        } elseif ($extension === 'png' && function_exists('imagecreatefrompng')) {
            $image = @imagecreatefrompng($path);
        }
        if (!$image) {
            return ['read_ok' => false];
        }

        $width = imagesx($image);
        $height = imagesy($image);
        if ($width <= 0 || $height <= 0) {
            imagedestroy($image);
            return ['read_ok' => false];
        }

        $stepX = max(4, intval(floor($width / 96)));
        $stepY = max(4, intval(floor($height / 72)));

        $sampleCount = 0;
        $blueCount = 0;
        $skinCount = 0;
        $brightCount = 0;
        $redCount = 0;
        $greenCount = 0;
        $yellowCount = 0;
        $blueWeightedX = 0.0;
        $handWeightedX = 0.0;

        for ($y = 0; $y < $height; $y += $stepY) {
            for ($x = 0; $x < $width; $x += $stepX) {
                $rgb = imagecolorat($image, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $sampleCount += 1;

                $isBlue = $b > 70 && $b > ($r * 1.12) && $b > ($g * 1.04);
                $isSkin = $r > 95 && $g > 45 && $b > 20 && $r > ($b * 1.15) && ($r - $g) > 8;
                $isBright = $r > 182 || $g > 182 || $b > 182;
                $isRed = $r > 162 && $g < 120 && $b < 120;
                $isGreen = $g > 150 && $r < 180 && $b < 160;
                $isYellow = $r > 160 && $g > 145 && $b < 135;

                if ($isBlue) {
                    $blueCount += 1;
                    $blueWeightedX += $x / max(1.0, $width);
                }
                if ($isSkin) {
                    $skinCount += 1;
                    $handWeightedX += $x / max(1.0, $width);
                }
                if ($isBright) {
                    $brightCount += 1;
                }
                if ($isRed) {
                    $redCount += 1;
                }
                if ($isGreen) {
                    $greenCount += 1;
                }
                if ($isYellow) {
                    $yellowCount += 1;
                }
            }
        }

        imagedestroy($image);

        return [
            'read_ok' => true,
            'blue_ratio' => $sampleCount > 0 ? $blueCount / $sampleCount : 0.0,
            'skin_ratio' => $sampleCount > 0 ? $skinCount / $sampleCount : 0.0,
            'bright_ratio' => $sampleCount > 0 ? $brightCount / $sampleCount : 0.0,
            'red_ratio' => $sampleCount > 0 ? $redCount / $sampleCount : 0.0,
            'green_ratio' => $sampleCount > 0 ? $greenCount / $sampleCount : 0.0,
            'yellow_ratio' => $sampleCount > 0 ? $yellowCount / $sampleCount : 0.0,
            'blue_center_x' => $blueCount > 0 ? $blueWeightedX / $blueCount : 0.5,
            'hand_center_x' => $skinCount > 0 ? $handWeightedX / $skinCount : 0.5
        ];
    }

    private function buildBaseEvents(array $signals, array $visualEvents, string $videoType): array
    {
        $events = [];
        $previous = null;
        foreach ($signals as $signal) {
            $time = floatval($signal['time'] ?? 0);
            $delta = floatval($signal['delta'] ?? 0);
            $skinRatio = floatval($signal['skin_ratio'] ?? 0);
            $blueRatio = floatval($signal['blue_ratio'] ?? 0);
            $brightRatio = floatval($signal['bright_ratio'] ?? 0);

            if ($delta >= 0.28) {
                $events[] = [
                    'time' => $time,
                    'type' => $videoType === 'machine_operation' ? 'machine_cycle_change' : 'major_operation',
                    'score' => round(min(0.95, 0.52 + ($delta * 0.8)), 3),
                    'hint' => 'largeきな工程変化',
                    'signal' => [
                        'delta' => round($delta, 3),
                        'skin_ratio' => round($skinRatio, 3),
                        'blue_ratio' => round($blueRatio, 3)
                    ]
                ];
            } elseif ($delta >= 0.17 && ($skinRatio >= 0.02 || $blueRatio >= 0.04)) {
                $events[] = [
                    'time' => $time,
                    'type' => 'hand_operation',
                    'score' => round(min(0.88, 0.42 + ($delta * 0.7) + ($skinRatio * 2.2)), 3),
                    'hint' => '手元の操作イベント',
                    'signal' => [
                        'delta' => round($delta, 3),
                        'skin_ratio' => round($skinRatio, 3),
                        'blue_ratio' => round($blueRatio, 3)
                    ]
                ];
            }

            if ($previous !== null) {
                $lampDelta = abs(floatval($signal['red_ratio'] ?? 0) - floatval($previous['red_ratio'] ?? 0))
                    + abs(floatval($signal['green_ratio'] ?? 0) - floatval($previous['green_ratio'] ?? 0))
                    + abs(floatval($signal['yellow_ratio'] ?? 0) - floatval($previous['yellow_ratio'] ?? 0));
                if ($lampDelta >= 0.018 || (abs($brightRatio - floatval($previous['bright_ratio'] ?? 0)) >= 0.03 && $videoType === 'machine_operation')) {
                    $events[] = [
                        'time' => $time,
                        'type' => 'indicator_change',
                        'score' => round(min(0.9, 0.48 + ($lampDelta * 6.0)), 3),
                        'hint' => 'ランプ・displayの変化',
                        'signal' => [
                            'lamp_delta' => round($lampDelta, 3),
                            'bright_ratio' => round($brightRatio, 3)
                        ]
                    ];
                }

                $blueShift = abs(floatval($signal['blue_center_x'] ?? 0.5) - floatval($previous['blue_center_x'] ?? 0.5));
                if ($blueShift >= 0.10 && max($blueRatio, floatval($previous['blue_ratio'] ?? 0.0)) >= 0.05) {
                    $events[] = [
                        'time' => $time,
                        'type' => 'stack_transport',
                        'score' => round(min(0.92, 0.50 + ($blueShift * 1.6) + ($delta * 0.3)), 3),
                        'hint' => '積載物の移動',
                        'signal' => [
                            'blue_shift' => round($blueShift, 3),
                            'blue_ratio' => round($blueRatio, 3)
                        ]
                    ];
                }
            }

            $previous = $signal;
        }

        foreach ($visualEvents as $event) {
            $events[] = [
                'time' => round(floatval($event['time'] ?? 0), 2),
                'type' => strval($event['type'] ?? 'state_change'),
                'score' => round(floatval($event['score'] ?? 0.4), 3),
                'hint' => 'シーン差分',
                'signal' => [
                    'ui_block_score' => round(floatval($event['ui_block_score'] ?? 0), 3),
                    'text_region_score' => round(floatval($event['text_region_score'] ?? 0), 3)
                ]
            ];
        }

        return $events;
    }

    private function buildCategoryEvents(
        array $signals,
        array $category,
        string $projectTitle,
        string $videoType,
        string $speechText,
        string $ocrText
    ): array {
        $categoryName = strval($category['category'] ?? '');
        if ($categoryName === '') {
            return [];
        }

        $duration = $this->detectDuration($signals);
        $times = $this->buildStageTimes($signals, 4);
        $events = [];

        switch ($categoryName) {
            case 'machine_line_doffing':
                $label = mb_strpos($projectTitle, '下段', 0, 'UTF-8') !== false ? '下段' : '上段';
                $events[] = $this->makeCategoryEvent($times[0] ?? 0.8, 'machine_position_check', '機台の' . $label . '回収位置をconfirmationする', 0.78, $category, ['project_title' => $projectTitle]);
                $events[] = $this->makeCategoryEvent($times[1] ?? min($duration * 0.35, 4.0), 'bobbin_remove', '玉を回収ケースへ取り外す', 0.84, $category, ['speech' => $speechText]);
                $events[] = $this->makeCategoryEvent($times[2] ?? min($duration * 0.62, 8.0), 'carrier_align', '回収ケースを搬送位置へ整える', 0.80, $category, ['ocr' => $ocrText]);
                $events[] = $this->makeCategoryEvent($times[3] ?? min($duration * 0.88, 12.0), 'line_finish_check', '取り残しと機台Statusをconfirmationする', 0.76, $category, ['project_title' => $projectTitle]);
                break;
            case 'hegi_transport':
                $events[] = $this->makeCategoryEvent($times[0] ?? 0.8, 'hegi_prepare', 'ヘギを移動しやすい向きにそろえる', 0.76, $category, ['project_title' => $projectTitle]);
                $events[] = $this->makeCategoryEvent($times[1] ?? min($duration * 0.34, 4.0), 'hegi_load', 'ヘギを台車または搬送位置へ載せる', 0.82, $category, ['speech' => $speechText]);
                $events[] = $this->makeCategoryEvent($times[2] ?? min($duration * 0.62, 8.0), 'hegi_move', 'ヘギを次工程へ移動する', 0.84, $category, ['project_title' => $projectTitle]);
                $events[] = $this->makeCategoryEvent($times[3] ?? min($duration * 0.86, 12.0), 'hegi_check', '移動後の荷姿をconfirmationする', 0.78, $category, ['ocr' => $ocrText]);
                break;
            case 'yarn_knotting':
                $events[] = $this->makeCategoryEvent($times[0] ?? 0.5, 'thread_prepare', '元の糸と継ぎ足す糸を準備する', 0.79, $category, ['ocr' => $ocrText]);
                $events[] = $this->makeCategoryEvent($times[1] ?? min($duration * 0.30, 3.0), 'thread_overlap', '元の糸と継ぎ足す糸を重ねる', 0.84, $category, ['ocr' => $ocrText]);
                $events[] = $this->makeCategoryEvent($times[2] ?? min($duration * 0.58, 5.0), 'thread_tie', 'はた結びで糸を結ぶ', 0.88, $category, ['speech' => $speechText, 'ocr' => $ocrText]);
                $events[] = $this->makeCategoryEvent($times[3] ?? min($duration * 0.84, 7.0), 'thread_check', '結び目と糸の通りをconfirmationする', 0.83, $category, ['project_title' => $projectTitle]);
                break;
            case 'yarn_supply_exchange':
                $events[] = $this->makeCategoryEvent($times[0] ?? 0.8, 'supply_prepare', '交換する糸やボビンを準備する', 0.77, $category, ['project_title' => $projectTitle]);
                $events[] = $this->makeCategoryEvent($times[1] ?? min($duration * 0.34, 4.0), 'thread_route', '糸を通して供給位置へセットする', 0.84, $category, ['speech' => $speechText]);
                $events[] = $this->makeCategoryEvent($times[2] ?? min($duration * 0.62, 8.0), 'tension_adjust', '張力や通りを調整する', 0.82, $category, ['ocr' => $ocrText]);
                $events[] = $this->makeCategoryEvent($times[3] ?? min($duration * 0.86, 12.0), 'supply_check', '交換後の供給Statusをconfirmationする', 0.78, $category, ['project_title' => $projectTitle]);
                break;
            case 'machine_panel_operation':
                $events[] = $this->makeCategoryEvent($times[0] ?? 0.8, 'panel_precheck', '操作盤と設備Statusをconfirmationする', 0.77, $category, ['ocr' => $ocrText]);
                $events[] = $this->makeCategoryEvent($times[1] ?? min($duration * 0.34, 4.0), 'panel_setting', '設定値や切り替え条subjectを合わせる', 0.82, $category, ['speech' => $speechText]);
                $events[] = $this->makeCategoryEvent($times[2] ?? min($duration * 0.62, 8.0), 'panel_start_stop', '起動またはStop操作を行う', 0.85, $category, ['ocr' => $ocrText]);
                $events[] = $this->makeCategoryEvent($times[3] ?? min($duration * 0.86, 12.0), 'panel_indicator_check', 'ランプやdisplayをconfirmationする', 0.83, $category, ['ocr' => $ocrText]);
                break;
            case 'logistics_receiving':
                $events[] = $this->makeCategoryEvent($times[0] ?? 0.8, 'receive_prepare', '荷物と伝票を準備する', 0.76, $category, ['project_title' => $projectTitle]);
                $events[] = $this->makeCategoryEvent($times[1] ?? min($duration * 0.34, 4.0), 'receive_match', '数量と品番を照合する', 0.82, $category, ['speech' => $speechText]);
                $events[] = $this->makeCategoryEvent($times[2] ?? min($duration * 0.62, 8.0), 'label_check', 'labelや伝票displayをconfirmationする', 0.84, $category, ['ocr' => $ocrText]);
                $events[] = $this->makeCategoryEvent($times[3] ?? min($duration * 0.86, 12.0), 'finish_check', '梱包や保管Statusをconfirmationする', 0.78, $category, ['project_title' => $projectTitle]);
                break;
        }

        if ($videoType === 'machine_operation' && $categoryName !== 'machine_panel_operation') {
            $events[] = $this->makeCategoryEvent(min($duration * 0.55, 6.0), 'machine_indicator_check', '設備のdisplayやランプをconfirmationする', 0.72, $category, ['ocr' => $ocrText]);
        }

        return $events;
    }

    private function makeCategoryEvent(float $time, string $type, string $hint, float $score, array $category, array $extraEvidence = []): array
    {
        return [
            'time' => round(max(0.0, $time), 2),
            'type' => $type,
            'score' => round($score, 3),
            'hint' => $hint,
            'signal' => [
                'category' => strval($category['category'] ?? ''),
                'matched_terms' => array_values((array)($category['matched_terms'] ?? [])),
                'evidence' => $extraEvidence
            ]
        ];
    }

    private function buildStageTimes(array $signals, int $count): array
    {
        if (empty($signals)) {
            return [];
        }

        $scored = [];
        foreach ($signals as $signal) {
            $score = (floatval($signal['delta'] ?? 0) * 0.45)
                + (floatval($signal['skin_ratio'] ?? 0) * 4.0)
                + (floatval($signal['blue_ratio'] ?? 0) * 1.9)
                + (floatval($signal['bright_ratio'] ?? 0) * 1.2);
            $signal['activity_score'] = round($score, 4);
            $scored[] = $signal;
        }

        usort($scored, static function (array $a, array $b): int {
            $scoreCompare = floatval($b['activity_score'] ?? 0) <=> floatval($a['activity_score'] ?? 0);
            if ($scoreCompare !== 0) {
                return $scoreCompare;
            }
            return floatval($a['time'] ?? 0) <=> floatval($b['time'] ?? 0);
        });

        $times = [];
        foreach ($scored as $signal) {
            $time = floatval($signal['time'] ?? 0);
            $tooClose = false;
            foreach ($times as $picked) {
                if (abs($time - $picked) < 1.6) {
                    $tooClose = true;
                    break;
                }
            }
            if ($tooClose) {
                continue;
            }
            $times[] = $time;
            if (count($times) >= $count) {
                break;
            }
        }

        sort($times);
        return $times;
    }

    private function detectDuration(array $signals): float
    {
        if (empty($signals)) {
            return 10.0;
        }
        $last = end($signals);
        return max(6.0, floatval($last['time'] ?? 0) + 0.8);
    }

    private function resolveDominantAction(string $videoType, array $category): string
    {
        $categoryName = strval($category['category'] ?? '');
        if ($categoryName !== '') {
            return $categoryName;
        }
        if ($videoType === 'machine_operation') {
            return 'machine_sequence';
        }
        if ($videoType === 'field_work') {
            return 'field_sequence';
        }
        return 'state_change';
    }

    private function buildSummary(array $signals, array $events, array $category, string $projectTitle): array
    {
        $avg = function (string $key) use ($signals): float {
            if (empty($signals)) {
                return 0.0;
            }
            $sum = 0.0;
            foreach ($signals as $signal) {
                $sum += floatval($signal[$key] ?? 0);
            }
            return $sum / max(1, count($signals));
        };

        return [
            'project_title' => $projectTitle,
            'category' => strval($category['category'] ?? ''),
            'matched_terms' => array_values((array)($category['matched_terms'] ?? [])),
            'duration_hint' => round($this->detectDuration($signals), 2),
            'avg_motion' => round($avg('delta'), 4),
            'avg_skin_ratio' => round($avg('skin_ratio'), 4),
            'avg_blue_ratio' => round($avg('blue_ratio'), 4),
            'avg_bright_ratio' => round($avg('bright_ratio'), 4),
            'event_types' => array_values(array_unique(array_map(static function (array $event): string {
                return strval($event['type'] ?? 'state_change');
            }, $events)))
        ];
    }
}
