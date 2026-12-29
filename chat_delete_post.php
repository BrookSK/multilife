<?php

declare(strict_types=1);

/**
 * POST — apaga uma mensagem do Chat ao Vivo (app/chat_delete.php).
 * Campos: message_id (chat_messages.id), scope ('all' = para todos, 'me' = para mim).
 * Resposta JSON: {ok, error, scope, row_id, key, warning}
 */

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('chat.manage');
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Use POST.']);
    exit;
}
$userId = (int)(auth_user_id() ?? 0);
session_release(); // o WhatsApp pode demorar: não trava as outras telas
@set_time_limit(150);
ignore_user_abort(true); // fechou a aba no meio: o chat ainda é atualizado

try {
    $r = chat_delete($userId, (int)($_POST['message_id'] ?? 0), (string)($_POST['scope'] ?? ''));
} catch (Throwable $e) {
    error_log('[CHAT_DELETE] ' . $e->getMessage());
    $r = ['ok' => false, 'error' => 'Erro ao apagar: ' . $e->getMessage()];
}
echo json_encode($r, JSON_UNESCAPED_UNICODE);
