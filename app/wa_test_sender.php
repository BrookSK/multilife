<?php

declare(strict_types=1);

/**
 * Envio de teste programado (Configurações → WhatsApp → Envio de teste programado).
 *
 * Cada programação escolhe um ou mais WhatsApps do sistema, um número de destino,
 * a mensagem e o intervalo em minutos. A cada intervalo:
 *  - modo "alternar": sai UMA mensagem, cada vez por um dos WhatsApps escolhidos;
 *  - modo "todos": cada WhatsApp escolhido manda a sua mensagem.
 * Quem dispara é o cron que já roda a cada minuto (cron/integration_jobs_run.php)
 * e também cron/whatsapp_test_sender.php. As mensagens aparecem no Chat ao Vivo.
 * Tabelas wa_test_schedules e wa_test_sends (criadas sozinhas).
 */

const WA_TEST_MIN_INTERVAL = 1;
const WA_TEST_MAX_INTERVAL = 1440;
const WA_TEST_DEFAULT_MESSAGE = "Teste automático #{contador}\nWhatsApp: {whatsapp}\nHorário: {hora}";

function wa_test_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS wa_test_schedules (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(120) NOT NULL,
            instances TEXT NOT NULL,
            phone VARCHAR(30) NOT NULL,
            message TEXT NOT NULL,
            interval_minutes INT UNSIGNED NOT NULL DEFAULT 15,
            mode VARCHAR(12) NOT NULL DEFAULT 'alternar',
            active TINYINT(1) NOT NULL DEFAULT 1,
            rotate_index INT UNSIGNED NOT NULL DEFAULT 0,
            next_run_at INT UNSIGNED NOT NULL DEFAULT 0,
            last_run_at INT UNSIGNED NOT NULL DEFAULT 0,
            sent_count INT UNSIGNED NOT NULL DEFAULT 0,
            fail_count INT UNSIGNED NOT NULL DEFAULT 0,
            last_result VARCHAR(255) NULL,
            created_by INT UNSIGNED NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            INDEX idx_due (active, next_run_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        db()->exec("CREATE TABLE IF NOT EXISTS wa_test_sends (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            schedule_id INT UNSIGNED NOT NULL,
            instance_name VARCHAR(100) NOT NULL,
            phone VARCHAR(30) NOT NULL,
            ok TINYINT(1) NOT NULL DEFAULT 0,
            http INT NULL,
            ms INT UNSIGNED NULL,
            error VARCHAR(255) NULL,
            external_message_id VARCHAR(100) NULL,
            sent_at INT UNSIGNED NOT NULL,
            PRIMARY KEY (id),
            INDEX idx_schedule (schedule_id, id),
            INDEX idx_sent_at (sent_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('[WA_TEST] tabelas: ' . $e->getMessage());
    }
}

/** Telefone só com dígitos; 10 ou 11 dígitos (DDD + número) ganham o 55 do Brasil. */
function wa_test_normalize_phone(string $phone): string
{
    $d = (string)preg_replace('/\D+/', '', $phone);
    if (strlen($d) === 10 || strlen($d) === 11) {
        $d = '55' . $d;
    }
    return $d;
}

/** @return string[] */
function wa_test_schedule_instances(array $row): array
{
    $list = json_decode((string)($row['instances'] ?? '[]'), true);
    return is_array($list) ? array_values(array_filter(array_map('strval', $list), static fn($n) => $n !== '')) : [];
}

/** @return array<int, array> */
function wa_test_schedules(): array
{
    wa_test_ensure_schema();
    try {
        return db()->query('SELECT * FROM wa_test_schedules ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

function wa_test_schedule(int $id): ?array
{
    wa_test_ensure_schema();
    $st = db()->prepare('SELECT * FROM wa_test_schedules WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Cria ou altera uma programação.
 * @return array{ok:bool, id:int, error:string}
 */
function wa_test_save(array $in, int $userId): array
{
    wa_test_ensure_schema();
    $id = (int)($in['id'] ?? 0);
    $name = trim((string)($in['name'] ?? ''));
    $phone = wa_test_normalize_phone((string)($in['phone'] ?? ''));
    $message = trim(str_replace("\r\n", "\n", (string)($in['message'] ?? '')));
    $interval = (int)($in['interval_minutes'] ?? 15);
    $mode = (string)($in['mode'] ?? 'alternar') === 'todos' ? 'todos' : 'alternar';
    $active = !empty($in['active']) ? 1 : 0;
    $known = array_map(static fn($r) => (string)$r['instance_name'], whatsapp_list_all_instances());
    $instances = array_values(array_unique(array_filter(array_map('strval', (array)($in['instances'] ?? [])),
        static fn($n) => in_array($n, $known, true))));

    if (!$instances) {
        return ['ok' => false, 'id' => $id, 'error' => 'Escolha pelo menos um WhatsApp para enviar.'];
    }
    if (strlen($phone) < 12 || strlen($phone) > 15) {
        return ['ok' => false, 'id' => $id, 'error' => 'Número de destino inválido. Use DDD + número (ex.: 17 99999-9999) ou com o 55 na frente.'];
    }
    if ($interval < WA_TEST_MIN_INTERVAL || $interval > WA_TEST_MAX_INTERVAL) {
        return ['ok' => false, 'id' => $id, 'error' => 'O intervalo precisa ficar entre ' . WA_TEST_MIN_INTERVAL . ' e ' . WA_TEST_MAX_INTERVAL . ' minutos.'];
    }
    if ($message === '') {
        $message = WA_TEST_DEFAULT_MESSAGE;
    }
    if ($name === '') {
        $name = 'Teste para ' . $phone;
    }
    $name = mb_substr($name, 0, 120);
    $message = mb_substr($message, 0, 2000);

    if ($id > 0) {
        $old = wa_test_schedule($id);
        if ($old === null) {
            return ['ok' => false, 'id' => 0, 'error' => 'Programação não encontrada.'];
        }
        // Ligou agora (ou mudou o intervalo): o próximo envio conta a partir de agora
        $next = (int)$old['next_run_at'];
        if ($active && (!(int)$old['active'] || (int)$old['interval_minutes'] !== $interval)) {
            $next = time() + $interval * 60;
        }
        db()->prepare('UPDATE wa_test_schedules SET name = ?, instances = ?, phone = ?, message = ?, interval_minutes = ?, mode = ?, active = ?, next_run_at = ? WHERE id = ?')
            ->execute([$name, json_encode($instances), $phone, $message, $interval, $mode, $active, $next, $id]);
        return ['ok' => true, 'id' => $id, 'error' => ''];
    }
    // Nova: o primeiro envio sai na próxima rodada do cron (até 1 min)
    db()->prepare('INSERT INTO wa_test_schedules (name, instances, phone, message, interval_minutes, mode, active, next_run_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$name, json_encode($instances), $phone, $message, $interval, $mode, $active, time(), $userId > 0 ? $userId : null]);
    return ['ok' => true, 'id' => (int)db()->lastInsertId(), 'error' => ''];
}

function wa_test_set_active(int $id, bool $active): void
{
    wa_test_ensure_schema();
    $row = wa_test_schedule($id);
    if ($row === null) {
        return;
    }
    db()->prepare('UPDATE wa_test_schedules SET active = ?, next_run_at = ? WHERE id = ?')
        ->execute([$active ? 1 : 0, $active ? time() : (int)$row['next_run_at'], $id]);
}

function wa_test_delete(int $id): void
{
    wa_test_ensure_schema();
    db()->prepare('DELETE FROM wa_test_schedules WHERE id = ?')->execute([$id]);
    db()->prepare('DELETE FROM wa_test_sends WHERE schedule_id = ?')->execute([$id]);
}

/** Texto com {contador}, {whatsapp}, {hora}, {data} e {destino} trocados. */
function wa_test_render_message(array $row, string $instance, int $counter): string
{
    return strtr((string)$row['message'], [
        '{contador}' => (string)$counter,
        '{whatsapp}' => $instance,
        '{hora}' => date('H:i:s'),
        '{data}' => date('d/m/Y'),
        '{destino}' => (string)$row['phone'],
    ]);
}

/** Grava a mensagem enviada no Chat ao Vivo (sem duplicar com o eco do webhook). */
function wa_test_store_sent(string $instance, string $phone, string $text, string $extId): void
{
    try {
        $jid = chat_store_normalize_jid($phone . '@s.whatsapp.net');
        $locked = $extId !== '' && chat_msg_lock($extId, 10);
        try {
            if ($extId === '' || chat_msg_find_by_external_id($extId) === 0) {
                db()->prepare('INSERT INTO chat_messages (remote_jid, instance_name, message_text, message_type, from_me, message_timestamp, external_message_id) VALUES (?, ?, ?, \'text\', 1, ?, ?)')
                    ->execute([$jid, $instance, $text, time(), $extId !== '' ? $extId : null]);
            }
        } finally {
            if ($locked) {
                chat_msg_unlock($extId);
            }
        }
        db()->prepare("INSERT INTO chat_contacts (remote_jid, instance_name, contact_name, is_group, last_message_timestamp)
                       VALUES (?, ?, ?, 0, ?)
                       ON DUPLICATE KEY UPDATE instance_name = COALESCE(instance_name, VALUES(instance_name)), last_message_timestamp = VALUES(last_message_timestamp)")
            ->execute([$jid, $instance, $phone, time()]);
    } catch (Throwable $e) {
        error_log('[WA_TEST] gravar no chat: ' . $e->getMessage());
    }
}

/**
 * Um envio de teste por um WhatsApp.
 * @return array{ok:bool, http:int, error:string, ms:int}
 */
function wa_test_send_one(array $row, string $instance, int $counter): array
{
    $phone = (string)$row['phone'];
    $text = wa_test_render_message($row, $instance, $counter);
    $t0 = microtime(true);
    $http = 0;
    $error = '';
    $extId = '';
    try {
        $api = new WhatsAppApi((string)wa_api_base_url(), (string)wa_api_key(), $instance);
        $res = $api->sendText($phone, $text);
        $http = (int)($res['status'] ?? 0);
        if ($http >= 200 && $http < 300) {
            $j = is_array($res['json'] ?? null) ? $res['json'] : [];
            $extId = (string)($j['key']['id'] ?? ($j['data']['key']['id'] ?? ''));
        } else {
            $error = function_exists('wa_api_error_message') ? wa_api_error_message($res) : ('HTTP ' . $http);
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
    $ms = (int)round((microtime(true) - $t0) * 1000);
    $ok = $error === '' && $http >= 200 && $http < 300;
    if ($ok) {
        wa_test_store_sent($instance, $phone, $text, $extId);
    }
    try {
        db()->prepare('INSERT INTO wa_test_sends (schedule_id, instance_name, phone, ok, http, ms, error, external_message_id, sent_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([(int)$row['id'], $instance, $phone, $ok ? 1 : 0, $http ?: null, $ms, $ok ? null : mb_strimwidth($error, 0, 255, ''), $extId !== '' ? $extId : null, time()]);
    } catch (Throwable $e) {
        error_log('[WA_TEST] histórico: ' . $e->getMessage());
    }
    if (function_exists('wa_event_log')) {
        wa_event_log($ok ? 'info' : 'error', 'enviada', $ok ? 'teste_programado_enviado' : 'teste_programado_falhou', [
            'instance' => $instance, 'jid' => $phone, 'http' => $http ?: null, 'ms' => $ms,
            'summary' => ($ok ? 'Envio de teste "' : 'Envio de teste NÃO saiu "') . (string)$row['name'] . '" para ' . $phone . ($ok ? '' : ': ' . mb_substr($error, 0, 200)),
        ]);
    }
    return ['ok' => $ok, 'http' => $http, 'error' => $error, 'ms' => $ms];
}

/**
 * Faz o envio de uma programação agora (pelo cron ou pelo botão "Enviar agora").
 * @return array{sent:int, failed:int, summary:string}
 */
function wa_test_run_schedule(array $row): array
{
    $instances = wa_test_schedule_instances($row);
    $out = ['sent' => 0, 'failed' => 0, 'summary' => ''];
    if (!$instances) {
        $out['summary'] = 'Nenhum WhatsApp escolhido.';
        return $out;
    }
    $rotate = (int)$row['rotate_index'];
    $use = (string)$row['mode'] === 'todos' ? $instances : [$instances[$rotate % count($instances)]];
    $counter = (int)$row['sent_count'] + (int)$row['fail_count'];
    $parts = [];
    foreach ($use as $inst) {
        $counter++;
        $r = wa_test_send_one($row, $inst, $counter);
        if ($r['ok']) {
            $out['sent']++;
            $parts[] = $inst . ': enviada';
        } else {
            $out['failed']++;
            $parts[] = $inst . ': ' . mb_strimwidth($r['error'], 0, 120, '…');
        }
    }
    $out['summary'] = mb_strimwidth(implode(' · ', $parts), 0, 255, '…');
    db()->prepare('UPDATE wa_test_schedules SET sent_count = sent_count + ?, fail_count = fail_count + ?, rotate_index = ?, last_run_at = ?, last_result = ? WHERE id = ?')
        ->execute([$out['sent'], $out['failed'], ($rotate + 1) % max(1, count($instances)), time(), $out['summary'], (int)$row['id']]);
    return $out;
}

/**
 * Rodada do cron: envia as programações que chegaram na hora. Uma rodada por vez
 * no sistema todo; cada programação é "reservada" antes de enviar, então dois
 * crons ao mesmo tempo nunca mandam a mesma mensagem duas vezes.
 */
function wa_test_tick(int $timeBudgetSeconds = 40): int
{
    wa_test_ensure_schema();
    try {
        if ((int)db()->query("SELECT GET_LOCK('ml_wa_test_sender', 0)")->fetchColumn() !== 1) {
            return 0;
        }
    } catch (Throwable $e) {
        return 0;
    }
    $done = 0;
    try {
        $deadline = time() + max(5, $timeBudgetSeconds);
        $st = db()->prepare('SELECT * FROM wa_test_schedules WHERE active = 1 AND next_run_at <= ? ORDER BY next_run_at ASC LIMIT 20');
        $st->execute([time()]);
        $claim = db()->prepare('UPDATE wa_test_schedules SET next_run_at = ? WHERE id = ? AND active = 1 AND next_run_at = ?');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (time() >= $deadline) {
                break;
            }
            // Próximo envio marcado ANTES de enviar: se o envio travar, não repete em rajada
            $claim->execute([time() + max(1, (int)$row['interval_minutes']) * 60, (int)$row['id'], (int)$row['next_run_at']]);
            if ($claim->rowCount() === 0) {
                continue;
            }
            wa_test_run_schedule($row);
            $done++;
        }
        // Histórico de mais de 30 dias sai
        if (random_int(1, 50) === 1) {
            db()->prepare('DELETE FROM wa_test_sends WHERE sent_at < ?')->execute([time() - 30 * 86400]);
        }
    } catch (Throwable $e) {
        error_log('[WA_TEST] rodada: ' . $e->getMessage());
    } finally {
        try { db()->query("SELECT RELEASE_LOCK('ml_wa_test_sender')"); } catch (Throwable $e) {}
    }
    return $done;
}

/** Últimos envios (de uma programação ou de todas). */
function wa_test_recent_sends(int $scheduleId = 0, int $limit = 50): array
{
    wa_test_ensure_schema();
    try {
        if ($scheduleId > 0) {
            $st = db()->prepare('SELECT * FROM wa_test_sends WHERE schedule_id = ? ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)));
            $st->execute([$scheduleId]);
        } else {
            $st = db()->query('SELECT * FROM wa_test_sends ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)));
        }
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}
