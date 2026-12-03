<?php

declare(strict_types=1);

/**
 * Trazer histórico dos últimos dias (tela whatsapp_historico.php: botão "📥 Histórico" do
 * Chat ao Vivo e "📥 Trazer histórico" na lista de números em Configurações → WhatsApp).
 *
 * GOWA: lê o que o GOWA guardou (histórico que o celular mandou ao parear + o que chegou
 * depois). Quando o guardado não cobre o começo do período, pede ao celular as mensagens
 * mais antigas (POST /chat/{jid}/history, GOWA 9.12+), espera a resposta e relê a conversa
 * (até WA_HIST_PHONE_ROUNDS vezes).
 *
 * Lê na API do WhatsApp do número as conversas com movimento no período e grava no
 * Chat ao Vivo as mensagens que ainda não estão no sistema (chat_import_wa_record,
 * que não duplica). Não envia nada para ninguém: só leitura.
 *
 * Roda em partes (cada parte cabe no limite de tempo da hospedagem): a tela pede a
 * próxima parte enquanto estiver aberta e o cron que roda a cada minuto
 * (cron/integration_jobs_run.php) continua se a tela for fechada.
 * Tabela wa_history_sync (criada sozinha).
 */

const WA_HIST_DAY_OPTIONS = [1, 3, 7, 15, 30];
const WA_HIST_PAGE_SIZE = 25;
const WA_HIST_MAX_PAGES_PER_CHAT = 80;

function wa_hist_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS wa_history_sync (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            instance_name VARCHAR(100) NOT NULL,
            provider VARCHAR(20) NOT NULL DEFAULT '',
            days INT UNSIGNED NOT NULL DEFAULT 7,
            since_ts INT UNSIGNED NOT NULL,
            include_groups TINYINT(1) NOT NULL DEFAULT 1,
            status VARCHAR(12) NOT NULL DEFAULT 'rodando',
            chats_json MEDIUMTEXT NULL,
            chats_total INT UNSIGNED NOT NULL DEFAULT 0,
            chat_pos INT UNSIGNED NOT NULL DEFAULT 0,
            page INT UNSIGNED NOT NULL DEFAULT 1,
            imported INT UNSIGNED NOT NULL DEFAULT 0,
            existing INT UNSIGNED NOT NULL DEFAULT 0,
            failed_chats INT UNSIGNED NOT NULL DEFAULT 0,
            last_error VARCHAR(255) NULL,
            created_by INT UNSIGNED NULL,
            created_at INT UNSIGNED NOT NULL,
            updated_at INT UNSIGNED NOT NULL,
            finished_at INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            INDEX idx_status (status, updated_at),
            INDEX idx_instance (instance_name, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Pedido ao celular (GOWA 9.12+): rodadas, conversas que esperam resposta e quando reler
        $have = array_map('strval', db()->query('SHOW COLUMNS FROM wa_history_sync')->fetchAll(PDO::FETCH_COLUMN) ?: []);
        foreach ([
            'ask_phone' => 'TINYINT(1) NOT NULL DEFAULT 1',
            'round' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'pending_json' => 'MEDIUMTEXT NULL',
            'wait_until' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'phone_requests' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'phone_note' => 'VARCHAR(255) NULL',
        ] as $col => $def) {
            if (!in_array($col, $have, true)) {
                db()->exec("ALTER TABLE wa_history_sync ADD COLUMN `$col` $def");
            }
        }
    } catch (Throwable $e) {
        error_log('[WA_HIST] tabela: ' . $e->getMessage());
    }
}

/** Rodadas de pedido ao celular por sincronização e quanto esperar a resposta. */
const WA_HIST_PHONE_ROUNDS = 3;
const WA_HIST_PHONE_COUNT = 200;
const WA_HIST_PHONE_WAIT = 60;
const WA_HIST_PHONE_MAX_CHATS = 80;

/**
 * GOWA: o que ele tem guardado já cobre o começo do período? (há mensagem guardada
 * mais antiga que $sinceTs). null = não deu para conferir.
 */
function wa_hist_gowa_covered(string $instanceName, string $chatJid, int $sinceTs): ?bool
{
    $res = wa_gowa_http('GET', '/chat/' . rawurlencode($chatJid) . '/messages',
        ['limit' => 1, 'offset' => 0, 'end_time' => gmdate('Y-m-d\TH:i:s\Z', $sinceTs)], null, wa_gowa_device_id($instanceName), 15);
    if (!wa_gowa_ok($res)) {
        return (int)$res['status'] === 404 ? false : null;
    }
    $r = (array)wa_gowa_results($res);
    return count((array)($r['data'] ?? [])) > 0;
}

/**
 * GOWA: pede ao celular as mensagens mais antigas da conversa (o mesmo que o
 * WhatsApp Web faz ao rolar para cima). A resposta chega sozinha no GOWA.
 * @return string 'ok' | 'sem_recurso' (GOWA antigo) | 'sem_ancora' | 'erro: ...'
 */
function wa_hist_gowa_request(string $instanceName, string $chatJid): string
{
    $res = wa_gowa_http('POST', '/chat/' . rawurlencode($chatJid) . '/history', [], ['count' => WA_HIST_PHONE_COUNT], wa_gowa_device_id($instanceName), 20);
    if (wa_gowa_ok($res)) {
        return 'ok';
    }
    $st = (int)$res['status'];
    if ($st === 404 || $st === 405) {
        // Sem resposta do GOWA em JSON = rota inexistente (GOWA anterior à 9.12);
        // com código do GOWA = conversa que ele não conhece
        return wa_gowa_error_code($res) === '' ? 'sem_recurso' : 'sem_ancora';
    }
    if ($st === 400) {
        return 'sem_ancora';
    }
    return 'erro: ' . wa_gowa_error_text($res);
}

/**
 * O número pode trazer mensagens antigas? '' = pode; senão o motivo.
 * Por enquanto só GOWA (os outros provedores entram depois de conferidos).
 */
function wa_hist_unsupported_reason(string $instanceName): string
{
    $prov = function_exists('wa_instance_provider') ? wa_instance_provider($instanceName) : (function_exists('wa_provider') ? wa_provider() : '');
    if ($prov === 'gowa') {
        return '';
    }
    if ($prov === 'cloud') {
        return 'A API oficial não traz o histórico antigo do celular: só as mensagens a partir da conexão.';
    }
    return 'Trazer mensagens dos últimos dias ainda não está disponível para a integração deste número (' . (function_exists('wa_provider_label') ? wa_provider_label($prov) : $prov) . ').';
}

/** WhatsApps que o usuário pode usar aqui (os mesmos que ele vê no Chat ao Vivo). */
function wa_hist_user_instances(int $userId): array
{
    $names = whatsapp_user_instance_names($userId);
    $out = [];
    foreach (whatsapp_list_all_instances() as $r) {
        if (in_array((string)$r['instance_name'], $names, true)) {
            $out[(string)$r['instance_name']] = $r;
        }
    }
    return $out;
}

/**
 * Nome do WhatsApp igual ao do Chat ao Vivo (apelido → usuários vinculados → nome técnico),
 * com o nome técnico e o número para não confundir um com outro.
 */
function wa_hist_label(string $instanceName, ?array $row): string
{
    $row = $row ?? [];
    $label = trim((string)($row['display_name'] ?? ''));
    if ($label === '') {
        $label = trim((string)($row['linked_user_names'] ?? ''));
    }
    if ($label === '') {
        $label = trim((string)($row['user_name'] ?? ''));
    }
    $parts = [];
    if ($label !== '' && $label !== $instanceName) {
        $parts[] = $instanceName;
    }
    $num = (string)preg_replace('/\D+/', '', (string)($row['owner_number'] ?? ''));
    if ($num !== '') {
        $parts[] = '+' . $num;
    }
    return ($label !== '' ? $label : $instanceName) . ($parts ? ' (' . implode(' · ', $parts) . ')' : '');
}

/** Número ou JID digitado -> JIDs para procurar na API (variantes do 9º dígito e LIDs conhecidos). */
function wa_hist_jid_candidates(string $input): array
{
    $s = trim($input);
    if ($s === '') {
        return [];
    }
    if (str_contains($s, '@g.us') || str_contains($s, '@lid')) {
        return [$s];
    }
    $digits = (string)preg_replace('/\D+/', '', (string)preg_replace('/@.*$/', '', $s));
    if ($digits === '') {
        return [];
    }
    if (strlen($digits) === 10 || strlen($digits) === 11) {
        $digits = '55' . $digits;
    }
    $out = [];
    foreach (function_exists('wa_gowa_br_variants') ? wa_gowa_br_variants($digits) : [$digits] as $v) {
        $out[] = $v . '@s.whatsapp.net';
    }
    foreach ($out as $pn) {
        foreach (chat_lid_for_pn($pn) as $lid) {
            $out[] = $lid;
        }
    }
    return array_values(array_unique($out));
}

/**
 * Últimas mensagens de uma conversa na API do WhatsApp, resumidas para a tela.
 * $err recebe o erro da API ('' = respondeu).
 */
function wa_hist_peek_one(WhatsAppApi $api, string $instanceName, string $jid, int $limit, string &$err = ''): array
{
    $err = '';
    $res = $api->request('POST', '/chat/findMessages/' . rawurlencode($instanceName), [], [
        'where' => ['key' => ['remoteJid' => $jid]], 'page' => 1, 'offset' => $limit,
    ], 20);
    $code = (int)($res['status'] ?? 0);
    if ($code < 200 || $code >= 300) {
        $j = $res['json'] ?? null;
        $m = is_array($j) ? ($j['response']['message'] ?? '') : '';
        $err = 'A API do WhatsApp respondeu HTTP ' . $code . ($m !== '' && $m !== [] ? ': ' . (is_array($m) ? implode(' ', array_map('strval', $m)) : (string)$m) : '');
        return [];
    }
    $items = [];
    foreach (chat_wa_records($res['json'] ?? null) as $rec) {
        $key = (array)($rec['key'] ?? []);
        $msg = (array)($rec['message'] ?? []);
        $text = (string)($msg['conversation'] ?? ($msg['extendedTextMessage']['text'] ?? ''));
        if ($text === '') {
            foreach (['imageMessage' => '[Imagem]', 'videoMessage' => '[Vídeo]', 'audioMessage' => '[Áudio]', 'documentMessage' => '[Documento]', 'stickerMessage' => '[Sticker]'] as $k => $ph) {
                if (isset($msg[$k])) {
                    $text = (string)($msg[$k]['caption'] ?? '') ?: $ph;
                    break;
                }
            }
        }
        $items[] = ['id' => (string)($key['id'] ?? ''), 'ts' => chat_wa_record_ts($rec), 'from_me' => !empty($key['fromMe']), 'text' => mb_substr($text, 0, 120)];
    }
    return $items;
}

/**
 * Conferir uma conversa: últimas mensagens que a API do WhatsApp (GOWA) tem guardadas
 * e as que o sistema tem, para ver onde está a diferença.
 * @return array{ok:bool, error:string, api_jid:string, conv_jid:string, api:array, system:array}
 */
function wa_hist_peek(string $instanceName, string $input, int $limit = 15): array
{
    $out = ['ok' => false, 'error' => '', 'api_jid' => '', 'conv_jid' => '', 'api' => [], 'system' => []];
    $cands = wa_hist_jid_candidates($input);
    if (!$cands) {
        $out['error'] = 'Digite o número com DDD (ex.: 17 99119-0528).';
        return $out;
    }
    $api = new WhatsAppApi((string)wa_api_base_url(), (string)wa_api_key(), $instanceName);
    $firstErr = '';
    foreach ($cands as $jid) {
        $err = '';
        $items = wa_hist_peek_one($api, $instanceName, $jid, $limit, $err);
        if ($err !== '') {
            $firstErr = $firstErr !== '' ? $firstErr : $err;
            continue;
        }
        if ($out['api_jid'] === '' || $items) {
            $out['api_jid'] = $jid;
        }
        if ($items) {
            $out['api'] = $items;
            break;
        }
    }
    // GOWA sem nada pelo número: a conversa pode estar guardada com outro id (LID).
    // Procura pelo nome do contato na lista de conversas do GOWA.
    if (!$out['api'] && function_exists('wa_instance_provider') && wa_instance_provider($instanceName) === 'gowa' && !str_contains($cands[0], '@g.us')) {
        try {
            $stN = db()->prepare("SELECT COALESCE(NULLIF(custom_name, ''), contact_name) FROM chat_contacts WHERE remote_jid = ? LIMIT 1");
            $stN->execute([chat_store_normalize_jid($cands[0])]);
            $cName = trim((string)($stN->fetchColumn() ?: ''));
        } catch (Throwable $e) {
            $cName = '';
        }
        if ($cName !== '' && !ctype_digit($cName)) {
            $sr = wa_gowa_http('GET', '/chats', ['limit' => 5, 'offset' => 0, 'search' => $cName], null, wa_gowa_device_id($instanceName), 15);
            $found = wa_gowa_ok($sr) ? (array)(((array)wa_gowa_results($sr))['data'] ?? []) : [];
            foreach ($found as $c) {
                $alt = (string)($c['jid'] ?? '');
                if ($alt === '' || in_array($alt, $cands, true) || str_ends_with($alt, '@g.us')) {
                    continue;
                }
                $p2 = wa_hist_peek_one($api, $instanceName, $alt, $limit);
                if ($p2) {
                    if (str_ends_with($alt, '@lid')) {
                        chat_lid_remember($alt, chat_store_normalize_jid($cands[0]));
                    }
                    $out['api_jid'] = $alt;
                    $out['api'] = $p2;
                    $out['found_by_name'] = $cName;
                    break;
                }
            }
        }
    }
    if ($out['api_jid'] === '' && $firstErr !== '') {
        $out['error'] = $firstErr;
        return $out;
    }
    usort($out['api'], static fn($a, $b) => $b['ts'] <=> $a['ts']);
    $out['conv_jid'] = wa_hist_conversation_jid($out['api_jid'] !== '' ? $out['api_jid'] : $cands[0], $instanceName);
    $st = db()->prepare('SELECT external_message_id, message_timestamp, from_me, message_text FROM chat_messages
                         WHERE remote_jid = ? AND (instance_name = ? OR instance_name IS NULL) ORDER BY message_timestamp DESC, id DESC LIMIT ' . max(1, $limit));
    $st->execute([$out['conv_jid'], $instanceName]);
    $have = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $have[(string)$r['external_message_id']] = true;
        $out['system'][] = ['id' => (string)$r['external_message_id'], 'ts' => (int)$r['message_timestamp'], 'from_me' => (int)$r['from_me'] === 1, 'text' => mb_substr((string)$r['message_text'], 0, 120)];
    }
    // Mensagem da API que o sistema não tem (procura pelo id em toda a tabela)
    $chk = db()->prepare('SELECT 1 FROM chat_messages WHERE external_message_id = ? LIMIT 1');
    foreach ($out['api'] as &$m) {
        if ($m['id'] === '') {
            $m['in_system'] = false;
            continue;
        }
        if (!isset($have[$m['id']])) {
            $chk->execute([$m['id']]);
            $have[$m['id']] = (bool)$chk->fetchColumn();
        }
        $m['in_system'] = $have[$m['id']];
    }
    unset($m);
    $out['ok'] = true;
    return $out;
}

/**
 * GOWA: situação do número para o "Conferir" (versão do GOWA, conexão do aparelho e
 * quantas conversas ele tem guardadas), com um veredito em português.
 */
function wa_hist_gowa_diag(string $instanceName): array
{
    $d = ['version' => '', 'old' => false, 'device_id' => wa_gowa_device_id($instanceName), 'state' => '', 'jid' => '', 'exists' => null,
        'chats_total' => null, 'recent' => [], 'verdict' => ''];
    try {
        $info = wa_gowa_http('GET', '/app/info', [], null, null, 8);
        if (wa_gowa_ok($info)) {
            $d['version'] = (string)(((array)wa_gowa_results($info))['version'] ?? '');
            $d['old'] = $d['version'] !== '' && version_compare(ltrim($d['version'], 'vV'), '9.12.0', '<');
        }
        $st = wa_gowa_device_state($instanceName, 8);
        $d['state'] = (string)$st['state'];
        $d['jid'] = (string)$st['jid'];
        $d['exists'] = (bool)$st['exists'];
        $res = wa_gowa_http('GET', '/chats', ['limit' => 5, 'offset' => 0], null, $d['device_id'], 15);
        if (wa_gowa_ok($res)) {
            $r = (array)wa_gowa_results($res);
            $list = is_array($r['data'] ?? null) ? $r['data'] : [];
            $d['chats_total'] = (int)($r['pagination']['total'] ?? count($list));
            foreach ($list as $c) {
                if (is_array($c)) {
                    $d['recent'][] = ['name' => (string)($c['name'] ?? ''), 'jid' => (string)($c['jid'] ?? ''), 'ts' => wa_hist_ts($c['last_message_time'] ?? '')];
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[WA_HIST] diag: ' . $e->getMessage());
    }
    if ($d['exists'] === false) {
        $d['verdict'] = 'O GOWA não tem o aparelho "' . $d['device_id'] . '" ligado a este WhatsApp. Reconecte o número pelo QR Code em Configurações → WhatsApp.';
    } elseif ($d['state'] !== 'open') {
        $d['verdict'] = 'Este número não está conectado no GOWA agora (situação: ' . ($d['state'] !== '' ? $d['state'] : 'desconhecida') . '). Sem conexão, nada chega ao GOWA.';
    } elseif ($d['chats_total'] === 0) {
        $d['verdict'] = 'O GOWA está conectado, mas não tem NENHUMA conversa guardada para este número. Isso acontece depois de desconectar e conectar de novo pelo QR Code: '
            . 'o GOWA começa vazio e só recebe o histórico que o celular manda ao conectar.'
            . ($d['old'] ? ' A versão do GOWA (' . $d['version'] . ') é anterior à 9.12, que corrigiu justamente a leitura das conversas depois de conectar: atualize o GOWA.' : '');
    } elseif ($d['old']) {
        $d['verdict'] = 'A versão do GOWA (' . $d['version'] . ') é anterior à 9.12: ela pode guardar as conversas separadas depois de reconectar e não tem o pedido de histórico ao celular. Atualize o GOWA.';
    }
    return $d;
}

function wa_hist_get(int $id): ?array
{
    wa_hist_ensure_schema();
    $st = db()->prepare('SELECT * FROM wa_history_sync WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Últimas sincronizações (de um número ou de todos). */
function wa_hist_list(string $instanceName = '', int $limit = 10): array
{
    wa_hist_ensure_schema();
    try {
        if ($instanceName !== '') {
            $st = db()->prepare('SELECT * FROM wa_history_sync WHERE instance_name = ? ORDER BY id DESC LIMIT ' . max(1, $limit));
            $st->execute([$instanceName]);
        } else {
            $st = db()->query('SELECT * FROM wa_history_sync ORDER BY id DESC LIMIT ' . max(1, $limit));
        }
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/** Sincronização em andamento do número (ou null). */
function wa_hist_running(string $instanceName): ?array
{
    wa_hist_ensure_schema();
    $st = db()->prepare("SELECT * FROM wa_history_sync WHERE instance_name = ? AND status = 'rodando' ORDER BY id DESC LIMIT 1");
    $st->execute([$instanceName]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Começa uma sincronização (ou devolve a que já está rodando para o número).
 * @return array{ok:bool, id:int, error:string, reused:bool}
 */
function wa_hist_start(string $instanceName, int $days, bool $includeGroups, int $userId, bool $askPhone = true, string $onlyChatJid = ''): array
{
    wa_hist_ensure_schema();
    $instanceName = trim($instanceName);
    $known = array_map(static fn($r) => (string)$r['instance_name'], whatsapp_list_all_instances());
    if ($instanceName === '' || !in_array($instanceName, $known, true)) {
        return ['ok' => false, 'id' => 0, 'error' => 'WhatsApp não encontrado.', 'reused' => false];
    }
    $why = wa_hist_unsupported_reason($instanceName);
    if ($why !== '') {
        return ['ok' => false, 'id' => 0, 'error' => $why, 'reused' => false];
    }
    $run = wa_hist_running($instanceName);
    if ($run !== null) {
        return ['ok' => true, 'id' => (int)$run['id'], 'error' => '', 'reused' => true];
    }
    if (!in_array($days, WA_HIST_DAY_OPTIONS, true)) {
        $days = 7;
    }
    $now = time();
    db()->prepare("INSERT INTO wa_history_sync (instance_name, provider, days, since_ts, include_groups, ask_phone, status, created_by, created_at, updated_at)
                   VALUES (?, ?, ?, ?, ?, ?, 'rodando', ?, ?, ?)")
        ->execute([$instanceName, function_exists('wa_instance_provider') ? wa_instance_provider($instanceName) : '', $days, $now - $days * 86400,
            $includeGroups ? 1 : 0, $askPhone ? 1 : 0, $userId > 0 ? $userId : null, $now, $now]);
    $newId = (int)db()->lastInsertId();
    if ($onlyChatJid !== '') {
        // Só uma conversa (botão "Trazer esta conversa" do Conferir): não lista as outras
        $chat = [['jid' => $onlyChatJid, 'name' => '', 'ts' => 0, 'group' => str_ends_with($onlyChatJid, '@g.us') ? 1 : 0]];
        db()->prepare('UPDATE wa_history_sync SET chats_json = ?, chats_total = 1 WHERE id = ?')->execute([json_encode($chat), $newId]);
    }
    return ['ok' => true, 'id' => $newId, 'error' => '', 'reused' => false];
}

function wa_hist_cancel(int $id): void
{
    wa_hist_ensure_schema();
    db()->prepare("UPDATE wa_history_sync SET status = 'cancelada', finished_at = ?, updated_at = ? WHERE id = ? AND status = 'rodando'")
        ->execute([time(), time(), $id]);
}

/** Data/hora (unix) de um campo de conversa/mensagem: número, ISO ou vazio (0). */
function wa_hist_ts($v): int
{
    if (is_array($v)) {
        $v = $v['low'] ?? 0;
    }
    if (is_numeric($v)) {
        $n = (int)$v;
        return $n > 20000000000 ? (int)($n / 1000) : $n;
    }
    $s = trim((string)$v);
    return $s === '' ? 0 : ((int)strtotime($s) ?: 0);
}

/**
 * Conversas do número com movimento desde $sinceTs (mais recentes primeiro).
 * @return array{ok:bool, chats:array, error:string}
 */
function wa_hist_list_chats(string $instanceName, int $sinceTs, bool $includeGroups): array
{
    $api = new WhatsAppApi((string)wa_api_base_url(), (string)wa_api_key(), $instanceName);
    $res = $api->request('POST', '/chat/findChats/' . rawurlencode($instanceName), [], new stdClass(), 60);
    $st = (int)($res['status'] ?? 0);
    if ($st < 200 || $st >= 300) {
        $j = $res['json'] ?? null;
        $msg = is_array($j) ? (string)($j['response']['message'] ?? ($j['message'] ?? ($j['error'] ?? ''))) : '';
        if (is_array($msg)) {
            $msg = implode(' ', array_map('strval', $msg));
        }
        return ['ok' => false, 'chats' => [], 'error' => 'Não foi possível listar as conversas (HTTP ' . $st . ')' . ($msg !== '' ? ': ' . mb_substr((string)$msg, 0, 180) : '')];
    }
    $list = $res['json'] ?? [];
    if (is_array($list) && !isset($list[0])) {
        $list = $list['data'] ?? ($list['chats'] ?? []);
    }
    $out = [];
    $seen = [];
    foreach (is_array($list) ? $list : [] as $c) {
        if (!is_array($c)) {
            continue;
        }
        $jid = (string)($c['remoteJid'] ?? ($c['id'] ?? ($c['jid'] ?? '')));
        if ($jid === '' || !str_contains($jid, '@') || isset($seen[$jid])) {
            continue;
        }
        if (str_contains($jid, '@broadcast') || str_starts_with($jid, 'status@') || str_contains($jid, '@newsletter')) {
            continue;
        }
        $isGroup = str_ends_with($jid, '@g.us');
        if ($isGroup && !$includeGroups) {
            continue;
        }
        $ts = wa_hist_ts($c['updatedAt'] ?? ($c['lastMessage']['messageTimestamp'] ?? ($c['messageTimestamp'] ?? '')));
        // Sem data: entra (a conferência de cada mensagem descarta as antigas)
        if ($ts > 0 && $ts < $sinceTs) {
            continue;
        }
        $seen[$jid] = true;
        $out[] = ['jid' => $jid, 'name' => (string)($c['pushName'] ?? ($c['name'] ?? ($c['subject'] ?? ''))), 'ts' => $ts, 'group' => $isGroup ? 1 : 0];
    }
    usort($out, static fn($a, $b) => $b['ts'] <=> $a['ts']);
    return ['ok' => true, 'chats' => $out, 'error' => ''];
}

/** Conversa no sistema para o JID da API (LID vira o número quando já é conhecido). */
function wa_hist_conversation_jid(string $apiJid, string $instanceName): string
{
    if (str_ends_with($apiJid, '@lid')) {
        $pn = chat_lid_lookup($apiJid);
        if ($pn === '') {
            $pn = chat_lid_resolve_via_api($apiJid, $instanceName);
        }
        if ($pn !== '') {
            return chat_store_normalize_jid($pn);
        }
    }
    return chat_store_normalize_jid($apiJid);
}

/**
 * Processa a sincronização por até $budgetSeconds (uma página por vez, o estado
 * fica gravado depois de cada página). Duas chamadas ao mesmo tempo não brigam.
 */
function wa_hist_step(int $id, int $budgetSeconds = 20): ?array
{
    wa_hist_ensure_schema();
    $job = wa_hist_get($id);
    if ($job === null || $job['status'] !== 'rodando') {
        return $job;
    }
    $lockName = 'ml_wa_hist_' . $id;
    $st = db()->prepare('SELECT GET_LOCK(?, 0)');
    $st->execute([$lockName]);
    if ((int)$st->fetchColumn() !== 1) {
        return $job; // outra parte já está rodando
    }
    $t0 = time();
    $GLOBALS['CHAT_IMPORT_HISTORY'] = true;
    try {
        $job = wa_hist_get($id) ?? $job;
        if ($job['status'] !== 'rodando' || (int)($job['wait_until'] ?? 0) > time()) {
            return $job; // parada, ou esperando o celular mandar o histórico pedido
        }
        $inst = (string)$job['instance_name'];
        $since = (int)$job['since_ts'];
        $save = static function (array $fields) use ($id): void {
            $fields['updated_at'] = time();
            $sets = [];
            $vals = [];
            foreach ($fields as $k => $v) {
                $sets[] = "`$k` = ?";
                $vals[] = $v;
            }
            $vals[] = $id;
            db()->prepare('UPDATE wa_history_sync SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
        };

        if ($job['chats_json'] === null) {
            $why = wa_hist_unsupported_reason($inst);
            $lc = $why === '' ? wa_hist_list_chats($inst, $since, !empty($job['include_groups'])) : ['ok' => false, 'chats' => [], 'error' => $why];
            if (!$lc['ok']) {
                $save(['status' => 'erro', 'last_error' => mb_substr($lc['error'], 0, 255), 'finished_at' => time()]);
                return wa_hist_get($id);
            }
            $save(['chats_json' => json_encode($lc['chats'], JSON_UNESCAPED_UNICODE), 'chats_total' => count($lc['chats']), 'chat_pos' => 0, 'page' => 1]);
            $job = wa_hist_get($id) ?? $job;
        }

        $chats = json_decode((string)$job['chats_json'], true) ?: [];
        $pos = (int)$job['chat_pos'];
        $page = max(1, (int)$job['page']);
        $imported = (int)$job['imported'];
        $existing = (int)$job['existing'];
        $failed = (int)$job['failed_chats'];
        $lastError = $job['last_error'];
        $api = new WhatsAppApi((string)wa_api_base_url(), (string)wa_api_key(), $inst);
        $markRead = db()->prepare('UPDATE chat_messages SET is_read = 1 WHERE id = ?');
        $sinceIso = gmdate('Y-m-d\TH:i:s\Z', $since);
        $round = (int)($job['round'] ?? 0);
        $pending = json_decode((string)($job['pending_json'] ?? ''), true) ?: [];
        $askPhone = !empty($job['ask_phone']) && $round < WA_HIST_PHONE_ROUNDS;
        $phoneRequests = (int)($job['phone_requests'] ?? 0);
        $phoneNote = $job['phone_note'] ?? null;
        $phoneDisabled = false;
        $provFor = static function (bool $group) use ($inst): string {
            if ($group && function_exists('wa_groups_provider')) {
                return wa_groups_provider();
            }
            return function_exists('wa_instance_provider') ? wa_instance_provider($inst) : '';
        };

        while ($pos < count($chats) && (time() - $t0) < $budgetSeconds) {
            $chat = (array)$chats[$pos];
            $apiJid = (string)($chat['jid'] ?? '');
            $next = true;
            try {
                $convJid = wa_hist_conversation_jid($apiJid, $inst);
                if ($page === 1) {
                    // Conversa aparece na lista com o nome e o tipo certos
                    $name = trim((string)($chat['name'] ?? ''));
                    $num = (string)preg_replace('/@.*$/', '', $convJid);
                    db()->prepare('INSERT IGNORE INTO chat_contacts (remote_jid, instance_name, contact_name, is_group, last_message_timestamp) VALUES (?, ?, ?, ?, ?)')
                        ->execute([$convJid, $inst, $name !== '' && $name !== $num ? $name : $num, !empty($chat['group']) ? 1 : 0, null]);
                }
                $res = $api->request('POST', '/chat/findMessages/' . rawurlencode($inst), [], [
                    'where' => ['key' => ['remoteJid' => $apiJid], 'messageTimestamp' => ['gte' => $sinceIso]],
                    'page' => $page,
                    'offset' => WA_HIST_PAGE_SIZE,
                ], 30);
                $code = (int)($res['status'] ?? 0);
                if ($code < 200 || $code >= 300) {
                    $failed++;
                    $lastError = mb_substr('Conversa ' . $apiJid . ': HTTP ' . $code, 0, 255);
                } else {
                    $recs = chat_wa_records($res['json'] ?? null);
                    $inRange = 0;
                    foreach ($recs as $rec) {
                        if (chat_wa_record_ts($rec) < $since) {
                            continue;
                        }
                        $inRange++;
                        $newId = chat_import_wa_record($rec, $inst, $convJid);
                        if ($newId > 0) {
                            $imported++;
                            $markRead->execute([$newId]);
                        } elseif ($round === 0) {
                            $existing++; // nas releituras a mesma mensagem não conta de novo
                        }
                    }
                    // Mais nova primeiro: página sem nada do período ou incompleta = fim da conversa
                    $next = count($recs) < WA_HIST_PAGE_SIZE || $inRange === 0 || $page >= WA_HIST_MAX_PAGES_PER_CHAT;

                    // Fim da conversa: se o GOWA não tem o começo do período, pede ao celular
                    if ($next && $askPhone && count($pending) < WA_HIST_PHONE_MAX_CHATS && $provFor(!empty($chat['group'])) === 'gowa'
                        && wa_hist_gowa_covered($inst, $apiJid, $since) === false) {
                        $ask = wa_hist_gowa_request($inst, $apiJid);
                        if ($ask === 'ok') {
                            $pending[] = $chat;
                            $phoneRequests++;
                        } elseif ($ask === 'sem_recurso') {
                            $askPhone = false;
                            $phoneDisabled = true;
                            $phoneNote = 'O GOWA deste servidor não tem o pedido de histórico ao celular (precisa da versão 9.12 ou mais nova): veio só o que ele já tinha guardado.';
                        } elseif ($ask !== 'sem_ancora') {
                            $phoneNote = mb_substr('Pedido ao celular: ' . substr($ask, 6), 0, 255);
                        }
                    }
                }
            } catch (Throwable $e) {
                $failed++;
                $lastError = mb_substr('Conversa ' . $apiJid . ': ' . $e->getMessage(), 0, 255);
                error_log('[WA_HIST] ' . $inst . ' ' . $apiJid . ': ' . $e->getMessage());
            }
            if ($next) {
                $pos++;
                $page = 1;
            } else {
                $page++;
            }
            $save(['chat_pos' => $pos, 'page' => $page, 'imported' => $imported, 'existing' => $existing, 'failed_chats' => $failed, 'last_error' => $lastError,
                'pending_json' => $pending ? json_encode($pending, JSON_UNESCAPED_UNICODE) : null, 'phone_requests' => $phoneRequests,
                'phone_note' => $phoneNote, 'ask_phone' => $phoneDisabled ? 0 : (int)!empty($job['ask_phone'])]);
        }

        if ($pos >= count($chats) && $pending) {
            // Próxima rodada: espera o celular responder e relê só as conversas pedidas
            $save(['chats_json' => json_encode($pending, JSON_UNESCAPED_UNICODE), 'chats_total' => count($pending), 'chat_pos' => 0, 'page' => 1,
                'round' => $round + 1, 'pending_json' => null, 'wait_until' => time() + WA_HIST_PHONE_WAIT]);
            return wa_hist_get($id);
        }

        if ($pos >= count($chats)) {
            $save(['status' => 'concluida', 'finished_at' => time()]);
            if (function_exists('wa_event_log')) {
                wa_event_log('info', 'processamento', 'historico_sincronizado', [
                    'instance' => $inst,
                    'summary' => 'Mensagens dos últimos ' . (int)$job['days'] . ' dia(s): ' . $imported . ' trazida(s), ' . $existing . ' já estavam no sistema, '
                        . (int)$job['chats_total'] . ' conversa(s) na última rodada' . ($phoneRequests > 0 ? ', ' . $phoneRequests . ' pedido(s) ao celular' : '')
                        . ($failed > 0 ? ', ' . $failed . ' com erro' : ''),
                ]);
            }
            try {
                audit_log('sync', 'wa_history_sync', (string)$id, null, ['instance' => $inst, 'dias' => (int)$job['days'], 'trazidas' => $imported, 'ja_existiam' => $existing, 'erros' => $failed]);
            } catch (Throwable $e) {
            }
        }
        return wa_hist_get($id);
    } finally {
        unset($GLOBALS['CHAT_IMPORT_HISTORY']);
        db()->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
    }
}

/** Cron: continua as sincronizações abertas (tela fechada). Para as paradas há 2 h. */
function wa_hist_tick(int $budgetSeconds = 25): int
{
    wa_hist_ensure_schema();
    try {
        db()->prepare("UPDATE wa_history_sync SET status = 'erro', last_error = 'Parou sem terminar (sem resposta por 2 horas).', finished_at = ?
                       WHERE status = 'rodando' AND updated_at < ?")->execute([time(), time() - 7200]);
        $ids = db()->query("SELECT id FROM wa_history_sync WHERE status = 'rodando' ORDER BY id ASC LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        return 0;
    }
    $t0 = time();
    $n = 0;
    foreach ($ids as $id) {
        $left = $budgetSeconds - (time() - $t0);
        if ($left < 3) {
            break;
        }
        wa_hist_step((int)$id, $left);
        $n++;
    }
    return $n;
}

/** Dados para a tela (JSON do andamento). */
function wa_hist_view(array $job): array
{
    $total = (int)$job['chats_total'];
    $pos = min((int)$job['chat_pos'], $total);
    return [
        'id' => (int)$job['id'],
        'status' => (string)$job['status'],
        'listed' => $job['chats_json'] !== null,
        'total' => $total,
        'pos' => $pos,
        'percent' => $job['status'] === 'concluida' ? 100 : ($total > 0 ? (int)floor($pos * 100 / $total) : 0),
        'imported' => (int)$job['imported'],
        'existing' => (int)$job['existing'],
        'failed' => (int)$job['failed_chats'],
        'error' => (string)($job['last_error'] ?? ''),
        'days' => (int)$job['days'],
        'round' => (int)($job['round'] ?? 0),
        'wait' => $job['status'] === 'rodando' ? max(0, (int)($job['wait_until'] ?? 0) - time()) : 0,
        'phone_requests' => (int)($job['phone_requests'] ?? 0),
        'phone_note' => (string)($job['phone_note'] ?? ''),
        'instance' => (string)$job['instance_name'],
    ];
}
