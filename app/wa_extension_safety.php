<?php

declare(strict_types=1);

/**
 * SEGURANÇA DO NÚMERO NA EXTENSÃO DO WHATSAPP (ritmo, tetos, freio e consultas).
 *
 * No teste de 10/12/2026 o número foi restringido pelo WhatsApp (rate-overlimit e depois
 * account_reachout_restricted): a extensão 0.6.0 pegava uma tarefa nova 20 s depois da
 * anterior, não parava depois do primeiro erro e consultava cada número duas vezes por
 * grupo. O teste que funcionou (30 grupos) tinha pausas de 2 a 10 minutos.
 *
 * Aqui a PLATAFORMA passa a controlar o ritmo; a extensão é a segunda trava:
 *  - /claim só entrega captação quando o intervalo sorteado (2 a 10 min, do início de um
 *    grupo ao início do seguinte) já passou para aquele número;
 *  - tetos por número: grupos por hora e por dia (com aquecimento), pessoas adicionadas
 *    por dia e convites privados por dia; horário de funcionamento (8h às 20h);
 *  - freio: rate-overlimit / account_reachout_restricted / account_restricted suspendem o
 *    número até alguém liberar na tela (Configurações → Extensão do WhatsApp); a tarefa
 *    volta para a fila sem contar como falha do card;
 *  - números já tratados (55 + DDD + 9º dígito) vão com verified: true e o id que já
 *    funcionou (resolved_ids), para a extensão não consultar o WhatsApp;
 *  - grupo que já existe recebe só quem ainda não entrou; no máximo N pessoas por tarefa;
 *  - convite privado no máximo 1 por pessoa a cada 7 dias (em qualquer grupo) e teto por dia;
 *  - variações do texto da captação e do convite (o #CAP continua).
 * Todos os valores são configuráveis (wa_extension.limit.*).
 */

/** Valores padrão (ponto de partida; o WhatsApp não publica os limites). */
const WA_EXT_LIMIT_DEFAULTS = [
    'gap_min_sec' => 120,      // pausa mínima entre captações do mesmo número
    'gap_max_sec' => 600,      // pausa máxima (sorteada entre as duas)
    'groups_hour' => 8,        // grupos criados por hora
    'groups_day' => 15,        // grupos criados por dia (24 h)
    'adds_day' => 120,         // pessoas colocadas nos grupos por dia
    'people_per_task' => 8,    // pessoas por captação (criação + adição); não passar de 10
    'invites_day' => 10,       // convites privados por dia
    'invite_person_days' => 7, // 1 convite por pessoa a cada N dias, em qualquer grupo
    'action_min_ms' => 3000,   // pausa entre ações dentro da tarefa
    'action_max_ms' => 12000,
    'hour_start' => 8,         // horário de funcionamento (Brasília)
    'hour_end' => 20,
    'warmup' => 1,             // aquecimento: dias 1-2 = 5 grupos, 3-5 = 10, depois o teto do dia
    'suspend_hours' => 24,     // suspensão depois de restrição (liberação manual)
];

/** Códigos de erro do WhatsApp que indicam limite ou restrição do número. */
const WA_EXT_LIMIT_CODES = ['rate-overlimit', 'rate_overlimit', 'account_reachout_restricted', 'account_restricted', 'reachout_restricted', 'too_many_requests', 'rate_limit'];

function wa_ext_limit(string $key): int
{
    $def = WA_EXT_LIMIT_DEFAULTS[$key] ?? 0;
    $v = trim((string)admin_setting_get('wa_extension.limit.' . $key, (string)$def));
    return is_numeric($v) ? (int)$v : (int)$def;
}

/** Todos os limites (para a tela). */
function wa_ext_limits(): array
{
    $out = [];
    foreach (array_keys(WA_EXT_LIMIT_DEFAULTS) as $k) {
        $out[$k] = wa_ext_limit($k);
    }
    return $out;
}

/** Grava os limites vindos da tela (com faixas seguras). */
function wa_ext_limits_save(array $in): void
{
    $ranges = [
        'gap_min_sec' => [60, 3600], 'gap_max_sec' => [60, 7200], 'groups_hour' => [1, 30], 'groups_day' => [1, 60],
        'adds_day' => [1, 600], 'people_per_task' => [1, 10], 'invites_day' => [0, 100], 'invite_person_days' => [1, 60],
        'action_min_ms' => [1000, 60000], 'action_max_ms' => [1000, 120000], 'hour_start' => [0, 23], 'hour_end' => [1, 24],
        'warmup' => [0, 1], 'suspend_hours' => [1, 168],
    ];
    $vals = [];
    foreach ($ranges as $k => [$lo, $hi]) {
        $v = array_key_exists($k, $in) ? (int)$in[$k] : ($k === 'warmup' ? 0 : wa_ext_limit($k));
        $vals[$k] = max($lo, min($hi, $v));
    }
    if ($vals['gap_max_sec'] < $vals['gap_min_sec']) {
        $vals['gap_max_sec'] = $vals['gap_min_sec'];
    }
    if ($vals['action_max_ms'] < $vals['action_min_ms']) {
        $vals['action_max_ms'] = $vals['action_min_ms'];
    }
    if ($vals['hour_end'] <= $vals['hour_start']) {
        $vals['hour_end'] = min(24, $vals['hour_start'] + 1);
    }
    foreach ($vals as $k => $v) {
        wa_ext_setting_save('wa_extension.limit.' . $k, (string)$v);
    }
}

function wa_ext_safety_ensure_schema(): void
{
    wa_ext_add_column('wa_extension_devices', 'next_task_at', 'DATETIME NULL');
    wa_ext_add_column('wa_extension_devices', 'limit_until', 'DATETIME NULL');
    wa_ext_add_column('wa_extension_devices', 'suspended_at', 'DATETIME NULL');
    wa_ext_add_column('wa_extension_devices', 'suspended_until', 'DATETIME NULL');
    wa_ext_add_column('wa_extension_devices', 'suspended_reason', 'VARCHAR(255) NULL');
    wa_ext_add_column('wa_extension_devices', 'warmup_started_at', 'DATETIME NULL');
    wa_ext_add_column('wa_extension_devices', 'ext_paused', 'TINYINT(1) NOT NULL DEFAULT 0');
    wa_ext_add_column('wa_extension_devices', 'ext_paused_until', 'VARCHAR(40) NULL');
    wa_ext_add_column('wa_extension_devices', 'ext_counters', 'VARCHAR(500) NULL');
    wa_ext_add_column('wa_extension_tasks', 'not_before', 'DATETIME NULL');
    wa_ext_add_column('wa_extension_tasks', 'pool', 'MEDIUMTEXT NULL');
    wa_ext_add_column('wa_extension_tasks', 'new_group', 'TINYINT(1) NULL');
    wa_ext_add_column('wa_extension_tasks', 'adds_count', 'INT NULL');
    wa_ext_add_column('wa_extension_tasks', 'invites_count', 'INT NULL');
    wa_ext_add_column('wa_extension_tasks', 'lookups', 'INT NULL');
    wa_ext_add_column('wa_extension_tasks', 'wa_error_code', 'VARCHAR(60) NULL');
    wa_ext_add_index('wa_extension_tasks', 'idx_wa_ext_task_claimed', 'claimed_by_phone, claimed_at');
    // Contatos já tratados: id que funcionou no WhatsApp, último convite, sem WhatsApp.
    db()->exec("CREATE TABLE IF NOT EXISTS wa_extension_contacts (
        phone VARCHAR(20) NOT NULL,
        wid VARCHAR(60) NULL,
        wid_source VARCHAR(40) NULL,
        wid_at DATETIME NULL,
        last_invite_at DATETIME NULL,
        last_invite_by VARCHAR(20) NULL,
        no_whatsapp_at DATETIME NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (phone)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Quem já está (ou ficou de fora) de cada grupo da extensão.
    db()->exec("CREATE TABLE IF NOT EXISTS wa_extension_group_members (
        group_id BIGINT UNSIGNED NOT NULL,
        phone VARCHAR(20) NOT NULL,
        status VARCHAR(20) NOT NULL COMMENT 'in_group | fora | convidado | sem_whatsapp',
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (group_id, phone)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

// ---------------------------------------------------------------------------
// Números
// ---------------------------------------------------------------------------

/**
 * Telefone tratado: 55 + DDD + número; celular brasileiro antigo de 8 dígitos ganha o 9º
 * dígito (ex.: 551788093160 -> 5517988093160).
 */
function wa_ext_phone_treated(string $phone): string
{
    $d = wa_ext_phone($phone);
    if (strlen($d) === 12 && strpos($d, '55') === 0 && in_array($d[4], ['6', '7', '8', '9'], true)) {
        $d = substr($d, 0, 4) . '9' . substr($d, 4);
    }
    return $d;
}

/** Celular brasileiro completo (55 + DDD + 9 + 8 dígitos)? */
function wa_ext_phone_is_br_mobile(string $d): bool
{
    return (bool)preg_match('/^55[1-9][0-9]9[0-9]{8}$/', $d);
}

/** @return array<string, array> contatos por telefone */
function wa_ext_contacts(array $phones): array
{
    $phones = array_values(array_unique(array_filter($phones)));
    if (!$phones) {
        return [];
    }
    $out = [];
    foreach (array_chunk($phones, 500) as $chunk) {
        $st = db()->prepare('SELECT * FROM wa_extension_contacts WHERE phone IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string)$r['phone']] = $r;
        }
    }
    return $out;
}

function wa_ext_contact_upsert(string $phone, array $set): void
{
    if ($phone === '' || !$set) {
        return;
    }
    $cols = array_keys($set);
    $sql = 'INSERT INTO wa_extension_contacts (phone, ' . implode(', ', $cols) . ') VALUES (?' . str_repeat(', ?', count($cols)) . ')
            ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn($c) => "$c = VALUES($c)", $cols));
    db()->prepare($sql)->execute(array_merge([$phone], array_values($set)));
}

// ---------------------------------------------------------------------------
// Ritmo, tetos, horário e suspensão
// ---------------------------------------------------------------------------

function wa_ext_device_row(string $phone): ?array
{
    $st = db()->prepare("SELECT d.*,
            TIMESTAMPDIFF(SECOND, NOW(), d.next_task_at) AS cooldown_s,
            TIMESTAMPDIFF(SECOND, NOW(), d.limit_until) AS limit_s,
            TIMESTAMPDIFF(SECOND, NOW(), d.suspended_until) AS suspended_s,
            TIMESTAMPDIFF(HOUR, d.warmup_started_at, NOW()) AS warmup_h
        FROM wa_extension_devices d WHERE d.phone = ?");
    $st->execute([$phone]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Contadores do número nas últimas 1 h e 24 h (o maior entre o do sistema e o da extensão). */
function wa_ext_counters(string $phone): array
{
    $st = db()->prepare("SELECT
            COALESCE(SUM(type = 'captacao' AND new_group = 1 AND claimed_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)), 0) AS groups_hour,
            COALESCE(SUM(type = 'captacao' AND new_group = 1), 0) AS groups_day,
            COALESCE(SUM(CASE WHEN type = 'captacao' THEN COALESCE(adds_count, 0) ELSE 0 END), 0) AS adds_day,
            COALESCE(SUM(COALESCE(invites_count, 0)), 0) AS invites_day
        FROM wa_extension_tasks
        WHERE claimed_by_phone = ? AND claimed_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
          AND status NOT IN ('pendente')");
    $st->execute([$phone]);
    $c = array_map('intval', (array)$st->fetch(PDO::FETCH_ASSOC));
    $dev = wa_ext_device_row($phone);
    $ext = $dev ? json_decode((string)($dev['ext_counters'] ?? ''), true) : null;
    if (is_array($ext)) {
        foreach (['groups_hour', 'groups_day', 'adds_day', 'invites_day'] as $k) {
            $c[$k] = max((int)($c[$k] ?? 0), (int)($ext[$k] ?? 0));
        }
    }
    return $c + ['groups_hour' => 0, 'groups_day' => 0, 'adds_day' => 0, 'invites_day' => 0];
}

/** Teto de grupos do dia, com o aquecimento do número. */
function wa_ext_groups_day_cap(?array $dev): int
{
    $cap = wa_ext_limit('groups_day');
    if (wa_ext_limit('warmup') === 1 && $dev && $dev['warmup_started_at'] !== null) {
        $days = intdiv((int)$dev['warmup_h'], 24);
        $cap = min($cap, $days < 2 ? 5 : ($days < 5 ? 10 : $cap));
    }
    return $cap;
}

/** Segundos até a próxima abertura do horário de funcionamento (0 = dentro do horário). */
function wa_ext_off_hours_seconds(): int
{
    $tz = new DateTimeZone('America/Sao_Paulo');
    $now = new DateTime('now', $tz);
    $start = wa_ext_limit('hour_start');
    $end = wa_ext_limit('hour_end');
    $h = (int)$now->format('G');
    if ($h >= $start && $h < $end) {
        return 0;
    }
    $open = (clone $now)->setTime($start, 0);
    if ($h >= $end) {
        $open->modify('+1 day');
    }
    return max(60, $open->getTimestamp() - $now->getTimestamp());
}

/**
 * O número pode receber agora uma tarefa deste tipo?
 * @return array{ok:bool, reason:string, wait:int, message:string}
 */
function wa_ext_gate(string $phone, string $type = 'captacao'): array
{
    $dev = $phone !== '' ? wa_ext_device_row($phone) : null;
    $no = static fn(string $r, int $w, string $m) => ['ok' => false, 'reason' => $r, 'wait' => max(0, $w), 'message' => $m];
    if ($dev && $dev['suspended_at'] !== null) {
        return $no('number_suspended', max(0, (int)$dev['suspended_s']), 'Número ' . $phone . ' parado depois de um aviso de limite do WhatsApp'
            . ($dev['suspended_reason'] ? ' (' . $dev['suspended_reason'] . ')' : '') . '. Ele só volta quando alguém liberar em Configurações → Extensão do WhatsApp.');
    }
    if ($dev && (int)$dev['ext_paused'] === 1) {
        return $no('number_suspended', 3600, 'A extensão do número ' . $phone . ' está pausada. Libere no painel da extensão.');
    }
    $off = wa_ext_off_hours_seconds();
    if ($off > 0) {
        return $no('off_hours', $off, 'Fora do horário de envio (' . wa_ext_limit('hour_start') . 'h às ' . wa_ext_limit('hour_end') . 'h). A captação sai quando o horário abrir.');
    }
    if ($type !== 'captacao' || $phone === '' || !$dev) {
        return ['ok' => true, 'reason' => '', 'wait' => 0, 'message' => ''];
    }
    if ((int)$dev['cooldown_s'] > 0) {
        return $no('cooldown', (int)$dev['cooldown_s'], 'Intervalo de segurança do número ' . $phone . ': a próxima captação sai em cerca de ' . (int)ceil((int)$dev['cooldown_s'] / 60) . ' min.');
    }
    if ((int)$dev['limit_s'] > 0) {
        return $no('cap_reached', (int)$dev['limit_s'], 'A extensão do número ' . $phone . ' chegou no teto dela. A captação sai quando o teto liberar.');
    }
    $c = wa_ext_counters($phone);
    $dayCap = wa_ext_groups_day_cap($dev);
    if ($c['groups_hour'] >= wa_ext_limit('groups_hour')) {
        return $no('cap_reached', 900, 'Teto de ' . wa_ext_limit('groups_hour') . ' grupos por hora do número ' . $phone . ' atingido. A próxima sai quando a hora liberar.');
    }
    if ($c['groups_day'] >= $dayCap) {
        return $no('cap_reached', 3600, 'Teto de ' . $dayCap . ' grupos por dia do número ' . $phone . ' atingido' . ($dayCap < wa_ext_limit('groups_day') ? ' (aquecimento do número)' : '') . '. A próxima sai quando o dia liberar.');
    }
    if ($c['adds_day'] >= wa_ext_limit('adds_day')) {
        return $no('cap_reached', 3600, 'Teto de ' . wa_ext_limit('adds_day') . ' pessoas adicionadas por dia do número ' . $phone . ' atingido.');
    }
    return ['ok' => true, 'reason' => '', 'wait' => 0, 'message' => ''];
}

/** Para o número depois de um aviso de limite do WhatsApp (só volta com liberação manual). */
function wa_ext_device_suspend(string $phone, string $code, ?string $untilIso = null, string $taskId = ''): void
{
    if ($phone === '') {
        return;
    }
    $hours = wa_ext_limit('suspend_hours');
    $extra = 0;
    if ($untilIso && ($t = strtotime($untilIso)) !== false) {
        $extra = max(0, $t - time() - $hours * 3600);
    }
    $secs = $hours * 3600 + $extra;
    db()->prepare("INSERT INTO wa_extension_devices (phone, suspended_at, suspended_until, suspended_reason) VALUES (?, NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND), ?)
                   ON DUPLICATE KEY UPDATE suspended_at = COALESCE(suspended_at, NOW()), suspended_until = DATE_ADD(NOW(), INTERVAL ? SECOND), suspended_reason = VALUES(suspended_reason)")
        ->execute([$phone, $secs, mb_substr($code, 0, 255), $secs]);
    wa_event_log('error', 'captacao', 'extensao_numero_suspenso', [
        'summary' => 'Número ' . $phone . ' parado: o WhatsApp avisou limite (' . $code . '). Captações deste número ficam na fila até alguém liberar em Configurações → Extensão do WhatsApp (sugerido esperar ' . $hours . ' h).',
        'details' => ['tarefa' => $taskId, 'codigo' => $code],
    ]);
}

/** Libera o número suspenso. Ele volta com aquecimento e com a pausa mínima antes da próxima. */
function wa_ext_device_release(string $phone, string $by): void
{
    db()->prepare('UPDATE wa_extension_devices SET suspended_at = NULL, suspended_until = NULL, suspended_reason = NULL, limit_until = NULL,
                   ext_paused = 0, warmup_started_at = NOW(), next_task_at = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE phone = ?')
        ->execute([wa_ext_limit('gap_min_sec'), $phone]);
    db()->prepare("UPDATE wa_extension_tasks SET not_before = NULL WHERE status = 'pendente' AND sender_phone = ?")->execute([$phone]);
    wa_event_log('info', 'captacao', 'extensao_numero_liberado', ['summary' => 'Número ' . $phone . ' liberado por ' . $by . ' (volta com aquecimento)']);
}

/** Erro de limite do WhatsApp no resultado? Devolve o código ou ''. */
function wa_ext_limit_code(array $data): string
{
    foreach ([(string)($data['wa_error_code'] ?? ''), (string)($data['error_code'] ?? ''), (string)($data['error'] ?? '')] as $txt) {
        $t = strtolower($txt);
        foreach (WA_EXT_LIMIT_CODES as $code) {
            if ($t !== '' && strpos($t, $code) !== false) {
                return $code;
            }
        }
    }
    return !empty($data['retry_later']) ? ((string)($data['wa_error_code'] ?? '') ?: 'retry_later') : '';
}

// ---------------------------------------------------------------------------
// Montagem da tarefa na hora da entrega (estado mais atual)
// ---------------------------------------------------------------------------

/**
 * Profissionais desta entrega: só quem ainda não está no grupo, sem quem não tem
 * WhatsApp, no máximo people_per_task, já tratados (verified) e com o convite liberado
 * só para quem não recebeu convite nos últimos N dias.
 * @return array{list:array, invites_left:int}
 */
function wa_ext_build_professionals(array $task, string $phone): array
{
    $pool = json_decode((string)($task['pool'] ?? ''), true);
    if (!is_array($pool)) {
        // Tarefa antiga (antes da segurança): os números vinham prontos no payload.
        $p = json_decode((string)$task['payload'], true) ?: [];
        $pool = array_map(static fn($x) => is_array($x) ? (string)($x['phone'] ?? '') : (string)$x, (array)($p['professionals'] ?? []));
    }
    $pool = array_values(array_unique(array_filter(array_map('wa_ext_phone_treated', $pool))));
    $members = [];
    if ((int)($task['group_id'] ?? 0) > 0) {
        $st = db()->prepare('SELECT phone, status FROM wa_extension_group_members WHERE group_id = ?');
        $st->execute([(int)$task['group_id']]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $members[(string)$m['phone']] = (string)$m['status'];
        }
    }
    $contacts = wa_ext_contacts($pool);
    $inviteDays = wa_ext_limit('invite_person_days');
    $fresh = [];
    $retry = [];
    foreach ($pool as $ph) {
        $st = $members[$ph] ?? '';
        if ($st === 'in_group' || $st === 'sem_whatsapp') {
            continue;
        }
        $ct = $contacts[$ph] ?? [];
        if (!empty($ct['no_whatsapp_at']) && strtotime((string)$ct['no_whatsapp_at']) > time() - 30 * 86400) {
            continue;
        }
        if ($st === '') {
            $fresh[] = $ph;
        } else {
            $retry[] = $ph; // já tentado neste grupo (ficou de fora / convidado): por último
        }
    }
    $pick = array_slice(array_merge($fresh, $retry), 0, max(1, wa_ext_limit('people_per_task')));
    $c = wa_ext_counters($phone);
    $invitesLeft = max(0, wa_ext_limit('invites_day') - (int)$c['invites_day']);
    $list = [];
    foreach ($pick as $ph) {
        $ct = $contacts[$ph] ?? [];
        $wid = trim((string)($ct['wid'] ?? ''));
        $invitedRecently = !empty($ct['last_invite_at']) && strtotime((string)$ct['last_invite_at']) > time() - $inviteDays * 86400;
        $list[] = [
            'phone' => $ph,
            'wid' => $wid !== '' ? $wid : $ph . '@c.us',
            'verified' => $wid !== '' || wa_ext_phone_is_br_mobile($ph),
            'verified_at' => $wid !== '' ? wa_ext_iso((string)$ct['wid_at']) : null,
            'invite' => !$invitedRecently,
        ];
    }
    return ['list' => $list, 'invites_left' => $invitesLeft];
}

/** Payload final entregue na hora do claim (profissionais, convites, ritmo dentro da tarefa). */
function wa_ext_payload_for_claim(array $task, string $phone): array
{
    $payload = json_decode((string)$task['payload'], true) ?: [];
    // O grupo pode ter sido criado por uma tarefa anterior depois que esta entrou na fila:
    // manda o gid/ref atuais para a extensão usar o grupo existente em vez de criar outro.
    $groupId = (int)($task['group_id'] ?? 0);
    if ($groupId > 0 && is_array($payload['group'] ?? null)) {
        try {
            $st = db()->prepare('SELECT name, evolution_group_jid, ext_group_ref FROM whatsapp_groups WHERE id = ?');
            $st->execute([$groupId]);
            if ($g = $st->fetch(PDO::FETCH_ASSOC)) {
                if ((string)($g['evolution_group_jid'] ?? '') !== '') {
                    $payload['group']['gid'] = (string)$g['evolution_group_jid'];
                }
                if ((string)($g['ext_group_ref'] ?? '') !== '') {
                    $payload['group']['ref'] = (string)$g['ext_group_ref'];
                }
                if ((string)($g['name'] ?? '') !== '') {
                    $payload['group']['name'] = (string)$g['name'];
                }
            }
        } catch (Throwable $e) {
        }
    }
    if ((string)$task['type'] !== 'captacao') {
        return $payload;
    }
    $b = wa_ext_build_professionals($task, $phone);
    $payload['professionals'] = $b['list'];
    $opt = is_array($payload['options'] ?? null) ? $payload['options'] : [];
    $people = max(1, wa_ext_limit('people_per_task'));
    $opt['skip_lookup'] = true;
    $opt['create_batch'] = min($people, 10);
    $opt['add_batch'] = min($people, 10);
    $opt['action_delay_min_ms'] = wa_ext_limit('action_min_ms');
    $opt['action_delay_max_ms'] = wa_ext_limit('action_max_ms');
    $opt['add_delay_ms'] = random_int(wa_ext_limit('action_min_ms'), max(wa_ext_limit('action_min_ms'), wa_ext_limit('action_max_ms')));
    $opt['max_invites'] = $b['invites_left'];
    $opt['invite_missing'] = $b['invites_left'] > 0;
    $opt['invite_text'] = wa_ext_invite_text_variant();
    $payload['options'] = $opt;
    return $payload;
}

/** Depois do resultado: membros, convites, ids que funcionaram, consultas e contadores. */
function wa_ext_record_result(array $task, array $data, string $phone): void
{
    $groupId = (int)($task['group_id'] ?? 0);
    $members = is_array($data['members'] ?? null) ? $data['members'] : [];
    $setMember = $groupId > 0 ? db()->prepare('INSERT INTO wa_extension_group_members (group_id, phone, status) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE status = IF(status = \'in_group\' AND VALUES(status) <> \'in_group\', status, VALUES(status))') : null;
    foreach ((array)($members['in_group'] ?? []) as $p) {
        if ($setMember && ($ph = wa_ext_phone_treated((string)$p)) !== '') {
            $setMember->execute([$groupId, $ph, 'in_group']);
        }
    }
    foreach ((array)($members['not_in_group'] ?? []) as $p) {
        if ($setMember && ($ph = wa_ext_phone_treated((string)$p)) !== '') {
            $setMember->execute([$groupId, $ph, 'fora']);
        }
    }
    foreach ((array)($members['without_whatsapp'] ?? []) as $p) {
        $ph = wa_ext_phone_treated((string)$p);
        if ($ph === '') {
            continue;
        }
        wa_ext_contact_upsert($ph, ['no_whatsapp_at' => date('Y-m-d H:i:s')]);
        if ($setMember) {
            $setMember->execute([$groupId, $ph, 'sem_whatsapp']);
        }
    }
    $invites = 0;
    foreach ((array)($data['invites'] ?? []) as $inv) {
        if (!is_array($inv) || empty($inv['sent'])) {
            continue;
        }
        $ph = wa_ext_phone_treated((string)($inv['phone'] ?? ''));
        if ($ph === '') {
            continue;
        }
        $invites++;
        wa_ext_contact_upsert($ph, ['last_invite_at' => date('Y-m-d H:i:s'), 'last_invite_by' => $phone !== '' ? $phone : null]);
        if ($setMember) {
            $setMember->execute([$groupId, $ph, 'convidado']);
        }
    }
    foreach ((array)($data['resolved_ids'] ?? []) as $r) {
        if (!is_array($r) || empty($r['ok'])) {
            continue;
        }
        $ph = wa_ext_phone_treated((string)($r['phone'] ?? ''));
        $wid = trim((string)($r['wid'] ?? ''));
        if ($ph !== '' && $wid !== '') {
            wa_ext_contact_upsert($ph, ['wid' => mb_substr($wid, 0, 60), 'wid_source' => mb_substr((string)($r['source'] ?? ''), 0, 40), 'wid_at' => date('Y-m-d H:i:s'), 'no_whatsapp_at' => null]);
        }
    }
    $set = ['invites_count = ?'];
    $vals = [$invites];
    if (array_key_exists('lookups', $data)) {
        $set[] = 'lookups = ?';
        $vals[] = (int)$data['lookups'];
    }
    $g = is_array($data['group'] ?? null) ? $data['group'] : [];
    if (array_key_exists('created', $g)) {
        $set[] = 'new_group = ?';
        $vals[] = !empty($g['created']) ? 1 : 0;
    }
    $vals[] = (int)$task['id'];
    db()->prepare('UPDATE wa_extension_tasks SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($vals);
}

// ---------------------------------------------------------------------------
// Variações de texto (o #CAP continua no fim)
// ---------------------------------------------------------------------------

function wa_ext_message_variant(string $msg): string
{
    $cta = 'Reaja a esta mensagem com qualquer emoji para demonstrar interesse.';
    $alts = [
        $cta,
        'Tem interesse? Deixe uma reação (qualquer emoji) nesta mensagem.',
        'Se tiver interesse e disponibilidade, reaja a esta mensagem com qualquer emoji.',
    ];
    $msg = strpos($msg, $cta) !== false ? str_replace($cta, $alts[random_int(0, count($alts) - 1)], $msg) : $msg;
    $heads = ['', "Nova oportunidade de atendimento domiciliar.\n\n", "Oportunidade de atendimento:\n\n"];
    return $heads[random_int(0, count($heads) - 1)] . $msg;
}

function wa_ext_invite_text_variant(): string
{
    $alts = [
        'Olá! Não consegui te adicionar automaticamente ao grupo "{grupo}" da MultiLife Care. Entre por este convite: {link}',
        'Oi! Tentei te colocar no grupo "{grupo}" da MultiLife Care, mas não deu. Se quiser participar, o convite é este: {link}',
        'Olá, tudo bem? Este é o convite para o grupo "{grupo}" da MultiLife Care: {link}',
    ];
    return $alts[random_int(0, count($alts) - 1)];
}
