<?php

require_once __DIR__ . '/DomainVideoLexicon.php';

class SubtitleCorrectionService
{
    private $boilerplatePatterns = [
        '/ご視聴ありがとうございました/u',
        '/ご覧いただきありがとうございました/u',
        '/Subtitlesをご覧いただきありがとうございました/u',
        '/Subtitlesをご覧いただきありがとうございます/u',
        '/以上です/u',
        '/よろしくお願いします/u',
        '/それでは失礼します/u',
        '/参考になれば幸いです/u'
    ];

    public function generate(array $context): array
    {
        $projectTitle = trim(strval($context['project_title'] ?? ''));
        $videoType = trim(strval($context['video_type'] ?? 'mixed'));
        $companyProfile = trim(strval($context['company_profile'] ?? ''));
        $domainCategory = trim(strval($context['domain_category'] ?? ''));
        $transcript = is_array($context['transcript_segments'] ?? null) ? $context['transcript_segments'] : [];
        $existingSubtitles = is_array($context['existing_subtitles'] ?? null) ? $context['existing_subtitles'] : [];
        $ocrSegments = is_array($context['ocr_segments'] ?? null) ? $context['ocr_segments'] : [];
        $steps = is_array($context['main_steps'] ?? null) ? $context['main_steps'] : [];
        $domainTerms = array_values((array)($context['domain_terms'] ?? []));
        $contextTerms = DomainVideoLexicon::buildContextTerms($projectTitle, array_merge(
            array_map(static function (array $segment): string {
                return strval($segment['text'] ?? '');
            }, $transcript),
            array_map(static function (array $segment): string {
                return strval($segment['text'] ?? $segment['subtitle_text'] ?? '');
            }, $existingSubtitles),
            array_map(static function (array $segment): string {
                return strval($segment['text'] ?? '');
            }, $ocrSegments)
        ), $companyProfile);
        $contextTerms = array_values(array_unique(array_merge($contextTerms, $domainTerms)));

        $candidates = [];
        foreach ($transcript as $index => $segment) {
            $raw = trim(strval($segment['text'] ?? ''));
            if ($raw === '' || $this->isBoilerplate($raw)) {
                continue;
            }

            $start = round(max(0.0, floatval($segment['start'] ?? 0.0)), 3);
            $end = round(max($start + 0.4, floatval($segment['end'] ?? ($start + 1.4))), 3);
            $normalized = $this->normalizeTranscript($raw, $contextTerms);
            $aligned = $this->alignToStep($start, $end, $steps);
            $ocrTerms = $this->collectOcrTerms($ocrSegments, $start, $end);
            $mergedTerms = array_values(array_unique(array_merge(
                DomainVideoLexicon::extractMatchedTerms($normalized),
                $ocrTerms,
                $aligned['step_terms']
            )));
            $manualStyle = $this->buildManualStyleSubtitle($normalized, $mergedTerms, $videoType, $domainCategory, $aligned);

            $candidates[] = [
                'start' => $start,
                'end' => $end,
                'text' => $manualStyle !== '' ? $manualStyle : $normalized,
                'raw_transcript' => $raw,
                'normalized_transcript' => $normalized,
                'domain_corrected_transcript' => $this->injectPreferredTerms($normalized, $mergedTerms),
                'manual_style_subtitle' => $manualStyle !== '' ? $manualStyle : $normalized,
                'speaker_action_alignment' => [
                    'aligned_step_index' => $aligned['step_index'],
                    'aligned_step_title' => $aligned['step_title'],
                    'screen_or_stage' => $aligned['screen_or_stage']
                ],
                'confidence' => round($this->calcConfidence($segment, $ocrTerms, $aligned), 3),
                'evidence' => [
                    'ocr_terms' => $ocrTerms,
                    'domain_terms' => $mergedTerms,
                    'company_profile' => $companyProfile,
                    'domain_category' => $domainCategory
                ]
            ];
        }

        if (empty($candidates) && !empty($existingSubtitles)) {
            foreach ($existingSubtitles as $index => $segment) {
                $raw = trim(strval($segment['text'] ?? $segment['subtitle_text'] ?? ''));
                if ($raw === '' || $this->isBoilerplate($raw)) {
                    continue;
                }
                $start = round(max(0.0, floatval($segment['start'] ?? $segment['start_time'] ?? 0.0)), 3);
                $end = round(max($start + 0.4, floatval($segment['end'] ?? $segment['end_time'] ?? ($start + 1.4))), 3);
                $normalized = $this->normalizeTranscript($raw, $contextTerms);
                $aligned = $this->alignToStep($start, $end, $steps);
                $candidates[] = [
                    'start' => $start,
                    'end' => $end,
                    'text' => $normalized,
                    'raw_transcript' => $raw,
                    'normalized_transcript' => $normalized,
                    'domain_corrected_transcript' => $normalized,
                    'manual_style_subtitle' => $this->buildManualStyleSubtitle($normalized, $contextTerms, $videoType, $domainCategory, $aligned),
                    'speaker_action_alignment' => [
                        'aligned_step_index' => $aligned['step_index'],
                        'aligned_step_title' => $aligned['step_title'],
                        'screen_or_stage' => $aligned['screen_or_stage']
                    ],
                    'confidence' => 0.62,
                    'evidence' => [
                        'source' => 'existing_subtitles',
                        'company_profile' => $companyProfile,
                        'domain_category' => $domainCategory
                    ]
                ];
            }
        }

        if (!empty($candidates)) {
            $candidates = array_values(array_filter($candidates, function (array $candidate): bool {
                $text = trim(strval($candidate['text'] ?? $candidate['manual_style_subtitle'] ?? ''));
                return $text !== '' && !$this->isBoilerplate($text);
            }));
        }

        if (empty($candidates) && !empty($steps)) {
            foreach ($steps as $index => $step) {
                $start = round(max(0.0, floatval($step['step_time'] ?? 0.0)), 3);
                $end = round($start + 2.4, 3);
                $text = $this->buildStepSummarySubtitle($step, $videoType, $domainCategory);
                $candidates[] = [
                    'start' => $start,
                    'end' => $end,
                    'text' => $text,
                    'raw_transcript' => '',
                    'normalized_transcript' => $text,
                    'domain_corrected_transcript' => $text,
                    'manual_style_subtitle' => $text,
                    'speaker_action_alignment' => [
                        'aligned_step_index' => $index,
                        'aligned_step_title' => strval($step['title'] ?? ''),
                        'screen_or_stage' => strval($step['evidence']['screen_state'] ?? $domainCategory)
                    ],
                    'confidence' => round(max(0.58, floatval($step['confidence'] ?? 0.6) - 0.04), 3),
                    'evidence' => [
                        'source' => 'step_fallback',
                        'ocr_terms' => array_values((array)($step['evidence']['ocr_terms'] ?? [])),
                        'domain_terms' => DomainVideoLexicon::extractMatchedTerms(strval($step['title'] ?? '') . ' ' . strval($step['description'] ?? '')),
                        'company_profile' => $companyProfile,
                        'domain_category' => $domainCategory
                    ]
                ];
            }
        }

        $candidates = $this->mergeAdjacentCandidates($candidates);

        return [
            'subtitle_candidates' => $candidates,
            'count' => count($candidates)
        ];
    }

    private function normalizeTranscript(string $text, array $contextTerms): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $text));
        $value = preg_replace('/^(えーと|えっと|あのー?|そのー?|はい|では|それでは)\s*/u', '', strval($value));
        $value = DomainVideoLexicon::normalizeText(strval($value), $contextTerms);
        $value = preg_replace('/([。．]){2,}/u', '。', strval($value));
        return trim(strval($value));
    }

    private function collectOcrTerms(array $ocrSegments, float $start, float $end): array
    {
        $terms = [];
        foreach ($ocrSegments as $segment) {
            $time = floatval($segment['time'] ?? 0.0);
            if ($time < ($start - 0.8) || $time > ($end + 0.8)) {
                continue;
            }
            foreach ((array)($segment['terms'] ?? []) as $term) {
                $term = trim(strval($term));
                if ($term !== '') {
                    $terms[] = $term;
                }
            }
        }
        return array_values(array_unique($terms));
    }

    private function alignToStep(float $start, float $end, array $steps): array
    {
        $mid = ($start + $end) / 2.0;
        $bestIndex = -1;
        $bestDelta = null;
        $bestStep = [];
        foreach (array_values($steps) as $index => $step) {
            $time = floatval($step['step_time'] ?? 0.0);
            $delta = abs($time - $mid);
            if ($bestDelta === null || $delta < $bestDelta) {
                $bestDelta = $delta;
                $bestIndex = $index;
                $bestStep = $step;
            }
        }

        return [
            'step_index' => $bestIndex,
            'step_title' => strval($bestStep['title'] ?? ''),
            'screen_or_stage' => strval($bestStep['evidence']['screen_state'] ?? ''),
            'step_terms' => array_values((array)($bestStep['evidence']['ocr_terms'] ?? [])),
            'step' => $bestStep
        ];
    }

    private function buildManualStyleSubtitle(string $normalized, array $terms, string $videoType, string $domainCategory, array $aligned): string
    {
        $text = trim($normalized);
        if ($text === '') {
            return '';
        }

        $stepTitle = trim(strval($aligned['step_title'] ?? ''));
        if ($stepTitle !== '' && !$this->sharesMeaningfulTerm($text, $stepTitle)) {
            $text = $stepTitle . '。' . $text;
        }

        if ($videoType === 'desktop_operation' && !empty($terms)) {
            $focus = strval($terms[0]);
            if ($focus !== '' && mb_strpos($text, $focus, 0, 'UTF-8') === false && mb_strpos($stepTitle, $focus, 0, 'UTF-8') !== false) {
                $text = $focus . 'に関する操作を行います。';
            }
        }

        if (in_array($videoType, ['field_work', 'machine_operation', 'logistics_operation', 'retail_operation'], true)
            && $stepTitle !== ''
            && mb_strlen($text, 'UTF-8') < 10) {
            $text = $stepTitle . '。';
        }

        return trim($text);
    }

    private function buildStepSummarySubtitle(array $step, string $videoType, string $domainCategory): string
    {
        $title = trim(strval($step['title'] ?? ''));
        $description = trim(strval($step['description'] ?? ''));
        if ($description === '') {
            return $title;
        }
        if ($videoType === 'desktop_operation') {
            return $title . '。' . $this->shortenSentence($description, 34);
        }
        if ($domainCategory !== '') {
            return $title . '。' . $this->shortenSentence($description, 36);
        }
        return $title;
    }

    private function injectPreferredTerms(string $text, array $terms): string
    {
        $value = $text;
        foreach ($terms as $term) {
            $term = trim(strval($term));
            if ($term === '') {
                continue;
            }
            if (mb_strpos($value, $term, 0, 'UTF-8') !== false) {
                return $value;
            }
        }
        return $value;
    }

    private function calcConfidence(array $segment, array $ocrTerms, array $aligned): float
    {
        $base = 0.58;
        $base += min(0.16, count($ocrTerms) * 0.02);
        if (trim(strval($aligned['step_title'] ?? '')) !== '') {
            $base += 0.08;
        }
        $duration = max(0.0, floatval($segment['end'] ?? 0.0) - floatval($segment['start'] ?? 0.0));
        if ($duration >= 1.2) {
            $base += 0.05;
        }
        return min(0.94, $base);
    }

    private function mergeAdjacentCandidates(array $candidates): array
    {
        if (empty($candidates)) {
            return [];
        }

        usort($candidates, static function (array $a, array $b): int {
            return floatval($a['start'] ?? 0.0) <=> floatval($b['start'] ?? 0.0);
        });

        $merged = [];
        foreach ($candidates as $candidate) {
            if (empty($merged)) {
                $merged[] = $candidate;
                continue;
            }

            $lastIndex = count($merged) - 1;
            $last = $merged[$lastIndex];
            $lastText = trim(strval($last['manual_style_subtitle'] ?? $last['text'] ?? ''));
            $currentText = trim(strval($candidate['manual_style_subtitle'] ?? $candidate['text'] ?? ''));
            $gap = floatval($candidate['start'] ?? 0.0) - floatval($last['end'] ?? 0.0);
            if ($gap <= 0.7 && $lastText === $currentText) {
                $merged[$lastIndex]['end'] = round(max(floatval($last['end'] ?? 0.0), floatval($candidate['end'] ?? 0.0)), 3);
                $merged[$lastIndex]['confidence'] = round(max(floatval($last['confidence'] ?? 0.0), floatval($candidate['confidence'] ?? 0.0)), 3);
                continue;
            }
            $merged[] = $candidate;
        }

        return $merged;
    }

    private function shortenSentence(string $text, int $limit): string
    {
        $value = trim($text);
        if (mb_strlen($value, 'UTF-8') <= $limit) {
            return $value;
        }
        return trim(mb_substr($value, 0, $limit, 'UTF-8')) . '...';
    }

    private function sharesMeaningfulTerm(string $left, string $right): bool
    {
        $leftTerms = DomainVideoLexicon::extractMatchedTerms($left);
        $rightTerms = DomainVideoLexicon::extractMatchedTerms($right);
        return !empty(array_intersect($leftTerms, $rightTerms));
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
