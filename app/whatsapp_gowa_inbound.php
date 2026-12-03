<?php

declare(strict_types=1);

/**
 * Webhook do GOWA v9 -> formato que o sistema já processa.
 *
 * gowa_webhook.php confere a assinatura (X-Hub-Signature-256) e chama
 * wa_gowa_translate(): cada mensagem vira um "messages.upsert" igual ao do
 * Baileys/Evolution (key.remoteJid, key.id, message.conversation,
 * imageMessage...), então chat, reações, interesse em captação, mídia e
 * reabertura de conversa seguem as regras de app/whatsapp_webhook_handler.php.
 *
 * Diferenças do GOWA:
 *  - reação é um evento próprio (message.reaction) com reacted_message_id:
 *    vira reactionMessage na mensagem da captação, como no Baileys;
 *  - horário em RFC3339 (vira número);
 *  - mídia: o GOWA já baixou o arquivo (statics/media/...); o sistema copia
 *    para uploads/chat_media depois de responder ao webhook;
 *  - "device.logged_out" / "device.temporary_ban" viram queda de conexão
 *    (connection.update) com aviso aos administradores.
 *
 * Eventos só do GOWA viram "gowa.*" e são tratados em wa_gowa_handle_event().
 */

/** Confere o X-Hub-Signature-256 (HMAC SHA-256 do corpo com o segredo do webhook). */
function wa_gowa_signature_ok(string $raw, string $header): bool
{
    $secret = wa_gowa_webhook_secret();
    if ($secret === '' || !str_starts_with($header, 'sha256=')) {
        return false;
    }
    return hash_equals(hash_hmac('sha256', $raw, $secret), strtolower(substr($header, 7)));
}

/** "AAAA-MM-DDTHH:MM:SSZ" -> unix. */
function wa_gowa_ts($v): int
{
    if (is_numeric($v)) {
        return (int)$v;
    }
    $t = strtotime((string)$v);
    return $t !== false && $t > 0 ? $t : time();
}

/** Nome do arquivo que o GOWA gravou ("<unix>-<uuid>-<nome>") -> nome original. */
function wa_gowa_display_filename(string $path): string
{
    $base = basename($path);
    if (preg_match('/^\d{9,}-[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}-?(.*)$/i', $base, $m)) {
        return $m[1] !== '' ? $m[1] : $base;
    }
    if (preg_match('/^\d{9,}-(.+)$/', $base, $m)) {
        return $m[1];
    }
    return $base;
}

/**
 * Conteúdo da mensagem do GOWA no formato do sistema (null = nada para mostrar,
 * ex.: cabeçalho de álbum).
 */
function wa_gowa_translate_content(array $p): ?array
{
    $body = (string)($p['body'] ?? '');
    $ctx = null;
    if (!empty($p['replied_to_id'])) {
        $ctx = ['stanzaId' => (string)$p['replied_to_id'], 'quotedMessage' => ['conversation' => (string)($p['quoted_body'] ?? '')]];
        if (!empty($p['replied_to_sender'])) {
            $ctx['participant'] = (string)$p['replied_to_sender'];
        }
    }
    $mentions = array_values(array_filter(array_map('strval', (array)($p['mentions'] ?? []))));
    if ($mentions) {
        $ctx = ($ctx ?? []) + ['mentionedJid' => $mentions];
    }
    $withCtx = static function (array $obj) use ($ctx): array {
        if ($ctx !== null) {
            $obj['contextInfo'] = $ctx;
        }
        return $obj;
    };

    // Mídia: texto do caminho ("statics/media/...") ou objeto {path|url, caption, filename}
    $mediaTypes = ['image' => 'imageMessage', 'video' => 'videoMessage', 'video_note' => 'videoMessage', 'audio' => 'audioMessage',
        'ptt' => 'audioMessage', 'document' => 'documentMessage', 'sticker' => 'stickerMessage'];
    foreach ($mediaTypes as $field => $evoKey) {
        if (!isset($p[$field]) || $p[$field] === '' || $p[$field] === null) {
            continue;
        }
        $v = $p[$field];
        $path = is_string($v) ? $v : (string)($v['path'] ?? '');
        $url = is_array($v) ? (string)($v['url'] ?? '') : '';
        $caption = $body !== '' ? $body : (is_array($v) ? (string)($v['caption'] ?? '') : '');
        $fileName = is_array($v) ? (string)($v['filename'] ?? ($v['file_name'] ?? '')) : '';
        if ($fileName === '' && $path !== '') {
            $fileName = wa_gowa_display_filename($path);
        }
        $type = $field === 'video_note' ? 'video' : ($field === 'ptt' ? 'audio' : $field);
        $mime = is_array($v) && !empty($v['mime_type']) ? (string)$v['mime_type'] : wa_gw_guess_mime($type, $fileName !== '' ? $fileName : $path);
        $obj = ['mimetype' => $mime, 'gowaPath' => $path];
        if ($url !== '') {
            $obj['url'] = $url;
        }
        if ($caption !== '' && in_array($type, ['image', 'video', 'document'], true)) {
            $obj['caption'] = $caption;
        }
        if ($type === 'document') {
            $obj['fileName'] = $fileName !== '' ? $fileName : 'documento';
        }
        if ($type === 'audio') {
            $obj['ptt'] = $field === 'ptt' || str_contains($mime, 'ogg');
        }
        if ($field === 'video_note') {
            $obj['ptv'] = true;
        }
        if (!empty($p['view_once'])) {
            $obj['viewOnce'] = true;
        }
        return [$evoKey => $withCtx($obj)];
    }
    if (is_array($p['contact'] ?? null)) {
        $c = $p['contact'];
        return ['contactMessage' => $withCtx(['displayName' => (string)($c['displayName'] ?? ($c['display_name'] ?? 'Contato')), 'vcard' => (string)($c['vcard'] ?? '')])];
    }
    if (is_array($p['contacts_array'] ?? null)) {
        $cards = [];
        foreach ($p['contacts_array'] as $c) {
            if (is_array($c)) {
                $cards[] = ['displayName' => (string)($c['displayName'] ?? 'Contato'), 'vcard' => (string)($c['vcard'] ?? '')];
            }
        }
        if ($cards) {
            return ['contactsArrayMessage' => ['contacts' => $cards]];
        }
    }
    foreach (['location', 'live_location'] as $lf) {
        if (is_array($p[$lf] ?? null)) {
            $l = $p[$lf];
            return ['locationMessage' => $withCtx(['degreesLatitude' => (float)($l['degreesLatitude'] ?? ($l['latitude'] ?? 0)),
                'degreesLongitude' => (float)($l['degreesLongitude'] ?? ($l['longitude'] ?? 0)),
                'name' => (string)($l['name'] ?? ''), 'address' => (string)($l['address'] ?? '')])];
        }
    }
    if (isset($p['album']) && $body === '') {
        return null; // cabeçalho do álbum: as fotos chegam uma a uma
    }
    if (is_array($p['poll'] ?? null)) {
        $poll = $p['poll'];
        if (($poll['type'] ?? '') === 'creation') {
            $opts = array_map(static fn($o) => is_array($o) ? (string)($o['name'] ?? '') : (string)$o, (array)($poll['options'] ?? []));
            return ['conversation' => '📊 Enquete: ' . (string)($poll['question'] ?? '') . ($opts ? "\n• " . implode("\n• ", $opts) : '')];
        }
        if (($poll['type'] ?? '') === 'vote') {
            $sel = (array)($poll['selected_options'] ?? []);
            return ['conversation' => '🗳️ Voto na enquete "' . (string)($poll['question'] ?? '') . '": ' . ($sel ? implode(', ', array_map('strval', $sel)) : 'voto retirado')];
        }
    }
    if ($body === '') {
        return null;
    }
    return $ctx !== null ? ['extendedTextMessage' => ['text' => $body, 'contextInfo' => $ctx]] : ['conversation' => $body];
}

/** Chave da mensagem (conversa, quem mandou, LID e número). */
function wa_gowa_key(array $p): array
{
    $chat = (string)($p['chat_id'] ?? '');
    $from = (string)($p['from'] ?? '');
    $fromLid = (string)($p['from_lid'] ?? '');
    $fromMe = !empty($p['is_from_me']);
    if ($chat === '') {
        $chat = $from;
    }
    $key = ['remoteJid' => $chat, 'fromMe' => $fromMe, 'id' => (string)($p['id'] ?? '')];
    $isGroup = str_ends_with($chat, '@g.us');
    if ($isGroup) {
        $key['participant'] = $from !== '' ? $from : $fromLid;
        if (str_ends_with($from, '@s.whatsapp.net')) {
            $key['participantPn'] = $from;
        }
        if ($fromLid !== '') {
            $key['participantLid'] = $fromLid;
        }
    } else {
        // Par LID <-> número da conversa (o sistema aprende e mostra o número real)
        $chatLid = (string)($p['chat_lid'] ?? '');
        if ($chatLid !== '' && $chatLid !== $chat) {
            $key['remoteJidAlt'] = $chatLid;
        }
        if (!$fromMe) {
            if (str_ends_with($from, '@s.whatsapp.net')) {
                $key['senderPn'] = $from;
            }
            if ($fromLid !== '') {
                $key['senderLid'] = $fromLid;
            }
            if (str_ends_with($chat, '@lid') && str_ends_with($from, '@s.whatsapp.net')) {
                $key['remoteJidAlt'] = $from;
            }
        }
    }
    return $key;
}

/**
 * Converte um evento do GOWA em payloads do sistema.
 * @return array[] lista de payloads {event, instance, data}
 */
function wa_gowa_translate(array $env, string $instanceHint = ''): array
{
    $event = strtolower(trim((string)($env['event'] ?? '')));
    $p = is_array($env['payload'] ?? null) ? $env['payload'] : [];
    $instance = wa_gowa_instance_for_event((string)($env['session_id'] ?? ''), (string)($env['device_id'] ?? ''), $instanceHint);
    $base = ['instance' => $instance, 'source' => 'gowa'];
    switch ($event) {
        case 'message':
            if ((string)($p['chat_id'] ?? '') === 'status@broadcast') {
                return [];
            }
            $content = wa_gowa_translate_content($p);
            if ($content === null || empty($p['id'])) {
                return [];
            }
            $fromMe = !empty($p['is_from_me']);
            $record = [
                'key' => wa_gowa_key($p),
                'pushName' => $fromMe ? '' : (string)(($p['from_name'] ?? '') !== '' ? $p['from_name'] : ($p['sender_display_name'] ?? '')),
                'message' => $content,
                'messageType' => (string)array_key_first($content),
                'messageTimestamp' => wa_gowa_ts($p['timestamp'] ?? ($env['timestamp'] ?? '')),
                'source' => 'gowa',
            ];
            return [['event' => 'messages.upsert', 'data' => $record] + $base];

        case 'message.reaction':
            $target = (string)($p['reacted_message_id'] ?? '');
            if ($target === '') {
                return [];
            }
            $key = wa_gowa_key($p);
            if ($key['id'] === '') {
                $key['id'] = 'gowareact.' . substr(sha1($target . '|' . ($p['from'] ?? '') . '|' . ($p['reaction'] ?? '') . '|' . ($p['timestamp'] ?? '')), 0, 24);
            }
            $record = [
                'key' => $key,
                'pushName' => !empty($p['is_from_me']) ? '' : (string)(($p['from_name'] ?? '') !== '' ? $p['from_name'] : ($p['sender_display_name'] ?? '')),
                'message' => ['reactionMessage' => ['key' => ['remoteJid' => (string)($p['chat_id'] ?? ''), 'id' => $target, 'fromMe' => true], 'text' => (string)($p['reaction'] ?? '')]],
                'messageType' => 'reactionMessage',
                'messageTimestamp' => wa_gowa_ts($p['timestamp'] ?? ($env['timestamp'] ?? '')),
                'source' => 'gowa',
            ];
            return [['event' => 'messages.upsert', 'data' => $record] + $base];

        case 'message.edited':
            $orig = (string)($p['original_message_id'] ?? '');
            if ($orig === '' || (string)($p['body'] ?? '') === '') {
                return [];
            }
            $key = wa_gowa_key($p);
            $record = ['key' => $key, 'pushName' => '', 'messageTimestamp' => wa_gowa_ts($p['timestamp'] ?? ''), 'source' => 'gowa',
                'message' => ['protocolMessage' => ['type' => 'MESSAGE_EDIT', 'key' => ['remoteJid' => $key['remoteJid'], 'id' => $orig],
                    'editedMessage' => ['conversation' => (string)$p['body']]]], 'messageType' => 'protocolMessage'];
            return [['event' => 'messages.upsert', 'data' => $record] + $base];

        case 'message.revoked':
            return [['event' => 'gowa.revoked', 'data' => $p + ['key' => ['id' => 'revoke.' . (string)($p['revoked_message_id'] ?? ($p['id'] ?? ''))]]] + $base];

        case 'group.participants':
        case 'group.info':
        case 'group.joined':
            return [['event' => 'gowa.group', 'data' => ['type' => $event, 'payload' => $p, 'timestamp' => (string)($env['timestamp'] ?? ''),
                'key' => ['id' => 'grp.' . substr(sha1(json_encode($p) . '|' . ($env['timestamp'] ?? '')), 0, 24)]]] + $base];

        case 'device.logged_out':
        case 'device.temporary_ban':
        case 'device.reachout_timelock':
            $out = [['event' => 'gowa.device', 'data' => ['type' => $event, 'payload' => $p, 'timestamp' => (string)($env['timestamp'] ?? ''),
                'key' => ['id' => 'dev.' . substr(sha1($event . json_encode($p) . '|' . ($env['timestamp'] ?? '')), 0, 24)]]] + $base];
            if ($event !== 'device.reachout_timelock') {
                // Queda de conexão no formato do resto do sistema (saúde, tela, captação)
                $out[] = ['event' => 'connection.update', 'data' => ['state' => 'close',
                    'statusReason' => $event === 'device.temporary_ban' ? 'ban' : (int)($p['code'] ?? 401),
                    'key' => ['id' => 'conn.' . substr(sha1($event . ($env['timestamp'] ?? '') . $instance), 0, 24)]]] + $base;
            }
            return $out;

        case 'call.offer':
            return [['event' => 'gowa.call', 'data' => $p + ['key' => ['id' => 'call.' . (string)($p['call_id'] ?? ($p['id'] ?? uniqid()))]]] + $base];
    }
    // message.ack, presença, etiquetas, canais: o sistema não usa
    return [];
}

// ---------------------------------------------------------------------------
// Eventos "gowa.*" (chamados por wa_webhook_handle)
// ---------------------------------------------------------------------------

function wa_gowa_handle_event(string $event, array $payload): void
{
    $instance = (string)($payload['instance'] ?? '');
    $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
    switch ($event) {
        case 'gowa.group':
            wa_gowa_handle_group($instance, (string)($data['type'] ?? ''), is_array($data['payload'] ?? null) ? $data['payload'] : [], (string)($data['timestamp'] ?? ''));
            break;
        case 'gowa.device':
            wa_gowa_handle_device($instance, (string)($data['type'] ?? ''), is_array($data['payload'] ?? null) ? $data['payload'] : []);
            break;
        case 'gowa.revoked':
            // O histórico não é apagado: só registra que a pessoa apagou no WhatsApp
            $rid = (string)($data['revoked_message_id'] ?? '');
            wa_event_log('info', 'processamento', 'mensagem_apagada_no_whatsapp', ['instance' => $instance, 'jid' => (string)($data['chat_id'] ?? '') ?: null,
                'message_id' => $rid !== '' ? $rid : null,
                'summary' => 'Mensagem apagada para todos no WhatsApp' . (!empty($data['revoked_from_me']) ? ' (por nós)' : ' pelo contato') . ': a cópia do sistema foi mantida']);
            break;
        case 'gowa.call':
            wa_event_log('info', 'recebida', 'ligacao_recebida', ['instance' => $instance, 'jid' => (string)($data['from'] ?? ($data['call_creator'] ?? '')) ?: null,
                'summary' => 'Ligação recebida no WhatsApp (o sistema não atende ligações)', 'details' => $data]);
            break;
    }
}

function wa_gowa_handle_group(string $instance, string $type, array $g, string $when): void
{
    $jid = (string)($g['chat_id'] ?? '');
    if ($jid !== '' && function_exists('wa_gowa_group_cache_forget')) {
        wa_gowa_group_cache_forget($instance, $jid);
    }
    if ($type === 'group.info') {
        $name = trim((string)($g['name'] ?? ''));
        if ($jid !== '' && $name !== '') {
            try {
                db()->prepare('UPDATE whatsapp_groups SET name = ? WHERE evolution_group_jid = ?')->execute([$name, $jid]);
            } catch (Throwable $e) {}
            try {
                db()->prepare('UPDATE chat_groups SET group_name = ? WHERE group_jid = ?')->execute([$name, $jid]);
            } catch (Throwable $e) {}
        }
        wa_event_log('info', 'grupo', 'grupo_atualizado', ['instance' => $instance, 'jid' => $jid ?: null, 'summary' => 'Nome do grupo mudou para "' . $name . '"']);
        return;
    }
    if ($type === 'group.joined') {
        wa_event_log('info', 'grupo', 'adicionado_ao_grupo', ['instance' => $instance, 'jid' => $jid ?: null, 'summary' => 'Este número foi adicionado a um grupo', 'details' => $g]);
        return;
    }
    $action = strtolower((string)($g['type'] ?? ''));
    $jids = array_values(array_filter(array_map('strval', (array)($g['jids'] ?? []))));
    if ($jid === '' || !$jids) {
        return;
    }
    $labels = array_map(static fn($j) => (string)preg_replace('/@.*$/', '', $j), $jids);
    $verb = ['join' => 'entrou no grupo', 'leave' => 'saiu do grupo', 'promote' => 'virou administrador(a)', 'demote' => 'deixou de ser administrador(a)'][$action] ?? $action;
    if ($action === 'join' || $action === 'leave') {
        // Aviso no chat do grupo (como o WhatsApp mostra)
        $label = count($labels) > 5 ? implode(', ', array_slice($labels, 0, 5)) . ' e mais ' . (count($labels) - 5) : implode(', ', $labels);
        try {
            db()->prepare("INSERT INTO chat_messages (remote_jid, instance_name, message_text, message_type, from_me, message_timestamp, external_message_id)
                           VALUES (?, ?, ?, 'system', 0, ?, ?)")
                ->execute([$jid, $instance !== '' ? $instance : null, '👤 ' . $label . ' ' . $verb, wa_gowa_ts($when !== '' ? $when : time()),
                    'gowagrp.' . substr(sha1($jid . '|' . $action . '|' . implode(',', $jids) . '|' . $when), 0, 30)]);
        } catch (Throwable $e) {}
    }
    wa_event_log('info', 'grupo', $action === 'join' ? 'participante_entrou' : ($action === 'leave' ? 'participante_saiu' : 'participante_' . $action), [
        'instance' => $instance, 'jid' => $jid, 'summary' => count($jids) . ' participante(s) ' . $verb, 'details' => ['numeros' => array_slice($labels, 0, 100)]]);
}

function wa_gowa_handle_device(string $instance, string $type, array $p): void
{
    if ($type === 'device.logged_out') {
        $code = (int)($p['code'] ?? 401);
        $why = ['401' => 'o aparelho foi desconectado pelo celular', '403' => 'o WhatsApp bloqueou ou trocou o celular principal',
            '406' => 'o WhatsApp encerrou a sessão (possível banimento)'][(string)$code] ?? (string)($p['reason'] ?? 'motivo não informado');
        wa_event_log('error', 'conexao', 'sessao_encerrada_no_celular', ['instance' => $instance, 'status' => 'close', 'http' => $code,
            'summary' => 'GOWA: o WhatsApp desconectou este número (código ' . $code . ': ' . $why . '). Precisa ler o QR Code (ou o código de pareamento) de novo.',
            'details' => $p]);
        if (function_exists('wa_watchdog_notify')) {
            wa_watchdog_notify($instance, 'logged_out', 'WhatsApp "' . $instance . '" desconectado', 'O WhatsApp desconectou este número no GOWA (' . $why . '). Conecte de novo em Configurações → WhatsApp.');
        }
        return;
    }
    if ($type === 'device.temporary_ban') {
        $hours = round((int)($p['expires_in_seconds'] ?? 0) / 3600, 1);
        $why = ['101' => 'muitas mensagens para quem não tem o número salvo', '102' => 'muitas pessoas bloquearam o número',
            '103' => 'muitos grupos criados com quem não tem o número salvo', '104' => 'a mesma mensagem para muitas pessoas',
            '106' => 'muitas mensagens para lista de transmissão'][(string)($p['code'] ?? '')] ?? (string)($p['reason'] ?? '');
        wa_event_log('error', 'conexao', 'banimento_temporario', ['instance' => $instance, 'status' => 'close',
            'summary' => 'GOWA: o WhatsApp BLOQUEOU este número temporariamente' . ($hours > 0 ? ' por ' . $hours . ' h' : '') . ($why !== '' ? ' (' . $why . ')' : '') . '. Ele volta sozinho depois do prazo.',
            'details' => $p]);
        if (function_exists('wa_watchdog_notify')) {
            wa_watchdog_notify($instance, 'ban', 'WhatsApp "' . $instance . '" bloqueado temporariamente',
                'O WhatsApp bloqueou este número' . ($hours > 0 ? ' por ' . $hours . ' h' : '') . ($why !== '' ? ': ' . $why : '') . '. Evite captações e envios em massa por ele até liberar.');
        }
        return;
    }
    if ($type === 'device.reachout_timelock') {
        $active = !empty($p['is_active']);
        wa_event_log($active ? 'warn' : 'info', 'conexao', 'restricao_novas_conversas', ['instance' => $instance,
            'summary' => $active ? 'GOWA: o WhatsApp impediu este número de iniciar conversas novas' . (!empty($p['ends_at']) ? ' até ' . date('d/m H:i', wa_gowa_ts($p['ends_at'])) : '') . ' (envios para quem nunca conversou falham com erro 463).'
                : 'GOWA: restrição para iniciar conversas novas foi retirada',
            'details' => $p]);
        if ($active && function_exists('wa_watchdog_notify')) {
            wa_watchdog_notify($instance, 'reachout', 'WhatsApp "' . $instance . '" sem poder iniciar conversas', 'O WhatsApp impediu este número de mandar mensagem para quem nunca conversou com ele. Conversas já existentes continuam.');
        }
    }
}
