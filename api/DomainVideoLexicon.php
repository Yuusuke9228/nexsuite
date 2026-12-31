<?php

class DomainVideoLexicon
{
    private static $cachedLexicon = null;
    private static $cachedProfiles = null;
    private static $cachedReferenceVocabulary = null;

    public static function getLexicon(): array
    {
        if (self::$cachedLexicon !== null) {
            return self::$cachedLexicon;
        }

        $default = [
            'process_terms' => [
                '検品', '撚糸', '加工', '整経', '仕上げ', '織', '糸染', '染color', '巻き取り', '供給', '通糸', '糸替え',
                '仕掛け', '段取り', '結び', '糸結び', 'はた結び', '玉揚げ', 'ビーム', 'ワーパー', 'チーズ', 'ボビン',
                '管', 'ロット', '品番', 'color番', '張力', 'テンション', '回転', '停台', '再始動', '清掃', '点検',
                '保全', '給油', 'ヘギ', '荷受', '入荷', '出荷', '伝票', 'label', '数量', '検品', '梱包', '在庫',
                '送り状', 'レジ', '品出し', '値札', '棚卸', '陳列', '発注', '入庫', '会計'
            ],
            'action_terms' => [
                '準備する', '取り出す', '持ち込む', '取り付ける', '通す', '結ぶ', '固定する', '張る', '調整する',
                '切り替える', '起動する', 'Stopする', 'confirmationする', '点検する', '記録する', '検品する', '梱包する',
                '搬送する', '交換する', '外す', '巻き直す', 'つなぐ', 'そろえる', '合わせる', '積む', '載せる',
                '回収する', '取り外す', '移動する', '品出しする', '陳列する', '棚卸する', '会計する', '包装する'
            ],
            'quality_terms' => [
                '毛羽', '切れ', '緩み', '張力', '結び目', '汚れ', '異常音', 'ランプ', 'Error', '正常',
                '危険', '巻き込み', 'Stopconfirmation', '安全confirmation', '品質confirmation', '外観confirmation', '取り残し', '積載Status',
                'displayconfirmation', '数量confirmation', '在庫confirmation', '賞味期限', '売価'
            ],
            'categories' => [
                'machine_line_doffing' => [
                    'preferred_video_type' => 'machine_operation',
                    'terms' => ['assembly', '玉揚げ', 'たまあげ', '上段', '下段', 'ボビン', 'チーズ', '回収', '機台'],
                    'templates' => [
                        '機台の回収位置をconfirmationする',
                        '玉を回収ケースへ取り外す',
                        '回収ケースを搬送位置へ整える',
                        '取り残しと機台Statusをconfirmationする'
                    ]
                ],
                'hegi_transport' => [
                    'preferred_video_type' => 'logistics_operation',
                    'terms' => ['ヘギ', '移動', '搬送', '積む', '台車', '荷姿'],
                    'templates' => [
                        'ヘギを移動しやすい向きにそろえる',
                        'ヘギを台車または搬送位置へ載せる',
                        'ヘギを次工程へ移動する',
                        '移動後の荷姿をconfirmationする'
                    ]
                ],
                'yarn_knotting' => [
                    'preferred_video_type' => 'field_work',
                    'terms' => ['はた結び', '旗結び', '機結び', '糸結び', '結び目', '元の糸', '継ぎ足す糸', '糸'],
                    'templates' => [
                        '元の糸と継ぎ足す糸を準備する',
                        '元の糸と継ぎ足す糸を重ねる',
                        'はた結びで糸を結ぶ',
                        '結び目と糸の通りをconfirmationする'
                    ]
                ],
                'yarn_supply_exchange' => [
                    'preferred_video_type' => 'field_work',
                    'terms' => ['糸替え', '供給', 'ボビン', '管', 'チーズ', '通糸', '張力', 'テンション'],
                    'templates' => [
                        '交換する糸やボビンを準備する',
                        '糸を通して供給位置へセットする',
                        '張力や通りを調整する',
                        '交換後の供給Statusをconfirmationする'
                    ]
                ],
                'machine_panel_operation' => [
                    'preferred_video_type' => 'machine_operation',
                    'terms' => ['操作盤', 'パネル', 'ランプ', '起動', 'Stop', '再始動', '設定', 'display', 'Error'],
                    'templates' => [
                        '操作盤と設備Statusをconfirmationする',
                        '設定値や切り替え条subjectを合わせる',
                        '起動またはStop操作を行う',
                        'ランプやdisplayをconfirmationする'
                    ]
                ],
                'logistics_receiving' => [
                    'preferred_video_type' => 'logistics_operation',
                    'terms' => ['荷受', '入荷', '出荷', '伝票', 'label', '数量', '検品', '梱包', '在庫', '送り状', '受入数', '受入量'],
                    'templates' => [
                        '荷物と伝票を準備する',
                        '数量と品番を照合する',
                        'labelや伝票displayをconfirmationする',
                        '梱包や保管Statusをconfirmationする'
                    ]
                ],
                'retail_floor_operation' => [
                    'preferred_video_type' => 'retail_operation',
                    'terms' => ['レジ', '品出し', '値札', '棚卸', '陳列', '発注', '入庫', '会計', '接客', '包装'],
                    'templates' => [
                        '売場またはレジの準備を整える',
                        '商品を補充または陳列する',
                        '値札や売価をconfirmationする',
                        '会計または棚卸resultをconfirmationする'
                    ]
                ],
                'training_walkthrough' => [
                    'preferred_video_type' => 'lecture_or_training',
                    'terms' => ['研修', '教育', '説明', 'ポイント', 'Steps', '注意点', 'やり方', '使い方'],
                    'templates' => [
                        'subjectStepsの前提をconfirmationする',
                        '実施Stepsを順に説明する',
                        '重要ポイントをconfirmationする',
                        '完了条subjectをconfirmationする'
                    ]
                ],
                'desktop_business_flow' => [
                    'preferred_video_type' => 'desktop_operation',
                    'terms' => ['受入', '出勤簿', '印刷', 'QR', '在庫', '伝票', '申請', '承認', '商品', 'ロット', '得意先', 'color番', '工程'],
                    'templates' => [
                        'subject画面を開く',
                        'subjectデータを選択する',
                        '入力またはupdateを行う',
                        'Saveや印刷resultをconfirmationする'
                    ]
                ]
            ],
            'replacements' => [
                '旗結び' => 'はた結び',
                '機結び' => 'はた結び',
                'はたむすび' => 'はた結び',
                'はた結' => 'はた結び',
                'たまあげ' => '玉揚げ',
                '玉上げ' => '玉揚げ',
                'せいけい' => '整経',
                'ねんし' => '撚糸',
                'ごうねん' => '加工',
                'かりより' => '検品',
                'ぼびん' => 'ボビン',
                'ぼびん管' => 'ボビン',
                'ちーず' => 'チーズ',
                'わーぱー' => 'ワーパー',
                'へぎ' => 'ヘギ',
                'つうし' => '通糸',
                'いとがえ' => '糸替え',
                'てんしょん' => 'テンション',
                'ろっと' => 'ロット',
                'しなばん' => '品番',
                'いろばん' => 'color番',
                'にもつうけ' => '荷受',
                'にゅうか' => '入荷',
                'しゅっか' => '出荷',
                'けんぴん' => '検品',
                'こんぽう' => '梱包',
                'ざいこ' => '在庫',
                'そうりじょう' => '送り状',
                'たなおろし' => '棚卸',
                'しなだし' => '品出し',
                'ねふだ' => '値札'
            ]
        ];

        $loaded = self::loadJsonConfig(dirname(__DIR__) . '/config/ai/domain_lexicon.json');
        self::$cachedLexicon = self::mergeLexicon($default, $loaded);
        return self::$cachedLexicon;
    }

    public static function getCompanyProfiles(): array
    {
        if (self::$cachedProfiles !== null) {
            return self::$cachedProfiles;
        }
        $loaded = self::loadJsonConfig(dirname(__DIR__) . '/config/ai/company_profiles.json');
        $profiles = is_array($loaded['profiles'] ?? null) ? $loaded['profiles'] : [];
        self::$cachedProfiles = $profiles;
        return self::$cachedProfiles;
    }

    public static function getReferenceVocabulary(): array
    {
        if (self::$cachedReferenceVocabulary !== null) {
            return self::$cachedReferenceVocabulary;
        }
        $loaded = self::loadJsonConfig(dirname(__DIR__) . '/config/ai/reference_vocabulary.json');
        self::$cachedReferenceVocabulary = is_array($loaded) ? $loaded : [];
        return self::$cachedReferenceVocabulary;
    }

    public static function getAllTerms(): array
    {
        $lexicon = self::getLexicon();
        $reference = self::getReferenceVocabulary();
        $terms = array_merge(
            (array)($lexicon['process_terms'] ?? []),
            (array)($lexicon['action_terms'] ?? []),
            (array)($lexicon['quality_terms'] ?? []),
            (array)($reference['sfn4_terms'] ?? [])
        );

        foreach ((array)($reference['company_site_terms'] ?? []) as $companyTerms) {
            foreach ((array)$companyTerms as $term) {
                $terms[] = $term;
            }
        }

        foreach ((array)($lexicon['categories'] ?? []) as $category) {
            foreach ((array)($category['terms'] ?? []) as $term) {
                $terms[] = $term;
            }
        }
        foreach ((array)($lexicon['replacements'] ?? []) as $alias => $canonical) {
            $terms[] = $alias;
            $terms[] = $canonical;
        }
        foreach (self::getCompanyProfiles() as $profile) {
            foreach ((array)($profile['keywords'] ?? []) as $term) {
                $terms[] = $term;
            }
            foreach ((array)($profile['lexicon_terms'] ?? []) as $term) {
                $terms[] = $term;
            }
            foreach ((array)($profile['screen_terms'] ?? []) as $term) {
                $terms[] = $term;
            }
            foreach ((array)($profile['misheard_terms'] ?? []) as $alias => $canonical) {
                $terms[] = $alias;
                $terms[] = $canonical;
            }
        }

        $terms = array_values(array_filter(array_unique(array_map('strval', $terms)), static function ($term): bool {
            return trim($term) !== '';
        }));
        return $terms;
    }

    public static function normalizeText(string $text, array $contextTerms = []): string
    {
        $value = trim(strval($text));
        if ($value === '') {
            return '';
        }

        $replacements = array_merge(
            (array)(self::getLexicon()['replacements'] ?? []),
            self::collectProfileMisheardTerms()
        );
        foreach ($replacements as $alias => $canonical) {
            $alias = strval($alias);
            $canonical = strval($canonical);
            if ($alias === '') {
                continue;
            }
            $pattern = '/' . preg_quote($alias, '/') . '/u';
            if ($canonical !== '' && mb_strpos($canonical, $alias, 0, 'UTF-8') === 0 && $canonical !== $alias) {
                $suffix = mb_substr($canonical, mb_strlen($alias, 'UTF-8'), null, 'UTF-8');
                if ($suffix !== '') {
                    $pattern = '/' . preg_quote($alias, '/') . '(?!' . preg_quote($suffix, '/') . ')/u';
                }
            }
            $value = preg_replace($pattern, $canonical, $value);
        }

        foreach ($contextTerms as $term) {
            $needle = trim(strval($term));
            if ($needle === '' || mb_strlen($needle, 'UTF-8') < 2) {
                continue;
            }
            if (mb_strpos(mb_strtolower($value, 'UTF-8'), mb_strtolower($needle, 'UTF-8'), 0, 'UTF-8') !== false) {
                $value = preg_replace('/' . preg_quote($needle, '/') . '/u', $needle, $value);
            }
        }

        $value = preg_replace('/\s+/u', ' ', strval($value));
        return trim(strval($value));
    }

    public static function extractMatchedTerms(string $text): array
    {
        $haystack = trim(strval($text));
        if ($haystack === '') {
            return [];
        }

        $matched = [];
        foreach (self::getAllTerms() as $term) {
            if (mb_strpos($haystack, $term, 0, 'UTF-8') !== false) {
                $matched[] = $term;
            }
        }
        return array_values(array_unique($matched));
    }

    public static function detectCategory(string $videoType, string $projectTitle, array $texts = []): array
    {
        $lexicon = self::getLexicon();
        $profiles = self::getCompanyProfiles();
        $reference = self::getReferenceVocabulary();
        $joined = trim($projectTitle . ' ' . implode(' ', array_filter(array_map('strval', $texts))));
        $normalized = self::normalizeText($joined);

        $profile = self::detectCompanyProfile($projectTitle, $texts);
        $profileConfig = $profile !== '' ? (array)($profiles[$profile] ?? []) : [];
        $profileCategoryBoosts = array_values((array)($profileConfig['preferred_categories'] ?? []));

        $bestCategory = '';
        $bestScore = 0.0;
        $bestTerms = [];
        $preferredType = $videoType;

        foreach ((array)($lexicon['categories'] ?? []) as $category => $config) {
            $score = 0.0;
            $matched = [];
            foreach ((array)($config['terms'] ?? []) as $term) {
                if ($term !== '' && mb_strpos(mb_strtolower($normalized, 'UTF-8'), mb_strtolower($term, 'UTF-8'), 0, 'UTF-8') !== false) {
                    $score += ($projectTitle !== '' && mb_strpos(mb_strtolower($projectTitle, 'UTF-8'), mb_strtolower($term, 'UTF-8'), 0, 'UTF-8') !== false) ? 1.6 : 1.0;
                    $matched[] = $term;
                }
            }

            foreach ((array)($reference['sfn4_terms'] ?? []) as $term) {
                if ($term !== '' && mb_strpos($normalized, $term, 0, 'UTF-8') !== false) {
                    $score += 0.16;
                }
            }

            if (in_array($category, $profileCategoryBoosts, true)) {
                $score += 1.0;
            }

            if ($score > $bestScore) {
                $bestCategory = strval($category);
                $bestScore = $score;
                $bestTerms = array_values(array_unique($matched));
                $preferredType = strval($config['preferred_video_type'] ?? $videoType);
            }
        }

        return [
            'category' => $bestCategory,
            'score' => round($bestScore, 3),
            'matched_terms' => $bestTerms,
            'preferred_video_type' => $preferredType,
            'templates' => $bestCategory !== '' ? ((array)($lexicon['categories'][$bestCategory]['templates'] ?? [])) : [],
            'company_profile' => $profile
        ];
    }

    public static function detectCompanyProfile(string $projectTitle, array $texts = []): string
    {
        $profiles = self::getCompanyProfiles();
        if (empty($profiles)) {
            return '';
        }

        $haystack = mb_strtolower(
            self::normalizeText(trim($projectTitle . ' ' . implode(' ', array_filter(array_map('strval', $texts))))),
            'UTF-8'
        );
        if ($haystack === '') {
            return '';
        }

        $bestProfile = '';
        $bestScore = 0.0;
        foreach ($profiles as $profileKey => $profile) {
            $score = 0.0;
            $keywordHits = 0;
            $identityMatched = false;
            foreach ([strval($profileKey), strval($profile['label'] ?? '')] as $identityTerm) {
                $identityNeedle = mb_strtolower(trim($identityTerm), 'UTF-8');
                if ($identityNeedle !== '' && mb_strpos($haystack, $identityNeedle, 0, 'UTF-8') !== false) {
                    $identityMatched = true;
                    $score += 1.2;
                }
            }
            foreach ((array)($profile['keywords'] ?? []) as $term) {
                if ($term !== '' && mb_strpos($haystack, mb_strtolower($term, 'UTF-8'), 0, 'UTF-8') !== false) {
                    $score += 1.1;
                    $keywordHits += 1;
                }
            }
            foreach ((array)($profile['lexicon_terms'] ?? []) as $term) {
                if ($term !== '' && mb_strpos($haystack, mb_strtolower($term, 'UTF-8'), 0, 'UTF-8') !== false) {
                    $score += 0.55;
                }
            }
            foreach ((array)($profile['screen_terms'] ?? []) as $term) {
                if ($term !== '' && mb_strpos($haystack, mb_strtolower($term, 'UTF-8'), 0, 'UTF-8') !== false) {
                    $score += 0.35;
                }
            }
            $isGeneric = strpos(strval($profileKey), 'generic_') === 0;
            if (!$isGeneric && !$identityMatched) {
                continue;
            }
            if ($score > $bestScore) {
                $bestProfile = strval($profileKey);
                $bestScore = $score;
            }
        }

        if ($bestProfile === '') {
            return '';
        }
        $isGeneric = strpos($bestProfile, 'generic_') === 0;
        return $bestScore >= ($isGeneric ? 0.8 : 1.1) ? $bestProfile : '';
    }

    public static function getProfile(string $profileKey): array
    {
        $profiles = self::getCompanyProfiles();
        return is_array($profiles[$profileKey] ?? null) ? $profiles[$profileKey] : [];
    }

    public static function buildContextTerms(string $projectTitle, array $texts = [], string $companyProfile = ''): array
    {
        $terms = [];
        foreach (self::extractMatchedTerms($projectTitle . ' ' . implode(' ', array_filter(array_map('strval', $texts)))) as $term) {
            $terms[$term] = true;
        }

        foreach ((array)(self::getReferenceVocabulary()['sfn4_terms'] ?? []) as $term) {
            if (mb_strpos($projectTitle . ' ' . implode(' ', $texts), $term, 0, 'UTF-8') !== false) {
                $terms[$term] = true;
            }
        }

        if ($companyProfile !== '') {
            $profile = self::getProfile($companyProfile);
            foreach ((array)($profile['lexicon_terms'] ?? []) as $term) {
                $terms[$term] = true;
            }
            foreach ((array)($profile['screen_terms'] ?? []) as $term) {
                $terms[$term] = true;
            }
        }

        return array_values(array_keys($terms));
    }

    private static function loadJsonConfig(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        $data = json_decode(strval($raw), true);
        return is_array($data) ? $data : [];
    }

    private static function mergeLexicon(array $base, array $loaded): array
    {
        foreach (['process_terms', 'action_terms', 'quality_terms'] as $key) {
            $base[$key] = array_values(array_unique(array_merge(
                array_values((array)($base[$key] ?? [])),
                array_values((array)($loaded[$key] ?? []))
            )));
        }

        $base['replacements'] = array_merge(
            (array)($base['replacements'] ?? []),
            (array)($loaded['replacements'] ?? [])
        );

        $base['categories'] = array_merge(
            (array)($base['categories'] ?? []),
            (array)($loaded['categories'] ?? [])
        );

        return $base;
    }

    private static function collectProfileMisheardTerms(): array
    {
        $mapped = [];
        foreach (self::getCompanyProfiles() as $profile) {
            foreach ((array)($profile['misheard_terms'] ?? []) as $alias => $canonical) {
                $mapped[strval($alias)] = strval($canonical);
            }
        }
        return $mapped;
    }
}
