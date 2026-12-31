<?php
require_once __DIR__.'/AppConfig.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'GET' || ($_GET['action'] ?? '') !== 'status') {
    http_response_code(403);
    exit;
}
echo json_encode(['installed'=>AppConfig::isLocalConfigPresent() && AppConfig::hasInstallLock()]);
