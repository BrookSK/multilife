<?php

declare(strict_types=1);

/**
 * POST /api/wa-extension/claim — a extensão pede a próxima tarefa do número dela
 * (a cada ~5 s). Também é o sinal de "estou online".
 * Corpo: {"phone":"5517911110000","wa_ready":true,"version":"0.6.0"}
 *        (0.7.0+: também "paused", "paused_until" e "counters")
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
$waReady = array_key_exists('wa_ready', $body) ? (bool)$body['wa_ready'] : true;
wa_ext_device_touch($phone, $waReady, (string)($body['version'] ?? wax_version()), true);
// Estado e contadores da extensão (0.7.0+): pausada pelo freio dela e o que ela já fez.
try {
    db()->prepare('UPDATE wa_extension_devices SET ext_paused = ?, ext_paused_until = ?, ext_counters = ? WHERE phone = ?')
        ->execute([
            !empty($body['paused']) ? 1 : 0,
            ($body['paused_until'] ?? '') !== '' ? mb_substr((string)$body['paused_until'], 0, 40) : null,
            is_array($body['counters'] ?? null) ? mb_substr((string)json_encode($body['counters']), 0, 500) : null,
            $phone,
        ]);
} catch (Throwable $e) {}

if (!$waReady) {
    // WhatsApp Web ainda carregando: não entrega nada (a tarefa espera).
    wax_out(200, ['task' => null, 'reason' => 'empty', 'retry_after' => null]);
}
try {
    wax_out(200, wa_ext_claim($phone));
} catch (Throwable $e) {
    error_log('[WA_EXT] claim: ' . $e->getMessage());
    wax_out(500, ['ok' => false, 'error' => 'erro ao buscar a tarefa']);
}
