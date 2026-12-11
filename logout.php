<?php
declare(strict_types=1);

define('APP', true);
require __DIR__ . '/auth.php';

start_app_session();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $_SESSION = [];
    $c = session_get_cookie_params();
    setcookie(session_name(), '', ['expires' => 1, 'path' => $c['path'], 'secure' => $c['secure'], 'httponly' => true, 'samesite' => 'Strict']);
    session_destroy();
}
header('Location: index.php');
