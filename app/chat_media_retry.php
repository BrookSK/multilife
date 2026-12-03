<?php

declare(strict_types=1);

/**
 * Mídia que não chegou (mensagem gravada sem o arquivo, aparece como "[Imagem]").
 *
 * Isso acontece quando a API do WhatsApp não manda o arquivo junto com a mensagem e
 * também não entrega na hora em que o webhook pede (getBase64FromMediaMessage).
 * Antes o sistema tentava uma vez só. Agora:
 *  - tenta de novo sozinho algumas vezes nos minutos seguintes (cron da fila do
 *    webhook e, de carona, o próprio webhook): 1, 3, 10, 30 e 120 min depois;
 *  - o chat mostra "Baixar de novo" na mensagem sem arquivo (tentativa na hora).
 * Controle das tentativas na tabela chat_media_retry (criada sozinha).
 */

/** Tipos de mensagem que têm arquivo. */
const CHAT_MEDIA_RETRY_TYPES = ['image', 'video', 'audio', 'document', 'sticker'];
/** Espera (segundos depois da mensagem) antes de cada tentativa automática. */
const CHAT_MEDIA_RETRY_DELAYS = [60, 180, 600, 1800, 7200];

function chat_media_retry_ensure_table(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS chat_media_retry (
            message_id BIGINT UNSIGNED NOT NULL,
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            last_try_at INT UNSIGNED NOT NULL DEFAULT 0,
            last_error VARCHAR(255) NULL,
            PRIMARY KEY (message_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('[CHAT_MEDIA_RETRY] tabela: ' . $e->getMessage());
    }
}

/**
 * Pede o arquivo à API do WhatsApp só pelo id da mensagem (o serviço procura a
 * mensagem guardada nele). Se não der, procura a mensagem completa
 * (findMessages pelo id) e pede de novo com ela. As chamadas passam pelo
 * roteador (WhatsAppApi::request), que manda para a integração do número/grupo.
 *
 * @return array{url:string,mime:string}|null
 */
function chat_media_retry_fetch(string $instance, string $externalId, string $remoteJid, bool $fromMe): ?array
{
    if ($instance === '' || $externalId === '') {
        return null;
    }
    try {
        $api = new WhatsAppApi((string)wa_api_base_url(), (string)wa_api_key(), $instance);
    } catch (Throwable $e) {
        error_log('[CHAT_MEDIA_RETRY] API ' . $instance . ': ' . $e->getMessage());
        return null;
    }
    $msgKey = ['id' => $externalId, 'remoteJid' => $remoteJid, 'fromMe' => $fromMe];

    // 1) Só a chave: o serviço busca a mensagem (com a chave de mídia) no banco dele.
    // Chamada direta: o getBase64FromMediaMessage() da classe manda um "message"
    // vazio, que a Evolution entende como mensagem informada.
    try {
        $res = $api->request('POST', '/chat/getBase64FromMediaMessage/' . rawurlencode($instance), [],
            ['message' => ['key' => $msgKey], 'convertToMp4' => false], 25);
        $saved = chat_media_retry_save_response($res);
        if ($saved !== null) {
            return $saved;
        }
    } catch (Throwable $e) {
        error_log('[CHAT_MEDIA_RETRY] getBase64 (chave) ' . $externalId . ': ' . $e->getMessage());
    }

    // 2) Mensagem completa pelo id e o download que o sistema já usa
    try {
        $res = $api->request('POST', '/chat/findMessages/' . rawurlencode($instance), [],
            ['where' => ['key' => ['id' => $externalId, 'remoteJid' => $remoteJid]]], 20);
        foreach (chat_wa_records($res['json'] ?? null) as $rec) {
            if ((string)($rec['key']['id'] ?? '') === $externalId && is_array($rec['message'] ?? null) && $rec['message']) {
                $media = chat_wa_fetch_media($rec, $instance);
                if ($media !== null) {
                    return $media;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[CHAT_MEDIA_RETRY] findMessages ' . $externalId . ': ' . $e->getMessage());
    }
    return null;
}

/** Grava o arquivo da resposta do getBase64FromMediaMessage. */
function chat_media_retry_save_response(array $res): ?array
{
    $json = is_array($res['json'] ?? null) ? $res['json'] : [];
    $b64 = (string)($json['base64'] ?? '');
    if ((int)($res['status'] ?? 0) < 200 || (int)($res['status'] ?? 0) >= 300 || $b64 === '') {
        return null;
    }
    $bin = base64_decode((string)preg_replace('#^data:[^;,]*;base64,#', '', $b64), true);
    if ($bin === false || $bin === '') {
        return null;
    }
    $mime = (string)($json['mimetype'] ?? 'application/octet-stream');
    $extMap = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'video/mp4' => 'mp4', 'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a',
        'application/pdf' => 'pdf',
    ];
    $baseMime = strtolower(trim(explode(';', $mime)[0]));
    $ext = $extMap[$baseMime] ?? (strtolower(pathinfo((string)($json['fileName'] ?? ''), PATHINFO_EXTENSION)) ?: 'bin');
    $ext = preg_replace('/[^a-z0-9]/', '', $ext) ?: 'bin';
    $dir = dirname(__DIR__) . '/uploads/chat_media/' . date('Y-m');
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return null;
    }
    $name = uniqid('chat_', true) . '.' . $ext;
    if (@file_put_contents($dir . '/' . $name, $bin) === false) {
        return null;
    }
    return ['url' => '/uploads/chat_media/' . date('Y-m') . '/' . $name, 'mime' => $mime];
}

/**
 * Tenta baixar a mídia de UMA mensagem sem arquivo.
 *
 * @return array{ok:bool, url:string, mime:string, type:string, error:string}
 */
function chat_media_retry_one(int $messageId): array
{
    $out = ['ok' => false, 'url' => '', 'mime' => '', 'type' => '', 'error' => ''];
    chat_media_retry_ensure_table();
    $st = db()->prepare('SELECT id, remote_jid, instance_name, message_type, media_url, media_mime_type, from_me, external_message_id
                         FROM chat_messages WHERE id = ? LIMIT 1');
    $st->execute([$messageId]);
    $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) {
        $out['error'] = 'Mensagem não encontrada.';
        return $out;
    }
    $out['type'] = (string)$m['message_type'];
    if ((string)($m['media_url'] ?? '') !== '') {
        return ['ok' => true, 'url' => (string)$m['media_url'], 'mime' => (string)($m['media_mime_type'] ?? ''), 'type' => $out['type'], 'error' => ''];
    }
    if (!in_array($out['type'], CHAT_MEDIA_RETRY_TYPES, true) || (string)($m['external_message_id'] ?? '') === '') {
        $out['error'] = 'Esta mensagem não tem arquivo para baixar.';
        return $out;
    }
    $instance = trim((string)($m['instance_name'] ?? ''));
    if ($instance === '') {
        $instance = trim((string)wa_default_instance());
    }

    $locked = chat_msg_lock('media_retry_' . $messageId, 1);
    if (!$locked) {
        $out['error'] = 'Já existe uma tentativa em andamento para este arquivo. Aguarde alguns segundos.';
        return $out;
    }
    try {
        $media = chat_media_retry_fetch($instance, (string)$m['external_message_id'], (string)$m['remote_jid'], !empty($m['from_me']));
        db()->prepare('INSERT INTO chat_media_retry (message_id, attempts, last_try_at, last_error) VALUES (?, 1, ?, ?)
                       ON DUPLICATE KEY UPDATE attempts = LEAST(attempts + 1, 250), last_try_at = VALUES(last_try_at), last_error = VALUES(last_error)')
            ->execute([$messageId, time(), $media === null ? 'a API do WhatsApp não entregou o arquivo' : null]);
        if ($media === null) {
            $out['error'] = 'A API do WhatsApp não entregou o arquivo desta mensagem (ele pode ter expirado no WhatsApp). Peça para o contato enviar de novo.';
            return $out;
        }
        db()->prepare("UPDATE chat_messages SET media_url = ?, media_mime_type = COALESCE(NULLIF(media_mime_type, ''), ?) WHERE id = ? AND (media_url IS NULL OR media_url = '')")
            ->execute([$media['url'], $media['mime'], $messageId]);
        return ['ok' => true, 'url' => $media['url'], 'mime' => $media['mime'], 'type' => $out['type'], 'error' => ''];
    } finally {
        chat_msg_unlock('media_retry_' . $messageId);
    }
}

/**
 * Tentativas automáticas: mensagens do último dia sem arquivo, cada uma no seu
 * tempo (CHAT_MEDIA_RETRY_DELAYS). Uma rodada por vez no sistema todo.
 *
 * @return array{tried:int, fixed:int}
 */
function chat_media_retry_pending(int $limit = 10, int $timeBudgetSeconds = 30): array
{
    $out = ['tried' => 0, 'fixed' => 0];
    chat_media_retry_ensure_table();
    try {
        if ((int)db()->query("SELECT GET_LOCK('ml_chat_media_retry', 0)")->fetchColumn() !== 1) {
            return $out;
        }
    } catch (Throwable $e) {
        return $out;
    }
    try {
        $deadline = time() + max(1, $timeBudgetSeconds);
        $types = "'" . implode("','", CHAT_MEDIA_RETRY_TYPES) . "'";
        $rows = db()->query("SELECT m.id, m.message_timestamp, COALESCE(r.attempts, 0) AS attempts, COALESCE(r.last_try_at, 0) AS last_try_at
                             FROM chat_messages m
                             LEFT JOIN chat_media_retry r ON r.message_id = m.id
                             WHERE m.message_type IN ($types)
                               AND (m.media_url IS NULL OR m.media_url = '')
                               AND m.external_message_id IS NOT NULL AND m.external_message_id <> ''
                               AND m.created_at >= (NOW() - INTERVAL 1 DAY)
                               AND COALESCE(r.attempts, 0) < " . count(CHAT_MEDIA_RETRY_DELAYS) . "
                             ORDER BY m.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
        $now = time();
        foreach ($rows as $r) {
            if ($out['tried'] >= $limit || time() >= $deadline) {
                break;
            }
            $n = (int)$r['attempts'];
            $wait = CHAT_MEDIA_RETRY_DELAYS[$n] ?? null;
            $since = max((int)$r['message_timestamp'], (int)$r['last_try_at']);
            if ($wait === null || $now - $since < ($n === 0 ? $wait : $wait - (CHAT_MEDIA_RETRY_DELAYS[$n - 1] ?? 0))) {
                continue;
            }
            $out['tried']++;
            $res = chat_media_retry_one((int)$r['id']);
            if ($res['ok']) {
                $out['fixed']++;
            }
        }
    } catch (Throwable $e) {
        error_log('[CHAT_MEDIA_RETRY] rodada: ' . $e->getMessage());
    } finally {
        try { db()->query("SELECT RELEASE_LOCK('ml_chat_media_retry')"); } catch (Throwable $e) {}
    }
    return $out;
}
