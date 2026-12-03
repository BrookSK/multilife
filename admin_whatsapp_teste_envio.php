<?php

declare(strict_types=1);

/**
 * Envio de teste programado: escolhe WhatsApps do sistema, um número de destino e
 * o intervalo; o sistema manda uma mensagem a cada intervalo (app/wa_test_sender.php).
 */

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('admin.settings.manage');

wa_test_ensure_schema();
// Situação de cada número no GOWA (no máximo 1 vez por minuto) para o "conectado agora"
if (function_exists('wa_provider_in_use') && wa_provider_in_use('gowa') && function_exists('wa_gowa_configured') && wa_gowa_configured()) {
    try { wa_gowa_poll_states(); } catch (Throwable $e) {}
}

$instances = whatsapp_list_all_instances();
$instRows = [];
foreach ($instances as $ir) {
    $instRows[(string)$ir['instance_name']] = $ir;
}
$schedules = wa_test_schedules();
$editId = (int)($_GET['id'] ?? 0);
$edit = $editId > 0 ? wa_test_schedule($editId) : null;
$showForm = $edit !== null || isset($_GET['novo']) || !$schedules;
$recent = wa_test_recent_sends(0, 60);
$names = [];
foreach ($schedules as $s) {
    $names[(int)$s['id']] = (string)$s['name'];
}

$label = static function (string $inst) use ($instRows): string {
    return wa_instance_label($inst, $instRows[$inst] ?? null);
};
$fmtWhen = static function (int $ts): string {
    if ($ts <= 0) {
        return '—';
    }
    return date('d/m') === date('d/m', $ts) ? date('H:i', $ts) : date('d/m H:i', $ts);
};

view_header('Envio de teste programado');

echo '<style>
.wtGrid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:14px}
.wtInst{display:flex !important;gap:10px;align-items:flex-start;padding:10px 12px;border:1px solid hsl(var(--border));border-radius:10px;cursor:pointer;font-weight:600 !important;min-width:0}
.wtInst input{margin-top:3px;flex:0 0 18px;width:18px;height:18px}
.wtInst span{min-width:0;overflow-wrap:anywhere}
.wtSub{display:block;font-weight:400;font-size:12px;color:hsl(var(--muted-foreground))}
.wtDot{display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:4px;vertical-align:middle}
.wtOn{background:#16a34a}.wtOff{background:#9ca3af}
.wtTag{display:inline-block;font-size:11px;font-weight:700;border-radius:999px;padding:2px 8px}
.wtOk{background:#dcfce7;color:#166534}.wtBad{background:#fee2e2;color:#991b1b}.wtWait{background:#fef9c3;color:#854d0e}.wtGray{background:#f1f5f9;color:#475569}
.wtCard{border:1px solid hsl(var(--border));border-radius:12px;padding:14px;min-width:0}
.wtRow{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.wtMeta{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:8px;margin-top:10px;font-size:13px}
.wtMeta div{min-width:0;overflow-wrap:anywhere}
.wtMeta b{display:block;font-size:11px;color:hsl(var(--muted-foreground));font-weight:600}
.wtErr{font-size:12px;color:#991b1b;margin-top:6px;line-height:1.4;overflow-wrap:anywhere}
.wtMuted{font-size:12px;color:hsl(var(--muted-foreground));line-height:1.5}
.wtList{font-size:13px}
.wtItem{display:grid;grid-template-columns:90px minmax(0,1fr) minmax(0,1fr) minmax(0,1.4fr);gap:10px;padding:8px 4px;border-bottom:1px solid hsl(var(--border));overflow-wrap:anywhere}
.wtItem > div{min-width:0}
.wtHead{font-weight:700;font-size:12px;color:hsl(var(--muted-foreground))}
.wtLbl{display:none}
.wtBtns form{margin:0}
@media (max-width:600px){.wtItem{grid-template-columns:1fr;gap:2px}.wtHead{display:none}.wtLbl{display:inline;color:hsl(var(--muted-foreground))}}
</style>';

echo '<div class="grid">';

echo '<section class="card col12">';
echo '<div style="display:flex;align-items:flex-end;justify-content:space-between;gap:12px;flex-wrap:wrap">';
echo '<div style="min-width:0"><div style="font-size:22px;font-weight:900">Envio de teste programado</div>';
echo '<div class="wtMuted" style="font-size:14px;margin-top:6px;max-width:760px">Escolha um ou mais WhatsApps do sistema, o número que vai receber e de quanto em quanto tempo. '
    . 'O sistema manda uma mensagem a cada intervalo, alternando entre os WhatsApps escolhidos ou por todos de uma vez. '
    . 'As mensagens aparecem no Chat ao Vivo e o resultado de cada envio fica na lista abaixo.</div></div>';
echo '<div class="wtRow"><a class="btn" href="/admin_settings.php">← Configurações</a>';
if (!$showForm) {
    echo '<a class="btn btnPrimary" href="/admin_whatsapp_teste_envio.php?novo=1">+ Nova programação</a>';
}
echo '</div></div>';
echo '</section>';

// ---------------------------------------------------------------------------
// Formulário (nova / editar)
// ---------------------------------------------------------------------------
if ($showForm) {
    $f = $edit ?? ['id' => 0, 'name' => '', 'instances' => '[]', 'phone' => '', 'message' => WA_TEST_DEFAULT_MESSAGE, 'interval_minutes' => 15, 'mode' => 'alternar', 'active' => 1];
    $chosen = wa_test_schedule_instances($f);
    echo '<section class="card col12">';
    echo '<div style="font-weight:800;font-size:16px;margin-bottom:12px">' . ($edit ? 'Editar programação' : 'Nova programação') . '</div>';
    echo '<form method="post" action="/admin_whatsapp_teste_envio_post.php" style="display:grid;gap:14px">';
    echo '<input type="hidden" name="action" value="save"><input type="hidden" name="id" value="' . (int)$f['id'] . '">';

    echo '<div><div style="font-weight:700;margin-bottom:8px">WhatsApps que vão enviar</div>';
    if (!$instances) {
        echo '<div class="wtMuted">Nenhum WhatsApp cadastrado. Conecte um em Configurações → WhatsApp Conexão.</div>';
    } else {
        echo '<div class="wtGrid">';
        foreach ($instances as $ir) {
            $n = (string)$ir['instance_name'];
            $live = whatsapp_instance_is_live($n);
            $prov = function_exists('wa_instance_provider') ? wa_provider_label(wa_instance_provider($n)) : '';
            echo '<label class="wtInst"><input type="checkbox" name="instances[]" value="' . h($n) . '"' . (in_array($n, $chosen, true) ? ' checked' : '') . '>';
            echo '<span>' . h($label($n)) . '<span class="wtSub"><span class="wtDot ' . ($live ? 'wtOn' : 'wtOff') . '"></span>' . ($live ? 'conectado agora' : 'sem conexão agora') . ($prov !== '' ? ' · ' . h(preg_replace('/\s*\(.*$/', '', $prov)) : '') . '</span></span></label>';
        }
        echo '</div>';
    }
    echo '</div>';

    echo '<div class="wtGrid">';
    echo '<label>Número que vai receber<input name="phone" value="' . h((string)$f['phone']) . '" placeholder="Ex.: 17 99999-9999" inputmode="tel" required>'
        . '<span class="helpText">DDD + número. O 55 do Brasil entra sozinho.</span></label>';
    echo '<label>A cada quantos minutos<input name="interval_minutes" type="number" min="' . WA_TEST_MIN_INTERVAL . '" max="' . WA_TEST_MAX_INTERVAL . '" value="' . (int)$f['interval_minutes'] . '" required>'
        . '<span class="helpText">Ex.: 10 ou 15. O envio sai pelo cron que roda a cada minuto.</span></label>';
    echo '<label>Nome (para achar na lista)<input name="name" value="' . h((string)$f['name']) . '" maxlength="120" placeholder="Ex.: Teste GOWA a cada 15 min"></label>';
    echo '</div>';

    echo '<div><div style="font-weight:700;margin-bottom:8px">Quando houver mais de um WhatsApp</div><div class="wtGrid">';
    foreach (['alternar' => ['Alternar', 'Uma mensagem por intervalo, cada vez por um dos WhatsApps (um depois do outro).'],
              'todos' => ['Todos de uma vez', 'A cada intervalo, cada WhatsApp escolhido manda a sua mensagem.']] as $mk => [$mt, $md]) {
        echo '<label class="wtInst"><input type="radio" name="mode" value="' . $mk . '"' . ((string)$f['mode'] === $mk ? ' checked' : '') . '>'
            . '<span>' . h($mt) . '<span class="wtSub">' . h($md) . '</span></span></label>';
    }
    echo '</div></div>';

    echo '<label>Mensagem<textarea name="message" rows="4" maxlength="2000">' . h((string)$f['message']) . '</textarea>'
        . '<span class="helpText">Pode usar {contador} (número do envio), {whatsapp} (quem enviou), {hora}, {data} e {destino}. '
        . 'Mandar sempre o mesmo texto, muitas vezes, pelo mesmo número pode levar o WhatsApp a bloquear: use intervalos folgados.</span></label>';

    echo '<label class="wtInst" style="max-width:420px"><input type="checkbox" name="active" value="1"' . (!empty($f['active']) ? ' checked' : '') . '>'
        . '<span>Ligada<span class="wtSub">Desligada, a programação fica salva e não envia.</span></span></label>';

    echo '<div class="wtRow"><button class="btn btnPrimary" type="submit">Salvar</button>';
    if ($schedules) {
        echo '<a class="btn" href="/admin_whatsapp_teste_envio.php">Cancelar</a>';
    }
    echo '</div>';
    echo '</form>';
    echo '</section>';
}

// ---------------------------------------------------------------------------
// Programações
// ---------------------------------------------------------------------------
if ($schedules) {
    echo '<section class="card col12">';
    echo '<div style="font-weight:800;font-size:16px;margin-bottom:12px">Programações</div>';
    echo '<div style="display:grid;gap:12px">';
    foreach ($schedules as $s) {
        $sid = (int)$s['id'];
        $insts = wa_test_schedule_instances($s);
        $on = (int)$s['active'] === 1;
        $next = (int)$s['next_run_at'];
        $instTxt = implode(', ', array_map(static function ($n) use ($label) {
            return $label($n) . (whatsapp_instance_is_live($n) ? '' : ' (sem conexão agora)');
        }, $insts));
        if ((string)$s['mode'] === 'alternar' && count($insts) > 1) {
            $nextInst = $insts[(int)$s['rotate_index'] % count($insts)];
            $instTxt .= ' · próximo: ' . $label($nextInst);
        }
        echo '<div class="wtCard">';
        echo '<div class="wtRow" style="justify-content:space-between"><div style="font-weight:800;min-width:0;overflow-wrap:anywhere">' . h((string)$s['name']) . '</div>'
            . '<span class="wtTag ' . ($on ? 'wtOk' : 'wtGray') . '">' . ($on ? 'Ligada' : 'Desligada') . '</span></div>';
        echo '<div class="wtMeta">';
        echo '<div><b>Envia para</b>' . h((string)$s['phone']) . '</div>';
        echo '<div><b>Intervalo</b>a cada ' . (int)$s['interval_minutes'] . ' min · ' . ((string)$s['mode'] === 'todos' ? 'todos de uma vez' : 'alternando') . '</div>';
        echo '<div><b>Próximo envio</b>' . ($on ? ($next <= time() ? 'na próxima rodada (até 1 min)' : h($fmtWhen($next))) : '—') . '</div>';
        echo '<div><b>Enviadas / falharam</b>' . (int)$s['sent_count'] . ' / ' . (int)$s['fail_count'] . '</div>';
        echo '<div style="grid-column:1/-1"><b>WhatsApps</b>' . h($instTxt !== '' ? $instTxt : '—') . '</div>';
        echo '</div>';
        if ((string)($s['last_result'] ?? '') !== '') {
            $lastOk = true;
            foreach (explode(' · ', (string)$s['last_result']) as $part) {
                if (!str_ends_with($part, ': enviada')) {
                    $lastOk = false;
                }
            }
            echo '<div class="' . ($lastOk ? 'wtMuted' : 'wtErr') . '" style="margin-top:8px">Último envio (' . h($fmtWhen((int)$s['last_run_at'])) . '): ' . h((string)$s['last_result']) . '</div>';
        }
        echo '<div class="wtRow wtBtns" style="margin-top:12px">';
        echo '<form method="post" action="/admin_whatsapp_teste_envio_post.php"><input type="hidden" name="action" value="send_now"><input type="hidden" name="id" value="' . $sid . '"><button class="btn btnPrimary" type="submit">Enviar agora</button></form>';
        echo '<form method="post" action="/admin_whatsapp_teste_envio_post.php"><input type="hidden" name="action" value="' . ($on ? 'pause' : 'resume') . '"><input type="hidden" name="id" value="' . $sid . '"><button class="btn" type="submit">' . ($on ? 'Desligar' : 'Ligar') . '</button></form>';
        echo '<a class="btn" href="/admin_whatsapp_teste_envio.php?id=' . $sid . '">Editar</a>';
        echo '<form method="post" action="/admin_whatsapp_teste_envio_post.php" onsubmit="return confirm(\'Excluir esta programação e o histórico dela?\')"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="' . $sid . '"><button class="btn btnDanger" type="submit">Excluir</button></form>';
        echo '</div>';
        echo '</div>';
    }
    echo '</div>';
    echo '</section>';
}

// ---------------------------------------------------------------------------
// Últimos envios
// ---------------------------------------------------------------------------
echo '<section class="card col12">';
echo '<div style="font-weight:800;font-size:16px;margin-bottom:6px">Últimos envios</div>';
if (!$recent) {
    echo '<div class="wtMuted">Nenhum envio de teste ainda.</div>';
} else {
    echo '<div class="wtList"><div class="wtItem wtHead"><div>Horário</div><div>Programação</div><div>WhatsApp</div><div>Resultado</div></div>';
    foreach ($recent as $r) {
        $ok = (int)$r['ok'] === 1;
        echo '<div class="wtItem">';
        echo '<div><span class="wtLbl">Horário </span>' . h(date('d/m H:i:s', (int)$r['sent_at'])) . '</div>';
        echo '<div><span class="wtLbl">Programação </span>' . h($names[(int)$r['schedule_id']] ?? ('#' . (int)$r['schedule_id'])) . ' → ' . h((string)$r['phone']) . '</div>';
        echo '<div><span class="wtLbl">WhatsApp </span>' . h($label((string)$r['instance_name'])) . '</div>';
        echo '<div>' . ($ok ? '<span class="wtTag wtOk">Enviada</span>' : '<span class="wtTag wtBad">Não enviada</span>')
            . ($r['ms'] !== null ? ' <span class="wtMuted">' . number_format((int)$r['ms'] / 1000, 1, ',', '') . ' s</span>' : '')
            . (!$ok && (string)($r['error'] ?? '') !== '' ? '<div class="wtErr">' . h((string)$r['error']) . '</div>' : '') . '</div>';
        echo '</div>';
    }
    echo '</div>';
}
echo '</section>';

echo '</div>';

view_footer();
