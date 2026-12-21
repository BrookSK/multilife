<?php

declare(strict_types=1);

/**
 * Busca de cards para "Atribuir Paciente" no Chat ao Vivo (chat_web.php).
 *
 * Antes o painel listava num <select> só os 50 cards mais novos assumidos pelo usuário:
 * com centenas de cards ficava difícil achar e os mais antigos nem apareciam. Agora a
 * tela busca aqui, em TODOS os cards assumidos pelo usuário (mesmos status de antes):
 *   GET ?q=texto  → nº do card (#21406 ou 21406), título, especialidade, cidade ou paciente
 *   GET ?jid=...  → junto, os cards em que ESTE profissional reagiu (Lista de Espera)
 * Resposta: { ok, total, interested: [...], results: [...], more }
 */

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('chat.manage');
$userId = (int)(auth_user_id() ?? 0);
session_release();

header('Content-Type: application/json; charset=utf-8');

const CDS_LIMIT = 30;
const CDS_STATUSES = "('tratamento_manual', 'em_captacao', 'admitido', 'aguardando_autorizacao')";

function cds_item(array $d, bool $interested): array
{
    $location = trim((string)($d['location_city'] ?? ''));
    if (trim((string)($d['location_state'] ?? '')) !== '') {
        $location .= '/' . trim((string)$d['location_state']);
    }
    $specialty = trim((string)($d['specialty'] ?? ''));
    // Mesmo texto da opção antiga do <select> (o modal de atribuição usa este texto).
    $label = '#' . (int)$d['id'] . ' - ' . (string)$d['title'];
    if ($specialty !== '') {
        $label .= ' (' . $specialty . ')';
    }
    if ($location !== '') {
        $label .= ' - ' . $location;
    }
    $statusNames = ['tratamento_manual' => 'Tratamento manual', 'em_captacao' => 'Em captação', 'admitido' => 'Admitido', 'aguardando_autorizacao' => 'Aguardando autorização'];
    return [
        'id' => (int)$d['id'],
        'title' => (string)$d['title'],
        'specialty' => $specialty,
        'location' => $location,
        'patient' => trim((string)($d['patient_name'] ?? '')),
        'status' => $statusNames[(string)$d['status']] ?? (string)$d['status'],
        'label' => $label,
        'interested' => $interested,
    ];
}

try {
    $q = trim((string)($_GET['q'] ?? ''));
    $q = mb_substr($q, 0, 100);
    $phone = preg_replace('/\D+/', '', (string)preg_replace('/[:@].*$/', '', (string)($_GET['jid'] ?? '')));
    $cols = 'd.id, d.title, d.specialty, d.location_city, d.location_state, d.status, d.patient_name';
    $base = "d.assumed_by_user_id = :uid AND d.status IN " . CDS_STATUSES;

    $count = db()->prepare("SELECT COUNT(*) FROM demands d WHERE $base");
    $count->execute(['uid' => $userId]);
    $total = (int)$count->fetchColumn();

    // Cards em que este profissional reagiu (compara os 8 últimos dígitos: com/sem o 9º dígito).
    $interested = [];
    $interestedIds = [];
    if (strlen($phone) >= 8) {
        try {
            $st = db()->prepare("SELECT $cols FROM demands d
                WHERE $base AND EXISTS (SELECT 1 FROM demand_interested_professionals ip
                    WHERE ip.demand_id = d.id AND RIGHT(REPLACE(ip.phone, '+', ''), 8) = :ph)
                ORDER BY d.created_at DESC LIMIT 20");
            $st->execute(['uid' => $userId, 'ph' => substr($phone, -8)]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) {
                $interestedIds[(int)$d['id']] = true;
                $interested[] = cds_item($d, true);
            }
        } catch (Throwable $e) {
            error_log('[CHAT_DEMAND_SEARCH] interesses: ' . $e->getMessage());
        }
    }

    // Busca: cada palavra precisa aparecer em algum campo (nº, título, especialidade, cidade, paciente).
    $where = [$base];
    $params = ['uid' => $userId];
    $terms = array_slice(array_values(array_filter(preg_split('/\s+/', $q) ?: [], static fn($t) => $t !== '')), 0, 5);
    foreach ($terms as $i => $t) {
        $num = ltrim($t, '#');
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $t) . '%';
        $or = ["d.title LIKE :t{$i}a", "d.specialty LIKE :t{$i}b", "d.location_city LIKE :t{$i}c", "d.patient_name LIKE :t{$i}d"];
        $params["t{$i}a"] = $like;
        $params["t{$i}b"] = $like;
        $params["t{$i}c"] = $like;
        $params["t{$i}d"] = $like;
        if ($num !== '' && ctype_digit($num)) {
            $or[] = "d.id = :t{$i}n";
            $params["t{$i}n"] = (int)$num;
        }
        $where[] = '(' . implode(' OR ', $or) . ')';
    }
    // Número exato digitado primeiro; depois os mais novos.
    $exact = ($terms && ctype_digit(ltrim($terms[0], '#'))) ? (int)ltrim($terms[0], '#') : 0;
    $st = db()->prepare("SELECT $cols FROM demands d WHERE " . implode(' AND ', $where)
        . ' ORDER BY (d.id = :exact) DESC, d.created_at DESC LIMIT ' . (CDS_LIMIT + 1));
    $st->execute($params + ['exact' => $exact]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > CDS_LIMIT;
    $results = [];
    foreach (array_slice($rows, 0, CDS_LIMIT) as $d) {
        $results[] = cds_item($d, isset($interestedIds[(int)$d['id']]));
    }
    echo json_encode(['ok' => true, 'total' => $total, 'interested' => $q === '' ? $interested : [], 'results' => $results, 'more' => $more], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[CHAT_DEMAND_SEARCH] ' . $e->getMessage());
    echo json_encode(['ok' => false, 'error' => 'Não foi possível buscar os cards.']);
}
