<?php

declare(strict_types=1);

/** GET ?q= — destinos para o "Encaminhar" (conversas do usuário e grupos). JSON. */

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('chat.manage');
$userId = (int)(auth_user_id() ?? 0);
session_release();
header('Content-Type: application/json; charset=utf-8');

try {
    echo json_encode(['ok' => true, 'targets' => chat_forward_targets($userId, mb_substr((string)($_GET['q'] ?? ''), 0, 80))], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[CHAT_FORWARD] destinos: ' . $e->getMessage());
    echo json_encode(['ok' => false, 'targets' => [], 'error' => 'Não foi possível carregar as conversas.']);
}
