<?php

declare(strict_types=1);

/**
 * APAGAR MENSAGEM no Chat ao Vivo, com as duas opções do WhatsApp:
 *
 * - "para todos" (all): só mensagem NOSSA e dentro do prazo do WhatsApp. O sistema só
 *   marca como apagada depois que o WhatsApp aceita; se recusar, nada muda na tela.
 * - "para mim" (me): some do sistema e, pelo GOWA, também do celular do nosso número.
 *   A outra pessoa continua vendo.
 *
 * A linha de chat_messages NUNCA é excluída: o webhook e a sincronização reconhecem a
 * mensagem pelo external_message_id e, sem a linha, gravariam a mensagem de novo. O
 * conteúdo é trocado por "Mensagem apagada" (assim nenhuma tela mostra o original) e o
 * message_type vira 'deleted' (para todos) ou 'deleted_me' (para mim, fora da conversa).
 * O original fica em chat_deleted_messages, com quem apagou e quando.
 */

/** Prazo do WhatsApp para "apagar para todos": pouco mais de 2 dias (60 horas). */
const CHAT_DELETE_ALL_MAX_AGE = 60 * 3600;
const CHAT_DELETED_TEXT = '🚫 Mensagem apagada';

/** Trecho de WHERE que tira da conversa as mensagens apagadas "para mim". */
function chat_not_hidden_sql(string $col = 'message_type'): string
{
    return " AND ($col IS NULL OR $col <> 'deleted_me')";
}

/** Tabela com o original das mensagens apagadas. Criada sozinha. */
function chat_delete_ensure_table(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    db()->exec("CREATE TABLE IF NOT EXISTS chat_deleted_messages (
        message_id BIGINT UNSIGNED NOT NULL,
        remote_jid VARCHAR(100) NOT NULL,
        external_message_id VARCHAR(255) NULL,
        scope VARCHAR(5) NOT NULL,
        original LONGTEXT NULL,
        deleted_by_user_id INT UNSIGNED NULL,
        deleted_at INT UNSIGNED NOT NULL,
        PRIMARY KEY (message_id),
        INDEX idx_jid_deleted (remote_jid, deleted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;
}

/**
 * Apagadas há pouco nesta conversa, para as telas já abertas (o polling só traz
 * mensagem nova). Não devolve conteúdo.
 * @return array<int, array{key:string, row_id:int, scope:string}>
 */
function chat_delete_recent(string $jid): array
{
    try {
        $st = db()->prepare('SELECT message_id, external_message_id, scope FROM chat_deleted_messages
                             WHERE remote_jid = ? AND deleted_at > ? ORDER BY deleted_at DESC LIMIT 100');
        $st->execute([$jid, time() - 86400]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['key' => (string)($r['external_message_id'] ?: 'row-' . (int)$r['message_id']), 'row_id' => (int)$r['message_id'], 'scope' => (string)$r['scope']];
        }
        return $out;
    } catch (Throwable $e) {
        return []; // a tabela só existe depois da primeira mensagem apagada
    }
}

/**
 * Mensagem que o usuário pode apagar (mesma visibilidade do chat). A mensagem é de um
 * WhatsApp da empresa: quem não usa aquele número não apaga por ele.
 * @return array{ok:bool, error:string, msg?:array}
 */
function chat_delete_load(int $userId, int $messageId): array
{
    $st = db()->prepare('SELECT id, remote_jid, instance_name, message_type, from_me, message_timestamp, external_message_id
                         FROM chat_messages WHERE id = ? LIMIT 1');
    $st->execute([$messageId]);
    $msg = $messageId > 0 ? $st->fetch(PDO::FETCH_ASSOC) : false;
    if (!$msg) {
        return ['ok' => false, 'error' => 'Mensagem não encontrada.'];
    }
    [$instSql, $instParams] = whatsapp_messages_instance_filter($userId, (string)$msg['remote_jid']);
    $inst = (string)($msg['instance_name'] ?? '');
    if ($instSql !== '') {
        $chk = db()->prepare('SELECT 1 FROM chat_messages WHERE id = ?' . $instSql . ' LIMIT 1');
        $chk->execute(array_merge([$messageId], $instParams));
        if (!$chk->fetchColumn()) {
            return ['ok' => false, 'error' => 'Sem acesso a esta mensagem.'];
        }
    }
    if ($inst !== '' && !in_array($inst, whatsapp_user_instance_names($userId), true)) {
        return ['ok' => false, 'error' => 'Esta mensagem é do WhatsApp "' . $inst . '", que não está liberado para o seu usuário.'];
    }
    if ((string)$msg['message_type'] === 'system') {
        return ['ok' => false, 'error' => 'Aviso do WhatsApp não pode ser apagado.'];
    }
    return ['ok' => true, 'error' => '', 'msg' => $msg];
}

/** Motivo de não dar para apagar para todos ('' = pode). */
function chat_delete_all_blocked(array $msg, int $now): string
{
    if (empty($msg['from_me'])) {
        return 'Só dá para apagar para todos as mensagens enviadas por você.';
    }
    if ((string)$msg['message_type'] === 'deleted') {
        return 'Esta mensagem já foi apagada para todos.';
    }
    $inst = (string)($msg['instance_name'] ?? '');
    if ((string)($msg['external_message_id'] ?? '') === '' || $inst === '') {
        return 'O sistema não tem a identificação desta mensagem no WhatsApp. Apague para todos pelo celular.';
    }
    if ($now - (int)$msg['message_timestamp'] > CHAT_DELETE_ALL_MAX_AGE) {
        return 'Passou do prazo do WhatsApp para apagar para todos (cerca de 2 dias e meio).';
    }
    if (wa_instance_provider($inst) === 'cloud') {
        return wa_provider_cannot_reason('delete_message', 'cloud');
    }
    // Em grupo o roteador trocaria um número de outra integração pelo número dos grupos,
    // que não é quem enviou a mensagem
    if (str_ends_with((string)$msg['remote_jid'], '@g.us') && !wa_instance_is_groups($inst)) {
        return 'O número que enviou esta mensagem não é da integração usada nos grupos. Apague para todos pelo celular.';
    }
    return '';
}

/** Marca como apagada (todas as linhas da mesma mensagem) e guarda o original. */
function chat_delete_mark(int $userId, array $msg, string $scope): void
{
    chat_delete_ensure_table(); // antes da transação: CREATE TABLE encerra a transação no MySQL
    $pdo = db();
    $type = $scope === 'all' ? 'deleted' : 'deleted_me';
    $extId = (string)($msg['external_message_id'] ?? '');
    // Linhas repetidas da mesma mensagem (de versões antigas). Trava só pela chave primária.
    $ids = [(int)$msg['id']];
    if ($extId !== '') {
        $dup = $pdo->prepare('SELECT id FROM chat_messages WHERE external_message_id = ?');
        $dup->execute([$extId]);
        $ids = array_values(array_unique(array_merge($ids, array_map('intval', $dup->fetchAll(PDO::FETCH_COLUMN)))));
    }
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM chat_messages WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') FOR UPDATE');
        $st->execute($ids);
        $save = $pdo->prepare('REPLACE INTO chat_deleted_messages (message_id, remote_jid, external_message_id, scope, original, deleted_by_user_id, deleted_at)
                               VALUES (?, ?, ?, ?, ?, ?, ?)');
        $rescope = $pdo->prepare('UPDATE chat_deleted_messages SET scope = ?, deleted_at = ? WHERE message_id = ?');
        $up = $pdo->prepare('UPDATE chat_messages SET message_text = ?, message_type = ?, media_url = NULL, media_filename = NULL, thumbnail_url = NULL, audio_transcription = NULL, is_read = 1 WHERE id = ?');
        $preview = $pdo->prepare('UPDATE chat_contacts SET last_message_text = ? WHERE remote_jid = ? AND last_message_text = ?');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int)$row['id'];
            if (in_array((string)$row['message_type'], ['deleted', 'deleted_me'], true)) {
                // Já apagada: o original já está guardado, só muda de "todos" para "mim"
                $rescope->execute([$scope, time(), $id]);
            } else {
                $save->execute([$id, $row['remote_jid'], $row['external_message_id'] ?: null, $scope,
                    json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $userId ?: null, time()]);
                $preview->execute([CHAT_DELETED_TEXT, $row['remote_jid'], mb_substr((string)$row['message_text'], 0, 500)]);
            }
            $up->execute([CHAT_DELETED_TEXT, $type, $id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Apaga uma mensagem. $scope: 'all' (para todos) ou 'me' (para mim).
 * @return array{ok:bool, error:string, scope:string, row_id:int, key:string, warning:string}
 */
function chat_delete(int $userId, int $messageId, string $scope): array
{
    $out = ['ok' => false, 'error' => '', 'scope' => $scope, 'row_id' => $messageId, 'key' => '', 'warning' => ''];
    if (!in_array($scope, ['all', 'me'], true)) {
        return ['error' => 'Escolha apagar para todos ou só para você.'] + $out;
    }
    $load = chat_delete_load($userId, $messageId);
    if (!$load['ok']) {
        return ['error' => $load['error']] + $out;
    }
    $msg = $load['msg'];
    $jid = (string)$msg['remote_jid'];
    $inst = (string)($msg['instance_name'] ?? '');
    $extId = (string)($msg['external_message_id'] ?? '');
    $out['key'] = $extId !== '' ? $extId : 'row-' . $messageId;
    if ((string)$msg['message_type'] === 'deleted_me') {
        return ['ok' => true] + $out; // outra pessoa apagou antes
    }
    $key = ['id' => $extId, 'remoteJid' => $jid, 'fromMe' => !empty($msg['from_me'])];

    if ($scope === 'all') {
        $blocked = chat_delete_all_blocked($msg, time());
        if ($blocked !== '') {
            return ['error' => $blocked] + $out;
        }
        chat_delete_ensure_table(); // se o banco não deixar gravar, para antes de apagar no WhatsApp
        try {
            $res = (new WhatsAppApi((string)wa_api_base_url(), (string)wa_api_key(), $inst))->deleteMessageForEveryone($key);
        } catch (Throwable $e) {
            return ['error' => 'O WhatsApp não respondeu: ' . $e->getMessage() . ' Confira no celular se a mensagem foi apagada.'] + $out;
        }
        $code = (int)($res['status'] ?? 0);
        if ($code < 200 || $code >= 300) {
            return ['error' => wa_api_error_message($res) . ($code === 0 || $code >= 500 ? ' Confira no celular se a mensagem foi apagada.' : '')] + $out;
        }
    } elseif ((string)$msg['message_type'] !== 'deleted' && $extId !== '' && $inst !== '') {
        // Some também do celular do nosso número (só o GOWA tem essa ação). Se falhar, a
        // mensagem sai do sistema mesmo assim e o aviso diz que no celular ela continua.
        $phoneError = 'esta integração não apaga no celular';
        if (wa_instance_provider($inst) === 'gowa' && (!str_ends_with($jid, '@g.us') || wa_instance_is_groups($inst))) {
            try {
                $res = (new WhatsAppApi((string)wa_api_base_url(), (string)wa_api_key(), $inst))->deleteMessageForMe($key);
                $code = (int)($res['status'] ?? 0);
                $phoneError = $code >= 200 && $code < 300 ? '' : wa_api_error_message($res);
            } catch (Throwable $e) {
                $phoneError = $e->getMessage();
            }
        }
        if ($phoneError !== '') {
            $out['warning'] = 'A mensagem saiu do sistema, mas continua no celular deste WhatsApp (' . $phoneError . ').';
        }
    }

    try {
        chat_delete_mark($userId, $msg, $scope);
    } catch (Throwable $e) {
        error_log('[CHAT_DELETE] gravar no chat: ' . $e->getMessage());
        return ['error' => $scope === 'all'
            ? 'A mensagem foi apagada no WhatsApp, mas o sistema não conseguiu atualizar a conversa.'
            : 'O sistema não conseguiu apagar a mensagem da conversa. Tente de novo.'] + $out;
    }
    try {
        audit_log('delete', 'chat_messages', (string)$messageId, null, ['scope' => $scope, 'remote_jid' => $jid, 'instance' => $inst, 'external_message_id' => $extId]);
    } catch (Throwable $e) {
        error_log('[CHAT_DELETE] auditoria: ' . $e->getMessage());
    }
    return ['ok' => true] + $out;
}
