<?php

declare(strict_types=1);

/**
 * ACOMPANHAMENTO GLOBAL DA CAPTAÇÃO (rodapé de todas as telas).
 *
 * Antes o popup de progresso vivia só em demands_view.php e o run_id ficava
 * apenas na memória do JavaScript: ao recarregar ou trocar de página, o
 * acompanhamento sumia. Agora:
 *  - os runs em andamento ficam no localStorage e também são recuperados do
 *    servidor (demands_dispatch_status.php?active=1) a cada página;
 *  - ao terminar, mostra o resultado e SOME sozinho após alguns segundos;
 *  - com várias captações, os blocos ficam em PÁGINAS (3 por página, 1 no celular)
 *    com um cabeçalho de resumo (rodando / enviadas / com erro), em vez de empilhar
 *    e cobrir a tela; dá para minimizar e limpar as concluídas;
 *  - só a aba visível consulta o servidor (com os cards abrindo em outra guia, várias
 *    abas abertas não multiplicam as consultas); ao voltar para a aba, atualiza na hora.
 *
 * API JS: window.mlDispatchTracker.start(runId, titulo)
 */
function dispatch_tracker_render(): void
{
    $uid = auth_user_id();
    if ($uid === null || !rbac_user_can($uid, 'demands.manage')) {
        return;
    }
    ?>
<style>
#mlDispatchBox{display:none;position:fixed;right:20px;bottom:20px;z-index:9999;width:380px;max-width:calc(100vw - 40px);flex-direction:column;gap:8px}
#mlDispatchBox .mdHead{display:flex;align-items:center;gap:6px;background:#fff;border:1px solid hsl(var(--border));border-radius:12px;box-shadow:0 10px 40px rgba(0,0,0,.18);padding:8px 10px;font-size:12px}
#mlDispatchBox .mdSum{flex:1;min-width:0;line-height:1.35}
#mlDispatchBox .mdSum strong{font-size:13px}
#mlDispatchBox .mdBtn{background:hsl(var(--muted));border:0;border-radius:8px;min-width:28px;height:28px;padding:0 8px;font-size:13px;font-weight:700;cursor:pointer;color:inherit;white-space:nowrap}
#mlDispatchBox .mdBtn[disabled]{opacity:.35;cursor:default}
#mlDispatchBox .mdPage{white-space:nowrap;font-weight:700}
#mlDispatchBox .mdList{display:flex;flex-direction:column;gap:8px}
#mlDispatchBox.mdMin .mdList{display:none}
#mlDispatchBox .mdOk{color:#166534}#mlDispatchBox .mdBad{color:#991b1b}#mlDispatchBox .mdRun{color:#854d0e}
@media (max-width:600px){#mlDispatchBox{right:10px;bottom:10px;max-width:calc(100vw - 20px)}}
</style>
<div id="mlDispatchBox">
  <div class="mdHead">
    <div class="mdSum" data-sum></div>
    <button type="button" class="mdBtn" data-clear title="Fechar as concluídas" style="display:none">Limpar</button>
    <button type="button" class="mdBtn" data-prev aria-label="Página anterior">‹</button>
    <span class="mdPage" data-page>1/1</span>
    <button type="button" class="mdBtn" data-next aria-label="Próxima página">›</button>
    <button type="button" class="mdBtn" data-min aria-label="Minimizar">–</button>
  </div>
  <div class="mdList" data-list></div>
</div>
<script>
(function(){
  var KEY = 'ml_dispatch_runs';
  var MIN_KEY = 'ml_dispatch_min';
  var box = document.getElementById('mlDispatchBox');
  if (!box) return;
  var list = box.querySelector('[data-list]');
  var cards = {};      // runId -> elemento
  var state = {};      // runId -> 'run' | 'ok' | 'bad'
  var finished = {};   // runId -> true (já mostrado como concluído)
  var hidden = {};     // runId -> true (usuário ocultou enquanto rodava; reaparece só com o resultado)
  var timer = null;
  var page = 0;
  var phasePercent = { queued: 10, waiting_extension: 15, starting: 20, creating_group: 40, syncing_members: 55, adding_members: 70, sending: 85, done: 100 };

  function load(){ try { return JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch(e){ return {}; } }
  function save(m){ try { localStorage.setItem(KEY, JSON.stringify(m)); } catch(e){} }
  function remember(id, title){ var m = load(); m[id] = { title: title || '', t: Date.now() }; save(m); }
  function forget(id){ var m = load(); delete m[id]; save(m); }

  function esc(s){ var d = document.createElement('div'); d.textContent = String(s == null ? '' : s); return d.innerHTML; }
  // Celular: 1 bloco por página para não cobrir a tela; computador: 3.
  function pageSize(){ return window.matchMedia && window.matchMedia('(max-width:600px)').matches ? 1 : 3; }
  function isMin(){ try { return localStorage.getItem(MIN_KEY) === '1'; } catch(e){ return false; } }

  function removeCard(id){
    if (cards[id]) { cards[id].remove(); delete cards[id]; }
    delete state[id];
    layout();
  }

  function ensureCard(id, title){
    if (cards[id]) return cards[id];
    var el = document.createElement('div');
    el.style.cssText = 'background:#fff;border:1px solid hsl(var(--border));border-radius:12px;box-shadow:0 10px 40px rgba(0,0,0,.18);overflow:hidden';
    el.innerHTML =
      '<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;padding:10px 14px;background:hsl(var(--primary));color:#fff">' +
        '<strong data-t style="font-size:13px">Captação em andamento…</strong>' +
        '<button type="button" data-x aria-label="Ocultar" style="background:transparent;border:0;color:#fff;font-size:18px;line-height:1;cursor:pointer">&times;</button>' +
      '</div>' +
      '<div style="padding:12px 14px">' +
        '<div data-sub style="font-size:12px;font-weight:700;margin-bottom:6px">' + esc(title) + '</div>' +
        '<div style="height:8px;background:hsl(var(--muted));border-radius:999px;overflow:hidden;margin-bottom:8px"><div data-bar style="height:100%;width:10%;background:hsl(var(--primary));transition:width .4s ease"></div></div>' +
        '<div data-m style="font-size:12px;color:hsl(var(--muted-foreground));line-height:1.5">Na fila…</div>' +
      '</div>';
    el.querySelector('[data-x]').addEventListener('click', function(){
      // Ocultar não cancela a captação; se ainda estiver rodando, volta na próxima página.
      if (finished[id]) forget(id); else hidden[id] = true;
      removeCard(id);
    });
    list.appendChild(el);
    cards[id] = el;
    state[id] = state[id] || 'run';
    layout();
    return el;
  }

  // Paginação + resumo: mais novas primeiro; só a página atual fica visível.
  function layout(){
    var ids = Object.keys(cards).sort(function(a, b){ return Number(b) - Number(a); });
    box.style.display = ids.length ? 'flex' : 'none';
    if (!ids.length) { page = 0; return; }
    var size = pageSize();
    var pages = Math.max(1, Math.ceil(ids.length / size));
    if (page > pages - 1) page = pages - 1;
    if (page < 0) page = 0;
    ids.forEach(function(id, i){
      list.appendChild(cards[id]); // mantém a ordem no DOM
      cards[id].style.display = (i >= page * size && i < (page + 1) * size) ? '' : 'none';
    });
    var run = 0, ok = 0, bad = 0;
    ids.forEach(function(id){ if (state[id] === 'ok') ok++; else if (state[id] === 'bad') bad++; else run++; });
    var parts = [];
    if (run) parts.push('<span class="mdRun">' + run + ' em andamento</span>');
    if (ok) parts.push('<span class="mdOk">' + ok + ' enviada' + (ok > 1 ? 's' : '') + '</span>');
    if (bad) parts.push('<span class="mdBad">' + bad + ' com erro</span>');
    box.querySelector('[data-sum]').innerHTML = '<strong>Captações (' + ids.length + ')</strong><br>' + parts.join(' · ');
    box.querySelector('[data-page]').textContent = (page + 1) + '/' + pages;
    box.querySelector('[data-prev]').disabled = page <= 0;
    box.querySelector('[data-next]').disabled = page >= pages - 1;
    var showPager = pages > 1;
    ['[data-prev]', '[data-page]', '[data-next]'].forEach(function(s){ box.querySelector(s).style.display = showPager ? '' : 'none'; });
    box.querySelector('[data-clear]').style.display = (ok + bad) > 0 ? '' : 'none';
    var min = isMin();
    box.classList.toggle('mdMin', min);
    box.querySelector('[data-min]').textContent = min ? '+' : '–';
    box.querySelector('[data-min]').setAttribute('aria-label', min ? 'Mostrar' : 'Minimizar');
  }

  box.querySelector('[data-prev]').addEventListener('click', function(){ page--; layout(); });
  box.querySelector('[data-next]').addEventListener('click', function(){ page++; layout(); });
  box.querySelector('[data-min]').addEventListener('click', function(){
    try { localStorage.setItem(MIN_KEY, isMin() ? '0' : '1'); } catch(e){}
    layout();
  });
  box.querySelector('[data-clear]').addEventListener('click', function(){
    Object.keys(cards).forEach(function(id){ if (finished[id]) { forget(id); if (cards[id]) { cards[id].remove(); delete cards[id]; } delete state[id]; } });
    layout();
  });
  window.addEventListener('resize', function(){ layout(); });

  function render(run){
    var id = String(run.run_id);
    var stored = load()[id] || {};
    var title = run.demand_title ? ('#' + run.demand_id + ' — ' + run.demand_title) : (stored.title || ('Card #' + run.demand_id));
    if (hidden[id] && !run.done) return;
    var el = ensureCard(id, title);
    el.querySelector('[data-sub]').textContent = title;
    var bar = el.querySelector('[data-bar]'), msg = el.querySelector('[data-m]'), t = el.querySelector('[data-t]');
    if (!run.done) {
      bar.style.width = (phasePercent[run.phase] || 15) + '%';
      msg.textContent = run.phase_message || 'Processando…';
      t.textContent = 'Captação em andamento…';
      return;
    }
    if (finished[id]) return;
    finished[id] = true;
    state[id] = run.success ? 'ok' : 'bad';
    bar.style.width = '100%';
    bar.style.background = run.success ? 'hsl(142 72% 42%)' : 'hsl(0 84% 60%)';
    t.textContent = run.success ? 'Captação enviada ✓' : 'Captação não concluída';
    msg.textContent = run.result_message || (run.success ? 'Captação enviada com sucesso.' : 'O disparo não foi concluído.');
    forget(id);
    layout();
    // Sucesso some sozinho; falha fica até o usuário fechar (para ler o motivo).
    if (run.success) {
      setTimeout(function(){ if (cards[id]) removeCard(id); }, 8000);
    }
    document.dispatchEvent(new CustomEvent('ml-dispatch-done', { detail: run }));
  }

  // Ids a consultar: os guardados (de qualquer aba) + os blocos desta aba que ainda não terminaram
  // (outra aba pode ter recebido o resultado antes e tirado do localStorage).
  function pendingIds(){
    var m = load(), out = {};
    Object.keys(m).forEach(function(id){ if (!finished[id]) out[id] = true; });
    Object.keys(cards).forEach(function(id){ if (!finished[id]) out[id] = true; });
    return Object.keys(out).sort(function(a, b){ return Number(b) - Number(a); }).slice(0, 50);
  }

  function poll(){
    if (document.hidden) { schedule(); return; } // aba em segundo plano não consulta
    var ids = pendingIds();
    var url = ids.length ? ('/demands_dispatch_status.php?run_ids=' + encodeURIComponent(ids.join(','))) : null;
    var p1 = url ? fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(function(r){ return r.json(); }) : Promise.resolve({ ok: true, runs: [] });
    p1.then(function(j){
      if (!j || !j.ok) { schedule(); return; }
      var seen = {};
      (j.runs || []).forEach(function(run){ seen[run.run_id] = true; render(run); });
      // ids que o servidor não conhece mais: descarta (só os que foram consultados agora).
      ids.forEach(function(id){ if (!seen[id]) { forget(id); if (cards[id] && !finished[id]) removeCard(id); } });
      schedule();
    }).catch(function(){ schedule(); });
  }
  function schedule(){
    clearTimeout(timer);
    var pending = pendingIds().length;
    // Com muitas captações, consulta com menos frequência (servidor compartilhado).
    if (pending) timer = setTimeout(poll, pending <= 5 ? 3000 : (pending <= 20 ? 6000 : 10000));
  }
  document.addEventListener('visibilitychange', function(){ if (!document.hidden) { clearTimeout(timer); poll(); } });

  // Recupera do servidor captações em andamento deste usuário (ex.: após recarregar a página).
  fetch('/demands_dispatch_status.php?active=1', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
    .then(function(r){ return r.json(); })
    .then(function(j){
      if (j && j.ok) (j.runs || []).forEach(function(run){ if (!load()[run.run_id]) remember(run.run_id, run.demand_title ? ('#' + run.demand_id + ' — ' + run.demand_title) : ''); });
      poll();
    })
    .catch(function(){ poll(); });

  window.mlDispatchTracker = {
    start: function(runId, title){
      remember(String(runId), title || '');
      ensureCard(String(runId), title || '');
      page = 0; // a nova (mais recente) fica na primeira página
      layout();
      clearTimeout(timer);
      poll();
    }
  };
})();
</script>
<?php
}
