<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();

$groupId = trim($_POST['group_id'] ?? '');
$participants = $_POST['participants'] ?? [];

if (empty($groupId) || empty($participants)) {
    flash_set('error', 'Grupo e participantes são obrigatórios.');
    header('Location: /chat_web.php');
    exit;
}

$baseUrl = wa_api_base_url();
$apiKey = wa_api_key();
$_currentUserId = (int)($_SESSION['auth_user_id'] ?? 0);
$_userInst = whatsapp_get_user_instance($_currentUserId);
$instanceName = $_userInst ? $_userInst['instance_name'] : wa_default_instance();

if (empty($baseUrl) || empty($apiKey) || empty($instanceName)) {
    flash_set('error', 'API do WhatsApp não configurada.');
    header('Location: /chat_manage_group.php?id=' . urlencode($groupId));
    exit;
}

try {
    $formattedParticipants = [];
    foreach ($participants as $phone) {
        $cleanPhone = preg_replace('/\D/', '', $phone);
        if (!empty($cleanPhone)) {
            $formattedParticipants[] = $cleanPhone . '@s.whatsapp.net';
        }
    }
    
    $payload = [
        'groupJid' => $groupId,
        'participants' => $formattedParticipants
    ];
    
    $payload['action'] = 'add';
    $payload['forceInvite'] = true; // API oficial: convite pedido de propósito sai mesmo se já foi enviado antes
    $rawRes = wa_raw_request('POST', $baseUrl . '/group/updateParticipant/' . urlencode($instanceName) . '/add', $payload, 90);
    $httpCode = $rawRes['status'];
    
    if ($httpCode === 200 || $httpCode === 201) {
        $j = is_array($rawRes['json'] ?? null) ? $rawRes['json'] : [];
        if (wa_provider_can('group_add_members')) {
            $msg = 'Participantes adicionados com sucesso!';
        } else {
            $msg = 'Convite com o link do grupo enviado para ' . (int)($j['invitesSent'] ?? count($formattedParticipants)) . ' pessoa(s). Elas entram no grupo ao tocar no link.';
            $why = function_exists('wa_cgl_reasons_text') ? wa_cgl_reasons_text((array)($j['skippedReasons'] ?? [])) : '';
            if ($why !== '') {
                $msg .= ' Não convidados: ' . $why . '.';
            }
            if (!empty($j['partsCreated'])) {
                $msg .= ' O grupo encheu: ' . (int)$j['partsCreated'] . ' parte(s) nova(s) criada(s) na Meta (no sistema continua um grupo só).';
            }
            if (!empty($j['failed'])) {
                $msg .= ' ' . count((array)$j['failed']) . ' com erro: ' . (string)($j['failed'][0]['error'] ?? '');
            }
        }
        flash_set('success', $msg);
        audit_log('update', 'chat_groups', $groupId, null, ['action' => 'add_members', 'participants' => $formattedParticipants]);
    } else {
        flash_set('error', 'Erro ao adicionar participantes: ' . wa_api_error_message(['status' => $httpCode, 'json' => $rawRes['json'], 'body_raw' => $rawRes['body'] !== '' ? $rawRes['body'] : $rawRes['error']]));
    }
} catch (Exception $e) {
    flash_set('error', 'Erro: ' . $e->getMessage());
}

header('Location: /chat_manage_group.php?id=' . urlencode($groupId));
exit;
