<?php
// Fake Meta Graph API for local tests. Token "bad" is refused.
if (PHP_SAPI !== 'cli-server') {
    exit;
}
file_put_contents(getenv('MOCK_LOG'), json_encode(['uri' => $_SERVER['REQUEST_URI'], 'post' => $_POST]) . "\n", FILE_APPEND);
header('Content-Type: application/json');
if (($_POST['access_token'] ?? '') === 'bad') {
    http_response_code(400);
    echo '{"error":{"message":"Invalid OAuth access token.","code":190}}';
    return;
}
echo '{"events_received":1,"messages":[]}';
