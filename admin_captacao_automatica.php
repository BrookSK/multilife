<?php

declare(strict_types=1);

/**
 * Captação automática (teste de grupos em massa) e acompanhamento:
 * cada card captado, grupo criado ou não, mensagem enviada/confirmada e reações.
 * Regras em app/captacao_auto.php.
 */

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('admin.settings.manage');

cap_auto_ensure_schema();
$campaigns = cap_auto_campaigns(20);
$selId = (int)($_GET['id'] ?? 0);
if ($selId <= 0 && $campaigns && !isset($_GET['novo'])) {
    $selId = (int)$campaigns[0]['id'];
}
$camp = $selId > 0 ? cap_auto_campaign($selId) : null;
$report = $camp ? cap_auto_report((int)$camp['id']) : null;
$showForm = $camp === null || isset($_GET['novo']);
// Cards criados por esta tela ("[TESTE EXT ...]") são o filtro padrão quando existem.
$extSeedLeft = (int)(function () {
    $st = db()->prepare("SELECT COUNT(*) FROM demands WHERE title LIKE ? AND status = 'aguardando_captacao'");
    $st->execute([CAP_AUTO_SEED_PREFIX . ' %']);
    return $st->fetchColumn();
})();
$defaultFilter = $extSeedLeft > 0 ? CAP_AUTO_SEED_PREFIX : '[TESTE';
// Extensão (número) deste teste: a escolhida na tela, a deste computador ou a padrão.
$extChoices = wa_ext_enabled() && wa_ext_ensure_schema() ? wa_ext_choices() : ['phone' => '', 'how' => '', 'devices' => []];
$extPhone = wa_ext_device_phone_for((string)($_GET['numero'] ?? '')) ?: ($extChoices['phone'] ?: wa_ext_default_phone());
if ($extPhone === '' && $extChoices['devices']) {
    $extPhone = (string)$extChoices['devices'][0]['phone'];
}
$extQs = $extPhone !== '' ? '&numero=' . $extPhone : '';
$extHidden = $extPhone !== '' ? '<input type="hidden" name="sender_phone" value="' . h($extPhone) . '">' : '';
$seedGroups = cap_auto_seed_group_targets($extPhone);
$seedNewGroups = cap_auto_seed_new_group_targets($extPhone);
$seedPending = cap_auto_seed_pending_count();
$seedTestMode = (string)admin_setting_get('feature.captacao_test_mode', '0') === '1';
$preview = $showForm ? cap_auto_candidates((string)($_GET['filtro'] ?? $defaultFilter), true, CAP_AUTO_MAX_ITEMS) : [];

$fmt = static fn(int $ts): string => $ts > 0 ? (date('d/m') === date('d/m', $ts) ? date('H:i:s', $ts) : date('d/m H:i', $ts)) : '—';
$num = static fn(string $jid): string => (string)preg_replace('/[:@].*$/', '', $jid);
$campStatus = ['rodando' => ['Rodando', 'caWait'], 'pausada' => ['Pausada', 'caGray'], 'concluida' => ['Concluída', 'caOk'], 'parada' => ['Parada', 'caBad']];

view_header('Captação automática');

echo '<style>
.caMuted{font-size:13px;color:hsl(var(--muted-foreground));line-height:1.5}
.caRow{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.caGrid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px}
.caTag{display:inline-block;font-size:11px;font-weight:700;border-radius:999px;padding:2px 8px;white-space:nowrap}
.caOk{background:#dcfce7;color:#166534}.caBad{background:#fee2e2;color:#991b1b}.caWait{background:#fef9c3;color:#854d0e}.caGray{background:#f1f5f9;color:#475569}.caBlue{background:#dbeafe;color:#1e40af}
.caNums{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px}
.caNum{border:1px solid hsl(var(--border));border-radius:10px;padding:10px}
.caNum b{display:block;font-size:22px;line-height:1.1}
.caNum span{font-size:12px;color:hsl(var(--muted-foreground))}
.caCheck{display:flex !important;flex-direction:row !important;gap:8px;align-items:center;font-weight:600 !important}
.caCheck input{width:18px !important;height:18px;flex:0 0 18px;margin:0 !important}
.caTable{width:100%;border-collapse:collapse;font-size:13px}
.caTable th{text-align:left;font-size:12px;color:hsl(var(--muted-foreground));padding:8px 6px;border-bottom:1px solid hsl(var(--border));white-space:nowrap}
.caTable td{padding:8px 6px;border-bottom:1px solid hsl(var(--border));vertical-align:top;overflow-wrap:anywhere}
.caTable td.caPos{white-space:nowrap;overflow-wrap:normal}
.caSmall{font-size:12px;color:hsl(var(--muted-foreground));margin-top:2px;overflow-wrap:anywhere}
.caWarn{background:#fee2e2}
.caForms form{margin:0}
.caSeedOnly{flex-basis:100%;margin-top:2px}
@media (max-width:760px){
  .caTable thead{display:none}
  .caTable,.caTable tbody,.caTable tr,.caTable td{display:block;width:100%}
  .caTable tr{border:1px solid hsl(var(--border));border-radius:10px;margin-bottom:10px;padding:6px}
  .caTable td{border:none;padding:4px 6px}
  .caTable td[data-l]::before{content:attr(data-l) ": ";font-weight:700;color:hsl(var(--muted-foreground));font-size:12px}
}
</style>';

echo '<div class="grid">';
echo '<section class="card col12"><div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:flex-end">';
echo '<div style="min-width:0"><div style="font-size:22px;font-weight:900">Captação automática (teste de grupos)</div>';
echo '<div class="caMuted" style="max-width:820px;margin-top:6px">Faz sozinho o clique em <strong>Realizar Captação</strong> de cada card, um de cada vez, esperando os minutos que você escolher entre uma e outra. '
    . 'Card com várias especialidades vira uma captação por especialidade, igual ao "Captar esta". Abaixo você acompanha cada captação: se criou o grupo, se a mensagem chegou e as reações. '
    . 'Quem dispara é o cron que roda a cada minuto, então a tela pode ficar fechada.</div></div>';
echo '<div class="caRow"><a class="btn" href="/demands_list.php">← Captação</a>';
if (!$showForm) {
    echo '<a class="btn btnPrimary" href="/admin_captacao_automatica.php?novo=1">+ Nova automação</a>';
}
echo '</div></div></section>';

// ---------- Extensão do WhatsApp deste teste ----------
if ($showForm && $extChoices['devices']) {
    echo '<section class="card col12"><form method="get" action="/admin_captacao_automatica.php"><input type="hidden" name="novo" value="1">'
        . (isset($_GET['filtro']) ? '<input type="hidden" name="filtro" value="' . h((string)$_GET['filtro']) . '">' : '')
        . '<label style="max-width:420px">WhatsApp (extensão) deste teste<select name="numero" onchange="this.form.submit()">';
    foreach ($extChoices['devices'] as $x) {
        echo '<option value="' . h($x['phone']) . '"' . ($x['phone'] === $extPhone ? ' selected' : '') . '>' . h($x['phone'])
            . ' · ' . ($x['suspended'] ? 'suspenso' : ($x['online'] ? 'online' : 'offline')) . ($x['current'] ? ' · deste computador' : '') . ($x['default'] ? ' · padrão' : '') . '</option>';
    }
    echo '</select></label></form><div class="caMuted" style="margin-top:8px">Vale para os cards de teste e para a automação criados abaixo. Os números da equipe dividem os mesmos grupos: '
        . 'cada captação coloca todos como administradores. Se este número ainda não for admin do grupo, o que criou envia da primeira vez e coloca este.</div></section>';
}

// ---------- Preparar um teste novo ----------
echo '<section class="card col12"><div style="font-weight:800;font-size:16px;margin-bottom:4px">Preparar um teste novo</div>';
echo '<div class="caMuted" style="margin-bottom:12px">Zerar o histórico apaga só as automações e o acompanhamento desta tela. Os cards, grupos, reações e a Lista de Espera continuam. '
    . 'Os cards novos entram como "Aguardando Captação" no Rio de Janeiro (Centro, Zona Sul, Zona Norte e Zona Oeste), com o título "' . h(CAP_AUTO_SEED_PREFIX) . ' 001]…", '
    . 'sem Enfermagem / Técnico de Enfermagem na Zona Sul. Agora há ' . $extSeedLeft . ' card(s) ' . h(CAP_AUTO_SEED_PREFIX) . ' esperando captação.</div>';
echo '<div class="caRow caForms" style="align-items:flex-end">';
echo '<form method="post" action="/admin_captacao_automatica_post.php" onsubmit="return confirm(\'Zerar o histórico? Todas as automações e o acompanhamento delas serão apagados (as que estão rodando param). Os cards e grupos ficam.\')">'
    . '<input type="hidden" name="action" value="reset"><button class="btn" type="submit">🧹 Zerar o histórico das automações</button></form>';
echo '<form method="post" action="/admin_captacao_automatica_post.php" onsubmit="return confirm(\'Cancelar os ' . $seedPending[0] . ' card(s) de teste que ainda estão Aguardando Captação? Cards em captação e grupos não mudam.\')">'
    . '<input type="hidden" name="action" value="limpar_pendentes"><button class="btn" type="submit"' . ($seedPending[0] + $seedPending[1] > 0 ? '' : ' disabled') . '>🗑 Limpar cards de teste pendentes ('
    . $seedPending[0] . ')</button></form>';
echo '<form method="post" action="/admin_captacao_automatica_post.php" class="caRow" style="align-items:flex-end" onsubmit="return confirm(\'Criar os cards de teste agora?\')">'
    . '<input type="hidden" name="action" value="seed">' . $extHidden
    . '<label style="max-width:170px">Cards com 1 especialidade<input type="number" name="single" min="0" max="' . CAP_AUTO_MAX_ITEMS . '" value="20"></label>'
    . '<label style="max-width:170px">Multidisciplinares<input type="number" name="multi" min="0" max="' . CAP_AUTO_MAX_ITEMS . '" value="20"></label>'
    . '<button class="btn btnPrimary" type="submit">➕ Criar cards de teste</button>'
    . '<label class="caCheck caSeedOnly"><input type="radio" name="seed_mode" value="existing"' . ($seedGroups ? ' checked' : ' disabled') . '> Só nos grupos que já existem (não cria grupo novo)</label>'
    . '<label class="caCheck caSeedOnly"><input type="radio" name="seed_mode" value="alternate"' . ($seedGroups && $seedNewGroups ? '' : ' disabled') . '> Alternar: grupo que já existe, grupo novo, grupo que já existe… ('
    . count($seedNewGroups) . ' local(is) sem grupo com profissional' . ($seedTestMode ? ' de teste' : '') . ')</label>'
    . '<label class="caCheck caSeedOnly"><input type="radio" name="seed_mode" value="random"' . ($seedGroups ? '' : ' checked') . '> Espalhar pelo Rio (4 zonas, sem escolher grupo)</label></form>';
echo '</div>';
if ($seedNewGroups) {
    $nNames = array_map(static fn($t) => $t['specialty'] . ' - ' . $t['city'] . '/' . $t['state'] . ($t['zone'] ? ' - ' . $t['zone'] : ''), $seedNewGroups);
    echo '<div class="caSmall" style="margin-top:8px">Alternar: os cards ímpares vão para os grupos que já existem e os pares para um local sem grupo (a extensão cria o grupo). '
        . 'Cada local sem grupo vira 1 grupo novo; quando eles acabam, o resto vai para os grupos que já existem. O teto diário de grupos da extensão, se ligado, continua valendo. '
        . 'Locais sem grupo: ' . h(implode(' · ', array_slice($nNames, 0, 15))) . (count($nNames) > 15 ? ' · …' : '') . '.</div>';
}
if ($seedGroups) {
    $gNames = array_map(static fn($g) => $g['name'], $seedGroups);
    echo '<div class="caSmall" style="margin-top:8px">Marcado: os cards usam só a especialidade e o local de ' . count($seedGroups) . ' grupo(s) que já existem, '
        . 'de número conectado à extensão: ' . h(implode(' · ', array_slice($gNames, 0, 12))) . (count($gNames) > 12 ? ' · …' : '') . '. '
        . 'Multidisciplinar só junta especialidades que têm grupo no mesmo local.</div>';
} else {
    echo '<div class="caSmall" style="margin-top:8px">"Só nos grupos que já existem" fica disponível quando houver grupo criado pela extensão de um número conectado (últimos 2 dias).</div>';
}
echo '</section>';

// ---------- Nova automação ----------
if ($showForm) {
    $filtro = (string)($_GET['filtro'] ?? $defaultFilter);
    $multi = count(array_filter($preview, static fn($p) => $p['sub_request_id'] > 0));
    $cards = count(array_unique(array_column($preview, 'demand_id')));
    echo '<section class="card col12"><div style="font-weight:800;font-size:16px;margin-bottom:10px">Nova automação</div>';
    echo '<form method="post" action="/admin_captacao_automatica_post.php" style="display:grid;gap:14px"><input type="hidden" name="action" value="create">' . $extHidden;
    echo '<div class="caGrid">';
    echo '<label>Cards com este texto no título<input name="title_filter" value="' . h($filtro) . '" required>'
        . '<span class="helpText">Só cards "Aguardando Captação". Agora: ' . $cards . ' card(s), ' . count($preview) . ' captação(ões) (' . $multi . ' de multidisciplinares). '
        . '<a href="?novo=1&filtro=' . h(rawurlencode($filtro) . $extQs) . '" onclick="this.href=\'?novo=1' . h($extQs) . '&filtro=\'+encodeURIComponent(this.closest(\'form\').title_filter.value)">Contar de novo</a></span></label>';
    echo '<label>Minutos entre uma captação e a próxima<input name="intervals" value="' . h(CAP_AUTO_DEFAULT_INTERVALS) . '" required>'
        . '<span class="helpText">Separados por vírgula, de 1 a 240. Ex.: 5, 10, 3, 2, 7.</span></label>';
    echo '<label>Usar os intervalos<select name="interval_mode"><option value="sequencia">Na ordem (5, 10, 3, 2, 7, 5, 10...)</option><option value="aleatorio">Sorteando um da lista a cada vez</option></select></label>';
    echo '<label>Máximo de captações<input type="number" name="max_items" min="1" max="' . CAP_AUTO_MAX_ITEMS . '" value="' . CAP_AUTO_MAX_ITEMS . '"></label>';
    echo '<label>Nome (opcional)<input name="name" maxlength="120" placeholder="Ex.: Teste GOWA grupos 07/12"></label>';
    echo '</div>';
    echo '<div class="caRow">';
    echo '<label class="caCheck"><input type="checkbox" name="include_multi" value="1" checked> Incluir multidisciplinares (uma por especialidade)</label>';
    echo '<label class="caCheck"><input type="checkbox" name="shuffle" value="1"> Misturar a ordem dos cards</label>';
    echo '<label class="caCheck"><input type="checkbox" name="start" value="1" checked> Começar agora</label>';
    echo '<label class="caCheck"><input type="checkbox" name="any_hour" value="1" checked> Pode rodar fora do horário de envio (teste)</label>';
    echo '</div>';
    echo '<div class="caMuted">Fora do horário: as captações desta automação saem a qualquer hora, sem esperar o horário de envio (' . (function_exists('wa_ext_limit') ? wa_ext_limit('hour_start') . 'h às ' . wa_ext_limit('hour_end') . 'h' : '8h às 20h')
        . ', Brasília). As pausas, os intervalos entre grupos, os tetos e a suspensão por restrição continuam valendo. '
        . 'A extensão tem o horário dela: para testar à noite, ajuste também na extensão (⚙ → Limites e ritmo → Horário).</div>';
    echo '<div class="caMuted">A captação ' . ($extPhone !== '' ? 'sai pela extensão do número <strong>' . h($extPhone) . '</strong>' : 'usa o WhatsApp vinculado ao seu usuário (o mesmo do clique na tela)') . ' e segue as regras normais: grupo por especialidade + cidade + zona, criado na primeira vez e reaproveitado depois.</div>';
    echo '<div class="caRow"><button class="btn btnPrimary" type="submit"' . ($preview ? '' : ' disabled') . '>Criar automação</button>';
    if ($campaigns) {
        echo '<a class="btn" href="/admin_captacao_automatica.php">Cancelar</a>';
    }
    echo '</div></form></section>';
}

// ---------- Acompanhamento ----------
if ($camp && $report) {
    $t = $report['totals'];
    [$csTxt, $csCls] = $campStatus[(string)$camp['status']] ?? [(string)$camp['status'], 'caGray'];
    echo '<section class="card col12">';
    echo '<div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:flex-start">';
    echo '<div style="min-width:0"><div style="font-weight:800;font-size:17px">' . h((string)$camp['name']) . ' <span class="caTag ' . $csCls . '">' . h($csTxt) . '</span></div>';
    echo '<div class="caMuted">Cards com "' . h((string)$camp['title_filter']) . '" · intervalos ' . h((string)$camp['intervals']) . ' min ('
        . ((string)$camp['interval_mode'] === 'aleatorio' ? 'sorteados' : 'na ordem') . ')'
        . (!empty($camp['sender_phone']) ? ' · WhatsApp ' . h((string)$camp['sender_phone']) : '')
        . (!empty($camp['any_hour']) ? ' · <strong>roda fora do horário de envio (teste)</strong>' : ' · só no horário de envio');
    if ((string)$camp['status'] === 'rodando') {
        $left = (int)$camp['next_run_at'] - time();
        echo ' · próxima captação ' . ($left > 0 ? 'em ' . (int)ceil($left / 60) . ' min (' . h(date('H:i', (int)$camp['next_run_at'])) . ')' : 'no próximo minuto');
    }
    echo '</div>';
    if (!empty($camp['last_message'])) {
        echo '<div class="caSmall">' . h((string)$camp['last_message']) . '</div>';
    }
    echo '</div>';
    echo '<div class="caRow caForms">';
    $btn = static function (string $action, string $label, string $cls = '', string $confirm = '') use ($camp): void {
        echo '<form method="post" action="/admin_captacao_automatica_post.php"' . ($confirm !== '' ? ' onsubmit="return confirm(\'' . h($confirm) . '\')"' : '') . '>'
            . '<input type="hidden" name="action" value="' . h($action) . '"><input type="hidden" name="id" value="' . (int)$camp['id'] . '">'
            . '<button class="btn ' . $cls . '" type="submit">' . h($label) . '</button></form>';
    };
    if ((string)$camp['status'] === 'rodando') {
        $btn('pausar', '⏸ Pausar');
        $btn('agora', '▶ Captar o próximo agora', 'btnPrimary');
    } elseif ((string)$camp['status'] === 'pausada') {
        $btn('retomar', '▶ Começar / retomar', 'btnPrimary');
    }
    if (in_array((string)$camp['status'], ['rodando', 'pausada'], true)) {
        $btn('parar', '⏹ Encerrar', '', 'Encerrar esta automação? As captações já feitas continuam. As que ainda estão na fila (do sistema ou da extensão) são canceladas.');
        $btn(!empty($camp['any_hour']) ? 'horario_comercial' : 'horario_livre',
            !empty($camp['any_hour']) ? '🕗 Voltar ao horário de envio' : '🌙 Rodar fora do horário (teste)');
    } elseif (($openN = cap_auto_open_count((int)$camp['id'])) > 0) {
        // Já encerrada, mas com captação presa na fila (ex.: extensão de outro número).
        $btn('parar', '⏹ Cancelar ' . $openN . ' captação(ões) em aberto', '', 'Cancelar as captações desta automação que ainda estão na fila? Os cards voltam a poder ser captados.');
    }
    echo '<span class="caCheck" style="font-size:13px;white-space:nowrap"><input type="checkbox" id="caAuto" checked><label for="caAuto" style="display:inline;margin:0;font-size:13px;font-weight:600;cursor:pointer">Atualizar sozinho</label></span>';
    echo '</div></div>';

    echo '<div class="caNums" style="margin-top:14px">';
    foreach ([
        [$t['total'], 'captações na fila'], [$t['pendente'], 'esperando a vez'], [$t['iniciado'], 'disparadas'],
        [$t['ok'], 'captações concluídas'], [$t['falhou'], 'captações com erro'], [$t['pulado'], 'puladas'],
        [$t['grupo_novo'], 'grupos criados agora'], [$t['grupo_existente'], 'em grupo que já existia'], [$t['sem_grupo'], 'sem grupo (erro)'],
        [$t['enviadas'], 'mensagens enviadas'], [$t['confirmadas'], 'confirmadas pelo WhatsApp'], [$t['com_reacao'], 'com reação'],
        [$t['reacoes'], 'reações que chegaram'], [$t['interesses'], 'interesses na Lista de Espera'], [$t['divergencias'], 'reação sem interesse'],
    ] as [$v, $l]) {
        $warn = ($l === 'reação sem interesse' || $l === 'captações com erro' || $l === 'sem grupo (erro)') && $v > 0;
        echo '<div class="caNum"' . ($warn ? ' style="border-color:#fca5a5;background:#fff1f2"' : '') . '><b>' . (int)$v . '</b><span>' . h($l) . '</span></div>';
    }
    echo '</div>';
    echo '<div class="caMuted" style="margin-top:8px">"Reações que chegaram" = reações gravadas no chat. "Interesses na Lista de Espera" = as que o sistema reconheceu como interesse na captação. '
        . 'Se uma reação chegou e não virou interesse, a linha fica vermelha.</div>';
    echo '</section>';

    echo '<section class="card col12"><div style="overflow-x:auto"><table class="caTable"><thead><tr>'
        . '<th>#</th><th>Card</th><th>Captação</th><th>Grupo</th><th>Mensagem</th><th>Reações</th></tr></thead><tbody>';
    foreach ($report['items'] as $it) {
        $runSt = (string)($it['run_status'] ?? '');
        $nr = count($it['reactions']);
        $ni = count($it['interests']);
        echo '<tr' . (!empty($it['divergent']) ? ' class="caWarn"' : '') . '>';
        echo '<td class="caPos" data-l="#">' . (int)$it['position'] . '</td>';
        echo '<td data-l="Card"><a href="/demands_view.php?id=' . (int)$it['demand_id'] . '" target="_blank">#' . (int)$it['demand_id'] . '</a> ' . h(mb_strimwidth((string)$it['title'], 0, 70, '…'))
            . '<div class="caSmall">' . h((string)$it['specialty']) . ($it['sub_request_id'] ? ' (multidisciplinar)' : '') . '</div></td>';
        // Captação
        echo '<td data-l="Captação">';
        if ((string)$it['status'] === 'pendente') {
            echo '<span class="caTag caGray">Esperando a vez</span>';
        } elseif ((string)$it['status'] === 'pulado') {
            echo '<span class="caTag caGray">Pulada</span><div class="caSmall">' . h((string)$it['reason']) . '</div>';
        } elseif ((string)$it['status'] === 'erro') {
            echo '<span class="caTag caBad">Erro</span><div class="caSmall">' . h((string)$it['reason']) . '</div>';
        } else {
            $map = ['completed' => ['Concluída', 'caOk'], 'completed_with_errors' => ['Concluída com erros', 'caWait'], 'failed' => ['Erro', 'caBad'],
                'queued' => ['Na fila', 'caBlue'], 'processing' => ['Rodando', 'caWait']];
            [$rt, $rc] = $map[$runSt] ?? ['Disparada', 'caBlue'];
            echo '<span class="caTag ' . $rc . '">' . h($rt) . '</span><div class="caSmall">' . h($fmt((int)$it['started_at']))
                . ((string)($it['result_message'] ?? $it['phase_message'] ?? '') !== '' ? ' · ' . h(mb_strimwidth((string)($it['result_message'] ?: $it['phase_message']), 0, 220, '…')) : '') . '</div>';
        }
        echo '</td>';
        // Grupo
        echo '<td data-l="Grupo">';
        if (!empty($it['group_id'])) {
            echo '<span class="caTag ' . (!empty($it['group_new']) ? 'caOk' : 'caBlue') . '">' . (!empty($it['group_new']) ? 'Criado agora' : 'Já existia') . '</span>'
                . '<div class="caSmall">' . h((string)$it['group_name']) . '</div>';
        } elseif ($runSt === 'failed') {
            echo '<span class="caTag caBad">Não criou</span>';
        } elseif ((string)$it['status'] === 'iniciado') {
            echo '<span class="caTag caGray">Aguardando</span>';
        } else {
            echo '—';
        }
        echo '</td>';
        // Mensagem
        echo '<td data-l="Mensagem">';
        $ds = (string)($it['dispatch_status'] ?? '');
        if ($ds === 'sent') {
            echo '<span class="caTag caOk">Enviada</span> ' . (!empty($it['confirmed']) ? '<span class="caTag caOk">Confirmada pelo WhatsApp</span>' : '<span class="caTag caGray">Sem confirmação</span>')
                . '<div class="caSmall">' . h($fmt((int)($it['log_ts'] ?? 0))) . ((string)($it['instance_name'] ?? '') !== '' ? ' · por ' . h((string)$it['instance_name']) : '') . '</div>';
        } elseif ($ds === 'error') {
            echo '<span class="caTag caBad">Não chegou</span><div class="caSmall">' . h((string)($it['error_message'] ?? '')) . '</div>';
        } elseif ($ds === 'queued') {
            echo '<span class="caTag caWait">Enviando</span>';
        } else {
            echo '—';
        }
        echo '</td>';
        // Reações
        echo '<td data-l="Reações">';
        if ($nr === 0 && $ni === 0) {
            echo $ds === 'sent' ? '<span class="caMuted">Nenhuma ainda</span>' : '—';
        } else {
            echo '<span class="caTag ' . ($nr > $ni ? 'caBad' : 'caOk') . '">' . $nr . ' chegaram · ' . $ni . ' na Lista de Espera</span>';
            // Nome de quem reagiu (pelo interesse registrado), comparando os 8 últimos dígitos
            $names = [];
            foreach ($it['interests'] as $in) {
                $names['k' . substr($num((string)$in['phone']), -8)] = trim((string)($in['push_name'] ?? ''));
            }
            foreach ($it['reactions'] as $re) {
                $n = $num((string)$re['reactor_jid']);
                $k = 'k' . substr($n, -8);
                $ok = array_key_exists($k, $names);
                echo '<div class="caSmall">' . h((string)$re['emoji']) . ' ' . h(($names[$k] ?? '') !== '' ? $names[$k] . ' (' . $n . ')' : $n) . ' · ' . h($fmt((int)$re['reaction_timestamp']))
                    . ($ok ? '' : ' <strong style="color:#b91c1c">· não virou interesse</strong>') . '</div>';
            }
            foreach ($it['interests'] as $in) {
                $n = $num((string)$in['phone']);
                $seen = false;
                foreach ($it['reactions'] as $re) {
                    if (substr($num((string)$re['reactor_jid']), -8) === substr($n, -8)) {
                        $seen = true;
                        break;
                    }
                }
                if (!$seen) {
                    echo '<div class="caSmall">' . h((string)($in['emoji'] ?? '')) . ' ' . h(trim((string)($in['push_name'] ?? '')) ?: $n) . ' · ' . h($fmt((int)$in['ts'])) . ' (interesse)</div>';
                }
            }
        }
        echo '</td>';
        echo '</tr>';
    }
    echo '</tbody></table></div></section>';
}

// ---------- Automações anteriores ----------
if (count($campaigns) > 1 || ($campaigns && $showForm)) {
    echo '<section class="card col12"><div style="font-weight:800;margin-bottom:8px">Automações</div><div class="caRow">';
    foreach ($campaigns as $c) {
        [$st, $cls] = $campStatus[(string)$c['status']] ?? [(string)$c['status'], 'caGray'];
        echo '<a class="btn" style="font-size:13px" href="/admin_captacao_automatica.php?id=' . (int)$c['id'] . '">' . h((string)$c['name']) . ' <span class="caTag ' . $cls . '">' . h($st) . '</span></a>';
    }
    echo '</div></section>';
}
echo '</div>';
?>
<script>
(function () {
  var box = document.getElementById('caAuto');
  if (!box) return;
  try { box.checked = localStorage.getItem('caAuto') !== '0'; } catch (e) {}
  box.addEventListener('change', function () { try { localStorage.setItem('caAuto', box.checked ? '1' : '0'); } catch (e) {} });
  setInterval(function () { if (box.checked && !document.hidden) location.reload(); }, 20000);
})();
</script>
<?php
view_footer();
