<?php

class AppConfig
{
    private static $bootstrapped = false;
    private static $configSource = 'defaults';

    public static function bootstrap()
    {
        if (self::$bootstrapped) {
            return;
        }

        $localPath = self::getLocalConfigPath();
        if (is_file($localPath)) {
            require_once $localPath;
            self::$configSource = 'config.local.php';
        }

        self::defineConstant('APP_ROOT_PATH', dirname(__DIR__));

        // データベース設定
        self::defineConstant('DB_HOST', 'localhost');
        self::defineConstant('DB_PORT', 3306);
        self::defineConstant('DB_SOCKET', '');
        self::defineConstant('DB_NAME', 'video_manual_app');
        self::defineConstant('DB_USER', '');
        self::defineConstant('DB_PASS', '');
        self::defineConstant('DB_CHARSET', 'utf8mb4');

        // アプリケーション設定
        self::defineConstant('APP_NAME', 'NexSuite');
        self::defineConstant('APP_URL', 'http://localhost/video-manual-app');
        self::defineConstant('APP_BASE_PATH', '/video-manual-app');
        self::defineConstant('ALLOWED_ORIGINS', 'none');

        // ファイルUpload設定
        self::defineConstant('UPLOAD_DIR', dirname(__DIR__) . '/uploads/');
        self::defineConstant('UPLOAD_TMP_DIR', rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'video-manual-app-chunks' . DIRECTORY_SEPARATOR);
        self::defineConstant('MAX_FILE_SIZE', 4 * 1024 * 1024 * 1024);
        self::defineConstant('UPLOAD_CHUNK_SIZE', 8 * 1024 * 1024);
        self::defineConstant('UPLOAD_CHUNK_TTL', 24 * 60 * 60);
        self::defineConstant('ALLOWED_VIDEO_TYPES', [
            'video/mp4',
            'video/webm',
            'video/ogg',
            'video/quicktime',
            'video/x-quicktime',
            'video/mov',
            'video/x-m4v',
            'video/3gpp',
            'video/3gpp2'
        ]);
        self::defineConstant('ALLOWED_IMAGE_TYPES', [
            'image/jpeg',
            'image/jpg',
            'image/pjpeg',
            'image/png',
            'image/gif',
            'image/svg+xml',
            'image/webp',
            'image/heic',
            'image/heif',
            'image/heic-sequence',
            'image/heif-sequence',
            'image/bmp',
            'image/x-ms-bmp'
        ]);

        // セッション・Error設定
        self::defineConstant('SESSION_COOKIE_SECURE', 0);
        self::defineConstant('DISPLAY_ERRORS', 0);
        self::defineConstant('APP_TIMEZONE', 'Asia/Tokyo');
        self::defineConstant('CSRF_TOKEN_SECRET', bin2hex(random_bytes(32)));

        // STT 設定（DB Not set時のフォールバック）
        self::defineConstant('OPENAI_API_KEY', '');
        self::defineConstant('OPENAI_STT_MODEL', 'whisper-1');
        self::defineConstant('OPENAI_STT_ENDPOINT', 'https://api.openai.com/v1/audio/transcriptions');
        self::defineConstant('LOCAL_STT_MODEL', 'small');
        self::defineConstant('LOCAL_STT_COMPUTE_TYPE', 'int8');
        self::defineConstant('FASTER_WHISPER_COMMAND', '');
        self::defineConstant('WHISPER_CLI_COMMAND', '');
        self::defineConstant('LOCAL_TRANSLATION_COMMAND', '');

        @mkdir(dirname(__DIR__) . '/logs', 0755, true);
        @mkdir(dirname(__DIR__) . '/uploads', 0755, true);
        @mkdir(UPLOAD_TMP_DIR, 0755, true);

        ini_set('session.cookie_httponly', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_secure', intval(SESSION_COOKIE_SECURE) ? '1' : '0');
        ini_set('display_errors', intval(DISPLAY_ERRORS) ? '1' : '0');
        ini_set('log_errors', '1');
        ini_set('error_log', dirname(__DIR__) . '/logs/error.log');
        @ini_set('max_execution_time', '300');
        @ini_set('memory_limit', '512M');

        date_default_timezone_set(APP_TIMEZONE);

        self::$bootstrapped = true;
    }

    public static function getConfigSource()
    {
        self::bootstrap();
        return self::$configSource;
    }

    public static function getLocalConfigPath()
    {
        return __DIR__ . '/config.local.php';
    }

    public static function getInstallLockPath()
    {
        return dirname(__DIR__) . '/installed.lock';
    }

    public static function hasInstallLock()
    {
        return is_file(self::getInstallLockPath());
    }

    public static function isLocalConfigPresent()
    {
        return is_file(self::getLocalConfigPath());
    }

    public static function isLocalConfigWritable()
    {
        $path = self::getLocalConfigPath();
        if (is_file($path)) {
            return is_writable($path);
        }
        return is_writable(dirname($path));
    }

    public static function isInstallLockWritable()
    {
        $path = self::getInstallLockPath();
        if (is_file($path)) {
            return is_writable($path);
        }
        return is_writable(dirname($path));
    }

    public static function getPublicSummary()
    {
        self::bootstrap();

        return [
            'app_name' => APP_NAME,
            'config_source' => self::getConfigSource(),
            'app_url' => APP_URL,
            'app_base_path' => APP_BASE_PATH
        ];
    }

    public static function getInternalSummary()
    {
        self::bootstrap();

        return [
            'app_name' => APP_NAME,
            'config_source' => self::getConfigSource(),
            'app_url' => APP_URL,
            'app_base_path' => APP_BASE_PATH,
            'allowed_origins' => ALLOWED_ORIGINS,
            'upload_dir' => UPLOAD_DIR,
            'local_config_path' => self::getLocalConfigPath(),
            'install_lock_path' => self::getInstallLockPath(),
            'local_config_writable' => self::isLocalConfigWritable(),
            'install_lock_writable' => self::isInstallLockWritable()
        ];
    }

    public static function normalizeBasePath($path)
    {
        $path = trim(strval($path));
        if ($path === '' || $path === '/') {
            return '';
        }

        $normalized = '/' . trim($path, '/');
        return $normalized === '/' ? '' : $normalized;
    }

    public static function normalizeAllowedOrigins($origins, $appUrl)
    {
        $origins = trim(strval($origins));
        if ($origins !== '') {
            return $origins;
        }

        $parsed = parse_url(strval($appUrl));
        if (!$parsed || empty($parsed['scheme']) || empty($parsed['host'])) {
            return '*';
        }

        $origin = $parsed['scheme'] . '://' . $parsed['host'];
        if (!empty($parsed['port'])) {
            $origin .= ':' . $parsed['port'];
        }

        return $origin;
    }

    public static function buildGeneratedConfig(array $config)
    {
        $appUrl = trim(strval($config['app_url'] ?? ''));
        $basePath = self::normalizeBasePath($config['app_base_path'] ?? '');
        $allowedOrigins = self::normalizeAllowedOrigins($config['allowed_origins'] ?? '', $appUrl);
        $csrfSecret = trim(strval($config['csrf_token_secret'] ?? ''));
        if ($csrfSecret === '') {
            $csrfSecret = bin2hex(random_bytes(24));
        }

        $settings = [
            'DB_HOST' => strval($config['db_host'] ?? ''),
            'DB_PORT' => intval($config['db_port'] ?? 3306),
            'DB_SOCKET' => strval($config['db_socket'] ?? ''),
            'DB_NAME' => strval($config['db_name'] ?? ''),
            'DB_USER' => strval($config['db_user'] ?? ''),
            'DB_PASS' => strval($config['db_pass'] ?? ''),
            'DB_CHARSET' => strval($config['db_charset'] ?? 'utf8mb4'),
            'APP_NAME' => strval($config['app_name'] ?? APP_NAME),
            'APP_URL' => $appUrl,
            'APP_BASE_PATH' => $basePath,
            'ALLOWED_ORIGINS' => $allowedOrigins,
            'SESSION_COOKIE_SECURE' => !empty($config['session_cookie_secure']) ? 1 : 0,
            'DISPLAY_ERRORS' => !empty($config['display_errors']) ? 1 : 0,
            'APP_TIMEZONE' => strval($config['app_timezone'] ?? APP_TIMEZONE),
            'CSRF_TOKEN_SECRET' => $csrfSecret,
            'OPENAI_API_KEY' => strval($config['openai_api_key'] ?? ''),
            'OPENAI_STT_MODEL' => strval($config['openai_stt_model'] ?? 'whisper-1'),
            'OPENAI_STT_ENDPOINT' => strval($config['openai_stt_endpoint'] ?? 'https://api.openai.com/v1/audio/transcriptions'),
            'LOCAL_STT_MODEL' => strval($config['local_stt_model'] ?? 'small'),
            'LOCAL_STT_COMPUTE_TYPE' => strval($config['local_stt_compute_type'] ?? 'int8'),
            'FASTER_WHISPER_COMMAND' => strval($config['faster_whisper_command'] ?? ''),
            'WHISPER_CLI_COMMAND' => strval($config['whisper_cli_command'] ?? ''),
            'LOCAL_TRANSLATION_COMMAND' => strval($config['local_translation_command'] ?? '')
        ];

        $lines = [
            '<?php',
            '// Auto-generated by install.php',
            ''
        ];

        foreach ($settings as $name => $value) {
            $lines[] = "define('" . $name . "', " . self::exportValue($value) . ');';
        }

        $lines[] = '';
        return implode("\n", $lines);
    }

    public static function getWritableConfigValues()
    {
        self::bootstrap();

        return [
            'db_host' => DB_HOST,
            'db_port' => DB_PORT,
            'db_socket' => DB_SOCKET,
            'db_name' => DB_NAME,
            'db_user' => DB_USER,
            'db_pass' => DB_PASS,
            'db_charset' => DB_CHARSET,
            'app_name' => APP_NAME,
            'app_url' => APP_URL,
            'app_base_path' => APP_BASE_PATH,
            'allowed_origins' => ALLOWED_ORIGINS,
            'session_cookie_secure' => defined('SESSION_COOKIE_SECURE') ? SESSION_COOKIE_SECURE : 0,
            'display_errors' => defined('DISPLAY_ERRORS') ? DISPLAY_ERRORS : 0,
            'app_timezone' => defined('APP_TIMEZONE') ? APP_TIMEZONE : 'Asia/Tokyo',
            'csrf_token_secret' => defined('CSRF_TOKEN_SECRET') ? CSRF_TOKEN_SECRET : '',
            'openai_api_key' => defined('OPENAI_API_KEY') ? OPENAI_API_KEY : '',
            'openai_stt_model' => defined('OPENAI_STT_MODEL') ? OPENAI_STT_MODEL : 'whisper-1',
            'openai_stt_endpoint' => defined('OPENAI_STT_ENDPOINT') ? OPENAI_STT_ENDPOINT : 'https://api.openai.com/v1/audio/transcriptions',
            'local_stt_model' => defined('LOCAL_STT_MODEL') ? LOCAL_STT_MODEL : 'small',
            'local_stt_compute_type' => defined('LOCAL_STT_COMPUTE_TYPE') ? LOCAL_STT_COMPUTE_TYPE : 'int8',
            'faster_whisper_command' => defined('FASTER_WHISPER_COMMAND') ? FASTER_WHISPER_COMMAND : '',
            'whisper_cli_command' => defined('WHISPER_CLI_COMMAND') ? WHISPER_CLI_COMMAND : '',
            'local_translation_command' => defined('LOCAL_TRANSLATION_COMMAND') ? LOCAL_TRANSLATION_COMMAND : ''
        ];
    }

    private static function exportValue($value)
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return var_export($value, true);
    }

    private static function defineConstant($name, $value)
    {
        if (!defined($name)) {
            define($name, $value);
        }
    }
}
