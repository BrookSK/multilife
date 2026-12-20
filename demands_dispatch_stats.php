<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('demands.manage');
session_release(); // consultado a cada 20 s pelo painel "Captações de hoje"

header('Content-Type: application/json; charset=utf-8');

/** Contagem do dia das captações (app/dispatch_stats.php). Só leitura. */
echo json_encode(dispatch_stats_today((int)(auth_user_id() ?? 0)), JSON_UNESCAPED_UNICODE);
