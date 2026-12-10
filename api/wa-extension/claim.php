<?php

declare(strict_types=1);

/**
 * POST /api/wa-extension/claim — a extensão pede a próxima tarefa do número dela
 * (a cada ~5 s). Também é o sinal de "estou online".
 * Corpo: {"phone":"5517911110000","wa_ready":true,"version":"0.6.0"}
 * Resposta: {"task": null} ou {"task": {...}} (uma por chamada).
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
$waReady = array_key_exists('wa_ready', $body) ? (bool)$body['wa_ready'] : true;
wa_ext_device_touch($phone, $waReady, (string)($body['version'] ?? wax_version()), true);

if (!$waReady) {
    // WhatsApp Web ainda carregando: não entrega nada (a tarefa espera).
    wax_out(200, ['task' => null]);
}
try {
    wax_out(200, ['task' => wa_ext_claim($phone)]);
} catch (Throwable $e) {
    error_log('[WA_EXT] claim: ' . $e->getMessage());
    wax_out(500, ['ok' => false, 'error' => 'erro ao buscar a tarefa']);
}
