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
 *  - tetos por número: grupos por hora e por dia (aquecimento opcional, desligado por padrão), pessoas adicionadas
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
    'task_gap_min_sec' => 30,  // pausa sorteada entre o resultado de uma tarefa e a entrega da próxima (mesmo número)
    'task_gap_max_sec' => 120, // (nunca fixa: sorteada de novo a cada tarefa)
    'reconnect_rest_min' => 10, // descanso (minutos) depois que o WhatsApp Web do número reconecta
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
    // 1 = SEM o aquecimento (padrão). 0 = aquecimento ligado: número novo ou liberado depois de
    // restrição cria no máximo 5 grupos/dia nos dias 1-2 e 10 nos dias 3-5, depois o teto do dia.
    'warmup_skip' => 1,
    // 1 = SEM o teto de grupos novos por dia (padrão). 0 = vale o groups_day.
    'groups_day_skip' => 1,
    // 1 = SEM o teto de pessoas colocadas em grupos por dia (padrão). 0 = vale o adds_day.
    'adds_day_skip' => 1,
    'suspend_hours' => 24,     // suspensão depois de restrição (liberação manual)
];

/** Códigos de erro do WhatsApp que indicam limite ou restrição do número (param o número). */
const WA_EXT_LIMIT_CODES = ['rate-overlimit', 'rate_overlimit', 'account_reachout_restricted', 'account_restricted', 'reachout_restricted', 'too_many_requests', 'rate_limit'];

/**
 * error_code da extensão 0.7.0 que só ADIAM a tarefa (não é falha do card e não para o número):
 * a tarefa volta para a fila com o mesmo task_id depois do retry_after.
 */
const WA_EXT_POSTPONE_CODES = ['cap_reached', 'wa_paused', 'chats_not_loaded', 'extension_unavailable'];

/** Piso da pausa entre tarefas do mesmo número: nunca é furado (nem pela configuração, nem pela tela). */
const WA_EXT_TASK_GAP_FLOOR = 30;

/** Adiamento sem retry_after: espera isto (nunca em loop curto). */
const WA_EXT_POSTPONE_DEFAULT_SECONDS = 600;

/**
 * Quanto tempo sem WhatsApp pronto conta como reconexão: sem nenhum contato da extensão
 * (folga para aba em segundo plano, que fala 1x por minuto) ou com ela dizendo "não pronto".
 */
const WA_EXT_RECONNECT_SILENCE_SECONDS = 90;
const WA_EXT_RECONNECT_NOT_READY_SECONDS = 30;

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
        'gap_min_sec' => [60, 3600], 'gap_max_sec' => [60, 7200], 'task_gap_min_sec' => [WA_EXT_TASK_GAP_FLOOR, 600], 'task_gap_max_sec' => [WA_EXT_TASK_GAP_FLOOR, 600], 'reconnect_rest_min' => [0, 120], 'groups_hour' => [1, 30], 'groups_day' => [1, 60],
        'adds_day' => [1, 600], 'people_per_task' => [1, 10], 'invites_day' => [0, 100], 'invite_person_days' => [1, 60],
        'action_min_ms' => [1000, 60000], 'action_max_ms' => [1000, 120000], 'hour_start' => [0, 23], 'hour_end' => [1, 24],
        'warmup_skip' => [0, 1], 'groups_day_skip' => [0, 1], 'adds_day_skip' => [0, 1], 'suspend_hours' => [1, 168],
    ];
    $vals = [];
    foreach ($ranges as $k => [$lo, $hi]) {
        // Caixa de marcar: desmarcada não vem no formulário (= 0).
        $v = array_key_exists($k, $in) ? (int)$in[$k] : (in_array($k, ['warmup_skip', 'groups_day_skip', 'adds_day_skip'], true) ? 0 : wa_ext_limit($k));
        $vals[$k] = max($lo, min($hi, $v));
    }
    if ($vals['gap_max_sec'] < $vals['gap_min_sec']) {
        $vals['gap_max_sec'] = $vals['gap_min_sec'];
    }
    // Pausa entre tarefas nunca fixa: a faixa sorteada tem pelo menos 30 s de largura.
    if ($vals['task_gap_max_sec'] < $vals['task_gap_min_sec'] + 30) {
        $vals['task_gap_max_sec'] = $vals['task_gap_min_sec'] + 30;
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
    // 0.7.0: o que a extensão informa no claim, pausa depois de cada resultado, tentativas e adiamentos.
    wa_ext_add_column('wa_extension_devices', 'ext_reason', 'VARCHAR(30) NULL');
    wa_ext_add_column('wa_extension_devices', 'ext_until', 'VARCHAR(40) NULL');
    wa_ext_add_column('wa_extension_devices', 'ext_next_create_at', 'DATETIME NULL');
    wa_ext_add_column('wa_extension_devices', 'ext_heartbeat_at', 'DATETIME NULL');
    wa_ext_add_column('wa_extension_devices', 'last_result_at', 'DATETIME NULL');
    // 0.7.1: pausa sorteada entre tarefas do mesmo número (nunca fixa) e a que a extensão informa.
    wa_ext_add_column('wa_extension_devices', 'task_gap_until', 'DATETIME NULL');
    wa_ext_add_column('wa_extension_devices', 'ext_next_task_at', 'DATETIME NULL');
    wa_ext_add_column('wa_extension_devices', 'recent_gaps', 'VARCHAR(100) NULL');
    // Reconexão: último contato com o WhatsApp pronto e até quando o número descansa.
    wa_ext_add_column('wa_extension_devices', 'last_ready_at', 'DATETIME NULL');
    wa_ext_add_column('wa_extension_devices', 'rest_until', 'DATETIME NULL');
    wa_ext_add_column('wa_extension_tasks', 'result_attempt', 'INT NULL');
    wa_ext_add_column('wa_extension_tasks', 'postponed_reason', 'VARCHAR(255) NULL');
    wa_ext_add_column('wa_extension_tasks', 'postponed_count', 'INT NOT NULL DEFAULT 0');
    wa_ext_add_column('wa_extension_tasks', 'group_created_at', 'DATETIME NULL');
    // Uso real por número (grupos criados, pessoas adicionadas, convites), contado pelos eventos.
    db()->exec("CREATE TABLE IF NOT EXISTS wa_extension_usage (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        phone VARCHAR(20) NOT NULL,
        kind VARCHAR(10) NOT NULL COMMENT 'group | add | invite',
        qty INT NOT NULL DEFAULT 1,
        task_id VARCHAR(64) NULL,
        at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_wa_ext_usage_phone (phone, at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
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
    // Equipe em cada grupo: quem a extensão confirmou como admin (pode enviar nele).
    db()->exec("CREATE TABLE IF NOT EXISTS wa_extension_group_admins (
        group_id BIGINT UNSIGNED NOT NULL,
        phone VARCHAR(20) NOT NULL,
        status VARCHAR(10) NOT NULL COMMENT 'admin | fora',
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (group_id, phone)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Última vez que se tentou adicionar/convidar quem ficou de fora (não insiste a cada captação).
    wa_ext_add_column('wa_extension_group_admins', 'tried_at', 'DATETIME NULL');
}

// ---------------------------------------------------------------------------
// Equipe nos grupos: o mesmo grupo serve para todos os números que captam
// ---------------------------------------------------------------------------

/** Números das extensões em uso (30 dias): entram como admin em todo grupo de captação. */
function wa_ext_team_numbers(): array
{
    $out = [];
    foreach (wa_ext_devices() as $d) {
        if ($d['last_claim_at'] !== null && (int)$d['idle_s'] <= 30 * 86400 && ($n = wa_ext_phone_treated((string)$d['phone'])) !== '') {
            $out[wa_ext_key($n)] = $n;
        }
    }
    return array_values($out);
}

/** Situação da equipe no grupo: [chave do número => 'admin' | 'fora']. */
function wa_ext_group_admins(int $groupId): array
{
    if ($groupId <= 0) {
        return [];
    }
    $st = db()->prepare('SELECT phone, status FROM wa_extension_group_admins WHERE group_id = ?');
    $st->execute([$groupId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[wa_ext_key((string)$r['phone'])] = (string)$r['status'];
    }
    return $out;
}

/** Quem da equipe ficou de fora e já teve uma tentativa de entrada há menos de N dias (invite_person_days). */
function wa_ext_admins_tried_recently(int $groupId): array
{
    $st = db()->prepare('SELECT phone FROM wa_extension_group_admins WHERE group_id = ? AND tried_at > DATE_SUB(NOW(), INTERVAL ' . max(1, wa_ext_limit('invite_person_days')) . ' DAY)');
    $st->execute([$groupId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $p) {
        $out[wa_ext_key((string)$p)] = true;
    }
    return $out;
}

/** Este número pode enviar neste grupo? (criou, é admin confirmado, ou o grupo ainda é só uma reserva sem dono) */
function wa_ext_can_send_in(array $group, string $phone): bool
{
    $k = wa_ext_key($phone);
    $owner = (string)($group['owner_phone'] ?? '');
    if ($owner !== '' && wa_ext_key($owner) === $k) {
        return true;
    }
    if ((string)($group['evolution_group_jid'] ?? '') === '') {
        return $owner === '';
    }
    return (wa_ext_group_admins((int)$group['id'])[$k] ?? '') === 'admin';
}

/** A extensão deste número pode trabalhar agora? (online, sem suspensão nem pausa dela) */
function wa_ext_available(string $phone): bool
{
    $s = $phone !== '' ? wa_ext_device_state($phone) : ['online' => false];
    if (!$s['online']) {
        return false;
    }
    $d = wa_ext_device_row((string)$s['phone']);
    return $d !== null && $d['suspended_at'] === null && (int)$d['ext_paused'] !== 1;
}

/**
 * Quem ficou como admin, pelo resultado da extensão:
 * admins = {promoted, already, not_in_group} (as duas primeiras são quantidades).
 * @return array<string,string> telefone => 'admin' | 'fora'; vazio para quem não dá para afirmar
 */
function wa_ext_admins_from_result(array $sent, $res): array
{
    if (!is_array($res)) {
        return [];
    }
    $out = [];
    $miss = [];
    foreach ((array)($res['not_in_group'] ?? []) as $p) {
        $miss[wa_ext_key(is_array($p) ? (string)($p['phone'] ?? '') : (string)$p)] = true;
    }
    $n = static fn($v): int => is_array($v) ? count($v) : (int)$v;
    $confirmed = $n($res['promoted'] ?? 0) + $n($res['already'] ?? 0);
    $rest = [];
    foreach ($sent as $p) {
        $p = (string)$p;
        if (isset($miss[wa_ext_key($p)])) {
            $out[$p] = 'fora';
        } else {
            $rest[] = $p;
        }
    }
    // Só confirma quando a conta fecha: com uma promoção que falhou não dá para saber de quem.
    if ($rest && $confirmed >= count($rest)) {
        foreach ($rest as $p) {
            $out[$p] = 'admin';
        }
    }
    return $out;
}

/** Grava, depois do resultado, quem é admin do grupo. */
function wa_ext_record_admins(array $task, array $data, string $sender): void
{
    $groupId = (int)($task['group_id'] ?? 0);
    if ($groupId <= 0) {
        return;
    }
    $code = (string)($data['error_code'] ?? '');
    $tried = [];
    if ($sender !== '' && in_array($code, ['not_admin', 'group_not_found'], true)) {
        // Saiu do grupo ou perdeu o admin: a próxima captação volta a passar pelo dono.
        $set = [wa_ext_phone_treated($sender) => 'fora'];
    } else {
        $payload = json_decode((string)($task['payload'] ?? ''), true) ?: [];
        $set = wa_ext_admins_from_result((array)($payload['admins'] ?? []), $data['admins'] ?? null);
        if (!empty($data['ok']) && $sender !== '') {
            $set[wa_ext_phone_treated($sender)] = 'admin'; // enviou no grupo fechado
        }
        // Da equipe e também na lista de pessoas = esta tarefa tentou adicionar ou convidar.
        foreach ((array)($payload['professionals'] ?? []) as $x) {
            $tried[wa_ext_key(is_array($x) ? (string)($x['phone'] ?? '') : (string)$x)] = true;
        }
    }
    // Quem era admin e saiu pode ser adicionado de novo já na próxima (tried_at zera; vem antes do status).
    $st = db()->prepare("INSERT INTO wa_extension_group_admins (group_id, phone, status, tried_at) VALUES (?, ?, ?, IF(? = 1, NOW(), NULL))
        ON DUPLICATE KEY UPDATE tried_at = IF(status = 'admin' AND VALUES(status) = 'fora', NULL, COALESCE(VALUES(tried_at), tried_at)), status = VALUES(status)");
    foreach ($set as $p => $status) {
        if ((string)$p !== '') {
            $st->execute([$groupId, (string)$p, $status, isset($tried[wa_ext_key((string)$p)]) ? 1 : 0]);
        }
    }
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
            TIMESTAMPDIFF(HOUR, d.warmup_started_at, NOW()) AS warmup_h,
            TIMESTAMPDIFF(SECOND, NOW(), d.ext_next_create_at) AS ext_create_s,
            TIMESTAMPDIFF(SECOND, d.last_result_at, NOW()) AS since_result_s,
            TIMESTAMPDIFF(SECOND, NOW(), d.task_gap_until) AS task_gap_s,
            TIMESTAMPDIFF(SECOND, NOW(), d.rest_until) AS rest_s,
            TIMESTAMPDIFF(SECOND, NOW(), d.ext_next_task_at) AS ext_task_s
        FROM wa_extension_devices d WHERE d.phone = ?");
    $st->execute([$phone]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Registra uso real do número (grupo criado, pessoas adicionadas, convites enviados). */
function wa_ext_usage_add(string $phone, string $kind, int $qty, string $taskId = ''): void
{
    if ($phone === '' || $qty <= 0) {
        return;
    }
    db()->prepare('INSERT INTO wa_extension_usage (phone, kind, qty, task_id) VALUES (?, ?, ?, ?)')
        ->execute([$phone, $kind, $qty, $taskId !== '' ? mb_substr($taskId, 0, 64) : null]);
}

/** Grupo criado por esta tarefa: conta uma vez só (group_ready e task_result trazem o mesmo). */
function wa_ext_mark_group_created(array $task, string $phone): void
{
    $st = db()->prepare('UPDATE wa_extension_tasks SET group_created_at = NOW(), new_group = 1 WHERE id = ? AND group_created_at IS NULL');
    $st->execute([(int)$task['id']]);
    if ($st->rowCount() === 1) {
        wa_ext_usage_add($phone !== '' ? $phone : (string)($task['claimed_by_phone'] ?? ''), 'group', 1, (string)$task['task_id']);
    }
}

/**
 * Contadores do número na última 1 h e nas últimas 24 h: o uso real (eventos) mais o que
 * está em execução agora (estimado pela tarefa entregue). Fica o maior entre isso e o
 * que a extensão informa no claim (counters).
 */
function wa_ext_counters(string $phone): array
{
    $st = db()->prepare("SELECT
            COALESCE(SUM(CASE WHEN kind = 'group' AND at >= DATE_SUB(NOW(), INTERVAL 1 HOUR) THEN qty ELSE 0 END), 0) AS groups_hour,
            COALESCE(SUM(CASE WHEN kind = 'group' THEN qty ELSE 0 END), 0) AS groups_day,
            COALESCE(SUM(CASE WHEN kind = 'add' THEN qty ELSE 0 END), 0) AS adds_day,
            COALESCE(SUM(CASE WHEN kind = 'invite' THEN qty ELSE 0 END), 0) AS invites_day
        FROM wa_extension_usage WHERE phone = ? AND at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)");
    $st->execute([$phone]);
    $c = array_map('intval', (array)$st->fetch(PDO::FETCH_ASSOC));
    $fl = db()->prepare("SELECT COALESCE(SUM(new_group = 1 AND group_created_at IS NULL), 0) AS g, COALESCE(SUM(COALESCE(adds_count, 0)), 0) AS a
        FROM wa_extension_tasks WHERE claimed_by_phone = ? AND type = 'captacao' AND status IN ('entregue','recebida','executando')");
    $fl->execute([$phone]);
    $f = (array)$fl->fetch(PDO::FETCH_ASSOC);
    $c['groups_hour'] = (int)($c['groups_hour'] ?? 0) + (int)($f['g'] ?? 0);
    $c['groups_day'] = (int)($c['groups_day'] ?? 0) + (int)($f['g'] ?? 0);
    $c['adds_day'] = (int)($c['adds_day'] ?? 0) + (int)($f['a'] ?? 0);
    $dev = wa_ext_device_row($phone);
    $ext = $dev ? json_decode((string)($dev['ext_counters'] ?? ''), true) : null;
    if (is_array($ext)) {
        foreach (['groups_hour', 'groups_day', 'adds_day', 'invites_day'] as $k) {
            $c[$k] = max((int)($c[$k] ?? 0), (int)($ext[$k] ?? 0));
        }
    }
    return $c + ['groups_hour' => 0, 'groups_day' => 0, 'adds_day' => 0, 'invites_day' => 0];
}

/** Aquecimento ligado? (Padrão: desligado, sem o limite de 5/10 grupos por dia no começo.) */
function wa_ext_warmup_on(): bool
{
    return wa_ext_limit('warmup_skip') !== 1;
}

/** Teto de grupos por dia ligado? (Padrão: desligado, sem limite de grupos novos por dia.) */
function wa_ext_day_cap_on(): bool
{
    return wa_ext_limit('groups_day_skip') !== 1;
}

/** Teto de pessoas colocadas em grupos por dia ligado? (Padrão: desligado.) */
function wa_ext_adds_cap_on(): bool
{
    return wa_ext_limit('adds_day_skip') !== 1;
}

/**
 * Teto de grupos do dia, com o aquecimento do número (se ligado).
 * Sem teto diário e sem aquecimento: PHP_INT_MAX (sem limite por dia).
 */
function wa_ext_groups_day_cap(?array $dev): int
{
    $cap = wa_ext_day_cap_on() ? wa_ext_limit('groups_day') : PHP_INT_MAX;
    if (wa_ext_warmup_on() && $dev && $dev['warmup_started_at'] !== null) {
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
 * Segundos até a próxima entrega deste número: o maior entre a pausa sorteada pelo sistema
 * (task_gap_until), o next_task_at da extensão, o piso de 30 s desde o último resultado e o
 * descanso depois de reconectar (rest_until).
 */
function wa_ext_task_pause(?array $dev): int
{
    if (!$dev) {
        return 0;
    }
    $floor = $dev['since_result_s'] !== null ? WA_EXT_TASK_GAP_FLOOR - (int)$dev['since_result_s'] : 0;
    return max(0, (int)($dev['task_gap_s'] ?? 0), (int)($dev['ext_task_s'] ?? 0), (int)($dev['rest_s'] ?? 0), $floor);
}

/**
 * Depois de cada task_result: sorteia a pausa até a próxima entrega deste número
 * (task_gap_min_sec a task_gap_max_sec, nunca abaixo de 30 s) e evita repetir um dos
 * últimos 5 sorteios, para não virar um intervalo fixo. Devolve os segundos sorteados.
 */
function wa_ext_draw_task_gap(string $phone): int
{
    if ($phone === '') {
        return 0;
    }
    $min = max(WA_EXT_TASK_GAP_FLOOR, wa_ext_limit('task_gap_min_sec'));
    $max = max($min + 30, wa_ext_limit('task_gap_max_sec'));
    $st = db()->prepare('SELECT recent_gaps FROM wa_extension_devices WHERE phone = ?');
    $st->execute([$phone]);
    $recent = array_values(array_filter(array_map('intval', explode(',', (string)($st->fetchColumn() ?: '')))));
    $gap = random_int($min, $max);
    for ($i = 0; $i < 20 && in_array($gap, $recent, true); $i++) {
        $gap = random_int($min, $max);
    }
    $recent = array_slice(array_merge([$gap], $recent), 0, 5);
    db()->prepare('UPDATE wa_extension_devices SET last_result_at = NOW(), task_gap_until = DATE_ADD(NOW(), INTERVAL ? SECOND), recent_gaps = ? WHERE phone = ?')
        ->execute([$gap, implode(',', $recent), $phone]);
    return $gap;
}

/** Data/hora de Brasília daqui a N segundos (para os avisos). */
function wa_ext_when(int $secs): string
{
    $d = new DateTime('@' . (time() + max(0, $secs)));
    $d->setTimezone(new DateTimeZone('America/Sao_Paulo'));
    return $d->format('d/m H:i');
}

/** Texto padrão do aviso de número suspenso (onde e quando liberar). */
function wa_ext_suspended_text(string $phone, string $code): string
{
    return 'Número ' . $phone . ' suspenso por restrição do WhatsApp' . ($code !== '' ? ' (' . $code . ')' : '') . '. '
        . 'Nenhuma tarefa sai por ele até alguém liberar no painel da extensão (⚙), de preferência depois de ' . wa_ext_limit('suspend_hours') . ' h; '
        . 'o sistema libera junto. Também dá para liberar em Configurações → Extensão do WhatsApp.';
}

/**
 * O número pode receber agora uma tarefa deste tipo?
 *  - create:  captação que pode CRIAR grupo (o grupo ainda não tem gid): intervalo sorteado
 *             entre criações (o maior entre o do sistema e o next_create_at da extensão) e
 *             tetos de grupos por hora/dia;
 *  - reuse:   captação em grupo que já existe: sem o intervalo de criação, mas com o teto de
 *             pessoas adicionadas por dia;
 *  - message: mensagem_grupo (ex.: CAPTAÇÃO FINALIZADA).
 * Para todos: número suspenso/pausado, horário de envio, uma tarefa por vez por número e
 * pausa SORTEADA (task_gap_min_sec a task_gap_max_sec, nunca abaixo de 30 s) depois do
 * último task_result do número; vale o maior entre ela e o next_task_at da extensão.
 * ('captacao' = create e 'mensagem_grupo' = message, para quem chama com o tipo da tarefa.)
 * $ignoreHours: tarefa de automação de teste que pode rodar fora do horário de envio
 * (o resto continua valendo: suspensão, pausas, intervalos e tetos).
 *
 * @return array{ok:bool, reason:string, wait:int, message:string}
 */
function wa_ext_gate(string $phone, string $kind = 'create', bool $ignoreHours = false): array
{
    $kind = ['captacao' => 'create', 'mensagem_grupo' => 'message'][$kind] ?? $kind;
    $dev = $phone !== '' ? wa_ext_device_row($phone) : null;
    $no = static fn(string $r, int $w, string $m) => ['ok' => false, 'reason' => $r, 'wait' => max(0, $w), 'message' => $m];
    if ($dev && $dev['suspended_at'] !== null) {
        return $no('number_suspended', max(0, (int)$dev['suspended_s']), wa_ext_suspended_text($phone, (string)($dev['suspended_reason'] ?? '')));
    }
    if ($dev && (int)$dev['ext_paused'] === 1) {
        return $no('number_suspended', 3600, 'A extensão do número ' . $phone . ' está pausada (freio dela). Libere no painel da extensão (⚙).');
    }
    // Horário de envio: não vale para tarefas de automação de teste marcada "fora do horário".
    $off = $ignoreHours ? 0 : wa_ext_off_hours_seconds();
    if ($off > 0) {
        return $no('off_hours', $off, 'Fora do horário de envio (' . wa_ext_limit('hour_start') . 'h às ' . wa_ext_limit('hour_end') . 'h, Brasília). Sai a partir de ' . wa_ext_when($off) . '.');
    }
    if ($phone === '' || !$dev) {
        return ['ok' => true, 'reason' => '', 'wait' => 0, 'message' => ''];
    }
    // Uma tarefa por vez por número.
    $busy = db()->prepare("SELECT COUNT(*) FROM wa_extension_tasks WHERE claimed_by_phone = ? AND status IN ('entregue','recebida','executando')");
    $busy->execute([$phone]);
    if ((int)$busy->fetchColumn() > 0) {
        return $no('cooldown', 30, 'O número ' . $phone . ' está executando outra tarefa; esta sai depois que ela terminar.');
    }
    if ($kind === 'base') {
        // Só o que vale para qualquer tarefa (o claim confere o resto por tipo de tarefa).
        return ['ok' => true, 'reason' => '', 'wait' => 0, 'message' => ''];
    }
    // Pausa sorteada depois do último resultado do número (o maior entre o sorteio do
    // sistema, o next_task_at da extensão e o piso de 30 s).
    $pause = wa_ext_task_pause($dev);
    $pauseMsg = 'Pausa entre tarefas do número ' . $phone . ': a próxima sai a partir de ' . wa_ext_when($pause) . ' (em ' . $pause . ' s).';
    if ($pause > 0 && (int)($dev['rest_s'] ?? 0) >= $pause) {
        $pauseMsg = 'O WhatsApp Web do número ' . $phone . ' acabou de conectar: descanso de segurança antes de captar. A próxima sai a partir de ' . wa_ext_when($pause) . ' (cerca de ' . (int)ceil($pause / 60) . ' min).';
    }
    if ($kind !== 'create' && $pause > 0) {
        return $no('cooldown', $pause, $pauseMsg);
    }
    if ($kind === 'message') {
        return ['ok' => true, 'reason' => '', 'wait' => 0, 'message' => ''];
    }
    if ((int)$dev['limit_s'] > 0) {
        $w = max((int)$dev['limit_s'], $pause);
        return $no('cap_reached', $w, 'A extensão do número ' . $phone . ' chegou no teto dela. Sai a partir de ' . wa_ext_when($w) . '.');
    }
    $c = wa_ext_counters($phone);
    if ($kind === 'create') {
        // Grupo novo: vale o que terminar por último entre o intervalo de criação e a pausa entre tarefas.
        $cool = max((int)$dev['cooldown_s'], (int)($dev['ext_create_s'] ?? 0));
        if (max($cool, $pause) > 0) {
            $w = max($cool, $pause);
            return $no('cooldown', $w, $cool >= $pause
                ? 'Intervalo de segurança entre grupos novos do número ' . $phone . ': o próximo grupo sai a partir de ' . wa_ext_when($w) . ' (cerca de ' . (int)ceil($w / 60) . ' min).'
                : $pauseMsg);
        }
        $dayCap = wa_ext_groups_day_cap($dev);
        if ($c['groups_hour'] >= wa_ext_limit('groups_hour')) {
            return $no('cap_reached', 900, 'Teto de ' . wa_ext_limit('groups_hour') . ' grupos novos por hora do número ' . $phone . ' atingido. O próximo sai quando a hora liberar.');
        }
        if ($c['groups_day'] >= $dayCap) {
            $byWarmup = !wa_ext_day_cap_on() || $dayCap < wa_ext_limit('groups_day');
            return $no('cap_reached', 3600, 'Teto de ' . $dayCap . ' grupos novos por dia do número ' . $phone . ' atingido' . ($byWarmup ? ' (aquecimento do número)' : '') . '. O próximo sai quando o dia liberar.');
        }
    }
    if (wa_ext_adds_cap_on() && $c['adds_day'] >= wa_ext_limit('adds_day')) {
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
        'summary' => wa_ext_suspended_text($phone, $code) . ' As captações deste número ficam na fila (adiadas, não contam como falha).',
        'details' => ['tarefa' => $taskId, 'codigo' => $code],
    ]);
}

/** Libera o número suspenso. Ele volta com a pausa mínima antes da próxima (e com aquecimento, se ligado). */
function wa_ext_device_release(string $phone, string $by): void
{
    db()->prepare('UPDATE wa_extension_devices SET suspended_at = NULL, suspended_until = NULL, suspended_reason = NULL, limit_until = NULL,
                   ext_paused = 0, warmup_started_at = NOW(), next_task_at = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE phone = ?')
        ->execute([wa_ext_limit('gap_min_sec'), $phone]);
    db()->prepare("UPDATE wa_extension_tasks SET not_before = NULL WHERE status = 'pendente' AND (sender_phone = ? OR claimed_by_phone = ?)")->execute([$phone, $phone]);
    wa_event_log('info', 'captacao', 'extensao_numero_liberado', ['summary' => 'Número ' . $phone . ' liberado por ' . $by . (wa_ext_warmup_on() ? ' (volta com aquecimento)' : '')]);
}

/**
 * Restrição/limite do WhatsApp no resultado (para o número)? Devolve o código ou ''.
 * 0.7.0: error_code "wa_limit" + wa_error_code. 0.6.0: o código vinha só no texto do erro.
 * retry_later sozinho NÃO é restrição (ver wa_ext_result_kind).
 */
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
    if ((string)($data['error_code'] ?? '') === 'wa_limit') {
        return (string)($data['wa_error_code'] ?? '') !== '' ? mb_substr((string)$data['wa_error_code'], 0, 60) : 'wa_limit';
    }
    return '';
}

/**
 * Como tratar o task_result:
 *  ok         → concluída;
 *  restricted → o WhatsApp avisou limite: para o número e adia a tarefa;
 *  postponed  → retry_later / cap_reached / wa_paused / chats_not_loaded / extension_unavailable:
 *               só adia (mesmo task_id, depois do retry_after), não é falha;
 *  uncertain  → create_uncertain: não reenvia; alerta para conferir no WhatsApp;
 *  failed     → falha do card.
 */
function wa_ext_result_kind(array $data): string
{
    if (!empty($data['ok'])) {
        return 'ok';
    }
    if (wa_ext_limit_code($data) !== '') {
        return 'restricted';
    }
    $code = (string)($data['error_code'] ?? '');
    if ($code === 'create_uncertain') {
        return 'uncertain';
    }
    if (!empty($data['retry_later']) || in_array($code, WA_EXT_POSTPONE_CODES, true)) {
        return 'postponed';
    }
    return 'failed';
}

/** Motivo do adiamento, em português, para o popup, o card e a tela da extensão. */
function wa_ext_postpone_text(array $data, string $phone, int $waitSecs, string $limitCode = ''): string
{
    $who = $phone !== '' ? ' do número ' . $phone : '';
    $when = ' Volta para a fila a partir de ' . wa_ext_when($waitSecs) . '.';
    if ($limitCode !== '') {
        return 'o WhatsApp avisou limite' . $who . ' (' . $limitCode . '). O número foi parado por segurança e a captação continua na fila: '
            . 'ela sai sozinha depois que alguém liberar o número no painel da extensão (de preferência depois de ' . wa_ext_limit('suspend_hours') . ' h).';
    }
    switch ((string)($data['error_code'] ?? '')) {
        case 'cap_reached':
            return 'a extensão' . $who . ' chegou no teto dela (grupos/pessoas/convites do dia).' . $when;
        case 'wa_paused':
            return 'a extensão' . $who . ' está pausada depois de uma restrição do WhatsApp. Sai quando o número for liberado no painel da extensão.';
        case 'chats_not_loaded':
            return 'a lista de conversas do WhatsApp Web' . $who . ' não carregou e a extensão não criou o grupo, para não duplicar.' . $when;
        case 'extension_unavailable':
            return 'a extensão' . $who . ' não podia executar agora (intervalo, teto, horário ou pausa dela).' . $when;
    }
    $c = (string)($data['error_code'] ?? '') ?: (string)($data['wa_error_code'] ?? '');
    return 'a extensão' . $who . ' pediu para tentar mais tarde' . ($c !== '' ? ' (' . $c . ')' : '') . '.' . $when;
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
    $pool = array_values(array_unique(array_filter(array_map(static fn($x) => is_scalar($x) ? wa_ext_phone_treated((string)$x) : '', $pool))));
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
        // Sem WhatsApp: fica de fora até alguém corrigir o telefone no cadastro (outro número
        // = outro contato) ou a extensão achar o id certo (resolved_ids limpa a marca).
        if (!empty($ct['no_whatsapp_at'])) {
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
            $st = db()->prepare('SELECT name, evolution_group_jid, ext_group_ref, owner_phone FROM whatsapp_groups WHERE id = ?');
            $st->execute([$groupId]);
            if ($g = $st->fetch(PDO::FETCH_ASSOC)) {
                if ((string)($g['evolution_group_jid'] ?? '') !== '') {
                    $payload['group']['gid'] = (string)$g['evolution_group_jid'];
                }
                // O ref é um código interno da extensão que criou o grupo: para outro número vale o gid.
                if ((string)($g['owner_phone'] ?? '') !== '' && wa_ext_key((string)$g['owner_phone']) !== wa_ext_key($phone)) {
                    unset($payload['group']['ref']);
                } elseif ((string)($g['ext_group_ref'] ?? '') !== '') {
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
    // Equipe: os números que captam vão como admin, menos quem já está confirmado neste grupo.
    // Quem ficou de fora vai também como pessoa a adicionar (ou convidar), na frente da lista,
    // no máximo uma vez a cada N dias (invite_person_days).
    $selfK = wa_ext_key($phone);
    $admins = [];
    foreach (array_merge((array)($payload['admins'] ?? []), wa_ext_team_numbers()) as $p) {
        $n = wa_ext_phone_treated((string)$p);
        if ($n !== '' && wa_ext_key($n) !== $selfK) {
            $admins[wa_ext_key($n)] = $n;
        }
    }
    $b['list'] = array_values(array_filter($b['list'], static fn($x) => wa_ext_key($x['phone']) !== $selfK && !isset($admins[wa_ext_key($x['phone'])])));
    $inGroup = wa_ext_group_admins($groupId);
    $payload['admins'] = array_values(array_filter($admins, static fn($k) => ($inGroup[$k] ?? '') !== 'admin', ARRAY_FILTER_USE_KEY));
    $recent = in_array('fora', $inGroup, true) ? wa_ext_admins_tried_recently($groupId) : [];
    $missing = array_values(array_filter($admins, static fn($k) => ($inGroup[$k] ?? '') === 'fora' && !isset($recent[$k]), ARRAY_FILTER_USE_KEY));
    if ($missing) {
        $ct = wa_ext_contacts($missing);
        $extra = array_map(static function ($n) use ($ct) {
            $wid = trim((string)($ct[$n]['wid'] ?? ''));
            $last = (string)($ct[$n]['last_invite_at'] ?? '');
            return ['phone' => $n, 'wid' => $wid !== '' ? $wid : $n . '@c.us', 'verified' => $wid !== '' || wa_ext_phone_is_br_mobile($n), 'verified_at' => null,
                'invite' => $last === '' || strtotime($last) <= time() - wa_ext_limit('invite_person_days') * 86400];
        }, $missing);
        $b['list'] = array_slice(array_merge($extra, $b['list']), 0, max(1, wa_ext_limit('people_per_task')));
    }
    $payload['professionals'] = $b['list'];
    $opt = is_array($payload['options'] ?? null) ? $payload['options'] : [];
    $people = max(1, wa_ext_limit('people_per_task'));
    // Lista toda verificada: a extensão não consulta ninguém. Se algum número não estiver
    // verificado (fixo, estrangeiro), ela consulta só esse (e guarda por 30 dias).
    $opt['skip_lookup'] = $b['list'] !== [] && !in_array(false, array_column($b['list'], 'verified'), true);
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
    // Não adicionados por causa do teto diário de adições: não marca nada (vão numa tarefa futura).
    $skipped = array_flip(array_filter(array_map(static fn($p) => wa_ext_phone_treated((string)$p), (array)($members['skipped_by_cap'] ?? []))));
    foreach ((array)($members['not_in_group'] ?? []) as $p) {
        if ($setMember && ($ph = wa_ext_phone_treated((string)$p)) !== '' && !isset($skipped[$ph])) {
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
    // Pessoas adicionadas de fato nesta entrega: as que foram mandadas e agora estão no grupo.
    $adds = 0;
    if ((string)$task['type'] === 'captacao') {
        $sentPl = json_decode((string)($task['payload'] ?? ''), true) ?: [];
        $sent = [];
        foreach ((array)($sentPl['professionals'] ?? []) as $x) {
            $ph = wa_ext_phone_treated(is_array($x) ? (string)($x['phone'] ?? '') : (string)$x);
            if ($ph !== '') {
                $sent[$ph] = true;
            }
        }
        foreach ((array)($members['in_group'] ?? []) as $p) {
            $ph = wa_ext_phone_treated((string)$p);
            if ($ph !== '' && isset($sent[$ph]) && !isset($skipped[$ph])) {
                $adds++;
            }
        }
    }
    $usagePhone = $phone !== '' ? $phone : (string)($task['claimed_by_phone'] ?? '');
    wa_ext_usage_add($usagePhone, 'add', $adds, (string)$task['task_id']);
    wa_ext_usage_add($usagePhone, 'invite', $invites, (string)$task['task_id']);
    $set = ['invites_count = ?', 'adds_count = ?'];
    $vals = [$invites, $adds];
    if (array_key_exists('lookups', $data)) {
        $set[] = 'lookups = ?';
        $vals[] = (int)$data['lookups'];
    }
    $g = is_array($data['group'] ?? null) ? $data['group'] : [];
    if (array_key_exists('created', $g) && empty($g['created'])) {
        $set[] = 'new_group = IF(group_created_at IS NULL, 0, new_group)';
    }
    $vals[] = (int)$task['id'];
    db()->prepare('UPDATE wa_extension_tasks SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($vals);
    if (!empty($g['created'])) {
        wa_ext_mark_group_created($task, $usagePhone);
    }
}

/** Situação dos membros/convites de um disparo da extensão, para o card. '' se não houver. */
function wa_ext_log_members_html(int $logId): string
{
    static $hasCol = null;
    if ($logId <= 0) {
        return '';
    }
    try {
        if ($hasCol === null) {
            $hasCol = (bool)db()->query("SHOW COLUMNS FROM demand_dispatch_logs LIKE 'ext_members'")->fetch();
        }
        if (!$hasCol) {
            return '';
        }
        $st = db()->prepare("SELECT ext_members FROM demand_dispatch_logs WHERE id = ? AND via = 'extensao'");
        $st->execute([$logId]);
        $m = json_decode((string)($st->fetchColumn() ?: ''), true);
    } catch (Throwable $e) {
        return '';
    }
    if (!is_array($m)) {
        return '';
    }
    $names = [];
    $name = static function (string $phone) use (&$names): string {
        $ph = wa_ext_phone_treated($phone);
        if ($ph === '') {
            return h($phone);
        }
        if (!array_key_exists($ph, $names)) {
            $names[$ph] = '';
            try {
                $st = db()->prepare("SELECT name FROM users WHERE REPLACE(REPLACE(REPLACE(REPLACE(phone, '-', ''), ' ', ''), '(', ''), ')', '') LIKE ? LIMIT 1");
                $st->execute(['%' . substr($ph, -8)]);
                $names[$ph] = trim((string)($st->fetchColumn() ?: ''));
            } catch (Throwable $e) {}
        }
        return h($names[$ph] !== '' ? $names[$ph] . ' (' . $ph . ')' : $ph);
    };
    $list = static fn(array $phones) => implode(', ', array_map(static fn($p) => $name((string)$p), $phones));
    $out = [];
    $in = (array)($m['in_group'] ?? []);
    if ($in) {
        $out[] = 'No grupo: ' . count($in);
    }
    $wo = (array)($m['without_whatsapp'] ?? []);
    if ($wo) {
        $out[] = 'Sem WhatsApp (não vão mais em captações de grupo até corrigir o telefone): ' . $list($wo);
    }
    $skip = (array)($m['skipped_by_cap'] ?? []);
    if ($skip) {
        $out[] = 'Ficaram para a próxima captação (teto diário de adições): ' . $list($skip);
    }
    $inv = is_array($m['invites'] ?? null) ? $m['invites'] : [];
    $sent = [];
    $notSent = [];
    foreach ($inv as $i) {
        if (!is_array($i) || ($i['phone'] ?? '') === '') {
            continue;
        }
        if (!empty($i['sent'])) {
            $sent[] = (string)$i['phone'];
            continue;
        }
        $r = (string)($i['reason'] ?? '') ?: (string)($i['error'] ?? '');
        $why = [
            'recent' => 'já recebeu convite nos últimos 7 dias', 'invited_recently' => 'já recebeu convite nos últimos 7 dias', 'already_invited' => 'já recebeu convite nos últimos 7 dias',
            'cap_reached' => 'teto diário de convites', 'invites_day' => 'teto diário de convites', 'max_invites' => 'teto diário de convites',
            'invite_disabled' => 'convite desligado nesta tarefa', 'no_link' => 'sem link de convite',
        ][$r] ?? ($r !== '' ? $r : 'não enviado');
        $notSent[] = $name((string)$i['phone']) . ' — ' . h($why);
    }
    $notIn = array_values(array_diff(array_map('strval', (array)($m['not_in_group'] ?? [])), array_map('strval', array_column($inv, 'phone'))));
    if ($sent) {
        $out[] = 'Convite enviado no privado: ' . $list($sent);
    }
    if ($notSent) {
        $out[] = 'Convite NÃO enviado: ' . implode('; ', $notSent);
    }
    if ($notIn) {
        $out[] = 'Não entraram e sem convite registrado: ' . $list($notIn);
    }
    return $out ? '<div style="font-size:12px;color:hsl(var(--muted-foreground));line-height:1.45;white-space:normal;min-width:240px;max-width:900px">'
        . '<strong>Extensão do WhatsApp:</strong><br>' . implode('<br>', $out) . '</div>' : '';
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
