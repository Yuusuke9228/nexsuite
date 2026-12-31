<?php

require_once __DIR__ . '/AppConfig.php';
require_once __DIR__ . '/MigrationManager.php';
require_once __DIR__ . '/SqlScriptRunner.php';
require_once __DIR__ . '/SystemSettings.php';

class SetupManager
{
    public static function getStatus()
    {
        AppConfig::bootstrap();

        $status = [
            'installed' => false,
            'ready' => false,
            'lock_exists' => AppConfig::hasInstallLock(),
            'config_local_exists' => AppConfig::isLocalConfigPresent(),
            'config_source' => AppConfig::getConfigSource(),
            'public_summary' => AppConfig::getPublicSummary()
        ];

        $inspection = self::inspectConfiguredDatabase();
        $status = array_merge($status, $inspection);
        $status['installed'] = !empty($status['lock_exists']) || !empty($status['core_tables_present']);
        $status['ready'] = !empty($status['db_connected']) && !empty($status['core_tables_present']);

        return $status;
    }

    public static function testConnection($payload)
    {
        $db = self::extractDatabaseConfig($payload);
        $serverPdo = self::createPdo($db, false);
        $databaseExists = self::databaseExists($serverPdo, $db['db_name']);

        $databaseConnected = false;
        $tables = [];
        if ($databaseExists) {
            $dbPdo = self::createPdo($db, true);
            $databaseConnected = true;
            $stmt = $dbPdo->query("SHOW TABLES");
            $tables = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
        }

        return [
            'success' => true,
            'database_exists' => $databaseExists,
            'database_connected' => $databaseConnected,
            'table_count' => count($tables),
            'server_version' => $serverPdo->getAttribute(PDO::ATTR_SERVER_VERSION)
        ];
    }

    public static function install($payload)
    {
        $status = self::getStatus();
        if (!empty($status['installed'])) {
            throw new Exception('このアプリは既にセットアップ済みです。');
        }

        $db = self::extractDatabaseConfig($payload);
        $app = self::extractAppConfig($payload);
        $admin = self::extractAdminConfig($payload);
        $stt = self::extractSttConfig($payload);

        self::assertWritablePreconditions();

        $serverPdo = self::createPdo($db, false);
        if (!self::databaseExists($serverPdo, $db['db_name'])) {
            self::createDatabase($serverPdo, $db['db_name'], $db['db_charset']);
        }

        $dbPdo = self::createPdo($db, true);

        $written = file_put_contents(AppConfig::getLocalConfigPath(), AppConfig::buildGeneratedConfig(array_merge($db, $app, $stt)));
        if ($written === false) {
            throw new Exception('config.local.php の書き込みに失敗しました。');
        }
        self::ensureApplicationDirectories();

        SqlScriptRunner::executeFile($dbPdo, dirname(__DIR__) . '/sql/schema.sql', ['CREATE DATABASE', 'USE']);

        $migrationManager = new MigrationManager($dbPdo);
        $migrationManager->applyPending();

        self::createInitialAdmin($dbPdo, $admin);
        SystemSettings::persistValuesPdo($dbPdo, array_merge($stt, [
            'sample_login_bootstrap_state' => 'disabled'
        ]), null);

        $lockWritten = file_put_contents(AppConfig::getInstallLockPath(), json_encode([
            'installed_at' => date('c'),
            'app_url' => $app['app_url'],
            'db_name' => $db['db_name']
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        if ($lockWritten === false) {
            throw new Exception('installed.lock の書き込みに失敗しました。');
        }

        return [
            'message' => 'Setup completed.',
            'installed' => true
        ];
    }

    private static function inspectConfiguredDatabase()
    {
        $result = [
            'db_connected' => false,
            'core_tables_present' => false
        ];

        try {
            $pdo = self::createPdo([
                'db_host' => defined('DB_HOST') ? DB_HOST : '',
                'db_port' => defined('DB_PORT') ? DB_PORT : 3306,
                'db_socket' => defined('DB_SOCKET') ? DB_SOCKET : '',
                'db_name' => defined('DB_NAME') ? DB_NAME : '',
                'db_user' => defined('DB_USER') ? DB_USER : '',
                'db_pass' => defined('DB_PASS') ? DB_PASS : '',
                'db_charset' => defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4'
            ], true);

            $result['db_connected'] = true;
            $result['core_tables_present'] = self::hasCoreTables($pdo);
        } catch (Exception $e) {
            $result['db_error'] = $e->getMessage();
        }

        return $result;
    }

    private static function hasCoreTables(PDO $pdo)
    {
        foreach (['users', 'projects', 'departments'] as $table) {
            $stmt = $pdo->prepare("
                SELECT TABLE_NAME
                FROM INFORMATION_SCHEMA.TABLES
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = ?
                LIMIT 1
            ");
            $stmt->execute([$table]);
            if (!$stmt->fetchColumn()) {
                return false;
            }
        }
        return true;
    }

    private static function createInitialAdmin(PDO $pdo, array $admin)
    {
        $count = intval($pdo->query("SELECT COUNT(*) FROM users")->fetchColumn());
        if ($count > 0) {
            throw new Exception('users テーブルに既存データがあるため、初期administratorを作成できません。');
        }

        $stmt = $pdo->prepare("
            INSERT INTO users (username, password, email, full_name, role, is_active)
            VALUES (?, ?, ?, ?, 'admin', 1)
        ");
        $stmt->execute([
            $admin['username'],
            password_hash($admin['password'], PASSWORD_DEFAULT),
            $admin['email'],
            $admin['full_name']
        ]);
    }

    private static function createDatabase(PDO $pdo, $dbName, $charset)
    {
        if ($dbName === '') {
            throw new Exception('データベース名が指定されていません。');
        }
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `" . str_replace('`', '``', $dbName) . "` CHARACTER SET " . preg_replace('/[^a-zA-Z0-9_]/', '', $charset));
    }

    private static function databaseExists(PDO $pdo, $dbName)
    {
        $stmt = $pdo->prepare("SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ? LIMIT 1");
        $stmt->execute([$dbName]);
        return (bool) $stmt->fetchColumn();
    }

    private static function createPdo(array $db, $includeDatabase)
    {
        $host = trim(strval($db['db_host'] ?? ''));
        $port = intval($db['db_port'] ?? 3306);
        $socket = trim(strval($db['db_socket'] ?? ''));
        $dbName = trim(strval($db['db_name'] ?? ''));
        $charset = trim(strval($db['db_charset'] ?? 'utf8mb4'));
        $user = strval($db['db_user'] ?? '');
        $pass = strval($db['db_pass'] ?? '');

        if ($host === '' || $user === '') {
            throw new Exception('DBホストとDBユーザーは必須です。');
        }

        $dsn = "mysql:host={$host};charset={$charset}";
        if ($includeDatabase) {
            if ($dbName === '') {
                throw new Exception('データベース名は必須です。');
            }
            $dsn .= ";dbname={$dbName}";
        }
        if ($port > 0) {
            $dsn .= ";port={$port}";
        }
        if ($socket !== '') {
            $dsn .= ";unix_socket={$socket}";
        }

        return new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]);
    }

    private static function extractDatabaseConfig($payload)
    {
        $dbName = trim(strval($payload['db_name'] ?? ''));
        return [
            'db_host' => trim(strval($payload['db_host'] ?? 'localhost')),
            'db_port' => intval($payload['db_port'] ?? 3306),
            'db_socket' => trim(strval($payload['db_socket'] ?? '')),
            'db_name' => $dbName,
            'db_user' => trim(strval($payload['db_user'] ?? '')),
            'db_pass' => strval($payload['db_pass'] ?? ''),
            'db_charset' => trim(strval($payload['db_charset'] ?? 'utf8mb4'))
        ];
    }

    private static function extractAppConfig($payload)
    {
        $appUrl = trim(strval($payload['app_url'] ?? ''));
        if ($appUrl === '') {
            throw new Exception('アプリURLは必須です。');
        }

        return [
            'app_name' => APP_NAME,
            'app_url' => rtrim($appUrl, '/'),
            'app_base_path' => trim(strval($payload['app_base_path'] ?? '')),
            'allowed_origins' => trim(strval($payload['allowed_origins'] ?? '')),
            'csrf_token_secret' => trim(strval($payload['csrf_token_secret'] ?? '')),
            'session_cookie_secure' => !empty($payload['session_cookie_secure']) ? 1 : 0,
            'display_errors' => !empty($payload['display_errors']) ? 1 : 0,
            'app_timezone' => trim(strval($payload['app_timezone'] ?? 'Asia/Tokyo'))
        ];
    }

    private static function extractAdminConfig($payload)
    {
        $username = trim(strval($payload['admin_username'] ?? ''));
        $email = trim(strval($payload['admin_email'] ?? ''));
        $password = strval($payload['admin_password'] ?? '');
        $confirm = strval($payload['admin_password_confirm'] ?? '');

        if ($username === '' || $email === '' || $password === '') {
            throw new Exception('初期administratorの必須項目を入力してください。');
        }
        if ($password !== $confirm) {
            throw new Exception('administratorパスワードが一致しません。');
        }
        if (strlen($password) < 8) {
            throw new Exception('administratorパスワードは8文字以上にしてください。');
        }

        return [
            'username' => $username,
            'email' => $email,
            'full_name' => trim(strval($payload['admin_full_name'] ?? 'administrator')),
            'password' => $password
        ];
    }

    private static function extractSttConfig($payload)
    {
        return [
            'openai_api_key' => trim(strval($payload['openai_api_key'] ?? '')),
            'openai_stt_model' => trim(strval($payload['openai_stt_model'] ?? 'whisper-1')),
            'openai_stt_endpoint' => trim(strval($payload['openai_stt_endpoint'] ?? 'https://api.openai.com/v1/audio/transcriptions')),
            'whisper_cli_command' => trim(strval($payload['whisper_cli_command'] ?? ''))
        ];
    }

    private static function assertWritablePreconditions()
    {
        if (!AppConfig::isLocalConfigWritable()) {
            throw new Exception('config.local.php を書き込めません。api ディレクトリのauthorityをconfirmationしてください。');
        }
        if (!AppConfig::isInstallLockWritable()) {
            throw new Exception('installed.lock を書き込めません。アプリルートのauthorityをconfirmationしてください。');
        }
    }

    private static function ensureApplicationDirectories()
    {
        $directories = [
            dirname(__DIR__) . '/uploads',
            dirname(__DIR__) . '/logs'
        ];

        foreach ($directories as $directory) {
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new Exception('ディレクトリを作成できませんでした: ' . $directory);
            }
        }
    }
}
