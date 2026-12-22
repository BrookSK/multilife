<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
rbac_require_permission('users.manage');

// Buscar especialidades
$specialtiesStmt = db()->query("SELECT id, name FROM specialties WHERE status = 'active' ORDER BY name ASC");
$specialties = $specialtiesStmt->fetchAll();

// Buscar roles disponíveis
$rolesStmt = db()->query("SELECT id, slug, name FROM roles ORDER BY name ASC");
$roles = $rolesStmt->fetchAll(PDO::FETCH_ASSOC);

// Parâmetros pré-preenchidos (vindos do chat)
$prefName = trim((string)($_GET['name'] ?? ''));
$prefPhone = trim((string)($_GET['phone'] ?? ''));
$prefRole = trim((string)($_GET['role'] ?? ''));


// ====================================================================
// Novo PROFISSIONAL: formulário enxuto, só com o que a captação usa.
// Grava pelo mesmo caminho do cadastro rápido do Chat ao Vivo
// (professional_quick_create_post.php): sem senha, e o profissional pode
// ser completado depois em Editar.
// ====================================================================
if ($prefRole === 'profissional') {
    view_header('Novo profissional');
    $specNames = array_map(static fn($s) => (string)$s['name'], $specialties);
    $inp = 'width:100%;padding:11px;border:1px solid hsl(var(--border));border-radius:8px;font-size:14px';
    echo '<div class="card">';
    echo '<div style="display:flex;align-items:flex-end;justify-content:space-between;gap:12px;flex-wrap:wrap">';
    echo '<div><div style="font-size:22px;font-weight:900;margin-bottom:6px">Novo profissional</div>';
    echo '<div style="color:hsl(var(--muted-foreground));font-size:14px;line-height:1.6">Preencha o que a captação usa. O resto pode ser completado depois, em Editar.</div></div>';
    echo '<a class="btn" href="/users_list.php?role=profissional">Voltar</a>';
    echo '</div><div style="height:14px"></div>';
    echo '<div id="npError" style="display:none;background:#f8d7da;color:#721c24;padding:10px 12px;border-radius:8px;margin-bottom:12px;font-size:13px;max-width:680px"></div>';
    echo '<div id="npDup" style="display:none;background:#fff3cd;color:#664d03;border:1px solid #ffe69c;padding:12px 14px;border-radius:8px;margin-bottom:12px;font-size:13px;max-width:680px"></div>';
    echo '<div style="display:grid;gap:12px;max-width:680px">';
    echo '<label>Nome *<input id="npName" style="' . $inp . '" placeholder="Nome completo" value="' . h($prefName) . '"></label>';
    echo '<label>Telefone * <span class="helpText">só números, com 55 + DDD + número com o 9</span><input id="npPhone" style="' . $inp . '" placeholder="5517988093160" value="' . h($prefPhone) . '"></label>';
    echo '<label>E-mail (opcional)<input type="email" id="npEmail" style="' . $inp . '" placeholder="email@exemplo.com"></label>';
    echo '<label>Profissão / especialidade<select id="npSpecialty" style="' . $inp . '"><option value="">Selecione...</option>';
    foreach ($specNames as $sn) { echo '<option value="' . h($sn) . '">' . h($sn) . '</option>'; }
    echo '</select></label>';
    echo '<div style="display:grid;grid-template-columns:1fr 90px;gap:12px">';
    echo '<label>Cidade<input id="npCity" style="' . $inp . '" placeholder="Ex: Rio de Janeiro"></label>';
    echo '<label>UF<input id="npState" maxlength="2" style="' . $inp . ';text-transform:uppercase" placeholder="RJ"></label>';
    echo '</div>';
    echo '<label>Bairro <span class="helpText">a zona (Zona Sul, Zona Norte...) sai do bairro</span><input id="npNeighborhood" style="' . $inp . '" placeholder="Ex: Botafogo"></label>';
    echo '<label>Quem indicou<input id="npReferredBy" style="' . $inp . '" placeholder="Nome de quem passou o contato"></label>';
    echo '<label style="display:flex;align-items:center;gap:8px"><input type="checkbox" id="npOptIn"> Aceitou entrar no grupo de captação <span class="helpText">(marque só depois do "sim")</span></label>';
    echo '<div style="display:flex;gap:10px;justify-content:flex-end"><a class="btn" href="/users_list.php?role=profissional">Cancelar</a>';
    echo '<button class="btn btnPrimary" type="button" id="npSave" onclick="npSubmit(false)">Salvar profissional</button></div>';
    echo '</div></div>';
    ?>
<script>
function npSubmit(force) {
  var v = function (id) { return (document.getElementById(id) || {}).value || ''; };
  var err = document.getElementById('npError'), dup = document.getElementById('npDup'), btn = document.getElementById('npSave');
  err.style.display = 'none'; if (!force) { dup.style.display = 'none'; dup.innerHTML = ''; }
  if (!v('npName').trim()) { err.textContent = 'Informe o nome do profissional.'; err.style.display = 'block'; return; }
  if (v('npPhone').replace(/\D/g, '').length < 10) { err.textContent = 'Informe um telefone válido (com DDD).'; err.style.display = 'block'; return; }
  var fd = new FormData();
  fd.append('name', v('npName')); fd.append('phone', v('npPhone')); fd.append('email', v('npEmail'));
  fd.append('specialty', v('npSpecialty')); fd.append('city', v('npCity')); fd.append('state', v('npState'));
  fd.append('neighborhood', v('npNeighborhood')); fd.append('referred_by', v('npReferredBy'));
  if (document.getElementById('npOptIn').checked) fd.append('group_opt_in', '1');
  if (force) fd.append('force', '1');
  btn.disabled = true; btn.textContent = 'Salvando...';
  fetch('/professional_quick_create_post.php', { method: 'POST', body: fd })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      btn.disabled = false; btn.textContent = 'Salvar profissional';
      if (d && d.ok) { window.location.href = '/users_list.php?role=profissional'; return; }
      if (d && d.needs_confirmation && Array.isArray(d.duplicates)) {
        var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]); }); };
        var h = '<strong>Já existe profissional parecido:</strong>';
        d.duplicates.forEach(function (x) { h += '<div style="padding:6px 0;border-top:1px solid #ffe69c">' + esc(x.name) + (x.phone ? ' - ' + esc(x.phone) : '') + (x.specialty ? ' · ' + esc(x.specialty) : '') + ' (' + (x.reason === 'phone' ? 'mesmo telefone' : 'nome parecido') + ')</div>'; });
        h += '<div style="margin-top:8px">São pessoas diferentes?</div><button type="button" class="btn" style="margin-top:6px" onclick="npSubmit(true)">Cadastrar mesmo assim</button>';
        dup.innerHTML = h; dup.style.display = 'block'; return;
      }
      err.textContent = (d && d.message) ? d.message : 'Erro ao cadastrar.'; err.style.display = 'block';
    })
    .catch(function () { btn.disabled = false; btn.textContent = 'Salvar profissional'; err.textContent = 'Erro de conexão. Tente novamente.'; err.style.display = 'block'; });
}
</script>
<?php
    view_footer();
    exit;
}

view_header('Novo usuário');

echo '<div class="card">';
echo '<div style="display:flex;align-items:flex-end;justify-content:space-between;gap:12px;flex-wrap:wrap">';
echo '<div>';
echo '<div style="font-size:22px;font-weight:900;margin-bottom:6px">Novo usuário</div>';
echo '<div style="color:hsl(var(--muted-foreground));font-size:14px;line-height:1.6">Crie um usuário e atribua perfis de acesso.</div>';
echo '</div>';
echo '<div style="display:flex;gap:10px;flex-wrap:wrap">';
echo '<a class="btn" href="/users_list.php">Voltar</a>';
echo '</div>';
echo '</div>';

echo '<div style="height:14px"></div>';

echo '<form method="post" action="/users_create_post.php" style="display:grid;gap:12px;max-width:680px">';
echo '<label>Nome<input name="name" required placeholder="Nome" value="' . h($prefName) . '"></label>';
echo '<label>E-mail<input type="email" name="email" required placeholder="email@empresa.com"></label>';
echo '<label>Telefone (para WhatsApp/API do WhatsApp)<input name="phone" maxlength="30" placeholder="5511999999999" value="' . h($prefPhone) . '"></label>';
echo '<label>Especialidade (para profissionais)<select name="specialty">';
echo '<option value="">Nenhuma / Não é profissional</option>';
foreach ($specialties as $spec) {
    echo '<option value="' . h((string)$spec['name']) . '">' . h((string)$spec['name']) . '</option>';
}
echo '</select></label>';
echo '<label>Senha<input type="password" name="password" required minlength="8" placeholder="Mínimo 8 caracteres"></label>';
echo '<label>Status<select name="status">';
echo '<option value="active">active</option>';
echo '<option value="inactive">inactive</option>';
echo '</select></label>';
echo '<label>Tipo de profissional<select name="professional_type">';
echo '<option value="new">Profissional novo</option>';
echo '<option value="legacy">Profissional antigo</option>';
echo '</select><span class="helpText">Define se o profissional é novo ou antigo. Usado no envio de documentos específicos para cada grupo.</span></label>';

// Seção de Perfis/Roles
echo '<div style="margin-top:8px;padding:16px;border:1px solid hsl(var(--border));border-radius:8px;background:hsla(var(--primary)/.03)">';
echo '<div style="font-weight:700;margin-bottom:10px">Perfil de Acesso</div>';
echo '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:8px">';
foreach ($roles as $role) {
    $checked = ($prefRole === $role['slug']) ? ' checked' : '';
    $roleLabel = ucfirst($role['name'] ?? $role['slug']);
    echo '<label style="display:flex;align-items:center;gap:8px;padding:8px 12px;border:1px solid hsl(var(--border));border-radius:6px;cursor:pointer;font-size:13px">';
    echo '<input type="radio" name="role" value="' . h($role['slug']) . '"' . $checked . '>';
    echo '<strong>' . h($roleLabel) . '</strong>';
    echo '</label>';
}
echo '</div>';
echo '</div>';

echo '<div style="display:flex;gap:10px;flex-wrap:wrap;justify-content:flex-end">';
echo '<a class="btn" href="/users_list.php">Cancelar</a>';
echo '<button class="btn btnPrimary" type="submit">Salvar</button>';
echo '</div>';
echo '</form>';

echo '</div>';

view_footer();
