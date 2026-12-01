<?php

declare(strict_types=1);

/**
 * API oficial: convida para o grupo todos os profissionais compatíveis
 * (especialidade + cidade/UF + zona do grupo) que ainda não foram convidados.
 * Cada um recebe o link da parte do grupo com vaga (até 8 por parte).
 */

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_any_permission(['whatsapp_groups.manage', 'demands.manage', 'admin.settings.manage']);

$groupId = trim((string)($_POST['group_id'] ?? ''));
$back = '/chat_manage_group.php?id=' . urlencode($groupId);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $groupId === '' || !str_ends_with($groupId, '@g.us')) {
    flash_set('error', 'Grupo não informado.');
    header('Location: ' . ($groupId !== '' ? $back : '/chat_web.php'));
    exit;
}
if (!function_exists('wa_groups_is_cloud') || !wa_groups_is_cloud()) {
    flash_set('error', 'Esta opção é só para grupos pela API oficial do WhatsApp.');
    header('Location: ' . $back);
    exit;
}

$_userInst = whatsapp_get_user_instance((int)auth_user_id());
try {
    $r = wa_cgl_invite_compatible($groupId, 'manual', 0, $_userInst ? (string)$_userInst['instance_name'] : '');
    if (!$r['ok']) {
        flash_set('error', $r['error']);
    } elseif ($r['total'] === 0) {
        flash_set('error', 'Nenhum profissional compatível com a especialidade e a cidade/zona deste grupo.');
    } else {
        $x = $r['result'];
        $why = wa_cgl_reasons_text($x['reasons']);
        $msg = $r['total'] . ' profissional(is) compatível(is): ' . $x['sent'] . ' convite(s) enviado(s)'
            . ($why !== '' ? '; não convidados: ' . $why : '')
            . ($x['parts_created'] ? '; ' . $x['parts_created'] . ' parte(s) nova(s) do grupo criada(s) na Meta' : '') . '.';
        if ($x['failed']) {
            $msg .= ' ' . count($x['failed']) . ' com erro: ' . (string)$x['failed'][0]['error'];
        }
        flash_set($x['sent'] === 0 && $x['failed'] ? 'error' : 'success', $msg);
        audit_log('update', 'chat_groups', $groupId, null, ['action' => 'invite_compatible', 'sent' => $x['sent'], 'parts_created' => $x['parts_created']]);
    }
} catch (Throwable $e) {
    error_log('[INVITE_COMPATIBLE] ' . $e->getMessage());
    flash_set('error', 'Erro ao enviar os convites: ' . $e->getMessage());
}
header('Location: ' . $back);
exit;
