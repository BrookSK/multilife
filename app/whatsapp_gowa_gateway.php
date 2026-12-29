<?php

declare(strict_types=1);

/**
 * Tradutor de rotas para o GOWA v9.
 *
 * O resto do sistema fala com o WhatsApp pelas rotas da Evolution v2
 * (POST /message/sendText/{instância}, GET /group/participants/{instância}...).
 * No modo GOWA, WhatsAppApi::request() e http_json_request() entregam essas
 * chamadas para wa_gowa_gateway(), que faz o equivalente na API REST do GOWA
 * (Basic Auth + X-Device-Id) e devolve a resposta no MESMO formato. Assim
 * captação, chat, grupos, avisos automáticos e cron funcionam sem mudar cada tela.
 *
 * Diferenças tratadas aqui:
 *  - cada instância do sistema é um device do GOWA (mesmo nome, ou o vinculado);
 *  - QR Code vem como link para um PNG: o sistema baixa e devolve em base64;
 *  - o GOWA não avisa pelo webhook o que a própria API enviou: o sistema gera o
 *    "send.message" (cópia no chat, confirmação da captação) como o Baileys faz;
 *  - grupos: mesmo freio do serviço Baileys (1 consulta por grupo a cada 30 s,
 *    não re-adiciona quem já é membro, pausa de 10 min no "rate-overlimit").
 */

/** @return array{status:int, headers_raw:string, body_raw:string, json:mixed} */
function wa_gw_resp(int $status, $json): array
{
    $body = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    return ['status' => $status, 'headers_raw' => '', 'body_raw' => (string)$body, 'json' => json_decode((string)$body, true)];
}

function wa_gw_error(int $status, string $message, array $extra = []): array
{
    $reason = [400 => 'Bad Request', 401 => 'Unauthorized', 404 => 'Not Found', 429 => 'Too Many Requests', 500 => 'Internal Server Error', 502 => 'Bad Gateway'][$status] ?? 'Error';
    return wa_gw_resp($status, ['status' => $status, 'error' => $reason, 'response' => ['message' => $message]] + $extra);
}

/** Erro do GOWA repassado no formato Evolution (status do GOWA, texto em português). */
function wa_gw_gowa_error(array $res, string $prefix = ''): array
{
    $status = (int)($res['status'] ?? 0);
    if ($status < 400) {
        $status = $status === 0 ? 502 : 400;
    }
    return wa_gw_error($status, ($prefix !== '' ? $prefix . ': ' : '') . wa_gowa_error_text($res), [
        'gowa_error' => ['code' => wa_gowa_error_code($res), 'message' => is_array($res['json'] ?? null) ? (string)($res['json']['message'] ?? '') : (string)($res['error'] ?? '')],
    ]);
}

/** Ponto de entrada: mesma assinatura de WhatsAppApi::request(). */
function wa_gowa_gateway(string $method, string $path, array $query = [], $body = null, int $timeoutSeconds = 30): array
{
    wa_gowa_ensure_schema();
    $method = strtoupper($method);
    $qPos = strpos($path, '?');
    if ($qPos !== false) {
        parse_str(substr($path, $qPos + 1), $fromPath);
        $query = array_merge(is_array($fromPath) ? $fromPath : [], $query);
        $path = substr($path, 0, $qPos);
    }
    if (is_string($body)) {
        $decoded = json_decode($body, true);
        $body = is_array($decoded) ? $decoded : [];
    } elseif (is_object($body)) {
        $body = json_decode((string)json_encode($body), true) ?: [];
    } elseif (!is_array($body)) {
        $body = [];
    }
    $seg = array_values(array_filter(explode('/', trim($path, '/')), static fn($s) => $s !== ''));
    $group = $seg[0] ?? '';
    $action = $seg[1] ?? '';
    $instName = isset($seg[2]) ? rawurldecode($seg[2]) : '';
    $extra = $seg[3] ?? '';

    if ($group === '' || $group === 'health') {
        $h = wa_gowa_health(6);
        return wa_gw_resp(200, ['status' => 200, 'message' => 'GOWA v9 (go-whatsapp-web-multidevice)', 'clientName' => 'gowa',
            'ready' => $h['ok'], 'phase' => $h['ok'] ? 'pronto' : $h['error'], 'error' => $h['ok'] ? null : $h['error'],
            'instances' => (int)($h['data']['devices'] ?? 0)]);
    }
    if (!wa_gowa_configured()) {
        return wa_gw_error(400, 'GOWA não configurado: preencha endereço, usuário e senha em Configurações → WhatsApp → GOWA.');
    }
    // Situação de todos os números (mesmo formato do /status do serviço Baileys: tela de Eventos)
    if ($group === 'status' && $action === '') {
        return wa_gw_status_all();
    }

    try {
        if ($group === 'instance' && $action === 'fetchInstances') {
            return wa_gw_fetch_instances((string)($query['instanceName'] ?? ''));
        }
        if ($group === 'instance' && $action === 'create') {
            $name = trim((string)($body['instanceName'] ?? ''));
            if ($name === '') {
                return wa_gw_error(400, 'Informe o nome da instância.');
            }
            $r = wa_gowa_device_ensure($name);
            return $r['ok']
                ? wa_gw_resp(201, ['instance' => ['instanceName' => $name, 'instanceId' => $r['device_id'], 'status' => 'close', 'integration' => 'GOWA'], 'hash' => ['apikey' => 'gowa'], 'created' => $r['created']])
                : wa_gw_error(400, 'Não foi possível criar o aparelho no GOWA: ' . $r['error']);
        }
        if ($instName === '') {
            return wa_gw_error(400, 'Instância não informada na rota ' . $method . ' /' . $group . '/' . $action . '.');
        }
        $row = wa_gowa_instance_row($instName);
        $deviceId = wa_gowa_device_id($instName, $row);
        $ctx = ['instance' => $instName, 'device' => $deviceId, 'row' => $row];

        switch ($group . '/' . $action) {
            // ----- instância -----
            case 'instance/connect':
                return wa_gw_connect($ctx, (string)($query['number'] ?? ''));
            case 'instance/connectionState':
                return wa_gw_connection_state($ctx);
            case 'instance/restart':
                $res = wa_gowa_http('POST', '/devices/' . rawurlencode($deviceId) . '/reconnect', [], null, $deviceId, 30);
                return wa_gowa_ok($res) ? wa_gw_resp(200, ['instance' => ['instanceName' => $instName, 'state' => 'connecting'], 'message' => 'Reconexão pedida ao GOWA'])
                    : wa_gw_gowa_error($res, 'Reconexão recusada');
            case 'instance/logout':
                $res = wa_gowa_http('POST', '/devices/' . rawurlencode($deviceId) . '/logout', [], null, $deviceId, 30);
                if (wa_gowa_ok($res)) {
                    wa_event_log('warn', 'conexao', 'logout_pedido_pelo_sistema', ['instance' => $instName,
                        'summary' => 'O sistema desconectou este número no GOWA (logout) · ' . (function_exists('wa_event_log_caller') ? wa_event_log_caller() : '')]);
                    return wa_gw_resp(200, ['status' => 'SUCCESS', 'error' => false, 'response' => ['message' => 'Instance logged out']]);
                }
                return wa_gw_gowa_error($res, 'Logout recusado');
            case 'instance/delete':
                $res = wa_gowa_http('DELETE', '/devices/' . rawurlencode($deviceId), [], null, null, 30);
                return wa_gowa_ok($res) || (int)$res['status'] === 404
                    ? wa_gw_resp(200, ['status' => 'SUCCESS', 'error' => false, 'response' => ['message' => 'Instance deleted']])
                    : wa_gw_gowa_error($res, 'Exclusão recusada');

            // ----- webhook / opções -----
            case 'webhook/set':
                $w = wa_gowa_webhook_ensure($instName, true);
                return $w['ok'] ? wa_gw_resp(201, ['webhook' => ['enabled' => true, 'url' => wa_gowa_webhook_url($instName), 'events' => WA_GOWA_WEBHOOK_EVENTS]])
                    : wa_gw_error(400, 'Webhook não gravado no GOWA: ' . $w['error']);
            case 'webhook/find':
                $res = wa_gowa_http('GET', '/devices/' . rawurlencode($deviceId) . '/webhook', [], null, null, 10);
                if (!wa_gowa_ok($res)) {
                    return wa_gw_gowa_error($res);
                }
                $r = (array)wa_gowa_results($res);
                return wa_gw_resp(200, ['enabled' => (string)($r['webhook_url'] ?? '') !== '', 'url' => (string)($r['webhook_url'] ?? ''),
                    'events' => array_values(array_filter(array_map('trim', explode(',', (string)($r['webhook_events'] ?? ''))))), 'webhookBase64' => false]);
            case 'settings/set':
            case 'settings/find':
                return wa_gw_resp(200, ['settings' => ['rejectCall' => false, 'groupsIgnore' => false, 'alwaysOnline' => false, 'readMessages' => false, 'syncFullHistory' => false],
                    'note' => 'No GOWA estas opções ficam na configuração do próprio servidor.']);

            // ----- mensagens -----
            case 'message/sendText':
                return wa_gw_send_text($ctx, $body);
            case 'message/sendMedia':
                return wa_gw_send_media($ctx, $body);
            case 'message/sendWhatsAppAudio':
                return wa_gw_send_media($ctx, ['number' => $body['number'] ?? '', 'mediatype' => 'audio', 'media' => $body['audio'] ?? '', 'ptt' => true, 'quoted' => $body['quoted'] ?? null,
                    'forwarded' => !empty($body['forwarded'])]);
            case 'message/sendSticker':
                return wa_gw_send_media($ctx, ['number' => $body['number'] ?? '', 'mediatype' => 'sticker', 'media' => $body['sticker'] ?? '', 'forwarded' => !empty($body['forwarded'])]);
            case 'message/sendReaction':
                return wa_gw_send_reaction($ctx, $body);
            case 'message/sendLocation':
                return wa_gw_send_location($ctx, $body);
            case 'message/sendContact':
                return wa_gw_send_contact($ctx, $body);
            case 'message/sendPoll':
                return wa_gw_send_poll($ctx, $body);
            case 'message/sendButtons':
            case 'message/sendList':
                return wa_gw_send_as_text($ctx, $body, $action);
            case 'message/sendTemplate':
                return wa_gw_error(400, 'Modelos (templates) só existem na API oficial da Meta. No GOWA a mensagem sai como texto comum.');
            case 'message/sendStatus':
                return wa_gw_error(400, wa_provider_cannot_reason('status'));

            // ----- conversas -----
            case 'chat/findChats':
                return wa_gw_find_chats($ctx);
            case 'chat/findMessages':
                return wa_gw_find_messages($ctx, $body);
            case 'chat/getBase64FromMediaMessage':
                return wa_gw_get_media($ctx, $body);
            case 'chat/markMessageAsRead':
                return wa_gw_mark_read($ctx, $body);
            case 'chat/whatsappNumbers':
                return wa_gw_check_numbers($ctx, (array)($body['numbers'] ?? []));
            case 'chat/fetchProfilePictureUrl':
                return wa_gw_profile_picture($ctx, (string)($body['number'] ?? ($query['number'] ?? '')));
            case 'chat/fetchProfile':
                return wa_gw_fetch_profile($ctx, (string)($body['number'] ?? ($query['number'] ?? '')));
            case 'chat/findContacts':
                return wa_gw_find_contacts($ctx, $body);
            case 'chat/archiveChat':
                $jid = wa_gowa_phone((string)($body['lastMessage']['key']['remoteJid'] ?? ($body['chat'] ?? '')));
                if ($jid === '') {
                    return wa_gw_error(400, 'Conversa não informada.');
                }
                $res = wa_gowa_http('POST', '/chat/' . rawurlencode($jid) . '/archive', [], ['archived' => (bool)($body['archive'] ?? true)], $deviceId, 15);
                return wa_gowa_ok($res) ? wa_gw_resp(201, ['chatId' => $jid, 'archived' => (bool)($body['archive'] ?? true)]) : wa_gw_gowa_error($res);
            case 'chat/findStatusMessage':
                return wa_gw_resp(200, []);
            case 'chat/deleteMessageForEveryone':
                $id = (string)($body['id'] ?? ($body['key']['id'] ?? ''));
                $jid = wa_gowa_phone((string)($body['remoteJid'] ?? ($body['key']['remoteJid'] ?? '')));
                if ($id === '' || $jid === '') {
                    return wa_gw_error(400, 'Mensagem não informada.');
                }
                // Mesmo número usado no envio (com ou sem o 9); em grupo grande o WhatsApp demora
                $jid = wa_gowa_resolve_jid($deviceId, $jid)['jid'];
                $res = wa_gowa_http('POST', '/message/' . rawurlencode($id) . '/revoke', [], ['phone' => $jid], $deviceId, str_ends_with($jid, '@g.us') ? 90 : 30);
                return wa_gowa_ok($res) ? wa_gw_resp(201, ['key' => ['id' => $id, 'remoteJid' => $jid, 'fromMe' => true], 'status' => 'REVOKED']) : wa_gw_gowa_error($res, 'Não foi possível apagar');
            case 'chat/deleteMessageForMe':
                $id = (string)($body['id'] ?? '');
                $jid = wa_gowa_phone((string)($body['remoteJid'] ?? ''));
                if ($id === '' || $jid === '') {
                    return wa_gw_error(400, 'Mensagem não informada.');
                }
                $jid = wa_gowa_resolve_jid($deviceId, $jid)['jid'];
                $res = wa_gowa_http('POST', '/message/' . rawurlencode($id) . '/delete', [], ['phone' => $jid], $deviceId, 20);
                return wa_gowa_ok($res) ? wa_gw_resp(200, ['key' => ['id' => $id, 'remoteJid' => $jid], 'status' => 'DELETED']) : wa_gw_gowa_error($res, 'Não foi possível apagar no celular');
            case 'chat/updateMessage':
                $key = is_array($body['key'] ?? null) ? $body['key'] : [];
                $id = (string)($key['id'] ?? '');
                $jid = wa_gowa_phone((string)($key['remoteJid'] ?? ($body['number'] ?? '')));
                $text = (string)($body['text'] ?? '');
                if ($id === '' || $jid === '' || trim($text) === '') {
                    return wa_gw_error(400, 'Mensagem ou texto não informado.');
                }
                $res = wa_gowa_http('POST', '/message/' . rawurlencode($id) . '/update', [], ['phone' => $jid, 'message' => $text], $deviceId, 20);
                return wa_gowa_ok($res) ? wa_gw_resp(201, ['key' => ['id' => $id, 'remoteJid' => $jid, 'fromMe' => true], 'message' => ['conversation' => $text], 'status' => 'EDITED'])
                    : wa_gw_gowa_error($res, 'Não foi possível editar');

            // ----- grupos -----
            case 'group/create':
                return wa_gw_group_create($ctx, $body);
            case 'group/fetchAllGroups':
                return wa_gw_group_list($ctx, in_array(strtolower((string)($query['getParticipants'] ?? 'false')), ['1', 'true'], true));
            case 'group/findGroupInfos':
                return wa_gw_group_info($ctx, (string)($query['groupJid'] ?? ($body['groupJid'] ?? '')), false);
            case 'group/participants':
                return wa_gw_group_info($ctx, (string)($query['groupJid'] ?? ($body['groupJid'] ?? '')), true);
            case 'group/updateParticipant':
                $act = strtolower((string)($body['action'] ?? ($extra !== '' ? $extra : ($query['action'] ?? ''))));
                return wa_gw_group_participants($ctx, (string)($body['groupJid'] ?? ($query['groupJid'] ?? '')), $act, (array)($body['participants'] ?? []));
            case 'group/updateSetting':
                return wa_gw_group_setting($ctx, (string)($body['groupJid'] ?? ($query['groupJid'] ?? '')), strtolower((string)($body['action'] ?? '')));
            case 'group/updateGroupSubject':
                return wa_gw_group_simple($ctx, '/group/name', (string)($query['groupJid'] ?? ($body['groupJid'] ?? '')), ['name' => (string)($body['subject'] ?? '')]);
            case 'group/updateGroupDescription':
                return wa_gw_group_simple($ctx, '/group/topic', (string)($query['groupJid'] ?? ($body['groupJid'] ?? '')), ['topic' => (string)($body['description'] ?? '')]);
            case 'group/updateGroupPicture':
                return wa_gw_group_picture($ctx, (string)($query['groupJid'] ?? ($body['groupJid'] ?? '')), (string)($body['image'] ?? ''));
            case 'group/inviteCode':
                return wa_gw_group_invite($ctx, (string)($query['groupJid'] ?? ($body['groupJid'] ?? '')), false);
            case 'group/revokeInviteCode':
                return wa_gw_group_invite($ctx, (string)($query['groupJid'] ?? ($body['groupJid'] ?? '')), true);
            case 'group/sendInvite':
                return wa_gw_group_send_invites($ctx, (string)($body['groupJid'] ?? ''), (array)($body['numbers'] ?? []), (string)($body['description'] ?? ''));
            case 'group/inviteInfo':
                $code = (string)($query['inviteCode'] ?? ($body['inviteCode'] ?? ''));
                $res = wa_gowa_http('GET', '/group/info-from-link', ['link' => 'https://chat.whatsapp.com/' . $code], null, $deviceId, 15);
                if (!wa_gowa_ok($res)) {
                    return wa_gw_gowa_error($res);
                }
                $r = (array)wa_gowa_results($res);
                return wa_gw_resp(200, ['id' => (string)($r['group_id'] ?? ''), 'subject' => (string)($r['name'] ?? ''), 'desc' => (string)($r['topic'] ?? ($r['description'] ?? '')),
                    'size' => (int)($r['participant_count'] ?? 0), 'announce' => !empty($r['is_announce']), 'restrict' => !empty($r['is_locked'])]);
            case 'group/acceptInviteCode':
                $code = (string)($query['inviteCode'] ?? ($body['inviteCode'] ?? ''));
                $res = wa_gowa_http('POST', '/group/join-with-link', [], ['link' => 'https://chat.whatsapp.com/' . $code], $deviceId, 30);
                return wa_gowa_ok($res) ? wa_gw_resp(200, ['accepted' => true, 'groupJid' => (string)(wa_gowa_results($res)['group_id'] ?? '')]) : wa_gw_gowa_error($res);
            case 'group/leaveGroup':
                $gid = wa_gowa_phone((string)($query['groupJid'] ?? ($body['groupJid'] ?? '')));
                $res = wa_gowa_http('POST', '/group/leave', [], ['group_id' => $gid], $deviceId, 20);
                wa_gowa_group_cache_forget($instName, $gid);
                return wa_gowa_ok($res) ? wa_gw_resp(200, ['groupJid' => $gid, 'leave' => true]) : wa_gw_gowa_error($res);
            case 'group/toggleEphemeral':
                $gid = wa_gowa_phone((string)($query['groupJid'] ?? ($body['groupJid'] ?? '')));
                $exp = (int)($body['expiration'] ?? 0);
                $res = wa_gowa_http('POST', '/chat/' . rawurlencode($gid) . '/disappearing', [], ['timer_seconds' => $exp, 'duration' => $exp], $deviceId, 15);
                return wa_gowa_ok($res) ? wa_gw_resp(200, ['success' => true]) : wa_gw_gowa_error($res);
            case 'group/delete':
                return wa_gw_error(400, 'O WhatsApp não exclui grupos: use "Sair do grupo" ou remova os participantes.');
        }
        return wa_gw_error(404, 'Rota não disponível no GOWA: ' . $method . ' /' . implode('/', array_slice($seg, 0, 2)));
    } catch (Throwable $e) {
        error_log('[WA_GOWA_GATEWAY] ' . $path . ': ' . $e->getMessage());
        return wa_gw_error(500, 'Erro interno na integração com o GOWA: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------------------
// Instâncias
// ---------------------------------------------------------------------------

function wa_gw_fetch_instances(string $only): array
{
    $devices = wa_gowa_devices(true);
    if ($devices === null) {
        $res = wa_gowa_http('GET', '/devices', [], null, null, 12);
        return wa_gw_gowa_error($res, 'Não foi possível listar os aparelhos do GOWA');
    }
    // device -> instância do sistema
    $byDevice = [];
    try {
        foreach (db()->query("SELECT instance_name, gowa_device_id FROM whatsapp_instances WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $did = wa_gowa_device_id((string)$r['instance_name'], $r);
            $byDevice[$did] = (string)$r['instance_name'];
        }
    } catch (Throwable $e) {}
    $out = [];
    foreach ($devices as $did => $d) {
        $name = $byDevice[$did] ?? (string)$did;
        if ($only !== '' && $name !== $only) {
            continue;
        }
        $state = strtolower((string)($d['state'] ?? ''));
        $jid = (string)($d['jid'] ?? '');
        if ($jid === '' && !empty($d['phone_number'])) {
            $jid = preg_replace('/\D+/', '', (string)$d['phone_number']) . '@s.whatsapp.net';
        }
        $out[] = [
            'id' => (string)$did,
            'name' => $name,
            'instanceName' => $name,
            'connectionStatus' => $state === 'logged_in' ? 'open' : ($state === 'connecting' ? 'connecting' : 'close'),
            'ownerJid' => $jid !== '' ? $jid : null,
            'owner' => $jid !== '' ? $jid : null,
            'number' => (string)preg_replace('/\D+/', '', (string)preg_replace('/[:@].*$/', '', $jid)),
            'profileName' => (string)($d['display_name'] ?? ''),
            'integration' => 'GOWA',
            'gowaDeviceId' => (string)$did,
            'inSystem' => isset($byDevice[$did]),
            'Webhook' => ['url' => isset($byDevice[$did]) ? wa_gowa_webhook_url($name) : '', 'enabled' => isset($byDevice[$did])],
        ];
    }
    return wa_gw_resp(200, $out);
}

/** Situação de cada número no GOWA, no formato do /status do serviço Baileys. */
function wa_gw_status_all(): array
{
    $devices = wa_gowa_devices(true);
    if ($devices === null) {
        $res = wa_gowa_http('GET', '/devices', [], null, null, 10);
        return wa_gw_gowa_error($res, 'Não foi possível ler os aparelhos do GOWA');
    }
    $rows = [];
    try {
        $rows = db()->query("SELECT instance_name, gowa_device_id, gowa_jid FROM whatsapp_instances WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
    $out = [];
    foreach ($rows as $r) {
        $name = (string)$r['instance_name'];
        $did = wa_gowa_device_id($name, $r);
        if (!isset($devices[$did])) {
            continue;
        }
        $d = $devices[$did];
        $dState = strtolower((string)($d['state'] ?? ''));
        $state = $dState === 'logged_in' ? 'open' : ($dState === 'connecting' ? 'connecting' : 'close');
        // Último motivo de queda conhecido (device.logged_out = 401, bloqueio = ban)
        $reason = null;
        if ($state === 'close') {
            try {
                $st = db()->prepare("SELECT reason FROM whatsapp_instance_events WHERE instance_name = ? AND event_type = 'connection' AND state = 'close' ORDER BY id DESC LIMIT 1");
                $st->execute([$name]);
                $reason = $st->fetchColumn() ?: null;
            } catch (Throwable $e) {}
        }
        $out[] = ['name' => $name, 'state' => $state, 'registered' => (string)($d['jid'] ?? ($r['gowa_jid'] ?? '')) !== '',
            'statusReason' => is_numeric($reason) ? (int)$reason : $reason, 'verdict' => '', 'gowaDeviceId' => $did, 'gowaState' => $dState];
    }
    return wa_gw_resp(200, ['instances' => $out, 'clientName' => 'gowa']);
}

function wa_gw_connection_state(array $ctx): array
{
    $s = wa_gowa_device_state($ctx['instance']);
    if (!$s['exists']) {
        return wa_gw_error(404, 'The "' . $ctx['instance'] . '" instance does not exist (aparelho ainda não criado no GOWA)');
    }
    if ($s['error'] !== '') {
        return wa_gw_resp(200, ['instance' => ['instanceName' => $ctx['instance'], 'state' => 'close'], 'state' => 'close', 'error_message' => $s['error']]);
    }
    return wa_gw_resp(200, [
        'instance' => ['instanceName' => $ctx['instance'], 'state' => $s['state'], 'owner' => $s['jid'] !== '' ? $s['jid'] : null, 'profileName' => $s['name']],
        'state' => $s['state'],
        'gowa' => ['deviceId' => $ctx['device']],
    ]);
}

/** QR Code (ou código de pareamento com ?number=). */
function wa_gw_connect(array $ctx, string $number): array
{
    $name = $ctx['instance'];
    if ($number !== '') {
        $pc = wa_gowa_pair_code($name, $number);
        return $pc['ok'] ? wa_gw_resp(200, ['pairingCode' => $pc['code'], 'code' => '', 'count' => 1])
            : wa_gw_error(400, 'Código de pareamento não gerado: ' . $pc['error']);
    }
    $now = wa_gowa_device_state($name, 8);
    if ($now['exists'] && $now['state'] === 'open') {
        return wa_gw_resp(200, ['instance' => ['instanceName' => $name, 'state' => 'open', 'owner' => $now['jid'] ?: null], 'state' => 'open']);
    }
    $qr = wa_gowa_login_qr($name);
    if ($qr['connected']) {
        return wa_gw_resp(200, ['instance' => ['instanceName' => $name, 'state' => 'open'], 'state' => 'open']);
    }
    if (!$qr['ok']) {
        return wa_gw_error(400, 'QR Code não gerado pelo GOWA: ' . $qr['error']);
    }
    wa_event_log('info', 'conexao', 'qr_gerado', ['instance' => $name, 'summary' => 'QR Code gerado no GOWA (vale ' . (int)$qr['duration'] . ' s)']);
    return wa_gw_resp(200, ['base64' => $qr['base64'], 'code' => $qr['qr_link'], 'pairingCode' => null, 'count' => 1, 'qrDuration' => $qr['duration']]);
}

// ---------------------------------------------------------------------------
// Envio
// ---------------------------------------------------------------------------

/** Id da mensagem citada (quoted) no formato Evolution. */
function wa_gw_quoted_id($quoted): string
{
    if (!is_array($quoted)) {
        return '';
    }
    return (string)($quoted['key']['id'] ?? ($quoted['id'] ?? ''));
}

/**
 * Destino da mensagem: grupo/LID como veio; conversa privada conferida no
 * WhatsApp (9º dígito). null + resposta de erro quando o número não tem WhatsApp.
 * @return array{0:string,1:?array} [jid, erro]
 */
function wa_gw_target(array $ctx, string $number): array
{
    $jid = wa_gowa_phone($number);
    if ($jid === '') {
        return ['', wa_gw_error(400, 'Número de destino inválido: ' . $number)];
    }
    if (!str_ends_with($jid, '@s.whatsapp.net')) {
        return [$jid, null];
    }
    $r = wa_gowa_resolve_jid($ctx['device'], $jid);
    if ($r['exists'] === false) {
        $digits = (string)preg_replace('/\D+/', '', explode('@', $jid)[0]);
        wa_event_log('warn', 'enviada', 'numero_sem_whatsapp', ['instance' => $ctx['instance'], 'jid' => $jid,
            'summary' => 'O número ' . $digits . ' não tem WhatsApp: envio recusado']);
        return [$jid, wa_gw_resp(400, ['status' => 400, 'error' => 'Bad Request', 'response' => ['message' => [['exists' => false, 'jid' => $jid, 'number' => $digits]]]])];
    }
    return [$r['jid'], null];
}

/** Menções no formato Evolution -> lista do GOWA. */
function wa_gw_mentions(array $body): array
{
    $out = [];
    if (!empty($body['mentionsEveryOne'])) {
        $out[] = '@everyone';
    }
    foreach ((array)($body['mentioned'] ?? []) as $m) {
        $d = (string)preg_replace('/\D+/', '', (string)preg_replace('/@.*$/', '', (string)$m));
        if ($d !== '') {
            $out[] = $d;
        }
    }
    return array_values(array_unique($out));
}

/**
 * Depois de um envio aceito: monta a mensagem no formato do sistema, devolve
 * como a Evolution devolveria e gera o "send.message" (cópia no chat).
 */
function wa_gw_sent(array $ctx, array $res, string $jid, array $evoMessage, string $quoted = '', string $echoBase64 = ''): array
{
    $r = wa_gowa_results($res);
    $msgId = is_array($r) ? (string)($r['message_id'] ?? ($r['id'] ?? '')) : '';
    if ($quoted !== '') {
        $evoMessage = wa_gw_with_context($evoMessage, $quoted);
    }
    $record = [
        'key' => ['remoteJid' => $jid, 'fromMe' => true, 'id' => $msgId],
        'pushName' => '',
        'status' => 'PENDING',
        'message' => $evoMessage,
        'messageType' => (string)(array_key_first($evoMessage) ?? 'conversation'),
        'messageTimestamp' => time(),
        'instanceId' => $ctx['device'],
        'source' => 'gowa',
    ];
    if ($msgId !== '') {
        $echo = $record;
        if ($echoBase64 !== '') {
            $echo['message']['base64'] = $echoBase64;
        }
        wa_gowa_echo_queue($ctx['instance'], $echo);
        if (function_exists('whatsapp_health_record')) {
            whatsapp_health_record($ctx['instance'], 'send_ok', 'open', null);
        }
    }
    return wa_gw_resp(201, $record);
}

/** Acrescenta a citação (resposta) ao conteúdo no formato do sistema. */
function wa_gw_with_context(array $evoMessage, string $quotedId): array
{
    $quotedText = '';
    try {
        $st = db()->prepare('SELECT message_text FROM chat_messages WHERE external_message_id = ? LIMIT 1');
        $st->execute([$quotedId]);
        $quotedText = (string)($st->fetchColumn() ?: '');
    } catch (Throwable $e) {}
    $ctx = ['stanzaId' => $quotedId, 'quotedMessage' => ['conversation' => $quotedText]];
    if (isset($evoMessage['conversation'])) {
        return ['extendedTextMessage' => ['text' => (string)$evoMessage['conversation'], 'contextInfo' => $ctx]];
    }
    foreach ($evoMessage as $k => $v) {
        if (is_array($v) && str_ends_with((string)$k, 'Message')) {
            $evoMessage[$k]['contextInfo'] = $ctx;
            break;
        }
    }
    return $evoMessage;
}

/** Envio recusado: registra na saúde do número e devolve o erro. */
function wa_gw_send_failed(array $ctx, array $res, string $jid, string $what): array
{
    if (function_exists('whatsapp_health_record')) {
        whatsapp_health_record($ctx['instance'], 'send_error', null, mb_substr(wa_gowa_error_text($res), 0, 250));
    }
    return wa_gw_gowa_error($res, $what . ' recusado pelo GOWA');
}

function wa_gw_send_text(array $ctx, array $body): array
{
    $text = (string)($body['text'] ?? ($body['textMessage']['text'] ?? ''));
    if (trim($text) === '') {
        return wa_gw_error(400, 'Texto vazio.');
    }
    [$jid, $err] = wa_gw_target($ctx, (string)($body['number'] ?? ''));
    if ($err !== null) {
        return $err;
    }
    $payload = ['phone' => $jid, 'message' => $text];
    $quoted = wa_gw_quoted_id($body['quoted'] ?? null);
    if ($quoted !== '') {
        $payload['reply_message_id'] = $quoted;
    }
    $mentions = wa_gw_mentions($body);
    if ($mentions) {
        $payload['mentions'] = $mentions;
    }
    $forwarded = !empty($body['forwarded']);
    if ($forwarded) {
        $payload['is_forwarded'] = true; // chega no WhatsApp com a etiqueta "Encaminhada"
    }
    $res = wa_gowa_http('POST', '/send/message', [], $payload, $ctx['device'], str_ends_with($jid, '@g.us') ? 150 : 45);
    if (!wa_gowa_ok($res)) {
        return wa_gw_send_failed($ctx, $res, $jid, 'Envio');
    }
    $evo = ['conversation' => $text];
    return wa_gw_sent($ctx, $res, $jid, $forwarded ? wa_gw_mark_forwarded($evo) : $evo, $quoted);
}

/** Marca o conteúdo (formato do sistema) como encaminhado: contextInfo.isForwarded. */
function wa_gw_mark_forwarded(array $evoMessage): array
{
    if (isset($evoMessage['conversation'])) {
        return ['extendedTextMessage' => ['text' => (string)$evoMessage['conversation'], 'contextInfo' => ['isForwarded' => true, 'forwardingScore' => 1]]];
    }
    foreach ($evoMessage as $k => $v) {
        if (is_array($v) && str_ends_with((string)$k, 'Message')) {
            $evoMessage[$k]['contextInfo'] = array_merge((array)($v['contextInfo'] ?? []), ['isForwarded' => true, 'forwardingScore' => 1]);
            break;
        }
    }
    return $evoMessage;
}

function wa_gw_send_media(array $ctx, array $body): array
{
    $wanted = strtolower((string)($body['mediatype'] ?? ($body['mediaType'] ?? 'document')));
    $caption = trim((string)($body['caption'] ?? ''));
    $fileName = trim((string)($body['fileName'] ?? ''));
    [$jid, $err] = wa_gw_target($ctx, (string)($body['number'] ?? ''));
    if ($err !== null) {
        return $err;
    }
    $file = wa_cloud_media_resolve((string)($body['media'] ?? ''), (string)($body['mimetype'] ?? ''));
    if (!$file['ok']) {
        return wa_gw_error(400, 'Arquivo não enviado: ' . $file['error']);
    }
    $bin = $file['bin'];
    $mime = $file['mime'];
    $ptt = !empty($body['ptt']);
    // Áudio gravado no navegador (WebM) vira Ogg/Opus, o formato de nota de voz
    if ($wanted === 'audio' || str_starts_with($mime, 'audio/')) {
        if (function_exists('wa_ogg_is_webm') && wa_ogg_is_webm($bin)) {
            $ogg = wa_ogg_from_webm($bin);
            if ($ogg !== null) {
                $bin = $ogg;
                $mime = 'audio/ogg';
                $fileName = (string)preg_replace('/\.webm$/i', '.ogg', $fileName !== '' ? $fileName : 'audio.ogg');
                $ptt = true;
            }
        }
    }
    $kind = in_array($wanted, ['image', 'video', 'audio', 'sticker'], true) ? $wanted : 'document';
    if ($kind === 'image' && !str_starts_with($mime, 'image/')) {
        $kind = 'document';
    }
    if ($fileName === '') {
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'video/mp4' => 'mp4', 'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'application/pdf' => 'pdf', 'image/webp' => 'webp'][$mime] ?? 'bin';
        $fileName = $kind . '.' . $ext;
    }
    $routes = ['image' => ['/send/image', 'image'], 'video' => ['/send/video', 'video'], 'audio' => ['/send/audio', 'audio'],
        'sticker' => ['/send/sticker', 'sticker'], 'document' => ['/send/file', 'file']];
    [$route, $field] = $routes[$kind];
    $form = ['phone' => $jid, $field => ['bin' => $bin, 'mime' => $mime, 'name' => $fileName]];
    if ($caption !== '' && in_array($kind, ['image', 'video', 'document'], true)) {
        $form['caption'] = $caption;
    }
    $quoted = wa_gw_quoted_id($body['quoted'] ?? null);
    if ($quoted !== '') {
        $form['reply_message_id'] = $quoted;
    }
    if ($kind === 'audio') {
        $form['ptt'] = $ptt;
    }
    $forwarded = !empty($body['forwarded']);
    if ($forwarded) {
        $form['is_forwarded'] = true; // etiqueta "Encaminhada" no WhatsApp
    }
    $res = wa_gowa_http('POST', $route, [], null, $ctx['device'], 120, ['multipart' => $form]);
    // Nota de voz precisa do ffmpeg no servidor do GOWA: sem ele, manda como áudio comum
    if (!wa_gowa_ok($res) && $kind === 'audio' && $ptt && stripos((string)$res['body_raw'], 'ffmpeg') !== false) {
        $form['ptt'] = false;
        $res = wa_gowa_http('POST', $route, [], null, $ctx['device'], 120, ['multipart' => $form]);
    }
    if (!wa_gowa_ok($res)) {
        return wa_gw_send_failed($ctx, $res, $jid, 'Arquivo');
    }
    $evoKey = ['image' => 'imageMessage', 'video' => 'videoMessage', 'audio' => 'audioMessage', 'document' => 'documentMessage', 'sticker' => 'stickerMessage'][$kind];
    $evo = [$evoKey => ['mimetype' => $mime, 'fileLength' => strlen($bin)]];
    if ($caption !== '') {
        $evo[$evoKey]['caption'] = $caption;
    }
    if ($kind === 'document') {
        $evo[$evoKey]['fileName'] = $fileName;
    }
    if ($kind === 'audio') {
        $evo[$evoKey]['ptt'] = $ptt;
    }
    if ($forwarded) {
        $evo = wa_gw_mark_forwarded($evo);
    }
    return wa_gw_sent($ctx, $res, $jid, $evo, $quoted, strlen($bin) <= 3 * 1048576 ? base64_encode($bin) : '');
}

function wa_gw_send_reaction(array $ctx, array $body): array
{
    $r = is_array($body['reactionMessage'] ?? null) ? $body['reactionMessage'] : $body;
    $key = is_array($r['key'] ?? null) ? $r['key'] : [];
    $jid = wa_gowa_phone((string)($key['remoteJid'] ?? ($body['number'] ?? '')));
    $msgId = (string)($key['id'] ?? '');
    if ($jid === '' || $msgId === '') {
        return wa_gw_error(400, 'Reação sem a mensagem de destino.');
    }
    $emoji = (string)($r['reaction'] ?? ($r['text'] ?? ''));
    $res = wa_gowa_http('POST', '/message/' . rawurlencode($msgId) . '/reaction', [], ['phone' => $jid, 'emoji' => $emoji], $ctx['device'], 20);
    if (!wa_gowa_ok($res)) {
        return wa_gw_gowa_error($res, 'Reação recusada');
    }
    $rid = (string)(wa_gowa_results($res)['message_id'] ?? '');
    return wa_gw_resp(201, ['key' => ['remoteJid' => $jid, 'fromMe' => true, 'id' => $rid],
        'message' => ['reactionMessage' => ['key' => ['remoteJid' => $jid, 'id' => $msgId, 'fromMe' => !empty($key['fromMe'])], 'text' => $emoji]],
        'messageTimestamp' => time(), 'status' => 'PENDING']);
}

function wa_gw_send_location(array $ctx, array $body): array
{
    $l = is_array($body['locationMessage'] ?? null) ? $body['locationMessage'] : $body;
    $lat = (float)($l['latitude'] ?? ($l['degreesLatitude'] ?? 0));
    $lng = (float)($l['longitude'] ?? ($l['degreesLongitude'] ?? 0));
    [$jid, $err] = wa_gw_target($ctx, (string)($body['number'] ?? ''));
    if ($err !== null) {
        return $err;
    }
    $res = wa_gowa_http('POST', '/send/location', [], ['phone' => $jid, 'latitude' => (string)$lat, 'longitude' => (string)$lng], $ctx['device'], 30);
    if (!wa_gowa_ok($res)) {
        return wa_gw_send_failed($ctx, $res, $jid, 'Localização');
    }
    return wa_gw_sent($ctx, $res, $jid, ['locationMessage' => ['degreesLatitude' => $lat, 'degreesLongitude' => $lng,
        'name' => (string)($l['name'] ?? ''), 'address' => (string)($l['address'] ?? '')]]);
}

function wa_gw_send_contact(array $ctx, array $body): array
{
    $list = $body['contact'] ?? ($body['contactMessage'] ?? []);
    if (isset($list['fullName']) || isset($list['phoneNumber'])) {
        $list = [$list];
    }
    [$jid, $err] = wa_gw_target($ctx, (string)($body['number'] ?? ''));
    if ($err !== null) {
        return $err;
    }
    $last = null;
    $cards = [];
    foreach ((array)$list as $c) {
        if (!is_array($c)) continue;
        $name = (string)($c['fullName'] ?? ($c['displayName'] ?? 'Contato'));
        $phone = (string)preg_replace('/\D+/', '', (string)($c['phoneNumber'] ?? ($c['wuid'] ?? '')));
        if ($phone === '') continue;
        $last = wa_gowa_http('POST', '/send/contact', [], ['phone' => $jid, 'contact_name' => $name, 'contact_phone' => $phone], $ctx['device'], 30);
        if (!wa_gowa_ok($last)) {
            return wa_gw_send_failed($ctx, $last, $jid, 'Contato');
        }
        $cards[] = ['displayName' => $name, 'vcard' => "BEGIN:VCARD\nVERSION:3.0\nFN:$name\nTEL;type=CELL;waid=$phone:+$phone\nEND:VCARD"];
    }
    if ($last === null) {
        return wa_gw_error(400, 'Contato vazio.');
    }
    return wa_gw_sent($ctx, $last, $jid, count($cards) === 1 ? ['contactMessage' => $cards[0]] : ['contactsArrayMessage' => ['contacts' => $cards]]);
}

function wa_gw_send_poll(array $ctx, array $body): array
{
    $p = is_array($body['pollMessage'] ?? null) ? $body['pollMessage'] : $body;
    $question = trim((string)($p['name'] ?? ($p['question'] ?? '')));
    $options = array_values(array_filter(array_map('strval', (array)($p['values'] ?? ($p['options'] ?? [])))));
    if ($question === '' || count($options) < 2) {
        return wa_gw_error(400, 'Enquete precisa de pergunta e de pelo menos 2 opções.');
    }
    [$jid, $err] = wa_gw_target($ctx, (string)($body['number'] ?? ''));
    if ($err !== null) {
        return $err;
    }
    $res = wa_gowa_http('POST', '/send/poll', [], ['phone' => $jid, 'question' => $question, 'options' => $options,
        'max_answer' => max(1, (int)($p['selectableCount'] ?? 1))], $ctx['device'], 30);
    if (!wa_gowa_ok($res)) {
        return wa_gw_send_failed($ctx, $res, $jid, 'Enquete');
    }
    return wa_gw_sent($ctx, $res, $jid, ['pollCreationMessage' => ['name' => $question, 'options' => array_map(static fn($o) => ['optionName' => $o], $options),
        'selectableOptionsCount' => max(1, (int)($p['selectableCount'] ?? 1))]]);
}

/** Botões/listas: o WhatsApp comum não mostra; vão como texto com as opções. */
function wa_gw_send_as_text(array $ctx, array $body, string $action): array
{
    $lm = is_array($body['listMessage'] ?? null) ? $body['listMessage'] : $body;
    $title = trim((string)($lm['title'] ?? ''));
    $text = trim((string)($lm['description'] ?? ($lm['text'] ?? '')));
    $footer = trim((string)($lm['footer'] ?? ($lm['footerText'] ?? '')));
    $opts = [];
    foreach ((array)($body['buttons'] ?? []) as $b) {
        $opts[] = trim((string)($b['displayText'] ?? ($b['title'] ?? ($b['text'] ?? ''))));
    }
    foreach ((array)($lm['sections'] ?? []) as $s) {
        foreach ((array)($s['rows'] ?? []) as $r) {
            $opts[] = trim((string)($r['title'] ?? ''));
        }
    }
    $opts = array_values(array_filter($opts));
    $full = ($title !== '' ? '*' . $title . "*\n" : '') . $text
        . ($opts ? "\n\n" . ($action === 'sendButtons' ? 'Responda: ' : 'Opções: ') . implode(' · ', $opts) : '')
        . ($footer !== '' ? "\n\n_" . $footer . '_' : '');
    if (trim($full) === '') {
        return wa_gw_error(400, 'Mensagem vazia.');
    }
    return wa_gw_send_text($ctx, ['number' => $body['number'] ?? '', 'text' => $full, 'quoted' => $body['quoted'] ?? null]);
}

// ---------------------------------------------------------------------------
// Eco do envio (o GOWA não avisa pelo webhook o que a própria API enviou)
// ---------------------------------------------------------------------------

/**
 * Entrega a mensagem enviada ao processamento do webhook ("send.message"),
 * como o Baileys faz: aparece no chat, confirma a captação no grupo etc.
 * Roda no fim do request (depois de quem enviou gravar a própria cópia).
 */
function wa_gowa_echo_queue(string $instanceName, array $record): void
{
    if (!empty($GLOBALS['WA_GOWA_NO_ECHO'])) {
        return;
    }
    $GLOBALS['__wa_gowa_echoes'][] = ['event' => 'send.message', 'instance' => $instanceName, 'data' => $record,
        'date_time' => date('c'), 'sender' => '', 'server_url' => WA_GOWA_BASE, 'apikey' => '', 'gowa' => true];
    if (empty($GLOBALS['__wa_gowa_echo_registered'])) {
        $GLOBALS['__wa_gowa_echo_registered'] = true;
        register_shutdown_function('wa_gowa_echo_flush');
    }
}

function wa_gowa_echo_flush(): void
{
    $list = $GLOBALS['__wa_gowa_echoes'] ?? [];
    $GLOBALS['__wa_gowa_echoes'] = [];
    if (!$list) {
        return;
    }
    require_once __DIR__ . '/whatsapp_webhook_handler.php';
    require_once __DIR__ . '/whatsapp_webhook_inbox.php';
    foreach ($list as $payload) {
        try {
            $raw = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $stored = wa_inbox_store($raw, $payload);
            if ($stored['status'] === 'queued') {
                wa_inbox_process((int)$stored['id'], $payload);
            } elseif ($stored['status'] === 'unavailable') {
                wa_webhook_handle($payload);
            }
        } catch (Throwable $e) {
            error_log('[WA_GOWA] eco do envio: ' . $e->getMessage());
        }
    }
    if (function_exists('wa_event_log_flush')) {
        wa_event_log_flush(true);
    }
}

// ---------------------------------------------------------------------------
// Conversas
// ---------------------------------------------------------------------------

function wa_gw_find_chats(array $ctx): array
{
    $out = [];
    for ($offset = 0; $offset < 500; $offset += 100) {
        $res = wa_gowa_http('GET', '/chats', ['limit' => 100, 'offset' => $offset], null, $ctx['device'], 20);
        if (!wa_gowa_ok($res)) {
            if ($offset === 0) {
                return wa_gw_gowa_error($res, 'Não foi possível listar as conversas');
            }
            break;
        }
        $r = wa_gowa_results($res);
        $list = is_array($r['data'] ?? null) ? $r['data'] : (is_array($r) && isset($r[0]) ? $r : []);
        foreach ($list as $c) {
            if (!is_array($c)) continue;
            $jid = (string)($c['jid'] ?? ($c['chat_jid'] ?? ($c['id'] ?? '')));
            if ($jid === '') continue;
            $ts = (string)($c['last_message_time'] ?? ($c['updated_at'] ?? ''));
            $out[] = ['id' => $jid, 'remoteJid' => $jid, 'pushName' => (string)($c['name'] ?? ''), 'name' => (string)($c['name'] ?? ''),
                'profilePicUrl' => null, 'updatedAt' => $ts !== '' ? date('c', strtotime($ts) ?: time()) : null, 'archived' => !empty($c['archived'])];
        }
        if (count($list) < 100) {
            break;
        }
    }
    return wa_gw_resp(200, $out);
}

/** Tipo de mídia/nome do arquivo -> mime provável. */
function wa_gw_guess_mime(string $type, string $name): string
{
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $map = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif',
        'mp4' => 'video/mp4', '3gp' => 'video/3gpp', 'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'opus' => 'audio/ogg', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4',
        'aac' => 'audio/aac', 'pdf' => 'application/pdf', 'doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'txt' => 'text/plain', 'zip' => 'application/zip'];
    if (isset($map[$ext])) {
        return $map[$ext];
    }
    return ['image' => 'image/jpeg', 'video' => 'video/mp4', 'audio' => 'audio/ogg', 'sticker' => 'image/webp', 'ptt' => 'audio/ogg'][$type] ?? 'application/octet-stream';
}

/** Mensagem guardada no GOWA (/chat/{jid}/messages) -> formato do sistema. */
function wa_gw_record_from_stored(array $m, string $chatJid): ?array
{
    $id = (string)($m['id'] ?? '');
    if ($id === '') {
        return null;
    }
    $text = (string)($m['content'] ?? '');
    $type = strtolower((string)($m['media_type'] ?? ''));
    $fileName = (string)($m['filename'] ?? '');
    $content = null;
    if (in_array($type, ['image', 'video', 'audio', 'ptt', 'document', 'sticker'], true)) {
        $evoKey = ['image' => 'imageMessage', 'video' => 'videoMessage', 'audio' => 'audioMessage', 'ptt' => 'audioMessage', 'document' => 'documentMessage', 'sticker' => 'stickerMessage'][$type];
        $obj = ['mimetype' => wa_gw_guess_mime($type, $fileName), 'fileLength' => (int)($m['file_length'] ?? 0)];
        if ($text !== '' && in_array($type, ['image', 'video', 'document'], true)) {
            $obj['caption'] = $text;
        }
        if ($fileName !== '') {
            $obj['fileName'] = $fileName;
        }
        if ($type === 'ptt' || $type === 'audio') {
            $obj['ptt'] = $type === 'ptt';
        }
        $content = [$evoKey => $obj];
    } elseif ($type === 'call') {
        $content = ['conversation' => '📞 Ligação recebida no WhatsApp'];
    } elseif ($text !== '') {
        $ctxMeta = json_decode((string)($m['context_metadata'] ?? ''), true);
        $replied = is_array($ctxMeta) ? (string)($ctxMeta['replied_to_id'] ?? '') : '';
        $content = $replied !== '' ? ['extendedTextMessage' => ['text' => $text, 'contextInfo' => ['stanzaId' => $replied]]] : ['conversation' => $text];
    }
    if ($content === null) {
        return null;
    }
    $fromMe = !empty($m['is_from_me']);
    $key = ['remoteJid' => (string)($m['chat_jid'] ?? $chatJid), 'fromMe' => $fromMe, 'id' => $id];
    if (str_ends_with($key['remoteJid'], '@g.us') && !$fromMe) {
        $key['participant'] = (string)($m['sender_jid'] ?? '');
    } elseif (!$fromMe && str_ends_with((string)($m['sender_jid'] ?? ''), '@s.whatsapp.net')) {
        // Conversa em LID: quem mandou traz o número real (o sistema aprende o par)
        $key['senderPn'] = (string)$m['sender_jid'];
    }
    return ['key' => $key, 'pushName' => $fromMe ? '' : (string)($m['sender_display_name'] ?? ''), 'message' => $content,
        'messageType' => (string)array_key_first($content), 'messageTimestamp' => strtotime((string)($m['timestamp'] ?? '')) ?: time(), 'source' => 'gowa'];
}

function wa_gw_find_messages(array $ctx, array $body): array
{
    $jid = wa_gowa_phone((string)($body['where']['key']['remoteJid'] ?? ($body['where']['remoteJid'] ?? '')));
    $limit = max(1, min(100, (int)($body['offset'] ?? ($body['limit'] ?? 50))));
    $page = max(1, (int)($body['page'] ?? 1));
    if ($jid === '') {
        // Sem conversa: o GOWA não lista mensagens de todas as conversas de uma vez
        return wa_gw_resp(200, ['messages' => ['total' => 0, 'pages' => 0, 'currentPage' => $page, 'records' => []]]);
    }
    $q = ['limit' => $limit, 'offset' => ($page - 1) * $limit];
    // Período (formato da Evolution v2: where.messageTimestamp.gte/lte, ISO ou unix)
    $tsWhere = is_array($body['where']['messageTimestamp'] ?? null) ? $body['where']['messageTimestamp'] : [];
    foreach (['gte' => 'start_time', 'lte' => 'end_time'] as $from => $to) {
        $v = $tsWhere[$from] ?? null;
        if ($v !== null && $v !== '') {
            $t = is_numeric($v) ? (int)$v : (int)strtotime((string)$v);
            if ($t > 0) {
                $q[$to] = gmdate('Y-m-d\TH:i:s\Z', $t);
            }
        }
    }
    $res = wa_gowa_http('GET', '/chat/' . rawurlencode($jid) . '/messages', $q, null, $ctx['device'], 20);
    if (!wa_gowa_ok($res)) {
        if ((int)$res['status'] === 404) {
            return wa_gw_resp(200, ['messages' => ['total' => 0, 'pages' => 0, 'currentPage' => $page, 'records' => []]]);
        }
        return wa_gw_gowa_error($res, 'Não foi possível ler as mensagens');
    }
    $r = (array)wa_gowa_results($res);
    $records = [];
    foreach ((array)($r['data'] ?? []) as $m) {
        if (is_array($m) && ($rec = wa_gw_record_from_stored($m, $jid)) !== null) {
            $records[] = $rec;
        }
    }
    $total = (int)($r['pagination']['total'] ?? count($records));
    return wa_gw_resp(200, ['messages' => ['total' => $total, 'pages' => (int)ceil($total / $limit), 'currentPage' => $page, 'records' => $records]]);
}

/** Baixa a mídia de uma mensagem (arquivo já baixado pelo GOWA ou pedido de download). */
function wa_gw_get_media(array $ctx, array $body): array
{
    $msg = is_array($body['message'] ?? null) ? $body['message'] : [];
    $key = is_array($msg['key'] ?? null) ? $msg['key'] : [];
    $content = is_array($msg['message'] ?? null) ? $msg['message'] : [];
    $mime = '';
    $fileName = '';
    $type = 'document';
    $path = '';
    foreach (['imageMessage' => 'image', 'videoMessage' => 'video', 'audioMessage' => 'audio', 'documentMessage' => 'document', 'stickerMessage' => 'sticker'] as $k => $t) {
        if (isset($content[$k]) && is_array($content[$k])) {
            $mime = (string)($content[$k]['mimetype'] ?? '');
            $fileName = (string)($content[$k]['fileName'] ?? '');
            $path = (string)($content[$k]['gowaPath'] ?? '');
            $type = $t;
            break;
        }
    }
    $dl = ['ok' => false, 'bin' => '', 'mime' => '', 'error' => ''];
    if ($path !== '') {
        $dl = wa_gowa_download($path);
    }
    if (!$dl['ok'] && !empty($key['id'])) {
        $chat = wa_gowa_phone((string)($key['remoteJid'] ?? ''));
        $res = wa_gowa_http('GET', '/message/' . rawurlencode((string)$key['id']) . '/download', ['phone' => $chat], null, $ctx['device'], 60);
        if (wa_gowa_ok($res)) {
            $r = (array)wa_gowa_results($res);
            $fileName = $fileName !== '' ? $fileName : (string)($r['filename'] ?? '');
            $src = (string)($r['file_url'] ?? '') !== '' ? (string)$r['file_url'] : (string)($r['file_path'] ?? '');
            $dl = $src !== '' ? wa_gowa_download($src) : ['ok' => false, 'bin' => '', 'mime' => '', 'error' => 'o GOWA não informou o arquivo'];
        } else {
            $dl['error'] = wa_gowa_error_text($res);
        }
    }
    if (!$dl['ok']) {
        return wa_gw_error(404, 'Não foi possível baixar o arquivo do GOWA: ' . ($dl['error'] !== '' ? $dl['error'] : 'mensagem sem arquivo'));
    }
    return wa_gw_resp(200, ['mediaType' => $type, 'fileName' => $fileName, 'mimetype' => $dl['mime'] !== '' ? $dl['mime'] : $mime,
        'size' => ['fileLength' => strlen($dl['bin'])], 'base64' => base64_encode($dl['bin'])]);
}

function wa_gw_mark_read(array $ctx, array $body): array
{
    $lastByJid = [];
    foreach ((array)($body['readMessages'] ?? []) as $m) {
        if (!is_array($m) || !empty($m['fromMe']) || empty($m['id']) || empty($m['remoteJid'])) {
            continue;
        }
        $lastByJid[(string)$m['remoteJid']][] = (string)$m['id'];
    }
    $ok = 0;
    foreach ($lastByJid as $jid => $ids) {
        // A última marca a conversa como lida; em grupo, as 5 últimas
        foreach (array_slice($ids, str_ends_with($jid, '@g.us') ? -5 : -1) as $id) {
            $res = wa_gowa_http('POST', '/message/' . rawurlencode($id) . '/read', [], ['phone' => wa_gowa_phone($jid)], $ctx['device'], 10);
            if (wa_gowa_ok($res)) {
                $ok++;
            }
        }
    }
    return wa_gw_resp(201, ['message' => 'Read messages', 'read' => 'success', 'count' => $ok]);
}

function wa_gw_check_numbers(array $ctx, array $numbers): array
{
    $out = [];
    foreach (array_slice($numbers, 0, 50) as $n) {
        $n = (string)$n;
        $r = wa_gowa_resolve_jid($ctx['device'], $n);
        if ($r['exists'] === null) {
            // fora do Brasil ou consulta sem resposta: confere o número como veio
            $digits = (string)preg_replace('/\D+/', '', (string)preg_replace('/@.*$/', '', $n));
            $res = wa_gowa_http('GET', '/user/check', ['phone' => $digits], null, $ctx['device'], 10);
            $r['exists'] = wa_gowa_ok($res) ? !empty(wa_gowa_results($res)['is_on_whatsapp']) : true;
        }
        $out[] = ['exists' => (bool)$r['exists'], 'jid' => $r['jid'], 'number' => (string)preg_replace('/\D+/', '', (string)preg_replace('/@.*$/', '', $n))];
    }
    return wa_gw_resp(200, $out);
}

function wa_gw_profile_picture(array $ctx, string $number): array
{
    $jid = wa_gowa_phone($number);
    if ($jid === '') {
        return wa_gw_resp(200, ['wuid' => $number, 'profilePictureUrl' => null]);
    }
    $res = wa_gowa_http('GET', '/user/avatar', ['phone' => $jid, 'is_preview' => 'true'], null, $ctx['device'], 10);
    $url = wa_gowa_ok($res) ? (string)(wa_gowa_results($res)['url'] ?? '') : '';
    return wa_gw_resp(200, ['wuid' => $jid, 'profilePictureUrl' => $url !== '' ? $url : null]);
}

function wa_gw_fetch_profile(array $ctx, string $number): array
{
    $jid = wa_gowa_phone($number);
    $res = wa_gowa_http('GET', '/user/info', ['phone' => $jid], null, $ctx['device'], 10);
    $r = wa_gowa_ok($res) ? (array)wa_gowa_results($res) : [];
    $pic = wa_gw_profile_picture($ctx, $jid)['json']['profilePictureUrl'] ?? null;
    $name = (string)($r['verified_name'] ?? '');
    if ($name === '') {
        try {
            $st = db()->prepare('SELECT contact_name FROM chat_contacts WHERE remote_jid = ? LIMIT 1');
            $st->execute([$jid]);
            $name = (string)($st->fetchColumn() ?: '');
        } catch (Throwable $e) {}
    }
    return wa_gw_resp(200, ['wuid' => $jid, 'name' => $name, 'numberExists' => !empty($r['devices']) || $r === [], 'picture' => $pic,
        'status' => isset($r['status']) ? ['status' => (string)$r['status']] : null, 'isBusiness' => (string)($r['verified_name'] ?? '') !== '']);
}

function wa_gw_find_contacts(array $ctx, array $body): array
{
    $id = (string)($body['where']['id'] ?? '');
    $res = wa_gowa_http('GET', '/user/my/contacts', [], null, $ctx['device'], 20);
    if (!wa_gowa_ok($res)) {
        return wa_gw_gowa_error($res, 'Não foi possível ler os contatos');
    }
    $r = wa_gowa_results($res);
    $list = is_array($r['data'] ?? null) ? $r['data'] : (is_array($r) && isset($r[0]) ? $r : []);
    $out = [];
    foreach ($list as $c) {
        if (!is_array($c)) continue;
        $jid = (string)($c['jid'] ?? ($c['JID'] ?? ''));
        if ($jid === '' || ($id !== '' && $jid !== $id)) continue;
        $out[] = ['id' => $jid, 'remoteJid' => $jid, 'pushName' => (string)($c['name'] ?? ($c['full_name'] ?? ($c['push_name'] ?? ''))), 'profilePicUrl' => null];
    }
    return wa_gw_resp(200, $out);
}

// ---------------------------------------------------------------------------
// Grupos
// ---------------------------------------------------------------------------

/** Participante do GOWA (minúsculas ou PascalCase do Whatsmeow) -> formato Evolution. */
function wa_gw_participant(array $p): ?array
{
    $jid = (string)($p['jid'] ?? ($p['JID'] ?? ''));
    $pn = (string)($p['phone_number'] ?? ($p['PhoneNumber'] ?? ''));
    $lid = (string)($p['lid'] ?? ($p['LID'] ?? ''));
    if ($pn !== '' && !str_contains($pn, '@')) {
        $pn = preg_replace('/\D+/', '', $pn) . '@s.whatsapp.net';
    }
    if ($jid === '' && $pn === '' && $lid === '') {
        return null;
    }
    $isSuper = !empty($p['is_super_admin']) || !empty($p['IsSuperAdmin']);
    $isAdmin = !empty($p['is_admin']) || !empty($p['IsAdmin']);
    $id = $jid !== '' ? $jid : ($pn !== '' ? $pn : $lid);
    $out = ['id' => $id, 'jid' => $pn !== '' ? $pn : $id, 'phoneNumber' => $pn !== '' ? $pn : (str_ends_with($id, '@s.whatsapp.net') ? $id : null),
        'admin' => $isSuper ? 'superadmin' : ($isAdmin ? 'admin' : null)];
    if ($lid !== '') {
        $out['lid'] = $lid;
    } elseif (str_ends_with($id, '@lid')) {
        $out['lid'] = $id;
    }
    $name = (string)($p['display_name'] ?? ($p['DisplayName'] ?? ''));
    if ($name !== '') {
        $out['name'] = $name;
    }
    return $out;
}

/** Grupo do GOWA (GroupInfo do Whatsmeow ou formato simples) -> formato Evolution. */
function wa_gw_group_shape(array $g, string $fallbackJid = '', bool $withParticipants = true): array
{
    $jid = (string)($g['JID'] ?? ($g['jid'] ?? ($g['group_id'] ?? $fallbackJid)));
    $parts = [];
    foreach ((array)($g['Participants'] ?? ($g['participants'] ?? [])) as $p) {
        if (is_array($p) && ($x = wa_gw_participant($p)) !== null) {
            $parts[] = $x;
        }
    }
    $owner = (string)($g['OwnerPN'] ?? '') !== '' ? (string)$g['OwnerPN'] : (string)($g['OwnerJID'] ?? ($g['owner'] ?? ''));
    $created = (string)($g['GroupCreated'] ?? ($g['created_at'] ?? ''));
    $out = [
        'id' => $jid,
        'subject' => (string)($g['Name'] ?? ($g['name'] ?? ($g['subject'] ?? ''))),
        'subjectOwner' => $owner,
        'owner' => $owner,
        'creation' => $created !== '' ? (strtotime($created) ?: 0) : 0,
        'desc' => (string)($g['Topic'] ?? ($g['topic'] ?? ($g['description'] ?? ''))),
        'announce' => !empty($g['IsAnnounce']) || !empty($g['is_announce']),
        'restrict' => !empty($g['IsLocked']) || !empty($g['is_locked']),
        'size' => (int)($g['ParticipantCount'] ?? ($g['participant_count'] ?? count($parts))),
        'addressingMode' => strtolower((string)($g['AddressingMode'] ?? '')),
    ];
    if ($out['size'] === 0) {
        $out['size'] = count($parts);
    }
    if ($withParticipants) {
        $out['participants'] = $parts;
    }
    return $out;
}

/**
 * Dados de UM grupo: no máximo 1 pedido ao WhatsApp a cada 30 s por grupo
 * (cada captação lê o mesmo grupo várias vezes seguidas).
 */
function wa_gw_group_fetch(array $ctx, string $gid, bool $fresh = false): ?array
{
    if (!$fresh) {
        $c = wa_gowa_group_cache_get($ctx['instance'], $gid, WA_GOWA_GROUP_CACHE_SECONDS);
        if ($c !== null) {
            return $c;
        }
    }
    $res = wa_gowa_http('GET', '/group/info', ['group_id' => $gid], null, $ctx['device'], 20);
    $info = null;
    if (wa_gowa_ok($res)) {
        $r = wa_gowa_results($res);
        if (is_array($r)) {
            $info = wa_gw_group_shape($r, $gid);
        }
    } elseif (wa_gowa_is_rate_limit($res)) {
        wa_gowa_group_pause($ctx['instance'], (string)$res['body_raw']);
        return null;
    }
    if ($info === null || empty($info['participants'])) {
        $pr = wa_gowa_http('GET', '/group/participants', ['group_id' => $gid], null, $ctx['device'], 20);
        if (wa_gowa_ok($pr)) {
            $pres = (array)wa_gowa_results($pr);
            $base = $info ?? ['id' => $gid, 'subject' => '', 'desc' => '', 'announce' => false, 'restrict' => false, 'owner' => '', 'subjectOwner' => '', 'creation' => 0, 'size' => 0];
            $shape = wa_gw_group_shape(['jid' => $gid, 'name' => (string)($pres['name'] ?? ''), 'participants' => (array)($pres['participants'] ?? [])], $gid);
            $info = array_merge($base, ['participants' => $shape['participants'], 'size' => count($shape['participants'])]);
            if ($base['subject'] === '') {
                $info['subject'] = $shape['subject'];
            }
        } elseif ($info === null) {
            if (wa_gowa_is_rate_limit($pr)) {
                wa_gowa_group_pause($ctx['instance'], (string)$pr['body_raw']);
            }
            $GLOBALS['__wa_gw_last_error'] = $pr;
            return null;
        }
    }
    $info['id'] = $info['id'] !== '' ? $info['id'] : $gid;
    wa_gowa_group_cache_put($ctx['instance'], $gid, $info);
    return $info;
}

function wa_gw_group_info(array $ctx, string $groupJid, bool $onlyParticipants): array
{
    $gid = wa_gowa_phone($groupJid);
    if ($gid === '' || !str_ends_with($gid, '@g.us')) {
        return wa_gw_error(400, 'Informe o grupo (groupJid).');
    }
    $info = wa_gw_group_fetch($ctx, $gid);
    if ($info === null) {
        if (wa_gowa_group_pause_left($ctx['instance']) > 0) {
            return wa_gw_error(429, wa_gowa_error_text(['status' => 429]));
        }
        $last = $GLOBALS['__wa_gw_last_error'] ?? ['status' => 404, 'json' => ['message' => 'grupo não encontrado']];
        return wa_gw_gowa_error($last, 'Grupo não encontrado no GOWA');
    }
    return $onlyParticipants ? wa_gw_resp(200, ['participants' => $info['participants']]) : wa_gw_resp(200, $info);
}

function wa_gw_group_list(array $ctx, bool $withParticipants): array
{
    $cached = wa_gowa_group_cache_get($ctx['instance'], '*', WA_GOWA_GROUP_LIST_CACHE_SECONDS);
    if ($cached === null) {
        $res = wa_gowa_http('GET', '/user/my/groups', [], null, $ctx['device'], 30);
        if (!wa_gowa_ok($res)) {
            if (wa_gowa_is_rate_limit($res)) {
                wa_gowa_group_pause($ctx['instance'], (string)$res['body_raw']);
            }
            return wa_gw_gowa_error($res, 'Não foi possível listar os grupos');
        }
        $r = wa_gowa_results($res);
        $list = is_array($r['data'] ?? null) ? $r['data'] : (is_array($r) && isset($r[0]) ? $r : []);
        $cached = [];
        foreach ($list as $g) {
            if (is_array($g)) {
                $shape = wa_gw_group_shape($g);
                if ($shape['id'] !== '') {
                    $cached[] = $shape;
                }
            }
        }
        wa_gowa_group_cache_put($ctx['instance'], '*', $cached);
    }
    if (!$withParticipants) {
        $cached = array_map(static function ($g) {
            unset($g['participants']);
            return $g;
        }, $cached);
    }
    return wa_gw_resp(200, array_values($cached));
}

/** Chaves (número normalizado e LID) dos participantes, para não re-adicionar ninguém. */
function wa_gw_member_keys(array $participants): array
{
    $keys = [];
    foreach ($participants as $p) {
        foreach (['id', 'jid', 'phoneNumber', 'lid'] as $f) {
            $v = (string)($p[$f] ?? '');
            if ($v === '') continue;
            if (str_ends_with($v, '@lid')) {
                $keys['lid:' . preg_replace('/[:@].*$/', '', $v)] = true;
            } else {
                $k = dispatch_member_key($v);
                if ($k !== '') {
                    $keys[$k] = true;
                }
            }
        }
    }
    return $keys;
}

/** Número(s) do próprio aparelho (nunca adicionado ao próprio grupo). */
function wa_gw_own_keys(array $ctx): array
{
    $keys = [];
    $row = $ctx['row'] ?? null;
    foreach (['gowa_jid', 'owner_number', 'owner_phone_formatted'] as $f) {
        $k = dispatch_member_key((string)($row[$f] ?? ''));
        if ($k !== '') {
            $keys[$k] = true;
        }
    }
    return $keys;
}

/** Participante na forma que o GOWA aceita (número sem sufixo; LID com sufixo). */
function wa_gw_participant_arg($p): string
{
    $p = is_array($p) ? (string)($p['id'] ?? ($p['jid'] ?? '')) : (string)$p;
    $p = trim($p);
    if ($p === '') {
        return '';
    }
    if (str_ends_with($p, '@lid')) {
        return (string)preg_replace('/:\d+@/', '@', $p);
    }
    $digits = (string)preg_replace('/\D+/', '', (string)preg_replace('/[:@].*$/', '', $p));
    if ($digits === '') {
        return '';
    }
    // Número já conferido antes (9º dígito certo): usa o conferido, sem nova consulta
    $cached = wa_gowa_jid_cached($digits);
    if ($cached !== null && $cached['exists'] && $cached['jid'] !== '') {
        return (string)preg_replace('/@.*$/', '', $cached['jid']);
    }
    return $digits;
}

function wa_gw_group_create(array $ctx, array $body): array
{
    $subject = trim((string)($body['subject'] ?? ''));
    if ($subject === '') {
        return wa_gw_error(400, 'Informe o nome do grupo.');
    }
    if (($left = wa_gowa_group_pause_left($ctx['instance'])) > 0) {
        return wa_gw_error(429, 'Ações de grupo pausadas por mais ' . (int)ceil($left / 60) . ' min: o WhatsApp limitou este número (rate-overlimit).');
    }
    $own = wa_gw_own_keys($ctx);
    $parts = [];
    foreach ((array)($body['participants'] ?? []) as $p) {
        $a = wa_gw_participant_arg($p);
        if ($a !== '' && !isset($own[dispatch_member_key($a)]) && !in_array($a, $parts, true)) {
            $parts[] = $a; // lista (número como chave viraria inteiro)
        }
    }
    $res = wa_gowa_http('POST', '/group', [], ['title' => mb_substr($subject, 0, 100), 'participants' => $parts], $ctx['device'], 90);
    if (!wa_gowa_ok($res)) {
        if (wa_gowa_is_rate_limit($res)) {
            wa_gowa_group_pause($ctx['instance'], (string)$res['body_raw']);
        }
        return wa_gw_gowa_error($res, 'Grupo não criado');
    }
    $r = wa_gowa_results($res);
    $gid = wa_gowa_phone(is_array($r) ? (string)($r['group_id'] ?? ($r['jid'] ?? ($r['id'] ?? ''))) : (string)$r);
    if ($gid === '') {
        return wa_gw_error(502, 'O GOWA criou o grupo mas não devolveu o id dele.');
    }
    wa_gowa_group_cache_forget($ctx['instance'], $gid);
    $desc = trim((string)($body['description'] ?? ''));
    if ($desc !== '') {
        wa_gowa_http('POST', '/group/topic', [], ['group_id' => $gid, 'topic' => mb_substr($desc, 0, 2048)], $ctx['device'], 20);
    }
    wa_event_log('info', 'grupo', 'grupo_criado', ['instance' => $ctx['instance'], 'jid' => $gid,
        'summary' => 'Grupo "' . $subject . '" criado pelo GOWA com ' . count($parts) . ' participante(s)']);
    $ownJid = (string)($ctx['row']['gowa_jid'] ?? '');
    $participants = [];
    if ($ownJid !== '') {
        $participants[] = ['id' => $ownJid, 'jid' => $ownJid, 'phoneNumber' => $ownJid, 'admin' => 'superadmin'];
    }
    foreach ($parts as $a) {
        $j = str_contains($a, '@') ? $a : $a . '@s.whatsapp.net';
        $participants[] = ['id' => $j, 'jid' => $j, 'phoneNumber' => str_ends_with($j, '@s.whatsapp.net') ? $j : null, 'admin' => null];
    }
    return wa_gw_resp(201, ['id' => $gid, 'subject' => $subject, 'subjectOwner' => $ownJid, 'owner' => $ownJid, 'creation' => time(),
        'desc' => $desc, 'size' => count($participants), 'participants' => $participants, 'announce' => false, 'restrict' => false]);
}

/**
 * add / remove / promote / demote. "add" nunca re-adiciona quem já está no
 * grupo nem o próprio número (chamadas assim derrubam o aparelho), e respeita
 * a pausa de "rate-overlimit".
 */
function wa_gw_group_participants(array $ctx, string $groupJid, string $action, array $participants): array
{
    $gid = wa_gowa_phone($groupJid);
    if ($gid === '' || !str_ends_with($gid, '@g.us')) {
        return wa_gw_error(400, 'Informe o grupo (groupJid).');
    }
    $routes = ['add' => '/group/participants', 'remove' => '/group/participants/remove', 'promote' => '/group/participants/promote', 'demote' => '/group/participants/demote'];
    if (!isset($routes[$action])) {
        return wa_gw_error(400, 'Ação de participante desconhecida: ' . $action);
    }
    if (($left = wa_gowa_group_pause_left($ctx['instance'])) > 0) {
        return wa_gw_error(429, 'Ações de grupo pausadas por mais ' . (int)ceil($left / 60) . ' min: o WhatsApp limitou este número (rate-overlimit).');
    }
    $args = []; // lista (número como chave de array viraria inteiro)
    foreach ($participants as $p) {
        $a = wa_gw_participant_arg($p);
        if ($a !== '' && !in_array($a, $args, true)) {
            $args[] = $a;
        }
    }
    $skipped = [];
    if ($action === 'add') {
        $own = wa_gw_own_keys($ctx);
        $info = wa_gw_group_fetch($ctx, $gid);
        $members = $info !== null ? wa_gw_member_keys((array)($info['participants'] ?? [])) : [];
        $keep = [];
        foreach ($args as $a) {
            $k = str_ends_with($a, '@lid') ? 'lid:' . preg_replace('/[:@].*$/', '', $a) : dispatch_member_key($a);
            if (isset($own[$k]) || isset($members[$k])) {
                $skipped[] = $a;
            } else {
                $keep[] = $a;
            }
        }
        $args = $keep;
        if ($skipped) {
            wa_event_log('debug', 'grupo', 'ja_eram_membros', ['instance' => $ctx['instance'], 'jid' => $gid,
                'summary' => count($skipped) . ' número(s) já estavam no grupo (ou são o próprio aparelho): não foram adicionados de novo',
                'details' => ['numeros' => array_slice($skipped, 0, 50)]]);
        }
    }
    if (!$args) {
        return wa_gw_resp(200, ['updateParticipants' => array_map(static fn($s) => ['jid' => str_contains($s, '@') ? $s : $s . '@s.whatsapp.net', 'status' => '409', 'note' => 'já é membro'], $skipped),
            'skipped' => count($skipped)]);
    }
    $res = wa_gowa_http('POST', $routes[$action], [], ['group_id' => $gid, 'participants' => $args], $ctx['device'], 90);
    wa_gowa_group_cache_forget($ctx['instance'], $gid);
    if (!wa_gowa_ok($res)) {
        if (wa_gowa_is_rate_limit($res)) {
            wa_gowa_group_pause($ctx['instance'], (string)$res['body_raw']);
            return wa_gw_error(429, wa_gowa_error_text(['status' => 429]));
        }
        return wa_gw_gowa_error($res, 'Participantes não atualizados');
    }
    $out = [];
    $okCount = 0;
    foreach ((array)wa_gowa_results($res) as $item) {
        if (!is_array($item)) continue;
        $st = strtolower((string)($item['status'] ?? ''));
        $ok = $st === 'success' || $st === '200' || $st === 'ok';
        if ($ok) {
            $okCount++;
        }
        $out[] = ['jid' => (string)($item['participant'] ?? ''), 'status' => $ok ? '200' : ($st !== '' ? $st : '400'), 'message' => (string)($item['message'] ?? '')];
        if (!$ok && str_contains(mb_strtolower((string)($item['message'] ?? '')), 'rate')) {
            wa_gowa_group_pause($ctx['instance'], (string)($item['message'] ?? ''));
        }
    }
    if (!$out) {
        $okCount = count($args);
        foreach ($args as $a) {
            $out[] = ['jid' => str_contains($a, '@') ? $a : $a . '@s.whatsapp.net', 'status' => '200'];
        }
    }
    foreach ($skipped as $s) {
        $out[] = ['jid' => str_contains($s, '@') ? $s : $s . '@s.whatsapp.net', 'status' => '409', 'note' => 'já é membro'];
    }
    if ($okCount === 0 && $out && $action === 'add' && !$skipped) {
        return wa_gw_resp(400, ['status' => 400, 'error' => 'Bad Request', 'response' => ['message' => 'Nenhum participante adicionado: ' . (string)($out[0]['message'] ?: $out[0]['status'])],
            'updateParticipants' => $out]);
    }
    return wa_gw_resp(200, ['updateParticipants' => $out, 'skipped' => count($skipped)]);
}

/** announcement | not_announcement | locked | unlocked */
function wa_gw_group_setting(array $ctx, string $groupJid, string $action): array
{
    $gid = wa_gowa_phone($groupJid);
    $map = ['announcement' => ['/group/announce', ['announce' => true]], 'not_announcement' => ['/group/announce', ['announce' => false]],
        'locked' => ['/group/locked', ['locked' => true]], 'unlocked' => ['/group/locked', ['locked' => false]]];
    if ($gid === '' || !isset($map[$action])) {
        return wa_gw_error(400, 'Grupo ou ajuste inválido.');
    }
    $res = wa_gowa_http('POST', $map[$action][0], [], ['group_id' => $gid] + $map[$action][1], $ctx['device'], 20);
    wa_gowa_group_cache_forget($ctx['instance'], $gid);
    return wa_gowa_ok($res) ? wa_gw_resp(200, ['update' => 'success']) : wa_gw_gowa_error($res, 'Ajuste do grupo recusado');
}

function wa_gw_group_simple(array $ctx, string $route, string $groupJid, array $fields): array
{
    $gid = wa_gowa_phone($groupJid);
    if ($gid === '') {
        return wa_gw_error(400, 'Informe o grupo.');
    }
    $res = wa_gowa_http('POST', $route, [], ['group_id' => $gid] + $fields, $ctx['device'], 20);
    wa_gowa_group_cache_forget($ctx['instance'], $gid);
    return wa_gowa_ok($res) ? wa_gw_resp(200, ['update' => 'success']) : wa_gw_gowa_error($res, 'Grupo não atualizado');
}

function wa_gw_group_picture(array $ctx, string $groupJid, string $image): array
{
    $gid = wa_gowa_phone($groupJid);
    $file = wa_cloud_media_resolve($image, 'image/jpeg');
    if ($gid === '' || !$file['ok']) {
        return wa_gw_error(400, 'Foto do grupo: ' . ($file['error'] ?: 'grupo não informado'));
    }
    $res = wa_gowa_http('POST', '/group/photo', [], null, $ctx['device'], 60,
        ['multipart' => ['group_id' => $gid, 'photo' => ['bin' => $file['bin'], 'mime' => $file['mime'], 'name' => 'grupo.jpg']]]);
    return wa_gowa_ok($res) ? wa_gw_resp(200, ['update' => 'success']) : wa_gw_gowa_error($res, 'Foto não atualizada');
}

function wa_gw_group_invite(array $ctx, string $groupJid, bool $reset): array
{
    $gid = wa_gowa_phone($groupJid);
    if ($gid === '') {
        return wa_gw_error(400, 'Informe o grupo (groupJid).');
    }
    $res = wa_gowa_http('GET', '/group/invite-link', ['group_id' => $gid, 'reset' => $reset ? 'true' : 'false'], null, $ctx['device'], 20);
    if (!wa_gowa_ok($res)) {
        return wa_gw_gowa_error($res, 'Link de convite não obtido');
    }
    $link = (string)(wa_gowa_results($res)['invite_link'] ?? '');
    return wa_gw_resp(200, ['inviteUrl' => $link, 'inviteCode' => (string)preg_replace('#^https://chat\.whatsapp\.com/#', '', $link), 'revoked' => $reset]);
}

function wa_gw_group_send_invites(array $ctx, string $groupJid, array $numbers, string $description): array
{
    $inv = wa_gw_group_invite($ctx, $groupJid, false);
    $link = (string)($inv['json']['inviteUrl'] ?? '');
    if ($link === '') {
        return $inv;
    }
    $sent = 0;
    $failed = [];
    foreach ($numbers as $n) {
        $r = wa_gw_send_text($ctx, ['number' => (string)$n, 'text' => trim(($description !== '' ? $description . "\n\n" : '') . $link)]);
        if ((int)$r['status'] < 300) {
            $sent++;
        } else {
            $failed[] = ['number' => (string)$n, 'error' => wa_api_error_message($r)];
        }
    }
    return $sent === 0 && $failed ? wa_gw_error(400, 'Nenhum convite enviado: ' . $failed[0]['error'])
        : wa_gw_resp(200, ['send' => true, 'inviteUrl' => $link, 'sent' => $sent, 'failed' => $failed]);
}
