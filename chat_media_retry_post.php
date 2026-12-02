<?php

declare(strict_types=1);

/**
 * "Baixar de novo": nova tentativa de buscar na API do WhatsApp o arquivo de uma
 * mensagem que chegou sem ele (aparecia só "[Imagem]"). Responde JSON.
 */

require_once __DIR__ . '/app/bootstrap.php';

// Qualquer aviso do PHP impresso no meio do caminho quebraria o JSON da resposta
ob_start();
$respond = static function (array $data, int $code = 200): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

auth_require_login();
rbac_require_permission('chat.manage');
$userId = (int)(auth_user_id() ?? 0);
session_release();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $respond(['ok' => false, 'error' => 'Use POST.'], 405);
}
$id = (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    $respond(['ok' => false, 'error' => 'Mensagem inválida.']);
}

// Mesma regra de visibilidade do chat (WhatsApps do usuário)
$st = db()->prepare('SELECT remote_jid FROM chat_messages WHERE id = ? LIMIT 1');
$st->execute([$id]);
$jid = (string)($st->fetchColumn() ?: '');
if ($jid === '') {
    $respond(['ok' => false, 'error' => 'Mensagem não encontrada.']);
}
[$instSql, $instParams] = whatsapp_messages_instance_filter($userId, $jid);
if ($instSql !== '') {
    $chk = db()->prepare('SELECT 1 FROM chat_messages WHERE id = ?' . $instSql . ' LIMIT 1');
    $chk->execute(array_merge([$id], $instParams));
    if (!$chk->fetchColumn()) {
        $respond(['ok' => false, 'error' => 'Sem acesso a esta mensagem.'], 403);
    }
}

@set_time_limit(90);
try {
    $r = chat_media_retry_one($id);
} catch (Throwable $e) {
    error_log('[CHAT_MEDIA_RETRY] manual ' . $id . ': ' . $e->getMessage());
    $respond(['ok' => false, 'error' => 'Não foi possível baixar o arquivo agora. Tente de novo em alguns minutos.']);
}
$respond([
    'ok' => $r['ok'],
    'url' => $r['url'],
    'mime' => $r['mime'],
    'type' => $r['type'],
    'error' => $r['error'],
]);
