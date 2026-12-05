<?php

declare(strict_types=1);

/**
 * API OFICIAL DO WHATSAPP (Meta / Cloud API) — configuração completa:
 * credenciais, webhook, números, modelos (templates), captação e teste.
 * Ações em admin_whatsapp_cloud_post.php.
 */

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('admin.settings.manage');

wa_cloud_ensure_schema();

$isCloud = wa_is_cloud();
$configured = wa_cloud_configured();
$health = $configured ? wa_cloud_health(8) : ['ok' => false, 'error' => 'Preencha o token e o ID da conta.', 'data' => null];
$metaNumbers = ($configured && $health['ok']) ? wa_cloud_list_phone_numbers() : ['ok' => false, 'error' => '', 'items' => []];
$subscribed = ($configured && $health['ok']) ? wa_cloud_subscribed_apps() : ['ok' => false, 'items' => [], 'error' => ''];
$instances = wa_cloud_instances();
$byPnid = [];
foreach ($instances as $r) {
    $byPnid[(string)$r['cloud_phone_number_id']] = $r;
}
$templates = wa_cloud_templates_list();
$defaultInstance = wa_default_instance();
$lastWebhook = (int)wa_cloud_setting('last_webhook_at', '0');
$syncedAt = (int)wa_cloud_setting('templates_synced_at', '0');
$testResult = $_SESSION['wa_cloud_test_result'] ?? null;
unset($_SESSION['wa_cloud_test_result']);

$statusLabel = static function (string $s): array {
    $s = strtoupper($s);
    $map = [
        'APPROVED' => ['Aprovado', '#166534', '#dcfce7'],
        'PENDING' => ['Em análise', '#854d0e', '#fef9c3'],
        'IN_APPEAL' => ['Em recurso', '#854d0e', '#fef9c3'],
        'REJECTED' => ['Recusado', '#991b1b', '#fee2e2'],
        'PAUSED' => ['Pausado', '#9a3412', '#ffedd5'],
        'DISABLED' => ['Desativado', '#991b1b', '#fee2e2'],
        'CONNECTED' => ['Conectado', '#166534', '#dcfce7'],
        'PENDING_REVIEW' => ['Em análise', '#854d0e', '#fef9c3'],
        'FLAGGED' => ['Sinalizado', '#9a3412', '#ffedd5'],
        'RESTRICTED' => ['Restrito', '#991b1b', '#fee2e2'],
        'BANNED' => ['Banido', '#991b1b', '#fee2e2'],
        'DISCONNECTED' => ['Desconectado', '#991b1b', '#fee2e2'],
        'GREEN' => ['Alta', '#166534', '#dcfce7'],
        'YELLOW' => ['Média', '#854d0e', '#fef9c3'],
        'RED' => ['Baixa', '#991b1b', '#fee2e2'],
    ];
    return $map[$s] ?? [$s !== '' ? $s : '—', '#334155', '#f1f5f9'];
};
$pill = static function (string $s) use ($statusLabel): string {
    [$t, $fg, $bg] = $statusLabel($s);
    return '<span style="display:inline-block;padding:2px 10px;border-radius:999px;font-size:12px;font-weight:700;color:' . $fg . ';background:' . $bg . '">' . h($t) . '</span>';
};

view_header('API oficial do WhatsApp');

echo '<style>
.wacWrap{max-width:1100px;margin:0 auto;display:grid;gap:16px}
.wacCard{background:hsl(var(--card));border:1px solid hsl(var(--border));border-radius:16px;padding:18px;box-shadow:var(--shadow-card)}
.wacCard h2{margin:0 0 4px;font-size:18px;font-weight:800;display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.wacStep{display:inline-flex;align-items:center;justify-content:center;width:26px;height:26px;border-radius:999px;background:hsl(var(--primary));color:#fff;font-size:13px;font-weight:800}
.wacHelp{font-size:13px;color:hsl(var(--muted-foreground));line-height:1.55;margin:0 0 12px}
.wacGrid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px}
.wacRow{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.wacCopy{display:flex;gap:8px;align-items:center;background:hsl(var(--secondary));border:1px solid hsl(var(--border));border-radius:10px;padding:8px 10px;font-family:ui-monospace,Consolas,monospace;font-size:13px;word-break:break-all}
.wacCopy span{flex:1}
.wacTable{width:100%;border-collapse:collapse;font-size:14px}
.wacTable th,.wacTable td{padding:9px 8px;border-bottom:1px solid hsl(var(--border));text-align:left;vertical-align:top}
.wacTableWrap{overflow-x:auto;-webkit-overflow-scrolling:touch}
.wacBanner{padding:12px 14px;border-radius:12px;font-size:14px;line-height:1.5}
.wacOk{background:#f0fdf4;border:1px solid #bbf7d0;color:#166534}
.wacWarn{background:#fffbeb;border:1px solid #fde68a;color:#854d0e}
.wacErr{background:#fef2f2;border:1px solid #fecaca;color:#991b1b}
.wacMuted{font-size:12px;color:hsl(var(--muted-foreground))}
.wacCard form{gap:10px}
@media(max-width:640px){.wacCard{padding:14px;border-radius:14px}.wacTable{font-size:13px}.wacHideSm{display:none}}
</style>';

echo '<div class="wacWrap">';
echo '<div class="wacRow" style="justify-content:space-between">';
echo '<div><h1 style="margin:0;font-size:24px;font-weight:900">API oficial do WhatsApp</h1>';
echo '<div class="wacMuted">Integração direta com a Meta (Cloud API): sem QR Code e sem servidor intermediário.</div></div>';
echo '<a class="btn" href="/admin_settings.php">← Configurações</a>';
echo '</div>';

// Integração em uso (conversas e grupos podem ser diferentes)
$cloudChat = $isCloud;
$cloudGroups = wa_groups_is_cloud();
$cloudReady = $configured && $instances;
$cloudBtn = static function (string $scope, string $label, string $confirm, bool $primary) use ($cloudReady): string {
    return '<form method="post" action="/admin_whatsapp_cloud_post.php" style="margin:0" onsubmit="return confirm(\'' . h(addslashes($confirm)) . '\')">'
        . '<input type="hidden" name="action" value="set_provider"><input type="hidden" name="provider" value="cloud"><input type="hidden" name="scope" value="' . h($scope) . '">'
        . '<button class="btn' . ($primary ? ' btnPrimary' : '') . '" type="submit"' . ($cloudReady ? '' : ' disabled title="Cadastre as credenciais e pelo menos um número primeiro"') . '>' . h($label) . '</button></form>';
};
if (!$cloudChat && !$cloudGroups) {
    echo '<div class="wacBanner wacWarn"><strong>A integração em uso agora é: ' . h(wa_provider_label()) . '.</strong> '
        . 'Configure tudo abaixo e, quando estiver pronto, escolha onde usar a API oficial.';
    echo '<div class="wacRow" style="margin-top:10px">';
    echo $cloudBtn('groups', 'Usar só para os grupos', 'Os grupos (captação em grupo, convites) passam a sair pela API oficial. As conversas continuam pelo ' . wa_provider_label() . '.', true);
    echo $cloudBtn('chat', 'Usar para as conversas', 'Conversas, avisos automáticos e captação direta passam a sair pela API oficial.', false);
    echo '</div></div>';
} elseif ($cloudChat && $cloudGroups) {
    echo '<div class="wacBanner wacOk"><strong>✅ A API oficial está em uso para tudo.</strong> Chat, captação, avisos automáticos e grupos saem pela Meta. '
        . 'Para usar outra integração nas conversas ou nos grupos: Configurações → WhatsApp Conexão → Integração.</div>';
} elseif ($cloudGroups) {
    echo '<div class="wacBanner wacOk"><strong>✅ A API oficial está em uso nos grupos.</strong> As conversas (chat privado, avisos automáticos) saem pelo ' . h(wa_provider_label()) . '. '
        . 'Número dos grupos: <strong>' . h(wa_groups_instance() !== '' ? wa_groups_instance() : 'nenhum cadastrado') . '</strong> (troque em Configurações → WhatsApp Conexão → Integração).</div>';
} else {
    echo '<div class="wacBanner wacOk"><strong>✅ A API oficial está em uso nas conversas.</strong> Os grupos saem pelo ' . h(wa_provider_label(wa_groups_provider())) . '.';
    echo '<div class="wacRow" style="margin-top:10px">' . $cloudBtn('groups', 'Usar também nos grupos', 'Os grupos passam a sair pela API oficial (limite de 8 por grupo, convite por link).', false) . '</div></div>';
}

// Resultado do teste de envio
if (is_array($testResult)) {
    echo '<div class="wacBanner ' . (!empty($testResult['ok']) ? 'wacOk' : 'wacErr') . '">' . h((string)$testResult['message']) . '</div>';
}

// ---------- 1. Credenciais ----------
$hasToken = wa_cloud_access_token() !== '';
$hasSecret = wa_cloud_secret('app_secret') !== '';
echo '<section class="wacCard">';
echo '<h2><span class="wacStep">1</span> Credenciais da Meta ' . ($health['ok'] ? $pill('CONNECTED') : '') . '</h2>';
echo '<p class="wacHelp">No <a href="https://business.facebook.com/settings/system-users" target="_blank" rel="noopener">Gerenciador de Negócios → Usuários do sistema</a>, gere um <strong>token permanente</strong> com as permissões <code>whatsapp_business_messaging</code> e <code>whatsapp_business_management</code>. '
    . 'O ID da conta (WABA) e a chave secreta do app ficam em <a href="https://developers.facebook.com/apps" target="_blank" rel="noopener">developers.facebook.com → seu app</a> (WhatsApp → Configuração da API e Configurações → Básico). Guia completo: <code>CONFIGURAR_WHATSAPP_API_OFICIAL.md</code>.</p>';
if ($configured) {
    echo '<div class="wacBanner ' . ($health['ok'] ? 'wacOk' : 'wacErr') . '" style="margin-bottom:12px">'
        . ($health['ok'] ? 'Conta conectada: <strong>' . h((string)($health['data']['name'] ?? '')) . '</strong> (WABA ' . h(wa_cloud_waba_id()) . ')' : 'A Meta recusou: ' . h((string)$health['error']))
        . '</div>';
}
echo '<form method="post" action="/admin_whatsapp_cloud_post.php">';
echo '<input type="hidden" name="action" value="save_credentials">';
echo '<div class="wacGrid">';
echo '<label>ID da conta do WhatsApp Business (WABA)<input name="waba_id" inputmode="numeric" value="' . h(wa_cloud_waba_id()) . '" placeholder="ex.: 102290129340398"></label>';
echo '<label>Versão da Graph API<input name="graph_version" value="' . h(wa_cloud_graph_version()) . '" placeholder="' . h(WA_CLOUD_DEFAULT_VERSION) . '"></label>';
echo '</div>';
echo '<label>Token de acesso permanente<input type="password" name="access_token" autocomplete="off" placeholder="' . ($hasToken ? '•••••••• (guardado — deixe vazio para manter)' : 'EAAG...') . '"></label>';
echo '<label>Chave secreta do app (App Secret)<input type="password" name="app_secret" autocomplete="off" placeholder="' . ($hasSecret ? '•••••••• (guardada — deixe vazio para manter)' : 'confere a assinatura do webhook') . '">'
    . '<span class="helpText">Com ela o sistema só aceita webhooks assinados pela Meta.' . ($hasSecret ? '' : ' <strong>Sem ela, qualquer um que souber o endereço pode mandar eventos falsos.</strong>') . '</span></label>';
echo '<div class="wacRow"><button class="btn btnPrimary" type="submit">Salvar credenciais</button></div>';
echo '</form>';
echo '</section>';

// ---------- 2. Webhook ----------
$whUrl = wa_cloud_webhook_url();
$verify = wa_cloud_verify_token();
echo '<section class="wacCard">';
echo '<h2><span class="wacStep">2</span> Webhook (mensagens recebidas)</h2>';
echo '<p class="wacHelp">No app da Meta: <strong>WhatsApp → Configuração → Webhook → Editar</strong>. Cole o endereço e o token abaixo, clique em "Verificar e salvar" e, em "Campos do webhook", assine: '
    . '<code>messages</code>, <code>smb_message_echoes</code>, <code>message_template_status_update</code>, <code>group_lifecycle_update</code>, <code>group_participants_update</code>, <code>group_settings_update</code>, <code>group_status_update</code>, <code>account_update</code> e <code>phone_number_quality_update</code>.</p>';
echo '<div style="display:grid;gap:8px">';
echo '<div class="wacMuted">URL de retorno de chamada</div><div class="wacCopy"><span id="wacUrl">' . h($whUrl !== '' ? $whUrl : '(preencha "App - Base URL pública" em Configurações → Operacional)') . '</span><button class="btn" type="button" onclick="wacCopy(\'wacUrl\')">Copiar</button></div>';
echo '<div class="wacMuted">Token de verificação</div><div class="wacCopy"><span id="wacVerify">' . h($verify) . '</span><button class="btn" type="button" onclick="wacCopy(\'wacVerify\')">Copiar</button></div>';
echo '</div>';
$appSubscribed = $subscribed['ok'] && count($subscribed['items']) > 0;
echo '<div class="wacRow" style="margin-top:12px">';
echo '<span class="wacMuted">Último evento recebido da Meta: <strong>' . ($lastWebhook > 0 ? h(date('d/m/Y H:i:s', $lastWebhook)) : 'nenhum ainda') . '</strong></span>';
if ($configured && $health['ok']) {
    echo '<span class="wacMuted">· App inscrito na conta: <strong>' . ($appSubscribed ? 'sim' : 'não') . '</strong></span>';
    echo '<form method="post" action="/admin_whatsapp_cloud_post.php" style="display:inline"><input type="hidden" name="action" value="subscribe"><button class="btn" type="submit">' . ($appSubscribed ? 'Inscrever de novo' : 'Inscrever o app na conta') . '</button></form>';
}
echo '</div>';
echo '<details style="margin-top:10px"><summary class="wacMuted" style="cursor:pointer">Usar outro endereço de webhook</summary>';
echo '<form method="post" action="/admin_whatsapp_cloud_post.php" style="margin-top:8px"><input type="hidden" name="action" value="save_webhook_url">';
echo '<label>Endereço (vazio = automático)<input name="webhook_url" value="' . h(wa_cloud_setting('webhook_url', '')) . '" placeholder="https://seu-sistema/whatsapp_cloud_webhook.php"></label>';
echo '<div><button class="btn" type="submit">Salvar endereço</button></div></form></details>';
echo '</section>';

// ---------- 3. Números ----------
echo '<section class="wacCard">';
echo '<h2><span class="wacStep">3</span> Números</h2>';
echo '<p class="wacHelp">Cada número da conta da Meta vira um "WhatsApp" do sistema: dá para vincular aos usuários (Configurações → WhatsApp Conexão → Instâncias), filtrar no chat e escolher na Nova Conversa, como antes. '
    . 'O WhatsApp <strong>padrão</strong> envia as mensagens automáticas (aprovação de cadastro, avisos, cron).</p>';
if (!$configured || !$health['ok']) {
    echo '<div class="wacBanner wacWarn">Salve as credenciais (passo 1) para listar os números da conta.</div>';
} elseif (!$metaNumbers['ok']) {
    echo '<div class="wacBanner wacErr">Não foi possível listar os números: ' . h($metaNumbers['error']) . '</div>';
} elseif (!$metaNumbers['items']) {
    echo '<div class="wacBanner wacWarn">A conta ainda não tem números. Adicione um número no Gerenciador do WhatsApp da Meta.</div>';
} else {
    echo '<div class="wacTableWrap"><table class="wacTable"><thead><tr><th>Número</th><th>Situação na Meta</th><th class="wacHideSm">Qualidade · limite</th><th>No sistema</th></tr></thead><tbody>';
    foreach ($metaNumbers['items'] as $n) {
        $pnid = (string)($n['id'] ?? '');
        $inst = $byPnid[$pnid] ?? null;
        $display = (string)($n['display_phone_number'] ?? '');
        $digits = (string)preg_replace('/\D+/', '', $display);
        echo '<tr>';
        echo '<td><strong>' . h($display) . '</strong><div class="wacMuted">' . h((string)($n['verified_name'] ?? '')) . ' · ID ' . h($pnid) . '</div></td>';
        echo '<td>' . $pill((string)($n['status'] ?? '')) . (($n['code_verification_status'] ?? '') !== '' ? '<div class="wacMuted">verificação: ' . h((string)$n['code_verification_status']) . '</div>' : '') . '</td>';
        echo '<td class="wacHideSm">' . $pill((string)($n['quality_rating'] ?? '')) . '<div class="wacMuted">' . h((string)($n['messaging_limit_tier'] ?? '')) . '</div></td>';
        echo '<td>';
        if ($inst) {
            $isDef = (string)$inst['instance_name'] === $defaultInstance || (int)($inst['is_default'] ?? 0) === 1;
            echo '<div><strong>' . h((string)$inst['instance_name']) . '</strong>' . ($isDef ? ' <span class="wacMuted">(padrão)</span>' : '') . '</div>';
            echo '<div class="wacRow" style="margin-top:6px">';
            if (!$isDef) {
                echo '<form method="post" action="/admin_whatsapp_cloud_post.php"><input type="hidden" name="action" value="set_default"><input type="hidden" name="instance" value="' . h((string)$inst['instance_name']) . '"><button class="btn" type="submit">Tornar padrão</button></form>';
            }
            echo '<form method="post" action="/admin_whatsapp_cloud_post.php" onsubmit="return confirm(\'Tirar este número do sistema? As conversas continuam guardadas.\')"><input type="hidden" name="action" value="unlink_number"><input type="hidden" name="instance" value="' . h((string)$inst['instance_name']) . '"><button class="btn" type="submit">Tirar do sistema</button></form>';
            echo '</div>';
        } else {
            echo '<form method="post" action="/admin_whatsapp_cloud_post.php" class="wacRow" style="display:flex">';
            echo '<input type="hidden" name="action" value="link_number"><input type="hidden" name="phone_number_id" value="' . h($pnid) . '">';
            echo '<input name="instance_name" value="' . h('ml-oficial-' . substr($digits, -4)) . '" style="max-width:190px" aria-label="Nome interno">';
            echo '<button class="btn btnPrimary" type="submit">Usar no sistema</button></form>';
        }
        if (strtoupper((string)($n['status'] ?? '')) !== 'CONNECTED') {
            echo '<details style="margin-top:6px"><summary class="wacMuted" style="cursor:pointer">Registrar na Cloud API (PIN)</summary>';
            echo '<form method="post" action="/admin_whatsapp_cloud_post.php" style="margin-top:6px"><input type="hidden" name="action" value="register_phone"><input type="hidden" name="phone_number_id" value="' . h($pnid) . '">';
            echo '<label>PIN de 6 dígitos (verificação em duas etapas)<input name="pin" inputmode="numeric" maxlength="6" pattern="\d{6}" required></label><button class="btn" type="submit">Registrar</button></form></details>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></div>';
}
echo '</section>';

// ---------- 4. Modelos ----------
$approved = array_values(array_filter($templates, static fn($t) => strtoupper((string)$t['status']) === 'APPROVED'));
echo '<section class="wacCard" id="modelos">';
echo '<h2><span class="wacStep">4</span> Modelos de mensagem (templates)</h2>';
echo '<p class="wacHelp">Pela regra da Meta, <strong>mensagem livre só pode ser enviada até 24 h depois da última mensagem da pessoa</strong>. Fora desse prazo, só sai mensagem com modelo aprovado. '
    . 'O sistema escolhe sozinho: dentro das 24 h manda o texto normal; fora, usa o modelo de cada uso abaixo. A aprovação de um modelo novo leva de minutos a 24 h.</p>';
echo '<div class="wacRow" style="margin-bottom:12px">';
echo '<form method="post" action="/admin_whatsapp_cloud_post.php"><input type="hidden" name="action" value="sync_templates"><button class="btn" type="submit"' . ($configured ? '' : ' disabled') . '>Atualizar modelos da Meta</button></form>';
echo '<span class="wacMuted">' . count($templates) . ' modelo(s) na conta' . ($syncedAt ? ' · atualizado em ' . h(date('d/m H:i', $syncedAt)) : '') . '</span>';
echo '</div>';

// Variáveis de cada modelo da conta e o texto (a tela monta a escolha de campos sem recarregar)
$tplInfo = [];
foreach ($templates as $t) {
    $tv = wa_cloud_template_vars($t);
    $tplInfo[$t['name'] . '|' . $t['language']] = ['vars' => $tv['all'], 'named' => $tv['named'], 'body' => wa_cloud_template_shape($t)['body'],
        'quick' => wa_cloud_template_shape($t)['quick_replies']];
}
$purposeInfo = [];
echo '<form method="post" action="/admin_whatsapp_cloud_post.php">';
echo '<input type="hidden" name="action" value="save_purposes">';
foreach (WA_CLOUD_PURPOSES as $purpose => $def) {
    $sel = wa_cloud_purpose_template($purpose);
    $current = $sel ? $sel['name'] . '|' . $sel['lang'] : '';
    $savedMap = json_decode(wa_cloud_setting('tplmap.' . $purpose, ''), true);
    $curMap = $sel && $sel['row'] !== null ? wa_cloud_template_mapping($purpose, wa_cloud_template_vars($sel['row'])) : [];
    $purposeInfo[$purpose] = ['fields' => array_map(static fn($f) => $f[0], (array)$def['fields']), 'defaults' => array_keys((array)$def['params']),
        'map' => $curMap + (is_array($savedMap) ? $savedMap : []), 'current' => $current, 'needs_vars' => count($def['params']) > 0,
        'button' => $def['buttons'] ? (string)$def['buttons'][0]['text'] : ''];
    echo '<div style="border:1px solid hsl(var(--border));border-radius:12px;padding:12px;display:grid;gap:8px">';
    echo '<div style="font-weight:800">' . h($def['label']) . '</div>';
    echo '<div class="wacMuted">' . h($def['help']) . '</div>';
    echo '<div class="wacMuted">Modelo padrão do sistema: ' . h(implode(' · ', array_map(static fn($k, $v) => '{{' . ($k + 1) . '}} ' . $v, array_keys(array_values($def['params'])), array_values($def['params'])))) . ($def['buttons'] ? ' · botão "' . h($def['buttons'][0]['text']) . '"' : '')
        . '. Com outro modelo, escolha abaixo qual informação vai em cada variável.</div>';
    echo '<select name="tpl[' . h($purpose) . ']" data-purpose="' . h($purpose) . '" onchange="wacMapRender(this.dataset.purpose)">';
    echo '<option value="">— nenhum (fora das 24 h esta mensagem não sai) —</option>';
    $found = false;
    foreach ($templates as $t) {
        $val = $t['name'] . '|' . $t['language'];
        $nv = count($tplInfo[$val]['vars']);
        $isSel = $val === $current;
        $found = $found || $isSel;
        echo '<option value="' . h($val) . '"' . ($isSel ? ' selected' : '') . '>' . h($t['name'] . ' (' . $t['language'] . ') · ' . $statusLabel((string)$t['status'])[0]
            . ' · ' . ($nv === 0 ? 'sem variáveis' : $nv . ' variável(is)')) . '</option>';
    }
    if ($current !== '' && !$found) {
        echo '<option value="' . h($current) . '" selected>' . h(str_replace('|', ' (', $current) . ') · não encontrado na conta') . '</option>';
    }
    echo '</select>';
    echo '<div class="wacMapBox" id="wacMap_' . h($purpose) . '"></div>';
    if ($sel && $sel['row'] !== null) {
        echo '<div>' . $pill((string)$sel['row']['status']) . ($sel['row']['rejected_reason'] ? ' <span class="wacMuted">motivo: ' . h((string)$sel['row']['rejected_reason']) . '</span>' : '') . '</div>';
    }
    echo '</div>';
}
echo '<div class="wacRow"><button class="btn btnPrimary" type="submit">Salvar modelos e variáveis</button></div>';
echo '</form>';
?>
<style>
.wacMapBox{display:grid;gap:8px}
.wacMapRow{display:grid;grid-template-columns:110px minmax(0,1fr);gap:8px;align-items:center}
.wacMapRow code{font-weight:700}
.wacPrev{white-space:pre-wrap;background:hsl(var(--secondary));padding:10px;border-radius:8px;font-size:13px;overflow-wrap:anywhere}
.wacAlert{padding:8px 10px;border-radius:8px;font-size:13px;background:#fffbeb;border:1px solid #fde68a;color:#854d0e}
@media (max-width:600px){.wacMapRow{grid-template-columns:1fr;gap:2px}}
</style>
<script>
(function () {
  var TPL = <?= json_encode($tplInfo, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var PUR = <?= json_encode($purposeInfo, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  window.wacMapRender = function (purpose) {
    var sel = document.querySelector('select[data-purpose="' + purpose + '"]');
    var box = document.getElementById('wacMap_' + purpose);
    var p = PUR[purpose], t = TPL[sel.value];
    if (!box) return;
    if (!sel.value || !t) { box.innerHTML = sel.value ? '<div class="wacAlert">Modelo não encontrado na conta: clique em "Atualizar modelos da Meta".</div>' : ''; return; }
    var html = '';
    if (!t.vars.length) {
      html += '<div class="wacAlert">' + (p.needs_vars
        ? '<strong>Este modelo não tem variáveis:</strong> o texto vai sempre igual, para todos, sem os dados de cada envio (local, especialidade...). Para mandar os dados certos, crie um modelo com campos (abaixo, em "Criar modelo com o meu texto").'
        : 'Este modelo não tem variáveis: o texto vai sempre igual.') + '</div>';
    } else {
      html += '<div class="wacMuted">Qual informação vai em cada variável do modelo:</div>';
      t.vars.forEach(function (v, i) {
        var cur = (sel.value === p.current && p.map[v]) ? p.map[v] : (/^\d+$/.test(v) ? (p.defaults[parseInt(v, 10) - 1] || '') : (p.fields[v.toLowerCase()] ? v.toLowerCase() : ''));
        html += '<label class="wacMapRow"><code>{{' + esc(v) + '}}</code><select name="map[' + esc(purpose) + '][' + esc(v) + ']"><option value="">— escolha —</option>';
        Object.keys(p.fields).forEach(function (k) { html += '<option value="' + esc(k) + '"' + (k === cur ? ' selected' : '') + '>' + esc(p.fields[k]) + '</option>'; });
        html += '</select></label>';
      });
    }
    if (p.button && !t.quick) html += '<div class="wacAlert">Este modelo não tem o botão "' + esc(p.button) + '": quem receber fora das 24 h precisa reagir à mensagem para entrar na Lista de Espera.</div>';
    html += '<div class="wacPrev">' + esc(t.body) + '</div>';
    box.innerHTML = html;
  };
  Object.keys(PUR).forEach(function (k) { wacMapRender(k); });
})();
</script>
<?php

echo '<details style="margin-top:12px"><summary style="cursor:pointer;font-weight:700">Criar os modelos padrão do sistema na Meta</summary>';
echo '<p class="wacHelp" style="margin-top:8px">Envia para aprovação da Meta o texto sugerido de cada uso (dá para editar o texto depois no Gerenciador do WhatsApp). Depois de aprovado, ele já fica escolhido acima.</p>';
foreach (WA_CLOUD_PURPOSES as $purpose => $def) {
    echo '<form method="post" action="/admin_whatsapp_cloud_post.php" style="border:1px dashed hsl(var(--border));border-radius:12px;padding:12px;margin-bottom:10px">';
    echo '<input type="hidden" name="action" value="create_template"><input type="hidden" name="purpose" value="' . h($purpose) . '">';
    echo '<div style="font-weight:700">' . h($def['label']) . '</div>';
    echo '<pre style="white-space:pre-wrap;background:hsl(var(--secondary));padding:10px;border-radius:8px;font-size:13px;margin:6px 0">' . h($def['body']) . ($def['buttons'] ? "\n\n[ " . h($def['buttons'][0]['text']) . ' ]' : '') . '</pre>';
    echo '<div class="wacGrid"><label>Nome do modelo<input name="name" value="' . h($def['default_name']) . '" pattern="[a-z0-9_]+" title="só letras minúsculas, números e _"></label>';
    echo '<label>Categoria<select name="category"><option value="UTILITY"' . ($def['category'] === 'UTILITY' ? ' selected' : '') . '>Utilidade</option><option value="MARKETING"' . ($def['category'] === 'MARKETING' ? ' selected' : '') . '>Marketing</option></select></label></div>';
    echo '<div style="margin-top:8px"><button class="btn" type="submit"' . ($configured && $health['ok'] ? '' : ' disabled') . '>Enviar para aprovação</button></div>';
    echo '</form>';
}
echo '</details>';

// Modelo com o texto da empresa: campos entre chaves viram as variáveis {{1}}, {{2}}...
echo '<details style="margin-top:8px"' . (!empty($_GET['criar']) ? ' open' : '') . '><summary style="cursor:pointer;font-weight:700">Criar modelo com o meu texto (com os dados de cada envio)</summary>';
echo '<p class="wacHelp" style="margin-top:8px">Escreva o texto e coloque os dados entre chaves, por exemplo <code>Local: {local}</code>. O sistema transforma cada campo numa variável da Meta, manda para aprovação e já deixa o modelo escolhido com os campos certos. '
    . 'Regras da Meta: o texto não pode começar nem terminar com um campo, e muitos campos em pouco texto costumam ser recusados.</p>';
foreach (WA_CLOUD_PURPOSES as $purpose => $def) {
    $chips = implode(' ', array_map(static fn($k, $f) => '<code title="' . h($f[0]) . '">{' . h($k) . '}</code>', array_keys((array)$def['fields']), (array)$def['fields']));
    $sample = '';
    if ($purpose === 'captacao') {
        $sample = "Comunicado de disponibilidade de atendimento\n\nLocal: {bairro_cidade}\nEspecialidade: {especialidade}\nFrequência: {frequencia}\nObservações: {observacao}\n\nRegistro de atendimento {codigo}.\n\nCaso tenha disponibilidade, toque em \"Tenho interesse\" para continuarmos o alinhamento.\n\nEquipe de atendimento.";
    } elseif ($purpose === 'convite_grupo') {
        $sample = "Olá! Você está recebendo esta mensagem por estar cadastrado(a) como profissional na MultiLife Care. O grupo {grupo} é o canal de comunicados e orientações sobre os atendimentos em que você atua. Para entrar, acesse o link a seguir: {link}. Se não reconhece este cadastro, desconsidere esta mensagem.";
    } else {
        $sample = "Olá! Mensagem da MultiLife Care:\n\n{texto}\n\nSe precisar, responda por aqui.";
    }
    echo '<form method="post" action="/admin_whatsapp_cloud_post.php" style="border:1px dashed hsl(var(--border));border-radius:12px;padding:12px;margin-bottom:10px;display:grid;gap:8px">';
    echo '<input type="hidden" name="action" value="create_custom_template"><input type="hidden" name="purpose" value="' . h($purpose) . '">';
    echo '<div style="font-weight:700">' . h($def['label']) . '</div>';
    echo '<div class="wacMuted" style="line-height:1.9">Campos: ' . $chips . '</div>';
    echo '<label>Texto<textarea name="text" rows="9" maxlength="1024">' . h($sample) . '</textarea></label>';
    echo '<div class="wacGrid"><label>Nome do modelo<input name="name" value="' . h($def['default_name'] . '_v2') . '" pattern="[a-z0-9_]+" title="só letras minúsculas, números e _"></label>';
    echo '<label>Categoria<select name="category"><option value="UTILITY" selected>Utilidade</option><option value="MARKETING">Marketing</option></select></label></div>';
    if ($def['buttons']) {
        echo '<label style="display:flex !important;flex-direction:row !important;gap:8px;align-items:center;font-weight:600"><input type="checkbox" name="with_button" value="1" checked style="width:18px !important;margin:0 !important"> Com o botão "' . h($def['buttons'][0]['text']) . '"</label>';
    }
    echo '<div><button class="btn" type="submit"' . ($configured && $health['ok'] ? '' : ' disabled') . '>Enviar para aprovação</button></div>';
    echo '</form>';
}
echo '</details>';

if ($templates) {
    echo '<details style="margin-top:8px"><summary style="cursor:pointer;font-weight:700">Todos os modelos da conta (' . count($templates) . ')</summary><div class="wacTableWrap" style="margin-top:8px"><table class="wacTable"><thead><tr><th>Nome</th><th>Idioma</th><th>Categoria</th><th>Situação</th><th class="wacHideSm">Texto</th></tr></thead><tbody>';
    foreach ($templates as $t) {
        $shape = wa_cloud_template_shape($t);
        echo '<tr><td>' . h((string)$t['name']) . '</td><td>' . h((string)$t['language']) . '</td><td>' . h((string)$t['category']) . '</td><td>' . $pill((string)$t['status']) . '</td><td class="wacHideSm wacMuted">' . h(mb_strimwidth($shape['body'], 0, 160, '…')) . '</td></tr>';
    }
    echo '</tbody></table></div></details>';
}
echo '</section>';

// ---------- 5. Captação ----------
$mode = wa_cloud_captacao_mode();
echo '<section class="wacCard">';
echo '<h2><span class="wacStep">5</span> Como a captação sai pela API oficial</h2>';
echo '<form method="post" action="/admin_whatsapp_cloud_post.php"><input type="hidden" name="action" value="save_captacao_mode">';
echo '<label style="display:flex !important;gap:10px;align-items:flex-start;font-weight:600"><input type="radio" name="captacao_mode" value="direct"' . ($mode === 'direct' ? ' checked' : '') . ' style="margin-top:4px">'
    . '<span>Direto para cada profissional (recomendado)<span class="helpText" style="display:block;font-weight:400">A mesma lista de profissionais da especialidade/região que entrava no grupo recebe a captação numa conversa privada, com o botão <strong>"Tenho interesse"</strong>. Tocar no botão ou reagir à mensagem coloca o profissional na Lista de Espera. Fora das 24 h sai o modelo "Captação".</span></span></label>';
echo '<label style="display:flex !important;gap:10px;align-items:flex-start;font-weight:600"><input type="radio" name="captacao_mode" value="group"' . ($mode === 'group' ? ' checked' : '') . ' style="margin-top:4px">'
    . '<span>Em grupo<span class="helpText" style="display:block;font-weight:400">Grupo da API oficial tem no máximo <strong>' . WA_CLOUD_GROUP_MAX_PARTICIPANTS . ' participantes</strong> e ninguém é adicionado direto: cada profissional recebe o link de convite e só vê a captação depois de entrar. '
    . 'Por isso o sistema usa <strong>grupos ligados</strong>: para 80 profissionais da mesma especialidade/cidade/zona são criados 10 grupos na Meta, mas no sistema é <strong>um grupo só</strong> (a captação sai em todos e a reação em qualquer um vai para a Lista de Espera). Veja "Grupos e convites" abaixo.</span></span></label>';
echo '<div><button class="btn btnPrimary" type="submit">Salvar</button></div></form>';
echo '</section>';

// ---------- 6. Grupos e convites ----------
$autoOn = wa_cloud_auto_invite_enabled();
$lastAuto = (int)wa_cloud_setting('auto_invite_last_at', '0');
echo '<section class="wacCard" id="grupos">';
echo '<h2><span class="wacStep">6</span> Grupos e convites</h2>';
echo '<p class="wacHelp">A Meta limita cada grupo a ' . WA_CLOUD_GROUP_MAX_PARTICIPANTS . ' participantes. O sistema junta vários grupos da Meta (partes) num grupo só: '
    . 'quando uma parte enche, cria a próxima ("Nome · parte 2"...) e manda o link dela. Mensagens enviadas pelo sistema saem em todas as partes; o que chega de qualquer parte aparece no mesmo chat. '
    . 'Os convites podem ser enviados à mão (Chat → grupo → Gerenciar) ou sozinhos, pelo cron, para os profissionais da especialidade/cidade/zona de cada grupo.</p>';
echo '<p class="wacHelp" style="color:#854d0e">Convite para quem não falou com o número nas últimas 24 h sai pelo modelo "Convite para grupo" (precisa estar aprovado) e cada um é <strong>cobrado pela Meta</strong>. Use o limite diário para controlar o custo.</p>';
echo '<form method="post" action="/admin_whatsapp_cloud_post.php"><input type="hidden" name="action" value="save_group_settings">';
echo '<div class="wacGrid">';
echo '<label>Pessoas por grupo da Meta (sem contar o número da empresa)<input name="group_max_participants" type="number" min="1" max="' . WA_CLOUD_GROUP_MAX_PARTICIPANTS . '" value="' . wa_cloud_group_max() . '">'
    . '<span class="helpText">Padrão ' . WA_CLOUD_GROUP_MAX_PARTICIPANTS . '. Se a Meta recusar a entrada do 8º, use 7.</span></label>';
echo '<label>Convite sem resposta guarda a vaga por (horas)<input name="invite_hold_hours" type="number" min="1" max="720" value="' . wa_cloud_invite_hold_hours() . '">'
    . '<span class="helpText">Depois disso a vaga volta a ficar livre para outro profissional.</span></label>';
echo '</div>';
echo '<label style="display:flex !important;gap:10px;align-items:flex-start;font-weight:600"><input type="checkbox" name="auto_invite" value="1"' . ($autoOn ? ' checked' : '') . ' style="margin-top:4px;flex:0 0 18px;width:18px;height:18px">'
    . '<span>Enviar convites automáticos<span class="helpText" style="display:block;font-weight:400">A cada 30 min o cron convida, em cada grupo com especialidade e cidade, os profissionais compatíveis que ainda não foram convidados (no máximo ' . WA_CGL_AUTO_PER_RUN . ' por rodada). Quem não entrar recebe de novo só depois de ' . WA_CGL_REINVITE_DAYS . ' dias.</span></span></label>';
echo '<div class="wacGrid">';
echo '<label>Máximo de convites automáticos por dia<input name="auto_invite_daily_limit" type="number" min="1" max="5000" value="' . wa_cloud_auto_invite_daily_limit() . '"></label>';
echo '</div>';
echo '<label style="display:flex !important;gap:10px;align-items:flex-start;font-weight:600"><input type="checkbox" name="invite_team" value="1"' . (wa_cloud_invite_team() ? ' checked' : '') . ' style="margin-top:4px;flex:0 0 18px;width:18px;height:18px">'
    . '<span>Convidar também a equipe (gestores de captação)<span class="helpText" style="display:block;font-weight:400">Desligado: a equipe acompanha os grupos pelo chat do sistema e não ocupa vaga dos profissionais.</span></span></label>';
echo '<div><button class="btn btnPrimary" type="submit">Salvar</button></div></form>';
echo '<div class="wacRow" style="margin-top:12px;border-top:1px solid hsl(var(--border));padding-top:12px">';
echo '<form method="post" action="/admin_whatsapp_cloud_post.php" onsubmit="return confirm(\'Enviar agora os convites para os profissionais compatíveis de todos os grupos? (respeita o limite diário)\')"><input type="hidden" name="action" value="run_auto_invites"><button class="btn" type="submit"' . ($instances ? '' : ' disabled') . '>Rodar convites automáticos agora</button></form>';
echo '<span class="wacMuted">Hoje: ' . wa_cloud_auto_invites_today() . ' de ' . wa_cloud_auto_invite_daily_limit() . ' convite(s) automático(s)'
    . ($lastAuto ? ' · última rodada ' . h(date('d/m H:i', $lastAuto)) : '') . '</span>';
echo '</div>';
$lastRes = wa_cloud_setting('auto_invite_last_result', '');
if ($lastRes !== '') {
    echo '<p class="wacMuted" style="margin-top:6px">' . h($lastRes) . '</p>';
}
echo '</section>';

// ---------- 7. Teste ----------
echo '<section class="wacCard">';
echo '<h2><span class="wacStep">7</span> Teste de envio</h2>';
echo '<p class="wacHelp">Manda uma mensagem de verdade. Se a pessoa não falou com o número nas últimas 24 h, sai pelo modelo de Aviso (precisa estar aprovado).</p>';
echo '<form method="post" action="/admin_whatsapp_cloud_post.php"><input type="hidden" name="action" value="send_test">';
echo '<div class="wacGrid">';
echo '<label>Enviar pelo número<select name="instance">';
foreach ($instances as $r) {
    echo '<option value="' . h((string)$r['instance_name']) . '"' . ((string)$r['instance_name'] === $defaultInstance ? ' selected' : '') . '>' . h((string)$r['instance_name'] . ' · ' . (string)($r['cloud_display_phone'] ?? '')) . '</option>';
}
echo '</select></label>';
echo '<label>Para (com DDD)<input name="to" inputmode="tel" placeholder="11999998888" required></label>';
echo '</div>';
echo '<label>Mensagem<textarea name="text" rows="3">Teste da API oficial do WhatsApp — MultiLife Care</textarea></label>';
echo '<div><button class="btn btnPrimary" type="submit"' . ($instances ? '' : ' disabled') . '>Enviar teste</button></div></form>';
echo '</section>';

echo '</div>';
echo '<script>function wacCopy(id){var t=document.getElementById(id).textContent;if(navigator.clipboard){navigator.clipboard.writeText(t).then(function(){alert("Copiado")});}else{var r=document.createRange();r.selectNode(document.getElementById(id));getSelection().removeAllRanges();getSelection().addRange(r);document.execCommand("copy");}}</script>';

view_footer();
