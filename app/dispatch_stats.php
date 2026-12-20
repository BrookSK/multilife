<?php

declare(strict_types=1);

/**
 * CONTAGEM DO DIA DAS CAPTAÇÕES ("Realizar Captação", "Captar esta" e captação automática).
 *
 * Mostra quantas captações saíram hoje, quantas estão na fila de processamento agora e
 * quantas deram erro, para quem dispara vários cards saber se chegaram todas.
 * Só lê (demand_dispatch_runs e demand_dispatch_logs); não muda nada no disparo.
 * Usada em demands_list.php, admin_captacao_automatica.php e demands_dispatch_stats.php
 * (atualização da tela a cada 20 s).
 */

/** Meia-noite de hoje (Brasília) no relógio do banco (o MySQL pode estar em outro fuso). */
function dispatch_stats_db_midnight(): string
{
    $offset = 0;
    try {
        $dbNow = (string)db()->query('SELECT NOW()')->fetchColumn();
        $ts = strtotime($dbNow);
        if ($ts !== false) {
            $offset = $ts - time();
        }
    } catch (Throwable $e) {}
    return date('Y-m-d H:i:s', (int)strtotime('today') + $offset);
}

/**
 * @return array{ok:bool, disparadas:int, enviadas:int, erros:int, canceladas:int, na_fila:int,
 *   aguardando_extensao:int, executando:int, em_aberto:int, mensagens:int, confirmadas:int|null,
 *   minhas_disparadas:int, minhas_enviadas:int, minhas_em_aberto:int, atualizado:string}
 */
function dispatch_stats_today(?int $userId = null): array
{
    $out = ['ok' => false, 'disparadas' => 0, 'enviadas' => 0, 'erros' => 0, 'canceladas' => 0, 'na_fila' => 0,
        'aguardando_extensao' => 0, 'executando' => 0, 'em_aberto' => 0, 'mensagens' => 0, 'confirmadas' => null,
        'minhas_disparadas' => 0, 'minhas_enviadas' => 0, 'minhas_em_aberto' => 0, 'atualizado' => date('H:i:s')];
    try {
        demand_dispatch_ensure_run_columns();
        $mid = dispatch_stats_db_midnight();
        $uid = (int)($userId ?? 0);

        // Captações de hoje (só o disparo completo: group_jid vazio).
        $st = db()->prepare("SELECT
                COUNT(*) AS disparadas,
                SUM(status IN ('completed','completed_with_errors')) AS enviadas,
                SUM(status = 'failed' AND phase <> 'cancelled') AS erros,
                SUM(status = 'failed' AND phase = 'cancelled') AS canceladas,
                SUM(created_by_user_id = :u1) AS minhas_disparadas,
                SUM(created_by_user_id = :u2 AND status IN ('completed','completed_with_errors')) AS minhas_enviadas
            FROM demand_dispatch_runs WHERE group_jid = '' AND created_at >= :mid");
        $st->execute(['u1' => $uid, 'u2' => $uid, 'mid' => $mid]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        foreach (['disparadas', 'enviadas', 'erros', 'canceladas', 'minhas_disparadas', 'minhas_enviadas'] as $k) {
            $out[$k] = (int)($r[$k] ?? 0);
        }

        // Fila de processamento agora (inclui as de ontem que ainda esperam, ex.: fora do horário).
        $st = db()->prepare("SELECT
                SUM(status = 'queued') AS na_fila,
                SUM(status = 'processing' AND phase = 'waiting_extension') AS aguardando_extensao,
                SUM(status = 'processing' AND phase <> 'waiting_extension') AS executando,
                SUM(created_by_user_id = :u1) AS minhas_em_aberto
            FROM demand_dispatch_runs WHERE group_jid = '' AND status IN ('queued','processing')
              AND created_at > DATE_SUB(NOW(), INTERVAL 3 DAY)");
        $st->execute(['u1' => $uid]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        foreach (['na_fila', 'aguardando_extensao', 'executando', 'minhas_em_aberto'] as $k) {
            $out[$k] = (int)($r[$k] ?? 0);
        }
        $out['em_aberto'] = $out['na_fila'] + $out['aguardando_extensao'] + $out['executando'];

        // Mensagens de captação que saíram hoje e as que o WhatsApp confirmou (entregue/lida).
        $hasAck = false;
        try {
            $hasAck = (bool)db()->query("SHOW COLUMNS FROM demand_dispatch_logs LIKE 'ext_ack'")->fetch();
        } catch (Throwable $e) {}
        $st = db()->prepare("SELECT COUNT(*) AS mensagens" . ($hasAck ? ', SUM(ext_ack >= 2) AS confirmadas' : '')
            . " FROM demand_dispatch_logs WHERE dispatch_status = 'sent' AND created_at >= :mid");
        $st->execute(['mid' => $mid]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $out['mensagens'] = (int)($r['mensagens'] ?? 0);
        $out['confirmadas'] = $hasAck ? (int)($r['confirmadas'] ?? 0) : null;
        $out['ok'] = true;
    } catch (Throwable $e) {
        error_log('[DISPATCH_STATS] ' . $e->getMessage());
    }
    return $out;
}

/** Painel "Captações de hoje" (atualiza sozinho a cada 20 s enquanto a aba está aberta). */
function dispatch_stats_render(): void
{
    $uid = auth_user_id();
    if ($uid === null || !rbac_user_can((int)$uid, 'demands.manage')) {
        return;
    }
    $s = dispatch_stats_today((int)$uid);
    $tiles = [
        ['disparadas', 'captações disparadas hoje', ''],
        ['enviadas', 'enviadas com sucesso', 'ok'],
        ['em_aberto', 'na fila de processamento agora', 'wait'],
        ['erros', 'com erro hoje', 'bad'],
        ['mensagens', 'mensagens no grupo hoje', ''],
    ];
    if ($s['confirmadas'] !== null) {
        $tiles[] = ['confirmadas', 'confirmadas pelo WhatsApp', 'ok'];
    }
    echo '<style>
.dsBox{margin-top:14px;border:1px solid hsl(var(--border));border-radius:12px;padding:12px}
.dsHead{display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;align-items:baseline;margin-bottom:10px}
.dsTitle{font-weight:800;font-size:14px}
.dsSmall{font-size:12px;color:hsl(var(--muted-foreground));line-height:1.5}
.dsNums{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:8px}
.dsNum{border:1px solid hsl(var(--border));border-radius:10px;padding:8px 10px;min-width:0}
.dsNum b{display:block;font-size:22px;line-height:1.1}
.dsNum span{font-size:12px;color:hsl(var(--muted-foreground))}
.dsNum.ok b{color:#166534}.dsNum.wait b{color:#854d0e}.dsNum.bad b{color:#991b1b}
.dsNum.bad.on{border-color:#fca5a5;background:#fff1f2}
@media (max-width:420px){.dsNums{grid-template-columns:1fr 1fr}}
</style>';
    echo '<div class="dsBox" id="dsBox">';
    echo '<div class="dsHead"><div class="dsTitle">📊 Captações de hoje</div><div class="dsSmall">Atualizado às <span data-ds="atualizado">' . h($s['atualizado']) . '</span> · atualiza sozinho</div></div>';
    echo '<div class="dsNums">';
    foreach ($tiles as [$k, $label, $cls]) {
        $v = (int)($s[$k] ?? 0);
        echo '<div class="dsNum ' . $cls . ($cls === 'bad' && $v > 0 ? ' on' : '') . '"><b data-ds="' . h($k) . '">' . $v . '</b><span>' . h($label) . '</span></div>';
    }
    echo '</div>';
    echo '<div class="dsSmall" style="margin-top:8px">Na fila agora: <strong data-ds="na_fila">' . $s['na_fila'] . '</strong> esperando começar · '
        . '<strong data-ds="aguardando_extensao">' . $s['aguardando_extensao'] . '</strong> esperando a extensão do WhatsApp (pausa de segurança ou extensão fechada) · '
        . '<strong data-ds="executando">' . $s['executando'] . '</strong> rodando. '
        . 'Suas: <strong data-ds="minhas_disparadas">' . $s['minhas_disparadas'] . '</strong> disparadas hoje, '
        . '<strong data-ds="minhas_enviadas">' . $s['minhas_enviadas'] . '</strong> enviadas e <strong data-ds="minhas_em_aberto">' . $s['minhas_em_aberto'] . '</strong> na fila.'
        . ' Canceladas hoje: <strong data-ds="canceladas">' . $s['canceladas'] . '</strong>.</div>';
    echo '</div>';
    ?>
<script>
(function(){
  var box = document.getElementById('dsBox');
  if (!box) return;
  function refresh(){
    if (document.hidden) return;
    fetch('/demands_dispatch_stats.php', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function(r){ return r.json(); })
      .then(function(j){
        if (!j || !j.ok) return;
        box.querySelectorAll('[data-ds]').forEach(function(el){
          var k = el.getAttribute('data-ds');
          if (j[k] === undefined || j[k] === null) return;
          el.textContent = j[k];
          var tile = el.closest('.dsNum');
          if (tile && tile.classList.contains('bad')) tile.classList.toggle('on', parseInt(j[k], 10) > 0);
        });
      })
      .catch(function(){});
  }
  setInterval(refresh, 20000);
  // Quando uma captação acompanhada termina, atualiza na hora.
  document.addEventListener('ml-dispatch-done', function(){ setTimeout(refresh, 1500); });
})();
</script>
<?php
}
