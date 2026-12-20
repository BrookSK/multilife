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
    if ($action === 'reset') {
        $n = cap_auto_reset_history();
        audit_log('delete', 'cap_auto_campaigns', 'todas', null, ['automacoes' => $n]);
        $back('success', 'Histórico zerado: ' . $n . ' automação(ões) apagada(s) e as captações delas que estavam na fila foram canceladas. Os cards e grupos continuam.', '?novo=1');
    }
    if ($action === 'limpar_pendentes') {
        @set_time_limit(120);
        $r = cap_auto_seed_cancel_pending(auth_user_id() !== null ? (int)auth_user_id() : null);
        audit_log('update', 'demands', 'cards de teste pendentes', null, ['cancelados' => $r['cards'], 'especialidades' => $r['subs'], 'fila_pulada' => $r['items']]);
        $back('success', $r['cards'] === 0 && $r['subs'] === 0
            ? 'Nenhum card de teste aguardando captação.'
            : $r['cards'] . ' card(s) de teste cancelado(s)' . ($r['subs'] > 0 ? ', ' . $r['subs'] . ' especialidade(s) pendente(s) de multidisciplinar' : '')
                . ($r['items'] > 0 ? '; ' . $r['items'] . ' captação(ões) na fila de automação foram puladas' : '') . '. Cards em captação e os grupos não mudam.', '?novo=1');
    }
    if ($action === 'seed') {
        @set_time_limit(120);
        $mode = (string)($_POST['seed_mode'] ?? (!empty($_POST['only_existing']) ? 'existing' : 'random'));
        $mode = in_array($mode, ['random', 'existing', 'alternate'], true) ? $mode : 'random';
        $onlyExisting = $mode === 'existing';
        $r = cap_auto_seed_cards((int)($_POST['single'] ?? 0), (int)($_POST['multi'] ?? 0), $mode);
        if ($r['error'] !== '') {
            $back('error', $r['error'], '?novo=1');
        }
        if ($r['created'] === 0) {
            $back('error', 'Informe quantos cards criar.', '?novo=1');
        }
        audit_log('create', 'demands', 'cards de teste', null, ['cards' => $r['created'], 'especialidades_multi' => $r['subs']]);
        $back('success', $r['created'] . ' card(s) de teste criados (' . $r['first'] . ' até ' . $r['last'] . ').'
            . ($r['subs'] > 0 ? ' ' . $r['subs'] . ' especialidade(s) nos multidisciplinares.' : '')
            . ($onlyExisting ? ' Todos nos ' . $r['groups'] . ' grupo(s) que já existem (nenhum grupo novo).' : '')
            . ($mode === 'alternate' ? ' Alternados: ' . $r['new_groups'] . ' card(s) em local sem grupo (cada um cria um grupo novo) e o resto nos '
                . $r['groups'] . ' grupo(s) que já existem.' . ($r['new_groups'] * 2 < $r['created'] ? ' Os locais sem grupo acabaram antes: do card ' . ($r['new_groups'] * 2 + 1) . ' em diante é tudo em grupo existente.' : '') : '')
            . ' Agora crie a automação abaixo com o filtro "' . CAP_AUTO_SEED_PREFIX . '".', '?novo=1&filtro=' . rawurlencode(CAP_AUTO_SEED_PREFIX));
    }
    if ($action === 'create') {
        $r = cap_auto_create($_POST, (int)(auth_user_id() ?? 0));
        if (!$r['ok']) {
            $back('error', $r['error'], '?novo=1');
        }
        audit_log('create', 'cap_auto_campaigns', (string)$r['id'], null, ['captacoes' => $r['count']]);
        $back('success', 'Automação criada com ' . $r['count'] . ' captação(ões).' . (!empty($_POST['start']) ? ' A primeira sai no próximo minuto (cron).' : ' Clique em "Começar" quando quiser.'), '?id=' . $r['id']);
    }
    if ($action === 'ritmo') {
        wa_ext_ensure_schema();
        $below = wa_ext_pace_save(is_array($_POST['lim'] ?? null) ? $_POST['lim'] : []);
        $saved = array_intersect_key(wa_ext_limits(), array_flip(WA_EXT_PACE_KEYS));
        audit_log('update', 'admin_settings', 'wa_extension.limit (ritmo)', null, $saved);
        $txt = 'Ritmo salvo: grupos novos a cada ' . $saved['gap_min_sec'] . ' a ' . $saved['gap_max_sec'] . ' s; pausa entre tarefas de '
            . $saved['task_gap_min_sec'] . ' a ' . $saved['task_gap_max_sec'] . ' s. Vale a partir da próxima captação entregue à extensão.';
        $back($below ? 'error' : 'success', $below ? $txt . ' ATENÇÃO: abaixo do recomendado (' . implode('; ', $below) . '). Risco de o WhatsApp restringir o número.' : $txt, $id > 0 ? '?id=' . $id : '');
    }
    $c = cap_auto_campaign($id);
    if ($c === null) {
        $back('error', 'Automação não encontrada.');
    }
    if (in_array($action, ['pausar', 'retomar', 'parar'], true)) {
        cap_auto_set_status($id, $action);
        $after = $action === 'parar' ? (cap_auto_campaign($id)['last_message'] ?? '') : '';
        $msg = ['pausar' => 'Automação pausada.', 'retomar' => 'Automação rodando: a próxima captação sai no próximo minuto.',
            'parar' => 'Automação encerrada. ' . (string)$after][$action];
        $back('success', $msg, '?id=' . $id);
    }
    if ($action === 'horario_livre' || $action === 'horario_comercial') {
        $on = $action === 'horario_livre';
        cap_auto_set_any_hour($id, $on);
        audit_log('update', 'cap_auto_campaigns', (string)$id, null, ['fora_do_horario' => $on]);
        $back('success', $on
            ? 'Pronto: as captações desta automação (inclusive as que já estão na fila) saem fora do horário de envio. Pausas, intervalos e tetos continuam valendo. Para testar à noite, ajuste também o horário na extensão (⚙ → Limites e ritmo).'
            : 'Pronto: esta automação volta a respeitar o horário de envio.', '?id=' . $id);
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
