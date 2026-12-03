<?php

declare(strict_types=1);

/**
 * Trazer o histórico de conversas de um WhatsApp para o Chat ao Vivo
 * (app/wa_history_sync.php). Aberta pelo botão "📥 Histórico" do Chat ao Vivo e
 * pela lista de números em Configurações. Só leitura: não envia nada.
 * Cada usuário vê só os WhatsApps que ele vê no Chat ao Vivo.
 */

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('chat.manage');

wa_hist_ensure_schema();

$userId = (int)(auth_user_id() ?? 0);
$mine = wa_hist_user_instances($userId);
$instance = trim((string)($_GET['instance'] ?? ''));
if ($instance === '' || !isset($mine[$instance])) {
    // Primeiro conectado que dá para usar; senão o primeiro que dá para usar; senão o primeiro
    $instance = '';
    foreach ($mine as $n => $r) {
        if (wa_hist_unsupported_reason($n) !== '') {
            continue;
        }
        if ($instance === '') {
            $instance = $n;
        }
        if (function_exists('whatsapp_instance_is_live') && whatsapp_instance_is_live($n)) {
            $instance = $n;
            break;
        }
    }
    if ($instance === '' && $mine) {
        $instance = (string)array_key_first($mine);
    }
}
$backUrl = (string)($_GET['de'] ?? '') === 'config' ? '/admin_settings.php?aba=whatsapp-instancias' : '/chat_web.php' . ($instance !== '' ? '?instance=' . rawurlencode($instance) : '');
$why = $instance !== '' ? wa_hist_unsupported_reason($instance) : 'Nenhum WhatsApp vinculado ao seu usuário.';
$live = $instance !== '' && function_exists('whatsapp_instance_is_live') ? whatsapp_instance_is_live($instance) : false;
$jobs = $instance !== '' ? wa_hist_list($instance, 8) : [];
$current = $jobs[0] ?? null;
$fmt = static fn(int $ts): string => $ts > 0 ? date('d/m H:i', $ts) : '—';
$statusTxt = ['rodando' => ['Trazendo…', 'whWait'], 'concluida' => ['Concluída', 'whOk'], 'erro' => ['Erro', 'whBad'], 'cancelada' => ['Parada', 'whGray']];

view_header('Trazer histórico do WhatsApp');

echo '<style>
.whMuted{font-size:13px;color:hsl(var(--muted-foreground));line-height:1.5}
.whRow{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end}
.whRow label{min-width:0}
.whTag{display:inline-block;font-size:11px;font-weight:700;border-radius:999px;padding:2px 8px;white-space:nowrap}
.whOk{background:#dcfce7;color:#166534}.whBad{background:#fee2e2;color:#991b1b}.whWait{background:#fef9c3;color:#854d0e}.whGray{background:#f1f5f9;color:#475569}
.whBar{height:10px;border-radius:999px;background:hsl(var(--muted));overflow:hidden;margin:10px 0}
.whBar div{height:100%;background:#16a34a;width:0;transition:width .4s}
.whNums{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;font-size:14px}
.whNums b{display:block;font-size:11px;color:hsl(var(--muted-foreground));font-weight:600}
.whErr{font-size:12px;color:#991b1b;margin-top:8px;overflow-wrap:anywhere}
.whNote{font-size:12px;color:#854d0e;margin-top:8px;overflow-wrap:anywhere}
.whItem{display:grid;grid-template-columns:110px 90px 110px minmax(0,1fr);gap:10px;padding:8px 4px;border-bottom:1px solid hsl(var(--border));font-size:13px;overflow-wrap:anywhere}
.whItem > div{min-width:0}
.whHead{font-weight:700;font-size:12px;color:hsl(var(--muted-foreground))}
.whLbl{display:none}
.whCheck{display:flex !important;flex-direction:row !important;gap:8px;align-items:center;font-weight:600 !important;min-height:42px}
.whCheck input{width:18px !important;height:18px;flex:0 0 18px;margin:0 !important}
@media (max-width:600px){.whItem{grid-template-columns:1fr;gap:2px}.whHead{display:none}.whLbl{display:inline;color:hsl(var(--muted-foreground))}.whRow > *{width:100%}.whRow .btn{text-align:center}}
</style>';

echo '<div class="grid">';
echo '<section class="card col12">';
echo '<div style="display:flex;align-items:flex-end;justify-content:space-between;gap:12px;flex-wrap:wrap">';
echo '<div style="min-width:0"><div style="font-size:22px;font-weight:900">Trazer histórico do WhatsApp</div>';
echo '<div class="whMuted" style="margin-top:6px;max-width:760px">Traz para o Chat ao Vivo as conversas e mensagens (enviadas e recebidas) do período escolhido, sem desconectar o WhatsApp. '
    . 'Não manda nada para ninguém e não duplica o que já está no sistema, então pode rodar de novo sem problema. '
    . 'Quando faltar mensagem no período, o sistema pede ao celular as mais antigas (o mesmo que o WhatsApp Web faz ao rolar a conversa para cima): o celular precisa estar ligado e com internet.</div></div>';
echo '<a class="btn" href="' . h($backUrl) . '">← Voltar</a>';
echo '</div></section>';

echo '<section class="card col12">';
if (!$mine) {
    echo '<div class="whMuted" style="font-size:14px">Nenhum WhatsApp vinculado ao seu usuário. Peça ao administrador para vincular em Configurações → WhatsApp.</div>';
} else {
    echo '<form method="get" action="/whatsapp_historico.php" class="whRow" style="margin-bottom:14px">';
    echo '<label style="flex:1 1 260px">WhatsApp<select name="instance" onchange="this.form.submit()">';
    foreach ($mine as $n => $r) {
        $ok = wa_hist_unsupported_reason($n) === '';
        $isLive = function_exists('whatsapp_instance_is_live') && whatsapp_instance_is_live($n);
        echo '<option value="' . h($n) . '"' . ($n === $instance ? ' selected' : '') . '>' . h(wa_instance_label($n, $r))
            . ($ok ? ($isLive ? ' · conectado' : ' · sem conexão') : ' · não disponível') . '</option>';
    }
    echo '</select></label>';
    if ((string)($_GET['de'] ?? '') !== '') {
        echo '<input type="hidden" name="de" value="' . h((string)$_GET['de']) . '">';
    }
    echo '<noscript><button class="btn" type="submit">Escolher</button></noscript>';
    echo '</form>';

    if ($why !== '') {
        echo '<div class="whMuted" style="font-size:14px">' . h($why) . '</div>';
    } else {
        echo '<form id="whForm" class="whRow" onsubmit="return whStart(event)">';
        echo '<label>Período<select id="whDays">';
        foreach (WA_HIST_DAY_OPTIONS as $d) {
            echo '<option value="' . $d . '"' . ($d === 7 ? ' selected' : '') . '>' . ($d === 1 ? 'Último dia' : 'Últimos ' . $d . ' dias') . '</option>';
        }
        echo '</select></label>';
        echo '<label class="whCheck"><input type="checkbox" id="whGroups" checked> Incluir grupos</label>';
        echo '<label class="whCheck"><input type="checkbox" id="whPhone" checked> Pedir ao celular o que faltar</label>';
        echo '<button class="btn btnPrimary" type="submit" id="whBtn">📥 Trazer histórico</button>';
        echo '</form>';
        if (!$live) {
            echo '<div class="whErr">Este WhatsApp está sem conexão agora. Pode tentar, mas o pedido ao celular só funciona com ele conectado.</div>';
        }
    }
}

// Andamento da última sincronização
echo '<div id="whBox" style="margin-top:16px;' . ($current ? '' : 'display:none') . '">';
echo '<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><strong id="whTitle">Última sincronização</strong> <span id="whStatus" class="whTag"></span>'
    . '<button type="button" class="btn" id="whStop" style="display:none;font-size:12px;padding:4px 10px" onclick="whCancel()">Parar</button></div>';
echo '<div class="whBar"><div id="whFill"></div></div>';
echo '<div class="whNums"><div><b>Conversas</b><span id="whChats">—</span></div><div><b>Trazidas</b><span id="whImp">0</span></div>'
    . '<div><b>Já estavam no sistema</b><span id="whExist">0</span></div><div><b>Pedidos ao celular</b><span id="whAsk">0</span></div>'
    . '<div><b>Conversas com erro</b><span id="whFail">0</span></div></div>';
echo '<div id="whWaitTxt" class="whNote" style="display:none"></div>';
echo '<div id="whPhoneNote" class="whNote" style="display:none"></div>';
echo '<div id="whErr" class="whErr" style="display:none"></div>';
echo '<div id="whHint" class="whMuted" style="margin-top:8px;display:none">Pode fechar esta tela: o sistema continua sozinho (a cada minuto).</div>';
echo '</div>';
echo '</section>';

if ($jobs) {
    echo '<section class="card col12"><div style="font-weight:800;margin-bottom:8px">Vezes anteriores</div>';
    echo '<div class="whItem whHead"><div>Quando</div><div>Período</div><div>Situação</div><div>Resultado</div></div>';
    foreach ($jobs as $j) {
        [$st, $cls] = $statusTxt[(string)$j['status']] ?? [(string)$j['status'], 'whGray'];
        $note = (string)($j['last_error'] ?? '') !== '' ? (string)$j['last_error'] : (string)($j['phone_note'] ?? '');
        echo '<div class="whItem"><div><span class="whLbl">Quando: </span>' . h($fmt((int)$j['created_at'])) . '</div>'
            . '<div><span class="whLbl">Período: </span>' . (int)$j['days'] . ' dia(s)</div>'
            . '<div><span class="whTag ' . $cls . '">' . h($st) . '</span></div>'
            . '<div>' . (int)$j['imported'] . ' trazida(s), ' . (int)$j['existing'] . ' já estavam'
            . ((int)($j['phone_requests'] ?? 0) > 0 ? ', ' . (int)$j['phone_requests'] . ' pedido(s) ao celular' : '')
            . ($note !== '' ? '<div class="whErr" style="margin-top:2px">' . h($note) . '</div>' : '') . '</div></div>';
    }
    echo '</section>';
}
echo '</div>';

$initial = $current ? wa_hist_view($current) : null;
?>
<script>
(function () {
  var inst = <?= json_encode($instance) ?>;
  var job = <?= json_encode($initial) ?>;
  var labels = {rodando: ['Trazendo…', 'whWait'], concluida: ['Concluída', 'whOk'], erro: ['Erro', 'whBad'], cancelada: ['Parada', 'whGray']};
  var busy = false, timer = null;
  function $(id) { return document.getElementById(id); }
  function post(data) {
    var fd = new FormData();
    fd.append('instance', inst);
    for (var k in data) fd.append(k, data[k]);
    return fetch('/whatsapp_historico_post.php', {method: 'POST', body: fd, credentials: 'same-origin'})
      .then(function (r) { return r.text(); })
      .then(function (t) { try { return JSON.parse(t); } catch (e) { return {ok: false, error: 'Resposta inesperada do servidor. Tente de novo em instantes.'}; } });
  }
  function show(j) {
    job = j;
    if (!j) return;
    $('whBox').style.display = '';
    var l = labels[j.status] || [j.status, 'whGray'];
    $('whStatus').textContent = l[0];
    $('whStatus').className = 'whTag ' + l[1];
    $('whTitle').textContent = 'Últimos ' + j.days + ' dia(s)' + (j.round > 0 && j.status === 'rodando' ? ' · relendo o que o celular mandou (' + j.round + 'ª vez)' : '');
    $('whFill').style.width = j.percent + '%';
    $('whChats').textContent = j.listed ? (j.pos + ' de ' + j.total) : (j.status === 'rodando' ? 'listando…' : '—');
    $('whImp').textContent = j.imported;
    $('whExist').textContent = j.existing;
    $('whAsk').textContent = j.phone_requests;
    $('whFail').textContent = j.failed;
    $('whWaitTxt').style.display = j.wait > 0 ? '' : 'none';
    $('whWaitTxt').textContent = j.wait > 0 ? 'Esperando o celular mandar as mensagens mais antigas… (' + j.wait + ' s)' : '';
    $('whPhoneNote').style.display = j.phone_note ? '' : 'none';
    $('whPhoneNote').textContent = j.phone_note || '';
    $('whErr').style.display = j.error ? '' : 'none';
    $('whErr').textContent = j.error || '';
    var running = j.status === 'rodando';
    $('whStop').style.display = running ? '' : 'none';
    $('whHint').style.display = running ? '' : 'none';
    var b = $('whBtn');
    if (b) { b.disabled = running; b.textContent = running ? 'Trazendo…' : '📥 Trazer histórico'; }
  }
  function loop() {
    if (!job || job.status !== 'rodando' || busy) return;
    busy = true;
    post({action: 'step', id: job.id}).then(function (r) {
      busy = false;
      if (r.ok && r.job) show(r.job);
      else if (r.error) { $('whErr').style.display = ''; $('whErr').textContent = r.error; }
      if (job && job.status === 'rodando') timer = setTimeout(loop, !r.ok ? 5000 : (job.wait > 0 ? Math.min(5000, job.wait * 1000) : 800));
    }).catch(function () { busy = false; timer = setTimeout(loop, 5000); });
  }
  window.whStart = function (ev) {
    ev.preventDefault();
    var b = $('whBtn');
    b.disabled = true;
    post({action: 'start', days: $('whDays').value, groups: $('whGroups').checked ? '1' : '0', phone: $('whPhone').checked ? '1' : '0'}).then(function (r) {
      if (!r.ok) { b.disabled = false; alert(r.error || 'Não foi possível começar.'); return; }
      show(r.job);
      clearTimeout(timer);
      loop();
    }).catch(function () { b.disabled = false; alert('Sem resposta do servidor. Tente de novo.'); });
    return false;
  };
  window.whCancel = function () {
    if (!job || !confirm('Parar? O que já foi trazido continua no chat.')) return;
    post({action: 'cancel', id: job.id}).then(function (r) { if (r.job) show(r.job); });
  };
  show(job);
  loop();
})();
</script>
<?php
view_footer();
