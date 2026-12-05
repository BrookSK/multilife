<?php

declare(strict_types=1);

/**
 * Páginas públicas legais (sem login): /privacidade, /termos, /lgpd e
 * /exclusao-de-dados, e o callback de exclusão de dados da Meta
 * (meta_exclusao_dados.php). Dados da empresa vêm de Configurações →
 * "Dados da empresa (páginas legais)" (admin_settings legal.*).
 */

require_once __DIR__ . '/bootstrap.php';

const LEGAL_UPDATED_AT = '04/12/2026';

/** Dados da empresa mostrados nas páginas (com padrões quando não preenchidos). */
function legal_info(): array
{
    $get = static function (string $k, string $default = ''): string {
        try {
            $v = trim((string)admin_setting_get($k, ''));
        } catch (Throwable $e) {
            $v = '';
        }
        return $v !== '' ? $v : $default;
    };
    $email = $get('legal.email', $get('smtp.out.from_email', ''));
    return [
        'company' => $get('legal.company_name', 'MultiLife Care'),
        'cnpj' => $get('legal.cnpj'),
        'address' => $get('legal.address'),
        'email' => $email,
        'dpo' => $get('legal.dpo_name'),
        'dpo_email' => $get('legal.dpo_email', $email),
        'logo' => $get('app.logo_url'),
        'base' => function_exists('public_base_url') ? public_base_url() : '',
    ];
}

/** Contato do encarregado (texto seguro para HTML). */
function legal_contact_html(array $i): string
{
    $parts = [];
    if ($i['dpo'] !== '') {
        $parts[] = 'Encarregado (DPO): <strong>' . h($i['dpo']) . '</strong>';
    }
    if ($i['dpo_email'] !== '') {
        $parts[] = 'e-mail: <a href="mailto:' . h($i['dpo_email']) . '">' . h($i['dpo_email']) . '</a>';
    }
    return $parts ? implode(' · ', $parts) : 'pelos canais de atendimento da ' . h($i['company']);
}

function legal_page_header(string $title, string $active): void
{
    $i = legal_info();
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: index, follow');
    $nav = [
        'privacidade' => ['/privacidade', 'Política de Privacidade'],
        'termos' => ['/termos', 'Termos de Uso'],
        'lgpd' => ['/lgpd', 'LGPD e seus direitos'],
        'exclusao' => ['/exclusao-de-dados', 'Exclusão de dados'],
    ];
    echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>' . h($title . ' · ' . $i['company']) . '</title>';
    echo '<style>
*{box-sizing:border-box}
body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:#1f2937;background:#f6f8fa;line-height:1.65}
.lgTop{background:#fff;border-bottom:1px solid #e5e7eb}
.lgWrap{max-width:880px;margin:0 auto;padding:0 18px}
.lgBrand{display:flex;align-items:center;gap:12px;padding:16px 0 10px;font-weight:800;font-size:18px;color:#0f172a;text-decoration:none}
.lgBrand img{max-height:38px;max-width:160px;object-fit:contain}
.lgNav{display:flex;gap:6px;flex-wrap:wrap;padding-bottom:12px}
.lgNav a{font-size:14px;padding:6px 12px;border-radius:999px;color:#334155;text-decoration:none;border:1px solid #e2e8f0}
.lgNav a.on{background:#0f766e;color:#fff;border-color:#0f766e}
.lgMain{background:#fff;border:1px solid #e5e7eb;border-radius:14px;margin:22px auto;padding:26px 28px}
h1{font-size:26px;line-height:1.25;margin:0 0 6px;color:#0f172a}
h2{font-size:18px;margin:26px 0 8px;color:#0f172a}
p,li{font-size:15px;overflow-wrap:anywhere}
ul{padding-left:22px}
a{color:#0f766e}
.lgMuted{color:#64748b;font-size:13px}
.lgBox{background:#f1f5f9;border-radius:10px;padding:14px 16px;margin:14px 0}
.lgOk{background:#ecfdf5;border:1px solid #a7f3d0}
.lgWarn{background:#fffbeb;border:1px solid #fde68a}
.lgFoot{text-align:center;color:#64748b;font-size:13px;padding:6px 18px 30px}
code{background:#f1f5f9;padding:1px 6px;border-radius:6px;font-size:14px}
@media (max-width:600px){.lgMain{padding:18px 16px;margin:14px auto;border-radius:10px}h1{font-size:22px}.lgNav a{font-size:13px;padding:5px 10px}}
</style></head><body>';
    echo '<header class="lgTop"><div class="lgWrap"><a class="lgBrand" href="/privacidade">'
        . ($i['logo'] !== '' ? '<img src="' . h($i['logo']) . '" alt="">' : '') . '<span>' . h($i['company']) . '</span></a><nav class="lgNav">';
    foreach ($nav as $k => [$href, $label]) {
        echo '<a href="' . $href . '"' . ($k === $active ? ' class="on"' : '') . '>' . h($label) . '</a>';
    }
    echo '</nav></div></header><div class="lgWrap"><main class="lgMain">';
    echo '<h1>' . h($title) . '</h1><div class="lgMuted">Última atualização: ' . LEGAL_UPDATED_AT . '</div>';
}

function legal_page_footer(): void
{
    $i = legal_info();
    $id = array_filter([$i['company'], $i['cnpj'] !== '' ? 'CNPJ ' . $i['cnpj'] : '', $i['address']]);
    echo '</main></div><footer class="lgFoot">' . h(implode(' · ', $id)) . '</footer></body></html>';
}

// ---------------------------------------------------------------------------
// Pedidos de exclusão de dados da Meta (Facebook / WhatsApp)
// ---------------------------------------------------------------------------

function legal_deletion_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    db()->exec("CREATE TABLE IF NOT EXISTS meta_data_deletion_requests (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        confirmation_code VARCHAR(20) NOT NULL,
        meta_user_id VARCHAR(64) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'recebida',
        result_text TEXT NULL,
        issued_at INT UNSIGNED NULL,
        ip VARCHAR(45) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        completed_at TIMESTAMP NULL DEFAULT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uk_code (confirmation_code),
        INDEX idx_user (meta_user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** Chave secreta do app da Meta (a mesma da API oficial do WhatsApp; META_APP_SECRET tem prioridade). */
function legal_meta_app_secret(): string
{
    $env = trim((string)(getenv('META_APP_SECRET') ?: ''));
    if ($env !== '') {
        return $env;
    }
    return function_exists('wa_cloud_secret') ? wa_cloud_secret('app_secret') : '';
}

function legal_b64url_decode(string $s): string
{
    $s = strtr($s, '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad) {
        $s .= str_repeat('=', 4 - $pad);
    }
    return (string)base64_decode($s, true);
}

/**
 * Confere o signed_request da Meta (HMAC-SHA256 com a chave secreta do app).
 * @return array|null dados (user_id, issued_at...) ou null se a assinatura não confere
 */
function legal_parse_signed_request(string $signedRequest, string $secret): ?array
{
    if ($secret === '' || !str_contains($signedRequest, '.')) {
        return null;
    }
    [$encodedSig, $payload] = explode('.', $signedRequest, 2);
    $sig = legal_b64url_decode($encodedSig);
    $data = json_decode(legal_b64url_decode($payload), true);
    if (!is_array($data) || strtoupper((string)($data['algorithm'] ?? '')) !== 'HMAC-SHA256') {
        return null;
    }
    if (!hash_equals(hash_hmac('sha256', $payload, $secret, true), $sig)) {
        return null;
    }
    return $data;
}

/**
 * Registra o pedido e faz a exclusão. O sistema não usa Login do Facebook e não guarda
 * dados ligados ao identificador do usuário no app (ASID): não há o que apagar por esse id.
 * O histórico de atendimento NÃO é apagado aqui (guarda obrigatória: art. 16 da LGPD).
 * @return array{code:string, url:string}
 */
function legal_deletion_register(string $metaUserId, int $issuedAt): array
{
    legal_deletion_ensure_schema();
    $code = '';
    for ($try = 0; $try < 5; $try++) {
        $code = strtoupper(substr(bin2hex(random_bytes(8)), 0, 12));
        $st = db()->prepare('SELECT 1 FROM meta_data_deletion_requests WHERE confirmation_code = ?');
        $st->execute([$code]);
        if (!$st->fetchColumn()) {
            break;
        }
    }
    $result = 'Nenhum dado vinculado a este identificador do Facebook foi encontrado: o sistema não usa Login do Facebook '
        . 'e não guarda dados do seu perfil do Facebook. Nada precisou ser apagado.';
    db()->prepare("INSERT INTO meta_data_deletion_requests (confirmation_code, meta_user_id, status, result_text, issued_at, ip, completed_at)
                   VALUES (?, ?, 'concluida', ?, ?, ?, NOW())")
        ->execute([$code, mb_substr($metaUserId, 0, 64), $result, $issuedAt > 0 ? $issuedAt : null, mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)]);
    try {
        audit_log('lgpd_delete_request', 'meta_data_deletion_requests', $code, null, ['meta_user_id' => $metaUserId, 'resultado' => 'sem dados vinculados']);
    } catch (Throwable $e) {
    }
    $base = legal_info()['base'];
    return ['code' => $code, 'url' => $base . '/exclusao-de-dados?codigo=' . rawurlencode($code)];
}

function legal_deletion_find(string $code): ?array
{
    legal_deletion_ensure_schema();
    $st = db()->prepare('SELECT * FROM meta_data_deletion_requests WHERE confirmation_code = ? LIMIT 1');
    $st->execute([strtoupper(trim($code))]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}
