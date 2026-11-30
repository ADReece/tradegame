<?php
/**
 * Chat endpoint.
 *   GET  api/chat.php?after=<id>   -> {messages: [...]} visible to you, newer than <id>
 *   POST api/chat.php  csrf, text  -> {ok, messages} or {error}
 */
require dirname(__DIR__) . '/includes/bootstrap.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

$pid = current_pid();
$token = csrf_token();
// Polling must not hold the session lock, or every other request this player makes waits on it.
session_write_close();

if (!$pid) {
    http_response_code(401);
    echo json_encode(['error' => 'Log in first.']);
    exit;
}
$after = max(0, (int)($_GET['after'] ?? $_POST['after'] ?? 0));

if (is_post()) {
    if (!hash_equals($token, (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['error' => 'Session expired. Refresh the page.']);
        exit;
    }
    $res = chat_send($pid, (string)($_POST['text'] ?? ''));
    if (isset($res['error'])) {
        http_response_code(422);
        echo json_encode($res);
        exit;
    }
    echo json_encode(['ok' => true, 'messages' => chat_fetch($pid, $after)]);
    exit;
}

echo json_encode(['messages' => chat_fetch($pid, $after)]);
