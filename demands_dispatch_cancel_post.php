<?php

declare(strict_types=1);

/** POST run_id: cancela uma captação em andamento (botão do popup de acompanhamento). */

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('demands.manage');

header('Content-Type: application/json; charset=utf-8');
$out = static function (bool $ok, string $error = ''): void {
    echo json_encode(['ok' => $ok, 'error' => $error], JSON_UNESCAPED_UNICODE);
    exit;
};
// O cabeçalho só é enviado pelas nossas telas (outro site não consegue mandar).
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
    $out(false, 'Use o botão Cancelar do aviso de captação.');
}

try {
    demand_dispatch_ensure_run_columns();
    $st = db()->prepare('SELECT * FROM demand_dispatch_runs WHERE id = ?');
    $st->execute([(int)($_POST['run_id'] ?? 0)]);
    $run = $st->fetch(PDO::FETCH_ASSOC);
    if (!$run) {
        $out(false, 'Captação não encontrada.');
    }
    $uid = (int)auth_user_id();
    if ((int)($run['created_by_user_id'] ?? 0) !== $uid && !rbac_user_can($uid, 'admin.settings.manage')) {
        $out(false, 'Só quem iniciou a captação (ou um administrador) pode cancelar.');
    }
    $why = demand_dispatch_cancel_run($run, (string)(auth_user()['name'] ?? ('usuário #' . $uid)));
    if ($why !== '') {
        $out(false, $why);
    }
    audit_log('update', 'demand_dispatch_runs', (string)$run['id'], ['status' => (string)$run['status']], ['status' => 'cancelada', 'demand_id' => (int)$run['demand_id']]);
    $out(true);
} catch (Throwable $e) {
    error_log('[DISPATCH] cancelar: ' . $e->getMessage());
    $out(false, 'Não foi possível cancelar agora. Tente de novo.');
}
