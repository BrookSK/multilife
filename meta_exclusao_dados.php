<?php

declare(strict_types=1);

/**
 * Callback de exclusão de dados da Meta ("Data Deletion Request URL" do app):
 *   https://<sistema>/meta_exclusao_dados.php
 *
 * A Meta faz POST com signed_request (assinado com a chave secreta do app). O pedido é
 * conferido, registrado (tabela meta_data_deletion_requests) e a resposta traz o link de
 * acompanhamento e o código de confirmação: {"url": "...", "confirmation_code": "..."}.
 * Chave secreta: a mesma da API oficial do WhatsApp (Configurações → API oficial) ou a
 * variável de ambiente META_APP_SECRET.
 * GET mostra as instruções (página /exclusao-de-dados).
 */

require_once __DIR__ . '/app/legal_pages.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: /exclusao-de-dados', true, 302);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$reply = static function (int $status, array $data): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};

$signed = trim((string)($_POST['signed_request'] ?? ''));
if ($signed === '') {
    $reply(400, ['error' => 'signed_request ausente']);
}
$secret = legal_meta_app_secret();
if ($secret === '') {
    error_log('[META_EXCLUSAO] chave secreta do app não configurada (API oficial → app_secret ou META_APP_SECRET)');
    if (function_exists('wa_event_log')) {
        wa_event_log('error', 'webhook', 'meta_exclusao_sem_chave', ['summary' => 'Pedido de exclusão de dados da Meta recusado: falta a chave secreta do app (Configurações → API oficial do WhatsApp)']);
    }
    $reply(500, ['error' => 'app secret not configured']);
}
$data = legal_parse_signed_request($signed, $secret);
if ($data === null) {
    error_log('[META_EXCLUSAO] assinatura inválida');
    $reply(400, ['error' => 'invalid signature']);
}
$userId = trim((string)($data['user_id'] ?? ''));
if ($userId === '') {
    $reply(400, ['error' => 'user_id ausente']);
}

try {
    $r = legal_deletion_register($userId, (int)($data['issued_at'] ?? 0));
} catch (Throwable $e) {
    error_log('[META_EXCLUSAO] ' . $e->getMessage());
    $reply(500, ['error' => 'could not register request']);
}
if (function_exists('wa_event_log')) {
    wa_event_log('info', 'webhook', 'meta_exclusao_recebida', ['summary' => 'Pedido de exclusão de dados da Meta recebido (código ' . $r['code'] . '); nenhum dado ligado ao id do Facebook']);
}
$reply(200, ['url' => $r['url'], 'confirmation_code' => $r['code']]);
