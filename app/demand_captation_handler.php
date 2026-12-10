<?php

declare(strict_types=1);

/**
 * Handler para eventos de captação de demandas.
 * Gerencia a lista de profissionais interessados (reações) e notificações.
 */

/**
 * Chamado quando uma demanda é admitida (profissional selecionado).
 * - Marca o profissional selecionado como 'selected'
 * - Cria vínculo paciente-profissional automaticamente
 * - Envia mensagem no grupo informando que a captação foi preenchida
 * 
 * @param int $demandId ID da demanda
 * @param int $selectedProfessionalUserId ID do profissional selecionado
 * @param int|null $patientId ID do paciente (se conhecido)
 * @param string|null $specialty Especialidade (se conhecida)
 */
/**
 * Marca o profissional escolhido como 'selected' na lista de interessados do card (sai
 * da Lista de Espera). Procura pelo usuário e, sem achar, pelo telefone (8 últimos dígitos).
 */
function demand_mark_selected_professional(int $demandId, int $userId): void
{
    if ($demandId <= 0 || $userId <= 0) {
        return;
    }
    try {
        $stmt = db()->prepare("UPDATE demand_interested_professionals SET status = 'selected', selected_at = NOW()
                               WHERE demand_id = ? AND user_id = ? AND status <> 'selected'");
        $stmt->execute([$demandId, $userId]);
        if ($stmt->rowCount() > 0) {
            return;
        }
        $stmtPhone = db()->prepare('SELECT phone FROM users WHERE id = ?');
        $stmtPhone->execute([$userId]);
        $cleanPhone = (string)preg_replace('/[^0-9]/', '', (string)($stmtPhone->fetchColumn() ?: ''));
        if (strlen($cleanPhone) >= 8) {
            db()->prepare("UPDATE demand_interested_professionals SET status = 'selected', selected_at = NOW(), user_id = ?
                           WHERE demand_id = ? AND phone LIKE ? AND status <> 'selected'")
                ->execute([$userId, $demandId, '%' . substr($cleanPhone, -8) . '%']);
        }
    } catch (Throwable $e) {
        error_log('[CAPTATION] Erro ao marcar profissional selecionado: ' . $e->getMessage());
    }
}

/** Texto da mensagem de encerramento no grupo. */
function captacao_finalize_message(int $demandId, string $specialty): string
{
    return "✅ *[CAPTAÇÃO FINALIZADA]*\n\n"
        . "A captação *#$demandId* foi concluída.\n"
        . "📋 Especialidade: " . $specialty . "\n"
        . "👤 Profissional selecionado.\n\n"
        . "Obrigado a todos que demonstraram interesse! 🙏";
}

/**
 * Manda a CAPTAÇÃO FINALIZADA nos grupos onde a captação do card saiu (um envio por grupo).
 *  - Captação feita pela extensão: vira tarefa da extensão, para o número dono do grupo.
 *  - Captação feita pela GOWA: sai pelo número dono do grupo (antes saía pelo número
 *    padrão, que pode não ser admin do grupo fechado).
 * Com $onlySpecialty, só os grupos dessa especialidade (card multidisciplinar tem um grupo
 * por especialidade; antes a mensagem ia para todos).
 *
 * @return int grupos avisados (ou com a tarefa criada)
 */
function captacao_finalize_groups(int $demandId, ?string $onlySpecialty, string $message): int
{
    $same = static function (string $a, string $b): bool {
        $ka = specialty_key($a);
        $kb = specialty_key($b);
        if ($ka !== '' && $kb !== '') {
            return $ka === $kb;
        }
        return location_normalize($a) === location_normalize($b);
    };
    $count = 0;
    try {
        $st = db()->prepare("SELECT * FROM demand_dispatch_logs WHERE demand_id = ? AND dispatch_status = 'sent' AND group_id IS NOT NULL ORDER BY id DESC");
        $st->execute([$demandId]);
        $gq = db()->prepare('SELECT * FROM whatsapp_groups WHERE id = ?');
        $done = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $log) {
            $groupId = (int)$log['group_id'];
            if (isset($done[$groupId])) {
                continue;
            }
            $gq->execute([$groupId]);
            $g = $gq->fetch(PDO::FETCH_ASSOC);
            $jid = $g ? trim((string)($g['evolution_group_jid'] ?? '')) : '';
            if (!$g || $jid === '') {
                continue;
            }
            if ($onlySpecialty !== null && trim($onlySpecialty) !== '' && !$same((string)$g['specialty'], $onlySpecialty)) {
                continue;
            }
            $done[$groupId] = true;
            try {
                if ((string)($log['via'] ?? '') === 'extensao' && function_exists('wa_ext_task_group_message')) {
                    $ok = wa_ext_task_group_message($log + [
                        'evolution_group_jid' => $jid,
                        'ext_group_ref' => (string)($g['ext_group_ref'] ?? ''),
                        'group_name' => (string)$g['name'],
                        'owner_phone' => (string)($g['owner_phone'] ?? ''),
                    ], 'finalizacao', $message);
                } else {
                    $inst = trim((string)($g['instance_name'] ?? ''));
                    $api = $inst !== '' ? new WhatsAppApi(null, null, $inst) : new WhatsAppApi();
                    $res = $api->sendText($jid, $message, []);
                    $ok = (int)($res['status'] ?? 0) >= 200 && (int)($res['status'] ?? 0) < 300;
                }
                if ($ok) {
                    $count++;
                }
                error_log('[CAPTATION] Finalização do card #' . $demandId . ' no grupo "' . $g['name'] . '": ' . ($ok ? 'ok' : 'falhou'));
            } catch (Throwable $e) {
                error_log('[CAPTATION] Erro ao enviar finalização no grupo ' . $jid . ': ' . $e->getMessage());
            }
        }
    } catch (Throwable $e) {
        error_log('[CAPTATION] Erro na finalização dos grupos: ' . $e->getMessage());
    }
    return $count;
}

function demand_on_admitted(int $demandId, int $selectedProfessionalUserId, ?int $patientId = null, ?string $specialty = null): void
{
    try {
        // Especialidade informada pela tela: só os grupos dela recebem a finalização.
        $finalizeOnly = $specialty;
        // Marcar o profissional selecionado na lista de interessados
        demand_mark_selected_professional($demandId, $selectedProfessionalUserId);
        
        // Criar vínculo paciente-profissional automaticamente
        if ($patientId === null) {
            // Tentar buscar paciente da demanda via appointments ou authorization_requests
            $stmtPatient = db()->prepare("
                SELECT patient_id FROM appointments WHERE demand_id = ? AND patient_id IS NOT NULL ORDER BY id DESC LIMIT 1
            ");
            $stmtPatient->execute([$demandId]);
            $patRow = $stmtPatient->fetch();
            if ($patRow) {
                $patientId = (int)$patRow['patient_id'];
            } else {
                // Tentar via authorization_requests
                $stmtPatient2 = db()->prepare("
                    SELECT patient_id FROM authorization_requests WHERE demand_id = ? AND patient_id IS NOT NULL ORDER BY id DESC LIMIT 1
                ");
                $stmtPatient2->execute([$demandId]);
                $patRow2 = $stmtPatient2->fetch();
                if ($patRow2) {
                    $patientId = (int)$patRow2['patient_id'];
                }
            }
        }
        
        if ($specialty === null) {
            $stmtSpec = db()->prepare("SELECT specialty FROM demands WHERE id = ?");
            $stmtSpec->execute([$demandId]);
            $specRow = $stmtSpec->fetch();
            if ($specRow) $specialty = $specRow['specialty'];
        }
        
        if ($patientId !== null && $patientId > 0) {
            try {
                $stmtLink = db()->prepare("
                    INSERT IGNORE INTO patient_professionals (patient_id, professional_user_id, specialty, is_active)
                    VALUES (?, ?, ?, 1)
                ");
                $stmtLink->execute([$patientId, $selectedProfessionalUserId, $specialty]);
                if ($stmtLink->rowCount() > 0) {
                    error_log("[CAPTATION] Vínculo paciente #$patientId ↔ profissional #$selectedProfessionalUserId criado automaticamente");
                }
            } catch (Exception $e) {
                error_log("[CAPTATION] Erro ao criar vínculo: " . $e->getMessage());
            }
        }
        
        // CAPTAÇÃO FINALIZADA nos grupos da captação (pelo número dono de cada grupo;
        // captação feita pela extensão vira tarefa da extensão).
        captacao_finalize_groups($demandId, $finalizeOnly, captacao_finalize_message($demandId, (string)($specialty ?? '')));
        
        error_log("[CAPTATION] Demanda #$demandId admitida - profissional #$selectedProfessionalUserId selecionado");
    } catch (Exception $e) {
        error_log("[CAPTATION] Erro em demand_on_admitted: " . $e->getMessage());
    }
}

/**
 * Chamado quando uma demanda é concluída/encerrada definitivamente.
 * Notifica todos os profissionais que ficaram como 'interested' (reserva) 
 * que a captação foi encerrada.
 * 
 * @param int $demandId ID da demanda
 */
function demand_on_closed(int $demandId): void
{
    try {
        // Buscar profissionais interessados que não foram selecionados e ainda não foram notificados
        $stmt = db()->prepare("
            SELECT id, phone_jid, push_name 
            FROM demand_interested_professionals 
            WHERE demand_id = ? AND status = 'interested' AND notified_rejection = 0
        ");
        $stmt->execute([$demandId]);
        $interestedPros = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        if (empty($interestedPros)) {
            return;
        }
        
        // Buscar título da demanda
        $stmtDemand = db()->prepare("SELECT title FROM demands WHERE id = ?");
        $stmtDemand->execute([$demandId]);
        $demand = $stmtDemand->fetch();
        $demandTitle = $demand ? $demand['title'] : "Captação #$demandId";
        
        try {
            $api = new WhatsAppApi();
            
            foreach ($interestedPros as $pro) {
                $phoneJid = $pro['phone_jid'];
                if (empty($phoneJid) || strpos($phoneJid, '@') === false) {
                    continue;
                }
                
                $name = $pro['push_name'] ? ", {$pro['push_name']}" : "";
                $msg = "ℹ️ *Captação encerrada*\n\n"
                    . "Olá{$name}!\n\n"
                    . "A captação *{$demandTitle}* foi encerrada e atribuída a outro profissional.\n\n"
                    . "Agradecemos seu interesse! Novas oportunidades serão enviadas em breve.\n\n"
                    . "Equipe MultiLife";
                
                try {
                    usleep(1500000); // 1.5s delay entre mensagens
                    $api->sendText($phoneJid, $msg, ['delay' => 1200]);
                } catch (Exception $e) {
                    error_log("[CAPTATION] Erro ao notificar $phoneJid: " . $e->getMessage());
                }
                
                // Marcar como notificado
                $stmtNotif = db()->prepare("UPDATE demand_interested_professionals SET status = 'rejected', notified_rejection = 1 WHERE id = ?");
                $stmtNotif->execute([$pro['id']]);
            }
            
            error_log("[CAPTATION] " . count($interestedPros) . " profissionais notificados sobre encerramento da demanda #$demandId");
        } catch (Exception $e) {
            error_log("[CAPTATION] Erro ao enviar notificações de encerramento: " . $e->getMessage());
        }
    } catch (Exception $e) {
        error_log("[CAPTATION] Erro em demand_on_closed: " . $e->getMessage());
    }
}

/**
 * Buscar profissionais interessados em uma demanda (para lista de espera/substituição)
 * 
 * @param int $demandId ID da demanda
 * @return array Lista de profissionais interessados
 */
function demand_get_interested_professionals(int $demandId): array
{
    $stmt = db()->prepare("
        SELECT dip.*, u.name as user_name, u.email as user_email
        FROM demand_interested_professionals dip
        LEFT JOIN users u ON u.id = dip.user_id
        WHERE dip.demand_id = ?
        ORDER BY dip.reacted_at ASC
    ");
    $stmt->execute([$demandId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Substituir profissional: marca o anterior como 'rejected' e seleciona um novo da lista
 * 
 * @param int $demandId ID da demanda
 * @param int $newProfessionalUserId ID do novo profissional (da lista de interessados)
 * @param string|null $reason Motivo da substituição
 */
function demand_substitute_professional(int $demandId, int $newProfessionalUserId, ?string $reason = null): void
{
    try {
        // Desmarcar o profissional anterior
        $stmt = db()->prepare("
            UPDATE demand_interested_professionals 
            SET status = 'rejected'
            WHERE demand_id = ? AND status = 'selected'
        ");
        $stmt->execute([$demandId]);
        
        // Marcar o novo como selecionado
        $stmt = db()->prepare("
            UPDATE demand_interested_professionals 
            SET status = 'selected', selected_at = NOW()
            WHERE demand_id = ? AND user_id = ?
        ");
        $stmt->execute([$demandId, $newProfessionalUserId]);
        
        // Notificar o novo profissional
        $stmtPro = db()->prepare("
            SELECT phone_jid, push_name FROM demand_interested_professionals 
            WHERE demand_id = ? AND user_id = ?
        ");
        $stmtPro->execute([$demandId, $newProfessionalUserId]);
        $pro = $stmtPro->fetch();
        
        if ($pro && !empty($pro['phone_jid'])) {
            $stmtDemand = db()->prepare("SELECT title FROM demands WHERE id = ?");
            $stmtDemand->execute([$demandId]);
            $demand = $stmtDemand->fetch();
            $demandTitle = $demand ? $demand['title'] : "Captação #$demandId";
            
            $name = $pro['push_name'] ? ", {$pro['push_name']}" : "";
            try {
                $api = new WhatsAppApi();
                $msg = "🔄 *Você foi selecionado!*\n\n"
                    . "Olá{$name}!\n\n"
                    . "Você foi selecionado para a captação:\n"
                    . "📋 *{$demandTitle}*\n\n"
                    . "Um operador entrará em contato em breve com mais detalhes.\n\n"
                    . "Equipe MultiLife";
                $api->sendText($pro['phone_jid'], $msg, ['delay' => 1200]);
            } catch (Exception $e) {
                error_log("[CAPTATION] Erro ao notificar novo profissional: " . $e->getMessage());
            }
        }
        
        error_log("[CAPTATION] Substituição na demanda #$demandId: novo profissional #$newProfessionalUserId" . ($reason ? " (motivo: $reason)" : ""));
    } catch (Exception $e) {
        error_log("[CAPTATION] Erro em demand_substitute_professional: " . $e->getMessage());
    }
}
