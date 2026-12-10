<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('admin.settings.manage');

$back = static function (string $type, string $msg, string $qs = ''): void {
    flash_set($type, $msg);
    header('Location: /admin_captacao_automatica.php' . $qs);
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $back('error', 'Use os botões da tela.');
}

$action = (string)($_POST['action'] ?? '');
$id = (int)($_POST['id'] ?? 0);

try {
    if ($action === 'create') {
        $r = cap_auto_create($_POST, (int)(auth_user_id() ?? 0));
        if (!$r['ok']) {
            $back('error', $r['error'], '?novo=1');
        }
        audit_log('create', 'cap_auto_campaigns', (string)$r['id'], null, ['captacoes' => $r['count']]);
        $back('success', 'Automação criada com ' . $r['count'] . ' captação(ões).' . (!empty($_POST['start']) ? ' A primeira sai no próximo minuto (cron).' : ' Clique em "Começar" quando quiser.'), '?id=' . $r['id']);
    }
    $c = cap_auto_campaign($id);
    if ($c === null) {
        $back('error', 'Automação não encontrada.');
    }
    if (in_array($action, ['pausar', 'retomar', 'parar'], true)) {
        cap_auto_set_status($id, $action);
        $msg = ['pausar' => 'Automação pausada.', 'retomar' => 'Automação rodando: a próxima captação sai no próximo minuto.', 'parar' => 'Automação encerrada.'][$action];
        $back('success', $msg, '?id=' . $id);
    }
    if ($action === 'agora') {
        if ((string)$c['status'] !== 'rodando') {
            $back('error', 'Comece a automação primeiro.', '?id=' . $id);
        }
        @set_time_limit(120);
        $r = cap_auto_run_next($c);
        $back('success', $r === 'concluida' ? 'Não há mais captações na fila.' : ($r === 'aguardando' ? 'A captação anterior ainda está esperando a extensão do WhatsApp pegar. A próxima sai depois dela.' : ($r === 'pulados' ? 'Os próximos cards foram pulados (veja o motivo na lista).' : $r)), '?id=' . $id);
    }
} catch (Throwable $e) {
    error_log('[CAP_AUTO] ' . $action . ': ' . $e->getMessage());
    $back('error', 'Não foi possível concluir: ' . $e->getMessage(), $id > 0 ? '?id=' . $id : '');
}
$back('error', 'Ação inválida.');
