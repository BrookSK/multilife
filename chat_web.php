<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('chat.manage');

// Atualização automática da lista (?list_only=1): só o HTML da lista de conversas
$chatListOnly = (($_GET['list_only'] ?? '') === '1') && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET';
if ($chatListOnly) {
    ob_start();
}

// Buscar especialidades
$specialtiesStmt = db()->query("SELECT id, name FROM specialties WHERE status = 'active' ORDER BY name ASC");
$specialties = $specialtiesStmt->fetchAll();

// Definir variáveis GET no início
$selectedChat = isset($_GET['chat']) ? trim((string)$_GET['chat']) : '';
$chatType = isset($_GET['type']) ? trim((string)$_GET['type']) : 'all';
$searchQuery = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
$instanceFilter = isset($_GET['instance']) ? trim((string)$_GET['instance']) : '';
$attendantFilter = isset($_GET['attendant']) ? (int)$_GET['attendant'] : 0;
$chatName = ''; // Inicializar para evitar erro no JavaScript

// PERSISTÊNCIA DOS FILTROS: o filtro que não veio na URL é restaurado da sessão.
// Assim abrir/fechar uma conversa, trocar de WhatsApp ou sair e voltar para o
// chat mantém aba, WhatsApp, atendente e busca. Para limpar um filtro, a URL
// envia o parâmetro vazio (ex.: "Todos WhatsApp" manda instance=).
$savedChatFilters = isset($_SESSION['chat_web_filters']) && is_array($_SESSION['chat_web_filters'])
    ? $_SESSION['chat_web_filters'] : [];
$instanceFromSession = false;
if (!array_key_exists('type', $_GET) && isset($savedChatFilters['type'])) {
    $chatType = (string)$savedChatFilters['type'];
}
if (!array_key_exists('q', $_GET) && isset($savedChatFilters['q'])) {
    $searchQuery = (string)$savedChatFilters['q'];
}
if (!array_key_exists('instance', $_GET) && !empty($savedChatFilters['instance'])) {
    $instanceFilter = (string)$savedChatFilters['instance'];
    $instanceFromSession = true;
}
if (!array_key_exists('attendant', $_GET) && isset($savedChatFilters['attendant'])) {
    $attendantFilter = (int)$savedChatFilters['attendant'];
}
if ($chatType === '') {
    $chatType = 'all';
}

// Buscar configurações da API do WhatsApp
// MULTI-INSTÂNCIA: Usar a instância do usuário logado (se tiver), senão a padrão
$baseUrl = wa_api_base_url();
$apiKey = wa_api_key();

$currentUserId = (int)($_SESSION['auth_user_id'] ?? 0);
$userInstance = whatsapp_get_user_instance($currentUserId);
// Assinatura das mensagens: nome do usuário logado (sem asteriscos, que quebrariam o negrito)
$chatSignatureName = trim(str_replace(['*', "\n", "\r"], ' ', (string)(auth_user()['name'] ?? '')));
$instanceName = $userInstance ? $userInstance['instance_name'] : wa_default_instance();

// FILTRO POR WHATSAPP: mostrar apenas as instâncias vinculadas ao usuário logado
$availableInstances = [];
try {
    // Admin vê as conversas de TODOS os WhatsApps; os demais, só os vinculados a ele.
    $availableInstances = whatsapp_chat_instances_for_user($currentUserId);
} catch (Throwable $e) {
    error_log('[CHAT] Erro ao listar instancias de WhatsApp: ' . $e->getMessage());
    $availableInstances = [];
}

// Validar que a instância filtrada realmente existe (evita valor inválido).
// Se não for válida, ignora o filtro e cai no comportamento padrão.
if ($instanceFilter !== '') {
    $instanceNames = array_map(static fn($i) => (string)($i['instance_name'] ?? ''), $availableInstances);
    if (in_array($instanceFilter, $instanceNames, true)) {
        // Ações (envio, gravação de contatos/mensagens) usam a instância escolhida.
        $instanceName = $instanceFilter;
    } else {
        $instanceFilter = '';
    }
}

// FILTRO POR ATENDENTE: apenas admin pode filtrar/atribuir conversas por atendente.
$isChatAdmin = rbac_user_has_role($currentUserId, 'admin');
$chatAttendants = [];
if ($isChatAdmin) {
    try {
        $chatAttendants = chat_list_attendants();
    } catch (Throwable $e) {
        error_log('[CHAT] Erro ao listar atendentes: ' . $e->getMessage());
        $chatAttendants = [];
    }
    // Validar que o atendente filtrado existe na lista (evita valor inválido)
    if ($attendantFilter > 0) {
        $attendantIds = array_map(static fn($a) => (int)$a['id'], $chatAttendants);
        if (!in_array($attendantFilter, $attendantIds, true)) {
            $attendantFilter = 0;
        }
    }
} else {
    // Usuário não-admin não pode aplicar o filtro por atendente.
    $attendantFilter = 0;
}

// WhatsApp restaurado da sessão + conversa aberta por link externo (ex.: "abrir
// conversa" em outra tela): só mantém o filtro se a conversa for desse WhatsApp,
// senão as mensagens dela ficariam escondidas.
if ($instanceFromSession && $instanceFilter !== '' && $selectedChat !== '' && strpos($selectedChat, '@g.us') === false) {
    try {
        $stBelongs = db()->prepare(
            'SELECT 1 FROM chat_contacts WHERE remote_jid = ? AND instance_name = ?
             UNION SELECT 1 FROM chat_messages WHERE remote_jid = ? AND instance_name = ? LIMIT 1'
        );
        $stBelongs->execute([$selectedChat, $instanceFilter, $selectedChat, $instanceFilter]);
        if (!$stBelongs->fetchColumn()) {
            $instanceFilter = '';
            $instanceName = $userInstance ? $userInstance['instance_name'] : wa_default_instance();
        }
    } catch (Throwable $e) {
        error_log('[CHAT] Erro ao validar instancia da conversa: ' . $e->getMessage());
    }
}

// WHATSAPP DA CONVERSA ABERTA (?ci=): separa a conversa quando o mesmo contato
// fala com mais de um WhatsApp do usuário. É diferente do filtro da lista: com
// "Todos WhatsApp" a lista mostra um item por WhatsApp e cada um abre só as
// mensagens daquele número. Com filtro de WhatsApp ativo, a conversa usa o filtro.
$userInstanceNames = array_values(array_filter(array_map(
    static fn($i) => (string)($i['instance_name'] ?? ''),
    $availableInstances
), static fn($n) => $n !== ''));
$chatInstance = '';
// ?ci= escolhido de propósito (ex.: Lista de Espera abre pelo WhatsApp que enviou a
// captação, Nova Conversa pelo WhatsApp escolhido) vale mais que o filtro da lista.
$ciParam = isset($_GET['ci']) ? trim((string)$_GET['ci']) : '';
if ($ciParam !== '' && in_array($ciParam, $userInstanceNames, true)) {
    $chatInstance = $ciParam;
} elseif ($instanceFilter !== '') {
    $chatInstance = $instanceFilter;
}
// Conversa privada aberta sem WhatsApp definido (link de outra tela): se o contato
// tem mensagens em mais de um WhatsApp do usuário, abre no mais recente para não misturar.
if ($chatInstance === '' && $selectedChat !== '' && strpos($selectedChat, '@g.us') === false && count($userInstanceNames) > 1) {
    try {
        $phCi = implode(',', array_fill(0, count($userInstanceNames), '?'));
        $stCi = db()->prepare("SELECT instance_name, MAX(id) AS last_id FROM chat_messages
                               WHERE remote_jid = ? AND instance_name IN ($phCi)
                               GROUP BY instance_name ORDER BY last_id DESC");
        $stCi->execute(array_merge([$selectedChat], $userInstanceNames));
        $ciRows = $stCi->fetchAll(PDO::FETCH_ASSOC);
        if (count($ciRows) > 1) {
            $chatInstance = (string)$ciRows[0]['instance_name'];
        }
    } catch (Throwable $e) {
        error_log('[CHAT] Erro ao escolher WhatsApp da conversa: ' . $e->getMessage());
    }
}
if ($chatInstance !== '') {
    // Envio e gravação usam o WhatsApp da conversa
    $instanceName = $chatInstance;
}

// Rótulo amigável de cada WhatsApp (apelido > usuários vinculados > nome técnico)
$instanceLabels = [];
foreach ($availableInstances as $inst) {
    $instKey = (string)($inst['instance_name'] ?? '');
    if ($instKey === '') {
        continue;
    }
    $instanceLabels[$instKey] = (string)($inst['display_name'] ?? '') !== '' ? (string)$inst['display_name']
        : ((string)($inst['linked_user_names'] ?? '') !== '' ? (string)$inst['linked_user_names']
        : ((string)($inst['user_name'] ?? '') !== '' ? (string)$inst['user_name'] : $instKey));
}

// Guardar os filtros atuais (já validados) para as próximas navegações.
$_SESSION['chat_web_filters'] = [
    'type' => $chatType,
    'q' => $searchQuery,
    'instance' => $instanceFilter,
    'attendant' => $attendantFilter,
];
if ($chatListOnly && function_exists('session_release')) {
    session_release(); // atualização da lista não trava as outras telas
}

// Quantas conversas a lista mostra: começa com 50 e a rolagem até o fim pede mais
// (?list_limit=100, 150...; a atualização automática mantém o que já foi carregado).
$chatListLimit = max(50, min(2000, (int)ceil(((int)($_GET['list_limit'] ?? 50)) / 50) * 50));
$chatsHasMore = false;

// Query string com os filtros atuais, usada em todos os links do chat.
$chatFilterParams = ['type' => $chatType];
if ($instanceFilter !== '') {
    $chatFilterParams['instance'] = $instanceFilter;
}
if ($attendantFilter > 0) {
    $chatFilterParams['attendant'] = $attendantFilter;
}
if ($searchQuery !== '') {
    $chatFilterParams['q'] = $searchQuery;
}
$chatFilterQS = '&' . http_build_query($chatFilterParams, '', '&', PHP_QUERY_RFC3986);

$success = '';
$error = '';
$debugConsole = [];

// Função para formatar telefone no padrão API do WhatsApp
function format_phone_whatsapp($phone) {
    if (empty($phone)) return '';
    
    // Remover todos os caracteres não numéricos
    $cleaned = preg_replace('/[^0-9]/', '', $phone);
    
    // Se começar com 0, remover
    if (substr($cleaned, 0, 1) === '0') {
        $cleaned = substr($cleaned, 1);
    }
    
    // Se não tiver código do país (55 para Brasil), adicionar
    if (strlen($cleaned) === 10 || strlen($cleaned) === 11) {
        $cleaned = '55' . $cleaned;
    }
    
    return $cleaned;
}

// Normalizar JID para evitar duplicação de chats (mesma função do webhook)
function normalizeJid(string $jid): string {
    // Extrair apenas o número base (sem sufixos)
    $numberOnly = preg_replace('/@(s\.whatsapp\.net|g\.us|lid|c\.us|broadcast)$/', '', $jid);
    
    // Se é grupo, manter @g.us
    if (strpos($jid, '@g.us') !== false) {
        return $numberOnly . '@g.us';
    }
    
    // Para números individuais, sempre usar @s.whatsapp.net (padrão)
    return $numberOnly . '@s.whatsapp.net';
}

// PROCESSAR ENVIO DE MENSAGEM
$isAjax = (isset($_POST['ajax']) && $_POST['ajax'] === '1') || 
          (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'send_message') {
        $debugId = uniqid('MSG_'); // ID único por tentativa de envio
        error_log("[$debugId] === INICIO ENVIO === isAjax:" . ($isAjax?'sim':'nao') . " | POST:" . json_encode(array_keys($_POST)));

        // Buscar número de qualquer um dos 3 campos possíveis
        $phoneNumber = trim($_POST['phone_number'] ?? '');
        if (empty($phoneNumber)) {
            $phoneNumber = trim($_POST['contact_phone_professional'] ?? '');
        }
        if (empty($phoneNumber)) {
            $phoneNumber = trim($_POST['contact_phone_patient'] ?? '');
        }
        if (empty($phoneNumber)) {
            $phoneNumber = trim($_POST['contact_phone_manual'] ?? '');
        }
        
        $message = trim($_POST['message'] ?? '');
        error_log("[$debugId] phone_number:'$phoneNumber' | message_len:" . strlen($message));
        
        if (empty($phoneNumber) || empty($message)) {
            error_log("[$debugId] ERRO: phone ou message vazio");
            $error = 'Número e mensagem são obrigatórios';
        } else {
            // Usar o JID diretamente se já contém @
            $remoteJid = $phoneNumber;
            
            // Se não contém @, formatar como número de telefone individual
            if (strpos($remoteJid, '@') === false) {
                // Formatar número automaticamente para padrão API do WhatsApp
                $remoteJid = format_phone_whatsapp($phoneNumber);
                $remoteJid .= '@s.whatsapp.net';
            }
            // Se já contém @g.us (grupo) ou @s.whatsapp.net (individual), usar como está
            error_log("[$debugId] remoteJid:'$remoteJid' | baseUrl:'$baseUrl' | instance:'$instanceName'");
            
            // Não fazemos sleep aqui para não bloquear o request
            file_put_contents(sys_get_temp_dir() . '/wa_last_send_' . md5($remoteJid), (string)time());

            // Enviar via WhatsAppApi
            $isGroupMsg = strpos($remoteJid, '@g.us') !== false;
            error_log("[$debugId] SEND via WhatsAppApi jid:'$remoteJid' isGroup:" . ($isGroupMsg ? 'sim' : 'nao'));
            
            try {
                // Escolha da instância para o envio:
                // 1) Se há filtro de WhatsApp específico ativo, usa essa instância.
                // 2) Caso contrário, usa a instância do usuário logado (a conectada),
                //    e só cai na instância padrão global se o usuário não tiver nenhuma.
                // Sempre um WhatsApp DO USUÁRIO (o filtro, o da conversa ou o dele).
                // WhatsApp escolhido na Nova Conversa vale primeiro (e a conversa abre nele)
                $postedInstance = trim((string)($_POST['send_instance'] ?? ''));
                if ($postedInstance !== '' && in_array($postedInstance, $userInstanceNames, true)) {
                    $chatInstance = $postedInstance;
                } elseif ($postedInstance !== '') {
                    throw new Exception('O WhatsApp escolhido não está disponível para você.');
                }
                $sendInstance = whatsapp_chat_instance_for_user($currentUserId, $remoteJid, $chatInstance !== '' ? $chatInstance : $instanceFilter);
                if ($sendInstance !== '') {
                    $api = new WhatsAppApi($baseUrl, $apiKey, $sendInstance);
                } else {
                    $api = whatsapp_get_api_for_user($currentUserId);
                }
                // Alinhar o instance_name gravado no banco com a instância usada no envio
                $instanceName = $api->getInstance();
                $sendOptions = $isGroupMsg ? [] : ['delay' => 1200];
                $res = $api->sendText($remoteJid, $message, $sendOptions);
                // Grupo: o número escolhido não está conectado (ex.: número antigo sem
                // aparelho no GOWA) → tenta pelos outros números do grupo, conectados primeiro
                if ($isGroupMsg && whatsapp_send_error_is_session($res)) {
                    $tried = [$api->getInstance()];
                    foreach (whatsapp_group_send_candidates($currentUserId, $remoteJid) as $altInst) {
                        if (in_array($altInst, $tried, true) || count($tried) >= 4) {
                            continue;
                        }
                        $tried[] = $altInst;
                        try {
                            $altApi = new WhatsAppApi($baseUrl, $apiKey, $altInst);
                            $altRes = $altApi->sendText($remoteJid, $message, $sendOptions);
                        } catch (Throwable $altEx) {
                            error_log("[$debugId] grupo: tentativa por '$altInst' falhou: " . $altEx->getMessage());
                            continue;
                        }
                        $altCode = (int)($altRes['status'] ?? 0);
                        error_log("[$debugId] grupo: '" . $tried[0] . "' sem conexão, tentou '$altInst' → HTTP $altCode");
                        if ($altCode === 200 || $altCode === 201) {
                            $api = $altApi;
                            $res = $altRes;
                            $instanceName = $altInst;
                            break;
                        }
                        if (!whatsapp_send_error_is_session($altRes)) {
                            $res = $altRes; // erro de outro tipo: mostra esse
                            break;
                        }
                    }
                }
            } catch (Exception $apiEx) {
                $res = ['status' => 0, 'json' => null, 'body_raw' => $apiEx->getMessage()];
            }
            $httpCode = (int)($res['status'] ?? 0);
            $response = is_string($res['body_raw'] ?? null)
                        ? $res['body_raw']
                        : json_encode($res['json'] ?? []);
            error_log("[$debugId] RESP HTTP:$httpCode resp:" . substr((string)$response, 0, 300));
            
            if ($httpCode === 200 || $httpCode === 201) {
                // OBRIGATÓRIO: Salvar mensagem no banco de dados
                $savedToDb = false;
                $dbError = '';
                $lastId = 0;
                $sentExternalId = '';
                $timestamp = time();
                
                try {
                    // Verificar se tabela existe
                    $tableExists = db()->query("SHOW TABLES LIKE 'chat_messages'")->fetch();
                    
                    if (!$tableExists) {
                        // Criar tabela apenas se não existir
                        db()->exec("
                            CREATE TABLE chat_messages (
                                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                                remote_jid VARCHAR(100) NOT NULL,
                                message_text TEXT NOT NULL,
                                from_me TINYINT(1) NOT NULL DEFAULT 0,
                                message_timestamp INT UNSIGNED NOT NULL,
                                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                                PRIMARY KEY (id),
                                INDEX idx_remote_jid (remote_jid),
                                INDEX idx_timestamp (message_timestamp)
                            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                        ");
                    }
                    
                    $timestamp = time();
                    
                    // NORMALIZAR JID antes de salvar para evitar duplicação
                    $normalizedJid = normalizeJid($remoteJid);
                    error_log("[$debugId] DB_SAVE - Original JID: '$remoteJid' | Normalized: '$normalizedJid'");
                    
                    // ID da mensagem no WhatsApp (key.id): o webhook usa para reconhecer
                    // o "eco" desta mensagem e não gravar duplicada.
                    $sentExternalId = '';
                    if (is_array($res['json'] ?? null)) {
                        $sentExternalId = (string)($res['json']['key']['id'] ?? ($res['json']['data']['key']['id'] ?? ''));
                    }
                    // Lock + checagem: o webhook da API do WhatsApp costuma chegar ANTES da
                    // resposta do envio; sem isso a mensagem era gravada duas vezes.
                    $sentLocked = $sentExternalId !== '' && chat_msg_lock($sentExternalId, 10);
                    try {
                        $existingSentId = chat_msg_find_by_external_id($sentExternalId);
                        if ($existingSentId > 0) {
                            $savedToDb = true;
                            $newSentId = $existingSentId;
                        } else {
                            $stmt = db()->prepare("
                                INSERT INTO chat_messages (remote_jid, instance_name, message_text, from_me, message_timestamp, external_message_id)
                                VALUES (?, ?, ?, 1, ?, ?)
                            ");
                            $savedToDb = $stmt->execute([$normalizedJid, $instanceName, $message, $timestamp, $sentExternalId !== '' ? $sentExternalId : null]);
                            $newSentId = $savedToDb ? (int)db()->lastInsertId() : 0;
                        }
                    } finally {
                        if ($sentLocked) {
                            chat_msg_unlock($sentExternalId);
                        }
                    }
                    
                    // Verificar se realmente salvou
                    if ($savedToDb) {
                        $lastId = $newSentId;
                        if (!$lastId) {
                            $savedToDb = false;
                            $dbError = "INSERT não retornou ID";
                            error_log("[$debugId] DB_SAVE FALHOU: INSERT sem ID");
                        } else {
                            // Salvar/atualizar contato na tabela de chats ativos
                            try {
                                // Criar tabela de contatos se não existir
                                db()->exec("
                                    CREATE TABLE IF NOT EXISTS chat_contacts (
                                        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                                        remote_jid VARCHAR(100) NOT NULL UNIQUE,
                                        contact_name VARCHAR(255) DEFAULT NULL,
                                        profile_picture_url TEXT DEFAULT NULL,
                                        is_group TINYINT(1) NOT NULL DEFAULT 0,
                                        last_message_timestamp INT UNSIGNED DEFAULT NULL,
                                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                                        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                                        PRIMARY KEY (id),
                                        UNIQUE INDEX idx_remote_jid (remote_jid),
                                        INDEX idx_last_message (last_message_timestamp)
                                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                                ");
                                
                                // Inserir ou atualizar contato (usar JID normalizado)
                                $isGroup = strpos($normalizedJid, '@g.us') !== false ? 1 : 0;
                                $contactName = str_replace(['@s.whatsapp.net', '@g.us'], '', $normalizedJid);
                                
                                error_log("[$debugId] CONTACT_SAVE - normalizedJid: '$normalizedJid' | contactName: '$contactName'");
                                
                                $stmtContact = db()->prepare("
                                    INSERT INTO chat_contacts (remote_jid, instance_name, contact_name, is_group, last_message_timestamp)
                                    VALUES (?, ?, ?, ?, ?)
                                    ON DUPLICATE KEY UPDATE 
                                        instance_name = COALESCE(VALUES(instance_name), instance_name),
                                        last_message_timestamp = VALUES(last_message_timestamp),
                                        updated_at = CURRENT_TIMESTAMP
                                ");
                                $stmtContact->execute([$normalizedJid, $instanceName, $contactName, $isGroup, $timestamp]);
                                
                                // Buscar perfil do contato da API do WhatsApp
                                try {
                                    $profileUrl = $baseUrl . '/chat/fetchProfile/' . urlencode($instanceName);
                                    $profilePayload = json_encode(['number' => $remoteJid]);
                                    
                                    $rawProfile = wa_raw_request('POST', $profileUrl, $profilePayload, 5);
                                    $profileResponse = $rawProfile['body'];
                                    $profileHttpCode = $rawProfile['status'];
                                    
                                    if ($profileHttpCode === 200 && $profileResponse) {
                                        $profileData = json_decode($profileResponse, true);
                                        // API retorna 'picture' ao invés de 'profilePictureUrl'
                                        $profilePic = $profileData['picture'] ?? null;
                                        
                                        // Atualizar contato com foto (API não retorna nome)
                                        if ($profilePic) {
                                            $updateStmt = db()->prepare("
                                                UPDATE chat_contacts 
                                                SET profile_picture_url = ?
                                                WHERE remote_jid = ?
                                            ");
                                            $updateStmt->execute([$profilePic, $remoteJid]);
                                            error_log("Foto de perfil atualizada: " . $profilePic);
                                        }
                                    }
                                } catch (Exception $e) {
                                    error_log("Erro ao buscar perfil: " . $e->getMessage());
                                }
                            } catch (Exception $e) {
                                error_log("Erro ao salvar contato: " . $e->getMessage());
                            }
                        }
                    }
                    
                } catch (Exception $e) {
                    $dbError = $e->getMessage();
                    error_log("[$debugId] DB_SAVE EXCECAO: $dbError");
                }

                error_log("[$debugId] DB_SAVE resultado: " . ($savedToDb ? "OK id=$lastId" : "FALHOU err=$dbError"));

                // Se não salvou no banco, mostrar erro e NÃO redirecionar
                if (!$savedToDb) {
                    $error = "ERRO CRÍTICO: Mensagem não foi salva no banco de dados. Erro: " . $dbError . ". Entre em contato com o suporte.";
                    if ($isAjax) {
                        error_log("[$debugId] JSON_RESP success:false erro_db");
                        header('Content-Type: application/json');
                        echo json_encode(['success' => false, 'error' => $error]);
                        exit();
                    }
                } else {
                    // Sucesso
                    if ($isAjax) {
                        error_log("[$debugId] JSON_RESP success:true ts=$timestamp");
                        header('Content-Type: application/json');
                        echo json_encode([
                            'success' => true,
                            'message' => $message,
                            'timestamp' => $timestamp,
                            'message_id' => (int)$lastId,
                            'external_message_id' => $sentExternalId !== '' ? $sentExternalId : null,
                        ]);
                        exit();
                    }
                    // Volta para a conversa mantendo os filtros (aba, WhatsApp, atendente, busca)
                    $redirectParams = $chatFilterParams;
                    if ($chatInstance !== '') {
                        $redirectParams['ci'] = $chatInstance;
                    }
                    if (!isset($_GET['type']) && strpos($remoteJid, '@g.us') !== false) {
                        $redirectParams['type'] = 'grupos';
                    }
                    header('Location: /chat_web.php?chat=' . urlencode($remoteJid) . '&success=1&' . http_build_query($redirectParams, '', '&', PHP_QUERY_RFC3986));
                    exit();
                }
            } else {
                $responseData = json_decode($response, true);

                // Extrair mensagem de erro como string segura (API pode retornar array/objeto aninhado)
                $rawMsg = $responseData['message'] ?? $responseData['response']['message'] ?? $response;
                if (is_array($rawMsg)) {
                    $rawMsg = json_encode($rawMsg, JSON_UNESCAPED_UNICODE);
                }
                $errorMsg = (string)$rawMsg;

                // Mensagem amigável para erros comuns
                $isGroup = strpos($remoteJid, '@g.us') !== false;
                if (strpos($response, 'SessionError') !== false || strpos($response, 'No sessions') !== false) {
                    if ($isGroup) {
                        $error = '❌ Não foi possível enviar para este grupo. Ele pode estar dentro de uma Comunidade do WhatsApp, o que impede o envio via API. Tente remover o grupo da comunidade ou crie um grupo normal (fora de comunidades).';
                    } else {
                        $error = '❌ WhatsApp desconectado. Reconecte em Configurações → API do WhatsApp.';
                    }
                } elseif (strpos($response, 'Connection Closed') !== false) {
                    $error = '❌ Conexão com WhatsApp fechada. Aguarde e tente novamente.';
                } else {
                    $error = 'Erro ' . $httpCode . ': ' . substr($errorMsg, 0, 200);
                }
                if ($isAjax) {
                    header('Content-Type: application/json');
                    echo json_encode(['success' => false, 'error' => (string)$error]);
                    exit();
                }
            }
        }
    } elseif ($_POST['action'] === 'create_group') {
        $specialty = trim($_POST['specialty'] ?? '');
        $location = strtoupper(trim($_POST['location'] ?? ''));
        
        if (empty($specialty) || empty($location)) {
            $error = 'Especialidade e localização são obrigatórias.';
        } elseif (empty($baseUrl) || empty($apiKey) || empty($instanceName)) {
            $error = 'API do WhatsApp não configurada. Configure em Configurações > API do WhatsApp.';
        } else {
            // Gerar número sequencial do grupo
            try {
                $countStmt = db()->prepare('SELECT COUNT(*) FROM chat_groups WHERE specialty = ? AND region = ?');
                $countStmt->execute([$specialty, $location]);
                $groupNumber = (int)$countStmt->fetchColumn() + 1;
            } catch (Exception $e) {
                $groupNumber = 1;
            }
            
            // Padrão: Especialidade - Localização - Número
            $groupName = $specialty . ' - ' . $location . ' - ' . $groupNumber;
            
            // Criar grupo - tentar com número no formato correto
            // Nos logs do webhook, o número aparece como sender
            // Vamos tentar apenas com o número sem @s.whatsapp.net
            $url = $baseUrl . '/group/create/' . urlencode($instanceName);
            
            // Tentar com apenas o número (a API pode adicionar o sufixo automaticamente)
            $payload = json_encode([
                'subject' => $groupName,
                'description' => 'Grupo criado pelo sistema MultiLife',
                // API oficial: ninguém é adicionado na criação (só por link de convite)
                'participants' => wa_groups_is_cloud() ? [] : ['5517991253062']
            ]);
            
            
            // Tentar criar o grupo com até 3 tentativas (erro 1006 é intermitente)
            $maxRetries = 3;
            $response = '';
            $httpCode = 0;
            $curlError = '';
            
            for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
                
                $rawCreate = wa_raw_request('POST', $url, $payload, 60);
                $response = $rawCreate['body'];
                $httpCode = $rawCreate['status'];
                $curlError = $rawCreate['error'];
                
                
                // Se sucesso ou erro que não seja 1006, parar tentativas
                if ($httpCode === 200 || $httpCode === 201) {
                    break;
                }
                
                $responseData = json_decode($response, true);
                $errorMsg = $responseData['response']['message'][0] ?? '';
                
                // Se não for erro 1006 nem Connection Closed, não faz sentido tentar novamente
                $responseArr = json_decode($response, true);
                $msgs = $responseArr['response']['message'] ?? [];
                $isRetryable = false;
                foreach ((array)$msgs as $m) {
                    if (strpos((string)$m, 'Error creating group') !== false || strpos((string)$m, 'Connection Closed') !== false) {
                        $isRetryable = true;
                        break;
                    }
                }
                if (!$isRetryable) {
                    break;
                }
                
                // Aguardar antes de tentar novamente
                if ($attempt < $maxRetries) {
                    sleep(5);
                }
            }
            
            if ($httpCode === 200 || $httpCode === 201) {
                $responseData = json_decode($response, true);
                $groupJid = $responseData['id'] ?? '';
                
                
                // Salvar grupo no banco de dados
                if (!empty($groupJid)) {
                    try {
                        $stmt = db()->prepare("
                            INSERT INTO chat_groups (group_jid, group_name, specialty, region, created_at)
                            VALUES (?, ?, ?, ?, NOW())
                        ");
                        $stmt->execute([$groupJid, $groupName, $specialty, $location]);
                        
                        // Também salvar na tabela whatsapp_groups para captação
                        try {
                            $stmtWg = db()->prepare(
                                'INSERT INTO whatsapp_groups (name, evolution_group_jid, instance_name, contacts_count, specialty, state, status) VALUES (:n, :jid, :inst, 1, :sp, :st, \'active\') ON DUPLICATE KEY UPDATE name = VALUES(name), specialty = VALUES(specialty), state = VALUES(state)'
                            );
                            $stmtWg->execute([
                                'n' => $groupName,
                                'jid' => $groupJid,
                                // número da integração dos grupos (o roteador cria o grupo nele)
                                'inst' => function_exists('wa_groups_instance_for') ? wa_groups_instance_for((string)$instanceName) : $instanceName,
                                'sp' => $specialty,
                                'st' => $location,
                            ]);
                        } catch (Exception $eWg) {
                            error_log("Erro ao salvar grupo em whatsapp_groups: " . $eWg->getMessage());
                        }
                        
                        audit_log('create', 'chat_groups', $groupJid, null, ['group_name' => $groupName, 'specialty' => $specialty, 'region' => $location]);
                        
                        // Configurar grupo para apenas admins enviarem mensagens
                        if (wa_provider_can('group_announcement')) {
                            $settingsUrl = $baseUrl . '/group/updateSetting/' . urlencode($instanceName);
                            wa_raw_request('POST', $settingsUrl, ['groupJid' => $groupJid, 'action' => 'announcement'], 15);
                        }
                        
                        $success = wa_provider_can('group_announcement')
                            ? '✅ Grupo criado com sucesso: ' . $groupName . '. Apenas admins podem enviar mensagens.'
                            : '✅ Grupo criado na API oficial: ' . $groupName . '. Para colocar pessoas, use "Gerenciar grupo" → Convidar (a pessoa entra pelo link; máximo ' . WA_CLOUD_GROUP_MAX_PARTICIPANTS . ' participantes).';
                        $debugConsole[] = 'console.log("✅ GRUPO CRIADO - Nome: ' . addslashes($groupName) . ' | JID: ' . addslashes($groupJid) . '")';
                    } catch (Exception $e) {
                        error_log("Erro ao salvar grupo no banco: " . $e->getMessage());
                        $error = 'Grupo criado na API do WhatsApp, mas erro ao salvar no banco: ' . $e->getMessage();
                        $debugConsole[] = 'console.error("❌ ERRO AO SALVAR NO BANCO: ' . addslashes($e->getMessage()) . '")';
                    }
                } else {
                    error_log("ERRO: Group JID vazio na resposta da API");
                    $error = 'Erro: API não retornou o ID do grupo. Response: ' . $response;
                    $debugConsole[] = 'console.error("❌ ERRO: API NÃO RETORNOU JID | Response: ' . addslashes(substr($response, 0, 200)) . '")';
                }
            } else {
                $rawErrData = json_decode($response, true);
                $rawMsgs = $rawErrData['response']['message'] ?? [];
                if (is_array($rawMsgs)) $rawMsgs = implode('; ', $rawMsgs);
                $isConnClosed = strpos($response . $curlError, 'Connection Closed') !== false
                              || strpos($response . $curlError, 'connection') !== false;
                if ($httpCode === 0 || $curlError) {
                    $error = '❌ Sem resposta da API do WhatsApp. Verifique se o servidor ' . $baseUrl . ' está acessível.';
                } elseif ($isConnClosed) {
                    $error = '❌ A conexão WhatsApp caiu (Connection Closed). Acesse o painel da API do WhatsApp → instância multilife → Reconnect / QR Code para reconectar, depois tente novamente.';
                } else {
                    $error = '❌ Erro ao criar grupo. HTTP ' . $httpCode . ': ' . substr((string)$rawMsgs ?: $response, 0, 300);
                }
                $debugConsole[] = 'console.error("❌ ERRO HTTP ' . $httpCode . ' | ' . addslashes(substr($response, 0, 300)) . '")';
            }
        }
    }
}

// Carregar chats salvos do banco de dados
$chats = [];
$messages = [];
$selectedChatData = [];
$debugLogs = [];

// Criar tabela de grupos se não existir
$groups = [];
try {
    db()->exec("
        CREATE TABLE IF NOT EXISTS chat_groups (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_jid VARCHAR(100) NOT NULL UNIQUE,
            group_name VARCHAR(255) NOT NULL,
            group_description TEXT DEFAULT NULL,
            group_picture_url TEXT DEFAULT NULL,
            specialty VARCHAR(100) DEFAULT NULL,
            region VARCHAR(100) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE INDEX idx_group_jid (group_jid),
            INDEX idx_specialty (specialty),
            INDEX idx_region (region)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
} catch (Exception $e) {
    error_log("Erro ao criar tabela chat_groups: " . $e->getMessage());
}

// Buscar grupos do banco com filtros
$specialtyFilter = isset($_GET['specialty']) ? trim($_GET['specialty']) : '';
$regionFilter = isset($_GET['region']) ? trim($_GET['region']) : '';

try {
    $tableCheck = db()->query("SHOW TABLES LIKE 'chat_groups'")->fetch();
    if ($tableCheck) {
        $whereClauses = [];
        $params = [];
        
        // FILTRO OBRIGATÓRIO: Apenas grupos criados pelo sistema (com specialty preenchida)
        $whereClauses[] = "specialty IS NOT NULL AND specialty != ''";
        
        if (!empty($specialtyFilter)) {
            $whereClauses[] = "specialty = ?";
            $params[] = $specialtyFilter;
        }
        
        if (!empty($regionFilter)) {
            $whereClauses[] = "region = ?";
            $params[] = $regionFilter;
        }
        
        $whereSQL = 'WHERE ' . implode(' AND ', $whereClauses);
        
        $stmt = db()->prepare("
            SELECT 
                group_jid as id,
                group_name as name,
                group_picture_url as profilePictureUrl,
                specialty,
                region
            FROM chat_groups
            $whereSQL
            ORDER BY group_name ASC
        ");
        $stmt->execute($params);
        $groups = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Exception $e) {
    error_log("Erro ao carregar grupos do banco: " . $e->getMessage());
}

// Buscar chats ativos da tabela chat_contacts com filtros de status
try {
    $tableCheck = db()->query("SHOW TABLES LIKE 'chat_contacts'")->fetch();
    if ($tableCheck) {
        // Verificar e adicionar colunas necessárias
        try {
            $columns = db()->query("SHOW COLUMNS FROM chat_contacts LIKE 'profile_picture_url'")->fetch();
            if (!$columns) {
                db()->exec("ALTER TABLE chat_contacts ADD COLUMN profile_picture_url TEXT DEFAULT NULL AFTER contact_name");
            }
            $statusCol = db()->query("SHOW COLUMNS FROM chat_contacts LIKE 'status'")->fetch();
            if (!$statusCol) {
                db()->exec("ALTER TABLE chat_contacts ADD COLUMN status VARCHAR(20) DEFAULT 'aguardando' AFTER profile_picture_url");
            }
            // Nome personalizado (agenda de contatos): tem prioridade na exibição/busca
            $customNameCol = db()->query("SHOW COLUMNS FROM chat_contacts LIKE 'custom_name'")->fetch();
            if (!$customNameCol) {
                db()->exec("ALTER TABLE chat_contacts ADD COLUMN custom_name VARCHAR(120) DEFAULT NULL AFTER contact_name");
            }
        } catch (Exception $e) {
            error_log("Erro ao verificar/adicionar colunas: " . $e->getMessage());
        }
        
        // Construir query com filtros
        $whereClauses = [];
        $params = [];
        
        // SEMPRE excluir grupos das abas de chat (grupos têm aba própria)
        $whereClauses[] = "cc.is_group = 0";
        
        // MULTI-INSTÂNCIA: Filtrar conversas por instância
        // - Se o usuário escolheu um WhatsApp específico no filtro, usa essa instância.
        // - Caso contrário ("Todos WhatsApp"), mostra as conversas de TODAS as
        //   instâncias vinculadas ao usuário logado (nunca do sistema inteiro).
        //
        // O contato aparece na lista de CADA WhatsApp com que ele conversou (há
        // mensagem dele gravada com aquela instância), e não só no último que falou
        // com ele. Assim o mesmo profissional aparece para a Captação e para o
        // Financeiro, cada um com o seu histórico. Admin vê todos os WhatsApps.
        if ($instanceFilter !== '') {
            $listInstanceNames = [$instanceFilter];
        } else {
            $listInstanceNames = array_values(array_filter(array_map(
                static fn($i) => (string)($i['instance_name'] ?? ''),
                $availableInstances
            ), static fn($n) => $n !== ''));
            if (empty($listInstanceNames)) {
                // Usuário sem instância vinculada: fallback para a instância padrão dele
                $listInstanceNames = [$instanceName];
            }
        }
        $listInstPh = implode(',', array_fill(0, count($listInstanceNames), '?'));
        $whereClauses[] = "(cc.instance_name IN ($listInstPh)
            OR EXISTS (SELECT 1 FROM chat_messages cmx WHERE cmx.remote_jid = cc.remote_jid AND cmx.instance_name IN ($listInstPh)))";
        foreach ([1, 2] as $_rep) {
            foreach ($listInstanceNames as $uin) {
                $params[] = $uin;
            }
        }
        
        // SEMPRE excluir conversas arquivadas
        $whereClauses[] = "(cc.status != 'arquivado' OR cc.status IS NULL)";
        
        if ($chatType === 'atendendo') {
            // Em Captação: profissionais com conversa ativa (atendendo ou aguardando)
            $whereClauses[] = "(cc.status = 'atendendo' OR cc.status = 'aguardando')";
        } elseif ($chatType === 'concluidos') {
            // Concluídos: conversas resolvidas
            $whereClauses[] = "cc.status = 'resolvido'";
        } elseif ($chatType === 'lista_espera') {
            // Lista de Espera: profissionais que reagiram mas ainda não foram selecionados
            // Buscar da tabela demand_interested_professionals
        } elseif ($chatType === 'todos') {
            // Todos: mostra tudo (privados, não arquivados)
        } else {
            // Padrão (all / atendimentos ativos): esconder conversas concluídas (resolvido)
            $whereClauses[] = "(cc.status != 'resolvido' OR cc.status IS NULL)";
        }
        
        if (!empty($searchQuery)) {
            $whereClauses[] = "(cc.custom_name LIKE ? OR cc.contact_name LIKE ? OR cc.remote_jid LIKE ?)";
            $params[] = '%' . $searchQuery . '%';
            $params[] = '%' . $searchQuery . '%';
            $params[] = '%' . $searchQuery . '%';
        }

        // FILTRO POR ATENDENTE (somente admin): conversas atribuídas ao atendente.
        if ($attendantFilter > 0) {
            $whereClauses[] = "cc.assigned_to_user_id = ?";
            $params[] = $attendantFilter;
        }
        
        // Não buscar chats se estiver na aba de grupos, lista de espera ou contatos importados
        if ($chatType !== 'grupos' && $chatType !== 'lista_espera' && $chatType !== 'contatos') {
            $whereSQL = !empty($whereClauses) ? 'WHERE ' . implode(' AND ', $whereClauses) : '';
            
            $stmt = db()->prepare("
                SELECT 
                    cc.remote_jid as id,
                    COALESCE(NULLIF(cc.custom_name, ''), u.name, cc.contact_name) as name,
                    cc.custom_name as customName,
                    cc.assigned_to_user_id as assignedToUserId,
                    cc.profile_picture_url as profilePictureUrl,
                    cc.is_group,
                    cc.status,
                    COALESCE(
                        (SELECT MAX(cm2.message_timestamp) FROM chat_messages cm2 WHERE cm2.remote_jid = cc.remote_jid
                            AND (cm2.instance_name IN ($listInstPh) OR cm2.instance_name IS NULL)" . chat_not_hidden_sql('cm2.message_type') . "),
                        cc.last_message_timestamp
                    ) as lastMsgTimestamp,
                    COALESCE(
                        (SELECT cm3.message_text FROM chat_messages cm3 WHERE cm3.remote_jid = cc.remote_jid
                            AND (cm3.instance_name IN ($listInstPh) OR cm3.instance_name IS NULL)" . chat_not_hidden_sql('cm3.message_type') . "
                            ORDER BY cm3.message_timestamp DESC, cm3.id DESC LIMIT 1),
                        cc.last_message_text
                    ) as lastMsgText,
                    cc.last_message_type as lastMsgType,
                    COUNT(CASE WHEN cm.from_me = 0 AND cm.is_read = 0 THEN 1 END) as unreadCount
                FROM chat_contacts cc
                LEFT JOIN users u ON (
                    REPLACE(REPLACE(REPLACE(cc.remote_jid, '@s.whatsapp.net', ''), '@g.us', ''), '@lid', '') = u.phone
                    OR CONCAT('55', u.phone) = REPLACE(REPLACE(REPLACE(cc.remote_jid, '@s.whatsapp.net', ''), '@g.us', ''), '@lid', '')
                    OR u.phone = CONCAT('55', REPLACE(REPLACE(REPLACE(cc.remote_jid, '@s.whatsapp.net', ''), '@g.us', ''), '@lid', ''))
                )
                LEFT JOIN chat_messages cm ON cm.remote_jid = cc.remote_jid
                    AND (cm.instance_name IN ($listInstPh) OR cm.instance_name IS NULL)
                $whereSQL
                GROUP BY cc.remote_jid
                ORDER BY lastMsgTimestamp DESC
                LIMIT " . (int)$chatListLimit . "
            ");
            // Ordem dos "?": 2 subconsultas do SELECT, o JOIN e depois o WHERE.
            $stmt->execute(array_merge($listInstanceNames, $listInstanceNames, $listInstanceNames, $params));
            $chats = $stmt->fetchAll(PDO::FETCH_ASSOC);
            // Veio a página cheia: pode haver conversas mais antigas para carregar
            $chatsHasMore = count($chats) >= $chatListLimit;

            // UM ITEM POR WHATSAPP: o mesmo contato conversando com 2 WhatsApps do
            // usuário vira 2 conversas separadas (cada uma com o seu histórico,
            // última mensagem e não lidas). Também marca o WhatsApp de cada item.
            if (!empty($chats) && count($listInstanceNames) > 0) {
                try {
                    $splitJids = array_values(array_unique(array_column($chats, 'id')));
                    $phJ = implode(',', array_fill(0, count($splitJids), '?'));
                    $phI = implode(',', array_fill(0, count($listInstanceNames), '?'));
                    $stSplit = db()->prepare("
                        SELECT cm.remote_jid, cm.instance_name, cm.message_text, cm.message_type, cm.message_timestamp,
                               x.unread
                        FROM chat_messages cm
                        INNER JOIN (
                            SELECT remote_jid, instance_name, MAX(id) AS last_id,
                                   SUM(CASE WHEN from_me = 0 AND is_read = 0 THEN 1 ELSE 0 END) AS unread
                            FROM chat_messages
                            WHERE remote_jid IN ($phJ) AND instance_name IN ($phI)" . chat_not_hidden_sql() . "
                            GROUP BY remote_jid, instance_name
                        ) x ON x.last_id = cm.id
                    ");
                    $stSplit->execute(array_merge($splitJids, $listInstanceNames));
                    $perInstance = [];
                    foreach ($stSplit->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $perInstance[(string)$row['remote_jid']][(string)$row['instance_name']] = $row;
                    }
                    $expanded = [];
                    foreach ($chats as $c) {
                        $rows = $perInstance[(string)$c['id']] ?? [];
                        if (count($rows) <= 1) {
                            $c['chatInstance'] = $rows ? (string)array_key_first($rows) : '';
                            $expanded[] = $c;
                            continue;
                        }
                        foreach ($rows as $instKey => $row) {
                            $copy = $c;
                            $copy['chatInstance'] = (string)$instKey;
                            $copy['lastMsgTimestamp'] = (int)$row['message_timestamp'];
                            $copy['lastMsgText'] = (string)$row['message_text'];
                            $copy['lastMsgType'] = (string)($row['message_type'] ?? 'text');
                            $copy['unreadCount'] = (int)$row['unread'];
                            $expanded[] = $copy;
                        }
                    }
                    usort($expanded, static fn($a, $b) => (int)($b['lastMsgTimestamp'] ?? 0) <=> (int)($a['lastMsgTimestamp'] ?? 0));
                    $chats = $expanded;
                } catch (Throwable $e) {
                    error_log('[CHAT_LIST] Erro ao separar conversas por WhatsApp: ' . $e->getMessage());
                }
            }
            
            // Log para diagnóstico de duplicação e unreadCount
            error_log("[CHAT_LIST] Total de chats carregados: " . count($chats));
            if (count($chats) > 0) {
                $jids = array_column($chats, 'id');
                $duplicates = array_diff_assoc($jids, array_unique($jids));
                if (!empty($duplicates)) {
                    error_log("[CHAT_LIST] DUPLICATAS ENCONTRADAS: " . json_encode($duplicates));
                }
                // Log do primeiro chat para debug
                error_log("[CHAT_LIST] Primeiro chat - ID: " . ($chats[0]['id'] ?? 'N/A') . " | unreadCount: " . ($chats[0]['unreadCount'] ?? 'N/A'));
            }
        }
    }
} catch (Exception $e) {
    error_log("Erro ao carregar chats: " . $e->getMessage());
}

// Carregar mensagens do banco de dados para o chat selecionado
if (!empty($selectedChat) && !$chatListOnly) {
    // Só as mensagens dos WhatsApps do usuário logado: o mesmo contato pode ter
    // conversado com outro número da empresa (ex.: Financeiro) e essas mensagens
    // não podem aparecer para a captação.
    [$msgInstSql, $msgInstParams] = whatsapp_messages_instance_filter($currentUserId, $selectedChat, $chatInstance);
    try {
        // Garantir que tabela existe com estrutura correta
        $tableCheck = db()->query("SHOW TABLES LIKE 'chat_messages'")->fetch();
        if (!$tableCheck) {
            // Criar tabela com estrutura correta
            db()->exec("
                CREATE TABLE chat_messages (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    remote_jid VARCHAR(100) NOT NULL,
                    message_text TEXT NOT NULL,
                    from_me TINYINT(1) NOT NULL DEFAULT 0,
                    message_timestamp INT UNSIGNED NOT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    INDEX idx_remote_jid (remote_jid),
                    INDEX idx_timestamp (message_timestamp)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        }
        
        $stmt = db()->prepare("
            SELECT 
                id,
                message_text as text, 
                from_me as fromMe, 
                message_timestamp as timestamp,
                message_type as type,
                media_url as mediaUrl,
                media_mime_type as mediaMimeType,
                media_filename as mediaFilename,
                audio_transcription as audioTranscription,
                thumbnail_url as thumbnailUrl,
                quoted_message_id as quotedMessageId,
                quoted_message_text as quotedMessageText,
                quoted_message_sender as quotedMessageSender,
                mentioned_jids as mentionedJids,
                sender_name as senderName,
                participant_jid as participantJid,
                external_message_id as externalMessageId" . (chat_send_error_column() ? ",
                send_error as sendError" : '') . (chat_forward_column() ? ",
                is_forwarded as isForwarded" : '') . "
            FROM chat_messages
            WHERE remote_jid = ?" . $msgInstSql . chat_not_hidden_sql() . "
            ORDER BY message_timestamp ASC, id ASC
        ");
        $stmt->execute(array_merge([$selectedChat], $msgInstParams));
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Duplicatas no banco (mesmo id de mensagem do WhatsApp): mostra uma só,
        // preferindo a que tem o arquivo (a outra aparece só como "[Imagem]").
        $bestByExt = [];
        foreach ($messages as $idx => $m) {
            $ext = (string)($m['externalMessageId'] ?? '');
            if ($ext === '') {
                continue;
            }
            if (!isset($bestByExt[$ext]) || ((string)($messages[$bestByExt[$ext]]['mediaUrl'] ?? '') === '' && (string)($m['mediaUrl'] ?? '') !== '')) {
                $bestByExt[$ext] = $idx;
            }
        }
        $messages = array_values(array_filter($messages, static function ($m, $idx) use ($bestByExt) {
            $ext = (string)($m['externalMessageId'] ?? '');
            return $ext === '' || $bestByExt[$ext] === $idx;
        }, ARRAY_FILTER_USE_BOTH));
        
        // Buscar reações para todas as mensagens deste chat
        $reactions = [];
        try {
            $stmtReactions = db()->prepare("SELECT message_id, reactor_jid, emoji FROM chat_reactions WHERE remote_jid = ?");
            $stmtReactions->execute([$selectedChat]);
            $rawReactions = $stmtReactions->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rawReactions as $r) {
                $reactions[$r['message_id']][] = ['reactor' => $r['reactor_jid'], 'emoji' => $r['emoji']];
            }
        } catch (Exception $e) {
            // Tabela pode não existir ainda
        }
        
        // Converter fromMe para boolean e anexar reações
        foreach ($messages as &$msg) {
            $msg['fromMe'] = (bool)$msg['fromMe'];
            // Anexar reações via external_message_id
            if (!empty($msg['externalMessageId']) && isset($reactions[$msg['externalMessageId']])) {
                $msg['reactions'] = $reactions[$msg['externalMessageId']];
            } else {
                $msg['reactions'] = [];
            }
        }
        unset($msg);
    } catch (Exception $e) {
        error_log("Erro ao carregar mensagens do banco: " . $e->getMessage());
        $messages = [];
    }
    
    // Mensagens vêm APENAS do banco de dados
    // Não usar sessão - tudo deve estar no banco
}

// Se um chat foi selecionado, verificar se existe na lista de chats
if (!empty($selectedChat)) {
    $chatExists = false;
    foreach ($chats as $chat) {
        if ($chat['id'] === $selectedChat) {
            $chatExists = true;
            $selectedChatData = $chat;
            break;
        }
    }

    // Se o chat não existe na lista mas é um JID válido, criar dados mínimos
    // Permite abrir conversa com contatos novos (nunca conversou antes)
    if (!$chatExists && strpos($selectedChat, '@') !== false) {
        $chatName = str_replace(['@s.whatsapp.net', '@g.us', '@lid'], '', $selectedChat);
        // Tentar buscar nome do contato no banco de users pelo telefone
        $phonePart = preg_replace('/\D+/', '', $chatName);
        if (strlen($phonePart) >= 10) {
            $phoneSuffix = substr($phonePart, -8);
            $userStmt = db()->prepare("SELECT name FROM users WHERE phone LIKE ? LIMIT 1");
            $userStmt->execute(['%' . $phoneSuffix]);
            $userRow = $userStmt->fetch();
            if ($userRow) {
                $chatName = (string)$userRow['name'];
            } else {
                try {
                    $icStmt = db()->prepare("SELECT name FROM imported_contacts WHERE phone = ? OR phone = ? LIMIT 1");
                    $with55 = strlen($phonePart) >= 12 ? $phonePart : ('55' . $phonePart);
                    $icStmt->execute([$phonePart, $with55]);
                    $icRow = $icStmt->fetch();
                    if ($icRow && trim((string)$icRow['name']) !== '') {
                        $chatName = (string)$icRow['name'];
                    }
                } catch (Throwable $e) {
                    // tabela ainda não criada
                }
            }
        }
        $selectedChatData = [
            'id' => $selectedChat,
            'name' => $chatName,
            'profilePictureUrl' => null,
            'is_group' => strpos($selectedChat, '@g.us') !== false ? 1 : 0,
            'unreadCount' => 0,
        ];
        $chatExists = true;
    }

    // Para grupos: buscar nome e foto na tabela chat_groups
    if (strpos($selectedChat, '@g.us') !== false && empty($selectedChatData['name'])) {
        try {
            $tableCheck = db()->query("SHOW TABLES LIKE 'chat_groups'")->fetch();
            if ($tableCheck) {
                $gStmt = db()->prepare("
                    SELECT group_name as name, group_picture_url as profilePictureUrl,
                           specialty, region
                    FROM chat_groups WHERE group_jid = ?
                ");
                $gStmt->execute([$selectedChat]);
                $gData = $gStmt->fetch(PDO::FETCH_ASSOC);
                if ($gData) {
                    $selectedChatData = array_merge($selectedChatData, $gData);
                }
            }
        } catch (Exception $e) {
            // silencioso
        }
    }
}

// Verificar se há mensagem de sucesso
if (isset($_GET['success']) && $_GET['success'] === '1') {
    $success = 'Mensagem enviada com sucesso!';
}

// Buscar profissionais e pacientes para seletor de contatos
$professionals = [];
$patients = [];

try {
    // Buscar profissionais da tabela users usando JOIN com user_roles e roles
    $stmt = db()->prepare("
        SELECT DISTINCT u.id, u.name, u.phone
        FROM users u
        LEFT JOIN user_roles ur ON ur.user_id = u.id
        LEFT JOIN roles r ON r.id = ur.role_id
        WHERE r.slug = 'profissional'
        AND u.phone IS NOT NULL
        AND u.phone != ''
        AND u.status = 'active'
        ORDER BY u.name ASC
    ");
    $stmt->execute();
    $professionals = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Verificar se tabela patients existe antes de buscar
    $patTableExists = db()->query("SHOW TABLES LIKE 'patients'")->fetch();
    if ($patTableExists) {
        $stmt = db()->prepare("
            SELECT id, full_name as name, phone_primary as phone
            FROM patients
            WHERE phone_primary IS NOT NULL
            AND phone_primary != ''
            ORDER BY full_name ASC
        ");
        $stmt->execute();
        $patients = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Exception $e) {
    error_log("Erro ao buscar contatos: " . $e->getMessage());
}

// DESABILITADO: API API do WhatsApp não retorna mensagens corretas
// A API retorna sempre as mesmas mensagens antigas de canais, independente do filtro
// Até que a API seja corrigida ou sincronizada, mensagens não serão carregadas
$isPrivateChat = !empty($selectedChat) && strpos($selectedChat, '@g.us') === false;
if (false && $isPrivateChat && !empty($baseUrl) && !empty($apiKey) && !empty($instanceName)) {
    try {
        // Preparar payload da requisição
        // NOTA: A API API do WhatsApp IGNORA o filtro remoteJid, então buscamos mais mensagens
        // e filtramos no PHP depois para garantir que pegamos as corretas
        $requestPayload = [
            'limit' => 100  // Buscar 100 mensagens para ter certeza de pegar as do chat correto
        ];
        
        $requestJson = json_encode($requestPayload);
        
        // Preparar payload com ordenação por data DESC (mais recentes primeiro)
        $requestPayload = [
            'limit' => 100,
            'sort' => [
                'messageTimestamp' => -1  // -1 = DESC (mais recentes primeiro)
            ]
        ];
        $requestJson = json_encode($requestPayload);
        
        // Log detalhado da requisição
        $debugLogs[] = "=== CHAT_WEB DEBUG ===";
        $debugLogs[] = "Chat selecionado: " . $selectedChat;
        $debugLogs[] = "URL: " . $baseUrl . '/chat/findMessages/' . urlencode($instanceName);
        $debugLogs[] = "Payload: " . $requestJson;
        error_log("=== CHAT_WEB DEBUG ===");
        error_log("Chat selecionado: " . $selectedChat);
        error_log("URL: " . $baseUrl . '/chat/findMessages/' . urlencode($instanceName));
        error_log("Payload: " . $requestJson);
        
        // Usar endpoint /chat/findMessages com POST e ordenação
        $rawFind = wa_raw_request('POST', $baseUrl . '/chat/findMessages/' . urlencode($instanceName), $requestJson, 15);
        $response = $rawFind['body'];
        $httpCode = $rawFind['status'];
        $curlError = $rawFind['error'];
        
        // Log da resposta
        $debugLogs[] = "HTTP Code: " . $httpCode;
        if ($curlError) {
            $debugLogs[] = "cURL Error: " . $curlError;
        }
        $debugLogs[] = "Resposta completa da API: " . substr($response, 0, 1000);
        error_log("HTTP Code: " . $httpCode);
        if ($curlError) {
            error_log("cURL Error: " . $curlError);
        }
        error_log("Resposta completa da API: " . substr($response, 0, 500));
        
        if ($httpCode === 200) {
            $data = json_decode($response, true);
            if (isset($data) && is_array($data)) {
                $messages = $data;
                error_log("Total mensagens recebidas (ordenadas por data DESC): " . count($messages));
                
                // Log das primeiras mensagens para verificar
                foreach (array_slice($messages, 0, 5) as $idx => $msg) {
                    $msgRemoteJid = $msg['key']['remoteJid'] ?? 'N/A';
                    $msgText = substr($msg['message']['conversation'] ?? $msg['message']['extendedTextMessage']['text'] ?? '', 0, 50);
                    error_log("Mensagem #" . $idx . " - remoteJid: " . $msgRemoteJid . " - Texto: " . $msgText);
                }
                
                // Aplicar filtro PHP (API ignora remoteJid no payload)
                error_log("Aplicando filtro PHP para chat: {$selectedChat}");
                $messages = array_filter($messages, function($msg) use ($selectedChat) {
                    return ($msg['key']['remoteJid'] ?? '') === $selectedChat;
                });
                $messages = array_values($messages);
                error_log("Após filtro PHP: " . count($messages) . " mensagens do chat correto");
                
                // Limitar a 10 mensagens
                if (count($messages) > 10) {
                    $messages = array_slice($messages, 0, 10);
                    error_log("Limitado a 10 mensagens mais recentes");
                }
                
                // Ordenar mensagens por timestamp (mais recentes no topo)
                usort($messages, function($a, $b) {
                    $timeA = $a['messageTimestamp'] ?? 0;
                    $timeB = $b['messageTimestamp'] ?? 0;
                    return $timeB - $timeA; // Invertido para mais recentes primeiro
                });
            }
        }
        
        // Buscar dados do chat selecionado
        foreach ($chats as $chat) {
            if (($chat['id'] ?? '') === $selectedChat) {
                $selectedChatData = $chat;
                
                // Buscar perfil completo para garantir nome e foto corretos
                if (!strpos($selectedChat, '@g.us')) {
                    try {
                        $number = str_replace('@s.whatsapp.net', '', $selectedChat);
                        $rawProf = wa_raw_request('GET', $baseUrl . '/chat/fetchProfile/' . urlencode($instanceName) . '?number=' . urlencode($number), null, 5);
                        $profileResponse = $rawProf['body'];
                        $profileHttpCode = $rawProf['status'];
                        
                        if ($profileHttpCode === 200) {
                            $profileData = json_decode($profileResponse, true);
                            if (isset($profileData['profilePictureUrl'])) {
                                $selectedChatData['profilePictureUrl'] = $profileData['profilePictureUrl'];
                            }
                            if (isset($profileData['name']) && !empty($profileData['name'])) {
                                $selectedChatData['name'] = $profileData['name'];
                            }
                        }
                    } catch (Exception $e) {
                        // Ignorar erro de perfil
                    }
                }
                break;
            }
        }
    } catch (Exception $e) {
        // Erro ao buscar mensagens
    }
}

view_header('Chat ao Vivo');
session_release(); // tela pesada: não travar as outras abas do usuário

// Emitir logs de debug no console do navegador (gerados antes do HTML)
if (!empty($debugConsole)) {
    echo '<script>';
    foreach ($debugConsole as $log) {
        echo $log . ';';
    }
    echo '</script>';
}

// Renderizar modais PRIMEIRO (antes de qualquer JavaScript que os acesse)
// Modal: Nova Conversa
echo '<div id="newChatModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.5);z-index:10000;align-items:center;justify-content:center">';
echo '<div style="background:#fff;border-radius:12px;width:90%;max-width:500px;max-height:80vh;overflow:hidden;display:flex;flex-direction:column">';
echo '<div style="padding:20px;border-bottom:1px solid #e0e0e0;display:flex;justify-content:space-between;align-items:center">';
echo '<h2 style="margin:0;font-size:20px;color:#111b21">Nova Conversa</h2>';
echo '<button onclick="closeNewChatModal()" style="background:none;border:none;font-size:24px;cursor:pointer;color:#54656f">&times;</button>';
echo '</div>';
echo '<div style="flex:1;overflow-y:auto;padding:20px">';
echo '<form method="post" action="/chat_web.php" id="newChatForm">';
echo '<input type="hidden" name="action" value="send_message">';
// De qual WhatsApp enviar: o usuário escolhe (nunca o sistema por conta própria)
$newChatDefault = $chatInstance !== '' ? $chatInstance : ($instanceFilter !== '' ? $instanceFilter : (string)($userInstance['instance_name'] ?? ''));
$newChatOptions = [];
foreach ($availableInstances as $inst) {
    $n = (string)($inst['instance_name'] ?? '');
    if ($n === '') {
        continue;
    }
    $connected = in_array(strtolower((string)($inst['connection_status'] ?? '')), ['connected', 'open'], true);
    $newChatOptions[$n] = ($instanceLabels[$n] ?? $n) . ($connected ? '' : ' (desconectado)');
}
if (count($newChatOptions) > 1) {
    echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Enviar pelo WhatsApp:</label>';
    echo '<select name="send_instance" required style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;margin-bottom:16px">';
    echo '<option value="">-- Escolha o WhatsApp --</option>';
    foreach ($newChatOptions as $n => $label) {
        echo '<option value="' . h($n) . '"' . ($n === $newChatDefault ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select>';
} elseif (count($newChatOptions) === 1) {
    $only = (string)array_key_first($newChatOptions);
    echo '<input type="hidden" name="send_instance" value="' . h($only) . '">';
    echo '<div style="margin-bottom:16px;font-size:13px;color:#667781">Enviar pelo WhatsApp: <strong>' . h($newChatOptions[$only]) . '</strong></div>';
}
echo '<div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:20px;border-bottom:1px solid #e0e0e0">';
echo '<button type="button" onclick="switchTab(\'professionals\')" id="tabProfessionals" style="padding:12px 16px;background:none;border:none;border-bottom:2px solid #00a884;color:#00a884;font-weight:600;cursor:pointer">Profissionais</button>';
echo '<button type="button" onclick="switchTab(\'patients\')" id="tabPatients" style="padding:12px 16px;background:none;border:none;border-bottom:2px solid transparent;color:#54656f;cursor:pointer">Pacientes</button>';
echo '<button type="button" onclick="switchTab(\'manual\')" id="tabManual" style="padding:12px 16px;background:none;border:none;border-bottom:2px solid transparent;color:#54656f;cursor:pointer">Número Manual</button>';
echo '</div>';
echo '<div id="contentProfessionals" style="display:block">';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Buscar Profissional:</label>';
echo '<input type="text" id="professionalSearch" placeholder="Digite o nome ou telefone..." style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;margin-bottom:12px" oninput="filterProfessionals()">';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Selecione um Profissional:</label>';
echo '<select name="contact_phone_professional" id="professionalSelect" size="8" style="width:100%;padding:8px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;margin-bottom:16px;height:200px">';
echo '<option value="">-- Selecione --</option>';
foreach ($professionals as $prof) {
    $phone = $prof['phone'] ?? '';
    $name = $prof['name'] ?? '';
    if (!empty($phone)) {
        echo '<option value="' . h($phone) . '" data-name="' . h(strtolower($name)) . '" data-phone="' . h($phone) . '">' . h($name) . ' - ' . h($phone) . '</option>';
    }
}
echo '</select>';
echo '</div>';
echo '<div id="contentPatients" style="display:none">';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Buscar Paciente:</label>';
echo '<input type="text" id="patientSearch" placeholder="Digite o nome ou telefone..." style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;margin-bottom:12px" oninput="filterPatients()">';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Selecione um Paciente:</label>';
echo '<select name="contact_phone_patient" id="patientSelect" size="8" style="width:100%;padding:8px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;margin-bottom:16px;height:200px">';
echo '<option value="">-- Selecione --</option>';
foreach ($patients as $patient) {
    $phone = $patient['phone'] ?? '';
    $name = $patient['name'] ?? '';
    if (!empty($phone)) {
        echo '<option value="' . h($phone) . '" data-name="' . h(strtolower($name)) . '" data-phone="' . h($phone) . '">' . h($name) . ' - ' . h($phone) . '</option>';
    }
}
echo '</select>';
echo '</div>';
echo '<div id="contentManual" style="display:none">';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Digite o Número:</label>';
echo '<input type="text" name="contact_phone_manual" id="manualPhone" placeholder="Ex: 5511999999999" style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;margin-bottom:8px">';
echo '<p style="font-size:12px;color:#667781;margin:0">Formato: Código do país + DDD + número (sem espaços ou caracteres especiais)</p>';
echo '</div>';
echo '<label style="display:block;margin:16px 0 8px;font-weight:600;color:#111b21">Mensagem:</label>';
echo '<textarea name="message" rows="4" placeholder="Digite sua mensagem..." required style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;resize:vertical"></textarea>';
echo '<div style="display:flex;gap:12px;margin-top:20px">';
echo '<button type="button" onclick="closeNewChatModal()" style="flex:1;padding:12px;background:#f0f2f5;border:none;border-radius:8px;font-size:14px;font-weight:600;color:#54656f;cursor:pointer">Cancelar</button>';
echo '<button type="submit" style="flex:1;padding:12px;background:#00a884;border:none;border-radius:8px;font-size:14px;font-weight:600;color:#fff;cursor:pointer">Enviar</button>';
echo '</div>';
echo '</form>';
echo '</div>';
echo '</div>';
echo '</div>';

// Modal: Apagar mensagem (chat_web_functions.js → chatDelete*; chat_delete_post.php)
echo '<div id="deleteMsgModal" class="wa-fwd-modal" data-max-age="' . CHAT_DELETE_ALL_MAX_AGE . '" onclick="if(event.target===this)chatDeleteClose()">';
echo '<div class="wa-fwd-box" role="dialog" aria-modal="true" aria-labelledby="delTitle" style="max-width:420px">';
echo '<div class="wa-fwd-head"><h2 id="delTitle">Apagar mensagem?</h2><button type="button" onclick="chatDeleteClose()" style="background:none;border:none;font-size:24px;cursor:pointer;color:#54656f" aria-label="Fechar">&times;</button></div>';
echo '<div class="wa-fwd-body">';
echo '<div class="wa-fwd-preview" id="delPreview"></div>';
echo '<button type="button" class="wa-del-opt" id="delForAll" onclick="chatDeleteSend(\'all\')"><b>Apagar para todos</b><span id="delForAllHint"></span></button>';
echo '<button type="button" class="wa-del-opt" id="delForMe" onclick="chatDeleteSend(\'me\')"><b>Apagar para mim</b><span>Some do sistema (para toda a equipe) e do celular deste WhatsApp. A outra pessoa continua vendo.</span></button>';
echo '</div>';
echo '<div class="wa-fwd-foot"><div class="wa-fwd-msg" id="delMsg" role="status"></div>'
    . '<button type="button" class="wa-fwd-cancel" id="delCancel" onclick="chatDeleteClose()">Cancelar</button></div>';
echo '</div></div>';

// Modal: Encaminhar mensagem (chat_web_functions.js → chatForward*; envio em chat_forward_post.php)
echo '<div id="forwardModal" class="wa-fwd-modal" onclick="if(event.target===this)chatForwardClose()">';
echo '<div class="wa-fwd-box" role="dialog" aria-modal="true" aria-labelledby="fwdTitle">';
echo '<div class="wa-fwd-head"><h2 id="fwdTitle">Encaminhar mensagem</h2><button type="button" onclick="chatForwardClose()" style="background:none;border:none;font-size:24px;cursor:pointer;color:#54656f" aria-label="Fechar">&times;</button></div>';
echo '<div class="wa-fwd-body">';
echo '<div class="wa-fwd-preview" id="fwdPreview"></div>';
if (count($newChatOptions) > 1) {
    echo '<label style="font-size:13px;font-weight:600;color:#111b21;margin-bottom:10px">Enviar pelo WhatsApp'
        . '<select id="fwdInstance" class="wa-fwd-input" style="font-size:14px">';
    foreach ($newChatOptions as $n => $label) {
        echo '<option value="' . h($n) . '"' . ($n === $newChatDefault ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select><span style="font-size:12px;font-weight:400;color:#667781">Em grupo, sai por um número seu que está no grupo.</span></label>';
}
echo '<input type="search" id="fwdSearch" class="wa-fwd-input" placeholder="Buscar conversa ou grupo por nome ou número..." autocomplete="off" oninput="chatForwardSearch()">';
echo '<div class="wa-fwd-list" id="fwdList"></div>';
echo '<div class="wa-fwd-manual"><input type="tel" id="fwdManual" class="wa-fwd-input" placeholder="Outro número: DDD + número" onkeydown="if(event.key===\'Enter\'){event.preventDefault();chatForwardAddManual();}">'
    . '<button type="button" onclick="chatForwardAddManual()" style="padding:0 14px;border:1px solid #d1d7db;background:#fff;border-radius:8px;font-weight:600;color:#00a884;cursor:pointer">Adicionar</button></div>';
echo '<div class="wa-fwd-chips" id="fwdChips"></div>';
echo '</div>';
echo '<div class="wa-fwd-foot"><div class="wa-fwd-msg" id="fwdMsg"></div>'
    . '<button type="button" class="wa-fwd-cancel" onclick="chatForwardClose()">Cancelar</button>'
    . '<button type="button" class="wa-fwd-send" id="fwdSend" onclick="chatForwardSend()" disabled>Encaminhar</button></div>';
echo '</div></div>';

// Modal: Criar Grupo
echo '<div id="createGroupModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.5);z-index:10000;align-items:center;justify-content:center">';
echo '<div style="background:#fff;border-radius:12px;width:90%;max-width:500px;max-height:80vh;overflow:hidden;display:flex;flex-direction:column">';
echo '<div style="padding:20px;border-bottom:1px solid #e0e0e0;display:flex;justify-content:space-between;align-items:center">';
echo '<h2 style="margin:0;font-size:20px;color:#111b21">Novo grupo WhatsApp</h2>';
echo '<button onclick="closeCreateGroupModal()" style="background:none;border:none;font-size:24px;cursor:pointer;color:#54656f">&times;</button>';
echo '</div>';
echo '<div style="flex:1;overflow-y:auto;padding:20px">';
echo '<form method="post" action="/chat_web.php" id="createGroupForm">';
echo '<input type="hidden" name="action" value="create_group">';
echo '<p style="font-size:13px;color:#667781;margin:0 0 16px;padding:12px;background:#e7f8f4;border-radius:8px">';
echo '<strong>Padrão:</strong> Especialidade - UF/Cidade - Número<br>';
echo 'Exemplo: Fisioterapia - SP - 1';
echo '</p>';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Especialidade *</label>';
echo '<select name="specialty" required style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;margin-bottom:16px">';
echo '<option value="">Selecione...</option>';
try {
    $specialtiesStmt = db()->query("SELECT DISTINCT name FROM specialties WHERE status = 'active' ORDER BY name ASC");
    $specialtiesList = $specialtiesStmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($specialtiesList as $specName) {
        echo '<option value="' . h($specName) . '">' . h($specName) . '</option>';
    }
} catch (Exception $e) {
    error_log("Erro ao buscar especialidades: " . $e->getMessage());
}
echo '</select>';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">UF *</label>';
echo '<select name="state" id="modalGroupState" required style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;margin-bottom:16px">';
echo '<option value="">Selecione...</option>';
echo '<option value="AC">AC - Acre</option>';
echo '<option value="AL">AL - Alagoas</option>';
echo '<option value="AP">AP - Amapá</option>';
echo '<option value="AM">AM - Amazonas</option>';
echo '<option value="BA">BA - Bahia</option>';
echo '<option value="CE">CE - Ceará</option>';
echo '<option value="DF">DF - Distrito Federal</option>';
echo '<option value="ES">ES - Espírito Santo</option>';
echo '<option value="GO">GO - Goiás</option>';
echo '<option value="MA">MA - Maranhão</option>';
echo '<option value="MT">MT - Mato Grosso</option>';
echo '<option value="MS">MS - Mato Grosso do Sul</option>';
echo '<option value="MG">MG - Minas Gerais</option>';
echo '<option value="PA">PA - Pará</option>';
echo '<option value="PB">PB - Paraíba</option>';
echo '<option value="PR">PR - Paraná</option>';
echo '<option value="PE">PE - Pernambuco</option>';
echo '<option value="PI">PI - Piauí</option>';
echo '<option value="RJ">RJ - Rio de Janeiro</option>';
echo '<option value="RN">RN - Rio Grande do Norte</option>';
echo '<option value="RS">RS - Rio Grande do Sul</option>';
echo '<option value="RO">RO - Rondônia</option>';
echo '<option value="RR">RR - Roraima</option>';
echo '<option value="SC">SC - Santa Catarina</option>';
echo '<option value="SP">SP - São Paulo</option>';
echo '<option value="SE">SE - Sergipe</option>';
echo '<option value="TO">TO - Tocantins</option>';
echo '</select>';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Cidade (opcional)</label>';
echo '<select name="city" id="modalGroupCity" disabled style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;margin-bottom:16px">';
echo '<option value="">Selecione o estado primeiro...</option>';
echo '</select>';
echo '<input type="hidden" name="location" id="modalLocation">';
echo '<div style="display:flex;gap:12px;margin-top:24px">';
echo '<button type="button" onclick="closeCreateGroupModal()" style="flex:1;padding:12px;background:#f0f2f5;border:none;border-radius:8px;font-size:14px;font-weight:600;color:#54656f;cursor:pointer">Cancelar</button>';
echo '<button type="submit" id="createGroupBtn" style="flex:1;padding:12px;background:#00a884;border:none;border-radius:8px;font-size:14px;font-weight:600;color:#fff;cursor:pointer">Criar Grupo</button>';
echo '</div>';
echo '</form>';
echo '</div>';
echo '</div>';
echo '<script>';
echo 'document.getElementById("createGroupForm").addEventListener("submit", function(e) {';
echo '  console.log("=== FORM SUBMIT ===");';
echo '  const specialty = document.querySelector("[name=specialty]").value;';
echo '  const state = document.querySelector("[name=state]").value;';
echo '  const city = document.querySelector("[name=city]").value;';
echo '  console.log("Specialty:", specialty);';
echo '  console.log("State:", state);';
echo '  console.log("City:", city);';
echo '  if(!specialty || !state) {';
echo '    e.preventDefault();';
echo '    alert("❌ Erro: Preencha Especialidade e UF.");';
echo '    console.error("Campos obrigatórios vazios");';
echo '    return false;';
echo '  }';
echo '  // Preencher location automaticamente se estiver vazio';
echo '  const locationInput = document.querySelector("[name=location]");';
echo '  if(!locationInput.value) {';
echo '    locationInput.value = city ? (city + " - " + state) : state;';
echo '  }';
echo '  console.log("Location preenchido:", locationInput.value);';
echo '  console.log("Formulário válido, enviando...");';
echo '});';
echo '</script>';
echo '</div>';

// Modal: Atribuir Paciente
echo '<div id="assignmentModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.5);z-index:10000;align-items:center;justify-content:center;overflow-y:auto">';
echo '<div style="background:#fff;border-radius:12px;width:90%;max-width:600px;max-height:90vh;overflow:hidden;display:flex;flex-direction:column;margin:20px 0">';
echo '<div style="padding:20px;border-bottom:1px solid #e0e0e0;display:flex;justify-content:space-between;align-items:center">';
echo '<h2 style="margin:0;font-size:20px;color:#111b21">Atribuir Paciente ao Profissional</h2>';
echo '<button onclick="closeAssignmentModal()" style="background:none;border:none;font-size:24px;cursor:pointer;color:#54656f">&times;</button>';
echo '</div>';
echo '<div style="flex:1;overflow-y:auto;padding:20px">';
echo '<form id="assignmentForm">';

echo '<div style="background:#e7f8f4;padding:16px;border-radius:8px;margin-bottom:20px">';
echo '<p style="margin:0;font-size:14px;color:#00a884;font-weight:600">Profissional: <span id="professionalName"></span></p>';
echo '<p style="margin:8px 0 0;font-size:13px;color:#667781">Card: <span id="demandInfo"></span></p>';
echo '</div>';

echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Selecionar Paciente *</label>';
echo '<select id="patientId" onchange="handlePatientSelection()" required style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;margin-bottom:16px">';
echo '<option value="">-- Selecione um paciente --</option>';
echo '<option value="new" style="background:#e7f8f4;font-weight:600;color:#00a884">➕ Cadastrar Novo Paciente</option>';
try {
    $patientsStmt = db()->prepare("
        SELECT p.id, p.full_name, p.phone_primary, p.whatsapp
        FROM patients p
        WHERE p.deleted_at IS NULL
        AND p.admin_status = 'Ativo'
        ORDER BY p.full_name ASC
    ");
    $patientsStmt->execute();
    $allPatients = $patientsStmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($allPatients as $pat) {
        $phone = $pat['whatsapp'] ?: $pat['phone_primary'] ?: 'Sem telefone';
        echo '<option value="' . (int)$pat['id'] . '">' . h($pat['full_name']) . ' - ' . h($phone) . '</option>';
    }
} catch (Exception $e) {
    error_log("Erro ao buscar pacientes: " . $e->getMessage());
}
echo '</select>';

echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Especialidade *</label>';
echo '<select id="specialty" onchange="loadSpecialtyServices()" required style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;margin-bottom:16px">';
echo '<option value="">Selecione...</option>';
foreach ($specialties as $spec) {
    echo '<option value="' . (int)$spec['id'] . '" data-name="' . h((string)$spec['name']) . '">' . h((string)$spec['name']) . '</option>';
}
echo '</select>';

echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Tipo de Serviço *</label>';
echo '<select id="serviceType" onchange="updateMinimumValue()" required style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;margin-bottom:16px">';
echo '<option value="">Selecione primeiro a especialidade...</option>';
echo '</select>';
echo '<input type="hidden" id="serviceMinValue" value="0">';

echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Operadora / Cliente *</label>';
echo '<select id="healthInsurer" required style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;margin-bottom:16px">';
echo '<option value="">Selecione...</option>';
try {
    $insurersStmt = db()->prepare("SELECT id, name FROM health_insurers WHERE is_active = 1 ORDER BY name ASC");
    $insurersStmt->execute();
    $insurers = $insurersStmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($insurers as $ins) {
        echo '<option value="' . (int)$ins['id'] . '">' . h($ins['name']) . '</option>';
    }
} catch (Exception $e) {
    error_log("Erro ao buscar operadoras: " . $e->getMessage());
    echo '<option value="">Erro ao carregar operadoras / clientes</option>';
}
echo '</select>';

echo '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:16px">';
echo '<div>';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Quantidade de Sessões *</label>';
echo '<input type="number" id="sessionQuantity" required min="1" value="1" style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px">';
echo '</div>';
echo '<div>';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Frequência *</label>';
echo '<select id="sessionFrequency" required style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px">';
echo '<option value="">Selecione...</option>';
echo '<option value="1x/semana">1x por semana</option>';
echo '<option value="2x/semana">2x por semana</option>';
echo '<option value="3x/semana">3x por semana</option>';
echo '<option value="diária">Diária</option>';
echo '<option value="quinzenal">Quinzenal</option>';
echo '<option value="mensal">Mensal</option>';
echo '</select>';
echo '</div>';
echo '</div>';

echo '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:16px">';
echo '<div>';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Valor Acordado (R$) *</label>';
echo '<input type="number" id="agreedValue" required min="0" step="0.01" style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px" placeholder="0.00">';
echo '<p style="font-size:11px;color:#dc2626;margin:4px 0 0;font-weight:600">💸 DESPESA - Custo do atendimento</p>';
echo '</div>';
echo '<div>';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Valor Autorizado (R$) *</label>';
echo '<input type="number" id="authorizedValue" required min="0" step="0.01" style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px" placeholder="0.00">';
echo '<p style="font-size:11px;color:#10b981;margin:4px 0 0;font-weight:600">💰 RECEITA - Valor que será recebido</p>';
echo '</div>';
echo '</div>';
echo '<p style="font-size:12px;color:#667781;margin:-8px 0 16px">Valores mínimos serão validados conforme configuração do serviço. <strong>Lucro = Autorizado - Acordado</strong> (Receita - Despesa)</p>';

echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Observações</label>';
echo '<textarea id="assignmentNotes" rows="3" style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;resize:vertical;margin-bottom:16px" placeholder="Informações adicionais sobre o atendimento..."></textarea>';

echo '<div style="display:flex;gap:12px;margin-top:20px">';
echo '<button type="button" onclick="closeAssignmentModal()" style="flex:1;padding:12px;background:#f0f2f5;border:none;border-radius:8px;font-size:14px;font-weight:600;color:#54656f;cursor:pointer">Cancelar</button>';
echo '<button type="submit" style="flex:1;padding:12px;background:#00a884;border:none;border-radius:8px;font-size:14px;font-weight:600;color:#fff;cursor:pointer">Confirmar Atribuição</button>';
echo '</div>';

echo '</form>';
echo '</div>';
echo '</div>';
echo '</div>';

// Modal: Selecionar Profissional
echo '<div id="selectProfessionalModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.5);z-index:10000;align-items:center;justify-content:center;overflow-y:auto">';
echo '<div style="background:#fff;border-radius:12px;width:90%;max-width:800px;max-height:90vh;overflow:hidden;display:flex;flex-direction:column;margin:20px 0">';
echo '<div style="padding:20px;border-bottom:1px solid #e0e0e0;display:flex;justify-content:space-between;align-items:center">';
echo '<h2 style="margin:0;font-size:20px;color:#111b21">Selecionar Profissional</h2>';
echo '<button onclick="closeSelectProfessionalModal()" style="background:none;border:none;font-size:24px;cursor:pointer;color:#54656f">&times;</button>';
echo '</div>';
echo '<div style="flex:1;overflow-y:auto;padding:20px">';
echo '<form method="post" action="/chat_select_professional_post.php" id="selectProfessionalForm">';
echo '<input type="hidden" name="chat_jid" id="selectProfModalChatJid">';
echo '<input type="hidden" name="demand_id" id="selectProfModalDemandId">';

echo '<div style="background:#e7f8f4;padding:16px;border-radius:8px;margin-bottom:20px">';
echo '<p style="margin:0;font-size:14px;color:#00a884;font-weight:600">📋 Proposta de Autorização</p>';
echo '<p style="margin:8px 0 0;font-size:13px;color:#667781">O sistema enviará automaticamente um e-mail para a operadora / cliente aguardando autorização.</p>';
echo '</div>';

// O paciente NÃO é escolhido aqui: ele é cadastrado/vinculado na aba Autorização,
// depois que a operadora / cliente autoriza.
echo '<div style="margin-bottom:16px">';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Profissional *</label>';
echo '<select name="professional_user_id" id="selectProfModalProfessional" onchange="loadProfessionalSpecialty()" required style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px">';
echo '<option value="">Selecione...</option>';
// Nome + telefone + especialidade + cidade na opção, para a busca achar por qualquer um deles
$profsStmt = db()->query("SELECT DISTINCT u.id, u.name, u.phone, u.specialty, u.city FROM users u INNER JOIN user_roles ur ON ur.user_id = u.id INNER JOIN roles r ON r.id = ur.role_id WHERE u.status = 'active' AND r.slug = 'profissional' ORDER BY u.name ASC");
foreach ($profsStmt->fetchAll() as $prof) {
    $profExtra = array_filter([trim((string)($prof['specialty'] ?? '')), trim((string)($prof['city'] ?? '')), trim((string)($prof['phone'] ?? ''))]);
    echo '<option value="' . (int)$prof['id'] . '">' . h((string)$prof['name'] . ($profExtra ? ' · ' . implode(' · ', $profExtra) : '')) . '</option>';
}
echo '</select>';
echo '</div>';
// Profissional novo: cadastro rápido sem sair do pop-up (volta já selecionado).
echo '<button type="button" onclick="window._quickProfForSelect=true;openQuickProfModal();" style="margin-top:8px;padding:8px 12px;background:#f0f2f5;border:1px solid #d1d7db;border-radius:8px;font-size:13px;font-weight:600;color:#00a884;cursor:pointer">➕ Cadastro rápido do profissional</button>';
echo '<script src="/select_filter.js?v=2"></script>';
echo '<script>selectFilterAttach(document.getElementById("selectProfModalProfessional"), "Buscar profissional por nome, especialidade, cidade ou telefone...");</script>';

echo '<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:16px">';
echo '<div>';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Especialidade *</label>';
echo '<select name="specialty_id" id="selectProfSpecialtyId" onchange="loadSpecialtyServices()" required style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px">';
echo '<option value="">Selecione...</option>';
$specialtiesStmt = db()->query("SELECT id, name FROM specialties WHERE status = 'active' ORDER BY name ASC");
foreach ($specialtiesStmt->fetchAll() as $spec) {
    echo '<option value="' . (int)$spec['id'] . '">' . h($spec['name']) . '</option>';
}
echo '</select>';
echo '</div>';
echo '<div>';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">E-mail da Operadora / Cliente *</label>';
echo '<input type="email" name="operator_email" required style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px" placeholder="contato@operadora.com.br">';
echo '</div>';
echo '</div>';

echo '<div id="selectProfServiceBlock" style="margin-bottom:16px">';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Serviço *</label>';
echo '<select name="specialty_service_id" id="selectProfSpecialtyServiceId" onchange="loadServiceDetails()" required style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px">';
echo '<option value="">Selecione a especialidade primeiro...</option>';
echo '</select>';
echo '<div style="font-size:12px;color:#667781;margin-top:4px">Ao selecionar um serviço, os valores serão preenchidos automaticamente</div>';
echo '</div>';

echo '<h3 style="margin:24px 0 16px;font-size:16px;color:#111b21;border-bottom:2px solid #e0e0e0;padding-bottom:8px">💰 Valores</h3>';

echo '<div style="margin-bottom:16px">';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Valor Acordado (profissional) *</label>';
echo '<input type="number" name="agreed_value" id="selectProfAgreedValue" oninput="calculateTotals()" onchange="calculateTotals()" required min="0" step="0.01" style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px" placeholder="Ex: 150.00">';
echo '</div>';
// O valor da operadora NÃO é definido aqui: ele só é conhecido/registrado na etapa de Autorização.
echo '<input type="hidden" name="proposal_value" id="selectProfProposalValue" value="0">';
echo '<div style="padding:10px 12px;background:#fff8e1;border:1px solid #ffe082;border-radius:8px;margin-bottom:16px;font-size:12px;color:#8a6d00">O valor autorizado pela operadora / cliente será informado na etapa de <strong>Autorização</strong>, quando a demanda for aprovada.</div>';

// Bloco de custos oculto (comentado a pedido do cliente)
// echo '<div style="background:#f0f2f5;padding:16px;border-radius:8px;margin-top:16px">';
// echo '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">';
// echo '<div>';
// echo '<div style="font-size:12px;color:#667781;margin-bottom:4px">Custo Total (Profissional)</div>';
// echo '<div style="font-size:18px;font-weight:700;color:#111b21" id="totalCost">R$ 0,00</div>';
// echo '</div>';
// echo '<div>';
// echo '<div style="font-size:12px;color:#667781;margin-bottom:4px">Faturamento Total (Operadora)</div>';
// echo '<div style="font-size:18px;font-weight:700;color:#00a884" id="totalRevenue">R$ 0,00</div>';
// echo '</div>';
// echo '</div>';
// echo '</div>';

echo '<div style="margin-bottom:16px">';
echo '<label style="display:block;margin-bottom:8px;font-weight:600;color:#111b21">Observações</label>';
echo '<textarea name="notes" rows="3" style="width:100%;padding:12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;resize:vertical" placeholder="Informações adicionais..."></textarea>';
echo '</div>';

echo '<div style="display:flex;gap:12px;margin-top:20px">';
echo '<button type="button" onclick="closeSelectProfessionalModal()" style="flex:1;padding:12px;background:#f0f2f5;border:none;border-radius:8px;font-size:14px;font-weight:600;color:#54656f;cursor:pointer">Cancelar</button>';
echo '<button type="submit" style="flex:1;padding:12px;background:#00a884;border:none;border-radius:8px;font-size:14px;font-weight:600;color:#fff;cursor:pointer">Enviar Proposta</button>';
echo '</div>';

echo '</form>';
echo '</div>';
echo '</div>';
echo '</div>';

// ============================================================
// Modal: Cadastro RÁPIDO de Profissional (pré-cadastro) — item Chat ao Vivo
// Campos: Nome, Telefone, E-mail (opcional), Especialidade, Cidade.
// ============================================================
$quickSpecialties = [];
try {
    $quickSpecialties = db()->query("SELECT name FROM specialties WHERE status = 'active' ORDER BY name ASC")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) { $quickSpecialties = []; }
?>
<div id="quickProfModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.5);z-index:10000;align-items:center;justify-content:center;overflow-y:auto">
  <div style="background:#fff;border-radius:12px;width:92%;max-width:760px;max-height:94vh;overflow:auto;margin:20px 0">
    <div style="padding:20px;border-bottom:1px solid #e0e0e0;display:flex;justify-content:space-between;align-items:center">
      <h2 style="margin:0;font-size:19px;color:#111b21">Cadastrar Profissional</h2>
      <button type="button" onclick="closeQuickProfModal()" style="background:none;border:none;font-size:24px;cursor:pointer;color:#54656f">&times;</button>
    </div>
    <div style="padding:20px">
      <div style="background:#e7f8f4;padding:12px 14px;border-radius:8px;margin-bottom:16px;font-size:13px;color:#00695c">
        Pré-cadastro rápido. Preencha o essencial agora; os demais dados podem ser completados depois em Usuários.
      </div>
      <div id="quickProfError" style="display:none;background:#f8d7da;color:#721c24;padding:10px 12px;border-radius:8px;margin-bottom:14px;font-size:13px"></div>
      <div id="quickProfDupWarn" style="display:none;background:#fff3cd;color:#664d03;border:1px solid #ffe69c;padding:12px 14px;border-radius:8px;margin-bottom:14px;font-size:13px"></div>

      <div style="display:grid;grid-template-columns:1fr 1fr;gap:0 16px">
        <div style="margin-bottom:14px">
          <label style="display:block;margin-bottom:6px;font-weight:600;color:#111b21;font-size:14px">Nome *</label>
          <input type="text" id="quickProfName" placeholder="Nome completo" style="width:100%;padding:11px;border:1px solid #d1d7db;border-radius:8px;font-size:14px">
        </div>
        <div style="margin-bottom:14px">
          <label style="display:block;margin-bottom:6px;font-weight:600;color:#111b21;font-size:14px">Telefone *</label>
          <input type="text" id="quickProfPhone" placeholder="Ex: 5511999999999" style="width:100%;padding:11px;border:1px solid #d1d7db;border-radius:8px;font-size:14px">
        </div>
        <div style="margin-bottom:14px">
          <label style="display:block;margin-bottom:6px;font-weight:600;color:#111b21;font-size:14px">E-mail <span style="color:#8696a0;font-weight:400">(opcional)</span></label>
          <input type="email" id="quickProfEmail" placeholder="email@exemplo.com" style="width:100%;padding:11px;border:1px solid #d1d7db;border-radius:8px;font-size:14px">
        </div>
        <div style="margin-bottom:14px">
          <label style="display:block;margin-bottom:6px;font-weight:600;color:#111b21;font-size:14px">Especialidade</label>
          <select id="quickProfSpecialty" style="width:100%;padding:11px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;margin-bottom:14px">
        <option value="">Selecione...</option>
        <?php foreach ($quickSpecialties as $qsp): ?>
          <option value="<?= h((string)$qsp) ?>"><?= h((string)$qsp) ?></option>
        <?php endforeach; ?>
      </select>
        </div>
        <div style="margin-bottom:14px">
          <label style="display:block;margin-bottom:6px;font-weight:600;color:#111b21;font-size:14px">Cidade</label>
          <input type="text" id="quickProfCity" placeholder="Ex: São Paulo" style="width:100%;padding:11px;border:1px solid #d1d7db;border-radius:8px;font-size:14px">
        </div>
        <div style="display:grid;grid-template-columns:80px 1fr;gap:12px;margin-bottom:14px">
          <div>
            <label style="display:block;margin-bottom:6px;font-weight:600;color:#111b21;font-size:14px">UF</label>
            <input type="text" id="quickProfState" maxlength="2" placeholder="SP" style="width:100%;padding:11px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;text-transform:uppercase">
          </div>
          <div>
            <label style="display:block;margin-bottom:6px;font-weight:600;color:#111b21;font-size:14px">Bairro <span style="color:#8696a0;font-weight:400">(define a zona)</span></label>
            <input type="text" id="quickProfNeighborhood" placeholder="Ex: Tatuapé" style="width:100%;padding:11px;border:1px solid #d1d7db;border-radius:8px;font-size:14px">
          </div>
        </div>
        <div style="margin-bottom:14px">
          <label style="display:block;margin-bottom:6px;font-weight:600;color:#111b21;font-size:14px">Quem indicou <span style="color:#8696a0;font-weight:400">(opcional)</span></label>
          <input type="text" id="quickProfReferredBy" placeholder="Nome de quem passou o contato" style="width:100%;padding:11px;border:1px solid #d1d7db;border-radius:8px;font-size:14px">
        </div>
        <div style="margin-bottom:14px;display:flex;align-items:flex-end">
          <label style="display:flex;align-items:center;gap:8px;padding:11px 0;font-size:14px;color:#111b21;cursor:pointer">
            <input type="checkbox" id="quickProfGroupOptIn"> Aceitou entrar no grupo de captação <span style="color:#8696a0">(só depois do "sim")</span>
          </label>
        </div>
      </div>

      <div style="display:flex;gap:12px">
        <button type="button" onclick="closeQuickProfModal()" style="flex:1;padding:12px;background:#f0f2f5;border:none;border-radius:8px;font-size:14px;font-weight:600;color:#54656f;cursor:pointer">Cancelar</button>
        <button type="button" id="quickProfSubmitBtn" onclick="submitQuickProf()" style="flex:1;padding:12px;background:#00a884;border:none;border-radius:8px;font-size:14px;font-weight:600;color:#fff;cursor:pointer">Salvar pré-cadastro</button>
      </div>
    </div>
  </div>
</div>
<script>
function openQuickProfModal() {
  var modal = document.getElementById('quickProfModal');
  if (!modal) return;
  quickProfResetExtra();
  var chatId = window.chatId || '';
  var chatName = window.chatName || '';
  var phone = chatId.replace('@s.whatsapp.net', '').replace('@c.us', '').replace('@g.us', '');
  var elName = document.getElementById('quickProfName');
  var elPhone = document.getElementById('quickProfPhone');
  var elErr = document.getElementById('quickProfError');
  if (elName) elName.value = chatName || '';
  if (elPhone) elPhone.value = /^[0-9]+$/.test(phone) ? phone : '';
  if (elErr) { elErr.style.display = 'none'; elErr.textContent = ''; }
  var elDup = document.getElementById('quickProfDupWarn');
  if (elDup) { elDup.style.display = 'none'; elDup.innerHTML = ''; }
  modal.style.display = 'flex';
}
function quickProfResetExtra() {
  ['quickProfState', 'quickProfNeighborhood', 'quickProfReferredBy'].forEach(function (id) { var e = document.getElementById(id); if (e) e.value = ''; });
  var c = document.getElementById('quickProfGroupOptIn'); if (c) c.checked = false;
}
function closeQuickProfModal() {
  var modal = document.getElementById('quickProfModal');
  if (modal) modal.style.display = 'none';
}
// Abre o pré-cadastro já preenchido com dados de um CONTATO INDICADO (card de contato).
function openQuickProfModalWith(name, phone) {
  var modal = document.getElementById('quickProfModal');
  if (!modal) return;
  quickProfResetExtra();
  var digits = String(phone || '').replace(/[^0-9]/g, '');
  var elName = document.getElementById('quickProfName');
  var elPhone = document.getElementById('quickProfPhone');
  var elErr = document.getElementById('quickProfError');
  var elEmail = document.getElementById('quickProfEmail');
  var elSpec = document.getElementById('quickProfSpecialty');
  var elCity = document.getElementById('quickProfCity');
  if (elName) elName.value = name || '';
  if (elPhone) elPhone.value = digits;
  if (elEmail) elEmail.value = '';
  if (elCity) elCity.value = '';
  if (elSpec) elSpec.selectedIndex = 0;
  if (elErr) { elErr.style.display = 'none'; elErr.textContent = ''; }
  var elDup = document.getElementById('quickProfDupWarn');
  if (elDup) { elDup.style.display = 'none'; elDup.innerHTML = ''; }
  modal.style.display = 'flex';
}
// force=false: verificação normal (avisa se houver parecidos).
// force=true: cadastra mesmo assim (após o operador confirmar no aviso).
function submitQuickProf(force) {
  var name = (document.getElementById('quickProfName') || {}).value || '';
  var phone = (document.getElementById('quickProfPhone') || {}).value || '';
  var email = (document.getElementById('quickProfEmail') || {}).value || '';
  var specialty = (document.getElementById('quickProfSpecialty') || {}).value || '';
  var city = (document.getElementById('quickProfCity') || {}).value || '';
  var err = document.getElementById('quickProfError');
  var dup = document.getElementById('quickProfDupWarn');
  function showErr(msg) { if (err) { err.textContent = msg; err.style.display = 'block'; } }
  if (err) { err.style.display = 'none'; }
  if (!force && dup) { dup.style.display = 'none'; dup.innerHTML = ''; }

  if (!name.trim()) { showErr('Informe o nome do profissional.'); return; }
  if (phone.replace(/[^0-9]/g, '').length < 10) { showErr('Informe um telefone válido (com DDD).'); return; }

  var btn = document.getElementById('quickProfSubmitBtn');
  if (btn) { btn.disabled = true; btn.textContent = 'Salvando...'; }

  var fd = new FormData();
  fd.append('name', name);
  fd.append('phone', phone);
  fd.append('email', email);
  fd.append('specialty', specialty);
  fd.append('city', city);
  fd.append('state', (document.getElementById('quickProfState') || {}).value || '');
  fd.append('neighborhood', (document.getElementById('quickProfNeighborhood') || {}).value || '');
  fd.append('referred_by', (document.getElementById('quickProfReferredBy') || {}).value || '');
  if ((document.getElementById('quickProfGroupOptIn') || {}).checked) { fd.append('group_opt_in', '1'); }
  if (force) { fd.append('force', '1'); }

  fetch('/professional_quick_create_post.php', { method: 'POST', body: fd })
    .then(function (r) { return r.json(); })
    .then(function (data) {
      if (btn) { btn.disabled = false; btn.textContent = 'Salvar pré-cadastro'; }
      if (data && data.ok) {
        closeQuickProfModal();
        // Aberto pelo pop-up "Selecionar Profissional": já deixa o novo selecionado.
        var profSel = document.getElementById('selectProfModalProfessional');
        var selModal = document.getElementById('selectProfessionalModal');
        if (window._quickProfForSelect && profSel && data.user_id && selModal && selModal.style.display === 'flex') {
          window._quickProfForSelect = false;
          var lbl = (data.name || name) + [specialty, city, data.phone || phone].filter(function (x) { return x; }).map(function (x) { return ' · ' + x; }).join('');
          selectFilterAddOption(profSel, data.user_id, lbl);
          return;
        }
        window._quickProfForSelect = false;
        alert('Profissional pré-cadastrado com sucesso: ' + (data.name || name));
        location.reload();
        return;
      }
      // Encontrou parecidos: mostra o aviso com opções (reutilizar / cadastrar mesmo assim).
      if (data && data.needs_confirmation && Array.isArray(data.duplicates) && data.duplicates.length > 0) {
        renderQuickProfDuplicates(data.duplicates);
        return;
      }
      showErr((data && data.message) ? data.message : 'Erro ao pré-cadastrar.');
    })
    .catch(function () {
      if (btn) { btn.disabled = false; btn.textContent = 'Salvar pré-cadastro'; }
      showErr('Erro de conexão. Tente novamente.');
    });
}

// Monta o aviso de profissionais parecidos com botões de reutilizar e cadastrar mesmo assim.
function renderQuickProfDuplicates(dups) {
  var dup = document.getElementById('quickProfDupWarn');
  if (!dup) return;
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]); }); };
  var html = '<div style="font-weight:700;margin-bottom:8px">⚠ Já existe profissional parecido</div>';
  dups.forEach(function (d) {
    var motivo = d.reason === 'phone' ? 'mesmo telefone' : 'nome parecido';
    var linha = esc(d.name);
    if (d.phone) linha += ' — ' + esc(d.phone);
    if (d.specialty) linha += ' · ' + esc(d.specialty);
    html += '<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;padding:8px 0;border-top:1px solid #ffe69c">';
    html += '<div><div style="font-weight:600">' + linha + '</div><div style="font-size:11px;color:#8a6d3b">(' + motivo + ')</div></div>';
    var jid = d.phone ? (d.phone.replace(/\D+/g, '') + '@s.whatsapp.net') : '';
    html += '<a href="/chat_web.php?chat=' + encodeURIComponent(jid) + '&type=all" style="flex-shrink:0;padding:6px 12px;background:#00a884;color:#fff;border-radius:6px;text-decoration:none;font-size:12px;font-weight:600">Reutilizar</a>';
    html += '</div>';
  });
  html += '<div style="margin-top:12px;font-size:13px">É a mesma pessoa? Use <strong>Reutilizar</strong>. São pessoas diferentes?</div>';
  html += '<button type="button" onclick="submitQuickProf(true)" style="margin-top:8px;width:100%;padding:10px;background:#e67e22;color:#fff;border:none;border-radius:8px;font-size:13px;font-weight:600;cursor:pointer">Cadastrar mesmo assim (são diferentes)</button>';
  dup.innerHTML = html;
  dup.style.display = 'block';
}
</script>

<!-- Modal de Pré-cadastro rápido de PACIENTE (espelha o do profissional) -->
<div id="quickPatientModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.5);z-index:10000;align-items:center;justify-content:center;overflow-y:auto">
  <div style="background:#fff;border-radius:12px;width:90%;max-width:480px;max-height:90vh;overflow:auto;margin:20px 0">
    <div style="padding:20px;border-bottom:1px solid #e0e0e0;display:flex;justify-content:space-between;align-items:center">
      <h2 style="margin:0;font-size:19px;color:#111b21">Cadastrar Paciente</h2>
      <button type="button" onclick="closeQuickPatientModal()" style="background:none;border:none;font-size:24px;cursor:pointer;color:#54656f">&times;</button>
    </div>
    <div style="padding:20px">
      <div style="background:#e7f8f4;padding:12px 14px;border-radius:8px;margin-bottom:16px;font-size:13px;color:#00695c">
        Pré-cadastro rápido. Preencha o essencial agora; o cadastro completo pode ser feito depois em Pacientes.
      </div>
      <div id="quickPatientError" style="display:none;background:#f8d7da;color:#721c24;padding:10px 12px;border-radius:8px;margin-bottom:14px;font-size:13px"></div>
      <div id="quickPatientDupWarn" style="display:none;background:#fff3cd;color:#664d03;border:1px solid #ffe69c;padding:12px 14px;border-radius:8px;margin-bottom:14px;font-size:13px"></div>

      <label style="display:block;margin-bottom:6px;font-weight:600;color:#111b21;font-size:14px">Nome *</label>
      <input type="text" id="quickPatientName" placeholder="Nome completo do paciente" style="width:100%;padding:11px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;margin-bottom:14px">

      <label style="display:block;margin-bottom:6px;font-weight:600;color:#111b21;font-size:14px">Telefone / WhatsApp <span style="color:#8696a0;font-weight:400">(opcional)</span></label>
      <input type="text" id="quickPatientPhone" placeholder="Ex: 5511999999999" style="width:100%;padding:11px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;margin-bottom:14px">

      <div style="display:flex;gap:12px;margin-bottom:20px">
        <div style="flex:2">
          <label style="display:block;margin-bottom:6px;font-weight:600;color:#111b21;font-size:14px">Cidade</label>
          <input type="text" id="quickPatientCity" placeholder="Ex: São Paulo" style="width:100%;padding:11px;border:1px solid #d1d7db;border-radius:8px;font-size:14px">
        </div>
        <div style="flex:1">
          <label style="display:block;margin-bottom:6px;font-weight:600;color:#111b21;font-size:14px">UF</label>
          <input type="text" id="quickPatientState" maxlength="2" placeholder="SP" style="width:100%;padding:11px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;text-transform:uppercase">
        </div>
      </div>

      <div style="display:flex;gap:12px">
        <button type="button" onclick="closeQuickPatientModal()" style="flex:1;padding:12px;background:#f0f2f5;border:none;border-radius:8px;font-size:14px;font-weight:600;color:#54656f;cursor:pointer">Cancelar</button>
        <button type="button" id="quickPatientSubmitBtn" onclick="submitQuickPatient()" style="flex:1;padding:12px;background:#00a884;border:none;border-radius:8px;font-size:14px;font-weight:600;color:#fff;cursor:pointer">Salvar pré-cadastro</button>
      </div>
    </div>
  </div>
</div>
<script>
function openQuickPatientModal() {
  var modal = document.getElementById('quickPatientModal');
  if (!modal) return;
  var chatId = window.chatId || '';
  var chatName = window.chatName || '';
  var phone = chatId.replace('@s.whatsapp.net', '').replace('@c.us', '').replace('@g.us', '');
  var elName = document.getElementById('quickPatientName');
  var elPhone = document.getElementById('quickPatientPhone');
  var elErr = document.getElementById('quickPatientError');
  var elDup = document.getElementById('quickPatientDupWarn');
  if (elName) elName.value = chatName || '';
  if (elPhone) elPhone.value = /^[0-9]+$/.test(phone) ? phone : '';
  if (document.getElementById('quickPatientCity')) document.getElementById('quickPatientCity').value = '';
  if (document.getElementById('quickPatientState')) document.getElementById('quickPatientState').value = '';
  if (elErr) { elErr.style.display = 'none'; elErr.textContent = ''; }
  if (elDup) { elDup.style.display = 'none'; elDup.innerHTML = ''; }
  modal.style.display = 'flex';
}
function closeQuickPatientModal() {
  var modal = document.getElementById('quickPatientModal');
  if (modal) modal.style.display = 'none';
}
function submitQuickPatient(force) {
  var name = (document.getElementById('quickPatientName') || {}).value || '';
  var phone = (document.getElementById('quickPatientPhone') || {}).value || '';
  var city = (document.getElementById('quickPatientCity') || {}).value || '';
  var state = (document.getElementById('quickPatientState') || {}).value || '';
  var err = document.getElementById('quickPatientError');
  var dup = document.getElementById('quickPatientDupWarn');
  function showErr(msg) { if (err) { err.textContent = msg; err.style.display = 'block'; } }
  if (err) { err.style.display = 'none'; }
  if (!force && dup) { dup.style.display = 'none'; dup.innerHTML = ''; }
  if (!name.trim()) { showErr('Informe o nome do paciente.'); return; }

  var btn = document.getElementById('quickPatientSubmitBtn');
  if (btn) { btn.disabled = true; btn.textContent = 'Salvando...'; }

  var fd = new FormData();
  fd.append('name', name);
  fd.append('phone', phone);
  fd.append('city', city);
  fd.append('state', state);
  if (force) { fd.append('force', '1'); }

  fetch('/patient_quick_create_post.php', { method: 'POST', body: fd })
    .then(function (r) { return r.json(); })
    .then(function (data) {
      if (btn) { btn.disabled = false; btn.textContent = 'Salvar pré-cadastro'; }
      if (data && data.ok) {
        closeQuickPatientModal();
        alert('Paciente pré-cadastrado com sucesso: ' + (data.name || name));
        location.reload();
        return;
      }
      if (data && data.needs_confirmation && Array.isArray(data.duplicates) && data.duplicates.length > 0) {
        renderQuickPatientDuplicates(data.duplicates);
        return;
      }
      showErr((data && data.message) ? data.message : 'Erro ao pré-cadastrar.');
    })
    .catch(function () {
      if (btn) { btn.disabled = false; btn.textContent = 'Salvar pré-cadastro'; }
      showErr('Erro de conexão. Tente novamente.');
    });
}
function renderQuickPatientDuplicates(dups) {
  var dup = document.getElementById('quickPatientDupWarn');
  if (!dup) return;
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]); }); };
  var html = '<div style="font-weight:700;margin-bottom:8px">⚠ Já existe paciente parecido</div>';
  dups.forEach(function (d) {
    var motivo = d.reason === 'phone' ? 'mesmo telefone' : 'nome parecido';
    var linha = esc(d.name);
    if (d.phone) linha += ' — ' + esc(d.phone);
    if (d.city) linha += ' · ' + esc(d.city);
    html += '<div style="padding:8px 0;border-top:1px solid #ffe69c">';
    html += '<div style="font-weight:600">' + linha + '</div><div style="font-size:11px;color:#8a6d3b">(' + motivo + ')</div>';
    html += '</div>';
  });
  html += '<div style="margin-top:12px;font-size:13px">É o mesmo paciente? Selecione-o na atribuição. São pessoas diferentes?</div>';
  html += '<button type="button" onclick="submitQuickPatient(true)" style="margin-top:8px;width:100%;padding:10px;background:#e67e22;color:#fff;border:none;border-radius:8px;font-size:13px;font-weight:600;cursor:pointer">Cadastrar mesmo assim (são diferentes)</button>';
  dup.innerHTML = html;
  dup.style.display = 'block';
}
</script>
<?php

// Exibir mensagens de sucesso/erro
if (!empty($success)) {
    echo '<div style="position:fixed;top:20px;right:20px;background:#d4edda;color:#155724;padding:16px 20px;border-radius:8px;box-shadow:0 2px 8px rgba(0,0,0,0.15);z-index:10001" id="successMessage">';
    echo '<strong>✓ Sucesso:</strong> ' . h($success);
    echo '</div>';
}
if (!empty($error)) {
    echo '<div style="position:fixed;top:20px;right:20px;background:#f8d7da;color:#721c24;padding:16px 20px;border-radius:8px;box-shadow:0 2px 8px rgba(0,0,0,0.15);z-index:10001">';
    echo '<strong>✗ Erro:</strong> ' . h($error);
    echo '</div>';
}

// JavaScript para funcionalidades dos modais (DEPOIS dos modais serem renderizados)
echo '<script>';
echo 'function initGroupModalCities() {';
echo '  const modalStateSelect = document.getElementById("modalGroupState");';
echo '  const modalCitySelect = document.getElementById("modalGroupCity");';
echo '  const modalLocationInput = document.getElementById("modalLocation");';
echo '  if(!modalStateSelect || !modalCitySelect) {';
echo '    console.error("Elementos do modal não encontrados");';
echo '    return;';
echo '  }';
echo '  modalStateSelect.addEventListener("change", async function() {';
echo '    const uf = this.value;';
echo '    modalCitySelect.innerHTML = "<option value=\'\'>Carregando...</option>";';
echo '    modalCitySelect.disabled = true;';
echo '    if(!uf) {';
echo '      modalCitySelect.innerHTML = "<option value=\'\'>Selecione o estado primeiro...</option>";';
echo '      modalCitySelect.disabled = true;';
echo '      modalLocationInput.value = "";';
echo '      return;';
echo '    }';
echo '    modalLocationInput.value = uf;';
echo '    try {';
echo '      const response = await fetch("https://servicodados.ibge.gov.br/api/v1/localidades/estados/" + uf + "/municipios?orderBy=nome");';
echo '      if(!response.ok) throw new Error("Erro ao buscar cidades");';
echo '      const cidades = await response.json();';
echo '      modalCitySelect.innerHTML = "<option value=\'\'>Selecione...</option>";';
echo '      cidades.forEach(cidade => {';
echo '        const opt = document.createElement("option");';
echo '        opt.value = cidade.nome;';
echo '        opt.textContent = cidade.nome;';
echo '        modalCitySelect.appendChild(opt);';
echo '      });';
echo '      modalCitySelect.disabled = false;';
echo '    } catch(err) {';
echo '      console.error("Erro ao buscar cidades:", err);';
echo '      modalCitySelect.innerHTML = "<option value=\'\'>Erro ao carregar</option>";';
echo '      modalCitySelect.disabled = false;';
echo '    }';
echo '  });';
echo '  modalCitySelect.addEventListener("change", function() {';
echo '    const uf = modalStateSelect.value;';
echo '    const city = this.value;';
echo '    if(city) {';
echo '      modalLocationInput.value = city + " - " + uf;';
echo '    } else {';
echo '      modalLocationInput.value = uf;';
echo '    }';
echo '  });';
echo '}';
echo '</script>';

// DEBUG: Exibir logs na tela
if (!empty($debugLogs)) {
    echo '<div style="background:#fff3cd;border:1px solid #ffc107;padding:15px;margin:15px;border-radius:5px;font-family:monospace;font-size:12px;max-height:300px;overflow-y:auto;">';
    echo '<strong style="color:#856404;display:block;margin-bottom:10px;">🔍 DEBUG - Resposta da API API do WhatsApp:</strong>';
    foreach ($debugLogs as $log) {
        echo '<div style="margin:5px 0;padding:5px;background:#fff;border-left:3px solid #ffc107;">' . htmlspecialchars($log) . '</div>';
    }
    echo '</div>';
}

// Meta tags para prevenir cache
echo '<meta http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate">';
echo '<meta http-equiv="Pragma" content="no-cache">';
echo '<meta http-equiv="Expires" content="0">';

// JavaScript para forçar reload sem cache quando parâmetro refresh está presente
echo '<script>';
echo 'if(window.location.search.includes("refresh=1")){';
echo '  if(!sessionStorage.getItem("chatRefreshed")){';
echo '    sessionStorage.setItem("chatRefreshed","1");';
echo '    window.location.href=window.location.pathname+window.location.search.replace(/[?&]refresh=1/,"").replace(/[?&]t=[0-9]+/,"");';
echo '  }else{';
echo '    sessionStorage.removeItem("chatRefreshed");';
echo '  }';
echo '}';
echo '</script>';

// CSS customizado para WhatsApp Web com 3 colunas
echo '<style>';
echo '.whatsapp-container{display:flex;height:calc(100vh - 64px);background:#ffffff;overflow:hidden}';
echo '.whatsapp-sidebar{width:380px;background:#fff;border-right:1px solid #d1d7db;display:flex;flex-direction:column}';
echo '.whatsapp-header{padding:12px 16px;background:#ffffff;border-bottom:1px solid #d1d7db;display:flex;align-items:center;justify-content:space-between}';
echo '.whatsapp-search{padding:8px 16px;background:#fff}';
echo '.whatsapp-search input{width:100%;padding:8px 12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px}';
echo '.whatsapp-instance-filter{padding:0 16px 8px;background:#fff}';
echo '.whatsapp-instance-filter select{width:100%;padding:8px 12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;color:#111b21;background:#fff;cursor:pointer}';
echo '.whatsapp-instance-filter select:focus{outline:none;border-color:#00a884;box-shadow:0 0 0 2px rgba(0,168,132,.1)}';
echo '.whatsapp-tabs{display:flex;gap:0;padding:0;background:#fff;border-bottom:1px solid #d1d7db;overflow-x:auto;justify-content:space-evenly}';
echo '.whatsapp-tab{padding:12px 16px;font-size:12px;font-weight:500;color:#54656f;cursor:pointer;border-bottom:3px solid transparent;transition:all .2s;white-space:nowrap;flex-shrink:0;display:flex;align-items:center;justify-content:center}';
echo '.whatsapp-tab:hover{background:#f5f6f6}';
echo '.whatsapp-tab.active{color:#00a884;border-bottom-color:#00a884}';
echo '.whatsapp-chats{flex:1;overflow-y:auto;background:#fff}';
echo '.chat-list-more,.chat-list-end{display:flex;align-items:center;justify-content:center;gap:8px;padding:16px 12px;font-size:13px;color:#667781}';
echo '.chat-list-spinner{width:16px;height:16px;border:2px solid #d1d7db;border-top-color:#00a884;border-radius:50%;animation:chatListSpin .8s linear infinite;flex:0 0 16px}';
echo '@keyframes chatListSpin{to{transform:rotate(360deg)}}';
echo '.whatsapp-chat-item{padding:12px 16px;border-bottom:1px solid #f0f2f5;cursor:pointer;transition:background .2s;display:flex;gap:12px;align-items:flex-start}';
echo '.whatsapp-chat-item:hover{background:#f5f6f6}';
echo '.whatsapp-chat-item.active{background:#e8f5e9}';
echo '.whatsapp-chat-avatar{width:48px;height:48px;border-radius:50%;background:#dfe5e7;display:flex;align-items:center;justify-content:center;font-weight:600;color:#54656f;flex-shrink:0}';
echo '.whatsapp-chat-info{flex:1;min-width:0}';
echo '.whatsapp-chat-name{font-size:16px;font-weight:500;color:#111b21;margin-bottom:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}';
echo '.whatsapp-chat-preview{font-size:14px;color:#667781;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}';
echo '.whatsapp-chat-meta{text-align:right;font-size:12px;color:#667781;flex-shrink:0;display:flex;flex-direction:column;align-items:flex-end;gap:4px}';
echo '.whatsapp-chat-instance{font-size:11px;color:#00a884;margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}';
echo '.whatsapp-container.info-hidden .whatsapp-info-panel{display:none}';
echo '.whatsapp-unread-badge{background:#00a884;color:#fff;border-radius:12px;padding:2px 8px;font-size:12px;font-weight:600;min-width:20px;text-align:center}';
echo '.whatsapp-main{flex:1;display:flex;flex-direction:column;background:#ffffff}';
echo '.whatsapp-chat-header{padding:12px 16px;background:#ffffff;border-bottom:1px solid #d1d7db;display:flex;align-items:center;justify-content:space-between}';
echo '.whatsapp-chat-header-info{display:flex;align-items:center;gap:12px}';
echo '.whatsapp-chat-header-actions{display:flex;gap:8px}';
echo '.whatsapp-action-btn{width:40px;height:40px;border-radius:50%;background:transparent;border:none;cursor:pointer;display:flex;align-items:center;justify-content:center;color:#54656f;transition:background .2s;pointer-events:auto;position:relative;z-index:10}';
echo '.whatsapp-action-btn:hover{background:#f5f6f6}';
echo '.whatsapp-messages{flex:1;overflow-y:auto;padding:20px;background-image:url("data:image/svg+xml,%3Csvg width=\'100%25\' height=\'100%25\' xmlns=\'http://www.w3.org/2000/svg\'%3E%3Cdefs%3E%3Cpattern id=\'pattern\' x=\'0\' y=\'0\' width=\'40\' height=\'40\' patternUnits=\'userSpaceOnUse\'%3E%3Cpath d=\'M0 20h40M20 0v40\' stroke=\'%23e9edef\' stroke-width=\'0.5\' fill=\'none\'/%3E%3C/pattern%3E%3C/defs%3E%3Crect width=\'100%25\' height=\'100%25\' fill=\'url(%23pattern)\'/%3E%3C/svg%3E")}';
echo '.whatsapp-message{margin-bottom:12px;display:flex}';
echo '.whatsapp-message.out{justify-content:flex-end}';
echo '.whatsapp-message.in{justify-content:flex-start}';
echo '.whatsapp-message-bubble{max-width:65%;padding:8px 12px;border-radius:8px;position:relative}';
echo '.whatsapp-message.out .whatsapp-message-bubble{background:#d9fdd3;border-bottom-right-radius:0}';
echo '.whatsapp-message.in .whatsapp-message-bubble{background:#fff;border-bottom-left-radius:0;box-shadow:0 1px 0.5px rgba(0,0,0,.13)}';
echo '.whatsapp-system-msg{text-align:center;margin:8px 0}.whatsapp-system-msg span{display:inline-block;background:#fff3c4;color:#54656f;font-size:12px;padding:4px 12px;border-radius:8px;max-width:90%}';
echo '.whatsapp-send-error{margin-top:4px;font-size:11.5px;line-height:1.35;color:#b91c1c;background:#fee2e2;border-radius:6px;padding:4px 6px}';
echo '.whatsapp-window-bar{font-size:12.5px;line-height:1.4;padding:6px 12px;border-top:1px solid #e9edef}.wa-win-open{background:#f0fdf4;color:#166534}.wa-win-closed{background:#fff7ed;color:#9a3412}';
echo '.whatsapp-message-text{font-size:14px;color:#111b21;line-height:1.5;word-wrap:break-word}';
// Formatação do WhatsApp e botão de download de mídia
echo '.whatsapp-message-text code.wa-code,.whatsapp-message-text code.wa-code-block{font-family:Consolas,Menlo,monospace;font-size:13px;background:rgba(0,0,0,.06);padding:1px 4px;border-radius:4px}';
echo '.whatsapp-message-text code.wa-code-block{display:block;white-space:pre-wrap;padding:6px 8px;margin:2px 0}';
echo '.whatsapp-message-text .wa-quote{display:inline-block;border-left:3px solid #8696a0;padding-left:8px;color:#54656f}';
echo '.whatsapp-message-text .wa-mention{color:#027eb5;font-weight:500}';
echo '.wa-download{display:inline-flex;align-items:center;gap:4px;margin-top:6px;padding:4px 10px;font-size:12px;font-weight:600;color:#00a884;background:rgba(0,168,132,.08);border:1px solid rgba(0,168,132,.25);border-radius:14px;text-decoration:none}';
echo '.wa-download:hover{background:rgba(0,168,132,.16)}';
// Mídia que não chegou do WhatsApp (chat_media_retry_post.php)
echo '.wa-media-missing{display:flex;flex-direction:column;align-items:flex-start;gap:6px;padding:10px 12px;margin-bottom:6px;border:1px dashed #d1d7db;border-radius:10px;background:rgba(0,0,0,.03);max-width:280px}';
echo '.wa-media-missing-title{font-size:13px;color:#54656f;line-height:1.4}';
echo '.wa-media-retry{font-size:12px;font-weight:600;padding:5px 12px;border-radius:14px;border:1px solid rgba(0,168,132,.35);background:rgba(0,168,132,.08);color:#00a884;cursor:pointer}';
echo '.wa-media-retry:disabled{opacity:.6;cursor:wait}';
echo '.wa-media-missing-err{font-size:12px;color:#b42318;line-height:1.4}';
echo '.wa-signature-btn{font-size:12px;font-weight:600;padding:4px 10px;border-radius:14px;border:1px solid #d1d7db;background:#fff;color:#667781;cursor:pointer;white-space:nowrap;align-self:center}';
echo '.wa-signature-btn.on{border-color:#00a884;background:#e7f8f4;color:#00a884}';
echo '.whatsapp-message-time{font-size:11px;color:#667781;margin-top:4px;text-align:right}';
// Encaminhar: botão redondo ao lado do balão, sempre visível (à esquerda nas mensagens
// enviadas, à direita nas recebidas, como no WhatsApp)
echo '.whatsapp-message{align-items:center;gap:6px}';
echo '.wa-fwd-btn{flex:0 0 30px;width:30px;height:30px;border-radius:50%;border:none;background:rgba(0,0,0,.06);color:#54656f;cursor:pointer;display:flex;align-items:center;justify-content:center;padding:0;opacity:.7;transition:opacity .15s,background .15s}';
echo '.wa-fwd-btn svg{width:16px;height:16px}';
echo '.whatsapp-message.out .wa-fwd-btn{order:-1}';
echo '.whatsapp-message:hover .wa-fwd-btn,.wa-fwd-btn:focus-visible{opacity:1}.wa-fwd-btn:hover{background:rgba(0,168,132,.15);color:#008069}';
// Apagar mensagem (chatDelete* em chat_web_functions.js): botão igual ao de encaminhar
echo '.wa-fwd-btn.wa-del-btn:hover{background:rgba(180,35,24,.12);color:#b42318}';
echo '.wa-deleted-text{font-size:14px;font-style:italic;color:#667781}';
echo '.wa-del-opt{display:block;width:100%;text-align:left;padding:12px 14px;margin-top:8px;border:1px solid #d1d7db;border-radius:8px;background:#fff;cursor:pointer;font-family:inherit}';
echo '.wa-del-opt b{display:block;font-size:14px;color:#b42318}.wa-del-opt span{display:block;font-size:12px;color:#667781;margin-top:2px;line-height:1.4}';
echo '.wa-del-opt:hover:not(:disabled){background:#fef3f2;border-color:#fda29b}.wa-del-opt:disabled{cursor:not-allowed;background:#f7f8fa}.wa-del-opt:disabled b{color:#98a2b3}';
echo '.wa-fwd-label{font-size:12px;font-style:italic;color:#667781;margin-bottom:3px}';
// Atribuir Paciente: busca de cards (chatDemandPick* em chat_web_functions.js)
echo '.dem-pick{margin-bottom:12px}';
echo '.dem-pick-input{width:100%;box-sizing:border-box;padding:9px 10px;border:1px solid #d1d7db;border-radius:8px;font-size:14px}';
echo '.dem-pick-input:focus{outline:none;border-color:#00a884;box-shadow:0 0 0 3px rgba(0,168,132,.15)}';
echo '.dem-pick-hint{font-size:12px;color:#667781;margin:6px 2px 0;line-height:1.4}';
echo '.dem-pick-list{max-height:300px;overflow-y:auto;margin-top:6px;border:1px solid #e9edef;border-radius:8px;display:none}';
echo '.dem-pick-list.show{display:block}';
echo '.dem-pick-group{font-size:11px;font-weight:700;color:#54656f;text-transform:uppercase;letter-spacing:.3px;padding:8px 10px 4px;background:#f7f8fa;position:sticky;top:0}';
echo '.dem-pick-item{display:block;width:100%;text-align:left;background:#fff;border:0;border-top:1px solid #f0f2f5;padding:8px 10px;cursor:pointer;font:inherit;color:#111b21}';
echo '.dem-pick-item:hover,.dem-pick-item:focus-visible{background:#f0faf7;outline:none}';
echo '.dem-pick-item b{font-size:13px;display:block;overflow-wrap:anywhere}';
echo '.dem-pick-item span{font-size:12px;color:#667781;display:block;margin-top:2px;overflow-wrap:anywhere}';
echo '.dem-pick-item .dem-pick-tag{display:inline-block;margin-top:0;font-size:10px;font-weight:700;background:#dcfce7;color:#166534;border-radius:999px;padding:1px 6px;margin-left:4px;vertical-align:middle}';
echo '.dem-pick-empty{font-size:13px;color:#667781;padding:10px}';
echo '.dem-pick-chosen{border:1px solid #00a884;background:#f0faf7;border-radius:8px;padding:8px 10px;font-size:13px;display:flex;gap:8px;align-items:flex-start}';
echo '.dem-pick-chosen>div{flex:1;min-width:0;overflow-wrap:anywhere}';
echo '.dem-pick-chosen button{background:#fff;border:1px solid #d1d7db;border-radius:6px;padding:4px 8px;font-size:12px;font-weight:600;cursor:pointer;color:#54656f;flex-shrink:0}';
echo '.wa-fwd-modal{position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:10000;display:none;align-items:center;justify-content:center}';
echo '.wa-fwd-modal.show{display:flex}';
echo '.wa-fwd-box{background:#fff;border-radius:12px;width:92%;max-width:480px;max-height:86vh;display:flex;flex-direction:column;overflow:hidden}';
echo '.wa-fwd-head{padding:16px 18px;border-bottom:1px solid #e9edef;display:flex;justify-content:space-between;align-items:center}';
echo '.wa-fwd-head h2{margin:0;font-size:18px;color:#111b21}';
echo '.wa-fwd-body{padding:14px 18px;overflow-y:auto;flex:1;min-height:0}';
echo '.wa-fwd-preview{font-size:13px;color:#54656f;background:#f0f2f5;border-left:3px solid #00a884;border-radius:6px;padding:8px 10px;margin-bottom:12px;white-space:pre-wrap;overflow-wrap:anywhere;max-height:90px;overflow:hidden}';
echo '.wa-fwd-input{width:100%;padding:10px 12px;border:1px solid #d1d7db;border-radius:8px;font-size:15px;font-family:inherit;box-sizing:border-box}';
echo '.wa-fwd-list{margin-top:10px;border:1px solid #e9edef;border-radius:8px;max-height:min(42vh,320px);overflow-y:auto}';
echo '.wa-fwd-item{display:flex !important;flex-direction:row !important;align-items:center;gap:10px;padding:9px 12px;border-bottom:1px solid #f0f2f5;cursor:pointer;font-weight:400 !important;font-size:14px !important}';
echo '.wa-fwd-item:last-child{border-bottom:none}.wa-fwd-item:hover{background:#f5f6f6}';
echo '.wa-fwd-item input{width:18px !important;height:18px;flex:0 0 18px;margin:0 !important}';
echo '.wa-fwd-item .n{min-width:0;flex:1}.wa-fwd-item .n b{display:block;font-weight:600;color:#111b21;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}';
echo '.wa-fwd-item .n small{display:block;color:#667781;font-size:12px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}';
echo '.wa-fwd-tag{font-size:10px;font-weight:700;border-radius:8px;padding:1px 6px;background:#e7f8f4;color:#008069;flex:0 0 auto}';
echo '.wa-fwd-chips{display:flex;flex-wrap:wrap;gap:6px;margin-top:10px}.wa-fwd-chips:empty{display:none}';
echo '.wa-fwd-chip{font-size:12px;background:#e7f8f4;color:#008069;border-radius:14px;padding:4px 10px;display:inline-flex;gap:6px;align-items:center;max-width:100%}';
echo '.wa-fwd-chip span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.wa-fwd-chip button{background:none;border:none;color:#008069;cursor:pointer;font-size:14px;padding:0;line-height:1}';
echo '.wa-fwd-manual{display:flex;gap:8px;margin-top:10px}.wa-fwd-manual input{flex:1;min-width:0}';
echo '.wa-fwd-foot{padding:12px 18px;border-top:1px solid #e9edef;display:flex;gap:10px;flex-wrap:wrap;align-items:center}';
echo '.wa-fwd-msg{flex:1 1 100%;font-size:13px;line-height:1.4}.wa-fwd-msg:empty{display:none}.wa-fwd-msg.err{color:#b42318}.wa-fwd-msg.ok{color:#027a48}';
echo '.wa-fwd-foot button{flex:1;padding:11px;border:none;border-radius:8px;font-size:14px;font-weight:600;cursor:pointer}';
echo '.wa-fwd-cancel{background:#f0f2f5;color:#54656f}.wa-fwd-send{background:#00a884;color:#fff}.wa-fwd-send:disabled{opacity:.55;cursor:not-allowed}';
echo '.whatsapp-input-area{padding:12px 16px;background:#ffffff;border-top:1px solid #d1d7db;display:flex;gap:8px;align-items:flex-end}';
echo '.whatsapp-input{flex:1;padding:10px 12px;border:none;border-radius:8px;font-size:15px;resize:none;max-height:120px;font-family:inherit}';
// Linha de ferramentas acima do campo (demanda + assinatura), para não apertar a caixa de digitar
echo '#sendMessageForm{flex-wrap:wrap}';
echo '.wa-composer-tools{order:-1;width:100%;display:flex;gap:8px;align-items:center;justify-content:flex-end;flex-wrap:wrap}';
echo '.wa-composer-tools:empty{display:none}';
echo '.wa-composer-tools select{max-width:320px;min-width:0}';
echo '.whatsapp-send-btn{width:48px;height:48px;border-radius:50%;background:#00a884;border:none;cursor:pointer;display:flex;align-items:center;justify-content:center;color:#fff;transition:background .2s}';
echo '.whatsapp-send-btn:hover{background:#06cf9c}';
// Dropdown de respostas rápidas
echo '.quick-replies-dropdown{position:absolute;bottom:calc(100% + 8px);left:0;right:0;max-height:280px;overflow-y:auto;background:#fff;border:1px solid #d1d7db;border-radius:10px;box-shadow:0 4px 16px rgba(0,0,0,.15);z-index:1000}';
echo '.qr-item{padding:10px 14px;cursor:pointer;border-bottom:1px solid #f0f2f5;transition:background .1s}';
echo '.qr-item:last-child{border-bottom:none}';
echo '.qr-item:hover,.qr-item.qr-active{background:#f0f2f5}';
echo '.qr-item-title{font-size:13px;font-weight:700;color:#111b21;display:flex;align-items:center;gap:6px}';
echo '.qr-item-scope{font-size:10px;font-weight:600;padding:1px 6px;border-radius:8px;text-transform:uppercase}';
echo '.qr-scope-global{background:#d9fdd3;color:#027a48}';
echo '.qr-scope-individual{background:#e7f0fd;color:#1a56db}';
echo '.qr-item-content{font-size:12px;color:#667781;margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}';
echo '.qr-empty{padding:14px;text-align:center;color:#667781;font-size:13px}';
// Modal de gerenciamento de respostas rápidas
echo '.qr-modal-overlay{position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:10000;display:none;align-items:center;justify-content:center}';
echo '.qr-modal-overlay.show{display:flex}';
echo '.qr-modal{background:#fff;border-radius:14px;width:92%;max-width:640px;max-height:88vh;display:flex;flex-direction:column;box-shadow:0 20px 40px rgba(0,0,0,.2)}';
echo '.qr-modal-header{padding:18px 22px;border-bottom:1px solid #e9edef;display:flex;align-items:center;justify-content:space-between}';
echo '.qr-modal-body{padding:18px 22px;overflow-y:auto}';
echo '.qr-form-row{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:10px}';
echo '.qr-input{width:100%;padding:10px 12px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;font-family:inherit}';
echo '.qr-list-item{border:1px solid #e9edef;border-radius:10px;padding:12px;margin-bottom:8px}';
echo '.qr-btn{padding:8px 14px;border-radius:8px;border:none;cursor:pointer;font-weight:600;font-size:13px}';
echo '.qr-btn-primary{background:#00a884;color:#fff}';
echo '.qr-btn-secondary{background:#f0f2f5;color:#54656f}';
echo '.qr-btn-danger{background:#fde8e8;color:#c81e1e}';
echo '.whatsapp-send-btn:disabled{background:#d1d7db;cursor:not-allowed}';
echo '@keyframes spin{0%{transform:rotate(0deg)}100%{transform:rotate(360deg)}}';
echo '.whatsapp-empty{display:flex;flex-direction:column;align-items:center;justify-content:center;height:100%;color:#667781}';
echo '.whatsapp-empty svg{width:360px;height:360px;opacity:.6;margin-bottom:24px}';
echo '.whatsapp-empty h2{font-size:32px;font-weight:300;margin-bottom:16px}';
echo '.whatsapp-empty p{font-size:14px;line-height:1.5;text-align:center;max-width:480px}';
echo '.whatsapp-dropdown{position:absolute;top:100%;right:0;margin-top:4px;background:#fff;border-radius:8px;box-shadow:0 2px 8px rgba(0,0,0,.15);min-width:200px;z-index:9999;display:none}';
echo '.whatsapp-dropdown.show{display:block}';
echo '.whatsapp-dropdown-item{padding:12px 16px;font-size:14px;color:#3b4a54;cursor:pointer;transition:background .2s;display:flex;align-items:center;gap:12px}';
echo '.whatsapp-dropdown-item:hover{background:#f5f6f6}';
echo '.whatsapp-dropdown-item:first-child{border-radius:8px 8px 0 0}';
echo '.whatsapp-dropdown-item:last-child{border-radius:0 0 8px 8px}';
echo '.whatsapp-group-badge{display:inline-flex;align-items:center;gap:4px;padding:2px 8px;background:#e9edef;border-radius:12px;font-size:12px;color:#54656f;margin-left:8px}';
echo '.whatsapp-info-panel{width:340px;background:#fff;border-left:1px solid #d1d7db;display:flex;flex-direction:column;overflow-y:auto}';
echo '.whatsapp-info-header{padding:16px;background:#f0f2f5;border-bottom:1px solid #d1d7db;font-weight:600;font-size:16px;color:#111b21;display:flex;align-items:center;justify-content:space-between}';
echo '.whatsapp-info-section{padding:16px;border-bottom:1px solid #f0f2f5}';
echo '.whatsapp-info-label{font-size:12px;color:#667781;margin-bottom:8px;font-weight:600;text-transform:uppercase;letter-spacing:0.5px}';
echo '.whatsapp-info-value{font-size:14px;color:#111b21;margin-bottom:12px}';
echo '.whatsapp-info-section button{transition:all .2s}';
echo '.whatsapp-info-section button:hover{transform:translateY(-1px);box-shadow:0 2px 4px rgba(0,0,0,.1)}';
echo '.whatsapp-info-section select, .whatsapp-info-section textarea{font-family:inherit;font-size:14px}';
echo '.whatsapp-info-section select:focus, .whatsapp-info-section textarea:focus{outline:none;border-color:#00a884;box-shadow:0 0 0 2px rgba(0,168,132,.1)}';
echo '.whatsapp-info-avatar{width:120px;height:120px;border-radius:50%;background:#dfe5e7;display:flex;align-items:center;justify-content:center;font-size:48px;font-weight:600;color:#54656f;margin:0 auto 16px}';
echo '.contact-name-edit-btn{background:none;border:none;cursor:pointer;color:#8696a0;padding:4px;margin-left:4px;vertical-align:middle;border-radius:50%;transition:all .2s}';
echo '.contact-name-edit-btn:hover{background:#f0f2f5;color:#00a884}';
echo '.whatsapp-status-badge{display:inline-block;padding:4px 12px;border-radius:12px;font-size:12px;font-weight:600}';
echo '.whatsapp-status-badge.atendendo{background:#dcf8c6;color:#0a8754}';
echo '.whatsapp-status-badge.aguardando{background:#fff3cd;color:#856404}';
echo '.whatsapp-status-badge.resolvido{background:#d1d7db;color:#54656f}';
echo '.whatsapp-sync-btn{padding:10px 18px;background:hsl(var(--primary));color:#fff;border:none;border-radius:8px;font-size:14px;font-weight:600;cursor:pointer;display:flex;align-items:center;gap:8px;transition:background .2s}';
echo '.whatsapp-sync-btn:hover{background:hsl(var(--primary-dark))}';
echo '.whatsapp-sync-btn:disabled{background:#d1d7db;cursor:not-allowed}';
echo '@keyframes rotate{0%{transform:rotate(0deg)}100%{transform:rotate(360deg)}}';
echo '.rotating{animation:rotate 1s linear infinite}';
echo '.wa-mobile-back{display:none}';
// Tablet: lista + conversa lado a lado; detalhes abrem como gaveta à direita
echo '@media(min-width:761px) and (max-width:980px){'
    . '#waTopBar{flex-wrap:nowrap !important;overflow-x:auto;scrollbar-width:none}'
    . '#waTopBar h2{display:none}'
    . '#waTopBar>button,#waTopBar>a{flex:0 0 auto;white-space:nowrap}'
    . '.whatsapp-header{display:none}'
    . '.whatsapp-container{height:calc(100dvh - 140px - env(safe-area-inset-top))}'
    . '.whatsapp-sidebar{width:300px;flex:0 0 auto}'
    . '.whatsapp-main{min-width:0}'
    . '.whatsapp-info-panel{display:none}'
    . '.whatsapp-container.info-open-m .whatsapp-info-panel{display:flex;position:fixed;top:calc(56px + env(safe-area-inset-top));right:0;bottom:0;width:min(380px,90vw);z-index:9980;box-shadow:-10px 0 40px rgba(0,0,0,.2)}'
    . '.whatsapp-message-bubble{max-width:80%}'
    . '}';
// Celular: uma coluna por vez (lista OU conversa), detalhes por cima da conversa
echo '@media(max-width:760px){'
    . 'main.wrap{padding:calc(56px + env(safe-area-inset-top)) 0 0 !important}'
    . '#waTopBar{padding:8px 10px !important;gap:6px !important;flex-wrap:nowrap !important;overflow-x:auto;-webkit-overflow-scrolling:touch;scrollbar-width:none}'
    . '#waTopBar::-webkit-scrollbar{display:none}'
    . '#waTopBar h2{display:none}'
    . '#waTopBar>button,#waTopBar>a{padding:8px 12px !important;font-size:13px !important;flex:0 0 auto;white-space:nowrap;border-radius:18px !important;gap:6px !important}'
    . '#waTopBar svg{width:16px;height:16px}'
    . '.whatsapp-container{height:calc(100dvh - 108px - env(safe-area-inset-top));position:relative}'
    . '.whatsapp-container.has-chat{height:calc(100dvh - 56px - env(safe-area-inset-top))}'
    . '#waTopBar.wa-topbar-chat{display:none !important}'
    . '.whatsapp-sidebar{width:100%;border-right:0}'
    . '.whatsapp-main{display:none;min-width:0}'
    . '.whatsapp-container.has-chat .whatsapp-sidebar{display:none}'
    . '.whatsapp-container.has-chat .whatsapp-main{display:flex}'
    . '.whatsapp-header{display:none}'
    . '.whatsapp-tab{padding:12px 10px}'
    . '.whatsapp-chat-item{padding:10px 12px}'
    . '.whatsapp-chat-header{padding:6px 6px;position:relative;gap:4px}'
    . '.wa-source-tag{display:none}'
    . '.wa-mobile-back{display:flex;align-items:center;justify-content:center;width:36px;height:40px;color:#54656f;flex:0 0 auto;text-decoration:none;border-radius:50%}'
    . '.wa-mobile-back:active{background:#f0f2f5}'
    . '.whatsapp-chat-header-info{gap:8px;min-width:0;flex:1}'
    . '.whatsapp-chat-header-info .whatsapp-chat-avatar{width:38px;height:38px;font-size:14px}'
    . '.whatsapp-chat-header-info>div:last-child{min-width:0}'
    . '.whatsapp-chat-header-info>div:last-child>div{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}'
    . '.whatsapp-chat-header-actions{gap:0;flex:0 0 auto}'
    . '.whatsapp-action-btn{width:36px;height:40px}'
    . '.whatsapp-action-btn svg{width:21px;height:21px}'
    . '.whatsapp-messages{padding:12px 10px}'
    . '.whatsapp-message-bubble{max-width:85%}'
    . '.whatsapp-input-area{padding:8px;gap:6px;padding-bottom:calc(8px + env(safe-area-inset-bottom))}'
    . '.whatsapp-input{font-size:16px}'
    . '.whatsapp-send-btn{width:44px;height:44px;flex:0 0 auto}'
    // Composer em 2 linhas: [anexos + assinatura/demanda] e [campo + respostas rápidas + enviar]
    . '#sendMessageForm{gap:6px !important;align-items:center !important}'
    . '.wa-attach{order:-2;gap:0 !important}'
    . '.wa-attach .whatsapp-action-btn{width:38px;height:38px}'
    . '.wa-composer-tools{order:-1;width:auto;flex:1 1 auto;min-width:0;justify-content:flex-end}'
    . '.wa-composer-tools select{max-width:100%;flex:1 1 140px}'
    . '#sendMessageForm>div[style*="flex:1"]{flex:1 1 calc(100% - 100px) !important;min-width:0}'
    . '#chatMessageInput{background:#f0f2f5;border-radius:20px;padding:10px 14px;min-height:44px}'
    . '.whatsapp-info-panel{display:none}'
    . '.whatsapp-container.info-open-m .whatsapp-info-panel{display:flex;position:fixed;top:calc(56px + env(safe-area-inset-top));left:0;right:0;bottom:0;width:100%;z-index:9980;border-left:0;padding-bottom:env(safe-area-inset-bottom)}'
    . '.whatsapp-info-header{position:sticky;top:0;z-index:2}'
    . '.whatsapp-empty svg{width:200px;height:200px}'
    . '.whatsapp-empty h2{font-size:24px}'
    . '.whatsapp-dropdown{max-width:calc(100vw - 16px)}'
    . '.quick-replies-dropdown{max-height:45vh}'
    . '}';
echo '</style>';

// Exibir logs de debug no topo da página
if (!empty($debugLogs)) {
    echo '<div style="background:#fff3cd;border:2px solid #ffc107;padding:20px;margin:20px;border-radius:8px;font-family:monospace;font-size:12px;max-height:400px;overflow-y:auto">';
    echo '<h3 style="margin:0 0 10px;color:#856404">🔍 Debug de Ordenação</h3>';
    foreach ($debugLogs as $log) {
        echo '<div style="padding:2px 0;color:#856404">' . h($log) . '</div>';
    }
    echo '</div>';
}

echo '<div id="waTopBar"' . (!empty($selectedChat) ? ' class="wa-topbar-chat"' : '') . ' style="padding:12px 16px;background:#ffffff;border-bottom:1px solid #d1d7db;display:flex;gap:10px;align-items:center;flex-wrap:wrap">';
echo '<h2 style="margin:0;flex:1;font-size:18px;color:#111b21">Chat WhatsApp</h2>';
echo '<button onclick="syncWhatsAppGroups()" id="syncBtn" class="whatsapp-sync-btn">';
echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" id="syncIcon"><path d="M23 4v6h-6M1 20v-6h6M3.51 9a9 9 0 0114.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0020.49 15"/></svg>';
echo 'Sincronizar';
echo '</button>';
// Trazer o histórico dos últimos dias do WhatsApp (whatsapp_historico.php), sem desconectar
// Abre no WhatsApp da conversa aberta (senão o do filtro) e já com a conversa para conferir
$histQs = array_filter(['instance' => $chatInstance !== '' ? $chatInstance : $instanceFilter, 'chat' => (string)($selectedChat ?? '')], static fn($v) => $v !== '');
echo '<a href="/whatsapp_historico.php' . ($histQs ? '?' . h(http_build_query($histQs)) : '') . '" title="Traz para o chat as mensagens dos últimos dias do WhatsApp, sem desconectar" style="padding:10px 18px;background:#fff;color:#54656f;border:1px solid #d1d7db;border-radius:8px;font-size:14px;font-weight:600;cursor:pointer;display:flex;align-items:center;gap:8px;text-decoration:none;transition:all .2s">';
echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>';
echo 'Histórico';
echo '</a>';
echo '<button onclick="openNewChatModal()" style="padding:10px 18px;background:hsl(var(--primary));color:#fff;border:none;border-radius:8px;font-size:14px;font-weight:600;cursor:pointer;display:flex;align-items:center;gap:8px;transition:background .2s">';
echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/><line x1="12" y1="8" x2="12" y2="16"/><line x1="8" y1="12" x2="16" y2="12"/></svg>';
echo 'Nova Conversa';
echo '</button>';
echo '<button onclick="openCreateGroupModal()" style="padding:10px 18px;background:hsl(var(--primary));color:#fff;border:none;border-radius:8px;font-size:14px;font-weight:600;cursor:pointer;display:flex;align-items:center;gap:8px;transition:background .2s">';
echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75"/></svg>';
echo 'Criar Grupo';
echo '</button>';
echo '<a href="/chat_groups.php" style="padding:10px 18px;background:#fff;color:#54656f;border:1px solid #d1d7db;border-radius:8px;font-size:14px;font-weight:600;cursor:pointer;display:flex;align-items:center;gap:8px;text-decoration:none;transition:all .2s">';
echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75"/><line x1="12" y1="9" x2="12" y2="15"/><line x1="9" y1="12" x2="15" y2="12"/></svg>';
echo 'Gerenciar Grupos';
echo '</a>';
echo '<a href="/whatsapp_qrcode.php" style="padding:10px 18px;background:#fff;color:#54656f;border:1px solid #d1d7db;border-radius:8px;font-size:14px;font-weight:600;cursor:pointer;display:flex;align-items:center;gap:8px;text-decoration:none;transition:all .2s">';
echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>';
echo 'QR Code';
echo '</a>';
echo '</div>';

echo '<div class="whatsapp-container' . (!empty($selectedChat) ? ' has-chat' : '') . '" id="whatsappContainer">';
// Aplica já a preferência "painel de detalhes oculto" (evita o painel piscar)
echo '<script>try{if(localStorage.getItem("chatInfoPanelHidden")==="1"){document.getElementById("whatsappContainer").classList.add("info-hidden");}}catch(e){}</script>';

// Sidebar esquerda - Lista de conversas
echo '<div class="whatsapp-sidebar">';

// Header com avatar do usuário
echo '<div class="whatsapp-header">';
echo '<div class="whatsapp-chat-avatar">' . strtoupper(substr(auth_user()['name'] ?? 'U', 0, 1)) . '</div>';
echo '<div style="font-size:14px;color:#111b21;font-weight:500">' . h(auth_user()['name'] ?? 'Usuário') . '</div>';
echo '</div>';

// Busca
echo '<div class="whatsapp-search">';
echo '<form method="get" action="/chat_web.php">';
if (!empty($selectedChat)) {
    echo '<input type="hidden" name="chat" value="' . h($selectedChat) . '">';
}
if (!empty($chatType)) {
    echo '<input type="hidden" name="type" value="' . h($chatType) . '">';
}
// Preservar o filtro de WhatsApp ao pesquisar
if ($instanceFilter !== '') {
    echo '<input type="hidden" name="instance" value="' . h($instanceFilter) . '">';
}
// Preservar o filtro de atendente ao pesquisar
if ($attendantFilter > 0) {
    echo '<input type="hidden" name="attendant" value="' . (int)$attendantFilter . '">';
}
if ($chatType === 'contatos') {
    $contactQuery = isset($_GET['cq']) ? trim((string)$_GET['cq']) : '';
    $contactCat = isset($_GET['cat']) ? trim((string)$_GET['cat']) : 'profissional';
    echo '<input type="hidden" name="cat" value="' . h($contactCat) . '">';
    echo '<input type="text" name="cq" id="contactSearchInput" value="' . h($contactQuery) . '" placeholder="Pesquisar contatos" autocomplete="off">';
    echo '<script>';
    echo '(function(){var input=document.getElementById("contactSearchInput");if(!input||!input.form)return;var t;input.addEventListener("input",function(){clearTimeout(t);t=setTimeout(function(){input.form.submit();},350);});})();';
    echo '</script>';
} else {
    $searchPlaceholder = $chatType === 'lista_espera' ? 'Pesquisar captação (nº, paciente, nome)' : 'Pesquisar conversas';
    echo '<input type="text" name="q" value="' . h($searchQuery ?? '') . '" placeholder="' . h($searchPlaceholder) . '">';
}
echo '</form>';
echo '</div>';

// FILTRO POR WHATSAPP: dropdown para filtrar conversas por instância (número conectado)
if (!empty($availableInstances)) {
    // Preservar chat/type/q ao trocar de WhatsApp (montado em JS abaixo)
    echo '<div class="whatsapp-instance-filter">';
    echo '<select onchange="filterByInstance(this.value)" title="Filtrar por WhatsApp">';
    echo '<option value=""' . ($instanceFilter === '' ? ' selected' : '') . '>Todos WhatsApp</option>';
    foreach ($availableInstances as $inst) {
        $instName = (string)($inst['instance_name'] ?? '');
        if ($instName === '') {
            continue;
        }
        // Rótulo amigável: prioriza o apelido definido pelo admin (display_name),
        // depois nome dos usuários vinculados, depois o nome técnico da instância.
        $label = $instName;
        if (!empty($inst['display_name'])) {
            $label = (string)$inst['display_name'];
        } elseif (!empty($inst['linked_user_names'])) {
            $label = (string)$inst['linked_user_names'];
        } elseif (!empty($inst['user_name'])) {
            $label = (string)$inst['user_name'];
        }
        $connected = (string)($inst['connection_status'] ?? '') === 'connected';
        $statusDot = $connected ? '🟢 ' : '⚪ ';
        // Conexão real pelo monitor (watchdog): "conectado" sem eventos = suspeita de queda
        $instWd = wa_watchdog_get($instName);
        if ($instWd) {
            $statusDot = ['healthy' => '🟢 ', 'silent' => '🟠 ', 'awaiting_scan' => '🟡 '][$instWd['verdict']] ?? '⚪ ';
        }
        $selected = ($instanceFilter === $instName) ? ' selected' : '';
        echo '<option value="' . h($instName) . '"' . $selected . '>' . $statusDot . h($label) . '</option>';
    }
    echo '</select>';
    echo '</div>';
}

// FILTRO POR ATENDENTE: dropdown visível apenas para admin (útil quando vários
// atendentes compartilham o mesmo WhatsApp).
if ($isChatAdmin && !empty($chatAttendants)) {
    echo '<div class="whatsapp-instance-filter">';
    echo '<select onchange="filterByAttendant(this.value)" title="Filtrar por atendente">';
    echo '<option value="0"' . ($attendantFilter === 0 ? ' selected' : '') . '>Todos os atendentes</option>';
    foreach ($chatAttendants as $att) {
        $attId = (int)$att['id'];
        $attName = (string)$att['name'];
        $selected = ($attendantFilter === $attId) ? ' selected' : '';
        echo '<option value="' . $attId . '"' . $selected . '>' . h($attName) . '</option>';
    }
    echo '</select>';
    echo '</div>';
}

// Abas de navegação com ícones
echo '<div class="whatsapp-tabs">';
$tabs = [
    'atendendo' => ['label' => 'Em Captação', 'icon' => '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>'],
    'concluidos' => ['label' => 'Concluídos', 'icon' => '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>'],
    'lista_espera' => ['label' => 'Lista de Espera', 'icon' => '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>'],
    'grupos' => ['label' => 'Grupos', 'icon' => '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>'],
    'todos' => ['label' => 'Todos', 'icon' => '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>'],
    'contatos' => ['label' => 'Contatos', 'icon' => '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>']
];
$instanceQS = $instanceFilter !== '' ? '&instance=' . rawurlencode($instanceFilter) : '';
$attendantQS = $attendantFilter > 0 ? '&attendant=' . (int)$attendantFilter : '';
$searchQS = $searchQuery !== '' ? '&q=' . rawurlencode($searchQuery) : '';
foreach ($tabs as $tabKey => $tabData) {
    $activeClass = ($chatType === $tabKey) ? 'active' : '';
    // Trocar de aba mantém WhatsApp, atendente e busca
    $tabUrl = '/chat_web.php?type=' . $tabKey . $instanceQS . $attendantQS . $searchQS;
    echo '<div class="whatsapp-tab ' . $activeClass . '" onclick="window.location.href=' . h(json_encode($tabUrl, JSON_UNESCAPED_SLASHES)) . '" title="' . h($tabData['label']) . '">';
    echo $tabData['icon'];
    echo '</div>';
}
echo '</div>';

// Abas removidas temporariamente para simplificar

// Lista de conversas
// Modo list_only: descarta tudo que foi gerado até aqui e devolve só a lista
// (usado pela atualização automática da lista no navegador).
if ($chatListOnly) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    ob_start();
}
echo '<div class="whatsapp-chats" id="chatsList">';

// Se for aba de grupos, exibir grupos da tabela chat_groups
if ($chatType === 'grupos') {
    if (!empty($groups)) {
        foreach ($groups as $group) {
            $groupId = $group['id'] ?? '';
            $groupName = $group['name'] ?? 'Grupo sem nome';
            $groupPic = $group['profilePictureUrl'] ?? '';
            $isActive = ($groupId === $selectedChat) ? ' active' : '';
            
            $groupLinkParams = array_merge($chatFilterParams, ['type' => 'grupos']);
            if ($specialtyFilter !== '') {
                $groupLinkParams['specialty'] = $specialtyFilter;
            }
            if ($regionFilter !== '') {
                $groupLinkParams['region'] = $regionFilter;
            }
            echo '<a href="' . h('/chat_web.php?chat=' . urlencode($groupId) . '&' . http_build_query($groupLinkParams, '', '&', PHP_QUERY_RFC3986)) . '" class="whatsapp-chat-item' . $isActive . '">';
            if (!empty($groupPic)) {
                echo '<div class="whatsapp-chat-avatar" style="background-image:url(' . h($groupPic) . ');background-size:cover;background-position:center"></div>';
            } else {
                echo '<div class="whatsapp-chat-avatar" style="background:#00a884;color:#fff">';
                echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75"/></svg>';
                echo '</div>';
            }
            echo '<div class="whatsapp-chat-info">';
            echo '<div class="whatsapp-chat-name">' . h($groupName) . '</div>';
            if (!empty($group['specialty']) || !empty($group['region'])) {
                echo '<div class="whatsapp-chat-preview" style="font-size:12px;color:#667781">';
                if (!empty($group['specialty'])) echo h($group['specialty']);
                if (!empty($group['specialty']) && !empty($group['region'])) echo ' • ';
                if (!empty($group['region'])) echo h($group['region']);
                echo '</div>';
            }
            echo '</div>';
            echo '</a>';
        }
    } else {
        echo '<div style="padding:40px 20px;text-align:center;color:#667781">';
        echo '<svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="margin:0 auto 16px;opacity:0.3"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75"/></svg>';
        echo '<p style="margin:0;font-weight:600">Nenhum grupo encontrado</p>';
        echo '<p style="margin:8px 0 0;font-size:13px">Crie um grupo para começar</p>';
        echo '</div>';
    }
} elseif ($chatType === 'lista_espera') {
    // Aba Lista de Espera: profissionais que reagiram mas ainda não foram selecionados.
    // Ordem: reação mais recente primeiro (antes era pelo número do card, com limite
    // fixo de 100, e as reações novas de cards mais antigos não apareciam).
    // A busca ("Pesquisar captação") procura no nº do card, título/paciente,
    // especialidade, grupo, nome e telefone de quem reagiu.
    $waitStep = 200;
    $waitLimit = isset($_GET['wl']) ? (int)$_GET['wl'] : $waitStep;
    $waitLimit = max($waitStep, min(5000, $waitLimit));
    // Card já fechado (admitido, concluído ou cancelado) sai da lista.
    $waitWhere = "dip.status = 'interested' AND d.status NOT IN ('admitido','concluido','cancelado')";
    $waitParams = [];
    $waitQ = trim((string)($searchQuery ?? ''));
    if ($waitQ !== '') {
        $waitLike = '%' . $waitQ . '%';
        $waitDigits = preg_replace('/\D+/', '', $waitQ);
        $waitWhere .= ' AND (d.title LIKE :wq1 OR d.specialty LIKE :wq2 OR wg.name LIKE :wq3 OR dip.push_name LIKE :wq4 OR dip.phone LIKE :wq5';
        $waitParams = ['wq1' => $waitLike, 'wq2' => $waitLike, 'wq3' => $waitLike, 'wq4' => $waitLike, 'wq5' => $waitLike];
        if ($waitDigits !== '' && strlen($waitDigits) <= 9) {
            // "#20759" ou "20759": número do card
            $waitWhere .= ' OR d.id = :wqid';
            $waitParams['wqid'] = (int)$waitDigits;
        }
        $waitWhere .= ')';
    }
    $waitTotal = 0;
    try {
        $stmtWaitCount = db()->prepare("
            SELECT COUNT(*)
            FROM demand_interested_professionals dip
            INNER JOIN demands d ON d.id = dip.demand_id
            LEFT JOIN demand_dispatch_logs dl ON dl.id = dip.dispatch_log_id
            LEFT JOIN whatsapp_groups wg ON wg.id = dl.group_id
            WHERE $waitWhere
        ");
        $stmtWaitCount->execute($waitParams);
        $waitTotal = (int)$stmtWaitCount->fetchColumn();

        // WhatsApp que enviou a captação: o do disparo; disparos antigos (sem a coluna
        // preenchida) usam o WhatsApp registrado no grupo.
        $dispatchInstSql = demand_dispatch_ensure_log_instance_column()
            ? "COALESCE(NULLIF(dl.instance_name, ''), wg.instance_name)" : 'wg.instance_name';
        $stmtWait = db()->prepare("
            SELECT dip.*, d.title as demand_title, d.id as demand_id, d.specialty,
                   dl.id as dispatch_id, wg.name as group_name, $dispatchInstSql AS dispatch_instance
            FROM demand_interested_professionals dip
            INNER JOIN demands d ON d.id = dip.demand_id
            LEFT JOIN demand_dispatch_logs dl ON dl.id = dip.dispatch_log_id
            LEFT JOIN whatsapp_groups wg ON wg.id = dl.group_id
            WHERE $waitWhere
            ORDER BY dip.reacted_at DESC, dip.id DESC
            LIMIT $waitLimit
        ");
        $stmtWait->execute($waitParams);
        $waitingPros = $stmtWait->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log('[CHAT] Lista de espera: ' . $e->getMessage());
        $waitingPros = [];
    }

    if (!empty($waitingPros)) {
        echo '<div style="padding:6px 16px;font-size:12px;color:#667781;border-bottom:1px solid #e5e7eb">'
            . ($waitQ !== '' ? 'Resultado para "' . h($waitQ) . '": ' : '')
            . 'mostrando ' . count($waitingPros) . ' de ' . $waitTotal . ' reação(ões), mais recentes primeiro</div>';
    }

    if (!empty($waitingPros)) {
        // Agrupar por grupo primeiro, depois por demanda
        $byGroup = [];
        foreach ($waitingPros as $wp) {
            // Captação da API oficial vai direto no privado (disparo sem grupo)
            $groupKey = $wp['group_name'] ?? (!empty($wp['dispatch_id']) ? 'Enviada direto no privado (API oficial)' : 'Sem grupo');
            $demandKey = $wp['demand_id'];
            $byGroup[$groupKey][$demandKey][] = $wp;
        }
        
        foreach ($byGroup as $groupName => $demands) {
            // Header do grupo
            echo '<div style="padding:8px 16px;background:#e8f5e9;border-bottom:1px solid #c8e6c9;position:sticky;top:0;z-index:2">';
            echo '<div style="font-size:12px;font-weight:700;color:#2e7d32">👥 ' . h($groupName) . '</div>';
            echo '</div>';
            
            foreach ($demands as $demandId => $pros) {
                $demandTitle = $pros[0]['demand_title'] ?? "Captação #$demandId";
                $specialty = $pros[0]['specialty'] ?? '';
                
                // Sub-header da demanda
                echo '<div style="padding:6px 16px 6px 28px;background:#f9fafb;border-bottom:1px solid #e5e7eb">';
                echo '<div style="font-size:11px;font-weight:600;color:#667781">📋 ' . h($demandTitle) . '</div>';
                echo '</div>';
                
                foreach ($pros as $pro) {
                    $proName = $pro['push_name'] ?? $pro['phone'] ?? '?';
                    $proEmoji = $pro['emoji'] ?? '👤';
                    $proDate = !empty($pro['reacted_at']) ? date('d/m H:i', strtotime($pro['reacted_at'])) : '';
                    
                    // Construir JID real do profissional
                    $proPhone = preg_replace('/\D+/', '', (string)($pro['phone'] ?? ''));
                    // Se é LID (não numérico puro ou muito longo), buscar número real pelo user_id ou push_name
                    if (strlen($proPhone) > 13 || !preg_match('/^\d+$/', $proPhone)) {
                        $proPhone = '';
                        if (!empty($pro['user_id'])) {
                            $stmtPhone = db()->prepare("SELECT phone FROM users WHERE id = ? LIMIT 1");
                            $stmtPhone->execute([$pro['user_id']]);
                            $realPhone = $stmtPhone->fetchColumn();
                            if ($realPhone) $proPhone = preg_replace('/\D+/', '', (string)$realPhone);
                        }
                        if ($proPhone === '' && !empty($pro['push_name'])) {
                            $stmtPhone = db()->prepare("SELECT phone FROM users WHERE name LIKE ? AND phone IS NOT NULL LIMIT 1");
                            $stmtPhone->execute(['%' . $pro['push_name'] . '%']);
                            $realPhone = $stmtPhone->fetchColumn();
                            if ($realPhone) $proPhone = preg_replace('/\D+/', '', (string)$realPhone);
                        }
                    }
                    if (strlen($proPhone) === 10 || strlen($proPhone) === 11) {
                        $proPhone = '55' . $proPhone;
                    }
                    $proJid = $proPhone !== '' ? $proPhone . '@s.whatsapp.net' : '';
                    // Fallback: usar phone_jid original se não conseguiu resolver
                    if ($proJid === '' && !empty($pro['phone_jid'])) {
                        $rawJid = (string)$pro['phone_jid'];
                        // Se tem @s.whatsapp.net, usar direto
                        if (strpos($rawJid, '@s.whatsapp.net') !== false) {
                            $proJid = $rawJid;
                        } elseif (preg_match('/^\d{10,13}$/', preg_replace('/\D+/', '', $rawJid))) {
                            $proJid = preg_replace('/\D+/', '', $rawJid) . '@s.whatsapp.net';
                        }
                    }
                    // Fallback 2: usar o campo phone direto (pode ser o JID completo)
                    if ($proJid === '' && !empty($pro['phone'])) {
                        $rawPhone = (string)$pro['phone'];
                        if (strpos($rawPhone, '@s.whatsapp.net') !== false) {
                            $proJid = $rawPhone;
                        } elseif (strpos($rawPhone, '@lid') !== false) {
                            // LID não funciona para chat direto — tentar participantAlt
                            $proJid = '';
                        }
                    }
                    // Abre a conversa pelo WhatsApp que enviou a captação (se for um dos do usuário)
                    $proInst = (string)($pro['dispatch_instance'] ?? '');
                    $proCiQS = ($proInst !== '' && in_array($proInst, $userInstanceNames, true)) ? '&ci=' . rawurlencode($proInst) : '';
                    $linkHref = $proJid !== '' ? '/chat_web.php?chat=' . urlencode($proJid) . '&type=all' . $instanceQS . $attendantQS . $proCiQS : '#';
                    
                    echo '<a href="' . h($linkHref) . '" class="whatsapp-chat-item">';
                    echo '<div class="whatsapp-chat-avatar" style="background:#e8f5e9;color:#2e7d32;font-size:18px;display:flex;align-items:center;justify-content:center">' . $proEmoji . '</div>';
                    echo '<div class="whatsapp-chat-info">';
                    echo '<div class="whatsapp-chat-name">' . h($proName) . '</div>';
                    echo '<div class="whatsapp-chat-preview" style="font-size:12px;color:#667781">Reagiu em ' . h($proDate) . '</div>';
                    if ($proInst !== '') {
                        echo '<div class="whatsapp-chat-instance">📱 ' . h($instanceLabels[$proInst] ?? $proInst) . ($proCiQS === '' ? ' (não é um WhatsApp seu)' : '') . '</div>';
                    }
                    echo '</div>';
                    echo '</a>';
                }
            }
        }
        if ($waitTotal > count($waitingPros)) {
            $moreUrl = '/chat_web.php?type=lista_espera' . $instanceQS . $attendantQS . $searchQS . '&wl=' . ($waitLimit + $waitStep);
            echo '<div style="padding:12px 16px;text-align:center">';
            echo '<a href="' . h($moreUrl) . '" style="display:inline-block;padding:8px 16px;border:1px solid #d1d7db;border-radius:18px;font-size:13px;font-weight:600;color:#00a884;text-decoration:none">Mostrar mais (' . ($waitTotal - count($waitingPros)) . ' restantes)</a>';
            echo '</div>';
        }
    } elseif ($waitQ !== '') {
        echo '<div style="padding:40px 20px;text-align:center;color:#667781">';
        echo '<p style="margin:0;font-weight:600">Nada encontrado para "' . h($waitQ) . '"</p>';
        echo '<p style="margin:8px 0 0;font-size:13px">Pesquise pelo nº do card, paciente, especialidade, grupo ou nome de quem reagiu</p>';
        echo '</div>';
    } else {
        echo '<div style="padding:40px 20px;text-align:center;color:#667781">';
        echo '<svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="margin:0 auto 16px;opacity:0.3"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>';
        echo '<p style="margin:0;font-weight:600">Nenhum profissional na lista de espera</p>';
        echo '<p style="margin:8px 0 0;font-size:13px">Quando profissionais reagirem às captações nos grupos, aparecerão aqui</p>';
        echo '</div>';
    }
} elseif ($chatType === 'contatos') {
    require_once __DIR__ . '/app/imported_contacts_helper.php';
    try {
        $seed = imported_contacts_seed_bundled(false);
    } catch (Throwable $e) {
        error_log('[IMPORTED_CONTACTS] seed: ' . $e->getMessage());
        $seed = ['ran' => false];
    }
    $contactLabels = imported_contacts_categories();
    $contactCat = isset($_GET['cat']) && isset($contactLabels[$_GET['cat']]) ? (string)$_GET['cat'] : 'profissional';
    $contactQuery = isset($_GET['cq']) ? trim((string)$_GET['cq']) : '';
    $contactPage = max(1, (int)($_GET['pg'] ?? 1));
    $contactPerPage = 40;
    $contactOffset = ($contactPage - 1) * $contactPerPage;
    $contactCounts = imported_contacts_counts();

    $cw = [];
    $cp = [];
    if ($contactCat === 'operadora') {
        $cw[] = "category IN ('operadora','cliente')";
    } else {
        $cw[] = 'category = :cat';
        $cp['cat'] = $contactCat;
    }
    if ($contactQuery !== '') {
        $like = '%' . $contactQuery . '%';
        $cw[] = '(name LIKE :q_name OR phone LIKE :q_phone OR phone_raw LIKE :q_raw)';
        $cp['q_name'] = $like;
        $cp['q_phone'] = $like;
        $cp['q_raw'] = $like;
    }
    $cWhere = 'WHERE ' . implode(' AND ', $cw);
    $cCountStmt = db()->prepare("SELECT COUNT(*) FROM imported_contacts $cWhere");
    $cCountStmt->execute($cp);
    $contactTotal = (int)$cCountStmt->fetchColumn();
    $contactPages = max(1, (int)ceil($contactTotal / $contactPerPage));
    if ($contactPage > $contactPages) {
        $contactPage = $contactPages;
        $contactOffset = ($contactPage - 1) * $contactPerPage;
    }
    $cStmt = db()->prepare("SELECT id, name, phone, notes, category FROM imported_contacts $cWhere ORDER BY name ASC LIMIT $contactPerPage OFFSET $contactOffset");
    $cStmt->execute($cp);
    $contactRows = $cStmt->fetchAll(PDO::FETCH_ASSOC);

    echo '<div style="display:flex;gap:6px;padding:8px 10px;overflow-x:auto;border-bottom:1px solid #f0f2f5">';
    foreach ($contactLabels as $key => $label) {
        $on = $contactCat === $key;
        $chip = $on ? 'background:#00a884;color:#fff' : 'background:#f0f2f5;color:#54656f';
        $href = '/chat_web.php?type=contatos&cat=' . urlencode($key) . ($contactQuery !== '' ? '&cq=' . urlencode($contactQuery) : '') . $instanceQS . $attendantQS;
        echo '<a href="' . h($href) . '" style="flex:0 0 auto;padding:6px 10px;border-radius:999px;font-size:12px;font-weight:700;text-decoration:none;' . $chip . '">' . h($label) . ' ' . (int)$contactCounts[$key] . '</a>';
    }
    echo '</div>';
    if (!empty($seed['ran'])) {
        echo '<div style="margin:8px 12px;padding:8px 10px;background:#e7f8f4;border-radius:8px;font-size:12px;color:#027a48">Agenda importada e separada nos grupos acima.</div>';
    }

    if (count($contactRows) === 0) {
        echo '<div style="padding:40px 20px;text-align:center;color:#667781">';
        if ($contactQuery !== '') {
            echo '<p style="margin:0;font-weight:600">Nenhum contato encontrado</p>';
            echo '<p style="margin:8px 0 0;font-size:13px">Nada com "' . h($contactQuery) . '" em ' . h($contactLabels[$contactCat] ?? 'este grupo') . '.</p>';
        } else {
            echo '<p style="margin:0;font-weight:600">Nenhum contato neste grupo</p>';
            echo '<p style="margin:8px 0 0;font-size:13px"><a href="/contacts_import.php" style="color:#00a884">Importar agenda</a></p>';
        }
        echo '</div>';
    } else {
        foreach ($contactRows as $ic) {
            $icPhone = (string)($ic['phone'] ?? '');
            $icName = (string)$ic['name'];
            $inactive = (string)($ic['notes'] ?? '') === 'nao_atende';
            echo '<div class="whatsapp-chat-item" style="cursor:default;align-items:center">';
            echo '<div class="whatsapp-chat-avatar">' . h(strtoupper(mb_substr($icName, 0, 1))) . '</div>';
            echo '<div class="whatsapp-chat-info">';
            echo '<div class="whatsapp-chat-name">' . h($icName) . '</div>';
            echo '<div class="whatsapp-chat-preview">' . h($icPhone !== '' ? imported_contacts_format_phone($icPhone) : '');
            if ($inactive) {
                echo ' · Não atende';
            }
            echo '</div>';
            echo '</div>';
            echo '<div style="flex-shrink:0">';
            if ($icPhone !== '') {
                echo '<a href="/chat_open_imported_contact.php?id=' . (int)$ic['id'] . '" style="padding:6px 10px;background:#00a884;color:#fff;border-radius:8px;font-size:12px;font-weight:700;text-decoration:none;text-align:center">Abrir</a>';
            }
            echo '</div>';
            echo '</div>';
        }
        if ($contactPages > 1) {
            echo '<div style="display:flex;justify-content:space-between;gap:8px;padding:10px 12px">';
            $pageBase = '/chat_web.php?type=contatos&cat=' . urlencode($contactCat) . ($contactQuery !== '' ? '&cq=' . urlencode($contactQuery) : '') . $instanceQS . $attendantQS;
            if ($contactPage > 1) {
                echo '<a href="' . h($pageBase . '&pg=' . ($contactPage - 1)) . '" style="font-size:13px;color:#00a884;font-weight:700;text-decoration:none">Anterior</a>';
            } else {
                echo '<span></span>';
            }
            echo '<span style="font-size:12px;color:#667781">' . $contactPage . ' / ' . $contactPages . '</span>';
            if ($contactPage < $contactPages) {
                echo '<a href="' . h($pageBase . '&pg=' . ($contactPage + 1)) . '" style="font-size:13px;color:#00a884;font-weight:700;text-decoration:none">Próxima</a>';
            }
            echo '</div>';
        }
    }
} else {
    // Exibir chats normais
    if (!empty($chats)) {
        foreach ($chats as $chat) {
            $chatId = $chat['id'] ?? '';
            $chatName = $chat['name'] ?? $chatId;
            $isGroup = strpos($chatId, '@g.us') !== false;
            $itemInstance = (string)($chat['chatInstance'] ?? '');
            $isActive = ($selectedChat === $chatId && ($itemInstance === '' || $chatInstance === '' || $itemInstance === $chatInstance)) ? ' active' : '';
            $lastMsg = $chat['lastMsgText'] ?? '';
            $lastMsgType = $chat['lastMsgType'] ?? 'text';
            $unreadCount = (int)($chat['unreadCount'] ?? 0);
            
            // Formatar preview baseado no tipo de mensagem
            // Se for mídia E não tiver texto (ou texto for placeholder), usar ícone
            if ($lastMsgType === 'audio' && (empty($lastMsg) || $lastMsg === '[Áudio]')) {
                $lastMsg = '🎤 Áudio';
            } elseif ($lastMsgType === 'image' && (empty($lastMsg) || $lastMsg === '[Imagem]')) {
                $lastMsg = '📷 Imagem';
            } elseif ($lastMsgType === 'video' && (empty($lastMsg) || $lastMsg === '[Vídeo]')) {
                $lastMsg = '🎥 Vídeo';
            } elseif ($lastMsgType === 'document' && (empty($lastMsg) || $lastMsg === '[Documento]')) {
                $lastMsg = '📄 Documento';
            }
            // Se tiver texto real (caption ou mensagem de texto), manter o texto
            // Não fazer nada, $lastMsg já tem o texto correto
            
            // Hoje: hora; ontem: "Ontem"; antes: data (as conversas antigas não parecem de hoje)
            $lastTs = (int)($chat['lastMsgTimestamp'] ?? 0);
            $lastTime = '';
            if ($lastTs > 0) {
                if (date('Y-m-d', $lastTs) === date('Y-m-d')) {
                    $lastTime = date('H:i', $lastTs);
                } elseif (date('Y-m-d', $lastTs) === date('Y-m-d', strtotime('-1 day'))) {
                    $lastTime = 'Ontem';
                } else {
                    $lastTime = date('Y', $lastTs) === date('Y') ? date('d/m', $lastTs) : date('d/m/y', $lastTs);
                }
            }
            
            $initials = strtoupper(substr($chatName, 0, 2));
            $profilePic = $chat['profilePictureUrl'] ?? '';
            
            $itemUrl = '/chat_web.php?chat=' . urlencode($chatId) . $chatFilterQS
                . ($itemInstance !== '' && $instanceFilter === '' ? '&ci=' . rawurlencode($itemInstance) : '');
            echo '<a href="' . h($itemUrl) . '" class="whatsapp-chat-item' . $isActive . '" data-chat="' . h($chatId) . '" data-ci="' . h($itemInstance) . '">';
            if (!empty($profilePic)) {
                echo '<div class="whatsapp-chat-avatar" style="background-image:url(' . h($profilePic) . ');background-size:cover;background-position:center"></div>';
            } else {
                echo '<div class="whatsapp-chat-avatar">' . h($initials) . '</div>';
            }
            echo '<div class="whatsapp-chat-info">';
            echo '<div class="whatsapp-chat-name">' . h($chatName);
            if ($isGroup) {
                echo '<span class="whatsapp-group-badge">';
                echo '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75"/></svg>';
                echo 'Grupo';
                echo '</span>';
            }
            echo '</div>';
            echo '<div class="whatsapp-chat-preview">' . h(mb_strimwidth($lastMsg, 0, 50, '...')) . '</div>';
            // Qual WhatsApp (só quando o usuário tem mais de um e a lista não está filtrada)
            if ($itemInstance !== '' && $instanceFilter === '' && count($userInstanceNames) > 1) {
                echo '<div class="whatsapp-chat-instance">📱 ' . h($instanceLabels[$itemInstance] ?? $itemInstance) . '</div>';
            }
            echo '</div>';
            echo '<div class="whatsapp-chat-meta">';
            echo h($lastTime);
            if ($unreadCount > 0) {
                echo '<div class="whatsapp-unread-badge">' . h((string)$unreadCount) . '</div>';
            }
            echo '</div>';
            echo '</a>';
        }
        // Rolagem infinita: ao chegar aqui, o navegador pede mais conversas (chat_web_functions.js)
        if ($chatsHasMore) {
            echo '<div class="chat-list-more" id="chatListMore" data-limit="' . (int)$chatListLimit . '"><span class="chat-list-spinner"></span>Carregando conversas mais antigas…</div>';
        } elseif (count($chats) > 10) {
            echo '<div class="chat-list-end" data-limit="' . (int)$chatListLimit . '">Não há conversas mais antigas</div>';
        }
    } else {
        echo '<div style="padding:40px 20px;text-align:center;color:#667781">';
        echo '<p>Nenhuma conversa encontrada.</p>';
        if (empty($baseUrl) || empty($apiKey)) {
            echo '<p style="margin-top:12px;font-size:13px">Configure as credenciais da API do WhatsApp em Configurações.</p>';
        }
        echo '</div>';
    }
}
echo '</div>';

if ($chatListOnly) {
    $chatListHtml = (string)ob_get_clean();
    echo $chatListHtml;
    exit;
}

echo '</div>';

// Área principal - Chat
echo '<div class="whatsapp-main">';

if (empty($selectedChat)) {
    // Tela vazia quando nenhum chat selecionado
    echo '<div class="whatsapp-empty">';
    echo '<svg viewBox="0 0 303 172"><path fill="#DFE5E7" d="M170.5 0c-20.8 0-37.7 16.9-37.7 37.7 0 8.2 2.6 15.8 7 22l-7 25.9 26.6-7c6 4.1 13.3 6.5 21.1 6.5 20.8 0 37.7-16.9 37.7-37.7S191.3 0 170.5 0zm0 67.5c-16.4 0-29.8-13.4-29.8-29.8s13.4-29.8 29.8-29.8 29.8 13.4 29.8 29.8-13.4 29.8-29.8 29.8z"/><path fill="#DFE5E7" d="M87.2 117.5c-20.8 0-37.7 16.9-37.7 37.7 0 8.2 2.6 15.8 7 22l-7 25.9 26.6-7c6 4.1 13.3 6.5 21.1 6.5 20.8 0 37.7-16.9 37.7-37.7s-16.9-37.4-37.7-37.4zm0 67.5c-16.4 0-29.8-13.4-29.8-29.8s13.4-29.8 29.8-29.8 29.8 13.4 29.8 29.8-13.4 29.8-29.8 29.8z"/></svg>';
    echo '<h2>WhatsApp Web</h2>';
    echo '<p>Envie e receba mensagens sem manter seu celular conectado.<br>Use o WhatsApp em até 4 dispositivos vinculados e 1 celular ao mesmo tempo.</p>';
    echo '</div>';
} else {
    $chatName = $selectedChatData['name'] ?? $selectedChat;
    $isGroup = strpos($selectedChat, '@g.us') !== false;
    $profilePic = $selectedChatData['profilePictureUrl'] ?? '';

    // Para GRUPOS: resolver o nome pela tabela chat_groups (grupo não tem telefone,
    // então a busca por contato/usuário abaixo não funciona).
    // Nome "não resolvido" = o próprio JID, só números (ex.: "120363414027918396",
    // como a conversa do grupo fica gravada quando chega antes do cadastro) ou vazio.
    $grpUnresolved = static fn(string $n): bool => $n === '' || $n === $selectedChat
        || (bool)preg_match('/^[\d\-]+(@\S*)?$/', $n);
    if ($isGroup && $grpUnresolved((string)$chatName)) {
        try {
            $stmtGrpName = db()->prepare("SELECT group_name, group_picture_url FROM chat_groups WHERE group_jid = ? LIMIT 1");
            $stmtGrpName->execute([$selectedChat]);
            $grpNameRow = $stmtGrpName->fetch(PDO::FETCH_ASSOC);
            if ($grpNameRow && !empty($grpNameRow['group_name'])) {
                $chatName = (string)$grpNameRow['group_name'];
                if (empty($profilePic) && !empty($grpNameRow['group_picture_url'])) {
                    $profilePic = (string)$grpNameRow['group_picture_url'];
                }
            }
        } catch (Exception $e) {}
        // Fallback: nome do grupo salvo em whatsapp_groups (criado na captação)
        if ($grpUnresolved((string)$chatName)) {
            try {
                $stmtWg = db()->prepare("SELECT name FROM whatsapp_groups WHERE evolution_group_jid = ? LIMIT 1");
                $stmtWg->execute([$selectedChat]);
                $wgRow = $stmtWg->fetch(PDO::FETCH_ASSOC);
                if ($wgRow && !empty($wgRow['name'])) {
                    $chatName = (string)$wgRow['name'];
                }
            } catch (Exception $e) {}
        }
    }

    // Se chatName ainda é o JID bruto (número@s.whatsapp.net), tentar buscar nome real
    if (!$isGroup && ($chatName === $selectedChat || preg_match('/^\d+@/', $chatName))) {
        // Buscar na tabela de contatos
        try {
            $stmtName = db()->prepare("SELECT contact_name, profile_picture_url FROM chat_contacts WHERE remote_jid = ?");
            $stmtName->execute([$selectedChat]);
            $contactData = $stmtName->fetch(PDO::FETCH_ASSOC);
            if ($contactData) {
                $contactRealName = $contactData['contact_name'] ?? '';
                $cleanJid = str_replace(['@s.whatsapp.net', '@g.us', '@lid'], '', $selectedChat);
                // Só usar se não é apenas o número
                if (!empty($contactRealName) && $contactRealName !== $cleanJid) {
                    $chatName = $contactRealName;
                }
                if (empty($profilePic) && !empty($contactData['profile_picture_url'])) {
                    $profilePic = $contactData['profile_picture_url'];
                }
            }
        } catch (Exception $e) {}
        
        // Fallback: buscar na tabela users
        if ($chatName === $selectedChat || preg_match('/^\d+@/', $chatName)) {
            $cleanNum = str_replace(['@s.whatsapp.net', '@g.us', '@lid'], '', $selectedChat);
            try {
                $stmtUser = db()->prepare("SELECT name FROM users WHERE phone LIKE ? OR phone = ? LIMIT 1");
                $phoneLike = '%' . substr($cleanNum, -8) . '%';
                $stmtUser->execute([$phoneLike, $cleanNum]);
                $userRow = $stmtUser->fetch(PDO::FETCH_ASSOC);
                if ($userRow && !empty($userRow['name'])) {
                    $chatName = $userRow['name'];
                }
            } catch (Exception $e) {}
        }
        
        // Último fallback: mostrar só o número limpo
        if ($chatName === $selectedChat) {
            $chatName = str_replace(['@s.whatsapp.net', '@g.us', '@lid'], '', $selectedChat);
        }
    }

    // Cabeçalho do chat
    echo '<div class="whatsapp-chat-header">';
    echo '<div class="whatsapp-chat-header-info">';
    // Indicador de fonte de dados
    echo '<div class="wa-source-tag" style="position:absolute;top:4px;right:4px;font-size:9px;color:#00a884;background:#e7f8f4;padding:2px 6px;border-radius:4px;font-weight:600">WHATSAPP</div>';
    // Voltar para a lista de conversas (só aparece no celular, onde a tela mostra uma coisa por vez)
    $backParams = [];
    if (!empty($chatType)) { $backParams['type'] = (string)$chatType; }
    if ($instanceFilter !== '') { $backParams['instance'] = (string)$instanceFilter; }
    if ($attendantFilter > 0) { $backParams['attendant'] = (int)$attendantFilter; }
    $backHref = '/chat_web.php' . ($backParams ? ('?' . http_build_query($backParams)) : '');
    echo '<a class="wa-mobile-back" href="' . h($backHref) . '" aria-label="Voltar para as conversas" title="Voltar"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 18l-6-6 6-6"/></svg></a>';
    $initials = strtoupper(substr($chatName, 0, 2));
    if (!empty($profilePic)) {
        echo '<div class="whatsapp-chat-avatar" style="background-image:url(' . h($profilePic) . ');background-size:cover;background-position:center"></div>';
    } else {
        echo '<div class="whatsapp-chat-avatar">' . h($initials) . '</div>';
    }
    echo '<div>';
    echo '<div style="font-weight:600;font-size:16px;color:#111b21">' . h($chatName) . '</div>';
    if ($isGroup) {
        $participantLabel = !empty($selectedChatData['region']) ? h($selectedChatData['region']) : 'Grupo';
        if (!empty($selectedChatData['specialty'])) {
            $participantLabel = h($selectedChatData['specialty']) . ' · ' . $participantLabel;
        }
        echo '<div style="font-size:13px;color:#667781">' . $participantLabel . '</div>';
    } elseif ($chatInstance !== '' && count($userInstanceNames) > 1) {
        // Qual WhatsApp desta conversa (o mesmo contato pode falar com outro número seu)
        echo '<div style="font-size:13px;color:#00a884">📱 ' . h($instanceLabels[$chatInstance] ?? $chatInstance) . '</div>';
    } else {
        echo '<div style="font-size:13px;color:#667781">online</div>';
    }
    echo '</div>';
    echo '</div>';
    echo '<div class="whatsapp-chat-header-actions">';
    // Mostrar / ocultar o painel de detalhes (direita). A escolha fica salva no navegador.
    echo '<button class="whatsapp-action-btn" id="toggleInfoPanelBtn" onclick="toggleInfoPanel()" title="Mostrar/ocultar detalhes">';
    echo '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><line x1="15" y1="3" x2="15" y2="21"/></svg>';
    echo '</button>';
    // Botão Concluir / Reabrir conversa (não exibir para grupos)
    if (!$isGroup) {
        // Obter status atual do contato selecionado
        $headerStatus = 'aguardando';
        foreach ($chats as $chatItem) {
            if (($chatItem['id'] ?? '') === $selectedChat) {
                $headerStatus = $chatItem['status'] ?? 'aguardando';
                break;
            }
        }
        if ($headerStatus === 'resolvido') {
            // Já concluída: botão para reabrir
            echo '<button class="whatsapp-action-btn" onclick="reopenConversation()" title="Reabrir conversa" style="color:#f0ad4e">';
            echo '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/></svg>';
            echo '</button>';
        } else {
            // Ativa: botão para concluir
            echo '<button class="whatsapp-action-btn" onclick="concludeConversation()" title="Concluir conversa" style="color:#00a884">';
            echo '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>';
            echo '</button>';
        }
    }
    
    echo '<button class="whatsapp-action-btn" onclick="searchInChat()">';
    echo '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>';
    echo '</button>';
    if ($isGroup) {
        echo '<button class="whatsapp-action-btn" onclick="window.location.href=\'/chat_manage_group.php?id=' . urlencode($selectedChat) . '\'">';
        echo '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75"/></svg>';
        echo '</button>';
    }
    echo '<button class="whatsapp-action-btn" onclick="toggleChatMenu(event)">';
    echo '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="1"/><circle cx="12" cy="5" r="1"/><circle cx="12" cy="19" r="1"/></svg>';
    echo '</button>';
    echo '</div>';
    echo '</div>';
    
    // Área de mensagens
    echo '<div class="whatsapp-messages" id="messagesContainer">';
    
    // Se não houver mensagens, mostrar mensagem informativa
    if (empty($messages)) {
        echo '<div class="whatsapp-empty-chat" style="text-align:center;padding:40px;color:#667781">';
        echo '<p style="font-size:14px">Nenhuma mensagem ainda.</p>';
        echo '<p style="font-size:13px;opacity:0.7;margin-top:8px">Envie uma mensagem para iniciar a conversa.</p>';
        echo '</div>';
    }
    
    // Renderizar mensagens
    if (!empty($messages)) {
        $lastDateLabel = '';
        foreach ($messages as $msg) {
            // Separador de dia (só para timestamps válidos > Jan 2020)
            $msgTs = (int)($msg['timestamp'] ?? 0);
            if ($msgTs > 1577836800) { // > 01/01/2020
                $msgDate = date('Y-m-d', $msgTs);
                $today = date('Y-m-d');
                $yesterday = date('Y-m-d', strtotime('-1 day'));
                
                if ($msgDate === $today) {
                    $dateLabel = 'Hoje';
                } elseif ($msgDate === $yesterday) {
                    $dateLabel = 'Ontem';
                } else {
                    $dateLabel = date('d/m/Y', $msgTs);
                }
                
                if ($dateLabel !== $lastDateLabel) {
                    // data-ts/data-day: a atualização automática encaixa mensagem atrasada no dia certo
                    echo '<div class="wa-day-sep" data-day="' . h($msgDate) . '" data-ts="' . (int)strtotime($msgDate . ' 00:00:00') . '" style="text-align:center;margin:16px 0 8px;"><span style="background:#e1f3fb;color:#54656f;font-size:12px;padding:4px 12px;border-radius:8px;font-weight:500">' . h($dateLabel) . '</span></div>';
                    $lastDateLabel = $dateLabel;
                }
            }
            
            $isFromMe = $msg['fromMe'] ?? false;
            $messageClass = $isFromMe ? 'out' : 'in';
            $messageText = $msg['text'] ?? '';
            $messageType = $msg['type'] ?? 'text';
            $mediaUrl = $msg['mediaUrl'] ?? '';
            $timestamp = isset($msg['timestamp']) ? date('H:i', $msg['timestamp']) : '';
            $quotedText = $msg['quotedMessageText'] ?? '';
            $quotedSender = $msg['quotedMessageSender'] ?? '';
            $senderName = $msg['senderName'] ?? '';
            $msgReactions = $msg['reactions'] ?? [];
            
            // URL da mídia fica RELATIVA ("/uploads/..."): o navegador usa o protocolo e o
            // domínio da tela. Montar "http://host/..." quebrava as imagens quando o PHP fica
            // atrás do proxy da hospedagem (ele acha que é http e a página é https).
            
            // Mesma chave usada pelo polling (external_message_id ou "row-<id>") para não duplicar
            $domMsgKey = !empty($msg['externalMessageId']) ? (string)$msg['externalMessageId'] : (!empty($msg['id']) ? 'row-' . (int)$msg['id'] : '');
            // Aviso do próprio WhatsApp no grupo (entrou/saiu pelo link): centralizado, sem balão
            $domTs = $msgTs > 0 ? ' data-ts="' . $msgTs . '"' : '';
            if ($messageType === 'system') {
                echo '<div class="whatsapp-system-msg"' . ($domMsgKey !== '' ? ' data-msg-id="' . h($domMsgKey) . '"' : '') . (!empty($msg['id']) ? ' data-row-id="' . (int)$msg['id'] . '"' : '') . $domTs . '><span>' . h((string)$messageText) . ($timestamp !== '' ? ' · ' . h($timestamp) : '') . '</span></div>';
                continue;
            }
            // Apagada para todos (app/chat_delete.php): só o aviso, como no WhatsApp
            if ($messageType === 'deleted') {
                echo '<div class="whatsapp-message wa-msg-deleted ' . $messageClass . '"' . ($domMsgKey !== '' ? ' data-msg-id="' . h($domMsgKey) . '"' : '') . ' data-row-id="' . (int)$msg['id'] . '"' . $domTs . '>'
                    . '<div class="whatsapp-message-bubble"><div class="wa-deleted-text">' . h(CHAT_DELETED_TEXT) . '</div><div class="whatsapp-message-time">' . h($timestamp) . '</div></div></div>';
                continue;
            }
            echo '<div class="whatsapp-message ' . $messageClass . '"' . ($domMsgKey !== '' ? ' data-msg-id="' . h($domMsgKey) . '"' : '') . (!empty($msg['id']) ? ' data-row-id="' . (int)$msg['id'] . '"' : '') . $domTs . '>';
            echo '<div class="whatsapp-message-bubble">';
            
            // Renderizar nome do remetente em grupos (mensagens recebidas)
            if ($isGroup && !$isFromMe && !empty($senderName)) {
                echo '<div style="font-size:12px;font-weight:600;color:#06cf9c;margin-bottom:4px">' . h($senderName) . '</div>';
            }
            if (!empty($msg['isForwarded'])) {
                echo '<div class="wa-fwd-label">↪ Encaminhada</div>';
            }
            
            // Renderizar mensagem citada (reply/quoted)
            if (!empty($quotedText)) {
                $quotedSenderDisplay = '';
                if (!empty($quotedSender)) {
                    // Tentar buscar nome do contato para exibir em vez do JID/LID
                    $cleanSender = str_replace(['@s.whatsapp.net', '@g.us', '@lid', '@c.us'], '', $quotedSender);
                    
                    // Buscar nome no banco (chat_contacts ou sender_name das mensagens)
                    try {
                        // Primeiro tentar pelo pushName nas mensagens do mesmo chat
                        $stmtName = db()->prepare("
                            SELECT sender_name FROM chat_messages 
                            WHERE remote_jid = ? AND participant_jid LIKE ? AND sender_name IS NOT NULL AND sender_name != ''
                            ORDER BY message_timestamp DESC LIMIT 1
                        ");
                        $stmtName->execute([$selectedChat, '%' . $cleanSender . '%']);
                        $nameRow = $stmtName->fetch(PDO::FETCH_ASSOC);
                        
                        if ($nameRow && !empty($nameRow['sender_name'])) {
                            $quotedSenderDisplay = $nameRow['sender_name'];
                        } else {
                            // Tentar na tabela de contatos
                            $stmtContact = db()->prepare("
                                SELECT contact_name FROM chat_contacts 
                                WHERE remote_jid LIKE ? AND contact_name IS NOT NULL AND contact_name != ''
                                LIMIT 1
                            ");
                            $stmtContact->execute(['%' . $cleanSender . '%']);
                            $contactRow = $stmtContact->fetch(PDO::FETCH_ASSOC);
                            
                            if ($contactRow && !empty($contactRow['contact_name'])) {
                                $quotedSenderDisplay = $contactRow['contact_name'];
                            } else {
                                // Fallback: mostrar apenas o número limpo (sem @lid/@s.whatsapp.net)
                                $quotedSenderDisplay = $cleanSender;
                            }
                        }
                    } catch (Exception $e) {
                        $quotedSenderDisplay = $cleanSender;
                    }
                }
                echo '<div style="background:rgba(0,0,0,.05);border-left:4px solid #06cf9c;border-radius:4px;padding:6px 10px;margin-bottom:6px;font-size:12px;cursor:pointer">';
                if (!empty($quotedSenderDisplay)) {
                    echo '<div style="font-weight:600;color:#06cf9c;margin-bottom:2px">' . h($quotedSenderDisplay) . '</div>';
                }
                echo '<div style="color:#667781;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:300px">' . h($quotedText) . '</div>';
                echo '</div>';
            }
            
            // Renderizar baseado no tipo de mensagem
            if ($messageType === 'audio' && !empty($mediaUrl)) {
                $messageId = $msg['id'] ?? 0;
                $mimeType = $msg['mediaMimeType'] ?? 'audio/ogg; codecs=opus';
                echo '<!-- DEBUG AUDIO: URL=' . h($mediaUrl) . ' MIME=' . h($mimeType) . ' -->';
                echo '<div style="margin-bottom:8px">';
                echo '<audio controls preload="metadata" style="max-width:100%;height:40px">';
                echo '<source src="' . h($mediaUrl) . '" type="' . h($mimeType) . '">';
                echo 'Seu navegador não suporta este formato de áudio.';
                echo '</audio>';
                echo chat_media_download_link((int)($msg['id'] ?? 0));
                echo '</div>';
                
                // Área de transcrição
                echo '<div id="transcription-area-' . $messageId . '" style="margin-top:8px;">';
                if (!empty($msg['audioTranscription'])) {
                    echo '<div style="font-size:13px;color:hsl(var(--muted-foreground));font-style:italic;">';
                    echo '📝 ' . h($msg['audioTranscription']);
                    echo '</div>';
                } else {
                    echo '<button onclick="transcribeAudio(' . $messageId . ')" id="transcribe-btn-' . $messageId . '" class="btn btn-sm" style="padding:4px 12px;font-size:12px;background:#569cd6;color:#fff;border:none;border-radius:4px;cursor:pointer;">';
                    echo '🎤 Transcrever Áudio';
                    echo '</button>';
                }
                echo '</div>';
            } elseif ($messageType === 'image' && !empty($mediaUrl)) {
                echo '<!-- DEBUG IMAGE: URL=' . h($mediaUrl) . ' -->';
                echo '<div style="margin-bottom:8px">';
                echo '<img src="' . h($mediaUrl) . '" alt="Imagem" style="max-width:100%;max-height:300px;border-radius:8px;cursor:pointer;object-fit:contain" onclick="window.open(this.src)" onerror="console.error(\'Erro ao carregar imagem:\', this.src); this.style.border=\'2px solid red\';">';
                echo chat_media_download_link((int)($msg['id'] ?? 0));
                echo '</div>';
                if (!empty($messageText) && $messageText !== '[Imagem]') {
                    echo '<div class="whatsapp-message-text">' . chat_wa_format((string)$messageText) . '</div>';
                }
            } elseif ($messageType === 'video' && !empty($mediaUrl)) {
                echo '<!-- DEBUG VIDEO: URL=' . h($mediaUrl) . ' -->';
                echo '<div style="margin-bottom:8px">';
                echo '<video controls style="max-width:100%;border-radius:8px">';
                echo '<source src="' . h($mediaUrl) . '" type="' . h($msg['mediaMimeType'] ?? 'video/mp4') . '">';
                echo 'Seu navegador não suporta vídeo.';
                echo '</video>';
                echo chat_media_download_link((int)($msg['id'] ?? 0));
                echo '</div>';
                if (!empty($messageText) && $messageText !== '[Vídeo]') {
                    echo '<div class="whatsapp-message-text">' . chat_wa_format((string)$messageText) . '</div>';
                }
            } elseif ($messageType === 'document' && !empty($mediaUrl)) {
                $docFilename = $msg['mediaFilename'] ?? 'Documento';
                $docSize = !empty($msg['media_size']) ? number_format($msg['media_size'] / 1024, 1) . ' KB' : 'PDF';
                // Baixa pelo servidor (com o nome original do arquivo)
                $docHref = !empty($msg['id']) ? '/chat_media_download.php?id=' . (int)$msg['id'] : $mediaUrl;
                echo '<a href="' . h($docHref) . '" download title="Baixar arquivo no computador" style="display:flex;align-items:center;gap:12px;padding:12px 16px;background:rgba(0,0,0,.04);border:1px solid rgba(0,0,0,.08);border-radius:10px;text-decoration:none;color:inherit;min-width:240px;max-width:320px">';
                echo '<div style="width:40px;height:40px;border-radius:8px;background:#dc3545;display:flex;align-items:center;justify-content:center;flex-shrink:0">';
                echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><path d="M14 2v6h6"/></svg>';
                echo '</div>';
                echo '<div style="flex:1;min-width:0;overflow:hidden">';
                echo '<div style="font-size:13px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' . h($docFilename) . '</div>';
                echo '<div style="font-size:11px;color:#667781;margin-top:2px">' . h($docSize) . '</div>';
                echo '</div>';
                echo '<div style="flex-shrink:0;color:#667781">';
                echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>';
                echo '</div>';
                echo '</a>';
                // Legenda escrita junto com o arquivo (fica gravada no texto da mensagem)
                $docCaption = trim((string)$messageText);
                if ($docCaption !== '' && $docCaption !== '[Documento]' && $docCaption !== trim((string)$docFilename)) {
                    echo '<div class="whatsapp-message-text" style="margin-top:6px">' . chat_wa_format($docCaption) . '</div>';
                }
            } elseif ($messageType === 'sticker' && !empty($mediaUrl)) {
                echo '<div style="margin-bottom:4px">';
                echo '<img src="' . h($mediaUrl) . '" alt="Sticker" style="max-width:150px;max-height:150px" onerror="this.alt=\'[Sticker]\';this.style.display=\'none\'">';
                echo chat_media_download_link((int)($msg['id'] ?? 0));
                echo '</div>';
            } elseif (in_array($messageType, ['image', 'video', 'audio', 'document', 'sticker'], true) && empty($mediaUrl) && !empty($msg['id'])) {
                // Arquivo não chegou da Evolution: o sistema tenta de novo sozinho; aqui dá para pedir na hora
                $missLabel = ['image' => 'Imagem', 'video' => 'Vídeo', 'audio' => 'Áudio', 'document' => 'Documento', 'sticker' => 'Figurinha'][$messageType];
                echo '<div class="wa-media-missing" data-msg-id="' . (int)$msg['id'] . '" data-type="' . h($messageType) . '">';
                echo '<div class="wa-media-missing-title">' . h($missLabel) . ' — o arquivo não chegou do WhatsApp</div>';
                echo '<button type="button" class="wa-media-retry" onclick="chatMediaRetry(' . (int)$msg['id'] . ', this)">Baixar de novo</button>';
                echo '</div>';
                $missCaption = trim((string)$messageText);
                if ($missCaption !== '' && !in_array($missCaption, ['[Imagem]', '[Vídeo]', '[Áudio]', '[Documento]', '[Sticker]'], true)) {
                    echo '<div class="whatsapp-message-text">' . chat_wa_format($missCaption) . '</div>';
                }
            } elseif ($messageType === 'contact' || strpos((string)$messageText, '[Contato indicado]') === 0) {
                // Card de CONTATO (estilo WhatsApp) — usado nas indicações de profissionais.
                // O texto vem como "[Contato indicado] Nome — telefone | Nome2 — telefone2".
                $raw = trim(str_replace('[Contato indicado]', '', (string)$messageText));
                $raw = trim(str_replace(['👤', '👥'], '', $raw));
                $entries = array_filter(array_map('trim', explode('|', $raw)));
                if (empty($entries)) { $entries = ['Contato']; }
                foreach ($entries as $entry) {
                    // Separar nome e telefone (separador "—" ou "-").
                    $cName = $entry;
                    $cPhone = '';
                    if (preg_match('/^(.*?)[—-]\s*([+\d][\d\s\-()]+)$/u', $entry, $mm)) {
                        $cName = trim($mm[1]);
                        $cPhone = preg_replace('/\D+/', '', $mm[2]);
                    }
                    if ($cName === '') { $cName = 'Contato'; }
                    $cInitials = mb_strtoupper(mb_substr($cName, 0, 2));
                    $cJid = $cPhone !== '' ? $cPhone . '@s.whatsapp.net' : '';
                    echo '<div style="min-width:240px;max-width:300px;background:#fff;border:1px solid rgba(0,0,0,.1);border-radius:10px;overflow:hidden;margin-bottom:4px">';
                    echo '<div style="display:flex;align-items:center;gap:10px;padding:12px 14px">';
                    echo '<div style="width:40px;height:40px;border-radius:50%;background:#25d366;color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;flex-shrink:0">' . h($cInitials) . '</div>';
                    echo '<div style="min-width:0"><div style="font-size:14px;font-weight:600;color:#111b21;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' . h($cName) . '</div>';
                    if ($cPhone !== '') { echo '<div style="font-size:12px;color:#667781">' . h($cPhone) . '</div>'; }
                    echo '</div></div>';
                    echo '<div style="display:flex;border-top:1px solid rgba(0,0,0,.08)">';
                    // "Conversar": abre a conversa privada com esse contato no próprio Chat ao Vivo.
                    if ($cJid !== '') {
                        echo '<a href="/chat_web.php?chat=' . urlencode($cJid) . '&type=all" style="flex:1;text-align:center;padding:10px;font-size:13px;font-weight:600;color:#00a884;text-decoration:none;border-right:1px solid rgba(0,0,0,.08)">Conversar</a>';
                    }
                    // "Adicionar": abre o pop-up de PRÉ-CADASTRO de profissional já preenchido
                    // com o nome/telefone do contato indicado (não sai do Chat ao Vivo).
                    $cNameJs = htmlspecialchars(json_encode($cName), ENT_QUOTES);
                    $cPhoneJs = htmlspecialchars(json_encode($cPhone), ENT_QUOTES);
                    echo '<a href="#" onclick="openQuickProfModalWith(' . $cNameJs . ',' . $cPhoneJs . ');return false;" style="flex:1;text-align:center;padding:10px;font-size:13px;font-weight:600;color:#00a884;text-decoration:none">Adicionar</a>';
                    echo '</div>';
                    echo '</div>';
                }
            } else {
                // Texto com formatação do WhatsApp (*negrito*, _itálico_, ~tachado~,
                // `código`), menções e quebras de linha. Escapado antes de formatar.
                $mentionNumbers = [];
                if (!empty($msg['mentionedJids'])) {
                    $mentions = json_decode((string)$msg['mentionedJids'], true);
                    if (is_array($mentions)) {
                        foreach ($mentions as $mentionJid) {
                            $mentionNumbers[] = str_replace(['@s.whatsapp.net', '@g.us', '@lid'], '', (string)$mentionJid);
                        }
                    }
                }
                echo '<div class="whatsapp-message-text">' . chat_wa_format((string)$messageText, $mentionNumbers) . '</div>';
            }
            
            // Renderizar reações (se houver)
            if (!empty($msgReactions)) {
                echo '<div style="display:flex;flex-wrap:wrap;gap:4px;margin-top:4px">';
                // Agrupar reações por emoji
                $emojiCounts = [];
                foreach ($msgReactions as $reaction) {
                    $emoji = $reaction['emoji'];
                    if (!isset($emojiCounts[$emoji])) {
                        $emojiCounts[$emoji] = 0;
                    }
                    $emojiCounts[$emoji]++;
                }
                foreach ($emojiCounts as $emoji => $count) {
                    $countDisplay = $count > 1 ? ' ' . $count : '';
                    echo '<span style="background:rgba(0,0,0,.05);border-radius:12px;padding:2px 6px;font-size:12px;cursor:default">' . $emoji . $countDisplay . '</span>';
                }
                echo '</div>';
            }
            
            // Os botões Encaminhar e Apagar são postos ao lado do balão pelo chat_web_functions.js
            // (chatForwardEnsureButtons e chatDeleteEnsureButtons), também nas mensagens recém-enviadas.
            echo '<div class="whatsapp-message-time">' . h($timestamp) . '</div>';
            // API oficial: a Meta avisou que não entregou (ex.: fora das 24 h, número sem WhatsApp)
            if ($isFromMe && !empty($msg['sendError'])) {
                echo '<div class="whatsapp-send-error">⚠️ Não entregue: ' . h((string)$msg['sendError']) . '</div>';
            }
            echo '</div>';
            echo '</div>';
        }
    }
    echo '</div>';
    
    // Auto-refresh desabilitado para não atrapalhar o uso
    // if (!empty($selectedChat)) {
    //     echo '<script>';
    //     echo 'setInterval(function() {';
    //     echo '  window.location.reload();';
    //     echo '}, 10000);';
    //     echo '</script>';
    // }
    
    // API oficial: janela de 24 h da conversa privada (mensagem livre x modelo aprovado)
    if (wa_provider_in_use('cloud') && strpos($selectedChat, '@g.us') === false && wa_cloud_instance($instanceName) !== null) {
        $winLeft = wa_cloud_window_remaining($instanceName, $selectedChat);
        if ($winLeft > WA_CLOUD_WINDOW_MARGIN) {
            echo '<div class="whatsapp-window-bar wa-win-open">🟢 Conversa aberta pela API oficial até ' . h(date('d/m H:i', time() + $winLeft)) . ' (24 h depois da última mensagem do contato).</div>';
        } else {
            echo '<div class="whatsapp-window-bar wa-win-closed">🟠 Fora da janela de 24 h: o texto sai pelo modelo de aviso aprovado; arquivos e áudios só depois que a pessoa responder.</div>';
        }
    }

    // Formulário de envio
    echo '<div class="whatsapp-input-area">';
    echo '<form method="post" action="' . h('/chat_web.php?chat=' . urlencode($selectedChat) . $chatFilterQS) . '" style="display:flex;gap:8px;align-items:flex-end;width:100%" id="sendMessageForm">';
    echo '<input type="hidden" name="action" value="send_message">';
    echo '<input type="hidden" name="phone_number" value="' . h($selectedChat) . '">';
    
    // Botões de anexo de mídia
    echo '<div class="wa-attach" style="display:flex;gap:4px;align-items:center">';
    
    // Botão de áudio (gravação direta)
    echo '<script>
var _rec=null,_recTimer=null,_recTick=null,_recStarting=false;
// Limite de segurança de uma gravação: 30 min (a 32 kbps dá ~7 MB; o envio aceita até 10 MB)
var REC_MAX_MS=30*60*1000;
function recFmt(ms){var s=Math.floor(ms/1000);return Math.floor(s/60)+":"+("0"+(s%60)).slice(-2);}
function recStopUi(){
  if(_recTimer){clearTimeout(_recTimer);_recTimer=null;}
  if(_recTick){clearInterval(_recTick);_recTick=null;}
  var b=document.getElementById("audioRecordBtn");if(b){b.style.background="";b.style.color="";}
  var ind=document.getElementById("recInd");if(ind)ind.remove();
}
// Áudio enviado: mostra na conversa sem recarregar a página (recarregar cortava
// uma gravação nova que já tivesse começado)
function recShowSent(){
  if(typeof checkForNewMessages==="function"){checkForNewMessages();setTimeout(checkForNewMessages,2500);return;}
  if(!(_rec&&_rec.state==="recording"))location.reload();
}
function toggleRec(){
  if(_rec&&_rec.state==="recording"){
    _rec.stop();
    recStopUi();
  } else {
    if(_recStarting)return;
    _recStarting=true;
    if(!navigator.mediaDevices||!navigator.mediaDevices.getUserMedia){alert("Navegador não suporta gravação");return;}
    navigator.mediaDevices.getUserMedia({audio:true}).then(function(stream){
      _recStarting=false;
      // 32 kbps (qualidade de nota de voz): o padrão do navegador (~128 kbps) deixava o
      // arquivo 4x maior e áudios de poucos segundos já passavam do limite do servidor
      var recOpts={audioBitsPerSecond:32000};
      try{if(window.MediaRecorder&&MediaRecorder.isTypeSupported&&MediaRecorder.isTypeSupported("audio/webm;codecs=opus")){recOpts.mimeType="audio/webm;codecs=opus";}}catch(e){}
      var rec;
      try{rec=new MediaRecorder(stream,recOpts);}catch(e){rec=new MediaRecorder(stream);}
      _rec=rec;
      // Pedaços desta gravação (cada gravação tem os seus: uma nova não mistura com a anterior)
      var chunks=[];
      rec.ondataavailable=function(e){if(e.data&&e.data.size)chunks.push(e.data);};
      rec.onstop=function(){
        stream.getTracks().forEach(function(t){t.stop();});
        var blob=new Blob(chunks,{type:"audio/webm"});
        if(!blob.size){return;}
        var chatId=window.chatId||new URLSearchParams(window.location.search).get("chat")||"";
        if(!chatId){alert("Selecione um chat primeiro");return;}
        // Vai como ARQUIVO (antes ia como texto base64 num campo do formulário, e o
        // servidor recusa campo de texto grande: áudio longo voltava uma página de erro)
        var fd=new FormData();
        fd.append("remote_jid",chatId);
        fd.append("media_type","audio");
        fd.append("media",blob,"audio.webm");
        fd.append("instance",(typeof chatCurrentInstance==="function"?chatCurrentInstance():""));
        var sending=document.createElement("div");sending.id="recSending";
        sending.style.cssText="position:fixed;bottom:80px;right:20px;background:#00a884;color:white;padding:12px 20px;border-radius:24px;font-weight:600;box-shadow:0 4px 12px rgba(0,0,0,0.3);z-index:1000";
        sending.textContent="Enviando áudio...";
        document.body.appendChild(sending);
        fetch("/chat_send_media.php",{method:"POST",body:fd,credentials:"same-origin"})
        .then(function(r){return r.text().then(function(t){
          try{return JSON.parse(t);}catch(e){
            var why=r.status===413?"o áudio passou do tamanho que o servidor aceita":(r.status===403?"o servidor bloqueou o envio":(r.status>=500?"erro no servidor":"resposta inesperada do servidor"));
            return {success:false,error:"Não foi possível enviar o áudio ("+why+", HTTP "+r.status+"). Tente um áudio mais curto."};
          }
        });})
        .then(function(d){sending.remove();if(d.success)recShowSent();else alert("Erro: "+(d.error||"falha"));})
        .catch(function(e){sending.remove();alert("Erro: "+e.message);});
      };
      // Sem fatiar em pedaços: o arquivo gravado em pedaços saía sem a duração e o player
      // mostrava só "0:00" (30 min a 32 kbps são ~7 MB, cabe na memória sem problema)
      rec.start();
      document.getElementById("audioRecordBtn").style.background="#dc2626";
      document.getElementById("audioRecordBtn").style.color="white";
      var old=document.getElementById("recInd");if(old)old.remove();
      var ind=document.createElement("div");ind.id="recInd";
      ind.style.cssText="position:fixed;bottom:130px;right:20px;background:#dc2626;color:white;padding:12px 20px;border-radius:24px;font-weight:600;box-shadow:0 4px 12px rgba(0,0,0,0.3);z-index:1001;cursor:pointer";
      ind.title="Parar e enviar";
      ind.onclick=function(){toggleRec();};
      var t0=Date.now();
      ind.textContent="● Gravando 0:00 · clique para parar e enviar";
      document.body.appendChild(ind);
      _recTick=setInterval(function(){ind.textContent="● Gravando "+recFmt(Date.now()-t0)+" · clique para parar e enviar";},500);
      // O limite vale só para ESTA gravação (antes o aviso de 60 s ficava armado e
      // parava a gravação seguinte no meio)
      _recTimer=setTimeout(function(){if(_rec===rec&&rec.state==="recording"){alert("Gravação chegou a 30 minutos e será enviada.");toggleRec();}},REC_MAX_MS);
    }).catch(function(e){_recStarting=false;alert("Erro microfone: "+e.message);});
  }
}
</script>';
    echo '<input type="file" id="audioInput" accept="audio/*" style="display:none" data-media-type="audio">';
    echo '<button type="button" id="audioRecordBtn" onclick="toggleRec()" class="whatsapp-action-btn" title="Gravar áudio">';
    echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 1a3 3 0 003 3v8a3 3 0 01-6 0V4a3 3 0 013-3z"/><path d="M19 10v2a7 7 0 01-14 0v-2"/><line x1="12" y1="19" x2="12" y2="23"/><line x1="8" y1="23" x2="16" y2="23"/></svg>';
    echo '</button>';
    
    // Botão de imagem
    echo '<input type="file" id="imageInput" accept="image/*" style="display:none" data-media-type="image">';
    echo '<button type="button" onclick="document.getElementById(\'imageInput\').click()" class="whatsapp-action-btn" title="Enviar imagem">';
    echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>';
    echo '</button>';
    
    // Botão de vídeo
    echo '<input type="file" id="videoInput" accept="video/*" style="display:none" data-media-type="video">';
    echo '<button type="button" onclick="document.getElementById(\'videoInput\').click()" class="whatsapp-action-btn" title="Enviar vídeo">';
    echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="23 7 16 12 23 17 23 7"/><rect x="1" y="5" width="15" height="14" rx="2" ry="2"/></svg>';
    echo '</button>';
    
    // Botão de documento
    echo '<input type="file" id="documentInput" style="display:none" data-media-type="document">';
    echo '<button type="button" onclick="document.getElementById(\'documentInput\').click()" class="whatsapp-action-btn" title="Enviar documento (qualquer tipo)">';
    echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><path d="M14 2v6h6"/><path d="M16 13H8M16 17H8M10 9H8"/></svg>';
    echo '</button>';
    
    echo '</div>';
    
    // Container relativo para o campo + dropdown de respostas rápidas
    echo '<div style="flex:1;position:relative">';
    echo '<div id="quickRepliesDropdown" class="quick-replies-dropdown" style="display:none"></div>';
    echo '<textarea id="chatMessageInput" class="whatsapp-input" name="message" placeholder="Digite uma mensagem (use / para respostas rápidas)" rows="1" required style="width:100%"></textarea>';
    // Celular: dica curta para o campo não ocupar 3 linhas
    echo '<script>try{if(window.matchMedia("(max-width: 760px)").matches){document.getElementById("chatMessageInput").placeholder="Mensagem";}}catch(e){}</script>';
    echo '</div>';

    // Referenciar uma demanda: escolhe o card e o início da mensagem vem pronto
    // ("Sobre a demanda #900 – Fisioterapia..., em Cidade/UF: "). Não usa o nome
    // do paciente (a mensagem vai para o profissional).
    // Ferramentas (demanda + assinatura) numa linha própria acima do campo
    echo '<div class="wa-composer-tools">';

    // Só para captação (captador) e admin, e só com as demandas que o usuário assumiu.
    $refDemands = ['interessado' => [], 'abertas' => []];
    $refUid = (int)(auth_user_id() ?? 0);
    $refAllowed = $refUid > 0 && (rbac_user_has_role($refUid, 'admin') || rbac_user_has_role($refUid, 'captador'));
    if ($refAllowed) try {
        $refCols = "d.id, d.specialty, d.location_city, d.location_state, d.location_neighborhood, d.frequency";
        $refOpen = "d.status NOT IN ('admitido','concluido','cancelado') AND d.assumed_by_user_id = " . $refUid;
        $refPhone = substr((string)preg_replace('/\D+/', '', (string)preg_replace('/@.+$/', '', $selectedChat)), -8);
        if (strpos($selectedChat, '@g.us') === false && strlen($refPhone) === 8) {
            $stRef = db()->prepare("SELECT DISTINCT $refCols FROM demands d
                                    INNER JOIN demand_interested_professionals dip ON dip.demand_id = d.id
                                    WHERE $refOpen AND dip.phone LIKE ? ORDER BY d.id DESC LIMIT 30");
            $stRef->execute(['%' . $refPhone]);
            $refDemands['interessado'] = $stRef->fetchAll(PDO::FETCH_ASSOC);
        }
        $refDemands['abertas'] = db()->query("SELECT $refCols FROM demands d WHERE $refOpen ORDER BY d.id DESC LIMIT 150")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('[CHAT] demandas para referência: ' . $e->getMessage());
    }
    $refText = static function (array $d): string {
        $freq = trim((string)($d['frequency'] ?? ''));
        if (preg_match('/^(\d+)x_semana$/', $freq, $fm)) {
            $freq = $fm[1] === '7' ? 'diário' : $fm[1] . 'x por semana';
        } else {
            $freq = str_replace('_', ' ', $freq);
        }
        $city = trim((string)($d['location_city'] ?? ''));
        $uf = trim((string)($d['location_state'] ?? ''));
        $place = $city !== '' ? $city . ($uf !== '' ? '/' . $uf : '') : $uf;
        $bairro = trim((string)($d['location_neighborhood'] ?? ''));
        $parts = array_filter([trim((string)($d['specialty'] ?? '')), $freq]);
        return 'Sobre a demanda #' . (int)$d['id']
            . ($parts ? ' – ' . implode(', ', $parts) : '')
            . ($place !== '' ? ', em ' . $place . ($bairro !== '' ? ' (bairro ' . $bairro . ')' : '') : '')
            . ': ';
    };
    if ($refDemands['interessado'] || $refDemands['abertas']) {
        $seenRef = [];
        echo '<select id="demandRefSelect" class="wa-signature-btn" title="Referenciar uma demanda na mensagem">';
        echo '<option value="">📋 Demanda…</option>';
        foreach (['interessado' => 'Reagiu / interessado', 'abertas' => 'Minhas captações'] as $grp => $label) {
            $opts = '';
            foreach ($refDemands[$grp] as $d) {
                $id = (int)$d['id'];
                if (isset($seenRef[$id])) continue;
                $seenRef[$id] = true;
                // Sem traço solto quando o card não tem especialidade/cidade
                $optLabel = '#' . $id . ' ' . implode(' – ', array_filter([
                    trim((string)($d['specialty'] ?? '')) ?: 'sem especialidade',
                    trim((string)($d['location_city'] ?? '')),
                ]));
                $opts .= '<option value="' . $id . '" data-text="' . h($refText($d)) . '">' . h(mb_strimwidth($optLabel, 0, 70, '…')) . '</option>';
            }
            if ($opts !== '') {
                echo '<optgroup label="' . h($label) . '">' . $opts . '</optgroup>';
            }
        }
        echo '</select>';
        echo '<script>
(function(){
  var sel = document.getElementById("demandRefSelect");
  if (!sel) return;
  var lastPrefix = "";
  sel.addEventListener("change", function(){
    var opt = sel.options[sel.selectedIndex];
    var text = opt ? (opt.getAttribute("data-text") || "") : "";
    var input = document.getElementById("chatMessageInput");
    sel.value = "";
    if (!text || !input) return;
    var current = input.value;
    // Troca a referência anterior em vez de empilhar duas
    if (lastPrefix && current.indexOf(lastPrefix) === 0) current = current.slice(lastPrefix.length);
    input.value = text + current;
    lastPrefix = text;
    input.focus();
    input.setSelectionRange(input.value.length, input.value.length);
    input.style.height = "auto";
    input.style.height = Math.min(input.scrollHeight, 120) + "px";
    input.dispatchEvent(new Event("input", {bubbles: true}));
  });
})();
</script>';
    }
    // Assinatura: liga/desliga o nome do atendente (*Nome*) no início das mensagens
    if ($chatSignatureName !== '') {
        echo '<button type="button" id="signatureToggleBtn" class="wa-signature-btn on" onclick="toggleChatSignature()">✍️ Assinatura: ligada</button>';
    }
    echo '</div>'; // .wa-composer-tools
    // Botão para gerenciar respostas rápidas
    echo '<button type="button" onclick="openQuickRepliesManager()" class="whatsapp-action-btn" title="Gerenciar respostas rápidas" style="align-self:center">';
    echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/><line x1="9" y1="10" x2="15" y2="10"/></svg>';
    echo '</button>';
    echo '<button type="submit" class="whatsapp-send-btn">';
    echo '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>';
    echo '</button>';
    echo '</form>';
    echo '</div>';
}

echo '</div>';

// Painel lateral direito - Informações de captação
if (!empty($selectedChat)) {
    echo '<div class="whatsapp-info-panel">';
    
    // Header do painel
    echo '<div class="whatsapp-info-header">';
    echo 'Informações';
    // Oculta só o painel (reabre pelo botão no cabeçalho da conversa)
    echo '<button onclick="toggleInfoPanel(false)" title="Ocultar detalhes" style="background:none;border:none;font-size:20px;cursor:pointer;color:#54656f">&times;</button>';
    echo '</div>';
    
    // Avatar/Foto
    $contactName = '';
    $contactPhone = '';
    $contactStatus = 'aguardando';
    $contactCustomName = '';
    $contactAssignedTo = 0;
    foreach ($chats as $chat) {
        if ($chat['id'] === $selectedChat) {
            $contactName = $chat['name'] ?? '';
            $contactStatus = $chat['status'] ?? 'aguardando';
            $contactCustomName = $chat['customName'] ?? '';
            $contactAssignedTo = (int)($chat['assignedToUserId'] ?? 0);
            $profilePic = $chat['profilePictureUrl'] ?? '';
            break;
        }
    }
    // Fallback: se não achou na lista (ex.: grupo aberto por JID direto), usar o
    // nome já resolvido no header ($chatName resolve nome de grupo via chat_groups).
    if (($contactName === '' || preg_match('/^\d+@/', $contactName)) && isset($chatName) && $chatName !== '' && $chatName !== $selectedChat) {
        $contactName = $chatName;
    }
    
    echo '<div class="whatsapp-info-section" style="text-align:center">';
    if (!empty($profilePic)) {
        echo '<div class="whatsapp-info-avatar" style="background-image:url(' . h($profilePic) . ');background-size:cover;background-position:center"></div>';
    } else {
        $initials = strtoupper(substr($contactName ?: 'C', 0, 2));
        echo '<div class="whatsapp-info-avatar">' . h($initials) . '</div>';
    }
    // Nome do contato com edição inline (agenda de contatos)
    echo '<div class="contact-name-view" id="contactNameView">';
    echo '<h3 style="margin:8px 0;font-size:18px;color:#111b21;display:inline-block">' . h($contactName ?: 'Contato') . '</h3>';
    echo '<button type="button" class="contact-name-edit-btn" onclick="startEditContactName()" title="Editar nome do contato">';
    echo '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>';
    echo '</button>';
    echo '</div>';
    // Editor (oculto por padrão)
    echo '<div class="contact-name-edit" id="contactNameEdit" style="display:none;margin:8px 0">';
    echo '<input type="text" id="contactNameInput" value="' . h($contactCustomName) . '" placeholder="' . h($contactName ?: 'Nome do contato') . '" maxlength="100" style="width:100%;padding:8px 10px;border:1px solid #d1d7db;border-radius:8px;font-size:14px;text-align:center">';
    echo '<div style="display:flex;gap:8px;margin-top:8px;justify-content:center">';
    echo '<button type="button" onclick="saveContactName()" style="padding:6px 14px;background:#00a884;color:#fff;border:none;border-radius:6px;font-size:13px;font-weight:600;cursor:pointer">Salvar</button>';
    echo '<button type="button" onclick="cancelEditContactName()" style="padding:6px 14px;background:#e9edef;color:#54656f;border:none;border-radius:6px;font-size:13px;font-weight:600;cursor:pointer">Cancelar</button>';
    echo '</div>';
    echo '</div>';
    echo '<p style="margin:0;font-size:13px;color:#667781">' . h($selectedChat) . '</p>';
    echo '</div>';

    // ATENDENTE RESPONSÁVEL (apenas admin): permite atribuir a conversa a um atendente.
    // Útil quando vários atendentes compartilham o mesmo WhatsApp.
    if ($isChatAdmin && !$isGroup) {
        echo '<div class="whatsapp-info-section">';
        echo '<div class="whatsapp-info-label">ATENDENTE RESPONSÁVEL</div>';
        echo '<select id="attendantSelect" onchange="assignAttendant(this.value)" style="width:100%;padding:8px;border:1px solid #d1d7db;border-radius:6px">';
        echo '<option value="0"' . ($contactAssignedTo === 0 ? ' selected' : '') . '>Não atribuído</option>';
        foreach ($chatAttendants as $att) {
            $attId = (int)$att['id'];
            $sel = ($contactAssignedTo === $attId) ? ' selected' : '';
            echo '<option value="' . $attId . '"' . $sel . '>' . h((string)$att['name']) . '</option>';
        }
        echo '</select>';
        echo '</div>';
    }

    // Atribuir Paciente (logo após a foto - apenas para profissionais)
    if (!$isGroup && strpos($selectedChat, '@s.whatsapp.net') !== false) {
        echo '<div class="whatsapp-info-section">';
        echo '<div class="whatsapp-info-label">Atribuir Paciente</div>';
        
        // Buscar user_id do profissional baseado no telefone do WhatsApp
        $professionalUserId = null;
        $phoneNumber = str_replace('@s.whatsapp.net', '', $selectedChat);
        $phoneNumber = preg_replace('/[^0-9]/', '', $phoneNumber);
        
        if (!empty($phoneNumber)) {
            $userStmt = db()->prepare("SELECT id FROM users WHERE phone LIKE :phone LIMIT 1");
            $userStmt->execute(['phone' => '%' . $phoneNumber . '%']);
            $userRow = $userStmt->fetch();
            if ($userRow) {
                $professionalUserId = (int)$userRow['id'];
            }
        }
        
        // Cards assumidos pelo usuário logado que estão disponíveis. Antes: <select> com os 50
        // mais novos (com centenas de cards ficava difícil achar e os antigos nem apareciam).
        // Agora: busca (nº, título, especialidade, cidade, paciente) em TODOS os cards, com os
        // cards em que este profissional reagiu primeiro (chat_demand_search.php +
        // chatDemandPick* em chat_web_functions.js). O <select id="demandSelect"> continua
        // (oculto) com o card escolhido, porque o resto da tela lê o valor dele.
        try {
            $demandsStmt = db()->prepare("
                SELECT COUNT(*) FROM demands d
                WHERE d.assumed_by_user_id = :user_id
                AND d.status IN ('tratamento_manual', 'em_captacao', 'admitido', 'aguardando_autorizacao')
            ");
            $demandsStmt->execute(['user_id' => auth_user_id()]);
            $availableDemandsCount = (int)$demandsStmt->fetchColumn();
            
            if ($availableDemandsCount > 0) {
                echo '<div class="dem-pick" id="demandPick" data-user-id="' . h((string)($professionalUserId ?? '')) . '" data-jid="' . h($selectedChat) . '">';
                echo '<div class="dem-pick-chosen" id="demandChosen" style="display:none"></div>';
                echo '<div id="demandSearchWrap">';
                echo '<input type="search" id="demandSearch" class="dem-pick-input" placeholder="Buscar card: nº, título, especialidade, cidade ou paciente" autocomplete="off" oninput="chatDemandPickSearch()" onfocus="chatDemandPickOpen()">';
                echo '<div class="dem-pick-hint" id="demandHint">Você tem ' . $availableDemandsCount . ' card(s) assumido(s). Digite para buscar.</div>';
                echo '<div class="dem-pick-list" id="demandResults"></div>';
                echo '</div>';
                echo '<select id="demandSelect" style="display:none" aria-hidden="true"><option value="">Selecione um card de captação...</option></select>';
                echo '</div>';
                
                echo '<button onclick="openSelectProfessionalModalFromDemand()" style="width:100%;padding:10px;background:#00a884;color:#fff;border:none;border-radius:6px;font-weight:600;cursor:pointer">';
                echo '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="display:inline-block;vertical-align:middle;margin-right:4px"><path d="M16 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="8.5" cy="7" r="4"/><path d="M20 8v6M23 11h-6"/></svg>';
                echo 'Selecionar Profissional';
                echo '</button>';
            } else {
                echo '<p style="color:#667781;font-size:13px;margin:0">Nenhum card de captação disponível.</p>';
            }
        } catch (Exception $e) {
            error_log("Erro ao buscar demands: " . $e->getMessage());
            echo '<p style="color:#dc2626;font-size:13px;margin:0">Erro ao carregar cards.</p>';
        }
        
        echo '</div>';
    }
    
    error_log("[INFO_PANEL] Renderizando seções após Atribuir Paciente");
    echo '<!-- DEBUG: Iniciando seções após Atribuir Paciente -->';
    
    // Status do atendimento
    echo '<div class="whatsapp-info-section">';
    echo '<div class="whatsapp-info-label">STATUS DO ATENDIMENTO</div>';
    $statusClass = $contactStatus === 'atendendo' ? 'atendendo' : ($contactStatus === 'resolvido' ? 'resolvido' : 'aguardando');
    $statusLabel = $contactStatus === 'atendendo' ? 'Atendendo' : ($contactStatus === 'resolvido' ? 'Resolvido' : 'Aguardando');
    echo '<span class="whatsapp-status-badge ' . $statusClass . '">' . h($statusLabel) . '</span>';
    echo '<select onchange="updateStatus(this.value)" style="width:100%;margin-top:8px;padding:8px;border:1px solid #d1d7db;border-radius:6px">';
    echo '<option value="aguardando" ' . ($contactStatus === 'aguardando' ? 'selected' : '') . '>Aguardando</option>';
    echo '<option value="atendendo" ' . ($contactStatus === 'atendendo' ? 'selected' : '') . '>Atendendo</option>';
    echo '<option value="resolvido" ' . ($contactStatus === 'resolvido' ? 'selected' : '') . '>Resolvido</option>';
    echo '</select>';
    echo '</div>';
    
    // Informações de captação
    echo '<div class="whatsapp-info-section">';
    echo '<div class="whatsapp-info-label">Tipo de Captação</div>';
    echo '<select id="captureType" style="width:100%;padding:8px;border:1px solid #d1d7db;border-radius:6px;margin-bottom:12px">';
    echo '<option value="">Selecione...</option>';
    echo '<option value="paciente">Paciente</option>';
    echo '<option value="profissional">Profissional</option>';
    echo '<option value="empresa">Empresa</option>';
    echo '<option value="parceiro">Parceiro</option>';
    echo '</select>';
    
    echo '<div class="whatsapp-info-label">Observações</div>';
    echo '<textarea id="captureNotes" rows="4" style="width:100%;padding:8px;border:1px solid #d1d7db;border-radius:6px;resize:vertical" placeholder="Anotações sobre a captação..."></textarea>';
    
    echo '<button onclick="saveCaptureInfo()" style="width:100%;margin-top:12px;padding:10px;background:#00a884;color:#fff;border:none;border-radius:6px;font-weight:600;cursor:pointer">';
    echo 'Salvar Informações';
    echo '</button>';
    echo '</div>';
    
    // Cadastro de Profissional/Paciente
    echo '<div class="whatsapp-info-section">';
    echo '<div class="whatsapp-info-label">Cadastrar Contato</div>';
    echo '<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">';
    echo '<button onclick="cadastrarProfissional()" style="padding:10px;background:#00a884;color:#fff;border:none;border-radius:6px;font-weight:600;cursor:pointer;font-size:13px">';
    echo '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="display:inline-block;vertical-align:middle;margin-right:4px"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>';
    echo 'Profissional';
    echo '</button>';
    echo '<button onclick="cadastrarPaciente()" style="padding:10px;background:#00a884;color:#fff;border:none;border-radius:6px;font-weight:600;cursor:pointer;font-size:13px">';
    echo '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="display:inline-block;vertical-align:middle;margin-right:4px"><path d="M16 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="8.5" cy="7" r="4"/><path d="M20 8v6M23 11h-6"/></svg>';
    echo 'Paciente';
    echo '</button>';
    echo '</div>';
    echo '</div>';
    
    // Convidar para Grupo
    echo '<div class="whatsapp-info-section">';
    echo '<div class="whatsapp-info-label">Convidar para Grupo</div>';
    
    echo '<div class="whatsapp-info-label" style="margin-top:12px">Especialidade</div>';
    echo '<select id="groupSpecialty" onchange="loadGroupsByFilter()" style="width:100%;padding:8px;border:1px solid #d1d7db;border-radius:6px;margin-bottom:12px">';
    echo '<option value="">Todas as especialidades</option>';
    
    // Buscar especialidades únicas dos grupos
    try {
        $specialtiesStmt = db()->query("SELECT DISTINCT specialty FROM chat_groups WHERE specialty IS NOT NULL AND specialty != '' ORDER BY specialty");
        $groupSpecialties = $specialtiesStmt->fetchAll(PDO::FETCH_COLUMN);
        foreach ($groupSpecialties as $spec) {
            echo '<option value="' . h($spec) . '">' . h($spec) . '</option>';
        }
    } catch (Exception $e) {
        error_log("Erro ao buscar especialidades: " . $e->getMessage());
    }
    echo '</select>';
    
    echo '<div class="whatsapp-info-label">Cidade/Região</div>';
    echo '<select id="groupRegion" onchange="loadGroupsByFilter()" style="width:100%;padding:8px;border:1px solid #d1d7db;border-radius:6px;margin-bottom:12px">';
    echo '<option value="">Todas as regiões</option>';
    
    // Buscar regiões únicas dos grupos
    try {
        $regionsStmt = db()->query("SELECT DISTINCT region FROM chat_groups WHERE region IS NOT NULL AND region != '' ORDER BY region");
        $groupRegions = $regionsStmt->fetchAll(PDO::FETCH_COLUMN);
        foreach ($groupRegions as $reg) {
            echo '<option value="' . h($reg) . '">' . h($reg) . '</option>';
        }
    } catch (Exception $e) {
        error_log("Erro ao buscar regiões: " . $e->getMessage());
    }
    echo '</select>';
    
    echo '<div class="whatsapp-info-label">Selecionar Grupo</div>';
    echo '<select id="selectedGroup" style="width:100%;padding:8px;border:1px solid #d1d7db;border-radius:6px;margin-bottom:12px">';
    echo '<option value="">Carregando grupos...</option>';
    echo '</select>';
    
    echo '<div class="whatsapp-info-label">Mensagem de Boas-Vindas</div>';
    echo '<textarea id="welcomeMessage" rows="3" style="width:100%;padding:8px;border:1px solid #d1d7db;border-radius:6px;resize:vertical;margin-bottom:12px" placeholder="Olá! Você foi convidado(a) para participar do nosso grupo...">Olá! Você foi convidado(a) para participar do nosso grupo. Seja bem-vindo(a)!</textarea>';
    
    echo '<button onclick="sendGroupInvite()" style="width:100%;padding:10px;background:#00a884;color:#fff;border:none;border-radius:6px;font-weight:600;cursor:pointer">';
    echo '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="display:inline-block;vertical-align:middle;margin-right:6px"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75"/></svg>';
    echo 'Enviar Convite';
    echo '</button>';
    echo '</div>';
    
    // Ações rápidas
    echo '<div class="whatsapp-info-section">';
    echo '<div class="whatsapp-info-label">Ações Rápidas</div>';
    echo '<button onclick="dispararFluxo()" style="width:100%;margin-bottom:8px;padding:10px;background:#fff;color:#54656f;border:1px solid #d1d7db;border-radius:6px;font-weight:600;cursor:pointer;transition:background .2s">';
    echo 'Disparar Fluxo';
    echo '</button>';
    echo '<button onclick="dispararRemarketing()" style="width:100%;padding:10px;background:#fff;color:#54656f;border:1px solid #d1d7db;border-radius:6px;font-weight:600;cursor:pointer;transition:background .2s">';
    echo 'Disparar Remarketing';
    echo '</button>';
    echo '</div>';
    
    echo '</div>';
}

echo '</div>'; // Fecha whatsapp-container

// Carregar funções JavaScript de arquivo externo.
// Versionamento por filemtime para o navegador sempre pegar a versão nova (cache-busting).
$__jsVer = @filemtime(__DIR__ . '/chat_web_functions.js') ?: time();
echo '<script src="/chat_web_functions.js?v=' . $__jsVer . '"></script>';

// JavaScript inline apenas para configuração específica da página
echo '<script>';
echo 'window.chatId = ' . json_encode($selectedChat) . ';';
// Filtros atuais da lista (aba, WhatsApp, atendente, busca): usados pelo JS para
// manter os filtros ao abrir/fechar conversa, enviar mensagem e no polling.
echo 'window.chatFilters = ' . json_encode([
    'type' => $chatType,
    'instance' => $instanceFilter,
    'attendant' => $attendantFilter > 0 ? (string)$attendantFilter : '',
    'q' => $searchQuery,
    'chatInstance' => $chatInstance,
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) . ';';
// Nome do atendente logado para a assinatura (*Nome*) das mensagens
echo 'window.chatSignatureName = ' . json_encode($chatSignatureName, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) . ';';
echo 'window.chatFilterQS = ' . json_encode($chatFilterQS, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) . ';';
echo 'window.chatName = ' . json_encode($chatName) . ';';
$lastTs = 0;
$lastMsgId = 0;
if (!empty($messages)) {
    foreach ($messages as $m) {
        $ts = (int)($m['timestamp'] ?? $m['message_timestamp'] ?? 0);
        if ($ts > $lastTs) $lastTs = $ts;
        $mid = (int)($m['id'] ?? 0);
        if ($mid > $lastMsgId) $lastMsgId = $mid;
    }
}
echo 'window.lastTimestamp = ' . $lastTs . ';';
echo 'window.lastMsgId = ' . $lastMsgId . ';';
echo 'if (typeof startChatPolling === "function") startChatPolling();';
echo 'console.log("✅ Chat configurado - ID:", window.chatId, "| Nome:", window.chatName);';

// Marcar mensagens como lidas quando chat for aberto
if (!empty($selectedChat)) {
    echo '
// Marcar mensagens como lidas automaticamente
if (window.chatId) {
    fetch("/chat_mark_read.php", {
        method: "POST",
        headers: {
            "Content-Type": "application/x-www-form-urlencoded",
        },
        body: "chat_id=" + encodeURIComponent(window.chatId) + "&instance=" + encodeURIComponent(chatCurrentInstance())
    })
    .then(response => response.json())
    .then(data => {
        if (data.success && data.marked > 0) {
            console.log("✅ Mensagens marcadas como lidas:", data.marked);
        }
    })
    .catch(error => console.error("Erro ao marcar como lido:", error));
}
';
}
echo '
// Função auxiliar para abrir modal a partir da demanda selecionada
async function openSelectProfessionalModalFromDemand() {
    const demandSelect = document.getElementById("demandSelect");
    if (!demandSelect) return;
    
    const selectedOption = demandSelect.options[demandSelect.selectedIndex];
    const professionalId = selectedOption ? selectedOption.dataset.userId : null;
    
    await openSelectProfessionalModal(professionalId);
}

// Função para abrir modal de seleção de profissional
async function openSelectProfessionalModal(professionalId = null) {
    const demandSelect = document.getElementById("demandSelect");
    const demandId = demandSelect ? demandSelect.value : "";
    
    if (!demandId) {
        alert("⚠️ Busque e escolha um card de captação acima antes de continuar");
        // O <select> fica oculto: destaca o campo de busca dos cards.
        const demandField = document.getElementById("demandSearch") || demandSelect;
        if (demandField) {
            demandField.focus();
            demandField.style.border = "2px solid #f59e0b";
            setTimeout(() => { demandField.style.border = ""; }, 2000);
        }
        return;
    }

    // Limpa a busca do profissional (senão o pré-preenchimento pode não achar a opção)
    if (typeof selectFilterReset === "function") {
        selectFilterReset(document.getElementById("selectProfModalProfessional"));
    }
    
    const chatId = window.chatId || "";
    if (!chatId) {
        alert("Erro: Chat não identificado");
        return;
    }
    
    // Preencher dados do modal
    document.getElementById("selectProfModalDemandId").value = demandId;
    document.getElementById("selectProfModalChatJid").value = chatId;
    
    // Buscar dados da demanda para pré-preencher campos
    try {
        const response = await fetch("/api/get_demand_data.php?demand_id=" + demandId);
        const data = await response.json();
        
        if (data.success) {
            // Pré-preencher e-mail da operadora (origin_email)
            const emailInput = document.querySelector("#selectProfessionalModal input[name=\'operator_email\']");
            if (emailInput && data.origin_email) {
                emailInput.value = data.origin_email;
            }
            
            // Pré-preencher especialidade
            if (data.specialty_id) {
                const specSelect = document.getElementById("selectProfSpecialtyId");
                if (specSelect) {
                    specSelect.value = data.specialty_id;
                    // Carregar serviços da especialidade
                    await loadSpecialtyServices();
                }
            }
            
            // Pré-preencher frequência
            if (data.frequency) {
                const freqSelect = document.getElementById("selectProfFrequency");
                if (freqSelect) {
                    // Tentar mapear o texto da frequência para o valor do select
                    const freqMap = {
                        "1x/semana": "weekly", "1 vez por semana": "weekly", "semanal": "weekly",
                        "2x/semana": "weekly", "2 vezes por semana": "weekly",
                        "3x/semana": "weekly", "3 vezes por semana": "weekly",
                        "diário": "daily", "diaria": "daily",
                        "quinzenal": "biweekly", "2x/mês": "biweekly",
                        "mensal": "monthly", "1x/mês": "monthly"
                    };
                    const freqLower = data.frequency.toLowerCase();
                    const mappedFreq = freqMap[freqLower] || "weekly";
                    freqSelect.value = mappedFreq;
                    
                    // Extrair sessões por semana do texto (ex: "3 sessões por semana" → 3)
                    const sessMatch = data.frequency.match(/(\d+)/);
                    if (sessMatch) {
                        const sessPerWeek = document.getElementById("selectProfSessionsPerWeek");
                        if (sessPerWeek) sessPerWeek.value = sessMatch[1];
                    }
                }
            }
        }
    } catch (error) {
        console.error("Erro ao buscar dados da demanda:", error);
    }
    
    // Se profissional foi passado, pré-selecionar
    if (professionalId) {
        const profSelect = document.getElementById("selectProfModalProfessional");
        if (profSelect) {
            profSelect.value = professionalId;
            // Carregar especialidade e serviços do profissional
            await loadProfessionalData(professionalId);
        }
    }
    
    // Abrir modal
    const modal = document.getElementById("selectProfessionalModal");
    if (modal) {
        modal.style.display = "flex";
        // Calcular totais ao abrir
        setTimeout(() => calculateTotals(), 100);
    }
}

function closeSelectProfessionalModal() {
    const modal = document.getElementById("selectProfessionalModal");
    if (modal) {
        modal.style.display = "none";
    }
}

// Função para carregar dados do profissional (especialidade e serviços)
async function loadProfessionalData(professionalId) {
    if (!professionalId) return;
    
    try {
        // Buscar dados do profissional
        const response = await fetch("/api/get_professional_data.php?user_id=" + professionalId);
        const data = await response.json();
        
        if (data.success) {
            // Pré-selecionar especialidade
            const specialtySelect = document.getElementById("selectProfSpecialtyId");
            if (specialtySelect && data.specialty_id) {
                specialtySelect.value = data.specialty_id;
                // Carregar serviços dessa especialidade
                await loadSpecialtyServices();
                
                // Se houver um serviço padrão do profissional, selecionar
                if (data.specialty_service_id) {
                    const serviceSelect = document.getElementById("selectProfSpecialtyServiceId");
                    if (serviceSelect) {
                        // Aguardar um pouco para garantir que os serviços foram carregados
                        setTimeout(() => {
                            serviceSelect.value = data.specialty_service_id;
                            loadServiceDetails();
                        }, 200);
                    }
                }
            }
        }
    } catch (error) {
        console.error("Erro ao buscar dados do profissional:", error);
    }
}

// Função para carregar serviços da especialidade selecionada
async function loadSpecialtyServices() {
    const specialtySelect = document.getElementById("selectProfSpecialtyId");
    const serviceSelect = document.getElementById("selectProfSpecialtyServiceId");
    
    if (!specialtySelect || !serviceSelect) return;
    
    const specialtyId = specialtySelect.value;
    
    if (!specialtyId) {
        serviceSelect.innerHTML = "<option value=\'\'>Selecione a especialidade primeiro...</option>";
        return;
    }
    
    try {
        const response = await fetch("/api/get_specialty_services.php?specialty_id=" + specialtyId);
        const data = await response.json();
        
        if (data.success && data.services) {
            serviceSelect.innerHTML = "<option value=\'\'>Selecione um serviço...</option>";
            let defaultOption = null;
            data.services.forEach(service => {
                const option = document.createElement("option");
                option.value = service.id;
                option.textContent = service.service_name + " - R$ " + parseFloat(service.base_value).toFixed(2);
                option.dataset.value = service.base_value;
                serviceSelect.appendChild(option);
                // Serviço padrão da captação: Atendimento Domiciliar (R$ 0,00).
                if (!defaultOption && /atendimento\s+domiciliar/i.test(String(service.service_name || "")) && parseFloat(service.base_value) === 0) {
                    defaultOption = option;
                }
            });
            // Achou o padrão: já seleciona e esconde o campo (a equipe não precisa preencher).
            // Não achou: o campo continua visível para escolher à mão.
            const serviceBlock = document.getElementById("selectProfServiceBlock");
            if (defaultOption) {
                serviceSelect.value = defaultOption.value;
                if (serviceBlock) serviceBlock.style.display = "none";
            } else if (serviceBlock) {
                serviceBlock.style.display = "";
            }
        } else {
            serviceSelect.innerHTML = "<option value=\'\'>Nenhum serviço cadastrado para esta especialidade</option>";
        }
    } catch (error) {
        console.error("Erro ao buscar serviços da especialidade:", error);
        serviceSelect.innerHTML = "<option value=\'\'>Erro ao carregar serviços</option>";
    }
}

// Função para carregar detalhes do serviço selecionado
function loadServiceDetails() {
    const serviceSelect = document.getElementById("selectProfSpecialtyServiceId");
    if (!serviceSelect) return;
    
    const selectedOption = serviceSelect.options[serviceSelect.selectedIndex];
    if (!selectedOption || !selectedOption.value) return;
    
    const baseValue = parseFloat(selectedOption.dataset.value) || 0;
    
    // Preencher valor acordado com o valor base do serviço
    const agreedInput = document.getElementById("selectProfAgreedValue");
    if (agreedInput && baseValue > 0) {
        agreedInput.value = baseValue.toFixed(2);
        // Recalcular totais
        calculateTotals();
    }
}

// Função para calcular número de sessões baseado na frequência e duração
function calculateSessions() {
    const frequencySelect = document.getElementById("selectProfFrequency");
    const durationInput = document.getElementById("selectProfDurationWeeks");
    const sessionsPerWeekInput = document.getElementById("selectProfSessionsPerWeek");
    const sessionsInput = document.getElementById("selectProfTotalSessions");
    
    if (!frequencySelect || !durationInput || !sessionsInput || !sessionsPerWeekInput) return;
    
    const frequency = frequencySelect.value;
    const durationWeeks = parseFloat(durationInput.value) || 0;
    const sessionsPerWeek = parseFloat(sessionsPerWeekInput.value) || 1;
    
    if (durationWeeks <= 0) {
        sessionsInput.value = "";
        calculateTotals();
        return;
    }
    
    // Calcular total de sessões
    let totalSessions = 0;
    
    switch(frequency) {
        case "daily":
            // Diária: sessões por semana (máx 5 dias úteis) × duração
            totalSessions = Math.round(Math.min(sessionsPerWeek, 5) * durationWeeks);
            break;
        case "weekly":
            // Semanal: sessões por semana × duração
            totalSessions = Math.round(sessionsPerWeek * durationWeeks);
            break;
        case "biweekly":
            // Quinzenal: sessões por semana × duração / 2
            totalSessions = Math.round((sessionsPerWeek * durationWeeks) / 2);
            break;
        case "monthly":
            // Mensal: sessões por semana × duração / 4
            totalSessions = Math.round((sessionsPerWeek * durationWeeks) / 4);
            break;
        default:
            totalSessions = Math.round(sessionsPerWeek * durationWeeks);
    }
    
    sessionsInput.value = totalSessions;
    
    console.log("Calculando sessões:", {frequency, durationWeeks, sessionsPerWeek, totalSessions});
    
    // Recalcular totais financeiros
    calculateTotals();
}

// Função para calcular totais automaticamente
function calculateTotals() {
    const sessionsInput = document.getElementById("selectProfTotalSessions");
    const agreedInput = document.getElementById("selectProfAgreedValue");
    const proposalInput = document.getElementById("selectProfProposalValue");
    
    const totalSessions = sessionsInput ? parseFloat(sessionsInput.value) || 0 : 0;
    const agreedValue = agreedInput ? parseFloat(agreedInput.value) || 0 : 0;
    const proposalValue = proposalInput ? parseFloat(proposalInput.value) || 0 : 0;
    
    const totalCost = totalSessions * agreedValue;
    const totalRevenue = totalSessions * proposalValue;
    
    console.log("Calculando totais:", {totalSessions, agreedValue, proposalValue, totalCost, totalRevenue});
    
    // Formatar valores em BRL
    const formatter = new Intl.NumberFormat("pt-BR", {
        style: "currency",
        currency: "BRL"
    });
    
    const costElement = document.getElementById("totalCost");
    const revenueElement = document.getElementById("totalRevenue");
    
    if (costElement) costElement.textContent = formatter.format(totalCost);
    if (revenueElement) revenueElement.textContent = formatter.format(totalRevenue);
}

// Função para transcrever áudio
async function transcribeAudio(messageId) {
    const btn = document.getElementById("transcribe-btn-" + messageId);
    const area = document.getElementById("transcription-area-" + messageId);
    
    if (!btn || !area) return;
    
    // Desabilitar botão e mostrar loading
    btn.disabled = true;
    btn.innerHTML = "⏳ Transcrevendo...";
    btn.style.opacity = "0.6";
    
    try {
        const formData = new FormData();
        formData.append("message_id", messageId);
        
        const response = await fetch("/chat_transcribe_audio.php", {
            method: "POST",
            body: formData
        });
        
        const result = await response.json();
        
        if (result.success) {
            // Substituir botão pela transcrição
            area.innerHTML = "<div style=\"font-size:13px;color:hsl(var(--muted-foreground));font-style:italic;\">📝 " + escapeHtml(result.transcription) + "</div>";
            
            if (result.cached) {
                console.log("✅ Transcrição carregada do cache");
            } else {
                console.log("✅ Transcrição concluída via Whisper API");
            }
        } else {
            // Mostrar erro
            area.innerHTML = "<div style=\"font-size:12px;color:#f48771;\">❌ Erro: " + escapeHtml(result.error) + "</div>";
            console.error("Erro na transcrição:", result.error);
        }
    } catch (error) {
        // Restaurar botão em caso de erro
        btn.disabled = false;
        btn.innerHTML = "🎤 Transcrever Áudio";
        btn.style.opacity = "1";
        console.error("Erro ao transcrever:", error);
        alert("Erro ao transcrever áudio. Tente novamente.");
    }
}

// Função auxiliar para escapar HTML
function escapeHtml(text) {
    const div = document.createElement("div");
    div.textContent = text;
    return div.innerHTML;
}

// Função para salvar informações de captação
function saveCaptureInfo() {
    const chatId = window.chatId || "";
    const captureStatus = document.getElementById("captureStatus")?.value || "";
    const captureType = document.getElementById("captureType")?.value || "";
    const captureNotes = document.getElementById("captureNotes")?.value || "";
    
    if (!chatId) {
        alert("Erro: Chat não identificado");
        return;
    }
    
    // Preparar dados
    const formData = new FormData();
    formData.append("chat_id", chatId);
    formData.append("status", captureStatus);
    formData.append("type", captureType);
    formData.append("notes", captureNotes);
    
    // Enviar para servidor
    fetch("/chat_save_capture_info.php", {
        method: "POST",
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            alert("✅ Informações salvas com sucesso!");
        } else {
            alert("❌ Erro ao salvar: " + (data.error || "Erro desconhecido"));
        }
    })
    .catch(error => {
        console.error("Erro ao salvar informações:", error);
        alert("❌ Erro ao salvar informações. Tente novamente.");
    });
}

// Função para cadastrar profissional (abre o pré-cadastro rápido, sem sair do chat)
function cadastrarProfissional() {
    const chatId = window.chatId || "";
    if (!chatId) {
        alert("Erro: Chat não identificado");
        return;
    }
    if (typeof openQuickProfModal === "function") {
        openQuickProfModal();
    } else {
        // Fallback: se o modal não estiver disponível, usa o cadastro completo em nova aba.
        const chatName = window.chatName || "";
        const phone = chatId.replace("@s.whatsapp.net", "").replace("@c.us", "").replace("@g.us", "");
        window.open("/users_create.php?role=profissional&phone=" + encodeURIComponent(phone) + "&name=" + encodeURIComponent(chatName), "_blank");
    }
}

// Função para cadastrar paciente (pré-cadastro rápido via popup)
function cadastrarPaciente() {
    const chatId = window.chatId || "";
    if (!chatId) {
        alert("Erro: Chat não identificado");
        return;
    }
    if (typeof openQuickPatientModal === "function") {
        openQuickPatientModal();
    } else {
        // Fallback: cadastro completo em nova aba.
        const chatName = window.chatName || "";
        const phone = chatId.replace("@s.whatsapp.net", "").replace("@c.us", "");
        window.open("/patients_create.php?phone=" + encodeURIComponent(phone) + "&name=" + encodeURIComponent(chatName), "_blank");
    }
}

// ============================================
// RESPOSTAS RÁPIDAS (Quick Replies)
// ============================================
var _quickReplies = [];
var _qrCanManageGlobal = false;
var _qrActiveIndex = -1;
var _qrFiltered = [];

// Carregar respostas rápidas do servidor
async function loadQuickReplies() {
    try {
        const resp = await fetch("/quick_replies_api.php?action=list");
        const data = await resp.json();
        if (data.ok) {
            _quickReplies = data.items || [];
            _qrCanManageGlobal = !!data.can_manage_global;
        }
    } catch (e) {
        console.error("Erro ao carregar respostas rápidas:", e);
    }
}

function getQuickInput() {
    return document.getElementById("chatMessageInput");
}
function getQuickDropdown() {
    return document.getElementById("quickRepliesDropdown");
}

// Mostrar dropdown filtrando pelo termo digitado após a "/"
function showQuickRepliesDropdown(filterTerm) {
    const dropdown = getQuickDropdown();
    if (!dropdown) return;

    const term = (filterTerm || "").toLowerCase();
    _qrFiltered = _quickReplies.filter(function(qr) {
        return qr.title.toLowerCase().indexOf(term) !== -1
            || qr.content.toLowerCase().indexOf(term) !== -1;
    });

    if (_qrFiltered.length === 0) {
        dropdown.innerHTML = "<div class=\"qr-empty\">Nenhuma resposta rápida encontrada. Clique no ícone ao lado para cadastrar.</div>";
        dropdown.style.display = "block";
        _qrActiveIndex = -1;
        return;
    }

    let html = "";
    _qrFiltered.forEach(function(qr, idx) {
        const scopeLabel = qr.scope === "global" ? "Global" : "Minha";
        const scopeClass = qr.scope === "global" ? "qr-scope-global" : "qr-scope-individual";
        const preview = qr.content.length > 60 ? qr.content.substring(0, 60) + "..." : qr.content;
        html += "<div class=\"qr-item" + (idx === 0 ? " qr-active" : "") + "\" data-idx=\"" + idx + "\" onclick=\"selectQuickReply(" + idx + ")\">";
        html += "<div class=\"qr-item-title\">" + escapeHtml(qr.title) + " <span class=\"qr-item-scope " + scopeClass + "\">" + scopeLabel + "</span></div>";
        html += "<div class=\"qr-item-content\">" + escapeHtml(preview) + "</div>";
        html += "</div>";
    });
    dropdown.innerHTML = html;
    dropdown.style.display = "block";
    _qrActiveIndex = 0;
}

function hideQuickRepliesDropdown() {
    const dropdown = getQuickDropdown();
    if (dropdown) dropdown.style.display = "none";
    _qrActiveIndex = -1;
    _qrFiltered = [];
}

// Selecionar uma resposta: preenche o campo (usuário revisa e envia)
function selectQuickReply(idx) {
    const input = getQuickInput();
    if (!input || !_qrFiltered[idx]) return;
    input.value = _qrFiltered[idx].content;
    hideQuickRepliesDropdown();
    input.focus();
    // Ajustar altura do textarea
    input.style.height = "auto";
    input.style.height = Math.min(input.scrollHeight, 120) + "px";
}

// Detectar "/" no início do campo e abrir dropdown
function handleQuickInput(e) {
    const input = getQuickInput();
    if (!input) return;
    const val = input.value;
    // Aciona só quando a mensagem começa com "/"
    if (val.charAt(0) === "/") {
        const term = val.substring(1);
        showQuickRepliesDropdown(term);
    } else {
        hideQuickRepliesDropdown();
    }
}

// Navegação por teclado no dropdown
function handleQuickKeydown(e) {
    const dropdown = getQuickDropdown();
    if (!dropdown || dropdown.style.display === "none") return;
    if (_qrFiltered.length === 0) return;

    if (e.key === "ArrowDown") {
        e.preventDefault();
        _qrActiveIndex = (_qrActiveIndex + 1) % _qrFiltered.length;
        updateQuickActive();
    } else if (e.key === "ArrowUp") {
        e.preventDefault();
        _qrActiveIndex = (_qrActiveIndex - 1 + _qrFiltered.length) % _qrFiltered.length;
        updateQuickActive();
    } else if (e.key === "Enter") {
        // Enter seleciona a resposta ativa (não envia)
        e.preventDefault();
        if (_qrActiveIndex >= 0) selectQuickReply(_qrActiveIndex);
    } else if (e.key === "Escape") {
        hideQuickRepliesDropdown();
    }
}

function updateQuickActive() {
    const dropdown = getQuickDropdown();
    if (!dropdown) return;
    const items = dropdown.querySelectorAll(".qr-item");
    items.forEach(function(el, i) {
        if (i === _qrActiveIndex) {
            el.classList.add("qr-active");
            el.scrollIntoView({block: "nearest"});
        } else {
            el.classList.remove("qr-active");
        }
    });
}

// ---- Modal de gerenciamento ----
function openQuickRepliesManager() {
    let overlay = document.getElementById("qrModalOverlay");
    if (!overlay) {
        overlay = document.createElement("div");
        overlay.id = "qrModalOverlay";
        overlay.className = "qr-modal-overlay";
        overlay.innerHTML = ""
            + "<div class=\"qr-modal\">"
            + "  <div class=\"qr-modal-header\">"
            + "    <div style=\"font-size:17px;font-weight:700;color:#111b21\">Respostas Rápidas</div>"
            + "    <button onclick=\"closeQuickRepliesManager()\" style=\"background:none;border:none;font-size:22px;cursor:pointer;color:#54656f\">&times;</button>"
            + "  </div>"
            + "  <div class=\"qr-modal-body\">"
            + "    <div style=\"font-weight:700;margin-bottom:8px;color:#111b21\" id=\"qrFormTitle\">Nova resposta</div>"
            + "    <input type=\"hidden\" id=\"qrEditId\" value=\"\">"
            + "    <div class=\"qr-form-row\"><input class=\"qr-input\" id=\"qrTitle\" placeholder=\"Título / atalho (ex: saudacao)\" maxlength=\"120\"></div>"
            + "    <div class=\"qr-form-row\"><textarea class=\"qr-input\" id=\"qrContent\" rows=\"3\" placeholder=\"Conteúdo da mensagem\"></textarea></div>"
            + "    <div class=\"qr-form-row\" id=\"qrScopeRow\"></div>"
            + "    <div class=\"qr-form-row\">"
            + "      <button class=\"qr-btn qr-btn-primary\" onclick=\"saveQuickReply()\">Salvar</button>"
            + "      <button class=\"qr-btn qr-btn-secondary\" onclick=\"resetQuickReplyForm()\">Limpar</button>"
            + "    </div>"
            + "    <hr style=\"border:none;border-top:1px solid #e9edef;margin:16px 0\">"
            + "    <div style=\"font-weight:700;margin-bottom:8px;color:#111b21\">Cadastradas</div>"
            + "    <div id=\"qrList\"></div>"
            + "  </div>"
            + "</div>";
        document.body.appendChild(overlay);
        overlay.addEventListener("click", function(e) {
            if (e.target === overlay) closeQuickRepliesManager();
        });
    }
    // Renderizar o seletor de escopo conforme permissão
    const scopeRow = document.getElementById("qrScopeRow");
    if (_qrCanManageGlobal) {
        scopeRow.innerHTML = "<select class=\"qr-input\" id=\"qrScope\"><option value=\"individual\">Individual (só eu)</option><option value=\"global\">Global (todos autorizados)</option></select>";
    } else {
        scopeRow.innerHTML = "<input type=\"hidden\" id=\"qrScope\" value=\"individual\"><div style=\"font-size:12px;color:#667781\">Resposta individual (visível apenas para você)</div>";
    }
    overlay.classList.add("show");
    renderQuickRepliesList();
}

function closeQuickRepliesManager() {
    const overlay = document.getElementById("qrModalOverlay");
    if (overlay) overlay.classList.remove("show");
}

function resetQuickReplyForm() {
    document.getElementById("qrEditId").value = "";
    document.getElementById("qrTitle").value = "";
    document.getElementById("qrContent").value = "";
    const scope = document.getElementById("qrScope");
    if (scope && scope.tagName === "SELECT") scope.value = "individual";
    document.getElementById("qrFormTitle").textContent = "Nova resposta";
}

function renderQuickRepliesList() {
    const list = document.getElementById("qrList");
    if (!list) return;
    if (_quickReplies.length === 0) {
        list.innerHTML = "<div class=\"qr-empty\">Nenhuma resposta cadastrada ainda.</div>";
        return;
    }
    let html = "";
    _quickReplies.forEach(function(qr) {
        const scopeLabel = qr.scope === "global" ? "Global" : "Minha";
        const scopeClass = qr.scope === "global" ? "qr-scope-global" : "qr-scope-individual";
        // Só pode editar/excluir se for individual OU se puder gerenciar global
        const canEdit = qr.scope === "individual" || _qrCanManageGlobal;
        html += "<div class=\"qr-list-item\">";
        html += "<div class=\"qr-item-title\">" + escapeHtml(qr.title) + " <span class=\"qr-item-scope " + scopeClass + "\">" + scopeLabel + "</span></div>";
        html += "<div style=\"font-size:13px;color:#54656f;margin:6px 0;white-space:pre-wrap\">" + escapeHtml(qr.content) + "</div>";
        if (canEdit) {
            html += "<div style=\"display:flex;gap:8px\">";
            html += "<button class=\"qr-btn qr-btn-secondary\" onclick=\"editQuickReply(" + qr.id + ")\">Editar</button>";
            html += "<button class=\"qr-btn qr-btn-danger\" onclick=\"deleteQuickReply(" + qr.id + ")\">Excluir</button>";
            html += "</div>";
        }
        html += "</div>";
    });
    list.innerHTML = html;
}

function editQuickReply(id) {
    const qr = _quickReplies.find(function(x) { return x.id === id; });
    if (!qr) return;
    document.getElementById("qrEditId").value = qr.id;
    document.getElementById("qrTitle").value = qr.title;
    document.getElementById("qrContent").value = qr.content;
    const scope = document.getElementById("qrScope");
    if (scope && scope.tagName === "SELECT") scope.value = qr.scope;
    document.getElementById("qrFormTitle").textContent = "Editar resposta";
    document.getElementById("qrTitle").focus();
}

async function saveQuickReply() {
    const id = document.getElementById("qrEditId").value;
    const title = document.getElementById("qrTitle").value.trim();
    const content = document.getElementById("qrContent").value.trim();
    const scope = document.getElementById("qrScope").value;

    if (!title || !content) {
        alert("Preencha título e conteúdo.");
        return;
    }

    const formData = new FormData();
    formData.append("action", id ? "update" : "create");
    if (id) formData.append("id", id);
    formData.append("title", title);
    formData.append("content", content);
    formData.append("scope", scope);

    try {
        const resp = await fetch("/quick_replies_api.php", { method: "POST", body: formData });
        const data = await resp.json();
        if (data.ok) {
            await loadQuickReplies();
            resetQuickReplyForm();
            renderQuickRepliesList();
        } else {
            alert("Erro: " + (data.error || "desconhecido"));
        }
    } catch (e) {
        alert("Erro ao salvar resposta rápida.");
    }
}

async function deleteQuickReply(id) {
    if (!confirm("Excluir esta resposta rápida?")) return;
    const formData = new FormData();
    formData.append("action", "delete");
    formData.append("id", id);
    try {
        const resp = await fetch("/quick_replies_api.php", { method: "POST", body: formData });
        const data = await resp.json();
        if (data.ok) {
            await loadQuickReplies();
            renderQuickRepliesList();
        } else {
            alert("Erro: " + (data.error || "desconhecido"));
        }
    } catch (e) {
        alert("Erro ao excluir resposta rápida.");
    }
}

// ============================================
// CONCLUSÃO DE CONVERSA
// ============================================
async function setConversationStatus(status) {
    const chatId = window.chatId || new URLSearchParams(window.location.search).get("chat") || "";
    if (!chatId) {
        alert("Selecione uma conversa primeiro.");
        return;
    }
    const formData = new FormData();
    formData.append("chat_id", chatId);
    formData.append("status", status);
    try {
        const resp = await fetch("/chat_conclude.php", { method: "POST", body: formData });
        const data = await resp.json();
        if (data.success) {
            // Recarregar para atualizar a listagem (a conversa sai da aba atual),
            // mantendo os filtros da lista
            window.location.href = chatListUrl();
        } else {
            alert("Erro: " + (data.error || "desconhecido"));
        }
    } catch (e) {
        alert("Erro ao atualizar a conversa.");
    }
}

function concludeConversation() {
    if (!confirm("Concluir esta conversa? Ela sairá dos atendimentos ativos e irá para a aba Concluídos.")) return;
    setConversationStatus("resolvido");
}

function reopenConversation() {
    setConversationStatus("aguardando");
}

// Função usada pelo <select> de status no painel lateral
function updateStatus(status) {
    setConversationStatus(status);
}

// FILTRO POR WHATSAPP: recarrega a lista filtrando pela instância escolhida,
// preservando aba, atendente e busca. "Todos WhatsApp" manda instance vazio
// para limpar o filtro guardado na sessão.
function filterByInstance(instanceName) {
    window.location.href = chatListUrl({ instance: instanceName || "" });
}

// FILTRO POR ATENDENTE: recarrega a lista filtrando pelo atendente escolhido,
// preservando aba, WhatsApp e busca.
function filterByAttendant(attendantId) {
    window.location.href = chatListUrl({ attendant: (attendantId && attendantId !== "0") ? attendantId : "0" });
}

// ATRIBUIR ATENDENTE: define o atendente responsável pela conversa aberta.
async function assignAttendant(attendantId) {
    const chatId = window.chatId || new URLSearchParams(window.location.search).get("chat") || "";
    if (!chatId) {
        alert("Nenhuma conversa selecionada.");
        return;
    }
    const formData = new FormData();
    formData.append("chat_id", chatId);
    formData.append("attendant_id", attendantId || "0");
    try {
        const resp = await fetch("/chat_assign_attendant.php", { method: "POST", body: formData });
        const data = await resp.json();
        if (!data.success) {
            alert("Erro ao atribuir atendente: " + (data.error || "desconhecido"));
        }
        // Não recarrega a página: a mudança já foi persistida e o select reflete a escolha.
    } catch (e) {
        alert("Erro ao atribuir atendente.");
    }
}

// AGENDA DE CONTATOS: edição inline do nome do contato no painel de informações.
function startEditContactName() {
    const view = document.getElementById("contactNameView");
    const edit = document.getElementById("contactNameEdit");
    if (!view || !edit) return;
    view.style.display = "none";
    edit.style.display = "block";
    const input = document.getElementById("contactNameInput");
    if (input) { input.focus(); input.select(); }
}

function cancelEditContactName() {
    const view = document.getElementById("contactNameView");
    const edit = document.getElementById("contactNameEdit");
    if (!view || !edit) return;
    edit.style.display = "none";
    view.style.display = "block";
}

async function saveContactName() {
    const chatId = window.chatId || new URLSearchParams(window.location.search).get("chat") || "";
    if (!chatId) {
        alert("Nenhuma conversa selecionada.");
        return;
    }
    const input = document.getElementById("contactNameInput");
    const customName = input ? input.value.trim() : "";

    const formData = new FormData();
    formData.append("chat_id", chatId);
    formData.append("custom_name", customName);
    try {
        const resp = await fetch("/chat_update_contact_name.php", { method: "POST", body: formData });
        const data = await resp.json();
        if (data.success) {
            // Recarregar para refletir o novo nome na lista e no painel
            window.location.reload();
        } else {
            alert("Erro ao salvar nome: " + (data.error || "desconhecido"));
        }
    } catch (e) {
        alert("Erro ao salvar o nome do contato.");
    }
}

// Inicializar respostas rápidas quando a página carregar
document.addEventListener("DOMContentLoaded", function() {
    loadQuickReplies();
    const input = getQuickInput();
    if (input) {
        input.addEventListener("input", handleQuickInput);
        input.addEventListener("keydown", handleQuickKeydown);
    }
    // Fechar dropdown ao clicar fora
    document.addEventListener("click", function(e) {
        const dropdown = getQuickDropdown();
        const inp = getQuickInput();
        if (dropdown && inp && e.target !== inp && !dropdown.contains(e.target)) {
            hideQuickRepliesDropdown();
        }
    });
});
';
echo '</script>';

view_footer();
