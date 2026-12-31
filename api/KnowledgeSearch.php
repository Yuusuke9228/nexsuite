<?php
// KnowledgeSearch.php - knowledge全文検索/OCR抽出

class KnowledgeSearch
{
    private $db;
    private $provider;

    public function __construct($db)
    {
        $this->db = $db;
        $this->provider = strtolower(trim(defined('KNOWLEDGE_SEARCH_PROVIDER') ? KNOWLEDGE_SEARCH_PROVIDER : 'mysql'));
        $this->ensureSchema();
    }

    private function ensureSchema()
    {
        $this->db->query("
            CREATE TABLE IF NOT EXISTS knowledge_attachment_ocr (
                id INT AUTO_INCREMENT PRIMARY KEY,
                attachment_id INT NOT NULL,
                asset_id INT NOT NULL,
                status ENUM('pending', 'completed', 'failed', 'skipped') NOT NULL DEFAULT 'pending',
                engine VARCHAR(100) NULL,
                extracted_text LONGTEXT NULL,
                error_message TEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_knowledge_ocr_attachment (attachment_id),
                FOREIGN KEY (attachment_id) REFERENCES knowledge_asset_attachments(id) ON DELETE CASCADE,
                FOREIGN KEY (asset_id) REFERENCES knowledge_assets(id) ON DELETE CASCADE
            )
        ");

        $this->db->query("CREATE INDEX IF NOT EXISTS idx_knowledge_ocr_asset ON knowledge_attachment_ocr(asset_id)");
        $this->db->query("CREATE INDEX IF NOT EXISTS idx_knowledge_ocr_status ON knowledge_attachment_ocr(status)");
        $this->db->query("ALTER TABLE knowledge_assets ADD FULLTEXT INDEX IF NOT EXISTS ft_knowledge_assets_text (title, summary, body_markdown, tags)");
        $this->db->query("ALTER TABLE knowledge_attachment_ocr ADD FULLTEXT INDEX IF NOT EXISTS ft_knowledge_attachment_ocr_text (extracted_text)");
    }

    public function searchAssetIds($query, $limit = 500)
    {
        $keyword = trim((string)$query);
        if ($keyword === '') {
            return [];
        }

        $limit = max(1, min(1000, intval($limit)));
        $ids = [];

        if ($this->provider === 'meilisearch') {
            $ids = $this->searchByMeilisearch($keyword, $limit);
        } elseif ($this->provider === 'elasticsearch') {
            $ids = $this->searchByElasticsearch($keyword, $limit);
        }

        if (empty($ids)) {
            $ids = $this->searchByMysql($keyword, $limit);
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    private function searchByMysql($keyword, $limit)
    {
        $booleanQuery = $this->buildBooleanQuery($keyword);
        $like = '%' . $keyword . '%';

        $sql = "
            SELECT a.id,
                (
                    COALESCE(MATCH(a.title, a.summary, a.body_markdown, a.tags) AGAINST (? IN BOOLEAN MODE), 0) * 8
                    + COALESCE(MAX(MATCH(o.extracted_text) AGAINST (? IN BOOLEAN MODE)), 0) * 4
                ) AS search_score
            FROM knowledge_assets a
            LEFT JOIN knowledge_attachment_ocr o ON o.asset_id = a.id
            WHERE (
                MATCH(a.title, a.summary, a.body_markdown, a.tags) AGAINST (? IN BOOLEAN MODE)
                OR MATCH(a.title, a.summary, a.body_markdown, a.tags) AGAINST (? IN NATURAL LANGUAGE MODE)
                OR MATCH(o.extracted_text) AGAINST (? IN BOOLEAN MODE)
                OR a.title LIKE ? OR a.summary LIKE ? OR a.body_markdown LIKE ? OR a.tags LIKE ? OR o.extracted_text LIKE ?
            )
            GROUP BY a.id
            ORDER BY search_score DESC, a.updated_at DESC
            LIMIT " . intval($limit);

        $rows = $this->db->fetchAll($sql, [
            $booleanQuery,
            $booleanQuery,
            $booleanQuery,
            $keyword,
            $booleanQuery,
            $like,
            $like,
            $like,
            $like,
            $like
        ]);

        if ($rows === false) {
            $rows = $this->db->fetchAll("
                SELECT DISTINCT a.id
                FROM knowledge_assets a
                LEFT JOIN knowledge_attachment_ocr o ON o.asset_id = a.id
                WHERE a.title LIKE ? OR a.summary LIKE ? OR a.body_markdown LIKE ? OR a.tags LIKE ? OR o.extracted_text LIKE ?
                ORDER BY a.updated_at DESC
                LIMIT " . intval($limit), [$like, $like, $like, $like, $like]);
        }

        if (!$rows) {
            return [];
        }

        return array_column($rows, 'id');
    }

    private function buildBooleanQuery($keyword)
    {
        $normalized = preg_replace('/[^\p{L}\p{N}\s_-]+/u', ' ', $keyword);
        $parts = preg_split('/\s+/u', trim((string)$normalized));
        $tokens = [];
        foreach ($parts as $part) {
            $token = trim($part);
            if ($token === '') {
                continue;
            }
            if (mb_strlen($token, 'UTF-8') < 2) {
                continue;
            }
            $tokens[] = '+' . $token . '*';
            if (count($tokens) >= 8) {
                break;
            }
        }
        if (empty($tokens)) {
            return $keyword;
        }
        return implode(' ', $tokens);
    }

    public function indexAsset($assetId)
    {
        $assetId = intval($assetId);
        if ($assetId <= 0) {
            return false;
        }
        if ($this->provider !== 'meilisearch' && $this->provider !== 'elasticsearch') {
            return true;
        }

        $doc = $this->buildSearchDocument($assetId);
        if (!$doc) {
            return false;
        }

        try {
            if ($this->provider === 'meilisearch') {
                $index = $this->getMeiliIndexName();
                $this->sendJsonRequest('POST', rtrim(MEILISEARCH_URL, '/') . '/indexes/' . rawurlencode($index) . '/documents', [$doc], [
                    'X-Meili-API-Key: ' . (defined('MEILISEARCH_API_KEY') ? MEILISEARCH_API_KEY : '')
                ]);
                return true;
            }

            $index = $this->getElasticIndexName();
            $this->sendJsonRequest('PUT', rtrim(ELASTICSEARCH_URL, '/') . '/' . rawurlencode($index) . '/_doc/' . $assetId, $doc, $this->getElasticHeaders());
            return true;
        } catch (Exception $e) {
            error_log('Knowledge search indexing failed: ' . $e->getMessage());
            return false;
        }
    }

    public function deleteAssetFromIndex($assetId)
    {
        $assetId = intval($assetId);
        if ($assetId <= 0) {
            return false;
        }
        if ($this->provider !== 'meilisearch' && $this->provider !== 'elasticsearch') {
            return true;
        }

        try {
            if ($this->provider === 'meilisearch') {
                $index = $this->getMeiliIndexName();
                $this->sendJsonRequest('DELETE', rtrim(MEILISEARCH_URL, '/') . '/indexes/' . rawurlencode($index) . '/documents/' . $assetId, null, [
                    'X-Meili-API-Key: ' . (defined('MEILISEARCH_API_KEY') ? MEILISEARCH_API_KEY : '')
                ]);
                return true;
            }

            $index = $this->getElasticIndexName();
            $this->sendJsonRequest('DELETE', rtrim(ELASTICSEARCH_URL, '/') . '/' . rawurlencode($index) . '/_doc/' . $assetId, null, $this->getElasticHeaders());
            return true;
        } catch (Exception $e) {
            error_log('Knowledge search delete index failed: ' . $e->getMessage());
            return false;
        }
    }

    public function extractAndStoreAttachmentText($attachmentId, $force = false)
    {
        $attachment = $this->db->fetchRow("
            SELECT att.id, att.asset_id, att.file_name, att.file_path, att.mime_type
            FROM knowledge_asset_attachments att
            WHERE att.id = ?
        ", [intval($attachmentId)]);

        if (!$attachment) {
            throw new Exception('Attachmentsが見つかりません。');
        }

        $existing = $this->db->fetchRow("SELECT * FROM knowledge_attachment_ocr WHERE attachment_id = ?", [intval($attachmentId)]);
        if ($existing && !$force && $existing['status'] === 'completed') {
            return $existing;
        }

        $this->upsertOcrRow($attachment['id'], $attachment['asset_id'], 'pending', '', null, null);

        $local = $this->toLocalPath($attachment['file_path']);
        if (!$local || !is_file($local)) {
            return $this->upsertOcrRow($attachment['id'], $attachment['asset_id'], 'failed', '', null, 'Attachmentsの実体が見つかりません。');
        }

        $extension = strtolower(pathinfo($attachment['file_name'], PATHINFO_EXTENSION));
        $mime = strtolower((string)($attachment['mime_type'] ?? ''));
        $textExtensions = ['txt', 'md', 'csv', 'tsv', 'log', 'json', 'xml', 'yaml', 'yml', 'ini', 'sql'];

        try {
            if (in_array($extension, $textExtensions, true) || strpos($mime, 'text/') === 0 || strpos($mime, 'application/json') === 0 || strpos($mime, 'application/xml') === 0) {
                $text = $this->extractPlainText($local);
                $row = $this->upsertOcrRow($attachment['id'], $attachment['asset_id'], $text === '' ? 'skipped' : 'completed', $text, 'builtin-text', null);
            } else {
                $ocrResult = $this->extractWithOcrCommand($local);
                $status = $ocrResult['status'];
                $row = $this->upsertOcrRow(
                    $attachment['id'],
                    $attachment['asset_id'],
                    $status,
                    $ocrResult['text'],
                    $ocrResult['engine'],
                    $ocrResult['error']
                );
            }
        } catch (Exception $e) {
            $row = $this->upsertOcrRow($attachment['id'], $attachment['asset_id'], 'failed', '', 'ocr-cli', $e->getMessage());
        }

        $this->indexAsset($attachment['asset_id']);
        return $row;
    }

    public function getAttachmentOcr($attachmentId)
    {
        return $this->db->fetchRow("SELECT * FROM knowledge_attachment_ocr WHERE attachment_id = ?", [intval($attachmentId)]);
    }

    public function reindexAssets($assetId = null, $limit = 1000)
    {
        $limit = max(1, min(5000, intval($limit)));
        $assetIds = [];

        if ($assetId !== null) {
            $assetIds[] = intval($assetId);
        } else {
            $rows = $this->db->fetchAll("SELECT id FROM knowledge_assets ORDER BY updated_at DESC LIMIT " . $limit);
            foreach ($rows ?: [] as $row) {
                $assetIds[] = intval($row['id']);
            }
        }

        $indexed = 0;
        foreach ($assetIds as $id) {
            if ($id > 0 && $this->indexAsset($id)) {
                $indexed++;
            }
        }

        return [
            'provider' => $this->provider,
            'indexed' => $indexed,
            'requested' => count($assetIds)
        ];
    }

    private function buildSearchDocument($assetId)
    {
        $asset = $this->db->fetchRow("
            SELECT
                a.id, a.title, a.asset_type, a.summary, a.body_markdown, a.tags,
                a.department_id, a.task_type_id, a.status, a.visibility, a.updated_at
            FROM knowledge_assets a
            WHERE a.id = ?
        ", [intval($assetId)]);

        if (!$asset) {
            return null;
        }

        $ocrTexts = $this->db->fetchAll("
            SELECT extracted_text
            FROM knowledge_attachment_ocr
            WHERE asset_id = ? AND status = 'completed' AND extracted_text IS NOT NULL AND extracted_text <> ''
            ORDER BY id ASC
        ", [intval($assetId)]) ?: [];

        $joined = [];
        foreach ($ocrTexts as $row) {
            $joined[] = (string)$row['extracted_text'];
        }

        $asset['ocr_text'] = implode("\n", $joined);
        $asset['id'] = intval($asset['id']);
        $asset['department_id'] = $asset['department_id'] !== null ? intval($asset['department_id']) : null;
        $asset['task_type_id'] = $asset['task_type_id'] !== null ? intval($asset['task_type_id']) : null;
        return $asset;
    }

    private function extractPlainText($path)
    {
        $maxBytes = defined('OCR_MAX_FILE_READ_BYTES') ? max(1024, intval(OCR_MAX_FILE_READ_BYTES)) : 3 * 1024 * 1024;
        $raw = @file_get_contents($path, false, null, 0, $maxBytes);
        if ($raw === false) {
            return '';
        }
        return $this->normalizeText($raw);
    }

    private function extractWithOcrCommand($path)
    {
        $template = defined('OCR_CLI_COMMAND') ? trim((string)OCR_CLI_COMMAND) : '';
        if ($template === '') {
            return [
                'status' => 'skipped',
                'engine' => null,
                'text' => '',
                'error' => 'OCR_CLI_COMMAND がNot setです。'
            ];
        }

        $escapedPath = escapeshellarg($path);
        if (strpos($template, '{input}') !== false) {
            $cmd = str_replace('{input}', $escapedPath, $template);
        } else {
            $cmd = $template . ' ' . $escapedPath;
        }

        $descriptorSpec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w']
        ];
        $process = proc_open($cmd, $descriptorSpec, $pipes);
        if (!is_resource($process)) {
            throw new Exception('OCRコマンドを起動できませんでした。');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            return [
                'status' => 'failed',
                'engine' => 'ocr-cli',
                'text' => '',
                'error' => trim((string)$stderr) !== '' ? trim((string)$stderr) : 'OCRコマンドが失敗しました。'
            ];
        }

        $text = $this->normalizeText((string)$stdout);
        return [
            'status' => $text === '' ? 'skipped' : 'completed',
            'engine' => 'ocr-cli',
            'text' => $text,
            'error' => null
        ];
    }

    private function normalizeText($text)
    {
        $value = (string)$text;
        $value = str_replace("\0", '', $value);
        if (function_exists('mb_check_encoding') && !mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8,SJIS-win,EUC-JP,ASCII');
        }
        $value = str_replace("\r\n", "\n", $value);
        $value = str_replace("\r", "\n", $value);
        $value = trim($value);

        $maxChars = defined('OCR_MAX_EXTRACT_CHARS') ? max(256, intval(OCR_MAX_EXTRACT_CHARS)) : 250000;
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($value, 'UTF-8') > $maxChars) {
                $value = mb_substr($value, 0, $maxChars, 'UTF-8');
            }
        } else {
            if (strlen($value) > $maxChars) {
                $value = substr($value, 0, $maxChars);
            }
        }

        return $value;
    }

    private function upsertOcrRow($attachmentId, $assetId, $status, $text, $engine, $error)
    {
        $payload = [
            'asset_id' => intval($assetId),
            'status' => $status,
            'engine' => $engine,
            'extracted_text' => $text,
            'error_message' => $error
        ];

        $existing = $this->db->fetchRow("SELECT id FROM knowledge_attachment_ocr WHERE attachment_id = ?", [intval($attachmentId)]);
        if ($existing) {
            $this->db->update('knowledge_attachment_ocr', $payload, 'attachment_id = ?', [intval($attachmentId)]);
        } else {
            $payload['attachment_id'] = intval($attachmentId);
            $this->db->insert('knowledge_attachment_ocr', $payload);
        }

        return $this->db->fetchRow("
            SELECT id, attachment_id, asset_id, status, engine, error_message, updated_at
            FROM knowledge_attachment_ocr
            WHERE attachment_id = ?
        ", [intval($attachmentId)]);
    }

    private function toLocalPath($storedPath)
    {
        if (!$storedPath) {
            return null;
        }

        if (strpos($storedPath, '/') === 0) {
            $basePath = defined('APP_BASE_PATH') ? rtrim(APP_BASE_PATH, '/') : '';
            $trimmed = $storedPath;
            if ($basePath !== '' && strpos($storedPath, $basePath . '/') === 0) {
                $trimmed = substr($storedPath, strlen($basePath));
            }
            return dirname(__DIR__) . $trimmed;
        }

        return $storedPath;
    }

    private function searchByMeilisearch($keyword, $limit)
    {
        if (!defined('MEILISEARCH_URL') || trim((string)MEILISEARCH_URL) === '') {
            return [];
        }
        $index = $this->getMeiliIndexName();
        $url = rtrim(MEILISEARCH_URL, '/') . '/indexes/' . rawurlencode($index) . '/search';
        $headers = [];
        if (defined('MEILISEARCH_API_KEY') && trim((string)MEILISEARCH_API_KEY) !== '') {
            $headers[] = 'X-Meili-API-Key: ' . MEILISEARCH_API_KEY;
        }

        try {
            $response = $this->sendJsonRequest('POST', $url, [
                'q' => $keyword,
                'limit' => intval($limit),
                'attributesToRetrieve' => ['id']
            ], $headers);
        } catch (Exception $e) {
            error_log('Meilisearch query failed: ' . $e->getMessage());
            return [];
        }

        $hits = isset($response['hits']) && is_array($response['hits']) ? $response['hits'] : [];
        $ids = [];
        foreach ($hits as $hit) {
            if (isset($hit['id'])) {
                $ids[] = intval($hit['id']);
            }
        }
        return $ids;
    }

    private function searchByElasticsearch($keyword, $limit)
    {
        if (!defined('ELASTICSEARCH_URL') || trim((string)ELASTICSEARCH_URL) === '') {
            return [];
        }
        $index = $this->getElasticIndexName();
        $url = rtrim(ELASTICSEARCH_URL, '/') . '/' . rawurlencode($index) . '/_search';
        $body = [
            'size' => intval($limit),
            'query' => [
                'multi_match' => [
                    'query' => $keyword,
                    'fields' => ['title^4', 'summary^2', 'body_markdown^3', 'tags^3', 'ocr_text']
                ]
            ],
            '_source' => ['id']
        ];

        try {
            $response = $this->sendJsonRequest('POST', $url, $body, $this->getElasticHeaders());
        } catch (Exception $e) {
            error_log('Elasticsearch query failed: ' . $e->getMessage());
            return [];
        }

        $hits = $response['hits']['hits'] ?? [];
        $ids = [];
        foreach ($hits as $hit) {
            $source = $hit['_source'] ?? [];
            if (isset($source['id'])) {
                $ids[] = intval($source['id']);
            } elseif (isset($hit['_id'])) {
                $ids[] = intval($hit['_id']);
            }
        }
        return $ids;
    }

    private function sendJsonRequest($method, $url, $body = null, $extraHeaders = [])
    {
        if (!function_exists('curl_init')) {
            throw new Exception('cURL拡張が有効ではありません。');
        }

        $headers = array_merge(['Content-Type: application/json'], $extraHeaders);
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        }

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
        curl_close($ch);

        if ($errno) {
            throw new Exception('HTTP request failed: ' . $error);
        }

        if ($status >= 400) {
            throw new Exception('HTTP status ' . $status . ' from ' . $url);
        }

        if ($raw === '' || $raw === false || $raw === null) {
            return [];
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function getMeiliIndexName()
    {
        $name = defined('MEILISEARCH_INDEX') ? trim((string)MEILISEARCH_INDEX) : 'knowledge_assets';
        return preg_replace('/[^a-zA-Z0-9_-]/', '_', $name);
    }

    private function getElasticIndexName()
    {
        $name = defined('ELASTICSEARCH_INDEX') ? trim((string)ELASTICSEARCH_INDEX) : 'knowledge_assets';
        return strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '_', $name));
    }

    private function getElasticHeaders()
    {
        $headers = [];
        if (defined('ELASTICSEARCH_API_KEY') && trim((string)ELASTICSEARCH_API_KEY) !== '') {
            $headers[] = 'Authorization: ApiKey ' . ELASTICSEARCH_API_KEY;
        }
        return $headers;
    }
}
