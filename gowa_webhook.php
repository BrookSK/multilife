<?php

declare(strict_types=1);

/**
 * Webhook do GOWA v9 (go-whatsapp-web-multidevice).
 *
 * O próprio sistema grava este endereço em cada aparelho do GOWA (PATCH
 * /devices/{id}/webhook), com o segredo e a lista de eventos:
 *   https://<sistema>/gowa_webhook.php?inst=<instância>
 *
 * POST = evento: confere a assinatura (X-Hub-Signature-256 = HMAC SHA-256 do
 *        corpo com o segredo), converte para o formato do sistema
 *        (app/whatsapp_gowa_inbound.php), grava na mesma fila do chat_webhook.php,
 *        responde 200 na hora (o GOWA espera no máximo 10 s) e processa depois.
 * GET  = só responde "ok" (teste do endereço pelo navegador).
 */

require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/whatsapp_webhook_handler.php';
require_once __DIR__ . '/app/whatsapp_webhook_inbox.php';

if (session_status() === PHP_SESSION_ACTIVE) {
    if (!isset($_COOKIE[session_name()])) {
        @session_destroy();
    } else {
        session_write_close();
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'ok: webhook do GOWA (eventos chegam por POST assinado)';
    exit;
}

ignore_user_abort(true);
@set_time_limit(120);
@ini_set('memory_limit', '256M');

$t0 = microtime(true);
$raw = (string)file_get_contents('php://input');
$signature = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
$hint = trim((string)($_GET['inst'] ?? ''));
if (!preg_match('/^[A-Za-z0-9_.\-]{1,100}$/', $hint)) {
    $hint = '';
}
if ($raw === '' || !wa_gowa_signature_ok($raw, $signature)) {
    wa_event_log('error', 'webhook', 'assinatura_invalida', [
        'instance' => $hint !== '' ? $hint : null,
        'summary' => $raw === '' ? 'Chamada ao webhook do GOWA sem corpo' : 'Webhook do GOWA com assinatura inválida: ignorado (o segredo do aparelho no GOWA é diferente do sistema; use "Gravar webhook em todos" na tela do GOWA)',
        'details' => ['ip' => $_SERVER['REMOTE_ADDR'] ?? null, 'bytes' => strlen($raw), 'temAssinatura' => $signature !== ''],
    ]);
    http_response_code($raw === '' ? 400 : 401);
    exit;
}
try {
    if (time() - (int)wa_gowa_setting('last_webhook_at', '0') >= 60) {
        wa_gowa_setting_save('last_webhook_at', (string)time());
    }
} catch (Throwable $e) {}

$env = json_decode($raw, true);
if (!is_array($env) || !isset($env['event'])) {
    http_response_code(200);
    exit;
}

// Evento de um aparelho do OUTRO sistema (beta x produção, mesmo GOWA): não processa.
// Acontece só enquanto o webhook desse aparelho ainda aponta para cá; o outro sistema
// volta a apontar para ele sozinho (confere a cada 10 min).
$evDevice = (string)($env['session_id'] ?? '');
if ($evDevice !== '' && !wa_gowa_device_is_ours($evDevice)) {
    wa_event_log('warn', 'webhook', 'ignorado_outro_sistema', ['instance' => $hint !== '' ? $hint : null,
        'summary' => 'Evento do GOWA do aparelho "' . $evDevice . '", que é do outro sistema (beta x produção): ignorado aqui']);
    http_response_code(200);
    exit;
}

// GOWA fora de uso (nem nas conversas nem nos grupos): registra e não processa
if (!wa_provider_in_use('gowa')) {
    wa_event_log('warn', 'webhook', 'ignorado_integracao', ['instance' => $hint !== '' ? $hint : null,
        'summary' => 'Evento do GOWA (' . (string)$env['event'] . ') recebido, mas a integração em uso é ' . wa_provider_label() . ' (conversas) / ' . wa_provider_label(wa_groups_provider()) . ' (grupos): ignorado']);
    http_response_code(200);
    exit;
}

$queued = [];
$direct = [];
try {
    $payloads = wa_gowa_translate($env, $hint);
} catch (Throwable $e) {
    $payloads = [];
    wa_event_log('error', 'webhook', 'conversao_falhou', ['instance' => $hint !== '' ? $hint : null,
        'summary' => 'Erro ao ler o webhook do GOWA: ' . mb_substr($e->getMessage(), 0, 200), 'error' => $e,
        'details' => ['inicio' => mb_substr($raw, 0, 500)]]);
}
foreach ($payloads as $p) {
    try {
        $rawP = (string)json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $stored = wa_inbox_store($rawP, $p);
        if ($stored['status'] === 'queued') {
            $queued[] = [(int)$stored['id'], $p];
        } elseif ($stored['status'] === 'unavailable') {
            $direct[] = $p;
        }
        wa_event_log('debug', 'webhook', $stored['status'] === 'duplicate' ? 'recebido_repetido' : 'recebido', [
            'instance' => (string)($p['instance'] ?? '') ?: null,
            'message_id' => (string)($p['data']['key']['id'] ?? '') ?: null,
            'jid' => (string)($p['data']['key']['remoteJid'] ?? '') ?: null,
            'status' => (string)($p['event'] ?? ''), 'ms' => (microtime(true) - $t0) * 1000,
            'summary' => 'GOWA: ' . (string)$env['event'] . ' → ' . (string)($p['event'] ?? '') . ($stored['status'] === 'duplicate' ? ' REPETIDO (ignorado)' : ' recebido e colocado na fila (#' . (int)$stored['id'] . ')'),
        ]);
    } catch (Throwable $e) {
        $direct[] = $p;
    }
}

// Resposta imediata (o GOWA reenvia se passar de 10 s)
$body = '{"status":"ok"}';
http_response_code(200);
header('Content-Type: application/json');
header('Content-Length: ' . strlen($body));
header('Connection: close');
echo $body;
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} elseif (function_exists('litespeed_finish_request')) {
    litespeed_finish_request();
} else {
    while (ob_get_level() > 0) {
        @ob_end_flush();
    }
    flush();
}

foreach ($queued as [$id, $p]) {
    try {
        wa_inbox_process($id, $p);
    } catch (Throwable $e) {
        error_log('[GOWA_WEBHOOK] ' . $e->getMessage());
    }
}
foreach ($direct as $p) {
    try {
        wa_webhook_handle($p);
    } catch (Throwable $e) {
        wa_event_log('error', 'processamento', 'erro_webhook', ['summary' => 'Erro ao processar evento do GOWA: ' . mb_substr($e->getMessage(), 0, 200), 'error' => $e]);
    }
}
try {
    wa_inbox_process_pending(3, 20);
} catch (Throwable $e) {
    error_log('[GOWA_WEBHOOK] pendentes: ' . $e->getMessage());
}
