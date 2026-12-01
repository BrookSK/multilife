<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();

$groupId = trim($_GET['id'] ?? '');

if (empty($groupId)) {
    flash_set('error', 'ID do grupo não informado.');
    header('Location: /chat_web.php');
    exit;
}

$baseUrl = wa_api_base_url();
$apiKey = wa_api_key();
$_currentUserId = (int)($_SESSION['auth_user_id'] ?? 0);
$_userInst = whatsapp_get_user_instance($_currentUserId);
$instanceName = $_userInst ? $_userInst['instance_name'] : wa_default_instance();

$groupData = null;
$participants = [];

if (!empty($baseUrl) && !empty($apiKey) && !empty($instanceName)) {
    try {
        // Buscar dados do grupo
        $rawRes = wa_raw_request('GET', $baseUrl . '/group/participants/' . urlencode($instanceName) . '?groupJid=' . urlencode($groupId), null, 15);
        $response = $rawRes['body'];
        $httpCode = $rawRes['status'];
        
        if ($httpCode === 200) {
            $data = json_decode($response, true);
            if (isset($data['participants'])) {
                $participants = $data['participants'];
            }
        }
    } catch (Exception $e) {
        // Erro ao buscar participantes
    }
}

// ============================================================
// DECODIFICAR @lid → número real + nome (item: resolver Linked IDs)
// ============================================================
// 1) Montar mapa LID → número real a partir dos contatos da API do WhatsApp.
$lidToPhone = [];
if (!empty($baseUrl) && !empty($apiKey) && !empty($instanceName)) {
    try {
        $api = new WhatsAppApi($baseUrl, $apiKey, $instanceName);
        $contactsRes = $api->findContacts();
        $contactsJson = $contactsRes['json'] ?? [];
        if (is_array($contactsJson)) {
            foreach ($contactsJson as $c) {
                // A API do WhatsApp pode trazer 'id' (jid real) e 'lid' no mesmo contato,
                // ou o remoteJid com o número e um campo separado de lid.
                $cid = (string)($c['id'] ?? ($c['remoteJid'] ?? ''));
                $clid = (string)($c['lid'] ?? '');
                // Extrair número real do jid (formato NUMERO@s.whatsapp.net)
                if ($clid !== '' && $cid !== '' && strpos($cid, '@s.whatsapp.net') !== false) {
                    $realNum = preg_replace('/@.*/', '', $cid);
                    $lidNum = preg_replace('/@.*/', '', $clid);
                    if ($realNum !== '' && $lidNum !== '') {
                        $lidToPhone[$lidNum] = $realNum;
                    }
                }
            }
        }
    } catch (Throwable $e) {
        // segue sem o mapa
    }
}

// 2) Mapa telefone → nome do profissional (para exibir quem é)
$phoneToName = [];
try {
    $usersRows = db()->query("SELECT name, phone FROM users WHERE phone IS NOT NULL AND phone <> ''")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($usersRows as $ur) {
        $digits = preg_replace('/\D+/', '', (string)$ur['phone']);
        if ($digits === '') continue;
        // Normalizar com e sem 55 para casar
        $variants = [$digits];
        if (strlen($digits) === 10 || strlen($digits) === 11) {
            $variants[] = '55' . $digits;
        }
        if (strpos($digits, '55') === 0) {
            $variants[] = substr($digits, 2);
        }
        foreach ($variants as $v) {
            $phoneToName[$v] = (string)$ur['name'];
        }
    }
} catch (Throwable $e) {}

/**
 * Resolve um participante (id do WhatsApp) em ['phone' => ..., 'name' => ..., 'raw' => ...].
 */
function resolveParticipant(array $participant, array $lidToPhone, array $phoneToName): array
{
    $rawId = (string)($participant['id'] ?? '');
    // Alguns retornos trazem o número real em outro campo
    $altJid = (string)($participant['jid'] ?? ($participant['phoneNumber'] ?? ''));

    $phone = '';
    if ($rawId !== '') {
        $numPart = preg_replace('/@.*/', '', $rawId);
        if (strpos($rawId, '@lid') !== false) {
            // Tentar decodificar via mapa de contatos
            $phone = $lidToPhone[$numPart] ?? '';
        } else {
            // Já é número real (@s.whatsapp.net) ou numérico
            $phone = $numPart;
        }
    }
    // Fallback: campo alternativo
    if ($phone === '' && $altJid !== '' && strpos($altJid, '@lid') === false) {
        $phone = preg_replace('/@.*/', '', $altJid);
    }

    // Nome via cruzamento com users
    $name = '';
    if ($phone !== '') {
        $name = $phoneToName[$phone] ?? ($phoneToName[ltrim($phone, '55')] ?? ($phoneToName['55' . $phone] ?? ''));
    }

    // Formatar telefone para exibição
    $displayPhone = $phone;
    if ($phone !== '' && strpos($phone, '55') === 0 && strlen($phone) >= 12) {
        $rest = substr($phone, 2);
        $ddd = substr($rest, 0, 2);
        $num = substr($rest, 2);
        $displayPhone = '(' . $ddd . ') ' . $num;
    }

    // API oficial: nome de usuário do WhatsApp guardado com o participante
    if ($name === '' && trim((string)($participant['name'] ?? '')) !== '') {
        $name = trim((string)$participant['name']);
    }

    return [
        'phone' => $phone,
        'display_phone' => $displayPhone !== '' ? $displayPhone : '(número não identificado)',
        'name' => $name !== '' ? $name : 'Não identificado',
        'raw' => $rawId,
    ];
}

// Buscar profissionais disponíveis para adicionar (com especialidade e cidade para filtro).
// A cidade vem do formulário de CANDIDATURA (professional_applications), vinculada ao usuário
// criado na aprovação via created_user_id. Usa cidade de atuação quando houver, senão a cidade do endereço.
$professionals = [];
try {
    $professionals = db()->query(
        "SELECT u.id, u.name, u.phone, u.specialty,
                COALESCE(NULLIF(TRIM(pa.cities_of_operation), ''), NULLIF(TRIM(pa.address_city), '')) AS city,
                pa.address_state AS uf
         FROM users u
         INNER JOIN user_roles ur ON ur.user_id = u.id
         INNER JOIN roles r ON r.id = ur.role_id
         LEFT JOIN professional_applications pa ON pa.created_user_id = u.id
         WHERE u.status = 'active' AND r.slug = 'profissional' AND u.phone IS NOT NULL
         GROUP BY u.id, u.name, u.phone, u.specialty, city, uf
         ORDER BY u.name ASC"
    )->fetchAll();
} catch (Throwable $e) {
    // Fallback: se a tabela/colunas de candidatura não existirem, mantém a lista sem cidade.
    $professionals = db()->query(
        "SELECT u.id, u.name, u.phone, u.specialty, NULL AS city, NULL AS uf
         FROM users u
         LEFT JOIN user_roles ur ON ur.user_id = u.id
         LEFT JOIN roles r ON r.id = ur.role_id
         WHERE u.status = 'active' AND r.slug = 'profissional' AND u.phone IS NOT NULL
         ORDER BY u.name ASC"
    )->fetchAll();
}

// Listas distintas para os selects de filtro
$specialtyOptions = [];
$cityOptions = [];
foreach ($professionals as $__p) {
    $sp = trim((string)($__p['specialty'] ?? ''));
    if ($sp !== '' && !in_array($sp, $specialtyOptions, true)) {
        $specialtyOptions[] = $sp;
    }
    // cities_of_operation pode conter várias cidades separadas por vírgula
    $cityRaw = trim((string)($__p['city'] ?? ''));
    if ($cityRaw !== '') {
        foreach (explode(',', $cityRaw) as $cpart) {
            $cpart = trim($cpart);
            if ($cpart !== '' && !in_array($cpart, $cityOptions, true)) {
                $cityOptions[] = $cpart;
            }
        }
    }
}
sort($specialtyOptions);
sort($cityOptions);

view_header('Gerenciar Grupo');

echo '<div class="grid">';

echo '<section class="card col12">';
echo '<div style="display:flex;align-items:center;justify-content:space-between">';
echo '<h2>Gerenciar Grupo</h2>';
echo '<a href="/chat_web.php?type=groups&chat=' . urlencode($groupId) . '" class="btn">Voltar ao Chat</a>';
echo '</div>';
echo '</section>';

// ================================================================
// API OFICIAL: partes do grupo (grupos da Meta de até 8 pessoas) e convites
// ================================================================
if (function_exists('wa_groups_is_cloud') && wa_groups_is_cloud() && function_exists('wa_cgl_overview')) {
    $ov = wa_cgl_overview($groupId);
    $gMeta = wa_cgl_group_meta($ov['primary']);
    $nameOf = static function (string $key, ?string $stored) use ($phoneToName): string {
        if ($stored !== null && $stored !== '') {
            return $stored;
        }
        foreach ([$key, '55' . $key, strlen($key) === 12 ? substr($key, 0, 4) . '9' . substr($key, 4) : ''] as $v) {
            if ($v !== '' && isset($phoneToName[$v])) {
                return $phoneToName[$v];
            }
        }
        return 'Não identificado';
    };
    $fmtPhone = static function (string $key): string {
        if (str_starts_with($key, 'u:')) {
            return 'usuário ' . substr($key, 2);
        }
        if (strlen($key) >= 12 && str_starts_with($key, '55')) {
            return '(' . substr($key, 2, 2) . ') ' . substr($key, 4);
        }
        return $key;
    };
    $totJoined = 0;
    $totPending = 0;
    foreach ($ov['parts'] as $p) {
        $totJoined += $p['joined'];
        $totPending += $p['pending'];
    }
    echo '<style>
.cglParts{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:10px;margin:10px 0 14px}
.cglPart{border:1px solid hsl(var(--border));border-radius:10px;padding:10px 12px;min-width:0}
.cglPart b{display:block}
.cglBar{height:6px;border-radius:4px;background:hsl(var(--secondary));overflow:hidden;margin:6px 0}
.cglBar i{display:block;height:100%;background:hsl(var(--primary))}
.cglLink{font-size:12px;word-break:break-all}
.cglRow{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;padding:9px 4px;border-bottom:1px solid hsl(var(--border))}
.cglRow > div{min-width:0}
.cglTag{display:inline-block;font-size:11px;font-weight:600;border-radius:999px;padding:2px 8px;margin-right:4px}
.cglTag.j{background:#dcfce7;color:#166534}.cglTag.i{background:#fef9c3;color:#854d0e}.cglTag.l{background:#f1f5f9;color:#475569}.cglTag.x{background:#fee2e2;color:#991b1b}
.cglActions{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:6px}
@media (max-width:480px){.cglParts{grid-template-columns:1fr}.cglActions .btn{width:100%}}
</style>';
    echo '<section class="card col12">';
    echo '<h3>Grupos da Meta e convites</h3>';
    echo '<p style="font-size:13px;color:hsl(var(--muted-foreground));line-height:1.55;margin:4px 0 0">Na API oficial cada grupo do WhatsApp tem no máximo <strong>' . (int)$ov['max'] . ' participantes</strong>. '
        . 'Quando um enche, o sistema cria a próxima parte sozinho e manda o convite dela. No sistema continua <strong>um grupo só</strong>: a mensagem enviada aqui sai em todas as partes, e o que chega de qualquer parte aparece neste chat. '
        . 'Um convite sem resposta guarda a vaga por ' . (int)$ov['hold_hours'] . ' h.</p>';
    echo '<div style="font-size:13px;margin-top:8px"><strong>' . count($ov['parts']) . '</strong> parte(s) · <strong>' . $totJoined . '</strong> no grupo · <strong>' . $totPending . '</strong> convite(s) aguardando</div>';
    echo '<div class="cglParts">';
    foreach ($ov['parts'] as $p) {
        $used = min($ov['max'], $p['joined'] + $p['pending']);
        $pct = $ov['max'] > 0 ? (int)round($used * 100 / $ov['max']) : 0;
        echo '<div class="cglPart"><b>Parte ' . (int)$p['number'] . ($p['number'] === 1 ? ' (principal)' : '') . '</b>';
        echo '<div class="cglBar"><i style="width:' . $pct . '%"></i></div>';
        echo '<div style="font-size:12px;color:hsl(var(--muted-foreground))">' . (int)$p['joined'] . ' no grupo · ' . (int)$p['pending'] . ' aguardando · ' . max(0, $ov['max'] - $used) . ' vaga(s)</div>';
        if ($p['link'] !== '') {
            echo '<div class="cglLink"><a href="' . h($p['link']) . '" target="_blank" rel="noopener">' . h($p['link']) . '</a></div>';
        }
        echo '</div>';
    }
    echo '</div>';

    echo '<div class="cglActions">';
    if ($gMeta !== null && trim((string)$gMeta['specialty']) !== '' && trim((string)$gMeta['city']) !== '') {
        $where = (string)$gMeta['specialty'] . ' · ' . (string)$gMeta['city'] . '/' . strtoupper((string)$gMeta['state']) . (trim((string)($gMeta['zone'] ?? '')) !== '' ? ' · ' . (string)$gMeta['zone'] : '');
        echo '<form method="post" action="/chat_group_invite_compatible_post.php" style="margin:0" onsubmit="return confirm(\'Enviar convite para todos os profissionais de ' . h(addslashes($where)) . ' que ainda não foram convidados? Fora das 24 h o convite sai pelo modelo aprovado (cobrado pela Meta).\')">';
        echo '<input type="hidden" name="group_id" value="' . h($groupId) . '">';
        echo '<button type="submit" class="btn btnPrimary">Convidar todos os profissionais compatíveis</button></form>';
        echo '<span style="font-size:12px;color:hsl(var(--muted-foreground))">' . h($where) . '</span>';
    } else {
        echo '<span style="font-size:12px;color:#854d0e">Para convidar os profissionais compatíveis, cadastre a especialidade e a cidade deste grupo em Grupos do WhatsApp.</span>';
    }
    echo '</div>';

    if ($ov['members']) {
        echo '<details style="margin-top:12px"' . (count($ov['members']) <= 30 ? ' open' : '') . '><summary style="cursor:pointer;font-weight:600">Situação dos convites (' . count($ov['members']) . ')</summary>';
        echo '<div style="max-height:420px;overflow-y:auto;margin-top:6px">';
        foreach ($ov['members'] as $m) {
            $key = (string)$m['contact_key'];
            $st = (string)$m['status'];
            $held = $st === 'invited' && (int)$m['invited_at'] >= time() - $ov['hold_hours'] * 3600;
            if ($st === 'joined') {
                $tag = '<span class="cglTag j">No grupo</span>';
                $when = (int)$m['joined_at'] ? 'entrou em ' . date('d/m H:i', (int)$m['joined_at']) : '';
            } elseif ($st === 'invited') {
                $tag = $held ? '<span class="cglTag i">Convidado</span>' : '<span class="cglTag x">Convite sem resposta</span>';
                $when = (int)$m['invited_at'] ? 'convite em ' . date('d/m H:i', (int)$m['invited_at']) . ((string)$m['invited_by'] === 'auto' ? ' (automático)' : ((string)$m['invited_by'] === 'captacao' ? ' (captação)' : '')) : '';
            } else {
                $tag = '<span class="cglTag l">Saiu</span>';
                $when = (int)$m['left_at'] ? 'em ' . date('d/m H:i', (int)$m['left_at']) : '';
            }
            echo '<div class="cglRow"><div><div style="font-weight:600">' . h($nameOf($key, $m['name'] ?? null)) . '</div>';
            echo '<div style="font-size:12px;color:hsl(var(--muted-foreground))">' . $tag . h($fmtPhone($key)) . ' · parte ' . ((int)$m['position'] + 1) . ($when !== '' ? ' · ' . h($when) : '') . '</div></div>';
            if ($st !== 'joined' && !str_starts_with($key, 'u:')) {
                echo '<form method="post" action="/chat_group_add_members.php" style="margin:0">';
                echo '<input type="hidden" name="group_id" value="' . h($groupId) . '">';
                $resendTo = (string)preg_replace('/\D+/', '', (string)preg_replace('/@.*$/', '', (string)($m['jid'] ?? '')));
                echo '<input type="hidden" name="participants[]" value="' . h($resendTo !== '' ? $resendTo : $key) . '">';
                echo '<button type="submit" class="btn" style="font-size:12px;padding:6px 12px">Reenviar convite</button></form>';
            }
            echo '</div>';
        }
        echo '</div></details>';
    }
    echo '</section>';
}

echo '<section class="card col6">';
echo '<h3>Participantes (' . count($participants) . ')</h3>';
echo '<div style="max-height:500px;overflow-y:auto">';
if (empty($participants)) {
    echo '<p style="color:hsl(var(--muted-foreground))">Nenhum participante encontrado.</p>';
} else {
    foreach ($participants as $participant) {
        $participantId = $participant['id'] ?? '';
        $isAdmin = isset($participant['admin']) && in_array($participant['admin'], ['admin', 'superadmin'], true);
        $isOwnNumber = ($participant['admin'] ?? '') === 'superadmin' && wa_groups_is_cloud();
        $resolved = resolveParticipant($participant, $lidToPhone, $phoneToName);
        
        echo '<div style="display:flex;align-items:center;justify-content:space-between;padding:12px;border-bottom:1px solid hsl(var(--border))">';
        echo '<div>';
        echo '<div style="font-weight:600">' . h($resolved['name']) . '</div>';
        echo '<div style="font-size:13px;color:hsl(var(--muted-foreground))">' . h($resolved['display_phone']) . '</div>';
        // Mostrar o ID cru (lid) em fonte pequena para referência técnica
        echo '<div style="font-size:10px;color:hsl(var(--muted-foreground));opacity:.6">' . h($participantId) . '</div>';
        if ($isAdmin) {
            echo '<div style="font-size:12px;color:hsl(var(--primary))">Administrador</div>';
        }
        if (!empty($participant['cloudPart'])) {
            echo '<div style="font-size:12px;color:hsl(var(--muted-foreground))">Parte ' . (int)$participant['cloudPart'] . ' do grupo</div>';
        }
        echo '</div>';
        echo '<div style="display:flex;gap:8px;flex-wrap:wrap">';
        if ($isOwnNumber) {
            echo '<span style="font-size:12px;color:hsl(var(--muted-foreground))">Número da empresa</span></div></div>';
            continue;
        }
        if (!wa_provider_can('group_promote')) {
            // API oficial: sem administradores além do número da empresa
        } elseif (!$isAdmin) {
            echo '<form method="post" action="/chat_group_promote_member.php" style="display:inline">';
            echo '<input type="hidden" name="group_id" value="' . h($groupId) . '">';
            echo '<input type="hidden" name="participant_id" value="' . h($participantId) . '">';
            echo '<button type="submit" class="btn" style="font-size:12px;padding:6px 12px">Promover</button>';
            echo '</form>';
        } else {
            echo '<form method="post" action="/chat_group_demote_member.php" style="display:inline">';
            echo '<input type="hidden" name="group_id" value="' . h($groupId) . '">';
            echo '<input type="hidden" name="participant_id" value="' . h($participantId) . '">';
            echo '<button type="submit" class="btn" style="font-size:12px;padding:6px 12px">Rebaixar</button>';
            echo '</form>';
        }
        echo '<form method="post" action="/chat_group_remove_member.php" style="display:inline" onsubmit="return confirm(\'Remover este participante?\')">';
        echo '<input type="hidden" name="group_id" value="' . h($groupId) . '">';
        echo '<input type="hidden" name="participant_id" value="' . h($participantId) . '">';
        echo '<button type="submit" class="btn" style="font-size:12px;padding:6px 12px;background:hsl(var(--destructive));color:white">Remover</button>';
        echo '</form>';
        echo '</div>';
        echo '</div>';
    }
}
echo '</div>';
echo '</section>';

echo '<section class="card col6">';
echo '<h3>' . (wa_provider_can('group_add_members') ? 'Adicionar Participantes' : 'Convidar participantes') . '</h3>';
if (!wa_provider_can('group_add_members')) {
    // API oficial: entra só quem aceitar o convite (máximo de participantes da Meta)
    echo '<div style="padding:12px;border-radius:10px;background:#fffbeb;border:1px solid #fde68a;color:#854d0e;font-size:13px;line-height:1.55;margin-bottom:12px">'
        . h(wa_provider_cannot_reason('group_add_members'))
        . (function_exists('wa_groups_is_cloud') && wa_groups_is_cloud() ? ' Cada pessoa recebe o link da parte do grupo que tem vaga (até ' . (function_exists('wa_cloud_group_max') ? wa_cloud_group_max() : WA_CLOUD_GROUP_MAX_PARTICIPANTS) . ' por parte). Quem já está no grupo não recebe; quem já foi convidado recebe de novo.' : '')
        . '</div>';
}

// Barra de filtros (filtragem client-side, sem recarregar a página).
// Os handlers são inline (oninput/onchange) para funcionar independentemente da ordem de carregamento.
echo '<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:12px">';
echo '<input type="text" id="filtroNome" oninput="filtrarParticipantes()" placeholder="Buscar por nome..." style="padding:9px 12px;border:1px solid hsl(var(--border));border-radius:8px;grid-column:span 2">';
echo '<input type="text" id="filtroTelefone" oninput="filtrarParticipantes()" placeholder="Buscar por telefone..." style="padding:9px 12px;border:1px solid hsl(var(--border));border-radius:8px">';
echo '<select id="filtroEspecialidade" onchange="filtrarParticipantes()" style="padding:9px 12px;border:1px solid hsl(var(--border));border-radius:8px">';
echo '<option value="">Todas as especialidades</option>';
foreach ($specialtyOptions as $sp) {
    echo '<option value="' . h(mb_strtolower((string)$sp)) . '">' . h((string)$sp) . '</option>';
}
echo '</select>';
echo '<select id="filtroCidade" onchange="filtrarParticipantes()" style="padding:9px 12px;border:1px solid hsl(var(--border));border-radius:8px;grid-column:span 2">';
echo '<option value="">Todas as cidades</option>';
foreach ($cityOptions as $ct) {
    echo '<option value="' . h(mb_strtolower((string)$ct)) . '">' . h((string)$ct) . '</option>';
}
echo '</select>';
echo '</div>';

// ================================================================
// SCRIPT DOS FILTROS — inline e autocontido (não depende de arquivo externo).
// Definido AQUI, logo após os campos, e também em window para os handlers inline.
// ================================================================
?>
<script>
window.filtrarParticipantes = function () {
  var lista = document.getElementById('listaParticipantes');
  if (!lista) return;
  function norm(s){ s = (s == null ? '' : String(s)).toLowerCase(); try { s = s.normalize('NFD').replace(/[\u0300-\u036f]/g, ''); } catch (e) {} return s; }
  function dig(s){ return (s == null ? '' : String(s)).replace(/[^0-9]/g, ''); }
  var fNome = document.getElementById('filtroNome');
  var fTel = document.getElementById('filtroTelefone');
  var fEsp = document.getElementById('filtroEspecialidade');
  var fCidade = document.getElementById('filtroCidade');
  var qNome = norm(fNome ? fNome.value : '');
  var qTel = dig(fTel ? fTel.value : '');
  var qEsp = fEsp ? fEsp.value : '';
  var qCidade = norm(fCidade ? fCidade.value : '');
  var itens = lista.getElementsByClassName('participante-item');
  var visiveis = 0;
  for (var i = 0; i < itens.length; i++) {
    var item = itens[i];
    var nome = norm(item.getAttribute('data-nome'));
    var tel = dig(item.getAttribute('data-telefone'));
    var esp = item.getAttribute('data-especialidade') || '';
    var cidade = norm(item.getAttribute('data-cidade'));
    var ok = true;
    if (qNome && nome.indexOf(qNome) === -1) ok = false;
    if (qTel && tel.indexOf(qTel) === -1) ok = false;
    if (qEsp && esp !== qEsp) ok = false;
    if (qCidade && cidade.indexOf(qCidade) === -1) ok = false;
    // IMPORTANTE: usar setProperty com "important" porque o layout global tem
    // uma regra "label[style]{display:grid !important}" que sobrescreveria um
    // item.style.display normal, impedindo os itens de sumir.
    if (ok) {
      item.style.setProperty('display', 'flex', 'important');
      visiveis++;
    } else {
      item.style.setProperty('display', 'none', 'important');
    }
  }
  var contador = document.getElementById('contadorResultados');
  if (contador) contador.textContent = visiveis;
  var semResultados = document.getElementById('semResultados');
  if (semResultados) semResultados.style.display = (visiveis === 0) ? 'block' : 'none';
};
window.contarSelecionadosParticipantes = function () {
  var lista = document.getElementById('listaParticipantes');
  if (!lista) return;
  var n = lista.querySelectorAll('.participante-check:checked').length;
  var el = document.getElementById('contadorSelecionados');
  if (el) el.textContent = n;
};
window.selecionarVisiveis = function () {
  var lista = document.getElementById('listaParticipantes');
  if (!lista) return;
  var itens = lista.getElementsByClassName('participante-item');
  for (var i = 0; i < itens.length; i++) {
    if (itens[i].style.display !== 'none') {
      var cb = itens[i].querySelector('.participante-check');
      if (cb) cb.checked = true;
    }
  }
  window.contarSelecionadosParticipantes();
};
window.limparSelecaoParticipantes = function () {
  var lista = document.getElementById('listaParticipantes');
  if (!lista) return;
  var cbs = lista.querySelectorAll('.participante-check');
  for (var i = 0; i < cbs.length; i++) { cbs[i].checked = false; }
  window.contarSelecionadosParticipantes();
};
// Bind redundante por eventos (além dos handlers inline), garantindo funcionamento.
(function () {
  function bind() {
    var campos = ['filtroNome', 'filtroTelefone', 'filtroEspecialidade', 'filtroCidade'];
    for (var i = 0; i < campos.length; i++) {
      var el = document.getElementById(campos[i]);
      if (el && !el._mgBound) {
        el._mgBound = true;
        el.addEventListener('input', window.filtrarParticipantes);
        el.addEventListener('keyup', window.filtrarParticipantes);
        el.addEventListener('change', window.filtrarParticipantes);
      }
    }
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bind);
  } else {
    bind();
  }
  // Reforço: tenta vincular novamente após breve intervalo (caso a lista seja montada depois).
  setTimeout(bind, 300);
})();
</script>
<?php

// Ações rápidas de seleção + contador de resultados
echo '<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:8px;flex-wrap:wrap">';
echo '<div style="display:flex;gap:8px;flex-wrap:wrap">';
echo '<button type="button" class="btn" onclick="selecionarVisiveis()" style="font-size:12px;padding:6px 12px">Selecionar visíveis</button>';
echo '<button type="button" class="btn" onclick="limparSelecaoParticipantes()" style="font-size:12px;padding:6px 12px">Limpar seleção</button>';
echo '</div>';
echo '<div style="font-size:12px;color:hsl(var(--muted-foreground))"><span id="contadorResultados">' . count($professionals) . '</span> profissional(is) • <span id="contadorSelecionados">0</span> selecionado(s)</div>';
echo '</div>';

echo '<form method="post" action="/chat_group_add_members.php">';
echo '<input type="hidden" name="group_id" value="' . h($groupId) . '">';
echo '<div id="listaParticipantes" style="max-height:400px;overflow-y:auto;border:1px solid hsl(var(--border));border-radius:8px;padding:12px;margin-bottom:12px">';
$totalRenderizados = 0;
foreach ($professionals as $prof) {
    $phone = preg_replace('/\D/', '', $prof['phone'] ?? '');
    if (empty($phone)) continue;
    $totalRenderizados++;

    $nomeAttr = mb_strtolower(trim((string)$prof['name']));
    $telAttr = $phone; // só dígitos, facilita a busca por telefone
    $espAttr = mb_strtolower(trim((string)($prof['specialty'] ?? '')));
    $espLabel = trim((string)($prof['specialty'] ?? ''));
    $cityLabel = trim((string)($prof['city'] ?? ''));
    $cityAttr = mb_strtolower($cityLabel); // pode conter várias cidades separadas por vírgula

    echo '<label class="participante-item" data-nome="' . h($nomeAttr) . '" data-telefone="' . h($telAttr) . '" data-especialidade="' . h($espAttr) . '" data-cidade="' . h($cityAttr) . '" style="display:flex;align-items:center;gap:8px;padding:8px;border-bottom:1px solid hsl(var(--border))">';
    echo '<input type="checkbox" class="participante-check" name="participants[]" value="' . h($phone) . '" onchange="contarSelecionadosParticipantes()">';
    echo '<div style="min-width:0">';
    echo '<div style="font-weight:600">' . h($prof['name']) . '</div>';
    echo '<div style="font-size:13px;color:hsl(var(--muted-foreground))">' . h($prof['phone']);
    if ($espLabel !== '') {
        echo ' • <span style="color:hsl(var(--primary))">' . h($espLabel) . '</span>';
    }
    if ($cityLabel !== '') {
        echo ' • <span style="color:hsl(var(--muted-foreground))">📍 ' . h($cityLabel) . '</span>';
    }
    echo '</div>';
    echo '</div>';
    echo '</label>';
}
echo '<div id="semResultados" style="display:none;padding:20px;text-align:center;color:hsl(var(--muted-foreground))">Nenhum profissional encontrado com os filtros aplicados.</div>';
echo '</div>';
echo '<button type="submit" class="btn btnPrimary">' . (wa_provider_can('group_add_members') ? 'Adicionar Selecionados' : 'Enviar convite aos selecionados') . '</button>';
echo '</form>';
echo '</section>';

echo '</div>';

view_footer();
