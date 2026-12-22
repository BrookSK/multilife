<?php

declare(strict_types=1);

/**
 * Cadastro rápido (PRÉ-CADASTRO) de profissional a partir do Chat ao Vivo.
 * Solicita apenas: Nome, Telefone, E-mail (opcional), Especialidade e Cidade.
 * Não é o cadastro completo — cria o profissional com a marca is_pre_registration = 1
 * para que a equipe complete os dados depois. Responde em JSON (chamado via fetch).
 */

require_once __DIR__ . '/app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

// Resposta JSON padronizada
function qc_json(bool $ok, string $message, array $extra = []): void
{
    echo json_encode(array_merge(['ok' => $ok, 'message' => $message], $extra));
    exit;
}

// Rede de segurança: qualquer exceção não tratada vira JSON (não HTML de erro 500,
// que no front apareceria como "Erro de conexão").
set_exception_handler(function (Throwable $e): void {
    error_log('[QUICK_PROF_CREATE] Exceção não tratada: ' . $e->getMessage());
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['ok' => false, 'message' => 'Erro ao pré-cadastrar: ' . $e->getMessage()]);
    exit;
});
// Captura erros fatais (ex.: coluna inexistente) e também devolve JSON.
register_shutdown_function(function (): void {
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log('[QUICK_PROF_CREATE] Erro fatal: ' . $err['message']);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['ok' => false, 'message' => 'Erro interno ao pré-cadastrar. Verifique os logs.']);
    }
});

try {
    auth_require_login();
} catch (Throwable $e) {
    qc_json(false, 'Sessão expirada. Faça login novamente.');
}

$uid = (int)auth_user_id();
if (!rbac_user_can($uid, 'users.manage') && !rbac_user_can($uid, 'demands.manage')) {
    qc_json(false, 'Você não tem permissão para cadastrar profissionais.');
}

$name = trim((string)($_POST['name'] ?? ''));
$emailRaw = trim((string)($_POST['email'] ?? ''));
$phoneRaw = trim((string)($_POST['phone'] ?? ''));
$specialty = trim((string)($_POST['specialty'] ?? ''));
$city = trim((string)($_POST['city'] ?? ''));
$stateUf = strtoupper(trim((string)($_POST['state'] ?? '')));
if ($stateUf !== '' && !preg_match('/^[A-Z]{2}$/', $stateUf)) {
    $stateUf = '';
}
$neighborhood = trim((string)($_POST['neighborhood'] ?? ''));
// Vínculo opcional com o contato importado que originou o pré-cadastro.
$importedContactId = (int)($_POST['imported_contact_id'] ?? 0);
// Quem indicou o profissional e se ele já aceitou entrar no grupo de captação (ambos opcionais).
$referredBy = mb_substr(trim((string)($_POST['referred_by'] ?? '')), 0, 160);
$groupOptIn = (string)($_POST['group_opt_in'] ?? '') === '1';

// Validações mínimas (pré-cadastro): nome e telefone são obrigatórios.
if ($name === '') {
    qc_json(false, 'Informe o nome do profissional.');
}

$phone = preg_replace('/\D+/', '', $phoneRaw);
if ($phone === '' || strlen($phone) < 10) {
    qc_json(false, 'Informe um telefone válido (com DDD).');
}

// E-mail é OPCIONAL. Se informado, precisa ser válido.
$email = null;
if ($emailRaw !== '') {
    if (!filter_var($emailRaw, FILTER_VALIDATE_EMAIL)) {
        qc_json(false, 'E-mail inválido.');
    }
    $email = $emailRaw;
}

$db = db();

// Garantir colunas de apoio (fallback, idempotente).
try { $db->exec("ALTER TABLE users ADD COLUMN is_pre_registration TINYINT(1) NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
try { $db->exec("ALTER TABLE users ADD COLUMN city VARCHAR(120) NULL"); } catch (Throwable $e) {}
try { $db->exec("ALTER TABLE users ADD COLUMN professional_type VARCHAR(20) NOT NULL DEFAULT 'new'"); } catch (Throwable $e) {}
// UF/bairro/zona do profissional e vínculo do contato importado (DDL fora da transação).
location_users_ensure_schema();
try { $db->exec("ALTER TABLE imported_contacts ADD COLUMN user_id INT UNSIGNED NULL"); } catch (Throwable $e) {}
try { $db->exec("ALTER TABLE users ADD COLUMN referred_by VARCHAR(160) NULL"); } catch (Throwable $e) {}
try { $db->exec("ALTER TABLE users ADD COLUMN group_opt_in_at DATETIME NULL"); } catch (Throwable $e) {}

// "force=1" pula a verificação de duplicados (a pessoa confirmou "cadastrar mesmo assim").
$force = (string)($_POST['force'] ?? '') === '1';

// ====================================================================
// VERIFICAÇÃO DE DUPLICADOS/PARECIDOS (a menos que force=1).
// Avisa (não bloqueia) para o operador decidir reutilizar ou cadastrar mesmo assim:
//  - telefone EXATAMENTE igual;
//  - nome PARECIDO (um contém o outro, ignorando caixa/acentos).
// ====================================================================
if (!$force) {
    $matches = [];
    $seen = [];

    // Descobrir dinamicamente se as colunas opcionais existem (evita erro fatal
    // caso 'city'/'specialty' ainda não tenham sido criadas no banco).
    $hasCity = false;
    $hasSpecialty = false;
    try {
        $cols = $db->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
        $hasCity = in_array('city', $cols, true);
        $hasSpecialty = in_array('specialty', $cols, true);
    } catch (Throwable $e) {
        $hasCity = false;
        $hasSpecialty = false;
    }
    $selSpecialty = $hasSpecialty ? 'specialty' : "'' AS specialty";
    $selCity = $hasCity ? 'city' : "'' AS city";

    // Toda a verificação é "best-effort": se algo falhar, NÃO derruba o cadastro —
    // apenas segue sem aviso de duplicados.
    try {
        // 1) Telefone exatamente igual.
        $stmt = $db->prepare("
            SELECT id, name, phone, {$selSpecialty}, {$selCity}
            FROM users
            WHERE REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone,''),' ',''),'-',''),'(',''),')','') = :phone
            LIMIT 5
        ");
        $stmt->execute(['phone' => $phone]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $seen[(int)$row['id']] = true;
            $matches[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'phone' => (string)$row['phone'],
                'specialty' => (string)($row['specialty'] ?? ''),
                'city' => (string)($row['city'] ?? ''),
                'reason' => 'phone',
            ];
        }

        // 2) Nome parecido: um nome contém o outro (case-insensitive).
        //    Usa placeholders DISTINTOS (o PDO sem emulação não permite reusar o mesmo).
        $nameNorm = mb_strtolower($name);
        // Colunas qualificadas com "u." (roles também tem id/name: sem o prefixo a
        // query falhava por coluna ambígua e a checagem de duplicados nunca rodava).
        $selSpecialtyU = $hasSpecialty ? 'u.specialty' : "'' AS specialty";
        $selCityU = $hasCity ? 'u.city' : "'' AS city";
        $stmtN = $db->prepare("
            SELECT u.id, u.name, u.phone, {$selSpecialtyU}, {$selCityU}
            FROM users u
            INNER JOIN user_roles ur ON ur.user_id = u.id
            INNER JOIN roles r ON r.id = ur.role_id AND r.slug = 'profissional'
            WHERE LOWER(u.name) LIKE :contains
               OR :nameNorm LIKE CONCAT('%', LOWER(u.name), '%')
            LIMIT 10
        ");
        $stmtN->execute(['contains' => '%' . $nameNorm . '%', 'nameNorm' => $nameNorm]);
        foreach ($stmtN->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($seen[(int)$row['id']])) {
                continue; // já listado pelo telefone
            }
            $seen[(int)$row['id']] = true;
            $matches[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'phone' => (string)$row['phone'],
                'specialty' => (string)($row['specialty'] ?? ''),
                'city' => (string)($row['city'] ?? ''),
                'reason' => 'name',
            ];
        }
    } catch (Throwable $e) {
        error_log('[QUICK_PROF_CREATE] Verificação de duplicados falhou (ignorada): ' . $e->getMessage());
        $matches = [];
    }

    if (count($matches) > 0) {
        // Não cadastra ainda: devolve os parecidos para o operador decidir.
        qc_json(false, 'Encontramos profissional(is) parecido(s). Reutilize um existente ou confirme para cadastrar mesmo assim.', [
            'duplicates' => $matches,
            'needs_confirmation' => true,
        ]);
    }
}

// E-mail informado que já existe é sempre bloqueado (e-mail é chave única).
if ($email !== null) {
    $stmt = $db->prepare('SELECT id, name FROM users WHERE email = :email LIMIT 1');
    $stmt->execute(['email' => $email]);
    if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        qc_json(false, 'Já existe um usuário com esse e-mail: ' . (string)$row['name']);
    }
}

// E-mail placeholder quando não informado (a coluna costuma ser NOT NULL/única).
$emailToSave = $email;
if ($emailToSave === null) {
    $emailToSave = 'precadastro_' . $phone . '_' . substr(bin2hex(random_bytes(3)), 0, 6) . '@precadastro.local';
}

// Senha aleatória: o pré-cadastro não faz login até ser completado.
$randomPassword = bin2hex(random_bytes(8));
$hash = password_hash($randomPassword, PASSWORD_BCRYPT);

$db->beginTransaction();
try {
    $ins = $db->prepare(
        'INSERT INTO users (name, email, phone, specialty, city, password_hash, status, is_pre_registration, professional_type)
         VALUES (:name, :email, :phone, :specialty, :city, :hash, :status, 1, :ptype)'
    );
    $ins->execute([
        'name' => $name,
        'email' => $emailToSave,
        'phone' => $phone,
        'specialty' => $specialty !== '' ? $specialty : null,
        'city' => $city !== '' ? $city : null,
        'hash' => $hash,
        'status' => 'active',
        'ptype' => 'new',
    ]);
    $newId = (int)$db->lastInsertId();

    // Localização detalhada (UF/bairro/zona) usada para montar os grupos de captação.
    // (o schema já foi garantido ANTES da transação: DDL faz commit implícito no MySQL)
    if (function_exists('location_zone_for')) {
        $zone = location_zone_for($city, $stateUf, $neighborhood);
        try {
            $db->prepare('UPDATE users SET state = :st, neighborhood = :nb, zone = :zn WHERE id = :id')->execute([
                'st' => $stateUf !== '' ? $stateUf : null,
                'nb' => $neighborhood !== '' ? $neighborhood : null,
                'zn' => $zone,
                'id' => $newId,
            ]);
        } catch (Throwable $e) {
            error_log('[QUICK_PROF_CREATE] Falha ao gravar localização: ' . $e->getMessage());
        }
    }
    // Indicação e aceite do grupo (best-effort: se falhar, o cadastro segue).
    if ($referredBy !== '' || $groupOptIn) {
        try {
            $db->prepare('UPDATE users SET referred_by = :rb, group_opt_in_at = :oi WHERE id = :id')->execute([
                'rb' => $referredBy !== '' ? $referredBy : null,
                'oi' => $groupOptIn ? date('Y-m-d H:i:s') : null,
                'id' => $newId,
            ]);
        } catch (Throwable $e) {
            error_log('[QUICK_PROF_CREATE] Falha ao gravar indicação/aceite: ' . $e->getMessage());
        }
    }
    if ($importedContactId > 0) {
        try {
            $db->prepare('UPDATE imported_contacts SET user_id = :uid WHERE id = :id')->execute(['uid' => $newId, 'id' => $importedContactId]);
        } catch (Throwable $e) {
            error_log('[QUICK_PROF_CREATE] Falha ao vincular contato: ' . $e->getMessage());
        }
    }

    // Atribuir a role 'profissional'
    $roleStmt = $db->prepare("SELECT id FROM roles WHERE slug = 'profissional' LIMIT 1");
    $roleStmt->execute();
    $roleRow = $roleStmt->fetch(PDO::FETCH_ASSOC);
    if ($roleRow) {
        $assign = $db->prepare('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (:uid, :rid)');
        $assign->execute(['uid' => $newId, 'rid' => (int)$roleRow['id']]);
    }

    $db->commit();

    audit_log('create', 'users_pre_registration', (string)$newId, null, [
        'name' => $name,
        'phone' => $phone,
        'email' => $email,
        'specialty' => $specialty,
        'city' => $city,
        'referred_by' => $referredBy,
        'group_opt_in' => $groupOptIn,
    ]);

    qc_json(true, 'Profissional pré-cadastrado com sucesso.', [
        'user_id' => $newId,
        'name' => $name,
        'phone' => $phone,
    ]);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log('[QUICK_PROF_CREATE] ' . $e->getMessage());
    qc_json(false, 'Erro ao pré-cadastrar profissional. Tente novamente.');
}
