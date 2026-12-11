<?php

declare(strict_types=1);

/**
 * POST /api/wa-extension/claim — a extensão pede a próxima tarefa do número dela
 * (a cada ~5 s). Também é o sinal de "estou online".
 * Corpo: {"phone":"5517911110000","wa_ready":true,"version":"0.6.0"}
 *        (0.7.0+: também "paused", "paused_until", "counters", "next_create_at",
 *         "heartbeat_only", "reason" e "until"; heartbeat_only = não entrega tarefa;
 *         0.7.1: "next_task_at" — vale o maior entre ele e a pausa sorteada pelo sistema)
 * Resposta: {"task": {...}} (uma por chamada) ou
 *           {"task": null, "reason": "empty|cooldown|cap_reached|number_suspended|off_hours", "retry_after": "ISO"}
 */

require __DIR__ . '/_common.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    wax_out(405, ['ok' => false, 'error' => 'use POST']);
}
wax_require_token();

$body = wax_body()['json'] ?? [];
$phone = wa_ext_phone((string)($body['phone'] ?? ''));
if ($phone === '') {
    wax_out(400, ['ok' => false, 'error' => 'phone ausente ou inválido']);
}
try {
    // Grava o contato e o estado da extensão; heartbeat_only nunca recebe tarefa.
    wax_out(200, wa_ext_claim_request($phone, is_array($body) ? $body : [], (string)($body['version'] ?? wax_version())));
} catch (Throwable $e) {
    error_log('[WA_EXT] claim: ' . $e->getMessage());
    wax_out(500, ['ok' => false, 'error' => 'erro ao buscar a tarefa']);
}
