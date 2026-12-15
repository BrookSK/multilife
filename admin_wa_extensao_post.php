<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('admin.settings.manage');

$back = static function (string $type, string $msg, string $qs = ''): void {
    flash_set($type, $msg);
    header('Location: /admin_wa_extensao.php' . $qs);
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $back('error', 'Use os botões da tela.');
}
wa_ext_ensure_schema();
$action = (string)($_POST['action'] ?? '');

try {
    if ($action === 'mode') {
        $mode = (string)($_POST['mode'] ?? 'gowa') === 'extensao' ? 'extensao' : 'gowa';
        wa_ext_setting_save('captacao.groups_via', $mode);
        audit_log('update', 'admin_settings', 'captacao.groups_via', null, ['value' => $mode]);
        $back('success', $mode === 'extensao'
            ? 'Pronto: a captação em grupo agora sai pela extensão do WhatsApp. Confira se a URL e o token estão na extensão.'
            : 'Pronto: a captação em grupo voltou a sair pela GOWA.');
    }
    if ($action === 'limits') {
        wa_ext_limits_save(is_array($_POST['lim'] ?? null) ? $_POST['lim'] : []);
        audit_log('update', 'admin_settings', 'wa_extension.limit', null, wa_ext_limits());
        $back('success', 'Limites salvos. Valem a partir da próxima captação entregue à extensão.');
    }
    if ($action === 'default_phone') {
        $ph = (string)($_POST['phone'] ?? '') !== '' ? wa_ext_device_phone_for((string)$_POST['phone']) : '';
        if ($ph === '' && (string)($_POST['phone'] ?? '') !== '') {
            $back('error', 'Esse número ainda não falou com o sistema.');
        }
        $old = wa_ext_default_phone();
        wa_ext_setting_save('captacao.ext_default_phone', $ph);
        audit_log('update', 'admin_settings', 'captacao.ext_default_phone', ['value' => $old], ['value' => $ph]);
        $back('success', $ph !== '' ? 'Pronto: ' . $ph . ' é a extensão padrão.' : 'Pronto: não há mais extensão padrão.');
    }
    if ($action === 'release') {
        $ph = wa_ext_phone((string)($_POST['phone'] ?? ''));
        if ($ph === '') {
            $back('error', 'Número inválido.');
        }
        $who = (string)(auth_user()['name'] ?? ('usuário #' . (int)auth_user_id()));
        wa_ext_device_release($ph, $who);
        audit_log('update', 'wa_extension_devices', $ph, ['suspenso' => true], ['suspenso' => false]);
        $back('success', 'Número ' . $ph . ' liberado. Ele volta ' . (wa_ext_warmup_on() ? 'com aquecimento e ' : '') . 'com o intervalo mínimo antes da próxima captação.');
    }
    if ($action === 'token') {
        wa_ext_token_regenerate();
        audit_log('update', 'admin_settings', 'wa_extension.token', null, ['regenerado' => true]);
        $back('success', 'Token novo gerado. Cole o token novo na extensão (⚙ → Configurar URL e token).');
    }
    if ($action === 'sim') {
        $taskId = trim((string)($_POST['task_id'] ?? ''));
        $r = wa_ext_simulate((string)($_POST['sim_action'] ?? ''), $taskId, [
            'phone' => (string)($_POST['phone'] ?? ''),
            'reactor' => (string)($_POST['reactor'] ?? ''),
            'push_name' => (string)($_POST['push_name'] ?? ''),
            'emoji' => (string)($_POST['emoji'] ?? ''),
        ]);
        $back('success', 'Teste: ' . $r, '?sim=' . rawurlencode($taskId) . '#sim');
    }
} catch (Throwable $e) {
    error_log('[WA_EXT] tela: ' . $e->getMessage());
    $back('error', 'Não foi possível concluir: ' . $e->getMessage(), isset($taskId) ? '?sim=' . rawurlencode((string)$taskId) . '#sim' : '');
}
$back('error', 'Ação inválida.');
