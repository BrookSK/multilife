<?php

declare(strict_types=1);

/**
 * Helpers para multi-instância WhatsApp.
 * 
 * Cada usuário pode ter sua própria conexão WhatsApp (instância na API do WhatsApp).
 * Se não tiver, usa a instância padrão da plataforma (is_default=1 ou admin_settings).
 * 
 * Na criação de grupos, TODOS os números conectados (de todas as instâncias ativas)
 * são adicionados como participantes para garantir presença em todos os grupos.
 */

/**
 * Retorna todos os números de telefone de instâncias WhatsApp ativas e conectadas.
 * Usado para adicionar todos os números como participantes/admins nos grupos criados.
 *
 * @return array<string> Array de números formatados (ex: ['5517991253062', '5511999887766'])
 */
function whatsapp_get_all_connected_numbers(): array
{
    $numbers = [];

    // Buscar todas as instâncias ativas que têm número de telefone cadastrado
    $stmt = db()->prepare("
        SELECT owner_number, owner_phone_formatted 
        FROM whatsapp_instances 
        WHERE status = 'active' 
        AND (connection_status = 'connected' OR connection_status IS NULL)
        AND (owner_number IS NOT NULL AND owner_number != '')
    ");
    $stmt->execute();
    $rows = $stmt->fetchAll();

    foreach ($rows as $row) {
        // Preferir o campo formatado, senão limpar o owner_number
        $phone = trim((string)($row['owner_phone_formatted'] ?? ''));
        if ($phone === '') {
            $phone = preg_replace('/\D+/', '', (string)($row['owner_number'] ?? ''));
        }

        if ($phone === '') {
            continue;
        }

        // Garantir formato com DDI (55...)
        if (strlen($phone) === 10 || strlen($phone) === 11) {
            $phone = '55' . $phone;
        }

        if (strlen($phone) >= 12) {
            $numbers[] = $phone;
        }
    }

    // Fallback: incluir o número admin configurado nas settings (instância padrão)
    $adminPhone = trim((string)wa_setting('admin_phone', ''));
    if ($adminPhone !== '') {
        $adminPhone = preg_replace('/\D+/', '', $adminPhone);
        if (strlen($adminPhone) === 10 || strlen($adminPhone) === 11) {
            $adminPhone = '55' . $adminPhone;
        }
        if (strlen($adminPhone) >= 12 && !in_array($adminPhone, $numbers, true)) {
            $numbers[] = $adminPhone;
        }
    }

    return array_values(array_unique($numbers));
}

/**
 * Retorna a instância WhatsApp de um usuário específico.
 * Se o usuário não tiver instância própria conectada, retorna a instância padrão da plataforma.
 *
 * @param int|null $userId ID do usuário (null = retorna a padrão)
 * @return array{instance_name: string, token: string, owner_number: string, is_default: bool}|null
 */
function whatsapp_get_user_instance(?int $userId = null): ?array
{
    // Se passou userId, tentar buscar instância do usuário.
    // Considera tanto o vínculo N:N (whatsapp_instance_users) quanto a coluna
    // legada whatsapp_instances.user_id, para compatibilidade.
    if ($userId !== null && $userId > 0) {
        $stmt = db()->prepare("
            SELECT wi.instance_name, wi.token, wi.owner_number, wi.owner_phone_formatted, wi.is_default, wi.connection_status
            FROM whatsapp_instances wi
            LEFT JOIN whatsapp_instance_users wiu ON wiu.instance_id = wi.id AND wiu.user_id = :uid
            WHERE (wiu.user_id = :uid2 OR wi.user_id = :uid3)
            AND wi.status = 'active'
            AND (wi.connection_status = 'connected' OR wi.connection_status IS NULL)
            ORDER BY (wi.connection_status = 'connected') DESC, wi.id DESC
            LIMIT 1
        ");
        $stmt->execute(['uid' => $userId, 'uid2' => $userId, 'uid3' => $userId]);
        $row = $stmt->fetch();

        if ($row) {
            return [
                'instance_name' => (string)$row['instance_name'],
                'token' => (string)($row['token'] ?? ''),
                'owner_number' => (string)($row['owner_phone_formatted'] ?: $row['owner_number'] ?: ''),
                'is_default' => false,
            ];
        }

        // O usuário TEM WhatsApp vinculado, mas o status gravado não está "connected"
        // (pode estar desatualizado). Usa o dele mesmo assim: cair na instância
        // padrão misturava conversas (ex.: captadora enviando pelo WhatsApp do
        // Financeiro). Se estiver mesmo desconectado, o envio falha com aviso.
        $stmt = db()->prepare("
            SELECT wi.instance_name, wi.token, wi.owner_number, wi.owner_phone_formatted
            FROM whatsapp_instances wi
            LEFT JOIN whatsapp_instance_users wiu ON wiu.instance_id = wi.id AND wiu.user_id = :uid
            WHERE (wiu.user_id = :uid2 OR wi.user_id = :uid3)
            AND wi.status = 'active'
            ORDER BY wi.id DESC
            LIMIT 1
        ");
        $stmt->execute(['uid' => $userId, 'uid2' => $userId, 'uid3' => $userId]);
        $row = $stmt->fetch();
        if ($row) {
            return [
                'instance_name' => (string)$row['instance_name'],
                'token' => (string)($row['token'] ?? ''),
                'owner_number' => (string)($row['owner_phone_formatted'] ?: $row['owner_number'] ?: ''),
                'is_default' => false,
            ];
        }
    }

    // Fallback: buscar instância padrão (is_default=1)
    $stmt = db()->prepare("
        SELECT instance_name, token, owner_number, owner_phone_formatted, is_default, connection_status
        FROM whatsapp_instances 
        WHERE is_default = 1 
        AND status = 'active'
        ORDER BY id ASC 
        LIMIT 1
    ");
    $stmt->execute();
    $row = $stmt->fetch();

    if ($row) {
        return [
            'instance_name' => (string)$row['instance_name'],
            'token' => (string)($row['token'] ?? ''),
            'owner_number' => (string)($row['owner_phone_formatted'] ?: $row['owner_number'] ?: ''),
            'is_default' => true,
        ];
    }

    // Último fallback: usar admin_settings (compatibilidade com versão anterior)
    $instanceName = (string)wa_default_instance();
    if ($instanceName !== '') {
        return [
            'instance_name' => $instanceName,
            'token' => (string)wa_api_key(),
            'owner_number' => '',
            'is_default' => true,
        ];
    }

    return null;
}

/**
 * Instâncias cujas conversas o usuário pode ver no Chat ao Vivo.
 * Admin (super admin): TODAS as instâncias ativas. Demais: só as vinculadas a ele
 * (um WhatsApp pode ser compartilhado por vários usuários, ex.: Captação).
 */
function whatsapp_chat_instances_for_user(int $userId): array
{
    if ($userId > 0 && function_exists('rbac_user_has_role') && rbac_user_has_role($userId, 'admin')) {
        return whatsapp_list_all_instances();
    }
    return whatsapp_list_user_instances($userId);
}

/**
 * Nomes das instâncias (WhatsApps) que o usuário pode ver/usar no chat.
 * Usuário sem vínculo: só a instância que whatsapp_get_user_instance() devolve.
 *
 * @return string[]
 */
function whatsapp_user_instance_names(int $userId): array
{
    static $cache = [];
    if (isset($cache[$userId])) {
        return $cache[$userId];
    }
    $names = [];
    try {
        foreach (whatsapp_chat_instances_for_user($userId) as $i) {
            $n = (string)($i['instance_name'] ?? '');
            if ($n !== '') {
                $names[] = $n;
            }
        }
    } catch (Throwable $e) {
        error_log('[WA] whatsapp_user_instance_names: ' . $e->getMessage());
    }
    if (!$names) {
        $inst = whatsapp_get_user_instance($userId);
        if ($inst && $inst['instance_name'] !== '') {
            $names[] = $inst['instance_name'];
        }
    }
    return $cache[$userId] = array_values(array_unique($names));
}

/**
 * Instância pela qual o usuário deve conversar com um contato (privado).
 * Ordem: a pedida (se for dele) → a da conversa (se for dele) → a dele.
 * Nunca devolve um WhatsApp de outro usuário (ex.: Financeiro para a captação).
 */
function whatsapp_chat_instance_for_user(int $userId, string $jid, string $requested = ''): string
{
    // Grupo: o número que está no grupo e conectado agora (ver whatsapp_group_send_candidates)
    if (strpos($jid, '@g.us') !== false) {
        $groupCandidates = whatsapp_group_send_candidates($userId, $jid, $requested);
        if ($groupCandidates) {
            return $groupCandidates[0];
        }
    }
    $allowed = whatsapp_user_instance_names($userId);
    if ($requested !== '' && in_array($requested, $allowed, true)) {
        return $requested;
    }
    if ($jid !== '' && count($allowed) > 1) {
        try {
            $st = db()->prepare('SELECT instance_name FROM chat_contacts WHERE remote_jid = ? LIMIT 1');
            $st->execute([$jid]);
            $cInst = (string)($st->fetchColumn() ?: '');
            if ($cInst !== '' && in_array($cInst, $allowed, true)) {
                return $cInst;
            }
            $ph = implode(',', array_fill(0, count($allowed), '?'));
            $st = db()->prepare("SELECT instance_name FROM chat_messages WHERE remote_jid = ? AND instance_name IN ($ph)
                                 ORDER BY message_timestamp DESC LIMIT 1");
            $st->execute(array_merge([$jid], $allowed));
            $mInst = (string)($st->fetchColumn() ?: '');
            if ($mInst !== '') {
                return $mInst;
            }
        } catch (Throwable $e) { /* segue com a instância do usuário */ }
    }
    $own = whatsapp_get_user_instance($userId);
    return (string)($own['instance_name'] ?? ($allowed[0] ?? ''));
}

/**
 * O número está conectado agora? No GOWA vale a situação lida do próprio GOWA
 * (gowa_state = 'open'): números antigos que nunca foram aparelhos no GOWA
 * continuam com o connection_status da integração anterior ("connected"), e o
 * envio por eles volta "desconectado no GOWA".
 */
function whatsapp_instance_is_live(string $instanceName): bool
{
    static $cache = [];
    if ($instanceName === '') {
        return false;
    }
    if (array_key_exists($instanceName, $cache)) {
        return $cache[$instanceName];
    }
    $live = false;
    try {
        if (function_exists('wa_instance_provider') && wa_instance_provider($instanceName) === 'gowa' && function_exists('wa_gowa_ensure_schema')) {
            wa_gowa_ensure_schema();
            $st = db()->prepare("SELECT gowa_state FROM whatsapp_instances WHERE instance_name = ? AND status = 'active' ORDER BY id DESC LIMIT 1");
            $st->execute([$instanceName]);
            $live = strtolower((string)($st->fetchColumn() ?: '')) === 'open';
        } else {
            $st = db()->prepare("SELECT connection_status FROM whatsapp_instances WHERE instance_name = ? AND status = 'active' ORDER BY id DESC LIMIT 1");
            $st->execute([$instanceName]);
            $live = in_array(strtolower((string)($st->fetchColumn() ?: '')), ['connected', 'open'], true);
        }
    } catch (Throwable $e) {
        $live = false;
    }
    return $cache[$instanceName] = $live;
}

/**
 * Números do usuário que podem mandar mensagem num grupo, na ordem de preferência:
 * o pedido (filtro/conversa), o dono do grupo (o que a captação usou), o da
 * conversa, os que já mandaram mensagem no grupo, o do usuário e o número dos
 * grupos. Só números da integração dos grupos; os conectados agora vêm primeiro.
 *
 * Antes a escolha olhava só o banco, sem ver a conexão: o envio saía por um número
 * antigo (sem aparelho no GOWA) e voltava "desconectado", mesmo com a captação
 * tendo ido pelo número certo.
 *
 * @return string[]
 */
function whatsapp_group_send_candidates(int $userId, string $groupJid, string $requested = ''): array
{
    $allowed = whatsapp_user_instance_names($userId);
    $order = [];
    $add = static function (string $name) use (&$order, $allowed): void {
        $name = trim($name);
        if ($name !== '' && in_array($name, $allowed, true) && !in_array($name, $order, true)) {
            $order[] = $name;
        }
    };
    $add($requested);
    try {
        $st = db()->prepare("SELECT instance_name FROM whatsapp_groups WHERE evolution_group_jid = ? AND instance_name IS NOT NULL AND instance_name <> '' ORDER BY id DESC LIMIT 1");
        $st->execute([$groupJid]);
        $add((string)($st->fetchColumn() ?: ''));
    } catch (Throwable $e) {}
    try {
        $st = db()->prepare('SELECT instance_name FROM chat_contacts WHERE remote_jid = ? LIMIT 1');
        $st->execute([$groupJid]);
        $add((string)($st->fetchColumn() ?: ''));
    } catch (Throwable $e) {}
    try {
        $st = db()->prepare("SELECT instance_name FROM chat_messages WHERE remote_jid = ? AND instance_name IS NOT NULL AND instance_name <> ''
                             GROUP BY instance_name ORDER BY MAX(from_me) DESC, MAX(id) DESC LIMIT 10");
        $st->execute([$groupJid]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $add((string)$n);
        }
    } catch (Throwable $e) {}
    $own = whatsapp_get_user_instance($userId);
    $add((string)($own['instance_name'] ?? ''));
    if (function_exists('wa_groups_instance')) {
        $add((string)wa_groups_instance());
    }
    // Número de outra integração o roteador trocaria pelo dos grupos: fica de fora
    if (function_exists('wa_instance_is_groups')) {
        $sameProvider = array_values(array_filter($order, static fn($n) => wa_instance_is_groups($n)));
        if ($sameProvider) {
            $order = $sameProvider;
        }
    }
    if (count($order) > 1 && function_exists('wa_provider_in_use') && wa_provider_in_use('gowa')
        && function_exists('wa_gowa_configured') && wa_gowa_configured() && function_exists('wa_gowa_poll_states')) {
        try {
            wa_gowa_poll_states(); // situação de cada número no GOWA (no máximo 1 vez por minuto)
        } catch (Throwable $e) {}
    }
    $live = array_values(array_filter($order, static fn($n) => whatsapp_instance_is_live($n)));
    return array_values(array_merge($live, array_diff($order, $live)));
}

/**
 * O envio falhou porque o número não está conectado (ou não existe) na integração?
 * Nesse caso vale tentar por outro número do grupo.
 */
function whatsapp_send_error_is_session(array $res): bool
{
    $status = (int)($res['status'] ?? 0);
    if ($status >= 200 && $status < 300) {
        return false;
    }
    $text = mb_strtolower((string)($res['body_raw'] ?? '') . ' ' . json_encode($res['json'] ?? null, JSON_UNESCAPED_UNICODE));
    foreach (['desconectado no gowa', 'não existe como aparelho', 'not logged', 'not login', 'not connected', 'device not found',
                 'device_not_found', 'sessionerror', 'no sessions', 'connection closed', 'does not exist'] as $marker) {
        if (str_contains($text, $marker)) {
            return true;
        }
    }
    return false;
}

/**
 * Filtro SQL de mensagens de conversa PRIVADA pelas instâncias do usuário.
 * Grupos não são filtrados (o grupo pode ter sido criado por outra instância).
 * Mensagens sem instância gravada (legado) continuam aparecendo.
 *
 * @return array{0:string,1:array} [trecho SQL iniciando com " AND ...", params]
 */
function whatsapp_messages_instance_filter(int $userId, string $jid, string $onlyInstance = '', string $col = 'instance_name'): array
{
    if (strpos($jid, '@g.us') !== false) {
        return ['', []];
    }
    $allowed = whatsapp_user_instance_names($userId);
    if ($onlyInstance !== '' && in_array($onlyInstance, $allowed, true)) {
        $allowed = [$onlyInstance];
    }
    if (!$allowed) {
        return ['', []];
    }
    $ph = implode(',', array_fill(0, count($allowed), '?'));
    return [" AND ($col IN ($ph) OR $col IS NULL)", $allowed];
}

/**
 * Cria uma instância WhatsAppApi para o usuário (ou padrão se não tiver).
 *
 * @param int|null $userId ID do usuário
 * @return WhatsAppApi
 * @throws RuntimeException se nenhuma instância disponível
 */
function whatsapp_get_api_for_user(?int $userId = null): WhatsAppApi
{
    $inst = whatsapp_get_user_instance($userId);

    if ($inst === null) {
        // Construtor padrão vai usar admin_settings
        return new WhatsAppApi();
    }

    // Se é a instância padrão, pode usar o construtor sem params (vai ler admin_settings)
    if ($inst['is_default']) {
        return new WhatsAppApi();
    }

    // Instância do usuário: usar os mesmos base_url e api_key, mas instance diferente
    $baseUrl = (string)wa_api_base_url();
    $apiKey = (string)wa_api_key();

    return new WhatsAppApi($baseUrl, $apiKey, $inst['instance_name']);
}

/**
 * Retorna todas as instâncias ativas (para listagem/administração).
 *
 * @return array Lista de instâncias com dados do usuário associado
 */
function whatsapp_list_all_instances(): array
{
    $stmt = db()->prepare("
        SELECT wi.*,
               u.name AS user_name, u.email AS user_email,
               (
                   SELECT GROUP_CONCAT(us.name ORDER BY us.name SEPARATOR ', ')
                   FROM whatsapp_instance_users wiu
                   INNER JOIN users us ON us.id = wiu.user_id
                   WHERE wiu.instance_id = wi.id
               ) AS linked_user_names
        FROM whatsapp_instances wi
        LEFT JOIN users u ON u.id = wi.user_id
        WHERE wi.status = 'active'
        ORDER BY wi.is_default DESC, wi.created_at ASC
    ");
    $stmt->execute();
    return $stmt->fetchAll();
}

/**
 * Retorna apenas as instâncias ativas vinculadas a um usuário específico.
 *
 * Considera tanto o vínculo N:N (whatsapp_instance_users) quanto a coluna
 * legada whatsapp_instances.user_id, para compatibilidade. O formato de
 * retorno é o mesmo de whatsapp_list_all_instances().
 *
 * @param int $userId
 * @return array Lista de instâncias vinculadas ao usuário
 */
function whatsapp_list_user_instances(int $userId): array
{
    if ($userId <= 0) {
        return [];
    }

    $stmt = db()->prepare("
        SELECT DISTINCT wi.*,
               u.name AS user_name, u.email AS user_email,
               (
                   SELECT GROUP_CONCAT(us.name ORDER BY us.name SEPARATOR ', ')
                   FROM whatsapp_instance_users wiu2
                   INNER JOIN users us ON us.id = wiu2.user_id
                   WHERE wiu2.instance_id = wi.id
               ) AS linked_user_names
        FROM whatsapp_instances wi
        LEFT JOIN users u ON u.id = wi.user_id
        LEFT JOIN whatsapp_instance_users wiu ON wiu.instance_id = wi.id AND wiu.user_id = :uid
        WHERE wi.status = 'active'
          AND (wiu.user_id = :uid2 OR wi.user_id = :uid3)
        ORDER BY wi.is_default DESC, wi.created_at ASC
    ");
    $stmt->execute(['uid' => $userId, 'uid2' => $userId, 'uid3' => $userId]);
    return $stmt->fetchAll();
}

/**
 * Retorna os IDs de usuários vinculados a uma instância (relação N:N).
 *
 * @param int $instanceId
 * @return array<int>
 */
function whatsapp_instance_user_ids(int $instanceId): array
{
    $stmt = db()->prepare("SELECT user_id FROM whatsapp_instance_users WHERE instance_id = :id");
    $stmt->execute(['id' => $instanceId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Define (substitui) o conjunto completo de usuários vinculados a uma instância.
 * Mantém a coluna legada whatsapp_instances.user_id apontando para o primeiro
 * usuário da lista (dono principal), para compatibilidade.
 *
 * @param int $instanceId
 * @param array<int> $userIds
 * @return bool
 */
function whatsapp_set_instance_users(int $instanceId, array $userIds): bool
{
    $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn($v) => $v > 0)));

    $db = db();
    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM whatsapp_instance_users WHERE instance_id = :id")
            ->execute(['id' => $instanceId]);

        if (!empty($userIds)) {
            $ins = $db->prepare(
                "INSERT IGNORE INTO whatsapp_instance_users (instance_id, user_id) VALUES (:iid, :uid)"
            );
            foreach ($userIds as $uid) {
                $ins->execute(['iid' => $instanceId, 'uid' => $uid]);
            }
        }

        // Compatibilidade: user_id legado = primeiro da lista (ou NULL)
        $primary = $userIds[0] ?? null;
        $db->prepare("UPDATE whatsapp_instances SET user_id = :uid WHERE id = :id AND is_default = 0")
            ->execute(['uid' => $primary, 'id' => $instanceId]);

        $db->commit();
        return true;
    } catch (Throwable $e) {
        $db->rollBack();
        error_log('[WA] whatsapp_set_instance_users erro: ' . $e->getMessage());
        return false;
    }
}

/**
 * Vincula uma instância existente a um usuário.
 *
 * @param int $instanceId ID da instância
 * @param int $userId ID do usuário
 * @return bool
 */
function whatsapp_link_instance_to_user(int $instanceId, int $userId): bool
{
    $stmt = db()->prepare("
        UPDATE whatsapp_instances 
        SET user_id = :uid 
        WHERE id = :id AND status = 'active'
    ");
    $stmt->execute(['uid' => $userId, 'id' => $instanceId]);
    return $stmt->rowCount() > 0;
}

/**
 * Desvincula a instância de um usuário (volta a ser instância sem dono).
 *
 * @param int $instanceId ID da instância
 * @return bool
 */
function whatsapp_unlink_instance(int $instanceId): bool
{
    $stmt = db()->prepare("
        UPDATE whatsapp_instances 
        SET user_id = NULL 
        WHERE id = :id AND is_default = 0
    ");
    $stmt->execute(['id' => $instanceId]);
    return $stmt->rowCount() > 0;
}

/**
 * Atualiza o status de conexão de uma instância.
 *
 * @param string $instanceName Nome da instância
 * @param string $status 'connected', 'disconnected' ou 'connecting'
 * @param string|null $phoneNumber Número de telefone detectado (opcional)
 */
function whatsapp_update_connection_status(string $instanceName, string $status, ?string $phoneNumber = null): void
{
    $params = ['name' => $instanceName, 'status' => $status];
    $extraSet = '';

    if ($phoneNumber !== null && $phoneNumber !== '') {
        $clean = preg_replace('/\D+/', '', $phoneNumber);
        if (strlen($clean) === 10 || strlen($clean) === 11) {
            $clean = '55' . $clean;
        }
        $extraSet = ', owner_phone_formatted = :phone, owner_number = :phone_raw';
        $params['phone'] = $clean;
        $params['phone_raw'] = $phoneNumber;
    }

    $stmt = db()->prepare("
        UPDATE whatsapp_instances 
        SET connection_status = :status $extraSet
        WHERE instance_name = :name
    ");
    $stmt->execute($params);
}

/**
 * Lista os usuários que podem atuar como atendentes do Chat ao Vivo, ou seja,
 * usuários ativos cujas roles concedem a permissão 'chat.manage'.
 *
 * Usado para popular o filtro "por atendente" (admin) e o seletor de atendente
 * responsável no painel de informações da conversa.
 *
 * @return array<int, array{id:int, name:string}>
 */
function chat_list_attendants(): array
{
    $stmt = db()->prepare("
        SELECT DISTINCT u.id, u.name
        FROM users u
        INNER JOIN user_roles ur ON ur.user_id = u.id
        INNER JOIN role_permissions rp ON rp.role_id = ur.role_id
        INNER JOIN permissions p ON p.id = rp.permission_id
        WHERE p.slug = 'chat.manage'
          AND u.status = 'active'
        ORDER BY u.name ASC
    ");
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $attendants = [];
    foreach ($rows as $row) {
        $attendants[] = [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
        ];
    }
    return $attendants;
}
