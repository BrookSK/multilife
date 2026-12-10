<?php

declare(strict_types=1);

/**
 * GET /api/wa-extension/watch?phone=5517911110000&days=7 — mensagens de captação
 * enviadas por este número no período, para a extensão reler as reações delas
 * (depois de reinstalar ou trocar de computador).
 */

require __DIR__ . '/_common.php';

wax_require_token();

$phone = wa_ext_phone((string)($_GET['phone'] ?? ''));
$days = (int)($_GET['days'] ?? 7);
try {
    wax_out(200, ['messages' => wa_ext_watch($phone, $days > 0 ? $days : 7)]);
} catch (Throwable $e) {
    error_log('[WA_EXT] watch: ' . $e->getMessage());
    wax_out(500, ['ok' => false, 'error' => 'erro ao listar as mensagens']);
}
