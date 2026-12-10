<?php

declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

// Pode ser acionado por HTTP "dispare e esqueça" (ex.: a captação chama o worker
// na hora, para um job específico) — o cliente desconecta e o job precisa seguir.
@ignore_user_abort(true);
@set_time_limit(0);

$limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 20;
if ($limit <= 0 || $limit > 200) {
    $limit = 20;
}
// ?job_id=N processa somente esse job (acionamento imediato da captação).
$onlyJobId = isset($_GET['job_id']) ? (int)$_GET['job_id'] : 0;

$now = (new DateTime('now'))->format('Y-m-d H:i:s');

$db = db();

// Serviço WhatsApp: mantém ligado e configurado (no máximo 1 vez a cada 50 s).
// Este cron já roda a cada minuto, então cobre os horários sem ninguém logado.
if ($onlyJobId <= 0 && function_exists('wa_service_keepalive')) {
    try { wa_service_keepalive(); } catch (Throwable $e) { /* nunca atrapalha a fila */ }
}
// Envio de teste programado (Configurações → WhatsApp): sai na hora marcada
if ($onlyJobId <= 0 && function_exists('wa_test_tick')) {
    try { wa_test_tick(40); } catch (Throwable $e) { error_log('[CRON] envio de teste: ' . $e->getMessage()); }
}
// Captação automática (teste de grupos em massa): "Realizar Captação" na hora marcada.
// Fica antes da leitura da fila: a captação enfileirada já roda nesta mesma passagem.
if ($onlyJobId <= 0 && function_exists('cap_auto_tick')) {
    try { cap_auto_tick(); } catch (Throwable $e) { error_log('[CRON] captação automática: ' . $e->getMessage()); }
}
// Extensão do WhatsApp: tarefa sem resultado volta para a fila (mesmo task_id), expira as
// que passaram do limite e reprocessa eventos que falharam.
if ($onlyJobId <= 0 && function_exists('wa_ext_tick')) {
    try { wa_ext_tick(); } catch (Throwable $e) { error_log('[CRON] extensão do WhatsApp: ' . $e->getMessage()); }
}
// Trazer mensagens dos últimos dias: continua o que a tela começou (se ela foi fechada)
if ($onlyJobId <= 0 && function_exists('wa_hist_tick')) {
    try { wa_hist_tick(25); } catch (Throwable $e) { error_log('[CRON] trazer mensagens: ' . $e->getMessage()); }
}

// Recuperação de jobs ÓRFÃOS: se o worker morreu no meio (timeout do PHP/cron),
// o job fica preso em 'running' e nunca mais é reprocessado. Após 10 minutos sem
// conclusão, devolve para 'error' (dentro do limite de tentativas) para que seja
// retentado. A janela é folgada de propósito: um disparo legítimo (com eventuais
// reconexões de instância) termina bem antes disso, evitando reprocesso enquanto
// ainda executa. O disparo também é idempotente, então reprocessar é seguro.
try {
    $db->prepare(
        "UPDATE integration_jobs
         SET status = 'error',
             last_error = 'Reprocessado: job ficou preso em running (worker interrompido).',
             next_run_at = NULL
         WHERE status = 'running'
           AND attempts < max_attempts
           AND last_run_at IS NOT NULL
           AND last_run_at < DATE_SUB(:now_orphan, INTERVAL 10 MINUTE)"
    )->execute(['now_orphan' => $now]);
} catch (Throwable $e) { /* best-effort */ }

if ($onlyJobId > 0) {
    $stmt = $db->prepare(
        "SELECT * FROM integration_jobs
         WHERE id = :jid AND status IN ('pending','error') AND attempts < max_attempts
         LIMIT 1"
    );
    $stmt->execute(['jid' => $onlyJobId]);
} else {
    // Avisos do Zoho ficam de fora aqui: no máximo 1 por rodada (abaixo), para
    // nunca sair em rajada e nunca ocupar a vez dos outros jobs (captação etc.).
    $stmt = $db->prepare(
        "SELECT *
         FROM integration_jobs
         WHERE status IN ('pending','error')
           AND (next_run_at IS NULL OR next_run_at <= :now)
           AND attempts < max_attempts
           AND action <> 'zoho_billing_notify'
         ORDER BY COALESCE(next_run_at, created_at) ASC, id ASC
         LIMIT $limit"
    );
    $stmt->execute(['now' => $now]);
}
$jobs = $stmt->fetchAll();
if ($onlyJobId <= 0) {
    // O aviso do Zoho mais antigo que já pode tentar (ordem de chegada)
    try {
        $stZoho = $db->prepare(
            "SELECT * FROM integration_jobs
             WHERE action = 'zoho_billing_notify' AND status IN ('pending','error')
               AND (next_run_at IS NULL OR next_run_at <= :now)
               AND attempts < max_attempts
             ORDER BY id ASC LIMIT 1"
        );
        $stZoho->execute(['now' => $now]);
        $zohoJob = $stZoho->fetch();
        if ($zohoJob) {
            $jobs[] = $zohoJob;
        }
    } catch (Throwable $e) { /* segue com os demais jobs */ }
}

// "Reserva" atômica de cada job: o cron normal e o acionamento imediato podem
// rodar ao mesmo tempo; só quem conseguir mudar o status para 'running' processa.
$claimJob = $db->prepare(
    "UPDATE integration_jobs SET status = 'running', last_run_at = :ra
     WHERE id = :id AND status IN ('pending','error')"
);

if (count($jobs) === 0) {
    // API oficial: convites automáticos para os grupos (se ligado; no máximo 1 vez a cada 30 min)
    if ($onlyJobId <= 0 && function_exists('wa_cloud_auto_invites_tick')) {
        try { wa_cloud_auto_invites_tick(); } catch (Throwable $e) { error_log('[CRON] convites automáticos: ' . $e->getMessage()); }
    }
    echo "OK: no jobs\n";
    exit;
}

$runAt = (new DateTime('now'))->format('Y-m-d H:i:s');

$updRun = $db->prepare(
    "UPDATE integration_jobs
     SET status = :status,
         attempts = :attempts,
         last_error = :last_error,
         next_run_at = :next_run_at,
         last_run_at = :last_run_at
     WHERE id = :id"
);

$markDead = $db->prepare(
    "UPDATE integration_jobs
     SET status = 'dead',
         attempts = :attempts,
         last_error = :last_error,
         last_run_at = :last_run_at,
         next_run_at = NULL
     WHERE id = :id"
);

$success = 0;
$failed = 0;
$dead = 0;

foreach ($jobs as $j) {
    $id = (int)$j['id'];
    $provider = (string)$j['provider'];
    // Jobs enfileirados antes da troca para o Baileys usavam o nome antigo
    if ($provider === 'evolution') {
        $provider = 'whatsapp';
    }
    $action = (string)$j['action'];

    $attempts = (int)$j['attempts'];
    $maxAttempts = (int)$j['max_attempts'];

    $claimJob->execute(['ra' => $runAt, 'id' => $id]);
    if ($claimJob->rowCount() === 0) {
        continue; // outro worker já pegou este job
    }

    $payloadRaw = $j['payload'];
    $payload = null;
    if (is_string($payloadRaw) && trim($payloadRaw) !== '') {
        $decoded = json_decode($payloadRaw, true);
        $payload = $decoded !== null ? $decoded : $payloadRaw;
    }

    try {
        // Marca como running
        $updRun->execute([
            'status' => 'running',
            'attempts' => $attempts,
            'last_error' => null,
            'next_run_at' => null,
            'last_run_at' => $runAt,
            'id' => $id,
        ]);

        if ($provider === 'whatsapp' && $action === 'patient_notify_appointment') {
            if (!is_array($payload)) {
                throw new RuntimeException('Payload inválido (esperado JSON).');
            }
            $appointmentId = (int)($payload['appointment_id'] ?? 0);
            $patientId = (int)($payload['patient_id'] ?? 0);
            if ($appointmentId <= 0 || $patientId <= 0) {
                throw new RuntimeException('appointment_id/patient_id ausentes.');
            }

            // Verificar se paciente pode receber notificações
            $guardResult = notification_guard_check_patient($patientId);
            if (!$guardResult['allowed']) {
                // Marcar como sucesso (não deve retentar) mas logar o bloqueio
                $updRun->execute([
                    'status' => 'success',
                    'attempts' => $attempts,
                    'last_error' => 'BLOQUEADO: ' . $guardResult['reason'],
                    'next_run_at' => null,
                    'last_run_at' => $runAt,
                    'id' => $id,
                ]);
                $success++;
                integration_log($provider, 'job ' . $action, 'success', null, $payload, ['blocked' => true, 'reason' => $guardResult['reason']], null, $attempts);
                continue;
            }

            $stmt = db()->prepare(
                'SELECT a.id, a.first_at, p.full_name AS patient_name, p.whatsapp, p.phone_primary, p.phone_secondary, u.name AS professional_name\n'
                . 'FROM appointments a\n'
                . 'INNER JOIN patients p ON p.id = a.patient_id\n'
                . 'INNER JOIN users u ON u.id = a.professional_user_id\n'
                . 'WHERE a.id = :id AND p.deleted_at IS NULL'
            );
            $stmt->execute(['id' => $appointmentId]);
            $row = $stmt->fetch();
            if (!$row) {
                throw new RuntimeException('Agendamento não encontrado.');
            }

            $phone = trim((string)($row['whatsapp'] ?? ''));
            if ($phone === '') {
                $phone = trim((string)($row['phone_primary'] ?? ''));
            }
            if ($phone === '') {
                $phone = trim((string)($row['phone_secondary'] ?? ''));
            }
            $digits = preg_replace('/\D+/', '', $phone);
            if ($digits === '') {
                throw new RuntimeException('Paciente sem telefone cadastrado.');
            }

            $tpl = (string)admin_setting_get(
                'appointments.patient_whatsapp_template',
                "Agendamento confirmado (# {appointment_id})\nPaciente: {patient_name}\nProfissional: {professional_name}\nData/hora: {first_at}\n\nConfirme/cancele: {feedback_url}"
            );

            $stmt = db()->prepare('SELECT token FROM appointment_patient_feedback WHERE appointment_id = :id LIMIT 1');
            $stmt->execute(['id' => $appointmentId]);
            $fb = $stmt->fetch();
            $fbToken = $fb ? (string)($fb['token'] ?? '') : '';
            $base = trim((string)admin_setting_get('app.public_base_url', ''));
            if ($base === '') {
                $base = trim((string)admin_setting_get('app.login_url', ''));
                if ($base !== '') {
                    $purl = parse_url($base);
                    if (is_array($purl) && isset($purl['scheme'], $purl['host'])) {
                        $port = isset($purl['port']) ? (':' . (string)$purl['port']) : '';
                        $base = (string)$purl['scheme'] . '://' . (string)$purl['host'] . $port;
                    }
                }
            }
            $feedbackUrl = ($base !== '' && $fbToken !== '') ? (rtrim($base, '/') . '/public/appointment_feedback.php?token=' . urlencode($fbToken)) : '';

            $msg = strtr($tpl, [
                '{appointment_id}' => (string)$appointmentId,
                '{patient_name}' => (string)($row['patient_name'] ?? ''),
                '{professional_name}' => (string)($row['professional_name'] ?? ''),
                '{first_at}' => (string)($row['first_at'] ?? ''),
                '{feedback_url}' => $feedbackUrl,
            ]);

            $api = new WhatsAppApi();
            $res = $api->sendText($digits, $msg);
            $ok = isset($res['status']) && (int)$res['status'] >= 200 && (int)$res['status'] < 300;
            if (!$ok) {
                throw new RuntimeException('API do WhatsApp HTTP ' . (string)($res['status'] ?? '')); 
            }

            $updRun->execute([
                'status' => 'success',
                'attempts' => $attempts,
                'last_error' => null,
                'next_run_at' => null,
                'last_run_at' => $runAt,
                'id' => $id,
            ]);
            $success++;
            integration_log($provider, 'job ' . $action, 'success', null, $payload, $res['json'] ?? $res, null, $attempts);
            continue;
        }

        if ($provider === 'whatsapp' && $action === 'professional_docs_approved_notify') {
            if (!is_array($payload)) {
                throw new RuntimeException('Payload inválido (esperado JSON).');
            }
            $docId = (int)($payload['documentation_id'] ?? 0);
            if ($docId <= 0) {
                throw new RuntimeException('documentation_id ausente.');
            }

            $stmt = db()->prepare(
                'SELECT d.id, d.patient_ref, d.sessions_count, u.id AS professional_user_id, u.name AS professional_name, u.phone, pa.phone AS application_phone\n'
                . 'FROM professional_documentations d\n'
                . 'INNER JOIN users u ON u.id = d.professional_user_id\n'
                . 'LEFT JOIN professional_applications pa ON pa.created_user_id = u.id\n'
                . 'WHERE d.id = :id\n'
                . 'ORDER BY pa.id DESC\n'
                . 'LIMIT 1'
            );
            $stmt->execute(['id' => $docId]);
            $row = $stmt->fetch();
            if (!$row) {
                throw new RuntimeException('Documentação não encontrada.');
            }

            // Verificar se profissional está ativo
            $profUserId = (int)($row['professional_user_id'] ?? 0);
            if ($profUserId > 0) {
                $guardResult = notification_guard_check_professional($profUserId);
                if (!$guardResult['allowed']) {
                    $updRun->execute([
                        'status' => 'success',
                        'attempts' => $attempts,
                        'last_error' => 'BLOQUEADO: ' . $guardResult['reason'],
                        'next_run_at' => null,
                        'last_run_at' => $runAt,
                        'id' => $id,
                    ]);
                    $success++;
                    integration_log($provider, 'job ' . $action, 'success', null, $payload, ['blocked' => true, 'reason' => $guardResult['reason']], null, $attempts);
                    continue;
                }
            }

            $phone = (string)($row['phone'] ?? '');
            if ($phone === '') {
                $phone = (string)($row['application_phone'] ?? '');
            }
            $digits = preg_replace('/\D+/', '', $phone);
            if ($digits === '') {
                throw new RuntimeException('Profissional sem telefone.');
            }

            $tpl = (string)admin_setting_get(
                'professional.docs_approved_whatsapp_template',
                "Formulário aprovado (Doc #{doc_id}).\nPaciente: {patient_ref}\nSessões: {sessions_count}"
            );
            $msg = strtr($tpl, [
                '{doc_id}' => (string)$docId,
                '{patient_ref}' => (string)($row['patient_ref'] ?? ''),
                '{sessions_count}' => (string)($row['sessions_count'] ?? ''),
                '{name}' => (string)($row['professional_name'] ?? ''),
            ]);

            $api = new WhatsAppApi();
            $res = $api->sendText($digits, $msg);
            $ok = isset($res['status']) && (int)$res['status'] >= 200 && (int)$res['status'] < 300;
            if (!$ok) {
                throw new RuntimeException('API do WhatsApp HTTP ' . (string)($res['status'] ?? ''));
            }

            $updRun->execute([
                'status' => 'success',
                'attempts' => $attempts,
                'last_error' => null,
                'next_run_at' => null,
                'last_run_at' => $runAt,
                'id' => $id,
            ]);
            $success++;
            integration_log($provider, 'job ' . $action, 'success', null, ['documentation_id' => $docId], $res['json'] ?? $res, null, $attempts);
            continue;
        }

        if ($provider === 'smtp' && $action === 'professional_docs_approved_email') {
            if (!is_array($payload)) {
                throw new RuntimeException('Payload inválido (esperado JSON).');
            }
            $docId = (int)($payload['documentation_id'] ?? 0);
            if ($docId <= 0) {
                throw new RuntimeException('documentation_id ausente.');
            }

            $stmt = db()->prepare(
                'SELECT d.id, d.patient_ref, d.sessions_count, u.name AS professional_name, u.email AS professional_email\n'
                . 'FROM professional_documentations d\n'
                . 'INNER JOIN users u ON u.id = d.professional_user_id\n'
                . 'WHERE d.id = :id\n'
                . 'LIMIT 1'
            );
            $stmt->execute(['id' => $docId]);
            $row = $stmt->fetch();
            if (!$row) {
                throw new RuntimeException('Documentação não encontrada.');
            }

            $to = trim((string)($row['professional_email'] ?? ''));
            if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Profissional sem e-mail válido.');
            }

            $fromEmail = (string)admin_setting_get('smtp.out.from_email', '');
            $fromName = (string)admin_setting_get('smtp.out.from_name', 'MultiLife Care');
            if ($fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('SMTP from_email não configurado/ inválido.');
            }

            $subjectTpl = (string)admin_setting_get(
                'professional.docs_approved_email_subject_template',
                'Formulário aprovado (Doc #{doc_id})'
            );
            $bodyTpl = (string)admin_setting_get(
                'professional.docs_approved_email_body_template',
                "Olá {name},\n\nSeu formulário foi aprovado.\n\nDoc #{doc_id}\nPaciente: {patient_ref}\nSessões: {sessions_count}\n\nAtenciosamente,\nMultiLife Care"
            );

            $repl = [
                '{name}' => (string)($row['professional_name'] ?? ''),
                '{doc_id}' => (string)$docId,
                '{patient_ref}' => (string)($row['patient_ref'] ?? ''),
                '{sessions_count}' => (string)($row['sessions_count'] ?? ''),
            ];

            $subject = strtr($subjectTpl, $repl);
            
            // Usar template HTML profissional
            require_once __DIR__ . '/../app/email_html_generators.php';
            $body = email_html_doc_approved(
                (string)($row['professional_name'] ?? ''),
                (string)$docId,
                (string)($row['patient_ref'] ?? ''),
                (string)($row['sessions_count'] ?? '')
            );

            $client = new SmtpClient();
            $client->send($fromEmail, $fromName, $to, $subject, $body);

            $updRun->execute([
                'status' => 'success',
                'attempts' => $attempts,
                'last_error' => null,
                'next_run_at' => null,
                'last_run_at' => $runAt,
                'id' => $id,
            ]);
            $success++;
            integration_log($provider, 'job ' . $action, 'success', null, ['to' => $to, 'documentation_id' => $docId], null, null, $attempts);
            continue;
        }

        if ($provider === 'smtp' && $action === 'professional_doc_reminder_email') {
            if (!is_array($payload)) {
                throw new RuntimeException('Payload inválido (esperado JSON).');
            }

            $docId = (int)($payload['doc_id'] ?? 0);
            $profUid = (int)($payload['professional_user_id'] ?? 0);
            $patientRef = (string)($payload['patient_ref'] ?? '');
            $dueAt = (string)($payload['due_at'] ?? '');
            $kind = (string)($payload['kind'] ?? 'overdue');
            $daysOverdue = (int)($payload['days_overdue'] ?? 0);

            if ($docId <= 0 || $profUid <= 0) {
                throw new RuntimeException('doc_id/professional_user_id ausentes.');
            }

            $stmt = db()->prepare('SELECT name, email FROM users WHERE id = :id AND status = \'active\' LIMIT 1');
            $stmt->execute(['id' => $profUid]);
            $u = $stmt->fetch();
            if (!$u) {
                throw new RuntimeException('Profissional não encontrado.');
            }

            $to = trim((string)($u['email'] ?? ''));
            if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Profissional sem e-mail válido.');
            }

            $fromEmail = (string)admin_setting_get('smtp.out.from_email', '');
            $fromName = (string)admin_setting_get('smtp.out.from_name', 'MultiLife Care');
            if ($fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('SMTP from_email não configurado/ inválido.');
            }

            $subjectKey = ($kind === 'before_due')
                ? 'professional.docs_reminder_email_subject_template'
                : 'professional.docs_overdue_email_subject_template';

            $subjectDefault = ($kind === 'before_due')
                ? 'Lembrete: formulário pendente (Doc #{doc_id})'
                : 'Atenção: formulário em atraso (Doc #{doc_id})';

            $repl = [
                '{name}' => (string)($u['name'] ?? ''),
                '{doc_id}' => (string)$docId,
                '{patient_ref}' => $patientRef,
                '{due_at}' => $dueAt,
                '{days_overdue}' => (string)$daysOverdue,
            ];

            $subjectTpl = (string)admin_setting_get($subjectKey, $subjectDefault);
            $subject = strtr($subjectTpl, $repl);
            
            // Usar template HTML profissional
            require_once __DIR__ . '/../app/email_html_generators.php';
            if ($kind === 'before_due') {
                $body = email_html_doc_reminder((string)($u['name'] ?? ''), (string)$docId, $patientRef, $dueAt);
            } else {
                $body = email_html_doc_overdue((string)($u['name'] ?? ''), (string)$docId, $patientRef, $dueAt, (string)$daysOverdue);
            }

            $client = new SmtpClient();
            $client->send($fromEmail, $fromName, $to, $subject, $body);

            $updRun->execute([
                'status' => 'success',
                'attempts' => $attempts,
                'last_error' => null,
                'next_run_at' => null,
                'last_run_at' => $runAt,
                'id' => $id,
            ]);
            $success++;
            integration_log($provider, 'job ' . $action, 'success', null, ['to' => $to, 'doc_id' => $docId, 'kind' => $kind], null, null, $attempts);
            continue;
        }

        if ($provider === 'whatsapp' && $action === 'professional_application_notify') {
            if (!is_array($payload)) {
                throw new RuntimeException('Payload inválido (esperado JSON).');
            }

            $applicationId = (int)($payload['application_id'] ?? 0);
            $kind = (string)($payload['kind'] ?? '');
            $message = trim((string)($payload['message'] ?? ''));

            if ($applicationId <= 0 || !in_array($kind, ['need_more_info','rejected'], true)) {
                throw new RuntimeException('application_id/kind inválidos.');
            }

            $stmt = db()->prepare('SELECT full_name, phone FROM professional_applications WHERE id = :id');
            $stmt->execute(['id' => $applicationId]);
            $pa = $stmt->fetch();
            if (!$pa) {
                throw new RuntimeException('Candidatura não encontrada.');
            }

            $digits = preg_replace('/\D+/', '', (string)($pa['phone'] ?? ''));
            if ($digits === '') {
                throw new RuntimeException('Candidato sem telefone cadastrado.');
            }
            // Adicionar DDI 55 (Brasil) se não tiver
            if (strlen($digits) === 10 || strlen($digits) === 11) {
                $digits = '55' . $digits;
            }

            $tplKey = $kind === 'need_more_info'
                ? 'professional.application_need_more_info_whatsapp_template'
                : 'professional.application_rejected_whatsapp_template';

            $default = $kind === 'need_more_info'
                ? "Olá {name}!\n\nPrecisamos de complemento na sua candidatura:\n{message}\n\nApós enviar, retornaremos com a avaliação."
                : "Olá {name}!\n\nSua candidatura não foi aprovada.\nMotivo:\n{message}\n\nVocê pode se candidatar novamente quando desejar.";

            $tpl = (string)admin_setting_get($tplKey, $default);
            $msg = strtr($tpl, [
                '{name}' => (string)($pa['full_name'] ?? ''),
                '{message}' => $message,
                '{application_id}' => (string)$applicationId,
            ]);

            $api = new WhatsAppApi();
            $res = $api->sendText($digits, $msg);
            $ok = isset($res['status']) && (int)$res['status'] >= 200 && (int)$res['status'] < 300;
            if (!$ok) {
                throw new RuntimeException('API do WhatsApp HTTP ' . (string)($res['status'] ?? ''));
            }

            $updRun->execute([
                'status' => 'success',
                'attempts' => $attempts,
                'last_error' => null,
                'next_run_at' => null,
                'last_run_at' => $runAt,
                'id' => $id,
            ]);
            $success++;
            integration_log($provider, 'job ' . $action, 'success', null, ['application_id' => $applicationId, 'kind' => $kind], $res['json'] ?? $res, null, $attempts);
            continue;
        }

        if ($provider === 'smtp' && $action === 'professional_application_notify_email') {
            if (!is_array($payload)) {
                throw new RuntimeException('Payload inválido (esperado JSON).');
            }

            $applicationId = (int)($payload['application_id'] ?? 0);
            $kind = (string)($payload['kind'] ?? '');
            $message = trim((string)($payload['message'] ?? ''));

            if ($applicationId <= 0 || !in_array($kind, ['need_more_info','rejected'], true)) {
                throw new RuntimeException('application_id/kind inválidos.');
            }

            $stmt = db()->prepare('SELECT full_name, email FROM professional_applications WHERE id = :id');
            $stmt->execute(['id' => $applicationId]);
            $pa = $stmt->fetch();
            if (!$pa) {
                throw new RuntimeException('Candidatura não encontrada.');
            }

            $to = trim((string)($pa['email'] ?? ''));
            if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Candidato sem e-mail válido.');
            }

            $fromEmail = (string)admin_setting_get('smtp.out.from_email', '');
            $fromName = (string)admin_setting_get('smtp.out.from_name', 'MultiLife Care');
            if ($fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('SMTP from_email não configurado/ inválido.');
            }

            $subjectKey = $kind === 'need_more_info'
                ? 'professional.application_need_more_info_email_subject_template'
                : 'professional.application_rejected_email_subject_template';

            $subjectDefault = $kind === 'need_more_info'
                ? 'Complemento necessário na sua candidatura #{application_id}'
                : 'Retorno da sua candidatura #{application_id}';

            $repl = [
                '{name}' => (string)($pa['full_name'] ?? ''),
                '{message}' => $message,
                '{application_id}' => (string)$applicationId,
            ];

            $subjectTpl = (string)admin_setting_get($subjectKey, $subjectDefault);
            if (trim($subjectTpl) === '') {
                $subjectTpl = $subjectDefault;
            }
            $subject = strtr($subjectTpl, $repl);
            
            // Usar template HTML profissional
            require_once __DIR__ . '/../app/email_html_generators.php';
            if ($kind === 'need_more_info') {
                $body = email_html_application_need_info((string)($pa['full_name'] ?? ''), (string)$applicationId, $message);
            } else {
                $body = email_html_application_rejected((string)($pa['full_name'] ?? ''), (string)$applicationId, $message);
            }

            $client = new SmtpClient();
            $client->send($fromEmail, $fromName, $to, $subject, $body);

            $updRun->execute([
                'status' => 'success',
                'attempts' => $attempts,
                'last_error' => null,
                'next_run_at' => null,
                'last_run_at' => $runAt,
                'id' => $id,
            ]);
            $success++;
            integration_log($provider, 'job ' . $action, 'success', null, ['to' => $to, 'application_id' => $applicationId, 'kind' => $kind], null, null, $attempts);
            continue;
        }

        if ($provider === 'smtp' && $action === 'send_email_confirmation') {
            if (!is_array($payload)) {
                throw new RuntimeException('Payload inválido (esperado JSON).');
            }

            $appointmentId = (int)($payload['appointment_id'] ?? 0);
            if ($appointmentId <= 0) {
                throw new RuntimeException('appointment_id ausente.');
            }

            $stmt = db()->prepare(
                'SELECT a.id, a.first_at, a.demand_id, p.full_name AS patient_name, p.email AS patient_email, u.name AS professional_name\n'
                . 'FROM appointments a\n'
                . 'INNER JOIN patients p ON p.id = a.patient_id\n'
                . 'INNER JOIN users u ON u.id = a.professional_user_id\n'
                . 'WHERE a.id = :id AND p.deleted_at IS NULL'
            );
            $stmt->execute(['id' => $appointmentId]);
            $row = $stmt->fetch();
            if (!$row) {
                throw new RuntimeException('Agendamento não encontrado.');
            }

            $originEmail = '';
            if ($row['demand_id'] !== null) {
                $stmt = db()->prepare('SELECT origin_email FROM demands WHERE id = :id');
                $stmt->execute(['id' => (int)$row['demand_id']]);
                $d = $stmt->fetch();
                if ($d && isset($d['origin_email'])) {
                    $originEmail = (string)$d['origin_email'];
                }
            }

            $fromEmail = (string)admin_setting_get('smtp.out.from_email', '');
            $fromName = (string)admin_setting_get('smtp.out.from_name', 'MultiLife Care');
            if ($fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('SMTP from_email não configurado/ inválido.');
            }

            $subjectTpl = (string)admin_setting_get(
                'appointments.email_subject_template',
                'Agendamento confirmado #{appointment_id}'
            );

            $repl = [
                '{appointment_id}' => (string)$appointmentId,
                '{patient_name}' => (string)($row['patient_name'] ?? ''),
                '{professional_name}' => (string)($row['professional_name'] ?? ''),
                '{first_at}' => (string)($row['first_at'] ?? ''),
            ];
            $subject = strtr($subjectTpl, $repl);
            
            // Usar template HTML profissional
            require_once __DIR__ . '/../app/email_html_generators.php';
            $body = email_html_appointment_confirmation(
                (string)($row['patient_name'] ?? ''),
                (string)($row['professional_name'] ?? ''),
                (string)($row['first_at'] ?? ''),
                (string)$appointmentId
            );

            $client = new SmtpClient();

            $sentTo = [];
            $patientEmail = trim((string)($row['patient_email'] ?? ''));
            if ($patientEmail !== '' && filter_var($patientEmail, FILTER_VALIDATE_EMAIL)) {
                $client->send($fromEmail, $fromName, $patientEmail, $subject, $body);
                $sentTo[] = $patientEmail;
            }
            $originEmail = trim($originEmail);
            if ($originEmail !== '' && filter_var($originEmail, FILTER_VALIDATE_EMAIL) && !in_array($originEmail, $sentTo, true)) {
                $client->send($fromEmail, $fromName, $originEmail, $subject, $body);
                $sentTo[] = $originEmail;
            }
            if (count($sentTo) === 0) {
                throw new RuntimeException('Sem e-mail válido para envio (paciente/origem).');
            }

            $updRun->execute([
                'status' => 'success',
                'attempts' => $attempts,
                'last_error' => null,
                'next_run_at' => null,
                'last_run_at' => $runAt,
                'id' => $id,
            ]);
            $success++;
            integration_log($provider, 'job ' . $action, 'success', null, $payload, ['sent_to' => $sentTo], null, $attempts);
            continue;
        }

        // ITEM 17: Adicionar profissionais a um grupo de captação em lote (background)
        if ($provider === 'whatsapp' && $action === 'demand_dispatch_add_members') {
            if (!is_array($payload)) {
                throw new RuntimeException('Payload inválido (esperado JSON).');
            }
            $runId = (int)($payload['run_id'] ?? 0);
            $ddDemandId = (int)($payload['demand_id'] ?? 0);
            $groupJid = (string)($payload['group_jid'] ?? '');
            $instanceName = (string)($payload['instance_name'] ?? '');
            $phones = is_array($payload['phones'] ?? null) ? $payload['phones'] : [];

            if ($groupJid === '' || empty($phones)) {
                throw new RuntimeException('group_jid/phones ausentes no payload.');
            }

            // Marcar run como processando
            try {
                db()->prepare("UPDATE demand_dispatch_runs SET status = 'processing' WHERE id = ? AND status = 'queued'")->execute([$runId]);
            } catch (Throwable $e) {}

            // Instanciar API do WhatsApp com a instância resolvida (evita re-probing custoso)
            try {
                $api = new WhatsAppApi(
                    (string)wa_api_base_url(),
                    (string)wa_api_key(),
                    $instanceName !== '' ? $instanceName : (string)wa_default_instance()
                );
            } catch (Throwable $e) {
                throw new RuntimeException('API do WhatsApp não configurada: ' . $e->getMessage());
            }

            // Idempotência: processar apenas os que ainda estão pendentes
            $placeholders = implode(',', array_fill(0, count($phones), '?'));
            $checkStmt = db()->prepare(
                "SELECT phone FROM demand_dispatch_targets
                 WHERE demand_id = ? AND group_jid = ? AND status = 'pending' AND phone IN ($placeholders)"
            );
            $checkStmt->execute(array_merge([$ddDemandId, $groupJid], array_values($phones)));
            $toProcess = $checkStmt->fetchAll(PDO::FETCH_COLUMN);

            $addedInBatch = 0;
            $errorInBatch = 0;

            if (!empty($toProcess)) {
                // Montar JIDs para a API do WhatsApp
                $jids = array_map(fn($p) => $p . '@s.whatsapp.net', $toProcess);
                $addOk = false;
                $addErrMsg = null;
                try {
                    // Só adiciona quem AINDA NÃO é membro: re-adicionar membros
                    // existentes (ou o próprio número) derruba a sessão do
                    // WhatsApp na API do WhatsApp. Sem conseguir ler os membros, não adiciona.
                    $present = dispatch_group_member_keys($api, $groupJid);
                    if ($present === null) {
                        throw new RuntimeException('Não foi possível ler os membros do grupo (instância desconectada?) — adição não realizada.');
                    }
                    $jids = array_values(array_filter($jids, fn($j) => !isset($present[dispatch_member_key($j)])));
                    if (empty($jids)) {
                        $addOk = true; // todos já são membros
                    } else {
                        $addRes = $api->updateGroupMembers($groupJid, 'add', $jids);
                        $addCode = (int)($addRes['status'] ?? 0);
                        $addOk = $addCode >= 200 && $addCode < 300;
                        if (!$addOk) {
                            $addErrMsg = 'HTTP ' . $addCode;
                        }
                    }
                } catch (Throwable $e) {
                    $addErrMsg = mb_strimwidth($e->getMessage(), 0, 200, '');
                }

                // Marcar targets individualmente (falha do lote não perde rastreabilidade)
                $updTarget = db()->prepare(
                    "UPDATE demand_dispatch_targets
                     SET status = :st, error_message = :err, processed_at = NOW()
                     WHERE demand_id = :did AND group_jid = :jid AND phone = :phone"
                );
                foreach ($toProcess as $ph) {
                    if ($addOk) {
                        $updTarget->execute(['st' => 'added', 'err' => null, 'did' => $ddDemandId, 'jid' => $groupJid, 'phone' => $ph]);
                        $addedInBatch++;
                    } else {
                        $updTarget->execute(['st' => 'error', 'err' => $addErrMsg, 'did' => $ddDemandId, 'jid' => $groupJid, 'phone' => $ph]);
                        $errorInBatch++;
                    }
                }
            }

            // Atualizar contadores do run
            try {
                db()->prepare(
                    "UPDATE demand_dispatch_runs
                     SET processed_targets = processed_targets + :proc,
                         added_count = added_count + :added,
                         error_count = error_count + :err
                     WHERE id = :id"
                )->execute([
                    'proc' => count($toProcess),
                    'added' => $addedInBatch,
                    'err' => $errorInBatch,
                    'id' => $runId,
                ]);

                // Se todos os targets foram processados, marcar run como concluído
                $runRow = db()->prepare("SELECT total_targets, processed_targets, error_count FROM demand_dispatch_runs WHERE id = ?");
                $runRow->execute([$runId]);
                $rr = $runRow->fetch(PDO::FETCH_ASSOC);
                if ($rr && (int)$rr['processed_targets'] >= (int)$rr['total_targets']) {
                    $finalStatus = ((int)$rr['error_count'] > 0) ? 'completed_with_errors' : 'completed';
                    db()->prepare("UPDATE demand_dispatch_runs SET status = ? WHERE id = ?")->execute([$finalStatus, $runId]);
                }
            } catch (Throwable $e) {}

            $updRun->execute([
                'status' => 'success',
                'attempts' => $attempts,
                'last_error' => null,
                'next_run_at' => null,
                'last_run_at' => $runAt,
                'id' => $id,
            ]);
            $success++;
            integration_log($provider, 'job ' . $action, 'success', null, ['run_id' => $runId, 'batch' => count($phones)], ['added' => $addedInBatch, 'errors' => $errorInBatch], null, $attempts);
            continue;
        }

        // DISPARO COMPLETO DA CAPTAÇÃO EM BACKGROUND
        // Executa todo o trabalho pesado (resolver instância, criar/achar grupo,
        // sincronizar membros, enviar a mensagem) incluindo o próprio
        // demands_dispatch_whatsapp_post.php em "modo worker". O progresso é
        // reportado em demand_dispatch_runs (lido pelo popup da tela).
        if ($provider === 'whatsapp' && $action === 'demand_dispatch_run') {
            if (!is_array($payload)) {
                throw new RuntimeException('Payload inválido (esperado JSON).');
            }
            $ddRunId = (int)($payload['run_id'] ?? 0);
            if ($ddRunId <= 0) {
                throw new RuntimeException('run_id ausente no payload.');
            }

            // Marca o run como processando (se ainda estava na fila).
            try {
                db()->prepare("UPDATE demand_dispatch_runs SET status = 'processing' WHERE id = ? AND status = 'queued'")
                    ->execute([$ddRunId]);
            } catch (Throwable $e) {}

            // Aciona o executor em modo worker. O arquivo NÃO chama exit() no
            // modo worker: ao terminar, lança DispatchWorkerDone (fluxo normal)
            // ou atualiza o run e lança a mesma exceção via dispatch_stop().
            $GLOBALS['__dispatch_worker'] = true;
            $GLOBALS['__dispatch_run_id'] = $ddRunId;
            $dispatchFatal = null;
            // O arquivo incluído roda no MESMO escopo deste loop e redefine $id
            // (passa a ser o id da demanda). Guardamos o id do job para que o
            // UPDATE de status abaixo atualize o job correto.
            $ddJobId = $id;
            try {
                require __DIR__ . '/../demands_dispatch_whatsapp_post.php';
            } catch (DispatchWorkerDone $done) {
                // Encerramento esperado do disparo. O run já foi finalizado.
            } catch (Throwable $e) {
                // Falha inesperada no meio do disparo: registra no run para o
                // popup e repropaga para a fila tratar retry/dead.
                $dispatchFatal = $e;
                if (function_exists('demand_dispatch_run_finish')) {
                    demand_dispatch_run_finish($ddRunId, 'failed', 'Erro inesperado no disparo: ' . mb_strimwidth($e->getMessage(), 0, 300, ''));
                }
            } finally {
                // Erro inesperado no meio da criação do grupo: solta a trava do grupo
                // (a conexão do banco segue aberta para os próximos jobs).
                if (function_exists('dispatch_group_lock_release')) {
                    dispatch_group_lock_release();
                }
                unset($GLOBALS['__dispatch_worker'], $GLOBALS['__dispatch_run_id']);
                $id = $ddJobId;
            }

            if ($dispatchFatal !== null) {
                throw new RuntimeException('Disparo falhou: ' . $dispatchFatal->getMessage());
            }

            $updRun->execute([
                'status' => 'success',
                'attempts' => $attempts,
                'last_error' => null,
                'next_run_at' => null,
                'last_run_at' => $runAt,
                'id' => $id,
            ]);
            $success++;
            integration_log($provider, 'job ' . $action, 'success', null, ['run_id' => $ddRunId], null, null, $attempts);
            continue;
        }

        if ($provider === 'whatsapp' && $action === 'professional_onboarding_credentials') {
            if (!is_array($payload)) {
                throw new RuntimeException('Payload inválido (esperado JSON).');
            }

            $name = trim((string)($payload['name'] ?? ''));
            $email = trim((string)($payload['email'] ?? ''));
            $phone = trim((string)($payload['phone'] ?? ''));
            $tmpPassword = (string)($payload['tmp_password'] ?? '');
            $loginUrl = trim((string)($payload['login_url'] ?? '/login.php'));

            $digits = preg_replace('/\D+/', '', $phone);
            if ($digits === '') {
                throw new RuntimeException('Profissional sem telefone cadastrado na candidatura.');
            }
            if ($tmpPassword === '') {
                throw new RuntimeException('tmp_password ausente.');
            }

            $tpl = (string)admin_setting_get(
                'professional.onboarding_whatsapp_template',
                "Olá {name}!\n\nSeu acesso ao MultiLife Care foi aprovado.\n\nLogin: {email}\nSenha provisória: {password}\nAcesso: {login_url}\n\nTroque sua senha após entrar."
            );
            $msg = strtr($tpl, [
                '{name}' => $name,
                '{email}' => $email,
                '{password}' => $tmpPassword,
                '{login_url}' => $loginUrl,
            ]);

            $api = new WhatsAppApi();
            $res = $api->sendText($digits, $msg);
            $ok = isset($res['status']) && (int)$res['status'] >= 200 && (int)$res['status'] < 300;
            if (!$ok) {
                throw new RuntimeException('API do WhatsApp HTTP ' . (string)($res['status'] ?? ''));
            }

            $updRun->execute([
                'status' => 'success',
                'attempts' => $attempts,
                'last_error' => null,
                'next_run_at' => null,
                'last_run_at' => $runAt,
                'id' => $id,
            ]);
            $success++;
            integration_log($provider, 'job ' . $action, 'success', null, ['application_id' => $payload['application_id'] ?? null], $res['json'] ?? $res, null, $attempts);
            continue;
        }

        if ($provider === 'smtp' && $action === 'professional_onboarding_email') {
            if (!is_array($payload)) {
                throw new RuntimeException('Payload inválido (esperado JSON).');
            }

            $name = trim((string)($payload['name'] ?? ''));
            $email = trim((string)($payload['email'] ?? ''));
            $tmpPassword = (string)($payload['tmp_password'] ?? '');
            $loginUrl = trim((string)($payload['login_url'] ?? '/login.php'));

            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('E-mail inválido do profissional.');
            }
            if ($tmpPassword === '') {
                throw new RuntimeException('tmp_password ausente.');
            }

            $fromEmail = (string)admin_setting_get('smtp.out.from_email', '');
            $fromName = (string)admin_setting_get('smtp.out.from_name', 'MultiLife Care');
            if ($fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('SMTP from_email não configurado/ inválido.');
            }

            $subjectTpl = (string)admin_setting_get(
                'professional.onboarding_email_subject_template',
                'Acesso aprovado - MultiLife Care'
            );
            $subject = strtr($subjectTpl, ['{name}' => $name]);
            
            // Usar template HTML profissional
            require_once __DIR__ . '/../app/email_html_generators.php';
            $fullLoginUrl = 'https://multilife.onsolutionsbrasil.com.br' . $loginUrl;
            $body = email_html_onboarding($name, $email, $tmpPassword, $fullLoginUrl);

            $client = new SmtpClient();
            $client->send($fromEmail, $fromName, $email, $subject, $body);

            $updRun->execute([
                'status' => 'success',
                'attempts' => $attempts,
                'last_error' => null,
                'next_run_at' => null,
                'last_run_at' => $runAt,
                'id' => $id,
            ]);
            $success++;
            integration_log($provider, 'job ' . $action, 'success', null, ['to' => $email], null, null, $attempts);
            continue;
        }

        if ($provider === 'whatsapp' && $action === 'professional_doc_reminder') {
            if (!is_array($payload)) {
                throw new RuntimeException('Payload inválido (esperado JSON).');
            }

            $docId = (int)($payload['doc_id'] ?? 0);
            $profUid = (int)($payload['professional_user_id'] ?? 0);
            $patientRef = (string)($payload['patient_ref'] ?? '');
            $dueAt = (string)($payload['due_at'] ?? '');
            $kind = (string)($payload['kind'] ?? 'overdue');
            $daysOverdue = (int)($payload['days_overdue'] ?? 0);

            if ($docId <= 0 || $profUid <= 0) {
                throw new RuntimeException('doc_id/professional_user_id ausentes.');
            }

            $stmt = db()->prepare(
                "SELECT u.phone, pa.phone AS application_phone\n"
                . "FROM users u\n"
                . "LEFT JOIN professional_applications pa ON pa.created_user_id = u.id\n"
                . "WHERE u.id = :uid\n"
                . "ORDER BY pa.id DESC\n"
                . "LIMIT 1"
            );
            $stmt->execute(['uid' => $profUid]);
            $row = $stmt->fetch();
            $phone = $row ? (string)($row['phone'] ?? '') : '';
            if ($phone === '' && $row) {
                $phone = (string)($row['application_phone'] ?? '');
            }
            $digits = preg_replace('/\D+/', '', $phone);
            if ($digits === '') {
                throw new RuntimeException('Não foi possível obter telefone do profissional (candidatura vinculada).');
            }

            $tplKey = ($kind === 'before_due') ? 'professional.docs_reminder_whatsapp_template' : 'professional.docs_overdue_whatsapp_template';
            $default = ($kind === 'before_due')
                ? "Lembrete: você tem um formulário pendente (Doc #{doc_id}) para {patient_ref}. Prazo: {due_at}."
                : "Atenção: formulário atrasado (Doc #{doc_id}) para {patient_ref}. Prazo: {due_at}. Atraso: {days_overdue} dias.";

            $tpl = (string)admin_setting_get($tplKey, $default);
            $msg = strtr($tpl, [
                '{doc_id}' => (string)$docId,
                '{patient_ref}' => $patientRef,
                '{due_at}' => $dueAt,
                '{days_overdue}' => (string)$daysOverdue,
            ]);

            $api = new WhatsAppApi();
            $res = $api->sendText($digits, $msg);
            $ok = isset($res['status']) && (int)$res['status'] >= 200 && (int)$res['status'] < 300;
            if (!$ok) {
                throw new RuntimeException('API do WhatsApp HTTP ' . (string)($res['status'] ?? ''));
            }

            $updRun->execute([
                'status' => 'success',
                'attempts' => $attempts,
                'last_error' => null,
                'next_run_at' => null,
                'last_run_at' => $runAt,
                'id' => $id,
            ]);
            $success++;
            integration_log($provider, 'job ' . $action, 'success', null, ['doc_id' => $docId], $res['json'] ?? $res, null, $attempts);
            continue;
        }

        // Zoho Forms (faturamento) → WhatsApp. Payload já vem com telefone
        // normalizado e mensagem montada pelo webhook; aqui só enviamos.
        if ($provider === 'whatsapp' && $action === 'zoho_billing_notify') {
            if (!is_array($payload)) {
                throw new RuntimeException('Payload inválido (esperado JSON).');
            }
            $phone = trim((string)($payload['phone'] ?? ''));
            $message = (string)($payload['message'] ?? '');
            if ($phone === '' || $message === '') {
                throw new RuntimeException('phone/message ausentes no payload.');
            }

            // Proteção do número (intervalo, horário, limite diário, pausa, WhatsApp
            // desconectado): quando não pode sair agora, volta para a fila com o
            // horário da próxima tentativa, SEM gastar tentativa e sem descartar.
            $zr = zoho_billing_worker_send($phone, $message);
            if ($zr['status'] === 'wait') {
                $updRun->execute([
                    'status' => 'pending',
                    'attempts' => $attempts,
                    'last_error' => mb_strimwidth('Aguardando: ' . $zr['reason'], 0, 255, ''),
                    'next_run_at' => date('Y-m-d H:i:s', $zr['next']),
                    'last_run_at' => $runAt,
                    'id' => $id,
                ]);
                continue;
            }

            $updRun->execute([
                'status' => 'success',
                'attempts' => $attempts,
                'last_error' => null,
                'next_run_at' => null,
                'last_run_at' => $runAt,
                'id' => $id,
            ]);
            $success++;
            integration_log($provider, 'job ' . $action, 'success', null, ['phone' => $phone, 'test_mode' => $payload['test_mode'] ?? false], null, null, $attempts);
            continue;
        }

        throw new RuntimeException('Unknown job action: ' . $provider . ' / ' . $action);
    } catch (Throwable $e) {
        $attempts++;
        $err = mb_strimwidth($e->getMessage(), 0, 255, '');

        if ($attempts >= $maxAttempts) {
            // Após 3 tentativas, marca como dead (Módulo 12.1)
            $markDead->execute([
                'attempts' => $attempts,
                'last_error' => $err,
                'last_run_at' => $runAt,
                'id' => $id,
            ]);
            $dead++;
            integration_log($provider, 'job ' . $action, 'error', null, $payload, null, 'DEAD: ' . $err, $attempts);
            continue;
        }

        // Retry exponencial: 2^attempts minutos (Módulo 12.1)
        $delayMinutes = pow(2, $attempts);
        $nextRun = (new DateTime('now'))->modify("+{$delayMinutes} minutes")->format('Y-m-d H:i:s');

        $updRun->execute([
            'status' => 'error',
            'attempts' => $attempts,
            'last_error' => $err,
            'next_run_at' => $nextRun,
            'last_run_at' => $runAt,
            'id' => $id,
        ]);

        $failed++;
        integration_log($provider, 'job ' . $action, 'error', null, $payload, null, $err, $attempts);
        continue;
    }
}

// API oficial: convites automáticos para os grupos (se ligado; no máximo 1 vez a cada 30 min).
// Roda depois da fila para não atrasar os jobs.
if ($onlyJobId <= 0 && function_exists('wa_cloud_auto_invites_tick')) {
    try { wa_cloud_auto_invites_tick(); } catch (Throwable $e) { error_log('[CRON] convites automáticos: ' . $e->getMessage()); }
}

echo 'OK: success=' . $success . ' failed=' . $failed . ' dead=' . $dead . "\n";
