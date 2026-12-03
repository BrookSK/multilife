<?php

declare(strict_types=1);

/**
 * GOWA v9 (go-whatsapp-web-multidevice) — configuração completa: servidor,
 * webhook, números (aparelhos), QR Code / código de pareamento e teste.
 * Ações em admin_whatsapp_gowa_post.php.
 */

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('admin.settings.manage');

wa_gowa_ensure_schema();

$testResult = $_SESSION['wa_gowa_test_result'] ?? null;
unset($_SESSION['wa_gowa_test_result']);
view_header('GOWA (WhatsApp)');
// As consultas ao GOWA podem levar alguns segundos: libera a sessão para não travar as outras abas
session_release();

$isGowa = wa_is_gowa();
$configured = wa_gowa_configured();
$health = $configured ? wa_gowa_health(8) : ['ok' => false, 'error' => 'Preencha o endereço, o usuário e a senha do GOWA.', 'data' => null];
$devices = $health['ok'] ? (wa_gowa_devices() ?? []) : [];
$sources = wa_gowa_credential_sources();
$lastWebhook = (int)wa_gowa_setting('last_webhook_at', '0');
$defaultInstance = wa_default_instance();

$rows = [];
try {
    $rows = db()->query("SELECT id, instance_name, display_name, gowa_device_id, gowa_jid, gowa_state, connection_status, owner_number, is_default
                         FROM whatsapp_instances WHERE status = 'active' ORDER BY is_default DESC, instance_name ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    // bases antigas sem display_name
    try {
        $rows = db()->query("SELECT id, instance_name, gowa_device_id, gowa_jid, gowa_state, connection_status, owner_number, is_default
                             FROM whatsapp_instances WHERE status = 'active' ORDER BY is_default DESC, instance_name ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e2) {}
}
// GOWA em uso (conversas ou grupos): só os números do GOWA (os de outra integração ficam de fora)
if (wa_provider_in_use('gowa')) {
    $rows = array_values(array_filter($rows, static fn($r) => wa_instance_provider((string)$r['instance_name']) === 'gowa'));
}
$linkedDevices = [];
foreach ($rows as $i => $r) {
    $did = wa_gowa_device_id((string)$r['instance_name'], $r);
    $rows[$i]['_device'] = $did;
    $rows[$i]['_exists'] = isset($devices[$did]);
    $linkedDevices[$did] = (string)$r['instance_name'];
}
$freeDevices = array_diff_key($devices, $linkedDevices);
// Webhook de cada aparelho vinculado (até 15, para a tela não demorar)
$webhookOk = [];
if ($health['ok']) {
    $n = 0;
    foreach ($rows as $r) {
        if (!$r['_exists'] || $n++ >= 15) {
            continue;
        }
        $w = wa_gowa_http('GET', '/devices/' . rawurlencode($r['_device']) . '/webhook', [], null, null, 6);
        $url = wa_gowa_ok($w) ? (string)(wa_gowa_results($w)['webhook_url'] ?? '') : '';
        $webhookOk[(string)$r['instance_name']] = $url !== '' && $url === wa_gowa_webhook_url((string)$r['instance_name']);
    }
}

$stateInfo = static function (string $s): array {
    $map = [
        'logged_in' => ['Conectado', '#166534', '#dcfce7'],
        'open' => ['Conectado', '#166534', '#dcfce7'],
        'connected' => ['Conectando', '#854d0e', '#fef9c3'],
        'connecting' => ['Conectando', '#854d0e', '#fef9c3'],
        'disconnected' => ['Desconectado', '#991b1b', '#fee2e2'],
        'close' => ['Desconectado', '#991b1b', '#fee2e2'],
        'missing' => ['Não criado no GOWA', '#334155', '#f1f5f9'],
    ];
    return $map[strtolower($s)] ?? [$s !== '' ? $s : '—', '#334155', '#f1f5f9'];
};
$pill = static function (string $s) use ($stateInfo): string {
    [$t, $fg, $bg] = $stateInfo($s);
    return '<span class="gwPill" style="color:' . $fg . ';background:' . $bg . '">' . h($t) . '</span>';
};
$ago = static function (int $ts): string {
    if ($ts <= 0) {
        return 'nunca';
    }
    $s = max(0, time() - $ts);
    if ($s < 90) return 'há ' . $s . ' s';
    if ($s < 5400) return 'há ' . (int)round($s / 60) . ' min';
    if ($s < 172800) return 'há ' . (int)round($s / 3600) . ' h';
    return 'em ' . date('d/m/Y H:i', $ts);
};

echo '<style>
.gwWrap{max-width:1100px;margin:0 auto;display:grid;gap:16px}
.gwCard{background:hsl(var(--card));border:1px solid hsl(var(--border));border-radius:16px;padding:18px;box-shadow:var(--shadow-card);min-width:0}
.gwCard h2{margin:0 0 4px;font-size:18px;font-weight:800;display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.gwStep{display:inline-flex;align-items:center;justify-content:center;width:26px;height:26px;border-radius:999px;background:hsl(var(--primary));color:#fff;font-size:13px;font-weight:800;flex:0 0 auto}
.gwHelp{font-size:13px;color:hsl(var(--muted-foreground));line-height:1.55;margin:0 0 12px}
.gwGrid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px}
.gwRow{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.gwCopy{display:flex;gap:8px;align-items:center;background:hsl(var(--secondary));border:1px solid hsl(var(--border));border-radius:10px;padding:8px 10px;font-family:ui-monospace,Consolas,monospace;font-size:13px;word-break:break-all}
.gwCopy span{flex:1;min-width:0}
.gwBanner{padding:12px 14px;border-radius:12px;font-size:14px;line-height:1.5}
.gwOk{background:#f0fdf4;border:1px solid #bbf7d0;color:#166534}
.gwWarn{background:#fffbeb;border:1px solid #fde68a;color:#854d0e}
.gwErr{background:#fef2f2;border:1px solid #fecaca;color:#991b1b}
.gwMuted{font-size:12px;color:hsl(var(--muted-foreground))}
.gwPill{display:inline-block;padding:2px 10px;border-radius:999px;font-size:12px;font-weight:700;white-space:nowrap}
.gwNums{display:grid;gap:10px}
.gwNum{border:1px solid hsl(var(--border));border-radius:14px;padding:12px;display:grid;gap:10px}
.gwNumHead{display:flex;gap:10px;align-items:flex-start;justify-content:space-between;flex-wrap:wrap}
.gwNumName{font-weight:800;font-size:15px;word-break:break-all}
.gwActs{display:flex;gap:8px;flex-wrap:wrap}
.gwActs .btn,.gwActs button{font-size:13px;padding:7px 12px}
.gwQrBox{display:none;border-top:1px dashed hsl(var(--border));padding-top:10px;text-align:center}
.gwQrBox img{width:240px;max-width:100%;height:auto;border-radius:10px;background:#fff;padding:8px;border:1px solid hsl(var(--border))}
.gwCode{font-family:ui-monospace,Consolas,monospace;font-size:28px;font-weight:900;letter-spacing:6px;color:hsl(var(--primary));word-break:break-all}
.gwInline{display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end}
.gwInline input,.gwInline select{min-width:0;flex:1 1 180px}
@media(max-width:640px){.gwCard{padding:14px;border-radius:14px}.gwCode{font-size:22px;letter-spacing:4px}.gwActs .btn,.gwActs button{flex:1 1 calc(50% - 8px)}}
</style>';

echo '<div class="gwWrap">';
echo '<div class="gwRow" style="justify-content:space-between">';
echo '<div style="min-width:0"><h1 style="margin:0;font-size:24px;font-weight:900">GOWA v9</h1>';
echo '<div class="gwMuted">Servidor GOWA (go-whatsapp-web-multidevice, Whatsmeow): cada número é um aparelho conectado por QR Code ou por código de pareamento.</div></div>';
echo '<a class="btn" href="/admin_settings.php">← Configurações</a>';
echo '</div>';

$gowaGroups = wa_groups_provider() === 'gowa';
$gowaBtn = static function (string $scope, string $label, string $confirm, bool $primary) use ($health): string {
    return '<form method="post" action="/admin_whatsapp_gowa_post.php" style="margin:0" onsubmit="return confirm(\'' . h(addslashes($confirm)) . '\')">'
        . '<input type="hidden" name="action" value="set_provider"><input type="hidden" name="provider" value="gowa"><input type="hidden" name="scope" value="' . h($scope) . '">'
        . '<button class="btn' . ($primary ? ' btnPrimary' : '') . '" type="submit"' . ($health['ok'] ? '' : ' disabled title="Preencha e teste o servidor primeiro"') . '>' . h($label) . '</button></form>';
};
if (!$isGowa && !$gowaGroups) {
    echo '<div class="gwBanner gwWarn"><strong>A integração em uso agora é: ' . h(wa_provider_label()) . '.</strong> '
        . 'Configure o servidor abaixo, conecte os números e, quando estiver pronto, escolha onde usar o GOWA.';
    echo '<div class="gwRow" style="margin-top:10px">';
    echo $gowaBtn('chat', 'Usar o GOWA agora', 'Passar a usar o GOWA nas conversas (chat, captação direta, avisos)? Os grupos seguem a configuração de grupos.', true);
    echo $gowaBtn('groups', 'Usar só para os grupos', 'Os grupos passam a sair pelo GOWA. As conversas continuam pelo ' . wa_provider_label() . '.', false);
    echo '</div></div>';
} elseif ($isGowa && $gowaGroups) {
    echo '<div class="gwBanner gwOk"><strong>✅ O GOWA está em uso para tudo.</strong> Chat, captação, avisos automáticos e grupos saem por ele. '
        . 'Para trocar: Configurações → WhatsApp Conexão → Integração.</div>';
} elseif ($gowaGroups) {
    echo '<div class="gwBanner gwOk"><strong>✅ O GOWA está em uso nos grupos.</strong> As conversas saem pelo ' . h(wa_provider_label()) . '. '
        . 'Os números criados ou trazidos aqui ficam marcados como do GOWA.</div>';
} else {
    echo '<div class="gwBanner gwOk"><strong>✅ O GOWA está em uso nas conversas.</strong> Os grupos saem pelo ' . h(wa_provider_label(wa_groups_provider())) . '. '
        . 'Para trocar: Configurações → WhatsApp Conexão → Integração.</div>';
}
if (is_array($testResult)) {
    echo '<div class="gwBanner ' . (!empty($testResult['ok']) ? 'gwOk' : 'gwErr') . '">' . h((string)$testResult['message']) . '</div>';
}

// ---------- 1. Servidor ----------
if (wa_gowa_device_prefix() !== '') {
    echo '<div class="gwBanner gwWarn" style="margin-bottom:14px">🧪 <strong>Este sistema é o BETA.</strong> No GOWA ele usa só aparelhos próprios, com nome começando por <code>'
        . h(wa_gowa_device_prefix()) . '</code>, e não vê nem mexe nos aparelhos da produção. Os números copiados da produção aparecem desconectados aqui: '
        . 'para testar, conecte cada um pelo QR Code (cria o aparelho <code>' . h(wa_gowa_device_prefix()) . '&lt;nome&gt;</code>). As mensagens desse aparelho chegam só no beta.</div>';
}
echo '<section class="gwCard">';
echo '<h2><span class="gwStep">1</span> Servidor do GOWA ' . ($health['ok'] ? $pill('open') : '') . '</h2>';
echo '<p class="gwHelp">Endereço da API do GOWA (o mesmo do painel), com a porta. O usuário e a senha são os do Basic Auth do GOWA. '
    . 'A senha fica guardada criptografada no banco; se preferir, defina no servidor as variáveis de ambiente <code>GOWA_URL</code>, <code>GOWA_USER</code>, <code>GOWA_PASSWORD</code> e <code>GOWA_WEBHOOK_SECRET</code>, que têm prioridade sobre esta tela.</p>';
if ($configured) {
    echo '<div class="gwBanner ' . ($health['ok'] ? 'gwOk' : 'gwErr') . '" style="margin-bottom:12px">'
        . ($health['ok'] ? 'GOWA respondeu em <strong>' . h(wa_gowa_base_url()) . '</strong> · ' . count($devices) . ' aparelho(s) cadastrado(s) nele.' : 'O GOWA não aceitou: ' . h((string)$health['error']))
        . '</div>';
}
echo '<form method="post" action="/admin_whatsapp_gowa_post.php">';
echo '<input type="hidden" name="action" value="save_server">';
echo '<div class="gwGrid">';
$envNote = static fn(string $k): string => $sources[$k] === 'ambiente' ? ' <span class="gwPill" style="color:#1e40af;background:#dbeafe">vem do ambiente</span>' : '';
echo '<label>Endereço do GOWA' . $envNote('base_url') . '<input name="base_url" value="' . h(wa_gowa_setting('base_url', '')) . '" placeholder="http://177.104.185.7:8084" inputmode="url" autocomplete="off"></label>';
echo '<label>Usuário (Basic Auth)' . $envNote('username') . '<input name="username" value="' . h(wa_gowa_setting('username', 'admin')) . '" autocomplete="off"></label>';
echo '</div>';
$hasPass = wa_gowa_secret_setting('password') !== '';
echo '<label style="margin-top:12px;display:block">Senha (Basic Auth)' . $envNote('password') . '<input type="password" name="password" autocomplete="new-password" placeholder="' . ($hasPass ? '•••••••• (guardada — deixe vazio para manter)' : 'senha do GOWA') . '"></label>';
$insecure = wa_gowa_setting('webhook_insecure', '0') === '1';
echo '<input type="hidden" name="webhook_insecure" value="0">';
echo '<label style="display:flex !important;gap:8px;align-items:flex-start;margin-top:12px;font-weight:600"><input type="checkbox" name="webhook_insecure" value="1"' . ($insecure ? ' checked' : '') . ' style="width:18px;height:18px;margin-top:2px">'
    . '<span>Aceitar certificado HTTPS inválido do sistema na entrega do webhook<span class="helpText" style="display:block;font-weight:400">Só se o GOWA reclamar do certificado deste site (ex.: domínio temporário). Deixe desligado no normal.</span></span></label>';
echo '<div class="gwRow" style="margin-top:12px"><button class="btn btnPrimary" type="submit">Salvar e testar</button></div>';
echo '</form>';
echo '</section>';

// ---------- 2. Webhook ----------
$whBase = wa_gowa_webhook_base_url();
echo '<section class="gwCard" id="webhook">';
echo '<h2><span class="gwStep">2</span> Webhook (mensagens recebidas)</h2>';
echo '<p class="gwHelp">O sistema grava sozinho este endereço em cada número do GOWA, com um segredo próprio (cada evento chega assinado e o sistema confere a assinatura). '
    . 'Use o botão abaixo depois de trocar o domínio do sistema ou se algum número parou de receber.</p>';
echo '<div class="gwCopy"><span>' . h($whBase !== '' ? $whBase . '?inst=<nome do número>' : 'Endereço do sistema desconhecido: preencha Configurações → Operacional → "App - Base URL pública".') . '</span></div>';
echo '<div class="gwMuted" style="margin-top:6px">Último evento recebido do GOWA: <strong>' . h($ago($lastWebhook)) . '</strong>'
    . ($sources['webhook_secret'] === 'ambiente' ? ' · segredo vem do ambiente (GOWA_WEBHOOK_SECRET)' : '') . '</div>';
echo '<div class="gwRow" style="margin-top:12px">';
echo '<form method="post" action="/admin_whatsapp_gowa_post.php"><input type="hidden" name="action" value="push_webhooks"><button class="btn btnPrimary" type="submit"' . ($health['ok'] ? '' : ' disabled') . '>Gravar webhook em todos os números</button></form>';
if ($sources['webhook_secret'] !== 'ambiente') {
    echo '<form method="post" action="/admin_whatsapp_gowa_post.php" onsubmit="return confirm(\'Gerar um segredo novo e gravar em todos os números do GOWA?\')"><input type="hidden" name="action" value="regen_secret"><button class="btn" type="submit"' . ($health['ok'] ? '' : ' disabled') . '>Trocar o segredo</button></form>';
}
echo '</div>';
echo '<details style="margin-top:12px"><summary style="cursor:pointer;font-weight:700;font-size:13px">Usar outro endereço para o webhook</summary>';
echo '<form method="post" action="/admin_whatsapp_gowa_post.php" style="margin-top:8px"><input type="hidden" name="action" value="save_webhook_url">';
echo '<div class="gwInline"><input name="webhook_url" value="' . h(wa_gowa_setting('webhook_url', '')) . '" placeholder="https://seu-sistema/gowa_webhook.php" inputmode="url"><button class="btn" type="submit">Salvar</button></div>';
echo '<span class="helpText">Vazio = endereço do sistema + <code>/gowa_webhook.php</code>. Depois de salvar, use "Gravar webhook em todos os números".</span>';
echo '</form></details>';
echo '</section>';

// ---------- 3. Números ----------
echo '<section class="gwCard" id="numeros">';
echo '<h2><span class="gwStep">3</span> Números (aparelhos)</h2>';
echo '<p class="gwHelp">Cada WhatsApp do sistema é um aparelho no GOWA com o mesmo nome. "Conectar" cria o aparelho (se ainda não existir), grava o webhook e mostra o QR Code; '
    . 'sem câmera, use o <strong>código de pareamento</strong>: no celular, WhatsApp → Aparelhos conectados → Conectar aparelho → <em>Conectar com número de telefone</em>. '
    . '<strong>Antes de conectar no GOWA, desconecte o número da Evolution/Baileys</strong> (o mesmo número em dois lugares derruba as duas conexões). '
    . 'Usuários e apelido de cada número continuam em Configurações → WhatsApp Conexão → Instâncias.</p>';
if (!$health['ok']) {
    echo '<div class="gwBanner gwWarn">Configure e teste o servidor (passo 1) para ver e conectar os números.</div>';
} else {
    echo '<div class="gwNums">';
    foreach ($rows as $r) {
        $name = (string)$r['instance_name'];
        $dev = $devices[$r['_device']] ?? null;
        $state = $dev === null ? 'missing' : strtolower((string)($dev['state'] ?? ''));
        $jid = $dev !== null ? (string)($dev['jid'] ?? '') : (string)($r['gowa_jid'] ?? '');
        $num = (string)preg_replace('/\D+/', '', (string)preg_replace('/[:@].*$/', '', $jid));
        $label = trim((string)($r['display_name'] ?? '')) !== '' ? (string)$r['display_name'] . ' (' . $name . ')' : $name;
        $safe = h($name);
        $idAttr = 'gw_' . substr(sha1($name), 0, 10);
        echo '<div class="gwNum" id="' . $idAttr . '" data-instance="' . $safe . '">';
        echo '<div class="gwNumHead"><div style="min-width:0"><div class="gwNumName">' . h($label) . ($name === $defaultInstance ? ' <span class="gwMuted" style="font-weight:400">(padrão)</span>' : '') . '</div>';
        echo '<div class="gwMuted">Aparelho no GOWA: <code>' . h($r['_device']) . '</code>' . ($num !== '' ? ' · ' . h(whatsapp_number_display($num)) : '')
            . ($dev !== null && isset($webhookOk[$name]) ? ' · webhook ' . ($webhookOk[$name] ? '✅' : '<strong style="color:#b91c1c">diferente do sistema</strong>') : '') . '</div></div>';
        echo '<div class="gwState">' . $pill($state) . '</div></div>';
        echo '<div class="gwActs">';
        if ($state !== 'logged_in') {
            echo '<button type="button" class="btn btnPrimary" onclick="gwQr(\'' . $idAttr . '\')">' . ($dev === null ? 'Criar e conectar (QR)' : 'Conectar (QR Code)') . '</button>';
            echo '<button type="button" class="btn" onclick="gwShowPair(\'' . $idAttr . '\')">Código de pareamento</button>';
        }
        if ($dev !== null) {
            echo '<form method="post" action="/admin_whatsapp_gowa_post.php" style="display:contents"><input type="hidden" name="action" value="reconnect"><input type="hidden" name="instance" value="' . $safe . '"><button class="btn" type="submit">Reconectar</button></form>';
            echo '<form method="post" action="/admin_whatsapp_gowa_post.php" style="display:contents"><input type="hidden" name="action" value="push_webhook"><input type="hidden" name="instance" value="' . $safe . '"><button class="btn" type="submit">Gravar webhook</button></form>';
        }
        if ($state === 'logged_in') {
            echo '<form method="post" action="/admin_whatsapp_gowa_post.php" style="display:contents" onsubmit="return confirm(\'Desconectar ' . $safe . ' do WhatsApp? Para voltar, será preciso ler o QR Code de novo.\')"><input type="hidden" name="action" value="logout"><input type="hidden" name="instance" value="' . $safe . '"><button class="btn" type="submit" style="background:#f59e0b;color:#fff;border:none">Desconectar</button></form>';
        }
        echo '</div>';
        // Código de pareamento
        echo '<div class="gwPair" style="display:none"><div class="gwInline"><input type="tel" class="gwPairPhone" placeholder="Número do celular com DDD (ex.: 17991429485)" value="' . h($num) . '"><button type="button" class="btn btnPrimary" onclick="gwPair(\'' . $idAttr . '\')">Gerar código</button></div></div>';
        echo '<div class="gwQrBox"></div>';
        // Vincular a outro aparelho do GOWA
        if ($freeDevices || $r['_device'] !== wa_gowa_device_default_id((string)$r['instance_name'])) {
            echo '<details><summary class="gwMuted" style="cursor:pointer">Usar outro aparelho que já existe no GOWA</summary>';
            echo '<form method="post" action="/admin_whatsapp_gowa_post.php" class="gwInline" style="margin-top:8px"><input type="hidden" name="action" value="link_device"><input type="hidden" name="instance" value="' . $safe . '">';
            echo '<select name="device_id"><option value="">' . h($name) . ' (mesmo nome)</option>';
            foreach ($freeDevices as $fid => $fd) {
                $fnum = (string)preg_replace('/\D+/', '', (string)preg_replace('/[:@].*$/', '', (string)($fd['jid'] ?? '')));
                echo '<option value="' . h((string)$fid) . '"' . ((string)$fid === (string)($r['gowa_device_id'] ?? '') ? ' selected' : '') . '>' . h((string)$fid) . ($fnum !== '' ? ' · ' . h($fnum) : '') . ' · ' . h($stateInfo((string)($fd['state'] ?? ''))[0]) . '</option>';
            }
            echo '</select><button class="btn" type="submit">Vincular</button></form></details>';
        }
        echo '</div>';
    }
    if (!$rows) {
        echo '<div class="gwMuted">Nenhum WhatsApp cadastrado no sistema ainda. Crie o primeiro abaixo.</div>';
    }
    echo '</div>';

    // Novo número
    echo '<form method="post" action="/admin_whatsapp_gowa_post.php" style="margin-top:14px;border-top:1px solid hsl(var(--border));padding-top:12px">';
    echo '<input type="hidden" name="action" value="create_number">';
    echo '<div style="font-weight:700;margin-bottom:6px">Novo número</div>';
    echo '<div class="gwInline"><input name="instance_name" placeholder="Nome interno (ex.: ml-captacao-2)" pattern="[A-Za-z0-9_.\-]{2,60}" required><button class="btn btnPrimary" type="submit">Criar no sistema e no GOWA</button></div>';
    echo '<span class="helpText">Letras, números, ponto, traço ou sublinhado. Depois de criar, clique em "Conectar" no número.</span>';
    echo '</form>';

    // Aparelhos do GOWA que não são de nenhum número do sistema
    if ($freeDevices) {
        echo '<div style="margin-top:14px;border-top:1px solid hsl(var(--border));padding-top:12px"><div style="font-weight:700;margin-bottom:6px">Aparelhos no GOWA fora do sistema</div>';
        echo '<div class="gwNums">';
        foreach ($freeDevices as $fid => $fd) {
            $fnum = (string)preg_replace('/\D+/', '', (string)preg_replace('/[:@].*$/', '', (string)($fd['jid'] ?? '')));
            echo '<div class="gwNum"><div class="gwNumHead"><div style="min-width:0"><div class="gwNumName">' . h((string)$fid) . '</div><div class="gwMuted">'
                . h((string)($fd['display_name'] ?? '')) . ($fnum !== '' ? ' · ' . h(whatsapp_number_display($fnum)) : '') . '</div></div>' . $pill((string)($fd['state'] ?? '')) . '</div>';
            echo '<form method="post" action="/admin_whatsapp_gowa_post.php" class="gwActs"><input type="hidden" name="action" value="adopt_device"><input type="hidden" name="device_id" value="' . h((string)$fid) . '">'
                . '<button class="btn" type="submit">Trazer para o sistema</button></form></div>';
        }
        echo '</div></div>';
    }
}
echo '</section>';

// ---------- 4. Teste ----------
echo '<section class="gwCard">';
echo '<h2><span class="gwStep">4</span> Teste de envio</h2>';
echo '<p class="gwHelp">Manda uma mensagem pelo GOWA (mesmo caminho do chat e da captação). A cópia aparece no Chat ao Vivo.</p>';
echo '<form method="post" action="/admin_whatsapp_gowa_post.php">';
echo '<input type="hidden" name="action" value="send_test">';
echo '<div class="gwGrid">';
echo '<label>Enviar pelo número<select name="instance">';
foreach ($rows as $r) {
    if ($r['_exists']) {
        echo '<option value="' . h((string)$r['instance_name']) . '"' . ((string)$r['instance_name'] === $defaultInstance ? ' selected' : '') . '>' . h((string)$r['instance_name']) . '</option>';
    }
}
echo '</select></label>';
echo '<label>Para (com DDD)<input name="to" type="tel" placeholder="17991429485" required></label>';
echo '</div>';
echo '<label style="display:block;margin-top:12px">Mensagem<textarea name="text" rows="2" required>Teste de envio pelo GOWA (MultiLife Care).</textarea></label>';
echo '<div class="gwRow" style="margin-top:12px"><button class="btn btnPrimary" type="submit"' . ($health['ok'] ? '' : ' disabled') . '>Enviar teste</button></div>';
echo '</form>';
echo '<p class="gwMuted" style="margin-top:10px">Guia completo: <code>CONFIGURAR_WHATSAPP_GOWA.md</code> · Diagnóstico de cada mensagem: <a href="/admin_whatsapp_eventos.php">Eventos do WhatsApp</a>.</p>';
echo '</section>';

echo '</div>';

echo <<<'GWJS'
<script>
(function(){
  var timers = {};
  function box(id){ return document.getElementById(id); }
  function post(data){
    var fd = new FormData();
    for (var k in data) { fd.append(k, data[k]); }
    return fetch('/admin_whatsapp_gowa_post.php', {method:'POST', body:fd, credentials:'same-origin', headers:{'Accept':'application/json'}})
      .then(function(r){ return r.json(); });
  }
  function esc(s){ var d=document.createElement('div'); d.textContent=String(s==null?'':s); return d.innerHTML; }
  function watch(id){
    var el = box(id); if(!el) return;
    clearInterval(timers[id]);
    var tries = 0;
    timers[id] = setInterval(function(){
      if (++tries > 60) { clearInterval(timers[id]); return; }
      post({action:'state', instance: el.getAttribute('data-instance')}).then(function(d){
        if (d && d.state === 'open') {
          clearInterval(timers[id]);
          el.querySelector('.gwQrBox').innerHTML = '<div class="gwBanner gwOk">✅ Conectado' + (d.number ? ' · ' + esc(d.number) : '') + '. Atualizando a página…</div>';
          setTimeout(function(){ location.reload(); }, 1500);
        }
      }).catch(function(){});
    }, 3000);
  }
  window.gwQr = function(id){
    var el = box(id); if(!el) return;
    var qb = el.querySelector('.gwQrBox');
    qb.style.display = 'block';
    qb.innerHTML = '<div class="gwMuted">Gerando o QR Code no GOWA…</div>';
    post({action:'qr', instance: el.getAttribute('data-instance')}).then(function(d){
      if (d && d.connected) { qb.innerHTML = '<div class="gwBanner gwOk">✅ Este número já está conectado.</div>'; setTimeout(function(){ location.reload(); }, 1200); return; }
      if (!d || !d.ok) { qb.innerHTML = '<div class="gwBanner gwErr">' + esc((d && d.error) || 'Falha ao gerar o QR Code') + '</div>'; return; }
      qb.innerHTML = '<img alt="QR Code" src="' + d.base64 + '"><div class="gwMuted" style="margin-top:6px">No celular: WhatsApp → Aparelhos conectados → Conectar aparelho. O QR vale ' + (d.duration || 30) + ' s.</div>'
        + '<button type="button" class="btn" style="margin-top:8px" onclick="gwQr(\'' + id + '\')">Gerar outro QR</button>';
      watch(id);
    }).catch(function(e){ qb.innerHTML = '<div class="gwBanner gwErr">' + esc(e.message) + '</div>'; });
  };
  window.gwShowPair = function(id){
    var el = box(id); if(!el) return;
    var p = el.querySelector('.gwPair');
    p.style.display = p.style.display === 'none' ? 'block' : 'none';
  };
  window.gwPair = function(id){
    var el = box(id); if(!el) return;
    var qb = el.querySelector('.gwQrBox');
    var phone = el.querySelector('.gwPairPhone').value;
    qb.style.display = 'block';
    qb.innerHTML = '<div class="gwMuted">Pedindo o código ao GOWA…</div>';
    post({action:'pair_code', instance: el.getAttribute('data-instance'), phone: phone}).then(function(d){
      if (!d || !d.ok) { qb.innerHTML = '<div class="gwBanner gwErr">' + esc((d && d.error) || 'Falha ao gerar o código') + '</div>'; return; }
      qb.innerHTML = '<div class="gwCode">' + esc(d.code) + '</div><div class="gwMuted" style="margin-top:6px">No celular do número: WhatsApp → Aparelhos conectados → Conectar aparelho → <strong>Conectar com número de telefone</strong> e digite o código.</div>';
      watch(id);
    }).catch(function(e){ qb.innerHTML = '<div class="gwBanner gwErr">' + esc(e.message) + '</div>'; });
  };
})();
</script>
GWJS;

view_footer();
