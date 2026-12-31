<?php
if (PHP_SAPI !== 'cli') exit;
umask(0077);
require_once __DIR__ . '/../api/SetupManager.php';
require_once __DIR__ . '/../api/Database.php';
AppConfig::bootstrap();
$command = $argv[1] ?? '';
if ($command === 'install') {
    if (AppConfig::isLocalConfigPresent() || AppConfig::hasInstallLock()) throw new RuntimeException('Already configured');
    $url = getenv('APP_URL');
    $pass = getenv('ADMIN_PASSWORD');
    $name = getenv('DB_NAME') ?: 'nexsuite';
    if (!preg_match('/^[a-zA-Z0-9_]+$/D', $name) || !filter_var($url, FILTER_VALIDATE_URL)
        || !in_array(parse_url($url, PHP_URL_SCHEME), ['http','https'], true)
        || strlen((string)$pass) < 14 || strlen($pass) > 72) throw new RuntimeException('Check APP_URL, DB_NAME and ADMIN_PASSWORD (14-72 bytes)');
    SetupManager::install([
        'db_host'=>getenv('DB_HOST') ?: 'localhost', 'db_socket'=>getenv('DB_SOCKET') ?: '',
        'db_port'=>getenv('DB_PORT') ?: 3306, 'db_name'=>$name, 'db_user'=>getenv('DB_USER'),
        'db_pass'=>getenv('DB_PASS') ?: '', 'app_url'=>$url, 'app_base_path'=>parse_url($url, PHP_URL_PATH) ?: '',
        'admin_username'=>'admin', 'admin_email'=>getenv('ADMIN_EMAIL') ?: 'admin@example.org',
        'admin_password'=>$pass, 'admin_password_confirm'=>$pass, 'app_timezone'=>'UTC',
        'session_cookie_secure'=>str_starts_with($url, 'https://')
    ]);
} elseif (AppConfig::hasInstallLock() && $command === 'migrate') {
    (new MigrationManager(Database::getInstance()->pdo()))->applyPending();
} elseif (AppConfig::hasInstallLock() && $command === 'demo') {
    $db = Database::getInstance();
    $db->beginTransaction();
    try {
        if ($db->fetchRow('SELECT id FROM projects LIMIT 1') || $db->fetchRow('SELECT id FROM departments LIMIT 1')) throw new RuntimeException('Demo requires empty tables');
        $owner = $db->fetchRow("SELECT id FROM users WHERE role='admin' ORDER BY id LIMIT 1");
        foreach (['Operations'=>'Daily equipment checks','Quality'=>'Visual inspection guide','Logistics'=>'Packing and dispatch'] as $team=>$title) {
            $id = $db->insert('departments', ['name'=>$team]);
            $db->insert('projects', ['title'=>$title, 'created_by'=>$owner['id'], 'department_id'=>$id,
                'default_language'=>'en', 'visibility'=>'company', 'status'=>'draft', 'description'=>'Example training material for '.$team]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
} else {
    exit("Usage: php scripts/manage.php install|migrate|demo\n");
}
echo "Completed: $command\n";
