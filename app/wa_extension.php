<?php

declare(strict_types=1);

/**
 * EXTENSÃO DO WHATSAPP (Chrome, WhatsApp Web) NA CAPTAÇÃO EM GRUPO.
 *
 * Com Configurações → WhatsApp → Extensão em "extensao" (setting captacao.groups_via),
 * a parte de GRUPO da captação sai da GOWA e vai para a extensão:
 *  - o worker da captação (demands_dispatch_whatsapp_post.php) faz as mesmas
 *    conferências, escolhe/reserva o grupo, monta o texto com o #CAP e cria uma TAREFA
 *    (wa_extension_tasks) em vez de chamar a GOWA;
 *  - a extensão busca a tarefa (POST /api/wa-extension/claim, a cada ~5 s), cria ou acha o
 *    grupo, adiciona quem falta, convida quem não entrou, envia e devolve os eventos
 *    (POST /api/wa-extension/events): progresso, grupo pronto, resultado, ack e reações;
 *  - o sistema grava o grupo (aba Grupos do Chat ao Vivo), a mensagem e as reações, e o
 *    interesse aparece na Lista de Espera (reloginho). Só depois do envio confirmado o
 *    card vira "Em Captação";
 *  - a CAPTAÇÃO FINALIZADA vira uma tarefa 'mensagem_grupo' para o número que criou o grupo.
 *
 * A conversa no privado com o profissional continua pela GOWA. Nada aqui conecta,
 * desconecta ou reconecta números da GOWA.
 *
 * Contrato: extensão 0.6.0 (rotas claim/events/watch em api/wa-extension/).
 */

require_once __DIR__ . '/wa_extension_safety.php';

const WA_EXT_ONLINE_SECONDS = 60;          // sem claim há mais que isso = extensão offline
const WA_EXT_REQUEUE_SECONDS = 900;        // tarefa entregue sem resultado: volta para a fila
const WA_EXT_MAX_ATTEMPTS = 3;             // entregas antes de expirar
// 72 h na fila sem sair: expira. Com o ritmo e os tetos por número, esperar horas é normal;
// número suspenso não conta (a tarefa espera a liberação).
const WA_EXT_PENDING_MAX_SECONDS = 259200;
const WA_EXT_OPEN_STATUSES = ['pendente', 'entregue', 'recebida', 'executando'];

/** Captação em grupo pela extensão ligada? */
function wa_ext_enabled(): bool
{
    try {
        return (string)admin_setting_get('captacao.groups_via', 'gowa') === 'extensao';
    } catch (Throwable $e) {
        return false;
    }
}

function wa_ext_setting_save(string $key, string $value): void
{
    $uid = (int)(function_exists('auth_user_id') ? (auth_user_id() ?? 0) : 0);
    db()->prepare('INSERT INTO admin_settings (setting_key, setting_value, updated_by_user_id) VALUES (:k, :v, :u)
                   ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by_user_id = VALUES(updated_by_user_id)')
        ->execute(['k' => $key, 'v' => $value, 'u' => $uid > 0 ? $uid : null]);
}

/** Token das rotas da extensão (gerado na primeira vez que a tela de configuração abre). */
function wa_ext_token(bool $createIfMissing = false): string
{
    $t = trim((string)admin_setting_get('wa_extension.token', ''));
    if ($t === '' && $createIfMissing) {
        $t = wa_ext_token_regenerate();
    }
    return $t;
}

function wa_ext_token_regenerate(): string
{
    $t = 'wax_' . bin2hex(random_bytes(24));
    wa_ext_setting_save('wa_extension.token', $t);
    return $t;
}

/** Token recebido confere? (vazio no sistema = tudo recusado) */
function wa_ext_token_ok(string $given): bool
{
    $real = wa_ext_token();
    return $real !== '' && $given !== '' && hash_equals($real, $given);
}

/** URL base que vai na extensão (⚙ → Configurar URL e token). */
function wa_ext_base_url(): string
{
    $base = trim((string)admin_setting_get('app.public_base_url', ''));
    if ($base === '') {
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        if ($host !== '') {
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
            $base = ($https ? 'https' : 'http') . '://' . $host;
        }
    }
    return rtrim($base, '/') . '/api/wa-extension';
}

// ---------------------------------------------------------------------------
// Banco
// ---------------------------------------------------------------------------

function wa_ext_tables_exist(): bool
{
    try {
        return (bool)db()->query("SHOW TABLES LIKE 'wa_extension_tasks'")->fetch();
    } catch (Throwable $e) {
        return false;
    }
}

/** Adiciona a coluna se faltar (fora de transação: DDL faz commit implícito). */
function wa_ext_add_column(string $table, string $column, string $definition): void
{
    try {
        if (!db()->query("SHOW COLUMNS FROM `$table` LIKE " . db()->quote($column))->fetch()) {
            db()->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
        }
    } catch (Throwable $e) {
        error_log('[WA_EXT] coluna ' . $table . '.' . $column . ': ' . $e->getMessage());
    }
}

function wa_ext_add_index(string $table, string $name, string $columns): void
{
    try {
        $st = db()->query("SHOW INDEX FROM `$table` WHERE Key_name = " . db()->quote($name));
        if (!$st->fetch()) {
            db()->exec("ALTER TABLE `$table` ADD INDEX `$name` ($columns)");
        }
    } catch (Throwable $e) {
        error_log('[WA_EXT] índice ' . $table . '.' . $name . ': ' . $e->getMessage());
    }
}

/** Tabelas e colunas da extensão (idempotente; migration 2026-12-10_0001 faz o mesmo). */
function wa_ext_ensure_schema(): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS wa_extension_tasks (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            task_id VARCHAR(64) NOT NULL,
            type VARCHAR(20) NOT NULL,
            purpose VARCHAR(30) NULL,
            card_id BIGINT UNSIGNED NULL,
            sub_request_id BIGINT UNSIGNED NULL,
            run_id BIGINT UNSIGNED NULL,
            dispatch_log_id BIGINT UNSIGNED NULL,
            group_id BIGINT UNSIGNED NULL,
            user_id INT UNSIGNED NULL,
            cap_code VARCHAR(64) NULL,
            sender_phone VARCHAR(20) NULL,
            payload MEDIUMTEXT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pendente',
            phase VARCHAR(40) NULL,
            claimed_by_phone VARCHAR(20) NULL,
            claimed_at DATETIME NULL,
            received_at DATETIME NULL,
            finished_at DATETIME NULL,
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            result MEDIUMTEXT NULL,
            error_code VARCHAR(40) NULL,
            error VARCHAR(500) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uk_wa_ext_task_id (task_id),
            KEY idx_wa_ext_task_status (status, sender_phone),
            KEY idx_wa_ext_task_card (card_id),
            KEY idx_wa_ext_task_run (run_id),
            KEY idx_wa_ext_task_log (dispatch_log_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        db()->exec("CREATE TABLE IF NOT EXISTS wa_extension_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            event_id VARCHAR(191) NOT NULL,
            type VARCHAR(40) NOT NULL,
            phone VARCHAR(20) NULL,
            task_id VARCHAR(64) NULL,
            payload MEDIUMTEXT NOT NULL,
            received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            processed_at DATETIME NULL,
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            error VARCHAR(500) NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uk_wa_ext_event_id (event_id),
            KEY idx_wa_ext_event_pending (processed_at, attempts),
            KEY idx_wa_ext_event_task (task_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        db()->exec("CREATE TABLE IF NOT EXISTS wa_extension_devices (
            phone VARCHAR(20) NOT NULL,
            last_claim_at DATETIME NULL,
            last_event_at DATETIME NULL,
            wa_ready TINYINT(1) NOT NULL DEFAULT 0,
            version VARCHAR(20) NULL,
            ip VARCHAR(64) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (phone)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Estado mais recente da reação de cada pessoa em cada mensagem (live x sync x remoção).
        db()->exec("CREATE TABLE IF NOT EXISTS wa_extension_reaction_state (
            msg_key VARCHAR(191) NOT NULL,
            person VARCHAR(100) NOT NULL,
            updated_ms BIGINT NOT NULL DEFAULT 0,
            removed TINYINT(1) NOT NULL DEFAULT 0,
            emoji VARCHAR(20) NULL,
            PRIMARY KEY (msg_key, person)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        wa_ext_add_column('whatsapp_groups', 'via', 'VARCHAR(20) NULL');
        wa_ext_add_column('whatsapp_groups', 'ext_group_ref', 'VARCHAR(40) NULL');
        wa_ext_add_column('whatsapp_groups', 'owner_phone', 'VARCHAR(20) NULL');
        wa_ext_add_column('whatsapp_groups', 'instance_name', 'VARCHAR(100) NULL');
        wa_ext_add_column('whatsapp_groups', 'zone', 'VARCHAR(40) NULL');
        wa_ext_add_index('whatsapp_groups', 'idx_wg_ext_ref', 'ext_group_ref');

        wa_ext_add_column('demand_dispatch_logs', 'capture_token', 'VARCHAR(64) NULL');
        wa_ext_add_column('demand_dispatch_logs', 'external_message_id', 'VARCHAR(100) NULL');
        wa_ext_add_column('demand_dispatch_logs', 'via', 'VARCHAR(20) NULL');
        wa_ext_add_column('demand_dispatch_logs', 'sender_phone', 'VARCHAR(20) NULL');
        wa_ext_add_column('demand_dispatch_logs', 'ext_msg_serialized', 'VARCHAR(255) NULL');
        wa_ext_add_column('demand_dispatch_logs', 'ext_ack', 'TINYINT NULL');
        wa_ext_add_column('demand_dispatch_logs', 'ext_ack_at', 'DATETIME NULL');
        wa_ext_add_column('demand_dispatch_logs', 'ext_members', 'TEXT NULL');
        wa_ext_add_index('demand_dispatch_logs', 'idx_ddl_capture_token', 'capture_token');
        wa_ext_add_index('demand_dispatch_logs', 'idx_ddl_ext_msg', 'ext_msg_serialized');
        if (function_exists('demand_dispatch_ensure_log_instance_column')) {
            demand_dispatch_ensure_log_instance_column();
        }
        wa_ext_safety_ensure_schema();
        $ok = true;
    } catch (Throwable $e) {
        error_log('[WA_EXT] schema: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

// ---------------------------------------------------------------------------
// Números
// ---------------------------------------------------------------------------

/** Só dígitos, com DDI 55 quando vier sem. '' se não parecer telefone. */
function wa_ext_phone(?string $raw): string
{
    $d = (string)preg_replace('/\D+/', '', (string)preg_replace('/[:@].*$/', '', (string)$raw));
    if (strlen($d) === 10 || strlen($d) === 11) {
        $d = '55' . $d;
    }
    return strlen($d) >= 10 && strlen($d) <= 15 ? $d : '';
}

function wa_ext_key(string $phone): string
{
    return function_exists('dispatch_member_key') ? dispatch_member_key($phone) : wa_ext_phone($phone);
}

/** Registra que a extensão deste número falou com o sistema. */
function wa_ext_device_touch(string $phone, ?bool $waReady, string $version, bool $isClaim): void
{
    if ($phone === '') {
        return;
    }
    $ip = mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
    try {
        if ($isClaim) {
            if ($waReady !== false) {
                // Acabou de (re)conectar: descansa antes da primeira tarefa. A fila saindo no instante
                // da conexão parece robô e o WhatsApp pode derrubar a sessão.
                $rest = max(0, wa_ext_limit('reconnect_rest_min'));
                $silence = WA_EXT_RECONNECT_SILENCE_SECONDS;
                $notReady = WA_EXT_RECONNECT_NOT_READY_SECONDS;
                db()->prepare('INSERT IGNORE INTO wa_extension_devices (phone) VALUES (?)')->execute([$phone]);
                db()->prepare("UPDATE wa_extension_devices SET
                        rest_until = IF(COALESCE(last_ready_at, last_claim_at) IS NULL
                            OR GREATEST(COALESCE(last_ready_at, last_claim_at), COALESCE(last_event_at, '2000-01-01')) < DATE_SUB(NOW(), INTERVAL $silence SECOND)
                            OR (wa_ready = 0 AND COALESCE(last_ready_at, last_claim_at) < DATE_SUB(NOW(), INTERVAL $notReady SECOND)),
                            DATE_ADD(NOW(), INTERVAL $rest MINUTE), rest_until),
                        last_ready_at = NOW()
                    WHERE phone = ?")->execute([$phone]);
            }
            db()->prepare('INSERT INTO wa_extension_devices (phone, last_claim_at, wa_ready, version, ip) VALUES (:p, NOW(), :r, :v, :ip)
                           ON DUPLICATE KEY UPDATE last_claim_at = NOW(), wa_ready = VALUES(wa_ready), version = VALUES(version), ip = VALUES(ip)')
                ->execute(['p' => $phone, 'r' => $waReady === false ? 0 : 1, 'v' => mb_substr($version, 0, 20), 'ip' => $ip]);
        } else {
            db()->prepare('INSERT INTO wa_extension_devices (phone, last_event_at, version, ip) VALUES (:p, NOW(), :v, :ip)
                           ON DUPLICATE KEY UPDATE last_event_at = NOW(), version = IF(VALUES(version) = \'\', version, VALUES(version))')
                ->execute(['p' => $phone, 'v' => mb_substr($version, 0, 20), 'ip' => $ip]);
        }
    } catch (Throwable $e) {
        error_log('[WA_EXT] device: ' . $e->getMessage());
    }
}

/** Extensões conhecidas, com 'online' calculado pelo relógio do banco. */
function wa_ext_devices(): array
{
    if (!wa_ext_tables_exist()) {
        return [];
    }
    try {
        $rows = db()->query('SELECT phone, last_claim_at, last_event_at, wa_ready, version, ip,
                TIMESTAMPDIFF(SECOND, last_claim_at, NOW()) AS idle_s
            FROM wa_extension_devices ORDER BY last_claim_at DESC')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
    foreach ($rows as &$r) {
        $r['online'] = $r['last_claim_at'] !== null && (int)$r['idle_s'] <= WA_EXT_ONLINE_SECONDS && (int)$r['wa_ready'] === 1;
        $r['instance_name'] = wa_ext_instance_for_phone((string)$r['phone']);
    }
    unset($r);
    return $rows;
}

/**
 * Situação da extensão de um número (ou de qualquer uma, com $phone vazio).
 * @return array{known:bool, online:bool, idle:?int, phone:string}
 */
function wa_ext_device_state(string $phone = ''): array
{
    $best = ['known' => false, 'online' => false, 'idle' => null, 'phone' => $phone];
    $k = $phone !== '' ? wa_ext_key($phone) : '';
    foreach (wa_ext_devices() as $d) {
        if ($k !== '' && wa_ext_key((string)$d['phone']) !== $k) {
            continue;
        }
        if (!$best['known'] || (!$best['online'] && $d['online'])) {
            $best = ['known' => true, 'online' => (bool)$d['online'], 'idle' => $d['idle_s'] !== null ? (int)$d['idle_s'] : null, 'phone' => (string)$d['phone']];
        }
    }
    return $best;
}

/** Número da extensão (como ela se identifica) equivalente ao telefone dado; '' se nunca falou. */
function wa_ext_device_phone_for(string $phone): string
{
    $k = wa_ext_key($phone);
    if ($k === '') {
        return '';
    }
    foreach (wa_ext_devices() as $d) {
        if (wa_ext_key((string)$d['phone']) === $k) {
            return (string)$d['phone'];
        }
    }
    return '';
}

/** Número (só dígitos) de uma instância GOWA/Baileys. */
function wa_ext_instance_phone(string $instanceName): string
{
    if ($instanceName === '') {
        return '';
    }
    try {
        $st = db()->prepare('SELECT owner_phone_formatted, owner_number FROM whatsapp_instances WHERE instance_name = ? LIMIT 1');
        $st->execute([$instanceName]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? wa_ext_phone((string)($r['owner_phone_formatted'] ?: $r['owner_number'])) : '';
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Instância do sistema (GOWA etc.) com o mesmo número. É por ela que o reloginho abre a
 * conversa com quem reagiu. '' se o número da extensão não estiver conectado no sistema.
 */
function wa_ext_instance_for_phone(string $phone): string
{
    static $cache = [];
    $k = wa_ext_key($phone);
    if ($k === '') {
        return '';
    }
    if (isset($cache[$k])) {
        return $cache[$k];
    }
    $pick = '';
    try {
        $rows = db()->query("SELECT instance_name, owner_number, owner_phone_formatted, connection_status FROM whatsapp_instances
                             WHERE status = 'active' ORDER BY (connection_status = 'connected') DESC, is_default DESC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $num = wa_ext_phone((string)($r['owner_phone_formatted'] ?: $r['owner_number']));
            if ($num !== '' && wa_ext_key($num) === $k) {
                $pick = (string)$r['instance_name'];
                break;
            }
        }
    } catch (Throwable $e) {}
    return $cache[$k] = $pick;
}

/**
 * Número que vai executar uma captação com grupo NOVO: o do WhatsApp do captador (se a
 * extensão dele já falou com o sistema), senão o número dos grupos de Configurações,
 * senão a única extensão vista nos últimos 30 dias. '' = qualquer extensão pega.
 */
function wa_ext_pick_sender(string $captadorInstance): string
{
    foreach ([$captadorInstance, function_exists('wa_groups_instance') ? (string)wa_groups_instance() : ''] as $inst) {
        $p = wa_ext_device_phone_for(wa_ext_instance_phone($inst));
        if ($p !== '') {
            return $p;
        }
    }
    $recent = array_values(array_filter(wa_ext_devices(), static fn($d) => $d['last_claim_at'] !== null && (int)$d['idle_s'] <= 30 * 86400));
    return count($recent) === 1 ? (string)$recent[0]['phone'] : '';
}

// ---------------------------------------------------------------------------
// Extensão de cada computador (2+ números ao mesmo tempo)
// ---------------------------------------------------------------------------

/** Cookie do navegador com o número da extensão deste computador (gravado pela tela). */
const WA_EXT_PC_COOKIE = 'ml_wa_ext_phone';

/** Extensão padrão (Configurações → Extensão do WhatsApp); '' se não definida ou desconhecida. */
function wa_ext_default_phone(): string
{
    $p = trim((string)admin_setting_get('captacao.ext_default_phone', ''));
    return $p !== '' ? wa_ext_device_phone_for($p) : '';
}

/**
 * Qual extensão é a deste computador? A escolha é do NAVEGADOR, não do usuário: o mesmo
 * login pode estar aberto em dois computadores, cada um com o seu número.
 *  - 'escolhida': a que foi escolhida neste navegador;
 *  - 'ip': a única extensão vista nesta conexão de internet nos últimos 7 dias;
 *  - 'unica': só existe uma extensão em uso (30 dias);
 *  - '': não dá para saber (ex.: dois computadores na mesma internet): a tela pergunta.
 *
 * @param array $devices wa_ext_devices()
 * @return array{phone:string, how:string}
 */
function wa_ext_match_pc(array $devices, string $cookie, string $ip): array
{
    $k = $cookie !== '' ? wa_ext_key($cookie) : '';
    if ($k !== '') {
        foreach ($devices as $d) {
            if (wa_ext_key((string)$d['phone']) === $k) {
                return ['phone' => (string)$d['phone'], 'how' => 'escolhida'];
            }
        }
    }
    $seen = static fn(int $days) => array_values(array_filter($devices, static fn($d) => $d['last_claim_at'] !== null && (int)$d['idle_s'] <= $days * 86400));
    $same = array_values(array_filter($seen(7), static fn($d) => $ip !== '' && (string)($d['ip'] ?? '') === $ip));
    if (count($same) === 1) {
        return ['phone' => (string)$same[0]['phone'], 'how' => 'ip'];
    }
    $recent = $seen(30);
    return count($recent) === 1 ? ['phone' => (string)$recent[0]['phone'], 'how' => 'unica'] : ['phone' => '', 'how' => ''];
}

/** wa_ext_match_pc() com os dados desta requisição. */
function wa_ext_for_this_pc(): array
{
    return wa_ext_match_pc(wa_ext_devices(), wa_ext_phone((string)($_COOKIE[WA_EXT_PC_COOKIE] ?? '')), mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64));
}

/** Lista para a janela "Qual WhatsApp?" (sem dados internos como o IP). */
function wa_ext_choices(): array
{
    $mine = wa_ext_for_this_pc();
    $default = wa_ext_default_phone();
    $out = [];
    foreach (wa_ext_devices() as $d) {
        $phone = (string)$d['phone'];
        if ($phone !== $mine['phone'] && $phone !== $default && ($d['last_claim_at'] === null || (int)$d['idle_s'] > 30 * 86400)) {
            continue;
        }
        $row = wa_ext_device_row($phone);
        $out[] = [
            'phone' => $phone,
            'online' => (bool)$d['online'],
            'suspended' => $row !== null && ($row['suspended_at'] ?? null) !== null,
            'default' => $phone === $default,
            'current' => $phone === $mine['phone'],
        ];
    }
    return ['phone' => $mine['phone'], 'how' => $mine['how'], 'devices' => $out];
}

// ---------------------------------------------------------------------------
// Grupos
// ---------------------------------------------------------------------------

/**
 * Grupo da extensão para especialidade + cidade + UF (+ zona); inclui o reservado (ainda sem gid).
 * $forPhone: número que quer captar. Prefere o grupo em que ele já pode enviar (criou ou é
 * admin confirmado); depois, o de outro número que esteja disponível (o dono envia e coloca
 * este como admin). Grupo de número offline em que ele não é admin não serve. '' = qualquer um.
 */
function wa_ext_find_group(string $specialty, string $city, string $state, ?string $zone, string $forPhone = ''): ?array
{
    $st = db()->prepare("SELECT * FROM whatsapp_groups
        WHERE via = 'extensao' AND UPPER(COALESCE(state, '')) = :st
          AND (status = 'active' OR (status = 'inactive' AND (evolution_group_jid IS NULL OR evolution_group_jid = '')))
        ORDER BY id DESC");
    $st->execute(['st' => strtoupper($state)]);
    $cityN = location_normalize($city);
    $specN = location_normalize($specialty);
    $specK = specialty_key($specialty);
    $hasZones = location_city_has_zones($city, $state);
    $best = null;
    $bestScore = -1;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
        if (location_normalize((string)$g['city']) !== $cityN) {
            continue;
        }
        if ($hasZones) {
            $gZone = location_normalize_zone((string)($g['zone'] ?? ''), $city, $state);
            if ($gZone !== $zone) {
                continue;
            }
        }
        $gSpec = location_normalize((string)$g['specialty']);
        if ($gSpec === $specN) {
            $score = 20;
        } elseif ($specK !== '' && specialty_key((string)$g['specialty']) === $specK) {
            $score = 10;
        } else {
            continue;
        }
        if ((string)$g['status'] === 'active') {
            $score += 1;
        }
        if ($forPhone !== '') {
            if (wa_ext_can_send_in($g, $forPhone)) {
                $score += 100;
            } elseif (!wa_ext_available((string)($g['owner_phone'] ?? ''))) {
                continue;
            }
        }
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = $g;
        }
    }
    return $best;
}

/** Reserva o grupo (nome e número definitivos) antes de a extensão criá-lo. */
function wa_ext_reserve_group(string $specialty, string $city, string $state, ?string $zone, string $locationLabel, string $senderPhone): array
{
    $countStmt = db()->prepare('SELECT COUNT(*) FROM whatsapp_groups WHERE specialty = ? AND city = ? AND state = ?');
    $countStmt->execute([$specialty, $city, $state]);
    $name = $specialty . ' - ' . $locationLabel . ' - ' . ((int)$countStmt->fetchColumn() + 1);
    db()->prepare("INSERT INTO whatsapp_groups (name, evolution_group_jid, instance_name, specialty, city, state, zone, status, via, owner_phone)
                   VALUES (:n, NULL, :inst, :sp, :city, :st, :zone, 'inactive', 'extensao', :owner)")
        ->execute([
            'n' => $name,
            'inst' => $senderPhone !== '' ? (wa_ext_instance_for_phone($senderPhone) ?: null) : null,
            'sp' => $specialty,
            'city' => $city,
            'st' => $state,
            'zone' => $zone,
            'owner' => $senderPhone !== '' ? $senderPhone : null,
        ]);
    $id = (int)db()->lastInsertId();
    $g = db()->prepare('SELECT * FROM whatsapp_groups WHERE id = ?');
    $g->execute([$id]);
    return (array)$g->fetch(PDO::FETCH_ASSOC);
}

/**
 * Grava o grupo achado/criado pela extensão: gid, ref, nome e número dono. Faz o grupo
 * aparecer na aba Grupos do Chat ao Vivo (chat_groups).
 */
function wa_ext_apply_group(array $task, array $g, string $ownerPhone): ?int
{
    $gid = trim((string)($g['gid'] ?? ''));
    $ref = trim((string)($g['group_ref'] ?? ($g['ref'] ?? '')));
    $name = trim((string)($g['group_name'] ?? ($g['name'] ?? '')));
    $prev = trim((string)($g['previous_gid'] ?? ''));
    if ($gid === '' && $ref === '') {
        return null;
    }
    $row = null;
    $find = static function (string $sql, array $params) use (&$row): void {
        if ($row) {
            return;
        }
        $st = db()->prepare($sql);
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    };
    if ((int)($task['group_id'] ?? 0) > 0) {
        $find('SELECT * FROM whatsapp_groups WHERE id = ?', [(int)$task['group_id']]);
    }
    if ($ref !== '') {
        $find('SELECT * FROM whatsapp_groups WHERE ext_group_ref = ? ORDER BY id DESC LIMIT 1', [$ref]);
    }
    if ($gid !== '') {
        $find('SELECT * FROM whatsapp_groups WHERE evolution_group_jid = ? ORDER BY id DESC LIMIT 1', [$gid]);
    }
    if ($prev !== '') {
        $find('SELECT * FROM whatsapp_groups WHERE evolution_group_jid = ? ORDER BY id DESC LIMIT 1', [$prev]);
    }
    if (!$row) {
        return null;
    }
    $owner = wa_ext_phone($ownerPhone) ?: (string)($row['owner_phone'] ?? '');
    $oldGid = (string)($row['evolution_group_jid'] ?? '');
    $recreated = $oldGid !== '' && $gid !== '' && $oldGid !== $gid;
    if ($oldGid !== '' && !$recreated && (string)($row['owner_phone'] ?? '') !== '' && wa_ext_key($owner) !== wa_ext_key((string)$row['owner_phone'])) {
        // Outro número da equipe enviou no grupo: o dono (e o código interno dele) não mudam.
        $owner = '';
        $ref = '';
    }
    if ($recreated) {
        // Grupo novo no lugar do antigo: ninguém da equipe está confirmado nele ainda.
        db()->prepare('DELETE FROM wa_extension_group_admins WHERE group_id = ?')->execute([(int)$row['id']]);
    }
    $inst = $owner !== '' ? wa_ext_instance_for_phone($owner) : '';
    $set = ["status = 'active'", "via = 'extensao'"];
    $params = ['id' => (int)$row['id']];
    if ($gid !== '') {
        $set[] = 'evolution_group_jid = :gid';
        $params['gid'] = $gid;
    }
    if ($ref !== '') {
        $set[] = 'ext_group_ref = :ref';
        $params['ref'] = $ref;
    }
    if ($name !== '') {
        $set[] = 'name = :name';
        $params['name'] = mb_substr($name, 0, 160);
    }
    if ($owner !== '') {
        $set[] = 'owner_phone = :owner';
        $params['owner'] = $owner;
    }
    if ($inst !== '') {
        $set[] = 'instance_name = :inst';
        $params['inst'] = $inst;
    }
    db()->prepare('UPDATE whatsapp_groups SET ' . implode(', ', $set) . ' WHERE id = :id')->execute($params);
    try { db()->prepare('UPDATE whatsapp_groups SET is_announcement = 1 WHERE id = ?')->execute([(int)$row['id']]); } catch (Throwable $e) {}

    $finalGid = $gid !== '' ? $gid : (string)($row['evolution_group_jid'] ?? '');
    $finalName = $name !== '' ? $name : (string)$row['name'];
    if ($prev !== '' && $gid !== '' && $prev !== $gid) {
        // A extensão recriou o grupo (o antigo não existia mais): troca o gid em tudo.
        try { db()->prepare('UPDATE whatsapp_groups SET evolution_group_jid = ? WHERE evolution_group_jid = ?')->execute([$gid, $prev]); } catch (Throwable $e) {}
        try { db()->prepare('UPDATE chat_groups SET group_jid = ?, group_name = ? WHERE group_jid = ?')->execute([$gid, $finalName, $prev]); } catch (Throwable $e) {}
    }
    if ($finalGid !== '') {
        try {
            $region = dispatch_group_location_label((string)$row['city'], (string)$row['state'], ($row['zone'] ?? '') !== '' ? (string)$row['zone'] : null);
            db()->prepare('INSERT INTO chat_groups (group_jid, group_name, specialty, region, created_at) VALUES (?, ?, ?, ?, NOW())
                           ON DUPLICATE KEY UPDATE group_name = VALUES(group_name), specialty = VALUES(specialty), region = VALUES(region)')
                ->execute([$finalGid, $finalName, (string)$row['specialty'], $region]);
        } catch (Throwable $e) {
            error_log('[WA_EXT] chat_groups: ' . $e->getMessage());
        }
    }
    if (!empty($g['ambiguous_gids'])) {
        wa_event_log('warn', 'captacao', 'extensao_grupo_ambiguo', [
            'jid' => $finalGid,
            'summary' => 'A extensão achou mais de um grupo com o nome "' . $finalName . '" e usou ' . $finalGid,
            'details' => ['gids' => $g['ambiguous_gids']],
        ]);
    }
    return (int)$row['id'];
}

/** Id curto da mensagem (o "3EB0…" que a GOWA também usa) a partir do id serializado da extensão. */
function wa_ext_short_msg_id(string $serialized): string
{
    $serialized = trim($serialized);
    if (preg_match('/^(?:true|false)_[^_]+_([^_]+)(?:_.*)?$/', $serialized, $m)) {
        return $m[1];
    }
    return $serialized;
}

/** ISO 8601 (UTC) da extensão → segundos atrás (relógio do PHP x relógio do banco não se misturam). */
function wa_ext_age_seconds(?string $iso): int
{
    $ts = $iso ? strtotime($iso) : false;
    return $ts ? max(0, min(30 * 86400, time() - $ts)) : 0;
}

function wa_ext_iso(?string $dbDate): ?string
{
    if (!$dbDate) {
        return null;
    }
    try {
        return (new DateTime($dbDate))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    } catch (Throwable $e) {
        return null;
    }
}

// ---------------------------------------------------------------------------
// Tarefas
// ---------------------------------------------------------------------------

function wa_ext_task(string $taskId): ?array
{
    if ($taskId === '') {
        return null;
    }
    $st = db()->prepare('SELECT * FROM wa_extension_tasks WHERE task_id = ?');
    $st->execute([$taskId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function wa_ext_task_by_run(int $runId): ?array
{
    if ($runId <= 0 || !wa_ext_tables_exist()) {
        return null;
    }
    $st = db()->prepare("SELECT * FROM wa_extension_tasks WHERE run_id = ? AND type = 'captacao' ORDER BY id DESC LIMIT 1");
    $st->execute([$runId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Cria a tarefa (task_id estável: se já existir, devolve a existente). */
function wa_ext_task_create(array $t): array
{
    $existing = wa_ext_task((string)$t['task_id']);
    if ($existing) {
        return $existing;
    }
    db()->prepare('INSERT IGNORE INTO wa_extension_tasks
            (task_id, type, purpose, card_id, sub_request_id, run_id, dispatch_log_id, group_id, user_id, cap_code, sender_phone, payload, pool, status)
            VALUES (:tid, :type, :purpose, :card, :sub, :run, :log, :grp, :uid, :cap, :sender, :payload, :pool, \'pendente\')')
        ->execute([
            'tid' => (string)$t['task_id'],
            'type' => (string)$t['type'],
            'purpose' => $t['purpose'] ?? null,
            'card' => $t['card_id'] ?? null,
            'sub' => !empty($t['sub_request_id']) ? (int)$t['sub_request_id'] : null,
            'run' => !empty($t['run_id']) ? (int)$t['run_id'] : null,
            'log' => !empty($t['dispatch_log_id']) ? (int)$t['dispatch_log_id'] : null,
            'grp' => !empty($t['group_id']) ? (int)$t['group_id'] : null,
            'uid' => !empty($t['user_id']) ? (int)$t['user_id'] : null,
            'cap' => $t['cap_code'] ?? null,
            'sender' => ($t['sender_phone'] ?? '') !== '' ? (string)$t['sender_phone'] : null,
            'payload' => json_encode($t['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'pool' => isset($t['pool']) ? json_encode(array_values((array)$t['pool'])) : null,
        ]);
    return (array)wa_ext_task((string)$t['task_id']);
}

/**
 * Entrega UMA tarefa deste número, respeitando suspensão, horário, ritmo e tetos
 * (app/wa_extension_safety.php). Atômico: UPDATE … WHERE status='pendente' + rowCount.
 * Sem tarefa: reason = empty | cooldown | cap_reached | number_suspended | off_hours.
 *
 * @return array{task:?array, reason:string, retry_after:?string}
 */
function wa_ext_claim(string $phone): array
{
    $lock = 'wa_ext_claim_' . $phone;
    $locked = false;
    try {
        // Um claim por vez por número (a extensão chama a cada ~5 s; evita duas entregas juntas).
        $locked = (int)db()->query('SELECT GET_LOCK(' . db()->quote($lock) . ', 3)')->fetchColumn() === 1;
    } catch (Throwable $e) {}
    try {
        return wa_ext_claim_locked($phone);
    } finally {
        if ($locked) {
            try { db()->query('SELECT RELEASE_LOCK(' . db()->quote($lock) . ')'); } catch (Throwable $e) {}
        }
    }
}

function wa_ext_claim_locked(string $phone): array
{
    $none = static fn(string $reason, int $wait = 0) => ['task' => null, 'reason' => $reason, 'retry_after' => $wait > 0 ? gmdate('Y-m-d\TH:i:s\Z', time() + $wait) : null];
    // Suspensão, horário e uma tarefa por vez valem para tudo; a pausa entre tarefas e o
    // intervalo de grupo novo são conferidos por tipo de tarefa (abaixo).
    // (O horário de envio é conferido por tarefa: automação de teste pode rodar fora dele.)
    $base = wa_ext_gate($phone, 'base', true);
    if (!$base['ok']) {
        return $none($base['reason'], $base['wait']);
    }
    $pick = db()->prepare("SELECT t.id, t.type, t.run_id, t.dispatch_log_id, wg.evolution_group_jid AS gid FROM wa_extension_tasks t
        LEFT JOIN whatsapp_groups wg ON wg.id = t.group_id
        WHERE t.status = 'pendente' AND (t.sender_phone = :p OR t.sender_phone IS NULL OR t.sender_phone = '')
          AND (t.not_before IS NULL OR t.not_before <= NOW())
        ORDER BY (t.type = 'mensagem_grupo') DESC, (t.sender_phone = :p2) DESC, t.id ASC LIMIT 30");
    $pick->execute(['p' => $phone, 'p2' => $phone]);
    $take = db()->prepare("UPDATE wa_extension_tasks
        SET status = 'entregue', claimed_by_phone = :p, claimed_at = NOW(), attempts = attempts + 1, payload = :pl, new_group = :ng, adds_count = :ad
        WHERE id = :id AND status = 'pendente'");
    $gates = [];
    $blocked = null;
    foreach ($pick->fetchAll(PDO::FETCH_ASSOC) as $cand) {
        // Grupo novo (sem gid) espera o intervalo entre criações; grupo existente e
        // finalização não, mas respeitam os demais limites.
        $kind = (string)$cand['type'] !== 'captacao' ? 'message' : ((string)($cand['gid'] ?? '') !== '' ? 'reuse' : 'create');
        $anyHour = wa_ext_task_any_hour($cand);
        $gk = $kind . ($anyHour ? '|livre' : '');
        $gates[$gk] = $gates[$gk] ?? wa_ext_gate($phone, $kind, $anyHour);
        if (!$gates[$gk]['ok']) {
            // retry_after = a hora mais cedo em que alguma tarefa da fila pode sair.
            if ($blocked === null || $gates[$gk]['wait'] < $blocked['wait']) {
                $blocked = $gates[$gk];
            }
            continue;
        }
        $id = (int)$cand['id'];
        $st = db()->prepare('SELECT * FROM wa_extension_tasks WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array(json_decode((string)($row['payload'] ?? ''), true))) {
            db()->prepare("UPDATE wa_extension_tasks SET status = 'falhou', error = 'payload inválido' WHERE id = ?")->execute([$id]);
            continue;
        }
        $payload = wa_ext_payload_for_claim($row, $phone);
        $isCap = (string)$row['type'] === 'captacao';
        $creates = $isCap && empty($payload['group']['gid']);
        if ($creates && $kind !== 'create') {
            // O gid sumiu entre a consulta e a montagem: confere de novo como grupo novo.
            $ck = 'create' . ($anyHour ? '|livre' : '');
            $gates[$ck] = $gates[$ck] ?? wa_ext_gate($phone, 'create', $anyHour);
            if (!$gates[$ck]['ok']) {
                if ($blocked === null || $gates[$ck]['wait'] < $blocked['wait']) {
                    $blocked = $gates[$ck];
                }
                continue;
            }
        }
        $take->execute([
            'p' => $phone, 'id' => $id,
            'pl' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'ng' => $isCap ? ($creates ? 1 : 0) : null,
            'ad' => $isCap ? count((array)($payload['professionals'] ?? [])) : null,
        ]);
        if ($take->rowCount() !== 1) {
            continue;
        }
        if ($creates) {
            // Próximo grupo NOVO deste número só depois do intervalo sorteado (do início deste).
            $gap = random_int(wa_ext_limit('gap_min_sec'), max(wa_ext_limit('gap_min_sec'), wa_ext_limit('gap_max_sec')));
            db()->prepare('UPDATE wa_extension_devices SET next_task_at = DATE_ADD(NOW(), INTERVAL ? SECOND), warmup_started_at = COALESCE(warmup_started_at, NOW()) WHERE phone = ?')
                ->execute([$gap, $phone]);
        }
        if ((int)($row['run_id'] ?? 0) > 0) {
            demand_dispatch_run_set_phase((int)$row['run_id'], 'starting', 'A extensão do WhatsApp (' . $phone . ') pegou a captação...');
        }
        return ['task' => $payload, 'reason' => '', 'retry_after' => null];
    }
    if ($blocked) {
        return $none($blocked['reason'], $blocked['wait']);
    }
    // Só há tarefas adiadas (retry_after no futuro): avisa quando a primeira volta.
    $w = db()->prepare("SELECT MIN(TIMESTAMPDIFF(SECOND, NOW(), not_before)) FROM wa_extension_tasks
        WHERE status = 'pendente' AND (sender_phone = ? OR sender_phone IS NULL OR sender_phone = '') AND not_before > NOW()");
    $w->execute([$phone]);
    $wait = (int)($w->fetchColumn() ?: 0);
    return $wait > 0 ? $none('cooldown', $wait) : $none('empty');
}

/**
 * Claim vindo da rota: registra o contato e o que a extensão informa (paused, counters,
 * reason, until, next_create_at, next_task_at). heartbeat_only = só "estou online": nunca
 * entrega tarefa.
 * @return array{task:?array, reason:string, retry_after:?string}
 */
function wa_ext_claim_request(string $phone, array $body, string $version): array
{
    $waReady = array_key_exists('wa_ready', $body) ? (bool)$body['wa_ready'] : true;
    wa_ext_device_touch($phone, $waReady, $version, true);
    $hb = !empty($body['heartbeat_only']);
    $iso = static fn($v) => is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, 40) : null;
    // Horários da extensão (ISO) viram segundos a partir de agora: relógio do PHP e do banco não se misturam.
    $secsUntil = static function ($v) use ($iso): int {
        $s = $iso($v);
        return $s !== null && ($t = strtotime($s)) !== false ? (int)min(172800, $t - time()) : 0;
    };
    $nextSecs = $secsUntil($body['next_create_at'] ?? null);
    $nextTaskSecs = $secsUntil($body['next_task_at'] ?? null); // 0.7.1: pausa dela entre tarefas
    try {
        db()->prepare('UPDATE wa_extension_devices SET ext_paused = ?, ext_paused_until = ?, ext_counters = ?, ext_reason = ?, ext_until = ?,
                       ext_next_create_at = ' . ($nextSecs > 0 ? 'DATE_ADD(NOW(), INTERVAL ' . $nextSecs . ' SECOND)' : 'NULL') . ',
                       ext_next_task_at = ' . ($nextTaskSecs > 0 ? 'DATE_ADD(NOW(), INTERVAL ' . $nextTaskSecs . ' SECOND)' : 'NULL') . ',
                       ext_heartbeat_at = ' . ($hb ? 'NOW()' : 'ext_heartbeat_at') . ' WHERE phone = ?')
            ->execute([
                !empty($body['paused']) ? 1 : 0,
                $iso($body['paused_until'] ?? null),
                is_array($body['counters'] ?? null) ? mb_substr((string)json_encode($body['counters']), 0, 500) : null,
                $hb || ($body['reason'] ?? '') !== '' ? mb_substr((string)($body['reason'] ?? ''), 0, 30) : null,
                $iso($body['until'] ?? null),
                $phone,
            ]);
    } catch (Throwable $e) {
        error_log('[WA_EXT] claim estado: ' . $e->getMessage());
    }
    if ($hb) {
        $map = ['paused' => 'number_suspended', 'cap_reached' => 'cap_reached', 'cooldown' => 'cooldown', 'task_gap' => 'cooldown', 'outside_hours' => 'off_hours'];
        $until = $iso($body['until'] ?? null);
        $secs = $until !== null && ($t = strtotime($until)) !== false ? $t - time() : 0;
        return ['task' => null, 'reason' => $map[(string)($body['reason'] ?? '')] ?? 'empty', 'retry_after' => $secs > 0 ? gmdate('Y-m-d\TH:i:s\Z', time() + $secs) : null];
    }
    if (!$waReady) {
        // WhatsApp Web ainda carregando: não entrega nada (a tarefa espera).
        return ['task' => null, 'reason' => 'empty', 'retry_after' => null];
    }
    return wa_ext_claim($phone);
}

function wa_ext_run_phase_for(string $extPhase): string
{
    return [
        'procurando_grupo' => 'creating_group', 'criando_grupo' => 'creating_group',
        'promovendo_admins' => 'creating_group', 'fechando_grupo' => 'creating_group',
        'adicionando' => 'adding_members', 'conferindo_membros' => 'adding_members', 'enviando_convites' => 'adding_members',
        'enviando_mensagem' => 'sending',
    ][$extPhase] ?? 'starting';
}

/** Tarefa de automação de teste que pode rodar fora do horário de envio (app/captacao_auto.php)? */
function wa_ext_task_any_hour(array $task): bool
{
    return function_exists('cap_auto_task_any_hour') && cap_auto_task_any_hour($task);
}

/** Texto do aviso enquanto a tarefa espera a extensão. */
function wa_ext_waiting_message(string $senderPhone, bool $ignoreHours = false): string
{
    $s = wa_ext_device_state($senderPhone);
    $who = $senderPhone !== '' ? ' do número ' . $senderPhone : '';
    $gate = wa_ext_gate($s['known'] ? $s['phone'] : $senderPhone, 'captacao', $ignoreHours);
    if (!$gate['ok']) {
        return $gate['message'];
    }
    if ($s['online']) {
        return 'Aguardando a extensão do WhatsApp' . $who . ' pegar a captação...';
    }
    return 'Extensão offline' . $who . ': abra o WhatsApp Web com a extensão ligada. A captação sai assim que ela voltar.';
}

// ---------------------------------------------------------------------------
// Disparo (chamado pelo worker da captação)
// ---------------------------------------------------------------------------

/**
 * Monta e grava a tarefa da captação. Não fala com o WhatsApp.
 *
 * @param array $c demand_id, sub_request_id, run_id, user_id, specialty, city, state, zone,
 *                 location_label, phones (profissionais do card), team (equipe), message
 *                 (texto pronto sem o #CAP), captador_instance, test_mode,
 *                 sender_phone (extensão escolhida; '' = a padrão de Configurações e, sem
 *                 padrão, o número dono do grupo)
 * @return array{ok:bool, message:string, task_id?:string}
 */
function wa_ext_dispatch_from_worker(array $c): array
{
    if (!wa_ext_ensure_schema()) {
        return ['ok' => false, 'message' => 'Não foi possível preparar as tabelas da extensão do WhatsApp no banco.'];
    }
    $demandId = (int)$c['demand_id'];
    $subId = (int)($c['sub_request_id'] ?? 0);
    $runId = (int)($c['run_id'] ?? 0);
    $taskId = 'cap-' . ($runId > 0 ? $runId : $demandId . '-' . $subId . '-' . time());

    // Job reprocessado: a tarefa deste run já existe.
    $mine = wa_ext_task($taskId);
    if ($mine) {
        if (in_array((string)$mine['status'], WA_EXT_OPEN_STATUSES, true)) {
            demand_dispatch_run_set_phase($runId, 'waiting_extension', wa_ext_waiting_message((string)($mine['sender_phone'] ?? ''), wa_ext_task_any_hour($mine)));
        }
        return ['ok' => true, 'message' => 'Tarefa já criada.', 'task_id' => $taskId];
    }
    // Outra captação deste card/especialidade ainda esperando a extensão: não duplica.
    $open = db()->prepare("SELECT task_id FROM wa_extension_tasks WHERE type = 'captacao' AND card_id = ? AND COALESCE(sub_request_id, 0) = ?
        AND status IN ('pendente','entregue','recebida','executando') ORDER BY id DESC LIMIT 1");
    $open->execute([$demandId, $subId]);
    if ($other = (string)($open->fetchColumn() ?: '')) {
        return ['ok' => false, 'message' => 'Esta captação já está com a extensão do WhatsApp (tarefa ' . $other . '). Aguarde ela terminar.'];
    }

    $specialty = (string)$c['specialty'];
    $city = (string)$c['city'];
    $state = (string)$c['state'];
    $zone = ($c['zone'] ?? null) !== '' ? ($c['zone'] ?? null) : null;
    $lockName = 'ml_extgrp_' . md5(specialty_key($specialty) . '|' . location_normalize($city) . '|' . strtoupper($state) . '|' . location_normalize((string)$zone));
    $locked = false;
    try {
        $st = db()->prepare('SELECT GET_LOCK(?, 30)');
        $st->execute([$lockName]);
        $locked = (string)$st->fetchColumn() === '1';
    } catch (Throwable $e) {}

    try {
        // Extensão escolhida (computador de quem clicou / automação) ou a padrão: envia no grupo
        // do local se for admin dele. Se ainda não for, o dono (online) envia desta vez e coloca
        // este número como admin; sem grupo que sirva, cria um.
        $chosen = wa_ext_device_phone_for((string)($c['sender_phone'] ?? '')) ?: wa_ext_default_phone();
        $group = wa_ext_find_group($specialty, $city, $state, $zone, $chosen);
        if ($chosen !== '') {
            $sender = !$group || wa_ext_can_send_in($group, $chosen) ? $chosen : wa_ext_device_phone_for((string)$group['owner_phone']);
            if ($group && (string)($group['owner_phone'] ?? '') === '') {
                // Reservado sem dono: passa a ser deste número (o outro não pega o mesmo).
                db()->prepare("UPDATE whatsapp_groups SET owner_phone = ? WHERE id = ? AND COALESCE(owner_phone, '') = ''")
                    ->execute([$chosen, (int)$group['id']]);
            }
        } else {
            $sender = $group && (string)($group['owner_phone'] ?? '') !== ''
                ? (string)$group['owner_phone']
                : wa_ext_pick_sender((string)($c['captador_instance'] ?? ''));
        }
        if (!$group) {
            $group = wa_ext_reserve_group($specialty, $city, $state, $zone, (string)$c['location_label'], $sender);
        }
        $groupId = (int)$group['id'];
        $gid = (string)($group['evolution_group_jid'] ?? '');
        $ref = (string)($group['ext_group_ref'] ?? '');

        $senderKey = $sender !== '' ? wa_ext_key($sender) : '';
        $teamKeys = [];
        $admins = [];
        // Números que captam pela extensão: admins de todo grupo, também no modo de teste.
        foreach (wa_ext_team_numbers() as $n) {
            $teamKeys[wa_ext_key($n)] = true;
            if (wa_ext_key($n) !== $senderKey) {
                $admins[] = $n;
            }
        }
        foreach ((array)($c['team'] ?? []) as $p) {
            $n = wa_ext_phone_treated((string)$p);
            $k = $n !== '' ? wa_ext_key($n) : '';
            if ($k === '' || isset($teamKeys[$k])) {
                continue;
            }
            $teamKeys[$k] = true;
            if ($k !== $senderKey && empty($c['test_mode'])) {
                $admins[] = $n;
            }
        }
        $pros = [];
        $seen = [];
        foreach ((array)($c['phones'] ?? []) as $p) {
            // Número já tratado (55 + DDD + 9º dígito): a extensão não consulta o WhatsApp.
            $n = wa_ext_phone_treated((string)$p);
            $k = $n !== '' ? wa_ext_key($n) : '';
            if ($k === '' || isset($seen[$k]) || isset($teamKeys[$k]) || $k === $senderKey) {
                continue;
            }
            $seen[$k] = true;
            $pros[] = $n;
        }
        if (!$pros) {
            return ['ok' => false, 'message' => 'Nenhum profissional para colocar no grupo (todos os números do local são da equipe ou do próprio WhatsApp que envia).'];
        }

        $cap = '#CAP' . $demandId . '-' . strtoupper(substr(bin2hex(random_bytes(6)), 0, 10));
        // Texto com pequenas variações entre grupos (o mesmo texto em muitos grupos pesa contra o número).
        $message = rtrim(wa_ext_message_variant((string)$c['message'])) . "\n\n" . $cap;
        $inst = $sender !== '' ? wa_ext_instance_for_phone($sender) : '';
        db()->prepare("INSERT INTO demand_dispatch_logs (demand_id, group_id, dispatched_by_user_id, message, capture_token, dispatch_status, via, sender_phone, instance_name)
                       VALUES (:did, :gid, :uid, :msg, :tok, 'queued', 'extensao', :sender, :inst)")
            ->execute([
                'did' => $demandId, 'gid' => $groupId, 'uid' => !empty($c['user_id']) ? (int)$c['user_id'] : null,
                'msg' => $message, 'tok' => $cap, 'sender' => $sender !== '' ? $sender : null, 'inst' => $inst !== '' ? $inst : null,
            ]);
        $logId = (int)db()->lastInsertId();

        $groupPayload = ['name' => (string)$group['name']];
        if ($ref !== '') {
            $groupPayload['ref'] = $ref;
        }
        if ($gid !== '') {
            $groupPayload['gid'] = $gid;
        }
        $payload = [
            'task_id' => $taskId,
            'type' => 'captacao',
            'card_id' => $demandId,
            'cap_code' => $cap,
            'group' => $groupPayload,
            // Montados de novo na entrega (wa_ext_payload_for_claim): só quem falta no grupo,
            // no máximo people_per_task, já tratados (verified) e com o controle de convites.
            'professionals' => $pros,
            'admins' => $admins,
            'message' => $message,
            'options' => [
                'close_to_admins' => true,
                'invite_missing' => true,
                'skip_lookup' => true,
                'invite_text' => wa_ext_invite_text_variant(),
                'create_batch' => min(10, wa_ext_limit('people_per_task')),
                'add_batch' => min(10, wa_ext_limit('people_per_task')),
                'add_delay_ms' => wa_ext_limit('action_min_ms'),
            ],
        ];
        wa_ext_task_create([
            'task_id' => $taskId, 'type' => 'captacao', 'card_id' => $demandId, 'sub_request_id' => $subId, 'run_id' => $runId,
            'dispatch_log_id' => $logId, 'group_id' => $groupId, 'user_id' => $c['user_id'] ?? null, 'cap_code' => $cap,
            'sender_phone' => $sender, 'payload' => $payload, 'pool' => $pros,
        ]);
    } finally {
        if ($locked) {
            try { db()->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]); } catch (Throwable $e) {}
        }
    }
    try {
        db()->prepare('UPDATE demand_dispatch_runs SET total_targets = ? WHERE id = ?')->execute([count($pros), $runId]);
    } catch (Throwable $e) {}
    demand_dispatch_run_set_phase($runId, 'waiting_extension', wa_ext_waiting_message($sender, wa_ext_task_any_hour(['run_id' => $runId])));
    wa_event_log('info', 'captacao', 'extensao_tarefa_criada', [
        'status' => $cap,
        'summary' => 'Captação #' . $demandId . ' entregue à extensão do WhatsApp' . ($sender !== '' ? ' (número ' . $sender . ')' : '') . ': grupo "' . $group['name'] . '", ' . count($pros) . ' profissional(is)',
        'details' => ['tarefa' => $taskId, 'grupo' => $groupId, 'disparo' => $logId],
    ]);
    return ['ok' => true, 'message' => 'Tarefa criada.', 'task_id' => $taskId];
}

// ---------------------------------------------------------------------------
// Finalização (CAPTAÇÃO FINALIZADA)
// ---------------------------------------------------------------------------

/** Tarefa de mensagem no grupo de um envio feito pela extensão. false = sem gid/ref para achar o grupo. */
function wa_ext_task_group_message(array $log, string $purpose, string $message): bool
{
    if (!wa_ext_ensure_schema()) {
        return false;
    }
    $gid = (string)($log['evolution_group_jid'] ?? '');
    $ref = (string)($log['ext_group_ref'] ?? '');
    if ($gid === '' && $ref === '') {
        return false;
    }
    $cap = (string)($log['capture_token'] ?? '');
    if ($cap !== '' && strpos($message, $cap) === false) {
        $message = rtrim($message) . "\n\n" . $cap;
    }
    $taskId = ($purpose === 'finalizacao' ? 'fin-' : 'msg-') . (int)$log['id'];
    $group = ['name' => (string)($log['group_name'] ?? '')];
    if ($ref !== '') {
        $group['ref'] = $ref;
    }
    if ($gid !== '') {
        $group['gid'] = $gid;
    }
    // Quem enviou a captação finaliza (se ainda puder enviar no grupo); senão, o dono.
    $owner = (string)($log['owner_phone'] ?? '');
    $sender = (string)($log['sender_phone'] ?? '');
    if ($sender === '' || ($owner !== '' && !wa_ext_can_send_in(['id' => (int)($log['group_id'] ?? 0), 'owner_phone' => $owner, 'evolution_group_jid' => $gid], $sender))) {
        $sender = $owner ?: $sender;
    }
    if ($gid !== '' && $owner !== '' && $sender !== '' && wa_ext_key($owner) !== wa_ext_key($sender)) {
        unset($group['ref']);
    }
    wa_ext_task_create([
        'task_id' => $taskId, 'type' => 'mensagem_grupo', 'purpose' => $purpose, 'card_id' => (int)$log['demand_id'],
        'dispatch_log_id' => (int)$log['id'], 'group_id' => (int)($log['group_id'] ?? 0), 'cap_code' => $cap, 'sender_phone' => $sender,
        'payload' => [
            'task_id' => $taskId, 'type' => 'mensagem_grupo', 'purpose' => $purpose, 'card_id' => (int)$log['demand_id'],
            'cap_code' => $cap, 'group' => $group, 'message' => $message,
        ],
    ]);
    return true;
}

// ---------------------------------------------------------------------------
// Eventos
// ---------------------------------------------------------------------------

/** Grava o evento bruto. @return array{new:bool, id:int} */
function wa_ext_event_store(array $env, string $raw): array
{
    $eventId = trim((string)($env['event_id'] ?? ''));
    if ($eventId === '') {
        $eventId = 'sem-id|' . sha1($raw);
    }
    $eventId = mb_substr($eventId, 0, 191);
    $st = db()->prepare('INSERT IGNORE INTO wa_extension_events (event_id, type, phone, task_id, payload) VALUES (?, ?, ?, ?, ?)');
    $st->execute([
        $eventId,
        mb_substr((string)($env['type'] ?? '?'), 0, 40),
        wa_ext_phone((string)($env['phone'] ?? '')) ?: null,
        ($env['task_id'] ?? '') !== '' ? mb_substr((string)$env['task_id'], 0, 64) : null,
        $raw,
    ]);
    if ($st->rowCount() === 0) {
        $id = db()->prepare('SELECT id FROM wa_extension_events WHERE event_id = ?');
        $id->execute([$eventId]);
        return ['new' => false, 'id' => (int)$id->fetchColumn()];
    }
    return ['new' => true, 'id' => (int)db()->lastInsertId()];
}

/** Processa um evento gravado. Erro fica no registro e o tick tenta de novo. */
function wa_ext_event_process(int $rowId): bool
{
    $st = db()->prepare('SELECT * FROM wa_extension_events WHERE id = ?');
    $st->execute([$rowId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return false;
    }
    try {
        $env = json_decode((string)$row['payload'], true);
        if (!is_array($env)) {
            throw new RuntimeException('JSON inválido');
        }
        wa_ext_handle_event($env);
        db()->prepare('UPDATE wa_extension_events SET processed_at = NOW(), error = NULL, attempts = attempts + 1 WHERE id = ?')->execute([$rowId]);
        return true;
    } catch (Throwable $e) {
        error_log('[WA_EXT] evento #' . $rowId . ': ' . $e->getMessage());
        db()->prepare('UPDATE wa_extension_events SET attempts = attempts + 1, error = ? WHERE id = ?')
            ->execute([mb_substr($e->getMessage(), 0, 500), $rowId]);
        return false;
    }
}

function wa_ext_handle_event(array $env): void
{
    $type = (string)($env['type'] ?? '');
    $data = is_array($env['data'] ?? null) ? $env['data'] : [];
    $phone = wa_ext_phone((string)($env['phone'] ?? ''));
    $task = wa_ext_task((string)($env['task_id'] ?? ($data['task_id'] ?? '')));
    switch ($type) {
        case 'task_received':
            if ($task) {
                db()->prepare("UPDATE wa_extension_tasks SET status = 'recebida', received_at = COALESCE(received_at, NOW())
                               WHERE id = ? AND status IN ('pendente','entregue')")->execute([(int)$task['id']]);
                demand_dispatch_run_set_phase((int)($task['run_id'] ?? 0), 'starting', 'A extensão do WhatsApp recebeu a captação.');
            }
            return;
        case 'task_progress':
            if ($task) {
                $ph = mb_substr((string)($data['phase'] ?? ''), 0, 40);
                db()->prepare("UPDATE wa_extension_tasks SET status = 'executando', phase = ? WHERE id = ? AND status IN ('pendente','entregue','recebida','executando')")
                    ->execute([$ph, (int)$task['id']]);
                $label = trim((string)($data['phase_label'] ?? ($data['text'] ?? $ph)));
                demand_dispatch_run_set_phase((int)($task['run_id'] ?? 0), wa_ext_run_phase_for($ph), 'Extensão: ' . $label . '...');
            }
            return;
        case 'group_ready':
            if ($task) {
                wa_ext_apply_group($task, $data, $phone);
                if (!empty($data['created'])) {
                    // Conta o grupo criado já aqui (chega antes do resultado).
                    wa_ext_mark_group_created($task, $phone);
                }
            }
            return;
        case 'task_result':
            if ($task) {
                wa_ext_handle_result($task, $data, $phone, (string)($env['event_id'] ?? ''));
            }
            return;
        case 'message_ack':
            wa_ext_handle_ack($task, $data);
            return;
        case 'group_reaction':
            $GLOBALS['__wa_ext_last_reaction'] = wa_ext_handle_reaction($data, $phone);
            return;
        case 'account_restricted':
            // Freio de emergência da extensão: o número para até alguém liberar.
            wa_ext_device_suspend($phone, (string)($data['code'] ?? 'account_restricted'), (string)($data['paused_until'] ?? ''), (string)($data['task_id'] ?? ($env['task_id'] ?? '')));
            return;
        case 'limit_reached':
            // Teto local da extensão (groups_hour, groups_day, invites_day): espera até "until".
            $until = ($data['until'] ?? '') !== '' ? strtotime((string)$data['until']) : false;
            $secs = $until ? max(60, $until - time()) : 3600;
            db()->prepare('UPDATE wa_extension_devices SET limit_until = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE phone = ?')->execute([min($secs, 172800), $phone]);
            wa_event_log('warn', 'captacao', 'extensao_teto', ['summary' => 'A extensão do número ' . $phone . ' chegou no teto ' . (string)($data['kind'] ?? '') . '; espera até ' . (string)($data['until'] ?? '')]);
            return;
        case 'resumed_manually':
            wa_ext_device_release($phone, 'painel da extensão' . (($data['by'] ?? '') !== '' ? ' (' . $data['by'] . ')' : ''));
            return;
        default:
            // group_registered, ping, message_sent: só ficam registrados.
            return;
    }
}

/** Mensagem em português para o erro da extensão. */
function wa_ext_error_text(string $code, string $error, string $phone, string $groupName): string
{
    $who = $phone !== '' ? 'O número ' . $phone : 'O número da extensão';
    $map = [
        'not_admin' => $who . ' não é administrador do grupo "' . $groupName . '". Promova esse número a admin pelo celular e clique em "Realizar Captação" de novo.',
        'group_not_found' => 'O grupo "' . $groupName . '" não foi encontrado no WhatsApp de ' . ($phone !== '' ? $phone : 'quem executou') . '.',
        'create_failed' => 'A extensão não conseguiu criar o grupo "' . $groupName . '".',
        'send_failed' => 'A extensão não conseguiu enviar a mensagem no grupo "' . $groupName . '".',
        'invalid_task' => 'A extensão recusou a tarefa (dados incompletos).',
        'resume_limit' => 'A extensão desistiu depois de várias tentativas.',
        'exception' => 'Erro inesperado na extensão.',
        'wa_limit' => 'O WhatsApp recusou por limite no número ' . ($phone !== '' ? $phone : 'da extensão') . '.',
        'cap_reached' => 'A extensão chegou no teto dela (grupos, pessoas ou convites do dia).',
        'wa_paused' => 'A extensão está pausada depois de uma restrição do WhatsApp.',
        'chats_not_loaded' => 'A lista de conversas do WhatsApp Web não carregou; a extensão não criou o grupo para não duplicar.',
        'extension_unavailable' => 'A extensão não podia executar a tarefa naquele momento.',
        'create_uncertain' => 'A página do WhatsApp Web recarregou enquanto o grupo "' . $groupName . '" era criado e o grupo não apareceu. A extensão NÃO criou outro e o sistema não reenvia sozinho: '
            . 'confira no WhatsApp de ' . ($phone !== '' ? $phone : 'quem executou') . ' se o grupo existe e depois clique em "Realizar Captação" de novo (a extensão acha o grupo pelo nome).',
    ];
    $txt = $map[$code] ?? 'A extensão não concluiu a captação.';
    return $txt . ($error !== '' ? ' Detalhe: ' . mb_strimwidth($error, 0, 200, '…') : '');
}

/** Número da tentativa do resultado: data.attempt, senão o fim do event_id "result|{task_id}|{attempt}". */
function wa_ext_result_attempt(array $data, string $eventId, array $task): int
{
    if (isset($data['attempt']) && is_numeric($data['attempt'])) {
        return max(1, (int)$data['attempt']);
    }
    $parts = explode('|', $eventId);
    if (count($parts) >= 3 && $parts[0] === 'result' && ctype_digit((string)end($parts))) {
        return max(1, (int)end($parts));
    }
    return max(1, (int)($task['attempts'] ?? 1));
}

/**
 * Tarefa ADIADA (não falhou): volta para a fila com o mesmo task_id, só depois do
 * retry_after (nunca em loop curto). Restrição do WhatsApp também para o número.
 * O card continua aguardando e o acompanhamento mostra "Adiada".
 */
function wa_ext_task_postpone(array $task, array $data, string $sender, string $limitCode): void
{
    $retry = ($data['retry_after'] ?? '') !== '' ? strtotime((string)$data['retry_after']) : false;
    $secs = $retry ? $retry - time() : 0;
    $secs = $limitCode !== '' ? max(0, $secs) : ($retry ? max(60, $secs) : WA_EXT_POSTPONE_DEFAULT_SECONDS);
    $secs = min($secs, 7 * 86400);
    $code = (string)($data['error_code'] ?? '');
    $why = wa_ext_postpone_text($data, $sender, $secs, $limitCode);
    db()->prepare("UPDATE wa_extension_tasks SET status = 'pendente', phase = NULL, wa_error_code = ?, error_code = ?, error = ?,
                   not_before = " . ($secs > 0 ? 'DATE_ADD(NOW(), INTERVAL ' . (int)$secs . ' SECOND)' : 'NULL') . ", result = ?,
                   postponed_reason = ?, postponed_count = postponed_count + 1, attempts = IF(attempts > 0, attempts - 1, 0)
                   WHERE id = ?")
        ->execute([
            ($limitCode !== '' ? mb_substr($limitCode, 0, 60) : (((string)($data['wa_error_code'] ?? '') !== '') ? mb_substr((string)$data['wa_error_code'], 0, 60) : null)),
            mb_substr($code !== '' ? $code : ($limitCode !== '' ? 'wa_limit' : 'retry_later'), 0, 40),
            mb_substr((string)($data['error'] ?? ''), 0, 500),
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            mb_strimwidth(ucfirst($why), 0, 255, '…'),
            (int)$task['id'],
        ]);
    if ($limitCode !== '') {
        wa_ext_device_suspend($sender, $limitCode, (string)($data['retry_after'] ?? ''), (string)$task['task_id']);
    } elseif ($code === 'cap_reached' && $secs > 0 && $sender !== '') {
        // Teto local da extensão: o número espera até o retry_after.
        db()->prepare('UPDATE wa_extension_devices SET limit_until = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE phone = ?')->execute([$secs, $sender]);
    }
    if ((string)$task['type'] === 'captacao' && (int)($task['run_id'] ?? 0) > 0) {
        demand_dispatch_run_set_phase((int)$task['run_id'], 'starting', mb_strimwidth('Captação adiada (não é falha): ' . $why, 0, 250, '…'));
    }
    wa_event_log($limitCode !== '' ? 'error' : 'warn', 'captacao', 'extensao_tarefa_adiada', [
        'status' => (string)$task['cap_code'],
        'summary' => 'Tarefa ' . $task['task_id'] . ' (card #' . (int)$task['card_id'] . ') adiada: ' . $why,
        'details' => ['codigo' => $code, 'wa_error_code' => $data['wa_error_code'] ?? null, 'retry_after' => $data['retry_after'] ?? null],
    ]);
}

function wa_ext_handle_result(array $task, array $data, string $envPhone, string $eventId = ''): void
{
    $ok = !empty($data['ok']);
    $sender = wa_ext_phone((string)($data['sender_phone'] ?? '')) ?: $envPhone;
    $code = (string)($data['error_code'] ?? '');
    $err = (string)($data['error'] ?? '');
    $attempt = wa_ext_result_attempt($data, $eventId, $task);
    // Vale a tentativa de maior attempt: resultado de uma tentativa antiga chegando atrasado
    // fica só registrado (evento), e uma tarefa concluída não é reaberta por erro/adiamento.
    if (($task['result_attempt'] ?? null) !== null && $attempt < (int)$task['result_attempt']) {
        return;
    }
    if ((string)$task['status'] === 'concluida' && !$ok) {
        return;
    }
    db()->prepare('UPDATE wa_extension_tasks SET result_attempt = ? WHERE id = ?')->execute([$attempt, (int)$task['id']]);
    // Próxima tarefa deste número só depois de uma pausa sorteada (nunca fixa, mínimo 30 s).
    wa_ext_draw_task_gap($sender !== '' ? $sender : (string)($task['claimed_by_phone'] ?? ''));
    // Membros, convites, ids que funcionaram, consultas feitas (lookups) e se criou grupo.
    try {
        wa_ext_record_result($task, $data, $sender);
    } catch (Throwable $e) {
        error_log('[WA_EXT] registro do resultado: ' . $e->getMessage());
    }
    $kind = wa_ext_result_kind($data);
    if ($kind === 'restricted' || $kind === 'postponed') {
        wa_ext_task_postpone($task, $data, $sender, $kind === 'restricted' ? wa_ext_limit_code($data) : '');
        return;
    }
    if ($kind === 'uncertain') {
        // Não reenvia: a extensão não sabe se o grupo foi criado. A equipe confere no WhatsApp.
        $gq = db()->prepare('SELECT name FROM whatsapp_groups WHERE id = ?');
        $gq->execute([(int)($task['group_id'] ?? 0)]);
        wa_event_log('error', 'captacao', 'extensao_criacao_incerta', [
            'status' => (string)$task['cap_code'],
            'summary' => 'Card #' . (int)$task['card_id'] . ': confira no WhatsApp do número ' . $sender . ' se o grupo "' . (string)($gq->fetchColumn() ?: '') . '" foi criado. '
                . 'A extensão não criou outro e o sistema não reenvia sozinho.',
        ]);
    }
    db()->prepare('UPDATE wa_extension_tasks SET status = ?, result = ?, error_code = ?, error = ?, finished_at = NOW(), phase = NULL WHERE id = ?')
        ->execute([
            $ok ? 'concluida' : 'falhou',
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $ok ? null : ($code !== '' ? mb_substr($code, 0, 40) : 'erro'),
            $ok ? null : mb_substr($err, 0, 500),
            (int)$task['id'],
        ]);
    $groupData = is_array($data['group'] ?? null) ? $data['group'] : [];
    if ($groupData) {
        wa_ext_apply_group($task, $groupData, $sender);
    }
    try {
        wa_ext_record_admins($task, $data, $sender);
    } catch (Throwable $e) {
        error_log('[WA_EXT] admins do grupo: ' . $e->getMessage());
    }
    if ((string)$task['type'] !== 'captacao') {
        wa_event_log($ok ? 'info' : 'error', 'captacao', $ok ? 'extensao_mensagem_grupo_enviada' : 'extensao_mensagem_grupo_falhou', [
            'jid' => $groupData['gid'] ?? null,
            'summary' => ($task['purpose'] === 'finalizacao' ? 'CAPTAÇÃO FINALIZADA' : 'Mensagem no grupo') . ' do card #' . (int)$task['card_id']
                . ($ok ? ' enviada pela extensão' : ' NÃO enviada: ' . wa_ext_error_text($code, $err, $sender, (string)($groupData['name'] ?? ''))),
        ]);
        return;
    }

    $logId = (int)($task['dispatch_log_id'] ?? 0);
    $runId = (int)($task['run_id'] ?? 0);
    $demandId = (int)$task['card_id'];
    $gq = db()->prepare('SELECT name, evolution_group_jid FROM whatsapp_groups WHERE id = ?');
    $gq->execute([(int)($task['group_id'] ?? 0)]);
    $grp = $gq->fetch(PDO::FETCH_ASSOC) ?: ['name' => (string)($groupData['name'] ?? ''), 'evolution_group_jid' => (string)($groupData['gid'] ?? '')];
    $gid = (string)($groupData['gid'] ?? '') ?: (string)$grp['evolution_group_jid'];
    $members = is_array($data['members'] ?? null) ? $data['members'] : [];
    $invites = is_array($data['invites'] ?? null) ? $data['invites'] : [];
    $membersInfo = [
        'in_group' => array_values((array)($members['in_group'] ?? [])),
        'not_in_group' => array_values((array)($members['not_in_group'] ?? [])),
        'without_whatsapp' => array_values((array)($members['without_whatsapp'] ?? [])),
        'invites_sent' => count(array_filter($invites, static fn($i) => is_array($i) && !empty($i['sent']))),
        'group_size' => $members['group_size'] ?? null,
        'skipped_by_cap' => array_values((array)($members['skipped_by_cap'] ?? [])),
        // Quem recebeu convite e quem não recebeu (e o motivo), para o card.
        'invites' => array_values(array_map(static fn($i) => [
            'phone' => (string)($i['phone'] ?? ''), 'sent' => !empty($i['sent']), 'skipped' => !empty($i['skipped']),
            'reason' => isset($i['reason']) ? mb_substr((string)$i['reason'], 0, 60) : null, 'error' => isset($i['error']) ? mb_substr((string)$i['error'], 0, 120) : null,
        ], array_filter($invites, 'is_array'))),
        'lookups' => isset($data['lookups']) ? (int)$data['lookups'] : null,
    ];
    $inst = $sender !== '' ? wa_ext_instance_for_phone($sender) : '';

    if (!$ok) {
        $txt = wa_ext_error_text($code, $err, $sender, (string)$grp['name'])
            . (($data['failed_phase'] ?? '') !== '' ? ' (fase: ' . $data['failed_phase'] . ')' : '');
        if ($logId > 0) {
            db()->prepare("UPDATE demand_dispatch_logs SET dispatch_status = 'error', error_message = ?, sender_phone = COALESCE(?, sender_phone), ext_members = ? WHERE id = ?")
                ->execute([mb_strimwidth($txt, 0, 255, '…'), $sender !== '' ? $sender : null, json_encode($membersInfo, JSON_UNESCAPED_UNICODE), $logId]);
        }
        demand_dispatch_run_finish($runId, 'failed', 'Captação NÃO enviada: ' . $txt, 0, 1);
        wa_event_log('error', 'captacao', 'extensao_disparo_falhou', [
            'jid' => $gid !== '' ? $gid : null, 'status' => (string)$task['cap_code'],
            'summary' => 'Captação #' . $demandId . ' NÃO enviada pela extensão: ' . mb_substr($txt, 0, 250),
            'details' => ['tarefa' => $task['task_id'], 'erro' => $code],
        ]);
        return;
    }

    $msg = is_array($data['message'] ?? null) ? $data['message'] : [];
    $serialized = (string)($msg['id'] ?? '');
    $keyId = trim((string)($msg['key_id'] ?? '')) ?: wa_ext_short_msg_id($serialized);
    $sentAge = wa_ext_age_seconds((string)($msg['sent_at'] ?? ''));
    if ($logId > 0) {
        db()->prepare("UPDATE demand_dispatch_logs SET dispatch_status = 'sent', error_message = NULL, external_message_id = ?, ext_msg_serialized = ?,
                       sender_phone = ?, instance_name = COALESCE(?, instance_name), ext_ack = ?, ext_ack_at = NOW(), ext_members = ?
                       WHERE id = ?")
            ->execute([
                $keyId !== '' ? $keyId : null, $serialized !== '' ? mb_substr($serialized, 0, 255) : null,
                $sender !== '' ? $sender : null, $inst !== '' ? $inst : null,
                isset($msg['ack']) ? (int)$msg['ack'] : null, json_encode($membersInfo, JSON_UNESCAPED_UNICODE), $logId,
            ]);
        // Mensagem no chat do sistema (conversa do grupo). Não duplica se a GOWA já gravou.
        if ($gid !== '') {
            $lq = db()->prepare('SELECT message FROM demand_dispatch_logs WHERE id = ?');
            $lq->execute([$logId]);
            $text = (string)$lq->fetchColumn();
            $locked = $keyId !== '' ? chat_msg_lock($keyId, 10) : false;
            try {
                if ($keyId === '' || chat_msg_find_by_external_id($keyId) === 0) {
                    db()->prepare('INSERT INTO chat_messages (remote_jid, instance_name, message_text, from_me, message_timestamp, external_message_id) VALUES (?, ?, ?, 1, ?, ?)')
                        ->execute([$gid, $inst !== '' ? $inst : null, $text, time() - $sentAge, $keyId !== '' ? $keyId : null]);
                }
            } catch (Throwable $e) {
                error_log('[WA_EXT] chat_messages: ' . $e->getMessage());
            } finally {
                if ($locked) {
                    chat_msg_unlock($keyId);
                }
            }
        }
    }

    // Só agora (envio confirmado) o card e a especialidade vão para "Em Captação".
    $uid = (int)($task['user_id'] ?? 0);
    $upd = db()->prepare("UPDATE demands SET status = 'em_captacao', assumed_by_user_id = COALESCE(assumed_by_user_id, :uid), assumed_at = COALESCE(assumed_at, NOW())
                          WHERE id = :id AND status = 'aguardando_captacao'");
    $upd->execute(['uid' => $uid > 0 ? $uid : null, 'id' => $demandId]);
    if ($upd->rowCount() > 0) {
        db()->prepare('INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (?, ?, ?, ?, ?)')
            ->execute([$demandId, 'aguardando_captacao', 'em_captacao', $uid > 0 ? $uid : null, 'realizar captacao (extensão do WhatsApp)']);
    }
    if ((int)($task['sub_request_id'] ?? 0) > 0) {
        db()->prepare("UPDATE demand_sub_requests SET status = 'em_captacao', dispatched_at = COALESCE(dispatched_at, NOW()) WHERE id = ? AND status = 'pendente'")
            ->execute([(int)$task['sub_request_id']]);
    }
    if (function_exists('audit_log')) {
        try { audit_log('create', 'demand_dispatch', (string)$demandId, null, ['via' => 'extensao', 'groups' => [(int)($task['group_id'] ?? 0)]]); } catch (Throwable $e) {}
    }

    $notIn = count($membersInfo['not_in_group']);
    $summary = 'Captação enviada via WhatsApp (extensão). Grupo: ' . (string)$grp['name'] . '.'
        . ($notIn > 0 ? ' ' . $notIn . ' profissional(is) não entraram no grupo; convite enviado a ' . $membersInfo['invites_sent'] . '.' : '')
        . (count($membersInfo['without_whatsapp']) > 0 ? ' ' . count($membersInfo['without_whatsapp']) . ' sem WhatsApp.' : '');
    demand_dispatch_run_finish($runId, 'completed', $summary, 1, 0);
    wa_event_log('info', 'captacao', 'disparo_enviado', [
        'jid' => $gid !== '' ? $gid : null, 'message_id' => $keyId !== '' ? $keyId : null, 'status' => (string)$task['cap_code'],
        'instance' => $inst !== '' ? $inst : null,
        'summary' => 'Captação #' . $demandId . ' enviada ao grupo pela extensão (número ' . $sender . ')',
        'details' => ['tarefa' => $task['task_id'], 'disparo' => $logId, 'membros' => $membersInfo],
    ]);
}

/** Disparo de captação a partir do que veio no evento (cap_code → id da mensagem → tarefa). */
function wa_ext_find_log(array $data): ?array
{
    $sql = 'SELECT dl.*, d.status AS demand_status, wg.evolution_group_jid
            FROM demand_dispatch_logs dl
            LEFT JOIN demands d ON d.id = dl.demand_id
            LEFT JOIN whatsapp_groups wg ON wg.id = dl.group_id ';
    $try = static function (string $where, string $val) use ($sql): ?array {
        if ($val === '') {
            return null;
        }
        $st = db()->prepare($sql . $where . ' ORDER BY dl.id DESC LIMIT 1');
        $st->execute([$val]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    };
    $msgId = trim((string)($data['msg_id'] ?? ''));
    $keyId = trim((string)($data['key_id'] ?? '')) ?: wa_ext_short_msg_id($msgId);
    $log = $try('WHERE dl.capture_token = ?', trim((string)($data['cap_code'] ?? '')))
        ?? $try('WHERE dl.ext_msg_serialized = ?', $msgId)
        ?? $try('WHERE dl.external_message_id = ?', $keyId);
    if (!$log && ($data['task_id'] ?? '') !== '') {
        $t = wa_ext_task((string)$data['task_id']);
        if ($t && (int)$t['dispatch_log_id'] > 0) {
            $log = $try('WHERE dl.id = ?', (string)(int)$t['dispatch_log_id']);
        }
    }
    return $log;
}

function wa_ext_handle_ack(?array $task, array $data): void
{
    $log = null;
    if ($task && (int)($task['dispatch_log_id'] ?? 0) > 0 && (string)$task['type'] === 'captacao') {
        $st = db()->prepare('SELECT * FROM demand_dispatch_logs WHERE id = ?');
        $st->execute([(int)$task['dispatch_log_id']]);
        $log = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    $log = $log ?? wa_ext_find_log($data);
    if (!$log) {
        return;
    }
    $ack = (int)($data['ack'] ?? 0);
    db()->prepare('UPDATE demand_dispatch_logs SET ext_ack = ?, ext_ack_at = NOW() WHERE id = ?')->execute([$ack, (int)$log['id']]);
    if ($ack === -1 && (string)$log['dispatch_status'] === 'sent') {
        db()->prepare("UPDATE demand_dispatch_logs SET dispatch_status = 'error', error_message = ? WHERE id = ?")
            ->execute(['O WhatsApp recusou a mensagem depois do envio (ack -1).', (int)$log['id']]);
        wa_event_log('error', 'captacao', 'extensao_ack_falhou', [
            'jid' => $data['gid'] ?? null, 'message_id' => $data['msg_id'] ?? null, 'status' => (string)($log['capture_token'] ?? ''),
            'summary' => 'Captação #' . (int)$log['demand_id'] . ': o WhatsApp recusou a mensagem depois de enviada (ack -1). Confira o grupo e capte de novo.',
        ]);
    }
}

/** Nome para a Lista de Espera: o que a extensão mandou, o do cadastro ou o do contato. */
function wa_ext_reactor_name(array $data, ?int $userId, string $phone): ?string
{
    foreach (['push_name', 'pushname', 'name', 'sender_name'] as $k) {
        $v = trim((string)($data[$k] ?? ''));
        if ($v !== '') {
            return mb_substr($v, 0, 120);
        }
    }
    try {
        if ($userId) {
            $st = db()->prepare('SELECT name FROM users WHERE id = ?');
            $st->execute([$userId]);
            $n = trim((string)$st->fetchColumn());
            if ($n !== '') {
                return $n;
            }
        }
        if ($phone !== '') {
            $st = db()->prepare("SELECT COALESCE(NULLIF(custom_name, ''), contact_name) FROM chat_contacts WHERE remote_jid = ? LIMIT 1");
            $st->execute([$phone . '@s.whatsapp.net']);
            $n = trim((string)$st->fetchColumn());
            if ($n !== '') {
                return $n;
            }
        }
    } catch (Throwable $e) {}
    return null;
}

/**
 * Reação (ou remoção) numa mensagem de captação vinda da extensão: grava em
 * chat_reactions e registra/remove o interesse (Lista de Espera).
 * @return string resumo (para a tela de teste)
 */
function wa_ext_handle_reaction(array $data, string $envPhone): string
{
    $log = wa_ext_find_log($data);
    if (!$log) {
        return 'reação ignorada: a mensagem não é de uma captação conhecida';
    }
    $msgId = trim((string)($data['msg_id'] ?? ''));
    $keyId = trim((string)($data['key_id'] ?? '')) ?: wa_ext_short_msg_id($msgId);
    if ($keyId === '') {
        $keyId = (string)($log['external_message_id'] ?? '');
    }
    if ($keyId === '') {
        return 'reação ignorada: sem id da mensagem';
    }
    if ((string)($log['external_message_id'] ?? '') === '') {
        db()->prepare('UPDATE demand_dispatch_logs SET external_message_id = ?, ext_msg_serialized = COALESCE(ext_msg_serialized, ?) WHERE id = ?')
            ->execute([$keyId, $msgId !== '' ? mb_substr($msgId, 0, 255) : null, (int)$log['id']]);
    }
    $gid = trim((string)($data['gid'] ?? '')) ?: (string)($log['evolution_group_jid'] ?? '');
    $phone = wa_ext_phone((string)($data['phone'] ?? ''));
    $sender = trim((string)($data['sender'] ?? ''));
    $isLid = $phone === '' && substr($sender, -4) === '@lid';
    $lidDigits = $isLid ? (string)preg_replace('/\D+/', '', (string)preg_replace('/[:@].*$/', '', $sender)) : '';
    $reactor = $phone !== '' ? $phone . '@s.whatsapp.net' : ($isLid ? $lidDigits . '@lid' : '');
    if ($reactor === '' || $reactor === '@lid') {
        return 'reação ignorada: sem número nem LID de quem reagiu';
    }
    $removed = !empty($data['removed']) || trim((string)($data['emoji'] ?? '')) === '';
    $emoji = $removed ? '' : mb_substr(trim((string)$data['emoji']), 0, 20);

    // Estado final por pessoa: vale o updated_at mais recente (live, sync e remoção chegam fora de ordem).
    $updatedMs = 0;
    foreach (['updated_at', 'captured_at', 'reacted_at'] as $k) {
        if (($data[$k] ?? '') !== '' && ($t = strtotime((string)$data[$k])) !== false) {
            $updatedMs = $t * 1000;
            break;
        }
    }
    $stateKey = mb_substr($keyId, 0, 191);
    $person = $phone !== '' ? $phone : $reactor;
    $cur = db()->prepare('SELECT updated_ms FROM wa_extension_reaction_state WHERE msg_key = ? AND person = ?');
    $cur->execute([$stateKey, $person]);
    $prevMs = $cur->fetchColumn();
    if ($prevMs !== false && (int)$prevMs > $updatedMs) {
        return 'reação ignorada: já existe um estado mais novo desta pessoa';
    }
    db()->prepare('INSERT INTO wa_extension_reaction_state (msg_key, person, updated_ms, removed, emoji) VALUES (?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE updated_ms = VALUES(updated_ms), removed = VALUES(removed), emoji = VALUES(emoji)')
        ->execute([$stateKey, $person, $updatedMs, $removed ? 1 : 0, $emoji !== '' ? $emoji : null]);

    // Quem não vira interesse: o próprio número que enviou e a equipe que foi como admin.
    $selfKey = wa_ext_key((string)($log['sender_phone'] ?? '') ?: $envPhone);
    $ignoreKeys = $selfKey !== '' ? [$selfKey => true] : [];
    $tq = db()->prepare("SELECT payload, group_id FROM wa_extension_tasks WHERE dispatch_log_id = ? AND type = 'captacao' ORDER BY id DESC LIMIT 1");
    $tq->execute([(int)$log['id']]);
    $tRow = $tq->fetch(PDO::FETCH_ASSOC) ?: [];
    $taskPayload = json_decode((string)($tRow['payload'] ?? ''), true);
    // Quem já era admin confirmado do grupo não vai na tarefa, mas continua sendo equipe.
    foreach (wa_ext_group_admins((int)($tRow['group_id'] ?? 0)) as $ak => $_) {
        $ignoreKeys[$ak] = true;
    }
    foreach ((array)($taskPayload['admins'] ?? []) as $a) {
        $ignoreKeys[wa_ext_key((string)$a)] = true;
    }
    $isSelf = $phone !== '' && $selfKey !== '' && wa_ext_key($phone) === $selfKey;
    $isTeam = $phone !== '' && isset($ignoreKeys[wa_ext_key($phone)]);
    $reactorJid = $isSelf ? 'me' : $reactor;
    $reactAge = wa_ext_age_seconds((string)($data['reacted_at'] ?? ($data['updated_at'] ?? '')));

    if ($removed) {
        db()->prepare('DELETE FROM chat_reactions WHERE message_id = ? AND reactor_jid = ?')->execute([$keyId, $reactorJid]);
        if ($isSelf || $isTeam) {
            return 'reação da equipe removida';
        }
        $phoneCol = $phone !== '' ? $phone : $lidDigits;
        $del = db()->prepare("DELETE FROM demand_interested_professionals WHERE dispatch_log_id = ? AND status = 'interested' AND (phone = ? OR phone_jid = ?)");
        $del->execute([(int)$log['id'], $phoneCol, $reactor]);
        return $del->rowCount() > 0 ? 'interesse removido (tirou a reação)' : 'reação removida (não havia interesse)';
    }

    db()->prepare("INSERT INTO chat_reactions (remote_jid, message_id, reactor_jid, emoji, reaction_timestamp)
                   VALUES (?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE
                       emoji = IF(VALUES(reaction_timestamp) >= COALESCE(reaction_timestamp, 0), VALUES(emoji), emoji),
                       reaction_timestamp = GREATEST(COALESCE(reaction_timestamp, 0), VALUES(reaction_timestamp))")
        ->execute([$gid !== '' ? $gid : (string)$log['evolution_group_jid'], $keyId, $reactorJid, $emoji, time() - $reactAge]);
    if ($isSelf || $isTeam) {
        return 'reação da equipe gravada (não vira interesse)';
    }
    if (in_array((string)$log['demand_status'], ['admitido', 'concluido', 'cancelado'], true)) {
        return 'reação gravada; captação #' . (int)$log['demand_id'] . ' já encerrada (não vira interesse)';
    }
    $phoneCol = $phone !== '' ? $phone : $lidDigits;
    $userId = null;
    if ($phone !== '') {
        $stU = db()->prepare("SELECT id FROM users WHERE REPLACE(REPLACE(REPLACE(REPLACE(phone, '-', ''), ' ', ''), '(', ''), ')', '') LIKE ? LIMIT 1");
        $stU->execute(['%' . substr($phone, -8) . '%']);
        $userId = ($u = $stU->fetchColumn()) ? (int)$u : null;
    }
    $ins = db()->prepare("INSERT IGNORE INTO demand_interested_professionals
                   (demand_id, dispatch_log_id, phone, phone_jid, push_name, user_id, emoji, reacted_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? SECOND))");
    $ins->execute([(int)$log['demand_id'], (int)$log['id'], $phoneCol, $reactor, wa_ext_reactor_name($data, $userId, $phone), $userId, $emoji, $reactAge]);
    if ($ins->rowCount() === 0) {
        db()->prepare("UPDATE demand_interested_professionals SET emoji = ? WHERE dispatch_log_id = ? AND phone = ? AND status = 'interested'")
            ->execute([$emoji, (int)$log['id'], $phoneCol]);
        return 'interesse já existia: captação #' . (int)$log['demand_id'];
    }
    return 'interesse registrado: captação #' . (int)$log['demand_id'] . (($data['source'] ?? '') === 'sync' ? ' (reação recuperada)' : '');
}

/** O envio é da extensão? (a GOWA não registra interesse dessas mensagens: a extensão já registra) */
function wa_ext_log_is_extension(int $logId): bool
{
    static $hasCol = null;
    if ($logId <= 0) {
        return false;
    }
    try {
        if ($hasCol === null) {
            $hasCol = (bool)db()->query("SHOW COLUMNS FROM demand_dispatch_logs LIKE 'via'")->fetch();
        }
        if (!$hasCol) {
            return false;
        }
        $st = db()->prepare('SELECT via FROM demand_dispatch_logs WHERE id = ?');
        $st->execute([$logId]);
        return (string)$st->fetchColumn() === 'extensao';
    } catch (Throwable $e) {
        return false;
    }
}

// ---------------------------------------------------------------------------
// /watch
// ---------------------------------------------------------------------------

function wa_ext_watch(string $phone, int $days): array
{
    $days = max(1, min(60, $days));
    $k = wa_ext_key($phone);
    $st = db()->prepare("SELECT dl.id, dl.demand_id, dl.capture_token, dl.external_message_id, dl.ext_msg_serialized, dl.sender_phone, dl.created_at,
               wg.evolution_group_jid, wg.ext_group_ref, wg.owner_phone, wg.name AS group_name,
               (SELECT t.task_id FROM wa_extension_tasks t WHERE t.dispatch_log_id = dl.id AND t.type = 'captacao' ORDER BY t.id DESC LIMIT 1) AS task_id,
               (SELECT t2.finished_at FROM wa_extension_tasks t2 WHERE t2.dispatch_log_id = dl.id AND t2.type = 'captacao' ORDER BY t2.id DESC LIMIT 1) AS finished_at
        FROM demand_dispatch_logs dl
        LEFT JOIN whatsapp_groups wg ON wg.id = dl.group_id
        WHERE dl.via = 'extensao' AND dl.dispatch_status = 'sent' AND dl.created_at >= DATE_SUB(NOW(), INTERVAL $days DAY)
        ORDER BY dl.id DESC LIMIT 2000");
    $st->execute();
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($k !== '' && wa_ext_key((string)$r['sender_phone']) !== $k) {
            continue;
        }
        $out[] = [
            'msg_id' => (string)($r['ext_msg_serialized'] ?: $r['external_message_id']),
            'gid' => (string)$r['evolution_group_jid'],
            // O ref só existe na extensão que criou o grupo.
            'group_ref' => $k === '' || wa_ext_key((string)($r['owner_phone'] ?? '')) === $k ? (string)$r['ext_group_ref'] : '',
            'group_name' => (string)$r['group_name'],
            'card_id' => (int)$r['demand_id'],
            'cap_code' => (string)$r['capture_token'],
            'task_id' => (string)$r['task_id'],
            'sent_at' => wa_ext_iso((string)($r['finished_at'] ?: $r['created_at'])),
        ];
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Cron (cron/integration_jobs_run.php, a cada minuto)
// ---------------------------------------------------------------------------

/** Devolve à fila (mesmo task_id) o que ficou sem resultado, expira o que passou do limite e reprocessa eventos. */
function wa_ext_tick(): void
{
    // Extensão nunca usada (sem tabelas e desligada): nada a fazer.
    if (!wa_ext_tables_exist() && !wa_ext_enabled()) {
        return;
    }
    if (!wa_ext_ensure_schema()) {
        return;
    }
    $req = WA_EXT_REQUEUE_SECONDS;
    db()->prepare("UPDATE wa_extension_tasks SET status = 'pendente', phase = NULL
                   WHERE status IN ('entregue','recebida','executando') AND attempts < ? AND updated_at < DATE_SUB(NOW(), INTERVAL $req SECOND)")
        ->execute([WA_EXT_MAX_ATTEMPTS]);
    $expire = db()->prepare("SELECT t.* FROM wa_extension_tasks t
        LEFT JOIN wa_extension_devices d ON d.phone = t.sender_phone
        WHERE (t.status IN ('entregue','recebida','executando') AND t.attempts >= ? AND t.updated_at < DATE_SUB(NOW(), INTERVAL $req SECOND))
           OR (t.status = 'pendente' AND d.suspended_at IS NULL
               AND COALESCE(t.not_before, t.created_at) < DATE_SUB(NOW(), INTERVAL " . WA_EXT_PENDING_MAX_SECONDS . " SECOND))
        LIMIT 50");
    $expire->execute([WA_EXT_MAX_ATTEMPTS]);
    foreach ($expire->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $why = (string)$t['status'] === 'pendente'
            ? 'Nenhuma extensão do WhatsApp pegou a tarefa em 72 horas.'
            : 'A extensão pegou a tarefa ' . (int)$t['attempts'] . ' vezes e não devolveu o resultado.';
        $upd = db()->prepare("UPDATE wa_extension_tasks SET status = 'expirada', error = ?, finished_at = NOW() WHERE id = ? AND status = ?");
        $upd->execute([$why, (int)$t['id'], (string)$t['status']]);
        if ($upd->rowCount() === 0) {
            continue;
        }
        if ((string)$t['type'] === 'captacao') {
            if ((int)$t['dispatch_log_id'] > 0) {
                db()->prepare("UPDATE demand_dispatch_logs SET dispatch_status = 'error', error_message = ? WHERE id = ? AND dispatch_status = 'queued'")
                    ->execute([mb_strimwidth('Extensão: ' . $why, 0, 255, '…'), (int)$t['dispatch_log_id']]);
            }
            demand_dispatch_run_finish((int)$t['run_id'], 'failed', 'Captação NÃO enviada: ' . $why . ' Confira a extensão e clique em "Realizar Captação" de novo.', 0, 1);
        }
        wa_event_log('error', 'captacao', 'extensao_tarefa_expirada', [
            'status' => (string)$t['cap_code'],
            'summary' => 'Tarefa ' . $t['task_id'] . ' (card #' . (int)$t['card_id'] . ') expirou: ' . $why,
        ]);
    }
    $ev = db()->query("SELECT id FROM wa_extension_events WHERE processed_at IS NULL AND attempts < 5
                       AND received_at < DATE_SUB(NOW(), INTERVAL 1 MINUTE) ORDER BY id ASC LIMIT 50")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ev as $id) {
        wa_ext_event_process((int)$id);
    }
}

/** Situação para o popup da captação: null se o run não é da extensão. */
function wa_ext_run_overlay(int $runId): ?array
{
    $t = wa_ext_task_by_run($runId);
    if (!$t) {
        return null;
    }
    $status = (string)$t['status'];
    $open = in_array($status, WA_EXT_OPEN_STATUSES, true);
    $msg = null;
    if ($status === 'pendente') {
        $phone = (string)($t['claimed_by_phone'] ?? '') ?: (string)($t['sender_phone'] ?? '');
        $still = false;
        if ((string)($t['postponed_reason'] ?? '') !== '') {
            // Adiada: mostra o motivo enquanto o retry_after não passou (ou o número segue parado).
            $nb = db()->prepare('SELECT (not_before IS NOT NULL AND not_before > NOW()) FROM wa_extension_tasks WHERE id = ?');
            $nb->execute([(int)$t['id']]);
            $dev = $phone !== '' ? wa_ext_device_row($phone) : null;
            $still = (int)$nb->fetchColumn() === 1 || ($dev && $dev['suspended_at'] !== null);
        }
        $msg = $still
            ? 'Captação adiada (não é falha): ' . lcfirst((string)$t['postponed_reason'])
            : wa_ext_waiting_message($phone, wa_ext_task_any_hour($t));
    } elseif ($status === 'entregue') {
        $msg = 'A extensão do WhatsApp (' . (string)($t['claimed_by_phone'] ?? '') . ') pegou a captação...';
    }
    if ($msg !== null) {
        // Saiu pelo dono do grupo porque o número escolhido ainda não é admin dele.
        $rq = db()->prepare('SELECT sender_phone FROM demand_dispatch_runs WHERE id = ?');
        $rq->execute([$runId]);
        $asked = (string)($rq->fetchColumn() ?: '');
        $by = (string)($t['sender_phone'] ?? '');
        if ($asked !== '' && $by !== '' && wa_ext_key($asked) !== wa_ext_key($by)) {
            $msg .= ' Desta vez sai pelo ' . $by . ', que criou o grupo, e ele coloca o ' . $asked . ' como administrador.';
        }
    }
    return ['open' => $open, 'status' => $status, 'message' => $msg];
}

// ---------------------------------------------------------------------------
// Simulador (tela Configurações → Extensão do WhatsApp, só admin)
// ---------------------------------------------------------------------------

/**
 * Faz o papel da extensão para uma tarefa, passando pelas mesmas funções das rotas
 * (claim, gravação do evento e processamento). Não fala com o WhatsApp.
 *
 * @return string o que aconteceu
 */
function wa_ext_simulate(string $action, string $taskId, array $o = []): string
{
    wa_ext_ensure_schema();
    $task = wa_ext_task($taskId);
    if (!$task) {
        return 'Tarefa não encontrada.';
    }
    $payload = json_decode((string)$task['payload'], true) ?: [];
    $phone = wa_ext_phone((string)($o['phone'] ?? '')) ?: ((string)($task['sender_phone'] ?? '') ?: '5500000000000');
    $gq = db()->prepare('SELECT * FROM whatsapp_groups WHERE id = ?');
    $gq->execute([(int)($task['group_id'] ?? 0)]);
    $g = $gq->fetch(PDO::FETCH_ASSOC) ?: [];
    $gid = (string)($g['evolution_group_jid'] ?? '');
    $ref = (string)($g['ext_group_ref'] ?? '');
    $lq = db()->prepare('SELECT * FROM demand_dispatch_logs WHERE id = ?');
    $lq->execute([(int)($task['dispatch_log_id'] ?? 0)]);
    $log = $lq->fetch(PDO::FETCH_ASSOC) ?: [];
    $msgId = (string)($log['ext_msg_serialized'] ?? '');
    $base = ['card_id' => (int)$task['card_id'], 'cap_code' => (string)$task['cap_code']];
    $send = static function (string $type, array $data, ?string $eventId = null) use ($task, $phone): string {
        $env = [
            'event_id' => $eventId ?? ('sim|' . $type . '|' . $task['task_id'] . '|' . bin2hex(random_bytes(4))),
            'source' => 'wa-extension', 'version' => 'simulador', 'type' => $type, 'phone' => $phone,
            'ts' => (int)round(microtime(true) * 1000), 'task_id' => (string)$task['task_id'], 'data' => $data,
        ];
        $raw = (string)json_encode($env, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $st = wa_ext_event_store($env, $raw);
        if (!$st['new']) {
            return 'Evento repetido (' . $env['event_id'] . '): ignorado, como a rota faz.';
        }
        return wa_ext_event_process($st['id']) ? 'Evento "' . $type . '" processado.' : 'Evento "' . $type . '" gravado com erro (veja a lista de eventos).';
    };
    $now = gmdate('Y-m-d\TH:i:s.000\Z');
    switch ($action) {
        case 'claim':
            $got = wa_ext_claim($phone);
            if ($got['task']) {
                $pl = (array)$got['task']['professionals'];
                return 'Claim do número ' . $phone . ' entregou a tarefa ' . ($got['task']['task_id'] ?? '?') . ' com ' . count($pl) . ' profissional(is) já tratados'
                    . ' (' . count(array_filter($pl, static fn($x) => is_array($x) && !empty($x['verified']))) . ' com verified, convites liberados: ' . (int)($got['task']['options']['max_invites'] ?? 0) . ').';
            }
            $why = ['empty' => 'nenhuma tarefa na fila para ele', 'cooldown' => 'intervalo de segurança entre captações', 'cap_reached' => 'teto de hora/dia atingido',
                'number_suspended' => 'número parado depois de aviso de limite', 'off_hours' => 'fora do horário de envio'][$got['reason']] ?? $got['reason'];
            return 'Claim do número ' . $phone . ': sem tarefa (' . $why . ')' . ($got['retry_after'] ? ', volta em ' . $got['retry_after'] : '') . '.';
        case 'limit':
            return $send('task_result', $base + ['ok' => false, 'type' => (string)$task['type'], 'error_code' => 'wa_limit', 'error' => 'rate-overlimit',
                'wa_error_code' => 'rate-overlimit', 'retry_later' => true, 'retry_after' => gmdate('Y-m-d\TH:i:s.000\Z', time() + 86400),
                'failed_phase' => 'criando_grupo', 'sender_phone' => $phone, 'lookups' => 0, 'attempt' => max(1, (int)$task['attempts'])]);
        case 'postpone':
            return $send('task_result', $base + ['ok' => false, 'type' => (string)$task['type'], 'error_code' => 'extension_unavailable', 'error' => 'simulação: intervalo entre criações',
                'retry_later' => true, 'retry_after' => gmdate('Y-m-d\TH:i:s.000\Z', time() + 300), 'sender_phone' => $phone, 'lookups' => 0,
                'attempt' => max(1, (int)$task['attempts'])]);
        case 'uncertain':
            return $send('task_result', $base + ['ok' => false, 'type' => (string)$task['type'], 'error_code' => 'create_uncertain',
                'error' => 'simulação: a página recarregou durante a criação', 'failed_phase' => 'criando_grupo', 'sender_phone' => $phone, 'lookups' => 0,
                'attempt' => max(1, (int)$task['attempts'])]);
        case 'received':
            return $send('task_received', $base + ['type' => (string)$task['type'], 'group_name' => (string)($payload['group']['name'] ?? ''), 'professionals' => count((array)($payload['professionals'] ?? []))]);
        case 'progress':
            return $send('task_progress', $base + ['phase' => 'adicionando', 'phase_label' => 'Adicionando profissionais', 'text' => 'simulação']);
        case 'group_ready':
            $new = $gid === '';
            $gid = $gid !== '' ? $gid : '120363' . random_int(100000, 999999) . random_int(100000, 999999) . '@g.us';
            $ref = $ref !== '' ? $ref : 'GRP-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
            return $send('group_ready', $base + ['group_ref' => $ref, 'gid' => $gid, 'group_name' => (string)($payload['group']['name'] ?? ($g['name'] ?? '')),
                'created' => $new, 'recreated' => false, 'previous_gid' => null, 'ambiguous_gids' => null]);
        case 'result_ok':
        case 'result_error':
            $ok = $action === 'result_ok';
            if ($gid === '') {
                $gid = '120363' . random_int(100000, 999999) . random_int(100000, 999999) . '@g.us';
                $ref = 'GRP-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
            }
            $pros = array_values(array_map(static fn($x) => is_array($x) ? (string)($x['phone'] ?? '') : (string)$x, (array)($payload['professionals'] ?? [])));
            $out = count($pros) > 1 ? [array_pop($pros)] : [];
            $msgId = $msgId !== '' ? $msgId : 'true_' . $gid . '_3EB0SIM' . strtoupper(bin2hex(random_bytes(6))) . '_' . $phone . '@c.us';
            return $send('task_result', $base + [
                'ok' => $ok, 'type' => (string)$task['type'], 'purpose' => $task['purpose'],
                'error_code' => $ok ? null : 'not_admin', 'error' => $ok ? null : 'simulação: não sou admin', 'failed_phase' => $ok ? null : 'enviando_mensagem',
                'sender_phone' => $phone,
                'group' => ['ref' => $ref, 'gid' => $gid, 'name' => (string)($payload['group']['name'] ?? ($g['name'] ?? '')), 'created' => true, 'recreated' => false, 'previous_gid' => null, 'closed_to_admins' => true],
                'message' => $ok ? ['id' => $msgId, 'ack' => 1, 'sent_at' => $now] : null,
                'members' => ['professionals_total' => count($pros) + count($out), 'in_group' => $pros, 'not_in_group' => $out, 'without_whatsapp' => [], 'group_size' => count($pros) + 1],
                'invites' => array_map(static fn($p) => ['phone' => $p, 'sent' => true, 'skipped' => false, 'reason' => null, 'link' => 'https://chat.whatsapp.com/SIMULACAO', 'error' => null], $out),
                'admins' => ['promoted' => 0, 'already' => 1, 'not_in_group' => []],
                'lookups' => 0, 'resolved_ids' => [],
                'finished_at' => $now,
            ], 'result|' . $task['task_id']);
        case 'ack_fail':
            return $send('message_ack', $base + ['msg_id' => $msgId, 'gid' => $gid, 'ack' => -1, 'ack_name' => 'falhou']);
        case 'reaction':
        case 'reaction_sync':
        case 'reaction_removed':
            if ($msgId === '') {
                return 'Mande antes o "Resultado OK" (a mensagem ainda não foi enviada).';
            }
            $who = wa_ext_phone((string)($o['reactor'] ?? ''));
            if ($who === '') {
                return 'Informe o número de quem reagiu.';
            }
            $removed = $action === 'reaction_removed';
            return $send('group_reaction', [
                'group_ref' => $ref, 'group_name' => (string)($g['name'] ?? ''), 'gid' => $gid, 'msg_id' => $msgId, 'kind' => 'captação',
                'card_id' => (int)$task['card_id'], 'cap_code' => (string)$task['cap_code'], 'task_id' => (string)$task['task_id'],
                'emoji' => $removed ? null : ((string)($o['emoji'] ?? '') ?: '👍'), 'removed' => $removed,
                'phone' => $who, 'sender' => '111222333444@lid', 'push_name' => trim((string)($o['push_name'] ?? '')) ?: null,
                'reacted_at' => $now, 'captured_at' => $now, 'updated_at' => $now,
                'source' => $action === 'reaction_sync' ? 'sync' : 'live',
            ]) . ' ' . wa_ext_last_reaction_note();
        case 'duplicate':
            return $send('task_result', ['ok' => true], 'result|' . $task['task_id']);
    }
    return 'Ação desconhecida.';
}

/** Resultado da última reação processada (para o simulador mostrar o motivo). */
function wa_ext_last_reaction_note(): string
{
    return isset($GLOBALS['__wa_ext_last_reaction']) ? '(' . $GLOBALS['__wa_ext_last_reaction'] . ')' : '';
}
