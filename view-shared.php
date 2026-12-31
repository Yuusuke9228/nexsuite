<?php
// Legacy shared viewer entrypoint. Redirect to the multilingual viewer.
$key = isset($_GET['key']) ? trim((string) $_GET['key']) : '';

if ($key === '') {
    echo '<h1>Error: 共有キーが指定されていません</h1>';
    exit;
}

$params = ['key' => $key];
if (!empty($_GET['id'])) {
    $params['id'] = trim((string) $_GET['id']);
}

header('Location: view.html?' . http_build_query($params), true, 302);
exit;
