<?php

declare(strict_types=1);

/** GET: extensões do WhatsApp disponíveis e qual é a deste computador (janela de escolha). */

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('demands.manage');
session_release();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    wa_ext_ensure_schema();
    echo json_encode(['ok' => true] + wa_ext_choices(), JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[WA_EXT] escolha: ' . $e->getMessage());
    echo json_encode(['ok' => false, 'error' => 'Não foi possível listar as extensões do WhatsApp.'], JSON_UNESCAPED_UNICODE);
}
