<?php
// Run with the PHP development server on loopback and synthetic data only.
if (PHP_SAPI !== 'cli-server') exit;
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');
$path = rawurldecode(explode('?', $_SERVER['REQUEST_URI'], 2)[0]);
if (str_contains($path, '..') || str_contains($path, '//') || str_contains($path, '\\')) {
    http_response_code(404);
    exit;
}
if ($path === '/preview-logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    setcookie('nx_preview', '', ['expires'=>1, 'path'=>'/uploads/', 'httponly'=>true, 'samesite'=>'Strict']);
    exit;
}
if (str_starts_with($path, '/uploads/')) {
    require_once __DIR__.'/../api/config.php';
    require_once __DIR__.'/../api/Database.php';
    require_once __DIR__.'/../api/Auth.php';
    require_once __DIR__.'/../api/AccessControl.php';
    require_once __DIR__.'/../api/KnowledgeAsset.php';
    $allowed = false;
    try {
        $db = Database::getInstance();
        $auth = new Auth($db);
        $token = $_COOKIE['nx_preview'] ?? '';
        if ($token && $auth->validateToken($token)) {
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
if ($path === '/install.php') require dirname(__DIR__).$path;
if (!preg_match('~^/(?:[a-z-]+\.html|(?:favicon|nexsuite-logo)\.(?:ico|svg)|(?:css|js|locales|img|content)/[a-zA-Z0-9_./-]+\.(?:js|css|svg|json|html)|docs/manuals\.png|uploads/[a-zA-Z0-9_./-]+\.(?:mp4|webm|ogg|mov|m4v|jpg|jpeg|gif|png|webp|pdf|xlsx|docx|pptx))$~D', $path) || str_contains($path, '..')) {
    http_response_code(404);
    exit;
}
if ($path === '/index.html') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(dirname(__DIR__).$path);
    return true;
}
return false;
