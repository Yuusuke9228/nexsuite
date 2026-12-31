<?php

require_once __DIR__ . '/DomainVideoLexicon.php';

class ProcedureSynthesisService
{
    private $boilerplatePatterns = [
        '/ご視聴ありがとうございました/u',
        '/ご覧いただきありがとうございました/u',
        '/以上です/u',
        '/よろしくお願いします/u',
        '/それでは失礼します/u',
        '/参考になれば幸いです/u'
    ];

    private $genericTitlePatterns = [
        '/^次に/u',
        '/^操作(する|します)?$/u',
        '/^作業(する|します)?$/u',
        '/^クリック(する|します)?$/u',
        '/^説明(する|します)?$/u',
        '/^手を動か(す|します)/u'
    ];

    private $desktopForbiddenWords = [
        '所定位置', '固定Status', '安全confirmation', '作業subject', '部材', '治具', '搬送', '外観confirmation', '取り付け', '設備起動', 'Stopconfirmation'
    ];

    private $desktopUiLexicon = [
        '画面', '一覧', '詳細', 'Edit', '入力', '選択', 'Save', '登録', 'update', '検索', 'Menu', 'タブ', 'フォーム', 'ボタン',
        'テーブル', 'modal', '記録', '受入', '郵便物', '荷物', '顧客', '伝票', '申請', '承認', '履歴', '勤怠', 'タイムカード', 'QR'
    ];

    private $abstractPhrasePatterns = [
        '/作業subject/u',
        '/所定位置/u',
        '/固定Status/u',
        '/安全confirmation/u',
        '/必要な処理/u',
        '/適切に処理/u',
        '/subject物/u',
        '/subject工程/u'
    ];

    public function synthesize(array $payload): array
    {
        $videoType = strval($payload['video_type'] ?? 'mixed');
        $analysisMode = strval($payload['analysis_mode'] ?? 'mixed');

        $transcript = is_array($payload['transcript_segments'] ?? null) ? $payload['transcript_segments'] : [];
        $filteredTranscript = is_array($payload['filtered_transcript_segments'] ?? null) ? $payload['filtered_transcript_segments'] : $transcript;
        $sceneAnalysis = is_array($payload['scene_analysis'] ?? null) ? $payload['scene_analysis'] : [];
        $actionEvents = is_array($payload['action_events'] ?? null) ? $payload['action_events'] : [];
        $ocrSegments = is_array($payload['ocr_segments'] ?? null) ? $payload['ocr_segments'] : [];
        $ocrStableTerms = is_array($payload['ocr_stable_terms'] ?? null) ? $payload['ocr_stable_terms'] : [];

        $projectTitle = trim(strval($payload['project_title'] ?? ''));
        $desktopContextTerms = $this->buildDesktopContextTerms($payload, $filteredTranscript, $ocrSegments, $projectTitle);
        $desktopContextTerms = array_values(array_unique(array_merge($desktopContextTerms, $ocrStableTerms)));

        if ($videoType === 'desktop_operation') {
            $desktopDraft = $this->synthesizeDesktopProcedure(
                $payload,
                $projectTitle,
                $filteredTranscript,
                $sceneAnalysis,
                $ocrSegments,
                $desktopContextTerms
            );

            if (!empty($desktopDraft['steps']) || !empty($ocrSegments)) {
                $bucketed = $this->bucketizeCandidates($desktopDraft['steps'], $videoType, $desktopContextTerms);
                $mainSteps = $bucketed['main_steps'];
                $reviewCandidates = $bucketed['review_candidates'];
                $threshold = $this->getMainStepThreshold($videoType);

                $status = !empty($mainSteps) ? 'ok' : 'insufficient_evidence';
                $message = !empty($mainSteps)
                    ? ''
                    : 'Reliable steps could not be generated automatically because the UI wording and operation targets did not provide enough evidence.';

                return [
                    'status' => $status,
                    'message' => $message,
                    'step_confidence_threshold' => round($threshold, 3),
                    'steps' => $mainSteps,
                    'main_steps' => $mainSteps,
                    'review_candidates' => $reviewCandidates,
                    'subtitle_candidates' => $this->buildSubtitleCandidates($transcript),
                    'route' => $this->resolveRoute($payload),
                    'analysis_mode' => $analysisMode,
                    'video_type' => $videoType,
                    'desktop_context_terms' => $desktopContextTerms
                ];
            }
        }

        if (in_array($videoType, ['field_work', 'machine_operation', 'logistics_operation', 'retail_operation', 'lecture_or_training'], true)) {
            $domainDraft = $this->synthesizeOperationalProcedure(
                $payload,
                $projectTitle,
                $transcript,
                $filteredTranscript,
                $sceneAnalysis,
                $ocrSegments,
                $actionEvents
            );

            if (!empty($domainDraft['steps'])) {
                $bucketed = $this->bucketizeCandidates($domainDraft['steps'], $videoType, []);
                $mainSteps = $bucketed['main_steps'];
                $reviewCandidates = $bucketed['review_candidates'];
                $threshold = $this->getMainStepThreshold($videoType);

                return [
                    'status' => !empty($mainSteps) ? 'ok' : 'insufficient_evidence',
                    'message' => !empty($mainSteps) ? '' : 'Reliable steps could not be generated automatically because there was not enough visual-event and on-screen evidence.',
                    'step_confidence_threshold' => round($threshold, 3),
                    'steps' => $mainSteps,
                    'main_steps' => $mainSteps,
                    'review_candidates' => $reviewCandidates,
                    'subtitle_candidates' => $this->buildSubtitleCandidates($transcript),
                    'route' => $this->resolveRoute($payload),
                    'analysis_mode' => $analysisMode,
                    'video_type' => $videoType,
                    'domain_category' => strval($domainDraft['category'] ?? ''),
                    'domain_terms' => array_values((array)($domainDraft['terms'] ?? []))
                ];
            }
        }

        $anchors = $this->buildAnchors($filteredTranscript, $sceneAnalysis, $actionEvents);
        if (empty($anchors)) {
            $anchors = $this->buildAnchors($transcript, $sceneAnalysis, $actionEvents);
        }

        $clusters = $this->clusterAnchors($anchors, 3.2);
        $steps = [];
        foreach ($clusters as $cluster) {
            $windowStart = floatval($cluster['start'] ?? 0);
            $windowEnd = floatval($cluster['end'] ?? $windowStart + 2.0);

            $speechEntries = $this->collectSegmentsInRange($filteredTranscript, $windowStart - 1.2, $windowEnd + 2.2, 'start', 'end');
            $ocrEntries = $this->collectSegmentsInRange($ocrSegments, $windowStart - 0.8, $windowEnd + 1.8, 'time', 'time');
            $actionsInRange = $this->collectSegmentsInRange($actionEvents, $windowStart - 0.8, $windowEnd + 1.8, 'time', 'time');

            $speechText = $this->joinText($speechEntries, 'text');
            $ocrText = $this->joinText($ocrEntries, 'text');
            $speechWithProject = trim($speechText . ' ' . $projectTitle);

            if ($speechText !== '' && $this->isBoilerplate($speechText) && $ocrText === '' && empty($actionsInRange)) {
                continue;
            }

            $title = $this->buildTitle($videoType, $speechWithProject, $ocrText, $actionsInRange, $desktopContextTerms);
            if ($title === '' || $this->isBoilerplate($title) || $this->isGenericTitle($title)) {
                continue;
            }

            $description = $this->buildDescription($videoType, $title, $speechText, $ocrText, $actionsInRange, $desktopContextTerms);

            $speechConfidence = $this->calcSpeechConfidence($speechEntries);
            $visualConfidence = $this->calcVisualConfidence($sceneAnalysis, $windowStart, $windowEnd);
            $ocrConfidence = $this->calcOcrConfidence($ocrEntries);
            $actionConfidence = $this->calcActionConfidence($actionsInRange);
            $finalConfidence = $this->calcFinalConfidence($videoType, $speechConfidence, $visualConfidence, $ocrConfidence, $actionConfidence);
            $sourceMode = $this->inferSourceMode($speechConfidence, $visualConfidence, $ocrConfidence, $analysisMode);

            $thumbnailPath = $this->pickThumbnailPath($sceneAnalysis, ($windowStart + $windowEnd) / 2.0);

            $steps[] = [
                'step_time' => round(max(0.0, $windowStart), 2),
                'title' => $title,
                'description' => $description,
                'step_text' => $title . '：' . $description,
                'requires_review' => $finalConfidence < 0.58 ? 1 : 0,
                'confidence' => round($finalConfidence, 3),
                'speech_confidence' => round($speechConfidence, 3),
                'visual_confidence' => round($visualConfidence, 3),
                'ocr_confidence' => round($ocrConfidence, 3),
                'action_confidence' => round($actionConfidence, 3),
                'source_mode' => $sourceMode,
                'video_type' => $videoType,
                'thumbnail_path' => $thumbnailPath,
                'evidence' => [
                    'speech' => $this->truncate($speechText, 90),
                    'ocr' => $this->truncate($ocrText, 90),
                    'action_count' => count($actionsInRange),
                    'anchors' => [
                        'window_start' => round($windowStart, 2),
                        'window_end' => round($windowEnd, 2)
                    ]
                ]
            ];
        }

        $steps = $this->dedupeSteps($steps);
        if (count($steps) > 24) {
            $steps = $this->thinOutSteps($steps, 24);
        }

        $bucketed = $this->bucketizeCandidates($steps, $videoType, $desktopContextTerms);
        $mainSteps = $bucketed['main_steps'];
        $reviewCandidates = $bucketed['review_candidates'];
        $threshold = $this->getMainStepThreshold($videoType);

        $status = 'ok';
        $message = '';
        if ($videoType === 'desktop_operation' && empty($mainSteps)) {
            $status = 'insufficient_evidence';
            $message = 'Reliable steps could not be generated automatically because the UI wording and operation targets did not provide enough evidence.';
        }

        $subtitleCandidates = $this->buildSubtitleCandidates($transcript);

        return [
            'status' => $status,
            'message' => $message,
            'step_confidence_threshold' => round($threshold, 3),
            'steps' => $mainSteps,
            'main_steps' => $mainSteps,
            'review_candidates' => $reviewCandidates,
            'subtitle_candidates' => $subtitleCandidates,
            'route' => $this->resolveRoute($payload),
            'analysis_mode' => $analysisMode,
            'video_type' => $videoType,
            'desktop_context_terms' => $desktopContextTerms
        ];
    }

    private function resolveRoute(array $payload): string
    {
        $hasSpeech = !empty($payload['filtered_transcript_segments'] ?? []);
        $hasVisual = !empty($payload['scene_analysis']['frame_samples'] ?? []);
        $hasOcr = !empty($payload['ocr_segments'] ?? []);
        $hasExisting = !empty($payload['existing_subtitles'] ?? []);

        if ($hasSpeech && $hasVisual && $hasOcr) {
            return 'A:speech+visual+ocr+subtitles';
        }
        if ($hasSpeech && $hasVisual) {
            return 'B:speech+visual';
        }
        if ($hasVisual && $hasOcr) {
            return 'C:visual+ocr';
        }
        if ($hasExisting && $hasVisual) {
            return 'D:existing_subtitles+visual';
        }
        if ($hasExisting) {
            return 'E:existing_subtitles_only';
        }
        return 'F:no_usable_signal';
    }

    private function buildAnchors(array $transcript, array $sceneAnalysis, array $actionEvents): array
    {
        $anchors = [];
        foreach ($transcript as $segment) {
            $anchors[] = round(max(0.0, floatval($segment['start'] ?? 0)), 2);
        }
        foreach (($sceneAnalysis['scene_hints'] ?? []) as $hint) {
            $anchors[] = round(max(0.0, floatval($hint)), 2);
        }
        foreach ($actionEvents as $event) {
            $anchors[] = round(max(0.0, floatval($event['time'] ?? 0)), 2);
        }

        sort($anchors);
        $deduped = [];
        $last = null;
        foreach ($anchors as $anchor) {
            if ($last === null || abs($anchor - $last) >= 1.0) {
                $deduped[] = $anchor;
                $last = $anchor;
            }
            if (count($deduped) >= 200) {
                break;
            }
        }

        return $deduped;
    }

    private function clusterAnchors(array $anchors, float $gap): array
    {
        if (empty($anchors)) {
            return [];
        }

        $clusters = [];
        $currentStart = floatval($anchors[0]);
        $currentEnd = $currentStart;
        foreach ($anchors as $anchor) {
            $value = floatval($anchor);
            if (($value - $currentEnd) > $gap) {
                $clusters[] = ['start' => $currentStart, 'end' => $currentEnd];
                $currentStart = $value;
                $currentEnd = $value;
                continue;
            }
            $currentEnd = max($currentEnd, $value);
        }
        $clusters[] = ['start' => $currentStart, 'end' => $currentEnd];

        return $clusters;
    }

    private function collectSegmentsInRange(array $rows, float $start, float $end, string $startKey, string $endKey): array
    {
        $picked = [];
        foreach ($rows as $row) {
            $rowStart = floatval($row[$startKey] ?? 0);
            $rowEnd = floatval($row[$endKey] ?? $rowStart);
            if ($rowEnd < $start || $rowStart > $end) {
                continue;
            }
            $picked[] = $row;
        }
        return $picked;
    }

    private function joinText(array $rows, string $field): string
    {
        $texts = [];
        foreach ($rows as $row) {
            $text = trim(strval($row[$field] ?? ''));
            if ($text !== '') {
                $texts[] = $text;
            }
        }
        return trim(implode(' ', $texts));
    }

    private function buildTitle(string $videoType, string $speechText, string $ocrText, array $actions, array $desktopContextTerms = []): string
    {
        $text = mb_strtolower($speechText . ' ' . $ocrText, 'UTF-8');

        $map = [
            'open' => ['開く', ['開く', 'display', '一覧', '画面', 'menu', 'screen']],
            'select' => ['選択する', ['選択', 'subject', 'choose', 'select']],
            'input' => ['入力する', ['入力', '記入', 'タイプ', 'enter']],
            'set' => ['設定する', ['設定', 'set', '条subject', 'パラメータ']],
            'attach' => ['取り付ける', ['取り付け', '装着', 'attach', 'mount']],
            'fix' => ['固定する', ['固定', '締め', 'ロック', '固定具']],
            'start' => ['起動する', ['起動', '開始', '運転', 'start']],
            'stop' => ['Stopする', ['Stop', 'stop', 'シャットダウン']],
            'check' => ['confirmationする', ['confirmation', '検査', '照合', 'check', 'verify']],
            'pack' => ['梱包する', ['梱包', 'label', '出荷', 'pack', 'shipment']]
            ,'move' => ['搬送する', ['移動', '搬送', '運搬', 'move']]
        ];

        $verb = 'confirmationする';
        foreach ($map as $entry) {
            foreach ($entry[1] as $needle) {
                if (mb_strpos($text, mb_strtolower($needle, 'UTF-8'), 0, 'UTF-8') !== false) {
                    $verb = $entry[0];
                    break 2;
                }
            }
        }

        $target = $this->inferTarget($videoType, $text, $ocrText, $actions, $desktopContextTerms);
        return trim($target . 'を' . $verb);
    }

    private function inferTarget(string $videoType, string $text, string $ocrText, array $actions, array $desktopContextTerms = []): string
    {
        $ocrTop = $this->extractOcrKeyword($ocrText);
        if ($videoType === 'desktop_operation') {
            if (!empty($desktopContextTerms)) {
                $preferred = strval($desktopContextTerms[0]);
                if ($preferred !== '') {
                    return $this->normalizeDesktopTarget($preferred);
                }
            }
            if (mb_strpos($text, '勤怠', 0, 'UTF-8') !== false) {
                return '勤怠画面';
            }
            if (mb_strpos($text, 'タイムカード', 0, 'UTF-8') !== false) {
                return 'タイムカード設定';
            }
            if (mb_strpos($text, 'qr', 0, 'UTF-8') !== false) {
                return 'QR設定';
            }
            if (mb_strpos($text, '一覧', 0, 'UTF-8') !== false) {
                return '一覧画面';
            }
            if ($ocrTop !== '') {
                return $this->normalizeDesktopTarget($ocrTop);
            }
            if (mb_strpos($text, '顧客', 0, 'UTF-8') !== false) {
                return '顧客画面';
            }
            return 'subject画面';
        }

        if ($videoType === 'field_work') {
            if (mb_strpos($text, '玉揚げ', 0, 'UTF-8') !== false) {
                return '玉揚げ工程';
            }
            if (mb_strpos($text, 'ヘギ', 0, 'UTF-8') !== false) {
                return 'ヘギ搬送';
            }
            if (mb_strpos($text, '移動', 0, 'UTF-8') !== false || mb_strpos($text, '搬送', 0, 'UTF-8') !== false) {
                return '搬送工程';
            }
            if (mb_strpos($text, '部材', 0, 'UTF-8') !== false) {
                return '部材';
            }
            if (mb_strpos($text, 'label', 0, 'UTF-8') !== false) {
                return 'label';
            }
            return '作業subject';
        }

        if ($videoType === 'machine_operation') {
            if (mb_strpos($text, '操作盤', 0, 'UTF-8') !== false || mb_strpos($text, 'パネル', 0, 'UTF-8') !== false) {
                return '操作盤';
            }
            return '設備';
        }

        if ($videoType === 'lecture_or_explanation') {
            return 'Stepsトピック';
        }

        if ($videoType === 'subtitle_driven') {
            return 'StepsContent';
        }

        if (!empty($actions)) {
            return 'subject工程';
        }

        return $ocrTop !== '' ? $ocrTop : 'subject作業';
    }

    private function extractOcrKeyword(string $ocrText): string
    {
        $text = trim($ocrText);
        if ($text === '') {
            return '';
        }

        $parts = preg_split('/\s+/u', $text) ?: [];
        foreach ($parts as $part) {
            $value = trim($part);
            $len = mb_strlen($value, 'UTF-8');
            if ($value === '' || $len < 3) {
                continue;
            }
            if (preg_match('/^(ok|ng|error|warning)$/i', $value) === 1) {
                continue;
            }
            if (preg_match('/^[a-z]{1,4}$/i', $value) === 1) {
                continue;
            }
            if (preg_match('/^[0-9]+$/', $value) === 1) {
                continue;
            }
            if (preg_match('/^[\\W_]+$/u', $value) === 1) {
                continue;
            }
            if (preg_match('/^[a-z0-9]{3,6}$/i', $value) === 1) {
                continue;
            }
            if (preg_match('/^[ーｰ\\-_=~:;,.()\\/0-9]+$/u', $value) === 1) {
                continue;
            }
            $hasJapanese = preg_match('/[\\p{Han}\\p{Hiragana}\\p{Katakana}]/u', $value) === 1;
            if ($hasJapanese) {
                $allowJa = ['顧客', '一覧', '設定', 'Save', '操作盤', '部材', 'label', '画面', '入力', '検査', '梱包', '出荷', '設備', 'Menu', '勤怠', 'タイム', 'カード', '登録', 'confirmation', '起動', 'Stop', 'QR'];
                $matched = false;
                foreach ($allowJa as $needle) {
                    if (mb_strpos($value, $needle, 0, 'UTF-8') !== false) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    continue;
                }
            } else {
                $word = strtolower(preg_replace('/[^a-z]/i', '', $value));
                if ($word === '') {
                    continue;
                }
                $allow = ['save', 'list', 'menu', 'setting', 'start', 'stop', 'input', 'name', 'code', 'status', 'error', 'check'];
                if (!in_array($word, $allow, true)) {
                    continue;
                }
            }
            return $this->truncate($value, 18);
        }

        return '';
    }

    private function buildDescription(string $videoType, string $title, string $speechText, string $ocrText, array $actions, array $desktopContextTerms = []): string
    {
        $speech = $this->truncate($this->normalizeSentence($speechText), 120);
        $ocr = $this->truncate($this->normalizeSentence($ocrText), 90);
        $actionHint = !empty($actions) ? '映像上のStatus変化を伴うタイミングで実施します。' : '';

        switch ($videoType) {
            case 'desktop_operation':
                $focus = $this->pickDesktopFocusTerm($title, $speechText, $ocrText, $desktopContextTerms);
                if ($focus === '') {
                    return trim('UI文言の根拠が不足しているため、操作subjectの特定が必要です。' . ($speech !== '' ? ' 音声根拠: ' . $speech : '') . ($ocr !== '' ? ' 画面display: ' . $ocr : ''));
                }
                return trim($focus . 'でsubject項目を入力・選択し、Saveまたはupdate後のresultをconfirmationします。' . ($speech !== '' ? ' 音声根拠: ' . $speech : '') . ($ocr !== '' ? ' 画面display: ' . $ocr : ''));
            case 'field_work':
                return trim('作業subjectを所定位置で処理し、固定Statusと安全confirmationを行います。' . ($speech !== '' ? ' Stepsmemo: ' . $speech : '') . ($actionHint !== '' ? ' ' . $actionHint : ''));
            case 'machine_operation':
                return trim('操作盤または設備のStatusを切り替え、正常displayをconfirmationします。' . ($ocr !== '' ? ' display情報: ' . $ocr : '') . ($speech !== '' ? ' 補足: ' . $speech : ''));
            case 'lecture_or_explanation':
                return trim('説明Contentから実務に転用できる操作Stepsのみ抽出しています。' . ($speech !== '' ? ' 参考発話: ' . $speech : ''));
            default:
                return trim('subject工程の実施方法とconfirmationポイントをまとめています。' . ($speech !== '' ? ' 発話: ' . $speech : '') . ($ocr !== '' ? ' display: ' . $ocr : ''));
        }
    }

    private function calcSpeechConfidence(array $segments): float
    {
        if (empty($segments)) {
            return 0.0;
        }

        $text = $this->joinText($segments, 'text');
        $length = mb_strlen($text, 'UTF-8');
        return min(1.0, 0.28 + (count($segments) * 0.12) + ($length / 220.0));
    }

    private function calcVisualConfidence(array $sceneAnalysis, float $start, float $end): float
    {
        $frames = is_array($sceneAnalysis['frame_samples'] ?? null) ? $sceneAnalysis['frame_samples'] : [];
        if (empty($frames)) {
            return 0.0;
        }

        $values = [];
        foreach ($frames as $frame) {
            $time = floatval($frame['time'] ?? 0);
            if ($time < $start - 0.6 || $time > $end + 0.6) {
                continue;
            }
            $values[] = floatval($frame['delta'] ?? 0);
        }
        if (empty($values)) {
            return 0.2;
        }

        return min(1.0, 0.26 + (array_sum($values) / max(1, count($values))));
    }

    private function calcOcrConfidence(array $ocrEntries): float
    {
        if (empty($ocrEntries)) {
            return 0.0;
        }

        $scores = [];
        foreach ($ocrEntries as $entry) {
            $scores[] = floatval($entry['confidence'] ?? 0.35);
        }
        return min(1.0, array_sum($scores) / max(1, count($scores)));
    }

    private function calcActionConfidence(array $actionEntries): float
    {
        if (empty($actionEntries)) {
            return 0.0;
        }

        $scores = [];
        foreach ($actionEntries as $entry) {
            $scores[] = floatval($entry['score'] ?? 0.35);
        }
        return min(1.0, array_sum($scores) / max(1, count($scores)));
    }

    private function calcFinalConfidence(string $videoType, float $speech, float $visual, float $ocr, float $action): float
    {
        switch ($videoType) {
            case 'desktop_operation':
                return ($speech * 0.24) + ($visual * 0.22) + ($ocr * 0.38) + ($action * 0.16);
            case 'field_work':
                return ($speech * 0.18) + ($visual * 0.31) + ($ocr * 0.10) + ($action * 0.41);
            case 'machine_operation':
                return ($speech * 0.20) + ($visual * 0.30) + ($ocr * 0.28) + ($action * 0.22);
            case 'lecture_or_explanation':
                return ($speech * 0.55) + ($visual * 0.20) + ($ocr * 0.15) + ($action * 0.10);
            default:
                return ($speech * 0.28) + ($visual * 0.28) + ($ocr * 0.22) + ($action * 0.22);
        }
    }

    private function inferSourceMode(float $speech, float $visual, float $ocr, string $defaultMode): string
    {
        $screen = ($visual * 0.6) + ($ocr * 0.4);
        if ($speech >= ($screen + 0.16)) {
            return 'audio_driven';
        }
        if ($screen >= ($speech + 0.16)) {
            return 'screen_driven';
        }
        return $defaultMode !== '' ? $defaultMode : 'mixed';
    }

    private function pickThumbnailPath(array $sceneAnalysis, float $time): ?string
    {
        $frames = is_array($sceneAnalysis['frame_samples'] ?? null) ? $sceneAnalysis['frame_samples'] : [];
        if (empty($frames)) {
            return null;
        }

        $best = null;
        $bestDelta = null;
        foreach ($frames as $frame) {
            $frameTime = floatval($frame['time'] ?? 0);
            $delta = abs($frameTime - $time);
            if ($bestDelta === null || $delta < $bestDelta) {
                $best = $frame;
                $bestDelta = $delta;
            }
        }

        $path = strval($best['thumbnail_path'] ?? $best['frame_path'] ?? '');
        return $path !== '' ? $path : null;
    }

    private function dedupeSteps(array $steps): array
    {
        $selected = [];
        foreach ($steps as $step) {
            $title = trim(strval($step['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $normalized = preg_replace('/[\s\p{P}\p{S}]+/u', '', mb_strtolower($title, 'UTF-8'));
            if ($normalized === '') {
                continue;
            }
            if (!isset($selected[$normalized])) {
                $selected[$normalized] = $step;
                continue;
            }

            $current = $selected[$normalized];
            $newConfidence = floatval($step['confidence'] ?? 0);
            $currentConfidence = floatval($current['confidence'] ?? 0);
            $replace = $newConfidence > $currentConfidence;
            if (!$replace && abs($newConfidence - $currentConfidence) < 0.0001) {
                $replace = floatval($step['step_time'] ?? 0) < floatval($current['step_time'] ?? 0);
            }
            if ($replace) {
                $selected[$normalized] = $step;
            }
        }

        $deduped = array_values($selected);

        usort($deduped, static function (array $a, array $b): int {
            return floatval($a['step_time'] ?? 0) <=> floatval($b['step_time'] ?? 0);
        });

        return $deduped;
    }

    private function thinOutSteps(array $steps, int $maxCount): array
    {
        if (count($steps) <= $maxCount) {
            return $steps;
        }

        $picked = [];
        $maxIndex = count($steps) - 1;
        for ($i = 0; $i < $maxCount; $i += 1) {
            $position = intval(round(($i / max(1, $maxCount - 1)) * $maxIndex));
            $picked[] = $steps[$position];
        }
        return $picked;
    }

    private function bucketizeCandidates(array $steps, string $videoType, array $desktopContextTerms): array
    {
        $main = [];
        $review = [];
        $threshold = $this->getMainStepThreshold($videoType);

        foreach ($steps as $step) {
            $reasons = [];
            $title = trim(strval($step['title'] ?? ''));
            $description = trim(strval($step['description'] ?? ''));
            $confidence = floatval($step['confidence'] ?? 0);
            $evidenceText = trim(strval(($step['evidence']['speech'] ?? '') . ' ' . ($step['evidence']['ocr'] ?? '')));

            if ($confidence < $threshold) {
                $reasons[] = 'low_confidence';
            }
            if ($this->isAbstractCandidate($title, $description)) {
                $reasons[] = 'abstract_expression';
            }

            if ($videoType === 'desktop_operation') {
                $uiTerms = $this->extractDesktopUiTerms(trim($title . ' ' . $description . ' ' . $evidenceText), $desktopContextTerms);
                if (empty($uiTerms)) {
                    $reasons[] = 'insufficient_ui_evidence';
                } else {
                    $step['evidence']['ui_terms'] = $uiTerms;
                }
                if ($this->containsDesktopForbiddenWords(trim($title . ' ' . $description))) {
                    $reasons[] = 'field_vocabulary_detected';
                }
            }

            if (empty($reasons)) {
                $step['requires_review'] = 0;
                $main[] = $step;
                continue;
            }

            $step['requires_review'] = 1;
            $step['review_reasons'] = array_values(array_unique($reasons));
            $step['review_reason'] = strval($step['review_reasons'][0] ?? 'needs_review');
            $review[] = $step;
        }

        return [
            'main_steps' => $main,
            'review_candidates' => $review
        ];
    }

    private function getMainStepThreshold(string $videoType): float
    {
        switch ($videoType) {
            case 'desktop_operation':
                return 0.62;
            case 'machine_operation':
                return 0.57;
            case 'field_work':
                return 0.55;
            case 'logistics_operation':
                return 0.56;
            case 'retail_operation':
                return 0.56;
            case 'lecture_or_explanation':
            case 'lecture_or_training':
                return 0.56;
            default:
                return 0.58;
        }
    }

    private function containsDesktopForbiddenWords(string $text): bool
    {
        $haystack = trim($text);
        if ($haystack === '') {
            return false;
        }
        foreach ($this->desktopForbiddenWords as $word) {
            if (mb_strpos($haystack, $word, 0, 'UTF-8') !== false) {
                return true;
            }
        }
        return false;
    }

    private function isAbstractCandidate(string $title, string $description): bool
    {
        $combined = trim($title . ' ' . $description);
        if ($combined === '') {
            return true;
        }
        if (!empty(DomainVideoLexicon::extractMatchedTerms($title))) {
            return false;
        }
        foreach ($this->abstractPhrasePatterns as $pattern) {
            if (preg_match($pattern, $combined) === 1) {
                return true;
            }
        }
        if (preg_match('/(何か|必要な|適切な).*(処理|作業)/u', $combined) === 1) {
            return true;
        }
        if (preg_match('/^(Status|subject|作業|操作).*(confirmationする|実施する)$/u', trim($title)) === 1) {
            return true;
        }
        return false;
    }

    private function extractDesktopUiTerms(string $text, array $contextTerms): array
    {
        $haystack = trim($text);
        if ($haystack === '') {
            return [];
        }
        $terms = array_values(array_unique(array_merge($this->desktopUiLexicon, $contextTerms)));
        $matched = [];
        foreach ($terms as $term) {
            $needle = trim(strval($term));
            if ($needle === '') {
                continue;
            }
            if (mb_strpos($haystack, $needle, 0, 'UTF-8') !== false) {
                $matched[] = $needle;
            }
            if (count($matched) >= 6) {
                break;
            }
        }
        return $matched;
    }

    private function pickDesktopFocusTerm(string $title, string $speechText, string $ocrText, array $contextTerms): string
    {
        $joined = trim($title . ' ' . $speechText . ' ' . $ocrText);
        $terms = $this->extractDesktopUiTerms($joined, $contextTerms);
        if (empty($terms)) {
            return '';
        }
        return $this->normalizeDesktopTarget(strval($terms[0]));
    }

    private function normalizeDesktopTarget(string $value): string
    {
        $term = trim($this->truncate($value, 20));
        if ($term === '') {
            return 'subject画面';
        }
        if (preg_match('/(画面|一覧|フォーム|タブ|Menu)$/u', $term) === 1) {
            return $term;
        }
        if (preg_match('/(Save|登録|update|入力|Edit|検索|confirmation)$/u', $term) === 1) {
            return $term . '操作';
        }
        return $term . '画面';
    }

    private function synthesizeDesktopProcedure(
        array $payload,
        string $projectTitle,
        array $transcript,
        array $sceneAnalysis,
        array $ocrSegments,
        array $desktopContextTerms
    ): array {
        $states = $this->buildDesktopScreenStates($ocrSegments, $desktopContextTerms);
        if (empty($states)) {
            return ['steps' => []];
        }

        $focusLabel = $this->buildDesktopFocusLabel($projectTitle, $desktopContextTerms, $states);
        $steps = [];

        $listState = $this->findFirstDesktopState($states, ['list', 'unknown']);
        $formState = $this->findFirstDesktopState($states, ['form', 'detail']);
        $modalState = $this->findFirstDesktopState($states, ['modal']);
        $saveState = $this->findFirstDesktopState($states, ['save_result']);
        $printState = $this->findFirstDesktopState($states, ['print']);

        if ($listState !== null) {
            $listTitle = $this->buildDesktopListTitle($focusLabel, $listState);
            $steps[] = $this->buildDesktopStep(
                $listState,
                $listTitle,
                $this->buildDesktopListDescription($focusLabel, $listState),
                $transcript,
                $sceneAnalysis
            );
        }

        if ($listState !== null && ($formState !== null || $modalState !== null)) {
            $selectState = $formState ?? $modalState;
            $steps[] = $this->buildDesktopStep(
                $selectState,
                'subjectデータを選択する',
                $focusLabel . 'のsubjectデータを一覧から選択し、詳細またはEdit画面へ進みます。',
                $transcript,
                $sceneAnalysis
            );
        }

        if ($formState !== null) {
            $steps[] = $this->buildDesktopStep(
                $formState,
                $this->buildDesktopFormTitle($focusLabel, $formState),
                $this->buildDesktopFormDescription($focusLabel, $formState),
                $transcript,
                $sceneAnalysis
            );
        }

        if ($printState !== null) {
            $steps[] = $this->buildDesktopStep(
                $printState,
                $focusLabel . 'を印刷する',
                $focusLabel . 'の印刷画面またはプレビューを開き、出力Contentをconfirmationして印刷を実行します。',
                $transcript,
                $sceneAnalysis
            );
        } elseif ($saveState !== null) {
            $steps[] = $this->buildDesktopStep(
                $saveState,
                $focusLabel . 'をSaveする',
                $focusLabel . 'の入力ContentをSaveまたはupdateし、完了メッセージや反映resultをconfirmationします。',
                $transcript,
                $sceneAnalysis
            );
            $steps[] = $this->buildDesktopStep(
                $saveState,
                'Saveresultをconfirmationする',
                'Save後に一覧やresultメッセージをconfirmationし、updateContentが反映されたことをconfirmationします。',
                $transcript,
                $sceneAnalysis
            );
        }

        if (count($steps) < 3) {
            $steps = array_merge(
                $steps,
                $this->buildDesktopFallbackSteps($focusLabel, $projectTitle, $desktopContextTerms, $states, $transcript, $sceneAnalysis)
            );
        }

        $steps = $this->dedupeSteps($steps);
        return ['steps' => $steps];
    }

    private function buildDesktopFallbackSteps(
        string $focusLabel,
        string $projectTitle,
        array $desktopContextTerms,
        array $states,
        array $transcript,
        array $sceneAnalysis
    ): array {
        $duration = max(8.0, floatval($sceneAnalysis['duration'] ?? 12.0));
        $timeline = [
            round(min(1.0, $duration * 0.05), 2),
            round(min($duration * 0.30, max(1.5, $duration - 3.0)), 2),
            round(min($duration * 0.58, max(3.5, $duration - 1.5)), 2),
            round(min($duration * 0.86, max(5.0, $duration - 0.6)), 2),
        ];

        $contextText = implode(' ', $desktopContextTerms) . ' ' . $projectTitle;
        $baseTerms = array_slice($desktopContextTerms, 0, 6);
        $steps = [];

        if ($this->containsAnyPhrase($contextText, ['印刷', '出勤簿'])) {
            $steps[] = $this->buildDesktopFallbackStep($timeline[0], $focusLabel . '画面を開く', $focusLabel . 'のsubject画面や一覧をdisplayします。', $baseTerms, $transcript, $sceneAnalysis);
            $steps[] = $this->buildDesktopFallbackStep($timeline[1], 'subject期間を選択する', $focusLabel . 'のsubject期間や条subjectを指定し、出力subjectを絞り込みます。', array_merge($baseTerms, ['期間', '一覧']), $transcript, $sceneAnalysis);
            $steps[] = $this->buildDesktopFallbackStep($timeline[2], $focusLabel . 'を作成する', $focusLabel . 'の作成resultを画面でconfirmationできるStatusにします。', array_merge($baseTerms, ['作成', 'display']), $transcript, $sceneAnalysis);
            $steps[] = $this->buildDesktopFallbackStep($timeline[3], $focusLabel . 'を印刷する', $focusLabel . 'の印刷プレビューまたは印刷resultをconfirmationして出力します。', array_merge($baseTerms, ['印刷', 'プレビュー']), $transcript, $sceneAnalysis);
            return $steps;
        }

        if ($this->containsAnyPhrase($contextText, ['受入', '郵便物', '荷物'])) {
            $steps[] = $this->buildDesktopFallbackStep($timeline[0], $focusLabel . '画面を開く', $focusLabel . 'の画面や一覧をdisplayします。', $baseTerms, $transcript, $sceneAnalysis);
            $steps[] = $this->buildDesktopFallbackStep($timeline[1], 'subject記録を選択する', $focusLabel . 'のsubjectレコードを選択し、詳細またはEdit画面へ進みます。', array_merge($baseTerms, ['一覧', '選択']), $transcript, $sceneAnalysis);
            $steps[] = $this->buildDesktopFallbackStep($timeline[2], $focusLabel . 'の項目を入力する', $focusLabel . 'の入力欄やEdit項目をupdateします。', array_merge($baseTerms, ['入力', 'Edit']), $transcript, $sceneAnalysis);
            $steps[] = $this->buildDesktopFallbackStep($timeline[3], 'Saveresultをconfirmationする', 'Saveまたはupdate後に一覧やresultdisplayをconfirmationし、反映Contentをconfirmationします。', array_merge($baseTerms, ['Save', 'update', 'result']), $transcript, $sceneAnalysis);
            return $steps;
        }

        $steps[] = $this->buildDesktopFallbackStep($timeline[0], $focusLabel . '画面を開く', $focusLabel . 'のsubject画面をdisplayします。', $baseTerms, $transcript, $sceneAnalysis);
        $steps[] = $this->buildDesktopFallbackStep($timeline[1], 'subjectデータを選択する', $focusLabel . 'のsubjectデータを選択します。', array_merge($baseTerms, ['一覧', '選択']), $transcript, $sceneAnalysis);
        $steps[] = $this->buildDesktopFallbackStep($timeline[2], $focusLabel . 'の項目を入力する', $focusLabel . 'の入力欄やEdit項目をupdateします。', array_merge($baseTerms, ['入力', 'Edit']), $transcript, $sceneAnalysis);
        $steps[] = $this->buildDesktopFallbackStep($timeline[3], 'Saveresultをconfirmationする', 'Saveやupdateのresultをconfirmationし、一覧へ反映されたことをconfirmationします。', array_merge($baseTerms, ['Save', 'update', 'result']), $transcript, $sceneAnalysis);

        return $steps;
    }

    private function buildDesktopFallbackStep(
        float $time,
        string $title,
        string $description,
        array $ocrTerms,
        array $transcript,
        array $sceneAnalysis
    ): array {
        $state = [
            'time' => $time,
            'state' => 'fallback',
            'confidence' => 0.74,
            'text' => implode(' ', $ocrTerms),
            'terms' => array_values(array_unique(array_filter($ocrTerms, static function ($term): bool {
                return trim(strval($term)) !== '';
            }))),
            'regions' => []
        ];
        return $this->buildDesktopStep($state, $title, $description, $transcript, $sceneAnalysis);
    }

    private function buildDesktopScreenStates(array $ocrSegments, array $contextTerms): array
    {
        $states = [];
        foreach ($ocrSegments as $segment) {
            $text = trim(strval($segment['text'] ?? ''));
            if ($text === '') {
                continue;
            }

            $terms = [];
            foreach ((array)($segment['terms'] ?? []) as $term) {
                $value = trim(strval($term));
                if ($value !== '') {
                    $terms[] = $value;
                }
            }
            if (empty($terms)) {
                $terms = $this->extractMeaningfulTerms($text);
            }

            $state = strval($segment['screen_state_hint'] ?? '');
            if ($state === '' || $state === 'unknown') {
                $state = $this->inferDesktopStateFromText($text);
            }

            $matchedTerms = [];
            foreach ($terms as $term) {
                foreach ($contextTerms as $contextTerm) {
                    if ($term === $contextTerm || mb_strpos($term, $contextTerm, 0, 'UTF-8') !== false || mb_strpos($contextTerm, $term, 0, 'UTF-8') !== false) {
                        $matchedTerms[] = $term;
                        break;
                    }
                }
            }
            $matchedTerms = array_values(array_unique(array_slice(array_merge($matchedTerms, $terms), 0, 6)));

            $confidence = round(min(1.0, floatval($segment['confidence'] ?? 0.0) + (!empty($matchedTerms) ? 0.12 : 0.0)), 3);
            $states[] = [
                'time' => round(floatval($segment['time'] ?? 0), 2),
                'state' => $state,
                'confidence' => $confidence,
                'text' => $text,
                'terms' => $matchedTerms,
                'regions' => $segment['regions'] ?? []
            ];
        }

        usort($states, static function (array $a, array $b): int {
            return floatval($a['time'] ?? 0) <=> floatval($b['time'] ?? 0);
        });

        $deduped = [];
        $lastKey = null;
        foreach ($states as $state) {
            $key = strval($state['state']) . ':' . implode('|', array_slice((array)($state['terms'] ?? []), 0, 3));
            if ($key === $lastKey) {
                continue;
            }
            $deduped[] = $state;
            $lastKey = $key;
        }

        return $deduped;
    }

    private function inferDesktopStateFromText(string $text): string
    {
        if ($this->containsAnyPhrase($text, ['印刷', 'プレビュー', '帳票'])) {
            return 'print';
        }
        if ($this->containsAnyPhrase($text, ['Saveしました', '登録しました', 'updateしました', '完了', '成功'])) {
            return 'save_result';
        }
        if ($this->containsAnyPhrase($text, ['confirmation', 'Delete', 'メッセージ', 'よろしいですか'])) {
            return 'modal';
        }
        if ($this->containsAnyPhrase($text, ['一覧', '検索result', '一覧表'])) {
            return 'list';
        }
        if ($this->containsAnyPhrase($text, ['Edit', '入力', '登録', 'update', 'フォーム', '受入記録'])) {
            return 'form';
        }
        if ($this->containsAnyPhrase($text, ['詳細', 'Content', '情報'])) {
            return 'detail';
        }
        return 'unknown';
    }

    private function containsAnyPhrase(string $text, array $phrases): bool
    {
        foreach ($phrases as $phrase) {
            if (mb_strpos($text, $phrase, 0, 'UTF-8') !== false) {
                return true;
            }
        }
        return false;
    }

    private function findFirstDesktopState(array $states, array $allowed): ?array
    {
        foreach ($states as $state) {
            if (in_array(strval($state['state'] ?? 'unknown'), $allowed, true)) {
                return $state;
            }
        }
        return null;
    }

    private function buildDesktopFocusLabel(string $projectTitle, array $contextTerms, array $states): string
    {
        $title = preg_replace('/\s+/u', ' ', trim($projectTitle));
        if ($title !== '') {
            if ($this->containsAnyPhrase($title, ['郵便物', '荷物', '受入', '記録'])) {
                return '郵便物・荷物受入記録';
            }
            if ($this->containsAnyPhrase($title, ['出勤簿'])) {
                return '出勤簿';
            }
            if ($this->containsAnyPhrase($title, ['受入記録'])) {
                return '受入記録';
            }
            if ($this->containsAnyPhrase($title, ['シフト一覧'])) {
                return 'シフト一覧';
            }
        }

        $preferred = ['郵便物', '荷物', '受入記録', '受入', '記録', '出勤簿', '勤怠', 'シフト一覧', '印刷'];
        foreach ($preferred as $needle) {
            foreach ($contextTerms as $term) {
                if ($term === $needle || mb_strpos($term, $needle, 0, 'UTF-8') !== false) {
                    return $needle;
                }
            }
        }

        foreach ($states as $state) {
            foreach ((array)($state['terms'] ?? []) as $term) {
                if (mb_strlen(strval($term), 'UTF-8') >= 2 && !$this->containsAnyPhrase(strval($term), ['画面', '一覧', '入力', '登録', 'Save'])) {
                    return strval($term);
                }
            }
        }

        return !empty($contextTerms) ? strval($contextTerms[0]) : 'subject画面';
    }

    private function buildDesktopListTitle(string $focusLabel, array $state): string
    {
        $text = trim(strval($state['text'] ?? ''));
        if ($this->containsAnyPhrase($text, ['一覧', '検索result'])) {
            return $focusLabel . '一覧を開く';
        }
        return $focusLabel . '画面を開く';
    }

    private function buildDesktopListDescription(string $focusLabel, array $state): string
    {
        $terms = array_slice((array)($state['terms'] ?? []), 0, 4);
        $termText = !empty($terms) ? ' 画面根拠: ' . implode(' / ', $terms) : '';
        return $focusLabel . 'の一覧やsubject画面をdisplayし、subjectデータをconfirmationできるStatusにします。' . $termText;
    }

    private function buildDesktopFormTitle(string $focusLabel, array $state): string
    {
        $text = trim(strval($state['text'] ?? ''));
        if ($this->containsAnyPhrase($text, ['Edit', 'update'])) {
            return $focusLabel . 'の項目をEditする';
        }
        if ($this->containsAnyPhrase($text, ['登録'])) {
            return $focusLabel . 'を登録する';
        }
        return $focusLabel . 'の項目を入力する';
    }

    private function buildDesktopFormDescription(string $focusLabel, array $state): string
    {
        $terms = array_slice((array)($state['terms'] ?? []), 0, 5);
        $termText = !empty($terms) ? implode(' / ', $terms) : $focusLabel;
        return $focusLabel . 'の入力欄やEdit項目をupdateし、必要なContentを登録できるStatusにします。 画面根拠: ' . $termText;
    }

    private function buildDesktopStep(array $state, string $title, string $description, array $transcript, array $sceneAnalysis): array
    {
        $time = floatval($state['time'] ?? 0.0);
        $speechEntries = $this->collectSegmentsInRange($transcript, $time - 1.6, $time + 2.2, 'start', 'end');
        $speechText = $this->joinText($speechEntries, 'text');
        $speechTerms = array_slice($this->extractMeaningfulTerms($speechText), 0, 5);
        $visualConfidence = $this->calcVisualConfidence($sceneAnalysis, $time - 0.8, $time + 0.8);
        $speechConfidence = $this->calcSpeechConfidence($speechEntries);
        $ocrConfidence = floatval($state['confidence'] ?? 0.0);
        $uiDensity = floatval($sceneAnalysis['ui_density'] ?? 0.0);
        $textDensity = floatval($sceneAnalysis['text_density'] ?? 0.0);
        $uiTerms = $this->extractDesktopUiTerms(trim($title . ' ' . $description . ' ' . implode(' ', (array)($state['terms'] ?? []))), []);
        $contextBonus = min(0.22, (count($uiTerms) * 0.03) + (($uiDensity + $textDensity) * 0.10));
        if (strval($state['state'] ?? '') === 'fallback') {
            $contextBonus += 0.05;
        }
        $finalConfidence = min(0.98, ($ocrConfidence * 0.56) + ($visualConfidence * 0.24) + ($speechConfidence * 0.20) + $contextBonus);

        return [
            'step_time' => round(max(0.0, $time), 2),
            'title' => $title,
            'description' => $description,
            'step_text' => $title . '：' . $description,
            'requires_review' => $finalConfidence < 0.62 ? 1 : 0,
            'confidence' => round($finalConfidence, 3),
            'speech_confidence' => round($speechConfidence, 3),
            'visual_confidence' => round($visualConfidence, 3),
            'ocr_confidence' => round($ocrConfidence, 3),
            'action_confidence' => 0.0,
            'source_mode' => $speechConfidence > 0.55 ? 'mixed' : 'screen_driven',
            'video_type' => 'desktop_operation',
            'thumbnail_path' => $this->pickThumbnailPath($sceneAnalysis, $time),
            'evidence' => [
                'ocr_terms' => array_values((array)($state['terms'] ?? [])),
                'screen_state' => strval($state['state'] ?? 'unknown'),
                'visual_events' => $this->collectVisualEventTypes($sceneAnalysis, $time - 0.8, $time + 0.8),
                'speech_terms' => $speechTerms,
                'ocr' => $this->truncate(strval($state['text'] ?? ''), 120),
                'speech' => $this->truncate($speechText, 90)
            ]
        ];
    }

    private function collectVisualEventTypes(array $sceneAnalysis, float $start, float $end): array
    {
        $events = is_array($sceneAnalysis['visual_events'] ?? null) ? $sceneAnalysis['visual_events'] : [];
        $types = [];
        foreach ($events as $event) {
            $time = floatval($event['time'] ?? 0);
            if ($time < $start || $time > $end) {
                continue;
            }
            $types[] = strval($event['type'] ?? 'ui_change');
        }
        return array_values(array_unique($types));
    }

    private function synthesizeOperationalProcedure(
        array $payload,
        string $projectTitle,
        array $transcript,
        array $filteredTranscript,
        array $sceneAnalysis,
        array $ocrSegments,
        array $actionEvents
    ): array {
        $videoType = strval($payload['video_type'] ?? 'mixed');
        $domainTerms = is_array($payload['domain_terms'] ?? null) ? $payload['domain_terms'] : [];
        $texts = [
            $projectTitle,
            $this->joinText($filteredTranscript, 'text'),
            $this->joinText($ocrSegments, 'text'),
            $this->joinText(is_array($payload['existing_subtitles'] ?? null) ? $payload['existing_subtitles'] : [], 'text'),
            implode(' ', $domainTerms),
        ];

        $category = DomainVideoLexicon::detectCategory($videoType, $projectTitle, $texts);
        $categoryName = strval($payload['domain_category'] ?? '');
        if ($categoryName === '') {
            $categoryName = strval($category['category'] ?? '');
        }

        if ($categoryName === '' && $videoType === 'machine_operation') {
            $actionTypes = implode(' ', array_map(static function (array $event): string {
                return strval($event['type'] ?? '');
            }, $actionEvents));
            if (mb_strpos($actionTypes, 'indicator_change', 0, 'UTF-8') !== false) {
                $categoryName = 'machine_panel_operation';
            }
        }

        if ($categoryName === '' && in_array($videoType, ['field_work', 'logistics_operation'], true)) {
            if (mb_strpos($projectTitle, '移動', 0, 'UTF-8') !== false || mb_strpos($projectTitle, '搬送', 0, 'UTF-8') !== false) {
                $categoryName = 'hegi_transport';
            } elseif (mb_strpos($projectTitle, '玉揚げ', 0, 'UTF-8') !== false) {
                $categoryName = 'machine_line_doffing';
            } elseif (mb_strpos($projectTitle, '荷受', 0, 'UTF-8') !== false || mb_strpos($projectTitle, '梱包', 0, 'UTF-8') !== false) {
                $categoryName = 'logistics_receiving';
            }
        }
        if ($categoryName === '' && $videoType === 'retail_operation') {
            $categoryName = 'retail_floor_operation';
        }
        if ($categoryName === '' && $videoType === 'lecture_or_training') {
            $categoryName = 'training_walkthrough';
        }

        if ($categoryName === '') {
            return ['steps' => [], 'category' => '', 'terms' => $domainTerms];
        }

        $stageTimes = $this->buildOperationalStageTimes($sceneAnalysis, $actionEvents, 4);
        $steps = [];
        foreach ($this->buildCategoryProcedureBlueprints($categoryName, $projectTitle, $videoType) as $index => $blueprint) {
            $time = floatval($stageTimes[$index] ?? ($blueprint['time'] ?? (($index + 1) * 2.0)));
            $steps[] = $this->buildOperationalStep(
                $time,
                $blueprint,
                $projectTitle,
                $videoType,
                $transcript,
                $filteredTranscript,
                $ocrSegments,
                $actionEvents,
                $sceneAnalysis,
                array_values(array_unique(array_merge($domainTerms, (array)($category['matched_terms'] ?? [])))),
                $categoryName
            );
        }

        $steps = $this->dedupeSteps($steps);
        return [
            'steps' => $steps,
            'category' => $categoryName,
            'terms' => array_values(array_unique(array_merge($domainTerms, (array)($category['matched_terms'] ?? []))))
        ];
    }

    private function buildCategoryProcedureBlueprints(string $categoryName, string $projectTitle, string $videoType): array
    {
        $isUpper = mb_strpos($projectTitle, '上段', 0, 'UTF-8') !== false;
        $positionLabel = $isUpper ? '上段' : (mb_strpos($projectTitle, '下段', 0, 'UTF-8') !== false ? '下段' : '');

        switch ($categoryName) {
            case 'machine_line_doffing':
                return [
                    [
                        'title' => ($positionLabel !== '' ? '機台の' . $positionLabel . '回収位置をconfirmationする' : '機台の回収位置をconfirmationする'),
                        'description' => '玉揚げを始める前に、回収subjectの位置と回収ケースの向きをconfirmationし、取り外し動作に入れるStatusにします。',
                        'base_confidence' => 0.75,
                    ],
                    [
                        'title' => '玉を回収ケースへ取り外す',
                        'description' => '機台から玉を順に取り外して回収ケースへ収め、回収漏れが出ないようにまとめます。',
                        'base_confidence' => 0.84,
                    ],
                    [
                        'title' => '回収ケースを搬送位置へ整える',
                        'description' => '回収した玉の積み姿勢をそろえ、次の搬送や回収に移れるようケースの向きを整えます。',
                        'base_confidence' => 0.79,
                    ],
                    [
                        'title' => '取り残しと機台Statusをconfirmationする',
                        'description' => '機台側に玉の取り残しがないことを見直し、回収後のStatusと作業完了をconfirmationします。',
                        'base_confidence' => 0.75,
                    ],
                ];
            case 'hegi_transport':
                return [
                    [
                        'title' => 'ヘギを移動しやすい向きにそろえる',
                        'description' => '移動前にヘギの向きと重なりを整え、持ち替えや搬送で崩れにくいStatusにします。',
                        'base_confidence' => 0.74,
                    ],
                    [
                        'title' => 'ヘギを台車または搬送位置へ載せる',
                        'description' => 'ヘギを台車や搬送位置へ移し替え、積み姿勢が乱れないようにそろえて載せます。',
                        'base_confidence' => 0.82,
                    ],
                    [
                        'title' => 'ヘギを次工程へ移動する',
                        'description' => 'ヘギを次の作業場所まで移動し、途中で荷姿が崩れないように保持しながら運びます。',
                        'base_confidence' => 0.84,
                    ],
                    [
                        'title' => '移動後の荷姿をconfirmationする',
                        'description' => '移動後にヘギの積み姿勢と置き位置をconfirmationし、次工程へ渡せるStatusに整えます。',
                        'base_confidence' => 0.77,
                    ],
                ];
            case 'yarn_knotting':
                return [
                    [
                        'title' => '元の糸と継ぎ足す糸を準備する',
                        'description' => '元の糸と継ぎ足す糸を手元へそろえ、結び作業に入れる長さと向きを整えます。',
                        'base_confidence' => 0.78,
                    ],
                    [
                        'title' => '元の糸と継ぎ足す糸を重ねる',
                        'description' => '元の糸と継ぎ足す糸を重ね、結び目をsmallさく保てる位置関係へ合わせます。',
                        'base_confidence' => 0.84,
                    ],
                    [
                        'title' => 'はた結びで糸を結ぶ',
                        'description' => 'はた結びのStepsで糸を結び、ほどけにくく通りの良い結び目になるように締めます。',
                        'base_confidence' => 0.88,
                    ],
                    [
                        'title' => '結び目と糸の通りをconfirmationする',
                        'description' => '結び目のlargeきさと糸の通りをconfirmationし、引っ掛かりや緩みがないことを見直します。',
                        'base_confidence' => 0.83,
                    ],
                ];
            case 'yarn_supply_exchange':
                return [
                    [
                        'title' => '交換する糸やボビンを準備する',
                        'description' => '交換subjectの糸やボビンを手元へ準備し、供給位置へ移せる向きに整えます。',
                        'base_confidence' => 0.77,
                    ],
                    [
                        'title' => '糸を通して供給位置へセットする',
                        'description' => '糸を通糸しながら供給位置へセットし、外れや絡みが出ないように位置を合わせます。',
                        'base_confidence' => 0.84,
                    ],
                    [
                        'title' => '張力や通りを調整する',
                        'description' => '糸の張力や通りを見ながら調整し、再始動できる供給Statusに整えます。',
                        'base_confidence' => 0.81,
                    ],
                    [
                        'title' => '交換後の供給Statusをconfirmationする',
                        'description' => '交換後に糸の通り、張力、供給位置をconfirmationし、異常なく流せることを見直します。',
                        'base_confidence' => 0.79,
                    ],
                ];
            case 'machine_panel_operation':
                return [
                    [
                        'title' => '操作盤と設備Statusをconfirmationする',
                        'description' => '操作盤のdisplayと設備Statusをconfirmationし、設定変更や起動操作に入れる条subjectをそろえます。',
                        'base_confidence' => 0.76,
                    ],
                    [
                        'title' => '設定値や切り替え条subjectを合わせる',
                        'description' => '操作盤で必要な設定値や切り替え条subjectを合わせ、運転条subjectを整えます。',
                        'base_confidence' => 0.82,
                    ],
                    [
                        'title' => '起動またはStop操作を行う',
                        'description' => '設備に対して起動またはStopの操作を実行し、設定どおりにStatusを切り替えます。',
                        'base_confidence' => 0.85,
                    ],
                    [
                        'title' => 'ランプやdisplayをconfirmationする',
                        'description' => '操作後のランプやdisplayをconfirmationし、正常displayやStopStatusへ切り替わったことを見直します。',
                        'base_confidence' => 0.82,
                    ],
                ];
            case 'logistics_receiving':
                return [
                    [
                        'title' => '荷物と伝票を準備する',
                        'description' => '荷受した荷物と伝票をそろえ、照合に必要な情報をconfirmationできるよう準備します。',
                        'base_confidence' => 0.75,
                    ],
                    [
                        'title' => '数量と品番を照合する',
                        'description' => '荷物の数量と品番を伝票やlabelと照合し、受入Contentに違いがないかconfirmationします。',
                        'base_confidence' => 0.82,
                    ],
                    [
                        'title' => 'labelや伝票displayをconfirmationする',
                        'description' => 'label、ロット、伝票displayを見直し、必要な識別情報がそろっていることをconfirmationします。',
                        'base_confidence' => 0.84,
                    ],
                    [
                        'title' => '梱包や保管Statusをconfirmationする',
                        'description' => 'confirmation後に梱包や保管Statusを見直し、受入後の保管や出荷準備へつなげます。',
                        'base_confidence' => 0.78,
                    ],
                ];
            case 'retail_floor_operation':
                return [
                    [
                        'title' => '売場またはレジの準備を整える',
                        'description' => 'subject商品の配置やレジ周辺をconfirmationし、売場作業や会計に入れるStatusへ整えます。',
                        'base_confidence' => 0.75,
                    ],
                    [
                        'title' => '商品を補充または陳列する',
                        'description' => 'subject商品を売場へ補充し、見やすい向きと配置にそろえて陳列します。',
                        'base_confidence' => 0.82,
                    ],
                    [
                        'title' => '値札や売価をconfirmationする',
                        'description' => '値札、売価、商品情報をconfirmationし、displayContentに違いがないことを見直します。',
                        'base_confidence' => 0.81,
                    ],
                    [
                        'title' => '会計または棚卸resultをconfirmationする',
                        'description' => '会計resultまたは棚卸resultをconfirmationし、売場Statusや在庫反映が正しいことを見直します。',
                        'base_confidence' => 0.78,
                    ],
                ];
            case 'training_walkthrough':
                return [
                    [
                        'title' => 'subjectStepsの前提をconfirmationする',
                        'description' => 'これから実施する作業のsubject、前提条subject、準備物をconfirmationします。',
                        'base_confidence' => 0.72,
                    ],
                    [
                        'title' => '実施Stepsを順に説明する',
                        'description' => '動画内で行う操作や作業を順に追いながら、実施Stepsを説明します。',
                        'base_confidence' => 0.78,
                    ],
                    [
                        'title' => '重要ポイントをconfirmationする',
                        'description' => '失敗しやすいポイントや注意点をconfirmationし、再現しやすい形に整えます。',
                        'base_confidence' => 0.77,
                    ],
                    [
                        'title' => '完了条subjectをconfirmationする',
                        'description' => '最後に完了条subjectとconfirmation項目を見直し、Stepsの終わりを明確にします。',
                        'base_confidence' => 0.74,
                    ],
                ];
        }

        if ($videoType === 'machine_operation') {
            return [
                [
                    'title' => '設備の事前Statusをconfirmationする',
                    'description' => '設備のdisplayや周辺Statusをconfirmationし、設定や操作に入れるStatusかを見直します。',
                    'base_confidence' => 0.72,
                ],
                [
                    'title' => '設定や切り替えを行う',
                    'description' => '設備条subjectを切り替え、起動またはStopの準備を整えます。',
                    'base_confidence' => 0.76,
                ],
                [
                    'title' => '設備を操作する',
                    'description' => '設備に対して実際の操作を行い、狙った動作へ切り替えます。',
                    'base_confidence' => 0.79,
                ],
                [
                    'title' => 'displayとStatusをconfirmationする',
                    'description' => '操作後のdisplayやStatusをconfirmationし、異常なく切り替わったことを見直します。',
                    'base_confidence' => 0.74,
                ],
            ];
        }

        return [
            [
                'title' => '作業前の準備を整える',
                'description' => 'subject物と周辺Statusをconfirmationし、現場作業に入れる準備を整えます。',
                'base_confidence' => 0.70,
            ],
            [
                'title' => 'subject物をセットまたは移し替える',
                'description' => 'subject物を作業位置へ移し替え、次の操作に入れるStatusに整えます。',
                'base_confidence' => 0.74,
            ],
            [
                'title' => '主作業を行う',
                'description' => '現場の主作業を実施し、subject物や設備のStatusを切り替えます。',
                'base_confidence' => 0.78,
            ],
            [
                'title' => '作業後のStatusをconfirmationする',
                'description' => '作業後の荷姿、取り付けStatus、または設備Statusをconfirmationして完了とします。',
                'base_confidence' => 0.74,
            ],
        ];
    }

    private function buildOperationalStageTimes(array $sceneAnalysis, array $actionEvents, int $count): array
    {
        $times = [];
        foreach ($actionEvents as $event) {
            $score = floatval($event['score'] ?? 0);
            if ($score < 0.55) {
                continue;
            }
            $time = floatval($event['time'] ?? 0);
            $duplicate = false;
            foreach ($times as $picked) {
                if (abs($time - $picked) < 1.5) {
                    $duplicate = true;
                    break;
                }
            }
            if ($duplicate) {
                continue;
            }
            $times[] = $time;
            if (count($times) >= $count) {
                break;
            }
        }

        if (count($times) < $count) {
            $duration = max(8.0, floatval($sceneAnalysis['duration'] ?? 12.0));
            $fallback = [
                min(0.9, $duration * 0.06),
                min($duration * 0.32, max(1.8, $duration - 4.0)),
                min($duration * 0.60, max(4.0, $duration - 2.0)),
                min($duration * 0.86, max(6.5, $duration - 0.5)),
            ];
            foreach ($fallback as $time) {
                $duplicate = false;
                foreach ($times as $picked) {
                    if (abs($time - $picked) < 1.5) {
                        $duplicate = true;
                        break;
                    }
                }
                if (!$duplicate) {
                    $times[] = round($time, 2);
                }
                if (count($times) >= $count) {
                    break;
                }
            }
        }

        sort($times);
        return array_slice($times, 0, $count);
    }

    private function buildOperationalStep(
        float $time,
        array $blueprint,
        string $projectTitle,
        string $videoType,
        array $transcript,
        array $filteredTranscript,
        array $ocrSegments,
        array $actionEvents,
        array $sceneAnalysis,
        array $domainTerms,
        string $categoryName
    ): array {
        $speechEntries = $this->collectSegmentsInRange($filteredTranscript, $time - 1.8, $time + 2.4, 'start', 'end');
        if (empty($speechEntries)) {
            $speechEntries = $this->collectSegmentsInRange($transcript, $time - 1.8, $time + 2.4, 'start', 'end');
        }
        $ocrEntries = $this->collectSegmentsInRange($ocrSegments, $time - 1.2, $time + 2.0, 'time', 'time');
        $actionsInRange = $this->collectSegmentsInRange($actionEvents, $time - 1.0, $time + 1.8, 'time', 'time');

        $speechText = $this->joinText($speechEntries, 'text');
        $ocrText = $this->joinText($ocrEntries, 'text');
        $speechConfidence = $this->calcSpeechConfidence($speechEntries);
        $visualConfidence = $this->calcVisualConfidence($sceneAnalysis, $time - 0.8, $time + 0.8);
        $ocrConfidence = $this->calcOcrConfidence($ocrEntries);
        $actionConfidence = max(
            $this->calcActionConfidence($actionsInRange),
            min(0.92, floatval($blueprint['base_confidence'] ?? 0.72))
        );

        $speechTerms = array_slice($this->extractMeaningfulTerms($speechText), 0, 6);
        $ocrTerms = [];
        foreach ($ocrEntries as $entry) {
            foreach ((array)($entry['terms'] ?? []) as $term) {
                $value = trim(strval($term));
                if ($value !== '') {
                    $ocrTerms[] = $value;
                }
            }
        }
        $ocrTerms = array_values(array_unique(array_slice(array_merge($ocrTerms, $domainTerms), 0, 8)));
        $domainBonus = min(0.18, (count($domainTerms) * 0.018) + ($projectTitle !== '' ? 0.04 : 0.0));
        $eventTitleBonus = $this->matchOperationalEventBonus(strval($blueprint['title'] ?? ''), $actionsInRange, $categoryName);
        $categoryBonus = 0.0;
        if ($categoryName === 'machine_panel_operation') {
            $categoryBonus += 0.08;
            if ($actionConfidence >= 0.80) {
                $categoryBonus += 0.05;
            }
            if ($ocrConfidence >= 0.55 || !empty($ocrTerms)) {
                $categoryBonus += 0.03;
            }
        } elseif ($categoryName === 'machine_line_doffing') {
            $categoryBonus += 0.07;
            if ($actionConfidence >= 0.76) {
                $categoryBonus += 0.05;
            }
            if ($visualConfidence >= 0.40) {
                $categoryBonus += 0.03;
            }
        } elseif ($categoryName === 'hegi_transport') {
            $categoryBonus += 0.06;
            if ($actionConfidence >= 0.78) {
                $categoryBonus += 0.05;
            }
        } elseif ($categoryName === 'yarn_knotting') {
            $categoryBonus += 0.08;
            if ($speechConfidence >= 0.40 || $ocrConfidence >= 0.45) {
                $categoryBonus += 0.05;
            }
        } elseif ($categoryName === 'logistics_receiving') {
            $categoryBonus += 0.06;
            if ($ocrConfidence >= 0.40 || $speechConfidence >= 0.35) {
                $categoryBonus += 0.04;
            }
        }
        $finalConfidence = min(
            0.98,
            $this->calcFinalConfidence($videoType, $speechConfidence, $visualConfidence, $ocrConfidence, $actionConfidence) + $domainBonus + $eventTitleBonus + $categoryBonus
        );

        return [
            'step_time' => round(max(0.0, $time), 2),
            'title' => strval($blueprint['title'] ?? ''),
            'description' => strval($blueprint['description'] ?? ''),
            'step_text' => strval($blueprint['title'] ?? '') . '：' . strval($blueprint['description'] ?? ''),
            'requires_review' => $finalConfidence < $this->getMainStepThreshold($videoType) ? 1 : 0,
            'confidence' => round($finalConfidence, 3),
            'speech_confidence' => round($speechConfidence, 3),
            'visual_confidence' => round($visualConfidence, 3),
            'ocr_confidence' => round($ocrConfidence, 3),
            'action_confidence' => round($actionConfidence, 3),
            'source_mode' => $this->inferSourceMode($speechConfidence, $visualConfidence, $ocrConfidence, 'mixed'),
            'video_type' => $videoType,
            'thumbnail_path' => $this->pickThumbnailPath($sceneAnalysis, $time),
            'evidence' => [
                'domain_category' => $categoryName,
                'ocr_terms' => $ocrTerms,
                'screen_state' => $categoryName,
                'visual_events' => array_values(array_unique(array_map(static function (array $event): string {
                    return strval($event['type'] ?? 'state_change');
                }, $actionsInRange))),
                'speech_terms' => $speechTerms,
                'ocr' => $this->truncate($ocrText, 90),
                'speech' => $this->truncate($speechText, 90),
                'project_title' => $projectTitle
            ]
        ];
    }

    private function matchOperationalEventBonus(string $title, array $actionsInRange, string $categoryName): float
    {
        $joined = mb_strtolower($title . ' ' . $categoryName, 'UTF-8');
        $bonus = 0.0;
        foreach ($actionsInRange as $event) {
            $type = mb_strtolower(strval($event['type'] ?? ''), 'UTF-8');
            if ($type === '') {
                continue;
            }
            if ((mb_strpos($joined, 'confirmation', 0, 'UTF-8') !== false || mb_strpos($joined, 'check', 0, 'UTF-8') !== false)
                && (mb_strpos($type, 'check', 0, 'UTF-8') !== false || mb_strpos($type, 'indicator', 0, 'UTF-8') !== false)) {
                $bonus += 0.03;
            }
            if ((mb_strpos($joined, '取り外す', 0, 'UTF-8') !== false || mb_strpos($joined, '回収', 0, 'UTF-8') !== false)
                && (mb_strpos($type, 'remove', 0, 'UTF-8') !== false || mb_strpos($type, 'doffing', 0, 'UTF-8') !== false)) {
                $bonus += 0.05;
            }
            if ((mb_strpos($joined, '移動', 0, 'UTF-8') !== false || mb_strpos($joined, '搬送', 0, 'UTF-8') !== false || mb_strpos($joined, '載せる', 0, 'UTF-8') !== false)
                && (mb_strpos($type, 'move', 0, 'UTF-8') !== false || mb_strpos($type, 'transport', 0, 'UTF-8') !== false || mb_strpos($type, 'load', 0, 'UTF-8') !== false)) {
                $bonus += 0.05;
            }
            if ((mb_strpos($joined, '起動', 0, 'UTF-8') !== false || mb_strpos($joined, 'Stop', 0, 'UTF-8') !== false)
                && (mb_strpos($type, 'start', 0, 'UTF-8') !== false || mb_strpos($type, 'stop', 0, 'UTF-8') !== false)) {
                $bonus += 0.05;
            }
            if ((mb_strpos($joined, '設定', 0, 'UTF-8') !== false)
                && (mb_strpos($type, 'setting', 0, 'UTF-8') !== false || mb_strpos($type, 'panel', 0, 'UTF-8') !== false)) {
                $bonus += 0.04;
            }
            if ((mb_strpos($joined, '結ぶ', 0, 'UTF-8') !== false)
                && (mb_strpos($type, 'tie', 0, 'UTF-8') !== false || mb_strpos($type, 'overlap', 0, 'UTF-8') !== false)) {
                $bonus += 0.05;
            }
        }
        return min(0.12, $bonus);
    }

    private function buildSubtitleCandidates(array $transcript): array
    {
        $subtitleCandidates = [];
        foreach ($transcript as $segment) {
            $text = trim(strval($segment['text'] ?? ''));
            if ($text === '') {
                continue;
            }

            $subtitleCandidates[] = [
                'start' => round(max(0.0, floatval($segment['start'] ?? 0)), 3),
                'end' => round(max(0.2, floatval($segment['end'] ?? (($segment['start'] ?? 0) + 0.4))), 3),
                'text' => $this->normalizeSentence($text)
            ];
        }
        return $subtitleCandidates;
    }

    private function buildDesktopContextTerms(array $payload, array $transcript, array $ocrSegments, string $projectTitle): array
    {
        $texts = [$projectTitle];
        $texts[] = $this->joinText($transcript, 'text');
        $texts[] = $this->joinText($ocrSegments, 'text');
        $texts[] = $this->joinText(is_array($payload['existing_subtitles'] ?? null) ? $payload['existing_subtitles'] : [], 'text');

        $joined = trim(implode(' ', array_filter($texts, static function ($value): bool {
            return trim(strval($value)) !== '';
        })));

        if ($joined === '') {
            return [];
        }

        $scores = [];
        foreach ($this->desktopUiLexicon as $term) {
            if (mb_strpos($joined, $term, 0, 'UTF-8') !== false) {
                $scores[$term] = ($scores[$term] ?? 0) + 2;
            }
        }

        foreach ($this->extractMeaningfulTerms($joined) as $term) {
            if (mb_strlen($term, 'UTF-8') < 2) {
                continue;
            }
            if (preg_match('/^[0-9]+$/', $term) === 1) {
                continue;
            }
            if (preg_match('/[\\p{Han}\\p{Hiragana}\\p{Katakana}]/u', $term) !== 1) {
                continue;
            }
            $scores[$term] = ($scores[$term] ?? 0) + 1;
        }

        arsort($scores);
        $terms = array_keys($scores);
        $terms = array_values(array_filter($terms, static function ($term): bool {
            $value = trim(strval($term));
            return $value !== '' && mb_strlen($value, 'UTF-8') >= 2;
        }));
        return array_slice($terms, 0, 10);
    }

    private function extractMeaningfulTerms(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $tokens = preg_split('/[^\\p{L}\\p{N}]+/u', $text) ?: [];
        $stop = ['する', 'します', 'です', 'ます', 'こと', 'これ', 'それ', 'ため', '画面', 'subject'];
        $terms = [];
        foreach ($tokens as $token) {
            $term = trim(strval($token));
            if ($term === '') {
                continue;
            }
            if (in_array($term, $stop, true)) {
                continue;
            }
            $terms[] = $term;
        }
        return $terms;
    }

    private function normalizeSentence(string $value): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $value));
        return trim(strval($text));
    }

    private function truncate(string $value, int $maxLen): string
    {
        $text = trim($value);
        if ($text === '') {
            return '';
        }
        if (mb_strlen($text, 'UTF-8') <= $maxLen) {
            return $text;
        }
        return mb_substr($text, 0, $maxLen, 'UTF-8') . '…';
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

    private function isGenericTitle(string $text): bool
    {
        foreach ($this->genericTitlePatterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }
        return false;
    }
}
