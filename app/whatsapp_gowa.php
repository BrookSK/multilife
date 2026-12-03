<?php

declare(strict_types=1);

/**
 * Integração GOWA v9 (go-whatsapp-web-multidevice, Go/Whatsmeow).
 *
 * O GOWA é UMA API REST (Basic Auth) com vários "devices": cada número do
 * WhatsApp é um device, e toda chamada de mensagem/grupo leva o cabeçalho
 * X-Device-Id. No sistema cada número continua sendo uma instância
 * (whatsapp_instances): o device do GOWA tem o MESMO nome da instância, a menos
 * que outro id tenha sido vinculado na tela do GOWA (coluna gowa_device_id).
 *
 * Este arquivo: configuração, tabelas, cliente HTTP e operações de device
 * (criar, QR Code, código de pareamento, situação, webhook). As rotas que o
 * resto do sistema chama (formato Evolution) são traduzidas em
 * app/whatsapp_gowa_gateway.php; o webhook do GOWA chega em gowa_webhook.php
 * (tradução em app/whatsapp_gowa_inbound.php).
 *
 * Credenciais: Configurações → WhatsApp → GOWA (senha e segredo gravados
 * criptografados) ou variáveis de ambiente do servidor (GOWA_URL, GOWA_USER,
 * GOWA_PASSWORD, GOWA_WEBHOOK_SECRET), que têm prioridade. Nunca no código.
 */

/** Eventos do GOWA que o sistema usa (webhook de cada device). */
const WA_GOWA_WEBHOOK_EVENTS = [
    'message', 'message.reaction', 'message.ack', 'message.revoked', 'message.edited',
    'group.participants', 'group.info', 'group.joined',
    'device.logged_out', 'device.temporary_ban', 'device.reachout_timelock',
];
/** Pedidos ao GOWA sobre o MESMO grupo: no máximo 1 a cada 30 s (igual ao serviço Baileys). */
const WA_GOWA_GROUP_CACHE_SECONDS = 30;
/** Lista de todos os grupos: no máximo 1 a cada 2 min. */
const WA_GOWA_GROUP_LIST_CACHE_SECONDS = 120;
/** "rate-overlimit" do WhatsApp: ações de grupo daquele número param por 10 min. */
const WA_GOWA_GROUP_PAUSE_SECONDS = 600;

// ---------------------------------------------------------------------------
// Configuração
// ---------------------------------------------------------------------------

function wa_gowa_setting(string $name, string $default = ''): string
{
    try {
        $v = admin_setting_get('gowa.' . $name, null);
    } catch (Throwable $e) {
        $v = null;
    }
    return $v === null || trim((string)$v) === '' ? $default : trim((string)$v);
}

/** Configuração secreta (gravada criptografada). */
function wa_gowa_secret_setting(string $name): string
{
    $raw = wa_gowa_setting($name, '');
    return $raw === '' ? '' : trim(secure_decrypt($raw));
}

function wa_gowa_setting_save(string $name, string $value, bool $secret = false): void
{
    $value = trim($value);
    if ($secret && $value !== '') {
        $value = (string)secure_encrypt($value);
    }
    db()->prepare('INSERT INTO admin_settings (setting_key, setting_value, updated_by_user_id) VALUES (?, ?, ?)
                   ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by_user_id = VALUES(updated_by_user_id)')
        ->execute(['gowa.' . $name, $value, function_exists('auth_user_id') ? auth_user_id() : null]);
}

/** Variável de ambiente do servidor ('' se não existir). */
function wa_gowa_env(string $name): string
{
    $v = getenv($name);
    if ($v === false || trim((string)$v) === '') {
        $v = $_SERVER[$name] ?? ($_ENV[$name] ?? '');
    }
    return trim((string)$v);
}

/** Endereço do GOWA (sem barra no final), ex.: http://177.104.185.7:8084 */
function wa_gowa_base_url(): string
{
    $v = wa_gowa_env('GOWA_URL');
    if ($v === '') {
        $v = wa_gowa_setting('base_url', '');
    }
    return rtrim($v, '/');
}

function wa_gowa_username(): string
{
    $v = wa_gowa_env('GOWA_USER');
    return $v !== '' ? $v : wa_gowa_setting('username', 'admin');
}

function wa_gowa_password(): string
{
    $v = wa_gowa_env('GOWA_PASSWORD');
    return $v !== '' ? $v : wa_gowa_secret_setting('password');
}

/** De onde vem cada credencial (para a tela): "ambiente" ou "configurações". */
function wa_gowa_credential_sources(): array
{
    return [
        'base_url' => wa_gowa_env('GOWA_URL') !== '' ? 'ambiente' : 'configurações',
        'username' => wa_gowa_env('GOWA_USER') !== '' ? 'ambiente' : 'configurações',
        'password' => wa_gowa_env('GOWA_PASSWORD') !== '' ? 'ambiente' : 'configurações',
        'webhook_secret' => wa_gowa_env('GOWA_WEBHOOK_SECRET') !== '' ? 'ambiente' : 'configurações',
    ];
}

/**
 * Segredo que o GOWA usa para assinar o webhook (HMAC SHA-256). Gerado na
 * primeira vez e entregue ao GOWA junto com o endereço do webhook de cada device.
 */
function wa_gowa_webhook_secret(): string
{
    $v = wa_gowa_env('GOWA_WEBHOOK_SECRET');
    if ($v !== '') {
        return $v;
    }
    $s = wa_gowa_secret_setting('webhook_secret');
    if ($s === '') {
        $s = bin2hex(random_bytes(24));
        try {
            wa_gowa_setting_save('webhook_secret', $s, true);
        } catch (Throwable $e) {
            error_log('[WA_GOWA] webhook_secret: ' . $e->getMessage());
        }
    }
    return $s;
}

/** Endereço base do webhook (sem o ?inst=). */
function wa_gowa_webhook_base_url(): string
{
    $custom = rtrim(trim(wa_gowa_setting('webhook_url', '')), '/');
    if ($custom !== '') {
        return $custom;
    }
    $base = function_exists('wa_system_public_url') ? wa_system_public_url() : '';
    return $base !== '' ? $base . '/gowa_webhook.php' : '';
}

/** Endereço do webhook de UM número (o ?inst= diz de qual instância é o evento). */
function wa_gowa_webhook_url(string $instanceName): string
{
    $base = wa_gowa_webhook_base_url();
    if ($base === '') {
        return '';
    }
    return $base . (str_contains($base, '?') ? '&' : '?') . 'inst=' . rawurlencode($instanceName);
}

/** Endereço, usuário e senha preenchidos? */
function wa_gowa_configured(): bool
{
    return wa_gowa_base_url() !== '' && wa_gowa_password() !== '';
}

// ---------------------------------------------------------------------------
// Tabelas (criadas sozinhas; nenhuma migração manual)
// ---------------------------------------------------------------------------

function wa_gowa_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $cols = [];
        foreach (db()->query('SHOW COLUMNS FROM whatsapp_instances')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[(string)$c['Field']] = true;
        }
        $add = [
            'gowa_device_id' => 'VARCHAR(120) NULL',
            'gowa_jid' => 'VARCHAR(120) NULL',
            'gowa_state' => 'VARCHAR(30) NULL',
            'gowa_checked_at' => 'DATETIME NULL',
            'gowa_group_pause_until' => 'DATETIME NULL',
        ];
        foreach ($add as $name => $def) {
            if (!isset($cols[$name])) {
                db()->exec("ALTER TABLE whatsapp_instances ADD COLUMN `$name` $def");
            }
        }
    } catch (Throwable $e) {
        error_log('[WA_GOWA] colunas de whatsapp_instances: ' . $e->getMessage());
    }
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS wa_gowa_group_cache (
            instance_name VARCHAR(100) NOT NULL,
            group_jid VARCHAR(120) NOT NULL,
            data MEDIUMTEXT NOT NULL,
            fetched_at DATETIME NOT NULL,
            PRIMARY KEY (instance_name, group_jid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        db()->exec("CREATE TABLE IF NOT EXISTS wa_gowa_jid_cache (
            number VARCHAR(30) NOT NULL,
            jid VARCHAR(120) NULL,
            exists_flag TINYINT(1) NOT NULL DEFAULT 1,
            checked_at DATETIME NOT NULL,
            PRIMARY KEY (number)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('[WA_GOWA] tabelas: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------------------
// Cliente HTTP
// ---------------------------------------------------------------------------

/**
 * Chamada ao GOWA.
 *
 * @param mixed $body  array (vira JSON) ou null
 * @param array $opts  multipart (campos; arquivo = ['bin','mime','name']; lista = array de strings),
 *                     raw (true = não decodifica JSON; para baixar arquivo), max_bytes
 * @return array{status:int, headers_raw:string, body_raw:string, json:mixed, error:string}
 */
function wa_gowa_http(string $method, string $path, array $query = [], $body = null, ?string $deviceId = null, int $timeoutSeconds = 30, array $opts = []): array
{
    $method = strtoupper($method);
    // Trava beta x produção: nenhuma chamada para um aparelho do outro sistema
    $pathDevice = preg_match('~^/?devices/([^/?]+)~', $path, $pm) ? rawurldecode($pm[1]) : '';
    foreach ([(string)$deviceId, $pathDevice] as $chk) {
        if ($chk !== '' && !wa_gowa_device_is_ours($chk)) {
            return ['status' => 403, 'headers_raw' => '', 'body_raw' => '', 'json' => null,
                'error' => 'Aparelho "' . $chk . '" é do outro sistema (beta x produção): chamada bloqueada'];
        }
    }
    $base = wa_gowa_base_url();
    $url = preg_match('#^https?://#i', $path) ? $path : $base . '/' . ltrim($path, '/');
    if ($query) {
        $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
    }
    $headers = ['Authorization' => 'Basic ' . base64_encode(wa_gowa_username() . ':' . wa_gowa_password())];
    if ($deviceId !== null && $deviceId !== '') {
        $headers['X-Device-Id'] = $deviceId;
    }

    // Testes: transporte falso
    if (isset($GLOBALS['WA_GOWA_HTTP_MOCK']) && is_callable($GLOBALS['WA_GOWA_HTTP_MOCK'])) {
        $r = ($GLOBALS['WA_GOWA_HTTP_MOCK'])($method, $url, $headers, $body, $opts);
        $r += ['status' => 0, 'headers_raw' => '', 'body_raw' => '', 'json' => null, 'error' => ''];
        if ($r['json'] === null && empty($opts['raw']) && is_string($r['body_raw']) && $r['body_raw'] !== '') {
            $r['json'] = json_decode($r['body_raw'], true);
        }
        if ($r['body_raw'] === '' && is_array($r['json'])) {
            $r['body_raw'] = (string)json_encode($r['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return $r;
    }
    if ($base === '' && !preg_match('#^https?://#i', $path)) {
        return ['status' => 0, 'headers_raw' => '', 'body_raw' => '', 'json' => null,
            'error' => 'Endereço do GOWA não configurado (Configurações → WhatsApp → GOWA).'];
    }

    $ch = curl_init();
    $hdrs = [];
    foreach ($headers as $k => $v) {
        $hdrs[] = $k . ': ' . $v;
    }
    $curlOpts = [
        CURLOPT_URL => $url,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_CONNECTTIMEOUT => min(12, $timeoutSeconds),
        CURLOPT_TIMEOUT => $timeoutSeconds,
        CURLOPT_USERAGENT => 'MultiLifeCare/1.0',
    ];
    $tmpFiles = [];
    if (!empty($opts['multipart']) && is_array($opts['multipart'])) {
        // Campos repetidos (ex.: mentions) precisam ir como texto montado à mão
        $fields = [];
        foreach ($opts['multipart'] as $name => $value) {
            if (is_array($value) && isset($value['bin'])) {
                $mime = (string)($value['mime'] ?? 'application/octet-stream');
                $fname = (string)($value['name'] ?? 'arquivo');
                if (class_exists('CURLStringFile')) {
                    $fields[$name] = new CURLStringFile((string)$value['bin'], $fname, $mime);
                } else {
                    $tmp = tempnam(sys_get_temp_dir(), 'gwa');
                    file_put_contents($tmp, (string)$value['bin']);
                    $tmpFiles[] = $tmp;
                    $fields[$name] = new CURLFile($tmp, $mime, $fname);
                }
            } elseif (is_bool($value)) {
                $fields[$name] = $value ? 'true' : 'false';
            } elseif (!is_array($value)) {
                $fields[$name] = (string)$value;
            }
        }
        $curlOpts[CURLOPT_POSTFIELDS] = $fields;
    } elseif ($body !== null) {
        $curlOpts[CURLOPT_POSTFIELDS] = is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $hdrs[] = 'Content-Type: application/json';
    }
    $curlOpts[CURLOPT_HTTPHEADER] = $hdrs;
    $maxBytes = (int)($opts['max_bytes'] ?? 0);
    if ($maxBytes > 0) {
        $curlOpts[CURLOPT_NOPROGRESS] = false;
        $curlOpts[CURLOPT_PROGRESSFUNCTION] = static function ($c, $dlTotal, $dlNow) use ($maxBytes) {
            return ($dlTotal > $maxBytes || $dlNow > $maxBytes) ? 1 : 0;
        };
    }
    curl_setopt_array($ch, $curlOpts);
    $raw = curl_exec($ch);
    $err = $raw === false ? curl_error($ch) : '';
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    unset($ch);
    foreach ($tmpFiles as $t) {
        @unlink($t);
    }
    if ($raw === false) {
        return ['status' => 0, 'headers_raw' => '', 'body_raw' => '', 'json' => null, 'error' => 'O GOWA não respondeu: ' . $err];
    }
    $headerRaw = substr((string)$raw, 0, $headerSize);
    $bodyRaw = substr((string)$raw, $headerSize);
    $json = null;
    if (empty($opts['raw'])) {
        $trim = ltrim($bodyRaw);
        if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
            $json = json_decode($trim, true);
        }
    }
    return ['status' => $status, 'headers_raw' => $headerRaw, 'body_raw' => $bodyRaw, 'json' => $json, 'error' => ''];
}

function wa_gowa_ok(array $res): bool
{
    $st = (int)($res['status'] ?? 0);
    if ($st < 200 || $st >= 300) {
        return false;
    }
    // Alguns erros do GOWA vêm com HTTP 200 e "code" diferente de SUCCESS
    $code = is_array($res['json'] ?? null) ? strtoupper((string)($res['json']['code'] ?? 'SUCCESS')) : 'SUCCESS';
    return $code === '' || $code === 'SUCCESS' || $code === '200' || str_starts_with($code, 'SUCCESS');
}

/** Resultado (campo "results") de uma resposta do GOWA. */
function wa_gowa_results(array $res)
{
    return is_array($res['json'] ?? null) ? ($res['json']['results'] ?? null) : null;
}

/** Código de erro do GOWA (ex.: DEVICE_NOT_FOUND) ou ''. */
function wa_gowa_error_code(array $res): string
{
    return is_array($res['json'] ?? null) ? strtoupper(trim((string)($res['json']['code'] ?? ''))) : '';
}

/** Erro do GOWA em português, para tela e log. */
function wa_gowa_error_text(array $res): string
{
    $status = (int)($res['status'] ?? 0);
    if ($status === 0) {
        return (string)($res['error'] ?? '') !== '' ? (string)$res['error'] : 'O GOWA não respondeu (endereço, porta ou firewall).';
    }
    $j = is_array($res['json'] ?? null) ? $res['json'] : [];
    $code = strtoupper((string)($j['code'] ?? ''));
    $msg = trim((string)($j['message'] ?? ''));
    if ($msg === '') {
        $raw = trim(strip_tags((string)($res['body_raw'] ?? '')));
        $msg = mb_strimwidth((string)preg_replace('/\s+/', ' ', $raw), 0, 200, '…');
    }
    $low = mb_strtolower($msg);
    if ($status === 401) {
        return 'O GOWA recusou o usuário/senha (Basic Auth). Confira em Configurações → WhatsApp → GOWA.';
    }
    if ($code === 'DEVICE_NOT_FOUND' || str_contains($low, 'device not found')) {
        return 'Este número ainda não existe como aparelho no GOWA. Clique em "Conectar" para criar e ler o QR Code.';
    }
    if (str_contains($low, 'not login') || str_contains($low, 'not loggin') || str_contains($low, 'not logged') || str_contains($low, 'not connected')) {
        return 'O número está desconectado no GOWA: leia o QR Code (ou use o código de pareamento) de novo.';
    }
    if (str_contains($low, 'rate-overlimit') || $status === 429) {
        return 'O WhatsApp limitou as ações deste número (rate-overlimit). Espere alguns minutos antes de mexer em grupos de novo.';
    }
    if (str_contains($low, 'not on whatsapp') || str_contains($low, 'is not registered') || str_contains($low, 'not registered')) {
        return 'O número de destino não tem WhatsApp.';
    }
    if (str_contains($low, 'timed out') || str_contains($low, 'timeout')) {
        return 'O WhatsApp demorou para responder ao GOWA (tempo esgotado). Tente de novo.';
    }
    return ($msg !== '' ? $msg : 'erro') . ' (GOWA HTTP ' . $status . ($code !== '' && $code !== (string)$status ? ', ' . $code : '') . ')';
}

/** O erro do GOWA é limite do WhatsApp ("rate-overlimit")? */
function wa_gowa_is_rate_limit(array $res): bool
{
    $txt = mb_strtolower((string)($res['body_raw'] ?? '') . ' ' . (string)($res['error'] ?? ''));
    return (int)($res['status'] ?? 0) === 429 || str_contains($txt, 'rate-overlimit') || str_contains($txt, 'rate overlimit');
}

/**
 * Links que o GOWA devolve (QR Code, mídia) podem vir com o endereço interno do
 * container (http://localhost:3000/...) ou relativos ("statics/..."): troca pelo
 * endereço configurado.
 */
function wa_gowa_fix_url(string $url): string
{
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    $base = wa_gowa_base_url();
    if (!preg_match('#^https?://#i', $url)) {
        return $base . '/' . ltrim($url, '/');
    }
    $p = parse_url($url);
    $path = (string)($p['path'] ?? '');
    $pos = strpos($path, '/statics/');
    $host = strtolower((string)($p['host'] ?? ''));
    if ($pos !== false && ($host === 'localhost' || $host === '127.0.0.1' || $host === '0.0.0.0' || str_ends_with($host, '.local')
        || $host !== strtolower((string)parse_url($base, PHP_URL_HOST)))) {
        return $base . substr($path, $pos) . (isset($p['query']) ? '?' . $p['query'] : '');
    }
    return $url;
}

/** Baixa um arquivo do próprio GOWA (com a senha). */
function wa_gowa_download(string $url, int $maxBytes = 104857600): array
{
    $url = wa_gowa_fix_url($url);
    if ($url === '') {
        return ['ok' => false, 'bin' => '', 'mime' => '', 'error' => 'sem endereço do arquivo'];
    }
    $res = wa_gowa_http('GET', $url, [], null, null, 60, ['raw' => true, 'max_bytes' => $maxBytes]);
    if ((int)$res['status'] < 200 || (int)$res['status'] >= 300 || (string)$res['body_raw'] === '') {
        return ['ok' => false, 'bin' => '', 'mime' => '', 'error' => $res['status'] ? 'HTTP ' . (int)$res['status'] : (string)$res['error']];
    }
    $ct = '';
    if (preg_match('/^content-type:\s*([^\r\n;]+)/im', (string)$res['headers_raw'], $m)) {
        $ct = trim($m[1]);
    }
    $bin = (string)$res['body_raw'];
    return ['ok' => true, 'bin' => $bin, 'mime' => wa_cloud_sniff_mime($bin, $ct, (string)parse_url($url, PHP_URL_PATH)), 'error' => ''];
}

/** GET /health (sem senha) + GET /devices (confere a senha). */
function wa_gowa_health(int $timeoutSeconds = 8): array
{
    if (wa_gowa_base_url() === '') {
        return ['ok' => false, 'url' => '', 'http' => 0, 'data' => null, 'error' => 'endereço do GOWA não configurado'];
    }
    $h = wa_gowa_http('GET', '/health', [], null, null, $timeoutSeconds);
    if ((int)$h['status'] !== 200) {
        return ['ok' => false, 'url' => wa_gowa_base_url(), 'http' => (int)$h['status'], 'data' => null, 'error' => wa_gowa_error_text($h)];
    }
    if (wa_gowa_password() === '') {
        return ['ok' => false, 'url' => wa_gowa_base_url(), 'http' => 200, 'data' => ['health' => 'OK'], 'error' => 'senha do GOWA não configurada'];
    }
    $d = wa_gowa_http('GET', '/devices', [], null, null, $timeoutSeconds);
    if (!wa_gowa_ok($d)) {
        return ['ok' => false, 'url' => wa_gowa_base_url(), 'http' => (int)$d['status'], 'data' => ['health' => 'OK'], 'error' => wa_gowa_error_text($d)];
    }
    $list = wa_gowa_results($d);
    return ['ok' => true, 'url' => wa_gowa_base_url(), 'http' => 200, 'error' => '',
        'data' => ['health' => 'OK', 'devices' => is_array($list) ? count($list) : 0, 'ready' => true, 'phase' => 'pronto', 'clientName' => 'gowa']];
}

// ---------------------------------------------------------------------------
// Instâncias do sistema <-> devices do GOWA
// ---------------------------------------------------------------------------

/** Linha ativa de whatsapp_instances (ou null). */
function wa_gowa_instance_row(string $instanceName): ?array
{
    if ($instanceName === '') {
        return null;
    }
    wa_gowa_ensure_schema();
    try {
        $st = db()->prepare("SELECT * FROM whatsapp_instances WHERE instance_name = ? ORDER BY (status = 'active') DESC, id DESC LIMIT 1");
        $st->execute([$instanceName]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * BETA x PRODUÇÃO no MESMO servidor GOWA: cada sistema só usa os SEUS aparelhos.
 * O GOWA manda as mensagens de cada aparelho para um único endereço; com os dois
 * sistemas usando o mesmo aparelho, um tomava o webhook do outro a cada 10 min e as
 * mensagens caíam ora num, ora no outro. Agora:
 *  - BETA (config/config.php → env "beta"): aparelhos "beta-<instância>". Nunca lê,
 *    grava webhook, conecta ou desconecta um aparelho sem esse prefixo;
 *  - PRODUÇÃO/LOCAL: como sempre (aparelho = nome da instância) e ignora os "beta-".
 * Variável de ambiente GOWA_DEVICE_PREFIX troca o prefixo ("none" = sem prefixo).
 */
function wa_gowa_device_prefix(): string
{
    static $p = null;
    if ($p !== null) {
        return $p;
    }
    $v = wa_gowa_env('GOWA_DEVICE_PREFIX');
    if ($v !== '') {
        return $p = strtolower($v) === 'none' ? '' : (string)preg_replace('/[^A-Za-z0-9_.\-]/', '', $v);
    }
    $cfg = $GLOBALS['config'] ?? null;
    if (!is_array($cfg) || !isset($cfg['env'])) {
        $cfg = require dirname(__DIR__) . '/config/config.php';
    }
    return $p = ((string)($cfg['env'] ?? 'production')) === 'beta' ? 'beta-' : '';
}

/** O aparelho do GOWA é deste sistema? (o beta só os "beta-"; a produção todos menos esses) */
function wa_gowa_device_is_ours(string $deviceId): bool
{
    $p = wa_gowa_device_prefix();
    return $p !== '' ? str_starts_with($deviceId, $p) : !str_starts_with($deviceId, 'beta-');
}

/** Aparelho padrão da instância neste sistema (produção: o próprio nome; beta: "beta-" + nome). */
function wa_gowa_device_default_id(string $instanceName): string
{
    return wa_gowa_device_prefix() . $instanceName;
}

/**
 * Id do device no GOWA para a instância: o vinculado na tela (se for deste sistema),
 * senão o padrão. No beta, um vínculo copiado do banco da produção é ignorado.
 */
function wa_gowa_device_id(string $instanceName, ?array $row = null): string
{
    $row = $row ?? wa_gowa_instance_row($instanceName);
    $d = trim((string)($row['gowa_device_id'] ?? ''));
    return $d !== '' && wa_gowa_device_is_ours($d) ? $d : wa_gowa_device_default_id($instanceName);
}

/** Instância do sistema de um evento do GOWA (session_id = id do device; device_id = JID do número). */
function wa_gowa_instance_for_event(string $sessionId, string $deviceJid = '', string $hint = ''): string
{
    wa_gowa_ensure_schema();
    // Evento de um aparelho do OUTRO sistema (beta x produção): não é deste sistema
    if ($sessionId !== '' && !wa_gowa_device_is_ours($sessionId)) {
        return '';
    }
    try {
        if ($hint !== '') {
            $st = db()->prepare("SELECT instance_name FROM whatsapp_instances WHERE instance_name = ? AND status = 'active' LIMIT 1");
            $st->execute([$hint]);
            if ($n = $st->fetchColumn()) {
                return (string)$n;
            }
        }
        if ($sessionId !== '') {
            // Aparelho de cada instância pela mesma regra do envio (prefixo do beta incluído)
            foreach (db()->query("SELECT * FROM whatsapp_instances WHERE status = 'active' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (wa_gowa_device_id((string)$r['instance_name'], $r) === $sessionId) {
                    return (string)$r['instance_name'];
                }
            }
        }
        $digits = (string)preg_replace('/\D+/', '', (string)preg_replace('/[:@].*$/', '', $deviceJid));
        if ($digits !== '') {
            $st = db()->prepare("SELECT instance_name FROM whatsapp_instances WHERE status = 'active'
                                 AND (gowa_jid LIKE ? OR owner_number = ? OR owner_phone_formatted = ?) ORDER BY id DESC LIMIT 1");
            $st->execute([$digits . '%', $digits, $digits]);
            if ($n = $st->fetchColumn()) {
                return (string)$n;
            }
        }
    } catch (Throwable $e) {}
    return $hint !== '' ? $hint : $sessionId;
}

/** Devices do GOWA (lido uma vez por requisição). */
function wa_gowa_devices(bool $refresh = false): ?array
{
    static $cache = null;
    if ($cache !== null && !$refresh) {
        return $cache;
    }
    $res = wa_gowa_http('GET', '/devices', [], null, null, 12);
    if (!wa_gowa_ok($res)) {
        return null;
    }
    $out = [];
    foreach ((array)wa_gowa_results($res) as $d) {
        if (is_array($d) && (string)($d['id'] ?? ($d['device_id'] ?? '')) !== '') {
            $d['id'] = (string)($d['id'] ?? $d['device_id']);
            // Só os aparelhos deste sistema (o beta não vê nem mexe nos da produção)
            if (wa_gowa_device_is_ours($d['id'])) {
                $out[$d['id']] = $d;
            }
        }
    }
    return $cache = $out;
}

/** Corpo do webhook do device (endereço, segredo, eventos). */
function wa_gowa_webhook_body(string $instanceName): array
{
    return [
        'webhook_url' => wa_gowa_webhook_url($instanceName),
        'webhook_secret' => wa_gowa_webhook_secret(),
        'webhook_events' => implode(',', WA_GOWA_WEBHOOK_EVENTS),
        'webhook_insecure_skip_verify' => wa_gowa_setting('webhook_insecure', '0') === '1',
    ];
}

/**
 * Garante o device no GOWA (cria com o nome da instância) e o webhook dele.
 * @return array{ok:bool, created:bool, device_id:string, error:string}
 */
function wa_gowa_device_ensure(string $instanceName): array
{
    $deviceId = wa_gowa_device_id($instanceName);
    $devices = wa_gowa_devices();
    if ($devices !== null && isset($devices[$deviceId])) {
        $wh = wa_gowa_webhook_ensure($instanceName);
        return ['ok' => true, 'created' => false, 'device_id' => $deviceId, 'error' => $wh['ok'] ? '' : $wh['error']];
    }
    $res = wa_gowa_http('POST', '/devices', [], ['device_id' => $deviceId, 'name' => $instanceName] + wa_gowa_webhook_body($instanceName), null, 20);
    if (!wa_gowa_ok($res)) {
        // Já existe (lista falhou ou corrida): confere pelo próprio device
        $info = wa_gowa_http('GET', '/devices/' . rawurlencode($deviceId), [], null, null, 10);
        if (wa_gowa_ok($info)) {
            $wh = wa_gowa_webhook_ensure($instanceName);
            return ['ok' => true, 'created' => false, 'device_id' => $deviceId, 'error' => $wh['ok'] ? '' : $wh['error']];
        }
        wa_event_log('error', 'conexao', 'gowa_device_nao_criado', ['instance' => $instanceName, 'http' => (int)$res['status'],
            'summary' => 'Não foi possível criar o aparelho "' . $deviceId . '" no GOWA: ' . wa_gowa_error_text($res)]);
        return ['ok' => false, 'created' => false, 'device_id' => $deviceId, 'error' => wa_gowa_error_text($res)];
    }
    $newId = (string)(wa_gowa_results($res)['id'] ?? $deviceId);
    if ($newId !== '' && $newId !== $instanceName) {
        wa_gowa_link_device($instanceName, $newId);
    }
    wa_gowa_devices(true);
    // Alguns builds ignoram o webhook no POST: grava de novo
    wa_gowa_webhook_ensure($instanceName, true);
    wa_event_log('info', 'conexao', 'gowa_device_criado', ['instance' => $instanceName,
        'summary' => 'Aparelho "' . $newId . '" criado no GOWA com o webhook do sistema']);
    return ['ok' => true, 'created' => true, 'device_id' => $newId, 'error' => ''];
}

/** Vincula a instância do sistema a um device já existente no GOWA. */
function wa_gowa_link_device(string $instanceName, string $deviceId): void
{
    wa_gowa_ensure_schema();
    if ($deviceId !== '' && !wa_gowa_device_is_ours($deviceId)) {
        throw new RuntimeException('O aparelho "' . $deviceId . '" do GOWA é do outro sistema (beta x produção) e não pode ser usado aqui.');
    }
    db()->prepare('UPDATE whatsapp_instances SET gowa_device_id = ? WHERE instance_name = ?')
        ->execute([$deviceId !== '' && $deviceId !== wa_gowa_device_default_id($instanceName) ? $deviceId : null, $instanceName]);
}

/**
 * Webhook do device apontando para o sistema (com o segredo). Só grava quando
 * difere do que está no GOWA (ou com $force).
 * @return array{ok:bool, changed:bool, error:string}
 */
function wa_gowa_webhook_ensure(string $instanceName, bool $force = false): array
{
    $deviceId = wa_gowa_device_id($instanceName);
    $want = wa_gowa_webhook_body($instanceName);
    if ($want['webhook_url'] === '') {
        return ['ok' => false, 'changed' => false, 'error' => 'endereço público do sistema desconhecido (Configurações → Operacional → App - Base URL pública)'];
    }
    if (!$force) {
        $cur = wa_gowa_http('GET', '/devices/' . rawurlencode($deviceId) . '/webhook', [], null, null, 10);
        $r = wa_gowa_ok($cur) ? (array)wa_gowa_results($cur) : [];
        $curEvents = array_filter(array_map('trim', explode(',', (string)($r['webhook_events'] ?? ''))));
        sort($curEvents);
        $wantEvents = WA_GOWA_WEBHOOK_EVENTS;
        sort($wantEvents);
        if ($r && (string)($r['webhook_url'] ?? '') === $want['webhook_url'] && $curEvents === $wantEvents
            && (!array_key_exists('webhook_secret', $r) || (string)$r['webhook_secret'] === '' || hash_equals($want['webhook_secret'], (string)$r['webhook_secret']))) {
            return ['ok' => true, 'changed' => false, 'error' => ''];
        }
    }
    $res = wa_gowa_http('PATCH', '/devices/' . rawurlencode($deviceId) . '/webhook', [], $want, null, 15);
    if (!wa_gowa_ok($res)) {
        // Versões antigas usavam PUT
        $res = wa_gowa_http('PUT', '/devices/' . rawurlencode($deviceId) . '/webhook', [], $want, null, 15);
    }
    $ok = wa_gowa_ok($res);
    wa_event_log($ok ? 'info' : 'error', 'webhook', $ok ? 'webhook_corrigido' : 'webhook_nao_corrigido', ['instance' => $instanceName,
        'summary' => $ok ? 'Webhook do aparelho no GOWA gravado: ' . $want['webhook_url'] : 'Não foi possível gravar o webhook no GOWA: ' . wa_gowa_error_text($res)]);
    return ['ok' => $ok, 'changed' => $ok, 'error' => $ok ? '' : wa_gowa_error_text($res)];
}

/**
 * Situação do número no GOWA: open (conectado e logado), connecting, close.
 * Atualiza whatsapp_instances (número, situação).
 * @return array{state:string, jid:string, number:string, name:string, error:string, exists:bool}
 */
function wa_gowa_device_state(string $instanceName, int $timeoutSeconds = 10): array
{
    $deviceId = wa_gowa_device_id($instanceName);
    $st = wa_gowa_http('GET', '/devices/' . rawurlencode($deviceId) . '/status', [], null, $deviceId, $timeoutSeconds);
    if (!wa_gowa_ok($st)) {
        $exists = !((int)$st['status'] === 404 || wa_gowa_error_code($st) === 'DEVICE_NOT_FOUND');
        return ['state' => 'close', 'jid' => '', 'number' => '', 'name' => '', 'error' => wa_gowa_error_text($st), 'exists' => $exists, 'http' => (int)$st['status']];
    }
    $r = (array)wa_gowa_results($st);
    $logged = !empty($r['is_logged_in']);
    $conn = !empty($r['is_connected']);
    $state = $logged && $conn ? 'open' : ($logged ? 'connecting' : 'close');
    $jid = '';
    $name = '';
    $info = wa_gowa_http('GET', '/devices/' . rawurlencode($deviceId), [], null, $deviceId, $timeoutSeconds);
    if (wa_gowa_ok($info)) {
        $i = (array)wa_gowa_results($info);
        $jid = (string)($i['jid'] ?? '');
        $name = (string)($i['display_name'] ?? '');
        $devState = strtolower((string)($i['state'] ?? ''));
        if ($devState === 'logged_in' && $state === 'close') {
            $state = $conn ? 'open' : 'connecting';
        }
        if ($jid === '' && !empty($i['phone_number'])) {
            $jid = preg_replace('/\D+/', '', (string)$i['phone_number']) . '@s.whatsapp.net';
        }
    }
    $number = (string)preg_replace('/\D+/', '', (string)preg_replace('/[:@].*$/', '', $jid));
    try {
        wa_gowa_ensure_schema();
        db()->prepare('UPDATE whatsapp_instances SET gowa_state = ?, gowa_checked_at = NOW(), gowa_jid = COALESCE(NULLIF(?, \'\'), gowa_jid) WHERE instance_name = ?')
            ->execute([$state, $jid, $instanceName]);
    } catch (Throwable $e) {}
    return ['state' => $state, 'jid' => $jid, 'number' => $number, 'name' => $name, 'error' => '', 'exists' => true, 'http' => 200];
}

/** PNG do QR Code em data URI (o GOWA devolve um link para a imagem). */
function wa_gowa_qr_data_uri(string $qrLink): string
{
    $dl = wa_gowa_download($qrLink, 2 * 1048576);
    if (!$dl['ok']) {
        return '';
    }
    $mime = str_starts_with($dl['mime'], 'image/') ? $dl['mime'] : 'image/png';
    return 'data:' . $mime . ';base64,' . base64_encode($dl['bin']);
}

/**
 * Pede o QR Code do device (cria o device se faltar).
 * @return array{ok:bool, connected:bool, base64:string, qr_link:string, duration:int, error:string}
 */
function wa_gowa_login_qr(string $instanceName): array
{
    $ens = wa_gowa_device_ensure($instanceName);
    if (!$ens['ok']) {
        return ['ok' => false, 'connected' => false, 'base64' => '', 'qr_link' => '', 'duration' => 0, 'error' => $ens['error']];
    }
    $deviceId = $ens['device_id'];
    $res = wa_gowa_http('GET', '/devices/' . rawurlencode($deviceId) . '/login', [], null, $deviceId, 30);
    $low = mb_strtolower((string)$res['body_raw']);
    if (!wa_gowa_ok($res)) {
        if (str_contains($low, 'already logged') || str_contains($low, 'already login') || wa_gowa_error_code($res) === 'ALREADY_LOGGED_IN') {
            return ['ok' => true, 'connected' => true, 'base64' => '', 'qr_link' => '', 'duration' => 0, 'error' => ''];
        }
        return ['ok' => false, 'connected' => false, 'base64' => '', 'qr_link' => '', 'duration' => 0, 'error' => wa_gowa_error_text($res)];
    }
    $r = (array)wa_gowa_results($res);
    $link = wa_gowa_fix_url((string)($r['qr_link'] ?? ''));
    $b64 = $link !== '' ? wa_gowa_qr_data_uri($link) : '';
    if ($link !== '' && $b64 === '') {
        return ['ok' => false, 'connected' => false, 'base64' => '', 'qr_link' => $link, 'duration' => (int)($r['qr_duration'] ?? 0),
            'error' => 'O GOWA gerou o QR Code, mas a imagem não pôde ser baixada de ' . $link . '.'];
    }
    return ['ok' => $b64 !== '', 'connected' => false, 'base64' => $b64, 'qr_link' => $link, 'duration' => (int)($r['qr_duration'] ?? 30),
        'error' => $b64 !== '' ? '' : 'O GOWA não devolveu o QR Code.'];
}

/**
 * Código de pareamento (8 caracteres) para digitar no celular, sem câmera:
 * WhatsApp → Aparelhos conectados → Conectar com número de telefone.
 * @return array{ok:bool, code:string, error:string}
 */
function wa_gowa_pair_code(string $instanceName, string $phone): array
{
    $digits = (string)preg_replace('/\D+/', '', $phone);
    if (strlen($digits) < 10) {
        return ['ok' => false, 'code' => '', 'error' => 'Informe o número do celular com DDI e DDD (ex.: 5517991429485).'];
    }
    if (strlen($digits) <= 11) {
        $digits = '55' . $digits;
    }
    $ens = wa_gowa_device_ensure($instanceName);
    if (!$ens['ok']) {
        return ['ok' => false, 'code' => '', 'error' => $ens['error']];
    }
    $res = wa_gowa_http('POST', '/devices/' . rawurlencode($ens['device_id']) . '/login/code', ['phone' => $digits], null, $ens['device_id'], 30);
    if (!wa_gowa_ok($res)) {
        return ['ok' => false, 'code' => '', 'error' => wa_gowa_error_text($res)];
    }
    $r = wa_gowa_results($res);
    $code = is_array($r) ? (string)($r['pair_code'] ?? ($r['code'] ?? '')) : (string)$r;
    if ($code === '') {
        return ['ok' => false, 'code' => '', 'error' => 'O GOWA não devolveu o código de pareamento.'];
    }
    if (function_exists('wa_pairing_mark')) {
        wa_pairing_mark($instanceName);
    }
    wa_event_log('info', 'conexao', 'codigo_pareamento', ['instance' => $instanceName,
        'summary' => 'Código de pareamento gerado no GOWA para o número ' . $digits]);
    return ['ok' => true, 'code' => $code, 'error' => ''];
}

// ---------------------------------------------------------------------------
// Números de destino
// ---------------------------------------------------------------------------

/** Número/JID -> formato aceito no campo "phone" do GOWA. */
function wa_gowa_phone(string $numberOrJid): string
{
    $s = trim($numberOrJid);
    if ($s === '') {
        return '';
    }
    if (str_contains($s, '@')) {
        if (str_ends_with($s, '@c.us')) {
            $s = substr($s, 0, -5) . '@s.whatsapp.net';
        }
        return (string)preg_replace('/:\d+@/', '@', $s);
    }
    $d = (string)preg_replace('/\D+/', '', $s);
    if (strlen($d) >= 18) {
        return $d . '@g.us';
    }
    return $d !== '' ? $d . '@s.whatsapp.net' : '';
}

/** Variantes de número brasileiro (com e sem o 9 do celular). */
function wa_gowa_br_variants(string $digits): array
{
    $d = (string)preg_replace('/\D+/', '', $digits);
    $out = [$d];
    if (strlen($d) === 13 && str_starts_with($d, '55') && $d[4] === '9') {
        $out[] = substr($d, 0, 4) . substr($d, 5);
    } elseif (strlen($d) === 12 && str_starts_with($d, '55') && preg_match('/[6-9]/', $d[4])) {
        $out[] = substr($d, 0, 4) . '9' . substr($d, 4);
    }
    return $out;
}

/** Número já conferido antes (sem consultar o WhatsApp). null = nunca conferido. */
function wa_gowa_jid_cached(string $digits): ?array
{
    wa_gowa_ensure_schema();
    try {
        $st = db()->prepare('SELECT jid, exists_flag, checked_at FROM wa_gowa_jid_cache WHERE number = ? LIMIT 1');
        $st->execute([$digits]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return null;
        }
        $age = time() - (strtotime((string)$r['checked_at']) ?: 0);
        // Achado: vale 30 dias. Sem WhatsApp: confere de novo depois de 10 min
        if ((int)$r['exists_flag'] === 1 ? $age > 30 * 86400 : $age > 600) {
            return null;
        }
        return ['exists' => (int)$r['exists_flag'] === 1, 'jid' => (string)($r['jid'] ?? '')];
    } catch (Throwable $e) {
        return null;
    }
}

function wa_gowa_jid_remember(string $digits, string $jid, bool $exists): void
{
    try {
        db()->prepare('INSERT INTO wa_gowa_jid_cache (number, jid, exists_flag, checked_at) VALUES (?, ?, ?, NOW())
                       ON DUPLICATE KEY UPDATE jid = VALUES(jid), exists_flag = VALUES(exists_flag), checked_at = NOW()')
            ->execute([$digits, $jid !== '' ? $jid : null, $exists ? 1 : 0]);
    } catch (Throwable $e) {}
}

/**
 * JID de destino de uma conversa privada: confere no WhatsApp (pelo GOWA) qual
 * variante do número brasileiro existe (com/sem o 9). Resultado guardado.
 * @return array{jid:string, exists:?bool} exists null = não deu para conferir
 */
function wa_gowa_resolve_jid(string $deviceId, string $numberOrJid): array
{
    $jid = wa_gowa_phone($numberOrJid);
    if ($jid === '' || !str_ends_with($jid, '@s.whatsapp.net')) {
        return ['jid' => $jid, 'exists' => null];
    }
    $digits = (string)preg_replace('/\D+/', '', explode('@', $jid)[0]);
    $cached = wa_gowa_jid_cached($digits);
    if ($cached !== null) {
        return ['jid' => $cached['exists'] && $cached['jid'] !== '' ? $cached['jid'] : $jid, 'exists' => $cached['exists']];
    }
    $variants = wa_gowa_br_variants($digits);
    if (count($variants) === 1) {
        return ['jid' => $jid, 'exists' => null]; // fora do Brasil: manda como veio
    }
    $anyAnswer = false;
    foreach ($variants as $v) {
        $res = wa_gowa_http('GET', '/user/check', ['phone' => $v], null, $deviceId, 10);
        if (!wa_gowa_ok($res)) {
            continue;
        }
        $anyAnswer = true;
        if (!empty(wa_gowa_results($res)['is_on_whatsapp'])) {
            $real = $v . '@s.whatsapp.net';
            wa_gowa_jid_remember($digits, $real, true);
            if ($v !== $digits) {
                wa_event_log('debug', 'enviada', 'numero_corrigido', ['jid' => $real, 'summary' => 'Número ' . $digits . ' corrigido para ' . $v . ' (nono dígito)']);
            }
            return ['jid' => $real, 'exists' => true];
        }
    }
    if ($anyAnswer) {
        wa_gowa_jid_remember($digits, '', false);
        return ['jid' => $jid, 'exists' => false];
    }
    return ['jid' => $jid, 'exists' => null];
}

/** Situação de todos os números no GOWA, para a tela e o monitor (1 vez por minuto). */
function wa_gowa_poll_states(bool $force = false): void
{
    try {
        $last = (int)wa_gowa_setting('states_polled_at', '0');
        if (!$force && time() - $last < 60) {
            return;
        }
        wa_gowa_setting_save('states_polled_at', (string)time());
    } catch (Throwable $e) {
        return;
    }
    $devices = wa_gowa_devices(true);
    if ($devices === null) {
        return;
    }
    wa_gowa_ensure_schema();
    try {
        $rows = db()->query("SELECT instance_name, gowa_device_id, connection_status FROM whatsapp_instances WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return;
    }
    foreach ($rows as $r) {
        $name = (string)$r['instance_name'];
        $did = wa_gowa_device_id($name, $r);
        $isGowa = !function_exists('wa_instance_provider') || wa_instance_provider($name) === 'gowa';
        if ($isGowa && !isset($devices[$did]) && wa_gowa_device_prefix() !== '') {
            // BETA: número que ainda não tem aparelho próprio (o do banco copiado é da
            // produção): fica desconectado até ser conectado pelo QR Code aqui
            try {
                db()->prepare("UPDATE whatsapp_instances SET gowa_state = 'close', gowa_checked_at = NOW() WHERE instance_name = ? AND (gowa_state IS NULL OR gowa_state <> 'close')")
                    ->execute([$name]);
            } catch (Throwable $e) {}
            if ((string)($r['connection_status'] ?? '') !== 'disconnected' && function_exists('whatsapp_update_connection_status')) {
                whatsapp_update_connection_status($name, 'disconnected');
            }
            continue;
        }
        if (!isset($devices[$did]) || !$isGowa) {
            continue; // não é do GOWA (ou é número de outra integração com o mesmo nome)
        }
        $d = $devices[$did];
        $dState = strtolower((string)($d['state'] ?? ''));
        // "logged_in" = conectado; os outros nomes variam entre versões: confere pela rota de situação
        $state = $dState === 'logged_in' ? 'open' : wa_gowa_device_state($name, 8)['state'];
        $map = ['open' => 'connected', 'close' => 'disconnected', 'connecting' => 'connecting'];
        $before = (string)($r['connection_status'] ?? '');
        try {
            db()->prepare('UPDATE whatsapp_instances SET gowa_state = ?, gowa_checked_at = NOW(), gowa_jid = COALESCE(NULLIF(?, \'\'), gowa_jid) WHERE instance_name = ?')
                ->execute([$state, (string)($d['jid'] ?? ''), $name]);
        } catch (Throwable $e) {}
        if ($before !== $map[$state] && function_exists('whatsapp_update_connection_status')) {
            $num = (string)preg_replace('/\D+/', '', (string)preg_replace('/[:@].*$/', '', (string)($d['jid'] ?? '')));
            whatsapp_update_connection_status($name, $map[$state], $state === 'open' && strlen($num) >= 10 ? $num : null);
            if (function_exists('whatsapp_health_record')) {
                whatsapp_health_record($name, 'probe', $state, null);
            }
            wa_event_log($state === 'close' ? 'warn' : 'info', 'conexao', $state === 'open' ? 'conectado' : ($state === 'close' ? 'desconectado' : 'conectando'), [
                'instance' => $name, 'status' => $state,
                'summary' => 'GOWA: número ' . ($state === 'open' ? 'conectado' : ($state === 'close' ? 'desconectado' : 'reconectando')) . ' (situação do aparelho: ' . $dState . ')',
            ]);
        }
    }
}

/** Confere (a cada 10 min) se o webhook de cada número no GOWA aponta para o sistema. */
function wa_gowa_webhook_self_heal(bool $force = false): array
{
    $out = ['checked' => 0, 'fixed' => 0, 'failed' => 0];
    try {
        $last = (int)wa_gowa_setting('webhook_check_at', '0');
        if (!$force && time() - $last < 600) {
            return $out;
        }
        wa_gowa_setting_save('webhook_check_at', (string)time());
    } catch (Throwable $e) {
        return $out;
    }
    $devices = wa_gowa_devices();
    if ($devices === null || wa_gowa_webhook_base_url() === '') {
        return $out;
    }
    try {
        $rows = db()->query("SELECT instance_name, gowa_device_id FROM whatsapp_instances WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return $out;
    }
    foreach ($rows as $r) {
        $name = (string)$r['instance_name'];
        $did = wa_gowa_device_id($name, $r);
        if (!isset($devices[$did]) || (function_exists('wa_instance_provider') && wa_instance_provider($name) !== 'gowa')) {
            continue; // só aparelhos deste sistema ($devices já vem filtrado)
        }
        $out['checked']++;
        $w = wa_gowa_webhook_ensure($name);
        if ($w['changed']) {
            $out['fixed']++;
        } elseif (!$w['ok']) {
            $out['failed']++;
        }
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Grupos: cache e freio (o WhatsApp derruba quem consulta/adiciona demais)
// ---------------------------------------------------------------------------

function wa_gowa_group_cache_get(string $instanceName, string $groupJid, int $maxAge): ?array
{
    wa_gowa_ensure_schema();
    try {
        $st = db()->prepare('SELECT data, fetched_at FROM wa_gowa_group_cache WHERE instance_name = ? AND group_jid = ? LIMIT 1');
        $st->execute([$instanceName, $groupJid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || time() - (strtotime((string)$r['fetched_at']) ?: 0) > $maxAge) {
            return null;
        }
        $d = json_decode((string)$r['data'], true);
        return is_array($d) ? $d : null;
    } catch (Throwable $e) {
        return null;
    }
}

function wa_gowa_group_cache_put(string $instanceName, string $groupJid, array $data): void
{
    try {
        db()->prepare('INSERT INTO wa_gowa_group_cache (instance_name, group_jid, data, fetched_at) VALUES (?, ?, ?, NOW())
                       ON DUPLICATE KEY UPDATE data = VALUES(data), fetched_at = NOW()')
            ->execute([$instanceName, $groupJid, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)]);
    } catch (Throwable $e) {}
}

function wa_gowa_group_cache_forget(string $instanceName, string $groupJid): void
{
    try {
        db()->prepare("DELETE FROM wa_gowa_group_cache WHERE instance_name = ? AND group_jid IN (?, '*')")->execute([$instanceName, $groupJid]);
    } catch (Throwable $e) {}
}

/** Segundos que faltam da pausa de ações de grupo deste número (0 = liberado). */
function wa_gowa_group_pause_left(string $instanceName): int
{
    $row = wa_gowa_instance_row($instanceName);
    $until = strtotime((string)($row['gowa_group_pause_until'] ?? '')) ?: 0;
    return max(0, $until - time());
}

/** "rate-overlimit": para as ações de grupo deste número por 10 min (mensagens continuam). */
function wa_gowa_group_pause(string $instanceName, string $why): void
{
    try {
        wa_gowa_ensure_schema();
        db()->prepare('UPDATE whatsapp_instances SET gowa_group_pause_until = DATE_ADD(NOW(), INTERVAL ' . (int)WA_GOWA_GROUP_PAUSE_SECONDS . ' SECOND) WHERE instance_name = ?')
            ->execute([$instanceName]);
    } catch (Throwable $e) {}
    wa_event_log('error', 'grupo', 'limite_do_whatsapp', ['instance' => $instanceName,
        'summary' => 'O WhatsApp limitou este número (rate-overlimit): ações de grupo (adicionar, remover, criar) pausadas por ' . (int)(WA_GOWA_GROUP_PAUSE_SECONDS / 60) . ' min. As mensagens continuam saindo.',
        'details' => ['erro' => mb_substr($why, 0, 500)]]);
}
