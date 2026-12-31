<?php

require_once __DIR__ . '/DomainVideoLexicon.php';

class VideoTypeClassifierService
{
    private $desktopKeywords = [
        '画面', '一覧', 'Menu', 'フォーム', '入力', '選択', '検索', 'Save', '登録', 'ログイン', 'タブ', 'ブラウザ',
        '受入', '記録', '郵便物', '荷物', '台帳', 'Edit', 'update', '履歴',
        'click', 'menu', 'screen', 'save', 'submit', 'form', 'window', 'button', 'setting', 'record'
    ];

    private $fieldKeywords = [
        '準備', '部材', '所定位置', '取り付け', '固定', '治具', '梱包', '出荷', '搬送', '安全帯', '玉揚げ', '移動', '上段', '下段', 'ヘギ', 'assembly',
        'パレット', '荷姿', '開梱', '組立', '現場',
        'assemble', 'pack', 'inspection', 'safety', 'mount', 'attach'
    ];

    private $machineKeywords = [
        '機械', '設備', '操作盤', 'パネル', 'スイッチ', 'レバー', '起動', 'Stop', '運転', '異常', '復帰', 'ランプ',
        'panel', 'switch', 'lever', 'start', 'stop', 'alarm', 'machine', '設備', '運搬', 'フォークリフト'
    ];

    private $lectureKeywords = [
        '説明', 'Explanation', 'ポイント', '資料', '講義', 'トピック', 'まとめ', '注意点',
        'explain', 'overview', 'topic', 'summary', 'lecture'
    ];

    private $logisticsKeywords = [
        '荷受', '入荷', '出荷', '梱包', '検品', '伝票', 'label', '数量', '送り状', '積み込み', '在庫', 'パレット',
        '搬送', '台車', '荷姿', 'ケース', '箱', 'ロット'
    ];

    private $retailKeywords = [
        'レジ', '品出し', '値札', '棚卸', '陳列', '発注', '入庫', '会計', '包装', '接客', '売価'
    ];

    public function classify(array $context): array
    {
        $transcriptText = $this->collectText($context['transcript_segments'] ?? [], 'text');
        $ocrText = $this->collectText($context['ocr_segments'] ?? [], 'text');
        $subtitleText = $this->collectText($context['existing_subtitles'] ?? [], 'text');
        $projectTitle = trim(strval($context['project_title'] ?? ''));
        $domainTerms = is_array($context['domain_terms'] ?? null) ? $context['domain_terms'] : [];
        $companyProfile = trim(strval($context['company_profile'] ?? ''));
        $joined = mb_strtolower(trim($transcriptText . ' ' . $ocrText . ' ' . $subtitleText . ' ' . $projectTitle), 'UTF-8');

        $motion = floatval($context['motion_score'] ?? 0);
        $ocrDensity = floatval($context['ocr_density'] ?? 0);
        $uiDensity = floatval($context['ui_density'] ?? 0);
        $textDensity = floatval($context['text_density'] ?? 0);
        $subtitleCount = intval($context['subtitle_count'] ?? 0);
        $speechCount = intval($context['speech_count'] ?? 0);
        $domainText = trim($projectTitle . ' ' . implode(' ', $domainTerms) . ' ' . $transcriptText . ' ' . $ocrText . ' ' . $subtitleText);
        if ($companyProfile === '') {
            $companyProfile = DomainVideoLexicon::detectCompanyProfile($projectTitle, [$transcriptText, $ocrText, $subtitleText, implode(' ', $domainTerms)]);
        }

        $category = DomainVideoLexicon::detectCategory('mixed', $projectTitle, [$domainText]);
        $profileConfig = $companyProfile !== '' ? DomainVideoLexicon::getProfile($companyProfile) : [];

        $scores = [
            'desktop_operation' => $this->keywordScore($joined, $this->desktopKeywords),
            'field_work' => $this->keywordScore($joined, $this->fieldKeywords),
            'machine_operation' => $this->keywordScore($joined, $this->machineKeywords),
            'logistics_operation' => $this->keywordScore($joined, $this->logisticsKeywords),
            'retail_operation' => $this->keywordScore($joined, $this->retailKeywords),
            'lecture_or_training' => $this->keywordScore($joined, $this->lectureKeywords),
            'subtitle_driven' => 0.0,
            'unknown_but_generalizable' => 0.18,
            'mixed' => 0.0
        ];

        if ($motion < 0.30 && $ocrDensity > 0.45) {
            $scores['desktop_operation'] += 1.0;
        }
        if ($uiDensity > 0.18 && $textDensity > 0.12) {
            $scores['desktop_operation'] += 0.9;
            $scores['field_work'] = max(0.0, $scores['field_work'] - 0.25);
        }
        if ($uiDensity > 0.24 && $ocrDensity > 0.20) {
            $scores['desktop_operation'] += 0.8;
            $scores['machine_operation'] += 0.2;
        }
        if ($motion < 0.24 && $ocrDensity > 0.58) {
            $scores['desktop_operation'] += 0.9;
            $scores['field_work'] = max(0.0, $scores['field_work'] - 0.35);
        }
        if ($motion > 0.35 && $ocrDensity < 0.25) {
            $scores['field_work'] += 0.8;
        }
        if ($motion > 0.40 && $ocrDensity < 0.20) {
            $scores['field_work'] += 0.6;
            $scores['desktop_operation'] = max(0.0, $scores['desktop_operation'] - 0.2);
        }
        if ($motion >= 0.2 && $motion <= 0.45 && $ocrDensity >= 0.2) {
            $scores['machine_operation'] += 0.6;
        }
        if ($motion > 0.28 && $ocrDensity >= 0.12 && $this->containsAny($joined, $this->logisticsKeywords)) {
            $scores['logistics_operation'] += 0.9;
            $scores['field_work'] += 0.25;
        }
        if ($ocrDensity >= 0.24 && $this->containsAny($joined, $this->retailKeywords)) {
            $scores['retail_operation'] += 0.8;
            $scores['desktop_operation'] += 0.2;
        }
        if ($speechCount > 6 && $motion < 0.2) {
            $scores['lecture_or_training'] += 0.6;
        }
        if ($speechCount <= 2 && $ocrDensity >= 0.55) {
            $scores['desktop_operation'] += 0.4;
        }
        if ($this->containsAny($joined, ['一覧', '入力', 'Save', '登録', 'update', 'Edit', 'Menu', 'ボタン'])) {
            $scores['desktop_operation'] += 0.5;
        }
        if (!empty($domainTerms)) {
            $scores['field_work'] += min(1.0, count($domainTerms) * 0.12);
            $scores['logistics_operation'] += min(0.8, count(array_intersect($domainTerms, $this->logisticsKeywords)) * 0.18);
        }
        if (strval($category['preferred_video_type'] ?? '') === 'machine_operation') {
            $scores['machine_operation'] += max(0.75, floatval($category['score'] ?? 0) * 0.48);
        } elseif (strval($category['preferred_video_type'] ?? '') === 'field_work') {
            $scores['field_work'] += max(0.7, floatval($category['score'] ?? 0) * 0.46);
        } elseif (strval($category['preferred_video_type'] ?? '') === 'logistics_operation') {
            $scores['logistics_operation'] += max(0.7, floatval($category['score'] ?? 0) * 0.44);
        } elseif (strval($category['preferred_video_type'] ?? '') === 'retail_operation') {
            $scores['retail_operation'] += max(0.45, floatval($category['score'] ?? 0) * 0.34);
        } elseif (strval($category['preferred_video_type'] ?? '') === 'lecture_or_training') {
            $scores['lecture_or_training'] += max(0.45, floatval($category['score'] ?? 0) * 0.32);
        }
        if (strval($category['category'] ?? '') === 'yarn_knotting') {
            $scores['lecture_or_training'] += 0.25;
            $scores['field_work'] += 0.35;
        }
        if (strval($category['category'] ?? '') === 'logistics_receiving') {
            $scores['logistics_operation'] += 0.45;
        }
        if (strval($category['category'] ?? '') === 'retail_floor_operation') {
            $scores['retail_operation'] += 0.45;
        }

        if ($subtitleCount >= 8 && $speechCount <= 1) {
            $scores['subtitle_driven'] += 1.2;
        } elseif ($subtitleCount >= 5) {
            $scores['subtitle_driven'] += 0.5;
        }

        $lowerTitle = mb_strtolower($projectTitle, 'UTF-8');
        if ($lowerTitle !== '') {
            if ($this->containsAny($lowerTitle, ['assembly', '玉揚げ', '上段', '下段', '移動', '搬送', '梱包', '部材', '治具', '組立'])) {
                $scores['field_work'] += 1.4;
            }
            if ($this->containsAny($lowerTitle, ['荷受', '入荷', '出荷', '検品', '梱包', 'label', '伝票', '搬送', '台車'])) {
                $scores['logistics_operation'] += 1.3;
            }
            if ($this->containsAny($lowerTitle, ['操作', '設備', '起動', 'Stop', '点検', '機械'])) {
                $scores['machine_operation'] += 1.2;
            }
            if ($this->containsAny($lowerTitle, ['システム', '登録', '入力', '印刷', 'qr', '画面', '受入', '記録', '一覧', '荷物', '郵便物'])) {
                $scores['desktop_operation'] += 1.1;
            }
            if ($this->containsAny($lowerTitle, ['レジ', '品出し', '値札', '棚卸', '陳列', '会計'])) {
                $scores['retail_operation'] += 1.2;
            }
            if ($this->containsAny($lowerTitle, ['Help', '基本操作', '使い方', '説明'])) {
                $scores['lecture_or_training'] += 2.0;
                $scores['desktop_operation'] = max(0.0, $scores['desktop_operation'] - 0.3);
            }
        }

        if (!empty($profileConfig)) {
            foreach ((array)($profileConfig['priority_video_types'] ?? []) as $index => $type) {
                $type = strval($type);
                if (!array_key_exists($type, $scores)) {
                    continue;
                }
                $scores[$type] += max(0.25, 0.55 - ($index * 0.08));
            }
        }

        arsort($scores);
        $types = array_keys($scores);
        $top = $types[0] ?? 'mixed';
        $second = $types[1] ?? 'mixed';
        $topScore = floatval($scores[$top] ?? 0);
        $secondScore = floatval($scores[$second] ?? 0);
        $categoryScore = floatval($category['score'] ?? 0.0);
        $preferredType = strval($category['preferred_video_type'] ?? '');

        if ($topScore <= 0.35) {
            $videoType = 'mixed';
            $confidence = 0.35;
        } elseif ($preferredType !== '' && $categoryScore >= 1.0 && ($top === 'mixed' || ($topScore - $secondScore) < 0.35)) {
            $videoType = $preferredType;
            $confidence = max(0.62, min(0.94, 0.58 + ($categoryScore * 0.08)));
        } elseif (($topScore - $secondScore) < 0.35 && $top !== 'subtitle_driven') {
            $videoType = 'mixed';
            $confidence = max(0.45, min(0.86, 0.55 + (($topScore - $secondScore) * 0.3)));
        } else {
            $videoType = $top;
            $confidence = max(0.45, min(0.96, 0.52 + ($topScore * 0.12)));
        }

        $analysisMode = $this->inferAnalysisMode($speechCount, $motion, $ocrDensity);

        $reasons = [
            sprintf('speech_count=%d', $speechCount),
            sprintf('subtitle_count=%d', $subtitleCount),
            sprintf('motion_score=%.3f', $motion),
            sprintf('ocr_density=%.3f', $ocrDensity),
            sprintf('ui_density=%.3f', $uiDensity),
            sprintf('text_density=%.3f', $textDensity),
            sprintf('domain_category=%s:%.2f', strval($category['category'] ?? ''), floatval($category['score'] ?? 0)),
            sprintf('top_scores=%s:%.2f,%s:%.2f', $top, $topScore, $second, $secondScore)
        ];

        return [
            'video_type' => $videoType,
            'confidence' => round($confidence, 3),
            'analysis_mode' => $analysisMode,
            'domain_category' => strval($category['category'] ?? ''),
            'domain_terms' => array_values(array_unique(array_merge($domainTerms, (array)($category['matched_terms'] ?? [])))),
            'company_profile' => $companyProfile,
            'scores' => array_map(static function ($value) {
                return round(floatval($value), 3);
            }, $scores),
            'reasons' => $reasons
        ];
    }

    private function collectText(array $rows, string $field): string
    {
        $texts = [];
        foreach ($rows as $row) {
            $value = trim(strval($row[$field] ?? $row['subtitle_text'] ?? ''));
            if ($value !== '') {
                $texts[] = $value;
            }
        }
        return implode(' ', $texts);
    }

    private function keywordScore(string $text, array $keywords): float
    {
        if ($text === '') {
            return 0.0;
        }

        $score = 0.0;
        foreach ($keywords as $keyword) {
            if (mb_strpos($text, mb_strtolower($keyword, 'UTF-8'), 0, 'UTF-8') !== false) {
                $score += 0.24;
            }
        }

        return min(4.0, $score);
    }

    private function containsAny(string $text, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (mb_strpos($text, mb_strtolower($needle, 'UTF-8'), 0, 'UTF-8') !== false) {
                return true;
            }
        }
        return false;
    }

    private function inferAnalysisMode(int $speechCount, float $motion, float $ocrDensity): string
    {
        $audioWeight = min(1.0, $speechCount / 8.0);
        $screenWeight = min(1.0, ($ocrDensity * 0.65) + ($motion * 0.35));

        if ($audioWeight >= ($screenWeight + 0.18)) {
            return 'audio_driven';
        }
        if ($screenWeight >= ($audioWeight + 0.18)) {
            return 'screen_driven';
        }
        return 'mixed';
    }
}
