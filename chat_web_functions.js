// Funções do Chat Web - Arquivo JavaScript externo

// Captura de erros
window.onerror = function(msg, url, line, col, error) {
  var errorData = {
    message: msg,
    url: url,
    line: line,
    col: col,
    stack: error ? error.stack : null
  };
  fetch("/chat_log_error.php", {
    method: "POST",
    headers: {"Content-Type": "application/json"},
    body: JSON.stringify(errorData)
  }).catch(function(){});
  console.error("JS Error:", msg, "at", line + ":" + col);
  return false;
};

// DURAÇÃO DOS ÁUDIOS (início)
// Áudio gravado no navegador (WebM) pode vir sem a duração gravada no arquivo: o
// player mostra só "0:00" em vez de "0:00 / 0:05". Antes de tocar, o navegador é
// levado ao fim do arquivo (aí descobre a duração) e volta ao início.
function chatAudioFixDuration(a) {
  if (!a || a.tagName !== 'AUDIO' || a.getAttribute('data-dur-fix') || isFinite(a.duration) || !a.paused || a.currentTime > 0) return;
  a.setAttribute('data-dur-fix', '1');
  var back = function () {
    if (!isFinite(a.duration)) return;
    a.removeEventListener('durationchange', back);
    a.removeEventListener('timeupdate', back);
    try { a.currentTime = 0; } catch (e) {}
  };
  a.addEventListener('durationchange', back);
  a.addEventListener('timeupdate', back);
  try { a.currentTime = 1e7; } catch (e) {}
}
document.addEventListener('loadedmetadata', function (e) { chatAudioFixDuration(e.target); }, true);
function chatAudioFixAll() {
  document.querySelectorAll('audio').forEach(function (a) { if (a.readyState >= 1) chatAudioFixDuration(a); });
}
if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', chatAudioFixAll);
} else {
  chatAudioFixAll();
}
// DURAÇÃO DOS ÁUDIOS (fim)

// Funções de modal
function openNewChatModal() {
  const modal = document.getElementById("newChatModal");
  if (modal) {
    modal.style.display = "flex";
  }
}

function closeNewChatModal() {
  document.getElementById("newChatModal").style.display = "none";
}

var groupModalInitialized = false;

function openCreateGroupModal() {
  document.getElementById("createGroupModal").style.display = "flex";
  if(!groupModalInitialized) {
    initGroupModalCities();
    groupModalInitialized = true;
  }
}

function closeCreateGroupModal() {
  document.getElementById("createGroupModal").style.display = "none";
}

function closeAssignmentModal() {
  document.getElementById("assignmentModal").style.display = "none";
  document.getElementById("assignmentForm").reset();
}

// Monta a URL do chat mantendo os filtros atuais da lista (aba, WhatsApp,
// atendente e busca). Os filtros vão sempre explícitos (mesmo vazios) para o
// servidor atualizar o que guarda na sessão.
function chatListUrl(overrides, chatId) {
  var f = Object.assign({ type: 'all', instance: '', attendant: '', q: '' }, window.chatFilters || {}, overrides || {});
  var params = new URLSearchParams();
  if (chatId) params.set('chat', chatId);
  params.set('type', f.type || 'all');
  params.set('instance', f.instance || '');
  params.set('attendant', f.attendant || '0');
  params.set('q', f.q || '');
  // WhatsApp da conversa aberta (separa o mesmo contato em números diferentes)
  if (chatId && !f.instance && f.chatInstance) params.set('ci', f.chatInstance);
  return '/chat_web.php?' + params.toString();
}

// WhatsApp (instância) da conversa aberta: o da conversa (ci) ou o filtro da lista.
function chatCurrentInstance() {
  var f = window.chatFilters || {};
  return f.chatInstance || f.instance || '';
}

function closeInfoPanel() {
  window.location.href = chatListUrl();
}

// Mostrar / ocultar o painel de detalhes da direita (preferência salva no navegador).
// show: true = mostrar, false = ocultar, undefined = alternar.
function toggleInfoPanel(show) {
  var container = document.getElementById('whatsappContainer');
  if (!container) return;
  // Celular: os detalhes abrem por cima da conversa (tela cheia) e não mexem na preferência do computador
  if (window.matchMedia && window.matchMedia('(max-width: 980px)').matches) {
    var open = (typeof show === 'boolean') ? show : !container.classList.contains('info-open-m');
    container.classList.toggle('info-open-m', open);
    document.body.style.overflow = open ? 'hidden' : '';
    return;
  }
  var hide = (typeof show === 'boolean') ? !show : !container.classList.contains('info-hidden');
  container.classList.toggle('info-hidden', hide);
  try { localStorage.setItem('chatInfoPanelHidden', hide ? '1' : '0'); } catch (e) {}
}

// Função de atribuição de paciente
async function openAssignmentModal() {
  const demandSelect = document.getElementById("demandSelect");
  if(!demandSelect || !demandSelect.value) {
    alert("Por favor, selecione um card de captação primeiro.");
    return;
  }
  const selectedOption = demandSelect.options[demandSelect.selectedIndex];
  const demandId = demandSelect.value;
  const demandText = selectedOption.text;
  const professionalUserId = selectedOption.getAttribute("data-user-id");
  
  document.getElementById("professionalName").textContent = window.chatName || window.chatId || "";
  document.getElementById("demandInfo").textContent = demandText;
  document.getElementById("assignmentModal").style.display = "flex";
  
  if (professionalUserId) {
    try {
      const response = await fetch("/api/get_user_specialty.php?user_id=" + professionalUserId);
      const data = await response.json();
      if (data.specialty_id) {
        const specialtySelect = document.getElementById("specialty");
        specialtySelect.value = data.specialty_id;
        // Carregar serviços da especialidade automaticamente
        loadSpecialtyServices();
      }
    } catch (err) {
      console.error("Erro ao buscar especialidade:", err);
    }
  }
}

function handlePatientSelection() {
  const patientSelect = document.getElementById("patientId");
  if (patientSelect && patientSelect.value === "new") {
    if (confirm("Você será redirecionado para o formulário de cadastro de paciente. Deseja continuar?")) {
      const chatId = window.chatId || "";
      window.location.href = "/patients_create.php?from_chat=1&from_assignment_modal=1&chat_id=" + encodeURIComponent(chatId);
    } else {
      patientSelect.value = "";
    }
  }
}

// Carregar serviços da especialidade selecionada
async function loadSpecialtyServices() {
  const specialtySelect = document.getElementById("specialty");
  const serviceSelect = document.getElementById("serviceType");
  const serviceMinValue = document.getElementById("serviceMinValue");
  
  if (!specialtySelect || !serviceSelect) return;
  
  const specialtyId = specialtySelect.value;
  
  // Limpar select de serviços
  serviceSelect.innerHTML = '<option value="">Carregando...</option>';
  serviceMinValue.value = "0";
  
  if (!specialtyId) {
    serviceSelect.innerHTML = '<option value="">Selecione primeiro a especialidade...</option>';
    return;
  }
  
  try {
    const response = await fetch("/api/get_specialty_services.php?specialty_id=" + specialtyId);
    const data = await response.json();
    
    if (data.error) {
      serviceSelect.innerHTML = '<option value="">Erro ao carregar serviços</option>';
      return;
    }
    
    if (!data.services || data.services.length === 0) {
      serviceSelect.innerHTML = '<option value="">Nenhum serviço cadastrado para esta especialidade</option>';
      return;
    }
    
    serviceSelect.innerHTML = '<option value="">Selecione o tipo de serviço...</option>';
    data.services.forEach(function(service) {
      const option = document.createElement("option");
      option.value = service.id;
      option.textContent = service.service_name + (service.description ? " - " + service.description : "");
      option.setAttribute("data-min-value", service.base_value);
      serviceSelect.appendChild(option);
    });
    
  } catch (err) {
    console.error("Erro ao carregar serviços:", err);
    serviceSelect.innerHTML = '<option value="">Erro ao carregar serviços</option>';
  }
}

// Atualizar valor mínimo quando serviço é selecionado
function updateMinimumValue() {
  const serviceSelect = document.getElementById("serviceType");
  const serviceMinValue = document.getElementById("serviceMinValue");
  const agreedValueInput = document.getElementById("agreedValue");
  const authorizedValueInput = document.getElementById("authorizedValue");
  
  if (!serviceSelect || !serviceMinValue) return;
  
  const selectedOption = serviceSelect.options[serviceSelect.selectedIndex];
  const minValue = parseFloat(selectedOption.getAttribute("data-min-value") || "0");
  
  serviceMinValue.value = minValue.toString();
  
  // Atualizar atributo min dos inputs
  if (agreedValueInput) {
    agreedValueInput.setAttribute("min", minValue.toString());
    agreedValueInput.setAttribute("placeholder", "Mínimo: R$ " + minValue.toFixed(2));
  }
  if (authorizedValueInput) {
    authorizedValueInput.setAttribute("min", minValue.toString());
    authorizedValueInput.setAttribute("placeholder", "Mínimo: R$ " + minValue.toFixed(2));
  }
}

// Função de filtro de grupos
function loadGroupsByFilter() {
  const specialty = document.getElementById("groupSpecialty").value;
  const region = document.getElementById("groupRegion").value;
  const select = document.getElementById("selectedGroup");
  
  select.innerHTML = "<option value=''>Carregando...</option>";
  
  fetch("/chat_get_filtered_groups.php?specialty=" + encodeURIComponent(specialty) + "&region=" + encodeURIComponent(region))
    .then(r => r.json())
    .then(data => {
      if(data.success && data.groups) {
        select.innerHTML = "<option value=''>Selecione um grupo...</option>";
        data.groups.forEach(group => {
          const option = document.createElement("option");
          option.value = group.group_jid;
          option.textContent = group.group_name + (group.specialty ? " (" + group.specialty + ")" : "");
          select.appendChild(option);
        });
        if(data.groups.length === 0) {
          select.innerHTML = "<option value=''>Nenhum grupo encontrado</option>";
        }
      } else {
        select.innerHTML = "<option value=''>Erro ao carregar grupos</option>";
      }
    })
    .catch(e => {
      select.innerHTML = "<option value=''>Erro ao carregar grupos</option>";
      console.error("Erro:", e);
    });
}

// Função de envio de convite para grupo
function sendGroupInvite() {
  const chatId = window.chatId || "";
  const groupJid = document.getElementById("selectedGroup").value;
  const welcomeMessage = document.getElementById("welcomeMessage").value;
  
  if(!groupJid) {
    alert("Por favor, selecione um grupo");
    return;
  }
  
  if(confirm("Deseja enviar o convite para este grupo?")) {
    const btn = event.target;
    btn.disabled = true;
    btn.textContent = "Enviando...";
    
    fetch("/chat_send_group_invite.php", {
      method: "POST",
      headers: {"Content-Type": "application/json"},
      body: JSON.stringify({
        chat_id: chatId,
        group_jid: groupJid,
        welcome_message: welcomeMessage
      })
    })
    .then(r => r.json())
    .then(data => {
      if(data.success) {
        alert("Convite enviado com sucesso!");
        document.getElementById("selectedGroup").value = "";
      } else {
        alert("Erro ao enviar convite: " + (data.error || "Erro desconhecido"));
      }
    })
    .catch(e => {
      alert("Erro ao enviar convite: " + e.message);
    })
    .finally(() => {
      btn.disabled = false;
      btn.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="display:inline-block;vertical-align:middle;margin-right:6px"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75"/></svg>Enviar Convite';
    });
  }
}

// Outras funções auxiliares
function syncWhatsAppGroups() {
  const btn = document.getElementById("syncBtn");
  const icon = document.getElementById("syncIcon");
  btn.disabled = true;
  icon.classList.add("rotating");

  // Preservar o filtro de WhatsApp (instância) selecionado na tela
  const instance = new URLSearchParams(window.location.search).get("instance") || "";
  const instanceQS = instance ? ("&instance=" + encodeURIComponent(instance)) : "";

  // 1) Grupos
  fetch("/chat_sync_groups.php")
    .then(r => r.json())
    .then(data => {
      // 2) Conversas/contatos existentes na instância (popula a lista)
      return fetch("/chat_sync_whatsapp.php?ajax=1" + instanceQS)
        .then(r => r.json())
        .then(chatData => {
          // 3) Nomes e fotos dos contatos
          return fetch("/chat_sync_contacts.php?action=sync_all")
            .then(r => r.json())
            .then(contactData => {
              const msgInfo = data.success ? "Grupos OK" : "Erro grupos";
              const chatInfo = chatData.success ? (chatData.message || "Conversas OK") : ("Erro conversas: " + (chatData.message || ""));
              const contactInfo = contactData.success ? (contactData.updated + " contatos atualizados") : "Erro contatos";
              alert("Sincronização concluída!\n" + msgInfo + "\n" + chatInfo + "\n" + contactInfo);
              location.reload();
            });
        });
    })
    .catch(err => {
      alert("Erro ao sincronizar: " + err.message);
    })
    .finally(() => {
      btn.disabled = false;
      icon.classList.remove("rotating");
    });
}

function syncWhatsApp() {
  var msg = "Sincronizar todas as conversas e grupos do WhatsApp?";
  if(confirm(msg)) {
    window.location.href = "/chat_sync_whatsapp.php";
  }
}

function toggleActionsMenu(e) {
  if(e) {
    e.preventDefault();
    e.stopPropagation();
  }
  const menu = document.getElementById("actionsMenu");
  if(menu) {
    menu.classList.toggle("show");
  }
}

function toggleChatMenu(e) {
  e.stopPropagation();
  alert("Menu do chat em desenvolvimento");
}

function searchInChat() {
  alert("Busca no chat em desenvolvimento");
}

function dispararFluxo() {
  alert("Funcionalidade em desenvolvimento");
}

function dispararRemarketing() {
  alert("Funcionalidade em desenvolvimento");
}

function filterProfessionals() {
  const search = document.getElementById("professionalSearch").value.toLowerCase();
  const select = document.getElementById("professionalSelect");
  const options = select.options;
  for (let i = 0; i < options.length; i++) {
    const option = options[i];
    if (i === 0) continue;
    const name = option.getAttribute("data-name") || "";
    const phone = option.getAttribute("data-phone") || "";
    if (name.includes(search) || phone.includes(search)) {
      option.style.display = "";
    } else {
      option.style.display = "none";
    }
  }
}

function filterPatients() {
  const search = document.getElementById("patientSearch").value.toLowerCase();
  const select = document.getElementById("patientSelect");
  const options = select.options;
  for (let i = 0; i < options.length; i++) {
    const option = options[i];
    if (i === 0) continue;
    const name = option.getAttribute("data-name") || "";
    const phone = option.getAttribute("data-phone") || "";
    if (name.includes(search) || phone.includes(search)) {
      option.style.display = "";
    } else {
      option.style.display = "none";
    }
  }
}

function switchTab(tab) {
  document.getElementById("tabProfessionals").style.borderBottomColor = "transparent";
  document.getElementById("tabProfessionals").style.color = "#54656f";
  document.getElementById("tabPatients").style.borderBottomColor = "transparent";
  document.getElementById("tabPatients").style.color = "#54656f";
  document.getElementById("tabManual").style.borderBottomColor = "transparent";
  document.getElementById("tabManual").style.color = "#54656f";
  document.getElementById("contentProfessionals").style.display = "none";
  document.getElementById("contentPatients").style.display = "none";
  document.getElementById("contentManual").style.display = "none";
  document.getElementById("professionalSelect").value = "";
  document.getElementById("patientSelect").value = "";
  document.getElementById("manualPhone").value = "";
  if (tab === "professionals") {
    document.getElementById("tabProfessionals").style.borderBottomColor = "#00a884";
    document.getElementById("tabProfessionals").style.color = "#00a884";
    document.getElementById("contentProfessionals").style.display = "block";
  } else if (tab === "patients") {
    document.getElementById("tabPatients").style.borderBottomColor = "#00a884";
    document.getElementById("tabPatients").style.color = "#00a884";
    document.getElementById("contentPatients").style.display = "block";
  } else if (tab === "manual") {
    document.getElementById("tabManual").style.borderBottomColor = "#00a884";
    document.getElementById("tabManual").style.color = "#00a884";
    document.getElementById("contentManual").style.display = "block";
  }
}

// Listener do formulário de atribuição de paciente
document.addEventListener("DOMContentLoaded", function() {
  const assignmentForm = document.getElementById("assignmentForm");
  if (assignmentForm) {
    assignmentForm.addEventListener("submit", function(e) {
      e.preventDefault();
      
      const demandSelect = document.getElementById("demandSelect");
      const patientId = document.getElementById("patientId").value;
      const specialtySelect = document.getElementById("specialty");
      const specialtyId = specialtySelect.value;
      const specialtyName = specialtySelect.options[specialtySelect.selectedIndex].getAttribute("data-name") || "";
      const serviceType = document.getElementById("serviceType").value;
      const sessionQuantity = document.getElementById("sessionQuantity").value;
      const sessionFrequency = document.getElementById("sessionFrequency").value;
      const agreedValue = parseFloat(document.getElementById("agreedValue").value);
      const authorizedValue = parseFloat(document.getElementById("authorizedValue").value);
      const serviceMinValue = parseFloat(document.getElementById("serviceMinValue").value || "0");
      const notes = document.getElementById("assignmentNotes").value;
      const healthInsurerId = document.getElementById("healthInsurer").value;
      
      if (!demandSelect || !demandSelect.value) {
        alert("Por favor, selecione um card de captação primeiro.");
        return;
      }
      
      const demandId = demandSelect.value;
      const professionalJid = window.chatId || "";
      
      if (!patientId || patientId === "new") {
        alert("Por favor, selecione um paciente válido.");
        return;
      }
      
      // Validar valores mínimos
      if (agreedValue < serviceMinValue) {
        alert("O Valor Acordado (R$ " + agreedValue.toFixed(2) + ") não pode ser menor que o valor mínimo do serviço (R$ " + serviceMinValue.toFixed(2) + ")");
        return;
      }
      
      if (authorizedValue < serviceMinValue) {
        alert("O Valor Autorizado (R$ " + authorizedValue.toFixed(2) + ") não pode ser menor que o valor mínimo do serviço (R$ " + serviceMinValue.toFixed(2) + ")");
        return;
      }
      
      if (agreedValue > authorizedValue) {
        if (!confirm("ATENÇÃO: O Valor Acordado (R$ " + agreedValue.toFixed(2) + ") é MAIOR que o Valor Autorizado (R$ " + authorizedValue.toFixed(2) + "). Isso resultará em PREJUÍZO de R$ " + (agreedValue - authorizedValue).toFixed(2) + ". Deseja continuar?")) {
          return;
        }
      }
      
      fetch("/chat_assign_patient.php", {
        method: "POST",
        headers: {"Content-Type": "application/json"},
        body: JSON.stringify({
          demand_id: demandId,
          patient_id: patientId,
          professional_jid: professionalJid,
          specialty_id: specialtyId,
          specialty: specialtyName,
          service_type_id: serviceType,
          session_quantity: sessionQuantity,
          session_frequency: sessionFrequency,
          agreed_value: agreedValue,
          authorized_value: authorizedValue,
          health_insurer_id: healthInsurerId,
          notes: notes
        })
      })
      .then(r => r.json())
      .then(data => {
        if(data.success) {
          alert("Paciente atribuído com sucesso! Mensagem enviada ao profissional.");
          closeAssignmentModal();
          location.reload();
        } else {
          alert("Erro: " + (data.error || "Erro ao atribuir paciente"));
        }
      })
      .catch(err => {
        alert("Erro ao processar atribuição: " + err.message);
      });
    });
  }
});

// Variável global para armazenar arquivo selecionado
let selectedMediaFile = null;
let selectedMediaType = null;

// Função para selecionar mídia (não envia automaticamente)
function handleMediaUpload(input, mediaType) {
  console.log('=== INICIO handleMediaUpload ===');
  console.log('Tipo de mídia:', mediaType);
  console.log('Input files:', input.files);
  
  const file = input.files[0];
  if (!file) {
    console.warn('Nenhum arquivo selecionado');
    return;
  }
  
  console.log('Arquivo selecionado:', {
    name: file.name,
    size: file.size,
    type: file.type
  });
  
  // Validar tamanho
  const maxSize = mediaType === 'video' ? 25 * 1024 * 1024 : 10 * 1024 * 1024;
  console.log('Tamanho máximo permitido:', maxSize, 'bytes');
  
  if (file.size > maxSize) {
    console.error('Arquivo muito grande:', file.size, '>', maxSize);
    alert('Arquivo muito grande. Máximo: ' + (maxSize / 1024 / 1024) + 'MB');
    input.value = '';
    return;
  }
  
  // Validar tipo. 'document' aceita QUALQUER tipo de arquivo (pdf, doc, xls, zip...).
  const validTypes = {
    'audio': ['audio/mpeg', 'audio/mp3', 'audio/ogg', 'audio/wav', 'audio/webm'],
    'image': ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp'],
    'video': ['video/mp4', 'video/webm', 'video/ogg', 'video/quicktime'],
    'document': '*'
  };
  
  console.log('Tipos válidos para', mediaType, ':', validTypes[mediaType]);
  
  if (validTypes[mediaType] !== '*' && !validTypes[mediaType].includes(file.type)) {
    console.error('Tipo de arquivo não permitido:', file.type);
    alert('Tipo de arquivo não permitido para ' + mediaType);
    input.value = '';
    return;
  }
  
  console.log('Validações OK - Armazenando arquivo');
  
  // Armazenar arquivo e tipo
  selectedMediaFile = file;
  selectedMediaType = mediaType;
  
  console.log('Arquivo armazenado globalmente:', {
    file: selectedMediaFile,
    type: selectedMediaType
  });
  
  // Mostrar preview na área de input
  showMediaPreview(file, mediaType);
  
  // Limpar input file
  input.value = '';
  console.log('=== FIM handleMediaUpload ===');
}

// Função para mostrar preview do arquivo selecionado
function showMediaPreview(file, mediaType) {
  console.log('=== INICIO showMediaPreview ===');
  console.log('File:', file);
  console.log('MediaType:', mediaType);
  
  // Remover preview anterior se existir
  const existingPreview = document.getElementById('mediaPreview');
  if (existingPreview) {
    console.log('Removendo preview anterior');
    existingPreview.remove();
  }
  
  // Criar área de preview
  const previewDiv = document.createElement('div');
  previewDiv.id = 'mediaPreview';
  previewDiv.style.cssText = 'padding:12px;background:hsl(var(--muted));border:1px solid hsl(var(--border));border-radius:8px;margin-bottom:8px;display:flex;align-items:center;gap:12px;position:relative';
  
  console.log('Preview div criado');
  
  // Ícone baseado no tipo
  let icon = '';
  let label = '';
  if (mediaType === 'audio') {
    icon = '<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 1a3 3 0 003 3v8a3 3 0 01-6 0V4a3 3 0 013-3z"/><path d="M19 10v2a7 7 0 01-14 0v-2"/><line x1="12" y1="19" x2="12" y2="23"/><line x1="8" y1="23" x2="16" y2="23"/></svg>';
    label = 'Áudio';
  } else if (mediaType === 'image') {
    icon = '<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>';
    label = 'Imagem';
  } else if (mediaType === 'video') {
    icon = '<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="23 7 16 12 23 17 23 7"/><rect x="1" y="5" width="15" height="14" rx="2" ry="2"/></svg>';
    label = 'Vídeo';
  } else if (mediaType === 'document') {
    icon = '<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><path d="M14 2v6h6"/><path d="M16 13H8M16 17H8M10 9H8"/></svg>';
    label = 'Documento';
  }
  
  console.log('Ícone e label definidos:', label);
  
  previewDiv.innerHTML = `
    <div style="color:hsl(var(--primary))">${icon}</div>
    <div style="flex:1">
      <div style="font-weight:600;color:hsl(var(--foreground))">${label}: ${file.name}</div>
      <div style="font-size:12px;color:hsl(var(--muted-foreground))">${(file.size / 1024).toFixed(1)} KB</div>
    </div>
    <button type="button" onclick="clearMediaPreview()" style="background:hsl(var(--destructive));color:hsl(var(--destructive-foreground));border:none;border-radius:50%;width:28px;height:28px;cursor:pointer;font-weight:bold">×</button>
  `;
  
  console.log('HTML do preview definido');
  
  // Inserir preview antes do textarea
  const form = document.getElementById('sendMessageForm');
  console.log('Form encontrado:', !!form);
  
  if (!form) {
    console.error('ERRO: Formulário sendMessageForm não encontrado!');
    return;
  }
  
  const textarea = form.querySelector('textarea');
  console.log('Textarea encontrado:', !!textarea);
  
  if (!textarea) {
    console.error('ERRO: Textarea não encontrado no formulário!');
    return;
  }
  
  // O textarea pode estar dentro de uma div aninhada (não é filho direto do form).
  // Inserimos o preview antes do CONTÊINER de nível superior do textarea dentro
  // do form; se não der, caímos para inserir no topo do form.
  console.log('Inserindo preview antes do textarea (ancorado no pai correto)');
  try {
    let anchor = textarea;
    while (anchor.parentNode && anchor.parentNode !== form) {
      anchor = anchor.parentNode;
    }
    if (anchor.parentNode === form) {
      form.insertBefore(previewDiv, anchor);
    } else {
      form.insertBefore(previewDiv, form.firstChild);
    }
  } catch (e) {
    console.error('Falha ao inserir preview ancorado, usando prepend:', e);
    form.insertBefore(previewDiv, form.firstChild);
  }
  
  console.log('Preview inserido no DOM');
  
  // Tornar textarea opcional quando há mídia
  textarea.removeAttribute('required');
  textarea.placeholder = 'Digite uma legenda (opcional)...';
  
  console.log('Textarea atualizado');
  console.log('=== FIM showMediaPreview ===');
}

// Função para limpar preview e arquivo selecionado
function clearMediaPreview() {
  selectedMediaFile = null;
  selectedMediaType = null;
  
  const preview = document.getElementById('mediaPreview');
  if (preview) {
    preview.remove();
  }
  
  // Restaurar textarea como obrigatório
  const textarea = document.querySelector('#sendMessageForm textarea');
  if (textarea) {
    textarea.setAttribute('required', 'required');
    textarea.placeholder = 'Digite uma mensagem';
  }
}

// Modificar envio do formulário para incluir mídia
document.addEventListener('DOMContentLoaded', function() {
  const sendForm = document.getElementById('sendMessageForm');
  if (sendForm) {
    // Enter envia mensagem, Shift+Enter pula linha
    const msgTextarea = sendForm.querySelector('textarea[name=message]');
    if (msgTextarea) {
      msgTextarea.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' && !e.shiftKey) {
          e.preventDefault();
          sendForm.dispatchEvent(new Event('submit', { cancelable: true }));
        }
      });
    }
    
    sendForm.addEventListener('submit', async function(e) {
      e.preventDefault();
      
      // Se há mídia selecionada, enviar via upload
      if (selectedMediaFile && selectedMediaType) {
        await sendMediaMessage();
      } else {
        // Envio via AJAX (sem recarregar página)
        const textarea = sendForm.querySelector('textarea[name=message]');
        const typed = textarea ? textarea.value.trim() : '';
        if (!typed) return;
        // Assinatura (*Nome do atendente*) na primeira linha, se estiver ligada
        const message = chatApplySignature(typed);
        
        const phoneInput = sendForm.querySelector('input[name=phone_number]');
        const chatId = phoneInput ? phoneInput.value : '';
        const isGroup = chatId.indexOf('@g.us') > -1;
        // Mantém os filtros (principalmente o WhatsApp escolhido, que define a instância de envio)
        const sendUrl = chatListUrl({}, chatId);
        
        const sendBtn = sendForm.querySelector('button[type=submit]');
        if (sendBtn) { sendBtn.disabled = true; sendBtn.style.opacity = '0.5'; }
        
        // Para grupos: pequeno delay entre envios (proteção extra)
        if (isGroup && window._lastGroupSendTime) {
          const elapsed = Date.now() - window._lastGroupSendTime;
          const minDelay = 2000; // 2 segundos entre mensagens para grupo
          if (elapsed < minDelay) {
            const waitMs = minDelay - elapsed;
            await new Promise(resolve => setTimeout(resolve, waitMs));
          }
        }
        
        // Mostrar mensagem otimista
        const chatArea = document.querySelector('.whatsapp-messages');
        let msgDiv = null;
        const optimisticId = 'optimistic-' + Date.now();
        if (chatArea) {
          msgDiv = document.createElement('div');
          msgDiv.className = 'whatsapp-message out';
          msgDiv.id = optimisticId;
          msgDiv.setAttribute('data-optimistic', '1');
          msgDiv.setAttribute('data-raw-text', message); // Guardar texto original para comparação
          msgDiv.setAttribute('data-ts', String(Math.floor(Date.now() / 1000)));
          msgDiv.innerHTML = '<div class="whatsapp-message-bubble"><div class="whatsapp-message-text">' + chatFormatWa(message) + '</div><div class="whatsapp-message-time">' + new Date().toLocaleTimeString('pt-BR',{hour:'2-digit',minute:'2-digit'}) + ' ✓</div></div>';
          chatArea.appendChild(msgDiv);
          chatArea.scrollTop = chatArea.scrollHeight;
        }
        
        // Limpar campo imediatamente (UX melhor)
        textarea.value = '';
        textarea.style.height = 'auto';
        
        // Enviar via fetch
        const formData = new FormData(sendForm);
        formData.set('message', message);
        
        // Marcar timestamp ANTES de enviar (para calcular delay da próxima mensagem)
        if (isGroup) {
          window._lastGroupSendTime = Date.now();
        }
        
        // Debug: garantir que phone_number está correto
        console.log('[SEND] chatId:', chatId, '| isGroup:', isGroup, '| message:', message.substring(0, 20));
        
        try {
          const resp = await fetch(sendUrl, {
            method: 'POST',
            headers: {'X-Requested-With': 'XMLHttpRequest'},
            body: formData
          });
          
          const contentType = resp.headers.get('content-type') || '';
          if (contentType.indexOf('application/json') > -1) {
            const data = await resp.json();
            if (data.success) {
              // Marcar a mensagem otimista como confirmada
              if (msgDiv) {
                const timeEl = msgDiv.querySelector('.whatsapp-message-time');
                if (timeEl) timeEl.innerHTML = timeEl.innerHTML.replace('✓','✓✓');
                // Remover atributo optimistic para que não seja tocada pelo polling
                msgDiv.removeAttribute('data-optimistic');
                // Mesma chave do polling: quando a linha voltar no polling, não duplica
                if (data.message_id) {
                  msgDiv.setAttribute('data-row-id', String(data.message_id));
                  msgDiv.setAttribute('data-msg-id', data.external_message_id || ('row-' + data.message_id));
                }
              }
              // O cursor do polling é o id da linha (não o horário), então não é
              // preciso mexer nele aqui: mensagens enviadas pelo celular com horário
              // anterior continuam sendo encontradas.
            } else {
              // Erro no envio — remover mensagem otimista e mostrar erro
              if (msgDiv && chatArea) chatArea.removeChild(msgDiv);
              alert('Erro ao enviar: ' + (data.error || 'Erro desconhecido'));
            }
          }
          // Se não é JSON, mensagem provavelmente foi enviada (servidor redirecionou)
        } catch (err) {
          console.error('Erro no envio:', err);
          if (msgDiv && chatArea) chatArea.removeChild(msgDiv);
        } finally {
          if (sendBtn) { sendBtn.disabled = false; sendBtn.style.opacity = '1'; }
          if (textarea) textarea.focus();
        }
      }
    });
  }
});

// Função para enviar mensagem com mídia
async function sendMediaMessage() {
  console.log('=== INICIO sendMediaMessage ===');
  console.log('Arquivo selecionado:', selectedMediaFile);
  console.log('Tipo de mídia:', selectedMediaType);
  console.log('Chat ID:', window.chatId);
  
  const textarea = document.querySelector('#sendMessageForm textarea');
  const caption = textarea ? textarea.value.trim() : '';
  console.log('Legenda:', caption);
  
  // Mostrar loading
  const messagesContainer = document.getElementById('messagesContainer');
  const loadingDiv = document.createElement('div');
  loadingDiv.id = 'uploadLoading';
  loadingDiv.style.cssText = 'text-align:center;padding:20px;color:#667781';
  loadingDiv.innerHTML = '<div style="display:inline-block;width:40px;height:40px;border:4px solid #f3f3f3;border-top:4px solid #00a884;border-radius:50%;animation:spin 1s linear infinite"></div><p style="margin-top:12px">Enviando ' + selectedMediaType + '...</p>';
  messagesContainer.appendChild(loadingDiv);
  messagesContainer.scrollTop = messagesContainer.scrollHeight;
  
  console.log('Loading exibido');
  
  // Criar FormData
  const formData = new FormData();
  formData.append('media', selectedMediaFile);
  formData.append('remote_jid', window.chatId);
  formData.append('media_type', selectedMediaType);
  // Preservar o WhatsApp (instância) filtrado, se houver.
  var _inst = chatCurrentInstance() || new URLSearchParams(window.location.search).get('instance') || '';
  if (_inst) {
    formData.append('instance', _inst);
  }
  if (caption) {
    // Legenda também sai assinada, se a assinatura estiver ligada
    formData.append('caption', chatApplySignature(caption));
  }
  
  console.log('FormData criado:', {
    media: selectedMediaFile.name,
    remote_jid: window.chatId,
    media_type: selectedMediaType,
    caption: caption
  });
  
  try {
    console.log('Enviando requisição para /chat_send_media.php...');
    const response = await fetch('/chat_send_media.php', {
      method: 'POST',
      body: formData
    });
    
    console.log('Resposta recebida - Status:', response.status);
    
    const data = await response.json();
    console.log('Dados da resposta:', data);
    
    if (data.success) {
      console.log('Upload bem-sucedido!');
      // Limpar preview e recarregar
      clearMediaPreview();
      window.location.reload();
    } else {
      console.error('Erro no upload:', data.error);
      alert(data.error || 'Não foi possível enviar o arquivo.');
      loadingDiv.remove();
    }
  } catch (error) {
    console.error('Exception ao enviar mídia:', error);
    // Resposta que não é JSON (ex.: página de erro do servidor): mensagem simples
    alert('Não foi possível enviar o arquivo. Tente de novo; se continuar, veja Configurações → Eventos do WhatsApp.');
    loadingDiv.remove();
  }
  
  console.log('=== FIM sendMediaMessage ===');
}

// Função para gravar áudio
let mediaRecorder = null;
let audioChunks = [];

function startAudioRecording() {
  if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
    alert('Seu navegador não suporta gravação de áudio');
    return;
  }
  
  navigator.mediaDevices.getUserMedia({ audio: true })
    .then(stream => {
      mediaRecorder = new MediaRecorder(stream);
      audioChunks = [];
      
      mediaRecorder.addEventListener('dataavailable', event => {
        audioChunks.push(event.data);
      });
      
      mediaRecorder.addEventListener('stop', () => {
        const audioBlob = new Blob(audioChunks, { type: 'audio/webm' });
        const audioFile = new File([audioBlob], 'audio.webm', { type: 'audio/webm' });
        
        // Criar input temporário e fazer upload
        const tempInput = document.createElement('input');
        tempInput.type = 'file';
        const dataTransfer = new DataTransfer();
        dataTransfer.items.add(audioFile);
        tempInput.files = dataTransfer.files;
        
        handleMediaUpload(tempInput, 'audio');
        
        // Parar stream
        stream.getTracks().forEach(track => track.stop());
      });
      
      mediaRecorder.start();
      
      // Mostrar indicador de gravação
      const recordingIndicator = document.createElement('div');
      recordingIndicator.id = 'recordingIndicator';
      recordingIndicator.style.cssText = 'position:fixed;bottom:80px;right:20px;background:#dc2626;color:white;padding:12px 20px;border-radius:24px;font-weight:600;box-shadow:0 4px 12px rgba(0,0,0,0.3);z-index:1000;display:flex;align-items:center;gap:8px';
      recordingIndicator.innerHTML = '<div style="width:12px;height:12px;background:white;border-radius:50%;animation:pulse 1s infinite"></div>Gravando...';
      document.body.appendChild(recordingIndicator);
      
      // Parar após 60 segundos
      setTimeout(() => {
        if (mediaRecorder && mediaRecorder.state === 'recording') {
          stopAudioRecording();
        }
      }, 60000);
    })
    .catch(error => {
      alert('Erro ao acessar microfone: ' + error.message);
    });
}

function stopAudioRecording() {
  if (mediaRecorder && mediaRecorder.state === 'recording') {
    mediaRecorder.stop();
    const indicator = document.getElementById('recordingIndicator');
    if (indicator) indicator.remove();
  }
}

// Atualizar conversas automaticamente (polling a cada 3 segundos, sem reload)
let lastUpdateTimestamp = Date.now();
let isPolling = false;

let pollStartedAt = 0;

function checkForNewMessages() {
  if (!window.chatId) return;
  // Uma requisição presa (rede/servidor) não pode travar a atualização para sempre:
  // depois de 15s a trava é liberada e a próxima verificação segue.
  if (isPolling && (Date.now() - pollStartedAt) < 15000) return;
  isPolling = true;
  pollStartedAt = Date.now();
  
  var lastIdParam = (typeof window.lastMsgId === 'number' && window.lastMsgId > 0) ? ('&last_id=' + window.lastMsgId) : '';
  // Mesmo WhatsApp usado ao carregar a conversa
  var pollInstance = chatCurrentInstance();
  var instanceParam = pollInstance ? ('&instance=' + encodeURIComponent(pollInstance)) : '';
  var ctrl = (typeof AbortController === 'function') ? new AbortController() : null;
  var abortTimer = ctrl ? setTimeout(function () { ctrl.abort(); }, 12000) : null;
  fetch('/chat_poll_messages.php?chat_id=' + encodeURIComponent(window.chatId) + '&since=' + window.lastTimestamp + lastIdParam + instanceParam,
        { cache: 'no-store', credentials: 'same-origin', signal: ctrl ? ctrl.signal : undefined })
    .then(r => r.json())
    .then(data => {
      isPolling = false;
      if (abortTimer) clearTimeout(abortTimer);
      // API oficial: falha de entrega avisada depois do envio (mensagem já na tela)
      if (Array.isArray(data.failed) && data.failed.length) {
        chatMarkFailed(data.failed);
      }
      // Apagadas por outra aba ou por outro atendente
      if (Array.isArray(data.deleted)) data.deleted.forEach(chatDeleteApply);
      if (data.messages && data.messages.length > 0) {
        const container = document.getElementById('messagesContainer');
        if (!container) return;
        
        // Verificar se está no fundo antes de adicionar (para auto-scroll)
        const wasAtBottom = (container.scrollHeight - container.scrollTop - container.clientHeight) < 80;
        
        // Uma mensagem com problema não impede as outras de aparecer
        data.messages.forEach(msg => {
          try {
            appendMessageToDOM(msg);
          } catch (e) {
            console.error('Erro ao exibir mensagem', msg && msg.id, e);
          }
        });
        
        // Atualizar lastTimestamp
        if (data.last_timestamp > window.lastTimestamp) {
          window.lastTimestamp = data.last_timestamp;
        }
        // Atualizar cursor por id (evita perder mensagens no mesmo segundo)
        if (typeof data.last_id === 'number' && data.last_id > (window.lastMsgId || 0)) {
          window.lastMsgId = data.last_id;
        }
        
        // Auto-scroll apenas se já estava no final
        if (wasAtBottom) {
          container.scrollTop = container.scrollHeight;
        }
        
        // Atualizar lista de conversas (preview e ordem: a conversa sobe também
        // quando a mensagem foi ENVIADA, ex.: pelo celular)
        updateChatListPreview(data.messages[data.messages.length - 1]);
        refreshChatList();
      }
    })
    .catch(err => {
      isPolling = false;
      if (abortTimer) clearTimeout(abortTimer);
      console.error('Erro ao verificar atualizações:', err);
    });
}

// Renderizar uma mensagem nova no DOM sem recarregar a página
function appendMessageToDOM(msg) {
  const container = document.getElementById('messagesContainer');
  if (!container) return;
  
  // Verificar se mensagem já existe no DOM (evitar duplicatas).
  // Preferir external_message_id; se ausente, usar o id do banco como chave estável.
  var dedupKey = msg.external_message_id || (msg.id ? ('row-' + msg.id) : '');
  var cssEsc = function (v) { return (window.CSS && CSS.escape) ? CSS.escape(String(v)) : String(v); };
  if (dedupKey && container.querySelector('[data-msg-id="' + cssEsc(dedupKey) + '"]')) return;
  if (msg.id && container.querySelector('[data-row-id="' + cssEsc(msg.id) + '"]')) return;
  
  const isFromMe = msg.from_me == 1 || msg.from_me === true;
  
  // Mensagem from_me enviada pelo sistema já aparece na tela (bolha otimista).
  // Só comparamos o texto com bolhas otimistas que ainda NÃO têm id: as mensagens
  // digitadas no celular não podem ser descartadas só porque o texto é igual a
  // outra já enviada (ex.: "ok").
  if (isFromMe) {
    const msgTextNorm = (msg.message_text || '').replace(/\r/g, '').trim();
    const pendingOut = container.querySelectorAll('.whatsapp-message.out[data-raw-text]:not([data-row-id])');
    for (let i = 0; i < pendingOut.length; i++) {
      const el = pendingOut[i];
      const rawText = (el.getAttribute('data-raw-text') || '').replace(/\r/g, '').trim();
      if (rawText && rawText === msgTextNorm) {
        // Vincula a bolha a esta linha para que ela não "consuma" outra mensagem igual
        if (msg.id) el.setAttribute('data-row-id', String(msg.id));
        if (dedupKey) el.setAttribute('data-msg-id', dedupKey);
        return;
      }
    }
  }
  const messageClass = isFromMe ? 'out' : 'in';
  const timestamp = msg.message_timestamp ? formatTimestamp(msg.message_timestamp) : '';
  const messageType = msg.message_type || 'text';
  // Aviso do WhatsApp no grupo (entrou/saiu pelo link): igual ao PHP de chat_web.php
  if (messageType === 'system') {
    chatInsertByTime(container, '<div class="whatsapp-system-msg"' + (dedupKey ? ' data-msg-id="' + escapeHtml(dedupKey) + '"' : '') + (msg.id ? ' data-row-id="' + escapeHtml(String(msg.id)) + '"' : '') + '><span>' + escapeHtml(msg.message_text || '') + (timestamp ? ' · ' + escapeHtml(timestamp) : '') + '</span></div>', msg.message_timestamp);
    return;
  }
  // Apagada para todos: só o aviso, igual ao PHP de chat_web.php
  if (messageType === 'deleted') {
    chatInsertByTime(container, '<div class="whatsapp-message wa-msg-deleted ' + messageClass + '"' + (dedupKey ? ' data-msg-id="' + escapeHtml(dedupKey) + '"' : '') + (msg.id ? ' data-row-id="' + escapeHtml(String(msg.id)) + '"' : '') + '><div class="whatsapp-message-bubble">' + chatDeletedBubble(timestamp) + '</div></div>', msg.message_timestamp);
    return;
  }
  const text = msg.message_text || '';
  const mediaUrl = msg.media_url || '';
  const quotedText = msg.quoted_message_text || '';
  const quotedSender = msg.quoted_message_sender || '';
  const senderName = msg.sender_name || '';
  const reactions = msg.reactions || [];
  
  let html = '<div class="whatsapp-message ' + messageClass + '"' + (dedupKey ? ' data-msg-id="' + escapeHtml(dedupKey) + '"' : '') + (msg.id ? ' data-row-id="' + escapeHtml(String(msg.id)) + '"' : '') + '>';
  html += '<div class="whatsapp-message-bubble">';
  
  // Nome do remetente em grupos
  if (window.chatId && window.chatId.includes('@g.us') && !isFromMe && senderName) {
    html += '<div style="font-size:12px;font-weight:600;color:#06cf9c;margin-bottom:4px">' + escapeHtml(senderName) + '</div>';
  }
  if (msg.is_forwarded == 1) {
    html += '<div class="wa-fwd-label">↪ Encaminhada</div>';
  }
  
  // Mensagem citada (reply)
  if (quotedText) {
    const quotedSenderDisplay = quotedSender ? quotedSender.replace(/@s\.whatsapp\.net|@g\.us/g, '') : '';
    html += '<div style="background:rgba(0,0,0,.05);border-left:4px solid #06cf9c;border-radius:4px;padding:6px 10px;margin-bottom:6px;font-size:12px;cursor:pointer">';
    if (quotedSenderDisplay) {
      html += '<div style="font-weight:600;color:#06cf9c;margin-bottom:2px">' + escapeHtml(quotedSenderDisplay) + '</div>';
    }
    html += '<div style="color:#667781;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:300px">' + escapeHtml(quotedText) + '</div>';
    html += '</div>';
  }
  
  // Conteúdo baseado no tipo
  const downloadBtn = chatMediaDownloadLink(msg.id);
  if (messageType === 'audio' && mediaUrl) {
    const mimeType = msg.media_mime_type || 'audio/ogg; codecs=opus';
    html += '<div style="margin-bottom:8px"><audio controls preload="metadata" style="max-width:100%;height:40px"><source src="' + escapeHtml(mediaUrl) + '" type="' + escapeHtml(mimeType) + '"></audio>' + downloadBtn + '</div>';
  } else if (messageType === 'image' && mediaUrl) {
    html += '<div style="margin-bottom:8px"><img src="' + escapeHtml(mediaUrl) + '" alt="Imagem" style="max-width:100%;max-height:300px;border-radius:8px;cursor:pointer;object-fit:contain" onclick="window.open(this.src)">' + downloadBtn + '</div>';
    if (text && text !== '[Imagem]') {
      html += '<div class="whatsapp-message-text">' + chatFormatWa(text) + '</div>';
    }
  } else if (messageType === 'video' && mediaUrl) {
    html += '<div style="margin-bottom:8px"><video controls style="max-width:100%;border-radius:8px"><source src="' + escapeHtml(mediaUrl) + '" type="' + escapeHtml(msg.media_mime_type || 'video/mp4') + '"></video>' + downloadBtn + '</div>';
    if (text && text !== '[Vídeo]') {
      html += '<div class="whatsapp-message-text">' + chatFormatWa(text) + '</div>';
    }
  } else if (messageType === 'document' && mediaUrl) {
    const docFilename = msg.media_filename || 'Documento';
    const docHref = msg.id ? ('/chat_media_download.php?id=' + encodeURIComponent(msg.id)) : mediaUrl;
    html += '<a href="' + escapeHtml(docHref) + '" download title="Baixar arquivo no computador" style="display:flex;align-items:center;gap:12px;padding:12px 16px;background:rgba(0,0,0,.04);border:1px solid rgba(0,0,0,.08);border-radius:10px;text-decoration:none;color:inherit;min-width:240px;max-width:320px">';
    html += '<div style="width:40px;height:40px;border-radius:8px;background:#dc3545;display:flex;align-items:center;justify-content:center;flex-shrink:0"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><path d="M14 2v6h6"/></svg></div>';
    const docSize = msg.media_size ? (Number(msg.media_size) / 1024).toFixed(1).replace('.', ',') + ' KB' : '';
    html += '<div style="flex:1;min-width:0;overflow:hidden"><div style="font-size:13px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' + escapeHtml(docFilename) + '</div>'
      + (docSize ? '<div style="font-size:11px;color:#667781;margin-top:2px">' + escapeHtml(docSize) + '</div>' : '') + '</div>';
    // Mesmo ícone de download da página carregada
    html += '<div style="flex-shrink:0;color:#667781"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg></div>';
    html += '</a>';
  } else if (messageType === 'sticker' && mediaUrl) {
    html += '<div style="margin-bottom:4px"><img src="' + escapeHtml(mediaUrl) + '" alt="Sticker" style="max-width:150px;max-height:150px">' + downloadBtn + '</div>';
  } else if (['image', 'video', 'audio', 'document', 'sticker'].indexOf(messageType) >= 0 && !mediaUrl && msg.id) {
    html += chatMediaMissingHtml(msg.id, messageType);
    if (text && ['[Imagem]', '[Vídeo]', '[Áudio]', '[Documento]', '[Sticker]'].indexOf(text) < 0) {
      html += '<div class="whatsapp-message-text">' + chatFormatWa(text) + '</div>';
    }
  } else {
    html += '<div class="whatsapp-message-text">' + chatFormatWa(text) + '</div>';
  }
  
  // Reações
  if (reactions.length > 0) {
    html += '<div style="display:flex;flex-wrap:wrap;gap:4px;margin-top:4px">';
    const emojiCounts = {};
    reactions.forEach(r => { emojiCounts[r.emoji] = (emojiCounts[r.emoji] || 0) + 1; });
    Object.keys(emojiCounts).forEach(emoji => {
      const count = emojiCounts[emoji] > 1 ? ' ' + emojiCounts[emoji] : '';
      html += '<span style="background:rgba(0,0,0,.05);border-radius:12px;padding:2px 6px;font-size:12px">' + emoji + count + '</span>';
    });
    html += '</div>';
  }
  
  html += '<div class="whatsapp-message-time">' + escapeHtml(timestamp) + '</div>';
  if (isFromMe && msg.send_error) {
    html += '<div class="whatsapp-send-error">⚠️ Não entregue: ' + escapeHtml(msg.send_error) + '</div>';
  }
  html += '</div></div>';
  
  // Remover mensagem de "chat vazio" se existir
  const emptyChat = container.querySelector('.whatsapp-empty-chat');
  if (emptyChat) emptyChat.remove();
  
  chatInsertByTime(container, html, msg.message_timestamp);
}

// ORDEM DA CONVERSA: a mensagem entra no lugar do horário dela, não sempre no fim.
// Mensagem que chega atrasada (webhook lento, sincronização ao abrir a conversa,
// enviada pelo celular) era colada no fim e, no F5, "pulava" para o horário certo lá
// em cima: parecia que aparecia e sumia. Também cria o separador do dia quando falta.
function chatDayKey(ts) {
  const d = new Date(ts * 1000), p = n => (n < 10 ? '0' : '') + n;
  return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate());
}
function chatDaySeparator(ts) {
  const day = chatDayKey(ts);
  const now = Math.floor(Date.now() / 1000);
  const label = day === chatDayKey(now) ? 'Hoje' : (day === chatDayKey(now - 86400) ? 'Ontem' : day.split('-').reverse().join('/'));
  const start = new Date(ts * 1000);
  start.setHours(0, 0, 0, 0);
  const el = document.createElement('div');
  el.className = 'wa-day-sep';
  el.setAttribute('data-day', day);
  el.setAttribute('data-ts', String(Math.floor(start.getTime() / 1000)));
  el.style.cssText = 'text-align:center;margin:16px 0 8px;';
  el.innerHTML = '<span style="background:#e1f3fb;color:#54656f;font-size:12px;padding:4px 12px;border-radius:8px;font-weight:500">' + label + '</span>';
  return el;
}
function chatInsertByTime(container, html, tsRaw) {
  const tmp = document.createElement('div');
  tmp.innerHTML = html;
  const el = tmp.firstElementChild;
  if (!el) return;
  const ts = parseInt(tsRaw, 10) || 0;
  if (ts <= 0) { container.appendChild(el); return; }
  el.setAttribute('data-ts', String(ts));
  const day = chatDayKey(ts);
  const needSep = ts > 1577836800 && !container.querySelector('.wa-day-sep[data-day="' + day + '"]');
  // Último item (mensagem ou separador) com horário menor ou igual: entra logo depois dele
  const items = Array.prototype.filter.call(container.children, c => c.hasAttribute('data-ts'));
  let after = null;
  for (let i = items.length - 1; i >= 0; i--) {
    if ((parseInt(items[i].getAttribute('data-ts'), 10) || 0) <= ts) { after = items[i]; break; }
  }
  if (!items.length || after === items[items.length - 1]) {
    // Caso normal: a mais nova vai para o fim
    if (needSep) container.appendChild(chatDaySeparator(ts));
    container.appendChild(el);
    return;
  }
  const ref = after ? after.nextSibling : items[0];
  if (needSep) container.insertBefore(chatDaySeparator(ts), ref);
  container.insertBefore(el, ref);
}

// Marca como "não entregue" as bolhas que a API oficial avisou depois do envio
function chatMarkFailed(list) {
  const container = document.getElementById('messagesContainer');
  if (!container) return;
  var cssEsc = function (v) { return (window.CSS && CSS.escape) ? CSS.escape(String(v)) : String(v); };
  list.forEach(function (f) {
    var el = container.querySelector('[data-msg-id="' + cssEsc(f.key) + '"]') || (f.row_id ? container.querySelector('[data-row-id="' + cssEsc(f.row_id) + '"]') : null);
    if (!el) return;
    var bubble = el.querySelector('.whatsapp-message-bubble');
    if (!bubble || bubble.querySelector('.whatsapp-send-error')) return;
    bubble.insertAdjacentHTML('beforeend', '<div class="whatsapp-send-error">⚠️ Não entregue: ' + escapeHtml(f.error) + '</div>');
  });
}

function formatTimestamp(unixTs) {
  const d = new Date(unixTs * 1000);
  return d.getHours().toString().padStart(2, '0') + ':' + d.getMinutes().toString().padStart(2, '0');
}

function escapeHtml(str) {
  if (str === null || str === undefined || str === '') return '';
  // Escapa também aspas: o valor é usado dentro de atributos (src, href, title)
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}

// Formatação do WhatsApp em HTML seguro (mesma regra do PHP chat_wa_format):
// *negrito*, _itálico_, ~tachado~, `código`, ```bloco```, "> citação", quebras de linha.
function chatFormatWa(text) {
  let s = escapeHtml(String(text || '').replace(/\r\n/g, '\n'));
  const codes = [];
  const keep = function (html) { codes.push(html); return '\u0001' + (codes.length - 1) + '\u0002'; };
  s = s.replace(/```([\s\S]+?)```/g, function (m, c) { return keep('<code class="wa-code-block">' + c + '</code>'); });
  s = s.replace(/`([^`\n]+)`/g, function (m, c) { return keep('<code class="wa-code">' + c + '</code>'); });
  [['\\*', 'strong'], ['_', 'em'], ['~', 's']].forEach(function (pair) {
    const mk = pair[0], tag = pair[1];
    const re = new RegExp('(^|[^\\p{L}\\p{N}' + mk + '])' + mk + '(?=\\S)([^' + mk + '\\n]*?\\S)' + mk + '(?![\\p{L}\\p{N}' + mk + '])', 'gmu');
    s = s.replace(re, '$1<' + tag + '>$2</' + tag + '>');
  });
  s = s.replace(/^&gt;\s?(.*)$/gm, '<span class="wa-quote">$1</span>');
  s = s.replace(/\u0001(\d+)\u0002/g, function (m, i) { return codes[+i] || ''; });
  return s.replace(/\n/g, '<br>');
}

// Botão "Baixar" da mídia (download pelo servidor com o nome do arquivo)
function chatMediaDownloadLink(messageId) {
  if (!messageId) return '';
  return '<a class="wa-download" href="/chat_media_download.php?id=' + encodeURIComponent(messageId) + '" title="Baixar arquivo no computador">'
    + '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>Baixar</a>';
}

// Mídia que não chegou do WhatsApp: aviso + "Baixar de novo"
function chatMediaMissingHtml(messageId, type) {
  const labels = { image: 'Imagem', video: 'Vídeo', audio: 'Áudio', document: 'Documento', sticker: 'Figurinha' };
  return '<div class="wa-media-missing" data-msg-id="' + escapeHtml(String(messageId)) + '" data-type="' + escapeHtml(type) + '">'
    + '<div class="wa-media-missing-title">' + escapeHtml(labels[type] || 'Arquivo') + ' — o arquivo não chegou do WhatsApp</div>'
    + '<button type="button" class="wa-media-retry" onclick="chatMediaRetry(' + Number(messageId) + ', this)">Baixar de novo</button>'
    + '</div>';
}

// Pede ao servidor para buscar o arquivo de novo na Evolution e mostra no lugar do aviso
function chatMediaRetry(messageId, btn) {
  const box = btn ? btn.closest('.wa-media-missing') : null;
  if (btn) { btn.disabled = true; btn.textContent = 'Baixando...'; }
  const fd = new FormData();
  fd.append('id', String(messageId));
  fetch('/chat_media_retry_post.php', { method: 'POST', body: fd, credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      if (!d || !d.ok || !d.url) {
        if (btn) { btn.disabled = false; btn.textContent = 'Tentar de novo'; }
        if (box) {
          let err = box.querySelector('.wa-media-missing-err');
          if (!err) { err = document.createElement('div'); err.className = 'wa-media-missing-err'; box.appendChild(err); }
          err.textContent = (d && d.error) ? d.error : 'Não foi possível baixar o arquivo agora.';
        }
        return;
      }
      if (!box) { return; }
      const url = escapeHtml(d.url);
      const type = d.type || box.getAttribute('data-type') || 'document';
      let html = '';
      if (type === 'image' || type === 'sticker') {
        html = '<img src="' + url + '" alt="Imagem" style="max-width:100%;max-height:300px;border-radius:8px;cursor:pointer;object-fit:contain" onclick="window.open(this.src)">';
      } else if (type === 'video') {
        html = '<video controls style="max-width:100%;border-radius:8px"><source src="' + url + '" type="' + escapeHtml(d.mime || 'video/mp4') + '"></video>';
      } else if (type === 'audio') {
        html = '<audio controls preload="metadata" style="max-width:100%;height:40px"><source src="' + url + '" type="' + escapeHtml(d.mime || 'audio/ogg') + '"></audio>';
      } else {
        html = '<a href="/chat_media_download.php?id=' + encodeURIComponent(messageId) + '" download style="font-weight:600;color:#00a884">Abrir documento</a>';
      }
      const wrap = document.createElement('div');
      wrap.style.marginBottom = '8px';
      wrap.innerHTML = html + chatMediaDownloadLink(messageId);
      box.parentNode.replaceChild(wrap, box);
    })
    .catch(function () {
      if (btn) { btn.disabled = false; btn.textContent = 'Tentar de novo'; }
      if (box) {
        let err = box.querySelector('.wa-media-missing-err');
        if (!err) { err = document.createElement('div'); err.className = 'wa-media-missing-err'; box.appendChild(err); }
        err.textContent = 'Não foi possível baixar o arquivo agora. Tente de novo em alguns minutos.';
      }
    });
}

// ASSINATURA: quando ativa, a mensagem sai com o nome do atendente em negrito
// na primeira linha (ex.: "*Ana Carla*"). Nome vem do login (window.chatSignatureName).
function chatSignatureOn() {
  try { return localStorage.getItem('chatSignatureOn') !== '0'; } catch (e) { return true; }
}

function chatApplySignature(message) {
  const name = (window.chatSignatureName || '').trim();
  if (!name || !chatSignatureOn() || !message) return message;
  const sig = '*' + name + '*';
  if (message.indexOf(sig) === 0) return message; // já assinada
  return sig + '\n' + message;
}

function toggleChatSignature() {
  const on = !chatSignatureOn();
  try { localStorage.setItem('chatSignatureOn', on ? '1' : '0'); } catch (e) {}
  chatRenderSignatureBtn();
}

function chatRenderSignatureBtn() {
  const btn = document.getElementById('signatureToggleBtn');
  if (!btn) return;
  const on = chatSignatureOn();
  btn.classList.toggle('on', on);
  btn.textContent = on ? '✍️ Assinatura: ligada' : '✍️ Assinatura: desligada';
  btn.title = on ? ('As mensagens saem com *' + (window.chatSignatureName || '') + '* no início. Clique para desligar.') : 'Clique para assinar as mensagens com o seu nome';
}
document.addEventListener('DOMContentLoaded', chatRenderSignatureBtn);

function updateChatListPreview(lastMsg) {
  // Atualizar preview na lista lateral
  if (!lastMsg || !window.chatId) return;
  // O próprio item (.whatsapp-chat-item) é o <a> da conversa
  const chatItems = document.querySelectorAll('a.whatsapp-chat-item');
  chatItems.forEach(item => {
    let itemChat = '';
    try { itemChat = new URL(item.href, window.location.origin).searchParams.get('chat') || ''; } catch (e) {}
    if (itemChat === window.chatId) {
      const preview = item.querySelector('.whatsapp-chat-preview');
      if (preview && lastMsg.message_text) {
        let previewText = lastMsg.message_text;
        if (lastMsg.message_type && lastMsg.message_type !== 'text') {
          const typeLabels = { audio: '🎵 Áudio', image: '📷 Imagem', video: '🎬 Vídeo', document: '📄 Documento', sticker: '🏷️ Sticker' };
          previewText = typeLabels[lastMsg.message_type] || previewText;
        }
        preview.textContent = previewText.substring(0, 40) + (previewText.length > 40 ? '...' : '');
      }
    }
  });
}

// Iniciar polling se houver chat selecionado
// (Será iniciado pelo inline script que define window.chatId)
// ATUALIZAÇÃO DA LISTA: recarrega só a lista de conversas (chat_web.php?list_only=1)
// para a ordem e as prévias acompanharem mensagens novas, recebidas ou enviadas.
let _listRefreshing = false;
// Quantas conversas estão carregadas (50, 100, 150...): a atualização automática
// pede o mesmo tanto para não "encolher" a lista de quem já rolou para baixo.
window.chatListLimit = window.chatListLimit || 50;
function refreshChatList(opts) {
  opts = opts || {};
  if (_listRefreshing || (document.hidden && !opts.force)) return;
  const list = document.getElementById('chatsList');
  if (!list) return;
  const f = window.chatFilters || {};
  if (['grupos', 'lista_espera', 'contatos'].indexOf(f.type) !== -1) return;
  _listRefreshing = true;
  const limit = opts.limit || window.chatListLimit || 50;
  fetch(chatListUrl({}, window.chatId || '') + '&list_only=1&list_limit=' + limit, { credentials: 'same-origin', cache: 'no-store' })
    .then(r => (r.ok ? r.text() : ''))
    .then(html => {
      if (!html || html.indexOf('id="chatsList"') === -1) return; // ex.: sessão expirada
      const tmp = document.createElement('div');
      tmp.innerHTML = html;
      const fresh = tmp.querySelector('#chatsList');
      if (fresh) {
        window.chatListLimit = limit;
        if (fresh.innerHTML !== list.innerHTML) {
          const scroll = opts.scroll != null ? opts.scroll : list.scrollTop;
          list.innerHTML = fresh.innerHTML;
          list.scrollTop = scroll;
        }
      }
    })
    .catch(() => {})
    .finally(() => {
      _listRefreshing = false;
      if (opts.done) opts.done();
    });
}

// ROLAGEM INFINITA da lista de conversas: chegou perto do fim e há mais
// (#chatListMore com o carregando), pede mais 50 conversas, as mais antigas.
let _listLoadingMore = false;
function chatListMaybeLoadMore() {
  const list = document.getElementById('chatsList');
  const more = document.getElementById('chatListMore');
  if (!list || !more || _listLoadingMore || _listRefreshing) return;
  if (list.scrollTop + list.clientHeight < list.scrollHeight - 200) return;
  _listLoadingMore = true;
  const next = (parseInt(more.getAttribute('data-limit'), 10) || window.chatListLimit || 50) + 50;
  refreshChatList({ force: true, limit: next, done: () => {
    _listLoadingMore = false;
    chatListSaveState();
    // Lista ainda não enche a tela (tela alta): continua carregando
    setTimeout(chatListMaybeLoadMore, 50);
  } });
}

// Ao abrir uma conversa a página recarrega: guarda quantas conversas estavam
// carregadas e a posição da rolagem, e restaura ao voltar (mesmos filtros).
function chatListStateKey() {
  const f = window.chatFilters || {};
  return [f.type || 'all', f.instance || '', f.attendant || '', f.q || ''].join('|');
}
function chatListSaveState() {
  const list = document.getElementById('chatsList');
  if (!list) return;
  try {
    sessionStorage.setItem('chatListState', JSON.stringify({ key: chatListStateKey(), limit: window.chatListLimit || 50, scroll: list.scrollTop }));
  } catch (e) {}
}
function chatListRestoreState() {
  const list = document.getElementById('chatsList');
  if (!list) return;
  list.addEventListener('scroll', chatListMaybeLoadMore, { passive: true });
  list.addEventListener('click', e => { if (e.target.closest && e.target.closest('a.whatsapp-chat-item')) chatListSaveState(); });
  window.addEventListener('pagehide', chatListSaveState);
  let st = null;
  try { st = JSON.parse(sessionStorage.getItem('chatListState') || 'null'); } catch (e) {}
  if (st && st.key === chatListStateKey() && st.limit > 50) {
    // Recarrega já com as conversas que estavam abertas e volta para o mesmo ponto
    refreshChatList({ force: true, limit: st.limit, scroll: st.scroll || 0, done: chatListMaybeLoadMore });
  } else {
    if (st && st.key === chatListStateKey() && st.scroll) list.scrollTop = st.scroll;
    chatListMaybeLoadMore();
  }
}
if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', chatListRestoreState);
} else {
  chatListRestoreState();
}

// SINCRONIZAÇÃO DE RESERVA: busca na API do WhatsApp as últimas mensagens da conversa
// aberta e grava as que faltam (ex.: resposta enviada pelo celular que o webhook
// não entregou). O polling mostra as novas em seguida.
// Aviso discreto no topo da conversa enquanto sincroniza ("Sincronizando mensagens…")
function chatSyncBadge(text, done) {
  let el = document.getElementById('chatSyncBadge');
  if (!el) {
    el = document.createElement('div');
    el.id = 'chatSyncBadge';
    el.style.cssText = 'position:fixed;top:calc(64px + env(safe-area-inset-top));left:50%;transform:translateX(-50%);z-index:9990;background:#111b21;color:#fff;'
      + 'font-size:12px;font-weight:600;padding:6px 12px;border-radius:999px;box-shadow:0 2px 8px rgba(0,0,0,.2);pointer-events:none;max-width:calc(100vw - 24px);'
      + 'white-space:nowrap;overflow:hidden;text-overflow:ellipsis;transition:opacity .3s';
    document.body.appendChild(el);
  }
  clearTimeout(el._t);
  if (!text) { el.style.opacity = '0'; el._t = setTimeout(() => { el.style.display = 'none'; }, 300); return; }
  el.textContent = text;
  el.style.display = '';
  el.style.opacity = '1';
  if (done) el._t = setTimeout(() => chatSyncBadge(''), 3500);
}

function syncOpenChatFromWhatsApp() {
  if (!window.chatId || window.chatId.indexOf('@g.us') !== -1 || document.hidden) return;
  const inst = chatCurrentInstance();
  // Só mostra o aviso se a sincronização demorar (consulta rápida não pisca na tela)
  const slow = setTimeout(() => chatSyncBadge('⟳ Sincronizando mensagens do WhatsApp…'), 600);
  fetch('/chat_sync_recent.php?chat_id=' + encodeURIComponent(window.chatId) + (inst ? '&instance=' + encodeURIComponent(inst) : ''), { credentials: 'same-origin', cache: 'no-store' })
    .then(r => r.json())
    .then(d => {
      clearTimeout(slow);
      if (d && d.imported > 0) {
        chatSyncBadge('✓ ' + d.imported + (d.imported === 1 ? ' mensagem trazida' : ' mensagens trazidas') + ' do WhatsApp', true);
        checkForNewMessages();
      } else {
        chatSyncBadge('');
      }
    })
    .catch(() => { clearTimeout(slow); chatSyncBadge(''); });
}

function startChatPolling() {
  if (window.chatId && !window._pollingStarted) {
    window._pollingStarted = true;
    // A cada 2s (a consulta é leve: só mensagens com id maior que o último exibido)
    setInterval(checkForNewMessages, 2000);
    // Só ao abrir a conversa e ao voltar para a aba: a busca de mensagens na
    // API do WhatsApp é pesada no banco dela (sem índice) e repetir a cada 30s por
    // conversa aberta somava carga justamente no que está lento.
    setTimeout(syncOpenChatFromWhatsApp, 800);
    // Ao voltar para a aba do navegador, sincroniza na hora
    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) { syncOpenChatFromWhatsApp(); checkForNewMessages(); refreshChatList(); }
    });
    console.log("✅ Polling iniciado para chat:", window.chatId, "| lastTimestamp:", window.lastTimestamp);
  }
}

// Tentar iniciar imediatamente (caso chatId já esteja definido)
startChatPolling();

// Lista de conversas sempre atualizada (com ou sem conversa aberta)
document.addEventListener('DOMContentLoaded', function() {
  if (document.getElementById('chatsList') && !window._listRefreshStarted) {
    window._listRefreshStarted = true;
    // A cada 3s pergunta só "chegou mensagem nova?" (id da última gravada);
    // recarrega a lista apenas quando muda. Reserva: recarrega a cada 60s.
    let listVersion = null;
    let versionBusy = false;
    setInterval(function () {
      if (document.hidden || versionBusy) return;
      versionBusy = true;
      fetch('/chat_list_version.php', { cache: 'no-store', credentials: 'same-origin' })
        .then(r => r.json())
        .then(d => {
          const v = d && typeof d.v === 'number' ? d.v : null;
          if (v !== null && listVersion !== null && v !== listVersion) {
            refreshChatList();
            // Conversa aberta: busca a mensagem nova já (sem esperar o próximo ciclo)
            if (window.chatId) checkForNewMessages();
          }
          if (v !== null) listVersion = v;
        })
        .catch(() => {})
        .finally(() => { versionBusy = false; });
    }, 3000);
    setInterval(refreshChatList, 60000);
  }
});

// Também tentar após DOMContentLoaded (fallback)
document.addEventListener('DOMContentLoaded', function() {
  startChatPolling();
});

// Auto-scroll para última mensagem
document.addEventListener('DOMContentLoaded', function() {
  const messagesContainer = document.getElementById('messagesContainer');
  if (messagesContainer) {
    messagesContainer.scrollTop = messagesContainer.scrollHeight;
  }
  
  // Carregar grupos filtrados ao abrir painel
  const groupSpecialty = document.getElementById('groupSpecialty');
  const groupRegion = document.getElementById('groupRegion');
  if (groupSpecialty && groupRegion) {
    loadGroupsByFilter();
  }
  
  // Adicionar event listeners para inputs de mídia
  const audioInput = document.getElementById('audioInput');
  const imageInput = document.getElementById('imageInput');
  const videoInput = document.getElementById('videoInput');
  const documentInput = document.getElementById('documentInput');
  
  console.log('Procurando inputs de mídia:', {
    audio: !!audioInput,
    image: !!imageInput,
    video: !!videoInput,
    document: !!documentInput
  });
  
  if (audioInput) {
    console.log('Adicionando listener para audioInput');
    audioInput.addEventListener('change', function(e) {
      console.log('CHANGE EVENT DISPARADO - audioInput', e);
      const mediaType = this.getAttribute('data-media-type');
      console.log('Media type:', mediaType);
      handleMediaUpload(this, mediaType);
    });
  }
  
  if (imageInput) {
    console.log('Adicionando listener para imageInput');
    imageInput.addEventListener('change', function(e) {
      console.log('CHANGE EVENT DISPARADO - imageInput', e);
      const mediaType = this.getAttribute('data-media-type');
      console.log('Media type:', mediaType);
      handleMediaUpload(this, mediaType);
    });
  }
  
  if (videoInput) {
    console.log('Adicionando listener para videoInput');
    videoInput.addEventListener('change', function(e) {
      console.log('CHANGE EVENT DISPARADO - videoInput', e);
      const mediaType = this.getAttribute('data-media-type');
      console.log('Media type:', mediaType);
      handleMediaUpload(this, mediaType);
    });
  }
  
  if (documentInput) {
    console.log('Adicionando listener para documentInput');
    documentInput.addEventListener('change', function(e) {
      console.log('CHANGE EVENT DISPARADO - documentInput', e);
      const mediaType = this.getAttribute('data-media-type');
      console.log('Media type:', mediaType);
      handleMediaUpload(this, mediaType);
    });
  }
  
  console.log('✅ Event listeners de mídia adicionados com sucesso');
});

// Adicionar CSS para animações
const style = document.createElement('style');
style.textContent = `
  @keyframes spin {
    0% { transform: rotate(0deg); }
    100% { transform: rotate(360deg); }
  }
  @keyframes pulse {
    0%, 100% { opacity: 1; }
    50% { opacity: 0.5; }
  }
`;
document.head.appendChild(style);

console.log("✅ Chat Web Functions carregadas com sucesso");

// ============================================================================
// ENCAMINHAR MENSAGEM (até 5 conversas/grupos). Backend: chat_forward_post.php
// (envio) e chat_forward_targets.php (lista de conversas). Pelo GOWA a mensagem
// chega com a etiqueta "Encaminhada".
// ============================================================================
var chatFwd = { rowId: 0, picked: {}, timer: null, seq: 0, sending: false };
var CHAT_FWD_MAX = 5;

// Botão ao lado de cada balão que já tem id no banco (data-row-id). Vale para as
// mensagens da página, as que chegam pelo polling e a recém-enviada (o id dela chega
// na resposta do envio): um observador põe o botão assim que o id aparece.
function chatForwardEnsureButtons(root) {
  var scope = root || document;
  var list = scope.querySelectorAll ? scope.querySelectorAll('.whatsapp-message[data-row-id]:not(.wa-msg-deleted)') : [];
  for (var i = 0; i < list.length; i++) {
    var el = list[i];
    if (el.querySelector(':scope > .wa-fwd-btn:not(.wa-del-btn)')) continue;
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'wa-fwd-btn';
    b.title = 'Encaminhar';
    b.setAttribute('aria-label', 'Encaminhar mensagem');
    b.innerHTML = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M14 8V4l7 7-7 7v-4.1c-5 0-8.5 1.6-11 5.1 1-5 4-10 11-11z"/></svg>';
    b.addEventListener('click', function (ev) { ev.stopPropagation(); chatForwardOpen(this); });
    el.appendChild(b);
  }
}

(function () {
  function start() {
    var box = document.getElementById('messagesContainer');
    if (!box) return;
    chatForwardEnsureButtons(box);
    chatDeleteEnsureButtons(box);
    if (!window.MutationObserver) return;
    var pending = false;
    new MutationObserver(function () {
      if (pending) return;
      pending = true;
      setTimeout(function () { pending = false; chatForwardEnsureButtons(box); chatDeleteEnsureButtons(box); }, 50);
    }).observe(box, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-row-id'] });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();

// Prévia para os pop-ups: texto do balão ou o tipo do arquivo
function chatMsgPreview(wrap) {
  var bubble = wrap.querySelector('.whatsapp-message-bubble');
  if (!bubble) return 'Mensagem';
  var txtEl = bubble.querySelector('.whatsapp-message-text') || bubble.querySelector('.wa-deleted-text');
  var preview = txtEl ? txtEl.textContent.trim() : '';
  var kind = bubble.querySelector('img') ? '📷 Imagem' : (bubble.querySelector('video') ? '🎬 Vídeo' : (bubble.querySelector('audio') ? '🎤 Áudio'
    : (bubble.querySelector('a[download]') ? '📄 Documento' : '')));
  if (kind) { preview = kind + (preview ? ': ' + preview : ''); }
  return preview || 'Mensagem';
}

function chatForwardOpen(btn) {
  var wrap = btn && btn.closest ? btn.closest('.whatsapp-message') : null;
  var rowId = wrap ? parseInt(wrap.getAttribute('data-row-id') || '0', 10) : 0;
  var modal = document.getElementById('forwardModal');
  if (!rowId || !modal) { alert('Esta mensagem ainda está sendo gravada. Tente de novo em alguns segundos.'); return; }
  chatFwd.rowId = rowId;
  chatFwd.picked = {};
  chatFwd.sending = false;
  document.getElementById('fwdPreview').textContent = chatMsgPreview(wrap);
  var sel = document.getElementById('fwdInstance');
  var cur = (typeof chatCurrentInstance === 'function') ? chatCurrentInstance() : '';
  if (sel && cur) {
    for (var i = 0; i < sel.options.length; i++) { if (sel.options[i].value === cur) { sel.value = cur; break; } }
  }
  document.getElementById('fwdSearch').value = '';
  document.getElementById('fwdManual').value = '';
  chatForwardMsg('', '');
  chatForwardRenderChips();
  modal.classList.add('show');
  chatForwardLoad('');
  setTimeout(function () { var s = document.getElementById('fwdSearch'); if (s && window.matchMedia('(hover:hover)').matches) s.focus(); }, 50);
}

function chatForwardClose() {
  var modal = document.getElementById('forwardModal');
  if (modal) modal.classList.remove('show');
}

function chatForwardMsg(text, cls) {
  var el = document.getElementById('fwdMsg');
  if (!el) return;
  el.className = 'wa-fwd-msg' + (cls ? ' ' + cls : '');
  el.textContent = text || '';
}

function chatForwardSearch() {
  clearTimeout(chatFwd.timer);
  chatFwd.timer = setTimeout(function () { chatForwardLoad(document.getElementById('fwdSearch').value.trim()); }, 300);
}

function chatForwardLoad(q) {
  var list = document.getElementById('fwdList');
  var seq = ++chatFwd.seq;
  list.innerHTML = '<div style="padding:12px;color:#667781;font-size:13px">Carregando…</div>';
  fetch('/chat_forward_targets.php?q=' + encodeURIComponent(q), { credentials: 'same-origin', cache: 'no-store' })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      if (seq !== chatFwd.seq) return; // chegou depois de outra busca
      var items = (d && d.targets) || [];
      if (!items.length) {
        list.innerHTML = '<div style="padding:12px;color:#667781;font-size:13px">Nenhuma conversa encontrada. Digite o número em "Outro número".</div>';
        return;
      }
      list.innerHTML = items.map(function (t) {
        var on = !!chatFwd.picked[t.jid];
        return '<label class="wa-fwd-item"><input type="checkbox" value="' + escapeHtml(t.jid) + '"' + (on ? ' checked' : '')
          + ' data-name="' + escapeHtml(t.name) + '" onchange="chatForwardToggle(this)">'
          + '<span class="n"><b>' + escapeHtml(t.name) + '</b>' + (t.sub ? '<small>' + escapeHtml(t.sub) + '</small>' : '') + '</span>'
          + (t.kind === 'grupo' ? '<span class="wa-fwd-tag">Grupo</span>' : '') + '</label>';
      }).join('');
    })
    .catch(function () {
      if (seq === chatFwd.seq) list.innerHTML = '<div style="padding:12px;color:#b42318;font-size:13px">Não foi possível carregar as conversas.</div>';
    });
}

function chatForwardToggle(cb) {
  if (cb.checked) {
    if (Object.keys(chatFwd.picked).length >= CHAT_FWD_MAX) {
      cb.checked = false;
      chatForwardMsg('Escolha no máximo ' + CHAT_FWD_MAX + ' destinos por vez.', 'err');
      return;
    }
    chatFwd.picked[cb.value] = cb.getAttribute('data-name') || cb.value;
  } else {
    delete chatFwd.picked[cb.value];
  }
  chatForwardMsg('', '');
  chatForwardRenderChips();
}

function chatForwardAddManual() {
  var inp = document.getElementById('fwdManual');
  var d = (inp.value || '').replace(/\D+/g, '');
  if (d.length === 10 || d.length === 11) d = '55' + d;
  if (d.length < 12 || d.length > 15) { chatForwardMsg('Número inválido. Use DDD + número, ex.: 21999998888.', 'err'); return; }
  var jid = d + '@s.whatsapp.net';
  if (!chatFwd.picked[jid] && Object.keys(chatFwd.picked).length >= CHAT_FWD_MAX) {
    chatForwardMsg('Escolha no máximo ' + CHAT_FWD_MAX + ' destinos por vez.', 'err');
    return;
  }
  chatFwd.picked[jid] = d;
  inp.value = '';
  chatForwardMsg('', '');
  chatForwardRenderChips();
}

function chatForwardRemove(jid) {
  delete chatFwd.picked[jid];
  var cbs = document.querySelectorAll('#fwdList input[type=checkbox]');
  for (var i = 0; i < cbs.length; i++) { if (cbs[i].value === jid) cbs[i].checked = false; }
  chatForwardRenderChips();
}

function chatForwardRenderChips() {
  var box = document.getElementById('fwdChips');
  var keys = Object.keys(chatFwd.picked);
  box.innerHTML = keys.map(function (j) {
    return '<span class="wa-fwd-chip"><span>' + escapeHtml(chatFwd.picked[j]) + '</span><button type="button" title="Tirar" data-jid="' + escapeHtml(j)
      + '" onclick="chatForwardRemove(this.getAttribute(\'data-jid\'))">×</button></span>';
  }).join('');
  var btn = document.getElementById('fwdSend');
  btn.disabled = keys.length === 0 || chatFwd.sending;
  btn.textContent = keys.length > 1 ? 'Encaminhar para ' + keys.length : 'Encaminhar';
}

function chatForwardSend() {
  var keys = Object.keys(chatFwd.picked);
  if (!keys.length || chatFwd.sending) return;
  chatFwd.sending = true;
  var btn = document.getElementById('fwdSend');
  btn.disabled = true;
  btn.textContent = 'Encaminhando…';
  chatForwardMsg('', '');
  var fd = new FormData();
  fd.append('message_id', String(chatFwd.rowId));
  keys.forEach(function (j) { fd.append('targets[]', j); });
  var sel = document.getElementById('fwdInstance');
  var inst = sel ? sel.value : ((typeof chatCurrentInstance === 'function') ? chatCurrentInstance() : '');
  if (inst) fd.append('instance', inst);
  fetch('/chat_forward_post.php', { method: 'POST', body: fd, credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      chatFwd.sending = false;
      var results = (d && d.results) || [];
      var failed = results.filter(function (x) { return !x.ok; });
      if (d && d.sent > 0 && !failed.length) {
        chatForwardMsg('Encaminhada para ' + d.sent + ' conversa(s).' + (d.label ? '' : ' (Por este WhatsApp ela chega como mensagem nova, sem a etiqueta "Encaminhada".)'), 'ok');
        if (keys.indexOf(window.chatId) >= 0 && typeof checkForNewMessages === 'function') { setTimeout(checkForNewMessages, 800); }
        setTimeout(chatForwardClose, d.label ? 1200 : 2600);
        if (typeof refreshChatList === 'function') refreshChatList();
      } else {
        var lines = failed.map(function (x) { return (chatFwd.picked[x.target] || x.target) + ': ' + (x.error || 'não enviada'); });
        // Os que saíram não são reenviados: ficam só os que falharam
        results.forEach(function (x) { if (x.ok) delete chatFwd.picked[x.target]; });
        chatForwardMsg(((d && d.sent > 0) ? 'Encaminhada para ' + d.sent + '. ' : '') + 'Não foi: ' + (lines.join(' · ') || (d && d.error) || 'erro desconhecido'), 'err');
        chatForwardRenderChips();
      }
      chatForwardRenderChips();
    })
    .catch(function () {
      chatFwd.sending = false;
      chatForwardMsg('Sem resposta do servidor. Confira na conversa de destino antes de tentar de novo (pode ter saído).', 'err');
      chatForwardRenderChips();
    });
}

document.addEventListener('keydown', function (e) {
  if (e.key === 'Escape') { var m = document.getElementById('forwardModal'); if (m && m.classList.contains('show')) chatForwardClose(); }
});

// ============================================================================
// APAGAR MENSAGEM (para mim / para todos). Backend: chat_delete_post.php, que confere
// de novo o prazo e o dono da mensagem. "Para todos" só muda a tela depois que o
// WhatsApp aceita.
// ============================================================================
var chatDel = { rowId: 0, sending: false };

function chatDeleteEnsureButtons(root) {
  root.querySelectorAll('.whatsapp-message[data-row-id]').forEach(function (el) {
    if (el.querySelector(':scope > .wa-del-btn')) return;
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'wa-fwd-btn wa-del-btn';
    b.title = 'Apagar';
    b.setAttribute('aria-label', 'Apagar mensagem');
    b.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6M10 11v5M14 11v5"/></svg>';
    b.addEventListener('click', function (ev) { ev.stopPropagation(); chatDeleteOpen(this); });
    el.appendChild(b);
  });
}

function chatDeleteOpen(btn) {
  var wrap = btn.closest('.whatsapp-message');
  var modal = document.getElementById('deleteMsgModal');
  if (!wrap || !modal || chatDel.sending) return;
  chatDel.rowId = parseInt(wrap.getAttribute('data-row-id') || '0', 10);
  document.getElementById('delPreview').textContent = chatMsgPreview(wrap);
  var age = Math.floor(Date.now() / 1000) - (parseInt(wrap.getAttribute('data-ts') || '0', 10) || 0);
  var blocked = '';
  if (wrap.classList.contains('wa-msg-deleted')) blocked = 'Esta mensagem já foi apagada para todos.';
  else if (!wrap.classList.contains('out')) blocked = 'Só dá para apagar para todos as mensagens enviadas por você.';
  else if (age > parseInt(modal.getAttribute('data-max-age'), 10)) blocked = 'Passou do prazo do WhatsApp para apagar para todos (cerca de 2 dias e meio).';
  document.getElementById('delForAll').setAttribute('data-blocked', blocked ? '1' : '');
  document.getElementById('delForAllHint').textContent = blocked || 'Some do WhatsApp da outra pessoa também. Fica o aviso "Mensagem apagada".';
  chatDeleteBusy(false);
  chatDeleteMsg('', '');
  modal.classList.add('show');
}

function chatDeleteClose() {
  var modal = document.getElementById('deleteMsgModal');
  if (modal && !chatDel.sending) modal.classList.remove('show');
}

function chatDeleteMsg(text, cls) {
  var el = document.getElementById('delMsg');
  el.className = 'wa-fwd-msg' + (cls ? ' ' + cls : '');
  el.textContent = text;
}

function chatDeleteBusy(on) {
  chatDel.sending = on;
  var all = document.getElementById('delForAll');
  all.disabled = on || all.getAttribute('data-blocked') === '1';
  document.getElementById('delForMe').disabled = on;
  document.getElementById('delCancel').disabled = on;
}

function chatDeleteSend(scope) {
  if (chatDel.sending || !chatDel.rowId) return;
  chatDeleteBusy(true);
  chatDeleteMsg('Apagando…', '');
  var fd = new FormData();
  fd.append('message_id', String(chatDel.rowId));
  fd.append('scope', scope);
  fetch('/chat_delete_post.php', { method: 'POST', body: fd, credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      chatDeleteBusy(false);
      if (!d || !d.ok) {
        chatDeleteMsg((d && d.error) || 'Não foi possível apagar a mensagem.', 'err');
        return;
      }
      chatDeleteApply(d);
      refreshChatList({ force: true });
      if (d.warning) {
        // Já saiu da tela: só resta fechar depois de ler o aviso
        document.getElementById('delForAll').disabled = true;
        document.getElementById('delForMe').disabled = true;
        chatDeleteMsg(d.warning, 'err');
      } else {
        chatDeleteClose();
      }
    })
    .catch(function () {
      chatDeleteBusy(false);
      chatDeleteMsg('Sem resposta do servidor. Atualize a página (F5) para ver se a mensagem foi apagada.', 'err');
    });
}

function chatDeletedBubble(time) {
  return '<div class="wa-deleted-text">🚫 Mensagem apagada</div><div class="whatsapp-message-time">' + escapeHtml(time) + '</div>';
}

// Reflete na conversa aberta uma mensagem apagada: {key, row_id, scope}
function chatDeleteApply(d) {
  var container = document.getElementById('messagesContainer');
  if (!container) return;
  var esc = function (v) { return (window.CSS && CSS.escape) ? CSS.escape(String(v)) : String(v); };
  var el = container.querySelector('.whatsapp-message[data-row-id="' + esc(d.row_id) + '"]')
    || container.querySelector('.whatsapp-message[data-msg-id="' + esc(d.key) + '"]');
  if (!el) return;
  if (d.scope === 'me') { el.remove(); return; }
  if (el.classList.contains('wa-msg-deleted')) return;
  var ts = parseInt(el.getAttribute('data-ts') || '0', 10);
  el.classList.add('wa-msg-deleted');
  el.removeAttribute('data-raw-text');
  var fwd = el.querySelector(':scope > .wa-fwd-btn:not(.wa-del-btn)');
  if (fwd) fwd.remove();
  el.querySelector('.whatsapp-message-bubble').innerHTML = chatDeletedBubble(ts ? formatTimestamp(ts) : '');
}

document.addEventListener('keydown', function (e) {
  if (e.key === 'Escape') chatDeleteClose();
});

// ---------------------------------------------------------------------------
// Atribuir Paciente: busca do card (chat_web.php → #demandPick; chat_demand_search.php)
// Com centenas de cards, a lista inteira num <select> ficava impossível de usar. Aqui o
// usuário busca por nº, título, especialidade, cidade ou paciente; os cards em que este
// profissional reagiu aparecem primeiro. O card escolhido vai para o <select id="demandSelect">
// (oculto), que é o que o resto da tela lê.
// ---------------------------------------------------------------------------
var chatDemandPick = { timer: null, seq: 0, items: [], lastQ: null };

function chatDemandPickEsc(s) {
  var d = document.createElement("div");
  d.textContent = String(s == null ? "" : s);
  return d.innerHTML;
}

function chatDemandPickFetch(q) {
  var box = document.getElementById("demandPick");
  var list = document.getElementById("demandResults");
  if (!box || !list) return;
  var seq = ++chatDemandPick.seq;
  chatDemandPick.lastQ = q;
  if (!list.innerHTML) list.innerHTML = '<div class="dem-pick-empty">Buscando…</div>';
  fetch("/chat_demand_search.php?q=" + encodeURIComponent(q) + "&jid=" + encodeURIComponent(box.dataset.jid || ""), {
    headers: { "X-Requested-With": "XMLHttpRequest" }
  })
    .then(function (r) { return r.json(); })
    .then(function (j) {
      if (seq !== chatDemandPick.seq) return; // chegou uma busca mais nova
      chatDemandPickRender(j, q);
    })
    .catch(function () {
      if (seq === chatDemandPick.seq) list.innerHTML = '<div class="dem-pick-empty">Não foi possível buscar. Tente de novo.</div>';
    });
}

function chatDemandPickRender(j, q) {
  var list = document.getElementById("demandResults");
  var hint = document.getElementById("demandHint");
  if (!list) return;
  if (!j || !j.ok) {
    list.innerHTML = '<div class="dem-pick-empty">' + chatDemandPickEsc((j && j.error) || "Não foi possível buscar.") + "</div>";
    list.classList.add("show");
    return;
  }
  chatDemandPick.items = [];
  var html = "";
  function row(it) {
    var i = chatDemandPick.items.push(it) - 1;
    var sub = [it.specialty, it.location, it.patient ? "Paciente: " + it.patient : "", it.status].filter(Boolean).join(" · ");
    return '<button type="button" class="dem-pick-item" data-i="' + i + '"><b>#' + it.id + " — " + chatDemandPickEsc(it.title) +
      (it.interested ? '<span class="dem-pick-tag">reagiu</span>' : "") + "</b><span>" + chatDemandPickEsc(sub) + "</span></button>";
  }
  var interested = j.interested || [];
  if (interested.length) {
    html += '<div class="dem-pick-group">Este profissional reagiu (' + interested.length + ")</div>";
    interested.forEach(function (it) { html += row(it); });
  }
  var results = (j.results || []).filter(function (it) { return !(q === "" && it.interested); });
  if (results.length) {
    html += '<div class="dem-pick-group">' + (q ? "Resultado da busca" : "Mais recentes") + "</div>";
    results.forEach(function (it) { html += row(it); });
    if (j.more) html += '<div class="dem-pick-empty">Mostrando os ' + results.length + " primeiros. Digite mais para achar outro card.</div>";
  }
  if (!interested.length && !results.length) {
    html = '<div class="dem-pick-empty">' + (q ? "Nenhum card seu com “" + chatDemandPickEsc(q) + "”." : "Nenhum card disponível.") + "</div>";
  }
  list.innerHTML = html;
  list.classList.add("show");
  if (hint) {
    hint.textContent = "Você tem " + j.total + " card(s) assumido(s)." +
      (interested.length ? " Este profissional reagiu a " + interested.length + " deles (aparecem primeiro)." : "") +
      (q ? "" : " Digite para buscar.");
  }
}

function chatDemandPickOpen() {
  var list = document.getElementById("demandResults");
  if (!list) return;
  var q = (document.getElementById("demandSearch") || {}).value || "";
  if (chatDemandPick.lastQ === q.trim() && list.innerHTML) {
    list.classList.add("show");
    return;
  }
  chatDemandPickFetch(q.trim());
}

function chatDemandPickSearch() {
  clearTimeout(chatDemandPick.timer);
  chatDemandPick.timer = setTimeout(function () {
    var q = ((document.getElementById("demandSearch") || {}).value || "").trim();
    chatDemandPickFetch(q);
  }, 250);
}

function chatDemandPickChoose(it) {
  var box = document.getElementById("demandPick");
  var sel = document.getElementById("demandSelect");
  if (!box || !sel || !it) return;
  while (sel.options.length > 1) sel.remove(1);
  var opt = document.createElement("option");
  opt.value = String(it.id);
  opt.textContent = it.label;
  opt.setAttribute("data-user-id", box.dataset.userId || "");
  sel.appendChild(opt);
  sel.value = String(it.id);
  sel.dispatchEvent(new Event("change", { bubbles: true }));
  var chosen = document.getElementById("demandChosen");
  var sub = [it.specialty, it.location, it.status].filter(Boolean).join(" · ");
  chosen.innerHTML = "<div><b>#" + it.id + " — " + chatDemandPickEsc(it.title) + "</b>" +
    '<div style="font-size:12px;color:#667781;margin-top:2px">' + chatDemandPickEsc(sub) + "</div></div>" +
    '<button type="button" onclick="chatDemandPickClear()">Trocar</button>';
  chosen.style.display = "flex";
  document.getElementById("demandSearchWrap").style.display = "none";
  document.getElementById("demandResults").classList.remove("show");
}

function chatDemandPickClear() {
  var sel = document.getElementById("demandSelect");
  if (sel) {
    sel.value = "";
    while (sel.options.length > 1) sel.remove(1);
  }
  var chosen = document.getElementById("demandChosen");
  if (chosen) { chosen.style.display = "none"; chosen.innerHTML = ""; }
  var wrap = document.getElementById("demandSearchWrap");
  if (wrap) wrap.style.display = "";
  var input = document.getElementById("demandSearch");
  if (input) { input.focus(); chatDemandPickOpen(); }
}

document.addEventListener("click", function (e) {
  var item = e.target.closest ? e.target.closest(".dem-pick-item") : null;
  if (item) {
    chatDemandPickChoose(chatDemandPick.items[parseInt(item.getAttribute("data-i"), 10)]);
    return;
  }
  // Clique fora da busca fecha a lista.
  var pick = document.getElementById("demandPick");
  var list = document.getElementById("demandResults");
  if (pick && list && !pick.contains(e.target)) list.classList.remove("show");
});

document.addEventListener("keydown", function (e) {
  if (!e.target || e.target.id !== "demandSearch") return;
  var list = document.getElementById("demandResults");
  if (e.key === "Escape" && list) { list.classList.remove("show"); return; }
  if (e.key === "Enter") {
    e.preventDefault(); // não envia formulário nenhum
    if (chatDemandPick.items.length) chatDemandPickChoose(chatDemandPick.items[0]);
  }
  if (e.key === "ArrowDown" && list) {
    var first = list.querySelector(".dem-pick-item");
    if (first) { e.preventDefault(); first.focus(); }
  }
});

// Ao abrir a conversa: se o profissional reagiu a cards seus, já mostra esses primeiro.
(function () {
  function init() {
    var box = document.getElementById("demandPick");
    if (!box) return;
    fetch("/chat_demand_search.php?q=&jid=" + encodeURIComponent(box.dataset.jid || ""), { headers: { "X-Requested-With": "XMLHttpRequest" } })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j || !j.ok || chatDemandPick.seq > 0) return; // o usuário já começou a buscar
        chatDemandPick.lastQ = "";
        chatDemandPickRender(j, "");
        // Só deixa aberta de cara se houver cards em que ele reagiu; senão abre ao clicar na busca.
        if (!(j.interested || []).length) document.getElementById("demandResults").classList.remove("show");
      })
      .catch(function () {});
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
