<?php

declare(strict_types=1);

/**
 * Captação automática (teste em massa de grupos e reações): faz sozinho o clique em
 * "Realizar Captação" de cada card escolhido, um por vez, com intervalos configuráveis
 * entre uma captação e a próxima (ex.: 5, 10, 3, 2, 7 minutos).
 *
 * - Card com uma especialidade: uma captação. Multidisciplinar: uma captação por
 *   especialidade (o mesmo que "Captar esta" na tela do card).
 * - Faz as mesmas conferências do clique (card completo, profissional no local,
 *   captação já em andamento) e enfileira com demand_dispatch_enqueue_full(), o mesmo
 *   caminho da tela. Quem roda é o cron que já roda a cada minuto
 *   (cron/integration_jobs_run.php → cap_auto_tick()).
 * - Acompanhamento (admin_captacao_automatica.php): captação, grupo criado ou não,
 *   mensagem enviada/confirmada, reações que chegaram e interesses registrados.
 * Tabelas cap_auto_campaigns e cap_auto_items (criadas sozinhas).
 */

const CAP_AUTO_DEFAULT_INTERVALS = '5, 10, 3, 2, 7';
const CAP_AUTO_MAX_ITEMS = 300;

function cap_auto_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS cap_auto_campaigns (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(120) NOT NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'pausada',
            intervals VARCHAR(255) NOT NULL,
            interval_mode VARCHAR(12) NOT NULL DEFAULT 'sequencia',
            interval_pos INT UNSIGNED NOT NULL DEFAULT 0,
            title_filter VARCHAR(120) NOT NULL DEFAULT '',
            include_multi TINYINT(1) NOT NULL DEFAULT 1,
            user_id INT UNSIGNED NULL,
            next_run_at INT UNSIGNED NOT NULL DEFAULT 0,
            last_message VARCHAR(255) NULL,
            created_at INT UNSIGNED NOT NULL,
            started_at INT UNSIGNED NOT NULL DEFAULT 0,
            finished_at INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            INDEX idx_due (status, next_run_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        db()->exec("CREATE TABLE IF NOT EXISTS cap_auto_items (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            campaign_id INT UNSIGNED NOT NULL,
            position INT UNSIGNED NOT NULL,
            demand_id BIGINT UNSIGNED NOT NULL,
            sub_request_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            specialty VARCHAR(120) NULL,
            title VARCHAR(255) NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'pendente',
            reason VARCHAR(255) NULL,
            run_id BIGINT UNSIGNED NULL,
            dispatch_log_id BIGINT UNSIGNED NULL,
            started_at INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            INDEX idx_campaign (campaign_id, position),
            INDEX idx_demand (demand_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Teste fora do horário de envio (8h–20h): só vale para as tarefas desta automação.
        if (!db()->query("SHOW COLUMNS FROM cap_auto_campaigns LIKE 'any_hour'")->fetch()) {
            db()->exec('ALTER TABLE cap_auto_campaigns ADD COLUMN any_hour TINYINT(1) NOT NULL DEFAULT 0');
        }
        // Extensão do WhatsApp (número) por onde a automação capta; vazio = a padrão.
        if (!db()->query("SHOW COLUMNS FROM cap_auto_campaigns LIKE 'sender_phone'")->fetch()) {
            db()->exec('ALTER TABLE cap_auto_campaigns ADD COLUMN sender_phone VARCHAR(20) NULL');
        }
    } catch (Throwable $e) {
        error_log('[CAP_AUTO] tabelas: ' . $e->getMessage());
    }
}

/** Liga/desliga "pode rodar fora do horário de envio" (teste) de uma automação. */
function cap_auto_set_any_hour(int $id, bool $on): void
{
    cap_auto_ensure_schema();
    db()->prepare('UPDATE cap_auto_campaigns SET any_hour = ? WHERE id = ?')->execute([$on ? 1 : 0, $id]);
}

/**
 * A tarefa da extensão veio de uma automação de teste que pode rodar fora do horário
 * de envio? Confere pela captação (run_id) ou pelo disparo (dispatch_log_id, usado pela
 * mensagem de CAPTAÇÃO FINALIZADA desses cards).
 */
function cap_auto_task_any_hour(array $task): bool
{
    $run = (int)($task['run_id'] ?? 0);
    $log = (int)($task['dispatch_log_id'] ?? 0);
    if ($run <= 0 && $log <= 0) {
        return false;
    }
    try {
        cap_auto_ensure_schema();
        // Finalização: a tarefa não tem run_id; acha a captação do mesmo disparo.
        $st = db()->prepare("SELECT 1 FROM cap_auto_items i INNER JOIN cap_auto_campaigns c ON c.id = i.campaign_id
            WHERE c.any_hour = 1 AND ((? > 0 AND i.run_id = ?) OR (? > 0 AND i.dispatch_log_id = ?)
                OR (? > 0 AND i.run_id IN (SELECT t.run_id FROM wa_extension_tasks t WHERE t.dispatch_log_id = ? AND t.type = 'captacao' AND t.run_id IS NOT NULL)))
            LIMIT 1");
        $st->execute([$run, $run, $log, $log, $log, $log]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/** "5, 10, 3" -> [5, 10, 3] (minutos de 1 a 240). */
function cap_auto_parse_intervals(string $raw): array
{
    $out = [];
    foreach (preg_split('/[^0-9]+/', $raw) ?: [] as $p) {
        if ($p !== '' && (int)$p >= 1 && (int)$p <= 240) {
            $out[] = (int)$p;
        }
    }
    return array_slice($out, 0, 50);
}

/**
 * Captações possíveis dos cards (um item por card; multidisciplinar: um por especialidade).
 * @return array<int, array{demand_id:int, sub_request_id:int, specialty:string, title:string}>
 */
function cap_auto_candidates(string $titleFilter, bool $includeMulti, int $max = CAP_AUTO_MAX_ITEMS): array
{
    $titleFilter = trim($titleFilter);
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $titleFilter) . '%';
    $st = db()->prepare("SELECT id, title, specialty, status, COALESCE(has_multiple_requests, 0) AS multi FROM demands
                         WHERE title LIKE ? AND status IN ('aguardando_captacao', 'em_captacao') ORDER BY id ASC LIMIT 1000");
    $st->execute([$like]);
    $out = [];
    $subSt = db()->prepare("SELECT id, specialty, status FROM demand_sub_requests WHERE demand_id = ? ORDER BY id ASC");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) {
        if ((int)$d['multi'] === 1) {
            if (!$includeMulti) {
                continue;
            }
            $subSt->execute([(int)$d['id']]);
            foreach ($subSt->fetchAll(PDO::FETCH_ASSOC) as $s) {
                if (in_array((string)$s['status'], ['em_captacao', 'concluido', 'cancelado'], true)) {
                    continue;
                }
                $out[] = ['demand_id' => (int)$d['id'], 'sub_request_id' => (int)$s['id'], 'specialty' => (string)$s['specialty'], 'title' => (string)$d['title']];
            }
        } elseif ((string)$d['status'] === 'aguardando_captacao') {
            $out[] = ['demand_id' => (int)$d['id'], 'sub_request_id' => 0, 'specialty' => (string)$d['specialty'], 'title' => (string)$d['title']];
        }
        if (count($out) >= $max) {
            break;
        }
    }
    return array_slice($out, 0, $max);
}

/**
 * Cria a automação com a fila de captações. $start = começa já (a primeira sai no
 * próximo minuto do cron).
 * @return array{ok:bool, id:int, error:string, count:int}
 */
function cap_auto_create(array $in, int $userId): array
{
    cap_auto_ensure_schema();
    $intervals = cap_auto_parse_intervals((string)($in['intervals'] ?? ''));
    if (!$intervals) {
        return ['ok' => false, 'id' => 0, 'error' => 'Informe pelo menos um intervalo em minutos (de 1 a 240), ex.: 5, 10, 3, 2, 7.', 'count' => 0];
    }
    $filter = trim((string)($in['title_filter'] ?? ''));
    if (mb_strlen($filter) < 2) {
        return ['ok' => false, 'id' => 0, 'error' => 'Informe o texto do título dos cards (ex.: [TESTE).', 'count' => 0];
    }
    $max = max(1, min(CAP_AUTO_MAX_ITEMS, (int)($in['max_items'] ?? CAP_AUTO_MAX_ITEMS)));
    $includeMulti = !empty($in['include_multi']);
    $items = cap_auto_candidates($filter, $includeMulti, $max);
    if (!$items) {
        return ['ok' => false, 'id' => 0, 'error' => 'Nenhum card "Aguardando Captação" com "' . $filter . '" no título.', 'count' => 0];
    }
    if (!empty($in['shuffle'])) {
        shuffle($items);
    }
    $start = !empty($in['start']);
    $now = time();
    $name = trim((string)($in['name'] ?? ''));
    db()->prepare("INSERT INTO cap_auto_campaigns (name, status, intervals, interval_mode, title_filter, include_multi, user_id, next_run_at, created_at, started_at, any_hour, sender_phone)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([$name !== '' ? mb_substr($name, 0, 120) : 'Captação automática ' . date('d/m H:i'), $start ? 'rodando' : 'pausada',
            implode(', ', $intervals), (string)($in['interval_mode'] ?? '') === 'aleatorio' ? 'aleatorio' : 'sequencia',
            mb_substr($filter, 0, 120), $includeMulti ? 1 : 0, $userId > 0 ? $userId : null, $start ? $now : 0, $now, $start ? $now : 0,
            !empty($in['any_hour']) ? 1 : 0, wa_ext_device_phone_for((string)($in['sender_phone'] ?? '')) ?: null]);
    $id = (int)db()->lastInsertId();
    $ins = db()->prepare('INSERT INTO cap_auto_items (campaign_id, position, demand_id, sub_request_id, specialty, title) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ($items as $i => $it) {
        $ins->execute([$id, $i + 1, $it['demand_id'], $it['sub_request_id'], mb_substr($it['specialty'], 0, 120), mb_substr($it['title'], 0, 255)]);
    }
    return ['ok' => true, 'id' => $id, 'error' => '', 'count' => count($items)];
}

function cap_auto_campaign(int $id): ?array
{
    cap_auto_ensure_schema();
    $st = db()->prepare('SELECT * FROM cap_auto_campaigns WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

function cap_auto_campaigns(int $limit = 20): array
{
    cap_auto_ensure_schema();
    try {
        return db()->query('SELECT * FROM cap_auto_campaigns ORDER BY id DESC LIMIT ' . max(1, $limit))->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Cancela tudo o que a automação deixou aberto (usado no "Encerrar" e no "Zerar o histórico"):
 *  - captações que ainda não começaram (na fila do cron): o worker não dispara mais;
 *  - tarefas da extensão do WhatsApp na fila ou entregues: saem da fila (a extensão não
 *    recebe mais). Se a extensão já estava executando uma, ela termina e o resultado
 *    ainda é registrado;
 *  - itens que ainda esperavam a vez: ficam "pulado" (automação encerrada);
 *  - o popup "Captação em andamento" dessas captações fecha.
 * Os cards continuam "Aguardando Captação" e podem ser captados de novo.
 * @return array{tarefas:int, captacoes:int, itens:int}
 */
function cap_auto_cancel_open(int $campaignId, string $why = 'Automação encerrada.'): array
{
    cap_auto_ensure_schema();
    $out = ['tarefas' => 0, 'captacoes' => 0, 'itens' => 0];
    $why = mb_substr($why, 0, 200);
    $runs = db()->prepare('SELECT DISTINCT run_id FROM cap_auto_items WHERE campaign_id = ? AND run_id IS NOT NULL');
    $runs->execute([$campaignId]);
    $runIds = array_values(array_filter(array_map('intval', $runs->fetchAll(PDO::FETCH_COLUMN))));
    foreach (array_chunk($runIds, 200) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        // Extensão do WhatsApp: tarefas ainda abertas destas captações.
        if (function_exists('wa_ext_tables_exist') && wa_ext_tables_exist()) {
            $open = db()->prepare("SELECT id, run_id, dispatch_log_id FROM wa_extension_tasks
                WHERE run_id IN ($in) AND type = 'captacao' AND status IN ('pendente','entregue','recebida','executando')");
            $open->execute($chunk);
            foreach ($open->fetchAll(PDO::FETCH_ASSOC) as $t) {
                $u = db()->prepare("UPDATE wa_extension_tasks SET status = 'expirada', error = ?, finished_at = NOW(), phase = NULL
                    WHERE id = ? AND status IN ('pendente','entregue','recebida','executando')");
                $u->execute(['Cancelada: ' . $why, (int)$t['id']]);
                $out['tarefas'] += $u->rowCount();
                if ((int)$t['dispatch_log_id'] > 0) {
                    db()->prepare("UPDATE demand_dispatch_logs SET dispatch_status = 'error', error_message = ? WHERE id = ? AND dispatch_status = 'queued'")
                        ->execute([mb_strimwidth('Cancelada: ' . $why, 0, 255, '…'), (int)$t['dispatch_log_id']]);
                }
                db()->prepare("UPDATE demand_dispatch_runs SET status = 'failed', phase = 'cancelled', phase_message = ?, result_message = ?
                    WHERE id = ? AND status IN ('queued','processing')")
                    ->execute(['Cancelada: ' . $why, 'Captação cancelada: ' . $why, (int)$t['run_id']]);
            }
        }
        // Captações que o cron ainda não começou: o worker vê "cancelled" e não dispara.
        $q = db()->prepare("UPDATE demand_dispatch_runs SET status = 'failed', phase = 'cancelled', phase_message = ?, result_message = ?
            WHERE id IN ($in) AND status = 'queued'");
        $q->execute(array_merge(['Cancelada: ' . $why, 'Captação cancelada: ' . $why], $chunk));
        $out['captacoes'] += $q->rowCount();
    }
    $it = db()->prepare("UPDATE cap_auto_items SET status = 'pulado', reason = ? WHERE campaign_id = ? AND status = 'pendente'");
    $it->execute([$why, $campaignId]);
    $out['itens'] = $it->rowCount();
    return $out;
}

/** Quantas captações desta automação ainda estão abertas (fila do cron ou da extensão). */
function cap_auto_open_count(int $campaignId): int
{
    try {
        $sql = "SELECT COUNT(*) FROM demand_dispatch_runs r INNER JOIN cap_auto_items i ON i.run_id = r.id
                WHERE i.campaign_id = ? AND r.status IN ('queued','processing')";
        $st = db()->prepare($sql);
        $st->execute([$campaignId]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/** pausar | retomar | parar */
function cap_auto_set_status(int $id, string $action): void
{
    cap_auto_ensure_schema();
    $c = cap_auto_campaign($id);
    if ($c === null) {
        return;
    }
    if (in_array((string)$c['status'], ['concluida', 'parada'], true)) {
        // Já encerrada: "Encerrar" de novo só cancela o que ficou aberto.
        if ($action === 'parar') {
            $r = cap_auto_cancel_open($id, 'automação "' . (string)$c['name'] . '" encerrada.');
            db()->prepare('UPDATE cap_auto_campaigns SET last_message = ? WHERE id = ?')
                ->execute([mb_substr('Canceladas: ' . ($r['tarefas'] + $r['captacoes']) . ' captação(ões) que tinham ficado em aberto.', 0, 250), $id]);
        }
        return;
    }
    if ($action === 'retomar') {
        db()->prepare("UPDATE cap_auto_campaigns SET status = 'rodando', next_run_at = ?, started_at = IF(started_at = 0, ?, started_at) WHERE id = ?")
            ->execute([time(), time(), $id]);
    } elseif ($action === 'pausar') {
        db()->prepare("UPDATE cap_auto_campaigns SET status = 'pausada' WHERE id = ?")->execute([$id]);
    } elseif ($action === 'parar') {
        db()->prepare("UPDATE cap_auto_campaigns SET status = 'parada', finished_at = ? WHERE id = ?")->execute([time(), $id]);
        // Encerrar cancela também o que ficou aberto (fila do cron e da extensão).
        $r = cap_auto_cancel_open($id, 'automação "' . (string)$c['name'] . '" encerrada.');
        db()->prepare('UPDATE cap_auto_campaigns SET last_message = ? WHERE id = ?')
            ->execute([mb_substr('Encerrada. Canceladas: ' . ($r['tarefas'] + $r['captacoes']) . ' captação(ões) em aberto e ' . $r['itens'] . ' que esperavam a vez.', 0, 250), $id]);
    }
}

/** Próximo intervalo (minutos) e a nova posição na sequência. */
function cap_auto_next_interval(array $c): array
{
    $list = cap_auto_parse_intervals((string)$c['intervals']) ?: [5];
    $pos = (int)$c['interval_pos'];
    if ((string)$c['interval_mode'] === 'aleatorio') {
        return [$list[random_int(0, count($list) - 1)], $pos + 1];
    }
    return [$list[$pos % count($list)], $pos + 1];
}

/**
 * O "clique" em Realizar Captação de um item: mesmas conferências da tela e enfileira.
 * @return array{status:string, reason:string, run_id:int}
 */
function cap_auto_fire_item(array $item, int $userId, string $senderPhone = ''): array
{
    $demandId = (int)$item['demand_id'];
    $subId = (int)$item['sub_request_id'];
    $st = db()->prepare('SELECT * FROM demands WHERE id = ?');
    $st->execute([$demandId]);
    $d = $st->fetch(PDO::FETCH_ASSOC);
    if (!$d) {
        return ['status' => 'pulado', 'reason' => 'Card não existe mais.', 'run_id' => 0];
    }
    if (!in_array((string)$d['status'], ['aguardando_captacao', 'em_captacao'], true) || ($subId === 0 && (string)$d['status'] !== 'aguardando_captacao')) {
        return ['status' => 'pulado', 'reason' => 'Card não está mais aguardando captação (situação: ' . (string)$d['status'] . ').', 'run_id' => 0];
    }
    if (array_key_exists('is_confidential', $d) && (int)$d['is_confidential'] === 1) {
        return ['status' => 'pulado', 'reason' => 'Captação sigilosa: não vai para grupo.', 'run_id' => 0];
    }
    $sub = null;
    $check = $d;
    if ($subId > 0) {
        $s2 = db()->prepare('SELECT * FROM demand_sub_requests WHERE id = ? AND demand_id = ?');
        $s2->execute([$subId, $demandId]);
        $sub = $s2->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($sub === null) {
            return ['status' => 'pulado', 'reason' => 'Especialidade não existe mais no card.', 'run_id' => 0];
        }
        if (in_array((string)$sub['status'], ['em_captacao', 'concluido', 'cancelado'], true)) {
            return ['status' => 'pulado', 'reason' => 'Esta especialidade já está ' . (string)$sub['status'] . '.', 'run_id' => 0];
        }
        foreach (['specialty', 'location_city', 'location_state', 'location_street', 'location_neighborhood'] as $k) {
            if (trim((string)($sub[$k] ?? '')) !== '') {
                $check[$k] = $sub[$k];
            }
        }
    }
    if (function_exists('demand_missing_fields')) {
        $miss = demand_missing_fields($check);
        if (!empty($miss['blocking'])) {
            return ['status' => 'pulado', 'reason' => 'Card incompleto: falta ' . implode(', ', $miss['blocking']) . '.', 'run_id' => 0];
        }
    }
    $testMode = (string)admin_setting_get('feature.captacao_test_mode', '0') === '1';
    try {
        $pre = dispatch_precheck_professionals(dispatch_resolve_location($d, $sub), $testMode);
        if (empty($pre['ok'])) {
            return ['status' => 'pulado', 'reason' => mb_substr((string)($pre['message'] ?? 'Sem profissional para o local.'), 0, 250), 'run_id' => 0];
        }
    } catch (Throwable $e) {
        error_log('[CAP_AUTO] precheck: ' . $e->getMessage());
    }
    demand_dispatch_ensure_run_columns();
    $dup = db()->prepare("SELECT id FROM demand_dispatch_runs WHERE demand_id = ? AND COALESCE(sub_request_id, 0) = ?
        AND group_jid = '' AND status IN ('queued','processing') AND updated_at > DATE_SUB(NOW(), INTERVAL 5 MINUTE) ORDER BY id DESC LIMIT 1");
    $dup->execute([$demandId, $subId]);
    if ($running = (int)($dup->fetchColumn() ?: 0)) {
        return ['status' => 'iniciado', 'reason' => 'Já estava em andamento.', 'run_id' => $running];
    }
    try {
        $runId = demand_dispatch_enqueue_full($demandId, $subId, $userId > 0 ? $userId : null, 'city', $senderPhone);
    } catch (Throwable $e) {
        return ['status' => 'erro', 'reason' => mb_substr('Falha ao enfileirar: ' . $e->getMessage(), 0, 250), 'run_id' => 0];
    }
    return ['status' => 'iniciado', 'reason' => '', 'run_id' => $runId];
}

/** Dispara o próximo item da automação (pula os que não dá para captar). */
function cap_auto_run_next(array $c): string
{
    $id = (int)$c['id'];
    // Pela extensão do WhatsApp: só dispara a próxima depois que a extensão pegou a
    // anterior. Senão, com a extensão fechada, as captações se acumulam e saem todas
    // juntas quando ela voltar (sem respeitar os intervalos).
    if (function_exists('wa_ext_enabled') && wa_ext_enabled() && wa_ext_tables_exist()) {
        $wait = db()->prepare("SELECT t.task_id, t.sender_phone, t.claimed_by_phone FROM wa_extension_tasks t
            INNER JOIN cap_auto_items i ON i.run_id = t.run_id
            WHERE i.campaign_id = ? AND t.type = 'captacao' AND t.status IN ('pendente','entregue') LIMIT 1");
        $wait->execute([$id]);
        if ($w = $wait->fetch(PDO::FETCH_ASSOC)) {
            $wPhone = (string)($w['claimed_by_phone'] ?? '') ?: (string)($w['sender_phone'] ?? '');
            db()->prepare('UPDATE cap_auto_campaigns SET next_run_at = ?, last_message = ? WHERE id = ?')
                ->execute([time() + 60, mb_substr('Esperando a extensão do WhatsApp pegar a captação anterior. ' . wa_ext_waiting_message($wPhone, !empty($c['any_hour'])), 0, 250), $id]);
            return 'aguardando';
        }
    }
    $pick = db()->prepare("SELECT * FROM cap_auto_items WHERE campaign_id = ? AND status = 'pendente' ORDER BY position ASC LIMIT 1");
    $upd = db()->prepare('UPDATE cap_auto_items SET status = ?, reason = ?, run_id = ?, started_at = ? WHERE id = ?');
    for ($i = 0; $i < 30; $i++) {
        $pick->execute([$id]);
        $item = $pick->fetch(PDO::FETCH_ASSOC);
        if (!$item) {
            db()->prepare("UPDATE cap_auto_campaigns SET status = 'concluida', finished_at = ?, last_message = 'Todos os cards foram captados.' WHERE id = ?")
                ->execute([time(), $id]);
            return 'concluida';
        }
        $r = cap_auto_fire_item($item, (int)($c['user_id'] ?? 0), (string)($c['sender_phone'] ?? ''));
        $upd->execute([$r['status'], $r['reason'] !== '' ? $r['reason'] : null, $r['run_id'] ?: null, time(), (int)$item['id']]);
        if ($r['status'] === 'iniciado') {
            [$min, $pos] = cap_auto_next_interval($c);
            $msg = 'Captação #' . (int)$item['position'] . ' (' . (string)$item['specialty'] . ') iniciada; próxima em ' . $min . ' min.';
            db()->prepare('UPDATE cap_auto_campaigns SET next_run_at = ?, interval_pos = ?, last_message = ? WHERE id = ?')
                ->execute([time() + $min * 60, $pos, $msg, $id]);
            return $msg;
        }
    }
    db()->prepare('UPDATE cap_auto_campaigns SET next_run_at = ? WHERE id = ?')->execute([time() + 60, $id]);
    return 'pulados';
}

/** Cron (a cada minuto): dispara as captações que chegaram na hora. */
function cap_auto_tick(): int
{
    cap_auto_ensure_schema();
    $st = db()->query("SELECT GET_LOCK('ml_cap_auto', 0)");
    if ((int)$st->fetchColumn() !== 1) {
        return 0;
    }
    $n = 0;
    try {
        $due = db()->prepare("SELECT * FROM cap_auto_campaigns WHERE status = 'rodando' AND next_run_at <= ? ORDER BY id ASC LIMIT 5");
        $due->execute([time()]);
        foreach ($due->fetchAll(PDO::FETCH_ASSOC) as $c) {
            cap_auto_run_next($c);
            $n++;
        }
    } catch (Throwable $e) {
        error_log('[CAP_AUTO] tick: ' . $e->getMessage());
    } finally {
        db()->query("SELECT RELEASE_LOCK('ml_cap_auto')");
    }
    return $n;
}

/** Liga cada item iniciado ao registro do disparo (demand_dispatch_logs) do card. */
function cap_auto_link_logs(int $campaignId): void
{
    $items = db()->prepare("SELECT id, demand_id, started_at FROM cap_auto_items WHERE campaign_id = ? AND status = 'iniciado' AND dispatch_log_id IS NULL ORDER BY position ASC");
    $items->execute([$campaignId]);
    $next = db()->prepare("SELECT MIN(started_at) FROM cap_auto_items WHERE demand_id = ? AND started_at > ? AND status = 'iniciado'");
    $find = db()->prepare("SELECT dl.id FROM demand_dispatch_logs dl
        WHERE dl.demand_id = ? AND dl.created_at >= FROM_UNIXTIME(?) AND dl.created_at < FROM_UNIXTIME(?)
          AND NOT EXISTS (SELECT 1 FROM cap_auto_items x WHERE x.dispatch_log_id = dl.id)
        ORDER BY dl.id ASC LIMIT 1");
    $set = db()->prepare('UPDATE cap_auto_items SET dispatch_log_id = ? WHERE id = ?');
    foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $it) {
        $next->execute([(int)$it['demand_id'], (int)$it['started_at']]);
        $until = (int)($next->fetchColumn() ?: 0);
        $find->execute([(int)$it['demand_id'], (int)$it['started_at'] - 5, $until > 0 ? $until - 1 : time() + 86400]);
        if ($logId = (int)($find->fetchColumn() ?: 0)) {
            $set->execute([$logId, (int)$it['id']]);
        }
    }
}

/**
 * Acompanhamento: cada item com captação, grupo, mensagem e reações.
 * @return array{items:array, totals:array}
 */
function cap_auto_report(int $campaignId): array
{
    cap_auto_ensure_schema();
    cap_auto_link_logs($campaignId);
    $logCols = [];
    try {
        $logCols = array_map('strval', db()->query('SHOW COLUMNS FROM demand_dispatch_logs')->fetchAll(PDO::FETCH_COLUMN) ?: []);
    } catch (Throwable $e) {}
    $has = static fn(string $c) => in_array($c, $logCols, true);
    $sel = 'dl.id, dl.group_id, dl.dispatch_status, dl.error_message, dl.created_at'
        . ($has('capture_token') ? ', dl.capture_token' : ", '' AS capture_token")
        . ($has('external_message_id') ? ', dl.external_message_id' : ", '' AS external_message_id")
        . ($has('instance_name') ? ', dl.instance_name' : ", '' AS instance_name")
        . ($has('ext_ack') ? ', dl.ext_ack' : ', NULL AS ext_ack');
    $st = db()->prepare("SELECT i.*, r.status AS run_status, r.phase_message, r.result_message, r.total_targets, r.added_count, r.sent_count,
            $sel, UNIX_TIMESTAMP(dl.created_at) AS log_ts,
            g.name AS group_name, g.evolution_group_jid AS group_jid, UNIX_TIMESTAMP(g.created_at) AS group_ts
        FROM cap_auto_items i
        LEFT JOIN demand_dispatch_runs r ON r.id = i.run_id
        LEFT JOIN demand_dispatch_logs dl ON dl.id = i.dispatch_log_id
        LEFT JOIN whatsapp_groups g ON g.id = dl.group_id
        WHERE i.campaign_id = ? ORDER BY i.position ASC");
    $st->execute([$campaignId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    // Reações de profissionais (as do próprio número da empresa ficam como 'me')
    $react = db()->prepare("SELECT reactor_jid, emoji, reaction_timestamp FROM chat_reactions WHERE message_id = ? AND reactor_jid <> 'me' ORDER BY reaction_timestamp ASC");
    $inter = db()->prepare('SELECT phone, push_name, emoji, UNIX_TIMESTAMP(reacted_at) AS ts FROM demand_interested_professionals WHERE dispatch_log_id = ? ORDER BY reacted_at ASC');
    $conf = null;
    try {
        $conf = db()->prepare("SELECT 1 FROM baileys_event_log WHERE category = 'captacao' AND event = 'disparo_confirmado' AND status = ? LIMIT 1");
    } catch (Throwable $e) {}
    $t = ['total' => count($rows), 'pendente' => 0, 'iniciado' => 0, 'pulado' => 0, 'erro' => 0, 'ok' => 0, 'falhou' => 0, 'grupo_novo' => 0,
        'grupo_existente' => 0, 'sem_grupo' => 0, 'enviadas' => 0, 'confirmadas' => 0, 'com_reacao' => 0, 'reacoes' => 0, 'interesses' => 0, 'divergencias' => 0];
    foreach ($rows as &$r) {
        $t[(string)$r['status']] = ($t[(string)$r['status']] ?? 0) + 1;
        $r['reactions'] = [];
        $r['interests'] = [];
        $r['confirmed'] = false;
        $runSt = (string)($r['run_status'] ?? '');
        if (in_array($runSt, ['completed', 'completed_with_errors'], true)) {
            $t['ok']++;
        } elseif ($runSt === 'failed') {
            $t['falhou']++;
        }
        if (!empty($r['group_id'])) {
            $r['group_new'] = (int)$r['group_ts'] >= (int)$r['started_at'] - 10;
            $t[$r['group_new'] ? 'grupo_novo' : 'grupo_existente']++;
        } elseif ($runSt === 'failed') {
            $t['sem_grupo']++;
        }
        if ((string)($r['dispatch_status'] ?? '') === 'sent') {
            $t['enviadas']++;
        }
        if ($conf && (string)($r['capture_token'] ?? '') !== '') {
            try {
                $conf->execute([(string)$r['capture_token']]);
                $r['confirmed'] = (bool)$conf->fetchColumn();
            } catch (Throwable $e) {}
        }
        // Enviada pela extensão: confirmada quando o WhatsApp avisa entregue (2) ou lida (3).
        if (!$r['confirmed'] && $r['ext_ack'] !== null && (int)$r['ext_ack'] >= 2) {
            $r['confirmed'] = true;
        }
        if ($r['confirmed']) {
            $t['confirmadas']++;
        }
        if ((string)($r['external_message_id'] ?? '') !== '') {
            $react->execute([(string)$r['external_message_id']]);
            $r['reactions'] = $react->fetchAll(PDO::FETCH_ASSOC);
        }
        if (!empty($r['dispatch_log_id'])) {
            $inter->execute([(int)$r['dispatch_log_id']]);
            $r['interests'] = $inter->fetchAll(PDO::FETCH_ASSOC);
        }
        $nr = count($r['reactions']);
        $ni = count($r['interests']);
        $t['reacoes'] += $nr;
        $t['interesses'] += $ni;
        if ($nr > 0 || $ni > 0) {
            $t['com_reacao']++;
        }
        // Reação que chegou e não virou interesse na Lista de Espera
        $r['divergent'] = $nr > $ni;
        if ($r['divergent']) {
            $t['divergencias']++;
        }
    }
    unset($r);
    return ['items' => $rows, 'totals' => $t];
}

// ---------------------------------------------------------------------------
// Preparar um teste novo: zerar o histórico e criar cards de teste
// ---------------------------------------------------------------------------

/** Apaga todas as automações e a fila delas. Cards, grupos, reações e interesses ficam. */
function cap_auto_reset_history(): int
{
    cap_auto_ensure_schema();
    $n = (int)db()->query('SELECT COUNT(*) FROM cap_auto_campaigns')->fetchColumn();
    // Antes de apagar: cancela o que as automações deixaram aberto (senão fica preso sem dono).
    foreach (db()->query('SELECT id FROM cap_auto_campaigns')->fetchAll(PDO::FETCH_COLUMN) as $cid) {
        try {
            cap_auto_cancel_open((int)$cid, 'histórico das automações zerado.');
        } catch (Throwable $e) {
            error_log('[CAP_AUTO] cancelar ao zerar: ' . $e->getMessage());
        }
    }
    db()->exec('DELETE FROM cap_auto_items');
    db()->exec('DELETE FROM cap_auto_campaigns');
    return $n;
}

/** Prefixo dos cards criados pela tela ("[TESTE EXT 001] ..."). */
const CAP_AUTO_SEED_PREFIX = '[TESTE EXT';

/** Cards de teste ("[TESTE ..." no título) ainda aguardando captação: [cards, especialidades pendentes]. */
function cap_auto_seed_pending_count(): array
{
    $cards = (int)db()->query("SELECT COUNT(*) FROM demands WHERE title LIKE '[TESTE%' AND status = 'aguardando_captacao'")->fetchColumn();
    $subs = 0;
    try {
        $subs = (int)db()->query("SELECT COUNT(*) FROM demand_sub_requests s INNER JOIN demands d ON d.id = s.demand_id
            WHERE d.title LIKE '[TESTE%' AND d.status = 'aguardando_captacao' AND s.status = 'pendente'")->fetchColumn();
    } catch (Throwable $e) {
    }
    return [$cards, $subs];
}

/**
 * Cancela os cards de teste ("[TESTE ..." no título) que ainda estão "Aguardando Captação":
 * o card vira "cancelado" e as especialidades pendentes dele também. Multidisciplinar com
 * alguma especialidade já em captação/concluída fica, e só as pendentes são canceladas.
 * Card em captação (grupo já criado) não muda. As captações desses cards que ainda estão na
 * fila de uma automação viram "pulado". Nada é apagado.
 * @return array{cards:int, subs:int, items:int}
 */
function cap_auto_seed_cancel_pending(?int $userId): array
{
    $hasSubs = (bool)db()->query("SHOW TABLES LIKE 'demand_sub_requests'")->fetch();
    $ids = array_map('intval', db()->query("SELECT id FROM demands WHERE title LIKE '[TESTE%' AND status = 'aguardando_captacao' ORDER BY id")
        ->fetchAll(PDO::FETCH_COLUMN));
    $cards = 0;
    $subs = 0;
    $items = 0;
    if (!$ids) {
        return ['cards' => 0, 'subs' => 0, 'items' => 0];
    }
    $busySt = $hasSubs ? db()->prepare("SELECT COUNT(*) FROM demand_sub_requests WHERE demand_id = ? AND status IN ('em_captacao','concluido')") : null;
    $subSt = $hasSubs ? db()->prepare("UPDATE demand_sub_requests SET status = 'cancelado' WHERE demand_id = ? AND status = 'pendente'") : null;
    $dSt = db()->prepare("UPDATE demands SET status = 'cancelado' WHERE id = ? AND status = 'aguardando_captacao'");
    $log = db()->prepare("INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (?, 'aguardando_captacao', 'cancelado', ?, 'card de teste cancelado pela Captação automática (limpar pendentes)')");
    cap_auto_ensure_schema();
    $itSt = db()->prepare("UPDATE cap_auto_items SET status = 'pulado', reason = 'Card de teste cancelado (limpar pendentes).' WHERE demand_id = ? AND status = 'pendente'");
    db()->beginTransaction();
    try {
        foreach ($ids as $id) {
            if ($hasSubs) {
                $subSt->execute([$id]);
                $subs += $subSt->rowCount();
                $busySt->execute([$id]);
                if ((int)$busySt->fetchColumn() > 0) {
                    // Já tem especialidade em captação: o card fica, só as pendentes saem.
                    continue;
                }
            }
            $dSt->execute([$id]);
            if ($dSt->rowCount() > 0) {
                $cards++;
                try { $log->execute([$id, $userId]); } catch (Throwable $e) {}
            }
            $itSt->execute([$id]);
            $items += $itSt->rowCount();
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
    return ['cards' => $cards, 'subs' => $subs, 'items' => $items];
}

/** Próximo número livre de "[TESTE EXT n]". */
function cap_auto_seed_next_number(): int
{
    $max = 0;
    $st = db()->prepare('SELECT title FROM demands WHERE title LIKE ?');
    $st->execute([CAP_AUTO_SEED_PREFIX . ' %']);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $t) {
        if (preg_match('/^\[TESTE EXT (\d+)\]/', (string)$t, $m)) {
            $max = max($max, (int)$m[1]);
        }
    }
    return $max + 1;
}

/**
 * Grupos da extensão que já existem no WhatsApp (ativos, com gid) e cujo número dono falou
 * com o sistema nos últimos 2 dias. Card nesses locais cai no grupo existente (não cria grupo).
 * $forPhone: só os grupos que a captação deste número usaria (criou, é admin ou o dono está online).
 * @return array<int, array{specialty:string, city:string, state:string, zone:?string, name:string, owner:string}>
 */
function cap_auto_seed_group_targets(string $forPhone = ''): array
{
    if (!function_exists('wa_ext_tables_exist') || !wa_ext_tables_exist()) {
        return [];
    }
    try {
        $rows = db()->query("SELECT g.id, g.evolution_group_jid, g.name, g.specialty, g.city, g.state, g.zone, g.owner_phone
            FROM whatsapp_groups g
            " . ($forPhone !== '' ? '' : 'INNER JOIN wa_extension_devices d ON d.phone = g.owner_phone AND d.last_claim_at >= DATE_SUB(NOW(), INTERVAL 2 DAY)') . "
            WHERE g.via = 'extensao' AND g.status = 'active' AND g.evolution_group_jid IS NOT NULL AND g.evolution_group_jid <> ''
              AND COALESCE(g.specialty, '') <> '' AND COALESCE(g.city, '') <> '' AND COALESCE(g.state, '') <> ''
            ORDER BY g.id ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    $seen = [];
    foreach ($rows as $r) {
        if ($forPhone !== '' && !wa_ext_can_send_in($r, $forPhone) && !wa_ext_available((string)($r['owner_phone'] ?? ''))) {
            continue;
        }
        $zone = trim((string)($r['zone'] ?? '')) !== '' ? (string)$r['zone'] : null;
        $k = mb_strtolower($r['specialty'] . '|' . $r['city'] . '|' . $r['state'] . '|' . (string)$zone);
        if (isset($seen[$k])) {
            continue;
        }
        $seen[$k] = true;
        $out[] = ['specialty' => (string)$r['specialty'], 'city' => (string)$r['city'], 'state' => strtoupper((string)$r['state']),
            'zone' => $zone, 'name' => (string)$r['name'], 'owner' => (string)$r['owner_phone']];
    }
    return $out;
}

/**
 * Especialidade + local que ainda NÃO têm grupo da extensão, mas têm profissional que entraria
 * no grupo (no modo de teste, só profissional de teste). Card nesses locais faz a extensão criar
 * um grupo novo (só o primeiro: os seguintes do mesmo local já caem no grupo criado).
 * Locais: Rio de Janeiro + as cidades dos profissionais de teste, em cada zona da cidade.
 * @return array<int, array{specialty:string, city:string, state:string, zone:?string, phones:int}>
 */
function cap_auto_seed_new_group_targets(string $ownerPhone = ''): array
{
    if (!function_exists('wa_ext_find_group') || !function_exists('dispatch_collect_professionals')) {
        return [];
    }
    $testMode = (string)admin_setting_get('feature.captacao_test_mode', '0') === '1';
    $specs = ['Fisioterapia', 'Fonoaudiologia', 'Enfermagem', 'Técnico de Enfermagem', 'Nutrição', 'Psicologia'];
    $places = [['Rio de Janeiro', 'RJ']];
    try {
        $rows = db()->query("SELECT DISTINCT u.specialty, u.city, u.state FROM users u
            INNER JOIN user_roles ur ON ur.user_id = u.id INNER JOIN roles r ON r.id = ur.role_id
            WHERE u.status = 'active' AND r.slug = 'profissional' AND u.phone IS NOT NULL AND u.phone <> ''"
            . ($testMode ? ' AND u.is_test_professional = 1' : ''))->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $rows = [];
    }
    if ($testMode) {
        // Especialidades e cidades dos profissionais de teste também valem.
        $keys = array_map('specialty_key', $specs);
        foreach ($rows as $r) {
            $s = trim((string)($r['specialty'] ?? ''));
            if ($s !== '' && !in_array(specialty_key($s), $keys, true)) {
                $specs[] = $s;
                $keys[] = specialty_key($s);
            }
            $c = trim((string)($r['city'] ?? ''));
            $uf = strtoupper(trim((string)($r['state'] ?? '')));
            if ($c !== '' && $uf !== '') {
                $places[] = [$c, $uf];
            }
        }
    }
    $seenPlace = [];
    $out = [];
    foreach ($places as [$city, $uf]) {
        $pk = location_city_key($city, $uf);
        if (isset($seenPlace[$pk])) {
            continue;
        }
        $seenPlace[$pk] = true;
        $zones = location_zone_options($city, $uf) ?: [null];
        foreach ($zones as $zone) {
            foreach ($specs as $spec) {
                if (wa_ext_find_group($spec, $city, $uf, $zone, $ownerPhone) !== null) {
                    continue;
                }
                $n = count(dispatch_collect_professionals($spec, $city, $uf, $zone, $testMode)['phones']);
                if ($n === 0) {
                    continue;
                }
                $out[] = ['specialty' => $spec, 'city' => $city, 'state' => $uf, 'zone' => $zone, 'phones' => $n];
            }
        }
    }
    // Enfermagem e Técnico de Enfermagem caem no mesmo grupo: fica só o primeiro de cada local.
    $seen = [];
    return array_values(array_filter($out, static function ($t) use (&$seen) {
        $k = specialty_key($t['specialty']) . '|' . location_city_key($t['city'], $t['state']) . '|' . (string)$t['zone'];
        if (isset($seen[$k])) {
            return false;
        }
        $seen[$k] = true;
        return true;
    }));
}

/**
 * Cria cards de teste "Aguardando Captação" no Rio de Janeiro (4 zonas), como os lotes
 * [TESTE 41-120]: $single com uma especialidade e $multi multidisciplinares (2 a 4
 * especialidades). Sem Enfermagem/Técnico de Enfermagem na Zona Sul. Só insere.
 * $mode 'existing': só especialidade + local de grupos que já existem (cap_auto_seed_group_targets),
 * para testar envio em grupo existente sem criar grupo novo.
 * $mode 'alternate': um card em grupo que já existe, o próximo num local sem grupo
 * (cap_auto_seed_new_group_targets: a extensão cria o grupo), e assim por diante. Quando acabam
 * os locais sem grupo, os cards seguintes vão para os grupos que já existem.
 *
 * @return array{created:int, first:string, last:string, subs:int, groups:int, new_groups:int, error:string}
 */
function cap_auto_seed_cards(int $single, int $multi, string $mode = 'random', string $ownerPhone = ''): array
{
    $single = max(0, min(CAP_AUTO_MAX_ITEMS, $single));
    $multi = max(0, min(CAP_AUTO_MAX_ITEMS, $multi));
    $alternate = $mode === 'alternate';
    $onlyExisting = $mode === 'existing' || $alternate;
    $targets = $onlyExisting ? cap_auto_seed_group_targets($ownerPhone) : [];
    $newTargets = $alternate ? cap_auto_seed_new_group_targets($ownerPhone) : [];
    if ($onlyExisting && !$targets) {
        return ['created' => 0, 'first' => '', 'last' => '', 'subs' => 0, 'groups' => 0, 'new_groups' => 0,
            'error' => 'Nenhum grupo já criado que ' . ($ownerPhone !== '' ? 'o número ' . $ownerPhone : 'um número conectado') . ' possa usar (nos últimos 2 dias). Faça antes uma captação que crie os grupos, ou escolha "Espalhar pelo Rio".'];
    }
    if ($alternate && !$newTargets) {
        return ['created' => 0, 'first' => '', 'last' => '', 'subs' => 0, 'groups' => count($targets), 'new_groups' => 0,
            'error' => 'Não há especialidade + local sem grupo com profissional (de teste, com o modo de teste ligado) para entrar no grupo novo. Cadastre profissional de teste em outra zona ou cidade, ou escolha "Só nos grupos que já existem".'];
    }
    // Multidisciplinar só com especialidades que têm grupo no MESMO local.
    $byPlace = [];
    foreach ($targets as $t) {
        $byPlace[$t['city'] . '|' . $t['state'] . '|' . (string)$t['zone']][] = $t;
    }
    $multiPlaces = array_values(array_filter($byPlace, static fn($l) => count($l) >= 2));
    if ($onlyExisting && !$multiPlaces) {
        // Nenhum local com 2+ grupos: os "multidisciplinares" viram cards de 1 especialidade.
        $single += $multi;
        $multi = 0;
    }
    $places = [
        'Centro' => [['Centro', 'Rua do Riachuelo', '20230010'], ['Lapa', 'Rua do Lavradio', '20230070'], ['Catumbi', 'Rua Frei Caneca', '20211010'], ['Glória', 'Rua Santo Amaro', '22211230']],
        'Zona Sul' => [['Copacabana', 'Rua Barata Ribeiro', '22040002'], ['Botafogo', 'Rua Voluntários da Pátria', '22270010'], ['Flamengo', 'Rua Marquês de Abrantes', '22230061'], ['Ipanema', 'Rua Visconde de Pirajá', '22410003']],
        'Zona Norte' => [['Tijuca', 'Rua Conde de Bonfim', '20520051'], ['Méier', 'Rua Dias da Cruz', '20720011'], ['Vila Isabel', 'Boulevard 28 de Setembro', '20551030'], ['Madureira', 'Estrada do Portela', '21351050']],
        'Zona Oeste' => [['Barra da Tijuca', 'Avenida das Américas', '22640100'], ['Campo Grande', 'Rua Campo Grande', '23050000'], ['Pechincha', 'Avenida Geremário Dantas', '22740010'], ['Recreio dos Bandeirantes', 'Avenida das Américas', '22790701']],
    ];
    $specs = [
        'Fisioterapia' => ['3x_semana', 1800.00, 'Fisioterapia 3x por semana', 'Fisioterapia motora: fortalecimento, equilíbrio e treino de marcha.'],
        'Fonoaudiologia' => ['1x_semana', 560.00, 'Fonoaudiologia 1x por semana', 'Estimulação da linguagem e da comunicação.'],
        'Enfermagem' => ['1x_semana', 360.00, 'Enfermagem 1x por semana', 'Curativo, avaliação clínica e orientação à família.'],
        'Técnico de Enfermagem' => ['7x_semana', 5040.00, 'Técnico de Enfermagem diário (plantão 12h)', 'Plantão 12h: mudança de decúbito, dieta e cuidados gerais.'],
        'Nutrição' => ['quinzenal', 200.00, 'Nutrição quinzenal', 'Ajuste da dieta e acompanhamento do peso.'],
        'Psicologia' => ['1x_semana', 520.00, 'Psicologia 1x por semana', 'Estimulação cognitiva e orientação familiar.'],
    ];
    $cases = [
        ['58', 'pós-AVC isquêmico há 45 dias, hemiparesia à direita, marcha com andador', 'AVC isquêmico com hemiparesia à direita'],
        ['72', 'Parkinson em fase moderada, quedas frequentes, disfagia leve', 'Doença de Parkinson'],
        ['81', 'pós-fratura de fêmur operada há 30 dias, restrito ao leito', 'Fratura de fêmur'],
        ['66', 'Alzheimer moderado, desorientação e agitação no fim da tarde', 'Doença de Alzheimer'],
        ['44', 'pós-COVID com fraqueza muscular e cansaço aos esforços', 'Síndrome pós-COVID'],
        ['77', 'diabetes com lesão no pé esquerdo, curativo diário', 'Diabetes com pé diabético'],
    ];
    $first = ['Abel', 'Beatriz', 'Caio', 'Débora', 'Elias', 'Fernanda', 'Gustavo', 'Helena', 'Igor', 'Joana', 'Kleber', 'Larissa', 'Marcos', 'Natália', 'Otávio', 'Paula', 'Rafael', 'Sílvia', 'Tiago', 'Úrsula', 'Vitor', 'Wanda', 'Yuri', 'Zélia'];
    $last = ['Albuquerque', 'Barreto', 'Cardoso', 'Damasceno', 'Esteves', 'Figueiredo', 'Guimarães', 'Henriques', 'Irineu', 'Junqueira', 'Lacerda', 'Macedo', 'Nogueira', 'Oliveira', 'Peixoto', 'Quintana'];
    $insurers = ['Unimed', 'Bradesco Saúde', 'SulAmérica', 'Amil', 'Porto Seguro Saúde'];
    $urg = ['normal', 'normal', 'urgente', 'baixa'];
    // Endereço de exemplo fora do Rio (o bairro casa com a zona do card).
    $otherPlaces = [
        'São Paulo' => [
            'Centro' => ['Bela Vista', 'Rua Treze de Maio', '01327000'], 'Zona Norte' => ['Santana', 'Rua Voluntários da Pátria', '02011000'],
            'Zona Sul' => ['Vila Mariana', 'Rua Domingos de Morais', '04010100'], 'Zona Leste' => ['Tatuapé', 'Rua Tuiuti', '03081000'],
            'Zona Oeste' => ['Pinheiros', 'Rua dos Pinheiros', '05422000'],
        ],
        'Niterói' => ['' => ['Icaraí', 'Rua Gavião Peixoto', '24230100']],
        'Campinas' => ['' => ['Cambuí', 'Rua Coronel Quirino', '13025000']],
        'Santos' => ['' => ['Gonzaga', 'Avenida Ana Costa', '11060000']],
    ];
    $addrFor = static function (string $city, ?string $zone, int $k) use (&$places, $otherPlaces): array {
        if ($city === 'Rio de Janeiro' && $zone !== null && isset($places[$zone])) {
            return $places[$zone][$k % 4];
        }
        return $otherPlaces[$city][(string)$zone] ?? ['Centro', 'Rua de Teste', '00000000'];
    };

    $dCols = array_map('strval', db()->query('SHOW COLUMNS FROM demands')->fetchAll(PDO::FETCH_COLUMN));
    $hasSubs = (bool)db()->query("SHOW TABLES LIKE 'demand_sub_requests'")->fetch();
    $sCols = $hasSubs ? array_map('strval', db()->query('SHOW COLUMNS FROM demand_sub_requests')->fetchAll(PDO::FETCH_COLUMN)) : [];
    $insertRow = static function (string $table, array $row, array $cols): int {
        $row = array_intersect_key($row, array_flip($cols));
        $keys = array_keys($row);
        db()->prepare('INSERT INTO ' . $table . ' (' . implode(', ', $keys) . ') VALUES (' . implode(', ', array_fill(0, count($keys), '?')) . ')')
            ->execute(array_values($row));
        return (int)db()->lastInsertId();
    };
    $log = db()->prepare("INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (?, NULL, 'aguardando_captacao', NULL, 'card de teste criado pela Captação automática')");

    $n = cap_auto_seed_next_number();
    $zones = array_keys($places);
    $specNames = array_keys($specs);
    $created = 0;
    $subsTotal = 0;
    $firstTitle = '';
    $lastTitle = '';
    $total = $single + $multi;
    $newUsed = 0;
    $existingSlot = 0;
    $multiLeft = $multi;
    for ($i = 0; $i < $total; $i++, $n++) {
        $isMulti = $i >= $single;
        $useNew = $alternate && $i % 2 === 1 && $newUsed < count($newTargets);
        $city = 'Rio de Janeiro';
        $uf = 'RJ';
        if ($useNew) {
            // Local sem grupo: a captação faz a extensão criar o grupo.
            $t = $newTargets[$newUsed++];
            $isMulti = false;
            $zone = $t['zone'];
            $city = $t['city'];
            $uf = $t['state'];
            $chosen = [$t['specialty']];
            [$bairro, $rua, $cep] = $addrFor($city, $zone, $i);
        } elseif ($onlyExisting) {
            if ($alternate) {
                // Nos grupos que já existem, 1 especialidade e multidisciplinar se intercalam.
                $slot = $existingSlot++;
                $isMulti = $multiLeft > 0 && ($slot % 2 === 1 || $total - $i <= $multiLeft);
                $multiLeft -= $isMulti ? 1 : 0;
            } else {
                $slot = $isMulti ? $i - $single : $i;
            }
            // Especialidade(s) e local de grupo que já existe: a captação cai nele.
            $place = $isMulti ? $multiPlaces[$slot % count($multiPlaces)] : [$targets[$slot % count($targets)]];
            $zone = $place[0]['zone'];
            $city = $place[0]['city'];
            $uf = $place[0]['state'];
            $count = $isMulti ? min(count($place), 2 + ($i % 3)) : 1;
            $chosen = [];
            for ($k = 0; $k < $count; $k++) {
                $chosen[] = $place[($i + $k) % count($place)]['specialty'];
            }
            [$bairro, $rua, $cep] = $addrFor($city, $zone, intdiv($i, 4));
        } else {
            $zone = $zones[$i % 4];
            [$bairro, $rua, $cep] = $places[$zone][intdiv($i, 4) % 4];
            $allowed = $zone === 'Zona Sul' ? array_values(array_diff($specNames, ['Enfermagem', 'Técnico de Enfermagem'])) : $specNames;
            $count = $isMulti ? 2 + ($i % 3) : 1;
            $chosen = [];
            for ($k = 0; $k < min($count, count($allowed)); $k++) {
                $chosen[] = $allowed[($i * 2 + $k) % count($allowed)];
            }
        }
        // Especialidade de grupo existente que não está na lista de exemplos: texto genérico.
        foreach ($chosen as $s) {
            $specs[$s] = $specs[$s] ?? ['1x_semana', 400.00, $s . ' 1x por semana', 'Atendimento domiciliar de ' . $s . '.'];
        }
        $name = $first[$i % count($first)] . ' ' . $last[($i * 3) % count($last)] . ' ' . $last[($i * 5 + 7) % count($last)];
        [$age, $quadro, $hd] = $cases[$i % count($cases)];
        $num = (string)(100 + ($i * 37) % 1900);
        $compl = ['Apto 201', 'Casa 2', null, 'Fundos', 'Apto 1003, Bloco B'][$i % 5];
        $address = $rua . ', ' . $num . ($compl ? ' - ' . $compl : '') . ' - ' . $bairro . ' - ' . $city . '/' . $uf . ' - CEP ' . substr($cep, 0, 5) . '-' . substr($cep, 5);
        $insurer = $insurers[$i % count($insurers)];
        $pad = implode(' + ', array_map(static fn($s) => $specs[$s][2], $chosen));
        $label = sprintf('%03d', $n);
        $title = '[TESTE EXT ' . $label . '] ' . ($isMulti ? 'Multidisciplinar' : $chosen[0]) . ($alternate ? ($useNew ? ' (grupo novo)' : ' (grupo existente)') : '') . ' - ' . $name;
        $main = $specs[$chosen[0]];
        $value = $isMulti ? array_sum(array_map(static fn($s) => $specs[$s][1], $chosen)) : $main[1];
        $dId = $insertRow('demands', [
            'title' => $title, 'patient_name' => $name, 'specialty' => $chosen[0], 'frequency' => $main[0],
            'urgency' => $urg[$i % 4], 'procedure_value' => $value, 'status' => 'aguardando_captacao',
            'location_city' => $city, 'location_state' => $uf, 'location_street' => $rua, 'location_number' => $num,
            'location_complement' => $compl, 'location_neighborhood' => $bairro, 'location_zip' => $cep, 'location_zone' => $zone,
            'location_raw' => $address, 'origin_email' => 'lucas.vacari+operadora@lrvweb.com.br',
            'ai_summary' => 'Paciente de ' . $age . ' anos, ' . $quadro . ".\n\nServiços: " . str_replace(' + ', ', ', $pad) . ".\n\nConvênio " . $insurer . '.',
            'captation_note' => 'Card de teste da extensão do WhatsApp.',
            'description' => "COMUNICADO DE PROSPECÇÃO [CARD DE TESTE EXT $label]\n\nPAD: $pad.\n\nNOME DO PACIENTE: $name\n\nIDADE: $age anos\n\nCONVÊNIO: $insurer\n\nENDEREÇO: $address\n\nHD: $hd.",
            'has_multiple_requests' => $isMulti ? 1 : 0,
        ], $dCols);
        try { $log->execute([$dId]); } catch (Throwable $e) {}
        if ($isMulti && $hasSubs) {
            foreach ($chosen as $j => $s) {
                $insertRow('demand_sub_requests', [
                    'demand_id' => $dId, 'specialty' => $s, 'description' => $specs[$s][3],
                    'location_city' => $city, 'location_state' => $uf, 'location_street' => $rua, 'location_neighborhood' => $bairro,
                    'location_number' => $num, 'location_complement' => $compl, 'procedure_value' => $specs[$s][1],
                    'urgency' => $urg[($i + $j) % 4], 'frequency' => $specs[$s][0], 'status' => 'pendente',
                ], $sCols);
                $subsTotal++;
            }
        }
        $created++;
        $firstTitle = $firstTitle ?: $title;
        $lastTitle = $title;
    }
    return ['created' => $created, 'first' => $firstTitle, 'last' => $lastTitle, 'subs' => $subsTotal, 'groups' => count($targets), 'new_groups' => $newUsed, 'error' => ''];
}
