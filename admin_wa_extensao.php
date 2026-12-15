<?php

declare(strict_types=1);

/**
 * Extensão do WhatsApp (Chrome) na captação em grupo: liga/desliga, URL e token para a
 * extensão, números conectados, tarefas e um simulador para testar sem o WhatsApp.
 * Regras em app/wa_extension.php.
 */

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('admin.settings.manage');

wa_ext_ensure_schema();
$token = wa_ext_token(true);
$enabled = wa_ext_enabled();
$baseUrl = wa_ext_base_url();
$devices = wa_ext_devices();
$defaultPhone = wa_ext_default_phone();
$pcPhone = wa_ext_for_this_pc()['phone'];
$tasks = db()->query("SELECT t.*, d.title AS card_title, wg.name AS group_name, wg.evolution_group_jid
    FROM wa_extension_tasks t
    LEFT JOIN demands d ON d.id = t.card_id
    LEFT JOIN whatsapp_groups wg ON wg.id = t.group_id
    ORDER BY t.id DESC LIMIT 40")->fetchAll(PDO::FETCH_ASSOC);
$events = db()->query('SELECT id, event_id, type, phone, task_id, received_at, processed_at, attempts, error
    FROM wa_extension_events ORDER BY id DESC LIMIT 25')->fetchAll(PDO::FETCH_ASSOC);
$simId = trim((string)($_GET['sim'] ?? ''));
$simTask = $simId !== '' ? wa_ext_task($simId) : null;
$simLog = null;
if ($simTask && (int)$simTask['dispatch_log_id'] > 0) {
    $st = db()->prepare('SELECT * FROM demand_dispatch_logs WHERE id = ?');
    $st->execute([(int)$simTask['dispatch_log_id']]);
    $simLog = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
$statusTag = [
    'pendente' => ['Na fila', 'xBlue'], 'entregue' => ['Entregue à extensão', 'xWait'], 'recebida' => ['Recebida', 'xWait'],
    'executando' => ['Executando', 'xWait'], 'concluida' => ['Concluída', 'xOk'], 'falhou' => ['Falhou', 'xBad'], 'expirada' => ['Expirada', 'xBad'],
];

view_header('Extensão do WhatsApp');

echo '<style>
.xMuted{font-size:13px;color:hsl(var(--muted-foreground));line-height:1.5}
.xRow{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.xRow form{margin:0}
.xTag{display:inline-block;font-size:11px;font-weight:700;border-radius:999px;padding:2px 8px;white-space:nowrap}
.xOk{background:#dcfce7;color:#166534}.xBad{background:#fee2e2;color:#991b1b}.xWait{background:#fef9c3;color:#854d0e}.xGray{background:#f1f5f9;color:#475569}.xBlue{background:#dbeafe;color:#1e40af}
.xCopy{display:flex;gap:8px;align-items:center;min-width:0}
.xCopy input{flex:1;min-width:0;font-family:monospace;font-size:13px}
.xTable{width:100%;border-collapse:collapse;font-size:13px}
.xTable th{text-align:left;font-size:12px;color:hsl(var(--muted-foreground));padding:8px 6px;border-bottom:1px solid hsl(var(--border));white-space:nowrap}
.xTable td{padding:8px 6px;border-bottom:1px solid hsl(var(--border));vertical-align:top;overflow-wrap:anywhere}
.xTable td.xNo{white-space:nowrap;overflow-wrap:normal}
.xSmall{font-size:12px;color:hsl(var(--muted-foreground));margin-top:2px;overflow-wrap:anywhere}
.xMode{display:flex !important;flex-direction:row !important;gap:8px;align-items:flex-start;font-weight:600 !important;border:1px solid hsl(var(--border));border-radius:10px;padding:10px 12px;cursor:pointer;flex:1 1 260px}
.xMode input{width:18px !important;height:18px;flex:0 0 18px;margin:2px 0 0 !important}
.xSimGrid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px}
.xLimGrid{align-items:start;row-gap:16px}
.xLim{align-content:start;gap:6px !important}
.xLimT{font-size:14px;line-height:1.3;min-height:2.6em;display:flex;align-items:flex-end}
.xLim input{width:100%;min-width:0}
@media (max-width:420px){.xLimGrid{grid-template-columns:1fr 1fr}.xLimT{font-size:13px;min-height:3.9em}}
@media (max-width:760px){
  .xTable thead{display:none}
  .xTable,.xTable tbody,.xTable tr,.xTable td{display:block;width:100%}
  .xTable tr{border:1px solid hsl(var(--border));border-radius:10px;margin-bottom:10px;padding:6px}
  .xTable td{border:none;padding:4px 6px}
  .xTable td[data-l]::before{content:attr(data-l) ": ";font-weight:700;color:hsl(var(--muted-foreground));font-size:12px}
}
</style>';

echo '<div class="grid">';
echo '<section class="card col12"><div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:flex-end">';
echo '<div style="min-width:0"><div style="font-size:22px;font-weight:900">Extensão do WhatsApp na captação</div>';
echo '<div class="xMuted" style="max-width:860px;margin-top:6px">Com a extensão ligada, o "Realizar Captação" monta tudo e entrega para a extensão do Chrome, que roda no WhatsApp Web: '
    . 'ela cria ou acha o grupo, adiciona os profissionais, convida quem não entrou, envia a mensagem e devolve o resultado e as reações. '
    . 'O card só vira "Em Captação" quando a extensão confirma o envio. A conversa no privado com o profissional continua pela GOWA.</div></div>';
echo '<div class="xRow"><a class="btn" href="/admin_settings.php">← Configurações</a><a class="btn" href="/admin_captacao_automatica.php">🤖 Captação automática</a></div>';
echo '</div></section>';

// ---------- Alerta: número suspenso por restrição do WhatsApp ----------
foreach ($devices as $d) {
    $dv = wa_ext_device_row((string)$d['phone']) ?? [];
    if (empty($dv['suspended_at'])) {
        continue;
    }
    $nPend = db()->prepare("SELECT COUNT(*) FROM wa_extension_tasks WHERE status = 'pendente' AND (sender_phone = ? OR claimed_by_phone = ?)");
    $nPend->execute([(string)$d['phone'], (string)$d['phone']]);
    echo '<section class="card col12" style="border:2px solid #fca5a5;background:#fef2f2">'
        . '<div style="font-weight:800;font-size:16px;color:#991b1b">⛔ Número ' . h((string)$d['phone']) . ' suspenso por restrição do WhatsApp</div>'
        . '<div class="xMuted" style="margin-top:6px;color:#7f1d1d">Motivo: <strong>' . h((string)($dv['suspended_reason'] ?? '')) . '</strong> · desde ' . h((string)$dv['suspended_at'])
        . ' · sugerido liberar a partir de ' . h((string)($dv['suspended_until'] ?? '')) . '. ' . (int)$nPend->fetchColumn() . ' tarefa(s) deste número esperando na fila (adiadas, não contam como falha).</div>'
        . '<div class="xMuted" style="margin-top:6px;color:#7f1d1d">Libere no painel da extensão (⚙ → liberar), de preferência depois de ' . wa_ext_limit('suspend_hours') . ' h: o sistema libera junto. '
        . 'Se a extensão já foi liberada e o número continua aqui, use "Liberar o número" na lista de extensões abaixo.' . (wa_ext_warmup_on() ? ' Ele volta com aquecimento (poucos grupos por dia).' : '') . '</div></section>';
}

// ---------- Configuração ----------
echo '<section class="card col12"><div style="font-weight:800;font-size:16px;margin-bottom:10px">Como a captação em grupo sai</div>';
echo '<form method="post" action="/admin_wa_extensao_post.php" style="display:grid;gap:12px"><input type="hidden" name="action" value="mode">';
echo '<div class="xRow" style="align-items:stretch">';
echo '<label class="xMode"><input type="radio" name="mode" value="gowa"' . ($enabled ? '' : ' checked') . '><span>Pela GOWA (como antes)<span class="xSmall" style="display:block;font-weight:400">O sistema cria o grupo, adiciona e envia pela GOWA.</span></span></label>';
echo '<label class="xMode"><input type="radio" name="mode" value="extensao"' . ($enabled ? ' checked' : '') . '><span>Pela extensão do WhatsApp<span class="xSmall" style="display:block;font-weight:400">O sistema cria a tarefa e a extensão faz o grupo e o envio.</span></span></label>';
echo '</div>';
echo '<div class="xRow"><button class="btn btnPrimary" type="submit">Salvar</button><span class="xTag ' . ($enabled ? 'xOk' : 'xGray') . '">Agora: ' . ($enabled ? 'extensão' : 'GOWA') . '</span></div>';
echo '</form>';
echo '<div style="display:grid;gap:12px;margin-top:16px">';
echo '<div><div style="font-weight:700;font-size:13px;margin-bottom:4px">URL base (cole na extensão: ⚙ → Configurar URL e token)</div>'
    . '<div class="xCopy"><input id="xUrl" readonly value="' . h($baseUrl) . '"><button class="btn" type="button" data-copy="xUrl">Copiar</button></div></div>';
echo '<div><div style="font-weight:700;font-size:13px;margin-bottom:4px">Token</div>'
    . '<div class="xCopy"><input id="xTok" readonly value="' . h($token) . '"><button class="btn" type="button" data-copy="xTok">Copiar</button></div>'
    . '<form method="post" action="/admin_wa_extensao_post.php" style="margin-top:8px" onsubmit="return confirm(\'Gerar um token novo? A extensão para de funcionar até você colar o token novo nela.\')">'
    . '<input type="hidden" name="action" value="token"><button class="btn" type="submit" style="width:auto">Gerar novo token</button></form></div>';
echo '<div class="xSmall">Rotas: <code>POST ' . h($baseUrl) . '/claim</code>, <code>POST ' . h($baseUrl) . '/events</code> e <code>GET ' . h($baseUrl) . '/watch</code>. '
    . 'O token vai em <code>Authorization: Bearer</code> ou <code>X-Wa-Token</code>.</div>';
echo '</div></section>';

// ---------- Segurança do número (ritmo e tetos) ----------
$lim = wa_ext_limits();
echo '<section class="card col12"><div style="font-weight:800;font-size:16px;margin-bottom:4px">Segurança do número (ritmo e tetos)</div>';
echo '<div class="xMuted" style="margin-bottom:12px">O WhatsApp restringe o número quando vê muitos grupos e convites em pouco tempo. O sistema entrega uma tarefa por vez a cada número. Captação que cria grupo novo só sai depois do intervalo sorteado abaixo '
    . '(contado do início de um grupo novo até o seguinte); captação em grupo que já existe e finalização esperam só a pausa entre tarefas, sorteada de novo a cada tarefa (nunca um intervalo fixo). '
    . 'O sistema respeita os tetos por hora e por dia, envia os números já tratados (a extensão não consulta o WhatsApp) e, '
    . 'ao primeiro aviso de limite do WhatsApp, suspende o número até alguém liberar. A extensão aplica as mesmas regras como segunda trava. '
    . 'O WhatsApp não publica os limites: estes valores são um ponto de partida.</div>';
$fields = [
    ['gap_min_sec', 'Intervalo mínimo entre grupos novos (segundos)', '120 = 2 min'],
    ['gap_max_sec', 'Intervalo máximo entre grupos novos (segundos)', '600 = 10 min; o sistema sorteia entre os dois'],
    ['task_gap_min_sec', 'Pausa mínima entre tarefas do número (segundos)', 'Nunca abaixo de 30'],
    ['task_gap_max_sec', 'Pausa máxima entre tarefas do número (segundos)', 'Sorteada a cada tarefa; pelo menos 30 s acima da mínima'],
    ['reconnect_rest_min', 'Descanso depois de reconectar (minutos)', 'Nenhuma tarefa sai logo que o WhatsApp Web conecta; 0 = sem descanso'],
    ['groups_hour', 'Grupos criados por hora', ''],
    ['groups_day', 'Grupos criados por dia (24 h)', 'Só vale com "Sem teto de grupos por dia" desmarcado'],
    ['people_per_task', 'Pessoas por captação', 'Criação + adição; não passe de 10'],
    ['adds_day', 'Pessoas colocadas em grupos por dia', 'Só vale com "Sem teto de pessoas por dia" desmarcado'],
    ['invites_day', 'Convites no privado por dia', ''],
    ['invite_person_days', 'Mesma pessoa recebe convite a cada (dias)', 'Vale para qualquer grupo'],
    ['action_min_ms', 'Pausa mínima entre ações da tarefa (ms)', 'Adicionar, convidar, enviar'],
    ['action_max_ms', 'Pausa máxima entre ações da tarefa (ms)', ''],
    ['hour_start', 'Início do horário de envio (hora, Brasília)', ''],
    ['hour_end', 'Fim do horário de envio (hora, Brasília)', ''],
    ['suspend_hours', 'Espera sugerida depois de restrição (horas)', 'O número só volta quando alguém liberar'],
];
echo '<form method="post" action="/admin_wa_extensao_post.php" style="display:grid;gap:12px"><input type="hidden" name="action" value="limits">';
echo '<div class="xSimGrid xLimGrid">';
foreach ($fields as [$k, $label, $help]) {
    echo '<label class="xLim"><span class="xLimT">' . h($label) . '</span><input type="number" name="lim[' . h($k) . ']" value="' . (int)$lim[$k] . '">'
        . ($help !== '' ? '<span class="helpText" style="margin-top:0">' . h($help) . '</span>' : '') . '</label>';
}
echo '</div>';
echo '<label class="xMode"><input type="checkbox" name="lim[groups_day_skip]" value="1"' . ($lim['groups_day_skip'] ? ' checked' : '') . '><span>Sem teto de grupos por dia'
    . '<span class="xSmall" style="display:block;font-weight:400">Marcado: o número cria quantos grupos novos precisar no dia (continuam valendo os grupos por hora, o intervalo entre grupos e as pausas). '
    . 'Desmarcado: no máximo o valor de "Grupos criados por dia" a cada 24 h.</span></span></label>';
echo '<label class="xMode"><input type="checkbox" name="lim[adds_day_skip]" value="1"' . ($lim['adds_day_skip'] ? ' checked' : '') . '><span>Sem teto de pessoas por dia'
    . '<span class="xSmall" style="display:block;font-weight:400">Marcado: o número coloca quantas pessoas precisar nos grupos no dia (continuam valendo as pessoas por captação e as pausas). '
    . 'Desmarcado: no máximo o valor de "Pessoas colocadas em grupos por dia" a cada 24 h.</span></span></label>';
echo '<label class="xMode"><input type="checkbox" name="lim[warmup_skip]" value="1"' . ($lim['warmup_skip'] ? ' checked' : '') . '><span>Sem o limite de aquecimento (5 grupos por dia no começo)'
    . '<span class="xSmall" style="display:block;font-weight:400">Marcado: o número cria grupos até o teto do dia desde o primeiro dia. '
    . 'Desmarcado: número novo ou liberado depois de restrição cria no máximo 5 grupos por dia nos dias 1 e 2 e 10 nos dias 3 a 5, depois o teto do dia.</span></span></label>';
echo '<div class="xRow"><button class="btn btnPrimary" type="submit" style="width:auto">Salvar limites</button></div>';
echo '</form></section>';

// ---------- Números ----------
echo '<section class="card col12"><div style="font-weight:800;font-size:16px;margin-bottom:10px">Extensões que já falaram com o sistema</div>';
echo '<div class="xMuted" style="margin-bottom:10px">Cada computador capta pelo número da extensão dele: o sistema reconhece pela conexão de internet e, se houver dúvida (dois computadores na mesma internet), pergunta uma vez e guarda no navegador. '
    . 'A <strong>padrão</strong> vale quando a captação não tem um computador definido. Todos os números desta lista (em uso nos últimos 30 dias) entram como <strong>administradores</strong> dos grupos de captação, '
    . 'então qualquer um envia no mesmo grupo. Num grupo antigo em que um número ainda não é admin, o dono envia da primeira vez e coloca ele; se o dono estiver offline, o número cria outro grupo.</div>';
if (!$devices) {
    echo '<div class="xMuted">Nenhuma ainda. Depois de configurar a URL e o token na extensão, o número aparece aqui em poucos segundos.</div>';
} else {
    echo '<div style="overflow-x:auto"><table class="xTable"><thead><tr><th>Número</th><th>Situação</th><th>Segurança do número</th><th>Último contato</th><th>Mesmo número no sistema</th><th>Versão</th></tr></thead><tbody>';
    foreach ($devices as $d) {
        $on = !empty($d['online']);
        $tag = $on ? '<span class="xTag xOk">Online</span>' : ((int)$d['wa_ready'] === 0 && (int)$d['idle_s'] <= WA_EXT_ONLINE_SECONDS
            ? '<span class="xTag xWait">WhatsApp Web carregando</span>' : '<span class="xTag xBad">Extensão offline</span>');
        $dev = wa_ext_device_row((string)$d['phone']) ?? [];
        $cnt = wa_ext_counters((string)$d['phone']);
        $gate = wa_ext_gate((string)$d['phone'], 'captacao');
        $safe = '';
        if (!empty($dev['suspended_at'])) {
            $safe .= '<span class="xTag xBad">Suspenso por restrição do WhatsApp</span><div class="xSmall" style="color:#b91c1c">' . h((string)($dev['suspended_reason'] ?? ''))
                . ' · desde ' . h((string)$dev['suspended_at']) . ' · sugerido liberar a partir de ' . h((string)($dev['suspended_until'] ?? '')) . '</div>'
                . '<form method="post" action="/admin_wa_extensao_post.php" style="margin-top:6px" onsubmit="return confirm(\'Liberar o número ' . h((string)$d['phone']) . '? '
                . ((int)($dev['suspended_s'] ?? 0) > 0 ? 'Ainda não passaram as ' . wa_ext_limit('suspend_hours') . ' h sugeridas. ' : '')
                . 'Ele volta ' . (wa_ext_warmup_on() ? 'com aquecimento (poucos grupos por dia) e ' : '') . 'com a pausa mínima antes da próxima captação.\')">'
                . '<input type="hidden" name="action" value="release"><input type="hidden" name="phone" value="' . h((string)$d['phone']) . '">'
                . '<button class="btn" type="submit" style="width:auto;font-size:12px;padding:4px 10px">Liberar o número</button></form>';
        } elseif (!$gate['ok']) {
            $safe .= '<span class="xTag xWait">' . h(['cooldown' => 'Intervalo de segurança', 'cap_reached' => 'Teto atingido', 'off_hours' => 'Fora do horário', 'number_suspended' => 'Pausado'][$gate['reason']] ?? $gate['reason']) . '</span>'
                . '<div class="xSmall">' . h($gate['message']) . '</div>';
        } else {
            $safe .= '<span class="xTag xOk">Pode captar</span>';
        }
        $dayCapS = wa_ext_groups_day_cap($dev ?: null);
        $safe .= '<div class="xSmall">24 h: ' . (int)$cnt['groups_day'] . ($dayCapS === PHP_INT_MAX ? ' grupos novos (sem teto)' : '/' . $dayCapS . ' grupos novos') . ' · ' . (int)$cnt['adds_day'] . (wa_ext_adds_cap_on() ? '/' . wa_ext_limit('adds_day') . ' pessoas' : ' pessoas (sem teto)') . ' · '
            . (int)$cnt['invites_day'] . '/' . wa_ext_limit('invites_day') . ' convites · última hora: ' . (int)$cnt['groups_hour'] . '/' . wa_ext_limit('groups_hour') . ' grupos</div>';
        $cool = max((int)($dev['cooldown_s'] ?? 0), (int)($dev['ext_create_s'] ?? 0));
        $pauseS = wa_ext_task_pause($dev ?: null);
        $safe .= '<div class="xSmall">Próxima tarefa a partir de: <strong>' . h($pauseS > 0 ? wa_ext_when($pauseS) . ' (Brasília)' : 'agora') . '</strong>'
            . ((string)($dev['recent_gaps'] ?? '') !== '' ? ' · últimas pausas sorteadas: ' . h(str_replace(',', ' s, ', (string)$dev['recent_gaps'])) . ' s' : '') . '</div>';
        $safe .= '<div class="xSmall">Próximo grupo novo a partir de: <strong>' . h(max($cool, $pauseS) > 0 ? wa_ext_when(max($cool, $pauseS)) . ' (Brasília)' : 'agora') . '</strong></div>';
        if ((string)($dev['ext_reason'] ?? '') !== '') {
            $extWhy = ['paused' => 'pausada (restrição, só volta com liberação manual)', 'cap_reached' => 'teto local atingido', 'cooldown' => 'intervalo entre grupos novos',
                'outside_hours' => 'fora do horário', 'disabled' => 'processamento desligado no painel', 'task_gap' => 'pausa curta entre tarefas'][(string)$dev['ext_reason']] ?? (string)$dev['ext_reason'];
            $untilTs = ($dev['ext_until'] ?? '') !== '' ? strtotime((string)$dev['ext_until']) : false;
            $safe .= '<div class="xSmall">A extensão informa: ' . h($extWhy) . ($untilTs ? ' até ' . h(wa_ext_when($untilTs - time())) : '') . '</div>';
        }
        $isDef = (string)$d['phone'] === $defaultPhone;
        $defForm = '<form method="post" action="/admin_wa_extensao_post.php" style="margin-top:6px"><input type="hidden" name="action" value="default_phone">'
            . '<input type="hidden" name="phone" value="' . ($isDef ? '' : h((string)$d['phone'])) . '">'
            . '<button class="btn" type="submit" style="width:auto;font-size:12px;padding:4px 10px">' . ($isDef ? 'Tirar do padrão' : 'Tornar padrão') . '</button></form>';
        echo '<tr><td data-l="Número"><strong>' . h((string)$d['phone']) . '</strong>'
            . ($isDef ? ' <span class="xTag xBlue">Padrão</span>' : '') . ((string)$d['phone'] === $pcPhone ? ' <span class="xTag xGray">Deste computador</span>' : '') . $defForm . '</td>'
            . '<td data-l="Situação">' . $tag . '</td>'
            . '<td data-l="Segurança">' . $safe . '</td>'
            . '<td data-l="Último contato">' . h((string)($d['last_claim_at'] ?? '—')) . ($d['idle_s'] !== null ? '<div class="xSmall">há ' . (int)$d['idle_s'] . ' s</div>' : '') . '</td>'
            . '<td data-l="No sistema">' . ((string)$d['instance_name'] !== '' ? h((string)$d['instance_name']) . '<div class="xSmall">o reloginho abre a conversa por este WhatsApp</div>' : '<span class="xTag xGray">Não conectado no sistema</span><div class="xSmall">a conversa abre pelo WhatsApp do atendente</div>') . '</td>'
            . '<td data-l="Versão">' . h((string)($d['version'] ?? '')) . '</td></tr>';
    }
    echo '</tbody></table></div>';
}
echo '</section>';

// ---------- Simulador ----------
if ($simTask) {
    $p = json_decode((string)$simTask['payload'], true) ?: [];
    [$stTxt, $stCls] = $statusTag[(string)$simTask['status']] ?? [(string)$simTask['status'], 'xGray'];
    echo '<section class="card col12" id="sim"><div style="font-weight:800;font-size:16px;margin-bottom:6px">Testar sem o WhatsApp: tarefa ' . h((string)$simTask['task_id']) . ' <span class="xTag ' . $stCls . '">' . h($stTxt) . '</span></div>';
    echo '<div class="xMuted" style="margin-bottom:10px">Cada botão faz o que a extensão faria e passa pelas mesmas funções das rotas. Nada vai para o WhatsApp, mas o card, o grupo e a Lista de Espera mudam de verdade: use só com cards de teste.</div>';
    echo '<div class="xSmall" style="margin-bottom:10px">Card #' . (int)$simTask['card_id'] . ' · grupo "' . h((string)($p['group']['name'] ?? '')) . '" · ' . count((array)($p['professionals'] ?? [])) . ' profissional(is) · '
        . 'número: ' . h((string)($simTask['sender_phone'] ?? 'qualquer extensão')) . ' · mensagem: ' . h((string)($simLog['dispatch_status'] ?? '—')) . '</div>';
    $sb = static function (string $action, string $label, string $cls = '') use ($simTask): void {
        echo '<form method="post" action="/admin_wa_extensao_post.php"><input type="hidden" name="action" value="sim"><input type="hidden" name="sim_action" value="' . h($action) . '">'
            . '<input type="hidden" name="task_id" value="' . h((string)$simTask['task_id']) . '"><input type="hidden" name="phone" class="xSimPhone" value="">'
            . '<button class="btn ' . $cls . '" type="submit" style="width:100%">' . h($label) . '</button></form>';
    };
    echo '<label style="display:block;max-width:360px;margin-bottom:10px">Número da extensão (claim e eventos)<input id="xSimPhoneIn" value="' . h((string)($simTask['sender_phone'] ?? ($devices[0]['phone'] ?? ''))) . '" placeholder="5517911110000"></label>';
    echo '<div class="xSimGrid">';
    $sb('claim', '1. Pegar a tarefa (claim)');
    $sb('received', '2. Recebi a tarefa');
    $sb('progress', '3. Progresso: adicionando');
    $sb('group_ready', '4. Grupo pronto');
    $sb('result_ok', '5. Resultado: enviado', 'btnPrimary');
    $sb('result_error', '5b. Resultado: erro "não sou admin"');
    $sb('ack_fail', 'WhatsApp recusou depois (ack -1)');
    $sb('limit', 'WhatsApp avisou limite (rate-overlimit)');
    $sb('postpone', 'Extensão adiou (extension_unavailable)');
    $sb('uncertain', 'Criação incerta (create_uncertain)');
    $sb('duplicate', 'Repetir o mesmo resultado (event_id igual)');
    echo '</div>';
    if ((string)$simTask['type'] === 'captacao') {
        echo '<form method="post" action="/admin_wa_extensao_post.php" style="margin-top:14px;display:grid;gap:10px"><input type="hidden" name="action" value="sim">'
            . '<input type="hidden" name="task_id" value="' . h((string)$simTask['task_id']) . '"><input type="hidden" name="phone" class="xSimPhone" value="">'
            . '<div style="font-weight:700">Reação de um profissional</div>'
            . '<div class="xSimGrid"><label>Número de quem reagiu<input name="reactor" placeholder="5521988093160" required></label>'
            . '<label>Nome<input name="push_name" placeholder="Ana Fisio"></label><label>Emoji<input name="emoji" value="👍" maxlength="8"></label></div>'
            . '<div class="xRow"><button class="btn btnPrimary" type="submit" name="sim_action" value="reaction">Reagiu agora</button>'
            . '<button class="btn" type="submit" name="sim_action" value="reaction_sync">Reação recuperada (sync)</button>'
            . '<button class="btn" type="submit" name="sim_action" value="reaction_removed">Tirou a reação</button></div></form>';
    }
    echo '<div class="xRow" style="margin-top:12px"><a class="btn" href="/demands_view.php?id=' . (int)$simTask['card_id'] . '" target="_blank">Abrir o card</a>'
        . '<a class="btn" href="/chat_web.php?type=lista_espera&q=" target="_blank">Abrir a Lista de Espera</a>'
        . '<a class="btn" href="/chat_web.php?type=grupos" target="_blank">Abrir os Grupos</a>'
        . '<a class="btn" href="/admin_wa_extensao.php">Fechar o teste</a></div>';
    echo '</section>';
}

// ---------- Tarefas ----------
echo '<section class="card col12"><div style="font-weight:800;font-size:16px;margin-bottom:10px">Tarefas recentes</div>';
if (!$tasks) {
    echo '<div class="xMuted">Nenhuma tarefa ainda. Ligue a extensão acima e clique em "Realizar Captação" num card.</div>';
} else {
    echo '<div style="overflow-x:auto"><table class="xTable"><thead><tr><th>Tarefa</th><th>Card</th><th>Grupo</th><th>Número</th><th>Situação</th><th>Criada</th><th></th></tr></thead><tbody>';
    foreach ($tasks as $t) {
        [$stTxt, $stCls] = $statusTag[(string)$t['status']] ?? [(string)$t['status'], 'xGray'];
        $postponed = (string)$t['status'] === 'pendente' && (string)($t['postponed_reason'] ?? '') !== '';
        if ($postponed) {
            [$stTxt, $stCls] = ['Adiada', 'xWait'];
        }
        $kind = (string)$t['type'] === 'captacao' ? 'Captação' : ((string)$t['purpose'] === 'finalizacao' ? 'Captação finalizada' : 'Mensagem no grupo');
        echo '<tr><td data-l="Tarefa" style="min-width:110px"><strong>' . h($kind) . '</strong><div class="xSmall">' . h((string)$t['task_id']) . '</div></td>'
            . '<td data-l="Card"><a href="/demands_view.php?id=' . (int)$t['card_id'] . '" target="_blank">#' . (int)$t['card_id'] . '</a> ' . h(mb_strimwidth((string)($t['card_title'] ?? ''), 0, 60, '…')) . '</td>'
            . '<td data-l="Grupo">' . h((string)($t['group_name'] ?? '—')) . ((string)($t['evolution_group_jid'] ?? '') !== '' ? '<div class="xSmall">' . h((string)$t['evolution_group_jid']) . '</div>' : '<div class="xSmall">ainda sem ID do WhatsApp</div>') . '</td>'
            . '<td class="xNo" data-l="Número">' . h((string)($t['claimed_by_phone'] ?: ($t['sender_phone'] ?: 'qualquer'))) . '</td>'
            . '<td data-l="Situação"><span class="xTag ' . $stCls . '">' . h($stTxt) . '</span>'
            . ((string)($t['phase'] ?? '') !== '' ? '<div class="xSmall">fase: ' . h((string)$t['phase']) . '</div>' : '')
            . ((int)$t['attempts'] > 1 ? '<div class="xSmall">' . (int)$t['attempts'] . ' entregas</div>' : '')
            . ($t['adds_count'] !== null && (string)$t['type'] === 'captacao' ? '<div class="xSmall">' . (int)$t['adds_count'] . ((string)$t['status'] === 'concluida' ? ' pessoa(s) adicionada(s) ao grupo' : ' pessoa(s) nesta entrega')
                . ($t['lookups'] !== null ? ' · ' . (int)$t['lookups'] . ' consulta(s) ao WhatsApp' : '') . '</div>' : '')
            . ($postponed ? '<div class="xSmall" style="color:#854d0e">' . h((string)$t['postponed_reason']) . ((int)($t['postponed_count'] ?? 0) > 1 ? ' (' . (int)$t['postponed_count'] . 'º adiamento)' : '') . '</div>' : '')
            . ((string)($t['wa_error_code'] ?? '') !== '' ? '<div class="xSmall" style="color:#b91c1c">código do WhatsApp: ' . h((string)$t['wa_error_code']) . ((string)$t['status'] === 'pendente' ? '' : ' (numa tentativa anterior)') . '</div>' : '')
            . (($t['result_attempt'] ?? null) !== null && (int)$t['result_attempt'] > 1 ? '<div class="xSmall">tentativa ' . (int)$t['result_attempt'] . ' da extensão</div>' : '')
            . ((string)($t['error'] ?? '') !== '' && !$postponed ? '<div class="xSmall" style="color:#b91c1c">' . h(mb_strimwidth((string)($t['error_code'] ? $t['error_code'] . ': ' : '') . (string)$t['error'], 0, 200, '…')) . '</div>' : '') . '</td>'
            . '<td class="xNo" data-l="Criada">' . h((string)$t['created_at']) . '</td>'
            . '<td class="xNo" data-l="Teste"><a class="btn" style="font-size:12px;padding:4px 10px" href="/admin_wa_extensao.php?sim=' . h(rawurlencode((string)$t['task_id'])) . '#sim">Testar</a></td></tr>';
    }
    echo '</tbody></table></div>';
}
echo '</section>';

// ---------- Eventos ----------
echo '<section class="card col12"><div style="font-weight:800;font-size:16px;margin-bottom:10px">Últimos eventos recebidos</div>';
if (!$events) {
    echo '<div class="xMuted">Nenhum evento ainda.</div>';
} else {
    echo '<div style="overflow-x:auto"><table class="xTable"><thead><tr><th>Quando</th><th>Tipo</th><th>Número</th><th>Tarefa</th><th>Processado</th></tr></thead><tbody>';
    foreach ($events as $e) {
        echo '<tr><td class="xNo" data-l="Quando">' . h((string)$e['received_at']) . '</td><td class="xNo" data-l="Tipo">' . h((string)$e['type']) . '</td>'
            . '<td class="xNo" data-l="Número">' . h((string)($e['phone'] ?? '')) . '</td><td class="xNo" data-l="Tarefa">' . h((string)($e['task_id'] ?? '')) . '</td>'
            . '<td data-l="Processado">' . ($e['processed_at'] !== null ? '<span class="xTag xOk">Sim</span>' : '<span class="xTag xBad">Não</span>')
            . ((string)($e['error'] ?? '') !== '' ? '<div class="xSmall" style="color:#b91c1c">' . h(mb_strimwidth((string)$e['error'], 0, 200, '…')) . '</div>' : '') . '</td></tr>';
    }
    echo '</tbody></table></div>';
}
echo '</section>';
echo '</div>';
?>
<script>
(function () {
  document.querySelectorAll('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      var i = document.getElementById(b.getAttribute('data-copy'));
      i.select();
      try { navigator.clipboard.writeText(i.value); } catch (e) { document.execCommand('copy'); }
      b.textContent = 'Copiado';
      setTimeout(function () { b.textContent = 'Copiar'; }, 1500);
    });
  });
  var ph = document.getElementById('xSimPhoneIn');
  document.querySelectorAll('form').forEach(function (f) {
    f.addEventListener('submit', function () {
      f.querySelectorAll('.xSimPhone').forEach(function (h) { h.value = ph ? ph.value : ''; });
    });
  });
})();
</script>
<?php
view_footer();
