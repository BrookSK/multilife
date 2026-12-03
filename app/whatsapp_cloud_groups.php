<?php

declare(strict_types=1);

/**
 * API oficial: GRUPO LÓGICO feito de vários grupos da Meta ("partes").
 *
 * Grupo da Cloud API tem no máximo 8 participantes. Para 80 profissionais da
 * mesma especialidade/cidade/zona o sistema cria 10 grupos na Meta, mas no
 * sistema continua existindo UM grupo só:
 *  - o JID do grupo no sistema é o da parte principal (parte 1), gravado como
 *    sempre em whatsapp_groups / chat_groups / chat_messages;
 *  - as outras partes ficam só em wa_cloud_group_shards (não entram em
 *    whatsapp_groups/chat_groups e somem da lista de grupos da sincronização);
 *  - mensagem enviada ao grupo sai para todas as partes (wa_cgl_fanout); o id
 *    da mensagem no sistema é o da parte principal e cada cópia fica ligada a
 *    ele em wa_cloud_shard_messages (reação/resposta numa parte conta para a
 *    mensagem do sistema: Lista de Espera, citação etc.);
 *  - mensagem recebida em qualquer parte aparece no chat do grupo principal;
 *  - convite (manual, automático ou da captação) vai para a primeira parte com
 *    vaga; sem vaga, o sistema cria a próxima parte ("<nome> · parte N").
 *
 * Vagas = quem está na parte + convites ainda sem resposta enviados nas últimas
 * cloud.invite_hold_hours horas (padrão 72). Máximo por parte:
 * cloud.group_max_participants (padrão 8, sem contar o número da empresa).
 */

/** Não repete convite para a mesma pessoa antes disso (dias). */
const WA_CGL_REINVITE_DAYS = 30;
/** Lista de participantes de cada parte lida na Meta no máximo 1 vez a cada X s. */
const WA_CGL_REFRESH_SECONDS = 60;
/** Convites automáticos: máximo por rodada e intervalo entre rodadas. */
const WA_CGL_AUTO_PER_RUN = 50;
const WA_CGL_AUTO_EVERY_SECONDS = 1800;

/** Pausa entre chamadas à Meta (limite por segundo). Sem pausa com o transporte de teste. */
function wa_cgl_pace(int $microseconds): void
{
    if (!isset($GLOBALS['WA_CLOUD_HTTP_MOCK'])) {
        usleep($microseconds);
    }
}

/** Dá mais tempo ao PHP sem nunca reduzir (job sem limite continua sem limite). */
function wa_cgl_extend_time(int $seconds): void
{
    $cur = (int)ini_get('max_execution_time');
    if ($cur > 0) {
        @set_time_limit(max($cur, $seconds));
    }
}

// ---------------------------------------------------------------------------
// Configuração
// ---------------------------------------------------------------------------

function wa_cloud_group_max(): int
{
    $v = (int)wa_cloud_setting('group_max_participants', (string)WA_CLOUD_GROUP_MAX_PARTICIPANTS);
    return max(1, min(WA_CLOUD_GROUP_MAX_PARTICIPANTS, $v > 0 ? $v : WA_CLOUD_GROUP_MAX_PARTICIPANTS));
}

function wa_cloud_invite_hold_hours(): int
{
    $v = (int)wa_cloud_setting('invite_hold_hours', '72');
    return max(1, min(720, $v > 0 ? $v : 72));
}

function wa_cloud_auto_invite_enabled(): bool
{
    return wa_cloud_setting('auto_invite', '0') === '1';
}

function wa_cloud_auto_invite_daily_limit(): int
{
    $v = (int)wa_cloud_setting('auto_invite_daily_limit', '200');
    return max(1, min(5000, $v > 0 ? $v : 200));
}

/** Convidar também a equipe (gestores de captação)? Padrão: não (a equipe acompanha pelo chat do sistema). */
function wa_cloud_invite_team(): bool
{
    return wa_cloud_setting('invite_team', '0') === '1';
}

// ---------------------------------------------------------------------------
// Partes do grupo
// ---------------------------------------------------------------------------

/** Chave da pessoa: telefone normalizado (9º dígito) ou "u:<BSUID>" para quem só tem nome de usuário. */
function wa_cgl_key(string $jidOrPhone): string
{
    $local = trim((string)preg_replace('/[:@].*$/', '', trim($jidOrPhone)));
    if ($local === '') {
        return '';
    }
    if (preg_match('/[A-Za-z]/', $local)) {
        return 'u:' . $local;
    }
    return dispatch_member_key($local);
}

/** Grupo principal (JID do sistema, sem @g.us) de qualquer parte. */
function wa_cgl_primary_of(string $groupJid): string
{
    $gid = wa_cg_group_id($groupJid);
    if ($gid === '') {
        return '';
    }
    try {
        $st = db()->prepare('SELECT primary_group_id FROM wa_cloud_group_shards WHERE group_id = ? LIMIT 1');
        $st->execute([$gid]);
        $p = (string)($st->fetchColumn() ?: '');
        return $p !== '' ? $p : $gid;
    } catch (Throwable $e) {
        return $gid;
    }
}

/**
 * Partes do grupo lógico, a principal primeiro.
 * @return array<int, array{group_id:string, position:int, subject:string, invite_link:string, fetched_at:int}>
 */
function wa_cgl_parts(string $primaryId): array
{
    $primaryId = wa_cg_group_id($primaryId);
    $out = [];
    try {
        $st = db()->prepare('SELECT group_id, position, subject, invite_link, fetched_at FROM wa_cloud_group_shards WHERE primary_group_id = ? ORDER BY position, created_at');
        $st->execute([$primaryId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['group_id' => (string)$r['group_id'], 'position' => (int)$r['position'], 'subject' => (string)($r['subject'] ?? ''),
                'invite_link' => (string)($r['invite_link'] ?? ''), 'fetched_at' => (int)$r['fetched_at']];
        }
    } catch (Throwable $e) {}
    if (!$out || $out[0]['group_id'] !== $primaryId) {
        $out = array_values(array_filter($out, static fn($p) => $p['group_id'] !== $primaryId));
        array_unshift($out, ['group_id' => $primaryId, 'position' => 0, 'subject' => '', 'invite_link' => '', 'fetched_at' => 0]);
    }
    return $out;
}

/** Ids (sem @g.us) de todas as partes; a principal primeiro. */
function wa_cgl_physical_groups(string $groupJid): array
{
    $primary = wa_cgl_primary_of($groupJid);
    return $primary === '' ? [] : array_column(wa_cgl_parts($primary), 'group_id');
}

/** Número da parte (1 = principal) e total de partes do grupo lógico. */
function wa_cgl_part_info(string $groupJid): array
{
    $gid = wa_cg_group_id($groupJid);
    $primary = wa_cgl_primary_of($gid);
    $parts = wa_cgl_parts($primary);
    $n = 1;
    foreach ($parts as $i => $p) {
        if ($p['group_id'] === $gid) {
            $n = $i + 1;
        }
    }
    return ['primary' => $primary, 'part' => $n, 'total' => count($parts), 'is_extra' => $gid !== $primary];
}

/** Ids das partes extras (escondidas da lista de grupos). */
function wa_cgl_extra_part_ids(): array
{
    try {
        return array_fill_keys(db()->query('SELECT group_id FROM wa_cloud_group_shards WHERE group_id <> primary_group_id')->fetchAll(PDO::FETCH_COLUMN), true);
    } catch (Throwable $e) {
        return [];
    }
}

function wa_cgl_register_primary(string $primaryId, string $subject = ''): void
{
    $primaryId = wa_cg_group_id($primaryId);
    if ($primaryId === '') {
        return;
    }
    try {
        db()->prepare('INSERT INTO wa_cloud_group_shards (group_id, primary_group_id, position, subject) VALUES (?, ?, 0, ?)
                       ON DUPLICATE KEY UPDATE subject = COALESCE(NULLIF(VALUES(subject), \'\'), subject)')
            ->execute([$primaryId, $primaryId, mb_substr($subject, 0, 190)]);
    } catch (Throwable $e) {}
}

function wa_cgl_register_part(string $primaryId, string $groupId, int $position, string $subject, string $link): void
{
    $primaryId = wa_cg_group_id($primaryId);
    $groupId = wa_cg_group_id($groupId);
    if ($primaryId === '' || $groupId === '' || $primaryId === $groupId) {
        return;
    }
    wa_cgl_register_primary($primaryId);
    try {
        db()->prepare('INSERT INTO wa_cloud_group_shards (group_id, primary_group_id, position, subject, invite_link) VALUES (?, ?, ?, ?, ?)
                       ON DUPLICATE KEY UPDATE invite_link = COALESCE(NULLIF(VALUES(invite_link), \'\'), invite_link), subject = COALESCE(NULLIF(VALUES(subject), \'\'), subject)')
            ->execute([$groupId, $primaryId, max(1, $position), mb_substr($subject, 0, 190), $link !== '' ? $link : null]);
    } catch (Throwable $e) {
        error_log('[WA_CLOUD_GROUPS] registrar parte: ' . $e->getMessage());
    }
}

/** Nome do grupo lógico (sistema -> parte principal -> Meta). */
function wa_cgl_subject(string $primaryId): string
{
    $primaryId = wa_cg_group_id($primaryId);
    try {
        $st = db()->prepare('SELECT name FROM whatsapp_groups WHERE evolution_group_jid = ? AND name IS NOT NULL AND name <> \'\' LIMIT 1');
        $st->execute([wa_cloud_group_jid($primaryId)]);
        $n = (string)($st->fetchColumn() ?: '');
        if ($n === '') {
            $st = db()->prepare('SELECT subject FROM wa_cloud_group_shards WHERE group_id = ? LIMIT 1');
            $st->execute([$primaryId]);
            $n = (string)($st->fetchColumn() ?: '');
        }
        if ($n !== '') {
            return $n;
        }
    } catch (Throwable $e) {}
    return wa_cg_group_subject($primaryId);
}

/** Nome da parte N (a principal mantém o nome do grupo). */
function wa_cgl_part_subject(string $base, int $position): string
{
    return $position <= 0 ? mb_substr($base, 0, 128) : mb_substr($base, 0, 112) . ' · parte ' . ($position + 1);
}

// ---------------------------------------------------------------------------
// Participantes e vagas
// ---------------------------------------------------------------------------

/** Grava quem está na parte (lista lida na Meta). Quem sumiu da lista passa a "saiu". */
function wa_cgl_apply_members(string $groupId, array $participants): void
{
    $own = wa_cg_own_keys();
    $now = time();
    $present = [];
    foreach ($participants as $p) {
        if (!is_array($p)) continue;
        $jid = (string)($p['id'] ?? ($p['jid'] ?? ''));
        $k = wa_cgl_key($jid);
        if ($k === '' || isset($own[$k]) || ($p['admin'] ?? '') === 'superadmin') {
            continue;
        }
        $present['k' . $k] = ['key' => $k, 'jid' => $jid, 'name' => (string)($p['name'] ?? '')];
    }
    try {
        $up = db()->prepare("INSERT INTO wa_cloud_group_members (group_id, contact_key, jid, name, status, joined_at, updated_at) VALUES (?, ?, ?, ?, 'joined', ?, ?)
                             ON DUPLICATE KEY UPDATE joined_at = IF(status = 'joined', joined_at, VALUES(joined_at)), status = 'joined', jid = VALUES(jid),
                                 name = COALESCE(NULLIF(VALUES(name), ''), name), updated_at = VALUES(updated_at)");
        foreach ($present as $m) {
            $up->execute([$groupId, $m['key'], $m['jid'], $m['name'] !== '' ? mb_substr($m['name'], 0, 190) : null, $now, $now]);
        }
        $st = db()->prepare("SELECT contact_key FROM wa_cloud_group_members WHERE group_id = ? AND status = 'joined'");
        $st->execute([$groupId]);
        $gone = db()->prepare("UPDATE wa_cloud_group_members SET status = 'left', left_at = ?, updated_at = ? WHERE group_id = ? AND contact_key = ?");
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $k) {
            if (!isset($present['k' . (string)$k])) {
                $gone->execute([$now, $now, $groupId, (string)$k]);
            }
        }
        db()->prepare('UPDATE wa_cloud_group_shards SET fetched_at = ? WHERE group_id = ?')->execute([$now, $groupId]);
    } catch (Throwable $e) {
        error_log('[WA_CLOUD_GROUPS] membros: ' . $e->getMessage());
    }
}

/** Lê a parte na Meta e atualiza os membros. Devolve os dados do grupo (wa_cg_group_fetch) ou null. */
function wa_cgl_refresh_part(string $groupId, ?array $row = null): ?array
{
    $info = wa_cg_group_fetch($groupId, $row);
    if ($info === null) {
        return null;
    }
    $primary = wa_cgl_primary_of($groupId);
    if ($primary === $groupId) {
        wa_cgl_register_primary($primary);
    }
    wa_cgl_apply_members($groupId, $info['participants']);
    return $info;
}

/** Atualiza as partes lidas há mais de $maxAge segundos. */
function wa_cgl_sync_members(array $parts, int $maxAge = WA_CGL_REFRESH_SECONDS, string $skip = ''): void
{
    foreach ($parts as $p) {
        if ($p['group_id'] === $skip || ($maxAge > 0 && time() - (int)$p['fetched_at'] < $maxAge)) {
            continue;
        }
        wa_cgl_refresh_part($p['group_id']);
    }
}

/**
 * Situação de cada pessoa no grupo lógico (uma linha por pessoa: a mais relevante).
 * @return array<string, array> chave "k<contact_key>" => linha + position
 */
function wa_cgl_member_index(array $parts): array
{
    $pos = [];
    foreach ($parts as $p) {
        $pos[$p['group_id']] = (int)$p['position'];
    }
    if (!$pos) {
        return [];
    }
    $rank = static fn(array $r): int => ['joined' => 3, 'invited' => 2, 'left' => 1][(string)$r['status']] ?? 0;
    $out = [];
    try {
        $ph = implode(',', array_fill(0, count($pos), '?'));
        $st = db()->prepare("SELECT * FROM wa_cloud_group_members WHERE group_id IN ($ph)");
        $st->execute(array_keys($pos));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['position'] = $pos[(string)$r['group_id']] ?? 0;
            $k = 'k' . (string)$r['contact_key'];
            if (!isset($out[$k]) || $rank($r) > $rank($out[$k])
                || ($rank($r) === $rank($out[$k]) && (int)$r['invited_at'] > (int)$out[$k]['invited_at'])) {
                $out[$k] = $r;
            }
        }
        // Convites enviados antes dos grupos lógicos (tabela antiga): contam como "convidado"
        $st = db()->prepare("SELECT group_id, contact_key, invited_at FROM wa_cloud_group_invites WHERE group_id IN ($ph)");
        $st->execute(array_keys($pos));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = 'k' . (string)$r['contact_key'];
            if (!isset($out[$k])) {
                $out[$k] = ['group_id' => (string)$r['group_id'], 'contact_key' => (string)$r['contact_key'], 'jid' => null, 'name' => null, 'status' => 'invited',
                    'invited_at' => (int)$r['invited_at'], 'invited_by' => 'manual', 'joined_at' => null, 'left_at' => null, 'updated_at' => 0,
                    'position' => $pos[(string)$r['group_id']] ?? 0];
            }
        }
    } catch (Throwable $e) {}
    return $out;
}

/**
 * Ocupação de cada parte: [group_id => ['joined' => n, 'pending' => n]].
 * "pending" = convite sem resposta enviado dentro do prazo de reserva da vaga.
 */
function wa_cgl_occupancy(array $parts): array
{
    $holdSince = time() - wa_cloud_invite_hold_hours() * 3600;
    $occ = [];
    foreach ($parts as $p) {
        $occ[$p['group_id']] = ['joined' => 0, 'pending' => 0];
    }
    try {
        if ($occ) {
            $ph = implode(',', array_fill(0, count($occ), '?'));
            $st = db()->prepare("SELECT group_id, status, invited_at FROM wa_cloud_group_members WHERE group_id IN ($ph) AND status IN ('joined', 'invited')");
            $st->execute(array_keys($occ));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $g = (string)$r['group_id'];
                if ((string)$r['status'] === 'joined') {
                    $occ[$g]['joined']++;
                } elseif ((int)$r['invited_at'] >= $holdSince) {
                    $occ[$g]['pending']++;
                }
            }
        }
    } catch (Throwable $e) {}
    return $occ;
}

/** Participantes do grupo lógico (todas as partes), no formato Evolution, número da empresa primeiro. */
function wa_cgl_union_participants(array $row, string $primaryId): array
{
    $parts = wa_cgl_parts($primaryId);
    $out = [];
    $display = (string)preg_replace('/\D+/', '', (string)($row['cloud_display_phone'] ?? ''));
    if ($display !== '') {
        $out[] = ['id' => $display . '@s.whatsapp.net', 'jid' => $display . '@s.whatsapp.net', 'phoneNumber' => $display . '@s.whatsapp.net', 'admin' => 'superadmin'];
    }
    foreach (wa_cgl_member_index($parts) as $m) {
        if ((string)$m['status'] !== 'joined') {
            continue;
        }
        $jid = (string)($m['jid'] ?? '');
        if ($jid === '') {
            $jid = str_starts_with((string)$m['contact_key'], 'u:') ? substr((string)$m['contact_key'], 2) . '@s.whatsapp.net' : (string)$m['contact_key'] . '@s.whatsapp.net';
        }
        $out[] = ['id' => $jid, 'jid' => $jid, 'phoneNumber' => str_starts_with((string)$m['contact_key'], 'u:') ? null : $jid, 'admin' => null,
            'name' => (string)($m['name'] ?? ''), 'cloudPart' => (int)$m['position'] + 1];
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Criação de parte
// ---------------------------------------------------------------------------

/** Cria a próxima parte do grupo lógico. @return array{ok:bool, error:string, group_id?:string, invite_link?:string, position?:int} */
function wa_cgl_create_part(array $row, string $primaryId, array $parts): array
{
    // Já existe uma parte sendo criada (id ainda não chegou da Meta)? Não cria outra.
    try {
        $st = db()->prepare("SELECT id FROM wa_cloud_group_requests WHERE primary_group_id = ? AND status = 'pending' AND created_at > (NOW() - INTERVAL 10 MINUTE) LIMIT 1");
        $st->execute([$primaryId]);
        if ($st->fetchColumn()) {
            return ['ok' => false, 'error' => 'Uma nova parte do grupo ainda está sendo criada pela Meta: os convites restantes saem na próxima rodada.'];
        }
    } catch (Throwable $e) {}
    $position = 0;
    foreach ($parts as $p) {
        $position = max($position, (int)$p['position']);
    }
    $position++;
    $base = wa_cgl_subject($primaryId);
    $subject = wa_cgl_part_subject($base, $position);
    $descRes = wa_cloud_graph('GET', $primaryId, ['fields' => 'description'], null, 10);
    $desc = wa_cloud_ok($descRes) ? (string)($descRes['json']['description'] ?? '') : '';
    wa_cgl_extend_time(180);
    $r = wa_cg_group_create_physical($row, $subject, $desc, 45, ['primary' => $primaryId, 'position' => $position]);
    if (!$r['ok']) {
        return ['ok' => false, 'error' => $r['error']];
    }
    wa_cgl_register_part($primaryId, $r['group_id'], $position, $subject, $r['invite_link']);
    wa_event_log('info', 'grupo', 'parte_criada', ['instance' => (string)$row['instance_name'], 'jid' => wa_cloud_group_jid($primaryId),
        'summary' => 'Grupo "' . $base . '" cheio: criada a parte ' . ($position + 1) . ' na Meta (limite de ' . wa_cloud_group_max() . ' por grupo). No sistema continua um grupo só.']);
    return ['ok' => true, 'error' => '', 'group_id' => $r['group_id'], 'invite_link' => $r['invite_link'], 'position' => $position];
}

// ---------------------------------------------------------------------------
// Convites
// ---------------------------------------------------------------------------

/**
 * Convida pessoas para o grupo lógico: cada uma vai para a primeira parte com
 * vaga; sem vaga, cria a próxima parte.
 *
 * Não convida: o próprio número, quem já está em alguma parte, quem já recebeu
 * convite nos últimos 30 dias (a não ser com force) e a equipe (a não ser com
 * force ou com cloud.invite_team = 1).
 *
 * @param array $opts force (bool), note (texto extra), source (manual|auto|captacao),
 *                    limit (máx. de convites enviados, 0 = sem limite), create (pode criar parte, padrão sim)
 * @return array{sent:int, failed:array, skipped:int, reasons:array<string,int>, results:array, parts_created:int}
 */
function wa_cgl_invite(array $row, string $groupJid, array $numbers, array $opts = []): array
{
    $out = ['sent' => 0, 'failed' => [], 'skipped' => 0, 'reasons' => [], 'results' => [], 'parts_created' => 0];
    $primary = wa_cgl_primary_of($groupJid);
    if ($primary === '' || !$numbers) {
        return $out;
    }
    wa_cloud_ensure_schema();
    // Um envio de convites por grupo por vez (captação, cron e tela ao mesmo tempo passariam do limite da parte)
    $lockName = 'ml_cgl_' . substr(md5($primary), 0, 20);
    try {
        db()->query("SELECT GET_LOCK('" . $lockName . "', 60)")->fetchColumn();
    } catch (Throwable $e) {}
    try {
        return wa_cgl_invite_locked($row, $primary, $numbers, $opts, $out);
    } finally {
        try { db()->query("SELECT RELEASE_LOCK('" . $lockName . "')"); } catch (Throwable $e) {}
    }
}

function wa_cgl_invite_locked(array $row, string $primary, array $numbers, array $opts, array $out): array
{
    $force = !empty($opts['force']);
    $note = (string)($opts['note'] ?? '');
    $source = in_array(($opts['source'] ?? ''), ['manual', 'auto', 'captacao'], true) ? (string)$opts['source'] : 'manual';
    $limit = max(0, (int)($opts['limit'] ?? 0));
    $allowCreate = !array_key_exists('create', $opts) || !empty($opts['create']);
    $skip = static function (string $n, string $reason, int $part = 0) use (&$out): void {
        $out['skipped']++;
        $out['reasons'][$reason] = ($out['reasons'][$reason] ?? 0) + 1;
        $out['results'][] = ['number' => $n, 'status' => 'skipped', 'reason' => $reason, 'part' => $part];
    };

    $parts = wa_cgl_parts($primary);
    // Grupo que a Meta não conhece (ex.: grupo antigo do Baileys/Evolution): não tenta convidar ninguém
    if ((int)$parts[0]['fetched_at'] === 0 || time() - (int)$parts[0]['fetched_at'] >= WA_CGL_REFRESH_SECONDS) {
        if (wa_cgl_refresh_part($primary) === null) {
            $err = 'grupo não encontrado na API oficial (a Meta não devolveu os dados do grupo)';
            foreach ($numbers as $n) {
                $n = is_array($n) ? (string)($n['id'] ?? ($n['jid'] ?? '')) : (string)$n;
                $out['failed'][] = ['number' => $n, 'error' => $err];
                $out['results'][] = ['number' => $n, 'status' => 'failed', 'reason' => 'grupo', 'error' => $err, 'part' => 0];
            }
            $out['error'] = $err;
            return $out;
        }
    }
    wa_cgl_sync_members($parts, WA_CGL_REFRESH_SECONDS, $primary);
    $parts = wa_cgl_parts($primary);
    $members = wa_cgl_member_index($parts);
    $occ = wa_cgl_occupancy($parts);
    $max = wa_cloud_group_max();
    $holdSince = time() - wa_cloud_invite_hold_hours() * 3600;
    $reinviteSince = time() - WA_CGL_REINVITE_DAYS * 86400;
    $own = wa_cg_own_keys();
    $team = [];
    if (!$force && !wa_cloud_invite_team() && function_exists('dispatch_team_phones')) {
        foreach (dispatch_team_phones(false, null) as $tp) {
            $team['k' . dispatch_member_key((string)$tp)] = true;
        }
    }
    $subject = !empty($opts['subject']) ? (string)$opts['subject'] : wa_cgl_subject($primary);
    $links = [];
    foreach ($parts as $p) {
        if ($p['invite_link'] !== '') {
            $links[$p['group_id']] = $p['invite_link'];
        }
    }
    $posOf = static function (string $gid) use (&$parts): int {
        foreach ($parts as $p) {
            if ($p['group_id'] === $gid) {
                return (int)$p['position'];
            }
        }
        return 0;
    };
    $createError = '';
    $done = [];
    $now = time();
    $mark = db()->prepare("INSERT INTO wa_cloud_group_members (group_id, contact_key, jid, status, invited_at, invited_by, updated_at) VALUES (?, ?, ?, 'invited', ?, ?, ?)
                           ON DUPLICATE KEY UPDATE status = IF(status = 'joined', 'joined', 'invited'), invited_at = VALUES(invited_at), invited_by = VALUES(invited_by),
                               jid = COALESCE(VALUES(jid), jid), updated_at = VALUES(updated_at)");

    foreach ($numbers as $n) {
        $n = trim(is_array($n) ? (string)($n['id'] ?? ($n['jid'] ?? '')) : (string)$n);
        $key = wa_cgl_key($n);
        if ($key === '') {
            $skip($n, 'invalido');
            continue;
        }
        if (isset($done['k' . $key])) {
            continue;
        }
        $done['k' . $key] = true;
        if (isset($own[$key])) {
            $skip($n, 'proprio_numero');
            continue;
        }
        if (isset($team['k' . $key])) {
            $skip($n, 'equipe');
            continue;
        }
        $m = $members['k' . $key] ?? null;
        if ($m !== null && (string)$m['status'] === 'joined') {
            $skip($n, 'ja_no_grupo', (int)$m['position'] + 1);
            continue;
        }
        if ($m !== null && (string)$m['status'] === 'left' && (int)$m['left_at'] >= $reinviteSince && !$force) {
            $skip($n, 'saiu', (int)$m['position'] + 1);
            continue;
        }
        $pendingHere = null;
        if ($m !== null && (string)$m['status'] === 'invited' && (int)$m['invited_at'] >= $reinviteSince) {
            if (!$force) {
                $skip($n, 'ja_convidado', (int)$m['position'] + 1);
                continue;
            }
            $pendingHere = (string)$m['group_id'];
        }
        if ($limit > 0 && $out['sent'] >= $limit) {
            $skip($n, 'limite');
            continue;
        }

        // Parte de destino: a do convite anterior (reenvio) ou a primeira com vaga
        $target = null;
        $holdsSlot = false;
        if ($pendingHere !== null && isset($occ[$pendingHere])) {
            $holdsSlot = (int)$m['invited_at'] >= $holdSince;
            if ($holdsSlot || $occ[$pendingHere]['joined'] + $occ[$pendingHere]['pending'] < $max) {
                $target = $pendingHere;
            }
        }
        if ($target === null) {
            foreach ($parts as $p) {
                $o = $occ[$p['group_id']] ?? ['joined' => 0, 'pending' => 0];
                if ($o['joined'] + $o['pending'] < $max) {
                    $target = $p['group_id'];
                    break;
                }
            }
        }
        if ($target === null) {
            if (!$allowCreate || $createError !== '') {
                $err = $createError !== '' ? $createError : 'todas as partes do grupo estão cheias';
                $out['failed'][] = ['number' => $n, 'error' => $err];
                $out['results'][] = ['number' => $n, 'status' => 'failed', 'reason' => 'sem_vaga', 'error' => $err, 'part' => 0];
                continue;
            }
            $c = wa_cgl_create_part($row, $primary, $parts);
            if (!$c['ok']) {
                $createError = 'sem vaga e a nova parte do grupo não foi criada: ' . $c['error'];
                $out['failed'][] = ['number' => $n, 'error' => $createError];
                $out['results'][] = ['number' => $n, 'status' => 'failed', 'reason' => 'sem_vaga', 'error' => $createError, 'part' => 0];
                continue;
            }
            $out['parts_created']++;
            $parts = wa_cgl_parts($primary);
            $occ[$c['group_id']] = ['joined' => 0, 'pending' => 0];
            $target = $c['group_id'];
            if ($c['invite_link'] !== '') {
                $links[$target] = $c['invite_link'];
            }
        }
        if (!isset($links[$target])) {
            $links[$target] = wa_cloud_group_link($target);
        }
        if ($links[$target] === '') {
            $err = 'a Meta não devolveu o link de convite da parte ' . ($posOf($target) + 1);
            $out['failed'][] = ['number' => $n, 'error' => $err];
            $out['results'][] = ['number' => $n, 'status' => 'failed', 'reason' => 'sem_link', 'error' => $err, 'part' => $posOf($target) + 1];
            continue;
        }
        $r = wa_cg_send_invite($row, $target, $subject, $links[$target], $n, $note);
        if ($r['ok']) {
            $out['sent']++;
            if (!($holdsSlot && $target === $pendingHere)) {
                $occ[$target]['pending']++;
            }
            $t = wa_cloud_target($n);
            $jid = wa_cloud_contact_jid($t['to'] ?? null, $t['recipient'] ?? null);
            try {
                $mark->execute([$target, $key, $jid !== '' ? $jid : null, $now, $source, $now]);
            } catch (Throwable $e) {}
            $members['k' . $key] = ['group_id' => $target, 'contact_key' => $key, 'status' => 'invited', 'invited_at' => $now, 'position' => $posOf($target)];
            $out['results'][] = ['number' => $n, 'status' => 'invite_sent', 'reason' => '', 'part' => $posOf($target) + 1];
        } else {
            $out['failed'][] = ['number' => $n, 'error' => $r['error']];
            $out['results'][] = ['number' => $n, 'status' => 'failed', 'reason' => 'envio', 'error' => $r['error'], 'part' => $posOf($target) + 1];
        }
        wa_cgl_pace(150000); // ritmo moderado (limite por segundo da Meta)
    }

    if ($out['sent'] || $out['failed'] || $out['parts_created']) {
        $why = wa_cgl_reasons_text($out['reasons']);
        wa_event_log($out['failed'] ? 'warn' : 'info', 'grupo', 'convites_enviados', ['instance' => (string)$row['instance_name'], 'jid' => wa_cloud_group_jid($primary),
            'summary' => 'Convites (' . $source . ') para o grupo "' . $subject . '": ' . $out['sent'] . ' enviado(s)'
                . ($out['failed'] ? ', ' . count($out['failed']) . ' com erro' : '') . ($why !== '' ? ' · não convidados: ' . $why : '')
                . ($out['parts_created'] ? ' · ' . $out['parts_created'] . ' parte(s) nova(s) criada(s)' : ''),
            'details' => ['falhas' => array_slice($out['failed'], 0, 30)]]);
    }
    return $out;
}

/** Motivos de quem não recebeu convite, em texto ("3 já no grupo, 1 da equipe"). */
function wa_cgl_reasons_text(array $reasons): string
{
    $labels = ['ja_no_grupo' => 'já no grupo', 'ja_convidado' => 'já convidado(s) nos últimos ' . WA_CGL_REINVITE_DAYS . ' dias',
        'saiu' => 'saíram do grupo nos últimos ' . WA_CGL_REINVITE_DAYS . ' dias', 'equipe' => 'da equipe', 'proprio_numero' => 'número da empresa',
        'limite' => 'acima do limite desta rodada', 'invalido' => 'número inválido'];
    $why = [];
    foreach ($reasons as $k => $v) {
        $why[] = (int)$v . ' ' . ($labels[$k] ?? $k);
    }
    return implode(', ', $why);
}

/** Link de uma parte com vaga (para "copiar link do grupo"). */
function wa_cgl_link_with_space(string $primaryId): string
{
    $parts = wa_cgl_parts($primaryId);
    $occ = wa_cgl_occupancy($parts);
    $max = wa_cloud_group_max();
    foreach ($parts as $p) {
        $o = $occ[$p['group_id']] ?? ['joined' => 0, 'pending' => 0];
        if ($o['joined'] + $o['pending'] < $max) {
            return $p['invite_link'] !== '' ? $p['invite_link'] : wa_cloud_group_link($p['group_id']);
        }
    }
    $last = end($parts);
    return $last ? ($last['invite_link'] !== '' ? $last['invite_link'] : wa_cloud_group_link($last['group_id'])) : '';
}

// ---------------------------------------------------------------------------
// Mensagens: uma mensagem do sistema = uma cópia em cada parte
// ---------------------------------------------------------------------------

/** Id da mensagem no sistema para um id de qualquer parte. */
function wa_cgl_logical_id(string $physicalId): string
{
    if ($physicalId === '') {
        return '';
    }
    try {
        $st = db()->prepare('SELECT logical_id FROM wa_cloud_shard_messages WHERE physical_id = ? LIMIT 1');
        $st->execute([$physicalId]);
        $l = (string)($st->fetchColumn() ?: '');
        return $l !== '' ? $l : $physicalId;
    } catch (Throwable $e) {
        return $physicalId;
    }
}

/** Id da cópia da mensagem do sistema dentro de uma parte (null = a mensagem não existe nessa parte). */
function wa_cgl_physical_id(string $logicalId, string $groupId, string $primaryId): ?string
{
    if ($logicalId === '') {
        return null;
    }
    try {
        $st = db()->prepare('SELECT group_id, physical_id FROM wa_cloud_shard_messages WHERE logical_id = ?');
        $st->execute([$logicalId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $rows = [];
    }
    if (!$rows) {
        // Mensagem de antes das partes (ou recebida na principal): só existe na principal
        return $groupId === $primaryId ? $logicalId : null;
    }
    foreach ($rows as $r) {
        if ((string)$r['group_id'] === $groupId) {
            return (string)$r['physical_id'];
        }
    }
    return null;
}

function wa_cgl_map_store(string $primaryId, string $logicalId, array $sent): void
{
    try {
        $st = db()->prepare('INSERT IGNORE INTO wa_cloud_shard_messages (physical_id, logical_id, group_id, primary_group_id, created_at) VALUES (?, ?, ?, ?, ?)');
        foreach ($sent as $s) {
            $st->execute([$s['id'], $logicalId, $s['group'], $primaryId, time()]);
        }
    } catch (Throwable $e) {
        error_log('[WA_CLOUD_GROUPS] mapa de mensagens: ' . $e->getMessage());
    }
}

/**
 * Envia o mesmo conteúdo para todas as partes. A citação e a reação usam o id
 * da cópia em cada parte (parte sem a mensagem citada: vai sem citação; parte
 * sem a mensagem reagida: a reação não vai).
 *
 * @return array{ok:bool, res:array, logical:string, sent:array, failed:array}
 */
function wa_cgl_fanout(string $pnid, string $primaryId, array $groupIds, array $content, string $quoted): array
{
    $isReaction = ($content['type'] ?? '') === 'reaction';
    $logical = '';
    $first = null;
    $last = ['status' => 0, 'json' => null, 'error' => 'nenhuma parte do grupo recebeu a mensagem'];
    $sent = [];
    $failed = [];
    foreach ($groupIds as $i => $gid) {
        $c = $content;
        if ($isReaction) {
            $phys = wa_cgl_physical_id((string)($content['reaction']['message_id'] ?? ''), $gid, $primaryId);
            if ($phys === null) {
                continue;
            }
            $c['reaction']['message_id'] = $phys;
        }
        $payload = ['messaging_product' => 'whatsapp', 'recipient_type' => 'group', 'to' => $gid] + $c;
        if ($quoted !== '') {
            $q = wa_cgl_physical_id($quoted, $gid, $primaryId);
            if ($q !== null) {
                $payload['context'] = ['message_id' => $q];
            }
        }
        if ($i > 0) {
            wa_cgl_pace(100000);
        }
        $res = wa_cloud_graph('POST', $pnid . '/messages', [], $payload, 30);
        if (wa_cloud_ok($res) && (string)($res['json']['messages'][0]['id'] ?? '') !== '') {
            $wamid = (string)$res['json']['messages'][0]['id'];
            if ($logical === '') {
                $logical = $wamid;
                $first = $res;
            }
            $sent[] = ['group' => $gid, 'id' => $wamid];
        } else {
            $last = $res;
            $failed[] = ['group' => $gid, 'part' => $i + 1, 'error' => wa_cloud_error_text($res)];
        }
    }
    if ($logical === '') {
        return ['ok' => false, 'res' => $last, 'logical' => '', 'sent' => [], 'failed' => $failed];
    }
    wa_cgl_map_store($primaryId, $logical, $sent);
    if ($failed) {
        $txt = [];
        foreach (array_slice($failed, 0, 5) as $f) {
            $txt[] = 'parte ' . $f['part'] . ': ' . mb_substr($f['error'], 0, 120);
        }
        wa_event_log('warn', 'enviada', 'envio_parcial_grupo', ['jid' => wa_cloud_group_jid($primaryId), 'message_id' => $logical,
            'summary' => 'Mensagem do grupo enviada para ' . count($sent) . ' de ' . (count($sent) + count($failed)) . ' parte(s). Falhou em ' . implode('; ', $txt),
            'details' => ['falhas' => $failed]]);
    }
    return ['ok' => true, 'res' => $first, 'logical' => $logical, 'sent' => $sent, 'failed' => $failed];
}

/**
 * Mensagem recebida numa parte: passa a ser do grupo principal; reação e
 * citação apontam para o id da mensagem no sistema.
 *
 * @return array{0:array, 1:string, 2:int} [mensagem, group_id do sistema, número da parte (0 = grupo sem partes)]
 */
function wa_cgl_inbound_map(array $m, string $groupId): array
{
    $info = wa_cgl_part_info($groupId);
    if ($info['total'] <= 1) {
        return [$m, $groupId, 0];
    }
    if (!empty($m['reaction']['message_id'])) {
        $m['reaction']['message_id'] = wa_cgl_logical_id((string)$m['reaction']['message_id']);
    }
    if (!empty($m['context']['id'])) {
        $m['context']['id'] = wa_cgl_logical_id((string)$m['context']['id']);
    }
    if ($info['is_extra'] && !empty($m['id'])) {
        // Recebida nesta parte: a resposta do sistema citando ela vai para esta parte
        wa_cgl_map_store($info['primary'], (string)$m['id'], [['group' => $groupId, 'id' => (string)$m['id']]]);
    }
    return [$m, $info['primary'], $info['part']];
}

/** Entrou/saiu alguém de uma parte (webhook). */
function wa_cgl_member_event(string $groupId, string $jid, string $name, bool $joined): void
{
    $k = wa_cgl_key($jid);
    if ($k === '' || $groupId === '') {
        return;
    }
    $now = time();
    try {
        if ($joined) {
            db()->prepare("INSERT INTO wa_cloud_group_members (group_id, contact_key, jid, name, status, joined_at, updated_at) VALUES (?, ?, ?, ?, 'joined', ?, ?)
                           ON DUPLICATE KEY UPDATE joined_at = VALUES(joined_at), status = 'joined', jid = VALUES(jid), name = COALESCE(NULLIF(VALUES(name), ''), name), updated_at = VALUES(updated_at)")
                ->execute([$groupId, $k, $jid, $name !== '' ? mb_substr($name, 0, 190) : null, $now, $now]);
        } else {
            db()->prepare("UPDATE wa_cloud_group_members SET status = 'left', left_at = ?, updated_at = ? WHERE group_id = ? AND contact_key = ?")
                ->execute([$now, $now, $groupId, $k]);
        }
    } catch (Throwable $e) {}
}

/** Parte excluída (webhook ou "excluir grupo"): some do grupo lógico. Histórico de mensagens fica. */
function wa_cgl_forget_part(string $groupId): void
{
    try {
        db()->prepare('DELETE FROM wa_cloud_group_shards WHERE group_id = ? AND group_id <> primary_group_id')->execute([$groupId]);
        db()->prepare("UPDATE wa_cloud_group_members SET status = 'left', left_at = ? WHERE group_id = ? AND status <> 'left'")->execute([time(), $groupId]);
    } catch (Throwable $e) {}
}

// ---------------------------------------------------------------------------
// Visão para a tela "Gerenciar grupo"
// ---------------------------------------------------------------------------

/**
 * @return array{primary:string, max:int, hold_hours:int, parts:array, members:array}
 */
function wa_cgl_overview(string $groupJid): array
{
    $primary = wa_cgl_primary_of($groupJid);
    $parts = wa_cgl_parts($primary);
    $occ = wa_cgl_occupancy($parts);
    $outParts = [];
    foreach ($parts as $i => $p) {
        $o = $occ[$p['group_id']] ?? ['joined' => 0, 'pending' => 0];
        $link = $p['invite_link'];
        if ($link === '' && $i === 0) {
            $link = wa_cloud_group_link($p['group_id']);
        }
        $outParts[] = ['number' => $i + 1, 'group_id' => $p['group_id'], 'subject' => $p['subject'], 'link' => $link,
            'joined' => $o['joined'], 'pending' => $o['pending']];
    }
    $members = array_values(wa_cgl_member_index($parts));
    usort($members, static function ($a, $b) {
        $r = ['invited' => 0, 'joined' => 1, 'left' => 2];
        return [($r[$a['status']] ?? 3), -(int)max($a['invited_at'], $a['joined_at'])] <=> [($r[$b['status']] ?? 3), -(int)max($b['invited_at'], $b['joined_at'])];
    });
    return ['primary' => $primary, 'max' => wa_cloud_group_max(), 'hold_hours' => wa_cloud_invite_hold_hours(), 'parts' => $outParts, 'members' => $members];
}

/** Dados de captação do grupo do sistema (especialidade, cidade, UF, zona, instância). */
function wa_cgl_group_meta(string $primaryId): ?array
{
    try {
        if (function_exists('location_users_ensure_schema')) {
            location_users_ensure_schema();
        }
        $st = db()->prepare('SELECT id, name, specialty, city, state, zone, instance_name FROM whatsapp_groups WHERE evolution_group_jid = ? ORDER BY id DESC LIMIT 1');
        $st->execute([wa_cloud_group_jid(wa_cg_group_id($primaryId))]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/** Linha da instância da API oficial para o grupo (a do grupo; senão a padrão; senão a primeira). */
function wa_cgl_instance_row(string $instanceName = ''): ?array
{
    $row = $instanceName !== '' ? wa_cloud_instance($instanceName) : null;
    if ($row === null && function_exists('wa_default_instance')) {
        $row = wa_cloud_instance((string)wa_default_instance());
    }
    if ($row === null) {
        $all = wa_cloud_instances();
        $row = $all[0] ?? null;
    }
    return $row;
}

/**
 * Convida todos os profissionais compatíveis (especialidade + cidade/UF + zona do grupo).
 * @return array{ok:bool, error:string, total:int, result:?array}
 */
function wa_cgl_invite_compatible(string $groupJid, string $source = 'manual', int $limit = 0, string $instanceName = ''): array
{
    $primary = wa_cgl_primary_of($groupJid);
    $g = wa_cgl_group_meta($primary);
    if ($g === null || trim((string)$g['specialty']) === '' || (trim((string)$g['city']) === '' && trim((string)$g['state']) === '')) {
        return ['ok' => false, 'error' => 'Este grupo não tem especialidade e cidade/UF cadastradas no sistema (Grupos do WhatsApp): não dá para saber quem é compatível.', 'total' => 0, 'result' => null];
    }
    $row = wa_cgl_instance_row($instanceName !== '' ? $instanceName : (string)($g['instance_name'] ?? ''));
    if ($row === null) {
        return ['ok' => false, 'error' => 'Nenhum número da API oficial cadastrado.', 'total' => 0, 'result' => null];
    }
    $zone = trim((string)($g['zone'] ?? ''));
    $phones = dispatch_collect_professionals((string)$g['specialty'], (string)$g['city'], strtoupper((string)$g['state']), $zone !== '' ? $zone : null, false, 'city')['phones'];
    if (!$phones) {
        return ['ok' => true, 'error' => '', 'total' => 0, 'result' => ['sent' => 0, 'failed' => [], 'skipped' => 0, 'reasons' => [], 'results' => [], 'parts_created' => 0]];
    }
    wa_cgl_extend_time(600);
    $r = wa_cgl_invite($row, $primary, $phones, ['source' => $source, 'limit' => $limit, 'subject' => (string)$g['name']]);
    return ['ok' => true, 'error' => '', 'total' => count($phones), 'result' => $r];
}

// ---------------------------------------------------------------------------
// Convites automáticos (cron)
// ---------------------------------------------------------------------------

/** Grupo criado ou já lido pela API oficial? */
function wa_cgl_known_cloud_group(string $groupJid): bool
{
    $gid = wa_cg_group_id($groupJid);
    try {
        $st = db()->prepare('SELECT 1 FROM wa_cloud_group_shards WHERE group_id = ? UNION SELECT 1 FROM wa_cloud_group_requests WHERE group_id = ? LIMIT 1');
        $st->execute([$gid, $gid]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/** Convites automáticos enviados hoje. */
function wa_cloud_auto_invites_today(): int
{
    try {
        $st = db()->prepare("SELECT COUNT(*) FROM wa_cloud_group_members WHERE invited_by = 'auto' AND invited_at >= ?");
        $st->execute([strtotime('today')]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/** Chamado pelo cron a cada minuto: roda no máximo 1 vez a cada 30 min, se ligado. */
function wa_cloud_auto_invites_tick(): void
{
    if (!function_exists('wa_groups_is_cloud') || !wa_groups_is_cloud() || !wa_cloud_auto_invite_enabled()) {
        return;
    }
    $last = (int)wa_cloud_setting('auto_invite_last_at', '0');
    if (time() - $last < WA_CGL_AUTO_EVERY_SECONDS) {
        return;
    }
    wa_cloud_auto_invites_run(false);
}

/**
 * Convida, em cada grupo da API oficial com especialidade e cidade, os
 * profissionais compatíveis que ainda não foram convidados.
 *
 * @return array{ok:bool, message:string, groups:int, sent:int, failed:int, parts_created:int}
 */
function wa_cloud_auto_invites_run(bool $manual = false): array
{
    $res = ['ok' => false, 'message' => '', 'groups' => 0, 'sent' => 0, 'failed' => 0, 'parts_created' => 0];
    if (!function_exists('wa_groups_is_cloud') || !wa_groups_is_cloud()) {
        $res['message'] = 'Os grupos não estão usando a API oficial.';
        return $res;
    }
    wa_cloud_ensure_schema();
    $lock = false;
    try {
        $lock = (int)db()->query("SELECT GET_LOCK('ml_cloud_auto_invites', 0)")->fetchColumn() === 1;
    } catch (Throwable $e) {}
    if (!$lock) {
        $res['message'] = 'Os convites automáticos já estão rodando agora.';
        return $res;
    }
    try {
        wa_cloud_setting_save('auto_invite_last_at', (string)time());
        $remaining = min(WA_CGL_AUTO_PER_RUN, wa_cloud_auto_invite_daily_limit() - wa_cloud_auto_invites_today());
        if ($remaining <= 0) {
            $res['ok'] = true;
            $res['message'] = 'Limite diário de convites automáticos atingido (' . wa_cloud_auto_invite_daily_limit() . '). Continua amanhã.';
            wa_cloud_setting_save('auto_invite_last_result', $res['message']);
            return $res;
        }
        if (function_exists('location_users_ensure_schema')) {
            location_users_ensure_schema();
        }
        $groups = db()->query("SELECT id, name, evolution_group_jid, specialty, city, state, zone, instance_name FROM whatsapp_groups
                               WHERE status = 'active' AND evolution_group_jid LIKE '%@g.us'
                                 AND specialty IS NOT NULL AND specialty <> '' AND city IS NOT NULL AND city <> ''
                               ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        wa_cgl_extend_time(900);
        foreach ($groups as $g) {
            if ($remaining <= 0) {
                break;
            }
            // Só grupos da API oficial (grupo antigo do Baileys/Evolution não existe na Meta)
            $gInst = (string)($g['instance_name'] ?? '');
            if (($gInst === '' || wa_cloud_instance($gInst) === null) && !wa_cgl_known_cloud_group((string)$g['evolution_group_jid'])) {
                continue;
            }
            $row = wa_cgl_instance_row($gInst);
            if ($row === null) {
                break;
            }
            $r = wa_cgl_invite_compatible((string)$g['evolution_group_jid'], 'auto', $remaining, (string)$row['instance_name']);
            if (!$r['ok'] || $r['result'] === null) {
                continue;
            }
            $res['groups']++;
            $res['sent'] += $r['result']['sent'];
            $res['failed'] += count($r['result']['failed']);
            $res['parts_created'] += $r['result']['parts_created'];
            $remaining -= $r['result']['sent'];
        }
        $res['ok'] = true;
        $res['message'] = ($manual ? 'Rodada manual' : 'Rodada automática') . ' em ' . date('d/m H:i') . ': ' . $res['groups'] . ' grupo(s) verificados, '
            . $res['sent'] . ' convite(s) enviado(s)' . ($res['failed'] ? ', ' . $res['failed'] . ' com erro' : '')
            . ($res['parts_created'] ? ', ' . $res['parts_created'] . ' parte(s) nova(s)' : '') . '.';
        wa_cloud_setting_save('auto_invite_last_result', $res['message']);
        if ($res['sent'] || $res['failed']) {
            wa_event_log($res['failed'] ? 'warn' : 'info', 'grupo', 'convites_automaticos', ['summary' => $res['message']]);
        }
        return $res;
    } catch (Throwable $e) {
        error_log('[WA_CLOUD_GROUPS] convites automáticos: ' . $e->getMessage());
        $res['message'] = 'Erro nos convites automáticos: ' . $e->getMessage();
        return $res;
    } finally {
        try { db()->query("SELECT RELEASE_LOCK('ml_cloud_auto_invites')"); } catch (Throwable $e) {}
    }
}
