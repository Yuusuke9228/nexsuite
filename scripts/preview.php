<?php
// Only serve via the documented front controller or the loopback preview.
if (PHP_SAPI !== 'cli-server' && PHP_SAPI !== 'fpm-fcgi') exit;
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');
$path = rawurldecode(explode('?', $_SERVER['NX_URI'] ?? $_SERVER['REQUEST_URI'], 2)[0]);
if (PHP_SAPI === 'fpm-fcgi' && empty($_SERVER['NX_URI'])) {
    http_response_code(503);
    exit;
}
if (str_contains($path, '..') || str_contains($path, '//') || str_contains($path, '\\')) {
    http_response_code(404);
    exit;
}
if (str_starts_with($path, '/uploads/')) {
    require_once __DIR__.'/../api/config.php';
    require_once __DIR__.'/../api/Database.php';
    require_once __DIR__.'/../api/Auth.php';
    require_once __DIR__.'/../api/SessionStore.php';
    require_once __DIR__.'/../api/AccessControl.php';
    require_once __DIR__.'/../api/KnowledgeAsset.php';
    $allowed = false;
    try {
        $db = Database::getInstance();
        $auth = new Auth($db);
        $token = $_COOKIE['nx_media'] ?? '';
        if ($token && $auth->validateToken($token) && (new SessionStore($db->pdo()))->active($token)) {
            $uid = $auth->getUserIdFromToken($token);
            if ($uid && $db->fetchRow('SELECT id FROM users WHERE id=? AND is_active=1', [$uid])) {
                if (preg_match('~^/uploads/project_([1-9][0-9]*)/[a-zA-Z0-9_.-]+$~D', $path, $m)) {
                    $allowed = (new AccessControl($db))->canViewProject($uid, (int)$m[1]);
                } elseif (preg_match('~^/uploads/knowledge_assets/asset_([1-9][0-9]*)/[a-zA-Z0-9_.-]+$~D', $path, $m)) {
                    $asset = $db->fetchRow('SELECT * FROM knowledge_assets WHERE id=?', [$m[1]]);
                    $allowed = $asset && (new KnowledgeAsset($db))->canViewAsset($uid, $asset);
                }
            }
        }
    } catch (Throwable $error) {
        $allowed = false;
    }
    if (!$allowed) {
        http_response_code(404);
        exit;
    }
    require_once __DIR__.'/../api/MediaStream.php';
    MediaStream::send($path);
    return true;
}
if ($path === '/') $path = '/index.html';
if (preg_match('~^/api/(api|setup)\.php$~D', $path)) {
    require dirname(__DIR__) . $path;
    return true;
}
if (!preg_match('~^/(?:[a-z-]+\.html|(?:favicon|nexsuite-logo)\.(?:ico|svg)|(?:css|js|locales|img|content)/[a-zA-Z0-9_./-]+\.(?:js|css|svg|json|html)|docs/manuals\.png)$~D', $path) || str_contains($path, '..')) {
    http_response_code(404);
    exit;
}
$file = dirname(__DIR__).$path;
if (!is_file($file) || realpath($file) !== $file) {
    http_response_code(404);
    exit;
}
$mime = ['html'=>'text/html','css'=>'text/css','js'=>'text/javascript','json'=>'application/json',
    'svg'=>'image/svg+xml','ico'=>'image/x-icon','png'=>'image/png'];
header('Content-Type: '.$mime[pathinfo($file, PATHINFO_EXTENSION)]);
readfile($file);
return true;
