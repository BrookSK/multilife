<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('admin.settings.manage');

$stmt = db()->query('SELECT setting_key, setting_value FROM admin_settings ORDER BY setting_key ASC');
$rows = $stmt->fetchAll();

$settings = [];
foreach ($rows as $r) {
    $settings[(string)$r['setting_key']] = (string)($r['setting_value'] ?? '');
}

view_header('Configurações');
// Esta tela consulta a API do WhatsApp para cada instância (pode levar vários segundos);
// libera a sessão para não travar as outras abas do usuário enquanto carrega.
session_release();

echo '<div class="grid">';

echo '<section class="card col12">';
echo '<div style="display:flex;align-items:flex-end;justify-content:space-between;gap:12px;flex-wrap:wrap">';
echo '<div>';
echo '<div style="font-size:22px;font-weight:900">Configurações do Sistema</div>';
echo '<div style="margin-top:6px;color:hsl(var(--muted-foreground));font-size:14px;line-height:1.6">Parâmetros operacionais, integrações e valores.</div>';
echo '</div>';
echo '<div style="display:flex;gap:10px;flex-wrap:wrap">';
echo '<a class="btn" href="/admin_dashboard.php">Voltar</a>';
echo '<a class="btn" href="/treatment_end_reasons.php">Motivos de Encerramento</a>';
echo '<a class="btn" href="/clinical_event_types.php">Tipos de Evento Clínico</a>';
echo '<a class="btn btnPrimary" href="/admin_feature_flags.php">Implantacao / Funcionalidades</a>';
echo '</div>';
echo '</div>';
echo '</section>';

$fields = [
    'app.logo_url' => 'Logo do Sistema - Sidebar (URL da imagem - ex: /uploads/logo.png)',
    'app.login_logo_url' => 'Logo da Tela de Login (URL da imagem - ex: /uploads/login_logo.png)',
    'docs.reminder_days_before_due' => 'Dias antes para lembrete de formulário',
    'finance.repasse_cycle_days' => 'Ciclo de repasse (dias)',
    'demands.assume_timeout_hours' => 'Timeout para assumir demanda (horas)',
    'demands.auto_archive_enabled' => 'Auto-arquivar demandas sem retorno (1=sim, 0=não)',
    'demands.auto_archive_days' => 'Dias sem interação para arquivar automaticamente',
    'chat.unanswered_timeout_minutes' => 'Chat - Tempo sem resposta (min) para gerar pendência',
    'demand_followup.batch_size' => 'Cobrança de captação - Mensagens por lote (ex: 2)',
    'demand_followup.interval_minutes' => 'Cobrança de captação - Intervalo entre lotes (minutos)',
    'demand_followup.per_message_delay_ms' => 'Cobrança de captação - Atraso por mensagem (milissegundos)',
    'demands.whatsapp_template' => 'Captação - Template WhatsApp (placeholders: {id},{title},{city},{state},{address},{street},{neighborhood},{specialty},{frequency},{description},{ai_summary},{ai_summary_block},{captation_note},{captation_note_block},{origin})',
    'appointments.patient_whatsapp_template' => 'Agendamento - Template WhatsApp para paciente (placeholders: {appointment_id},{patient_name},{professional_name},{first_at})',
    'appointments.email_subject_template' => 'Agendamento - Template assunto e-mail (placeholders: {appointment_id},{patient_name},{professional_name},{first_at})',
    'appointments.email_body_template' => 'Agendamento - Template corpo e-mail (placeholders: {appointment_id},{patient_name},{professional_name},{first_at})',
    'professional.onboarding_whatsapp_template' => 'Profissional - Onboarding WhatsApp (placeholders: {name},{email},{password},{login_url})',
    'professional.onboarding_email_subject_template' => 'Profissional - Onboarding e-mail assunto (placeholders: {name},{email},{password},{login_url})',
    'professional.onboarding_email_body_template' => 'Profissional - Onboarding e-mail corpo (placeholders: {name},{email},{password},{login_url})',

    'professional.application_need_more_info_whatsapp_template' => 'Candidatura - Complemento WhatsApp (placeholders: {name},{message},{application_id})',
    'professional.application_need_more_info_email_subject_template' => 'Candidatura - Complemento e-mail assunto (placeholders: {name},{application_id})',
    'professional.application_need_more_info_email_body_template' => 'Candidatura - Complemento e-mail corpo (placeholders: {name},{message},{application_id})',
    'professional.application_rejected_whatsapp_template' => 'Candidatura - Reprovada WhatsApp (placeholders: {name},{message},{application_id})',
    'professional.application_rejected_email_subject_template' => 'Candidatura - Reprovada e-mail assunto (placeholders: {name},{application_id})',
    'professional.application_rejected_email_body_template' => 'Candidatura - Reprovada e-mail corpo (placeholders: {name},{message},{application_id})',
    'professional.docs_expiry_notice_days' => 'Profissional - Avisar vencimento docs (dias antes)',
    'professional.required_doc_categories' => 'Profissional - Categorias obrigatórias (separadas por vírgula) para validar bloqueio',
    'professional.docs_reminder_days_before_due' => 'Profissional - Lembrete formulário (dias antes do prazo)',
    'professional.docs_reminder_whatsapp_template' => 'Profissional - Template WhatsApp lembrete (placeholders: {doc_id},{patient_ref},{due_at})',
    'professional.docs_overdue_whatsapp_template' => 'Profissional - Template WhatsApp cobrança atraso (placeholders: {doc_id},{patient_ref},{due_at},{days_overdue})',

    'professional.docs_reminder_email_subject_template' => 'Profissional - Lembrete e-mail assunto (placeholders: {doc_id},{patient_ref},{due_at})',
    'professional.docs_reminder_email_body_template' => 'Profissional - Lembrete e-mail corpo (placeholders: {name},{doc_id},{patient_ref},{due_at})',
    'professional.docs_overdue_email_subject_template' => 'Profissional - Cobrança atraso e-mail assunto (placeholders: {doc_id},{patient_ref},{due_at},{days_overdue})',
    'professional.docs_overdue_email_body_template' => 'Profissional - Cobrança atraso e-mail corpo (placeholders: {name},{doc_id},{patient_ref},{due_at},{days_overdue})',

    'professional.docs_approved_whatsapp_template' => 'Profissional - Confirmação aprovação WhatsApp (placeholders: {name},{doc_id},{patient_ref},{sessions_count})',
    'professional.docs_approved_email_subject_template' => 'Profissional - Confirmação aprovação e-mail assunto (placeholders: {name},{doc_id},{patient_ref},{sessions_count})',
    'professional.docs_approved_email_body_template' => 'Profissional - Confirmação aprovação e-mail corpo (placeholders: {name},{doc_id},{patient_ref},{sessions_count})',
    'app.public_base_url' => 'App - Base URL pública (ex: https://suaurl.com) para links enviados via WhatsApp',
    'legal.company_name' => 'Empresa - Razão social ou nome (aparece em /privacidade, /termos, /lgpd e /exclusao-de-dados)',
    'legal.cnpj' => 'Empresa - CNPJ',
    'legal.address' => 'Empresa - Endereço',
    'legal.email' => 'Empresa - E-mail de contato (privacidade)',
    'legal.dpo_name' => 'LGPD - Nome do encarregado (DPO)',
    'legal.dpo_email' => 'LGPD - E-mail do encarregado (vazio = e-mail de contato)',
    'app.session_lifetime_seconds' => 'Sessão expira após (segundos sem uso; mínimo 30 dias = 2592000)',
    'cron.token' => 'Token do CRON (segredo)',

    'smtp.in.host' => 'IMAP Recebimento - Host (servidor de e-mail)',
    'smtp.in.port' => 'IMAP Recebimento - Porta (993 para SSL, 143 para TLS)',
    'smtp.in.encryption' => 'IMAP Recebimento - Criptografia (ssl/tls/none)',
    'smtp.in.username' => 'IMAP Recebimento - Usuário (e-mail completo)',
    'smtp.in.password' => 'IMAP Recebimento - Senha',
    'smtp.in.mailbox' => 'IMAP Recebimento - Caixa de entrada (INBOX)',
    'smtp.in.archive_mailbox' => 'IMAP Recebimento - Arquivar em (INBOX.Archive)',
    'smtp.in.poll_minutes' => 'IMAP Recebimento - Verificar a cada (minutos)',
    'smtp.demands.to_address' => 'Endereço de demandas (ex: demandas@multilife.sistema)',

    'smtp.out.host' => 'SMTP Envio - Host (servidor de e-mail)',
    'smtp.out.port' => 'SMTP Envio - Porta (465 para SSL, 587 para TLS)',
    'smtp.out.encryption' => 'SMTP Envio - Criptografia (ssl/tls/none)',
    'smtp.out.username' => 'SMTP Envio - Usuário (e-mail completo)',
    'smtp.out.password' => 'SMTP Envio - Senha',
    'smtp.out.from_email' => 'SMTP Envio - Remetente (e-mail)',
    'smtp.out.from_name' => 'SMTP Envio - Remetente (nome)',

    'openai.base_url' => 'OpenAI - Base URL',
    'openai.api_key' => 'OpenAI - API Key',
    'openai.model' => 'OpenAI - Model',
    'openai.extract_prompt' => 'OpenAI - Prompt extração (e-mail → demanda)',

    'baileys.base_url' => 'WhatsApp (Baileys) - URL do serviço',
    'baileys.api_key' => 'WhatsApp (Baileys) - API Key',
    'baileys.instance' => 'WhatsApp (Baileys) - Instância padrão',
];

$fieldsAdded = ['zapsign.base_url' => 'ZapSign - Base URL', 'zapsign.api_token' => 'ZapSign - API Token'];
$fields = array_merge($fields, $fieldsAdded);

echo '<section class="card col12">';
echo '<style>';
echo '.configTabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:20px;border-bottom:2px solid hsl(var(--border));padding-bottom:8px}';
echo '.configTab{display:flex;align-items:center;gap:8px;padding:10px 16px;border-radius:8px 8px 0 0;background:transparent;border:none;cursor:pointer;font-size:14px;font-weight:600;color:hsl(var(--muted-foreground));transition:all .15s ease}';
echo '.configTab:hover{background:hsla(var(--primary)/.05);color:hsl(var(--foreground))}';
echo '.configTab.isActive{background:hsl(var(--primary));color:hsl(var(--primary-foreground));box-shadow:0 2px 4px rgba(0,0,0,.1)}';
echo '.configTab svg{width:16px;height:16px;flex-shrink:0}';
echo '.configPanel{display:none}';
echo '.configPanel.isActive{display:block}';
echo '</style>';

$sections = [
    'Aparência' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>',
        'keys' => ['app.logo_url', 'app.login_logo_url', '_upload_logos_']
    ],
    'Especialidades' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>',
        'keys' => ['_specialties_']
    ],
    'Operadoras / Clientes' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>',
        'keys' => ['_health_insurers_']
    ],
    'Centros de Custo' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>',
        'keys' => ['_cost_centers_']
    ],
    'Operacional' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M12 1v6m0 6v6M5.64 5.64l4.24 4.24m4.24 4.24l4.24 4.24M1 12h6m6 0h6M5.64 18.36l4.24-4.24m4.24-4.24l4.24-4.24"/></svg>',
        'keys' => ['docs.reminder_days_before_due', 'finance.repasse_cycle_days', 'demands.assume_timeout_hours', 'demands.auto_archive_enabled', 'demands.auto_archive_days', 'chat.unanswered_timeout_minutes', 'demand_followup.batch_size', 'demand_followup.interval_minutes', 'demand_followup.per_message_delay_ms', 'professional.docs_expiry_notice_days', 'professional.required_doc_categories', 'professional.docs_reminder_days_before_due', 'app.session_lifetime_seconds', 'cron.token', 'app.public_base_url']
    ],
    'Privacidade / LGPD' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>',
        'keys' => ['legal.company_name', 'legal.cnpj', 'legal.address', 'legal.email', 'legal.dpo_name', 'legal.dpo_email']
    ],
    'E-mail Recebimento (IMAP)' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>',
        'keys' => ['smtp.in.host', 'smtp.in.port', 'smtp.in.encryption', 'smtp.in.username', 'smtp.in.password', 'smtp.in.mailbox', 'smtp.in.archive_mailbox', 'smtp.in.poll_minutes', 'smtp.demands.to_address']
    ],
    'E-mail Envio (SMTP)' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>',
        'keys' => ['smtp.out.host', 'smtp.out.port', 'smtp.out.encryption', 'smtp.out.username', 'smtp.out.password', 'smtp.out.from_email', 'smtp.out.from_name']
    ],
    'OpenAI' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 00-1-1.73l-7-4a2 2 0 00-2 0l-7 4A2 2 0 003 8v8a2 2 0 001 1.73l7 4a2 2 0 002 0l7-4A2 2 0 0021 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>',
        'keys' => ['openai.base_url', 'openai.api_key', 'openai.model', 'openai.extract_prompt']
    ],
    'WhatsApp Conexão' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 11.5a8.38 8.38 0 01-.9 3.8 8.5 8.5 0 01-7.6 4.7 8.38 8.38 0 01-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 01-.9-3.8 8.5 8.5 0 014.7-7.6 8.38 8.38 0 013.8-.9h.5a8.48 8.48 0 018 8v.5z"/></svg>',
        'keys' => ['_whatsapp_connection_']
    ],
    'ZapSign' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>',
        'keys' => ['_zapsign_manage_']
    ],
    'Consultas API' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 12l2 2 4-4"/><path d="M21 12c0 4.97-4.03 9-9 9s-9-4.03-9-9 4.03-9 9-9c1.5 0 2.91.37 4.15 1.02"/><path d="M22 4L12 14.01l-3-3"/></svg>',
        'keys' => ['_council_providers_']
    ],
    'WhatsApp' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/></svg>',
        'keys' => ['demands.whatsapp_template', 'appointments.patient_whatsapp_template', 'professional.onboarding_whatsapp_template', 'professional.application_need_more_info_whatsapp_template', 'professional.application_rejected_whatsapp_template', 'professional.docs_reminder_whatsapp_template', 'professional.docs_overdue_whatsapp_template', 'professional.docs_approved_whatsapp_template']
    ],
    'E-mail' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>',
        'keys' => ['appointments.email_subject_template', 'appointments.email_body_template', 'professional.onboarding_email_subject_template', 'professional.onboarding_email_body_template', 'professional.application_need_more_info_email_subject_template', 'professional.application_need_more_info_email_body_template', 'professional.application_rejected_email_subject_template', 'professional.application_rejected_email_body_template', 'professional.docs_reminder_email_subject_template', 'professional.docs_reminder_email_body_template', 'professional.docs_overdue_email_subject_template', 'professional.docs_overdue_email_body_template', 'professional.docs_approved_email_subject_template', 'professional.docs_approved_email_body_template']
    ],
    'Funções' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><path d="M20 8v6M23 11h-6"/></svg>',
        'keys' => ['_roles_manage_']
    ],

    'Ambiente / Banco' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/></svg>',
        'keys' => ['_db_environment_']
    ],
    'Logs Técnicos' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><line x1="10" y1="9" x2="8" y2="9"/></svg>',
        'keys' => ['_logs_technical_']
    ],
    'Ajuda' => [
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>',
        'keys' => ['_help_']
    ],
];

echo '<div class="configTabs">';
$idx = 0;
foreach ($sections as $sectionTitle => $sectionData) {
    $isActive = $idx === 0 ? 'isActive' : '';
    echo '<button type="button" class="configTab ' . $isActive . '" data-tab="tab' . $idx . '">';
    echo $sectionData['icon'];
    echo '<span>' . h($sectionTitle) . '</span>';
    echo '</button>';
    $idx++;
}
echo '</div>';

echo '<form method="post" action="/admin_settings_post.php" id="mainSettingsForm">';

$idx = 0;
foreach ($sections as $sectionTitle => $sectionData) {
    $isActive = $idx === 0 ? 'isActive' : '';
    echo '<div class="configPanel ' . $isActive . '" id="tab' . $idx . '">';
    
    // Aba especial de Aparência
    if ($sectionTitle === 'Aparência') {
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle">Aparência do Sistema</div>';
        echo '<div style="display:grid;gap:16px">';
        
        // Logo do Sistema (Sidebar)
        $logoUrl = $settings['app.logo_url'] ?? '';
        echo '<div>';
        echo '<label style="font-weight:600;margin-bottom:8px;display:block">Logo do Sistema - Sidebar</label>';
        if (!empty($logoUrl)) {
            echo '<div style="margin-bottom:8px">';
            echo '<img src="' . h($logoUrl) . '" alt="Logo atual" style="max-height:60px;border:1px solid hsl(var(--border));border-radius:8px;padding:8px">';
            echo '</div>';
        }
        echo '<a class="btn btnPrimary" href="/admin_logo_upload.php?type=system" style="font-size:13px">Upload Logo Sidebar</a>';
        echo '<div style="margin-top:6px;font-size:12px;color:hsl(var(--muted-foreground))">Dimensões ideais: 280px × 70px (PNG transparente)</div>';
        echo '</div>';
        
        // Logo da Tela de Login
        $loginLogoUrl = $settings['app.login_logo_url'] ?? '';
        echo '<div>';
        echo '<label style="font-weight:600;margin-bottom:8px;display:block">Logo da Tela de Login</label>';
        if (!empty($loginLogoUrl)) {
            echo '<div style="margin-bottom:8px">';
            echo '<img src="' . h($loginLogoUrl) . '" alt="Logo login atual" style="max-height:60px;border:1px solid hsl(var(--border));border-radius:8px;padding:8px">';
            echo '</div>';
        }
        echo '<a class="btn btnPrimary" href="/admin_logo_upload.php?type=login" style="font-size:13px">Upload Logo Login</a>';
        echo '<div style="margin-top:6px;font-size:12px;color:hsl(var(--muted-foreground))">Dimensões ideais: 280px × 70px (PNG transparente)</div>';
        echo '</div>';
        
        echo '</div>';
        echo '</div>';
    } elseif ($sectionTitle === 'Especialidades') {
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle" style="display:flex;align-items:center;justify-content:space-between">';
        echo '<span>Especialidades</span>';
        echo '<a class="btn btnPrimary" href="/specialties_create.php" style="font-size:12px;padding:6px 12px">Nova Especialidade</a>';
        echo '</div>';
        
        // Buscar especialidades (apenas ativas)
        $specStmt = db()->query('SELECT id, name, status FROM specialties WHERE status = \'active\' ORDER BY name ASC');
        $specialties = $specStmt->fetchAll();
        
        if (count($specialties) === 0) {
            echo '<div style="padding:40px;text-align:center;color:hsl(var(--muted-foreground))">Nenhuma especialidade cadastrada</div>';
        } else {
            echo '<div style="display:grid;gap:8px;margin-top:12px">';
            foreach ($specialties as $spec) {
                $statusColor = $spec['status'] === 'active' ? 'hsl(var(--primary))' : 'hsl(var(--muted-foreground))';
                $statusText = $spec['status'] === 'active' ? 'Ativa' : 'Inativa';
                echo '<div style="display:flex;align-items:center;justify-content:space-between;padding:10px 12px;border:1px solid hsl(var(--border));border-radius:8px">';
                echo '<div>';
                echo '<strong>' . h((string)$spec['name']) . '</strong>';
                echo '<span style="margin-left:10px;font-size:12px;color:' . $statusColor . '">' . $statusText . '</span>';
                echo '</div>';
                echo '<div style="display:flex;gap:8px">';
                echo '<a href="/specialty_services_final.php?id=' . (int)$spec['id'] . '" class="btn btnPrimary" style="font-size:12px;padding:6px 10px">⚙️ Serviços</a>';
                echo '<a href="/specialties_edit.php?id=' . (int)$spec['id'] . '" class="btn" style="font-size:12px;padding:6px 10px">Editar</a>';
                echo '</div>';
                echo '</div>';
            }
            echo '</div>';
        }
        
        echo '</div>';
    } elseif ($sectionTitle === 'Operadoras / Clientes') {
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle" style="display:flex;align-items:center;justify-content:space-between">';
        echo '<span>Clientes / Operadoras</span>';
        echo '<span style="display:flex;gap:8px">';
        echo '<a class="btn" href="/clients_config.php" style="font-size:12px;padding:6px 12px">Clientes</a>';
        echo '<a class="btn btnPrimary" href="/health_insurers_config.php" style="font-size:12px;padding:6px 12px">Operadoras</a>';
        echo '</span>';
        echo '</div>';
        
        // Buscar operadoras
        $insurersStmt = db()->query('SELECT id, name, is_active FROM health_insurers ORDER BY name ASC');
        $insurers = $insurersStmt->fetchAll();
        
        if (count($insurers) === 0) {
            echo '<div style="padding:40px;text-align:center;color:hsl(var(--muted-foreground))">Nenhuma operadora cadastrada</div>';
        } else {
            echo '<div style="display:grid;gap:8px;margin-top:12px">';
            foreach ($insurers as $ins) {
                $statusColor = $ins['is_active'] ? 'hsl(var(--primary))' : 'hsl(var(--muted-foreground))';
                $statusText = $ins['is_active'] ? 'Ativa' : 'Inativa';
                echo '<div style="display:flex;align-items:center;justify-content:space-between;padding:10px 12px;border:1px solid hsl(var(--border));border-radius:8px">';
                echo '<div>';
                echo '<strong>' . h((string)$ins['name']) . '</strong>';
                echo '<span style="margin-left:10px;font-size:12px;color:' . $statusColor . '">' . $statusText . '</span>';
                echo '</div>';
                echo '</div>';
            }
            echo '</div>';
        }
        
        echo '<div style="margin-top:16px;padding:12px;background:hsla(var(--info)/.08);border-radius:8px;font-size:13px;color:hsl(var(--muted-foreground))">';
        echo '💡 <strong>Dica:</strong> Cadastre primeiro os <strong>Clientes</strong> (contratantes, ex.: GLOBAL) com o dia de fechamento, depois vincule as <strong>Operadoras</strong> (convênios, ex.: Bradesco) a cada cliente. Nomes podem repetir — o sistema identifica por ID.';
        echo '</div>';
        
        echo '</div>';
    } elseif ($sectionTitle === 'Centros de Custo') {
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle" style="display:flex;align-items:center;justify-content:space-between">';
        echo '<span>Centros de Custo</span>';
        echo '<a class="btn btnPrimary" href="/cost_centers_config.php" style="font-size:12px;padding:6px 12px">Gerenciar Centros de Custo</a>';
        echo '</div>';
        
        // Buscar centros de custo
        $costCentersStmt = db()->query('SELECT id, name, color, is_active FROM cost_centers ORDER BY name ASC');
        $costCenters = $costCentersStmt->fetchAll();
        
        if (count($costCenters) === 0) {
            echo '<div style="padding:40px;text-align:center;color:hsl(var(--muted-foreground))">Nenhum centro de custo cadastrado</div>';
        } else {
            echo '<div style="display:grid;gap:8px;margin-top:12px">';
            foreach ($costCenters as $cc) {
                $statusColor = $cc['is_active'] ? 'hsl(var(--primary))' : 'hsl(var(--muted-foreground))';
                $statusText = $cc['is_active'] ? 'Ativo' : 'Inativo';
                echo '<div style="display:flex;align-items:center;justify-content:space-between;padding:10px 12px;border:1px solid hsl(var(--border));border-radius:8px">';
                echo '<div style="display:flex;align-items:center;gap:10px">';
                echo '<div style="width:16px;height:16px;border-radius:4px;background:' . h((string)$cc['color']) . '"></div>';
                echo '<strong>' . h((string)$cc['name']) . '</strong>';
                echo '<span style="margin-left:10px;font-size:12px;color:' . $statusColor . '">' . $statusText . '</span>';
                echo '</div>';
                echo '</div>';
            }
            echo '</div>';
        }
        
        echo '<div style="margin-top:16px;padding:12px;background:hsla(var(--info)/.08);border-radius:8px;font-size:13px;color:hsl(var(--muted-foreground))">';
        echo '💡 <strong>Dica:</strong> Os centros de custo são usados para organizar e categorizar receitas e despesas. Clique em "Gerenciar Centros de Custo" para adicionar, editar ou desativar.';
        echo '</div>';
        
        echo '</div>';
    } elseif ($sectionTitle === 'Funções') {
        // Aba Funções - Conteúdo completo
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle">Gerenciamento de Funções (Roles)</div>';
        
        echo '<div style="padding:16px;background:hsla(var(--primary)/.05);border:1px solid hsl(var(--primary));border-radius:8px;margin-bottom:16px">';
        echo '<div style="font-size:13px;color:hsl(var(--primary));line-height:1.6">';
        echo 'Funções definem o que cada usuário pode acessar no sistema. Cada função tem um conjunto de permissões específicas.';
        echo '</div>';
        echo '</div>';
        
        $qRoles = isset($_GET['q_roles']) ? trim((string)$_GET['q_roles']) : '';
        
        $sqlRoles = 'SELECT id, name, slug, created_at FROM roles';
        $paramsRoles = [];
        if ($qRoles !== '') {
            $sqlRoles .= ' WHERE name LIKE :q1 OR slug LIKE :q2';
            $qLike = '%' . $qRoles . '%';
            $paramsRoles['q1'] = $qLike;
            $paramsRoles['q2'] = $qLike;
        }
        $sqlRoles .= ' ORDER BY id DESC';
        
        $stmtRoles = db()->prepare($sqlRoles);
        $stmtRoles->execute($paramsRoles);
        $rowsRoles = $stmtRoles->fetchAll();
        
        // Formulário de busca
        echo '<div style="margin-bottom:16px;display:flex;gap:10px;flex-wrap:wrap">';
        echo '<input name="q_roles" value="' . h($qRoles) . '" placeholder="Buscar por nome ou slug" style="flex:1;min-width:220px">';
        echo '<button class="btn" type="submit" formmethod="get" formaction="/admin_settings.php">Buscar</button>';
        echo '</div>';
        
        // Formulário de criar nova função
        echo '<div style="padding:16px;border:1px solid hsl(var(--border));border-radius:8px;margin-bottom:16px">';
        echo '<div style="font-weight:700;font-size:16px;margin-bottom:12px">Criar Nova Função</div>';
        
        echo '<div style="display:grid;gap:12px">';
        echo '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">';
        echo '<label>Nome da Função *<input name="name" placeholder="ex: Financeiro"></label>';
        echo '<label>Slug (identificador) *<input name="slug" placeholder="ex: financeiro" pattern="[a-z0-9_-]+" title="Apenas letras minúsculas, números, hífen e underscore"></label>';
        echo '</div>';
        echo '<label>Descrição (opcional)<textarea name="description" rows="2" placeholder="Descrição da função"></textarea></label>';
        echo '<div style="display:flex;gap:10px;justify-content:flex-end">';
        echo '<button class="btn btnPrimary" type="submit" formaction="/roles_create_post.php">Criar Função</button>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        
        // Listagem de funções
        echo '<div style="padding:16px;border:1px solid hsl(var(--border));border-radius:8px">';
        echo '<div style="font-weight:700;font-size:16px;margin-bottom:12px">Funções Cadastradas</div>';
        
        if (count($rowsRoles) > 0) {
            echo '<div style="overflow:auto">';
            echo '<table style="width:100%;border-collapse:collapse">';
            echo '<thead><tr style="background:hsl(var(--muted));border-bottom:2px solid hsl(var(--border))">';
            echo '<th style="padding:12px;text-align:left">ID</th>';
            echo '<th style="padding:12px;text-align:left">Nome</th>';
            echo '<th style="padding:12px;text-align:left">Slug</th>';
            echo '<th style="padding:12px;text-align:left">Criado</th>';
            echo '<th style="padding:12px;text-align:right">Ações</th>';
            echo '</tr></thead><tbody>';
            
            foreach ($rowsRoles as $rRole) {
                echo '<tr style="border-bottom:1px solid hsl(var(--border))">';
                echo '<td style="padding:12px">' . (int)$rRole['id'] . '</td>';
                echo '<td style="padding:12px;font-weight:700">' . h((string)$rRole['name']) . '</td>';
                echo '<td style="padding:12px"><code>' . h((string)$rRole['slug']) . '</code></td>';
                echo '<td style="padding:12px;font-size:13px">' . h((string)$rRole['created_at']) . '</td>';
                echo '<td style="padding:12px;text-align:right">';
                echo '<div style="display:flex;gap:6px;justify-content:flex-end;flex-wrap:wrap">';
                echo '<a class="btn btnSmall" href="/roles_edit.php?id=' . (int)$rRole['id'] . '" target="_blank">Editar</a> ';
                echo '<a class="btn btnSmall btnPrimary" href="/roles_permissions_edit.php?id=' . (int)$rRole['id'] . '" target="_blank">Permissões</a> ';
                echo '<button class="btn btnSmall btnDanger" type="button" onclick="if(confirm(\'Excluir função ' . h((string)$rRole['name']) . '?\')){ var f=document.createElement(\'form\');f.method=\'post\';f.action=\'/roles_delete_post.php\';var i=document.createElement(\'input\');i.type=\'hidden\';i.name=\'id\';i.value=\'' . (int)$rRole['id'] . '\';f.appendChild(i);document.body.appendChild(f);f.submit(); }">Excluir</button>';
                echo '</div>';
                echo '</td>';
                echo '</tr>';
            }
            
            echo '</tbody></table>';
            echo '</div>';
        } else {
            echo '<div style="text-align:center;padding:40px;background:hsl(var(--muted));border-radius:8px">';
            echo '<div style="font-size:48px;margin-bottom:12px">👥</div>';
            echo '<div style="font-size:16px;font-weight:600;margin-bottom:8px">Nenhuma função encontrada</div>';
            echo '<div style="font-size:14px;color:hsl(var(--muted-foreground))">Crie uma nova função acima.</div>';
            echo '</div>';
        }
        
        echo '</div>';
        echo '</div>';
    } elseif ($sectionTitle === 'Jobs') {
        // Aba Jobs - Conteúdo completo
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle">Fila de Jobs de Integração</div>';
        
        echo '<div style="padding:16px;background:hsla(var(--primary)/.05);border:1px solid hsl(var(--primary));border-radius:8px;margin-bottom:16px">';
        echo '<div style="font-size:13px;color:hsl(var(--primary));line-height:1.6">';
        echo 'Fila para retentativas (até 3x) e reprocessamento manual.';
        echo '</div>';
        echo '</div>';
        
        $statusJobs = isset($_GET['status']) ? (string)$_GET['status'] : 'pending';
        $providerJobs = isset($_GET['provider']) ? trim((string)$_GET['provider']) : '';
        
        $allowedJobs = ['pending','running','success','error','dead',''];
        if (!in_array($statusJobs, $allowedJobs, true)) {
            $statusJobs = 'pending';
        }
        
        $sqlJobs = 'SELECT id, provider, action, status, attempts, max_attempts, next_run_at, last_run_at, last_error, created_at
                FROM integration_jobs
                WHERE 1=1';
        $paramsJobs = [];
        
        if ($statusJobs !== '') {
            $sqlJobs .= ' AND status = :s';
            $paramsJobs['s'] = $statusJobs;
        }
        
        if ($providerJobs !== '') {
            $sqlJobs .= ' AND provider LIKE :p';
            $paramsJobs['p'] = '%' . $providerJobs . '%';
        }
        
        $sqlJobs .= ' ORDER BY id DESC LIMIT 500';
        
        $stmtJobs = db()->prepare($sqlJobs);
        $stmtJobs->execute($paramsJobs);
        $rowsJobs = $stmtJobs->fetchAll();
        
        echo '<form method="get" action="/admin_settings.php" style="margin-bottom:16px;display:flex;gap:10px;flex-wrap:wrap">';
        echo '<select name="status" style="min-width:220px">';
        $labelsJobs = [
            '' => 'Todos',
            'pending' => 'pending',
            'running' => 'running',
            'success' => 'success',
            'error' => 'error',
            'dead' => 'dead',
        ];
        foreach ($labelsJobs as $kJobs => $labelJobs) {
            $selJobs = ($statusJobs === $kJobs) ? ' selected' : '';
            echo '<option value="' . h($kJobs) . '"' . $selJobs . '>' . h($labelJobs) . '</option>';
        }
        echo '</select>';
        echo '<input name="provider" value="' . h($providerJobs) . '" placeholder="Provider" style="flex:1;min-width:220px">';
        echo '<button class="btn" type="submit">Filtrar</button>';
        echo '</form>';
        
        if (count($rowsJobs) > 0) {
            echo '<div style="overflow:auto">';
            echo '<table style="width:100%;border-collapse:collapse">';
            echo '<thead><tr style="background:hsl(var(--muted));border-bottom:2px solid hsl(var(--border))">';
            echo '<th style="padding:12px;text-align:left">ID</th>';
            echo '<th style="padding:12px;text-align:left">Provider</th>';
            echo '<th style="padding:12px;text-align:left">Ação</th>';
            echo '<th style="padding:12px;text-align:left">Status</th>';
            echo '<th style="padding:12px;text-align:left">Tentativas</th>';
            echo '<th style="padding:12px;text-align:left">Próx. execução</th>';
            echo '<th style="padding:12px;text-align:left">Erro</th>';
            echo '<th style="padding:12px;text-align:right">Ações</th>';
            echo '</tr></thead><tbody>';
            
            foreach ($rowsJobs as $rJobs) {
                $statusColorJobs = $rJobs['status'] === 'success' ? '#10b981' : ($rJobs['status'] === 'error' || $rJobs['status'] === 'dead' ? '#ef4444' : ($rJobs['status'] === 'running' ? '#3b82f6' : '#f59e0b'));
                
                echo '<tr style="border-bottom:1px solid hsl(var(--border))">';
                echo '<td style="padding:12px">' . (int)$rJobs['id'] . '</td>';
                echo '<td style="padding:12px;font-weight:700">' . h((string)$rJobs['provider']) . '</td>';
                echo '<td style="padding:12px">' . h((string)$rJobs['action']) . '</td>';
                echo '<td style="padding:12px"><span style="padding:4px 8px;background:' . $statusColorJobs . ';color:white;border-radius:4px;font-size:12px;font-weight:600">' . h((string)$rJobs['status']) . '</span></td>';
                echo '<td style="padding:12px">' . h((string)$rJobs['attempts']) . '/' . h((string)$rJobs['max_attempts']) . '</td>';
                echo '<td style="padding:12px;font-size:13px">' . h((string)($rJobs['next_run_at'] ?? '')) . '</td>';
                echo '<td style="padding:12px;font-size:12px;max-width:200px;overflow:hidden;text-overflow:ellipsis">' . h(mb_strimwidth((string)($rJobs['last_error'] ?? ''), 0, 80, '...')) . '</td>';
                echo '<td style="padding:12px;text-align:right">';
                echo '<a class="btn btnSmall" href="/integration_jobs_view.php?id=' . (int)$rJobs['id'] . '" target="_blank">Abrir</a> ';
                echo '<button class="btn btnSmall btnPrimary" type="button" onclick="var f=document.createElement(\'form\');f.method=\'post\';f.action=\'/integration_jobs_run_post.php\';var i=document.createElement(\'input\');i.type=\'hidden\';i.name=\'id\';i.value=\'' . (int)$rJobs['id'] . '\';f.appendChild(i);document.body.appendChild(f);f.submit();">Rodar</button>';
                echo '</td>';
                echo '</tr>';
            }
            
            echo '</tbody></table>';
            echo '</div>';
        } else {
            echo '<div style="text-align:center;padding:40px;background:hsl(var(--muted));border-radius:8px">';
            echo '<div style="font-size:48px;margin-bottom:12px">⏱️</div>';
            echo '<div style="font-size:16px;font-weight:600;margin-bottom:8px">Nenhum job encontrado</div>';
            echo '<div style="font-size:14px;color:hsl(var(--muted-foreground))">Altere o filtro para ver outros jobs.</div>';
            echo '</div>';
        }
        
        echo '</div>';
    } elseif ($sectionTitle === 'Ambiente / Banco') {
        // Qual banco esta instalação usa (admin_db_environment_post.php grava storage/db_environment.json).
        // Os campos usam form="dbEnvForm": o formulário fica fora do formulário principal.
        $envCfg = require __DIR__ . '/config/config.php';
        $envNow = (string)($envCfg['env'] ?? 'production');
        $envSource = (string)($envCfg['env_source'] ?? 'automatico');
        $envAuto = (string)($envCfg['env_auto'] ?? 'production');
        $envLabels = ['beta' => 'BETA', 'production' => 'PRODUÇÃO', 'local' => 'LOCAL'];
        $envColors = ['beta' => '#2563eb', 'production' => '#dc2626', 'local' => '#6b7280'];
        $chosen = $envSource === 'escolhido' ? $envNow : 'auto';
        $sourceText = [
            'escolhido' => 'escolhido nesta tela',
            'automatico' => 'detecção automática (pelo endereço ou pela branch do código)',
            'variavel' => 'variável de ambiente APP_ENV do servidor',
        ][$envSource] ?? $envSource;

        echo '<div class="formSection">';
        echo '<div class="formSectionTitle">Qual banco este sistema usa</div>';
        echo '<div style="padding:14px;border:2px solid ' . $envColors[$envNow] . ';border-radius:10px;margin-bottom:16px;line-height:1.7;font-size:14px;overflow-wrap:anywhere;word-break:break-word">';
        echo 'Agora: <strong style="color:' . $envColors[$envNow] . ';font-size:16px">' . h($envLabels[$envNow] ?? $envNow) . '</strong>'
            . ' · banco <code>' . h((string)($envCfg['db']['name'] ?? '')) . '</code>'
            . '<br><span style="color:hsl(var(--muted-foreground));font-size:13px">Definido por: ' . h($sourceText)
            . ' · endereço desta tela: <code>' . h((string)($_SERVER['HTTP_HOST'] ?? '')) . '</code>'
            . ' · a detecção automática daria: ' . h($envLabels[$envAuto] ?? $envAuto) . '</span>';
        echo '</div>';

        if ($envSource === 'variavel') {
            echo '<div class="alertError" style="margin-bottom:12px">O banco está fixado pela variável de ambiente <code>APP_ENV</code> no servidor. Enquanto ela existir, a escolha abaixo não vale.</div>';
        }
        $dis = $envSource === 'variavel' ? ' disabled' : '';
        $opts = [
            'auto' => ['Automático', 'Como sempre foi: endereço com "beta" ou "plesk.page" usa BETA; senão, a branch do código (main = PRODUÇÃO). Hoje daria <strong>' . h($envLabels[$envAuto] ?? $envAuto) . '</strong>.'],
            'beta' => ['BETA', 'Banco de testes (<code>multilife_beta</code>), em qualquer endereço desta instalação.'],
            'production' => ['PRODUÇÃO', 'Banco real (<code>multilife</code>), em qualquer endereço desta instalação.'],
        ];
        echo '<div style="display:grid;gap:10px;max-width:760px">';
        foreach ($opts as $val => [$title, $desc]) {
            echo '<label style="display:flex;gap:10px;align-items:flex-start;padding:10px 12px;border:1px solid hsl(var(--border));border-radius:8px;cursor:pointer;font-weight:400">'
                . '<input type="radio" form="dbEnvForm" name="db_environment" value="' . $val . '"' . ($chosen === $val ? ' checked' : '') . $dis
                . ' style="width:18px;height:18px;margin-top:2px;flex:0 0 auto">'
                . '<span><strong>' . h($title) . '</strong><span style="display:block;font-size:13px;color:hsl(var(--muted-foreground));line-height:1.5">' . $desc . '</span></span></label>';
        }
        echo '</div>';
        echo '<div style="margin-top:12px;font-size:13px;line-height:1.6;color:hsl(var(--muted-foreground));max-width:760px">'
            . 'Antes de trocar, o sistema testa se o banco escolhido abre. Depois da troca você é <strong>deslogado</strong> e entra de novo com um usuário desse banco. '
            . 'O serviço WhatsApp passa a usar o mesmo banco sozinho, em até 1 minuto. '
            . 'A escolha vale para <strong>todos os endereços que usam esta pasta do sistema neste servidor</strong>.</div>';
        echo '<div style="margin-top:12px"><button class="btn btnPrimary" type="submit" form="dbEnvForm"' . $dis . '>Usar este banco</button></div>';
        echo '</div>';
    } elseif ($sectionTitle === 'Logs Técnicos') {
        // Aba Logs Técnicos - Conteúdo completo
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle">Logs Técnicos de Integrações</div>';
        
        echo '<div style="padding:16px;background:hsla(var(--primary)/.05);border:1px solid hsl(var(--primary));border-radius:8px;margin-bottom:16px">';
        echo '<div style="font-size:13px;color:hsl(var(--primary));line-height:1.6">';
        echo 'Integrações (OpenAI/API do WhatsApp/ZapSign/SMTP/Webhooks). Tamanho da tabela, prazos de retenção e limpeza: <a href="/tech_logs_list.php" style="font-weight:700">Logs Técnicos › Tamanho e limpeza</a>.';
        echo '</div>';
        echo '</div>';
        
        $providerLogs = isset($_GET['provider']) ? trim((string)$_GET['provider']) : '';
        $statusLogs = isset($_GET['status']) ? (string)$_GET['status'] : '';
        
        if (!in_array($statusLogs, ['', 'success', 'error'], true)) {
            $statusLogs = '';
        }
        
        $sqlLogs = 'SELECT id, provider, action, status, http_status, error_message, attempts, created_at
                FROM integration_logs
                WHERE 1=1';
        $paramsLogs = [];
        
        if ($providerLogs !== '') {
            $sqlLogs .= ' AND provider LIKE :p';
            $paramsLogs['p'] = '%' . $providerLogs . '%';
        }
        
        if ($statusLogs !== '') {
            $sqlLogs .= ' AND status = :s';
            $paramsLogs['s'] = $statusLogs;
        }
        
        $sqlLogs .= ' ORDER BY id DESC LIMIT 500';
        
        $stmtLogs = db()->prepare($sqlLogs);
        $stmtLogs->execute($paramsLogs);
        $rowsLogs = $stmtLogs->fetchAll();
        
        echo '<form method="get" action="/admin_settings.php" style="margin-bottom:16px;display:flex;gap:10px;flex-wrap:wrap">';
        echo '<input name="provider" value="' . h($providerLogs) . '" placeholder="Provider" style="flex:1;min-width:220px">';
        echo '<select name="status" style="min-width:200px">';
        echo '<option value=""' . ($statusLogs === '' ? ' selected' : '') . '>Todos</option>';
        echo '<option value="success"' . ($statusLogs === 'success' ? ' selected' : '') . '>success</option>';
        echo '<option value="error"' . ($statusLogs === 'error' ? ' selected' : '') . '>error</option>';
        echo '</select>';
        echo '<button class="btn" type="submit">Filtrar</button>';
        echo '</form>';
        
        if (count($rowsLogs) > 0) {
            echo '<div style="overflow:auto">';
            echo '<table style="width:100%;border-collapse:collapse">';
            echo '<thead><tr style="background:hsl(var(--muted));border-bottom:2px solid hsl(var(--border))">';
            echo '<th style="padding:12px;text-align:left">ID</th>';
            echo '<th style="padding:12px;text-align:left">Provider</th>';
            echo '<th style="padding:12px;text-align:left">Ação</th>';
            echo '<th style="padding:12px;text-align:left">Status</th>';
            echo '<th style="padding:12px;text-align:left">HTTP</th>';
            echo '<th style="padding:12px;text-align:left">Tentativas</th>';
            echo '<th style="padding:12px;text-align:left">Erro</th>';
            echo '<th style="padding:12px;text-align:left">Quando</th>';
            echo '<th style="padding:12px;text-align:right">Ações</th>';
            echo '</tr></thead><tbody>';
            
            foreach ($rowsLogs as $rLogs) {
                $statusColorLogs = $rLogs['status'] === 'success' ? '#10b981' : '#ef4444';
                
                echo '<tr style="border-bottom:1px solid hsl(var(--border))">';
                echo '<td style="padding:12px">' . (int)$rLogs['id'] . '</td>';
                echo '<td style="padding:12px;font-weight:700">' . h((string)$rLogs['provider']) . '</td>';
                echo '<td style="padding:12px">' . h((string)$rLogs['action']) . '</td>';
                echo '<td style="padding:12px"><span style="padding:4px 8px;background:' . $statusColorLogs . ';color:white;border-radius:4px;font-size:12px;font-weight:600">' . h((string)$rLogs['status']) . '</span></td>';
                echo '<td style="padding:12px">' . h((string)($rLogs['http_status'] ?? '')) . '</td>';
                echo '<td style="padding:12px">' . h((string)$rLogs['attempts']) . '</td>';
                echo '<td style="padding:12px;font-size:12px;max-width:200px;overflow:hidden;text-overflow:ellipsis">' . h(mb_strimwidth((string)($rLogs['error_message'] ?? ''), 0, 80, '...')) . '</td>';
                echo '<td style="padding:12px;font-size:13px">' . h((string)$rLogs['created_at']) . '</td>';
                echo '<td style="padding:12px;text-align:right">';
                echo '<a class="btn btnSmall" href="/tech_logs_view.php?id=' . (int)$rLogs['id'] . '" target="_blank">Abrir</a>';
                echo '</td>';
                echo '</tr>';
            }
            
            echo '</tbody></table>';
            echo '</div>';
        } else {
            echo '<div style="text-align:center;padding:40px;background:hsl(var(--muted));border-radius:8px">';
            echo '<div style="font-size:48px;margin-bottom:12px">📋</div>';
            echo '<div style="font-size:16px;font-weight:600;margin-bottom:8px">Nenhum log encontrado</div>';
            echo '<div style="font-size:14px;color:hsl(var(--muted-foreground))">Altere o filtro para ver outros logs.</div>';
            echo '</div>';
        }
        
        echo '</div>';
    } elseif ($sectionTitle === 'Ajuda') {
        // Aba especial de Ajuda
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle">Como Funciona o Sistema</div>';
        echo '<div style="margin-top:12px">';
        
        $helpTopics = [
            '📋 1. CAPTAÇÃO DE DEMANDAS' => [
                '🎯 O QUE É' => 'Módulo responsável por receber, organizar e distribuir solicitações de atendimento para profissionais de saúde.',
                
                '📥 PASSO 1: Recebimento' => 'AÇÃO: E-mail chega na caixa configurada em SMTP Entrada. RESULTADO: Sistema cria automaticamente um card na coluna "Recebimento de E-mail" com status "aguardando_captacao". TESTE: Envie e-mail para o endereço configurado e verifique se aparece em Captação.',
                
                '👤 PASSO 2: Assumir Demanda' => 'AÇÃO: Captador acessa Captação → Demandas, clica no card e clica em "Assumir Demanda". RESULTADO: Campo assumed_by_user_id é preenchido com ID do captador, status muda para "em_captacao", card move para coluna "Em Captação". TESTE: Assuma uma demanda e verifique se seu nome aparece como responsável.',
                
                '📱 PASSO 3: Disparar para Grupos WhatsApp' => 'AÇÃO: No card da demanda, clicar em "Realizar Captação". RESULTADO: Sistema busca grupos WhatsApp compatíveis (mesma especialidade/região), gera token único (#CAP123-XXXXX), envia mensagem para cada grupo, cria registros em demand_dispatch_logs. TESTE: Verifique se mensagem chegou nos grupos WhatsApp com o token.',
                
                '💬 PASSO 4: Profissional Responde' => 'AÇÃO: Profissional responde no grupo WhatsApp citando o token. RESULTADO: Sistema registra em whatsapp_group_messages vinculado ao demand_id. TESTE: Responda no grupo e verifique se aparece na aba "Respostas" do card.',
                
                '✅ PASSO 5: Confirmar Admissão via Chat' => 'AÇÃO: Captador abre Chat, seleciona conversa com profissional, clica em "Confirmar Admissão", preenche dados do paciente. RESULTADO: Cria paciente em patients, cria atendimento em patient_assignments, cria agendamento em appointments, atualiza demand para status "admitido". TESTE: Confirme admissão e verifique se paciente foi criado.',
                
                '📊 STATUS POSSÍVEIS' => 'aguardando_captacao (inicial) → tratamento_manual (requer ação manual) → em_captacao (captador assumiu) → admitido (paciente confirmado) → concluido (atendimento finalizado) → cancelado (demanda cancelada).',
                
                '🔍 COMO VALIDAR' => 'Teste completo: 1) Envie e-mail → 2) Assuma demanda → 3) Dispare para grupos → 4) Responda no WhatsApp → 5) Confirme admissão → 6) Verifique se paciente e agendamento foram criados.'
            ],
            
            '💼 2. ATENDIMENTOS (PATIENT ASSIGNMENTS)' => [
                '🎯 O QUE É' => 'Módulo que gerencia todo o ciclo de vida de um atendimento, desde a admissão até o pagamento final.',
                
                '📝 PASSO 1: Criação do Atendimento' => 'AÇÃO: Ao confirmar admissão no chat, sistema cria automaticamente. RESULTADO: INSERT em patient_assignments com status "admitted", vincula paciente + profissional + especialidade + valores. TESTE: Confirme admissão e verifique registro em Faturamento.',
                
                '📄 PASSO 2: Upload de Documentos' => 'AÇÃO: Profissional acessa "Meus Atendimentos", clica no atendimento, faz upload de documentos obrigatórios. RESULTADO: Arquivos salvos em billing_document_requirements com status "uploaded". TESTE: Faça login como profissional e envie documentos.',
                
                '📤 PASSO 3: Solicitar Aprovação' => 'AÇÃO: Após enviar todos documentos, profissional clica em "Solicitar Aprovação Financeira". RESULTADO: Status muda para "awaiting_financial_approval", notificação enviada para equipe financeira. TESTE: Solicite aprovação e verifique se aparece na aba "Aguardando Aprovação".',
                
                '💰 PASSO 4: Aprovação Financeira' => 'AÇÃO: Equipe financeira acessa Faturamento → Aguardando Aprovação, revisa documentos, preenche valores, clica em "Aprovar". RESULTADO: Cria billing_invoices, cria 2 financial_entries (receita + despesa), atualiza patient_assignment para "approved", registra em patient_prontuario_entries. TESTE: Aprove atendimento e verifique se fatura foi criada.',
                
                '✔️ PASSO 5: Conclusão' => 'AÇÃO: Após sessões realizadas, clicar em "Finalizar Atendimento". RESULTADO: Status muda para "completed", atualiza billing_invoices, marca financial_entries como "paid", atualiza demand vinculada para "concluido". TESTE: Finalize atendimento e verifique se tudo foi atualizado.',
                
                '📊 STATUS POSSÍVEIS' => 'admitted (inicial) → awaiting_financial_approval (aguardando) → approved (aprovado) → completed (concluído) → paid (pago) → cancelled (cancelado).',
                
                '🔍 COMO VALIDAR' => 'Teste completo: 1) Crie atendimento → 2) Envie documentos → 3) Solicite aprovação → 4) Aprove financeiramente → 5) Finalize → 6) Verifique se status = completed e valores foram lançados.'
            ],
            
            '💵 3. FINANCEIRO' => [
                '🎯 O QUE É' => 'Módulo de gestão financeira com receitas, despesas, contas a pagar/receber e dashboard de indicadores.',
                
                '📊 Dashboard Financeiro' => 'AÇÃO: Acessar Finance → Dashboard. RESULTADO: Exibe faturamento total, custos, margem operacional, lucro líquido, crescimento vs período anterior, gráficos por especialidade/operadora. TESTE: Acesse e verifique se valores batem com atendimentos aprovados.',
                
                '💰 Contas a Receber' => 'AÇÃO: Acessar Finance → Contas a Receber. RESULTADO: Lista todos financial_entries com entry_type="income" e status="pending". TESTE: Crie lançamento de receita e verifique se aparece na lista.',
                
                '💸 Contas a Pagar' => 'AÇÃO: Acessar Finance → Contas a Pagar. RESULTADO: Lista todos financial_entries com entry_type="expense" e status="pending". TESTE: Crie lançamento de despesa e verifique se aparece na lista.',
                
                '➕ Criar Lançamento' => 'AÇÃO: Clicar em "Novo Lançamento", preencher tipo (receita/despesa), valor, data, categoria, descrição. RESULTADO: INSERT em financial_entries. TESTE: Crie lançamento e verifique se aparece no dashboard.',
                
                '✅ Marcar como Pago' => 'AÇÃO: Na lista de contas, clicar em "Marcar como Pago". RESULTADO: UPDATE financial_entries SET status="paid". TESTE: Marque como pago e verifique se saiu da lista de pendentes.',
                
                '🔍 COMO VALIDAR' => 'Teste completo: 1) Aprove atendimento → 2) Verifique se receita apareceu em Contas a Receber → 3) Verifique se despesa apareceu em Contas a Pagar → 4) Marque como pago → 5) Verifique dashboard atualizado.'
            ],
            
            '💬 4. CHAT E WHATSAPP' => [
                '🎯 O QUE É' => 'Sistema de comunicação integrado com WhatsApp via API do WhatsApp para envio/recebimento de mensagens.',
                
                '📱 Enviar Mensagem Texto' => 'AÇÃO: Acessar Chat, selecionar conversa, digitar mensagem, clicar em Enviar. RESULTADO: POST para API do WhatsApp /message/sendText, salva em chat_messages com from_me=1. TESTE: Envie mensagem e verifique se chegou no WhatsApp.',
                
                '📎 Enviar Mídia' => 'AÇÃO: Clicar em ícone de anexo, selecionar arquivo (imagem/áudio/vídeo/PDF), enviar. RESULTADO: Upload para servidor, POST para API do WhatsApp /message/sendMedia, salva em chat_messages. TESTE: Envie imagem e verifique se chegou.',
                
                '📥 Receber Mensagens' => 'AÇÃO: Webhook configurado em API do WhatsApp aponta para /chat_webhook.php. RESULTADO: Ao receber mensagem, API do WhatsApp envia POST para webhook, sistema salva em chat_messages com from_me=0. TESTE: Envie mensagem do WhatsApp e verifique se aparece no chat.',
                
                '👥 Criar Grupo WhatsApp' => 'AÇÃO: Acessar Configurações → API do WhatsApp → Gerenciar Grupos → Criar Grupo, preencher especialidade/UF/cidade. RESULTADO: POST para API do WhatsApp /group/create, salva em whatsapp_groups. TESTE: Crie grupo e verifique se foi criado no WhatsApp.',
                
                '🔗 Vincular Contato' => 'AÇÃO: No chat, clicar em "Vincular Contato", selecionar tipo (paciente/profissional) e ID. RESULTADO: UPDATE chat_messages SET contact_kind e contact_ref_id. TESTE: Vincule contato e verifique se nome aparece no chat.',
                
                '🔍 COMO VALIDAR' => 'Teste completo: 1) Configure API do WhatsApp → 2) Conecte instância via QR Code → 3) Envie mensagem texto → 4) Envie mídia → 5) Responda do WhatsApp → 6) Verifique se apareceu no chat.'
            ],
            
            '👨‍⚕️ 5. GESTÃO DE PROFISSIONAIS' => [
                '🎯 O QUE É' => 'Módulo completo de recrutamento, onboarding, documentação e gestão de profissionais de saúde.',
                
                '📝 PASSO 1: Candidatura Pública' => 'AÇÃO: Profissional acessa /public/apply_professional.php, preenche formulário. RESULTADO: INSERT em professional_applications com status="pending". TESTE: Acesse link público e preencha candidatura.',
                
                '👀 PASSO 2: Análise' => 'AÇÃO: Admin acessa Candidaturas, visualiza dados, pode: Aprovar / Reprovar / Solicitar Complemento. RESULTADO: UPDATE professional_applications SET status. TESTE: Aprove candidatura e verifique se profissional foi criado.',
                
                '✅ PASSO 3: Aprovação e Onboarding' => 'AÇÃO: Ao aprovar, sistema cria usuário automaticamente. RESULTADO: INSERT em users, INSERT em user_roles (role=profissional), envia e-mail/WhatsApp com login e senha. TESTE: Aprove e verifique se e-mail foi enviado.',
                
                '📄 PASSO 4: Upload de Documentos' => 'AÇÃO: Profissional faz login, acessa "Meus Documentos", faz upload de RG, CPF, certificados, etc. RESULTADO: Arquivos salvos em professional_documents. TESTE: Faça login como profissional e envie documentos.',
                
                '🔍 PASSO 5: Revisão de Documentos' => 'AÇÃO: Admin acessa Profissionais → Documentos para Revisão, aprova ou rejeita cada documento. RESULTADO: UPDATE professional_documents SET status="approved" ou "rejected". TESTE: Revise documentos e aprove.',
                
                '🟢 PASSO 6: Profissional Ativo' => 'AÇÃO: Com todos documentos aprovados, profissional fica apto. RESULTADO: Aparece em listas de seleção para atendimentos. TESTE: Verifique se profissional aparece ao criar atendimento.',
                
                '🔍 COMO VALIDAR' => 'Teste completo: 1) Preencha candidatura → 2) Aprove no admin → 3) Faça login como profissional → 4) Envie documentos → 5) Aprove documentos → 6) Verifique se está ativo.'
            ],
            
            '🏥 6. GESTÃO DE PACIENTES' => [
                '🎯 O QUE É' => 'Cadastro completo de pacientes com dados pessoais, saúde, vínculos com profissionais e prontuário.',
                
                '➕ Criar Paciente' => 'AÇÃO: Acessar Pacientes → Novo Paciente, preencher dados pessoais, saúde, contato, endereço. RESULTADO: INSERT em patients. TESTE: Cadastre paciente e verifique se aparece na lista.',
                
                '🔗 Vincular Profissional' => 'AÇÃO: No perfil do paciente, clicar em "Vínculos", adicionar profissional + especialidade. RESULTADO: INSERT em patient_assignments. TESTE: Vincule profissional e verifique se aparece em "Meus Pacientes" do profissional.',
                
                '📋 Prontuário' => 'AÇÃO: No perfil do paciente, acessar aba "Prontuário". RESULTADO: Exibe todos registros de patient_prontuario_entries (consultas, procedimentos, observações). TESTE: Adicione entrada no prontuário e verifique se aparece.',
                
                '📄 Documentos' => 'AÇÃO: No perfil do paciente, acessar aba "Documentos", fazer upload. RESULTADO: Arquivos salvos em patient_documents. TESTE: Envie documento e verifique se aparece na lista.',
                
                '📊 Histórico' => 'AÇÃO: Visualizar todas interações do paciente. RESULTADO: Exibe atendimentos, agendamentos, mensagens, documentos. TESTE: Verifique se histórico está completo.',
                
                '🔍 COMO VALIDAR' => 'Teste completo: 1) Cadastre paciente → 2) Vincule a profissional → 3) Crie atendimento → 4) Adicione entrada no prontuário → 5) Envie documento → 6) Verifique histórico completo.'
            ],
            
            '👥 7. RH - RECURSOS HUMANOS' => [
                '🎯 O QUE É' => 'Gestão completa de funcionários internos (não profissionais de saúde), com contratos, benefícios, folha de pagamento.',
                
                '➕ Cadastrar Funcionário' => 'AÇÃO: Acessar RH → Novo Funcionário, preencher dados pessoais, cargo, departamento, salário. RESULTADO: INSERT em hr_employees. TESTE: Cadastre funcionário e verifique se aparece no dashboard RH.',
                
                '📄 Gerar Contrato (ZapSign)' => 'AÇÃO: No perfil do funcionário, clicar em "Gerar Contrato", selecionar template (CLT/PJ/Estágio). RESULTADO: POST para ZapSign API, cria documento, envia para assinatura. TESTE: Gere contrato e verifique se e-mail foi enviado.',
                
                '💰 Folha de Pagamento' => 'AÇÃO: Acessar RH → Folha de Pagamento, selecionar mês, gerar. RESULTADO: Cria hr_payroll_entries para cada funcionário ativo. TESTE: Gere folha e verifique se valores estão corretos.',
                
                '🎁 Benefícios' => 'AÇÃO: No perfil do funcionário, adicionar benefícios (VT, VR, plano de saúde). RESULTADO: INSERT em hr_employee_benefits. TESTE: Adicione benefício e verifique se aparece na folha.',
                
                '📊 Relatórios' => 'AÇÃO: Acessar RH → Relatórios, selecionar tipo (aniversariantes, férias, admissões). RESULTADO: Gera relatório em PDF/Excel. TESTE: Gere relatório e verifique dados.',
                
                '🔍 COMO VALIDAR' => 'Teste completo: 1) Cadastre funcionário → 2) Gere contrato → 3) Funcionário assina → 4) Adicione benefícios → 5) Gere folha de pagamento → 6) Verifique relatórios.'
            ],
            
            '📅 8. AGENDAMENTOS' => [
                '🎯 O QUE É' => 'Gestão de consultas e sessões agendadas entre pacientes e profissionais.',
                
                '➕ Criar Agendamento' => 'AÇÃO: Acessar Agendamentos → Novo, selecionar paciente, profissional, especialidade, data/hora, recorrência. RESULTADO: INSERT em appointments. TESTE: Crie agendamento e verifique se aparece na lista.',
                
                '🔁 Recorrência' => 'AÇÃO: Ao criar, selecionar tipo (single/weekly/monthly/custom), definir regra. RESULTADO: Sistema cria múltiplos appointments baseado na regra. TESTE: Crie agendamento semanal e verifique se criou todas sessões.',
                
                '✅ Marcar como Realizado' => 'AÇÃO: Na lista, clicar em "Marcar como Realizado". RESULTADO: UPDATE appointments SET status="realizado". TESTE: Marque como realizado e verifique se status mudou.',
                
                '❌ Cancelar' => 'AÇÃO: Clicar em "Cancelar Agendamento", informar motivo. RESULTADO: UPDATE appointments SET status="cancelado", cancellation_reason. TESTE: Cancele e verifique se motivo foi salvo.',
                
                '📧 Notificações' => 'AÇÃO: Sistema envia e-mail/WhatsApp automático para paciente e profissional. RESULTADO: Usa templates configurados em admin_settings. TESTE: Crie agendamento e verifique se notificações foram enviadas.',
                
                '🔍 COMO VALIDAR' => 'Teste completo: 1) Crie agendamento → 2) Verifique notificações → 3) Marque como realizado → 4) Verifique se aparece no histórico do paciente.'
            ],
            
            '🔧 9. INTEGRAÇÕES' => [
                '🎯 O QUE É' => 'Conexões com serviços externos: API do WhatsApp (WhatsApp), OpenAI (IA), ZapSign (Assinatura Digital).',
                
                '📱 API do WhatsApp (WhatsApp)' => 'CONFIGURAR: Admin → Configurações → API do WhatsApp, preencher Base URL, API Key, Instance. TESTAR: Admin → API do WhatsApp → Console, enviar mensagem de teste. VALIDAR: Mensagem deve chegar no WhatsApp.',
                
                '🤖 OpenAI (Inteligência Artificial)' => 'CONFIGURAR: Admin → Configurações → OpenAI, preencher API Key, Model, Prompt. TESTAR: Admin → OpenAI → Console, enviar texto para processar. VALIDAR: Deve retornar resposta da IA.',
                
                '✍️ ZapSign (Assinatura Digital)' => 'CONFIGURAR: Admin → Configurações → ZapSign → Configurar, preencher Token, criar templates. TESTAR: RH → Funcionário → Gerar Contrato. VALIDAR: E-mail de assinatura deve ser enviado.',
                
                '📧 SMTP (E-mail)' => 'CONFIGURAR: Admin → Configurações → SMTP Entrada/Saída, preencher host, porta, usuário, senha. TESTAR: Enviar e-mail de teste. VALIDAR: E-mail deve chegar na caixa.',
                
                '🔍 COMO VALIDAR' => 'Teste completo: 1) Configure cada integração → 2) Teste no console → 3) Use em fluxo real → 4) Verifique logs de erro.'
            ],
            
            '✅ 10. TESTES COMPLETOS PONTA A PONTA' => [
                '🧪 TESTE 1: Fluxo Completo de Captação' => '1) Envie e-mail para caixa de demandas → 2) Verifique se card foi criado → 3) Assuma demanda → 4) Dispare para grupos WhatsApp → 5) Responda no grupo → 6) Confirme admissão → 7) Verifique se paciente, atendimento e agendamento foram criados. RESULTADO ESPERADO: Tudo criado automaticamente.',
                
                '🧪 TESTE 2: Fluxo Completo de Atendimento' => '1) Crie atendimento → 2) Faça login como profissional → 3) Envie documentos → 4) Solicite aprovação → 5) Faça login como admin → 6) Aprove financeiramente → 7) Finalize atendimento → 8) Verifique se valores foram lançados no financeiro. RESULTADO ESPERADO: Status = completed, fatura criada.',
                
                '🧪 TESTE 3: Fluxo Completo de Profissional' => '1) Acesse link público de candidatura → 2) Preencha formulário → 3) Aprove no admin → 4) Verifique e-mail de boas-vindas → 5) Faça login como profissional → 6) Envie documentos → 7) Aprove documentos → 8) Verifique se profissional está ativo. RESULTADO ESPERADO: Profissional apto para receber demandas.',
                
                '🧪 TESTE 4: Fluxo Completo de Chat' => '1) Configure API do WhatsApp → 2) Conecte via QR Code → 3) Envie mensagem texto → 4) Envie imagem → 5) Responda do WhatsApp → 6) Verifique se mensagens aparecem no chat → 7) Vincule contato. RESULTADO ESPERADO: Chat sincronizado.',
                
                '🧪 TESTE 5: Fluxo Completo Financeiro' => '1) Aprove 3 atendimentos → 2) Verifique dashboard financeiro → 3) Acesse contas a receber → 4) Marque 1 como pago → 5) Acesse contas a pagar → 6) Marque 1 como pago → 7) Verifique se dashboard atualizou. RESULTADO ESPERADO: Valores corretos.',
                
                '🧪 TESTE 6: Fluxo Completo de RH' => '1) Cadastre funcionário → 2) Configure ZapSign → 3) Gere contrato → 4) Assine contrato → 5) Adicione benefícios → 6) Gere folha de pagamento → 7) Verifique se valores estão corretos. RESULTADO ESPERADO: Folha gerada com benefícios.',
                
                '📊 CHECKLIST DE VALIDAÇÃO FINAL' => 'Todos os testes acima devem passar sem erros. Se algum falhar, verifique: 1) Configurações corretas 2) Permissões de usuário 3) Integrações ativas 4) Logs de erro 5) Banco de dados atualizado.'
            ]
        ];
        
        echo '<style>';
        echo '.accordion{border:1px solid hsl(var(--border));border-radius:8px;margin-bottom:12px;overflow:hidden}';
        echo '.accordionHeader{padding:14px 16px;background:hsl(var(--card));cursor:pointer;font-weight:600;display:flex;align-items:center;justify-content:space-between;transition:background .15s ease}';
        echo '.accordionHeader:hover{background:hsl(var(--accent))}';
        echo '.accordionHeader.isOpen{background:hsla(var(--primary)/.08)}';
        echo '.accordionIcon{transition:transform .2s ease;font-size:18px;color:hsl(var(--muted-foreground))}';
        echo '.accordionHeader.isOpen .accordionIcon{transform:rotate(180deg)}';
        echo '.accordionContent{display:none;padding:16px;background:hsl(var(--card));border-top:1px solid hsl(var(--border))}';
        echo '.accordionContent.isOpen{display:block}';
        echo '.helpStep{padding:10px 0;border-bottom:1px solid hsl(var(--border))}';
        echo '.helpStep:last-child{border-bottom:none}';
        echo '.helpStepTitle{font-weight:600;margin-bottom:6px;color:hsl(var(--foreground))}';
        echo '.helpStepDesc{color:hsl(var(--muted-foreground));font-size:14px;line-height:1.6}';
        echo '</style>';
        
        foreach ($helpTopics as $topic => $steps) {
            echo '<div class="accordion">';
            echo '<div class="accordionHeader" onclick="toggleAccordion(this)">';
            echo '<span>' . h($topic) . '</span>';
            echo '<span class="accordionIcon">▼</span>';
            echo '</div>';
            echo '<div class="accordionContent">';
            foreach ($steps as $stepTitle => $stepDesc) {
                echo '<div class="helpStep">';
                echo '<div class="helpStepTitle">' . h($stepTitle) . '</div>';
                echo '<div class="helpStepDesc">' . h($stepDesc) . '</div>';
                echo '</div>';
            }
            echo '</div>';
            echo '</div>';
        }
        
        echo '</div>';
        echo '</div>';
    } elseif ($sectionTitle === 'ZapSign') {
        // Incluir conteúdo completo de configuração e console ZapSign
        
        // Buscar configuração atual
        $stmtZapConfig = db()->query('SELECT * FROM zapsign_config LIMIT 1');
        $zapConfig = $stmtZapConfig->fetch();
        
        if (!$zapConfig) {
            db()->exec("INSERT INTO zapsign_config (api_token, sandbox_mode) VALUES ('', 1)");
            $zapConfig = db()->query('SELECT * FROM zapsign_config LIMIT 1')->fetch();
        }
        
        // Buscar templates
        $zapTemplates = db()->query('SELECT * FROM zapsign_contract_templates ORDER BY name ASC')->fetchAll();
        
        // Seção 1: Configuração da API
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle">🔑 Configuração da API ZapSign</div>';
        
        echo '<div id="zapsignConfigForm" style="display:grid;gap:16px;max-width:800px">';
        
        echo '<div style="padding:16px;background:hsl(var(--muted));border-radius:8px">';
        echo '<h3 style="font-size:16px;font-weight:700;margin-bottom:12px">Credenciais da API</h3>';
        
        echo '<label>Token da API ZapSign *<input id="zap_api_token" value="' . h((string)$zapConfig['api_token']) . '" placeholder="Cole aqui o token da API do ZapSign" style="font-family:monospace"></label>';
        
        echo '<div style="margin-top:12px">';
        echo '<label style="display:flex;align-items:center;gap:12px;cursor:pointer">';
        $checked = $zapConfig['sandbox_mode'] ? ' checked' : '';
        echo '<input type="checkbox" id="zap_sandbox_mode" value="1"' . $checked . ' style="width:18px;height:18px">';
        echo '<div>';
        echo '<div style="font-weight:600">Modo Sandbox (Teste)</div>';
        echo '<div style="font-size:13px;color:hsl(var(--muted-foreground));margin-top:2px">Ative para testar sem enviar documentos reais</div>';
        echo '</div>';
        echo '</label>';
        echo '</div>';
        
        echo '<div style="margin-top:16px;padding:12px;background:#fef3c7;border-left:4px solid #f59e0b;border-radius:4px">';
        echo '<div style="font-size:13px;color:#92400e">';
        echo '<strong>💡 Como obter o Token:</strong><br>';
        echo '1. Acesse <a href="https://app.zapsign.com.br" target="_blank" style="color:#b45309;text-decoration:underline">app.zapsign.com.br</a><br>';
        echo '2. Vá em Configurações → API<br>';
        echo '3. Copie o Token de API';
        echo '</div>';
        echo '</div>';
        
        echo '</div>';
        
        echo '<div style="padding:16px;background:hsl(var(--muted));border-radius:8px">';
        echo '<h3 style="font-size:16px;font-weight:700;margin-bottom:12px">🔔 Webhook (Recomendado)</h3>';
        
        $webhookUrl = 'https://' . $_SERVER['HTTP_HOST'] . '/zapsign_webhook.php';
        echo '<label>URL do Webhook<input value="' . h($webhookUrl) . '" readonly style="font-family:monospace;background:#f0f0f0"></label>';
        
        echo '<div style="margin-top:12px;padding:12px;background:#dbeafe;border-left:4px solid #3b82f6;border-radius:4px">';
        echo '<div style="font-size:13px;color:#1e40af;line-height:1.6">';
        echo '<strong>🔄 Acompanhamento Automático:</strong><br>';
        echo '• O sistema receberá notificações automáticas do ZapSign<br>';
        echo '• Status dos contratos será atualizado em tempo real<br>';
        echo '• Você será notificado quando um contrato for assinado<br>';
        echo '• Histórico do funcionário será atualizado automaticamente';
        echo '</div>';
        echo '</div>';
        
        echo '</div>';
        
        echo '<div style="display:flex;gap:10px;justify-content:flex-end">';
        echo '<button class="btn btnPrimary" type="button" onclick="submitZapSignConfig()">💾 Salvar Configurações</button>';
        echo '</div>';
        
        echo '</div>';
        echo '</div>';
        
        // Seção 2: Templates de Contratos
        echo '<div class="formSection" style="margin-top:20px">';
        echo '<div class="formSectionTitle">📄 Templates de Contratos</div>';
        
        echo '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">';
        echo '<div style="color:hsl(var(--muted-foreground));font-size:14px">Gerencie os modelos de contratos para cada tipo de vínculo.</div>';
        echo '<button class="btn btnPrimary" onclick="showZapTemplateModal(0)">+ Novo Template</button>';
        echo '</div>';
        
        if (count($zapTemplates) > 0) {
            echo '<div style="display:grid;gap:12px">';
            
            foreach ($zapTemplates as $tpl) {
                $typeLabels = [
                    'clt' => 'CLT',
                    'pj' => 'PJ',
                    'estagio' => 'Estágio',
                    'temporario' => 'Temporário',
                    'autonomo' => 'Autônomo',
                    'outro' => 'Outro'
                ];
                $typeLabel = $typeLabels[$tpl['template_type']] ?? $tpl['template_type'];
                
                $statusBadge = $tpl['is_active'] 
                    ? '<span style="padding:4px 10px;background:#10b981;color:#fff;border-radius:4px;font-size:12px;font-weight:600">ATIVO</span>'
                    : '<span style="padding:4px 10px;background:#6b7280;color:#fff;border-radius:4px;font-size:12px;font-weight:600">INATIVO</span>';
                
                echo '<div style="padding:16px;border:1px solid hsl(var(--border));border-radius:8px">';
                echo '<div style="display:flex;justify-content:space-between;align-items:start;gap:16px">';
                echo '<div style="flex:1">';
                echo '<div style="display:flex;align-items:center;gap:12px;margin-bottom:8px">';
                echo '<div style="font-weight:700;font-size:16px">' . h((string)$tpl['name']) . '</div>';
                echo '<span style="padding:2px 8px;background:hsl(var(--primary));color:#fff;border-radius:4px;font-size:11px;font-weight:600">' . $typeLabel . '</span>';
                echo $statusBadge;
                echo '</div>';
                
                if (!empty($tpl['description'])) {
                    echo '<div style="color:hsl(var(--muted-foreground));font-size:14px;margin-bottom:8px">' . h((string)$tpl['description']) . '</div>';
                }
                
                if (!empty($tpl['zapsign_template_token'])) {
                    echo '<div style="font-size:12px;color:hsl(var(--muted-foreground));font-family:monospace">Token: ' . h((string)$tpl['zapsign_template_token']) . '</div>';
                }
                
                echo '</div>';
                echo '<div style="display:flex;gap:8px">';
                echo '<button class="btn btnSmall" onclick="showZapTemplateModal(' . (int)$tpl['id'] . ')">Editar</button>';
                echo '<form method="post" action="/zapsign_template_delete_post.php" style="display:inline" onsubmit="return confirm(\'Excluir este template?\')"><input type="hidden" name="template_id" value="' . (int)$tpl['id'] . '"><button class="btn btnSmall btnDanger" type="submit" formaction="/zapsign_template_delete_post.php">Excluir</button></form>';
                echo '</div>';
                echo '</div>';
                echo '</div>';
            }
            
            echo '</div>';
        } else {
            echo '<div style="text-align:center;padding:40px;background:hsl(var(--muted));border-radius:12px">';
            echo '<div style="font-size:48px;margin-bottom:12px">📄</div>';
            echo '<div style="font-size:16px;font-weight:600;margin-bottom:8px">Nenhum template cadastrado</div>';
            echo '<div style="font-size:14px;color:hsl(var(--muted-foreground))">Adicione templates de contratos para cada tipo de vínculo.</div>';
            echo '</div>';
        }
        
        echo '</div>';
        
        // Seção 3: Console ZapSign
        echo '<div class="formSection" style="margin-top:20px">';
        echo '<div class="formSectionTitle">🔧 Console ZapSign</div>';
        
        echo '<div style="padding:16px;background:hsla(var(--primary)/.05);border:1px solid hsl(var(--primary));border-radius:8px;margin-bottom:16px">';
        echo '<div style="font-size:13px;color:hsl(var(--primary));line-height:1.6">';
        echo 'Criar e detalhar documentos diretamente via API. Toda chamada gera log em Logs TI (provider=zapsign).';
        echo '</div>';
        echo '</div>';
        
        // Criar documento
        echo '<div style="padding:16px;border:1px solid hsl(var(--border));border-radius:8px;margin-bottom:16px">';
        echo '<div style="font-weight:700;font-size:16px;margin-bottom:12px">Criar Documento (POST /api/v1/docs/)</div>';
        
        echo '<div id="zapsignCreateDocForm" style="display:grid;gap:12px">';
        
        echo '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">';
        echo '<label>Nome *<input id="zap_doc_name" maxlength="255" placeholder="Contrato"></label>';
        echo '<label>Lang<input id="zap_doc_lang" value="pt-br" placeholder="pt-br"></label>';
        echo '</div>';
        
        echo '<div style="font-weight:600;margin-top:8px">Arquivo</div>';
        echo '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">';
        echo '<label>url_pdf (opcional)<input id="zap_doc_url_pdf" placeholder="https://...pdf"></label>';
        echo '<label>url_docx (opcional)<input id="zap_doc_url_docx" placeholder="https://...docx"></label>';
        echo '</div>';
        echo '<label>markdown_text (opcional)<textarea id="zap_doc_markdown" rows="4" placeholder="# Título\n\nConteúdo..."></textarea></label>';
        
        echo '<div style="font-weight:600;margin-top:8px">Signatários (mínimo 1)</div>';
        echo '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">';
        echo '<label>Signer 1 - Nome *<input id="zap_doc_signer1_name" placeholder="Fulano"></label>';
        echo '<label>Signer 1 - E-mail *<input type="email" id="zap_doc_signer1_email" placeholder="fulano@email.com"></label>';
        echo '<label>Signer 2 - Nome (opcional)<input id="zap_doc_signer2_name" placeholder="Ciclano"></label>';
        echo '<label>Signer 2 - E-mail (opcional)<input type="email" id="zap_doc_signer2_email" placeholder="ciclano@email.com"></label>';
        echo '</div>';
        
        echo '<label style="display:flex;align-items:center;gap:10px;padding:12px">';
        echo '<input type="checkbox" id="zap_doc_disable_emails" value="1"> Desabilitar e-mails automáticos do ZapSign';
        echo '</label>';
        
        echo '<div style="display:flex;gap:10px;justify-content:flex-end">';
        echo '<button class="btn btnPrimary" type="button" onclick="submitZapSignCreateDoc()">Criar Documento</button>';
        echo '</div>';
        
        echo '</div>';
        echo '</div>';
        
        // Detalhar documento
        echo '<div style="padding:16px;border:1px solid hsl(var(--border));border-radius:8px">';
        echo '<div style="font-weight:700;font-size:16px;margin-bottom:12px">Detalhar Documento (GET /api/v1/docs/{doc_token}/)</div>';
        
        echo '<div style="display:flex;gap:10px;flex-wrap:wrap">';
        echo '<input id="zap_doc_token_detail" placeholder="doc_token" style="flex:1;min-width:280px">';
        echo '<button class="btn" type="button" onclick="submitZapSignDetailDoc()">Detalhar</button>';
        echo '</div>';
        
        echo '</div>';
        
        echo '</div>';
        
        // Modal para criar/editar template
        echo '<div id="zapTemplateModal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.5);z-index:1000;align-items:center;justify-content:center">';
        echo '<div class="card" style="max-width:700px;width:90%;max-height:90vh;overflow-y:auto">';
        echo '<h3 style="font-size:20px;font-weight:700;margin-bottom:16px" id="zapTemplateModalTitle">Novo Template</h3>';
        
        echo '<form method="post" action="/zapsign_template_save_post.php" enctype="multipart/form-data" style="display:grid;gap:12px" id="zapTemplateForm" target="_self">';
        echo '<input type="hidden" name="template_id" id="zapTemplateId" value="0">';
        
        echo '<label>Nome do Template *<input name="name" id="zapTemplateName" maxlength="160" placeholder="Ex: Contrato CLT Padrão"></label>';
        
        echo '<label>Tipo de Contrato *<select name="template_type" id="zapTemplateType">';
        echo '<option value="">Selecione...</option>';
        echo '<option value="clt">CLT</option>';
        echo '<option value="pj">PJ (Pessoa Jurídica)</option>';
        echo '<option value="estagio">Estágio</option>';
        echo '<option value="temporario">Temporário</option>';
        echo '<option value="autonomo">Autônomo</option>';
        echo '<option value="outro">Outro</option>';
        echo '</select></label>';
        
        echo '<label>Descrição<textarea name="description" id="zapTemplateDescription" rows="3" placeholder="Descreva quando usar este template"></textarea></label>';
        
        echo '<label>Token do Template ZapSign (Opcional)<input name="zapsign_template_token" id="zapTemplateToken" maxlength="255" placeholder="Cole o token do template criado no ZapSign" style="font-family:monospace"></label>';
        
        echo '<label>Upload de PDF (Opcional)<input type="file" name="pdf_file" accept=".pdf"></label>';
        
        echo '<label style="display:flex;align-items:center;gap:12px;cursor:pointer">';
        echo '<input type="checkbox" name="is_active" id="zapTemplateIsActive" value="1" checked style="width:18px;height:18px">';
        echo '<span>Template Ativo</span>';
        echo '</label>';
        
        echo '<div style="display:flex;gap:10px;justify-content:flex-end;margin-top:8px">';
        echo '<button type="button" class="btn" onclick="closeZapTemplateModal()">Cancelar</button>';
        echo '<button type="submit" class="btn btnPrimary" formaction="/zapsign_template_save_post.php">Salvar Template</button>';
        echo '</div>';
        
        echo '</form>';
        echo '</div>';
        echo '</div>';
        
        echo '<script>';
        echo 'const zapTemplatesData = ' . json_encode($zapTemplates) . ';';
        echo 'function showZapTemplateModal(id) {';
        echo '  const modal = document.getElementById("zapTemplateModal");';
        echo '  const title = document.getElementById("zapTemplateModalTitle");';
        echo '  if (id === 0) {';
        echo '    title.textContent = "Novo Template";';
        echo '    document.getElementById("zapTemplateId").value = "0";';
        echo '    document.getElementById("zapTemplateName").value = "";';
        echo '    document.getElementById("zapTemplateType").value = "";';
        echo '    document.getElementById("zapTemplateDescription").value = "";';
        echo '    document.getElementById("zapTemplateToken").value = "";';
        echo '    document.getElementById("zapTemplateIsActive").checked = true;';
        echo '  } else {';
        echo '    const tpl = zapTemplatesData.find(t => t.id == id);';
        echo '    if (tpl) {';
        echo '      title.textContent = "Editar Template";';
        echo '      document.getElementById("zapTemplateId").value = tpl.id;';
        echo '      document.getElementById("zapTemplateName").value = tpl.name;';
        echo '      document.getElementById("zapTemplateType").value = tpl.template_type;';
        echo '      document.getElementById("zapTemplateDescription").value = tpl.description || "";';
        echo '      document.getElementById("zapTemplateToken").value = tpl.zapsign_template_token || "";';
        echo '      document.getElementById("zapTemplateIsActive").checked = tpl.is_active == 1;';
        echo '    }';
        echo '  }';
        echo '  modal.style.display = "flex";';
        echo '}';
        echo 'function closeZapTemplateModal() {';
        echo '  document.getElementById("zapTemplateModal").style.display = "none";';
        echo '}';
        echo 'document.getElementById("zapTemplateModal").addEventListener("click", function(e) {';
        echo '  if (e.target === this) closeZapTemplateModal();';
        echo '});';
        echo '</script>';
        
        echo '</div>';
    } elseif ($sectionTitle === 'Logs Técnicos') {
        // Aba Logs Técnicos - implementação já existe no código original
        // Esta aba continua funcionando normalmente
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle">Logs Técnicos</div>';
        echo '<div style="padding:20px;text-align:center;color:hsl(var(--muted-foreground))">';
        echo 'Acesse os logs técnicos através do menu principal em <a href="/tech_logs_list.php" class="btn btnPrimary">Logs Técnicos</a>';
        echo '</div>';
        echo '</div>';
    } elseif ($sectionTitle === 'WhatsApp Conexão') {
        // Aba unificada: Conexão + Credenciais WhatsApp (sub-abas internas)
        $instanceNameWA = wa_default_instance();
        $baseUrlWA = wa_api_base_url();
        $apiKeyWA = wa_api_key();
        $configOk = !empty($baseUrlWA) && !empty($apiKeyWA) && !empty($instanceNameWA);
        echo wa_watchdog_heal_js(); // botão "Reconectar (sem QR)" desta aba
        
        echo '<style>';
        echo '.waSubTabs{display:flex;gap:6px;margin-bottom:20px;border-bottom:1px solid hsl(var(--border));padding-bottom:6px}';
        echo '.waSubTab{padding:8px 16px;border-radius:6px 6px 0 0;background:transparent;border:none;cursor:pointer;font-size:13px;font-weight:600;color:hsl(var(--muted-foreground));transition:all .15s ease}';
        echo '.waSubTab:hover{background:hsla(var(--primary)/.05);color:hsl(var(--foreground))}';
        echo '.waSubTab.waActive{background:hsl(var(--primary));color:hsl(var(--primary-foreground))}';
        echo '.waSubPanel{display:none}';
        echo '.waSubPanel.waActive{display:block}';
        echo '</style>';
        
        // ---- Integração em uso: Baileys / Evolution / API oficial (app/whatsapp_provider.php) ----
        $waProv = wa_provider();
        $waProvGroupsSet = strtolower(trim((string)($settings['whatsapp.provider_groups'] ?? '')));
        $waProvGroupsSet = isset(WA_PROVIDERS[$waProvGroupsSet]) && $waProvGroupsSet !== $waProv ? $waProvGroupsSet : '';
        $waProvGroups = $waProvGroupsSet !== '' ? $waProvGroupsSet : $waProv;
        $waInUse = array_values(array_unique([$waProv, $waProvGroups]));
        echo '<div class="formSection" id="waProviderBox">';
        echo '<div class="formSectionTitle">Integração do WhatsApp</div>';
        echo '<div style="font-size:13px;color:hsl(var(--muted-foreground));line-height:1.6;margin-bottom:12px">Escolha por onde o sistema envia e recebe as mensagens. '
            . 'Dá para usar uma integração nas <strong>conversas</strong> e outra nos <strong>grupos</strong> (ex.: grupos pela API oficial e o chat pelo Baileys). '
            . 'Os números de uma integração não passam para a outra: na API oficial eles são cadastrados na tela própria; no Baileys, na Evolution e no GOWA, conectados pelo QR Code (no GOWA, também por código de pareamento).</div>';
        echo '<div style="font-weight:800;margin:4px 0 8px">Conversas <span style="font-weight:400;color:hsl(var(--muted-foreground));font-size:13px">(chat privado, avisos automáticos, captação direta)</span></div>';
        echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px">';
        $provHelp = [
            'baileys' => 'Serviço próprio desta hospedagem (pasta ml-baileys-service). Conecta pelo QR Code. Grupos sem limite.',
            'evolution' => 'Evolution API v2 num servidor seu. Conecta pelo QR Code. Mesmo funcionamento do Baileys.',
            'cloud' => 'API oficial da Meta (Cloud API). Sem QR Code. Regras da Meta: janela de 24 h, modelos aprovados e grupos de até 8 pessoas por convite.',
            'gowa' => 'Servidor GOWA v9 (Go/Whatsmeow) próprio. Conecta pelo QR Code ou por código de pareamento. Mesmo funcionamento do Baileys (grupos sem limite).',
        ];
        foreach (WA_PROVIDERS as $pk => $plabel) {
            $on = $pk === $waProv;
            echo '<label style="display:flex !important;gap:10px;align-items:flex-start;padding:12px;border:2px solid ' . ($on ? 'hsl(var(--primary))' : 'hsl(var(--border))') . ';border-radius:12px;cursor:pointer;font-weight:700 !important">';
            echo '<input type="radio" name="settings[whatsapp.provider]" value="' . h($pk) . '"' . ($on ? ' checked' : '') . ' style="margin-top:3px;flex:0 0 18px;width:18px;height:18px">';
            echo '<span>' . h($plabel) . '<span class="helpText" style="display:block;font-weight:400">' . h($provHelp[$pk]) . '</span></span></label>';
        }
        echo '</div>';

        // ---- Grupos: integração própria (vazio = a mesma das conversas) ----
        echo '<div style="font-weight:800;margin:16px 0 8px">Grupos <span style="font-weight:400;color:hsl(var(--muted-foreground));font-size:13px">(captação em grupo, grupos do chat, convites)</span></div>';
        echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px">';
        $gOpts = ['' => 'A mesma das conversas'] + WA_PROVIDERS;
        foreach ($gOpts as $pk => $plabel) {
            $on = $pk === $waProvGroupsSet;
            echo '<label style="display:flex !important;gap:10px;align-items:flex-start;padding:12px;border:2px solid ' . ($on ? 'hsl(var(--primary))' : 'hsl(var(--border))') . ';border-radius:12px;cursor:pointer;font-weight:700 !important">';
            echo '<input type="radio" name="settings[whatsapp.provider_groups]" value="' . h($pk) . '"' . ($on ? ' checked' : '') . ' style="margin-top:3px;flex:0 0 18px;width:18px;height:18px">';
            echo '<span>' . h($plabel) . '<span class="helpText" style="display:block;font-weight:400">'
                . h($pk === '' ? 'Grupos pela mesma integração escolhida acima.' : ($pk === 'cloud'
                    ? 'Grupos de até 8 pessoas por convite; o sistema junta vários grupos da Meta num só (Configurações → API oficial → Grupos e convites).'
                    : 'Grupos sem limite de participantes, com números conectados por QR Code.'))
                . '</span></span></label>';
        }
        echo '</div>';
        // Captação em grupo pela extensão do Chrome (tela própria: admin_wa_extensao.php)
        $waExtOn = function_exists('wa_ext_enabled') && wa_ext_enabled();
        echo '<div style="margin-top:12px;display:flex;gap:12px;align-items:center;justify-content:space-between;flex-wrap:wrap;padding:12px;border:2px solid '
            . ($waExtOn ? 'hsl(var(--primary))' : 'hsl(var(--border))') . ';border-radius:12px">';
        echo '<div style="min-width:0;flex:1 1 260px"><div style="font-weight:800">🧩 Captação em grupo pela extensão do WhatsApp'
            . ' <span style="display:inline-block;font-size:11px;font-weight:700;border-radius:999px;padding:2px 8px;' . ($waExtOn ? 'background:#dcfce7;color:#166534' : 'background:#f1f5f9;color:#475569') . '">'
            . ($waExtOn ? 'Ligada' : 'Desligada') . '</span></div>'
            . '<div class="helpText" style="margin-top:4px">A extensão do Chrome (WhatsApp Web) cria o grupo, envia a captação e devolve as reações. Ligada, ela substitui a integração dos grupos acima só na captação; as conversas continuam como estão. '
            . 'Na tela da extensão você liga/desliga, copia a URL e o token e acompanha as tarefas.</div></div>';
        echo '<a class="btn btnPrimary" href="/admin_wa_extensao.php" style="white-space:nowrap">Abrir a tela da extensão</a>';
        echo '</div>';
        if ($waProvGroupsSet !== '') {
            $gInsts = wa_instances_of_provider($waProvGroups);
            $gCur = trim((string)($settings['whatsapp.groups_instance'] ?? ''));
            echo '<label style="margin-top:12px">Número que cuida dos grupos<select name="settings[whatsapp.groups_instance]">';
            echo '<option value="">Automático (o padrão, se for dessa integração; senão o primeiro)</option>';
            foreach ($gInsts as $gi) {
                echo '<option value="' . h($gi) . '"' . ($gi === $gCur ? ' selected' : '') . '>' . h($gi) . '</option>';
            }
            echo '</select><span class="helpText">' . ($gInsts
                    ? 'Cria os grupos, envia a captação e os convites. Os outros números continuam nas conversas.'
                    : '⚠️ Nenhum número de ' . h(wa_provider_label($waProvGroups)) . ' cadastrado ainda: ' . ($waProvGroups === 'cloud'
                        ? 'cadastre em Configurações → API oficial.' : ($waProvGroups === 'gowa' ? 'conecte em Configurações → GOWA.'
                        : 'conecte um número pela aba Instâncias.'))) . '</span></label>';
            if ($waProvGroups !== 'cloud' && $waProv !== 'cloud') {
                echo '<div style="margin-top:10px;padding:10px;border-radius:8px;font-size:13px;line-height:1.5;background:#eff6ff;color:#1e3a8a;border:1px solid #bfdbfe">'
                    . 'Para conectar um número de ' . h(wa_provider_label($waProvGroups)) . ' para os grupos: aba <strong>Instâncias</strong> → "Conectar WhatsApp de um usuário" → escolha a integração'
                    . ($waProvGroups === 'gowa' ? ' (ou use Configurações → GOWA)' : '') . '.</div>';
            }
        }
        if (in_array('evolution', $waInUse, true)) {
            $evoUrl = (string)($settings['evolution.base_url'] ?? '');
            $evoHasKey = trim((string)($settings['evolution.api_key'] ?? '')) !== '';
            echo '<div style="display:grid;gap:12px;margin-top:14px">';
            echo '<label>Endereço da Evolution API<input name="settings[evolution.base_url]" value="' . h($evoUrl) . '" placeholder="https://evolution.seu-servidor.com.br"><span class="helpText">Endereço completo do servidor da Evolution API v2 (sem barra no final).</span></label>';
            echo '<label>API Key global da Evolution<input type="password" name="settings[evolution.api_key]" value="" autocomplete="off" placeholder="' . ($evoHasKey ? '•••••••• (guardada — deixe vazio para manter)' : 'AUTHENTICATION_API_KEY do servidor') . '"></label>';
            $evoH = wa_service_health(null, 5);
            echo '<div style="padding:10px;border-radius:8px;font-size:13px;' . ($evoH['ok'] ? 'background:#f0fdf4;color:#166534;border:1px solid #bbf7d0' : 'background:#fef2f2;color:#991b1b;border:1px solid #fecaca') . '">'
                . ($evoH['ok'] ? '✅ Evolution API respondeu' . (!empty($evoH['data']['version']) ? ' (versão ' . h((string)$evoH['data']['version']) . ')' : '') : '⚠️ Evolution API sem resposta: ' . h((string)$evoH['error'])) . '</div>';
            echo '</div>';
        }
        if (in_array('cloud', $waInUse, true)) {
            $cloudH = wa_cloud_configured() ? wa_cloud_health(6) : ['ok' => false, 'error' => 'credenciais não preenchidas'];
            echo '<div style="margin-top:14px;padding:12px;border-radius:10px;font-size:14px;line-height:1.6;' . ($cloudH['ok'] ? 'background:#f0fdf4;color:#166534;border:1px solid #bbf7d0' : 'background:#fffbeb;color:#854d0e;border:1px solid #fde68a') . '">'
                . ($cloudH['ok'] ? '✅ API oficial conectada à conta ' . h((string)($cloudH['data']['name'] ?? '')) . ' · ' . count(wa_cloud_instances()) . ' número(s) no sistema.' : '⚠️ API oficial: ' . h((string)$cloudH['error']) . '.')
                . ' <a class="btn btnPrimary" style="margin-left:6px" href="/admin_whatsapp_cloud.php">Abrir a configuração da API oficial</a></div>';
        }
        if (in_array('gowa', $waInUse, true)) {
            $gowaH = wa_gowa_configured() ? wa_gowa_health(6) : ['ok' => false, 'error' => 'servidor, usuário e senha não preenchidos'];
            echo '<div style="margin-top:14px;padding:12px;border-radius:10px;font-size:14px;line-height:1.6;' . ($gowaH['ok'] ? 'background:#f0fdf4;color:#166534;border:1px solid #bbf7d0' : 'background:#fffbeb;color:#854d0e;border:1px solid #fde68a') . '">'
                . ($gowaH['ok'] ? '✅ GOWA respondeu em ' . h(wa_gowa_base_url()) . ' · ' . (int)($gowaH['data']['devices'] ?? 0) . ' aparelho(s) nele.' : '⚠️ GOWA: ' . h((string)$gowaH['error']) . '.')
                . ' <a class="btn btnPrimary" style="margin-left:6px" href="/admin_whatsapp_gowa.php">Abrir a configuração do GOWA</a></div>';
            echo '<div style="margin-top:10px;font-size:13px"><a href="/admin_whatsapp_cloud.php">Configurar a API oficial do WhatsApp (Meta) →</a></div>';
        } else {
            echo '<div style="margin-top:10px;font-size:13px;display:flex;gap:16px;flex-wrap:wrap"><a href="/admin_whatsapp_cloud.php">Configurar a API oficial do WhatsApp (Meta) →</a>'
                . '<a href="/admin_whatsapp_gowa.php">Configurar o GOWA v9 →</a></div>';
        }
        echo '<div style="display:flex;justify-content:flex-end;margin-top:12px"><button class="btn btnPrimary" type="submit">Salvar integração</button></div>';
        echo '</div>';

        echo '<div class="waSubTabs">';
        echo '<button type="button" class="waSubTab waActive" data-watab="waConn">📡 Conexão</button>';
        echo '<button type="button" class="waSubTab" data-watab="waCred">🔑 Credenciais</button>';
        echo '<button type="button" class="waSubTab" data-watab="waInst">👥 Instâncias</button>';
        echo '</div>';
        
        // --- Sub-aba: Conexão ---
        echo '<div class="waSubPanel waActive" id="waConn">';
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle">Status da Conexão WhatsApp</div>';
        
        if ($waProv === 'cloud') {
            // API oficial: sem QR Code; situação de cada número na Meta
            $cloudRows = wa_cloud_instances();
            if (!$cloudRows) {
                echo '<div style="padding:30px;text-align:center;color:hsl(var(--muted-foreground))"><div style="font-size:40px">📱</div>'
                    . '<div style="font-weight:700;margin:8px 0">Nenhum número da API oficial cadastrado</div>'
                    . '<a class="btn btnPrimary" href="/admin_whatsapp_cloud.php">Cadastrar número da Meta</a></div>';
            } else {
                echo '<div style="display:grid;gap:10px">';
                foreach ($cloudRows as $cr) {
                    $st = wa_cloud_gateway('GET', '/instance/connectionState/' . rawurlencode((string)$cr['instance_name']), [], null, 8);
                    $open = (string)($st['json']['instance']['state'] ?? '') === 'open';
                    $cinfo = is_array($st['json']['cloud'] ?? null) ? $st['json']['cloud'] : [];
                    echo '<div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;padding:12px;border:1px solid hsl(var(--border));border-radius:12px">';
                    echo '<div style="font-size:26px">' . ($open ? '✅' : '⚠️') . '</div>';
                    echo '<div style="flex:1;min-width:200px"><div style="font-weight:800">' . h((string)$cr['instance_name']) . ((string)$cr['instance_name'] === $instanceNameWA ? ' <span style="font-weight:400;color:hsl(var(--muted-foreground))">(padrão)</span>' : '') . '</div>'
                        . '<div style="font-size:13px;color:hsl(var(--muted-foreground))">' . h((string)($cr['cloud_display_phone'] ?? '')) . ' · ' . h((string)($cr['cloud_verified_name'] ?? '')) . '</div></div>';
                    echo '<div style="font-size:13px">' . ($open ? 'Ativo na Meta' : 'Com problema: ' . h((string)($st['json']['error_message'] ?? ($cinfo['status'] ?? '')))) . (!empty($cinfo['quality']) ? ' · qualidade ' . h((string)$cinfo['quality']) : '') . '</div>';
                    echo '</div>';
                }
                echo '</div>';
                echo '<div style="margin-top:12px"><a class="btn" href="/admin_whatsapp_cloud.php">Números, modelos e webhook da API oficial</a></div>';
            }
        } elseif (!$configOk) {
            echo '<div style="padding:40px;text-align:center;color:hsl(var(--muted-foreground))">';
            echo '<div style="font-size:48px;margin-bottom:12px">⚙️</div>';
            echo '<div style="font-size:16px;font-weight:600;margin-bottom:8px">Credenciais não configuradas</div>';
            echo '<div style="font-size:14px">Configure a URL, API Key e instância na aba <strong>Credenciais</strong> primeiro.</div>';
            echo '</div>';
        } else {
            // Status automático ao carregar
            echo '<div id="wa-status-area" style="text-align:center;padding:30px">';
            echo '<div id="wa-status-loading" style="color:hsl(var(--muted-foreground))">';
            echo '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="animation:spin 1s linear infinite"><path d="M21 12a9 9 0 11-6.219-8.56"/></svg>';
            echo '<div style="margin-top:8px">Verificando status da conexão...</div>';
            echo '</div>';
            echo '</div>';
            
            // Área do QR Code (oculta inicialmente)
            echo '<div id="wa-qr-area" style="display:none;text-align:center;padding:20px">';
            echo '<div id="wa-qr-container" style="display:inline-block;padding:20px;background:white;border-radius:12px;box-shadow:0 4px 12px rgba(0,0,0,.1)">';
            echo '<div style="color:#666;padding:40px">Carregando QR Code...</div>';
            echo '</div>';
            echo '<div id="wa-qr-message" style="margin-top:16px;font-size:14px;color:hsl(var(--muted-foreground))"></div>';
            echo '</div>';
            
            echo '<style>@keyframes spin{from{transform:rotate(0deg)}to{transform:rotate(360deg)}}</style>';
            
            $jsInstance = json_encode($instanceNameWA);
            echo <<<WAJS
<script>
(function(){
var waCheckInterval = null;
var waInstance = {$jsInstance};
var waProvisioning = false;

var htmlConnected = '<div style="padding:30px"><div style="color:hsl(142,76%,36%);margin-bottom:16px"><svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></div><div style="font-size:20px;font-weight:700;color:hsl(142,76%,36%);margin-bottom:8px">WhatsApp Conectado</div><div style="font-size:14px;color:#666;margin-bottom:20px">Instância <strong>' + waInstance + '</strong> está ativa e funcionando.</div><button type="button" class="btn" onclick="waDisconnect()" style="background:#ef4444;color:white;border:none">Desconectar</button></div>';

var htmlDisconnected = '<div style="padding:30px"><div style="color:#ef4444;margin-bottom:16px"><svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg></div><div style="font-size:20px;font-weight:700;color:#ef4444;margin-bottom:8px">WhatsApp Desconectado</div><div style="font-size:14px;color:#666;margin-bottom:20px">Escaneie o QR Code para conectar a instância <strong>' + waInstance + '</strong>.</div><button type="button" class="btn btnPrimary" onclick="waConnect()">Conectar (QR Code)</button></div>';

var htmlConnecting = '<div style="padding:30px"><div style="color:#0ea5e9;margin-bottom:16px"><svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="animation:spin 1s linear infinite"><path d="M21 12a9 9 0 11-6.219-8.56"/></svg></div><div style="font-size:18px;font-weight:700;color:#0ea5e9;margin-bottom:8px">Conectando...</div><div style="font-size:14px;color:#666">Aguarde a sincronização do WhatsApp.</div></div>';

var htmlProvisioning = '<div style="padding:30px"><div style="color:#f59e0b;margin-bottom:16px"><svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="animation:spin 1s linear infinite"><path d="M21 12a9 9 0 11-6.219-8.56"/></svg></div><div style="font-size:18px;font-weight:700;color:#f59e0b;margin-bottom:8px">Criando instância...</div><div style="font-size:14px;color:#666">Configurando automaticamente a instância <strong>' + waInstance + '</strong> com webhooks.</div></div>';

function waShowConnected(){
  document.getElementById("wa-status-area").innerHTML = htmlConnected;
  document.getElementById("wa-qr-area").style.display = "none";
  if(waCheckInterval){ clearInterval(waCheckInterval); waCheckInterval = null; }
}

function waShowDisconnected(){
  document.getElementById("wa-status-area").innerHTML = htmlDisconnected;
  document.getElementById("wa-qr-area").style.display = "none";
}

function waShowConnecting(){
  document.getElementById("wa-status-area").innerHTML = htmlConnecting;
}

function waEsc(s){ var d = document.createElement("div"); d.textContent = String(s == null ? "" : s); return d.innerHTML; }

// Watchdog: "conectado" sem eventos há mais de 30 min (conexão zumbi)
function waShowSilent(wd){
  document.getElementById("wa-status-area").innerHTML = '<div style="padding:30px"><div style="font-size:44px;margin-bottom:10px">⚠️</div><div style="font-size:20px;font-weight:700;color:#c2410c;margin-bottom:8px">Suspeita de queda</div><div style="font-size:14px;color:#666;margin-bottom:6px;max-width:520px;margin-left:auto;margin-right:auto">A instância <strong>' + waEsc(waInstance) + '</strong> aparece como conectada, mas nenhum evento chega' + (wd.last_event ? ' ' + waEsc(wd.last_event) : '') + '. Mensagens recebidas podem não estar entrando no sistema.</div>' + (wd.auto_heal_at ? '<div style="font-size:13px;color:#666;margin-bottom:6px">O sistema já tentou reconectar sozinho às ' + waEsc(wd.auto_heal_at) + '.</div>' : '') + '<div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;margin-top:14px"><button type="button" class="btn btnPrimary" onclick="mlWaHeal(waInstance, this)">🔄 Reconectar (sem QR)</button><button type="button" class="btn" onclick="waConnect()">Ler QR Code de novo</button></div></div>';
  document.getElementById("wa-qr-area").style.display = "none";
}

// Número já usado em outra instância: a conexão nova foi desfeita
function waShowDuplicate(msg){
  if(waCheckInterval){ clearInterval(waCheckInterval); waCheckInterval = null; }
  document.getElementById("wa-qr-area").style.display = "block";
  document.getElementById("wa-qr-container").innerHTML = '<div style="color:#b91c1c;padding:20px;max-width:420px;font-weight:600;line-height:1.5">⛔ ' + waEsc(msg) + '</div>';
  document.getElementById("wa-qr-message").textContent = "";
}
window.waInstance = waInstance;

function waProvision(){
  if(waProvisioning) return;
  waProvisioning = true;
  document.getElementById("wa-status-area").innerHTML = htmlProvisioning;
  fetch("/whatsapp_proxy.php?action=provision&instance=" + encodeURIComponent(waInstance))
  .then(function(r){ return r.json(); })
  .then(function(data){
    waProvisioning = false;
    if(data.success){
      waShowDisconnected();
    } else {
      document.getElementById("wa-status-area").innerHTML = '<div style="padding:30px;text-align:center"><div style="color:red;font-weight:600;margin-bottom:8px">Erro ao criar instância</div><div style="font-size:13px;color:#666">' + (data.error || 'Erro desconhecido') + '</div><div style="margin-top:16px"><button type="button" class="btn btnPrimary" onclick="waProvision()">Tentar Novamente</button></div></div>';
    }
  })
  .catch(function(e){
    waProvisioning = false;
    document.getElementById("wa-status-area").innerHTML = '<div style="padding:30px;text-align:center"><div style="color:red;font-weight:600">Erro: ' + e.message + '</div><div style="margin-top:16px"><button type="button" class="btn btnPrimary" onclick="waProvision()">Tentar Novamente</button></div></div>';
  });
}

function waCheckStatus(){
  fetch("/whatsapp_proxy.php?action=status&instance=" + encodeURIComponent(waInstance))
  .then(function(r){ return r.json(); })
  .then(function(data){
    if(data.error === "instance_not_found" || data.code === 404){
      waProvision();
      return;
    }
    var state = null;
    if(data.state) state = data.state;
    else if(data.instance && data.instance.state) state = data.instance.state;
    else if(data.instanceState) state = data.instanceState;
    if(data.duplicate && data.duplicate.message){
      waShowDisconnected();
      waShowDuplicate(data.duplicate.message);
      return;
    }
    var wd = data.watchdog || null;
    if((state === "open" || state === "connected") && wd && wd.verdict === "silent"){
      waShowSilent(wd);
    } else if(state === "open" || state === "connected"){
      waShowConnected();
    } else {
      waShowDisconnected();
      if(state === "connecting"){
        waConnect();
      }
    }
  })
  .catch(function(e){
    console.error("Erro ao verificar status:", e);
    waShowDisconnected();
  });
}

window.waConnect = function(){
  document.getElementById("wa-qr-area").style.display = "block";
  document.getElementById("wa-qr-container").innerHTML = '<div style="color:#666;padding:40px">Gerando QR Code...</div>';
  document.getElementById("wa-qr-message").textContent = "";
  fetch("/whatsapp_proxy.php?action=connect&instance=" + encodeURIComponent(waInstance))
  .then(function(r){ return r.json(); })
  .then(function(data){
    var container = document.getElementById("wa-qr-container");
    if(data.error === "instance_not_found" || data.code === 404){
      document.getElementById("wa-qr-area").style.display = "none";
      waProvision();
      return;
    }
    if(data.instance && data.instance.state === "open"){
      waShowConnected();
      return;
    }
    var qrImg = data.base64 || (data.qrcode && data.qrcode.base64) || (data.qrcode && data.qrcode.code) || null;
    if(qrImg){
      container.innerHTML = '<img src="' + qrImg + '" alt="QR Code" style="max-width:300px;width:100%">';
      document.getElementById("wa-qr-message").innerHTML = '<span style="color:#0ea5e9;font-weight:600">Escaneie o QR Code com seu WhatsApp</span>';
      waCheckInterval = setInterval(function(){
        fetch("/whatsapp_proxy.php?action=status&instance=" + encodeURIComponent(waInstance))
        .then(function(r){ return r.json(); })
        .then(function(d){
          if(d.duplicate && d.duplicate.message){ waShowDuplicate(d.duplicate.message); return; }
          var s = d.state || (d.instance && d.instance.state) || d.instanceState || null;
          if(s === "open" || s === "connected"){
            waShowConnected();
          }
        });
      }, 3000);
    } else if(data.error){
      container.innerHTML = '<div style="color:red;padding:20px">' + data.error + '</div>';
    } else {
      container.innerHTML = '<div style="color:orange;padding:20px">Resposta inesperada da API. Verifique o console.</div>';
      console.error("Resposta QR:", data);
    }
  })
  .catch(function(e){
    document.getElementById("wa-qr-container").innerHTML = '<div style="color:red;padding:20px">Erro: ' + e.message + '</div>';
  });
};

window.waDisconnect = function(){
  if(!confirm("Deseja realmente desconectar o WhatsApp?")) return;
  fetch("/whatsapp_proxy.php?action=logout&instance=" + encodeURIComponent(waInstance))
  .then(function(r){ return r.json(); })
  .then(function(data){
    waShowDisconnected();
  })
  .catch(function(e){
    alert("Erro ao desconectar: " + e.message);
  });
};

waCheckStatus();
})();
</script>
WAJS;
        }
        
        echo '</div>';
        echo '</div>';
        
        // --- Sub-aba: Credenciais ---
        echo '<div class="waSubPanel" id="waCred">';
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle">' . ($waProv === 'baileys' ? 'Credenciais do serviço WhatsApp (Baileys)' : 'Configurações gerais do WhatsApp') . '</div>';
        if ($waProv !== 'baileys') {
            echo '<div style="padding:12px;background:hsla(var(--primary)/.05);border:1px solid hsl(var(--border));border-radius:8px;margin-bottom:16px;font-size:13px;line-height:1.6;color:hsl(var(--muted-foreground))">'
                . ($waProv === 'cloud' ? 'Token, conta e números da API oficial ficam em <a href="/admin_whatsapp_cloud.php">Configurações → API oficial</a>.'
                    : ($waProv === 'gowa' ? 'Endereço, usuário, senha e webhook do GOWA ficam em <a href="/admin_whatsapp_gowa.php">Configurações → GOWA</a>.'
                    : 'Endereço e chave da Evolution API ficam no quadro "Integração do WhatsApp", acima.'))
                . ' Abaixo, só o que vale para qualquer integração.</div>';
        }
        if ($waProv === 'baileys'):
        // Situação do serviço (também grava a configuração dele e descobre a URL)
        wa_service_runtime_sync(true);
        $svcHealth = wa_service_keepalive() ?? wa_service_health(null, 4);
        $svcData = is_array($svcHealth['data'] ?? null) ? $svcHealth['data'] : [];
        $svcReady = $svcHealth['ok'] && !empty($svcData['ready']);
        $svcBox = $svcReady ? ['#f0fdf4', '#bbf7d0', '#166534', '✅ Serviço WhatsApp no ar']
            : ($svcHealth['ok'] ? ['#fffbeb', '#fde68a', '#854d0e', '⏳ Serviço WhatsApp iniciando']
            : ['#fef2f2', '#fecaca', '#991b1b', '⚠️ Serviço WhatsApp sem resposta']);
        echo '<div style="padding:12px;background:' . $svcBox[0] . ';border:1px solid ' . $svcBox[1] . ';border-radius:8px;margin-bottom:16px;font-size:13px;line-height:1.6;color:' . $svcBox[2] . '">';
        echo '<strong>' . h($svcBox[3]) . '</strong> — ' . h($svcHealth['url'] !== '' ? $svcHealth['url'] : 'endereço desconhecido');
        if ($svcHealth['ok']) {
            echo '<br>Situação: ' . h((string)($svcData['phase'] ?? '')) . ' · números: ' . h((string)($svcData['instances'] ?? '-'))
                . ' · ligado há ' . h(wa_watchdog_ago((int)($svcData['uptimeSec'] ?? 0)));
            if (!empty($svcData['error'])) {
                echo '<br>Último erro: ' . h((string)$svcData['error']);
            }
        } else {
            echo '<br>' . h($svcHealth['error']) . '. Confira o guia <strong>CONFIGURAR_WHATSAPP_NA_HOSPEDAGEM.md</strong> (subdomínio "whatsapp" e app Node.js no painel da hospedagem).';
        }
        echo '</div>';
        endif; // baileys

        echo '<div style="display:grid;gap:12px">';
        
        if ($waProv === 'baileys'):
        $baseUrlVal = $settings['baileys.base_url'] ?? '';
        $apiKeyVal = $settings['baileys.api_key'] ?? '';
        $instanceVal = $settings['baileys.instance'] ?? '';
        $autoUrl = rtrim((string)($settings['baileys.detected_url'] ?? ''), '/') ?: (wa_service_candidate_urls()[0] ?? '');
        
        echo '<label>Endereço do serviço<input name="settings[baileys.base_url]" value="' . h($baseUrlVal) . '" placeholder="' . h($autoUrl !== '' ? 'Automático: ' . $autoUrl : 'https://whatsapp.seu-dominio.com.br') . '">'
            . '<span class="helpText">Endereço completo do subdomínio/domínio onde o Node.js do WhatsApp foi ativado no painel (ex.: <code>https://whatsapp.meusite.com.br</code>). '
            . 'Vazio = tenta sozinho <code>whatsapp.</code> + endereço do sistema. Domínio temporário do Plesk ou outro nome: preencha aqui. Trocou de domínio: é só mudar este campo.</span></label>';

        $whVal = (string)($settings['baileys.webhook_url'] ?? '');
        $whAuto = (function_exists('whatsapp_webhook_public_url') && $whVal === '') ? whatsapp_webhook_public_url() : '';
        echo '<label>Endereço que recebe as mensagens (webhook)<input name="settings[baileys.webhook_url]" value="' . h($whVal) . '" placeholder="' . h($whAuto !== '' ? 'Automático: ' . $whAuto : 'https://seu-sistema/chat_webhook.php') . '">'
            . '<span class="helpText">Para onde o serviço manda as mensagens recebidas. Vazio = endereço do sistema (Configurações → Operacional → "App - Base URL pública") + <code>/chat_webhook.php</code>. '
            . 'Depois de trocar, use "Aplicar padrão em todos" em Webhook Debug para os números já conectados.</span></label>';
        
        $hasApiKey = !empty($apiKeyVal);
        echo '<label>Token (API Key)';
        echo '<div style="position:relative">';
        echo '<input type="password" id="field_wa_apikey" name="settings[baileys.api_key]" value="' . h($apiKeyVal) . '" placeholder="' . ($hasApiKey ? str_repeat('•', 32) : 'Cole aqui a API_KEY do serviço WhatsApp') . '" style="padding-right:80px">';
        if ($hasApiKey) {
            echo '<button type="button" onclick="togglePassword(\'field_wa_apikey\')" style="position:absolute;right:8px;top:50%;transform:translateY(-50%);background:hsl(var(--primary));color:white;border:none;padding:4px 10px;border-radius:4px;font-size:12px;cursor:pointer">Revelar</button>';
        }
        echo '</div>';
        echo '<span class="helpText">' . (wa_service_embedded() ? 'Gerada automaticamente e entregue ao serviço sozinha. Só troque se o serviço estiver em outro servidor.' : 'Valor de API_KEY do serviço.') . ' Deixe vazio para manter o valor atual.</span>';
        echo '</label>';
        endif; // baileys
        
        $instanceShown = (string)($settings['baileys.instance'] ?? '') !== '' ? (string)$settings['baileys.instance'] : wa_default_instance();
        echo '<label>Nome da Instância<input name="settings[baileys.instance]" value="' . h($instanceShown) . '" placeholder="multilife"><span class="helpText">Nome da instância (WhatsApp) usada nas mensagens automáticas</span></label>';

        if ($waProv === 'baileys'):
        $retVal = (string)($settings['baileys.message_retention_days'] ?? '0');
        echo '<label>Guardar o histórico das mensagens no serviço por (dias)'
            . '<input type="number" min="0" step="1" name="settings[baileys.message_retention_days]" value="' . h($retVal !== '' ? $retVal : '0') . '" style="max-width:160px">'
            . '<span class="helpText"><strong>0 = guardar para sempre</strong> (padrão: nenhuma mensagem é apagada). Com um número de dias, o serviço apaga as mensagens mais antigas que isso. '
            . 'As conversas do chat do sistema não são afetadas; isto vale para a cópia que o serviço usa para baixar mídia antiga e para o botão Sincronizar.</span></label>';

        // Mídia grande vai por link (a hospedagem recusa pedidos grandes: HTTP 413)
        $inlineKb = (string)($settings['baileys.inline_media_max_kb'] ?? '600');
        echo '<label>Arquivos acima deste tamanho vão por link ao serviço (KB)'
            . '<input type="number" min="0" step="50" name="settings[baileys.inline_media_max_kb]" value="' . h($inlineKb !== '' ? $inlineKb : '600') . '" style="max-width:160px">'
            . '<span class="helpText">Padrão: 600. A hospedagem recusa pedidos com mais de ~1 MB (erro 413). Acima deste tamanho, o arquivo fica por instantes em uploads/wa_outbox e o serviço baixa pelo link. 0 = sempre mandar junto.</span></label>';
        endif; // baileys

        // Log detalhado (/admin_whatsapp_eventos.php)
        $evRetVal = (string)($settings['baileys.event_log_retention_days'] ?? '90');
        echo '<label>Guardar o log de eventos do WhatsApp por (dias)'
            . '<input type="number" min="0" step="1" name="settings[baileys.event_log_retention_days]" value="' . h($evRetVal !== '' ? $evRetVal : '90') . '" style="max-width:160px">'
            . '<span class="helpText">Padrão: 90 dias. <strong>0 = guardar para sempre</strong>. É o log da tela <a href="/admin_whatsapp_eventos.php">Eventos do WhatsApp</a> (não apaga mensagens).</span></label>';
        $evDebug = (string)($settings['baileys.event_log_debug'] ?? '1') !== '0';
        echo '<input type="hidden" name="settings[baileys.event_log_debug]" value="0">';
        echo '<label style="display:flex;align-items:flex-start;gap:8px;font-weight:600"><input type="checkbox" name="settings[baileys.event_log_debug]" value="1"' . ($evDebug ? ' checked' : '') . ' style="width:18px;height:18px;margin-top:2px">'
            . '<span>Gravar também os eventos de detalhe no log<span class="helpText" style="display:block;font-weight:400">Cada entrega ao sistema, confirmação de envio, mensagem gravada no chat, mídia baixada. Deixa a viagem de cada mensagem completa; desligue só se o banco crescer demais.</span></span></label>';
        
        echo '</div>';

        // Serviço em outra assinatura/servidor: variáveis para o painel Node.js
        if ($waProv === 'baileys'):
        $envCfg = require dirname(__FILE__) . '/config/config.php';
        $envDb = is_array($envCfg['db'] ?? null) ? $envCfg['db'] : [];
        echo '<details style="margin-top:14px"><summary style="cursor:pointer;font-weight:700;font-size:13px">O Node.js está em outra assinatura ou servidor? Variáveis para o painel</summary>';
        echo '<div style="margin-top:8px;font-size:13px;line-height:1.6;color:hsl(var(--muted-foreground))">Só para quando a "Raiz do aplicativo" do Node.js não é a pasta <code>ml-baileys-service</code> deste sistema. '
            . 'No painel, em Node.js → <strong>Variáveis de ambiente personalizadas</strong>, crie estas (a chave, os endereços e o prazo do histórico o serviço lê sozinho deste banco):</div>';
        echo '<pre style="margin-top:8px;background:#0f172a;color:#e2e8f0;padding:10px;border-radius:8px;font-size:12px;white-space:pre-wrap">'
            . h('DB_HOST=' . (($envDb['host'] ?? 'localhost') === 'localhost' ? '127.0.0.1' : (string)$envDb['host']) . "\n"
            . 'DB_PORT=' . (int)($envDb['port'] ?? 3306) . "\n"
            . 'DB_NAME=' . (string)($envDb['name'] ?? '') . "\n"
            . 'DB_USER=' . (string)($envDb['user'] ?? '') . "\n"
            . 'DB_PASSWORD=(a mesma senha do banco deste sistema)')
            . '</pre>';
        echo '</details>';
        endif; // baileys
        echo '</div>';

        // Monitor de conexão real (dentro do serviço WhatsApp) — app/whatsapp_watchdog.php
        if ($waProv === 'baileys'):
        $wdAutoHeal = wa_setting('watchdog_auto_heal', '1') !== '0';
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle">Monitor de conexão</div>';
        echo '<div style="padding:12px;background:hsla(var(--primary)/.05);border:1px solid hsl(var(--border));border-radius:8px;margin-bottom:16px;font-size:13px;line-height:1.6;color:hsl(var(--muted-foreground))">';
        echo 'Uma conexão pode aparecer como "conectada" e mesmo assim parar de receber mensagens. O serviço WhatsApp observa os eventos reais de cada número: ';
        echo 'sem eventos há mais de 30 min, o sistema mostra <strong>Suspeita de queda</strong>, tenta 1 reconexão automática (sem QR Code) e, se não resolver em 5 min, avisa os administradores e os usuários do número. ';
        echo 'O monitor usa a mesma URL e API Key acima; não há outra configuração. ';
        echo '<a href="/admin_whatsapp_monitor.php">Ver o histórico de 72 h de cada número</a> · <a href="/admin_whatsapp_eventos.php"><strong>Eventos do WhatsApp</strong> (log detalhado de tudo o que acontece)</a>.';
        echo '</div>';
        echo '<div style="display:grid;gap:12px">';
        echo '<input type="hidden" name="settings[baileys.watchdog_auto_heal]" value="0">';
        echo '<label style="display:flex;align-items:center;gap:8px;font-weight:600"><input type="checkbox" name="settings[baileys.watchdog_auto_heal]" value="1"' . ($wdAutoHeal ? ' checked' : '') . ' style="width:18px;height:18px"> Reconectar sozinho quando houver suspeita de queda (1 vez a cada 3 h por número)</label>';
        if (wa_watchdog_enabled()) {
            $wdGlobal = wa_monitor_row(WA_WATCHDOG_GLOBAL_ROW);
            $wdChecked = $wdGlobal && $wdGlobal['checked_at'] ? (string)$wdGlobal['checked_at'] : '';
            $wdDown = $wdGlobal && (string)$wdGlobal['verdict'] === 'down';
            echo '<div style="font-size:12px;color:' . ($wdDown ? '#b91c1c' : 'hsl(var(--muted-foreground))') . '">';
            echo $wdDown ? '⚠️ Serviço WhatsApp sem resposta desde ' . h(date('d/m H:i', strtotime((string)$wdGlobal['verdict_since']))) . '.' : 'Última leitura do monitor: ' . ($wdChecked !== '' ? h(date('d/m H:i:s', strtotime($wdChecked))) : 'ainda não lido') . '.';
            echo '</div>';
        }
        echo '</div>';
        echo '</div>';
        endif; // baileys (monitor)
        
        // Botão salvar
        echo '<div style="display:flex;justify-content:flex-end;margin-top:20px">';
        echo '<button class="btn btnPrimary" type="submit">Salvar Configurações</button>';
        echo '</div>';

        // Atalho: integração Zoho Faturamento → WhatsApp
        echo '<div style="margin-top:20px;padding:14px;background:hsla(var(--primary)/.05);border:1px solid hsl(var(--border));border-radius:8px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">';
        echo '<div style="font-size:13px;color:hsl(var(--muted-foreground));line-height:1.5"><strong style="color:hsl(var(--foreground))">Zoho Faturamento → WhatsApp</strong><br>Receba o webhook do formulário de faturamento do Zoho e envie a confirmação por WhatsApp.</div>';
        echo '<a class="btn" href="/admin_zoho_billing.php">Configurar</a>';
        echo '</div>';
        echo '</div>';
        
        // --- Sub-aba: Instâncias (Multi-instância por usuário) ---
        echo '<div class="waSubPanel" id="waInst">';
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle">Instâncias por Usuário</div>';
        
        echo '<div style="padding:12px;background:hsla(var(--primary)/.05);border:1px solid hsl(var(--primary));border-radius:8px;margin-bottom:16px">';
        echo '<div style="font-size:13px;color:hsl(var(--primary));line-height:1.6">';
        echo 'Cada usuário pode ter sua própria conexão WhatsApp. Se não tiver, usa a instância padrão da plataforma.<br>';
        echo 'Na criação de grupos, <strong>todos os números conectados</strong> são adicionados automaticamente.';
        echo '</div>';
        echo '</div>';
        
        $linkedInstances = whatsapp_list_all_instances();
        // Somente usuários da equipe: precisam ter algum papel (user_roles) e
        // não podem ser registros importados em massa (@importacao.multilife.local).
        $usersStmt = db()->prepare(
            "SELECT u.id, u.name, u.email\n"
            . "FROM users u\n"
            . "WHERE u.status = 'active'\n"
            . "AND u.email NOT LIKE '%@importacao.multilife.local'\n"
            . "AND EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id = u.id)\n"
            . "ORDER BY u.name ASC"
        );
        $usersStmt->execute();
        $availableUsers = $usersStmt->fetchAll();
        
        // --- Formulário: Criar nova instância para usuário ---
        $waQrProviders = wa_qr_providers_in_use();
        if (wa_connect_provider() === 'cloud') {
            echo '<div style="border:1px solid hsl(var(--border));border-radius:8px;padding:16px;margin-bottom:20px;font-size:13px;line-height:1.6">'
                . '<strong>API oficial:</strong> os números são cadastrados em <a href="/admin_whatsapp_cloud.php">Configurações → API oficial</a> (sem QR Code). '
                . 'Aqui você vincula cada número aos usuários e define o apelido.</div>';
            echo '<div id="waInstQrArea" style="display:none"><div id="waInstQrContainer"></div><div id="waInstQrMsg"></div></div>';
        } else {
        echo '<div style="border:1px solid hsl(var(--border));border-radius:8px;padding:16px;margin-bottom:20px">';
        echo '<div style="font-weight:700;margin-bottom:12px;font-size:14px">Conectar WhatsApp de um usuário</div>';
        echo '<form id="waInstCreateForm" style="display:grid;grid-template-columns:1fr 1fr;gap:12px;align-items:end">';
        echo '<div>';
        echo '<label style="font-size:12px;font-weight:600;display:block;margin-bottom:4px">Usuário</label>';
        echo '<select id="waInstUser" style="width:100%;padding:8px;font-size:13px;border:1px solid hsl(var(--border));border-radius:6px">';
        echo '<option value="">Selecione o usuário...</option>';
        foreach ($availableUsers as $au) {
            echo '<option value="' . (int)$au['id'] . '" data-name="' . h(strtolower(preg_replace('/[^a-zA-Z0-9]/', '-', $au['name']))) . '">' . h($au['name']) . ' (' . h($au['email']) . ')</option>';
        }
        echo '</select>';
        echo '</div>';
        if (count($waQrProviders) > 1) {
            // Conversas e grupos em integrações com QR Code diferentes: escolhe onde o número nasce
            echo '<div>';
            echo '<label style="font-size:12px;font-weight:600;display:block;margin-bottom:4px">Integração deste número</label>';
            echo '<select id="waInstProvider" style="width:100%;padding:8px;font-size:13px;border:1px solid hsl(var(--border));border-radius:6px">';
            foreach ($waQrProviders as $qp) {
                $role = $qp === $waProv ? 'conversas' : 'grupos';
                echo '<option value="' . h($qp) . '">' . h(wa_provider_label($qp)) . ' (' . $role . ')</option>';
            }
            echo '</select>';
            echo '</div>';
        }
        echo '<div>';
        echo '<button type="button" class="btn btnPrimary" onclick="waInstCreate()" style="width:100%">Criar e Conectar</button>';
        echo '</div>';
        echo '</form>';
        echo '<div id="waInstQrArea" style="display:none;margin-top:16px;text-align:center;padding:20px;border-top:1px solid hsl(var(--border))">';
        echo '<div id="waInstQrContainer"></div>';
        echo '<div id="waInstQrMsg" style="margin-top:12px;font-size:13px;color:hsl(var(--muted-foreground))"></div>';
        echo '</div>';
        echo '</div>';
        } // fim: formulário de QR (Baileys/Evolution)
        
        // Script para criação de instância + QR code
        $jsBaseUrl = json_encode($baseUrlWA);
        $jsApiKey = json_encode($apiKeyWA);
        echo '<script>';
        echo '(function(){';
        echo 'var waInstInterval = null;';
        echo 'var waInstCurrentName = "";';
        echo '';
        echo 'window.waInstCreate = function(){';
        echo '  var sel = document.getElementById("waInstUser");';
        echo '  var userId = sel.value;';
        echo '  if(!userId){ alert("Selecione um usuário."); return; }';
        echo '  var userName = sel.options[sel.selectedIndex].getAttribute("data-name") || "user-" + userId;';
        echo '  var instanceName = "ml-" + userName;';
        echo '  waInstCurrentName = instanceName;';
        echo '  var qrArea = document.getElementById("waInstQrArea");';
        echo '  var qrContainer = document.getElementById("waInstQrContainer");';
        echo '  var qrMsg = document.getElementById("waInstQrMsg");';
        echo '  qrArea.style.display = "block";';
        echo '  qrContainer.innerHTML = \'<div style="color:#666;padding:20px">Criando instância...</div>\';';
        echo '  qrMsg.textContent = "";';
        echo '  var provSel = document.getElementById("waInstProvider");';
        echo '  fetch("/whatsapp_proxy.php?action=provision&instance=" + encodeURIComponent(instanceName) + (provSel ? "&provider=" + encodeURIComponent(provSel.value) : ""))';
        echo '  .then(function(r){ return r.json(); })';
        echo '  .then(function(data){';
        echo '    if(!data.success){ qrContainer.innerHTML = \'<div style="color:#ef4444;padding:20px">Erro: \' + (data.error || "Falha ao criar") + \'</div>\'; return; }';
        echo '    var formData = new FormData();';
        echo '    formData.append("instance_name", instanceName);';
        echo '    formData.append("user_id", userId);';
        echo '    fetch("/admin_whatsapp_instance_link_post.php", {method:"POST", body: formData});';
        echo '    qrContainer.innerHTML = \'<div style="color:#666;padding:20px">Gerando QR Code...</div>\';';
        echo '    fetch("/whatsapp_proxy.php?action=connect&instance=" + encodeURIComponent(instanceName))';
        echo '    .then(function(r){ return r.json(); })';
        echo '    .then(function(connData){';
        echo '      if(connData.instance && connData.instance.state === "open"){ qrContainer.innerHTML = \'<div style="color:hsl(142,76%,36%);padding:20px;font-weight:700">Já conectado!</div>\'; setTimeout(function(){ location.reload(); }, 2000); return; }';
        echo '      var base64 = connData.base64 || (connData.qrcode && connData.qrcode.base64) || "";';
        echo '      if(base64){ qrContainer.innerHTML = \'<img src="\' + base64 + \'" style="max-width:260px;border-radius:8px">\'; qrMsg.innerHTML = \'<span style="color:#0ea5e9;font-weight:600">Escaneie o QR Code com o WhatsApp do usuário</span>\'; waInstPoll(instanceName); }';
        echo '      else { qrContainer.innerHTML = \'<div style="color:#ef4444;padding:20px">QR Code não disponível. Tente novamente.</div>\'; if(connData && (connData.error || connData.response)){ var dd = document.createElement("div"); dd.style.cssText = "font-size:12px;color:#991b1b;padding:0 20px 12px;word-break:break-word"; dd.textContent = "Detalhe: " + String(connData.error || "") + " " + (typeof connData.response === "string" ? connData.response.slice(0, 300) : ""); qrContainer.appendChild(dd); } }';
        echo '    });';
        echo '  })';
        echo '  .catch(function(e){ qrContainer.innerHTML = \'<div style="color:#ef4444;padding:20px">Erro: \' + e.message + \'</div>\'; });';
        echo '};';
        echo '';
        echo 'function waInstPoll(instName){';
        echo '  if(waInstInterval) clearInterval(waInstInterval);';
        echo '  waInstInterval = setInterval(function(){';
        echo '    fetch("/whatsapp_proxy.php?action=status&instance=" + encodeURIComponent(instName))';
        echo '    .then(function(r){ return r.json(); })';
        echo '    .then(function(d){';
        // Número já usado em outra instância: a conexão nova foi desfeita (app/whatsapp_watchdog.php)
        echo '      if(d.duplicate && d.duplicate.message){';
        echo '        clearInterval(waInstInterval);';
        echo '        var dv = document.createElement("div"); dv.textContent = "⛔ " + d.duplicate.message;';
        echo '        dv.style.cssText = "color:#b91c1c;padding:16px;font-weight:600;line-height:1.5;max-width:460px;margin:0 auto";';
        echo '        var qc = document.getElementById("waInstQrContainer"); qc.innerHTML = ""; qc.appendChild(dv);';
        echo '        document.getElementById("waInstQrMsg").textContent = "";';
        echo '        return;';
        echo '      }';
        echo '      var state = d.state || (d.instance && d.instance.state) || "";';
        echo '      if(state === "open" || state === "connected"){';
        echo '        clearInterval(waInstInterval);';
        echo '        document.getElementById("waInstQrContainer").innerHTML = \'<div style="color:hsl(142,76%,36%);padding:20px;font-weight:700">Conectado com sucesso!</div>\';';
        echo '        document.getElementById("waInstQrMsg").textContent = "Recarregando...";';
        echo '        setTimeout(function(){ location.reload(); }, 2000);';
        echo '      }';
        echo '    });';
        echo '  }, 3000);';
        echo '}';
        echo '';
        echo 'window.waInstRemove = function(instanceName, instanceId){';
        echo '  if(!confirm("Deseja remover a instância \'" + instanceName + "\'?\\n\\nIsso vai desconectar o WhatsApp e remover o vínculo com o usuário.")) return;';
        echo '  fetch("/whatsapp_proxy.php?action=logout&instance=" + encodeURIComponent(instanceName))';
        echo '  .then(function(r){ return r.json(); })';
        echo '  .then(function(){';
        echo '    var formData = new FormData();';
        echo '    formData.append("instance_id", instanceId);';
        echo '    formData.append("action", "remove");';
        echo '    return fetch("/admin_whatsapp_instance_remove_post.php", {method:"POST", body: formData});';
        echo '  })';
        echo '  .then(function(){ location.reload(); })';
        echo '  .catch(function(e){ alert("Erro: " + e.message); location.reload(); });';
        echo '};';
        echo '';
        echo 'window.waInstDisconnect = function(instanceName){';
        echo '  if(!confirm("Desconectar a instância \'" + instanceName + "\'?\\n\\nO WhatsApp será deslogado, mas o vínculo com o(s) usuário(s) será mantido. Você poderá reconectar escaneando o QR Code.")) return;';
        echo '  fetch("/whatsapp_proxy.php?action=logout&instance=" + encodeURIComponent(instanceName))';
        echo '  .then(function(r){ return r.json().catch(function(){ return {success:true}; }); })';
        echo '  .then(function(){ location.reload(); })';
        echo '  .catch(function(e){ alert("Erro: " + e.message); location.reload(); });';
        echo '};';
        echo '';
        echo 'window.waInstReconnect = function(instanceName){';
        echo '  waInstCurrentName = instanceName;';
        echo '  var qrArea = document.getElementById("waInstQrArea");';
        echo '  var qrContainer = document.getElementById("waInstQrContainer");';
        echo '  var qrMsg = document.getElementById("waInstQrMsg");';
        echo '  if(qrArea){ qrArea.style.display = "block"; qrArea.scrollIntoView({behavior:"smooth", block:"center"}); }';
        echo '  qrContainer.innerHTML = \'<div style="color:#666;padding:20px">Reconectando \' + instanceName + \'...</div>\';';
        echo '  qrMsg.textContent = "";';
        echo '  fetch("/whatsapp_proxy.php?action=connect&instance=" + encodeURIComponent(instanceName))';
        echo '  .then(function(r){ return r.json(); })';
        echo '  .then(function(connData){';
        echo '    if(connData.instance && (connData.instance.state === "open" || connData.instance.state === "connected")){ qrContainer.innerHTML = \'<div style="color:hsl(142,76%,36%);padding:20px;font-weight:700">Já conectado!</div>\'; setTimeout(function(){ location.reload(); }, 1500); return; }';
        echo '    var base64 = connData.base64 || (connData.qrcode && connData.qrcode.base64) || "";';
        echo '    if(base64){ qrContainer.innerHTML = \'<img src="\' + base64 + \'" style="max-width:260px;border-radius:8px">\'; qrMsg.innerHTML = \'<span style="color:#0ea5e9;font-weight:600">Escaneie o QR Code com o WhatsApp para reconectar</span>\'; waInstPoll(instanceName); }';
        echo '    else { qrContainer.innerHTML = \'<div style="color:#ef4444;padding:20px">QR Code não disponível. Tente novamente.</div>\'; if(connData && (connData.error || connData.response)){ var dd = document.createElement("div"); dd.style.cssText = "font-size:12px;color:#991b1b;padding:0 20px 12px;word-break:break-word"; dd.textContent = "Detalhe: " + String(connData.error || "") + " " + (typeof connData.response === "string" ? connData.response.slice(0, 300) : ""); qrContainer.appendChild(dd); } }';
        echo '  })';
        echo '  .catch(function(e){ qrContainer.innerHTML = \'<div style="color:#ef4444;padding:20px">Erro: \' + e.message + \'</div>\'; });';
        echo '};';
        echo '';
        echo 'window.waInstSaveUsers = function(instanceId){';
        echo '  var sel = document.getElementById("waUsers_" + instanceId);';
        echo '  if(!sel){ return; }';
        echo '  var formData = new FormData();';
        echo '  formData.append("instance_id", instanceId);';
        echo '  var any = false;';
        echo '  for(var i=0; i<sel.options.length; i++){';
        echo '    if(sel.options[i].selected){ formData.append("user_ids[]", sel.options[i].value); any = true; }';
        echo '  }';
        echo '  if(!any){ formData.append("user_ids[]", ""); }'; // garante que o backend receba user_ids (vazio = desvincular todos)
        echo '  fetch("/admin_whatsapp_instance_link_post.php", {method:"POST", body: formData, headers:{"X-Requested-With":"XMLHttpRequest"}})';
        echo '  .then(function(r){ return r.json().catch(function(){ return {success:true}; }); })';
        echo '  .then(function(){ location.reload(); })';
        echo '  .catch(function(e){ alert("Erro ao salvar: " + e.message); });';
        echo '};';
        echo '';
        // Salvar o apelido (display_name) da instância — usado nos filtros do chat.
        echo 'window.waInstSaveAlias = function(instanceId){';
        echo '  var inp = document.getElementById("waAlias_" + instanceId);';
        echo '  if(!inp){ return; }';
        echo '  var formData = new FormData();';
        echo '  formData.append("instance_id", instanceId);';
        echo '  formData.append("display_name", inp.value);';
        echo '  fetch("/admin_whatsapp_instance_rename_post.php", {method:"POST", body: formData, headers:{"X-Requested-With":"XMLHttpRequest"}, credentials:"same-origin"})';
        // Lê como texto: se o servidor devolver HTML (sessão expirada/sem permissão), mostra isso em vez de "sumir".
        echo '  .then(function(r){ return r.text().then(function(t){ try { return JSON.parse(t); } catch(e){ return {success:false, error:"Resposta inesperada do servidor (HTTP " + r.status + "). Recarregue a página e tente de novo."}; } }); })';
        echo '  .then(function(d){ if(d.success){ inp.value = d.display_name || ""; inp.defaultValue = inp.value; alert("Apelido salvo: " + (inp.value || "(vazio)")); } else { alert("Erro ao salvar apelido: " + (d.error||"desconhecido")); } })';
        echo '  .catch(function(e){ alert("Erro ao salvar apelido: " + e.message); });';
        echo '};';
        // Enter no campo de apelido salva (não envia o formulário da página, que recarregava e "apagava" o texto).
        echo 'document.addEventListener("keydown", function(ev){ var t = ev.target; if (ev.key === "Enter" && t && t.id && t.id.indexOf("waAlias_") === 0) { ev.preventDefault(); window.waInstSaveAlias(parseInt(t.id.substring(8), 10)); } });';
        echo '';
        // Limpar conversas SOMENTE desta instância (escopo isolado). Só habilitado para desconectadas.
        echo 'window.waInstClearConversations = function(instanceName){';
        echo '  if(!confirm("Apagar TODAS as conversas e mensagens da instância \'" + instanceName + "\'?\\n\\nSomente esta instância será afetada. As demais permanecem intactas.\\nEsta ação é irreversível."))return;';
        echo '  var formData = new FormData();';
        echo '  formData.append("instance", instanceName);';
        echo '  fetch("/admin_whatsapp_instance_clear_conversations_post.php", {method:"POST", body: formData, headers:{"X-Requested-With":"XMLHttpRequest"}})';
        echo '  .then(function(r){ return r.json().catch(function(){ return {success:true}; }); })';
        echo '  .then(function(data){ if(data && data.success===false){ alert("Erro: " + (data.error||"falha ao limpar")); } else { alert(data && data.message ? data.message : "Conversas limpas."); } location.reload(); })';
        echo '  .catch(function(e){ alert("Erro: " + e.message); location.reload(); });';
        echo '};';
        echo '})();';
        echo '</script>';
        
        // --- Tabela de instâncias existentes ---
        if (count($linkedInstances) === 0) {
            echo '<div style="padding:20px;text-align:center;color:hsl(var(--muted-foreground))">';
            echo '<div style="font-size:13px">Nenhuma instância cadastrada ainda. Use o formulário acima para conectar o WhatsApp de um usuário.</div>';
            echo '</div>';
        } else {
            echo '<div style="overflow-x:auto">';
            echo '<table style="width:100%;font-size:13px">';
            echo '<thead><tr>';
            echo '<th style="text-align:left">Instância</th>';
            echo '<th style="text-align:left">Apelido</th>';
            echo '<th style="text-align:left">Número</th>';
            echo '<th style="text-align:left">Usuário</th>';
            echo '<th style="text-align:center">Status</th>';
            echo '<th style="text-align:center">Padrão</th>';
            echo '<th style="text-align:right">Ações</th>';
            echo '</tr></thead><tbody>';

            // Conexão real pelo watchdog (cache de 60 s) e números repetidos entre instâncias
            if (wa_watchdog_enabled()) {
                wa_watchdog_refresh(true);
            }
            $liDupMap = whatsapp_duplicate_number_map();
            
            foreach ($linkedInstances as $li) {
                $liName = (string)($li['instance_name'] ?? '');
                $liPhone = (string)($li['owner_phone_formatted'] ?: $li['owner_number'] ?: '-');
                $liConnStatus = (string)($li['connection_status'] ?? 'disconnected');
                $liIsDefault = (int)($li['is_default'] ?? 0);
                $liId = (int)($li['id'] ?? 0);
                $liWd = $liName !== '' ? wa_watchdog_get($liName) : null;
                // O watchdog pode estar atrasado logo depois de ler o QR Code: se ele diz
                // desconectada/aguardando QR, confere direto na API do WhatsApp antes de mostrar.
                if ($liWd && in_array($liWd['verdict'], ['dormant', 'awaiting_scan'], true)) {
                    try {
                        $liProbe = (new WhatsAppApi($baseUrlWA, $apiKeyWA, $liName))->connectionState();
                        $liProbeState = strtolower(trim((string)($liProbe['json']['instance']['state'] ?? ($liProbe['json']['state'] ?? ''))));
                        if (in_array($liProbeState, ['open', 'connected'], true)) {
                            $liWd['verdict'] = 'warming_up';
                            $liWd['state'] = 'open';
                            if ($liConnStatus !== 'connected') {
                                whatsapp_update_connection_status($liName, 'connected');
                            }
                        }
                    } catch (Throwable $e) {
                        // API do WhatsApp não respondeu: mantém o veredito do watchdog
                    }
                }
                if ($liWd) {
                    // Watchdog já leu o estado real: não precisa consultar a API do WhatsApp linha a linha
                    $liWdMap = ['open' => 'connected', 'connecting' => 'connecting'];
                    $liConnStatus = $liWdMap[$liWd['state']] ?? 'disconnected';
                }
                
                // Verificar status REAL via API do WhatsApp (atualiza banco se diferente)
                if ($liName !== '' && !$liWd) {
                    try {
                        $liApi = new WhatsAppApi($baseUrlWA, $apiKeyWA, $liName);
                        $liConnRes = $liApi->connectionState();
                        $liRealState = strtolower(trim((string)(
                            $liConnRes['json']['instance']['state'] 
                            ?? ($liConnRes['json']['state'] ?? '')
                        )));
                        whatsapp_health_record($liName, 'probe', whatsapp_health_normalize_state($liRealState));
                        
                        if (in_array($liRealState, ['open', 'connected'], true)) {
                            if ($liConnStatus !== 'connected') {
                                whatsapp_update_connection_status($liName, 'connected');
                            }
                            $liConnStatus = 'connected';
                        } elseif ($liRealState === 'connecting') {
                            $liConnStatus = 'connecting';
                        } else {
                            // close, closed, ou qualquer outro = desconectado
                            if ($liConnStatus === 'connected') {
                                whatsapp_update_connection_status($liName, 'disconnected');
                            }
                            $liConnStatus = 'disconnected';
                        }
                    } catch (Throwable $e) {
                        // Se falhou ao verificar, manter o que tá no banco
                    }
                }
                
                if ($liWd) {
                    // Veredito do watchdog (eventos reais), no lugar do "open" da API do WhatsApp
                    $liV = wa_watchdog_verdict_view($liWd['verdict']);
                    $liAgo = wa_watchdog_ago($liWd['last_event_seconds']);
                    $statusBadge = '<span title="' . h($liV['hint']) . '" style="display:inline-flex;align-items:center;gap:6px;font-size:12px;font-weight:700;padding:3px 10px;border-radius:12px;white-space:nowrap;background:' . $liV['bg'] . ';color:' . $liV['color'] . '"><span style="width:8px;height:8px;border-radius:50%;background:' . $liV['dot'] . '"></span>' . h($liV['label']) . '</span>';
                    if ($liAgo !== '' && in_array($liWd['verdict'], ['healthy', 'silent'], true)) {
                        $statusBadge .= '<div style="margin-top:3px;font-size:11px;color:hsl(var(--muted-foreground))">último evento ' . h($liAgo) . '</div>';
                    }
                    if ($liWd['verdict'] === 'silent') {
                        $statusBadge .= '<div style="margin-top:4px"><button type="button" class="btn" style="font-size:11px;padding:3px 10px;background:#f97316;color:#fff;border:none" onclick=\'mlWaHeal(' . h((string)json_encode($liName)) . ', this)\' title="Refaz a conexão sem QR Code">🔄 Reconectar (sem QR)</button></div>';
                    }
                } elseif ($liConnStatus === 'connected') {
                    $statusBadge = '<span style="color:hsl(142,76%,36%);font-weight:600">● Conectado</span>';
                } elseif ($liConnStatus === 'connecting') {
                    $statusBadge = '<span style="color:#f59e0b;font-weight:600">● Conectando</span>';
                } else {
                    $statusBadge = '<span style="color:#ef4444;font-weight:600">● Desconectado</span>';
                }
                if (!empty($liDupMap[$liName])) {
                    $statusBadge .= '<div style="margin-top:4px;font-size:11px;font-weight:700;color:#b91c1c" title="Duas instâncias com o mesmo número disputam a sessão e as mensagens somem. Desconecte/remova uma delas.">⚠️ Mesmo número de: ' . h(implode(', ', $liDupMap[$liName])) . '</div>';
                }
                $liDupNote = wa_pairing_duplicate_note($liName);
                if ($liDupNote !== null) {
                    $statusBadge .= '<div style="margin-top:4px;font-size:11px;font-weight:700;color:#b91c1c;max-width:260px;white-space:normal">⛔ ' . h($liDupNote) . '</div>';
                }
                // Saúde real (quedas/reconexões/falhas de envio): "Conectado" pode estar em loop.
                $liHealth = whatsapp_health_status($liName);
                if (!in_array($liHealth['level'], ['ok', 'unknown'], true)) {
                    $statusBadge .= '<div style="margin-top:4px;font-size:11px;font-weight:700;color:' . (whatsapp_health_is_blocking($liHealth['level']) ? '#ef4444' : '#f59e0b') . '" title="' . h($liHealth['message'] . ' ' . implode(' ', $liHealth['actions'])) . '">⚠️ ' . h($liHealth['title']) . '</div>';
                }
                
                $liDisplayName = (string)($li['display_name'] ?? '');
                echo '<tr>';
                echo '<td style="font-weight:600">' . h($liName) . '</td>';
                // Apelido editável (usado nos filtros do chat)
                echo '<td>';
                echo '<span style="display:inline-flex;align-items:center;gap:6px">';
                echo '<input type="text" id="waAlias_' . $liId . '" value="' . h($liDisplayName) . '" placeholder="ex: Atendimento Guethie" style="font-size:12px;padding:4px 8px;min-width:150px;border:1px solid hsl(var(--border));border-radius:6px">';
                echo '<button class="btn" type="button" style="font-size:11px;padding:4px 10px" onclick="waInstSaveAlias(' . $liId . ')">Salvar</button>';
                echo '</span>';
                echo '</td>';
                echo '<td>' . h($liPhone) . '</td>';
                echo '<td>';
                $liUserNames = trim((string)($li['linked_user_names'] ?? ''));
                if ($liUserNames !== '') {
                    echo h($liUserNames);
                } elseif (!empty($li['user_name'])) {
                    echo h((string)$li['user_name']);
                } else {
                    echo '<span style="color:hsl(var(--muted-foreground));font-style:italic">Sem vínculo</span>';
                }
                echo '</td>';
                echo '<td style="text-align:center">' . $statusBadge . '</td>';
                echo '<td style="text-align:center">' . ($liIsDefault ? '⭐' : '-') . '</td>';
                echo '<td style="text-align:right">';
                
                // Botão Reconectar (para qualquer instância, inclusive a padrão) — só com QR Code
                if ($waProv !== 'cloud') {
                    echo '<button type="button" class="btn" style="font-size:11px;padding:4px 10px;margin-right:6px" onclick="waInstReconnect(\'' . h($liName) . '\')">🔄 Reconectar</button>';
                } elseif (wa_cloud_instance($liName) === null) {
                    echo '<span style="font-size:11px;color:hsl(var(--muted-foreground));margin-right:6px" title="Número conectado pelo QR Code (Baileys/Evolution): não envia pela API oficial">fora da API oficial</span>';
                }

                // Sincronizar: reenvia ao sistema o que ficou só na API do WhatsApp (watchdog
                // /redispatch). Liberado 15 min depois da última reconexão/QR Code.
                if (wa_watchdog_enabled()) {
                    $liSync = wa_redispatch_status($liName);
                    if ($liSync['connected'] && $liSync['wait_seconds'] <= 0) {
                        echo '<a class="btn" href="/admin_whatsapp_sincronizar.php?instance=' . rawurlencode($liName) . '" style="font-size:11px;padding:4px 10px;margin-right:6px" title="Reenvia ao sistema reações e mensagens que o WhatsApp recebeu e não apareceram aqui">🔁 Sincronizar</a>';
                    } else {
                        $liSyncTxt = $liSync['connected'] ? '⏳ Sincronizar em ' . (int)ceil($liSync['wait_seconds'] / 60) . ' min' : '🔁 Sincronizar';
                        echo '<button type="button" class="btn" disabled style="font-size:11px;padding:4px 10px;margin-right:6px;opacity:.55;cursor:not-allowed" title="' . h($liSync['message']) . '">' . h($liSyncTxt) . '</button>';
                    }
                }

                // Trazer mensagens dos últimos dias para o Chat ao Vivo (app/wa_history_sync.php)
                if (function_exists('wa_hist_unsupported_reason') && wa_hist_unsupported_reason($liName) === '') {
                    echo '<a class="btn" href="/whatsapp_historico.php?de=config&amp;instance=' . rawurlencode($liName) . '" style="font-size:11px;padding:4px 10px;margin-right:6px" title="Traz para o Chat ao Vivo as mensagens dos últimos dias deste WhatsApp, sem desconectar">📥 Trazer histórico</a>';
                }

                // Botão Desconectar (logout sem remover o vínculo) — só quando conectada (não existe na API oficial)
                if ($liConnStatus === 'connected' && $waProv !== 'cloud') {
                    echo '<button type="button" class="btn" style="font-size:11px;padding:4px 10px;margin-right:6px;background:#f59e0b;color:white;border:none" onclick="waInstDisconnect(\'' . h($liName) . '\')">⏸ Desconectar</button>';
                }

                // Botão Limpar conversas — SÓ para instâncias DESCONECTADAS (escopo isolado por instância).
                if ($liConnStatus !== 'connected') {
                    echo '<button type="button" class="btn" style="font-size:11px;padding:4px 10px;margin-right:6px;background:#ef4444;color:white;border:none" onclick="waInstClearConversations(\'' . h($liName) . '\')" title="Apaga as conversas somente desta instância">🧹 Limpar conversas</button>';
                }

                if (!$liIsDefault) {
                    $liLinkedIds = whatsapp_instance_user_ids($liId);
                    // IMPORTANTE: não usar <form> aqui — esta tabela está dentro do
                    // #mainSettingsForm e forms aninhados são inválidos (o navegador
                    // ignora o interno e submete o principal). Usamos fetch via JS.
                    echo '<span style="display:inline-flex;align-items:center;gap:6px;vertical-align:middle">';
                    echo '<select id="waUsers_' . $liId . '" multiple size="1" style="min-width:170px;font-size:12px;padding:4px 8px" title="Segure Ctrl (ou Cmd) para selecionar vários">';
                    foreach ($availableUsers as $au) {
                        $sel = in_array((int)$au['id'], $liLinkedIds, true) ? ' selected' : '';
                        echo '<option value="' . (int)$au['id'] . '"' . $sel . '>' . h($au['name']) . '</option>';
                    }
                    echo '</select>';
                    echo '<button class="btn" type="button" style="font-size:11px;padding:4px 10px" onclick="waInstSaveUsers(' . $liId . ')">Salvar</button>';
                    echo '</span>';
                    echo ' <button type="button" class="btn" style="font-size:11px;padding:4px 10px;background:#ef4444;color:white;border:none" onclick="waInstRemove(\'' . h($liName) . '\',' . $liId . ')">Remover</button>';
                } else {
                    echo '<span style="font-size:12px;color:hsl(var(--muted-foreground))">Instância padrão</span>';
                }
                
                echo '</td>';
                echo '</tr>';
            }
            
            echo '</tbody></table>';
            echo '</div>';
            echo wa_watchdog_heal_js();
            if (wa_watchdog_enabled()) {
                echo '<div style="margin-top:10px;font-size:12px;color:hsl(var(--muted-foreground));line-height:1.6">';
                echo '<strong>Status pelo monitor de conexão:</strong> 🟢 Conectado = recebendo eventos · 🟠 Suspeita de queda = "conectado" sem eventos há mais de 30 min (use Reconectar sem QR) · 🟡 Aguardando QR Code · ⚪ Desconectada (sem sessão do WhatsApp; a instância continua ativa, use Reconectar).';
                echo '</div>';
            }
        }
        
        echo '</div>';
        echo '</div>';
        
        // Script para sub-abas
        echo '<script>';
        echo '(function(){';
        echo '  var waTabs = document.querySelectorAll(".waSubTab");';
        echo '  var waPanels = document.querySelectorAll(".waSubPanel");';
        echo '  waTabs.forEach(function(tab){';
        echo '    tab.addEventListener("click", function(e){';
        echo '      e.preventDefault();';
        echo '      var target = this.getAttribute("data-watab");';
        echo '      waTabs.forEach(function(t){ t.classList.remove("waActive"); });';
        echo '      waPanels.forEach(function(p){ p.classList.remove("waActive"); });';
        echo '      this.classList.add("waActive");';
        echo '      var panel = document.getElementById(target);';
        echo '      if(panel) panel.classList.add("waActive");';
        echo '    });';
        echo '  });';
        echo '})();';
        echo '</script>';
    } elseif ($sectionTitle === 'Consultas API') {
        // Aba de configuração dos provedores de validação de registros profissionais
        require_once __DIR__ . '/app/council_validator.php';
        
        $councilCfg = admin_settings_get_prefix('council_provider.');
        $councilProviders = council_get_providers_info();
        
        $cioKey      = $councilCfg['council_provider.consultario.api_key'] ?? '';
        $cioBaseUrl  = $councilCfg['council_provider.consultario.base_url'] ?? 'https://consultar.io/api/v1';
        $cioEnabled  = ($councilCfg['council_provider.consultario.enabled'] ?? '0') === '1';
        $cioPriority = (int)($councilCfg['council_provider.consultario.priority'] ?? 10);
        
        $isToken     = $councilCfg['council_provider.infosimples.api_token'] ?? '';
        $isBaseUrl   = $councilCfg['council_provider.infosimples.base_url'] ?? 'https://api.infosimples.com/api/v2/consultas';
        $isEnabled   = ($councilCfg['council_provider.infosimples.enabled'] ?? '0') === '1';
        $isPriority  = (int)($councilCfg['council_provider.infosimples.priority'] ?? 20);
        
        $pdEnabled   = ($councilCfg['council_provider.portal_direct.enabled'] ?? '1') === '1';
        $pdPriority  = (int)($councilCfg['council_provider.portal_direct.priority'] ?? 99);
        
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle">Validação de Registros Profissionais — Provedores de API</div>';
        
        echo '<div style="padding:14px;background:hsla(var(--primary)/.05);border:1px solid hsl(var(--primary));border-radius:8px;margin-bottom:16px">';
        echo '<div style="font-size:13px;color:hsl(var(--primary));line-height:1.6">';
        echo 'O sistema utiliza APIs especializadas para validar registros profissionais (CRP, CRN, COREN, CREFITO, CRM, CRO, CREA, OAB). ';
        echo 'Configure os provedores abaixo. O sistema tentará cada provedor em ordem de prioridade (menor = primeiro). Se um falhar, tenta o próximo automaticamente.';
        echo '</div>';
        echo '</div>';
        
        // Status dos provedores
        echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;margin-bottom:20px">';
        foreach ($councilProviders as $cp) {
            $statusColor = $cp['configured'] ? 'hsl(142 71% 45%)' : 'hsl(var(--muted-foreground))';
            $statusLabel = $cp['configured'] ? '✓ Ativo' : '○ Inativo';
            echo '<div style="padding:12px;border:1px solid hsl(var(--border));border-radius:8px;text-align:center">';
            echo '<div style="font-weight:700;font-size:14px">' . h($cp['name']) . '</div>';
            echo '<div style="font-size:12px;color:' . $statusColor . ';margin-top:4px;font-weight:600">' . $statusLabel . '</div>';
            echo '<div style="font-size:11px;color:hsl(var(--muted-foreground));margin-top:2px">Prioridade: ' . (int)$cp['priority'] . '</div>';
            echo '</div>';
        }
        echo '</div>';
        
        // Consultar.IO
        echo '<div style="padding:16px;background:hsl(var(--muted));border-radius:8px;margin-bottom:16px">';
        echo '<h3 style="font-size:16px;font-weight:700;margin-bottom:4px">🔑 Consultar.IO</h3>';
        echo '<div style="font-size:12px;color:hsl(var(--muted-foreground));margin-bottom:12px">Conselhos suportados: <strong>CRM, CRO</strong> · Custo: R$ 0,20/consulta · Auth: Token no header</div>';
        
        echo '<label style="display:flex;align-items:center;gap:8px;margin-bottom:12px">';
        echo '<input type="checkbox" name="settings[council_provider.consultario.enabled]" value="1"' . ($cioEnabled ? ' checked' : '') . ' style="width:18px;height:18px">';
        echo '<span style="font-weight:600">Habilitado</span>';
        echo '</label>';
        
        echo '<div style="display:grid;gap:12px;max-width:600px">';
        echo '<label>Token de API<input type="password" name="settings[council_provider.consultario.api_key]" value="' . h($cioKey) . '" placeholder="Insira o token de API" style="font-family:monospace"></label>';
        echo '<label>URL Base<input type="text" name="settings[council_provider.consultario.base_url]" value="' . h($cioBaseUrl) . '"></label>';
        echo '<label>Prioridade (menor = primeiro)<input type="number" name="settings[council_provider.consultario.priority]" value="' . $cioPriority . '" min="1" max="999" style="width:100px"></label>';
        echo '</div>';
        
        echo '<div style="margin-top:12px;padding:10px;background:#dbeafe;border-left:4px solid #3b82f6;border-radius:4px;font-size:12px;color:#1e40af">';
        echo '<strong>Documentação:</strong> <a href="https://docs.consultar.io/" target="_blank" style="color:#1e40af;text-decoration:underline">docs.consultar.io</a> · ';
        echo 'Obter token: <a href="https://consultar.io/painel/token/" target="_blank" style="color:#1e40af;text-decoration:underline">consultar.io/painel/token</a>';
        echo '</div>';
        echo '</div>';
        
        // Infosimples
        echo '<div style="padding:16px;background:hsl(var(--muted));border-radius:8px;margin-bottom:16px">';
        echo '<h3 style="font-size:16px;font-weight:700;margin-bottom:4px">🔑 Infosimples</h3>';
        echo '<div style="font-size:12px;color:hsl(var(--muted-foreground));margin-bottom:12px">Conselhos suportados: <strong>CRM, CRP, CRO, COREN</strong> (SP/PR) · Auth: Token na query</div>';
        
        echo '<label style="display:flex;align-items:center;gap:8px;margin-bottom:12px">';
        echo '<input type="checkbox" name="settings[council_provider.infosimples.enabled]" value="1"' . ($isEnabled ? ' checked' : '') . ' style="width:18px;height:18px">';
        echo '<span style="font-weight:600">Habilitado</span>';
        echo '</label>';
        
        echo '<div style="display:grid;gap:12px;max-width:600px">';
        echo '<label>Token de API<input type="password" name="settings[council_provider.infosimples.api_token]" value="' . h($isToken) . '" placeholder="Insira o token de API" style="font-family:monospace"></label>';
        echo '<label>URL Base<input type="text" name="settings[council_provider.infosimples.base_url]" value="' . h($isBaseUrl) . '"></label>';
        echo '<label>Prioridade (menor = primeiro)<input type="number" name="settings[council_provider.infosimples.priority]" value="' . $isPriority . '" min="1" max="999" style="width:100px"></label>';
        echo '</div>';
        
        echo '<div style="margin-top:12px;padding:10px;background:#dbeafe;border-left:4px solid #3b82f6;border-radius:4px;font-size:12px;color:#1e40af">';
        echo '<strong>Documentação:</strong> <a href="https://infosimples.com/consultas/" target="_blank" style="color:#1e40af;text-decoration:underline">infosimples.com/consultas</a> · ';
        echo 'Área do cliente: <a href="https://api.infosimples.com/" target="_blank" style="color:#1e40af;text-decoration:underline">api.infosimples.com</a>';
        echo '</div>';
        echo '</div>';
        
        // Portal Direto (Fallback)
        echo '<div style="padding:16px;background:hsl(var(--muted));border-radius:8px;margin-bottom:16px">';
        echo '<h3 style="font-size:16px;font-weight:700;margin-bottom:12px">🌐 Portal Direto (Fallback)</h3>';
        echo '<div style="font-size:13px;color:hsl(var(--muted-foreground));margin-bottom:12px">Consulta diretamente os portais oficiais dos conselhos via scraping. Usado como último recurso quando as APIs não estão disponíveis.</div>';
        
        echo '<label style="display:flex;align-items:center;gap:8px;margin-bottom:12px">';
        echo '<input type="checkbox" name="settings[council_provider.portal_direct.enabled]" value="1"' . ($pdEnabled ? ' checked' : '') . ' style="width:18px;height:18px">';
        echo '<span style="font-weight:600">Habilitado</span>';
        echo '</label>';
        
        echo '<div style="display:grid;gap:12px;max-width:600px">';
        echo '<label>Prioridade (menor = primeiro)<input type="number" name="settings[council_provider.portal_direct.priority]" value="' . $pdPriority . '" min="1" max="999" style="width:100px"></label>';
        echo '</div>';
        
        echo '<div style="margin-top:12px;padding:10px;background:#fef3c7;border-left:4px solid #f59e0b;border-radius:4px;font-size:12px;color:#92400e">';
        echo '<strong>⚠️ Limitações:</strong> Muitos portais possuem CAPTCHA, WAF ou são SPAs (Angular/React). A consulta direta pode falhar com frequência. Recomenda-se usar APIs especializadas como provedor primário.';
        echo '</div>';
        echo '</div>';
        
        // Links úteis
        echo '<div style="display:flex;gap:12px;flex-wrap:wrap;margin-top:16px">';
        echo '<a class="btn" href="/admin_council_providers.php">📊 Estatísticas de Consultas</a>';
        echo '<a class="btn" href="/admin_council_logs.php">📋 Logs de Validação</a>';
        echo '</div>';
        
        echo '</div>';
        
        // Botão salvar
        echo '<div style="display:flex;justify-content:flex-end;margin-top:20px">';
        echo '<button class="btn btnPrimary" type="submit">Salvar Configurações</button>';
        echo '</div>';
    } elseif ($sectionTitle === 'WhatsApp') {
        // Incluir conteúdo de gerenciamento de eventos WhatsApp diretamente
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle">Eventos WhatsApp</div>';
        
        echo '<div style="padding:16px;background:hsla(var(--primary)/.05);border:1px solid hsl(var(--primary));border-radius:8px;margin-bottom:16px">';
        echo '<div style="font-size:13px;color:hsl(var(--primary));line-height:1.6">';
        echo '<strong>📱 Sistema de Eventos WhatsApp</strong><br>';
        echo 'Gerencie mensagens automáticas baseadas em eventos do sistema.<br><br>';
        echo '<strong>Funcionalidades:</strong><br>';
        echo '• Templates configuráveis para profissionais e pacientes<br>';
        echo '• Variáveis dinâmicas (nome, data, links, etc)<br>';
        echo '• Anexos de arquivos (PDF, imagens, documentos)<br>';
        echo '• Links adicionais personalizados<br>';
        echo '• Log completo de envios para auditoria<br>';
        echo '• Ativar/desativar eventos individualmente';
        echo '</div>';
        echo '</div>';
        
        // Buscar eventos WhatsApp
        $stmtEvents = db()->query("
            SELECT 
                id,
                name,
                system_event,
                status,
                send_to_professional,
                send_to_patient,
                created_at
            FROM whatsapp_events
            ORDER BY name ASC
        ");
        $whatsappEvents = $stmtEvents->fetchAll();
        
        echo '<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:20px">';
        echo '<a class="btn btnPrimary" href="/admin_whatsapp_events_edit.php">+ Criar Evento</a>';
        echo '<a class="btn" href="/admin_whatsapp_teste_envio.php">⏱️ Envio de teste programado</a>';
        echo '<a class="btn" href="/admin_captacao_automatica.php">🤖 Captação automática (teste de grupos)</a>';
        echo '<a class="btn" href="/admin_wa_extensao.php">🧩 Extensão do WhatsApp (grupos)' . (function_exists('wa_ext_enabled') && wa_ext_enabled() ? ' · ligada' : '') . '</a>';
        echo '</div>';
        
        if (empty($whatsappEvents)) {
            echo '<div style="text-align:center;padding:40px;background:hsl(var(--muted));border:1px solid hsl(var(--border));border-radius:8px">';
            echo '<div style="font-size:48px;margin-bottom:16px">📭</div>';
            echo '<div style="font-size:16px;color:hsl(var(--muted-foreground));margin-bottom:16px">Nenhum evento configurado</div>';
            echo '<a class="btn btnPrimary" href="/admin_whatsapp_events_edit.php">Criar primeiro evento</a>';
            echo '</div>';
        } else {
            echo '<div style="overflow:auto">';
            echo '<table style="width:100%;border-collapse:collapse">';
            echo '<thead>';
            echo '<tr style="background:hsl(var(--muted));border-bottom:2px solid hsl(var(--border))">';
            echo '<th style="padding:12px;text-align:left;font-weight:600">Evento</th>';
            echo '<th style="padding:12px;text-align:left;font-weight:600">Evento do Sistema</th>';
            echo '<th style="padding:12px;text-align:left;font-weight:600">Destinatário</th>';
            echo '<th style="padding:12px;text-align:left;font-weight:600">Status</th>';
            echo '<th style="padding:12px;text-align:right;font-weight:600">Ações</th>';
            echo '</tr>';
            echo '</thead>';
            echo '<tbody>';
            
            foreach ($whatsappEvents as $evt) {
                $sendToProfessional = (bool)$evt['send_to_professional'];
                $sendToPatient = (bool)$evt['send_to_patient'];
                
                $recipientType = 'Nenhum';
                $recipientBadge = 'background:#6c757d;color:white';
                
                if ($sendToProfessional && $sendToPatient) {
                    $recipientType = 'Ambos';
                    $recipientBadge = 'background:#0dcaf0;color:white';
                } elseif ($sendToProfessional) {
                    $recipientType = 'Profissional';
                    $recipientBadge = 'background:#0d6efd;color:white';
                } elseif ($sendToPatient) {
                    $recipientType = 'Paciente';
                    $recipientBadge = 'background:#198754;color:white';
                }
                
                $statusBadge = $evt['status'] === 'active' 
                    ? '<span style="padding:4px 8px;border-radius:4px;font-size:12px;font-weight:600;background:#198754;color:white">Ativo</span>'
                    : '<span style="padding:4px 8px;border-radius:4px;font-size:12px;font-weight:600;background:#6c757d;color:white">Inativo</span>';
                
                echo '<tr style="border-bottom:1px solid hsl(var(--border))">';
                echo '<td style="padding:12px"><strong>' . h($evt['name']) . '</strong></td>';
                echo '<td style="padding:12px"><code style="background:hsl(var(--muted));padding:2px 6px;border-radius:4px;font-size:12px">' . h($evt['system_event']) . '</code></td>';
                echo '<td style="padding:12px"><span style="padding:4px 8px;border-radius:4px;font-size:12px;font-weight:600;' . $recipientBadge . '">' . h($recipientType) . '</span></td>';
                echo '<td style="padding:12px">' . $statusBadge . '</td>';
                echo '<td style="padding:12px;text-align:right">';
                echo '<a class="btn btnSmall" href="/admin_whatsapp_events_edit.php?id=' . (int)$evt['id'] . '">Editar</a> ';
                echo '<button class="btn btnSmall btnDanger" onclick="deleteWhatsAppEvent(' . (int)$evt['id'] . ', \'' . h($evt['name']) . '\')">Excluir</button>';
                echo '</td>';
                echo '</tr>';
            }
            
            echo '</tbody>';
            echo '</table>';
            echo '</div>';
        }
        
        echo '<script>';
        echo 'function deleteWhatsAppEvent(eventId, eventName) {';
        echo '  if (!confirm("Tem certeza que deseja excluir o evento \\"" + eventName + "\\"?\\n\\nEsta ação não pode ser desfeita.")) return;';
        echo '  fetch("/admin_whatsapp_events_delete_post.php", {';
        echo '    method: "POST",';
        echo '    headers: {"Content-Type": "application/x-www-form-urlencoded"},';
        echo '    body: "id=" + eventId';
        echo '  })';
        echo '  .then(response => response.json())';
        echo '  .then(data => {';
        echo '    if (data.success) {';
        echo '      window.location.reload();';
        echo '    } else {';
        echo '      alert("Erro ao excluir evento: " + (data.error || "Erro desconhecido"));';
        echo '    }';
        echo '  })';
        echo '  .catch(error => {';
        echo '    alert("Erro ao excluir evento: " + error.message);';
        echo '  });';
        echo '}';
        echo '</script>';
        
        echo '</div>';
    } elseif ($sectionTitle === 'E-mail') {
        // Incluir conteúdo de gerenciamento de eventos de E-mail diretamente
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle">Eventos de E-mail</div>';
        
        echo '<div style="padding:16px;background:hsla(var(--primary)/.05);border:1px solid hsl(var(--primary));border-radius:8px;margin-bottom:16px">';
        echo '<div style="font-size:13px;color:hsl(var(--primary));line-height:1.6">';
        echo '<strong>📧 Sistema de Eventos de E-mail</strong><br>';
        echo 'Gerencie e-mails automáticos baseados em eventos do sistema.<br><br>';
        echo '<strong>Funcionalidades:</strong><br>';
        echo '• Templates HTML configuráveis para profissionais e pacientes<br>';
        echo '• Variáveis dinâmicas (nome, data, links, etc)<br>';
        echo '• Anexos de arquivos (PDF, imagens, documentos)<br>';
        echo '• Links adicionais personalizados<br>';
        echo '• Log completo de envios para auditoria<br>';
        echo '• Ativar/desativar eventos individualmente';
        echo '</div>';
        echo '</div>';
        
        // Buscar eventos de E-mail
        $stmtEmailEvents = db()->query("
            SELECT 
                id,
                name,
                system_event,
                status,
                send_to_professional,
                send_to_patient,
                created_at
            FROM email_events
            ORDER BY name ASC
        ");
        $emailEvents = $stmtEmailEvents->fetchAll();
        
        echo '<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:20px">';
        echo '<a class="btn btnPrimary" href="/admin_email_events_edit.php">+ Criar Evento</a>';
        echo '</div>';
        
        if (empty($emailEvents)) {
            echo '<div style="text-align:center;padding:40px;background:hsl(var(--muted));border:1px solid hsl(var(--border));border-radius:8px">';
            echo '<div style="font-size:48px;margin-bottom:16px">📧</div>';
            echo '<div style="font-size:16px;color:hsl(var(--muted-foreground));margin-bottom:16px">Nenhum evento configurado</div>';
            echo '<a class="btn btnPrimary" href="/admin_email_events_edit.php">Criar primeiro evento</a>';
            echo '</div>';
        } else {
            echo '<div style="overflow:auto">';
            echo '<table style="width:100%;border-collapse:collapse">';
            echo '<thead>';
            echo '<tr style="background:hsl(var(--muted));border-bottom:2px solid hsl(var(--border))">';
            echo '<th style="padding:12px;text-align:left;font-weight:600">Evento</th>';
            echo '<th style="padding:12px;text-align:left;font-weight:600">Evento do Sistema</th>';
            echo '<th style="padding:12px;text-align:left;font-weight:600">Destinatário</th>';
            echo '<th style="padding:12px;text-align:left;font-weight:600">Status</th>';
            echo '<th style="padding:12px;text-align:right;font-weight:600">Ações</th>';
            echo '</tr>';
            echo '</thead>';
            echo '<tbody>';
            
            foreach ($emailEvents as $evt) {
                $sendToProfessional = (bool)$evt['send_to_professional'];
                $sendToPatient = (bool)$evt['send_to_patient'];
                
                $recipientType = 'Nenhum';
                $recipientBadge = 'background:#6c757d;color:white';
                
                if ($sendToProfessional && $sendToPatient) {
                    $recipientType = 'Ambos';
                    $recipientBadge = 'background:#0dcaf0;color:white';
                } elseif ($sendToProfessional) {
                    $recipientType = 'Profissional';
                    $recipientBadge = 'background:#0d6efd;color:white';
                } elseif ($sendToPatient) {
                    $recipientType = 'Paciente';
                    $recipientBadge = 'background:#198754;color:white';
                }
                
                $statusBadge = $evt['status'] === 'active' 
                    ? '<span style="padding:4px 8px;border-radius:4px;font-size:12px;font-weight:600;background:#198754;color:white">Ativo</span>'
                    : '<span style="padding:4px 8px;border-radius:4px;font-size:12px;font-weight:600;background:#6c757d;color:white">Inativo</span>';
                
                echo '<tr style="border-bottom:1px solid hsl(var(--border))">';
                echo '<td style="padding:12px"><strong>' . h($evt['name']) . '</strong></td>';
                echo '<td style="padding:12px"><code style="background:hsl(var(--muted));padding:2px 6px;border-radius:4px;font-size:12px">' . h($evt['system_event']) . '</code></td>';
                echo '<td style="padding:12px"><span style="padding:4px 8px;border-radius:4px;font-size:12px;font-weight:600;' . $recipientBadge . '">' . h($recipientType) . '</span></td>';
                echo '<td style="padding:12px">' . $statusBadge . '</td>';
                echo '<td style="padding:12px;text-align:right">';
                echo '<a class="btn btnSmall" href="/admin_email_events_edit.php?id=' . (int)$evt['id'] . '">Editar</a> ';
                echo '<button class="btn btnSmall btnDanger" onclick="deleteEmailEvent(' . (int)$evt['id'] . ', \'' . h($evt['name']) . '\')">Excluir</button>';
                echo '</td>';
                echo '</tr>';
            }
            
            echo '</tbody>';
            echo '</table>';
            echo '</div>';
        }
        
        echo '<script>';
        echo 'function deleteEmailEvent(eventId, eventName) {';
        echo '  if (!confirm("Tem certeza que deseja excluir o evento \\"" + eventName + "\\"?\\n\\nEsta ação não pode ser desfeita.")) return;';
        echo '  fetch("/admin_email_events_delete_post.php", {';
        echo '    method: "POST",';
        echo '    headers: {"Content-Type": "application/x-www-form-urlencoded"},';
        echo '    body: "id=" + eventId';
        echo '  })';
        echo '  .then(response => response.json())';
        echo '  .then(data => {';
        echo '    if (data.success) {';
        echo '      window.location.reload();';
        echo '    } else {';
        echo '      alert("Erro ao excluir evento: " + (data.error || "Erro desconhecido"));';
        echo '    }';
        echo '  })';
        echo '  .catch(error => {';
        echo '    alert("Erro ao excluir evento: " + error.message);';
        echo '  });';
        echo '}';
        echo '</script>';
        
        echo '</div>';
    } else {
        // Abas normais de configuração
        echo '<div class="formSection">';
        echo '<div class="formSectionTitle">' . h($sectionTitle) . '</div>';
        echo '<div style="display:grid;gap:12px">';
        
        foreach ($sectionData['keys'] as $key) {
            if (!isset($fields[$key])) continue;
            $label = $fields[$key];
            $val = $settings[$key] ?? '';
            $isSensitive = in_array($key, ['cron.token', 'smtp.in.password', 'smtp.out.password', 'openai.api_key', 'baileys.api_key', 'zapsign.api_token'], true);
            $isTemplate = str_contains($key, 'template') || $key === 'openai.extract_prompt';
            
            if ($isSensitive) {
                $hasValue = !empty($val);
                $maskedValue = $hasValue ? str_repeat('•', 32) : '';
                $fieldId = 'field_' . str_replace('.', '_', $key);
                
                echo '<label>' . h($label);
                echo '<div style="position:relative">';
                echo '<input type="password" id="' . $fieldId . '" name="settings[' . h($key) . ']" value="' . h($val) . '" placeholder="' . ($hasValue ? $maskedValue : '(vazio - preencha para alterar)') . '" style="padding-right:80px">';
                if ($hasValue) {
                    echo '<button type="button" onclick="togglePassword(\'' . $fieldId . '\')" style="position:absolute;right:8px;top:50%;transform:translateY(-50%);background:hsl(var(--primary));color:white;border:none;padding:4px 10px;border-radius:4px;font-size:12px;cursor:pointer">Revelar</button>';
                }
                echo '</div>';
                echo '<span class="helpText">Deixe vazio para manter o valor atual</span>';
                echo '</label>';
            } elseif ($isTemplate) {
                echo '<label>' . h($label) . '<textarea name="settings[' . h($key) . ']" rows="4" placeholder="(configure)">' . h($val) . '</textarea></label>';
            } else {
                echo '<label>' . h($label) . '<input name="settings[' . h($key) . ']" value="' . h($val) . '"></label>';
            }
        }
        if ($sectionTitle === 'Privacidade / LGPD') {
            // Endereços públicos (sem login) para o site e para o app da Meta
            $lgBase = function_exists('public_base_url') ? public_base_url() : '';
            echo '<div class="helpText" style="line-height:1.7">Páginas públicas (sem login): ';
            foreach (['/privacidade' => 'Política de Privacidade', '/termos' => 'Termos de Uso', '/lgpd' => 'LGPD', '/exclusao-de-dados' => 'Exclusão de dados'] as $lgPath => $lgName) {
                echo '<a href="' . h($lgPath) . '" target="_blank" rel="noopener">' . h($lgName) . '</a> · ';
            }
            echo '<br>No app da Meta (Configurações → Básico): URL da Política de Privacidade <code>' . h($lgBase . '/privacidade') . '</code>, '
                . 'Termos de Serviço <code>' . h($lgBase . '/termos') . '</code> e URL de solicitação de exclusão de dados <code>' . h($lgBase . '/meta_exclusao_dados.php') . '</code>.</div>';
        }
        
        echo '</div>';
        echo '</div>';
    }
    
    echo '</div>';
    $idx++;
}

echo '<div style="display:flex;justify-content:flex-end;margin-top:20px">';
echo '<button class="btn btnPrimary" type="button" onclick="document.getElementById(\'mainSettingsForm\').submit()">Salvar Configurações</button>';
echo '</div>';
echo '</form>';
// Formulário da aba Ambiente / Banco (fora do principal: os campos usam form="dbEnvForm")
echo '<form id="dbEnvForm" method="post" action="/admin_db_environment_post.php" onsubmit="var c=this.querySelector(\'[name=db_environment]:checked\')||document.querySelector(\'[form=dbEnvForm][name=db_environment]:checked\');'
    . 'return confirm(\'Trocar o banco do sistema para \' + (c ? c.parentNode.querySelector(\'strong\').textContent : \'?\') + \'?\\n\\nVocê será deslogado e vai entrar de novo com um usuário desse banco.\');"></form>';

echo '</section>';
echo '</div>';

view_footer();
?>

<script>
(function(){
  var tabs = document.querySelectorAll(".configTab");
  var panels = document.querySelectorAll(".configPanel");
  
  tabs.forEach(function(tab){
    tab.addEventListener("click", function(e){
      e.preventDefault();
      var targetId = this.getAttribute("data-tab");
      var targetPanel = document.getElementById(targetId);
      
      tabs.forEach(function(t){ t.classList.remove("isActive"); });
      panels.forEach(function(p){ p.classList.remove("isActive"); });
      
      this.classList.add("isActive");
      if(targetPanel){
        targetPanel.classList.add("isActive");
      }
      // Celular: as abas rolam para o lado; deixa a escolhida à vista
      try { this.scrollIntoView({inline: "nearest", block: "nearest"}); } catch (err) {}
    });
  });

  // Link direto (ex.: alerta do monitor de WhatsApp): ?aba=whatsapp-instancias
  try {
    var aba = new URLSearchParams(location.search).get("aba") || "";
    if (aba.indexOf("whatsapp") === 0) {
      tabs.forEach(function(t){
        var sp = t.querySelector("span");
        if (sp && sp.textContent.trim() === "WhatsApp Conexão") { t.click(); }
      });
      if (aba === "whatsapp-instancias") {
        var st = document.querySelector('.waSubTab[data-watab="waInst"]');
        if (st) { st.click(); }
      }
    }
  } catch (e) {}
})();

function togglePassword(fieldId){
  var field = document.getElementById(fieldId);
  var button = field.nextElementSibling;
  if(field.type === "password"){
    field.type = "text";
    button.textContent = "Ocultar";
  } else {
    field.type = "password";
    button.textContent = "Revelar";
  }
}

function toggleAccordion(header){
  var content = header.nextElementSibling;
  var isOpen = header.classList.contains("isOpen");
  if(isOpen){
    header.classList.remove("isOpen");
    content.classList.remove("isOpen");
  }else{
    header.classList.add("isOpen");
    content.classList.add("isOpen");
  }
}

function submitZapSignConfig(){
  var form = document.createElement('form');
  form.method = 'post';
  form.action = '/zapsign_config_save_post.php';
  
  var token = document.getElementById('zap_api_token');
  if(token){
    var input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'api_token';
    input.value = token.value;
    form.appendChild(input);
  }
  
  var sandbox = document.getElementById('zap_sandbox_mode');
  if(sandbox && sandbox.checked){
    var input2 = document.createElement('input');
    input2.type = 'hidden';
    input2.name = 'sandbox_mode';
    input2.value = '1';
    form.appendChild(input2);
  }
  
  document.body.appendChild(form);
  form.submit();
}

function submitZapSignCreateDoc(){
  var form = document.createElement('form');
  form.method = 'post';
  form.action = '/admin_zapsign_create_doc_post.php';
  
  var fields = {
    'name': 'zap_doc_name',
    'lang': 'zap_doc_lang',
    'url_pdf': 'zap_doc_url_pdf',
    'url_docx': 'zap_doc_url_docx',
    'markdown_text': 'zap_doc_markdown',
    'signer1_name': 'zap_doc_signer1_name',
    'signer1_email': 'zap_doc_signer1_email',
    'signer2_name': 'zap_doc_signer2_name',
    'signer2_email': 'zap_doc_signer2_email'
  };
  
  for(var name in fields){
    var el = document.getElementById(fields[name]);
    if(el && el.value){
      var input = document.createElement('input');
      input.type = 'hidden';
      input.name = name;
      input.value = el.value;
      form.appendChild(input);
    }
  }
  
  var disableEmails = document.getElementById('zap_doc_disable_emails');
  if(disableEmails && disableEmails.checked){
    var input3 = document.createElement('input');
    input3.type = 'hidden';
    input3.name = 'disable_signer_emails';
    input3.value = '1';
    form.appendChild(input3);
  }
  
  document.body.appendChild(form);
  form.submit();
}

function submitZapSignDetailDoc(){
  var form = document.createElement('form');
  form.method = 'post';
  form.action = '/admin_zapsign_detail_doc_post.php';
  
  var token = document.getElementById('zap_doc_token_detail');
  if(token && token.value){
    var input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'doc_token';
    input.value = token.value;
    form.appendChild(input);
  }
  
  document.body.appendChild(form);
  form.submit();
}
</script><?php
