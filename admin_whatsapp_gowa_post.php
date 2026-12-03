<?php

declare(strict_types=1);

/** Ações da tela GOWA (admin_whatsapp_gowa.php). qr, pair_code e state respondem em JSON. */

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('admin.settings.manage');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: /admin_whatsapp_gowa.php');
    exit;
}

wa_gowa_ensure_schema();
$action = (string)($_POST['action'] ?? '');
$instance = trim((string)($_POST['instance'] ?? ''));
$back = static function (string $type, string $msg, string $anchor = ''): void {
    flash_set($type, $msg);
    header('Location: /admin_whatsapp_gowa.php' . $anchor);
    exit;
};
$json = static function (array $data): void {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};
$validName = static fn(string $n): bool => (bool)preg_match('/^[A-Za-z0-9_.\-]{2,60}$/', $n);
$systemInstance = static function (string $name): bool {
    try {
        $st = db()->prepare("SELECT 1 FROM whatsapp_instances WHERE instance_name = ? AND status = 'active' LIMIT 1");
        $st->execute([$name]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
};
/** Cria (ou reativa) a instância no sistema; a primeira vira a padrão. */
$registerInstance = static function (string $name, ?string $deviceId = null): void {
    $st = db()->prepare('SELECT id, status FROM whatsapp_instances WHERE instance_name = ? LIMIT 1');
    $st->execute([$name]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        $isFirst = (int)db()->query("SELECT COUNT(*) FROM whatsapp_instances WHERE status = 'active'")->fetchColumn() === 0;
        db()->prepare("INSERT INTO whatsapp_instances (instance_name, status, is_default, connection_status, created_by) VALUES (?, 'active', ?, 'disconnected', ?)")
            ->execute([$name, $isFirst ? 1 : 0, auth_user_id()]);
        if ($isFirst || wa_default_instance() === '') {
            wa_setting_save('baileys.instance', $name);
        }
    } elseif ((string)$row['status'] !== 'active') {
        db()->prepare("UPDATE whatsapp_instances SET status = 'active', connection_status = 'disconnected' WHERE id = ?")->execute([(int)$row['id']]);
    }
    if ($deviceId !== null) {
        wa_gowa_link_device($name, $deviceId);
    }
    // Número do GOWA (fica marcado quando o GOWA não é a integração das conversas, ex.: só grupos)
    wa_instance_provider_remember($name, 'gowa');
};

try {
    // Ações que precisam de um número do sistema
    if (in_array($action, ['qr', 'pair_code', 'state', 'reconnect', 'logout', 'push_webhook', 'link_device'], true)
        && (!$validName($instance) || !$systemInstance($instance))) {
        if (in_array($action, ['qr', 'pair_code', 'state'], true)) {
            $json(['ok' => false, 'error' => 'Número não encontrado no sistema.']);
        }
        $back('error', 'Número não encontrado no sistema.', '#numeros');
    }
    if (!in_array($action, ['save_server', 'save_webhook_url', 'set_provider'], true) && !wa_gowa_configured()) {
        if (in_array($action, ['qr', 'pair_code', 'state'], true)) {
            $json(['ok' => false, 'error' => 'Preencha o servidor do GOWA primeiro.']);
        }
        $back('error', 'Preencha o servidor do GOWA primeiro.');
    }

    switch ($action) {
        case 'save_server':
            $url = rtrim(trim((string)($_POST['base_url'] ?? '')), '/');
            // Delimitador "~": com "#" a expressão quebrava no "#" de dentro e recusava qualquer endereço
            if ($url !== '' && !preg_match('~^https?://[^\s/?#]+(:\d+)?(/[^\s?#]*)?$~i', $url)) {
                $back('error', 'Endereço inválido. Exemplo: http://177.104.185.7:8084');
            }
            wa_gowa_setting_save('base_url', $url);
            $user = trim((string)($_POST['username'] ?? ''));
            wa_gowa_setting_save('username', $user !== '' ? $user : 'admin');
            $pass = (string)($_POST['password'] ?? '');
            if (trim($pass) !== '') {
                wa_gowa_setting_save('password', $pass, true);
            }
            wa_gowa_setting_save('webhook_insecure', (string)($_POST['webhook_insecure'] ?? '0') === '1' ? '1' : '0');
            audit_log('update', 'whatsapp_gowa', null, null, ['base_url' => $url, 'username' => $user, 'senha' => trim($pass) !== '' ? 'alterada' : 'mantida']);
            $h = wa_gowa_health(10);
            $h['ok'] ? $back('success', 'Servidor salvo. O GOWA respondeu e aceitou a senha (' . (int)($h['data']['devices'] ?? 0) . ' aparelho(s) nele).')
                : $back('error', 'Servidor salvo, mas o teste falhou: ' . $h['error']);
            break;

        case 'save_webhook_url':
            $url = trim((string)($_POST['webhook_url'] ?? ''));
            if ($url !== '' && !preg_match('#^https?://#i', $url)) {
                $back('error', 'O endereço do webhook precisa começar com http:// ou https://.', '#webhook');
            }
            wa_gowa_setting_save('webhook_url', $url);
            $back('success', 'Endereço do webhook salvo. Use "Gravar webhook em todos os números".', '#webhook');
            break;

        case 'regen_secret':
            wa_gowa_setting_save('webhook_secret', bin2hex(random_bytes(24)), true);
            // no break: grava o segredo novo em todos os números
        case 'push_webhooks':
            // Números do sistema que já são aparelhos no GOWA: força a gravação
            $devices = wa_gowa_devices(true) ?? [];
            $fixed = 0;
            $failed = [];
            foreach (db()->query("SELECT instance_name, gowa_device_id FROM whatsapp_instances WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $did = wa_gowa_device_id((string)$row['instance_name'], $row);
                if (!isset($devices[$did])) {
                    continue;
                }
                $w = wa_gowa_webhook_ensure((string)$row['instance_name'], true);
                if ($w['ok']) {
                    $fixed++;
                } else {
                    $failed[] = (string)$row['instance_name'] . ': ' . $w['error'];
                }
            }
            audit_log('update', 'whatsapp_gowa', 'webhook', null, ['gravados' => $fixed, 'falhas' => count($failed), 'segredo_novo' => $action === 'regen_secret']);
            $failed ? $back('error', 'Webhook gravado em ' . $fixed . ' número(s); falhou em: ' . implode(' · ', $failed), '#webhook')
                : $back('success', ($action === 'regen_secret' ? 'Segredo trocado e webhook' : 'Webhook') . ' gravado em ' . $fixed . ' número(s) do GOWA.', '#webhook');
            break;

        case 'qr':
            $r = wa_gowa_login_qr($instance);
            if ($r['ok'] && !$r['connected'] && function_exists('wa_pairing_mark')) {
                wa_pairing_mark($instance); // confere o número quando o QR for lido (duplicado em outra instância)
            }
            $json(['ok' => $r['ok'], 'connected' => $r['connected'], 'base64' => $r['base64'], 'duration' => $r['duration'], 'error' => $r['error']]);
            break;

        case 'pair_code':
            $r = wa_gowa_pair_code($instance, (string)($_POST['phone'] ?? ''));
            $json($r);
            break;

        case 'state':
            $s = wa_gowa_device_state($instance, 8);
            if ($s['state'] === 'open') {
                $guard = function_exists('wa_pairing_pending') && wa_pairing_pending($instance) ? wa_pairing_guard($instance, $s['jid']) : null;
                if ($guard && $guard['blocked']) {
                    $json(['ok' => false, 'state' => 'close', 'error' => $guard['message']]);
                }
                whatsapp_update_connection_status($instance, 'connected', strlen($s['number']) >= 10 ? $s['number'] : null);
                if (function_exists('whatsapp_health_record')) {
                    whatsapp_health_record($instance, 'connection', 'open', null);
                }
            }
            $json(['ok' => true, 'state' => $s['state'], 'number' => $s['number'] !== '' ? whatsapp_number_display($s['number']) : '', 'error' => $s['error']]);
            break;

        case 'reconnect':
            $res = wa_gowa_gateway('POST', '/instance/restart/' . rawurlencode($instance), [], null, 30);
            (int)$res['status'] < 300 ? $back('success', 'Reconexão pedida ao GOWA para "' . $instance . '". Confira em alguns segundos.', '#numeros')
                : $back('error', 'Reconexão recusada: ' . wa_api_error_message($res), '#numeros');
            break;

        case 'logout':
            $res = wa_gowa_gateway('DELETE', '/instance/logout/' . rawurlencode($instance), [], null, 30);
            if ((int)$res['status'] < 300) {
                whatsapp_update_connection_status($instance, 'disconnected');
                audit_log('update', 'whatsapp_instances', null, null, ['action' => 'gowa_logout', 'instance' => $instance]);
                $back('success', '"' . $instance . '" desconectado do WhatsApp.', '#numeros');
            }
            $back('error', 'Não foi possível desconectar: ' . wa_api_error_message($res), '#numeros');
            break;

        case 'push_webhook':
            $w = wa_gowa_webhook_ensure($instance, true);
            $w['ok'] ? $back('success', 'Webhook de "' . $instance . '" gravado no GOWA.', '#numeros') : $back('error', 'Webhook não gravado: ' . $w['error'], '#numeros');
            break;

        case 'link_device':
            $dev = trim((string)($_POST['device_id'] ?? ''));
            if ($dev !== '') {
                $devices = wa_gowa_devices(true) ?? [];
                if (!isset($devices[$dev])) {
                    $back('error', 'Esse aparelho não existe no GOWA.', '#numeros');
                }
                // Um aparelho só pode servir a um número do sistema
                $stO = db()->prepare("SELECT instance_name, gowa_device_id FROM whatsapp_instances WHERE status = 'active' AND instance_name <> ?");
                $stO->execute([$instance]);
                foreach ($stO->fetchAll(PDO::FETCH_ASSOC) as $o) {
                    if (wa_gowa_device_id((string)$o['instance_name'], $o) === $dev) {
                        $back('error', 'Esse aparelho já é do número "' . (string)$o['instance_name'] . '".', '#numeros');
                    }
                }
            }
            wa_gowa_link_device($instance, $dev);
            wa_instance_provider_remember($instance, 'gowa');
            if ($dev !== '') {
                wa_gowa_webhook_ensure($instance, true);
            }
            audit_log('update', 'whatsapp_instances', null, null, ['action' => 'gowa_link_device', 'instance' => $instance, 'device' => $dev !== '' ? $dev : $instance]);
            $back('success', '"' . $instance . '" agora usa o aparelho "' . ($dev !== '' ? $dev : wa_gowa_device_default_id($instance)) . '" do GOWA.', '#numeros');
            break;

        case 'create_number':
            $name = trim((string)($_POST['instance_name'] ?? ''));
            if (!$validName($name)) {
                $back('error', 'Nome interno inválido: use letras, números, ponto, traço ou sublinhado (2 a 60).', '#numeros');
            }
            if ($systemInstance($name)) {
                $back('error', 'Já existe um número com esse nome no sistema.', '#numeros');
            }
            $registerInstance($name);
            $r = wa_gowa_device_ensure($name);
            audit_log('create', 'whatsapp_instances', null, null, ['action' => 'gowa_create', 'instance' => $name, 'ok' => $r['ok']]);
            $r['ok'] ? $back('success', 'Número "' . $name . '" criado no sistema e no GOWA. Agora clique em "Conectar" nele.', '#numeros')
                : $back('error', 'Criado no sistema, mas o GOWA recusou o aparelho: ' . $r['error'], '#numeros');
            break;

        case 'adopt_device':
            $dev = trim((string)($_POST['device_id'] ?? ''));
            $devices = wa_gowa_devices(true) ?? [];
            if ($dev === '' || !isset($devices[$dev])) {
                $back('error', 'Esse aparelho não existe no GOWA.', '#numeros');
            }
            // No beta o aparelho "beta-x" vira o número "x" (o prefixo é só do GOWA)
            $pfx = wa_gowa_device_prefix();
            $plain = $pfx !== '' && str_starts_with($dev, $pfx) ? substr($dev, strlen($pfx)) : $dev;
            $name = $validName($plain) ? $plain : 'gowa-' . substr(preg_replace('/[^A-Za-z0-9]/', '', $plain), 0, 40);
            if ($systemInstance($name)) {
                $back('error', 'Já existe um número "' . $name . '" no sistema: use "Usar outro aparelho" nele.', '#numeros');
            }
            $registerInstance($name, $dev === wa_gowa_device_default_id($name) ? null : $dev);
            wa_gowa_webhook_ensure($name, true);
            $s = wa_gowa_device_state($name, 8);
            if ($s['state'] === 'open') {
                whatsapp_update_connection_status($name, 'connected', strlen($s['number']) >= 10 ? $s['number'] : null);
            }
            audit_log('create', 'whatsapp_instances', null, null, ['action' => 'gowa_adopt', 'instance' => $name, 'device' => $dev]);
            $back('success', 'Aparelho "' . $dev . '" trazido para o sistema como "' . $name . '" (webhook gravado). Vincule aos usuários em Configurações → WhatsApp Conexão → Instâncias.', '#numeros');
            break;

        case 'send_test':
            $to = (string)preg_replace('/\D+/', '', (string)($_POST['to'] ?? ''));
            $text = trim((string)($_POST['text'] ?? ''));
            if (!$validName($instance) || strlen($to) < 10 || $text === '') {
                $back('error', 'Escolha o número, informe o destino com DDD e a mensagem.');
            }
            if (strlen($to) <= 11) {
                $to = '55' . $to;
            }
            $res = wa_gowa_gateway('POST', '/message/sendText/' . rawurlencode($instance), [], ['number' => $to, 'text' => $text], 45);
            $ok = (int)$res['status'] >= 200 && (int)$res['status'] < 300;
            $_SESSION['wa_gowa_test_result'] = ['ok' => $ok, 'message' => $ok
                ? 'Mensagem aceita pelo GOWA (id ' . (string)($res['json']['key']['id'] ?? '') . '). A cópia aparece no Chat ao Vivo; a entrega, em Eventos do WhatsApp.'
                : 'Não enviada: ' . wa_api_error_message($res)];
            header('Location: /admin_whatsapp_gowa.php');
            exit;

        case 'set_provider':
            $p = (string)($_POST['provider'] ?? '');
            if (!isset(WA_PROVIDERS[$p])) {
                $back('error', 'Integração desconhecida.');
            }
            // scope=groups: só os grupos passam a usar esta integração
            $scopeKey = (string)($_POST['scope'] ?? '') === 'groups' ? 'whatsapp.provider_groups' : 'whatsapp.provider';
            wa_setting_save($scopeKey, $p);
            wa_provider_reset_cache();
            audit_log('update', 'admin_settings', $scopeKey, null, ['provider' => $p]);
            if ($p === 'gowa') {
                wa_gowa_webhook_self_heal(true);
            }
            $back('success', ($scopeKey === 'whatsapp.provider_groups' ? 'Integração dos grupos agora: ' : 'Integração das conversas agora: ') . wa_provider_label($p) . '.');
            break;
    }
} catch (Throwable $e) {
    error_log('[WA_GOWA_POST] ' . $action . ': ' . $e->getMessage());
    if (in_array($action, ['qr', 'pair_code', 'state'], true)) {
        $json(['ok' => false, 'error' => 'Erro: ' . $e->getMessage()]);
    }
    $back('error', 'Erro: ' . $e->getMessage());
}

$back('error', 'Ação desconhecida.');
