<?php

declare(strict_types=1);

/**
 * Base das rotas da extensão do WhatsApp (claim, events, watch). Ver app/wa_extension.php.
 * Sem login: a extensão se identifica pelo token (Authorization: Bearer, X-Wa-Token ou
 * "token" no corpo). O corpo é JSON ($_POST vem vazio).
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../app/bootstrap.php';

// Sem sessão: a extensão não tem cookie e não pode travar a sessão de ninguém.
if (session_status() === PHP_SESSION_ACTIVE) {
    if (!isset($_COOKIE[session_name()])) {
        @session_destroy();
    } else {
        session_write_close();
    }
}

// CORS: chamada feita pela página do WhatsApp Web (content script) faz preflight.
$waxOrigin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if ($waxOrigin === 'https://web.whatsapp.com' || strpos($waxOrigin, 'chrome-extension://') === 0) {
    header('Access-Control-Allow-Origin: ' . $waxOrigin);
    header('Vary: Origin');
    header('Access-Control-Allow-Headers: Authorization, X-Wa-Token, X-Wa-Extension, Content-Type');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Max-Age: 600');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function wax_out(int $code, array $data): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Corpo cru e decodificado. */
function wax_body(): array
{
    static $b = null;
    if ($b === null) {
        $raw = (string)file_get_contents('php://input');
        $j = $raw !== '' ? json_decode($raw, true) : null;
        $b = ['raw' => $raw, 'json' => is_array($j) ? $j : null];
    }
    return $b;
}

/** Confere o token (cabeçalhos ou corpo). Sem token válido: 401. */
function wax_require_token(): void
{
    $given = '';
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
    if ($auth === '' && function_exists('getallheaders')) {
        foreach ((array)getallheaders() as $k => $v) {
            if (strtolower((string)$k) === 'authorization') {
                $auth = (string)$v;
            }
        }
    }
    if (preg_match('/^\s*Bearer\s+(\S+)/i', $auth, $m)) {
        $given = $m[1];
    }
    if ($given === '') {
        $given = trim((string)($_SERVER['HTTP_X_WA_TOKEN'] ?? ''));
    }
    if ($given === '') {
        $j = wax_body()['json'];
        $given = is_array($j) ? trim((string)($j['token'] ?? '')) : '';
    }
    if (!wa_ext_token_ok($given)) {
        wax_out(401, ['ok' => false, 'error' => 'token inválido']);
    }
    if (!wa_ext_ensure_schema()) {
        wax_out(500, ['ok' => false, 'error' => 'banco indisponível']);
    }
}

function wax_version(): string
{
    return mb_substr(trim((string)($_SERVER['HTTP_X_WA_EXTENSION'] ?? '')), 0, 20);
}
