<?php
require dirname(__DIR__) . '/includes/bootstrap.php';
header('Content-Type: application/json');
if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['error' => 'Log in first.']);
    exit;
}
if (!is_post()) {
    http_response_code(405);
    echo json_encode(['error' => 'POST only.']);
    exit;
}
$token = (string)($_POST['csrf'] ?? '');
if (!hash_equals(csrf_token(), $token)) {
    http_response_code(403);
    echo json_encode(['error' => 'Session expired. Refresh the page.']);
    exit;
}
try {
    $result = open_crate(current_pid(), (int)($_POST['crate'] ?? 0));
} catch (Throwable $e) {
    error_log('open_crate: ' . $e->getMessage());
    $result = ['error' => 'The crate jammed. Nothing was consumed. Try again.'];
}
echo json_encode($result);
