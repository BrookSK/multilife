<?php

declare(strict_types=1);

/**
 * Cliente do WhatsApp do sistema: serviço ml-baileys-service (Node + Baileys),
 * pasta ml-baileys-service/ deste repositório.
 *
 * O serviço fala o MESMO contrato de API e de webhook da Evolution v2 (rotas,
 * corpos e respostas), então os métodos abaixo mantêm os nomes e formatos que
 * o resto do sistema já usa.
 *
 * Configuração AUTOMÁTICA quando o serviço roda na mesma hospedagem (painel
 * Node.js do Plesk/cPanel, guia CONFIGURAR_WHATSAPP_NA_HOSPEDAGEM.md):
 *   - URL: vazia = https://whatsapp.<domínio do sistema> (conferida sozinha);
 *   - chave: gerada aqui na primeira vez;
 *   - o serviço recebe banco, chave, URLs e retenção pelo arquivo
 *     ml-baileys-service/runtime-config.php, escrito por wa_service_runtime_sync().
 * Tudo pode ser trocado em Configurações → WhatsApp Conexão (ex.: serviço numa VPS):
 *   baileys.base_url, baileys.api_key, baileys.instance,
 *   baileys.message_retention_days (0 = guardar as mensagens para sempre).
 */

/** Pasta do serviço dentro do sistema. */
function wa_service_dir(): string
{
    return dirname(__DIR__) . '/ml-baileys-service';
}

/** O serviço está nesta mesma hospedagem (pasta ml-baileys-service do sistema)? */
function wa_service_embedded(): bool
{
    return is_file(wa_service_dir() . '/app.js');
}

/**
 * Mídia grande não vai dentro do pedido ao serviço: a hospedagem recusa corpos
 * acima de ~1 MB (HTTP 413 "Request Entity Too Large"). Acima deste tamanho de
 * base64 (Configurações: baileys.inline_media_max_kb, padrão 600), o arquivo vai
 * para uploads/wa_outbox/ com nome aleatório e o serviço recebe só o link (ele baixa).
 * Devolve o próprio valor quando não precisa (pequeno, já é URL, ou falhou).
 */
function wa_media_for_api(string $media): string
{
    if ($media === '' || preg_match('#^https?://#i', $media)) {
        return $media;
    }
    // API oficial / GOWA: o arquivo não passa por link (o próprio PHP envia à Meta ou ao GOWA)
    // (com Baileys/Evolution em uso, converte: os gateways leem o link do próprio servidor do arquivo local)
    if (function_exists('wa_provider_in_use') && !wa_provider_in_use('baileys') && !wa_provider_in_use('evolution')) {
        return $media;
    }
    $limitRaw = wa_setting('inline_media_max_kb', '600');
    $limitKb = is_numeric($limitRaw) ? (int)$limitRaw : 600; // 0 = sempre junto (desligado)
    if ($limitKb <= 0 || strlen($media) <= $limitKb * 1024) {
        return $media;
    }
    // O arquivo fica na pasta DESTA instalação: o link usa o endereço da tela em uso
    // (com duas instalações no mesmo banco, o "endereço público" das Configurações
    // pode ser o da outra, onde o arquivo não existe).
    $reqHost = (string)($_SERVER['HTTP_HOST'] ?? '');
    $public = wa_system_public_url();
    if (PHP_SAPI !== 'cli' && $reqHost !== '' && preg_match('/^[a-z0-9.\-]+(:\d+)?$/i', $reqHost)
        && strcasecmp((string)parse_url($public, PHP_URL_HOST), (string)preg_replace('/:\d+$/', '', $reqHost)) !== 0) {
        $public = 'https://' . strtolower($reqHost);
    }
    if ($public === '') {
        return $media;
    }
    $b64 = (string)preg_replace('#^data:[^;,]*;base64,#', '', $media);
    $bin = base64_decode($b64, true);
    if ($bin === false || $bin === '') {
        return $media;
    }
    $dir = dirname(__DIR__) . '/uploads/wa_outbox';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return $media;
    }
    // Pasta só de arquivos de passagem: nunca executa nada e não lista o conteúdo
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Options -Indexes -ExecCGI\n<IfModule mod_php.c>\nphp_flag engine off\n</IfModule>\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8\nRemoveType .php .phtml\n");
    }
    // Limpeza: o serviço baixa na hora; nada aqui precisa durar mais de 1 dia
    if (random_int(1, 20) === 1) {
        foreach ((array)@glob($dir . '/*.bin') as $old) {
            if (is_string($old) && @filemtime($old) < time() - 86400) {
                @unlink($old);
            }
        }
    }
    $name = bin2hex(random_bytes(20)) . '.bin';
    if (@file_put_contents($dir . '/' . $name, $bin, LOCK_EX) === false) {
        return $media;
    }
    return $public . '/uploads/wa_outbox/' . $name;
}

/** Apaga o arquivo de passagem criado por wa_media_for_api() (o serviço já baixou). */
function wa_media_outbox_release(string $value): void
{
    if (preg_match('#/uploads/wa_outbox/([a-f0-9]{40}\.bin)$#', $value, $m)) {
        @unlink(dirname(__DIR__) . '/uploads/wa_outbox/' . $m[1]);
    }
}

/**
 * Erro da API do WhatsApp em texto que dá para ler (sem HTML da hospedagem).
 * @param array $res retorno de WhatsAppApi::request()
 */
function wa_api_error_message(array $res): string
{
    $status = (int)($res['status'] ?? 0);
    if ($status === 413) {
        return 'o arquivo é grande demais para o servidor do WhatsApp (limite da hospedagem). Tente um arquivo menor.';
    }
    $j = is_array($res['json'] ?? null) ? $res['json'] : null;
    if ($j) {
        $m = $j['response']['message'] ?? ($j['message'] ?? ($j['error'] ?? null));
        if (is_array($m)) {
            $parts = [];
            foreach ($m as $item) {
                if (is_array($item) && array_key_exists('exists', $item) && !$item['exists']) {
                    $parts[] = 'o número ' . ($item['number'] ?? '') . ' não tem WhatsApp';
                } else {
                    $parts[] = is_scalar($item) ? (string)$item : json_encode($item, JSON_UNESCAPED_UNICODE);
                }
            }
            $m = implode('; ', $parts);
        }
        if (is_string($m) && trim($m) !== '') {
            return trim($m);
        }
    }
    $raw = trim((string)($res['body_raw'] ?? ''));
    if ($raw !== '' && stripos($raw, '<html') !== false) {
        // Página de erro da hospedagem: só o título
        $raw = preg_match('#<title>(.*?)</title>#is', $raw, $t) ? trim(html_entity_decode(strip_tags($t[1]))) : trim(preg_replace('/\s+/', ' ', strip_tags($raw)));
    }
    $raw = mb_strimwidth((string)preg_replace('/\s+/', ' ', $raw), 0, 200, '…');
    return $raw !== '' ? $raw . ($status ? ' (HTTP ' . $status . ')' : '') : ($status ? 'HTTP ' . $status : 'sem resposta do serviço WhatsApp');
}

/** Endereço público do sistema (sem barra no final), ou '' se não der para saber. */
function wa_system_public_url(): string
{
    $public = trim((string)admin_setting_get('app.public_base_url', ''));
    if ($public === '') {
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '') {
            return '';
        }
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $public = ($https ? 'https' : 'http') . '://' . $host;
    }
    return rtrim($public, '/');
}

/** URLs candidatas do serviço na hospedagem: subdomínio "whatsapp." do sistema. */
function wa_service_candidate_urls(): array
{
    $p = parse_url(wa_system_public_url());
    $host = strtolower((string)($p['host'] ?? ''));
    if ($host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP)) {
        return [];
    }
    $host = (string)preg_replace('/^www\./', '', $host);
    if (str_starts_with($host, 'whatsapp.')) {
        $host = substr($host, 9);
    }
    return ['https://whatsapp.' . $host, 'http://whatsapp.' . $host];
}

/**
 * URL base do serviço WhatsApp (sem barra no final). Ordem: a digitada em
 * Configurações; a descoberta automaticamente (baileys.detected_url); o
 * subdomínio padrão https://whatsapp.<domínio>.
 */
function wa_api_base_url(): string
{
    // Telas e chamadas genéricas: integração das telas de número (a das conversas;
    // se ela for a API oficial, a dos grupos). Cada chamada ainda passa pelo
    // roteador (wa_route_call), que manda para a integração do número/grupo.
    return wa_api_base_url_for(wa_connect_provider());
}

/** Endereço de uma integração (cloud/gowa: endereço "falso" atendido no próprio PHP). */
function wa_api_base_url_for(string $provider): string
{
    // API oficial: as chamadas são atendidas aqui mesmo (app/whatsapp_cloud_gateway.php)
    if ($provider === 'cloud') {
        return WA_CLOUD_BASE;
    }
    // GOWA v9: rotas traduzidas em app/whatsapp_gowa_gateway.php
    if ($provider === 'gowa') {
        return WA_GOWA_BASE;
    }
    // Evolution API num servidor próprio (mesmas rotas do Baileys)
    if ($provider === 'evolution') {
        return rtrim(trim((string)admin_setting_get('evolution.base_url', '')), '/');
    }
    $set = rtrim(trim((string)admin_setting_get('baileys.base_url', '')), '/');
    if ($set !== '') {
        return $set;
    }
    $detected = rtrim(trim((string)admin_setting_get('baileys.detected_url', '')), '/');
    if ($detected !== '') {
        return $detected;
    }
    return wa_service_candidate_urls()[0] ?? '';
}

/** A URL veio de Configurações (e não da detecção automática)? */
function wa_api_base_url_is_manual(): bool
{
    if (!wa_provider_in_use('baileys')) {
        return true;
    }
    return trim((string)admin_setting_get('baileys.base_url', '')) !== '';
}

/** Grava uma configuração (admin_settings). */
function wa_setting_save(string $key, string $value): void
{
    db()->prepare('INSERT INTO admin_settings (setting_key, setting_value) VALUES (?, ?)
                   ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$key, $value]);
}

/**
 * Chave da API do serviço WhatsApp. Com o serviço na mesma hospedagem, é
 * gerada sozinha na primeira vez (e entregue ao serviço pelo runtime-config.php).
 */
function wa_api_key(): string
{
    return wa_api_key_for(wa_connect_provider());
}

/** Chave de uma integração. */
function wa_api_key_for(string $provider): string
{
    if ($provider === 'cloud') {
        return 'cloud-api'; // o token da Meta fica em cloud.access_token
    }
    if ($provider === 'gowa') {
        return 'gowa'; // usuário/senha do GOWA ficam em gowa.* (ou nas variáveis de ambiente)
    }
    if ($provider === 'evolution') {
        return trim((string)admin_setting_get('evolution.api_key', ''));
    }
    static $cache = null;
    if ($cache !== null && $cache !== '') {
        return $cache;
    }
    $key = trim((string)admin_setting_get('baileys.api_key', ''));
    if ($key === '' && wa_service_embedded()) {
        $key = bin2hex(random_bytes(24));
        try {
            wa_setting_save('baileys.api_key', $key);
            $cache = $key;
            wa_service_runtime_sync(true);
        } catch (Throwable $e) {
            error_log('[WHATSAPP_API] não foi possível gravar a chave gerada: ' . $e->getMessage());
            return '';
        }
    }
    return $cache = $key;
}

/** Dias que o serviço guarda as mensagens. 0 = para sempre (padrão). */
function wa_message_retention_days(): int
{
    return max(0, (int)wa_setting('message_retention_days', '0'));
}

/** Conteúdo do runtime-config.php (o que o serviço precisa para funcionar sozinho). */
function wa_service_runtime_payload(): array
{
    $cfg = require dirname(__DIR__) . '/config/config.php';
    $db = is_array($cfg['db'] ?? null) ? $cfg['db'] : [];
    $socket = (string)(ini_get('pdo_mysql.default_socket') ?: (ini_get('mysqli.default_socket') ?: ''));
    $system = wa_system_public_url();
    return [
        'db' => [
            'host' => (string)($db['host'] ?? 'localhost'),
            'port' => (int)($db['port'] ?? 3306),
            'name' => (string)($db['name'] ?? ''),
            'user' => (string)($db['user'] ?? ''),
            'pass' => (string)($db['pass'] ?? ''),
            'socket_hint' => $socket,
        ],
        'api_key' => wa_api_key_for('baileys'),
        'public_url' => wa_api_base_url_for('baileys'),
        'default_webhook_url' => ($wh = rtrim(trim((string)admin_setting_get('baileys.webhook_url', '')), '/')) !== ''
            ? $wh : ($system !== '' ? $system . '/chat_webhook.php' : ''),
        'message_retention_days' => wa_message_retention_days(),
        'status_retention_days' => max(0, (int)wa_setting('status_retention_days', '90')),
        'event_log_retention_days' => function_exists('wa_event_log_retention_days') ? wa_event_log_retention_days() : 90,
        'event_log_debug' => (string)admin_setting_get('baileys.event_log_debug', '1') === '0' ? '0' : '1',
        'system_local_ip' => (string)admin_setting_get('baileys.system_local_ip', ''),
    ];
}

/**
 * Escreve ml-baileys-service/runtime-config.php (só se mudou).
 * 1ª linha PHP que sai na hora: aberto pelo navegador, não mostra nada.
 */
function wa_service_runtime_sync(bool $force = false): bool
{
    static $done = false;
    if (!wa_service_embedded() || ($done && !$force) || !wa_provider_uses_service()) {
        return false;
    }
    $done = true;
    $file = wa_service_dir() . '/runtime-config.php';
    try {
        $payload = wa_service_runtime_payload();
        if ($payload['api_key'] === '') {
            return false;
        }
        // Rodando pelo cron (sem endereço do site) não apaga o que já estava gravado
        if ($payload['public_url'] === '' || $payload['default_webhook_url'] === '') {
            $old = wa_service_runtime_read();
            if ($payload['public_url'] === '') {
                $payload['public_url'] = (string)($old['public_url'] ?? '');
            }
            if ($payload['default_webhook_url'] === '') {
                $payload['default_webhook_url'] = (string)($old['default_webhook_url'] ?? '');
            }
        }
        $content = "<?php http_response_code(404); exit; ?>\n" . json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        if (is_file($file) && @file_get_contents($file) === $content) {
            return true;
        }
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $content) === false) {
            error_log('[WHATSAPP_API] sem permissão para gravar ' . $file);
            return false;
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }
        return true;
    } catch (Throwable $e) {
        error_log('[WHATSAPP_API] runtime-config: ' . $e->getMessage());
        return false;
    }
}

/** Cria no serviço a instância do sistema que ainda não existe lá. */
function wa_service_ensure_instance(string $instanceName): bool
{
    try {
        return (new WhatsAppApi(null, null, $instanceName))->ensureInstance($instanceName);
    } catch (Throwable $e) {
        error_log('[WHATSAPP_API] ' . $e->getMessage());
        return false;
    }
}

/** Lê o runtime-config.php atual (ou []). */
function wa_service_runtime_read(): array
{
    $raw = @file_get_contents(wa_service_dir() . '/runtime-config.php');
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $nl = strpos($raw, "\n");
    $json = $nl !== false && str_starts_with($raw, '<?php') ? substr($raw, $nl + 1) : $raw;
    $data = json_decode($json, true);
    return is_array($data) ? $data : [];
}

/**
 * /health do serviço (sem chave).
 *
 * @return array{ok:bool, url:string, http:int, data:?array, error:string}
 */
function wa_service_health(?string $url = null, int $timeoutSeconds = 6, ?string $provider = null): array
{
    $provider = $provider ?? wa_connect_provider();
    if ($provider === 'cloud') {
        $h = wa_cloud_health($timeoutSeconds);
        $h['data'] = ['ready' => $h['ok'], 'phase' => $h['ok'] ? 'pronto' : $h['error'], 'clientName' => 'cloud-api', 'instances' => count(wa_cloud_instances())];
        return $h;
    }
    if ($provider === 'gowa') {
        $h = wa_gowa_health($timeoutSeconds);
        $h['data'] = ($h['data'] ?? []) + ['ready' => $h['ok'], 'phase' => $h['ok'] ? 'pronto' : $h['error'], 'clientName' => 'gowa',
            'instances' => (int)($h['data']['devices'] ?? 0)];
        return $h;
    }
    if ($provider === 'evolution') {
        // Evolution v2: "GET /" responde {status:200, message:"Welcome to the Evolution API", version}
        $url = rtrim($url ?? wa_api_base_url_for('evolution'), '/');
        if ($url === '') {
            return ['ok' => false, 'url' => '', 'http' => 0, 'data' => null, 'error' => 'endereço da Evolution API não configurado'];
        }
        try {
            $res = http_json_request('GET', $url . '/', ['apikey' => wa_api_key_for('evolution')], null, $timeoutSeconds);
            $j = is_array($res['json'] ?? null) ? $res['json'] : null;
            $ok = (int)$res['status'] === 200;
            return ['ok' => $ok, 'url' => $url, 'http' => (int)$res['status'], 'data' => ($j ?? []) + ['ready' => $ok, 'phase' => $ok ? 'pronto' : 'sem resposta'],
                'error' => $ok ? '' : 'HTTP ' . (int)$res['status']];
        } catch (Throwable $e) {
            return ['ok' => false, 'url' => $url, 'http' => 0, 'data' => null, 'error' => $e->getMessage()];
        }
    }
    $url = rtrim($url ?? wa_api_base_url_for('baileys'), '/');
    if ($url === '') {
        return ['ok' => false, 'url' => '', 'http' => 0, 'data' => null, 'error' => 'endereço do serviço desconhecido'];
    }
    try {
        $res = http_json_request('GET', $url . '/health', [], null, $timeoutSeconds);
        $j = is_array($res['json'] ?? null) ? $res['json'] : null;
        $ok = (int)$res['status'] === 200 && ($j['clientName'] ?? '') === 'ml-baileys-service';
        return ['ok' => $ok, 'url' => $url, 'http' => (int)$res['status'], 'data' => $j,
            'error' => $ok ? '' : ((int)$res['status'] === 200 ? 'o endereço não é o serviço WhatsApp' : 'HTTP ' . (int)$res['status'])];
    } catch (Throwable $e) {
        return ['ok' => false, 'url' => $url, 'http' => 0, 'data' => null, 'error' => $e->getMessage()];
    }
}

/**
 * Mantém o serviço ligado e configurado. Chamado pelo cron e pelas telas
 * abertas (no máximo 1 vez a cada 50 s para o sistema todo):
 *  - grava o runtime-config.php (banco, chave, URLs, retenção);
 *  - acessa /health: na hospedagem com painel Node.js, é o acesso que liga o
 *    serviço depois de um reinício do servidor;
 *  - URL automática: descobre se o subdomínio responde em https ou http.
 *
 * @return array|null resultado do /health (null = pulado, rodou há pouco)
 */
function wa_service_keepalive(bool $force = false): ?array
{
    static $ran = false;
    if ($ran && !$force) {
        return null;
    }
    $ran = true;
    // Integrações em uso (conversas e grupos podem ser diferentes); a API oficial
    // não tem nada para manter ligado (a Meta é quem hospeda)
    $providers = array_values(array_filter(wa_providers_in_use(), static fn($p) => $p !== 'cloud'));
    if (!$providers) {
        return null;
    }
    if (in_array('baileys', $providers, true)) {
        wa_system_local_ip_remember();
    }
    try {
        $last = (int)admin_setting_get('baileys.keepalive_at', '0');
        if (!$force && time() - $last < 50) {
            return null;
        }
        wa_setting_save('baileys.keepalive_at', (string)time());
    } catch (Throwable $e) {
        return null;
    }
    $first = null;
    foreach ($providers as $p) {
        $h = wa_service_keepalive_provider($p);
        if ($h !== null && ($first === null || $p === wa_connect_provider())) {
            $first = $h;
        }
    }
    return $first;
}

/** Uma rodada do keepalive para uma integração (já passou pelo intervalo de 50 s). */
function wa_service_keepalive_provider(string $provider): ?array
{
    if ($provider === 'gowa') {
        // GOWA roda em servidor próprio: confere se responde, a situação de cada
        // número (1 vez por minuto) e se o webhook de cada um aponta para o sistema
        if (!wa_gowa_configured()) {
            return null;
        }
        $h = wa_service_health(null, 6, 'gowa');
        wa_service_keepalive_log($h);
        if ($h['ok']) {
            wa_gowa_poll_states();
            wa_gowa_webhook_self_heal();
        }
        return $h;
    }
    if ($provider === 'evolution') {
        // Só confere os webhooks dos números (a Evolution roda em servidor próprio)
        $h = wa_service_health(null, 6, 'evolution');
        wa_service_keepalive_log($h);
        if ($h['ok']) {
            wa_webhook_self_heal(false, 'evolution');
        }
        return $h;
    }
    if ($provider !== 'baileys') {
        return null;
    }
    wa_service_runtime_sync();
    $h = wa_service_health(null, 6, 'baileys');
    if (!$h['ok'] && !wa_api_base_url_is_manual()) {
        foreach (wa_service_candidate_urls() as $cand) {
            if ($cand === $h['url']) {
                continue;
            }
            $try = wa_service_health($cand, 5, 'baileys');
            if ($try['ok']) {
                $h = $try;
                break;
            }
        }
    }
    wa_service_keepalive_log($h);
    if ($h['ok']) {
        wa_webhook_self_heal(false, 'baileys');
    }
    if ($h['ok'] && !wa_api_base_url_is_manual() && $h['url'] !== rtrim((string)admin_setting_get('baileys.detected_url', ''), '/')) {
        try {
            wa_setting_save('baileys.detected_url', $h['url']);
            wa_service_runtime_sync(true);
        } catch (Throwable $e) {}
    }
    return $h;
}

/**
 * Guarda o IP em que o site atende neste servidor (SERVER_ADDR). O serviço
 * WhatsApp usa esse IP para entregar o webhook quando a hospedagem não deixa o
 * servidor abrir o próprio endereço público (conexão recusada).
 */
function wa_system_local_ip_remember(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    $ip = trim((string)($_SERVER['SERVER_ADDR'] ?? ''));
    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return;
    }
    try {
        if ((string)admin_setting_get('baileys.system_local_ip', '') !== $ip) {
            wa_setting_save('baileys.system_local_ip', $ip);
            wa_service_runtime_sync(true);
        }
    } catch (Throwable $e) {
    }
}

/**
 * Confere (a cada 5 min) se cada número entrega no endereço de webhook das
 * Configurações e corrige o que estiver diferente. Sem isso, trocar o campo
 * "Endereço que recebe as mensagens" podia não chegar ao número (ex.: a regravação
 * falhou na hora de salvar) e as mensagens continuavam indo para o endereço antigo.
 */
function wa_webhook_self_heal(bool $force = false, ?string $provider = null): array
{
    $out = ['checked' => 0, 'fixed' => 0, 'failed' => 0];
    $provider = $provider ?? wa_connect_provider();
    if (!function_exists('whatsapp_webhook_public_url') || !function_exists('whatsapp_list_all_instances') || $provider === 'cloud') {
        return $out; // API oficial: o webhook é configurado no app da Meta
    }
    if ($provider === 'gowa') {
        return wa_gowa_configured() ? wa_gowa_webhook_self_heal($force) : $out; // webhook por aparelho, com segredo
    }
    try {
        $checkKey = ($provider === 'evolution' ? 'evolution' : 'baileys') . '.webhook_check_at';
        $last = (int)admin_setting_get($checkKey, '0');
        if (!$force && time() - $last < 300) {
            return $out;
        }
        wa_setting_save($checkKey, (string)time());
        $want = whatsapp_webhook_public_url();
        if ($want === '' || !preg_match('#^https?://#i', $want)) {
            return $out;
        }
        // Uma consulta só: os números que existem no serviço, já com o webhook de cada um
        // (os que ainda não foram conectados no serviço ficam de fora, sem gerar erro)
        $list = WhatsAppApi::forProvider($provider, wa_default_instance() !== '' ? wa_default_instance() : 'x')->request('GET', '/instance/fetchInstances', [], null, 10);
        $items = is_array($list['json'] ?? null) ? $list['json'] : [];
        $system = [];
        foreach (whatsapp_list_all_instances() as $wi) {
            $wn = (string)($wi['instance_name'] ?? '');
            if ($wn !== '' && wa_instance_provider($wn) === $provider) {
                $system[$wn] = true;
            }
        }
        foreach ($items as $it) {
            $it = is_array($it['instance'] ?? null) ? $it['instance'] : $it;
            $name = (string)($it['name'] ?? ($it['instanceName'] ?? ''));
            if ($name === '' || !isset($system[$name])) {
                continue;
            }
            $wh = is_array($it['Webhook'] ?? null) ? $it['Webhook'] : [];
            $cur = ['url' => (string)($wh['url'] ?? ''), 'enabled' => array_key_exists('enabled', $wh) ? (bool)$wh['enabled'] : null];
            $out['checked']++;
            if (rtrim($cur['url'], '/') === rtrim($want, '/') && $cur['enabled'] !== false) {
                continue;
            }
            $ok = whatsapp_webhook_configure($name, $want);
            $out[$ok ? 'fixed' : 'failed']++;
            if (function_exists('wa_event_log')) {
                wa_event_log($ok ? 'warn' : 'error', 'webhook', $ok ? 'webhook_corrigido' : 'webhook_nao_corrigido', [
                    'instance' => $name,
                    'summary' => $ok
                        ? 'O número entregava as mensagens em ' . ($cur['url'] !== '' ? $cur['url'] : '(nenhum endereço)') . '; corrigido para ' . $want . ' (Configurações)'
                        : 'O número entrega as mensagens em ' . ($cur['url'] !== '' ? $cur['url'] : '(nenhum endereço)') . ' e NÃO foi possível trocar para ' . $want,
                    'details' => ['antes' => $cur['url'], 'depois' => $want, 'ativoAntes' => $cur['enabled']],
                ]);
            }
        }
    } catch (Throwable $e) {
        error_log('[WEBHOOK_HEAL] ' . $e->getMessage());
    }
    return $out;
}

/**
 * Log do keepalive: registra quando o serviço sai do ar, enquanto continua
 * fora (a cada 30 min) e quando volta. Não registra cada verificação boa.
 */
function wa_service_keepalive_log(array $h): void
{
    if (!function_exists('wa_event_log')) {
        return;
    }
    try {
        $since = (int)admin_setting_get('baileys.keepalive_fail_since', '0');
        $lastLog = (int)admin_setting_get('baileys.keepalive_fail_logged', '0');
        $d = is_array($h['data'] ?? null) ? $h['data'] : [];
        if ($h['ok']) {
            if ($since > 0) {
                wa_setting_save('baileys.keepalive_fail_since', '0');
                wa_event_log('info', 'sistema', 'servico_voltou', [
                    'summary' => 'O serviço WhatsApp voltou a responder (ficou fora ' . max(1, (int)round((time() - $since) / 60)) . ' min)',
                    'details' => ['url' => $h['url'], 'fase' => $d['phase'] ?? null],
                ]);
            } elseif (empty($d['ready']) && time() - $lastLog > 1800) {
                // No ar, mas parado numa fase (aguardando chave, banco, outro processo...)
                wa_setting_save('baileys.keepalive_fail_logged', (string)time());
                wa_event_log('warn', 'sistema', 'servico_nao_pronto', [
                    'summary' => 'O serviço WhatsApp está no ar mas ainda não ficou pronto: ' . (string)($d['phase'] ?? '?'),
                    'error' => $d['error'] ?? null,
                    'details' => ['url' => $h['url'], 'fase' => $d['phase'] ?? null, 'ligadoHaSeg' => $d['uptimeSec'] ?? null],
                ]);
            }
            return;
        }
        if ($since <= 0) {
            wa_setting_save('baileys.keepalive_fail_since', (string)time());
        }
        if ($since <= 0 || time() - $lastLog > 1800) {
            wa_setting_save('baileys.keepalive_fail_logged', (string)time());
            wa_event_log('error', 'sistema', 'servico_fora_do_ar', [
                'summary' => 'O serviço WhatsApp NÃO respondeu ' . ($since > 0 ? '(fora há ' . (int)round((time() - $since) / 60) . ' min)' : '') . ': ' . (string)$h['error'] . '. Sem ele nada é enviado nem recebido.',
                'http' => (int)($h['http'] ?? 0) ?: null,
                'error' => (string)$h['error'],
                'details' => ['url' => $h['url'], 'urlManual' => wa_api_base_url_is_manual(), 'candidatas' => wa_service_candidate_urls()],
            ]);
        }
    } catch (Throwable $e) {
    }
}

/**
 * Configuração do WhatsApp que não depende do servidor (instância padrão,
 * telefone do admin...). Bases que ainda não salvaram a chave nova usam o valor
 * antigo (evolution.*), para não perder a configuração na troca.
 */
function wa_setting(string $name, string $default = ''): string
{
    $v = admin_setting_get('baileys.' . $name, null);
    if ($v === null || trim($v) === '') {
        $v = admin_setting_get('evolution.' . $name, null);
    }
    return $v === null || trim($v) === '' ? $default : trim($v);
}

/** WhatsApp padrão das mensagens automáticas (cron, aprovações, avisos). */
function wa_default_instance(): string
{
    return wa_setting('instance');
}

/** Serviço configurado (URL + chave)? */
function wa_api_configured(): bool
{
    if (wa_provider() === 'cloud') {
        return wa_cloud_configured();
    }
    if (wa_provider() === 'gowa') {
        return wa_gowa_configured();
    }
    return wa_api_base_url() !== '' && wa_api_key() !== '';
}

/** Cliente para uma instância (padrão: a instância padrão). */
function wa_api(?string $instance = null): WhatsAppApi
{
    return new WhatsAppApi(null, null, $instance);
}

/** Cabeçalhos de autenticação do serviço (para chamadas cURL diretas). */
function wa_api_headers(): array
{
    return ['apikey' => wa_api_key()];
}

/**
 * Chamada "crua" a uma rota do WhatsApp por URL completa (telas antigas que
 * montavam o cURL na mão). Funciona com as três integrações: na API oficial a
 * URL "cloud-gateway://local/..." é atendida aqui mesmo, sem rede.
 *
 * @param mixed $body array/objeto (vira JSON), string JSON ou null
 * @return array{status:int, body:string, json:mixed, error:string}
 */
function wa_raw_request(string $method, string $url, $body = null, int $timeoutSeconds = 30): array
{
    try {
        if (is_string($body) && $body !== '') {
            $decoded = json_decode($body, true);
            $body = is_array($decoded) ? $decoded : $body;
        }
        // URL de uma integração conhecida: passa pelo roteador (grupo → integração dos
        // grupos; o resto → integração do número)
        foreach (wa_route_known_bases() as $base) {
            if ($url === $base || str_starts_with($url, $base . '/') || str_starts_with($url, $base . '?')) {
                $path = substr($url, strlen($base));
                $path = $path === '' ? '/' : $path;
                $r = wa_route_call($method, $path, [], $body === '' ? null : $body);
                $res = wa_route_dispatch($r['provider'], $method, $r['path'], [], $body === '' ? null : $body, $timeoutSeconds);
                return ['status' => (int)$res['status'], 'body' => (string)$res['body_raw'], 'json' => $res['json'], 'error' => ''];
            }
        }
        $res = http_json_request($method, $url, ['apikey' => wa_api_key()], $body === '' ? null : $body, $timeoutSeconds);
        return ['status' => (int)$res['status'], 'body' => (string)$res['body_raw'], 'json' => $res['json'], 'error' => ''];
    } catch (Throwable $e) {
        return ['status' => 0, 'body' => '', 'json' => null, 'error' => $e->getMessage()];
    }
}

/**
 * Telas de diagnóstico do Baileys/Evolution (QR Code, serviço, webhook do
 * serviço) não se aplicam à API oficial: mostra o aviso e para.
 */
function wa_cloud_page_guard(string $what = 'Esta ferramenta'): void
{
    // Só barra quando nenhuma integração com QR Code está em uso (conversas e grupos na API oficial)
    if (!function_exists('wa_connect_provider') || wa_connect_provider() !== 'cloud') {
        return;
    }
    $msg = $what . ' é do Baileys/Evolution (QR Code e serviço próprio) e não se aplica à API oficial do WhatsApp, que está em uso. Use Configurações → WhatsApp → API oficial.';
    $wantsJson = stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'json') !== false
        || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
        || str_contains((string)($_SERVER['SCRIPT_NAME'] ?? ''), '_post') || str_contains((string)($_SERVER['SCRIPT_NAME'] ?? ''), 'proxy');
    if ($wantsJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => $msg, 'cloud' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (function_exists('view_header')) {
        view_header('API oficial do WhatsApp');
        echo '<div class="card" style="max-width:720px;margin:20px auto;line-height:1.6"><div style="font-size:40px">ℹ️</div><p>' . h($msg) . '</p><a class="btn btnPrimary" href="/admin_whatsapp_cloud.php">Abrir a API oficial</a> <a class="btn" href="javascript:history.back()">Voltar</a></div>';
        view_footer();
        exit;
    }
    echo $msg;
    exit;
}

/**
 * Telas que dependem do serviço ml-baileys-service desta hospedagem (monitor,
 * sincronizar, reconexão pelo monitor): com outra integração em uso, mostra o
 * aviso e para. A API oficial já é barrada por wa_cloud_page_guard().
 */
function wa_service_page_guard(string $what = 'Esta ferramenta'): void
{
    if (!function_exists('wa_provider') || wa_provider_in_use('baileys') || wa_connect_provider() === 'cloud') {
        return;
    }
    $msg = $what . ' usa o serviço Baileys desta hospedagem e não se aplica à integração em uso (' . wa_provider_label(wa_connect_provider()) . ').'
        . (wa_connect_provider() === 'gowa' ? ' A situação de cada número no GOWA aparece em Configurações → WhatsApp → GOWA e em Eventos do WhatsApp.' : '');
    $wantsJson = stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'json') !== false
        || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
        || str_contains((string)($_SERVER['SCRIPT_NAME'] ?? ''), '_post');
    if ($wantsJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'success' => false, 'msg' => $msg, 'error' => $msg], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (function_exists('view_header')) {
        view_header('WhatsApp');
        echo '<div class="card" style="max-width:720px;margin:20px auto;line-height:1.6"><div style="font-size:40px">ℹ️</div><p>' . h($msg) . '</p>'
            . (wa_connect_provider() === 'gowa' ? '<a class="btn btnPrimary" href="/admin_whatsapp_gowa.php">Abrir o GOWA</a> ' : '')
            . '<a class="btn" href="/admin_whatsapp_eventos.php">Eventos do WhatsApp</a> <a class="btn" href="javascript:history.back()">Voltar</a></div>';
        view_footer();
        exit;
    }
    echo $msg;
    exit;
}

final class WhatsAppApi
{
    private $baseUrl;
    private $apiKey;
    private $instance;
    /** Integração fixa (sem roteador): só para manutenção de uma integração específica. */
    private $forcedProvider = '';

    public function __construct(?string $baseUrl = null, ?string $apiKey = null, ?string $instance = null)
    {
        $this->baseUrl = rtrim((string)($baseUrl !== null && $baseUrl !== '' ? $baseUrl : wa_api_base_url()), '/');
        $this->apiKey = (string)($apiKey !== null && $apiKey !== '' ? $apiKey : wa_api_key());
        $this->instance = (string)($instance !== null && $instance !== '' ? $instance : wa_default_instance());

        if ($this->baseUrl === '' || $this->apiKey === '' || $this->instance === '') {
            $what = [
                'cloud' => 'API oficial do WhatsApp não configurada: confira Configurações → WhatsApp → API oficial (token, conta e número padrão).',
                'evolution' => 'Evolution API não configurada: confira Configurações → WhatsApp Conexão (endereço, API Key e WhatsApp padrão).',
                'gowa' => 'GOWA não configurado: confira Configurações → WhatsApp → GOWA (endereço, usuário, senha) e o WhatsApp padrão.',
            ][wa_connect_provider()] ?? 'Serviço WhatsApp (Baileys) não configurado: confira Configurações → WhatsApp Conexão (endereço do serviço e WhatsApp padrão).';
            throw new RuntimeException($what);
        }
    }

    /** Cliente preso a uma integração (as chamadas não passam pelo roteador). */
    public static function forProvider(string $provider, string $instance): self
    {
        $api = new self(wa_api_base_url_for($provider) !== '' ? wa_api_base_url_for($provider) : 'unconfigured://' . $provider,
            wa_api_key_for($provider) !== '' ? wa_api_key_for($provider) : '-', $instance);
        $api->forcedProvider = $provider;
        return $api;
    }

    /** Chamadas desta instância vão para a API oficial (sem rede até o gateway)? */
    private function isCloud(): bool
    {
        return str_starts_with($this->baseUrl, WA_CLOUD_BASE);
    }

    /** Chamadas desta instância vão para o GOWA (traduzidas pelo gateway)? */
    private function isGowa(): bool
    {
        return str_starts_with($this->baseUrl, WA_GOWA_BASE);
    }

    /** O endereço é de uma das integrações (então a chamada passa pelo roteador)? */
    private function isKnownBase(): bool
    {
        if ($this->isCloud() || $this->isGowa()) {
            return true;
        }
        foreach (wa_route_known_bases() as $b) {
            if ($b === $this->baseUrl) {
                return true;
            }
        }
        return false;
    }

    private function url(string $path): string
    {
        return $this->baseUrl . '/' . ltrim($path, '/');
    }

    public function getBaseUrl(): string { return $this->baseUrl; }
    public function getApiKey(): string { return $this->apiKey; }
    public function getInstance(): string { return $this->instance; }

    /**
     * "Encaminhada" (options['forwarded']): só o GOWA marca a mensagem com a etiqueta.
     * Nos outros provedores o campo não vai (podem recusar campo desconhecido) e a
     * mensagem sai como uma mensagem nova comum.
     */
    private function applyForwarded(array &$body, array &$options): void
    {
        $fw = !empty($options['forwarded']);
        unset($options['forwarded']);
        if ($fw && function_exists('wa_instance_provider') && wa_instance_provider($this->instance) === 'gowa') {
            $body['forwarded'] = true;
        }
    }

    /** O número envia com a etiqueta "Encaminhada"? (hoje: só pelo GOWA) */
    public function supportsForwardedLabel(): bool
    {
        return function_exists('wa_instance_provider') && wa_instance_provider($this->instance) === 'gowa';
    }

    private function inst(?string $instanceName = null): string
    {
        $i = (string)($instanceName ?? $this->instance);
        if ($i === '') {
            throw new RuntimeException('Instance não informada.');
        }
        return rawurlencode($i);
    }

    /** @return array{status:int, headers_raw:string, body_raw:string, json:mixed} */
    public function request(string $method, string $path, array $query = [], $body = null, int $timeoutSeconds = 30): array
    {
        $url = $this->url($path);
        if (count($query) > 0) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        $t0 = microtime(true);

        // Roteador: grupo → integração dos grupos; o resto → integração do número.
        // Só endereço que não é de nenhuma integração conhecida vai direto (cURL abaixo).
        $provider = $this->forcedProvider;
        $routedPath = $path;
        if ($provider === '' && $this->isKnownBase()) {
            $r = wa_route_call($method, $path, $query, $body);
            $provider = $r['provider'];
            $routedPath = $r['path'];
        }
        if ($provider !== '') {
            try {
                if (!$this->forcedProvider && $provider !== 'cloud' && $provider !== 'gowa' && rtrim(wa_api_base_url_for($provider), '/') === '') {
                    throw new RuntimeException(wa_provider_label($provider) . ' não configurado: confira Configurações → WhatsApp Conexão.');
                }
                $res = wa_route_dispatch($provider, $method, $routedPath, $query, $body, $timeoutSeconds);
            } catch (Throwable $e) {
                integration_log('whatsapp', $method . ' ' . $routedPath, 'error', null, ['query' => $query, 'body' => $body], null, mb_strimwidth($e->getMessage(), 0, 250, ''), 1);
                $this->logEvent($method, $routedPath, $body, null, $t0, $e);
                throw $e;
            }
            $okC = $res['status'] >= 200 && $res['status'] < 300;
            $this->logEvent($method, $routedPath, $body, $res, $t0, null);
            integration_log('whatsapp', $method . ' ' . $routedPath, $okC ? 'success' : 'error', (int)$res['status'],
                ['query' => $query, 'body' => $body], $res['json'] ?? $res['body_raw'], $okC ? null : 'HTTP ' . (string)$res['status'], 1);
            return $res;
        }

        try {
            $res = http_json_request($method, $url, ['apikey' => $this->apiKey], $body, $timeoutSeconds);
            // 503 = serviço acabando de ligar (painel da hospedagem sobe o app no
            // primeiro acesso): espera um pouco e tenta de novo uma vez.
            if ((int)$res['status'] === 503 && $timeoutSeconds >= 8) {
                sleep(4);
                $res = http_json_request($method, $url, ['apikey' => $this->apiKey], $body, $timeoutSeconds);
            }
        } catch (Throwable $e) {
            integration_log('whatsapp', $method . ' ' . $path, 'error', null, ['query' => $query, 'body' => $body], null, mb_strimwidth($e->getMessage(), 0, 250, ''), 1);
            $this->logEvent($method, $path, $body, null, $t0, $e);
            throw $e;
        }

        $ok = $res['status'] >= 200 && $res['status'] < 300;
        $this->logEvent($method, $path, $body, $res, $t0, null);
        integration_log(
            'whatsapp',
            $method . ' ' . $path,
            $ok ? 'success' : 'error',
            (int)$res['status'],
            ['query' => $query, 'body' => $body],
            $res['json'] ?? $res['body_raw'],
            $ok ? null : 'HTTP ' . (string)$res['status'],
            1
        );

        return $res;
    }

    /**
     * Log detalhado (/admin_whatsapp_eventos.php): erro em qualquer chamada ao
     * serviço (inclusive serviço fora do ar, que o serviço não tem como registrar)
     * e cada pedido de envio, com a parte do sistema que pediu.
     */
    private function logEvent(string $method, string $path, $body, ?array $res, float $t0, ?Throwable $e): void
    {
        if (!function_exists('wa_event_log')) {
            return;
        }
        try {
            $ms = (int)round((microtime(true) - $t0) * 1000);
            $status = $res ? (int)$res['status'] : 0;
            $route = $method . ' ' . preg_replace('#/[^/]+$#', '', parse_url($path, PHP_URL_PATH) ?: $path);
            $isSend = (bool)preg_match('#^/?(message/send|chat/(deleteMessageForEveryone|updateMessage)|group/sendInvite)#', ltrim($path, '/'));
            $b = is_array($body) ? $body : [];
            $number = (string)($b['number'] ?? ($b['groupJid'] ?? ($b['key']['remoteJid'] ?? ($b['remoteJid'] ?? ''))));
            $j = $res && is_array($res['json'] ?? null) ? $res['json'] : [];
            $msgId = (string)($j['key']['id'] ?? '');
            $base = [
                'instance' => $this->instance,
                'jid' => $number !== '' ? $number : null,
                'message_id' => $msgId !== '' ? $msgId : null,
                'http' => $status ?: null,
                'ms' => $ms,
                'status' => mb_substr($route, 0, 40),
            ];
            $caller = wa_event_log_caller();
            if ($e !== null || $status === 0) {
                wa_event_log('error', 'api', 'servico_inacessivel', $base + [
                    'summary' => 'O sistema NÃO conseguiu falar com o serviço WhatsApp (' . $route . '): ' . mb_substr($e ? $e->getMessage() : 'sem resposta', 0, 250),
                    'error' => $e,
                    'details' => ['url' => $this->baseUrl, 'rota' => $method . ' ' . $path, 'quemChamou' => $caller, 'tempoMs' => $ms],
                ]);
                return;
            }
            if ($status >= 400) {
                $msg = $j['response']['message'] ?? ($j['message'] ?? ($j['error'] ?? ''));
                if (is_array($msg)) {
                    $msg = json_encode($msg, JSON_UNESCAPED_UNICODE);
                }
                $msg = (string)$msg;
                // Consulta de rotina (situação/webhook) a um número que não existe no serviço: só detalhe
                $routine404 = $status === 404 && $method === 'GET' && preg_match('#^/?(instance/connectionState|webhook/find|settings/find|instance/fetchInstances)#', ltrim($path, '/'));
                $level = $routine404 ? 'debug' : ($status >= 500 ? 'error' : ($isSend ? 'error' : 'warn'));
                wa_event_log($level, $isSend ? 'enviada' : 'api', $isSend ? 'envio_recusado' : 'api_erro', $base + [
                    'summary' => ($isSend ? 'Envio NÃO feito' : 'Chamada ao serviço falhou') . ' (' . $route . ' → HTTP ' . $status . ')' . ($msg !== '' ? ': ' . mb_substr($msg, 0, 250) : ''),
                    'error' => $msg !== '' ? $msg : 'HTTP ' . $status,
                    'details' => ['rota' => $method . ' ' . $path, 'quemChamou' => $caller, 'resposta' => mb_substr((string)($res['body_raw'] ?? ''), 0, 1500),
                        'texto' => isset($b['text']) ? mb_substr((string)$b['text'], 0, 200) : null],
                ]);
                return;
            }
            if ($isSend) {
                wa_event_log('debug', 'enviada', 'pedido_envio', $base + [
                    'summary' => 'Sistema pediu o envio (' . $route . ') · ' . $caller . (isset($b['text']) ? ' · "' . mb_substr((string)$b['text'], 0, 80) . '"' : ''),
                    'details' => ['quemChamou' => $caller, 'script' => (string)($_SERVER['SCRIPT_NAME'] ?? ''), 'tempoMs' => $ms],
                ]);
            }
        } catch (Throwable $t) {
            // o log nunca atrapalha o envio
        }
    }

    /** Informações do serviço (versão do Baileys / WhatsApp Web). */
    public function getInformation(): array
    {
        return $this->request('GET', '/', [], null, 8);
    }

    // --------------------
    // Instâncias (QR Code / status)
    // --------------------

    public function fetchInstances(?string $instanceName = null): array
    {
        $query = [];
        if ($instanceName !== null && $instanceName !== '') {
            $query['instanceName'] = $instanceName;
        }
        return $this->request('GET', '/instance/fetchInstances', $query, null, 12);
    }

    public function createInstanceBasic(array $payload): array
    {
        return $this->request('POST', '/instance/create', [], $payload, 40);
    }

    /**
     * QR Code (e código de pareamento se vier o número). Instância que existe no
     * sistema mas ainda não no serviço (ex.: vinda da Evolution) é criada na hora.
     */
    public function connectInstance(?string $instanceName = null, ?string $number = null): array
    {
        $query = [];
        if ($number !== null && $number !== '') {
            $query['number'] = $number;
        }
        $path = '/instance/connect/' . $this->inst($instanceName);
        $res = $this->request('GET', $path, $query, null, 40);
        if ((int)($res['status'] ?? 0) === 404 && $this->ensureInstance($instanceName)) {
            $res = $this->request('GET', $path, $query, null, 40);
        }
        return $res;
    }

    /**
     * Garante que a instância existe no serviço WhatsApp (cria se faltar) e
     * grava o webhook do sistema nela. true = existe/foi criada.
     */
    public function ensureInstance(?string $instanceName = null): bool
    {
        $name = (string)($instanceName ?? $this->instance);
        if ($name === '') {
            return false;
        }
        try {
            $found = $this->fetchInstances($name);
            $j = $found['json'] ?? null;
            if ((int)($found['status'] ?? 0) >= 200 && (int)($found['status'] ?? 0) < 300 && is_array($j) && count($j) > 0) {
                return true;
            }
            $created = $this->createInstanceBasic(['instanceName' => $name, 'qrcode' => false, 'integration' => 'WHATSAPP-BAILEYS']);
            $st = (int)($created['status'] ?? 0);
            $ok = ($st >= 200 && $st < 300) || $st === 403; // 403 = já existe
            if ($ok && function_exists('whatsapp_webhook_configure')) {
                whatsapp_webhook_configure($name);
            }
            if (!$ok) {
                error_log('[WHATSAPP_API] não foi possível criar a instância ' . $name . ' no serviço: HTTP ' . $st . ' ' . mb_substr((string)($created['body_raw'] ?? ''), 0, 200));
            }
            return $ok;
        } catch (Throwable $e) {
            error_log('[WHATSAPP_API] ensureInstance ' . $name . ': ' . $e->getMessage());
            return false;
        }
    }

    public function connectionState(?string $instanceName = null, int $timeoutSeconds = 10): array
    {
        return $this->request('GET', '/instance/connectionState/' . $this->inst($instanceName), [], null, $timeoutSeconds);
    }

    public function getConnectionStatus(?string $instanceName = null): array
    {
        return $this->connectionState($instanceName);
    }

    public function generateQrCode(?string $instanceName = null): array
    {
        return $this->connectInstance($instanceName);
    }

    /** Reinicia a conexão com a sessão salva (não pede QR Code de novo). */
    public function restartInstance(?string $instanceName = null): array
    {
        return $this->request('POST', '/instance/restart/' . $this->inst($instanceName), [], null, 30);
    }

    public function logoutInstance(?string $instanceName = null): array
    {
        if (function_exists('wa_event_log')) {
            $caller = wa_event_log_caller();
            wa_event_log('warn', 'conexao', 'logout_pedido_pelo_sistema', [
                'instance' => (string)($instanceName ?? $this->instance),
                'summary' => 'O sistema pediu para DESCONECTAR este número (' . $caller . ')',
                'details' => ['quemChamou' => $caller, 'usuario' => function_exists('auth_user_id') ? auth_user_id() : null,
                    'tela' => (string)($_SERVER['SCRIPT_NAME'] ?? '')],
            ]);
        }
        return $this->request('DELETE', '/instance/logout/' . $this->inst($instanceName), [], null, 20);
    }

    public function deleteInstance(?string $instanceName = null): array
    {
        return $this->request('DELETE', '/instance/delete/' . $this->inst($instanceName), [], null, 20);
    }

    // --------------------
    // Webhook e opções da instância
    // --------------------

    public function setWebhook(array $payload, ?string $instanceName = null): array
    {
        return $this->request('POST', '/webhook/set/' . $this->inst($instanceName), [], $payload, 15);
    }

    public function findWebhook(?string $instanceName = null): array
    {
        return $this->request('GET', '/webhook/find/' . $this->inst($instanceName), [], null, 8);
    }

    public function setSettings(array $settings, ?string $instanceName = null): array
    {
        return $this->request('POST', '/settings/set/' . $this->inst($instanceName), [], $settings, 15);
    }

    public function findSettings(?string $instanceName = null): array
    {
        return $this->request('GET', '/settings/find/' . $this->inst($instanceName), [], null, 8);
    }

    // --------------------
    // Conversas
    // --------------------

    public function findChats(): array
    {
        return $this->request('POST', '/chat/findChats/' . $this->inst(), [], new stdClass());
    }

    public function findMessages(string $remoteJid): array
    {
        return $this->request('POST', '/chat/findMessages/' . $this->inst(), [], [
            'where' => ['key' => ['remoteJid' => $remoteJid]],
        ]);
    }

    /** Últimas mensagens de uma conversa (mais nova primeiro). */
    public function findRecentMessages(string $remoteJid, int $count = 30, int $timeoutSeconds = 8): array
    {
        return $this->request('POST', '/chat/findMessages/' . $this->inst(), [], [
            'where' => ['key' => ['remoteJid' => $remoteJid]],
            'page' => 1,
            'offset' => max(1, $count),
        ], $timeoutSeconds);
    }

    /** Baixa a mídia de uma mensagem (base64). */
    public function getBase64FromMediaMessage(array $key, array $message = [], int $timeoutSeconds = 20): array
    {
        return $this->request('POST', '/chat/getBase64FromMediaMessage/' . $this->inst(), [], [
            'message' => ['key' => $key, 'message' => $message ?: new stdClass()],
            'convertToMp4' => false,
        ], $timeoutSeconds);
    }

    public function fetchProfile(string $number, int $timeoutSeconds = 10): array
    {
        return $this->request('POST', '/chat/fetchProfile/' . $this->inst(), [], ['number' => $number], $timeoutSeconds);
    }

    public function fetchProfilePictureUrl(string $number, int $timeoutSeconds = 10): array
    {
        return $this->request('POST', '/chat/fetchProfilePictureUrl/' . $this->inst(), [], ['number' => $number], $timeoutSeconds);
    }

    public function archiveChat(array $lastMessageKey, bool $archive = true): array
    {
        return $this->request('POST', '/chat/archiveChat/' . $this->inst(), [], [
            'lastMessage' => ['key' => $lastMessageKey],
            'archive' => $archive,
        ]);
    }

    public function checkIsWhatsapp(array $numbers): array
    {
        return $this->request('POST', '/chat/whatsappNumbers/' . $this->inst(), [], ['numbers' => $numbers]);
    }

    public function markMessageAsRead(array $readMessages): array
    {
        return $this->request('POST', '/chat/markMessageAsRead/' . $this->inst(), [], ['readMessages' => $readMessages]);
    }

    public function deleteMessageForEveryone(array $key): array
    {
        return $this->request('DELETE', '/chat/deleteMessageForEveryone/' . $this->inst(), [], $key);
    }

    /** Apaga só do nosso WhatsApp ("apagar para mim"). Só o GOWA tem esta rota. */
    public function deleteMessageForMe(array $key): array
    {
        return $this->request('DELETE', '/chat/deleteMessageForMe/' . $this->inst(), [], $key);
    }

    public function updateMessage(int $number, string $text, array $key): array
    {
        return $this->request('POST', '/chat/updateMessage/' . $this->inst(), [], [
            'number' => $number,
            'text' => $text,
            'key' => $key,
        ]);
    }

    public function findContacts(?string $id = null): array
    {
        $where = [];
        if ($id !== null && $id !== '') {
            $where['id'] = $id;
        }
        return $this->request('POST', '/chat/findContacts/' . $this->inst(), [], ['where' => (object)$where]);
    }

    public function findStatusMessage(array $where, ?int $limit = null): array
    {
        $body = ['where' => $where];
        if ($limit !== null) {
            $body['limit'] = $limit;
        }
        return $this->request('POST', '/chat/findStatusMessage/' . $this->inst(), [], $body);
    }

    // --------------------
    // Mensagens (conversas privadas + grupos)
    // --------------------

    /** Corpo do sendText (campo "text"; "textMessage.text" também é aceito pelo serviço). */
    private function textBody(string $number, string $text): array
    {
        return ['number' => $number, 'text' => $text];
    }

    public function sendText(string $number, string $text, array $options = []): array
    {
        $body = $this->textBody($number, $text);
        // delay/quoted/menções vão na raiz do corpo; "options" fica para chamadas antigas
        foreach (['linkPreview', 'delay', 'quoted', 'mentionsEveryOne', 'mentioned'] as $k) {
            if (array_key_exists($k, $options)) {
                $body[$k] = $options[$k];
                unset($options[$k]);
            }
        }
        $this->applyForwarded($body, $options);
        if (!empty($options)) {
            $body['options'] = (object)$options;
        }
        return $this->request('POST', '/message/sendText/' . $this->inst(), [], $body);
    }

    /**
     * Texto para grupo (JID completo @g.us). Timeout maior: no primeiro envio
     * depois de conectar, o WhatsApp abre a criptografia com cada aparelho de
     * cada participante, o que leva bem mais de 30 s em grupo grande.
     */
    public function sendTextToGroup(string $groupJid, string $text, int $timeoutSeconds = 150): array
    {
        return $this->request('POST', '/message/sendText/' . $this->inst(), [], $this->textBody($groupJid, $text), $timeoutSeconds);
    }

    public function sendMedia(string $number, string $mediaType, string $fileName, string $media, ?string $caption = null, array $options = [], ?string $mimeType = null): array
    {
        $body = [
            'number' => $number,
            'mediatype' => $mediaType,
            'fileName' => $fileName,
            'media' => wa_media_for_api($media),
        ];
        if ($mimeType !== null && $mimeType !== '') {
            $body['mimetype'] = $mimeType;
        }
        if ($caption !== null && $caption !== '') {
            $body['caption'] = $caption;
        }
        foreach (['delay', 'quoted', 'mentionsEveryOne', 'mentioned'] as $k) {
            if (array_key_exists($k, $options)) {
                $body[$k] = $options[$k];
            }
        }
        $this->applyForwarded($body, $options);
        try {
            return $this->request('POST', '/message/sendMedia/' . $this->inst(), [], $body, 120);
        } finally {
            wa_media_outbox_release($body['media']);
        }
    }

    public function sendContact(string $number, array $contactMessage, array $options = []): array
    {
        return $this->request('POST', '/message/sendContact/' . $this->inst(), [], [
            'number' => $number,
            'contact' => $contactMessage,
            'options' => (object)$options,
        ]);
    }

    /** Nota de voz (o serviço converte para ogg/opus). */
    public function sendWhatsAppAudio(string $number, string $audio, array $options = []): array
    {
        $body = ['number' => $number, 'audio' => wa_media_for_api($audio)];
        if (isset($options['delay'])) {
            $body['delay'] = $options['delay'];
        }
        $this->applyForwarded($body, $options);
        try {
            return $this->request('POST', '/message/sendWhatsAppAudio/' . $this->inst(), [], $body, 120);
        } finally {
            wa_media_outbox_release($body['audio']);
        }
    }

    /** Modelos (templates) não existem no WhatsApp comum: o serviço responde 400. */
    public function sendTemplate(string $number, array $templateMessage): array
    {
        return $this->request('POST', '/message/sendTemplate/' . $this->inst(), [], [
            'number' => $number,
            'templateMessage' => $templateMessage,
        ]);
    }

    public function sendStatus(array $statusMessage): array
    {
        return $this->request('POST', '/message/sendStatus/' . $this->inst(), [], ['statusMessage' => $statusMessage], 60);
    }

    public function sendLocation(string $number, array $locationMessage, array $options = []): array
    {
        return $this->request('POST', '/message/sendLocation/' . $this->inst(), [], [
            'number' => $number,
            'locationMessage' => $locationMessage,
            'options' => (object)$options,
        ]);
    }

    public function sendReaction(array $reactionMessage): array
    {
        return $this->request('POST', '/message/sendReaction/' . $this->inst(), [], ['reactionMessage' => $reactionMessage]);
    }

    public function sendSticker(string $number, string $image, array $options = []): array
    {
        $sticker = wa_media_for_api($image);
        $body = ['number' => $number, 'sticker' => $sticker];
        $this->applyForwarded($body, $options);
        $body['options'] = (object)$options;
        try {
            return $this->request('POST', '/message/sendSticker/' . $this->inst(), [], $body);
        } finally {
            wa_media_outbox_release($sticker);
        }
    }

    public function sendPoll(string $number, array $pollMessage, array $options = []): array
    {
        return $this->request('POST', '/message/sendPoll/' . $this->inst(), [], [
            'number' => $number,
            'pollMessage' => $pollMessage,
            'options' => (object)$options,
        ]);
    }

    /** Listas não existem no WhatsApp comum: o serviço responde 400. */
    public function sendList(string $number, array $listMessage, array $options = []): array
    {
        return $this->request('POST', '/message/sendList/' . $this->inst(), [], [
            'number' => $number,
            'options' => (object)$options,
            'listMessage' => $listMessage,
        ]);
    }

    // --------------------
    // Grupos
    // --------------------

    public function fetchAllGroups(bool $getMembers = false, int $timeoutSeconds = 25): array
    {
        return $this->request('GET', '/group/fetchAllGroups/' . $this->inst(), ['getParticipants' => $getMembers ? 'true' : 'false'], null, $timeoutSeconds);
    }

    public function findGroupByJid(string $groupJid, int $timeoutSeconds = 15): array
    {
        return $this->request('GET', '/group/findGroupInfos/' . $this->inst(), ['groupJid' => $groupJid], null, $timeoutSeconds);
    }

    public function findGroupMembers(string $groupJid, int $timeoutSeconds = 20): array
    {
        return $this->request('GET', '/group/participants/' . $this->inst(), ['groupJid' => $groupJid], null, $timeoutSeconds);
    }

    public function createGroup(string $subject, array $participants, ?string $description = null): array
    {
        $body = ['subject' => $subject, 'participants' => $participants];
        if ($description !== null && $description !== '') {
            $body['description'] = $description;
        }
        return $this->request('POST', '/group/create/' . $this->inst(), [], $body, 60);
    }

    /** $action: add | remove | promote | demote */
    public function updateGroupMembers(string $groupJid, string $action, array $participants): array
    {
        return $this->request('POST', '/group/updateParticipant/' . $this->inst(), [], [
            'groupJid' => $groupJid,
            'action' => $action,
            'participants' => $participants,
        ], 60);
    }

    /** $action: announcement | not_announcement | locked | unlocked */
    public function updateGroupSetting(string $groupJid, string $action): array
    {
        return $this->request('POST', '/group/updateSetting/' . $this->inst(), [], ['groupJid' => $groupJid, 'action' => $action], 15);
    }

    public function updateGroupSubject(string $groupJid, string $subject): array
    {
        return $this->request('POST', '/group/updateGroupSubject/' . $this->inst(), ['groupJid' => $groupJid], ['subject' => $subject]);
    }

    public function updateGroupDescription(string $groupJid, string $description): array
    {
        return $this->request('POST', '/group/updateGroupDescription/' . $this->inst(), ['groupJid' => $groupJid], ['description' => $description]);
    }

    public function updateGroupPicture(string $groupJid, string $imageUrl): array
    {
        return $this->request('POST', '/group/updateGroupPicture/' . $this->inst(), ['groupJid' => $groupJid], ['image' => $imageUrl]);
    }

    public function fetchInviteCode(string $groupJid): array
    {
        return $this->request('GET', '/group/inviteCode/' . $this->inst(), ['groupJid' => $groupJid]);
    }

    public function acceptInviteCode(string $inviteCode): array
    {
        return $this->request('GET', '/group/acceptInviteCode/' . $this->inst(), ['inviteCode' => $inviteCode]);
    }

    public function revokeInviteCode(string $groupJid): array
    {
        return $this->request('POST', '/group/revokeInviteCode/' . $this->inst(), ['groupJid' => $groupJid]);
    }

    public function sendGroupInvite(string $groupJid, array $numbers, string $description): array
    {
        return $this->request('POST', '/group/sendInvite/' . $this->inst(), [], [
            'groupJid' => $groupJid,
            'numbers' => $numbers,
            'description' => $description,
        ]);
    }

    public function findGroupByInviteCode(string $inviteCode): array
    {
        return $this->request('GET', '/group/inviteInfo/' . $this->inst(), ['inviteCode' => $inviteCode]);
    }

    public function leaveGroup(string $groupJid): array
    {
        return $this->request('DELETE', '/group/leaveGroup/' . $this->inst(), ['groupJid' => $groupJid]);
    }

    public function toggleEphemeral(string $groupJid, int $expirationSeconds): array
    {
        return $this->request('POST', '/group/toggleEphemeral/' . $this->inst(), ['groupJid' => $groupJid], ['expiration' => $expirationSeconds]);
    }

    // --------------------
    // Atalhos de mídia
    // --------------------

    public function sendAudio(string $number, string $audioUrl, array $options = []): array
    {
        return $this->sendWhatsAppAudio($number, $audioUrl, $options);
    }

    public function sendImage(string $number, string $imageUrl, ?string $caption = null, array $options = []): array
    {
        $fileName = basename((string)parse_url($imageUrl, PHP_URL_PATH));
        return $this->sendMedia($number, 'image', $fileName, $imageUrl, $caption, $options);
    }

    public function sendVideo(string $number, string $videoUrl, ?string $caption = null, array $options = []): array
    {
        $fileName = basename((string)parse_url($videoUrl, PHP_URL_PATH));
        return $this->sendMedia($number, 'video', $fileName, $videoUrl, $caption, $options);
    }

    public function sendDocument(string $number, string $documentUrl, ?string $fileName = null, array $options = []): array
    {
        if ($fileName === null || $fileName === '') {
            $fileName = basename((string)parse_url($documentUrl, PHP_URL_PATH));
        }
        return $this->sendMedia($number, 'document', $fileName, $documentUrl, null, $options);
    }
}
