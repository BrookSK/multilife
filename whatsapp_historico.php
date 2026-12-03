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
    // Sem WhatsApp definido: só escolhe sozinho quando há um único possível (com
    // vários, o usuário escolhe, para não trazer o histórico do número errado)
    $instance = '';
    $usable = array_values(array_filter(array_keys($mine), static fn($n) => wa_hist_unsupported_reason((string)$n) === ''));
    if (count($usable) === 1) {
        $instance = (string)$usable[0];
    } elseif (count($mine) === 1) {
        $instance = (string)array_key_first($mine);
    }
}
// Conversa aberta no chat (botão "Histórico"): já vem para conferir
$chatParam = trim((string)($_GET['chat'] ?? ''));
$peekPrefill = $chatParam === '' ? '' : (str_contains($chatParam, '@g.us') || str_contains($chatParam, '@lid') ? $chatParam : (string)preg_replace('/\D+/', '', (string)preg_replace('/@.*$/', '', $chatParam)));
$backUrl = (string)($_GET['de'] ?? '') === 'config' ? '/admin_settings.php?aba=whatsapp-instancias'
    : '/chat_web.php' . ($instance !== '' || $chatParam !== '' ? '?' . http_build_query(array_filter(['ci' => $instance, 'chat' => $chatParam], static fn($v) => $v !== '')) : '');
$why = $instance !== '' ? wa_hist_unsupported_reason($instance) : ($mine ? 'Escolha acima de qual WhatsApp trazer o histórico.' : 'Nenhum WhatsApp vinculado ao seu usuário.');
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
.whCols{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:14px}
.whCol{border:1px solid hsl(var(--border));border-radius:10px;padding:10px;min-width:0}
.whMsg{display:grid;grid-template-columns:86px minmax(0,1fr);gap:8px;padding:5px 0;border-bottom:1px dashed hsl(var(--border));font-size:13px}
.whMsg > div{min-width:0;overflow-wrap:anywhere}
.whMiss{background:#fee2e2}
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
    echo '<label style="flex:1 1 260px">De qual WhatsApp (o mesmo nome que aparece no Chat ao Vivo)<select name="instance" onchange="this.form.submit()">';
    if ($instance === '') {
        echo '<option value="" selected>— Escolha o WhatsApp —</option>';
    }
    foreach ($mine as $n => $r) {
        $ok = wa_hist_unsupported_reason($n) === '';
        $isLive = function_exists('whatsapp_instance_is_live') && whatsapp_instance_is_live($n);
        echo '<option value="' . h($n) . '"' . ($n === $instance ? ' selected' : '') . '>' . h(wa_hist_label($n, $r))
            . ($ok ? ($isLive ? ' · conectado' : ' · sem conexão') : ' · não disponível') . '</option>';
    }
    echo '</select></label>';
    foreach (['de' => (string)($_GET['de'] ?? ''), 'chat' => $chatParam] as $hk => $hv) {
        if ($hv !== '') {
            echo '<input type="hidden" name="' . $hk . '" value="' . h($hv) . '">';
        }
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
        echo '<div class="whMuted" style="margin-top:8px">Acabou de conectar pelo QR Code? O celular manda o histórico para a conexão nova aos poucos, e pode levar alguns minutos. '
            . 'Se faltar alguma mensagem, espere um pouco e rode de novo, ou confira a conversa abaixo.</div>';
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

// Conferir uma conversa: o que a API do WhatsApp tem x o que o sistema tem
if ($instance !== '' && $why === '') {
    echo '<section class="card col12">';
    echo '<div style="font-weight:800;margin-bottom:4px">Conferir uma conversa</div>';
    echo '<div class="whMuted" style="margin-bottom:10px">Mostra as últimas mensagens que este WhatsApp tem guardadas para um contato e as que estão no sistema. '
        . 'Se a mensagem não aparece nem do lado do WhatsApp, ela não chegou a esta conexão.</div>';
    echo '<form class="whRow" onsubmit="return whPeek(event)">';
    echo '<label style="flex:1 1 240px">Número do contato (com DDD) ou grupo<input id="whPeekNum" value="' . h($peekPrefill) . '" placeholder="Ex.: 17 99119-0528" inputmode="tel"></label>';
    echo '<button class="btn" type="submit" id="whPeekBtn">🔎 Conferir</button>';
    echo '<button class="btn btnPrimary" type="button" id="whPeekImport" style="display:none" onclick="whImportOne()">📥 Trazer esta conversa</button>';
    echo '</form>';
    echo '<div id="whPeekOut" style="margin-top:12px"></div>';
    echo '</section>';
}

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
  // ---- Conferir uma conversa
  var peekJid = '';
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function when(ts) {
    if (!ts) return '—';
    var d = new Date(ts * 1000), p = function (n) { return (n < 10 ? '0' : '') + n; };
    return p(d.getDate()) + '/' + p(d.getMonth() + 1) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
  }
  function list(items, mark) {
    if (!items.length) return '<div class="whMuted">Nenhuma mensagem.</div>';
    return items.map(function (m) {
      var miss = mark && !m.in_system;
      return '<div class="whMsg' + (miss ? ' whMiss' : '') + '"><div>' + esc(when(m.ts)) + '</div><div><b>' + (m.from_me ? 'Enviada' : 'Recebida') + ':</b> ' + esc(m.text || '(sem texto)')
        + (miss ? ' <span class="whTag whBad">falta no sistema</span>' : '') + '</div></div>';
    }).join('');
  }
  // Situação do número no GOWA (quando ele não tem nada da conversa)
  function diagHtml(d) {
    if (!d) return '';
    var st = {open: 'conectado', connecting: 'conectando', close: 'desconectado'}[d.state] || (d.state || '—');
    var rows = '<div class="whNums" style="margin-bottom:8px"><div><b>Versão do GOWA</b>' + esc(d.version || 'não informada') + (d.old ? ' <span class="whTag whBad">antiga</span>' : '') + '</div>'
      + '<div><b>Aparelho no GOWA</b>' + esc(d.device_id || '—') + '</div><div><b>Situação</b>' + esc(st) + '</div>'
      + '<div><b>Número conectado</b>' + esc((d.jid || '—').replace(/[:@].*$/, '')) + '</div>'
      + '<div><b>Conversas guardadas no GOWA</b>' + (d.chats_total === null ? '—' : esc(d.chats_total)) + '</div></div>';
    var recent = d.recent && d.recent.length ? '<div class="whMuted" style="margin-bottom:6px">Conversas mais recentes que o GOWA tem: '
      + d.recent.map(function (c) { return esc((c.name || c.jid) + ' (' + when(c.ts) + ')'); }).join(' · ') + '</div>' : '';
    return '<div class="whCol" style="margin-bottom:12px"><b>Situação deste número no GOWA</b>' + rows + recent
      + (d.verdict ? '<div class="whNote" style="font-size:13px;font-weight:600">' + esc(d.verdict) + '</div>' : '') + '</div>';
  }
  window.whPeek = function (ev) {
    if (ev) ev.preventDefault();
    var n = $('whPeekNum').value.trim();
    if (!n) return false;
    var b = $('whPeekBtn');
    b.disabled = true;
    $('whPeekOut').innerHTML = '<div class="whMuted">Conferindo…</div>';
    post({action: 'peek', chat: n}).then(function (r) {
      b.disabled = false;
      if (!r.ok) { $('whPeekOut').innerHTML = '<div class="whErr">' + esc(r.error || 'Não foi possível conferir.') + '</div>' + diagHtml(r.diag); $('whPeekImport').style.display = 'none'; return; }
      var p = r.peek;
      peekJid = p.api_jid;
      var missing = p.api.filter(function (m) { return !m.in_system; }).length;
      var head = !p.api.length
        ? '<div class="whErr" style="margin-bottom:10px">Este WhatsApp não tem nenhuma mensagem guardada com ' + esc(p.api_jid || n) + '. As mensagens dessa conversa não chegaram a esta conexão: confira se é o WhatsApp certo (o nome aparece embaixo do contato no Chat ao Vivo).</div>'
        : (missing ? '<div class="whNote" style="margin-bottom:10px">' + missing + ' mensagem(ns) estão no WhatsApp e faltam no sistema: use "Trazer esta conversa".</div>'
                   : '<div class="whMuted" style="margin-bottom:10px">Tudo o que o WhatsApp tem guardado já está no sistema. Se falta mensagem no celular, ela não chegou a esta conexão.</div>');
      if (p.found_by_name) head = '<div class="whMuted" style="margin-bottom:6px">O GOWA guarda esta conversa com outro identificador (' + esc(p.api_jid) + '): encontrada pelo nome "' + esc(p.found_by_name) + '".</div>' + head;
      $('whPeekOut').innerHTML = head + diagHtml(r.diag) + '<div class="whCols"><div class="whCol"><b>No WhatsApp (o que esta conexão recebeu)</b>' + list(p.api, true)
        + '</div><div class="whCol"><b>No sistema</b>' + list(p.system, false) + '</div></div>';
      $('whPeekImport').style.display = p.api.length ? '' : 'none';
    }).catch(function () { b.disabled = false; $('whPeekOut').innerHTML = '<div class="whErr">Sem resposta do servidor.</div>'; });
    return false;
  };
  window.whImportOne = function () {
    if (!peekJid) return;
    var b = $('whPeekImport');
    b.disabled = true;
    post({action: 'start', days: $('whDays') ? $('whDays').value : '7', groups: '1', phone: $('whPhone') && $('whPhone').checked ? '1' : '0', chat: peekJid}).then(function (r) {
      b.disabled = false;
      if (!r.ok) { alert(r.error || 'Não foi possível começar.'); return; }
      if (r.reused) alert('Já existe uma sincronização rodando para este WhatsApp: acompanhe o andamento acima.');
      show(r.job);
      clearTimeout(timer);
      var waitDone = function () { if (job && job.status === 'rodando') { setTimeout(waitDone, 1500); } else { whPeek(); } };
      loop();
      waitDone();
    });
  };
  show(job);
  loop();
  if ($('whPeekNum') && $('whPeekNum').value) whPeek();
})();
</script>
<?php
view_footer();
