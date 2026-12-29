<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('chat.manage');
session_release(); // polling: não pode travar as outras telas do usuário

header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store, must-revalidate');

$chatId = trim($_GET['chat_id'] ?? '');
$since  = (int)($_GET['since'] ?? 0);
// Cursor adicional por id: resolve o caso de VÁRIAS mensagens no MESMO segundo
// (ex.: vários arquivos enviados de uma vez). Sem ele, mensagens com o mesmo
// message_timestamp já "consumido" nunca mais apareciam no polling incremental.
$lastId = (int)($_GET['last_id'] ?? 0);

if (empty($chatId)) {
    echo json_encode(['messages' => [], 'last_timestamp' => $since, 'last_id' => $lastId]);
    exit;
}

try {
    // Só mensagens dos WhatsApps do usuário logado (não mistura com outro número).
    [$instSql, $instParams] = whatsapp_messages_instance_filter(
        (int)(auth_user_id() ?? 0), $chatId, trim((string)($_GET['instance'] ?? ''))
    );
    // Cursor das mensagens novas:
    // - Com last_id: tudo que foi GRAVADO depois (id maior), seja qual for o horário.
    //   As mensagens enviadas pelo celular chegam pelo webhook com o horário do
    //   WhatsApp, que pode ser anterior ao último horário já exibido (atraso do
    //   webhook, relógio do servidor). Pelo horário elas nunca apareciam.
    // - Sem last_id (conversa vazia ao abrir): pelo horário, como antes.
    if ($lastId > 0) {
        $cursorSql = 'id > ?';
        $cursorParams = [$lastId];
    } else {
        $cursorSql = '(message_timestamp > ? OR (message_timestamp = ? AND id > ?))';
        $cursorParams = [$since, $since, $lastId];
    }
    $stmt = db()->prepare("
        SELECT 
            id,
            remote_jid,
            message_text,
            from_me,
            message_timestamp,
            message_type,
            media_url,
            media_mime_type,
            media_filename,
            media_size,
            audio_transcription,
            quoted_message_id,
            quoted_message_text,
            quoted_message_sender,
            mentioned_jids,
            sender_name,
            participant_jid,
            external_message_id" . (chat_send_error_column() ? ",
            send_error" : '') . (chat_forward_column() ? ",
            is_forwarded" : '') . "
        FROM chat_messages
        WHERE remote_jid = ?
          AND " . $cursorSql . $instSql . chat_not_hidden_sql() . "
        ORDER BY id ASC
        LIMIT 50
    ");
    $stmt->execute(array_merge([$chatId], $cursorParams, $instParams));
    $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // URL da mídia fica RELATIVA ("/uploads/..."), igual à da página: o navegador usa
    // o mesmo protocolo e domínio da tela. Antes virava "http://..." quando o PHP
    // estava atrás do proxy da hospedagem, e o navegador bloqueava a imagem numa
    // página https (aparecia quebrada até dar F5).

    // Buscar reações para as mensagens retornadas
    $externalIds = array_filter(array_column($messages, 'external_message_id'));
    $reactions = [];
    if (!empty($externalIds)) {
        $placeholders = implode(',', array_fill(0, count($externalIds), '?'));
        try {
            $stmtReact = db()->prepare("SELECT message_id, reactor_jid, emoji FROM chat_reactions WHERE message_id IN ($placeholders)");
            $stmtReact->execute(array_values($externalIds));
            $rawReactions = $stmtReact->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rawReactions as $r) {
                $reactions[$r['message_id']][] = ['reactor' => $r['reactor_jid'], 'emoji' => $r['emoji']];
            }
        } catch (Exception $e) {
            // Tabela pode não existir ainda
        }
    }

    // Anexar reações às mensagens
    foreach ($messages as &$msg) {
        $msg['reactions'] = [];
        if (!empty($msg['external_message_id']) && isset($reactions[$msg['external_message_id']])) {
            $msg['reactions'] = $reactions[$msg['external_message_id']];
        }
    }
    unset($msg);

    // Avança os cursores: maior id e maior horário do lote.
    $lastTimestamp = $since;
    $lastIdOut = $lastId;
    foreach ($messages as $m) {
        $lastTimestamp = max($lastTimestamp, (int)$m['message_timestamp']);
        $lastIdOut = max($lastIdOut, (int)$m['id']);
    }

    // API oficial: a falha de entrega chega segundos depois do envio, para mensagens
    // que já estão na tela. Devolve as falhas recentes desta conversa.
    $failed = [];
    if (function_exists('wa_provider_in_use') && wa_provider_in_use('cloud') && chat_send_error_column()) {
        try {
            $stF = db()->prepare("SELECT id, external_message_id, send_error FROM chat_messages
                                  WHERE remote_jid = ? AND from_me = 1 AND send_error IS NOT NULL AND message_timestamp > ?" . $instSql . "
                                  ORDER BY id DESC LIMIT 30");
            $stF->execute(array_merge([$chatId, time() - 3 * 86400], $instParams));
            foreach ($stF->fetchAll(PDO::FETCH_ASSOC) as $f) {
                $failed[] = ['key' => (string)($f['external_message_id'] ?: 'row-' . (int)$f['id']), 'row_id' => (int)$f['id'], 'error' => (string)$f['send_error']];
            }
        } catch (Throwable $e) {}
    }

    echo json_encode([
        'messages'       => $messages,
        'count'          => count($messages),
        'last_timestamp' => $lastTimestamp,
        'last_id'        => $lastIdOut,
        'failed'         => $failed,
        'deleted'        => chat_delete_recent($chatId),
    ]);
} catch (Exception $e) {
    error_log('Erro no chat_poll_messages: ' . $e->getMessage());
    wa_event_log('error', 'processamento', 'atualizacao_do_chat_falhou', [
        'jid' => $chatId,
        'summary' => 'A atualização automática da conversa aberta falhou (mensagens novas só aparecem com F5): ' . mb_substr($e->getMessage(), 0, 200),
        'error' => $e,
    ]);
    echo json_encode(['messages' => [], 'last_timestamp' => $since, 'last_id' => $lastId, 'error' => $e->getMessage()]);
}
