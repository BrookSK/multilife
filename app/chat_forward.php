<?php

declare(strict_types=1);

/**
 * ENCAMINHAR MENSAGEM no Chat ao Vivo (texto, imagem, vídeo, áudio, documento, figurinha)
 * para até 5 conversas ou grupos, igual ao "Encaminhar" do WhatsApp.
 *
 * - Pelo GOWA a mensagem chega com a etiqueta "Encaminhada" (campo is_forwarded da API
 *   do GOWA). Nos outros provedores sai como mensagem nova comum.
 * - O arquivo da mídia é o que já está no servidor (uploads/chat_media): nada é
 *   baixado de novo do WhatsApp. Se o arquivo não chegou, pede "Baixar de novo" antes.
 * - Sai sempre por um WhatsApp DO USUÁRIO (mesmas regras do chat): o da conversa de
 *   origem, se for dele; em grupo, um número que está no grupo e conectado.
 * - Pausa curta entre um destino e outro (não dispara tudo no mesmo segundo).
 */

const CHAT_FORWARD_MAX_TARGETS = 5;

/** Coluna chat_messages.is_forwarded (mostra "Encaminhada" no chat). Criada sozinha. */
function chat_forward_column(): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    try {
        if (!db()->query("SHOW COLUMNS FROM chat_messages LIKE 'is_forwarded'")->fetch()) {
            db()->exec('ALTER TABLE chat_messages ADD COLUMN is_forwarded TINYINT(1) NOT NULL DEFAULT 0');
        }
        $ok = true;
    } catch (Throwable $e) {
        error_log('[CHAT_FORWARD] coluna is_forwarded: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

/** Destino digitado/escolhido -> JID ("5521999998888@s.whatsapp.net" ou "...@g.us"). '' se inválido. */
function chat_forward_target_jid(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (str_ends_with($raw, '@g.us')) {
        return preg_match('/^[0-9-]+@g\.us$/', $raw) ? $raw : '';
    }
    $d = (string)preg_replace('/\D+/', '', (string)preg_replace('/@.*$/', '', $raw));
    if (strlen($d) === 10 || strlen($d) === 11) {
        $d = '55' . $d;
    }
    return strlen($d) >= 12 && strlen($d) <= 15 ? $d . '@s.whatsapp.net' : '';
}

/** Arquivo local (dentro de /uploads) da mídia da mensagem; '' se não está no servidor. */
function chat_forward_media_file(string $mediaUrl): string
{
    $root = realpath(dirname(__DIR__) . '/uploads');
    if ($mediaUrl === '' || $root === false) {
        return '';
    }
    $isOwnHost = !preg_match('#^https?://#i', $mediaUrl)
        || strcasecmp((string)parse_url($mediaUrl, PHP_URL_HOST), (string)($_SERVER['HTTP_HOST'] ?? '')) === 0;
    $path = (string)(parse_url($mediaUrl, PHP_URL_PATH) ?? '');
    if (!$isOwnHost || $path === '') {
        return '';
    }
    $file = realpath(dirname(__DIR__) . '/' . ltrim(rawurldecode($path), '/'));
    return ($file !== false && strpos($file, $root . DIRECTORY_SEPARATOR) === 0 && is_file($file)) ? $file : '';
}

/**
 * Mensagem do chat que o usuário pode encaminhar (mesma regra de visibilidade do chat).
 * @return array{ok:bool, error:string, msg?:array}
 */
function chat_forward_load(int $userId, int $messageId): array
{
    if ($messageId <= 0) {
        return ['ok' => false, 'error' => 'Mensagem inválida.'];
    }
    $st = db()->prepare('SELECT id, remote_jid, instance_name, message_text, message_type, media_url, media_mime_type, media_filename, media_size
                         FROM chat_messages WHERE id = ? LIMIT 1');
    $st->execute([$messageId]);
    $msg = $st->fetch(PDO::FETCH_ASSOC);
    if (!$msg) {
        return ['ok' => false, 'error' => 'Mensagem não encontrada.'];
    }
    [$instSql, $instParams] = whatsapp_messages_instance_filter($userId, (string)$msg['remote_jid']);
    if ($instSql !== '') {
        $chk = db()->prepare('SELECT 1 FROM chat_messages WHERE id = ?' . $instSql . ' LIMIT 1');
        $chk->execute(array_merge([$messageId], $instParams));
        if (!$chk->fetchColumn()) {
            return ['ok' => false, 'error' => 'Sem acesso a esta mensagem.'];
        }
    }
    $type = (string)($msg['message_type'] ?? '') ?: 'text';
    if ($type === 'system') {
        return ['ok' => false, 'error' => 'Aviso do WhatsApp não pode ser encaminhado.'];
    }
    if ($type === 'deleted' || $type === 'deleted_me') {
        return ['ok' => false, 'error' => 'Esta mensagem foi apagada.'];
    }
    return ['ok' => true, 'error' => '', 'msg' => $msg];
}

/** Legenda da mídia (o texto gravado, menos os marcadores "[Imagem]" etc.). */
function chat_forward_caption(array $msg): string
{
    $t = trim((string)($msg['message_text'] ?? ''));
    if ($t === '' || in_array($t, ['[Imagem]', '[Vídeo]', '[Áudio]', '[Documento]', '[Sticker]', '[Figurinha]', '[Mídia não disponível]'], true)) {
        return '';
    }
    return $t === trim((string)($msg['media_filename'] ?? '')) ? '' : $t;
}

/**
 * Envia a mensagem para UM destino pelo WhatsApp do usuário e grava no chat.
 * @return array{ok:bool, error:string, instance:string, row_id:int}
 */
function chat_forward_send_one(int $userId, array $msg, string $jid, string $requestedInstance): array
{
    $isGroup = str_ends_with($jid, '@g.us');
    $type = (string)($msg['message_type'] ?? '') ?: 'text';
    $isMedia = in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true);
    $file = $isMedia ? chat_forward_media_file((string)($msg['media_url'] ?? '')) : '';
    if ($isMedia && $file === '') {
        return ['ok' => false, 'error' => 'O arquivo desta mensagem não está no servidor. Clique em "Baixar de novo" na mensagem e encaminhe depois.', 'instance' => '', 'row_id' => 0];
    }
    $text = (string)($msg['message_text'] ?? '');
    if (!$isMedia && trim($text) === '') {
        return ['ok' => false, 'error' => 'Mensagem sem texto para encaminhar.', 'instance' => '', 'row_id' => 0];
    }

    $inst = whatsapp_chat_instance_for_user($userId, $jid, $requestedInstance);
    $api = $inst !== '' ? new WhatsAppApi((string)wa_api_base_url(), (string)wa_api_key(), $inst) : whatsapp_get_api_for_user($userId);
    $inst = $api->getInstance();
    $opts = ['forwarded' => true];
    if (!$isGroup) {
        $opts['delay'] = 1200;
    }
    $mime = (string)($msg['media_mime_type'] ?? '');
    $fileName = trim((string)($msg['media_filename'] ?? '')) ?: basename($file);
    $caption = $isMedia ? chat_forward_caption($msg) : '';
    try {
        if (!$isMedia) {
            $res = $api->sendText($jid, $text, $opts);
        } else {
            $b64 = base64_encode((string)file_get_contents($file));
            if ($type === 'sticker') {
                $res = $api->sendSticker($jid, $b64, $opts);
            } elseif ($type === 'audio' && ($mime === '' || preg_match('#ogg|opus|webm#i', $mime))) {
                $res = $api->sendWhatsAppAudio($jid, $b64, $opts); // nota de voz
            } else {
                $res = $api->sendMedia($jid, $type, $fileName, $b64, $caption !== '' ? $caption : null, $opts, $mime !== '' ? $mime : null);
            }
        }
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage(), 'instance' => $inst, 'row_id' => 0];
    }
    $code = (int)($res['status'] ?? 0);
    if ($code !== 200 && $code !== 201) {
        return ['ok' => false, 'error' => wa_api_error_message(is_array($res) ? $res : []), 'instance' => $inst, 'row_id' => 0];
    }

    // Grava no chat (o eco do webhook reconhece pelo key.id e não duplica)
    $extId = is_array($res['json'] ?? null) ? (string)($res['json']['key']['id'] ?? ($res['json']['data']['key']['id'] ?? '')) : '';
    $normJid = chat_store_normalize_jid($jid);
    $now = time();
    $rowId = 0;
    $lastText = $isMedia ? ($caption !== '' ? $caption : ['image' => '[Imagem]', 'video' => '[Vídeo]', 'audio' => '[Áudio]', 'document' => '[Documento]', 'sticker' => '[Sticker]'][$type]) : $text;
    try {
        if ($isMedia) {
            $rowId = chat_store_sent_media([
                'remote_jid' => $normJid, 'instance_name' => $inst, 'message_text' => $lastText, 'message_type' => $type,
                'media_url' => (string)$msg['media_url'], 'media_mime_type' => $mime !== '' ? $mime : null,
                'media_filename' => $fileName, 'media_size' => $msg['media_size'] ?? filesize($file),
                'message_timestamp' => $now, 'external_message_id' => $extId,
            ]);
        } else {
            $locked = $extId !== '' && chat_msg_lock($extId, 10);
            try {
                $rowId = chat_msg_find_by_external_id($extId);
                if ($rowId === 0) {
                    db()->prepare('INSERT INTO chat_messages (remote_jid, instance_name, message_text, message_type, from_me, message_timestamp, external_message_id)
                                   VALUES (?, ?, ?, \'text\', 1, ?, ?)')
                        ->execute([$normJid, $inst, $text, $now, $extId !== '' ? $extId : null]);
                    $rowId = (int)db()->lastInsertId();
                }
            } finally {
                if ($locked) {
                    chat_msg_unlock($extId);
                }
            }
        }
        if ($rowId > 0 && chat_forward_column()) {
            db()->prepare('UPDATE chat_messages SET is_forwarded = 1 WHERE id = ?')->execute([$rowId]);
        }
        db()->prepare('INSERT INTO chat_contacts (remote_jid, instance_name, contact_name, is_group, last_message_timestamp, last_message_text, last_message_type)
                       VALUES (?, ?, ?, ?, ?, ?, ?)
                       ON DUPLICATE KEY UPDATE instance_name = COALESCE(instance_name, VALUES(instance_name)),
                           last_message_timestamp = VALUES(last_message_timestamp), last_message_text = VALUES(last_message_text),
                           last_message_type = VALUES(last_message_type)')
            ->execute([$normJid, $inst, (string)preg_replace('/@.*$/', '', $normJid), $isGroup ? 1 : 0, $now, mb_substr($lastText, 0, 500), $isMedia ? $type : 'text']);
    } catch (Throwable $e) {
        // A mensagem já saiu: só não ficou gravada aqui (o webhook ainda pode gravar)
        error_log('[CHAT_FORWARD] gravar no chat: ' . $e->getMessage());
    }
    return ['ok' => true, 'error' => '', 'instance' => $inst, 'row_id' => $rowId];
}

/**
 * Encaminha para vários destinos (no máximo CHAT_FORWARD_MAX_TARGETS).
 * @return array{ok:bool, error:string, sent:int, results:array, label:bool}
 */
function chat_forward(int $userId, int $messageId, array $targets, string $requestedInstance = ''): array
{
    $load = chat_forward_load($userId, $messageId);
    if (!$load['ok']) {
        return ['ok' => false, 'error' => $load['error'], 'sent' => 0, 'results' => [], 'label' => false];
    }
    $msg = $load['msg'];
    $jids = [];
    $invalid = [];
    foreach ($targets as $t) {
        $j = chat_forward_target_jid((string)$t);
        if ($j === '') {
            $invalid[] = (string)$t;
        } elseif (!in_array($j, $jids, true)) {
            $jids[] = $j;
        }
    }
    if (!$jids) {
        return ['ok' => false, 'error' => $invalid ? 'Número inválido: ' . implode(', ', $invalid) . '. Use DDD + número (ex.: 21999998888).' : 'Escolha pelo menos um destino.',
            'sent' => 0, 'results' => [], 'label' => false];
    }
    if (count($jids) > CHAT_FORWARD_MAX_TARGETS) {
        return ['ok' => false, 'error' => 'Escolha no máximo ' . CHAT_FORWARD_MAX_TARGETS . ' destinos por vez.', 'sent' => 0, 'results' => [], 'label' => false];
    }
    // Sai pelo WhatsApp da conversa de origem (se for do usuário), senão o escolhido na tela
    $allowed = whatsapp_user_instance_names($userId);
    $srcInst = (string)($msg['instance_name'] ?? '');
    $prefer = $requestedInstance !== '' && in_array($requestedInstance, $allowed, true) ? $requestedInstance
        : (in_array($srcInst, $allowed, true) ? $srcInst : '');
    $results = [];
    $sent = 0;
    $label = false;
    foreach ($jids as $i => $jid) {
        if ($i > 0) {
            usleep(random_int(800, 1800) * 1000); // não dispara tudo no mesmo segundo
        }
        $r = chat_forward_send_one($userId, $msg, $jid, $prefer);
        if ($r['ok']) {
            $sent++;
            try {
                $label = $label || (new WhatsAppApi((string)wa_api_base_url(), (string)wa_api_key(), $r['instance']))->supportsForwardedLabel();
            } catch (Throwable $e) {}
        }
        $results[] = ['target' => $jid, 'ok' => $r['ok'], 'error' => $r['error'], 'row_id' => $r['row_id']];
    }
    foreach ($invalid as $bad) {
        $results[] = ['target' => $bad, 'ok' => false, 'error' => 'Número inválido.', 'row_id' => 0];
    }
    error_log('[CHAT_FORWARD] usuário ' . $userId . ' encaminhou a mensagem #' . $messageId . ' para ' . $sent . '/' . count($results) . ' destino(s)');
    return ['ok' => $sent > 0 && $sent === count($results), 'error' => $sent === 0 ? (string)($results[0]['error'] ?? 'Não foi possível encaminhar.') : '',
        'sent' => $sent, 'results' => $results, 'label' => $label];
}

/**
 * Destinos para o "Encaminhar": conversas privadas que o usuário vê (mais recentes
 * primeiro) e grupos. Busca por nome ou número.
 * @return array<int, array{jid:string, name:string, kind:string, sub:string}>
 */
function chat_forward_targets(int $userId, string $q = '', int $limit = 40): array
{
    $q = trim($q);
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $out = [];
    $seen = [];
    // Grupos (aba Grupos do chat)
    try {
        $sql = "SELECT group_jid, group_name, specialty, region FROM chat_groups WHERE group_jid LIKE '%@g.us'"
            . ($q !== '' ? ' AND (group_name LIKE ? OR group_jid LIKE ?)' : '') . ' ORDER BY group_name ASC LIMIT ' . (int)$limit;
        $st = db()->prepare($sql);
        $st->execute($q !== '' ? [$like, $like] : []);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
            $seen[(string)$g['group_jid']] = true;
            $out[] = ['jid' => (string)$g['group_jid'], 'name' => (string)$g['group_name'], 'kind' => 'grupo',
                'sub' => trim(implode(' · ', array_filter([(string)($g['specialty'] ?? ''), (string)($g['region'] ?? '')])))];
        }
    } catch (Throwable $e) {}
    // Conversas privadas dos WhatsApps do usuário
    $allowed = whatsapp_user_instance_names($userId);
    if ($allowed) {
        $ph = implode(',', array_fill(0, count($allowed), '?'));
        $digits = (string)preg_replace('/\D+/', '', $q);
        $sql = "SELECT cc.remote_jid, COALESCE(NULLIF(cc.custom_name, ''), NULLIF(cc.contact_name, ''), cc.remote_jid) AS name, cc.last_message_timestamp
                FROM chat_contacts cc
                WHERE cc.is_group = 0 AND cc.remote_jid LIKE '%@s.whatsapp.net' AND (cc.status IS NULL OR cc.status <> 'arquivado')
                  AND (cc.instance_name IN ($ph) OR EXISTS (SELECT 1 FROM chat_messages cm WHERE cm.remote_jid = cc.remote_jid AND cm.instance_name IN ($ph)))"
            . ($q !== '' ? ' AND (cc.custom_name LIKE ? OR cc.contact_name LIKE ?' . ($digits !== '' ? ' OR cc.remote_jid LIKE ?' : '') . ')' : '')
            . ' ORDER BY cc.last_message_timestamp DESC LIMIT ' . (int)$limit;
        $params = array_merge($allowed, $allowed);
        if ($q !== '') {
            $params[] = $like;
            $params[] = $like;
            if ($digits !== '') {
                $params[] = '%' . $digits . '%';
            }
        }
        try {
            $st = db()->prepare($sql);
            $st->execute($params);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            // Nome do cadastro (profissional/paciente) quando o contato só tem o número
            $names = [];
            $nums = array_values(array_filter(array_map(static fn($r) => (string)preg_replace('/@.*$/', '', (string)$r['remote_jid']), $rows)));
            if ($nums) {
                $suffixes = array_values(array_unique(array_map(static fn($n) => substr($n, -8), $nums)));
                $phS = implode(' OR ', array_fill(0, count($suffixes), "REPLACE(REPLACE(REPLACE(REPLACE(phone, '-', ''), ' ', ''), '(', ''), ')', '') LIKE ?"));
                $su = db()->prepare("SELECT name, phone FROM users WHERE $phS LIMIT 500");
                $su->execute(array_map(static fn($s) => '%' . $s, $suffixes));
                foreach ($su->fetchAll(PDO::FETCH_ASSOC) as $u) {
                    $names[substr((string)preg_replace('/\D+/', '', (string)$u['phone']), -8)] = (string)$u['name'];
                }
            }
            foreach ($rows as $r) {
                $jid = (string)$r['remote_jid'];
                if (isset($seen[$jid])) {
                    continue;
                }
                $seen[$jid] = true;
                $num = (string)preg_replace('/@.*$/', '', $jid);
                $name = (string)$r['name'];
                if (($name === $jid || $name === $num) && isset($names[substr($num, -8)])) {
                    $name = $names[substr($num, -8)];
                }
                $out[] = ['jid' => $jid, 'name' => $name === $jid ? $num : $name, 'kind' => 'contato', 'sub' => $num];
            }
        } catch (Throwable $e) {
            error_log('[CHAT_FORWARD] destinos: ' . $e->getMessage());
        }
    }
    // Grupos primeiro só quando a busca é por nome; sem busca, conversas recentes no topo
    if ($q === '') {
        usort($out, static fn($a, $b) => ($a['kind'] === 'contato' ? 0 : 1) <=> ($b['kind'] === 'contato' ? 0 : 1));
    }
    return array_slice($out, 0, $limit);
}
