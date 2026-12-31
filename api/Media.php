<?php
// Media.php - メディアファイル管理クラス

final class MediaStorageFull extends RuntimeException {}

class Media
{
    private $db;
    private const CHUNK_META_FILE = 'meta.json';
    private const EDITOR_PROXY_SUFFIX = '.editor-proxy.mp4';
    private const EDITOR_PROXY_MAX_WIDTH = 960;
    private const EDITOR_PROXY_VIDEO_CRF = 30;
    private const EDITOR_PROXY_AUDIO_BITRATE = '96k';
    private const EDITOR_PROXY_MIN_TRIGGER_BYTES = 12 * 1024 * 1024;
    private const EDITOR_PROXY_MIN_TRIGGER_DURATION = 90.0;
    private const EDITOR_DEFER_LOAD_MIN_BYTES = 64 * 1024 * 1024;
    private const EDITOR_DEFER_LOAD_MIN_DURATION = 600.0;
    private static $ffmpegBinary = null;

    /**
     * コンストラクタ
     */
    public function __construct($db)
    {
        $this->db = $db;
        // The baseline and migrations install these columns. Do not run DDL per chunk.
    }

    // Fixed lock stripes serialize upload/complete/cancel without unbounded lock files.
    public function lockTransfer($uploadId)
    {
        $id = $this->sanitizeUploadId($uploadId);
        $root = $this->getChunkRootDir();
        $this->ensureDirectory($root);
        $handle = fopen($root . '/.lock-' . (crc32($id) & 255), 'c');
        if (!$handle || !flock($handle, LOCK_EX)) {
            throw new RuntimeException('Upload storage unavailable.');
        }
        return $handle;
    }

    private function toLocalPath($storedPath)
    {
        if (!$storedPath) {
            return null;
        }

        // 既に絶対パスの場合
        if (strpos($storedPath, '/') === 0 && strpos($storedPath, '/uploads/') === false && file_exists($storedPath)) {
            return $storedPath;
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

    private function toWebPath($localPath)
    {
        if (!$localPath) {
            return null;
        }
        $baseDir = dirname(__DIR__);
        $normalized = str_replace('\\\\', '/', $localPath);
        $baseNormalized = str_replace('\\\\', '/', $baseDir);
        if (strpos($normalized, $baseNormalized) === 0) {
            $relative = substr($normalized, strlen($baseNormalized));
            $basePath = defined('APP_BASE_PATH') ? rtrim(APP_BASE_PATH, '/') : '';
            return $basePath . $relative;
        }
        return $localPath;
    }

    private function getFfmpegBinary(): ?string
    {
        if (self::$ffmpegBinary !== null) {
            return self::$ffmpegBinary;
        }

        $candidates = [];
        if (defined('FFMPEG_BINARY') && trim(strval(FFMPEG_BINARY)) !== '') {
            $candidates[] = trim(strval(FFMPEG_BINARY));
        }
        $candidates = array_merge($candidates, [
            '/opt/homebrew/bin/ffmpeg',
            '/usr/local/bin/ffmpeg',
            '/usr/bin/ffmpeg'
        ]);

        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_file($candidate) && is_executable($candidate)) {
                self::$ffmpegBinary = $candidate;
                return self::$ffmpegBinary;
            }
        }

        $resolved = trim(strval(@shell_exec('command -v ffmpeg 2>/dev/null')));
        self::$ffmpegBinary = $resolved !== '' ? $resolved : '';
        return self::$ffmpegBinary !== '' ? self::$ffmpegBinary : null;
    }

    private function getEditorProxyLocalPath(string $localPath): string
    {
        return preg_replace('/\.[^.]+$/', '', $localPath) . self::EDITOR_PROXY_SUFFIX;
    }

    private function getEditorProxyLockPath(string $proxyLocalPath): string
    {
        return $proxyLocalPath . '.lock';
    }

    private function shouldPreferEditorProxy(array $media): bool
    {
        $fileSize = intval($media['file_size'] ?? 0);
        $duration = floatval($media['source_duration'] ?? $media['duration'] ?? 0);
        $extension = strtolower(pathinfo(strval($media['file_name'] ?? $media['file_path'] ?? ''), PATHINFO_EXTENSION));
        return $fileSize >= self::EDITOR_PROXY_MIN_TRIGGER_BYTES
            || $duration >= self::EDITOR_PROXY_MIN_TRIGGER_DURATION
            || !in_array($extension, ['mp4', 'm4v', 'webm'], true);
    }

    private function shouldDeferOriginalPlayback(array $media): bool
    {
        $fileSize = intval($media['file_size'] ?? 0);
        $duration = floatval($media['source_duration'] ?? $media['duration'] ?? 0);
        $extension = strtolower(pathinfo(strval($media['file_name'] ?? $media['file_path'] ?? ''), PATHINFO_EXTENSION));
        return $fileSize >= self::EDITOR_DEFER_LOAD_MIN_BYTES
            || $duration >= self::EDITOR_DEFER_LOAD_MIN_DURATION
            || !in_array($extension, ['mp4', 'm4v', 'webm'], true);
    }

    private function queueEditorProxyGeneration(array $media, string $sourceLocalPath): void
    {
        if (($media['file_type'] ?? '') !== 'video' || !is_file($sourceLocalPath)) {
            return;
        }

        $ffmpeg = $this->getFfmpegBinary();
        if (!$ffmpeg) {
            return;
        }

        $proxyLocalPath = $this->getEditorProxyLocalPath($sourceLocalPath);
        $lockPath = $this->getEditorProxyLockPath($proxyLocalPath);
        if (is_file($proxyLocalPath) || is_file($lockPath)) {
            return;
        }

        $lock = @fopen($lockPath, 'x');
        if (!$lock) return;
        fclose($lock);
        $tmpPath = $proxyLocalPath . '.tmp.mp4';
        $scaleFilter = 'scale=' . self::EDITOR_PROXY_MAX_WIDTH . ':-2:force_original_aspect_ratio=decrease';
        $encode = defined('MEDIA_SANDBOX') && MEDIA_SANDBOX
            ? '/bin/sh ' . escapeshellarg(__DIR__.'/../deploy/media-worker.sh') . ' proxy '
                . escapeshellarg($sourceLocalPath) . ' ' . escapeshellarg($tmpPath)
            : escapeshellarg($ffmpeg)
                . ' -nostdin -protocol_whitelist file -threads 2 -y -i ' . escapeshellarg($sourceLocalPath)
                . ' -map 0:v:0 -map 0:a?'
                . ' -vf ' . escapeshellarg($scaleFilter)
                . ' -pix_fmt yuv420p -movflags +faststart'
                . ' -c:v libx264 -threads 2 -preset veryfast -crf ' . intval(self::EDITOR_PROXY_VIDEO_CRF)
                . ' -c:a aac -b:a ' . self::EDITOR_PROXY_AUDIO_BITRATE
                . ' ' . escapeshellarg($tmpPath);
        $command = sprintf(
            'nohup sh -c %s </dev/null >/dev/null 2>&1 &',
            escapeshellarg($encode
                . ' && test -s ' . escapeshellarg($tmpPath) . ' && mv ' . escapeshellarg($tmpPath) . ' ' . escapeshellarg($proxyLocalPath)
                . ' ; rm -f ' . escapeshellarg($tmpPath) . ' ' . escapeshellarg($lockPath)
            )
        );

        @exec($command);
    }

    private function attachEditorMediaSource(array $media): array
    {
        if (($media['file_type'] ?? '') !== 'video') {
            $media['editor_file_path'] = $media['file_path'] ?? null;
            $media['editor_proxy_ready'] = false;
            $media['editor_proxy_recommended'] = false;
            $media['editor_defer_load'] = false;
            return $media;
        }

        $sourceLocalPath = $this->toLocalPath($media['file_path'] ?? null);
        if (!$sourceLocalPath || !is_file($sourceLocalPath)) {
            $media['editor_file_path'] = $media['file_path'] ?? null;
            $media['editor_proxy_ready'] = false;
            $media['editor_proxy_recommended'] = false;
            $media['editor_defer_load'] = false;
            return $media;
        }

        $proxyLocalPath = $this->getEditorProxyLocalPath($sourceLocalPath);
        $proxyWebPath = $this->toWebPath($proxyLocalPath);
        $proxyReady = is_file($proxyLocalPath) && intval(@filesize($proxyLocalPath) ?: 0) > 0;
        $ffmpeg = $this->getFfmpegBinary();
        $preferProxy = $this->shouldPreferEditorProxy($media);
        $deferOriginal = !$proxyReady && $ffmpeg && $this->shouldDeferOriginalPlayback($media);

        if (!$proxyReady && $ffmpeg) {
            $this->queueEditorProxyGeneration($media, $sourceLocalPath);
        }

        $media['editor_proxy_ready'] = $proxyReady;
        $media['editor_proxy_recommended'] = $preferProxy;
        $media['editor_defer_load'] = $deferOriginal;
        $media['editor_proxy_path'] = $proxyReady ? $proxyWebPath : null;
        $media['editor_file_path'] = ($proxyReady && $preferProxy)
            ? $proxyWebPath
            : ($media['file_path'] ?? null);

        return $media;
    }

    private function buildDefaultEditPlan(?float $duration): array
    {
        $safeDuration = max(0.1, floatval($duration ?? 10));
        return [
            'version' => 1,
            'segments' => [
                [
                    'kind' => 'source',
                    'source_start' => 0,
                    'source_end' => $safeDuration,
                    'playback_rate' => 1
                ]
            ]
        ];
    }

    private function sanitizeEditPlanPayload($value, ?float $fallbackDuration): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
        } else {
            $decoded = $value;
        }

        if (!is_array($decoded)) {
            return $this->buildDefaultEditPlan($fallbackDuration);
        }

        $segments = [];
        foreach (($decoded['segments'] ?? []) as $segment) {
            if (!is_array($segment)) {
                continue;
            }

            $kind = strval($segment['kind'] ?? 'source');
            if ($kind === 'freeze') {
                $duration = max(0.05, floatval($segment['duration'] ?? 0));
                $segments[] = [
                    'kind' => 'freeze',
                    'source_time' => max(0, floatval($segment['source_time'] ?? 0)),
                    'duration' => $duration,
                    'label' => isset($segment['label']) ? mb_substr(strval($segment['label']), 0, 80) : null
                ];
                continue;
            }

            $start = max(0, floatval($segment['source_start'] ?? 0));
            $end = max($start + 0.01, floatval($segment['source_end'] ?? $start + 0.01));
            $rate = min(4, max(0.1, floatval($segment['playback_rate'] ?? 1)));
            $segments[] = [
                'kind' => 'source',
                'source_start' => $start,
                'source_end' => $end,
                'playback_rate' => $rate,
                'label' => isset($segment['label']) ? mb_substr(strval($segment['label']), 0, 80) : null
            ];
        }

        if (empty($segments)) {
            return $this->buildDefaultEditPlan($fallbackDuration);
        }

        return [
            'version' => 1,
            'segments' => $segments
        ];
    }

    private function computeEditedDuration(array $plan): float
    {
        $total = 0.0;
        foreach (($plan['segments'] ?? []) as $segment) {
            if (!is_array($segment)) {
                continue;
            }
            if (($segment['kind'] ?? 'source') === 'freeze') {
                $total += max(0, floatval($segment['duration'] ?? 0));
                continue;
            }
            $start = floatval($segment['source_start'] ?? 0);
            $end = floatval($segment['source_end'] ?? 0);
            $rate = max(0.1, floatval($segment['playback_rate'] ?? 1));
            $total += max(0, $end - $start) / $rate;
        }
        return max(0.1, round($total, 4));
    }

    private function buildMediaEditColumns(?float $sourceDuration, $editPlanPayload = null, ?float $editedDuration = null): array
    {
        $plan = $this->sanitizeEditPlanPayload($editPlanPayload, $sourceDuration);
        return [
            'source_duration' => $sourceDuration,
            'edited_duration' => $editedDuration !== null
                ? max(0.1, round(floatval($editedDuration), 4))
                : $this->computeEditedDuration($plan),
            'edit_plan_json' => json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        ];
    }

    private function findFileByBaseName($baseName, $projectId)
    {
        $name = trim(strval($baseName));
        if ($name === '') {
            return null;
        }

        $candidates = [
            dirname(__DIR__) . '/uploads/project_' . intval($projectId) . '/' . $name,
            dirname(__DIR__) . '/uploads/help_samples/' . $name,
            dirname(__DIR__) . '/samples/' . $name
        ];

        foreach ($candidates as $candidate) {
            if (file_exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function generateFallbackMedia($media)
    {
        $projectId = intval($media['project_id'] ?? 0);
        if ($projectId <= 0) {
            return null;
        }

        $fileType = strtolower(trim(strval($media['file_type'] ?? 'video')));
        $id = intval($media['id'] ?? 0);
        $basePath = defined('APP_BASE_PATH') ? rtrim(APP_BASE_PATH, '/') : '';

        $targetDir = dirname(__DIR__) . '/uploads/project_' . $projectId;
        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0755, true);
        }

        if (!is_dir($targetDir)) {
            return null;
        }

        if ($fileType === 'image') {
            $source = dirname(__DIR__) . '/samples/sample_step_1.svg';
            if (!file_exists($source)) {
                return null;
            }
            $targetName = 'fallback_media_' . ($id > 0 ? $id : uniqid()) . '.svg';
            $target = $targetDir . '/' . $targetName;
            if (!@copy($source, $target)) {
                return null;
            }
            return [
                'file_path' => $basePath . '/uploads/project_' . $projectId . '/' . $targetName,
                'file_size' => @filesize($target) ?: 0,
                'duration' => 10
            ];
        }

        // 動画は既存Help動画を優先利用
        $videoCandidates = [
            dirname(__DIR__) . '/uploads/help_samples/help_ops_01_basic.mp4',
            dirname(__DIR__) . '/uploads/help_samples/help_ops_02_project.mp4'
        ];
        $sourceVideo = null;
        foreach ($videoCandidates as $candidate) {
            if (file_exists($candidate)) {
                $sourceVideo = $candidate;
                break;
            }
        }

        if (!$sourceVideo) {
            return null;
        }

        $targetName = 'fallback_media_' . ($id > 0 ? $id : uniqid()) . '.mp4';
        $target = $targetDir . '/' . $targetName;
        if (!@copy($sourceVideo, $target)) {
            return null;
        }

        return [
            'file_path' => $basePath . '/uploads/project_' . $projectId . '/' . $targetName,
            'file_size' => @filesize($target) ?: 0,
            'duration' => 30
        ];
    }

    private function canGenerateFallbackMedia($media)
    {
        $rawName = trim(strval($media['file_name'] ?? ''));
        if ($rawName === '') {
            $rawName = basename(strval($media['file_path'] ?? ''));
        }
        $fileName = strtolower($rawName);
        foreach (['help_ops_', 'sample_', 'fallback_media_'] as $prefix) {
            if (strpos($fileName, $prefix) === 0) {
                return true;
            }
        }

        $projectId = intval($media['project_id'] ?? 0);
        if ($projectId <= 0) {
            return false;
        }

        $project = $this->db->fetchRow("SELECT title FROM projects WHERE id = ?", [$projectId]);
        $title = trim(strval($project['title'] ?? ''));
        if ($title === '') {
            return false;
        }

        return strpos($title, 'Help操作動画') === 0
            || strpos($title, 'サンプル:') === 0
            || strpos($title, 'サンプル ') === 0;
    }

    private function ensureMediaFileAccessible($media)
    {
        if (!$media) {
            return null;
        }

        $localPath = $this->toLocalPath($media['file_path'] ?? null);
        if ($localPath && file_exists($localPath)) {
            return $this->attachEditorMediaSource($media);
        }

        $found = $this->findFileByBaseName(basename(strval($media['file_path'] ?? '')), intval($media['project_id'] ?? 0));
        if ($found) {
            $webPath = $this->toWebPath($found);
            $this->db->update('media_files', [
                'file_path' => $webPath,
                'file_size' => @filesize($found) ?: intval($media['file_size'] ?? 0)
            ], 'id = ?', [intval($media['id'])]);
            $media['file_path'] = $webPath;
            $media['file_size'] = @filesize($found) ?: intval($media['file_size'] ?? 0);
            return $this->attachEditorMediaSource($media);
        }

        if ($this->canGenerateFallbackMedia($media)) {
            $fallback = $this->generateFallbackMedia($media);
            if ($fallback) {
                $payload = [
                    'file_path' => $fallback['file_path'],
                    'file_size' => intval($fallback['file_size'] ?? 0)
                ];
                if (($media['file_type'] ?? '') === 'video') {
                    $payload['duration'] = floatval($fallback['duration'] ?? 10);
                }
                $this->db->update('media_files', $payload, 'id = ?', [intval($media['id'])]);
                $media['file_path'] = $payload['file_path'];
                $media['file_size'] = $payload['file_size'];
                if (isset($payload['duration'])) {
                    $media['duration'] = $payload['duration'];
                }
                return $this->attachEditorMediaSource($media);
            }
        }

        return null;
    }
    /**
     * メディアファイルの詳細を取得
     */
    public function getMedia($mediaId)
    {
        $sql = "SELECT * FROM media_files WHERE id = ?";
        $media = $this->db->fetchRow($sql, [$mediaId]);

        if (!$media) {
            throw new Exception('The media file could not be found.');
        }

        $repaired = $this->ensureMediaFileAccessible($media);
        if (!$repaired) {
            throw new Exception('メディアファイルが見つからないためreproductionできません。');
        }

        return $repaired;
    }

    /**
     * manualに関連するメディアファイルを取得
     */
    public function getMediaByProject($projectId)
    {
        $sql = "SELECT * FROM media_files WHERE project_id = ? ORDER BY created_at";
        $rows = $this->db->fetchAll($sql, [$projectId]) ?: [];

        $result = [];
        foreach ($rows as $row) {
            $repaired = $this->ensureMediaFileAccessible($row);
            if ($repaired) {
                $result[] = $repaired;
            }
        }

        return $result;
    }

    private function prepareUploadRuntime(): void
    {
        if (function_exists('session_write_close')) {
            @session_write_close();
        }
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
    }

    private function ensureProjectUploadAccess($projectId, $userId): array
    {
        $sql = "SELECT * FROM projects WHERE id = ?";
        $project = $this->db->fetchRow($sql, [$projectId]);

        if (!$project) {
            throw new Exception('The manual could not be found.');
        }

        $auth = new Auth($this->db);
        if ($project['created_by'] != $userId && !(new AccessControl($this->db))->canManageProject($userId, $projectId)) {
            throw new Exception('このmanualにファイルをUploadするauthorityがありません。');
        }

        return $project;
    }

    private function ensureDirectory(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }

        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new Exception('Uploadディレクトリの作成に失敗しました。');
        }
    }

    private function getDeletedMediaArchiveRoot(): string
    {
        return dirname(__DIR__) . '/tmp/quarantine/deleted_media';
    }

    private function sanitizeArchiveFileName(string $value, string $fallback = 'media.bin'): string
    {
        $baseName = basename(trim($value));
        if ($baseName === '' || $baseName === '.' || $baseName === '..') {
            $baseName = $fallback;
        }

        $sanitized = preg_replace('/[^\pL\pN._-]+/u', '_', $baseName);
        if (!is_string($sanitized) || $sanitized === '' || $sanitized === '.' || $sanitized === '..') {
            return $fallback;
        }

        return $sanitized;
    }

    private function archiveDeletedLocalFile(string $localPath, array $metadata): ?array
    {
        if ($localPath === '' || !file_exists($localPath)) {
            return null;
        }

        $projectId = intval($metadata['project_id'] ?? 0);
        $mediaId = intval($metadata['media_id'] ?? 0);
        $archiveDir = $this->getDeletedMediaArchiveRoot() . '/project_' . max(0, $projectId);
        $this->ensureDirectory($archiveDir);

        $timestamp = date('Ymd_His');
        $originalName = strval($metadata['file_name'] ?? basename($localPath));
        $archiveName = sprintf(
            'media_%s_%s_%s',
            $mediaId > 0 ? strval($mediaId) : uniqid(),
            $timestamp,
            $this->sanitizeArchiveFileName($originalName, basename($localPath))
        );
        $archivePath = $archiveDir . '/' . $archiveName;

        if (!@rename($localPath, $archivePath)) {
            if (!@copy($localPath, $archivePath)) {
                throw new Exception('Delete前のメディア退避に失敗しました。');
            }
            @unlink($localPath);
        }

        $manifestPath = $archivePath . '.json';
        $manifest = $metadata;
        $manifest['original_local_path'] = $localPath;
        $manifest['archive_file_path'] = $archivePath;
        $manifest['archived_at'] = date('c');
        file_put_contents(
            $manifestPath,
            json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
        );

        return [
            'archive_path' => $archivePath,
            'manifest_path' => $manifestPath
        ];
    }

    public function archiveDeletedMediaForRecovery(array $media, int $deletedBy = 0, string $reason = ''): ?array
    {
        $localPath = $this->toLocalPath($media['file_path'] ?? null);
        if (!$localPath || !file_exists($localPath)) {
            return null;
        }

        return $this->archiveDeletedLocalFile($localPath, [
            'media_id' => intval($media['id'] ?? 0),
            'project_id' => intval($media['project_id'] ?? 0),
            'file_name' => strval($media['file_name'] ?? ''),
            'original_file_path' => strval($media['file_path'] ?? ''),
            'file_type' => strval($media['file_type'] ?? ''),
            'file_size' => intval($media['file_size'] ?? 0),
            'duration' => isset($media['duration']) ? floatval($media['duration']) : null,
            'deleted_by' => $deletedBy > 0 ? $deletedBy : null,
            'reason' => $reason
        ]);
    }

    private function getProjectUploadDir(int $projectId): string
    {
        return dirname(__DIR__) . '/uploads/project_' . $projectId . '/';
    }

    private function getChunkRootDir(): string
    {
        return defined('UPLOAD_TMP_DIR')
            ? rtrim(UPLOAD_TMP_DIR, '/')
            : rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'video-manual-app-chunks';
    }

    private function getChunkUploadDir(string $uploadId): string
    {
        return $this->getChunkRootDir() . '/' . $uploadId;
    }

    private function getChunkMetaPath(string $uploadId): string
    {
        return $this->getChunkUploadDir($uploadId) . '/' . self::CHUNK_META_FILE;
    }

    private function sanitizeUploadId($uploadId): string
    {
        $value = trim(strval($uploadId));
        if ($value === '' || !preg_match('/^[A-Za-z0-9_-]{8,120}$/', $value)) {
            throw new Exception('Upload識別子が不正です。');
        }
        return $value;
    }

    private function cleanupStaleChunkUploads(): void
    {
        $root = $this->getChunkRootDir();
        if (!is_dir($root)) {
            return;
        }

        $ttl = defined('UPLOAD_CHUNK_TTL') ? intval(UPLOAD_CHUNK_TTL) : 86400;
        $threshold = time() - max(3600, $ttl);
        $entries = @scandir($root) ?: [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $root . '/' . $entry;
            if (!is_dir($path)) {
                continue;
            }
            $mtime = @filemtime($path);
            if ($mtime !== false && $mtime < $threshold) {
                $this->removeDirectory($path);
            }
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }

        $items = @scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function moveIncomingFile(string $tmpPath, string $targetPath): bool
    {
        if (@move_uploaded_file($tmpPath, $targetPath)) {
            return true;
        }

        if (PHP_SAPI === 'cli') {
            if (@rename($tmpPath, $targetPath)) {
                return true;
            }
            if (@copy($tmpPath, $targetPath)) {
                @unlink($tmpPath);
                return true;
            }
        }

        return false;
    }

    private function generateStoredFileName(string $fileName): string
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $extension = preg_replace('/[^a-z0-9]+/', '', $extension);
        if ($extension === '') {
            $extension = 'bin';
        }
        return 'media_' . bin2hex(random_bytes(20)) . '.' . $extension;
    }

    private function parseIniSizeToBytes($value): int
    {
        $text = trim(strtolower(strval($value ?? '')));
        if ($text === '' || $text === '-1') {
            return 0;
        }

        $number = floatval($text);
        $unit = substr($text, -1);
        switch ($unit) {
            case 'g':
                $number *= 1024;
            case 'm':
                $number *= 1024;
            case 'k':
                $number *= 1024;
                break;
            default:
                break;
        }

        return max(0, intval(round($number)));
    }

    private function getRecommendedChunkSize(): int
    {
        $configured = defined('UPLOAD_CHUNK_SIZE') ? intval(UPLOAD_CHUNK_SIZE) : (8 * 1024 * 1024);
        $uploadMax = $this->parseIniSizeToBytes(ini_get('upload_max_filesize'));
        $postMax = $this->parseIniSizeToBytes(ini_get('post_max_size'));
        $serverLimit = 0;

        if ($uploadMax > 0 && $postMax > 0) {
            $serverLimit = min($uploadMax, $postMax);
        } elseif ($uploadMax > 0) {
            $serverLimit = $uploadMax;
        } elseif ($postMax > 0) {
            $serverLimit = $postMax;
        }

        if ($serverLimit > 0) {
            // multipart overhead safety margin
            $configured = min($configured, max(256 * 1024, $serverLimit - (256 * 1024)));
        }

        $aligned = max(256 * 1024, intval(floor($configured / (256 * 1024)) * (256 * 1024)));
        return $aligned;
    }

    private function getReceivedChunkIndexes(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $entries = @scandir($dir) ?: [];
        $indexes = [];
        foreach ($entries as $entry) {
            if (preg_match('/^chunk_(\d{6})\.part$/', $entry, $matches)) {
                $indexes[] = intval($matches[1]);
            }
        }
        sort($indexes, SORT_NUMERIC);
        return $indexes;
    }

    private function chunkFilePath(string $dir, int $chunkIndex): string
    {
        return sprintf('%s/chunk_%06d.part', $dir, $chunkIndex);
    }

    private function detectMediaType(string $fileName, string $fileType)
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $normalizedType = strtolower(trim($fileType));
        $videoExtensions = ['mp4', 'webm', 'ogg', 'ogv', 'mov', 'm4v', '3gp', '3g2'];
        $imageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif', 'bmp'];
        $genericBinaryTypes = ['', 'application/octet-stream', 'binary/octet-stream'];

        if (in_array($extension, $videoExtensions, true) && in_array($normalizedType, ALLOWED_VIDEO_TYPES, true)
            || (in_array($normalizedType, $genericBinaryTypes, true) && in_array($extension, $videoExtensions, true))
        ) {
            return 'video';
        }

        if (in_array($extension, $imageExtensions, true) && in_array($normalizedType, ALLOWED_IMAGE_TYPES, true)
            || (in_array($normalizedType, $genericBinaryTypes, true) && in_array($extension, $imageExtensions, true))
        ) {
            return 'image';
        }

        return false;
    }

    private function getUploadErrorMessage(int $errorCode): string
    {
        switch ($errorCode) {
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                return 'サーバーのUpload上限を超えています。分割Uploadで再試行してください。';
            case UPLOAD_ERR_PARTIAL:
                return 'Uploadが途中で中断されました。通信Statusをconfirmationして再試行してください。';
            case UPLOAD_ERR_NO_FILE:
                return 'Uploadするファイルが見つかりませんでした。';
            case UPLOAD_ERR_NO_TMP_DIR:
                return 'サーバーの一時Save先が不足しています。';
            case UPLOAD_ERR_CANT_WRITE:
                return 'サーバーへの書き込みに失敗しました。';
            case UPLOAD_ERR_EXTENSION:
                return 'サーバー拡張によりUploadがStopしました。';
            default:
                return 'ファイルのFailed to upload。';
        }
    }

    private function storeUploadedMediaRecord(int $projectId, int $userId, string $originalFileName, string $mediaType, string $localPath, int $fileSize): array
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($localPath);
        $allowed = $mediaType === 'video'
            ? array_merge(ALLOWED_VIDEO_TYPES, ['application/ogg'])
            : array_merge(ALLOWED_IMAGE_TYPES, ['image/bmp','image/x-ms-bmp']);
        if (!in_array($mime, $allowed, true) || $mime === 'image/svg+xml') {
            @unlink($localPath);
            throw new RuntimeException('Unsupported media content.');
        }
        $webPath = $this->toWebPath($localPath);
        $duration = null;
        if ($mediaType === 'video') {
            $duration = $this->getVideoDuration($localPath);
        }

        $mediaData = [
            'project_id' => $projectId,
            'file_name' => $originalFileName,
            'file_path' => $webPath,
            'file_type' => $mediaType,
            'file_size' => $fileSize,
            'duration' => $duration,
            'source_duration' => $duration,
            'edited_duration' => $duration,
            'edit_plan_json' => json_encode($this->buildDefaultEditPlan($duration), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_by' => $userId
        ];

        try {
            $this->db->beginTransaction();
            $mediaId = $this->db->insert('media_files', $mediaData);
            if (!$mediaId || !$this->db->insert('timeline', [
                'project_id' => $projectId,
                'media_id' => $mediaId,
                'start_time' => 0,
                'end_time' => $duration ?: 10
            ])) {
                throw new RuntimeException('Could not register media.');
            }
            $this->db->commit();
        } catch (Throwable $error) {
            @unlink($localPath);
            $this->db->rollback();
            throw $error;
        }

        $result = [
            'id' => $mediaId,
            'file_name' => $originalFileName,
            'file_type' => $mediaType,
            'file_path' => $webPath,
            'file_size' => $fileSize,
            'duration' => $duration,
            'source_duration' => $duration,
            'edited_duration' => $duration,
            'edit_plan_json' => json_encode($this->buildDefaultEditPlan($duration), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'message' => 'ファイルがUploadされました。'
        ];

        if ($mediaType === 'video') {
            $this->queueEditorProxyGeneration($result + ['project_id' => $projectId], $localPath);
        }

        return $this->attachEditorMediaSource($result);
    }

    public function updateMedia($mediaId, array $data, $userId)
    {
        $media = $this->db->fetchRow("SELECT * FROM media_files WHERE id = ?", [intval($mediaId)]);
        if (!$media) {
            throw new Exception('The media file could not be found.');
        }

        if (!class_exists('AccessControl')) {
            require_once __DIR__ . '/AccessControl.php';
        }
        $access = new AccessControl($this->db);
        if (!$access->canManageProject($userId, intval($media['project_id'] ?? 0))) {
            throw new Exception('このメディアをupdateするauthorityがありません。');
        }

        $sourceDuration = array_key_exists('source_duration', $data)
            ? max(0.1, floatval($data['source_duration']))
            : floatval($media['source_duration'] ?? $media['duration'] ?? 10);

        $payload = [];
        if (array_key_exists('file_name', $data)) {
            $fileName = trim(strval($data['file_name'] ?? ''));
            if ($fileName !== '') {
                $payload['file_name'] = mb_substr($fileName, 0, 255);
            }
        }

        if (array_key_exists('edit_plan_json', $data) || array_key_exists('edited_duration', $data) || array_key_exists('source_duration', $data)) {
            $payload = array_merge(
                $payload,
                $this->buildMediaEditColumns(
                    $sourceDuration,
                    $data['edit_plan_json'] ?? ($media['edit_plan_json'] ?? null),
                    array_key_exists('edited_duration', $data) ? floatval($data['edited_duration']) : null
                )
            );
        }

        if (empty($payload)) {
            return $this->getMedia($mediaId);
        }

        $this->db->update('media_files', $payload, 'id = ?', [intval($mediaId)]);
        return $this->getMedia($mediaId);
    }

    public function uploadMediaChunk($file, array $payload, $userId): array
    {
        $this->prepareUploadRuntime();
        $this->cleanupStaleChunkUploads();

        $projectId = intval($payload['project_id'] ?? 0);
        $uploadId = $this->sanitizeUploadId($payload['upload_id'] ?? '');
        $chunkIndex = intval($payload['chunk_index'] ?? -1);
        $totalChunks = intval($payload['total_chunks'] ?? 0);
        $chunkSize = intval($payload['chunk_size'] ?? 0);
        $fileName = trim(strval($payload['file_name'] ?? ''));
        $fileType = trim(strval($payload['file_type'] ?? ''));
        $totalSize = intval($payload['file_size'] ?? 0);

        if ($projectId <= 0) {
            throw new Exception('A manual ID is required.');
        }
        if ($chunkIndex < 0 || $totalChunks <= 0 || $chunkIndex >= $totalChunks) {
            throw new Exception('チャンク情報が不正です。');
        }
        if ($fileName === '' || $totalSize <= 0) {
            throw new Exception('Uploadsubjectファイルの情報が不足しています。');
        }
        if ($totalSize > MAX_FILE_SIZE) {
            throw new Exception('ファイルサイズがlargeきすぎます。最large' . (MAX_FILE_SIZE / 1024 / 1024) . 'MBまでです。');
        }
        if (!is_array($file) || intval($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new Exception($this->getUploadErrorMessage(intval($file['error'] ?? UPLOAD_ERR_NO_FILE)));
        }

        if ($chunkSize < 1 || $chunkSize > 8 * 1024 * 1024 || $totalChunks > 16384
            || $totalChunks !== intdiv($totalSize - 1, $chunkSize) + 1
            || (int)$file['size'] !== min($chunkSize, $totalSize - $chunkIndex * $chunkSize)) {
            throw new Exception('Invalid upload chunk length or count.');
        }
        $mediaType = $this->detectMediaType($fileName, $fileType);
        if ($mediaType === false) {
            throw new Exception('このファイル形式はサポートされていません。');
        }

        $this->ensureProjectUploadAccess($projectId, $userId);

        $dir = $this->getChunkUploadDir($uploadId);
        $this->ensureDirectory($dir);

        $metaPath = $dir . '/meta.json';
        $meta = [
            'project_id' => $projectId,
            'user_id' => intval($userId),
            'file_name' => $fileName,
            'file_type' => $fileType,
            'file_size' => $totalSize,
            'total_chunks' => $totalChunks,
            'chunk_size' => $chunkSize > 0 ? $chunkSize : $this->getRecommendedChunkSize(),
            'updated_at' => time()
        ];

        if (is_file($metaPath)) {
            $existing = json_decode(strval(file_get_contents($metaPath)), true);
            if (!is_array($existing)
                || intval($existing['project_id'] ?? 0) !== $projectId
                || intval($existing['user_id'] ?? 0) !== intval($userId)
                || intval($existing['total_chunks'] ?? 0) !== $totalChunks
                || intval($existing['chunk_size'] ?? 0) !== $chunkSize
                || strval($existing['file_type'] ?? '') !== $fileType
                || strval($existing['file_name'] ?? '') !== $fileName
                || intval($existing['file_size'] ?? 0) !== $totalSize
            ) {
                throw new Exception('同じUpload識別子で別のファイルが送信されています。');
            }
            $meta = $existing;
            $meta['updated_at'] = time();
        }

        $encoded = json_encode($meta, JSON_THROW_ON_ERROR);
        if (file_put_contents($metaPath . '.tmp', $encoded, LOCK_EX) !== strlen($encoded)
            || !rename($metaPath . '.tmp', $metaPath)) {
            throw new RuntimeException('Cannot persist upload state.');
        }

        $chunkPath = $this->chunkFilePath($dir, $chunkIndex);
        $incomingSize = intval($file['size'] ?? 0);
        if (is_file($chunkPath) && intval(@filesize($chunkPath) ?: 0) === $incomingSize) {
            return [
                'upload_id' => $uploadId,
                'chunk_index' => $chunkIndex,
                'total_chunks' => $totalChunks,
                'received_size' => $incomingSize,
                'message' => '既存チャンクを再利用しました。'
            ];
        }

        $this->requireSpace($dir, $incomingSize);
        $tmpChunkPath = $chunkPath . '.tmp';
        @unlink($tmpChunkPath);
        if (!$this->moveIncomingFile(strval($file['tmp_name']), $tmpChunkPath)) {
            throw new Exception('チャンクのSaveに失敗しました。');
        }
        if (!@rename($tmpChunkPath, $chunkPath)) {
            @unlink($tmpChunkPath);
            throw new Exception('チャンクの配置に失敗しました。');
        }

        return [
            'upload_id' => $uploadId,
            'chunk_index' => $chunkIndex,
            'total_chunks' => $totalChunks,
            'received_size' => @filesize($chunkPath) ?: 0,
            'message' => 'チャンクを受信しました。'
        ];
    }

    public function getChunkUploadStatus(array $payload, $userId): array
    {
        $this->prepareUploadRuntime();
        $this->cleanupStaleChunkUploads();

        $uploadId = $this->sanitizeUploadId($payload['upload_id'] ?? '');
        $dir = $this->getChunkUploadDir($uploadId);
        $metaPath = $this->getChunkMetaPath($uploadId);
        $recommendedChunkSize = $this->getRecommendedChunkSize();

        if (!is_file($metaPath)) {
            return [
                'upload_id' => $uploadId,
                'exists' => false,
                'received_chunks' => [],
                'recommended_chunk_size' => $recommendedChunkSize,
                'max_file_size' => intval(MAX_FILE_SIZE)
            ];
        }

        $meta = json_decode(strval(file_get_contents($metaPath)), true);
        if (!is_array($meta)) {
            throw new Exception('分割Upload情報の読み込みに失敗しました。');
        }
        if (intval($meta['user_id'] ?? 0) !== intval($userId)) {
            throw new Exception('このUploadStatusをconfirmationするauthorityがありません。');
        }

        $receivedChunks = $this->getReceivedChunkIndexes($dir);
        return [
            'upload_id' => $uploadId,
            'exists' => true,
            'file_name' => strval($meta['file_name'] ?? ''),
            'file_size' => intval($meta['file_size'] ?? 0),
            'file_type' => strval($meta['file_type'] ?? ''),
            'project_id' => intval($meta['project_id'] ?? 0),
            'total_chunks' => intval($meta['total_chunks'] ?? 0),
            'chunk_size' => intval($meta['chunk_size'] ?? $recommendedChunkSize),
            'received_chunks' => $receivedChunks,
            'received_count' => count($receivedChunks),
            'recommended_chunk_size' => $recommendedChunkSize,
            'max_file_size' => intval(MAX_FILE_SIZE)
        ];
    }

    // Keep acknowledged parts intact when an assembly would consume the reserve.
    private function requireSpace(string $dir, int $bytes): void
    {
        $available = @disk_free_space($dir);
        $reserve = defined('MEDIA_RESERVE_BYTES') ? max(0, (int)MEDIA_RESERVE_BYTES) : 268435456;
        if ($available !== false && $available - $bytes < $reserve) {
            throw new MediaStorageFull('Insufficient storage. Free space and retry this file.');
        }
    }

    public function completeChunkUpload(array $payload, $userId): array
    {
        $this->prepareUploadRuntime();

        $uploadId = $this->sanitizeUploadId($payload['upload_id'] ?? '');
        $dir = $this->getChunkUploadDir($uploadId);
        $metaPath = $this->getChunkMetaPath($uploadId);
        if (!is_file($metaPath)) {
            throw new Exception('分割Upload情報が見つかりません。再度Uploadしてください。');
        }

        $meta = json_decode(strval(file_get_contents($metaPath)), true);
        if (!is_array($meta)) {
            throw new Exception('分割Upload情報の読み込みに失敗しました。');
        }
        if (intval($meta['user_id'] ?? 0) !== intval($userId)) {
            throw new Exception('このUploadを完了するauthorityがありません。');
        }

        $projectId = intval($meta['project_id'] ?? 0);
        $fileName = strval($meta['file_name'] ?? '');
        $fileType = strval($meta['file_type'] ?? '');
        $fileSize = intval($meta['file_size'] ?? 0);
        $totalChunks = intval($meta['total_chunks'] ?? 0);

        if ($projectId <= 0 || $fileName === '' || $totalChunks <= 0) {
            throw new Exception('分割Upload情報が不正です。');
        }

        $this->ensureProjectUploadAccess($projectId, $userId);
        $mediaType = $this->detectMediaType($fileName, $fileType);
        if ($mediaType === false) {
            throw new Exception('このファイル形式はサポートされていません。');
        }

        $uploadDir = $this->getProjectUploadDir($projectId);
        $this->ensureDirectory($uploadDir);
        $storedFileName = $this->generateStoredFileName($fileName);
        $targetPath = $uploadDir . $storedFileName;

        $this->requireSpace($uploadDir, $fileSize);
        $output = @fopen($targetPath, 'wb');
        if (!$output) {
            throw new Exception('結合先ファイルを作成できませんでした。');
        }

        try {
            for ($index = 0; $index < $totalChunks; $index++) {
                $chunkPath = $this->chunkFilePath($dir, $index);
                if (!is_file($chunkPath)) {
                    throw new Exception('不足しているチャンクがあります。');
                }

                $input = @fopen($chunkPath, 'rb');
                if (!$input) {
                    throw new Exception('チャンクの読み込みに失敗しました。');
                }

                while (!feof($input)) {
                    $buffer = fread($input, 1024 * 1024);
                    if ($buffer === false) {
                        fclose($input);
                        throw new Exception('チャンクの読み込み中にErrorが発生しました。');
                    }
                    if (fwrite($output, $buffer) !== strlen($buffer)) {
                        fclose($input);
                        throw new MediaStorageFull('Incomplete write. Check available storage.');
                    }
                }
                fclose($input);
            }
        } catch (Exception $error) {
            fclose($output);
            @unlink($targetPath);
            throw $error;
        }

        fclose($output);

        clearstatcache(true, $targetPath);
        $assembledSize = @filesize($targetPath) ?: 0;
        if ($fileSize > 0 && $assembledSize !== $fileSize) {
            @unlink($targetPath);
            throw new Exception('Uploadされたファイルサイズが一致しません。再試行してください。');
        }

        $result = $this->storeUploadedMediaRecord($projectId, intval($userId), $fileName, $mediaType, $targetPath, $assembledSize);
        $this->removeDirectory($dir);
        return $result;
    }

    public function cancelChunkUpload(array $payload, $userId): array
    {
        $uploadId = $this->sanitizeUploadId($payload['upload_id'] ?? '');
        $dir = $this->getChunkUploadDir($uploadId);
        $metaPath = $this->getChunkMetaPath($uploadId);
        if (is_file($metaPath)) {
            $meta = json_decode(strval(file_get_contents($metaPath)), true);
            if (is_array($meta) && intval($meta['user_id'] ?? 0) !== intval($userId)) {
                throw new Exception('このUploadを操作するauthorityがありません。');
            }
        }
        $this->removeDirectory($dir);
        return ['message' => '分割Uploadを破棄しました。'];
    }

    /**
     * メディアファイルのUpload
     */
    public function uploadMedia($file, $projectId, $userId)
    {
        $this->prepareUploadRuntime();
        $this->ensureProjectUploadAccess($projectId, $userId);

        // ファイル情報の取得
        $fileName = strval($file['name'] ?? '');
        $fileSize = intval($file['size'] ?? 0);
        $fileTmpName = strval($file['tmp_name'] ?? '');
        $fileType = trim(strval($file['type'] ?? ''));
        $fileError = intval($file['error'] ?? UPLOAD_ERR_NO_FILE);

        // Errorチェック
        if ($fileError !== 0) {
            throw new Exception($this->getUploadErrorMessage($fileError));
        }
        if ($fileName === '' || $fileTmpName === '') {
            throw new Exception('Uploadされたファイルの情報が不足しています。');
        }

        // ファイルサイズチェック
        if ($fileSize > MAX_FILE_SIZE) {
            throw new Exception('ファイルサイズがlargeきすぎます。最large' . (MAX_FILE_SIZE / 1024 / 1024) . 'MBまでです。');
        }

        // ファイルタイプの検証
        $mediaType = $this->detectMediaType($fileName, $fileType);
        if ($mediaType === false) {
            throw new Exception('このファイル形式はサポートされていません。');
        }

        // ファイル名を一意にする
        $newFileName = $this->generateStoredFileName($fileName);

        // Uploadディレクトリの作成
        $uploadDir = $this->getProjectUploadDir(intval($projectId));
        $this->ensureDirectory($uploadDir);

        $filePath = $uploadDir . $newFileName;

        // ファイルの移動
        if (!$this->moveIncomingFile($fileTmpName, $filePath)) {
            error_log("Failed to move file to: $filePath");
            throw new Exception('ファイルのSaveに失敗しました。');
        }

        return $this->storeUploadedMediaRecord(intval($projectId), intval($userId), $fileName, $mediaType, $filePath, $fileSize);
    }
    

    /**
     * メディアファイルのDelete
     */
    public function deleteMedia($mediaId, $userId)
    {
        // メディアファイルの存在confirmation
        $sql = "SELECT m.*, p.created_by AS project_creator 
                FROM media_files m
                JOIN projects p ON m.project_id = p.id
                WHERE m.id = ?";
        $media = $this->db->fetchRow($sql, [$mediaId]);

        if (!$media) {
            throw new Exception('The media file could not be found.');
        }

        // authorityチェック - manualAuthorまたはadministratorのみDelete可能
        $auth = new Auth($this->db);
        if ($media['project_creator'] != $userId && $media['created_by'] != $userId && !$auth->isAdmin($userId)) {
            throw new Exception('このファイルをDeleteするauthorityがありません。');
        }

        try {
            // トランザクション開始
            $this->db->beginTransaction();

            $archiveInfo = $this->archiveDeletedMediaForRecovery($media, intval($userId), 'single_media_delete');

            // タイムラインからのDelete
            $this->db->delete('timeline', 'media_id = ?', [$mediaId]);

            // データベースからのDelete
            $result = $this->db->delete('media_files', 'id = ?', [$mediaId]);

            if (!$result) {
                throw new Exception('メディアファイルのDeleteに失敗しました。');
            }

            // コミット
            $this->db->commit();

            return [
                'message' => $archiveInfo
                    ? 'メディアファイルがDeleteされました。Deleteファイルは退避領域へSaveしました。'
                    : 'メディアファイルがDeleteされました。'
            ];
        } catch (Exception $e) {
            // ロールバック
            $this->db->rollback();
            throw $e;
        }
    }

    /**
     * 動画の長さを取得
     */
    private function getVideoDuration($filePath)
    {
        // FFmpeg等が利用可能な場合はそれを利用してより正確に取得可能
        try {
            if (function_exists('exec')) {
                $command = "ffprobe -protocol_whitelist file -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 " . escapeshellarg($filePath);
                if (defined('MEDIA_SANDBOX') && MEDIA_SANDBOX) {
                    $command = '/bin/sh ' . escapeshellarg(__DIR__.'/../deploy/media-worker.sh')
                        . ' probe ' . escapeshellarg($filePath);
                }
                $output = [];
                exec($command, $output, $returnCode);

                if ($returnCode === 0 && !empty($output[0])) {
                    return floatval($output[0]);
                } else {
                    error_log("FFprobe command failed or not available. Return code: $returnCode");
                }
            }
        } catch (Exception $e) {
            error_log("Error getting video duration: " . $e->getMessage());
        }

        // FFmpegが利用できない場合はデフォルト値を返す
        error_log("Using default duration for video: 10 seconds");
        return 10.0; // デフォルトで10秒と設定
    }
}
