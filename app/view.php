<?php

declare(strict_types=1);

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function view_header(string $title): void
{
    $user = auth_user();
    $flashError = flash_get('error');
    $flashSuccess = flash_get('success');

    // Menu específico para profissionais
    $isProfessional = false;
    if ($user) {
        $roleStmt = db()->prepare("
            SELECT r.slug 
            FROM user_roles ur 
            INNER JOIN roles r ON r.id = ur.role_id 
            WHERE ur.user_id = ?
        ");
        $roleStmt->execute([$user['id']]);
        $userRoles = $roleStmt->fetchAll(PDO::FETCH_COLUMN);
        // Roles administrativas que dão acesso ao menu completo (perfis reestruturados)
        $adminRoles = ['admin', 'captador', 'admissao', 'financeiro', 'auditoria'];
        $hasAdminRole = !empty(array_intersect($userRoles, $adminRoles));
        // Fallback: qualquer role que nao seja profissional/paciente e administrativa
        if (!$hasAdminRole) {
            foreach ($userRoles as $r) {
                if ($r !== 'profissional' && $r !== 'paciente' && $r !== '') {
                    $hasAdminRole = true;
                    break;
                }
            }
        }
        // So mostra menu de profissional se NAO tiver nenhuma role administrativa
        $isProfessional = in_array('profissional', $userRoles, true) && !$hasAdminRole;
    }
    
    if ($isProfessional) {
        $menuItems = [
            ['title' => 'Meus Registros', 'path' => '/profissional_registros.php'],
        ];
        if ((string)admin_setting_get('feature.profissional_acesso_agendamentos', '0') === '1') {
            $menuItems[] = ['title' => 'Agendamentos', 'path' => '/profissional_agendamentos.php'];
        }
        if ((string)admin_setting_get('feature.profissional_acesso_recebimentos', '0') === '1') {
            $menuItems[] = ['title' => 'Recebimentos', 'path' => '/profissional_recebimentos.php'];
        }
        $menuItems[] = ['title' => 'WhatsApp', 'path' => '/my_whatsapp.php'];
        $menuItems[] = ['title' => 'Minha Conta', 'path' => '/my_account.php'];
    } else {
        // Buscar permissoes do usuario para filtrar menu
        $userPerms = [];
        if ($user) {
            try { $userPerms = rbac_user_permissions((int)$user['id']); } catch (Throwable $e) {}
        }

        // Mapeamento: item do menu => permissao necessaria
        // null = sempre visivel, string|array = exige uma dessas permissoes
        $allMenuItems = [
            ['title' => 'Dashboard', 'path' => '/dashboard.php', 'perm' => null],
            ['title' => 'Captação', 'path' => '/demands_list.php', 'perm' => 'demands.manage'],
            ['title' => 'Autorização', 'path' => '/authorization_list.php', 'perm' => 'demands.manage'],
            ['title' => 'Pré-admissão', 'path' => '/pre_admissao.php', 'perm' => 'demands.manage'],
            ['title' => 'Monitoramento', 'path' => '/monitoramento.php', 'perm' => 'demands.manage'],
            ['title' => 'Sessoes', 'path' => '/admin_professional_sessions.php', 'perm' => 'appointments.manage'],
            ['title' => 'Candidaturas', 'path' => '/professional_applications_list.php', 'perm' => 'professional_applications.manage'],
            ['title' => 'Pacientes', 'path' => '/patients_list.php', 'perm' => 'patients.manage'],
            ['title' => 'Pacientes Pendentes', 'path' => '/patient_pre_registrations_list.php', 'perm' => 'patients.manage'],
            ['title' => 'Profissionais', 'path' => '/users_list.php?role=profissional', 'perm' => 'users.manage'],
            ['title' => 'Cadastros Pendentes', 'path' => '/professional_pre_registrations_list.php', 'perm' => 'users.manage'],
            ['title' => 'Documentos', 'path' => '/documents_list.php', 'perm' => 'documents.manage'],
            ['title' => 'Faturamento', 'path' => '/faturamento_list.php', 'perm' => 'faturamento.manage'],
            ['title' => 'Fechamento Mensal', 'path' => '/faturamento_fechamento.php', 'perm' => 'billing.closure.manage'],
            ['title' => 'Financeiro', 'path' => '/finance_dashboard.php', 'perm' => 'finance.manage'],
            ['title' => 'Fechamento Financeiro', 'path' => '/financeiro_fechamento.php', 'perm' => 'finance.manage'],
            ['title' => 'Lançamentos', 'path' => '/finance_entries_list.php', 'perm' => 'finance.manage'],
            ['title' => 'Contas a Receber', 'path' => '/finance_receivable_list.php', 'perm' => 'finance.manage'],
            ['title' => 'Contas a Pagar', 'path' => '/finance_payable_list.php', 'perm' => 'finance.manage'],
            ['title' => 'Notas Fiscais', 'path' => '/finance_invoices_list.php', 'perm' => 'finance.manage'],
            ['title' => 'RH', 'path' => '/hr_dashboard.php', 'perm' => 'hr.manage'],
            ['title' => 'Usuários', 'path' => '/users_list.php', 'perm' => 'users.manage'],
            ['title' => 'Chat ao Vivo', 'path' => '/chat_web.php', 'perm' => 'chat.manage'],
            // Conversa entre a equipe, dentro do sistema (sem WhatsApp): app/internal_chat.php
            ['title' => 'Chat Interno', 'path' => '/internal_chat.php', 'perm' => null],
            ['title' => 'Contatos', 'path' => '/imported_contacts_list.php', 'perm' => ['chat.manage', 'demands.manage']],
            // Cadastros básicos usados na captação (captador tem 'cadastros.manage').
            ['title' => 'Especialidades', 'path' => '/specialties_list.php', 'perm' => ['admin.settings.manage', 'cadastros.manage']],
            ['title' => 'Tipos de Serviço', 'path' => '/service_types_list.php', 'perm' => ['admin.settings.manage', 'cadastros.manage']],
            ['title' => 'Operadoras', 'path' => '/health_insurers_config.php', 'perm' => ['admin.settings.manage', 'cadastros.manage']],
            ['title' => 'Clientes', 'path' => '/clients_config.php', 'perm' => ['admin.settings.manage', 'cadastros.manage']],
            ['title' => 'Polos', 'path' => '/polos_config.php', 'perm' => ['admin.settings.manage', 'cadastros.manage']],
            ['title' => 'Pendências', 'path' => '/pending_items_list.php', 'perm' => null],
            ['title' => 'WhatsApp', 'path' => '/my_whatsapp.php', 'perm' => null],
            ['title' => 'Integrações', 'path' => '/admin_integrations_hub.php', 'perm' => 'admin.settings.manage'],
            ['title' => 'Configurações', 'path' => '/admin_settings.php', 'perm' => 'admin.settings.manage'],
        ];

        // Roles com acesso total ao menu (apenas admin)
        $isFullAccess = !empty(array_intersect($userRoles, ['admin']));

        $menuItems = [];
        foreach ($allMenuItems as $item) {
            if ($isFullAccess || $item['perm'] === null) {
                $menuItems[] = ['title' => $item['title'], 'path' => $item['path']];
            } elseif (is_array($item['perm'])) {
                // Qualquer uma das permissoes listadas da acesso
                if (!empty(array_intersect($item['perm'], $userPerms))) {
                    $menuItems[] = ['title' => $item['title'], 'path' => $item['path']];
                }
            } elseif (in_array($item['perm'], $userPerms, true)) {
                $menuItems[] = ['title' => $item['title'], 'path' => $item['path']];
            }
        }

        // Garantir que pelo menos Dashboard apareca
        if (empty($menuItems)) {
            $menuItems[] = ['title' => 'Dashboard', 'path' => '/dashboard.php'];
        }
    }

    echo '<!doctype html>';
    echo '<html lang="pt-BR">';
    echo '<head>';
    echo '<meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">';
    echo '<title>' . h($title) . '</title>';
    echo pwa_head_tags();
    echo '<style>';
    echo "@import url('https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap');";
    echo ':root{--background:0 0% 100%;--foreground:0 0% 0%;--card:0 0% 100%;--card-foreground:0 0% 0%;--popover:0 0% 100%;--popover-foreground:0 0% 0%;--primary:180 65% 46%;--primary-foreground:0 0% 100%;--primary-dark:180 71% 36%;--primary-darker:180 71% 28%;--secondary:216 33% 97%;--secondary-foreground:0 0% 0%;--muted:216 33% 97%;--muted-foreground:0 0% 35%;--accent:180 65% 95%;--accent-foreground:180 71% 28%;--destructive:0 65% 55%;--destructive-foreground:0 0% 100%;--warning:36 90% 55%;--warning-foreground:0 0% 100%;--info:210 70% 55%;--info-foreground:0 0% 100%;--success:180 65% 46%;--success-foreground:0 0% 100%;--border:216 20% 90%;--input:216 20% 90%;--ring:180 65% 46%;--radius:0.625rem;--shadow-card:0 1px 3px 0 rgba(0,0,0,.06),0 1px 2px -1px rgba(0,0,0,.06);--shadow-card-hover:0 4px 12px 0 rgba(0,0,0,.08),0 2px 4px -1px rgba(0,0,0,.06);--shadow-elevated:0 10px 25px -5px rgba(0,0,0,.08),0 8px 10px -6px rgba(0,0,0,.04);--text:hsl(var(--foreground));--mutedText:hsl(var(--muted-foreground));--cardBorder:hsl(var(--border));}';
    echo '*{box-sizing:border-box;border-color:hsl(var(--border))}';
    echo 'html,body{height:100%}';
    echo 'body{margin:0;font-family:Inter,ui-sans-serif,system-ui,-apple-system,Segoe UI,Roboto,Helvetica,Arial;min-height:100vh;color:hsl(var(--foreground));background:hsl(var(--background));font-size:17px;}';
    echo 'body:before{display:none}';
    echo 'body:after{display:none}';
    echo 'a{color:hsl(var(--foreground));text-decoration:none} a:hover{text-decoration:underline}';
    echo '.appShell{display:flex;min-height:100vh}';
    echo '.sidebar{position:fixed;left:0;top:0;z-index:40;height:100vh;width:260px;background:hsl(var(--card));border-right:1px solid hsl(var(--border));display:flex;flex-direction:column;transition:width .3s ease}';
    echo '.sidebar.isCollapsed{width:72px}';
    echo '.sidebarHeader{display:flex;align-items:center;gap:12px;padding:0 18px;height:64px;border-bottom:1px solid hsl(var(--border));flex:0 0 auto}';
    echo '.logoMark{display:flex;align-items:center;justify-content:center;width:36px;height:36px;border-radius:12px;background:transparent;border:1px solid hsl(var(--border));flex:0 0 auto}';
    echo '.logoMark span{display:block;width:18px;height:18px;border-radius:6px;background:hsl(var(--primary))}';
    echo '.logoText{font-weight:800;font-size:15px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}';
    echo '.logoText em{font-style:normal;color:hsl(var(--primary))}';
    echo '.sidebarNav{flex:1 1 auto;overflow-x:visible;overflow-y:auto;padding:14px 12px;display:flex;flex-direction:column;gap:6px}';
    echo '.navItem{display:flex;align-items:center;gap:12px;padding:10px 12px;border-radius:12px;font-size:15px;font-weight:600;color:hsl(var(--muted-foreground));transition:background .15s ease,color .15s ease}';
    echo '.navItem:hover{background:hsl(var(--accent));color:hsl(var(--accent-foreground));text-decoration:none}';
    echo '.navItem.isActive{background:hsl(var(--primary));color:hsl(var(--primary-foreground));box-shadow:0 1px 2px rgba(0,0,0,.06)}';
    echo '.navIcon{width:22px;height:22px;border-radius:6px;background:hsl(var(--primary));flex:0 0 auto;display:flex;align-items:center;justify-content:center;color:white;font-size:11px;font-weight:700}';
    echo '.navChevron{font-size:10px;margin-left:auto;transition:transform .2s ease;color:currentColor}';
    echo '.navItemWithSubmenu{position:relative;overflow:visible}';
    echo '.navItemWithSubmenu:hover .navSubmenu,.navItemWithSubmenu:focus-within .navSubmenu{display:block;opacity:1;visibility:visible}';
    echo '.navSubmenu{display:block;opacity:0;visibility:hidden;position:absolute;left:calc(100% + 8px);top:0;min-width:220px;background:hsl(var(--card));border:1px solid hsl(var(--border));border-radius:12px;box-shadow:0 4px 16px rgba(0,0,0,.15);padding:8px;z-index:9999;transition:opacity .2s ease,visibility .2s ease;pointer-events:auto}';
    echo '.navSubmenu:hover{opacity:1;visibility:visible}';
    echo '.navSubItem{display:flex;align-items:center;gap:10px;padding:10px 14px;border-radius:8px;color:hsl(var(--muted-foreground));transition:background .15s ease,color .15s ease;text-decoration:none;font-size:14px;font-weight:500;white-space:nowrap}';
    echo '.navSubItem:hover{background:hsla(var(--primary)/.08);color:hsl(var(--foreground));text-decoration:none}';
    echo '.navSubItem.isActive{background:hsl(var(--primary));color:hsl(var(--primary-foreground))}';
    echo '.navSubItem .navIcon{width:18px;height:18px}';
    echo '.navSubItem .navIcon svg{width:14px;height:14px}';
    echo '.sidebarUser{border-top:1px solid hsl(var(--border));padding:12px;flex:0 0 auto}';
    echo '.userRow{display:flex;align-items:center;gap:12px}';
    echo '.avatar{width:36px;height:36px;border-radius:12px;background:transparent;border:1px solid hsl(var(--border));display:flex;align-items:center;justify-content:center;color:hsl(var(--foreground));font-weight:800;font-size:12px;flex:0 0 auto}';
    echo '.userMeta{min-width:0}';
    echo '.userName{font-size:13px;font-weight:700;color:hsl(var(--foreground));white-space:nowrap;overflow:hidden;text-overflow:ellipsis}';
    echo '.userEmail{font-size:12px;color:hsl(var(--muted-foreground));white-space:nowrap;overflow:hidden;text-overflow:ellipsis}';
    echo '.collapseBtn{position:absolute;right:-12px;top:84px;width:26px;height:26px;border-radius:999px;border:1px solid hsl(var(--border));background:hsl(var(--card));display:flex;align-items:center;justify-content:center;box-shadow:0 1px 2px rgba(0,0,0,.06);cursor:pointer}';
    echo '.collapseBtn:hover{background:hsl(var(--accent))}';
    echo '.collapseChevron{width:0;height:0;border-top:5px solid transparent;border-bottom:5px solid transparent;border-right:6px solid hsl(var(--muted-foreground));transition:transform .2s ease}';
    echo '.sidebar.isCollapsed .collapseChevron{transform:rotate(180deg)}';
    echo '.mainCol{flex:1 1 auto;margin-left:260px;transition:margin-left .3s ease}';
    echo '.mainCol.isCollapsed{margin-left:72px}';
    echo '.topbar{position:sticky;top:0;z-index:30;height:64px;background:hsl(var(--card));border-bottom:1px solid hsl(var(--border));display:flex;align-items:center;justify-content:space-between;padding:0 24px}';
    echo '.topbarTitle{font-size:16px;font-weight:800;color:hsl(var(--foreground))}';
    echo '.topbarActions{display:flex;align-items:center;gap:14px}';
    echo '.notifBell{position:relative;padding:8px;border-radius:8px;transition:background .15s ease}';
    echo '.notifBell:hover{background:hsl(var(--accent))}';
    echo '.notifBell svg{color:hsl(var(--foreground))}';
    echo '.notifBadge{position:absolute;top:4px;right:4px;background:hsl(var(--destructive));color:white;font-size:10px;font-weight:700;padding:2px 5px;border-radius:999px;min-width:16px;text-align:center}';
    echo '.notifDropdown{position:absolute;top:calc(100% + 8px);right:0;width:380px;max-height:500px;overflow-y:auto;background:hsl(var(--card));border:1px solid hsl(var(--border));border-radius:12px;box-shadow:var(--shadow-elevated);display:none;z-index:50}';
    echo '.pageHistoryModal{position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.5);z-index:9999;display:none;align-items:center;justify-content:center}';
    echo '.pageHistoryModal.show{display:flex}';
    echo '.pageHistoryContent{background:hsl(var(--card));border-radius:16px;width:90%;max-width:900px;max-height:90vh;display:flex;flex-direction:column;box-shadow:0 20px 40px rgba(0,0,0,.2)}';
    echo '.pageHistoryHeader{padding:20px 24px;border-bottom:1px solid hsl(var(--border));display:flex;align-items:center;justify-content:space-between}';
    echo '.pageHistoryTitle{font-size:20px;font-weight:700;color:hsl(var(--foreground))}';
    echo '.pageHistoryClose{width:32px;height:32px;border-radius:8px;border:none;background:transparent;cursor:pointer;display:flex;align-items:center;justify-content:center;color:hsl(var(--muted-foreground));transition:background .2s}';
    echo '.pageHistoryClose:hover{background:hsl(var(--accent))}';
    echo '.pageHistoryBody{flex:1;overflow-y:auto;padding:20px 24px}';
    echo '.historyItem{display:flex;gap:16px;padding:16px;border-bottom:1px solid hsl(var(--border));transition:background .2s}';
    echo '.historyItem:hover{background:hsl(var(--accent)/.3)}';
    echo '.historyAvatar{width:40px;height:40px;border-radius:50%;background:hsl(var(--primary));color:white;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:14px;flex-shrink:0}';
    echo '.historyContent{flex:1;min-width:0}';
    echo '.historyUser{font-weight:600;font-size:14px;color:hsl(var(--foreground));margin-bottom:4px}';
    echo '.historyAction{font-size:14px;color:hsl(var(--foreground));margin-bottom:4px}';
    echo '.historyTime{font-size:12px;color:hsl(var(--muted-foreground))}';
    echo '.historyPagination{padding:16px 24px;border-top:1px solid hsl(var(--border));display:flex;align-items:center;justify-content:space-between}';
    echo '.historyEmpty{text-align:center;padding:60px 20px;color:hsl(var(--muted-foreground))}';
    echo '.historyEmpty svg{width:80px;height:80px;margin-bottom:16px;opacity:.4}';
    echo '.notifDropdown.isOpen{display:block}';
    echo '.notifHeader{padding:14px 16px;border-bottom:1px solid hsl(var(--border));font-weight:700;font-size:14px;display:flex;align-items:center;justify-content:space-between}';
    echo '.notifList{max-height:400px;overflow-y:auto}';
    echo '.notifItem{padding:12px 16px;border-bottom:1px solid hsl(var(--border));cursor:pointer;transition:background .15s ease}';
    echo '.notifItem:hover{background:hsl(var(--accent))}';
    echo '.notifItem.unread{background:hsla(var(--primary)/.05)}';
    echo '.notifTitle{font-weight:600;font-size:13px;margin-bottom:4px;color:hsl(var(--foreground))}';
    echo '.notifMessage{font-size:12px;color:hsl(var(--muted-foreground));line-height:1.4}';
    echo '.notifTime{font-size:11px;color:hsl(var(--muted-foreground));margin-top:4px}';
    echo '.notifEmpty{padding:40px 16px;text-align:center;color:hsl(var(--muted-foreground));font-size:13px}';
    echo '.notifDot{width:8px;height:8px;border-radius:999px;background:hsl(var(--destructive));display:inline-block;margin-left:-6px;margin-top:-10px}';
    echo '.contentPad{padding:24px}';
    echo '.top{max-width:1100px;margin:0 auto;padding:18px 16px;display:flex;align-items:center;justify-content:space-between;gap:12px;position:relative;z-index:1}';
    echo '.brand{display:flex;align-items:center;gap:10px;font-weight:800;letter-spacing:-.2px}';
    echo '.pill{padding:6px 10px;border-radius:999px;background:transparent;border:1px solid hsl(var(--border));font-size:15px;color:hsl(var(--foreground))}';
    echo '.nav{display:flex;gap:10px;align-items:center;flex-wrap:wrap}';
    echo '.btn{display:inline-flex;align-items:center;justify-content:center;padding:10px 12px;border-radius:10px;border:1px solid hsl(var(--border));background:hsl(var(--card));color:hsl(var(--foreground));font-weight:600;font-size:13px;box-shadow:var(--shadow-card);transition:box-shadow .15s ease,transform .06s ease,background .15s ease}';
    echo '.btn:hover{box-shadow:var(--shadow-card-hover);text-decoration:none}';
    echo '.btn:active{transform:translateY(1px)}';
    echo '.btnPrimary{border-color:transparent;background:hsl(var(--primary));color:hsl(var(--primary-foreground))}';
    echo '.btnPrimary:hover{background:hsl(var(--primary-dark))}';
    echo '.wrap{margin:0 auto;padding:0 16px 26px;position:relative;z-index:1}';
    echo '.card{background:hsl(var(--card));border:1px solid hsl(var(--border));box-shadow:var(--shadow-elevated);border-radius:calc(var(--radius) + 6px);padding:18px;color:hsl(var(--card-foreground))}';
    echo '.grid{display:grid;grid-template-columns:repeat(12,1fr);gap:14px}';
    echo '.col3{grid-column:span 3} .col4{grid-column:span 4} .col6{grid-column:span 6} .col8{grid-column:span 8} .col12{grid-column:span 12}';
    echo '.alert{margin:0 0 14px;padding:12px;border-radius:12px;font-size:13px;line-height:1.4;border:1px solid transparent}';
    echo '.alertError{background:hsla(var(--destructive)/.10);border-color:hsla(var(--destructive)/.20);color:hsl(var(--foreground))}';
    echo '.alertSuccess{background:hsla(var(--success)/.10);border-color:hsla(var(--success)/.20);color:hsl(var(--foreground))}';
    echo 'input,select,textarea{font-family:inherit}';
    echo 'input:not([type="checkbox"]):not([type="radio"]):not([type="file"]),select,textarea{width:100%;border-radius:10px;border:1px solid hsl(var(--input));background:hsl(var(--card));color:hsl(var(--foreground));padding:10px 12px;outline:none;font-size:17px;transition:background .15s ease,box-shadow .15s ease,border-color .15s ease}';
    echo 'textarea{min-height:96px;resize:vertical}';
    echo 'input:not([type="checkbox"]):not([type="radio"]):not([type="file"]):focus,select:focus,textarea:focus{background:hsl(var(--card));border-color:hsla(var(--ring)/.55);box-shadow:0 0 0 4px hsla(var(--ring)/.15)}';
    echo '::placeholder{color:hsl(var(--muted-foreground))}';

    echo 'table{width:100%;border-collapse:separate;border-spacing:0}';
    echo 'th,td{padding:12px 12px;border-bottom:1px solid hsl(var(--border));text-align:left;font-size:16px;background:transparent}';
    echo 'th{font-size:15px;color:hsl(var(--foreground));font-weight:700;background:transparent}';
    echo 'tr:hover td{background:hsl(var(--background))}';
    echo 'thead tr:hover td, thead tr:hover th{background:transparent}';

    echo '.badge{display:inline-flex;align-items:center;gap:6px;padding:3px 10px;border-radius:999px;border:1px solid hsl(var(--border));background:transparent;color:hsl(var(--foreground));font-size:15px;font-weight:700}';
    echo '.badgeDanger{border-color:hsl(var(--border));background:transparent;color:hsl(var(--foreground))}';
    echo '.badgeWarn{border-color:hsl(var(--border));background:transparent;color:hsl(var(--foreground))}';
    echo '.badgeInfo{border-color:hsl(var(--border));background:transparent;color:hsl(var(--foreground))}';
    echo '.badgeSuccess{border-color:hsl(var(--border));background:transparent;color:hsl(var(--foreground))}';

    echo 'label{display:grid;gap:7px;font-size:16px;font-weight:600;color:hsl(var(--foreground))}';
    echo 'label[style]{display:grid !important;gap:7px !important;font-size:16px !important;font-weight:600 !important;color:hsl(var(--foreground)) !important}';
    echo 'input[style]:not([type="checkbox"]):not([type="radio"]):not([type="file"]),select[style],textarea[style]{border-radius:10px !important;border:1px solid hsl(var(--input)) !important;background:hsl(var(--card)) !important;color:hsl(var(--foreground)) !important;padding:10px 12px !important;outline:none !important;font-size:17px !important;transition:background .15s ease,box-shadow .15s ease,border-color .15s ease !important}';
    echo 'input[style]:not([type="checkbox"]):not([type="radio"]):not([type="file"]):focus,select[style]:focus,textarea[style]:focus{background:hsl(var(--card)) !important;border-color:hsla(var(--ring)/.55) !important;box-shadow:0 0 0 4px hsla(var(--ring)/.15) !important}';
    
    // Checkbox/Radio/File com style inline também
    echo 'input[type="checkbox"][style],input[type="radio"][style]{appearance:none !important;-webkit-appearance:none !important;cursor:pointer !important;transition:all .15s ease !important}';
    echo 'input[type="file"][style]{cursor:pointer !important;transition:all .15s ease !important}';
    echo 'textarea[style]{min-height:96px !important;resize:vertical !important}';
    echo 'input[readonly],select[disabled],textarea[readonly]{opacity:0.6;cursor:not-allowed}';
    
    // Checkbox moderno
    echo 'input[type="checkbox"]{appearance:none;-webkit-appearance:none;width:18px;height:18px;border:2px solid hsl(var(--input));border-radius:4px;background:hsl(var(--card));cursor:pointer;position:relative;transition:all .15s ease;margin:0}';
    echo 'input[type="checkbox"]:checked{background:hsl(var(--primary));border-color:hsl(var(--primary))}';
    echo 'input[type="checkbox"]:checked::after{content:"";position:absolute;left:5px;top:2px;width:4px;height:8px;border:solid hsl(var(--primary-foreground));border-width:0 2px 2px 0;transform:rotate(45deg)}';
    echo 'input[type="checkbox"]:focus{outline:none;box-shadow:0 0 0 3px hsla(var(--ring)/.15)}';
    echo 'input[type="checkbox"]:hover:not(:disabled){border-color:hsl(var(--primary))}';
    
    // Radio moderno
    echo 'input[type="radio"]{appearance:none;-webkit-appearance:none;width:18px;height:18px;border:2px solid hsl(var(--input));border-radius:50%;background:hsl(var(--card));cursor:pointer;position:relative;transition:all .15s ease;margin:0}';
    echo 'input[type="radio"]:checked{border-color:hsl(var(--primary));border-width:5px}';
    echo 'input[type="radio"]:focus{outline:none;box-shadow:0 0 0 3px hsla(var(--ring)/.15)}';
    echo 'input[type="radio"]:hover:not(:disabled){border-color:hsl(var(--primary))}';
    
    // File input moderno
    echo 'input[type="file"]{padding:8px 12px;border:1px solid hsl(var(--input));border-radius:10px;background:hsl(var(--card));color:hsl(var(--foreground));font-size:14px;cursor:pointer;transition:all .15s ease}';
    echo 'input[type="file"]:hover{border-color:hsl(var(--primary));background:hsla(var(--primary)/.05)}';
    echo 'input[type="file"]:focus{outline:none;border-color:hsla(var(--ring)/.55);box-shadow:0 0 0 4px hsla(var(--ring)/.15)}';
    echo 'input[type="file"]::file-selector-button{padding:6px 12px;margin-right:12px;border:none;border-radius:6px;background:hsl(var(--primary));color:hsl(var(--primary-foreground));font-weight:600;font-size:13px;cursor:pointer;transition:background .15s ease}';
    echo 'input[type="file"]::file-selector-button:hover{background:hsl(var(--primary-dark))}';
    echo 'form{display:grid;gap:14px}';
    echo 'form .grid{gap:14px}';
    echo 'fieldset{border:1px solid hsl(var(--border));border-radius:12px;padding:18px;margin:0}';
    echo 'legend{font-size:14px;font-weight:700;color:hsl(var(--foreground));padding:0 8px}';
    echo '.formSection{padding:18px;border-radius:12px;background:transparent;border:1px solid hsl(var(--border));margin-bottom:14px}';
    echo '.formSectionTitle{font-size:18px;font-weight:800;color:hsl(var(--foreground));margin-bottom:14px;padding-bottom:10px;border-bottom:1px solid hsl(var(--border))}';
    echo 'div[style*="color:rgba(234,240,255,.72)"],span[style*="color:rgba(234,240,255,.72)"]{color:hsl(var(--muted-foreground)) !important}';
    echo 'div[style*="color:rgba(234,240,255,.85)"],span[style*="color:rgba(234,240,255,.85)"]{color:hsl(var(--foreground)) !important}';
    echo 'div[style*="background:rgba(10,14,28,.55)"],span[style*="background:rgba(10,14,28,.55)"]{background:transparent !important}';
    echo 'div[style*="border-radius:14px"],input[style*="border-radius:14px"],textarea[style*="border-radius:14px"],select[style*="border-radius:14px"]{border-radius:10px !important}';
    echo 'button.btn[style]{box-shadow:var(--shadow-card) !important}';
    echo '.helpText{font-size:12px;color:hsl(var(--muted-foreground));margin-top:4px;line-height:1.4}';

    echo '.kanbanScroll{overflow:auto;padding-bottom:6px}';
    echo '.kanbanRow{display:flex;gap:16px;min-width:1600px;padding-bottom:10px}';
    echo '.kanbanCol{flex:1 1 0;min-width:190px}';
    echo '.kanbanColHead{display:flex;align-items:center;gap:8px;margin-bottom:10px;padding:0 4px}';
    echo '.kanbanEmoji{font-size:16px}';
    echo '.kanbanTitle{text-transform:uppercase;letter-spacing:.08em;font-size:11px;font-weight:800;color:hsl(var(--foreground))}';
    echo '.kanbanCount{margin-left:auto;font-size:12px;font-weight:700;color:hsl(var(--muted-foreground))}';
    echo '.kanbanLane{background:hsla(var(--muted)/.40);border:1px solid hsl(var(--border));border-radius:14px;padding:10px;min-height:200px;display:flex;flex-direction:column;gap:10px}';
    echo '.kanbanEmpty{flex:1 1 auto;display:flex;align-items:center;justify-content:center;height:96px;color:hsl(var(--muted-foreground));font-size:12px}';
    echo '.kanbanCard{border:1px solid hsl(var(--border));box-shadow:var(--shadow-card);border-radius:14px;background:hsl(var(--card));transition:box-shadow .15s ease;display:block}';
    echo '.kanbanCard:hover{box-shadow:var(--shadow-card-hover);text-decoration:none}';
    echo '.kanbanCardBody{padding:12px}';
    echo '.kanbanCardTop{display:flex;align-items:flex-start;justify-content:space-between;gap:10px;margin-bottom:6px}';
    echo '.kanbanCardTitle{font-size:13px;font-weight:800;color:hsl(var(--foreground));line-height:1.25}';
    echo '.kanbanMeta{font-size:12px;color:hsl(var(--muted-foreground));margin-bottom:8px}';
    echo '.fab{position:fixed;right:24px;bottom:24px;width:56px;height:56px;border-radius:999px;background:hsl(var(--primary));color:hsl(var(--primary-foreground));border:0;display:flex;align-items:center;justify-content:center;box-shadow:var(--shadow-elevated);font-weight:900;font-size:22px;cursor:pointer}';
    echo '.fab:hover{background:hsl(var(--primary-dark))}';

    echo '.kpiGrid{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:16px}';
    echo '.kpiCard{border:1px solid hsl(var(--border));box-shadow:var(--shadow-card);border-radius:calc(var(--radius) + 6px);background:hsl(var(--card));transition:box-shadow .15s ease}';
    echo '.kpiCard:hover{box-shadow:var(--shadow-card-hover)}';
    echo '.kpiBody{padding:16px}';
    echo '.kpiTop{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin-bottom:10px}';
    echo '.kpiIcon{width:34px;height:34px;border-radius:12px;display:flex;align-items:center;justify-content:center;background:transparent;border:1px solid hsl(var(--border));color:hsl(var(--foreground));font-weight:900;font-size:14px}';
    echo '.kpiChange{font-size:12px;font-weight:700;color:hsl(var(--muted-foreground))}';
    echo '.kpiValue{font-size:20px;font-weight:900;color:hsl(var(--foreground));line-height:1.1}';
    echo '.kpiLabel{margin-top:6px;font-size:12px;color:hsl(var(--muted-foreground));line-height:1.25}';
    echo '.chartBox{height:240px;border-radius:calc(var(--radius) + 6px);background:linear-gradient(135deg,hsla(var(--primary)/.12),transparent 55%),linear-gradient(180deg,hsla(var(--primary)/.04),transparent);border:1px dashed hsla(var(--primary)/.25)}';
    echo '.chartBoxInner{height:100%;display:flex;align-items:center;justify-content:center;color:hsl(var(--muted-foreground));font-size:12px;font-weight:700}';

    echo '@media(max-width:1280px){.kpiGrid{grid-template-columns:repeat(3,minmax(0,1fr))}}';
    echo '@media(max-width:780px){.kpiGrid{grid-template-columns:repeat(1,minmax(0,1fr))}}';

    echo '@media(max-width:860px){.col3{grid-column:span 6}.col6{grid-column:span 12}.col8{grid-column:span 12}.col4{grid-column:span 12}}';
    // Contador do Chat Interno no menu
    echo '.navBadge{margin-left:auto;background:hsl(var(--destructive));color:#fff;border-radius:999px;font-size:11px;font-weight:800;min-width:20px;height:20px;padding:0 6px;display:inline-flex;align-items:center;justify-content:center}';
    echo '.navItem.isActive .navBadge{background:#fff;color:hsl(var(--primary-darker))}';
    echo '.sidebar.isCollapsed .navBadge{position:absolute;margin:0;left:40px;top:2px;min-width:16px;height:16px;font-size:10px}';
    echo '.sidebar.isCollapsed .navItem{position:relative}';
    echo '.mobileBar,.sidebarOverlay{display:none}';
    echo '.pwaBanner{display:none}';
    // ---- Celular e tablet: menu em gaveta, barra fixa no topo, conteúdo em uma coluna ----
    echo '@media(max-width:980px){'
        . '.appShell{display:block}'
        . '.sidebar{position:fixed;left:0;top:0;bottom:0;height:100%;height:100dvh;width:min(300px,86vw) !important;transform:translateX(-105%);transition:transform .25s ease;z-index:10010;box-shadow:none;padding-bottom:env(safe-area-inset-bottom)}'
        . '.sidebar.isOpen{transform:none;box-shadow:0 10px 40px rgba(0,0,0,.25)}'
        . '.sidebar.isCollapsed .navText,.sidebar .navText{display:inline}'
        . '.sidebarNav{padding-bottom:20px}'
        . '.navItem{padding:12px 12px;font-size:16px}'
        . '.navSubmenu{position:static;opacity:1;visibility:visible;display:none;box-shadow:none;border:0;padding:0 0 0 24px}'
        . '.navItemWithSubmenu:hover .navSubmenu,.navItemWithSubmenu:focus-within .navSubmenu{display:block}'
        . '.sidebarOverlay{position:fixed;inset:0;background:rgba(15,23,42,.45);z-index:10005}'
        . 'body.menuOpen .sidebarOverlay{display:block}'
        . 'body.menuOpen{overflow:hidden}'
        . '.collapseBtn{display:none}'
        . '.mainCol,.mainCol.isCollapsed{margin-left:0}'
        . '.mobileBar{display:flex;position:fixed;top:0;left:0;right:0;height:calc(56px + env(safe-area-inset-top));padding:env(safe-area-inset-top) 150px 0 6px;align-items:center;gap:6px;background:hsl(var(--card));border-bottom:1px solid hsl(var(--border));z-index:9990}'
        . '.mobileMenuBtn{width:44px;height:44px;border:0;background:transparent;border-radius:12px;display:flex;align-items:center;justify-content:center;color:hsl(var(--foreground));cursor:pointer;flex:0 0 auto}'
        . '.mobileMenuBtn:active{background:hsl(var(--accent))}'
        . '.mobileBarTitle{font-weight:800;font-size:16px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;min-width:0}'
        . '.topActions{top:calc(6px + env(safe-area-inset-top)) !important;right:8px !important;gap:2px !important}'
        . '.topActions .notifBell{padding:10px;background:transparent;border:0;box-shadow:none;color:hsl(var(--foreground))}'
        . 'main.wrap{padding-top:calc(68px + env(safe-area-inset-top)) !important}'
        . '.notifDropdown{position:fixed !important;top:60px !important;left:8px;right:8px !important;width:auto !important;max-height:70vh}'
        . '.topbar{position:static}'
        . '}';
    echo '@media(max-width:760px){'
        . 'body{font-size:16px}'
        . '.wrap{padding:0 12px calc(20px + env(safe-area-inset-bottom))}'
        . '.card{padding:14px;border-radius:14px}'
        . '.grid{gap:12px}.col3{grid-column:span 12}'
        . '.kpiGrid{grid-template-columns:repeat(2,minmax(0,1fr)) !important;gap:10px}'
        . '.kpiValue{font-size:18px}'
        // Tabelas largas rolam para o lado dentro do próprio quadro (a caixa é criada pelo script do rodapé)
        . '.mlTableScroll{max-width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch}'
        . 'th,td{padding:10px 8px;font-size:14px}'
        . 'th{white-space:nowrap}'
        . '.btn{min-height:42px;padding:10px 12px}'
        . '.fab{right:16px;bottom:calc(16px + env(safe-area-inset-bottom))}'
        . 'h1{font-size:22px}h2{font-size:19px}'
        . 'img,video,iframe{max-width:100%}'
        . 'pre{white-space:pre-wrap;word-break:break-word}'
        . '.pageHistoryContent{width:100%;max-height:100dvh;border-radius:0}'
        . '.formSection{padding:14px}'
        // Abas das Configurações: uma linha que rola para o lado (em vez de ocupar meia tela)
        . '.configTabs{display:flex !important;flex-wrap:nowrap !important;overflow-x:auto;-webkit-overflow-scrolling:touch;scrollbar-width:none;gap:4px}'
        . '.configTabs::-webkit-scrollbar{display:none}'
        . '.configTab{flex:0 0 auto !important;white-space:nowrap}'
        // Elementos com largura fixa no estilo da própria tela não passam da tela
        . '[style*="min-width:1600px"]{min-width:1200px !important}'
        // Campo que ocupa 2 colunas num formulário em grade: no celular ocupa a linha toda (não força 2 colunas)
        . '[style*="grid-column:span 2"],[style*="grid-column: span 2"]{grid-column:1/-1 !important}'
        . '[style*="width:380px"],[style*="width:400px"],[style*="width:420px"],[style*="width:450px"],[style*="width:500px"],[style*="width:600px"]{max-width:100% !important}'
        . '}';
    echo '@media(max-width:420px){.mobileBar{padding-right:140px}.kpiCard .kpiChange{display:none}}';
    echo '@media(max-width:360px){.pwaSub{display:none}}';
    // Celular estreito: formulários em grade automática viram uma coluna (evita colunas mínimas maiores que a tela)
    echo '@media(max-width:480px){main.wrap [style*="grid-template-columns:repeat(auto-fit"],main.wrap [style*="grid-template-columns:repeat(auto-fill"]{grid-template-columns:minmax(0,1fr) !important}}';
    // Aviso "Instalar o app" (celular)
    echo '.pwaBanner{position:fixed;left:10px;right:10px;bottom:calc(10px + env(safe-area-inset-bottom));z-index:10000;background:#0f172a;color:#fff;border-radius:16px;padding:12px;gap:10px;align-items:center;box-shadow:0 10px 30px rgba(0,0,0,.3)}';
    echo '.pwaBanner img{width:44px;height:44px;border-radius:12px;flex:0 0 auto}';
    echo '.pwaBanner .pwaTxt{flex:1;min-width:0;font-size:14px;line-height:1.35}';
    echo '.pwaBanner button{border:0;border-radius:10px;padding:9px 12px;font-weight:700;cursor:pointer;font-size:14px}';
    echo '.isStandalone .mobileBar{box-shadow:0 1px 0 hsl(var(--border))}';
    echo '</style>';
    echo '</head>';
    echo '<body>';

    if ($user !== null) {
        $initials = '';
        $name = trim((string)($user['name'] ?? ''));
        if ($name !== '') {
            $parts = preg_split('/\s+/', $name);
            if (is_array($parts) && count($parts) > 0) {
                $initials = mb_strtoupper(mb_substr((string)$parts[0], 0, 1));
                if (count($parts) > 1) {
                    $initials .= mb_strtoupper(mb_substr((string)$parts[count($parts) - 1], 0, 1));
                }
            }
        }
        if ($initials === '') {
            $initials = 'AD';
        }

        $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $path = is_string($path) ? $path : '';
        $fullUri = $path . (isset($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');

        echo '<div class="appShell">';
        echo '<aside class="sidebar" id="appSidebar">';
        echo '<div class="sidebarHeader">';
        
        $logoUrl = admin_setting_get('app.logo_url');
        if (!empty($logoUrl)) {
            echo '<img src="' . h($logoUrl) . '" alt="Logo" style="max-height:56px;max-width:100%;object-fit:contain">';
        } else {
            echo '<div class="logoMark" aria-hidden="true"><span></span></div>';
            echo '<div class="logoText" id="logoText">Multi<em>Life</em> Care</div>';
        }
        
        echo '</div>';

        echo '<nav class="sidebarNav">';
        
        $icons = [
            'Dashboard' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>',
            'Captação' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 16.92v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07 19.5 19.5 0 01-6-6 19.79 19.79 0 01-3.07-8.67A2 2 0 014.11 2h3a2 2 0 012 1.72 12.84 12.84 0 00.7 2.81 2 2 0 01-.45 2.11L8.09 9.91a16 16 0 006 6l1.27-1.27a2 2 0 012.11-.45 12.84 12.84 0 002.81.7A2 2 0 0122 16.92z"/></svg>',
            'Autorização' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>',
            'Pré-admissão' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>',
            'Candidaturas' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/></svg>',
            'Pacientes' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>',
            'Profissionais' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M16 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="8.5" cy="7" r="4"/><polyline points="17 11 19 13 23 9"/></svg>',
            'Documentos' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>',
            'Financeiro' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/></svg>',
            'Dashboard' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>',
            'Contas a Receber' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/></svg>',
            'Contas a Pagar' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M16 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="8.5" cy="7" r="4"/><path d="M20 8v6M23 11h-6"/></svg>',
            'RH' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="2" y="7" width="20" height="14" rx="2" ry="2"/><path d="M16 21V5a2 2 0 00-2-2h-4a2 2 0 00-2 2v16"/></svg>',
            'WhatsApp' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 11.5a8.38 8.38 0 01-.9 3.8 8.5 8.5 0 01-7.6 4.7 8.38 8.38 0 01-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 01-.9-3.8 8.5 8.5 0 014.7-7.6 8.38 8.38 0 013.8-.9h.5a8.48 8.48 0 018 8v.5z"/></svg>',
            'Chat ao Vivo' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/></svg>',
            'Chat Interno' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M17 8h2a2 2 0 012 2v6a2 2 0 01-2 2h-2v4l-4-4H9a2 2 0 01-2-2v-1"/><path d="M15 4H5a2 2 0 00-2 2v6a2 2 0 002 2h2v4l4-4h4a2 2 0 002-2V6a2 2 0 00-2-2z"/></svg>',
            'Contatos' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>',
            'Pendências' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>',
            'Integrações' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/></svg>',
            'Permissões' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>',
            'Configurações' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="3"/><path d="M12 1v6m0 6v6M5.64 5.64l4.24 4.24m4.24 4.24l4.24 4.24M1 12h6m6 0h6M5.64 18.36l4.24-4.24m4.24-4.24l4.24-4.24"/></svg>',
            'Sessoes' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M2 4h6l2 3h12v13H2z"/><path d="M5 7h5l1.5 2h9v9H5z" opacity=".6"/><path d="M8 10h4l1.5 2h7v7H8z" opacity=".3"/></svg>',
        ];
        
        // Pré-calcular se a URL atual casa com algum item que tem query string
        $exactMatchWithQuery = false;
        foreach ($menuItems as $it) {
            if (strpos($it['path'], '?') !== false) {
                // Verifica se a URL atual começa com o path do item (para funcionar com params extras como &q=)
                $itemPath = $it['path'];
                if ($fullUri === $itemPath || strpos($fullUri, $itemPath . '&') === 0 || strpos($fullUri, $itemPath) === 0) {
                    $exactMatchWithQuery = true;
                    break;
                }
            }
        }

        foreach ($menuItems as $it) {
            // Chat Interno: só para a equipe, com o número de mensagens não lidas
            $navBadge = '';
            if ($it['path'] === '/internal_chat.php') {
                if (!function_exists('ichat_user_allowed') || !ichat_user_allowed((int)$user['id'])) {
                    continue;
                }
                $ichatUnread = ichat_unread_total((int)$user['id']);
                $navBadge = '<span class="navBadge" id="navIchatBadge"' . ($ichatUnread > 0 ? '' : ' style="display:none"') . '>' . ($ichatUnread > 99 ? '99+' : $ichatUnread) . '</span>';
            }
            if (strpos($it['path'], '?') !== false) {
                // Para itens com query string, verificar se a URL começa com o path do item
                $itemPath = $it['path'];
                $isActive = ($fullUri === $itemPath) || (strpos($fullUri, $itemPath . '&') === 0);
            } else {
                // Se ja existe um match exato com query, nao marcar item sem query do mesmo path
                $isActive = ($path === $it['path']) && !$exactMatchWithQuery;
            }
            $cls = 'navItem' . ($isActive ? ' isActive' : '');
            $icon = isset($icons[$it['title']]) ? $icons[$it['title']] : '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="2"/></svg>';
            
            echo '<a class="' . $cls . '" href="' . h($it['path']) . '" title="' . h($it['title']) . '">';
            echo '<span class="navIcon" aria-hidden="true">' . $icon . '</span>';
            echo '<span class="navText">' . h($it['title']) . '</span>';
            echo $navBadge;
            echo '</a>';
        }
        // Instalar o app no celular/computador (PWA): aparece quando o navegador permite
        echo '<a class="navItem" href="/app_instalar.php" data-pwa-install style="display:none" onclick="return mlPwaInstall()" title="Instalar o app">';
        echo '<span class="navIcon" aria-hidden="true"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="7" y="2" width="10" height="20" rx="2"/><path d="M12 7v7m-3-3l3 3 3-3"/></svg></span>';
        echo '<span class="navText">Instalar app</span>';
        echo '</a>';
        echo '</nav>';

        echo '<div class="sidebarUser">';
        echo '<div class="userRow">';
        echo '<div class="avatar">' . h($initials) . '</div>';
        echo '<div class="userMeta">';
        echo '<div class="userName">' . h((string)$user['name']) . '</div>';
        echo '<div class="userEmail">' . h((string)$user['email']) . '</div>';
        echo '</div>';
        echo '</div>';
        echo '</div>';

        echo '<button class="collapseBtn" type="button" id="sidebarCollapse" aria-label="Recolher menu">';
        echo '<span class="collapseChevron" aria-hidden="true"></span>';
        echo '</button>';

        echo '</aside>';

        echo '<div class="mainCol" id="mainCol">';
        // Celular/tablet: barra fixa com o botão do menu (o menu vira gaveta lateral)
        echo '<header class="mobileBar"><button type="button" class="mobileMenuBtn" id="mobileMenuBtn" aria-label="Abrir menu" aria-controls="appSidebar" aria-expanded="false">'
            . '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><path d="M4 6h16M4 12h16M4 18h16"/></svg></button>'
            . '<div class="mobileBarTitle">' . h($title) . '</div></header>';
        echo '<div class="sidebarOverlay" id="sidebarOverlay"></div>';
        
        // Alerta quando admin está logado como outro usuário
        if (isset($_SESSION['original_admin_id'])) {
            echo '<div style="background:#667eea;color:white;padding:8px 24px;display:flex;align-items:center;gap:12px;border-bottom:2px solid #5a67d8;position:relative;z-index:10000">';
            echo '<svg style="width:18px;height:18px;flex-shrink:0" fill="currentColor" viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/></svg>';
            echo '<div style="flex:1">';
            echo '<span style="font-weight:700">Modo Administrador</span>';
            echo ' <span style="font-size:13px;opacity:0.9">— Logado como: ' . h((string)$user['name']) . '</span>';
            echo '</div>';
            echo '<a href="/logout_as_user.php" style="background:white;color:#667eea;font-weight:700;padding:6px 16px;border-radius:6px;text-decoration:none;font-size:13px;white-space:nowrap;z-index:10001">↩ Voltar para Admin</a>';
            echo '</div>';
        }
        
        // Botões flutuantes no canto superior direito
        $topOffset = isset($_SESSION['original_admin_id']) ? '52px' : '12px';
        echo '<div class="topActions" style="position:fixed;top:' . $topOffset . ';right:20px;z-index:9999;display:flex;align-items:center;gap:14px">';
        
        // Ícone de histórico da página
        echo '<button class="notifBell" id="pageHistoryBtn" onclick="openPageHistory()" title="Histórico desta página">';
        echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>';
        echo '</button>';
        
        // Buscar notificações não lidas
        $notifStmt = db()->prepare('SELECT COUNT(*) as count FROM notifications WHERE user_id = :uid AND is_read = 0');
        $notifStmt->execute(['uid' => $user['id']]);
        $notifCount = (int)$notifStmt->fetchColumn();
        
        echo '<div class="notifBell" id="notifBell">';
        echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8A6 6 0 006 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 01-3.46 0"/></svg>';
        
        $unreadCount = 0;
        if (isset($_SESSION['auth_user_id'])) {
            $stmt = db()->prepare('SELECT COUNT(*) as cnt FROM notifications WHERE user_id = :uid AND is_read = 0');
            $stmt->execute(['uid' => auth_user_id()]);
            $row = $stmt->fetch();
            $unreadCount = (int)($row['cnt'] ?? 0);
        }
        
        if ($unreadCount > 0) {
            echo '<span class="notifBadge">' . ($unreadCount > 99 ? '99+' : $unreadCount) . '</span>';
        }
        
        echo '<div class="notifDropdown" id="notifDropdown">';
        echo '<div style="padding:12px 16px;border-bottom:1px solid hsl(var(--border));font-weight:700;font-size:14px">Notificações</div>';
        echo '<div id="notifList" style="max-height:400px;overflow-y:auto"></div>';
        echo '<div style="padding:12px 16px;border-top:1px solid hsl(var(--border));text-align:center"><a href="/notifications_list.php" style="font-size:13px;color:hsl(var(--primary))">Ver todas</a></div>';
        echo '</div>';
        echo '</div>';
        
        // Botão de logout
        echo '<a href="/logout.php" class="notifBell" title="Sair">';
        echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>';
        echo '</a>';
        
        echo '</div>';
        echo '<main class="wrap" style="padding-top:60px">';
    }

    if ($flashError !== '') {
        echo '<div class="alert alertError" role="alert">' . h($flashError) . '</div>';
    }
    if ($flashSuccess !== '') {
        echo '<div class="alert alertSuccess" role="alert">' . h($flashSuccess) . '</div>';
    }

    // Alerta explícito quando uma instância do WhatsApp está em loop/instável,
    // com o passo a passo do que fazer (ver app/whatsapp_health.php).
    if ($user && function_exists('whatsapp_health_banner_html')) {
        try { echo whatsapp_health_banner_html(); } catch (Throwable $e) { error_log('[WHATSAPP_HEALTH] banner: ' . $e->getMessage()); }
    }
}

function view_footer(): void
{
    $user = auth_user();
    echo '</main>';

    if ($user !== null) {
        // Dropdown de notificações
        echo '<div class="notifDropdown" id="notifDropdown">';
        echo '<div class="notifHeader">';
        echo '<span>Notificações</span>';
        echo '<a href="#" onclick="markAllAsRead(); return false;" style="font-size:12px;font-weight:400;color:hsl(var(--primary))">Marcar todas como lidas</a>';
        echo '</div>';
        echo '<div class="notifList" id="notifList">';
        echo '<div class="notifEmpty">Carregando...</div>';
        echo '</div>';
        echo '</div>';
        
        echo '</div>';
        echo '</div>';
        echo '<script>';
        echo '(function(){try{var sb=document.getElementById("appSidebar");var mc=document.getElementById("mainCol");var btn=document.getElementById("sidebarCollapse");if(!sb||!mc||!btn)return;var k="ml_sidebar_collapsed";var set=function(v){if(v){sb.classList.add("isCollapsed");mc.classList.add("isCollapsed");}else{sb.classList.remove("isCollapsed");mc.classList.remove("isCollapsed");}};set(localStorage.getItem(k)==="1");btn.addEventListener("click",function(){var next=!sb.classList.contains("isCollapsed");set(next);localStorage.setItem(k,next?"1":"0");});}catch(e){}})();';
        
        // JavaScript de notificações
        echo 'const notifBell=document.getElementById("notifBell");';
        echo 'const notifDropdown=document.getElementById("notifDropdown");';
        echo 'let notifOpen=false;';
        echo 'if(notifBell){';
        echo 'notifBell.addEventListener("click",function(e){';
        echo 'e.stopPropagation();notifOpen=!notifOpen;';
        echo 'if(notifOpen){notifDropdown.classList.add("isOpen");loadNotifications();}';
        echo 'else{notifDropdown.classList.remove("isOpen");}';
        echo '});';
        echo 'document.addEventListener("click",function(e){';
        echo 'if(!notifDropdown.contains(e.target)&&!notifBell.contains(e.target)){';
        echo 'notifDropdown.classList.remove("isOpen");notifOpen=false;}';
        echo '});';
        echo 'function loadNotifications(){';
        echo 'fetch("/notifications_get.php").then(r=>r.json()).then(data=>{';
        echo 'const list=document.getElementById("notifList");';
        echo 'if(data.notifications.length===0){list.innerHTML="<div class=\\"notifEmpty\\">Nenhuma notificação</div>";return;}';
        echo 'list.innerHTML="";';
        echo 'data.notifications.forEach(n=>{';
        echo 'const item=document.createElement("div");';
        echo 'item.className="notifItem"+(n.is_read?"":" unread");';
        echo 'item.innerHTML=`<div class="notifTitle">${n.title}</div><div class="notifMessage">${n.message}</div><div class="notifTime">${n.created_at}</div>`;';
        echo 'item.addEventListener("click",function(){markAsRead(n.id);if(n.link)window.location.href=n.link;});';
        echo 'list.appendChild(item);';
        echo '});';
        echo '});';
        echo '}';
        echo 'function markAsRead(id){';
        echo 'fetch("/notifications_mark_read.php",{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify({id:id})}).then(()=>location.reload());';
        echo '}';
        echo 'function markAllAsRead(){';
        echo 'fetch("/notifications_mark_all_read.php",{method:"POST"}).then(()=>location.reload());';
        echo '}';
        echo 'setInterval(function(){';
        echo 'fetch("/notifications_count.php").then(r=>r.json()).then(data=>{';
        echo 'const badge=document.querySelector(".notifBadge");';
        echo 'if(data.count>0){';
        echo 'if(!badge){const newBadge=document.createElement("span");newBadge.className="notifBadge";newBadge.textContent=data.count>9?"9+":data.count;notifBell.appendChild(newBadge);}';
        echo 'else{badge.textContent=data.count>9?"9+":data.count;}';
        echo '}else if(badge){badge.remove();}';
        echo '});';
        echo '},30000);';
        echo '}';
        
        // JavaScript para modal de histórico de página
        echo 'let currentHistoryPage=1;';
        echo 'function openPageHistory(){';
        echo '  const modal=document.getElementById("pageHistoryModal");';
        echo '  modal.classList.add("show");';
        echo '  currentHistoryPage=1;';
        echo '  loadPageHistory(1);';
        echo '}';
        echo 'function closePageHistory(){';
        echo '  document.getElementById("pageHistoryModal").classList.remove("show");';
        echo '}';
        echo 'function loadPageHistory(page){';
        echo '  currentHistoryPage=page;';
        echo '  const pageUrl=window.location.pathname;';
        echo '  fetch("/page_history_get.php?page_url="+encodeURIComponent(pageUrl)+"&page="+page)';
        echo '    .then(r=>r.json())';
        echo '    .then(data=>{';
        echo '      const body=document.getElementById("pageHistoryBody");';
        echo '      if(data.items.length===0){';
        echo '        body.innerHTML=\'<div class="historyEmpty"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg><p>Nenhum histórico registrado para esta página.</p></div>\';';
        echo '        document.getElementById("pageHistoryPagination").style.display="none";';
        echo '        return;';
        echo '      }';
        echo '      body.innerHTML="";';
        echo '      data.items.forEach(item=>{';
        echo '        const div=document.createElement("div");';
        echo '        div.className="historyItem";';
        echo '        div.innerHTML=`';
        echo '          <div class="historyAvatar">${item.initials}</div>';
        echo '          <div class="historyContent">';
        echo '            <div class="historyUser">${item.user_name} <span style="color:hsl(var(--muted-foreground));font-weight:400">(${item.user_email})</span></div>';
        echo '            <div class="historyAction">${item.action_description}</div>';
        echo '            <div class="historyTime">${item.created_at}</div>';
        echo '          </div>';
        echo '        `;';
        echo '        body.appendChild(div);';
        echo '      });';
        echo '      const pagination=document.getElementById("pageHistoryPagination");';
        echo '      pagination.style.display="flex";';
        echo '      document.getElementById("historyPageInfo").textContent=`Página ${data.current_page} de ${data.total_pages}`;';
        echo '      document.getElementById("historyPrevBtn").disabled=data.current_page<=1;';
        echo '      document.getElementById("historyNextBtn").disabled=data.current_page>=data.total_pages;';
        echo '    });';
        echo '}';
        echo 'function prevHistoryPage(){';
        echo '  if(currentHistoryPage>1)loadPageHistory(currentHistoryPage-1);';
        echo '}';
        echo 'function nextHistoryPage(){';
        echo '  loadPageHistory(currentHistoryPage+1);';
        echo '}';
        
        // Normalização global de telefones em todos os formulários
        echo 'function normalizePhone(value){';
        echo '  if(!value)return value;';
        echo '  return String(value).replace(/[^0-9]/g,"");';
        echo '}';
        echo 'document.addEventListener("DOMContentLoaded",function(){';
        echo '  document.querySelectorAll("form").forEach(function(form){';
        echo '    form.addEventListener("submit",function(e){';
        echo '      form.querySelectorAll("input").forEach(function(input){';
        echo '        const name=input.name||"";';
        echo '        const id=input.id||"";';
        echo '        const val=input.value||"";';
        echo '        if(input.type==="hidden"&&val.indexOf("@")>-1)return;';
        // Só campos de digitar: opção (radio/checkbox), arquivo, senha, e-mail e endereço
        // ficam como estão (ex.: settings[whatsapp.provider]="gowa" virava "" e não salvava)
        echo '        if(["radio","checkbox","file","password","email","url","submit","button","image","reset"].indexOf((input.type||"").toLowerCase())>-1)return;';
        // Valor com letra não é telefone (nome do número, endereço, chave...)
        echo '        if(/[a-z]/i.test(val))return;';
        echo '        const label=input.labels&&input.labels[0]?input.labels[0].textContent.toLowerCase():"";';
        echo '        if(name.toLowerCase().includes("phone")||name.toLowerCase().includes("telefone")||';
        echo '           name.toLowerCase().includes("whatsapp")||name.toLowerCase().includes("celular")||';
        echo '           id.toLowerCase().includes("phone")||id.toLowerCase().includes("telefone")||';
        echo '           id.toLowerCase().includes("whatsapp")||id.toLowerCase().includes("celular")||';
        echo '           label.includes("telefone")||label.includes("whatsapp")||label.includes("celular")){';
        echo '          input.value=normalizePhone(input.value);';
        echo '        }';
        echo '      });';
        echo '    });';
        echo '  });';
        echo '});';
        
        echo '</script>';

        // Menu em gaveta no celular + contador do Chat Interno
        echo <<<'MLJS'
<script>
(function () {
  var sb = document.getElementById('appSidebar'), btn = document.getElementById('mobileMenuBtn'), ov = document.getElementById('sidebarOverlay');
  if (sb && btn && ov) {
    var setOpen = function (on) { sb.classList.toggle('isOpen', on); document.body.classList.toggle('menuOpen', on); btn.setAttribute('aria-expanded', on ? 'true' : 'false'); };
    btn.addEventListener('click', function () { setOpen(!sb.classList.contains('isOpen')); });
    ov.addEventListener('click', function () { setOpen(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setOpen(false); });
    sb.addEventListener('click', function (e) { if (e.target.closest('a.navItem,a.navSubItem') && window.innerWidth <= 980) setOpen(false); });
    // Arrastar para a esquerda fecha
    var x0 = null;
    sb.addEventListener('touchstart', function (e) { x0 = e.touches[0].clientX; }, { passive: true });
    sb.addEventListener('touchend', function (e) { if (x0 !== null && e.changedTouches[0].clientX - x0 < -60) setOpen(false); x0 = null; }, { passive: true });
    var active = sb.querySelector('.navItem.isActive');
    if (active && window.innerWidth <= 980) { active.scrollIntoView({ block: 'center' }); }
  }
  // Celular: tabela larga rola para o lado dentro de uma caixa própria (a página não estoura)
  if (window.innerWidth <= 760) {
    document.querySelectorAll('main.wrap table').forEach(function (t) {
      var p = t.parentElement;
      if (!p || p.classList.contains('mlTableScroll') || t.closest('.whatsapp-container')) return;
      var ox = getComputedStyle(p).overflowX;
      if (ox === 'auto' || ox === 'scroll') return;
      var w = document.createElement('div');
      w.className = 'mlTableScroll';
      p.insertBefore(w, t);
      w.appendChild(t);
    });
  }
  var badge = document.getElementById('navIchatBadge');
  window.mlSetInternalChatBadge = function (n) {
    if (!badge) return;
    badge.textContent = n > 99 ? '99+' : String(n);
    badge.style.display = n > 0 ? '' : 'none';
  };
  if (badge && location.pathname !== '/internal_chat.php') {
    setInterval(function () {
      if (document.hidden) return;
      fetch('/internal_chat_api.php?action=unread', { credentials: 'same-origin', cache: 'no-store' })
        .then(function (r) { return r.json(); }).then(function (d) { if (d && d.ok) window.mlSetInternalChatBadge(d.unread); }).catch(function () {});
    }, 20000);
  }
})();
</script>
MLJS;
        echo '<div class="pwaBanner" id="pwaBanner" role="dialog" aria-label="Instalar o app">'
            . '<img src="/pwa/icon-192.png" alt="">'
            . '<div class="pwaTxt"><b>Instale o app MultiLife</b><span class="pwaSub"><br>Abra direto da tela inicial do celular, em tela cheia.</span></div>'
            . '<button type="button" style="background:#1aa8a8;color:#fff" onclick="mlPwaInstall()">Instalar</button>'
            . '<button type="button" style="background:transparent;color:#cbd5e1" onclick="mlPwaDismiss()" aria-label="Agora não">✕</button>'
            . '</div>';
        echo pwa_footer_js();

        // Acompanhamento global das captações em andamento (sobrevive a recarregar/trocar de página).
        if (function_exists('dispatch_tracker_render')) {
            try { dispatch_tracker_render(); } catch (Throwable $e) { error_log('[DISPATCH_TRACKER] ' . $e->getMessage()); }
        }
    }
    
    // Modal de histórico de página
    echo '<div id="pageHistoryModal" class="pageHistoryModal" onclick="if(event.target===this)closePageHistory()">';
    echo '<div class="pageHistoryContent">';
    echo '<div class="pageHistoryHeader">';
    echo '<div class="pageHistoryTitle">Histórico de Ações</div>';
    echo '<button class="pageHistoryClose" onclick="closePageHistory()">';
    echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>';
    echo '</button>';
    echo '</div>';
    echo '<div class="pageHistoryBody" id="pageHistoryBody"></div>';
    echo '<div class="historyPagination" id="pageHistoryPagination" style="display:none">';
    echo '<button class="btn" id="historyPrevBtn" onclick="prevHistoryPage()">Anterior</button>';
    echo '<span id="historyPageInfo"></span>';
    echo '<button class="btn" id="historyNextBtn" onclick="nextHistoryPage()">Próxima</button>';
    echo '</div>';
    echo '</div>';
    echo '</div>';

    echo '</body>';
    echo '</html>';
}

// ============================================================================
// ITEM 12: Helpers de gráficos em SVG renderizados no servidor.
// Independem de JavaScript/CDN — sempre aparecem, com os dados fornecidos.
// ============================================================================
if (!function_exists('svg_money_fmt')) {
    function svg_money_fmt(float $v): string {
        return 'R$ ' . number_format($v, 2, ',', '.');
    }
}

/**
 * Gráfico de barras agrupadas (uma ou mais séries) em SVG.
 * @param array $labels rótulos do eixo X
 * @param array $series [ ['name'=>string,'color'=>string,'data'=>float[]], ... ]
 */
if (!function_exists('svg_bar_chart')) {
    function svg_bar_chart(array $labels, array $series, int $height = 300): string {
        $n = count($labels);
        if ($n === 0) {
            return '<div style="padding:40px;text-align:center;color:hsl(var(--muted-foreground))">Sem dados no período</div>';
        }
        // Máximo global entre todas as séries (para escala do eixo Y)
        $max = 0.0;
        $grandTotal = 0.0;
        foreach ($series as $s) {
            foreach ($s['data'] as $v) {
                $fv = (float)$v;
                if ($fv > $max) { $max = $fv; }
                $grandTotal += $fv;
            }
        }
        // Sem nenhum valor em nenhuma série: mostra mensagem amigável em vez de barras vazias.
        if ($grandTotal <= 0) {
            return '<div style="padding:40px;text-align:center;color:hsl(var(--muted-foreground))">Sem movimentações no período</div>';
        }
        if ($max <= 0) { $max = 1.0; }
        // Folga de 12% no topo para caber o rótulo de valor acima da barra mais alta.
        $scaleMax = $max * 1.12;

        $padL = 76; $padR = 20; $padT = 18; $padB = 46;
        // Largura mínima por grupo confortável (evita barras finas quando há poucos meses).
        $minGroupW = 110;
        $w = max(560, $padL + $padR + $minGroupW * $n);
        $plotW = $w - $padL - $padR;
        $plotH = $height - $padT - $padB;
        $groupW = $plotW / $n; // preenche toda a área do gráfico
        $nSeries = max(1, count($series));
        // Barras ocupam 70% da largura do grupo, divididas entre as séries.
        $barsAreaW = $groupW * 0.70;
        $barW = $barsAreaW / $nSeries;
        $groupPad = ($groupW - $barsAreaW) / 2;

        $svg = '<svg viewBox="0 0 ' . $w . ' ' . $height . '" width="100%" height="' . $height . '" preserveAspectRatio="xMinYMin meet" font-family="inherit">';

        // Grade horizontal + rótulos do eixo Y
        for ($i = 0; $i <= 4; $i++) {
            $yv = $scaleMax * $i / 4;
            $y = $padT + $plotH - ($plotH * $i / 4);
            $svg .= '<line x1="' . $padL . '" y1="' . round($y, 1) . '" x2="' . ($w - $padR) . '" y2="' . round($y, 1) . '" stroke="rgba(0,0,0,0.08)" stroke-width="1"/>';
            $svg .= '<text x="' . ($padL - 8) . '" y="' . round($y + 4, 1) . '" text-anchor="end" font-size="10" fill="#6b7280">R$ ' . number_format($yv, 0, ',', '.') . '</text>';
        }

        for ($i = 0; $i < $n; $i++) {
            $groupX = $padL + $groupW * $i;
            $si = 0;
            foreach ($series as $s) {
                $val = (float)($s['data'][$i] ?? 0);
                $bh = ($val / $scaleMax) * $plotH;
                $bx = $groupX + $groupPad + $si * $barW;
                $by = $padT + $plotH - $bh;
                $rectW = max(6, $barW - 4);
                // Só desenha a barra se houver valor (>0); zero não polui o gráfico.
                if ($val > 0) {
                    $svg .= '<rect x="' . round($bx, 1) . '" y="' . round($by, 1) . '" width="' . round($rectW, 1) . '" height="' . round($bh, 1) . '" fill="' . $s['color'] . '" rx="3">';
                    $svg .= '<title>' . htmlspecialchars($s['name'] . ': ' . svg_money_fmt($val), ENT_QUOTES) . '</title>';
                    $svg .= '</rect>';
                    // Rótulo de valor acima da barra (formato abreviado)
                    $lblVal = $val >= 1000 ? ('R$ ' . number_format($val / 1000, 1, ',', '.') . 'k') : ('R$ ' . number_format($val, 0, ',', '.'));
                    $svg .= '<text x="' . round($bx + $rectW / 2, 1) . '" y="' . round($by - 5, 1) . '" text-anchor="middle" font-size="9" font-weight="600" fill="#374151">' . htmlspecialchars($lblVal, ENT_QUOTES) . '</text>';
                }
                $si++;
            }
            $lx = $groupX + $groupW / 2;
            $svg .= '<text x="' . round($lx, 1) . '" y="' . ($height - 24) . '" text-anchor="middle" font-size="10" fill="#6b7280">' . htmlspecialchars((string)$labels[$i], ENT_QUOTES) . '</text>';
        }

        $svg .= '</svg>';

        $leg = '<div style="display:flex;gap:18px;flex-wrap:wrap;justify-content:center;margin-top:8px">';
        foreach ($series as $s) {
            $leg .= '<div style="display:flex;align-items:center;gap:6px;font-size:12px">';
            $leg .= '<span style="width:12px;height:12px;border-radius:3px;background:' . $s['color'] . ';display:inline-block"></span>';
            $leg .= htmlspecialchars($s['name'], ENT_QUOTES);
            $leg .= '</div>';
        }
        $leg .= '</div>';

        return '<div style="overflow-x:auto">' . $svg . '</div>' . $leg;
    }
}

/**
 * Gráfico de rosca (doughnut) em SVG.
 * @param array $items [ ['label'=>string,'value'=>float,'color'=>string], ... ]
 */
if (!function_exists('svg_donut_chart')) {
    function svg_donut_chart(array $items, int $size = 240): string {
        $total = 0.0;
        foreach ($items as $it) { $total += (float)$it['value']; }

        $cx = $size / 2; $cy = $size / 2;
        $r = $size / 2 - 8; $inner = $r * 0.6;
        $svg = '<svg viewBox="0 0 ' . $size . ' ' . $size . '" width="' . $size . '" height="' . $size . '" font-family="inherit">';

        if ($total <= 0) {
            $svg .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="' . round(($r + $inner) / 2, 1) . '" fill="none" stroke="rgba(0,0,0,0.08)" stroke-width="' . round($r - $inner, 1) . '"/>';
            $svg .= '<text x="' . $cx . '" y="' . ($cy + 4) . '" text-anchor="middle" font-size="12" fill="#6b7280">Sem dados</text>';
            $svg .= '</svg>';
            return '<div style="display:flex;justify-content:center">' . $svg . '</div>';
        }

        // Caso especial: uma única fatia representa (praticamente) 100% do total.
        // Um arco SVG de 360° é degenerado (pontos inicial/final coincidem) e não desenha nada,
        // então usamos um anel completo via <circle> com stroke.
        $fullSlice = null;
        foreach ($items as $it) {
            $val = (float)$it['value'];
            if ($val > 0 && ($val / $total) >= 0.9999) { $fullSlice = $it; break; }
        }
        if ($fullSlice !== null) {
            $midR = ($r + $inner) / 2;
            $strokeW = $r - $inner;
            $svg .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="' . round($midR, 2) . '" fill="none" stroke="' . $fullSlice['color'] . '" stroke-width="' . round($strokeW, 2) . '">';
            $svg .= '<title>' . htmlspecialchars($fullSlice['label'] . ': ' . svg_money_fmt((float)$fullSlice['value']) . ' (100%)', ENT_QUOTES) . '</title>';
            $svg .= '</circle>';
        } else {
            $angle = -M_PI / 2;
            foreach ($items as $it) {
                $val = (float)$it['value'];
                if ($val <= 0) { continue; }
                $frac = $val / $total;
                $a2 = $angle + $frac * 2 * M_PI;
                $x1 = $cx + $r * cos($angle); $y1 = $cy + $r * sin($angle);
                $x2 = $cx + $r * cos($a2);    $y2 = $cy + $r * sin($a2);
                $ix2 = $cx + $inner * cos($a2); $iy2 = $cy + $inner * sin($a2);
                $ix1 = $cx + $inner * cos($angle); $iy1 = $cy + $inner * sin($angle);
                $large = ($frac > 0.5) ? 1 : 0;
                $d = 'M ' . round($x1, 2) . ' ' . round($y1, 2)
                   . ' A ' . round($r, 2) . ' ' . round($r, 2) . ' 0 ' . $large . ' 1 ' . round($x2, 2) . ' ' . round($y2, 2)
                   . ' L ' . round($ix2, 2) . ' ' . round($iy2, 2)
                   . ' A ' . round($inner, 2) . ' ' . round($inner, 2) . ' 0 ' . $large . ' 0 ' . round($ix1, 2) . ' ' . round($iy1, 2)
                   . ' Z';
                $pct = number_format($frac * 100, 1) . '%';
                $svg .= '<path d="' . $d . '" fill="' . $it['color'] . '">';
                $svg .= '<title>' . htmlspecialchars($it['label'] . ': ' . svg_money_fmt($val) . ' (' . $pct . ')', ENT_QUOTES) . '</title>';
                $svg .= '</path>';
                $angle = $a2;
            }
        }
        $svg .= '<text x="' . $cx . '" y="' . ($cy - 2) . '" text-anchor="middle" font-size="11" fill="#6b7280">Total</text>';
        $svg .= '<text x="' . $cx . '" y="' . ($cy + 14) . '" text-anchor="middle" font-size="13" font-weight="700" fill="#111827">' . htmlspecialchars(svg_money_fmt($total), ENT_QUOTES) . '</text>';
        $svg .= '</svg>';

        $leg = '<div style="display:grid;gap:6px;margin-top:12px">';
        foreach ($items as $it) {
            $val = (float)$it['value'];
            $pct = $total > 0 ? number_format($val / $total * 100, 1) . '%' : '0%';
            $leg .= '<div style="display:flex;align-items:center;justify-content:space-between;font-size:12px">';
            $leg .= '<span style="display:flex;align-items:center;gap:6px"><span style="width:12px;height:12px;border-radius:3px;background:' . $it['color'] . ';display:inline-block"></span>' . htmlspecialchars($it['label'], ENT_QUOTES) . '</span>';
            $leg .= '<span style="font-weight:600">' . htmlspecialchars(svg_money_fmt($val), ENT_QUOTES) . ' <span style="color:#6b7280;font-weight:400">(' . $pct . ')</span></span>';
            $leg .= '</div>';
        }
        $leg .= '</div>';

        return '<div style="display:flex;justify-content:center">' . $svg . '</div>' . $leg;
    }
}
