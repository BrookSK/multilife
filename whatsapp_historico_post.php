<?php

declare(strict_types=1);

/** Ações da tela "Trazer histórico do WhatsApp" (JSON): start, step, cancel. */

ob_start();
require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('chat.manage');

$reply = static function (array $data): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $reply(['ok' => false, 'error' => 'Use os botões da tela.']);
}

$userId = (int)(auth_user_id() ?? 0);
$action = (string)($_POST['action'] ?? '');
$instance = trim((string)($_POST['instance'] ?? ''));
$id = (int)($_POST['id'] ?? 0);

// Só os WhatsApps que o usuário vê no Chat ao Vivo
if ($instance === '' || !isset(wa_hist_user_instances($userId)[$instance])) {
    $reply(['ok' => false, 'error' => 'Você não tem acesso a este WhatsApp.']);
}
@set_time_limit(90);
@ignore_user_abort(true);

try {
    if ($action === 'peek') {
        $why = wa_hist_unsupported_reason($instance);
        if ($why !== '') {
            $reply(['ok' => false, 'error' => $why]);
        }
        $p = wa_hist_peek($instance, (string)($_POST['chat'] ?? ''), 15);
        // Nada do lado do WhatsApp: explica por quê (versão do GOWA, conexão, conversas guardadas)
        $diag = (!$p['ok'] || !$p['api']) && wa_instance_provider($instance) === 'gowa' ? wa_hist_gowa_diag($instance) : null;
        $reply($p['ok'] ? ['ok' => true, 'peek' => $p, 'diag' => $diag] : ['ok' => false, 'error' => $p['error'], 'diag' => $diag]);
    }
    if ($action === 'start') {
        $only = trim((string)($_POST['chat'] ?? ''));
        if ($only !== '' && !preg_match('~^[0-9]{5,25}@(s\.whatsapp\.net|g\.us|lid)$~', $only)) {
            $reply(['ok' => false, 'error' => 'Conversa inválida.']);
        }
        $r = wa_hist_start($instance, (int)($_POST['days'] ?? 7), (string)($_POST['groups'] ?? '1') === '1', $userId, (string)($_POST['phone'] ?? '1') === '1', $only);
        if (!$r['ok']) {
            $reply(['ok' => false, 'error' => $r['error']]);
        }
        $job = wa_hist_get($r['id']);
        $reply(['ok' => true, 'reused' => $r['reused'], 'job' => $job ? wa_hist_view($job) : null]);
    }

    $job = wa_hist_get($id);
    if ($job === null || (string)$job['instance_name'] !== $instance) {
        $reply(['ok' => false, 'error' => 'Sincronização não encontrada.']);
    }
    if ($action === 'step') {
        $job = wa_hist_step($id, 20) ?? $job;
        $reply(['ok' => true, 'job' => wa_hist_view($job)]);
    }
    if ($action === 'cancel') {
        wa_hist_cancel($id);
        $reply(['ok' => true, 'job' => wa_hist_view(wa_hist_get($id) ?? $job)]);
    }
} catch (Throwable $e) {
    error_log('[WA_HIST] ' . $action . ': ' . $e->getMessage());
    $reply(['ok' => false, 'error' => 'Não foi possível concluir: ' . $e->getMessage()]);
}

$reply(['ok' => false, 'error' => 'Ação inválida.']);
