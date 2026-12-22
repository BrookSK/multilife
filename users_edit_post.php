<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('users.manage');

$id = (int)($_POST['id'] ?? 0);
// Sem 'roles.manage' (ex.: captador), só edita profissionais/pacientes.
rbac_require_manage_target_user($id);
$name = trim((string)($_POST['name'] ?? ''));
$email = trim((string)($_POST['email'] ?? ''));
$phoneRaw = trim((string)($_POST['phone'] ?? ''));
$specialty = trim((string)($_POST['specialty'] ?? ''));
$password = (string)($_POST['password'] ?? '');
$status = (string)($_POST['status'] ?? 'active');
$isTestProfessional = isset($_POST['is_test_professional']) && (string)$_POST['is_test_professional'] === '1' ? 1 : 0;
$professionalType = (string)($_POST['professional_type'] ?? 'new');
if (!in_array($professionalType, ['new', 'legacy'], true)) {
    $professionalType = 'new';
}

// Garantir coluna (fallback)
try { db()->exec("ALTER TABLE users ADD COLUMN is_test_professional TINYINT(1) NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
try { db()->exec("ALTER TABLE users ADD COLUMN professional_type VARCHAR(20) NOT NULL DEFAULT 'new'"); } catch (Throwable $e) {}
try { db()->exec("ALTER TABLE users ADD COLUMN referred_by VARCHAR(160) NULL"); } catch (Throwable $e) {}
try { db()->exec("ALTER TABLE users ADD COLUMN group_opt_in_at DATETIME NULL"); } catch (Throwable $e) {}
location_users_ensure_schema(); // fora da transação (DDL)

$phone = null;
if ($phoneRaw !== '') {
    $digits = preg_replace('/\D+/', '', $phoneRaw);
    if ($digits === '' || mb_strlen($digits) < 10) {
        flash_set('error', 'Telefone inválido.');
        header('Location: /users_edit.php?id=' . $id);
        exit;
    }
    $phone = $digits;
}

$stmt = db()->prepare('SELECT id, name, email, phone, specialty, status FROM users WHERE id = :id');
$stmt->execute(['id' => $id]);
$old = $stmt->fetch();

if (!$old) {
    flash_set('error', 'Usuário não encontrado.');
    header('Location: /users_list.php');
    exit;
}

if ($name === '' || $email === '') {
    flash_set('error', 'Preencha nome e e-mail.');
    header('Location: /users_edit.php?id=' . $id);
    exit;
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    flash_set('error', 'E-mail inválido.');
    header('Location: /users_edit.php?id=' . $id);
    exit;
}

if (!in_array($status, ['active', 'inactive'], true)) {
    $status = 'active';
}

$stmt = db()->prepare('SELECT id FROM users WHERE email = :email AND id <> :id LIMIT 1');
$stmt->execute(['email' => $email, 'id' => $id]);
if ($stmt->fetch()) {
    flash_set('error', 'Já existe outro usuário com esse e-mail.');
    header('Location: /users_edit.php?id=' . $id);
    exit;
}

if ($password !== '' && mb_strlen($password) < 8) {
    flash_set('error', 'Nova senha deve ter no mínimo 8 caracteres.');
    header('Location: /users_edit.php?id=' . $id);
    exit;
}

if ($password !== '' && (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password))) {
    flash_set('error', 'Nova senha deve conter letras e números.');
    header('Location: /users_edit.php?id=' . $id);
    exit;
}

db()->beginTransaction();
try {
    if ($password !== '') {
        $hash = password_hash($password, PASSWORD_BCRYPT);
        $stmt = db()->prepare('UPDATE users SET name = :name, email = :email, phone = :phone, specialty = :specialty, status = :status, is_test_professional = :is_test, professional_type = :prof_type, password_hash = :hash WHERE id = :id');
        $stmt->execute(['name' => $name, 'email' => $email, 'phone' => $phone, 'specialty' => $specialty !== '' ? $specialty : null, 'status' => $status, 'is_test' => $isTestProfessional, 'prof_type' => $professionalType, 'hash' => $hash, 'id' => $id]);
    } else {
        $stmt = db()->prepare('UPDATE users SET name = :name, email = :email, phone = :phone, specialty = :specialty, status = :status, is_test_professional = :is_test, professional_type = :prof_type WHERE id = :id');
        $stmt->execute(['name' => $name, 'email' => $email, 'phone' => $phone, 'specialty' => $specialty !== '' ? $specialty : null, 'status' => $status, 'is_test' => $isTestProfessional, 'prof_type' => $professionalType, 'id' => $id]);
    }

    // Captação: quem indicou e aceite do grupo (o formulário só envia 'referred_by' para profissionais).
    if (array_key_exists('referred_by', $_POST)) {
        $refBy = mb_substr(trim((string)$_POST['referred_by']), 0, 160);
        $optIn = (string)($_POST['group_opt_in'] ?? '') === '1';
        // Mantém a data original se já tinha aceitado; limpa se desmarcou.
        db()->prepare('UPDATE users SET referred_by = :rb, group_opt_in_at = CASE WHEN :oi = 1 THEN COALESCE(group_opt_in_at, NOW()) ELSE NULL END WHERE id = :id')->execute([
            'rb' => $refBy !== '' ? $refBy : null,
            'oi' => $optIn ? 1 : 0,
            'id' => $id,
        ]);
    }

    // Localização de atendimento (grupos de captação por cidade/zona).
    if (array_key_exists('city', $_POST)) {
        $locCity = mb_substr(trim((string)$_POST['city']), 0, 120);
        $locState = strtoupper(trim((string)($_POST['state'] ?? '')));
        if (!preg_match('/^[A-Z]{2}$/', $locState)) {
            $locState = '';
        }
        $locNb = mb_substr(trim((string)($_POST['neighborhood'] ?? '')), 0, 120);
        $locZone = location_normalize_zone((string)($_POST['zone'] ?? ''), $locCity, $locState)
            ?? location_zone_for($locCity, $locState, $locNb);
        db()->prepare('UPDATE users SET city = :c, state = :s, neighborhood = :n, zone = :z WHERE id = :id')->execute([
            'c' => $locCity !== '' ? $locCity : null,
            's' => $locState !== '' ? $locState : null,
            'n' => $locNb !== '' ? $locNb : null,
            'z' => $locZone,
            'id' => $id,
        ]);
    }

    $new = ['name' => $name, 'email' => $email, 'phone' => $phone, 'specialty' => $specialty, 'status' => $status, 'professional_type' => $professionalType];

    audit_log('update', 'users', (string)$id, $old, $new);

    page_history_log(
        '/users_list.php',
        'Usuários',
        'update',
        'Atualizou usuário: ' . $name,
        'user',
        $id
    );

    db()->commit();
} catch (Throwable $e) {
    db()->rollBack();
    throw $e;
}

flash_set('success', 'Usuário atualizado.');
header('Location: /users_list.php');
exit;
