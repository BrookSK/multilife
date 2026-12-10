<?php

declare(strict_types=1);

/**
 * Recebimento do webhook da API do WhatsApp (modelo do helpdeskON).
 *
 * Fluxo: o webhook decodifica o evento e chama wa_webhook_handle(). Cada mensagem
 * passa por UM processamento (wa_wh_process_message): identifica o tipo, grava a
 * mídia, deduplica pelo id da mensagem do WhatsApp e grava em chat_messages e
 * chat_contacts. Roda depois que o webhook já respondeu 200 à API do WhatsApp (fila
 * em app/whatsapp_webhook_inbox.php).
 *
 * Particularidades do multilife mantidas:
 *  - WhatsApp de cada mensagem (instance_name) para separar as conversas;
 *  - reação em mensagem de captação registra o interesse do profissional;
 *  - confirmação do disparo de captação (demand_dispatch_confirm_from_webhook);
 *  - saúde da conexão (whatsapp_health_handle_webhook);
 *  - contato indicado no formato "[Contato indicado] 👤 Nome — telefone";
 *  - número real quando o WhatsApp manda só o LID (@lid);
 *  - conversa concluída volta para "aguardando" quando o contato responde.
 */

/** Ponto de entrada: um payload do webhook. */
function wa_webhook_handle(array $payload): void
{
    $event = strtolower(str_replace('_', '.', (string)($payload['event'] ?? '')));
    $instance = trim((string)($payload['instance'] ?? ($payload['instanceName'] ?? '')));
    // Usado pelos helpers (rastreio, mídia, LID)
    $GLOBALS['_webhookInstanceName'] = $instance !== '' ? $instance : null;

    // API oficial: situação de envio, grupos, modelos e avisos da conta (app/whatsapp_cloud_inbound.php)
    if (str_starts_with($event, 'cloud.')) {
        if (function_exists('wa_cloud_handle_event')) {
            wa_cloud_handle_event($event, $payload);
        }
        return;
    }
    // GOWA: grupos, aparelho desconectado/bloqueado, ligações (app/whatsapp_gowa_inbound.php)
    if (str_starts_with($event, 'gowa.')) {
        if (function_exists('wa_gowa_handle_event')) {
            wa_gowa_handle_event($event, $payload);
        }
        return;
    }

    // Saúde da conexão (connection.update / qrcode.updated)
    if (function_exists('whatsapp_health_handle_webhook')
        && whatsapp_health_handle_webhook($event, $instance, $payload)) {
        return;
    }

    // Confirma o disparo de captação quando o eco da mensagem chega ao grupo
    if (function_exists('demand_dispatch_confirm_from_webhook')) {
        try {
            demand_dispatch_confirm_from_webhook($event, $payload);
        } catch (Throwable $e) {
            wa_event_log('error', 'captacao', 'confirmar_disparo_falhou', [
                'instance' => $instance !== '' ? $instance : null, 'status' => $event,
                'summary' => 'Erro ao confirmar o disparo de captação pelo eco da mensagem: ' . mb_substr($e->getMessage(), 0, 200),
                'error' => $e,
            ]);
        }
    }

    switch ($event) {
        case 'messages.upsert':
        case 'send.message':
            foreach (wa_wh_message_list($payload['data'] ?? []) as $msg) {
                try {
                    wa_wh_process_message($instance, $msg, $event);
                } catch (Throwable $e) {
                    error_log('[WEBHOOK] erro ao processar mensagem: ' . $e->getMessage());
                    chat_webhook_trace($event, (array)($msg['key'] ?? []), 'erro: ' . $e->getMessage());
                }
            }
            break;
        case 'messages.delete':
            wa_wh_handle_delete($payload['data'] ?? []);
            break;
        case 'contacts.upsert':
        case 'contacts.update':
            wa_wh_handle_contacts($payload['data'] ?? []);
            break;
    }
}

/** Lista de mensagens do payload (formatos v1 e v2). */
function wa_wh_message_list($data): array
{
    if (!is_array($data)) {
        return [];
    }
    if (isset($data['messages']) && is_array($data['messages'])) {
        return array_values(array_filter($data['messages'], 'is_array'));
    }
    if (isset($data[0]) && is_array($data[0])) {
        return array_values(array_filter($data, 'is_array'));
    }
    if (isset($data['key'])) {
        return [$data];
    }
    return [];
}

/**
 * JID da conversa (número real). O WhatsApp pode identificar o contato por um
 * LID (@lid); a API do WhatsApp manda o número em remoteJidAlt/senderPn.
 */
function wa_wh_resolve_jid(array $key, bool $fromMe): string
{
    $remoteJid = (string)($key['remoteJid'] ?? '');
    $alt = (string)($key['remoteJidAlt'] ?? '');
    $senderPn = (string)($key['senderPn'] ?? '');
    $senderLid = (string)($key['senderLid'] ?? '');
    if ($remoteJid === '' || strpos($remoteJid, '@g.us') !== false) {
        return $remoteJid;
    }
    $isPn = static fn(string $j): bool => strpos($j, '@s.whatsapp.net') !== false;
    $isLid = static fn(string $j): bool => substr($j, -4) === '@lid';

    // Aprende o par LID <-> número quando a mensagem traz os dois
    if ($isLid($remoteJid) && $isPn($alt)) chat_lid_remember($remoteJid, $alt);
    if ($isPn($remoteJid) && $isLid($alt)) chat_lid_remember($alt, $remoteJid);
    if (!$fromMe) {
        if ($isPn($remoteJid) && $isLid($senderLid)) chat_lid_remember($senderLid, $remoteJid);
        if ($isLid($remoteJid) && $isPn($senderPn)) chat_lid_remember($remoteJid, $senderPn);
    }

    if (!$isLid($remoteJid)) {
        return $remoteJid;
    }
    if ($isPn($alt)) return $alt;
    if (!$fromMe && $isPn($senderPn)) return $senderPn;
    $known = chat_lid_lookup($remoteJid);
    return $known !== '' ? $known : $remoteJid;
}

/** Desembrulha mensagens temporárias / de visualização única / de outro aparelho. */
function wa_wh_unwrap(array $message): array
{
    for ($i = 0; $i < 3; $i++) {
        $changed = false;
        foreach (['ephemeralMessage', 'viewOnceMessage', 'viewOnceMessageV2', 'viewOnceMessageV2Extension', 'deviceSentMessage', 'documentWithCaptionMessage'] as $w) {
            if (isset($message[$w]['message']) && is_array($message[$w]['message'])) {
                $base64 = $message['base64'] ?? null;
                $message = $message[$w]['message'];
                if ($base64 !== null && !isset($message['base64'])) {
                    $message['base64'] = $base64;
                }
                $changed = true;
            }
        }
        if (!$changed) {
            break;
        }
    }
    return $message;
}

/** Textos de sistema do WhatsApp que não são mensagens de verdade. */
function wa_wh_is_system_text(string $text): bool
{
    foreach (['Aguardando mensagem', 'Waiting for message', 'Essa mensagem foi eliminada', 'This message was deleted', 'Uma mensagem foi eliminada'] as $p) {
        if (stripos($text, $p) !== false) {
            return true;
        }
    }
    return false;
}

/**
 * Tipo e conteúdo da mensagem (mesma ordem do helpdeskON: o conteúdo real vem
 * primeiro, então a chave de criptografia de grupo não descarta mais o texto).
 *
 * @return array{type:string,text:string,mime:?string,filename:?string,size:?int,media_key:?string}|null null = ignorar
 */
function wa_wh_parse_content(array $m): ?array
{
    $r = ['type' => 'text', 'text' => '', 'mime' => null, 'filename' => null, 'size' => null, 'media_key' => null];

    if (isset($m['conversation'])) {
        $r['text'] = (string)$m['conversation'];
    } elseif (isset($m['extendedTextMessage']['text'])) {
        $r['text'] = (string)$m['extendedTextMessage']['text'];
    } elseif (isset($m['imageMessage'])) {
        $r = array_merge($r, ['type' => 'image', 'text' => (string)($m['imageMessage']['caption'] ?? '') ?: '[Imagem]',
            'mime' => $m['imageMessage']['mimetype'] ?? 'image/jpeg', 'filename' => 'image.jpg',
            'size' => isset($m['imageMessage']['fileLength']) ? (int)$m['imageMessage']['fileLength'] : null, 'media_key' => 'imageMessage']);
    } elseif (isset($m['audioMessage'])) {
        $r = array_merge($r, ['type' => 'audio', 'text' => '[Áudio]',
            'mime' => $m['audioMessage']['mimetype'] ?? 'audio/ogg; codecs=opus', 'filename' => 'audio.ogg',
            'size' => isset($m['audioMessage']['fileLength']) ? (int)$m['audioMessage']['fileLength'] : null, 'media_key' => 'audioMessage']);
    } elseif (isset($m['videoMessage'])) {
        $r = array_merge($r, ['type' => 'video', 'text' => (string)($m['videoMessage']['caption'] ?? '') ?: '[Vídeo]',
            'mime' => $m['videoMessage']['mimetype'] ?? 'video/mp4', 'filename' => 'video.mp4',
            'size' => isset($m['videoMessage']['fileLength']) ? (int)$m['videoMessage']['fileLength'] : null, 'media_key' => 'videoMessage']);
    } elseif (isset($m['documentMessage'])) {
        $r = array_merge($r, ['type' => 'document', 'text' => (string)($m['documentMessage']['caption'] ?? '') ?: '[Documento]',
            'mime' => $m['documentMessage']['mimetype'] ?? 'application/octet-stream',
            'filename' => (string)($m['documentMessage']['fileName'] ?? 'documento'),
            'size' => isset($m['documentMessage']['fileLength']) ? (int)$m['documentMessage']['fileLength'] : null, 'media_key' => 'documentMessage']);
    } elseif (isset($m['stickerMessage'])) {
        $r = array_merge($r, ['type' => 'sticker', 'text' => '[Sticker]', 'mime' => $m['stickerMessage']['mimetype'] ?? 'image/webp',
            'filename' => 'sticker.webp', 'media_key' => 'stickerMessage']);
    } elseif (isset($m['contactMessage']) || isset($m['contactsArrayMessage'])) {
        // Contato indicado (formato lido pelo chat para montar o cartão)
        $contacts = isset($m['contactMessage']) ? [$m['contactMessage']] : (array)($m['contactsArrayMessage']['contacts'] ?? []);
        $parts = [];
        foreach ($contacts as $ct) {
            if (!is_array($ct)) continue;
            $name = trim((string)($ct['displayName'] ?? ''));
            $vcard = (string)($ct['vcard'] ?? '');
            $phone = '';
            if ($vcard !== '' && preg_match('/waid=(\d+)/i', $vcard, $mm)) {
                $phone = $mm[1];
            } elseif ($vcard !== '' && preg_match('/TEL[^:]*:([+\d\s\-()]+)/i', $vcard, $mm2)) {
                $phone = (string)preg_replace('/\D+/', '', $mm2[1]);
            }
            $parts[] = '👤 ' . ($name !== '' ? $name : 'Contato') . ($phone !== '' ? ' — ' . $phone : '');
        }
        $r['type'] = 'contact';
        $r['text'] = '[Contato indicado] ' . implode(' | ', $parts);
    } elseif (isset($m['locationMessage'])) {
        $loc = $m['locationMessage'];
        $name = trim((string)($loc['name'] ?? ''));
        $coords = isset($loc['degreesLatitude'], $loc['degreesLongitude']) ? ' (' . $loc['degreesLatitude'] . ', ' . $loc['degreesLongitude'] . ')' : '';
        $r['text'] = '📍 Localização' . ($name !== '' ? ': ' . $name : '') . $coords;
    } elseif (isset($m['pollCreationMessage']) || isset($m['pollCreationMessageV3'])) {
        $poll = $m['pollCreationMessage'] ?? $m['pollCreationMessageV3'];
        $r['text'] = '📊 Enquete' . (!empty($poll['name']) ? ': ' . $poll['name'] : '');
    } elseif (isset($m['listMessage'])) {
        $r['text'] = '📋 Lista' . (!empty($m['listMessage']['title']) ? ': ' . $m['listMessage']['title'] : '');
    } elseif (isset($m['buttonsResponseMessage']['selectedDisplayText'])) {
        $r['text'] = (string)$m['buttonsResponseMessage']['selectedDisplayText'];
    } elseif (isset($m['listResponseMessage']['title'])) {
        $r['text'] = (string)$m['listResponseMessage']['title'];
    } elseif (isset($m['templateButtonReplyMessage']['selectedDisplayText'])) {
        $r['text'] = (string)$m['templateButtonReplyMessage']['selectedDisplayText'];
    } else {
        // Só chave de criptografia, enquete votada, protocolo etc.: não é mensagem
        return null;
    }

    if ($r['type'] === 'text' && (trim($r['text']) === '' || wa_wh_is_system_text($r['text']))) {
        return null;
    }
    return $r;
}

/** contextInfo (resposta/citação e menções) da mensagem. */
function wa_wh_context(array $m): array
{
    $ctx = null;
    foreach (['extendedTextMessage', 'imageMessage', 'videoMessage', 'audioMessage', 'documentMessage', 'stickerMessage', 'contactMessage'] as $src) {
        if (isset($m[$src]['contextInfo']) && is_array($m[$src]['contextInfo'])) {
            $ctx = $m[$src]['contextInfo'];
            break;
        }
    }
    if ($ctx === null && isset($m['contextInfo']) && is_array($m['contextInfo'])) {
        $ctx = $m['contextInfo'];
    }
    $out = ['quoted_id' => null, 'quoted_text' => null, 'quoted_sender' => null, 'mentions' => null];
    if ($ctx === null) {
        return $out;
    }
    $out['quoted_id'] = $ctx['stanzaId'] ?? null;
    $out['quoted_sender'] = $ctx['participant'] ?? null;
    $q = is_array($ctx['quotedMessage'] ?? null) ? $ctx['quotedMessage'] : [];
    if ($q) {
        $out['quoted_text'] = $q['conversation'] ?? ($q['extendedTextMessage']['text'] ?? ($q['imageMessage']['caption'] ?? ($q['videoMessage']['caption'] ?? ($q['documentMessage']['caption'] ?? null))));
        if (empty($out['quoted_text'])) {
            foreach (['audioMessage' => '[Áudio]', 'imageMessage' => '[Imagem]', 'videoMessage' => '[Vídeo]', 'documentMessage' => '[Documento]', 'stickerMessage' => '[Sticker]'] as $k => $label) {
                if (isset($q[$k])) { $out['quoted_text'] = $label; break; }
            }
        }
    }
    if (!empty($ctx['mentionedJid']) && is_array($ctx['mentionedJid'])) {
        $out['mentions'] = json_encode(array_values($ctx['mentionedJid']));
    }
    return $out;
}

/** Grava a mídia (base64 do payload, ou baixada pela API do WhatsApp). Retorna a URL local. */
function wa_wh_store_media(string $instance, array $msg, array $message, array $parsed): ?string
{
    $b64 = (string)($message['base64'] ?? ($msg['message']['base64'] ?? ($msg['base64'] ?? '')));
    if ($b64 !== '') {
        $bin = base64_decode($b64, true);
        if ($bin !== false && $bin !== '') {
            $ext = wa_wh_media_ext((string)$parsed['mime'], (string)$parsed['filename'], (string)$parsed['type']);
            $dir = dirname(__DIR__) . '/uploads/chat_media/' . date('Y-m');
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $name = uniqid('chat_', true) . '.' . $ext;
            if (@file_put_contents($dir . '/' . $name, $bin) !== false) {
                $url = '/uploads/chat_media/' . date('Y-m') . '/' . $name;
                wa_media_log_saved($msg, $parsed, $bin, $url, 'webhook');
                return $url;
            }
            wa_event_log('error', 'midia', 'gravar_arquivo_falhou', [
                'jid' => $msg['key']['remoteJid'] ?? null, 'message_id' => $msg['key']['id'] ?? null, 'status' => (string)$parsed['type'],
                'summary' => 'Não foi possível gravar a mídia recebida na pasta uploads/chat_media (permissão/espaço em disco)',
                'details' => ['pasta' => $dir, 'kb' => round(strlen($bin) / 1024)],
            ]);
        } else {
            wa_event_log('warn', 'midia', 'base64_invalido', [
                'jid' => $msg['key']['remoteJid'] ?? null, 'message_id' => $msg['key']['id'] ?? null,
                'summary' => 'A mídia veio no webhook com base64 inválido: tentando baixar pelo serviço',
            ]);
        }
    }
    // Sem base64 no payload: pede o arquivo à API do WhatsApp
    $fetched = chat_wa_fetch_media($msg, $instance);
    $url = $fetched['url'] ?? null;
    wa_event_log($url ? 'debug' : 'error', 'midia', $url ? 'baixada_pelo_sistema' : 'midia_perdida', [
        'jid' => $msg['key']['remoteJid'] ?? null, 'message_id' => $msg['key']['id'] ?? null, 'status' => (string)$parsed['type'],
        'summary' => $url
            ? 'Mídia baixada do serviço pelo sistema (não veio junto no webhook)'
            : 'Mídia NÃO ficou disponível: não veio no webhook e o download pelo serviço falhou (a mensagem fica sem o arquivo)',
        'details' => ['mime' => $parsed['mime'] ?? null, 'arquivo' => $parsed['filename'] ?? null, 'tamanho' => $parsed['size'] ?? null],
    ]);
    return $url;
}

/**
 * Log da mídia gravada: tamanho, tipo real pelo conteúdo e se a imagem abre.
 * Imagem que não abre (conteúdo que não é imagem) vira aviso, com os primeiros bytes.
 */
function wa_media_log_saved(array $msg, array $parsed, string $bin, string $url, string $via): void
{
    if (!function_exists('wa_event_log')) {
        return;
    }
    $real = '';
    if (function_exists('finfo_open')) {
        $fi = @finfo_open(FILEINFO_MIME_TYPE);
        $real = $fi ? (string)@finfo_buffer($fi, $bin) : '';
    }
    $isImage = in_array((string)$parsed['type'], ['image', 'sticker'], true);
    $opens = !$isImage || @getimagesizefromstring($bin) !== false || str_starts_with($real, 'image/');
    wa_event_log($opens ? 'debug' : 'warn', 'midia', $opens ? 'midia_gravada' : 'imagem_invalida', [
        'jid' => $msg['key']['remoteJid'] ?? null, 'message_id' => $msg['key']['id'] ?? null, 'status' => (string)$parsed['type'],
        'summary' => $opens
            ? 'Mídia gravada (' . round(strlen($bin) / 1024) . ' KB, ' . ($real !== '' ? $real : (string)$parsed['mime']) . ', via ' . $via . '): ' . $url
            : 'A imagem recebida foi gravada mas NÃO é uma imagem válida (' . ($real !== '' ? $real : 'tipo desconhecido') . ', ' . round(strlen($bin) / 1024) . ' KB): ' . $url,
        'details' => ['url' => $url, 'bytes' => strlen($bin), 'tipoReal' => $real, 'tipoInformado' => $parsed['mime'] ?? null, 'via' => $via,
            'inicio' => bin2hex(substr($bin, 0, 16))],
    ]);
}

function wa_wh_media_ext(string $mime, string $filename, string $type): string
{
    $fromName = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $map = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'video/mp4' => 'mp4', 'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/aac' => 'aac',
        'application/pdf' => 'pdf',
    ];
    $base = strtolower(trim(explode(';', $mime)[0]));
    $ext = $type === 'document' && $fromName !== '' ? $fromName : ($map[$base] ?? ($fromName !== '' ? $fromName : 'bin'));
    if ($type === 'sticker') {
        $ext = 'webp';
    }
    return (string)preg_replace('/[^a-z0-9]/', '', $ext) ?: 'bin';
}

/** Processa UMA mensagem (recebida, enviada pelo celular ou eco do envio pela API). */
function wa_wh_process_message(string $instance, array $msg, string $event): void
{
    $key = is_array($msg['key'] ?? null) ? $msg['key'] : [];
    $rawJid = (string)($key['remoteJid'] ?? '');
    $extId = (string)($key['id'] ?? '');
    $fromMe = !empty($key['fromMe']);
    if ($rawJid === '' || $extId === '') {
        return;
    }
    if (strpos($rawJid, 'status@') !== false || strpos($rawJid, 'broadcast') !== false) {
        return;
    }

    $message = wa_wh_unwrap(is_array($msg['message'] ?? null) ? $msg['message'] : []);
    $ts = chat_wa_record_ts($msg);
    if ($ts <= 0) {
        $ts = time();
    }
    $isGroup = strpos($rawJid, '@g.us') !== false;
    $participant = (string)($key['participant'] ?? ($msg['participant'] ?? ''));
    $participantPn = (string)($key['participantPn'] ?? ($key['participantAlt'] ?? ''));
    $pushName = trim((string)($msg['pushName'] ?? ''));

    // Reação: tabela própria + interesse em captação
    if (isset($message['reactionMessage'])) {
        wa_wh_handle_reaction($rawJid, $message['reactionMessage'], $fromMe, $participant, $participantPn, $pushName, $ts, $key);
        return;
    }

    // Mensagem apagada / editada (protocolo)
    if (isset($message['protocolMessage'])) {
        $proto = $message['protocolMessage'];
        $targetId = (string)($proto['key']['id'] ?? '');
        if ($targetId !== '' && isset($proto['editedMessage']) && is_array($proto['editedMessage'])) {
            $edited = wa_wh_parse_content(wa_wh_unwrap($proto['editedMessage']));
            if ($edited && $edited['type'] === 'text') {
                $up = db()->prepare('UPDATE chat_messages SET message_text = ? WHERE external_message_id = ?');
                $up->execute([$edited['text'], $targetId]);
                wa_event_log('info', 'processamento', 'mensagem_editada', [
                    'jid' => $rawJid, 'message_id' => $targetId, 'status' => $event,
                    'summary' => 'Mensagem editada' . ($fromMe ? ' (por nós)' : ' pelo contato') . ($up->rowCount() ? ': texto atualizado no chat' : ': não estava no chat do sistema'),
                    'details' => ['novoTexto' => mb_substr((string)$edited['text'], 0, 300)],
                ]);
            }
        } elseif ($targetId !== '' && (($proto['type'] ?? null) === 'REVOKE' || ($proto['type'] ?? null) === 0)) {
            $del = db()->prepare('DELETE FROM chat_messages WHERE external_message_id = ?');
            $del->execute([$targetId]);
            wa_event_log('info', 'processamento', 'mensagem_apagada', [
                'jid' => $rawJid, 'message_id' => $targetId, 'status' => $event,
                'summary' => 'Mensagem apagada para todos' . ($fromMe ? ' (por nós)' : ' pelo contato') . ($del->rowCount() ? ': removida do chat do sistema' : ': não estava no chat do sistema'),
            ]);
        }
        return;
    }

    $parsed = wa_wh_parse_content($message);
    if ($parsed === null) {
        chat_webhook_trace($event, $key, 'ignorada: sem conteúdo | tipos: ' . implode(',', array_keys($message)));
        return;
    }

    $jid = chat_store_normalize_jid(wa_wh_resolve_jid($key, $fromMe));
    $locked = chat_msg_lock($extId, 5);
    try {
        // Já gravada (pelo envio do sistema ou entrega repetida)
        $existingId = chat_msg_find_by_external_id($extId);
        if ($existingId > 0) {
            // Completa a mídia se a linha existente ficou sem arquivo
            if ($parsed['media_key'] !== null) {
                $st = db()->prepare("SELECT 1 FROM chat_messages WHERE id = ? AND (media_url IS NULL OR media_url = '')");
                $st->execute([$existingId]);
                if ($st->fetchColumn()) {
                    $url = wa_wh_store_media($instance, $msg, $message, $parsed);
                    if ($url) {
                        db()->prepare('UPDATE chat_messages SET media_url = ?, media_mime_type = COALESCE(media_mime_type, ?) WHERE id = ?')
                            ->execute([$url, $parsed['mime'], $existingId]);
                    }
                }
            }
            chat_webhook_trace($event, $key, 'já existia', $jid, $parsed['text']);
            return;
        }

        // Eco de texto enviado pelo sistema e gravado sem o id (ex.: follow-up)
        if ($fromMe && $parsed['type'] === 'text') {
            $st = db()->prepare("SELECT id FROM chat_messages WHERE remote_jid = ? AND from_me = 1 AND message_text = ?
                                 AND external_message_id IS NULL AND message_timestamp BETWEEN ? AND ? ORDER BY id ASC LIMIT 1");
            $st->execute([$jid, $parsed['text'], $ts - 60, $ts + 60]);
            $echoId = (int)($st->fetchColumn() ?: 0);
            if ($echoId > 0) {
                db()->prepare('UPDATE chat_messages SET external_message_id = ? WHERE id = ?')->execute([$extId, $echoId]);
                chat_webhook_trace($event, $key, 'eco do sistema (já existia)', $jid, $parsed['text']);
                return;
            }
        }

        $mediaUrl = $parsed['media_key'] !== null ? wa_wh_store_media($instance, $msg, $message, $parsed) : null;
        $ctx = wa_wh_context($message);
        $senderName = $fromMe ? null : ($pushName !== '' ? $pushName : null);

        db()->prepare("INSERT INTO chat_messages
                (remote_jid, instance_name, message_text, message_type, media_url, media_mime_type, media_filename, media_size,
                 from_me, message_timestamp, quoted_message_id, quoted_message_text, quoted_message_sender, mentioned_jids,
                 sender_name, participant_jid, external_message_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $jid, $instance !== '' ? $instance : null, $parsed['text'], $parsed['type'], $mediaUrl, $parsed['mime'],
                $parsed['filename'], $parsed['size'], $fromMe ? 1 : 0, $ts,
                $ctx['quoted_id'], $ctx['quoted_text'], $ctx['quoted_sender'], $ctx['mentions'],
                $senderName, $participant !== '' ? $participant : null, $extId,
            ]);

        wa_wh_upsert_contact($jid, $instance, $isGroup, $fromMe, $pushName, $ts, $parsed);
        chat_webhook_trace($event, $key, 'gravada', $jid, $parsed['text']);
    } finally {
        if ($locked) {
            chat_msg_unlock($extId);
        }
    }
}

/** Conversa na lista: cria/atualiza com a última mensagem (também quando enviada). */
function wa_wh_upsert_contact(string $jid, string $instance, bool $isGroup, bool $fromMe, string $pushName, int $ts, array $parsed): void
{
    $number = str_replace(['@s.whatsapp.net', '@g.us', '@lid'], '', $jid);
    // Nome: pushName do contato em conversa privada recebida (nunca o nosso, nem em grupo)
    $name = (!$fromMe && !$isGroup && $pushName !== '') ? $pushName : $number;

    db()->prepare("
        INSERT INTO chat_contacts (remote_jid, instance_name, contact_name, is_group, last_message_timestamp, last_message_text, last_message_type)
        VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            contact_name = CASE
                WHEN VALUES(contact_name) != '' AND VALUES(contact_name) != REPLACE(REPLACE(REPLACE(remote_jid, '@s.whatsapp.net', ''), '@g.us', ''), '@lid', '')
                THEN VALUES(contact_name)
                ELSE COALESCE(contact_name, VALUES(contact_name))
            END,
            instance_name = COALESCE(VALUES(instance_name), instance_name),
            last_message_timestamp = GREATEST(COALESCE(last_message_timestamp, 0), VALUES(last_message_timestamp)),
            last_message_text = IF(VALUES(last_message_timestamp) >= COALESCE(last_message_timestamp, 0), VALUES(last_message_text), last_message_text),
            last_message_type = IF(VALUES(last_message_timestamp) >= COALESCE(last_message_timestamp, 0), VALUES(last_message_type), last_message_type),
            updated_at = CURRENT_TIMESTAMP
    ")->execute([$jid, $instance !== '' ? $instance : null, $name, $isGroup ? 1 : 0, $ts, $parsed['text'], $parsed['type']]);

    // Resposta do contato reabre a conversa concluída
    if (!$fromMe) {
        db()->prepare("UPDATE chat_contacts SET status = 'aguardando', updated_at = CURRENT_TIMESTAMP WHERE remote_jid = ? AND status = 'resolvido'")
            ->execute([$jid]);
    }
}

/** Disparo de captação pelo token #CAP...; grava o id da mensagem no disparo. */
function wa_wh_dispatch_by_token(string $text, string $targetId): ?array
{
    if (!preg_match('/#CAP\d+-[A-F0-9]+/', $text, $tm)) {
        return null;
    }
    $stT = db()->prepare("SELECT dl.id, dl.demand_id, d.status AS demand_status
                          FROM demand_dispatch_logs dl
                          LEFT JOIN demands d ON d.id = dl.demand_id
                          WHERE dl.capture_token = ? ORDER BY dl.id DESC LIMIT 1");
    $stT->execute([$tm[0]]);
    $dispatch = $stT->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($dispatch) {
        db()->prepare("UPDATE demand_dispatch_logs SET external_message_id = ?
                       WHERE id = ? AND (external_message_id IS NULL OR external_message_id = '')")
            ->execute([$targetId, (int)$dispatch['id']]);
    }
    return $dispatch;
}

/**
 * Disparo de captação da mensagem reagida (id = key.id da mensagem), nesta ordem:
 *  1. id gravado no disparo (demand_dispatch_logs.external_message_id);
 *  2. texto da mensagem no chat do sistema, pelo token #CAP;
 *  3. GRUPO: texto da mensagem direto no WhatsApp (API do WhatsApp, últimas mensagens
 *     do grupo), pelo token #CAP. Cobre o disparo que ficou sem o id da mensagem
 *     (timeout da API do WhatsApp) e cuja cópia no chat também ficou sem o id: antes a
 *     reação era gravada como "msg não é captação" e o interesse se perdia.
 */
function wa_wh_find_dispatch_for_message(string $targetId, string $chatJid, string $instanceName): ?array
{
    $st = db()->prepare("SELECT dl.id, dl.demand_id, d.status AS demand_status
                         FROM demand_dispatch_logs dl
                         LEFT JOIN demands d ON d.id = dl.demand_id
                         WHERE dl.external_message_id = ? LIMIT 1");
    $st->execute([$targetId]);
    $dispatch = $st->fetch(PDO::FETCH_ASSOC);
    if ($dispatch) {
        return $dispatch;
    }

    // Captação enviada direto ao profissional (API oficial): resposta "Tenho interesse" ou reação
    if (function_exists('demand_dispatch_direct_find')) {
        $dispatch = demand_dispatch_direct_find($targetId);
        if ($dispatch) {
            return $dispatch;
        }
    }

    $stM = db()->prepare('SELECT message_text FROM chat_messages WHERE external_message_id = ? LIMIT 1');
    $stM->execute([$targetId]);
    $dispatch = wa_wh_dispatch_by_token((string)($stM->fetchColumn() ?: ''), $targetId);
    if ($dispatch) {
        return $dispatch;
    }

    if (strpos($chatJid, '@g.us') === false || $instanceName === '') {
        return null;
    }
    // Só grupos que o sistema usa em captação (evita consultar a API do WhatsApp à toa).
    $stG = db()->prepare("SELECT 1 FROM whatsapp_groups WHERE evolution_group_jid = ? LIMIT 1");
    $stG->execute([$chatJid]);
    if (!$stG->fetchColumn()) {
        return null;
    }
    try {
        $api = new WhatsAppApi(
            (string)wa_api_base_url(),
            (string)wa_api_key(),
            $instanceName
        );
        $res = $api->findRecentMessages($chatJid, 60, 6);
    } catch (Throwable $e) {
        error_log('[WEBHOOK] reação: falha ao buscar a mensagem na API do WhatsApp: ' . $e->getMessage());
        wa_event_log('error', 'captacao', 'busca_mensagem_reagida_falhou', [
            'instance' => $instanceName, 'jid' => $chatJid, 'message_id' => $targetId,
            'summary' => 'Reação em grupo de captação: não deu para buscar a mensagem reagida no serviço (o interesse pode ter se perdido)',
            'error' => $e,
        ]);
        return null;
    }
    $j = is_array($res['json'] ?? null) ? $res['json'] : [];
    $records = $j['messages']['records'] ?? ($j['records'] ?? (isset($j[0]) ? $j : []));
    foreach (is_array($records) ? $records : [] as $rec) {
        if (!is_array($rec) || (string)($rec['key']['id'] ?? '') !== $targetId) {
            continue;
        }
        $msg = is_array($rec['message'] ?? null) ? $rec['message'] : [];
        foreach (['ephemeralMessage', 'deviceSentMessage', 'viewOnceMessage'] as $w) {
            if (isset($msg[$w]['message']) && is_array($msg[$w]['message'])) {
                $msg = $msg[$w]['message'];
            }
        }
        $text = (string)($msg['conversation'] ?? ($msg['extendedTextMessage']['text'] ?? ''));
        $dispatch = wa_wh_dispatch_by_token($text, $targetId);
        if ($dispatch) {
            // A cópia da mensagem no chat do sistema também passa a ter o id.
            if (preg_match('/#CAP\d+-[A-F0-9]+/', $text, $tm) && chat_msg_find_by_external_id($targetId) === 0) {
                try {
                    db()->prepare("UPDATE chat_messages SET external_message_id = ?
                                   WHERE remote_jid = ? AND from_me = 1 AND external_message_id IS NULL AND message_text LIKE ?
                                   ORDER BY id DESC LIMIT 1")
                        ->execute([$targetId, $chatJid, '%' . $tm[0] . '%']);
                } catch (Throwable $e) { /* só a cópia do chat; o interesse segue */ }
            }
        }
        return $dispatch;
    }
    return null;
}

/** Reação: grava em chat_reactions e, se for numa captação, registra o interesse. */
function wa_wh_handle_reaction(string $rawJid, array $reaction, bool $fromMe, string $participant, string $participantPn, string $pushName, int $ts, array $key): void
{
    $targetId = (string)($reaction['key']['id'] ?? '');
    $emoji = (string)($reaction['text'] ?? '');
    $traceEvent = 'messages.upsert';
    $traceInfo = 'emoji=' . ($emoji !== '' ? $emoji : '(removida)') . ' msg=' . $targetId;
    if ($targetId === '') {
        chat_webhook_trace($traceEvent, $key, 'reação ignorada: sem id da mensagem reagida');
        return;
    }
    // Quem reagiu: número real; se só vier o LID, tenta o mapa LID -> número
    $reactor = $fromMe ? 'me' : ($participantPn ?: ($participant ?: $rawJid));
    if (!$fromMe && substr($reactor, -4) === '@lid') {
        $known = chat_lid_lookup($reactor);
        if ($known !== '') {
            $reactor = $known;
        }
    }
    // Conversa da mensagem reagida. Reação em grupo pode chegar com remoteJid do
    // próprio contato; o grupo vem na chave da mensagem reagida.
    $reactedJid = (string)($reaction['key']['remoteJid'] ?? '');
    $chatJid = chat_store_normalize_jid(strpos($reactedJid, '@g.us') !== false ? $reactedJid : $rawJid);

    // Eventos podem chegar de novo e fora de hora (botão "Sincronizar" reenvia o que
    // ficou na API do WhatsApp): uma reação/remoção ANTIGA nunca desfaz uma mais nova.
    if ($emoji === '') {
        db()->prepare('DELETE FROM chat_reactions WHERE message_id = ? AND reactor_jid = ?
                       AND (reaction_timestamp IS NULL OR reaction_timestamp <= ?)')->execute([$targetId, $reactor, $ts]);
        chat_webhook_trace($traceEvent, $key, 'reação removida', $reactor, $traceInfo);
        return;
    }
    db()->prepare("INSERT INTO chat_reactions (remote_jid, message_id, reactor_jid, emoji, reaction_timestamp)
                   VALUES (?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE
                       emoji = IF(VALUES(reaction_timestamp) >= COALESCE(reaction_timestamp, 0), VALUES(emoji), emoji),
                       reaction_timestamp = GREATEST(COALESCE(reaction_timestamp, 0), VALUES(reaction_timestamp))")
        ->execute([$chatJid, $targetId, $reactor, $emoji, $ts]);

    // Reação de profissional numa mensagem de CAPTAÇÃO = interesse. Não depende
    // do remoteJid ser o grupo: a busca é pelo id da mensagem reagida.
    if ($fromMe) {
        chat_webhook_trace($traceEvent, $key, 'reação gravada', $reactor, $traceInfo);
        return;
    }
    try {
        $dispatch = wa_wh_find_dispatch_for_message($targetId, $chatJid, (string)($GLOBALS['_webhookInstanceName'] ?? ''));

        if (!$dispatch) {
            chat_webhook_trace($traceEvent, $key, 'reação gravada (msg não é captação)', $reactor, $traceInfo);
            return;
        }
        if (in_array((string)$dispatch['demand_status'], ['admitido', 'concluido', 'cancelado'], true)) {
            chat_webhook_trace($traceEvent, $key, 'reação ignorada: captação #' . (int)$dispatch['demand_id'] . ' encerrada', $reactor, $traceInfo);
            return;
        }
        // Captação enviada pela extensão do WhatsApp: o interesse vem da extensão (número
        // real, remoção, recuperação). A GOWA do mesmo número só guarda a reação no chat.
        if (function_exists('wa_ext_log_is_extension') && wa_ext_log_is_extension((int)$dispatch['id'])) {
            chat_webhook_trace($traceEvent, $key, 'reação gravada; captação #' . (int)$dispatch['demand_id'] . ' é da extensão (o interesse vem dela)', $reactor, $traceInfo);
            return;
        }
        // Telefone real de quem reagiu (participantPn/participantAlt ou mapa LID).
        // Sem número real, guarda o LID (phone_jid @lid) e não tenta achar o usuário.
        $isLid = substr($reactor, -4) === '@lid';
        $phone = (string)preg_replace('/[^0-9]/', '', (string)preg_replace('/[:@].+$/', '', $reactor));
        $phoneJid = $phone !== '' ? $phone . ($isLid ? '@lid' : '@s.whatsapp.net') : '';
        $userId = null;
        if ($phone !== '' && !$isLid) {
            $stU = db()->prepare("SELECT id FROM users
                                  WHERE REPLACE(REPLACE(REPLACE(REPLACE(phone, '-', ''), ' ', ''), '(', ''), ')', '') LIKE ? LIMIT 1");
            $stU->execute(['%' . substr($phone, -8) . '%']);
            $userId = ($u = $stU->fetchColumn()) ? (int)$u : null;
        }
        // Hora da reação = hora original (reação reenviada pelo "Sincronizar" chega horas
        // depois). Calculada no relógio do banco, igual às demais.
        $reactAge = max(0, min(30 * 86400, time() - $ts));
        $ins = db()->prepare("INSERT IGNORE INTO demand_interested_professionals
                       (demand_id, dispatch_log_id, phone, phone_jid, push_name, user_id, emoji, reacted_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? SECOND))");
        $ins->execute([(int)$dispatch['demand_id'], (int)$dispatch['id'], $phone, $phoneJid,
                $pushName !== '' ? $pushName : null, $userId, $emoji, $reactAge]);
        $result = $ins->rowCount() > 0
            ? 'interesse registrado: captação #' . (int)$dispatch['demand_id'] . ($isLid ? ' (só LID)' : '') . ($userId ? ' user #' . $userId : '')
            : 'interesse já existia: captação #' . (int)$dispatch['demand_id'];
        chat_webhook_trace($traceEvent, $key, $result, $reactor, $traceInfo);
    } catch (Throwable $e) {
        error_log('[WEBHOOK] erro ao registrar interesse por reação: ' . $e->getMessage());
        chat_webhook_trace($traceEvent, $key, 'reação: erro ' . $e->getMessage(), $reactor, $traceInfo);
    }
}

/** Mensagens apagadas (messages.delete). */
function wa_wh_handle_delete($data): void
{
    if (!is_array($data)) {
        return;
    }
    $ids = [];
    foreach ([$data['key']['id'] ?? null, $data['id'] ?? null, $data['messageId'] ?? null, $data['message']['key']['id'] ?? null, $data['message']['id'] ?? null] as $id) {
        if (is_string($id) && $id !== '') $ids[] = $id;
    }
    $list = isset($data[0]) ? $data : (array)($data['messages'] ?? []);
    foreach ($list as $it) {
        if (is_string($it) && $it !== '') $ids[] = $it;
        elseif (is_array($it)) {
            $id = $it['key']['id'] ?? ($it['id'] ?? null);
            if (is_string($id) && $id !== '') $ids[] = $id;
        }
    }
    $ids = array_values(array_unique($ids));
    if ($ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $del = db()->prepare("DELETE FROM chat_messages WHERE external_message_id IN ($ph)");
        $del->execute($ids);
        wa_event_log('info', 'processamento', 'mensagem_apagada', [
            'message_id' => $ids[0], 'jid' => $data['key']['remoteJid'] ?? ($data['remoteJid'] ?? null), 'status' => 'messages.delete',
            'summary' => count($ids) . ' mensagem(ns) apagada(s) no WhatsApp: ' . $del->rowCount() . ' removida(s) do chat do sistema',
            'details' => ['ids' => array_slice($ids, 0, 20)],
        ]);
    }
}

/** Nome e foto de contatos (contacts.upsert / contacts.update). */
function wa_wh_handle_contacts($data): void
{
    $list = is_array($data) && isset($data[0]) ? $data : [$data];
    foreach ($list as $c) {
        if (!is_array($c)) continue;
        $jid = (string)($c['id'] ?? ($c['remoteJid'] ?? ''));
        if ($jid === '' || substr($jid, -4) === '@lid') continue;
        $name = trim((string)($c['name'] ?? ($c['pushName'] ?? '')));
        $pic = $c['profilePictureUrl'] ?? ($c['profilePicUrl'] ?? null);
        try {
            db()->prepare("INSERT INTO chat_contacts (remote_jid, contact_name, profile_picture_url, is_group)
                           VALUES (?, ?, ?, ?)
                           ON DUPLICATE KEY UPDATE
                               contact_name = COALESCE(NULLIF(VALUES(contact_name), ''), contact_name),
                               profile_picture_url = COALESCE(VALUES(profile_picture_url), profile_picture_url),
                               updated_at = CURRENT_TIMESTAMP")
                ->execute([chat_store_normalize_jid($jid), $name, $pic, strpos($jid, '@g.us') !== false ? 1 : 0]);
        } catch (Throwable $e) {
            error_log('[WEBHOOK] erro ao atualizar contato: ' . $e->getMessage());
        }
    }
}
