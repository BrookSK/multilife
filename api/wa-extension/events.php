<?php

declare(strict_types=1);

/**
 * POST /api/wa-extension/events — eventos da extensão (task_received, task_progress,
 * group_ready, task_result, message_ack, group_reaction...).
 * Grava o evento bruto (event_id único: repetido responde 200 e é ignorado) e só então
 * responde 2xx. Erro ao processar fica gravado e o cron tenta de novo.
 * Aceita um evento ou uma lista de eventos.
 */

require __DIR__ . '/_common.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    wax_out(405, ['ok' => false, 'error' => 'use POST']);
}
wax_require_token();

$b = wax_body();
$json = $b['json'];
if (!is_array($json)) {
    wax_out(400, ['ok' => false, 'error' => 'JSON inválido']);
}
$list = (isset($json[0]) && !isset($json['type'])) ? array_values($json) : [$json];
$results = [];
foreach ($list as $env) {
    if (!is_array($env)) {
        continue;
    }
    try {
        $raw = count($list) === 1 ? $b['raw'] : (string)json_encode($env, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $stored = wa_ext_event_store($env, $raw);
    } catch (Throwable $e) {
        error_log('[WA_EXT] gravar evento: ' . $e->getMessage());
        wax_out(500, ['ok' => false, 'error' => 'não foi possível gravar o evento']);
    }
    $phone = wa_ext_phone((string)($env['phone'] ?? ''));
    if ($phone !== '') {
        wa_ext_device_touch($phone, null, (string)($env['version'] ?? wax_version()), false);
    }
    if ($stored['new']) {
        wa_ext_event_process($stored['id']);
    }
    $results[] = ['event_id' => (string)($env['event_id'] ?? ''), 'duplicate' => !$stored['new']];
}
wax_out(200, count($results) === 1 ? ['ok' => true, 'duplicate' => $results[0]['duplicate']] : ['ok' => true, 'results' => $results]);
