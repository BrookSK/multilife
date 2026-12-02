<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('admin.settings.manage');

$action = (string)($_POST['action'] ?? 'save');

// Pausar / retomar os envios (as mensagens continuam chegando e esperam na fila)
if ($action === 'pause' || $action === 'resume') {
    admin_settings_set_many(['zoho_billing.paused' => $action === 'pause' ? '1' : '0'], auth_user_id());
    audit_log('update', 'admin_settings', 'zoho_billing.paused', null, ['paused' => $action === 'pause']);
    flash_set('success', $action === 'pause'
        ? 'Envios do Zoho PAUSADOS. Os formulários continuam chegando e esperam na fila; saem quando você retomar.'
        : 'Envios do Zoho retomados. A fila sai aos poucos, respeitando o intervalo e o horário permitido.');
    header('Location: /admin_zoho_billing.php#envios');
    exit;
}

// Mensagens que desistiram (ex.: número bloqueado): voltam para a fila protegida
if ($action === 'requeue_failed') {
    $n = zoho_billing_requeue_failed();
    audit_log('update', 'integration_jobs', null, null, ['action' => 'zoho_requeue_failed', 'count' => $n]);
    flash_set('success', $n > 0
        ? $n . ' mensagem(ns) não enviada(s) voltaram para a fila. Saem uma por vez, respeitando o intervalo e o horário permitido.'
        : 'Nenhuma mensagem não enviada para reenviar.');
    header('Location: /admin_zoho_billing.php#envios');
    exit;
}

$webhookToken = trim((string)($_POST['webhook_token'] ?? ''));
$testMode = isset($_POST['test_mode']) && (string)$_POST['test_mode'] === '1' ? '1' : '0';
$testPhone = trim((string)($_POST['test_phone'] ?? ''));
$template = trim((string)($_POST['template'] ?? ''));
$preferredInstance = trim((string)($_POST['preferred_instance'] ?? 'financeiro'));

// Proteção do número (ver app/zoho_billing.php)
$minInterval = max(ZOHO_BILLING_MIN_INTERVAL_FLOOR, min(3600, (int)($_POST['min_interval_seconds'] ?? 90)));
$hourStart = max(0, min(23, (int)($_POST['send_hour_start'] ?? 8)));
$hourEnd = max(1, min(24, (int)($_POST['send_hour_end'] ?? 20)));
if ($hourEnd <= $hourStart) {
    flash_set('error', 'O horário final precisa ser depois do horário inicial. Nada foi salvo.');
    header('Location: /admin_zoho_billing.php');
    exit;
}
$dailyLimit = max(1, min(2000, (int)($_POST['daily_limit'] ?? 100)));

$settings = [
    'zoho_billing.webhook_token' => $webhookToken,
    'zoho_billing.test_mode' => $testMode,
    'zoho_billing.test_phone' => $testPhone,
    'zoho_billing.min_interval_seconds' => (string)$minInterval,
    'zoho_billing.send_hour_start' => (string)$hourStart,
    'zoho_billing.send_hour_end' => (string)$hourEnd,
    'zoho_billing.daily_limit' => (string)$dailyLimit,
    'zoho_billing.preferred_instance' => $preferredInstance,
    'zoho_billing.template' => $template,
];

$db = db();
$db->beginTransaction();
try {
    admin_settings_set_many($settings, auth_user_id());
    audit_log('update', 'admin_settings', null, null, ['scope' => 'zoho_billing', 'count' => count($settings)]);
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    throw $e;
}

flash_set('success', 'Configurações do Zoho Faturamento salvas.');
header('Location: /admin_zoho_billing.php');
exit;
