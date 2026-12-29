<?php

declare(strict_types=1);

/**
 * Qual WhatsApp o sistema usa (Configurações → WhatsApp Conexão → "Integração"):
 *
 *  - baileys   : serviço ml-baileys-service desta pasta (Node + Baileys), padrão;
 *  - evolution : Evolution API v2 num servidor próprio (mesmo contrato de rotas e
 *                webhook que o Baileys, então nada muda no resto do sistema);
 *  - cloud     : API oficial do WhatsApp (Cloud API da Meta). Não existe servidor
 *                intermediário: app/whatsapp_cloud_gateway.php responde às MESMAS
 *                rotas que o resto do sistema já chama (sendText, group/create...)
 *                falando com a Graph API, e whatsapp_cloud_webhook.php converte o
 *                webhook da Meta para o formato que app/whatsapp_webhook_handler.php
 *                já entende.
 *  - gowa      : GOWA v9 (go-whatsapp-web-multidevice, Go/Whatsmeow) num servidor
 *                próprio. Rotas e webhook são diferentes da Evolution, então
 *                app/whatsapp_gowa_gateway.php traduz as rotas (cada número é um
 *                "device" do GOWA) e gowa_webhook.php traduz os eventos.
 *
 * Gravado em admin_settings.whatsapp.provider.
 *
 * INTEGRAÇÃO POR FUNÇÃO: whatsapp.provider é a das CONVERSAS (chat privado,
 * avisos automáticos, captação direta) e whatsapp.provider_groups a dos GRUPOS
 * (vazio = a mesma). O roteador (wa_route_call, usado por WhatsAppApi::request e
 * wa_raw_request) manda cada chamada para a integração certa:
 *  - operação de grupo (/group/*, envio para @g.us, reação/histórico/mídia de
 *    grupo) → integração dos grupos, com um número dela (whatsapp.groups_instance);
 *  - o resto → a integração do número usado (wa_instance_provider: número da Meta
 *    = cloud; coluna whatsapp_instances.wa_provider; vazio = a das conversas).
 * Assim chat, captação e telas continuam chamando as mesmas rotas de sempre.
 */

const WA_PROVIDERS = [
    'baileys' => 'Baileys (serviço próprio, QR Code)',
    'evolution' => 'Evolution API (servidor próprio, QR Code)',
    'cloud' => 'API oficial do WhatsApp (Meta)',
    'gowa' => 'GOWA v9 (servidor próprio, QR Code ou código)',
];

/** Endereço "falso" usado no modo API oficial: as chamadas não saem pela rede. */
const WA_CLOUD_BASE = 'cloud-gateway://local';

/** Endereço "falso" do modo GOWA: as chamadas são traduzidas aqui e só depois vão ao servidor do GOWA. */
const WA_GOWA_BASE = 'gowa-gateway://local';

/** Integração em uso: baileys | evolution | cloud. */
function wa_provider(): string
{
    if (isset($GLOBALS['__wa_provider_cache']) && is_string($GLOBALS['__wa_provider_cache'])) {
        return $GLOBALS['__wa_provider_cache'];
    }
    $p = 'baileys';
    try {
        $v = strtolower(trim((string)admin_setting_get('whatsapp.provider', 'baileys')));
        if (isset(WA_PROVIDERS[$v])) {
            $p = $v;
        }
    } catch (Throwable $e) {
        // sem banco: padrão
    }
    return $GLOBALS['__wa_provider_cache'] = $p;
}

/** Esquece o valor lido (depois de salvar Configurações / em testes). */
function wa_provider_reset_cache(): void
{
    unset($GLOBALS['__wa_provider_cache'], $GLOBALS['__wa_groups_provider_cache'], $GLOBALS['__wa_instance_provider_cache'],
        $GLOBALS['__wa_groups_instance_cache'], $GLOBALS['__wa_known_bases']);
}

/** Integração dos GRUPOS (whatsapp.provider_groups; vazio = a mesma das conversas). */
function wa_groups_provider(): string
{
    if (isset($GLOBALS['__wa_groups_provider_cache']) && is_string($GLOBALS['__wa_groups_provider_cache'])) {
        return $GLOBALS['__wa_groups_provider_cache'];
    }
    $p = '';
    try {
        $v = strtolower(trim((string)admin_setting_get('whatsapp.provider_groups', '')));
        if (isset(WA_PROVIDERS[$v])) {
            $p = $v;
        }
    } catch (Throwable $e) {}
    return $GLOBALS['__wa_groups_provider_cache'] = ($p !== '' ? $p : wa_provider());
}

/** Grupos numa integração diferente da das conversas? */
function wa_providers_split(): bool
{
    return wa_groups_provider() !== wa_provider();
}

/** Integrações em uso (conversas e grupos), sem repetir. */
function wa_providers_in_use(): array
{
    return array_values(array_unique([wa_provider(), wa_groups_provider()]));
}

function wa_provider_in_use(string $provider): bool
{
    return in_array($provider, wa_providers_in_use(), true);
}

/** Grupos pela API oficial (limite de 8, convite por link, grupo lógico em partes)? */
function wa_groups_is_cloud(): bool
{
    return wa_groups_provider() === 'cloud';
}

/**
 * Integração das telas genéricas de número (QR Code, criar/conectar número, monitor):
 * a das conversas; se ela for a API oficial (sem QR), a dos grupos.
 */
function wa_connect_provider(): string
{
    $main = wa_provider();
    if ($main !== 'cloud') {
        return $main;
    }
    return wa_groups_provider();
}

/** Coluna whatsapp_instances.wa_provider (integração de cada número; criada sozinha). */
function wa_instance_provider_ensure_schema(): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    try {
        if (!db()->query("SHOW COLUMNS FROM whatsapp_instances LIKE 'wa_provider'")->fetch()) {
            db()->exec('ALTER TABLE whatsapp_instances ADD COLUMN wa_provider VARCHAR(20) NULL');
        }
        $ok = true;
    } catch (Throwable $e) {
        error_log('[WA_PROVIDER] coluna wa_provider: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

/**
 * Integração de um número do sistema: número da Meta = cloud; senão a gravada no
 * número; senão a das conversas (números antigos seguem a integração principal).
 */
function wa_instance_provider(string $instanceName): string
{
    $instanceName = trim($instanceName);
    if ($instanceName === '') {
        return wa_provider();
    }
    $cache = &$GLOBALS['__wa_instance_provider_cache'];
    if (!is_array($cache)) {
        $cache = [];
    }
    if (isset($cache[$instanceName])) {
        return $cache[$instanceName];
    }
    $p = '';
    try {
        $hasCol = wa_instance_provider_ensure_schema();
        static $cloudCol = null;
        if ($cloudCol !== true) {
            $cloudCol = (bool)db()->query("SHOW COLUMNS FROM whatsapp_instances LIKE 'cloud_phone_number_id'")->fetch();
        }
        $cols = 'id' . ($hasCol ? ', wa_provider' : '') . ($cloudCol ? ', cloud_phone_number_id' : '');
        $st = db()->prepare("SELECT $cols FROM whatsapp_instances WHERE instance_name = ? ORDER BY (status = 'active') DESC, id DESC LIMIT 1");
        $st->execute([$instanceName]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            if ($cloudCol && trim((string)($row['cloud_phone_number_id'] ?? '')) !== '') {
                $p = 'cloud';
            } elseif ($hasCol && isset(WA_PROVIDERS[(string)($row['wa_provider'] ?? '')])) {
                $p = (string)$row['wa_provider'];
            }
        }
    } catch (Throwable $e) {}
    // Integração do número fora de uso (ex.: grupos voltaram para a integração das
    // conversas): o número segue a das conversas, como antes desta separação
    if ($p !== '' && !wa_provider_in_use($p)) {
        $p = '';
    }
    return $cache[$instanceName] = ($p !== '' ? $p : wa_provider());
}

/**
 * Número novo criado numa integração: grava a integração só quando ela não é a das
 * conversas (números da integração principal continuam seguindo-a, como sempre).
 */
function wa_instance_provider_remember(string $instanceName, string $provider): void
{
    if ($instanceName === '' || !isset(WA_PROVIDERS[$provider])) {
        return;
    }
    wa_instance_provider_set($instanceName, $provider === wa_provider() ? null : $provider);
}

/** Grava a integração de um número (null/'' = segue a das conversas). */
function wa_instance_provider_set(string $instanceName, ?string $provider): void
{
    if ($instanceName === '' || !wa_instance_provider_ensure_schema()) {
        return;
    }
    $provider = $provider !== null && isset(WA_PROVIDERS[$provider]) ? $provider : null;
    try {
        db()->prepare('UPDATE whatsapp_instances SET wa_provider = ? WHERE instance_name = ?')->execute([$provider, $instanceName]);
    } catch (Throwable $e) {}
    unset($GLOBALS['__wa_instance_provider_cache'][$instanceName]);
}

/** Números ativos de uma integração (nomes). */
function wa_instances_of_provider(string $provider): array
{
    $out = [];
    try {
        foreach (db()->query("SELECT instance_name FROM whatsapp_instances WHERE status = 'active' ORDER BY is_default DESC, id ASC")->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $n = (string)$n;
            if ($n !== '' && wa_instance_provider($n) === $provider) {
                $out[] = $n;
            }
        }
    } catch (Throwable $e) {}
    return $out;
}

/**
 * Número que faz as operações de grupo: o escolhido em Configurações
 * (whatsapp.groups_instance) se for da integração dos grupos; senão o padrão, se
 * for; senão o primeiro número dessa integração. '' = nenhum número dela.
 */
function wa_groups_instance(): string
{
    if (isset($GLOBALS['__wa_groups_instance_cache']) && is_string($GLOBALS['__wa_groups_instance_cache'])) {
        return $GLOBALS['__wa_groups_instance_cache'];
    }
    $gp = wa_groups_provider();
    $all = wa_instances_of_provider($gp);
    $pick = '';
    try {
        $set = trim((string)admin_setting_get('whatsapp.groups_instance', ''));
        if ($set !== '' && in_array($set, $all, true)) {
            $pick = $set;
        }
    } catch (Throwable $e) {}
    if ($pick === '' && function_exists('wa_default_instance')) {
        $def = (string)wa_default_instance();
        if ($def !== '' && in_array($def, $all, true)) {
            $pick = $def;
        }
    }
    if ($pick === '') {
        $pick = $all[0] ?? '';
    }
    return $GLOBALS['__wa_groups_instance_cache'] = $pick;
}

/** O número pode fazer operações de grupo (é da integração dos grupos)? */
function wa_instance_is_groups(string $instanceName): bool
{
    return wa_instance_provider($instanceName) === wa_groups_provider();
}

/**
 * Número dos grupos a usar: o pedido, se for da integração dos grupos; senão o
 * número dos grupos de Configurações (ou o pedido, se não houver nenhum).
 */
function wa_groups_instance_for(string $preferred): string
{
    if ($preferred !== '' && wa_instance_is_groups($preferred)) {
        return $preferred;
    }
    $g = wa_groups_instance();
    return $g !== '' ? $g : $preferred;
}

/**
 * O grupo do sistema é da integração dos grupos em uso? Grupo da API oficial é
 * reconhecido pelos registros da Meta; os outros pelo número gravado no grupo.
 * Usado na captação para não reaproveitar grupo de outra integração.
 */
function wa_group_matches_groups_provider(string $groupJid, string $instanceName): bool
{
    $gp = wa_groups_provider();
    if (function_exists('wa_cgl_known_cloud_group') && wa_cgl_known_cloud_group($groupJid)) {
        return $gp === 'cloud';
    }
    if ($gp === 'cloud') {
        return $instanceName !== '' && wa_instance_provider($instanceName) === 'cloud';
    }
    if ($instanceName !== '') {
        return wa_instance_provider($instanceName) === $gp;
    }
    return $gp === wa_provider();
}

// ---------------------------------------------------------------------------
// Roteador: cada chamada vai para a integração certa
// ---------------------------------------------------------------------------

/** A chamada mexe com grupo (vai para a integração dos grupos)? */
function wa_route_is_group_call(string $path, $body): bool
{
    $seg = array_values(array_filter(explode('/', trim((string)preg_replace('/\?.*$/', '', $path), '/')), static fn($s) => $s !== ''));
    $group = $seg[0] ?? '';
    $action = $seg[1] ?? '';
    if ($group === 'group') {
        return true;
    }
    $b = is_array($body) ? $body : (is_string($body) ? (json_decode($body, true) ?: []) : []);
    $isG = static fn($v): bool => is_string($v) && str_contains($v, '@g.us');
    if ($group === 'message') {
        return $isG($b['number'] ?? null) || $isG($b['key']['remoteJid'] ?? null) || $isG($b['reactionMessage']['key']['remoteJid'] ?? null)
            || $isG($b['remoteJid'] ?? null);
    }
    if ($group === 'chat') {
        switch ($action) {
            case 'findMessages':
                return $isG($b['where']['key']['remoteJid'] ?? null) || $isG($b['where']['remoteJid'] ?? null);
            case 'getBase64FromMediaMessage':
                return $isG($b['message']['key']['remoteJid'] ?? null);
            case 'deleteMessageForEveryone':
            case 'deleteMessageForMe':
            case 'updateMessage':
                return $isG($b['remoteJid'] ?? null) || $isG($b['key']['remoteJid'] ?? null);
            case 'markMessageAsRead':
                $list = (array)($b['readMessages'] ?? []);
                if (!$list) {
                    return false;
                }
                foreach ($list as $m) {
                    if (!is_array($m) || !$isG($m['remoteJid'] ?? null)) {
                        return false;
                    }
                }
                return true;
        }
    }
    return false;
}

/**
 * Para onde vai a chamada.
 * @return array{provider:string, path:string, instance:string, swapped:bool}
 */
function wa_route_call(string $method, string $path, array $query = [], $body = null): array
{
    $q = '';
    $pos = strpos($path, '?');
    if ($pos !== false) {
        $q = substr($path, $pos);
        $path = substr($path, 0, $pos);
    }
    $lead = str_starts_with($path, '/') ? '/' : '';
    $seg = array_values(array_filter(explode('/', trim($path, '/')), static fn($s) => $s !== ''));
    $group = $seg[0] ?? '';
    $action = $seg[1] ?? '';
    $inst = isset($seg[2]) ? rawurldecode($seg[2]) : '';
    $b = is_array($body) ? $body : (is_string($body) ? (json_decode($body, true) ?: []) : []);
    $rebuild = static function (array $seg) use ($lead, $q): string {
        return $lead . implode('/', $seg) . $q;
    };

    // Rotas sem instância no caminho
    if ($group === '' || $group === 'health') {
        return ['provider' => wa_connect_provider(), 'path' => $rebuild($seg), 'instance' => '', 'swapped' => false];
    }
    if ($group === 'instance' && in_array($action, ['create', 'fetchInstances'], true)) {
        $name = $action === 'create' ? (string)($b['instanceName'] ?? '') : (string)($query['instanceName'] ?? '');
        if ($name === '' && $q !== '') {
            parse_str(substr($q, 1), $qq);
            $name = (string)($qq['instanceName'] ?? '');
        }
        $known = $name !== '' && wa_instance_known($name);
        $p = wa_route_new_instance_provider($name) ?? ($known ? wa_instance_provider($name) : wa_connect_provider());
        return ['provider' => $p, 'path' => $rebuild($seg), 'instance' => $name, 'swapped' => false];
    }

    if (wa_route_is_group_call($path, $b)) {
        $gp = wa_groups_provider();
        $swapped = false;
        if ($inst === '' || wa_instance_provider($inst) !== $gp) {
            $g = wa_groups_instance();
            if ($g !== '' && $g !== $inst) {
                $inst = $g;
                $swapped = true;
                if (isset($seg[2])) {
                    $seg[2] = rawurlencode($g);
                } elseif (count($seg) === 2) {
                    $seg[] = rawurlencode($g);
                }
            }
        }
        return ['provider' => $gp, 'path' => $rebuild($seg), 'instance' => $inst, 'swapped' => $swapped];
    }
    $known = $inst !== '' && wa_instance_known($inst);
    $p = wa_route_new_instance_provider($inst) ?? ($known ? wa_instance_provider($inst) : wa_connect_provider());
    return ['provider' => $p, 'path' => $rebuild($seg), 'instance' => $inst, 'swapped' => false];
}

/**
 * Número sendo criado agora numa integração escolhida (tela de novo número):
 * wa_route_new_instance('nome', 'gowa') antes de criar; null = nenhum.
 */
function wa_route_new_instance(string $instanceName, string $provider): void
{
    $GLOBALS['__wa_route_new_instance'] = isset(WA_PROVIDERS[$provider]) && $instanceName !== '' ? [$instanceName, $provider] : null;
}

function wa_route_new_instance_provider(string $instanceName): ?string
{
    $n = $GLOBALS['__wa_route_new_instance'] ?? null;
    return is_array($n) && $instanceName !== '' && $n[0] === $instanceName ? (string)$n[1] : null;
}

/** Integrações com QR Code em uso (para escolher onde conectar um número novo). */
function wa_qr_providers_in_use(): array
{
    return array_values(array_filter(wa_providers_in_use(), static fn($p) => $p !== 'cloud'));
}

/** O número existe no sistema (whatsapp_instances)? */
function wa_instance_known(string $instanceName): bool
{
    static $cache = [];
    if ($instanceName === '') {
        return false;
    }
    if (array_key_exists($instanceName, $cache)) {
        return $cache[$instanceName];
    }
    try {
        $st = db()->prepare('SELECT 1 FROM whatsapp_instances WHERE instance_name = ? LIMIT 1');
        $st->execute([$instanceName]);
        return $cache[$instanceName] = (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return $cache[$instanceName] = false;
    }
}

/**
 * Faz a chamada na integração escolhida.
 * @return array{status:int, headers_raw:string, body_raw:string, json:mixed}
 */
function wa_route_dispatch(string $provider, string $method, string $path, array $query, $body, int $timeoutSeconds): array
{
    if ($provider === 'cloud') {
        return wa_cloud_gateway($method, $path, $query, $body, $timeoutSeconds);
    }
    if ($provider === 'gowa') {
        return wa_gowa_gateway($method, $path, $query, $body, $timeoutSeconds);
    }
    $base = rtrim(wa_api_base_url_for($provider), '/');
    if ($base === '') {
        throw new RuntimeException(wa_provider_label($provider) . ' não configurado: confira o endereço em Configurações → WhatsApp Conexão.');
    }
    $url = $base . '/' . ltrim($path, '/');
    if ($query) {
        $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
    }
    $headers = ['apikey' => wa_api_key_for($provider)];
    $res = http_json_request($method, $url, $headers, $body, $timeoutSeconds);
    // 503 = serviço acabando de ligar: espera um pouco e tenta de novo uma vez
    if ((int)$res['status'] === 503 && $timeoutSeconds >= 8) {
        sleep(4);
        $res = http_json_request($method, $url, $headers, $body, $timeoutSeconds);
    }
    return $res;
}

/** Endereços conhecidos de cada integração em uso (para reconhecer URLs montadas na mão). */
function wa_route_known_bases(): array
{
    if (isset($GLOBALS['__wa_known_bases']) && is_array($GLOBALS['__wa_known_bases'])) {
        return $GLOBALS['__wa_known_bases'];
    }
    $out = [];
    foreach (array_keys(WA_PROVIDERS) as $p) {
        $b = rtrim((string)wa_api_base_url_for($p), '/');
        if ($b !== '') {
            $out[$p] = $b;
        }
    }
    // o mais longo primeiro (evita casar um prefixo menor)
    uasort($out, static fn($a, $b) => strlen($b) <=> strlen($a));
    return $GLOBALS['__wa_known_bases'] = $out;
}

function wa_provider_label(?string $provider = null): string
{
    $provider = $provider ?? wa_provider();
    return WA_PROVIDERS[$provider] ?? $provider;
}

/** API oficial (Meta) em uso? */
function wa_is_cloud(): bool
{
    return wa_provider() === 'cloud';
}

/** GOWA v9 em uso? */
function wa_is_gowa(): bool
{
    return wa_provider() === 'gowa';
}

/** Integrações com QR Code (Baileys/Evolution/GOWA) em uso: conectar, desconectar, reconectar. */
function wa_provider_uses_qr(): bool
{
    return wa_connect_provider() !== 'cloud';
}

/** O serviço ml-baileys-service deste sistema está em uso (conversas ou grupos)? */
function wa_provider_uses_service(): bool
{
    return wa_provider_in_use('baileys');
}

/**
 * Recursos que mudam conforme a integração. As telas usam isto para esconder ou
 * explicar o que a API oficial não permite (ex.: adicionar alguém direto no grupo).
 */
function wa_provider_can(string $feature, ?string $provider = null): bool
{
    // Recurso de grupo: vale a integração dos grupos; o resto, a das conversas
    $provider = $provider ?? (str_starts_with($feature, 'group_') ? wa_groups_provider() : wa_provider());
    if ($provider === 'gowa') {
        // GOWA é WhatsApp comum (aparelho conectado): só não publica status pelo sistema
        return $feature !== 'status';
    }
    if ($provider !== 'cloud') {
        return true;
    }
    $cloudBlocked = [
        'qr_code',            // número entra pelo painel da Meta, sem QR
        'logout',             // desconectar o número
        'group_add_members',  // só por link de convite
        'group_promote',      // tornar/remover administrador
        'group_announcement', // "somente administradores enviam"
        'group_leave',
        'delete_message',     // apagar para todos
        'edit_message',
        'history_sync',       // histórico antigo do celular
        'profile_picture',
        'poll',
        'status',
        'check_number',       // a API oficial não confere se o número tem WhatsApp
    ];
    return !in_array($feature, $cloudBlocked, true);
}

/** Texto curto explicando por que um recurso não existe na API oficial. */
function wa_provider_cannot_reason(string $feature, ?string $provider = null): string
{
    $provider = $provider ?? (str_starts_with($feature, 'group_') ? wa_groups_provider() : wa_provider());
    if ($provider === 'gowa') {
        return $feature === 'status' ? 'A integração GOWA não publica status pelo sistema.' : 'Recurso não disponível na integração GOWA.';
    }
    $map = [
        'qr_code' => 'Na API oficial o número é conectado no painel da Meta (sem QR Code).',
        'logout' => 'Na API oficial o número não é desconectado pelo sistema: ele fica ativo na conta da Meta.',
        'group_add_members' => 'A API oficial não deixa adicionar pessoas direto no grupo: o sistema envia o link de convite para cada uma.',
        'group_promote' => 'A API oficial não permite tornar ou remover administradores do grupo.',
        'group_announcement' => 'A API oficial não tem a opção "somente administradores enviam".',
        'group_leave' => 'Na API oficial o número da empresa não sai do grupo; use "Excluir grupo".',
        'delete_message' => 'A API oficial não permite apagar mensagens já enviadas.',
        'edit_message' => 'A API oficial não permite editar mensagens já enviadas.',
        'history_sync' => 'A API oficial não traz o histórico antigo do celular: só as mensagens a partir da conexão.',
        'profile_picture' => 'A API oficial não mostra a foto de perfil dos contatos.',
        'poll' => 'A API oficial não envia enquetes.',
        'status' => 'A API oficial não publica status.',
        'check_number' => 'A API oficial não confere antes se o número tem WhatsApp; a falha aparece depois do envio.',
    ];
    return $map[$feature] ?? 'Recurso não disponível na API oficial do WhatsApp.';
}
