<?php

declare(strict_types=1);

/**
 * POST — encaminha uma mensagem do Chat ao Vivo (app/chat_forward.php).
 * Campos: message_id (chat_messages.id), targets[] (JID ou número, até 5), instance (opcional).
 * Resposta JSON: {ok, error, sent, results:[{target, ok, error}], label}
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
session_release(); // o envio pode demorar: não trava as outras telas
@set_time_limit(300);

$targets = $_POST['targets'] ?? [];
if (is_string($targets)) {
    $targets = preg_split('/[\s,;]+/', $targets) ?: [];
}
$targets = array_values(array_filter(array_map(static fn($t) => trim((string)$t), (array)$targets), static fn($t) => $t !== ''));

try {
    $r = chat_forward($userId, (int)($_POST['message_id'] ?? 0), $targets, trim((string)($_POST['instance'] ?? '')));
} catch (Throwable $e) {
    error_log('[CHAT_FORWARD] ' . $e->getMessage());
    $r = ['ok' => false, 'error' => 'Erro ao encaminhar: ' . $e->getMessage(), 'sent' => 0, 'results' => [], 'label' => false];
}
echo json_encode($r, JSON_UNESCAPED_UNICODE);
