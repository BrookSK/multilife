<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('admin.settings.manage');

$webhookToken = (string)admin_setting_get('zoho_billing.webhook_token', '');
$testMode = admin_setting_get('zoho_billing.test_mode', '0') === '1';
$testPhone = (string)admin_setting_get('zoho_billing.test_phone', '');
$sendRules = zoho_billing_send_rules();
$queue = zoho_billing_queue_summary();
$preferredInstance = (string)admin_setting_get('zoho_billing.preferred_instance', 'financeiro');
$template = zoho_billing_get_template();

// Monta a URL pública do webhook.
$baseUrl = rtrim((string)admin_setting_get('app.public_base_url', ''), '/');
if ($baseUrl === '') {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $baseUrl = $scheme . '://' . $host;
}
$webhookUrl = $baseUrl . '/zoho_billing_webhook.php';

// Pré-visualização da mensagem com dados de exemplo.
$sample = zoho_billing_sample_payload();
$previewMessage = zoho_billing_build_message($sample, $template);

view_header('Zoho Faturamento → WhatsApp');

echo '<style>
.zbGrid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px}
.zbStats{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px}
.zbStat{border:1px solid hsl(var(--border));border-radius:10px;padding:10px 12px;min-width:0}
.zbStat b{display:block;font-size:18px}
.zbStat span{font-size:12px;color:hsl(var(--muted-foreground));line-height:1.4}
.zbList{margin-top:14px;font-size:13px}
.zbItem{display:grid;grid-template-columns:110px minmax(0,1fr) minmax(0,1.3fr);gap:10px;padding:9px 4px;border-bottom:1px solid hsl(var(--border));overflow-wrap:anywhere}
.zbItem > div{min-width:0}
.zbHead{font-weight:700;font-size:12px;color:hsl(var(--muted-foreground))}
.zbLbl{display:none}
.zbTag{display:inline-block;font-size:11px;font-weight:700;border-radius:999px;padding:2px 8px}
.zbOk{background:#dcfce7;color:#166534}.zbBad{background:#fee2e2;color:#991b1b}.zbWait{background:#fef9c3;color:#854d0e}
.zbErr{font-size:12px;color:#991b1b;margin-top:3px;line-height:1.4}
.zbMuted{font-size:12px;color:hsl(var(--muted-foreground))}
@media (max-width:600px){.zbItem{grid-template-columns:1fr;gap:3px}.zbHead{display:none}.zbLbl{display:inline;color:hsl(var(--muted-foreground))}.zbWhen{font-size:12px}}
</style>';

echo '<div class="grid">';

if ($sendRules['paused']) {
    echo '<section class="card col12" style="background:#fffbeb;border-color:#fcd34d"><div style="color:#92400e;font-size:14px;line-height:1.6"><strong>Envios do Zoho pausados.</strong> Os formulários continuam chegando e esperam na fila (' . (int)$queue['waiting'] . ' agora). <a href="#envios">Retomar</a></div></section>';
}

// Cabeçalho
echo '<section class="card col12">';
echo '<div style="display:flex;align-items:flex-end;justify-content:space-between;gap:12px;flex-wrap:wrap">';
echo '<div>';
echo '<div style="font-size:22px;font-weight:900">Zoho Faturamento → WhatsApp</div>';
echo '<div style="margin-top:6px;color:hsl(var(--muted-foreground));font-size:14px;line-height:1.6">Recebe o webhook do formulário de faturamento do Zoho Forms e envia uma mensagem de WhatsApp para o telefone informado. Os envios são enfileirados e processados em segundo plano, suportando muitos formulários ao mesmo tempo sem perder mensagens.</div>';
echo '</div>';
echo '<div style="display:flex;gap:10px;flex-wrap:wrap">';
echo '<a class="btn" href="/admin_settings.php">Voltar para Configurações</a>';
echo '</div>';
echo '</div>';
echo '</section>';

// URL do webhook
echo '<section class="card col12">';
echo '<div class="formSectionTitle" style="font-weight:700;margin-bottom:10px">URL do Webhook</div>';
echo '<div style="color:hsl(var(--muted-foreground));font-size:14px;margin-bottom:10px">Configure esta URL no Zoho Forms (Integrações → Webhooks) usando o método <strong>POST</strong>.</div>';
echo '<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">';
echo '<input type="text" readonly value="' . h($webhookUrl) . '" id="zohoWebhookUrl" style="flex:1 1 220px;min-width:0;width:100%;font-family:monospace">';
echo '<button type="button" class="btn" onclick="zohoCopyUrl()">Copiar</button>';
echo '</div>';
if ($webhookToken !== '') {
    echo '<div style="margin-top:10px;color:hsl(var(--muted-foreground));font-size:13px">Token de segurança ativo. Envie no header <code>X-Webhook-Token</code>, ou como <code>?token=</code> na URL, ou no campo <code>token</code> do formulário.</div>';
}
echo '</section>';

// Formulário de configurações
echo '<section class="card col12">';
echo '<form method="post" action="/admin_zoho_billing_post.php" style="display:grid;gap:16px">';

echo '<div class="formSectionTitle" style="font-weight:700">Configurações</div>';

// Token
echo '<label>Token de segurança do webhook (opcional)';
echo '<input type="text" name="webhook_token" value="' . h($webhookToken) . '" placeholder="deixe em branco para não exigir token" style="font-family:monospace">';
echo '<span class="helpText">Se preenchido, o webhook só aceita requisições que enviem este token. Recomendado para produção.</span>';
echo '</label>';

// Modo teste
echo '<label style="display:flex;align-items:center;gap:10px;cursor:pointer">';
echo '<input type="checkbox" name="test_mode" value="1"' . ($testMode ? ' checked' : '') . '>';
echo '<span><strong>Modo teste</strong> — ignora o telefone recebido no webhook e envia sempre para o telefone de teste abaixo.</span>';
echo '</label>';

// Telefone de teste
echo '<label>Telefone de teste (com DDD)';
echo '<input type="text" name="test_phone" value="' . h($testPhone) . '" placeholder="(17) 99999-9999">';
echo '<span class="helpText">Usado quando o modo teste está ativo, ou ao clicar em "Testar webhook". Aceita formatos com ou sem DDI (o 55 é adicionado automaticamente).</span>';
echo '</label>';

// Proteção do número (envio em rajada derruba o WhatsApp). Nada é descartado:
// o que não pode sair agora espera na fila.
echo '<div class="formSectionTitle" style="font-weight:700;margin-top:6px">Proteção do número contra bloqueio</div>';
echo '<div style="color:hsl(var(--muted-foreground));font-size:13px;line-height:1.6;margin-top:-8px">Muitas mensagens automáticas seguidas fazem o WhatsApp bloquear o número. Todos os formulários continuam chegando e entram na fila; as mensagens saem uma por vez, só no horário permitido. Nenhuma é descartada.</div>';
echo '<div class="zbGrid">';
echo '<label>Intervalo mínimo entre mensagens (segundos)';
echo '<input type="number" name="min_interval_seconds" value="' . (int)$sendRules['interval'] . '" min="' . ZOHO_BILLING_MIN_INTERVAL_FLOOR . '" max="3600" step="10">';
echo '<span class="helpText">Padrão 90. Mínimo ' . ZOHO_BILLING_MIN_INTERVAL_FLOOR . '. O sistema sorteia até 50% a mais em cada envio, para não parecer robô.</span>';
echo '</label>';
echo '<label>Máximo de mensagens por dia';
echo '<input type="number" name="daily_limit" value="' . (int)$sendRules['daily_limit'] . '" min="1" max="2000">';
echo '<span class="helpText">Passou disso, o restante sai no dia seguinte.</span>';
echo '</label>';
echo '<label>Enviar a partir de (hora)';
echo '<select name="send_hour_start">';
for ($hh = 0; $hh <= 23; $hh++) {
    echo '<option value="' . $hh . '"' . ($hh === $sendRules['hour_start'] ? ' selected' : '') . '>' . sprintf('%02d:00', $hh) . '</option>';
}
echo '</select></label>';
echo '<label>Enviar até (hora)';
echo '<select name="send_hour_end">';
for ($hh = 1; $hh <= 24; $hh++) {
    echo '<option value="' . $hh . '"' . ($hh === $sendRules['hour_end'] ? ' selected' : '') . '>' . ($hh === 24 ? '24:00 (meia-noite)' : sprintf('%02d:00', $hh)) . '</option>';
}
echo '</select><span class="helpText">Formulário que chega fora desse horário espera e sai no começo do próximo horário, um por vez.</span></label>';
echo '</div>';

// Instância preferida
// Lista das instâncias ativas (escolha direta, sem depender de digitar o termo certo).
$zbInstances = [];
try { $zbInstances = whatsapp_list_all_instances(); } catch (Throwable $e) { $zbInstances = []; }
$zbCurrent = zoho_billing_financeiro_instance();
$zbSelected = $zbCurrent['instance_name'] ?? '';
echo '<label>Instância de envio (Financeiro)';
echo '<select name="preferred_instance">';
if ($zbSelected === '') {
    echo '<option value="' . h($preferredInstance) . '" selected>— Selecione (atual: "' . h($preferredInstance) . '" não encontrada) —</option>';
}
foreach ($zbInstances as $zi) {
    $ziName = (string)($zi['instance_name'] ?? '');
    if ($ziName === '') continue;
    $ziAlias = trim((string)($zi['display_name'] ?? ''));
    $ziConn = (string)($zi['connection_status'] ?? '') === 'connected' ? 'conectada' : 'desconectada';
    $ziLabel = ($ziAlias !== '' ? $ziAlias . ' — ' : '') . $ziName . ' (' . $ziConn . ')';
    echo '<option value="' . h($ziName) . '"' . ($ziName === $zbSelected ? ' selected' : '') . '>' . h($ziLabel) . '</option>';
}
echo '</select>';
echo '<span class="helpText">Instância WhatsApp usada para enviar os avisos. Os avisos são enviados <strong>somente</strong> por ela — não há troca para outra instância. Se estiver desconectada, os usuários vinculados são notificados no sistema.</span>';
echo '</label>';

// Template
echo '<label>Template da mensagem';
echo '<textarea name="template" rows="12" style="font-family:monospace;line-height:1.5">' . h($template) . '</textarea>';
echo '<span class="helpText">Placeholders disponíveis: <code>{professional_name}</code>, <code>{patient_name}</code>, <code>{specialty}</code>, <code>{sessions_count}</code>, <code>{phone}</code>. Use <code>*texto*</code> para <strong>negrito</strong> no WhatsApp.</span>';
echo '</label>';

echo '<div style="display:flex;gap:10px;flex-wrap:wrap;justify-content:flex-end">';
echo '<button class="btn btnPrimary" type="submit">Salvar Configurações</button>';
echo '</div>';

echo '</form>';
echo '</section>';

// Pré-visualização
echo '<section class="card col12">';
echo '<div class="formSectionTitle" style="font-weight:700;margin-bottom:10px">Pré-visualização (dados de exemplo)</div>';
echo '<div style="background:#e5ddd5;padding:16px;border-radius:10px">';
echo '<div style="background:#dcf8c6;padding:12px 14px;border-radius:8px;max-width:520px;white-space:pre-wrap;font-size:14px;line-height:1.5;box-shadow:0 1px 1px rgba(0,0,0,.1)">' . h($previewMessage) . '</div>';
echo '</div>';
echo '</section>';

// Status da instância financeiro (única usada para envio)
echo '<section class="card col12">';
echo '<div class="formSectionTitle" style="font-weight:700;margin-bottom:10px">Instância de envio (Financeiro)</div>';
echo '<div style="color:hsl(var(--muted-foreground));font-size:14px;margin-bottom:12px">Os avisos do Zoho são enviados <strong>exclusivamente</strong> pela instância do financeiro. Não há troca automática para outra instância. Se ela estiver desconectada, os usuários vinculados recebem uma notificação no sistema pedindo para reconectar.</div>';

$financeiro = zoho_billing_financeiro_instance();
if ($financeiro === null) {
    echo '<div style="padding:14px;background:#fef2f2;border:1px solid #fca5a5;border-radius:8px;color:#991b1b;font-size:14px">Instância "' . h($preferredInstance) . '" não encontrada entre as instâncias ativas. Escolha a instância no campo <strong>Instância de envio</strong> acima e clique em Salvar Configurações.</div>';
} else {
    $instName = $financeiro['instance_name'];
    $label = $financeiro['display_name'] !== '' ? $financeiro['display_name'] : $instName;
    $connected = zoho_billing_instance_is_connected($instName);
    $badge = $connected
        ? '<span style="padding:3px 12px;background:#dcfce7;color:#166534;border-radius:12px;font-weight:700">Conectada</span>'
        : '<span style="padding:3px 12px;background:#fee2e2;color:#991b1b;border-radius:12px;font-weight:700">Desconectada</span>';
    echo '<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:14px;border:1px solid hsl(var(--border));border-radius:10px">';
    echo '<div><div style="font-weight:700">' . h($label) . '</div><div style="font-family:monospace;font-size:13px;color:hsl(var(--muted-foreground))">' . h($instName) . '</div></div>';
    echo '<div>' . $badge . '</div>';
    echo '</div>';
    if (!$connected) {
        echo '<div style="margin-top:10px;padding:12px;background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;color:#92400e;font-size:13px">A instância está desconectada. Reconecte pela aba <strong>WhatsApp Conexão → Instâncias</strong> ou peça ao usuário vinculado para reconectar em <strong>Meu WhatsApp</strong>.</div>';
    }
}
echo '</section>';

// ---------------------------------------------------------------------------
// Envios: situação da fila e mensagens das últimas 48 h
// ---------------------------------------------------------------------------
$zbRows = [];
$zbDbOffset = 0;
try {
    // created_at é gravado pelo relógio do banco; os horários de envio, pelo do sistema
    $dbNowTs = strtotime((string)db()->query('SELECT NOW()')->fetchColumn());
    if ($dbNowTs !== false) {
        $zbDbOffset = (int)(round(($dbNowTs - time()) / 900) * 900);
    }
    $zbRows = db()->query("SELECT id, status, attempts, payload, last_error, next_run_at, last_run_at, created_at
                           FROM integration_jobs
                           WHERE action = 'zoho_billing_notify'
                             AND (created_at >= (NOW() - INTERVAL 2 DAY) OR status IN ('pending','error','running','dead'))
                           ORDER BY id DESC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $zbRows = [];
}
$zbFmt = static function (?string $dt, int $shift = 0): string {
    $ts = $dt ? strtotime($dt) : false;
    return $ts ? date('d/m H:i', $ts - $shift) : '—';
};
$zbGate = $queue['gate'];
// Horário em que a mensagem pendente pode sair: o da fila ou, se a regra de envio
// estiver segurando (fora do horário, limite do dia, pausa), o liberado pela regra.
$zbWhenOut = static function (?string $nextRunAt) use ($zbGate, $sendRules): array {
    $ts = $nextRunAt ? strtotime($nextRunAt) : false;
    $ts = $ts ?: 0;
    if (!empty($sendRules['paused'])) {
        return ['', 'envios pausados'];
    }
    if (!$zbGate['ok'] && (int)$zbGate['next'] > $ts) {
        return [date('d/m H:i', (int)$zbGate['next']), (string)$zbGate['reason']];
    }
    return [$ts ? date('d/m H:i', $ts) : '', ''];
};
echo '<section class="card col12" id="envios">';
echo '<div class="formSectionTitle" style="font-weight:700;margin-bottom:10px">Envios</div>';
echo '<div class="zbStats">';
echo '<div class="zbStat"><b>' . (int)$queue['waiting'] . '</b><span>na fila</span></div>';
echo '<div class="zbStat"><b>' . (int)$queue['sent_today'] . ' / ' . (int)$sendRules['daily_limit'] . '</b><span>enviadas hoje</span></div>';
echo '<div class="zbStat"><b>' . (int)$queue['failed'] . '</b><span>não enviadas</span></div>';
if (!empty($sendRules['paused'])) {
    echo '<div class="zbStat"><b>pausado</b><span>nada sai até clicar em Retomar envios</span></div>';
} else {
    echo '<div class="zbStat"><b>' . ($zbGate['ok'] ? 'agora' : h(date('d/m H:i', (int)$zbGate['next']))) . '</b><span>' . ($zbGate['ok'] ? 'pode enviar' : 'próximo envio · ' . h($zbGate['reason'])) . '</span></div>';
}
echo '</div>';
echo '<div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:12px">';
if ($sendRules['paused']) {
    echo '<form method="post" action="/admin_zoho_billing_post.php" style="margin:0"><input type="hidden" name="action" value="resume"><button class="btn btnPrimary" type="submit">Retomar envios</button></form>';
} else {
    echo '<form method="post" action="/admin_zoho_billing_post.php" style="margin:0" onsubmit="return confirm(\'Pausar os envios do Zoho? Os formulários continuam chegando e esperam na fila.\')"><input type="hidden" name="action" value="pause"><button class="btn" type="submit">Pausar envios</button></form>';
}
if ((int)$queue['failed'] > 0) {
    echo '<form method="post" action="/admin_zoho_billing_post.php" style="margin:0" onsubmit="return confirm(\'Colocar de volta na fila as ' . (int)$queue['failed'] . ' mensagem(ns) não enviada(s)? Elas saem uma por vez, respeitando o intervalo e o horário permitido.\')"><input type="hidden" name="action" value="requeue_failed"><button class="btn" type="submit">Reenviar as não enviadas (' . (int)$queue['failed'] . ')</button></form>';
}
echo '</div>';
if ($zbRows) {
    echo '<div class="zbList"><div class="zbItem zbHead"><div>Recebido</div><div>Profissional / telefone</div><div>Situação</div></div>';
    foreach ($zbRows as $zr) {
        $zp = json_decode((string)($zr['payload'] ?? ''), true);
        $zp = is_array($zp) ? $zp : [];
        $st = (string)$zr['status'];
        $err = trim((string)($zr['last_error'] ?? ''));
        if ($st === 'success') {
            $sit = '<span class="zbTag zbOk">Enviada</span> ' . h($zbFmt($zr['last_run_at']));
        } elseif ($st === 'dead') {
            $sit = '<span class="zbTag zbBad">Não enviada</span>' . ($err !== '' ? '<div class="zbErr">' . h(mb_strimwidth($err, 0, 160, '…')) . '</div>' : '');
        } elseif ($st === 'running') {
            $sit = '<span class="zbTag zbWait">Enviando</span>';
        } else {
            [$outAt, $outWhy] = $zbWhenOut($zr['next_run_at'] ?? null);
            $outTxt = $outAt !== '' ? ' sai a partir de ' . h($outAt) : '';
            if ($st === 'error' && !str_starts_with($err, 'Aguardando:')) {
                $sit = '<span class="zbTag zbBad">Erro</span>' . ($outAt !== '' ? ' tenta de novo ' . h($outAt) : '')
                    . ($err !== '' ? '<div class="zbErr">' . h(mb_strimwidth($err, 0, 160, '…')) . '</div>' : '');
            } else {
                $why = $outWhy !== '' ? $outWhy : (str_starts_with($err, 'Aguardando:') ? mb_substr($err, 12) : '');
                $sit = '<span class="zbTag zbWait">Na fila</span>' . $outTxt
                    . ($why !== '' ? '<div class="zbErr" style="color:hsl(var(--muted-foreground))">' . h($why) . '</div>' : '');
            }
        }
        echo '<div class="zbItem"><div class="zbWhen"><span class="zbLbl">Recebido </span>' . h($zbFmt($zr['created_at'], $zbDbOffset)) . '</div>';
        echo '<div><div style="font-weight:600">' . h((string)($zp['professional_name'] ?? '') !== '' ? (string)$zp['professional_name'] : '—') . '</div><div class="zbMuted">' . h((string)($zp['phone'] ?? '')) . (!empty($zp['test_mode']) ? ' · teste' : '') . '</div></div>';
        echo '<div>' . $sit . '</div></div>';
    }
    echo '</div>';
} else {
    echo '<div class="zbMuted" style="margin-top:12px">Nenhum formulário do Zoho nas últimas 48 h.</div>';
}
echo '</section>';

// Testar webhook
echo '<section class="card col12">';
echo '<div class="formSectionTitle" style="font-weight:700;margin-bottom:10px">Testar Webhook</div>';
echo '<div style="color:hsl(var(--muted-foreground));font-size:14px;margin-bottom:12px">Envia a mensagem de exemplo acima para o <strong>telefone de teste</strong> configurado (o telefone recebido é sempre descartado no teste). Confirme que o telefone de teste está preenchido e salvo antes de testar.</div>';
echo '<form method="post" action="/admin_zoho_billing_test_post.php">';
echo '<button class="btn btnPrimary" type="submit">Enviar mensagem de teste</button>';
echo '</form>';
echo '</section>';

echo '</div>';

echo '<script>';
echo 'function zohoCopyUrl(){';
echo '  var el = document.getElementById("zohoWebhookUrl");';
echo '  el.select(); el.setSelectionRange(0, 99999);';
echo '  navigator.clipboard.writeText(el.value).then(function(){}, function(){ document.execCommand("copy"); });';
echo '}';
echo '</script>';

view_footer();
