<?php

declare(strict_types=1);

/**
 * Trazer mensagens dos últimos dias (Configurações → WhatsApp → números → "📥 Trazer mensagens").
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
    } catch (Throwable $e) {
        error_log('[WA_HIST] tabela: ' . $e->getMessage());
    }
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
function wa_hist_start(string $instanceName, int $days, bool $includeGroups, int $userId): array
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
    db()->prepare("INSERT INTO wa_history_sync (instance_name, provider, days, since_ts, include_groups, status, created_by, created_at, updated_at)
                   VALUES (?, ?, ?, ?, ?, 'rodando', ?, ?, ?)")
        ->execute([$instanceName, function_exists('wa_instance_provider') ? wa_instance_provider($instanceName) : '', $days, $now - $days * 86400,
            $includeGroups ? 1 : 0, $userId > 0 ? $userId : null, $now, $now]);
    return ['ok' => true, 'id' => (int)db()->lastInsertId(), 'error' => '', 'reused' => false];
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
        if ($job['status'] !== 'rodando') {
            return $job;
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
                        } else {
                            $existing++;
                        }
                    }
                    // Mais nova primeiro: página sem nada do período ou incompleta = fim da conversa
                    $next = count($recs) < WA_HIST_PAGE_SIZE || $inRange === 0 || $page >= WA_HIST_MAX_PAGES_PER_CHAT;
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
            $save(['chat_pos' => $pos, 'page' => $page, 'imported' => $imported, 'existing' => $existing, 'failed_chats' => $failed, 'last_error' => $lastError]);
        }

        if ($pos >= count($chats)) {
            $save(['status' => 'concluida', 'finished_at' => time()]);
            if (function_exists('wa_event_log')) {
                wa_event_log('info', 'processamento', 'historico_sincronizado', [
                    'instance' => $inst,
                    'summary' => 'Mensagens dos últimos ' . (int)$job['days'] . ' dia(s): ' . $imported . ' trazida(s), ' . $existing . ' já estavam no sistema, '
                        . count($chats) . ' conversa(s)' . ($failed > 0 ? ', ' . $failed . ' com erro' : ''),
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
    ];
}
