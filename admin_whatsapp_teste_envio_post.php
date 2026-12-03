<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('admin.settings.manage');

$back = static function (string $type, string $msg, string $qs = ''): void {
    flash_set($type, $msg);
    header('Location: /admin_whatsapp_teste_envio.php' . $qs);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $back('error', 'Use os botões da tela.');
}

$action = (string)($_POST['action'] ?? '');
$id = (int)($_POST['id'] ?? 0);

try {
    switch ($action) {
        case 'save':
            $r = wa_test_save($_POST, (int)(auth_user_id() ?? 0));
            if (!$r['ok']) {
                $back('error', $r['error'], $id > 0 ? '?id=' . $id : '?novo=1');
            }
            audit_log('update', 'wa_test_schedules', (string)$r['id'], null, ['acao' => $id > 0 ? 'editada' : 'criada']);
            $row = wa_test_schedule($r['id']);
            $back('success', $id > 0 ? 'Programação salva.' : ('Programação criada.' . (!empty($row['active']) ? ' O primeiro envio sai na próxima rodada do cron (até 1 minuto).' : '')));
            break;

        case 'pause':
        case 'resume':
            if (wa_test_schedule($id) === null) {
                $back('error', 'Programação não encontrada.');
            }
            wa_test_set_active($id, $action === 'resume');
            $back('success', $action === 'resume' ? 'Programação ligada: o próximo envio sai na próxima rodada do cron (até 1 minuto).' : 'Programação desligada.');
            break;

        case 'send_now':
            $row = wa_test_schedule($id);
            if ($row === null) {
                $back('error', 'Programação não encontrada.');
            }
            @set_time_limit(120);
            $r = wa_test_run_schedule($row);
            $back($r['failed'] > 0 && $r['sent'] === 0 ? 'error' : 'success', 'Enviar agora: ' . $r['summary']);
            break;

        case 'delete':
            wa_test_delete($id);
            audit_log('delete', 'wa_test_schedules', (string)$id, null, null);
            $back('success', 'Programação excluída.');
            break;
    }
} catch (Throwable $e) {
    error_log('[WA_TEST] ' . $action . ': ' . $e->getMessage());
    $back('error', 'Não foi possível concluir: ' . $e->getMessage());
}

$back('error', 'Ação inválida.');
