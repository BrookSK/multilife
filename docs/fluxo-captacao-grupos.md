# Fluxo da captação em grupo (do clique até o profissional escolhido)

Este documento descreve, passo a passo, o que o sistema faz desde o clique em
**Realizar Captação** até o profissional ser escolhido para o paciente. Ele foi
escrito a partir do código da branch `feature/whatsapp-gowa` (dezembro/2026).
No fim estão os pontos que hoje não funcionam como se espera ou que faltam.

Cada etapa traz um bloco "No código" com os arquivos, para quem for mexer.

---

## Visão geral

```mermaid
flowchart TD
    A[Card em 'Aguardando Captação'] --> B{Card multidisciplinar?}
    B -- sim --> B1[Atendente escolhe a especialidade<br/>'Captar esta']
    B -- não --> C
    B1 --> C[Conferências rápidas na tela]
    C -- falta dado / sem profissional / sigiloso --> X[Avisa e NÃO envia]
    C -- ok --> D[Entra na fila<br/>popup 'Captação em andamento']
    D --> E[Worker em segundo plano]
    E --> F[Lista os profissionais do local]
    F --> G{Já existe grupo da<br/>especialidade + cidade + zona?}
    G -- não --> H[Cria o grupo, fecha para<br/>só admins e promove a equipe]
    G -- sim --> I
    H --> I[Adiciona ao grupo quem falta]
    I --> J[Envia a mensagem com o código #CAP]
    J --> K[Profissional reage no WhatsApp]
    K --> L[Webhook grava a reação e<br/>registra o interesse]
    L --> M[Lista de Espera no Chat ao Vivo<br/>aba do reloginho]
    M --> N[Atendente abre a conversa<br/>com o profissional]
    N --> O[Atribuir Paciente → autorização →<br/>pré-admissão → card 'Admitido']
```

---

## 1. O card precisa estar pronto

Sem estes dados o sistema não sabe em qual grupo mandar, então a captação não
sai e o card mostra o que falta:

- especialidade;
- cidade;
- UF com 2 letras;
- zona, em cidades divididas por zona (hoje **São Paulo** e **Rio de Janeiro**).
  A zona pode vir do campo "zona" ou ser deduzida pelo bairro.

Paciente, rua, bairro, frequência e quadro clínico são recomendados. Sem eles a
captação sai, mas a mensagem fica mais pobre.

> No código: `app/demand_form.php` → `demand_missing_fields()`.

---

## 2. O clique em "Realizar Captação"

**Card com uma especialidade:** o botão já dispara.

**Card multidisciplinar** (vários pedidos no mesmo e-mail, tabela
`demand_sub_requests`): abre a janela "Selecionar Solicitação para Captação" e
o atendente clica em **Captar esta** na especialidade desejada. Cada
especialidade é uma captação separada, com grupo e mensagem próprios.
Especialidades já "Em Captação" ou "Concluído" ficam bloqueadas.

Antes de enfileirar, a tela confere, nesta ordem:

1. Se o card existe.
2. Se o card não é **sigiloso**. Captação sigilosa nunca vai para grupo, porque
   o profissional atual poderia estar nele. Ela usa a "Recaptar sigiloso", que
   manda mensagem direta.
3. Se a especialidade escolhida ainda não está em captação ou concluída.
4. Se o card tem os dados obrigatórios (item 1).
5. Se existe **pelo menos um profissional** da especialidade para o local.
   - Se não houver na cidade/zona, mas houver no estado, aparece
     **"Ampliar para o estado e captar (N profissionais)"**. Confirmando, entram os
     profissionais da UF inteira, mas o grupo continua sendo o da cidade do card.
   - Se não houver ninguém nem no estado, a captação não sai.
6. Se já não existe uma captação desse mesmo card/especialidade rodando há menos
   de 5 minutos. Isso evita duplo clique e duas abas.

Passou em tudo: o sistema cria um registro de acompanhamento (run), coloca o
trabalho na fila e responde na hora. A tela não trava.

O popup **"Captação em andamento…"** aparece no canto e acompanha as fases:
na fila → iniciando → criando grupo → verificando profissionais → adicionando
membros → enviando. Ele aparece em qualquer tela do sistema, sobrevive a
recarregar a página e some sozinho no fim.

> No código: `demands_view.php` (botões, janela de especialidades, aviso de
> ampliar), `demands_dispatch_whatsapp_post.php` (parte "modo navegador"),
> `app/demand_dispatch_batch.php` → `demand_dispatch_enqueue_full()`,
> `app/dispatch_tracker_widget.php` e `demands_dispatch_status.php` (popup).

---

## 3. A fila e o processamento em segundo plano

- O trabalho vira um job `demand_dispatch_run` na tabela `integration_jobs`.
- Logo depois do clique, o sistema chama o processador só para esse job, sem
  esperar o cron. Se isso falhar, o cron `cron/integration_jobs_run.php`, que roda
  a cada minuto, pega o job.
- Se o job ficar **3 minutos na fila sem começar**, o popup avisa "o processamento
  em segundo plano não está rodando": o cron parou ou o token do cron está errado.
- Se o processador morrer no meio (queda do PHP), depois de 10 minutos o job volta
  para a fila e é tentado de novo, dentro do limite de tentativas. Reenviar não
  duplica a mensagem (ver item 7, "anti-duplicidade").

> No código: `cron/integration_jobs_run.php` (bloco `demand_dispatch_run`, que
> inclui `demands_dispatch_whatsapp_post.php` em "modo worker").

---

## 4. Quem deve receber a captação

O sistema monta uma lista única de telefones com duas origens.

**a) Profissionais cadastrados (usuários)**
- usuário ativo, com o papel "profissional" e telefone preenchido;
- especialidade compatível. A comparação é flexível: "Fisioterapia Domiciliar"
  casa com "Fisioterapia", e "Fono", "Fga" e "Fonoaudiologia" são a mesma coisa;
- localização compatível com o card:
  - cidade preenchida: tem que ser a mesma cidade (e a mesma UF, se informada).
    Em SP/RJ, se a zona do profissional for conhecida, tem que ser a mesma zona;
  - sem cidade, mas com UF (no cadastro ou pelo DDD do telefone): mesma UF;
  - sem nenhuma informação de local: entra, para não esvaziar os grupos;
  - sem cidade no cadastro, o sistema tenta a cidade da candidatura dele.

**b) Contatos importados da agenda** (categoria "profissional", ainda sem
usuário, que não estejam marcados como "não atende")
- mesma regra de especialidade;
- só entram com **cidade informada e compatível**. Só o DDD não basta, porque isso
  colocava centenas de contatos em cada grupo;
- ficam de fora no modo de teste. Podem ser desligados pela configuração
  `demands.dispatch_include_contacts`.

**Equipe MultiLife**, que entra em todo grupo:
- os números de WhatsApp conectados no sistema;
- quem clicou em Realizar Captação;
- todos os usuários com permissão de gerenciar captações.

**Modo de teste da captação** (Configurações → Funcionalidades): só entram
profissionais marcados como "profissional de teste", e a equipe não entra.

Se a lista final de profissionais ficar vazia, a captação para com aviso e o
grupo não é criado.

> No código: `app/dispatch_targets.php` → `dispatch_collect_professionals()`,
> `dispatch_team_phones()`, `dispatch_precheck_professionals()`;
> `app/location_zones.php` → `location_professional_compatible()`.

---

## 5. Achar ou criar o grupo

### 5.1 Procurar um grupo que já existe

O grupo é por **especialidade + cidade + UF (+ zona em SP/RJ)**. Grupo de outra
cidade ou de outra zona nunca é reaproveitado. A busca, em `whatsapp_groups`:

- só grupos ativos;
- mesma UF e mesma cidade;
- mesma zona. Para grupos antigos sem zona gravada, a zona é lida do nome;
- especialidade igual, ou equivalente (ex.: "Fisioterapia Domiciliar" usa o grupo
  de "Fisioterapia");
- só grupos da mesma integração que hoje cuida dos grupos (GOWA, Baileys ou API
  oficial);
- empate: prefere o grupo do WhatsApp do captador.

### 5.2 Trava contra grupo duplicado

Se não achou grupo, a captação pega uma trava daquele grupo
(especialidade + cidade + zona). Se duas captações iguais chegam juntas, a
segunda espera a primeira criar o grupo (até 3 minutos) e usa o mesmo grupo. Isso
evita dois grupos "Fisioterapia - Rio de Janeiro/RJ - Zona Norte".

### 5.3 Criar o grupo

1. **Escolhe o WhatsApp que vai criar o grupo.** Primeiro o do captador, depois
   os outros conectados. Números com problema de conexão (loop, conflito,
   deslogado) são pulados. Quando os grupos usam uma integração própria
   (Configurações → WhatsApp → Grupos), só números dela entram.
2. **Confere se o grupo já existe no próprio WhatsApp** com o mesmo nome (pode
   existir lá sem estar no sistema). Se existir, usa esse.
3. **Nome do grupo:** `Especialidade - Cidade/UF - Zona - N`, onde N é o número
   sequencial entre os grupos daquela especialidade e cidade. Exemplo:
   "Fisioterapia - Rio de Janeiro/RJ - Zona Norte - 2".
4. **Cria com poucos participantes:** a equipe + os 20 primeiros profissionais.
   Criar com centenas de números deixava o WhatsApp lento e falhando. O resto
   entra no passo 6, antes da mensagem.
5. Se o WhatsApp escolhido falhar, tenta criar pelos outros números conectados.
6. **Grava o grupo** em `whatsapp_groups` (e em `chat_groups`) com
   especialidade, cidade, UF, zona e o número que criou.
7. **Fecha o grupo:** "somente administradores enviam mensagens".
8. **Promove a administrador** os números da equipe e os WhatsApps conectados
   que já estão no grupo. Profissional nunca vira administrador.
9. Espera 3 segundos para o grupo estabilizar.

Erros conhecidos com mensagem própria:
- **API oficial (Meta) recusando grupo:** só número com Conta Comercial Oficial
  (selo) cria grupo. A mensagem orienta trocar para o modo "Direto para cada
  profissional".
- **Nenhum WhatsApp disponível:** orienta reconectar em Configurações → WhatsApp.

> No código: `app/dispatch_targets.php` → `dispatch_find_group()`;
> `demands_dispatch_whatsapp_post.php` (busca, trava `dispatch_group_lock_acquire`,
> criação, `updateGroupSetting('announcement')`, promoção).

---

## 6. Colocar os profissionais no grupo antes de enviar

A ordem importa: primeiro entra quem falta, depois sai a mensagem. Assim os
profissionais novos também recebem a captação.

1. Escolhe um WhatsApp que esteja **conectado e dentro do grupo**.
2. **Rebaixa** qualquer profissional que esteja como administrador. Versões
   antigas promoviam todo mundo.
3. Lê os membros atuais e adiciona **só quem ainda não está**. Nunca adiciona o
   próprio número do WhatsApp que envia. Re-adicionar quem já está, ou o próprio
   número, derrubava a sessão.
   - Se não der para ler os membros, não adiciona ninguém, por segurança.
4. Adiciona em **lotes de 50**, com 2 segundos entre os lotes.
5. Se entrou alguém, espera 3 segundos para o WhatsApp entregar as chaves do
   grupo aos novos membros.

O total adicionado aparece no resultado ("N profissional(is) adicionado(s) antes
do envio").

> No código: `demands_dispatch_whatsapp_post.php` (bloco "ADICIONAR MEMBROS ANTES
> DO ENVIO"), `dispatch_missing_members()`, `app/demand_dispatch_batch.php`
> (`DEMAND_DISPATCH_BATCH_SIZE = 50`).

---

## 7. Montar e enviar a mensagem

### 7.1 Texto

O modelo vem de `demands.whatsapp_template`. Se estiver vazio, o sistema usa o
padrão: título, local (rua, bairro e cidade, **sem o número da casa**),
especialidade, frequência, quadro clínico, observação e o convite
"Reaja a esta mensagem com qualquer emoji para demonstrar interesse".

Antes de enviar, o texto é limpo:
- o **nome do paciente vira a inicial** ("Roberto Teste" → "R."), no título e no
  quadro clínico;
- **todos os valores em dinheiro são removidos**;
- em card multidisciplinar, **só fica a especialidade captada**. Trechos sobre
  outras especialidades e a palavra "multidisciplinar" saem.

No fim vai um **código único da captação**, por exemplo `#CAP20717-1A2B3C4D5E`.
É por ele que o sistema reconhece a mensagem depois, mesmo se o WhatsApp não
devolver o id.

### 7.2 Anti-duplicidade

Se já saiu uma captação do mesmo card (e da mesma especialidade) nos últimos 60
segundos, o sistema não envia de novo e marca como concluída ("envio duplicado
evitado").

### 7.3 Registro e status

Antes de enviar, o sistema:
- grava o disparo em `demand_dispatch_logs`, com o código #CAP e status "na fila";
- muda o card para **Em Captação** e o atribui a quem clicou.

### 7.4 Quem envia

O WhatsApp que envia precisa estar **conectado e dentro do grupo**. A ordem de
preferência é:
1. o número dono do grupo;
2. o do captador;
3. os outros conectados;
4. o número padrão.

Se o remetente não for administrador do grupo fechado, a mensagem pode ser
descartada pelo WhatsApp sem erro. Hoje o sistema **só avisa isso no log**.

### 7.5 Envio

- Manda a mensagem no grupo.
- Se a resposta do serviço demorar demais, o sistema **não reenvia**, porque isso
  duplicaria a mensagem. Ele procura no grupo, por até 40 segundos, uma mensagem
  com o código #CAP. Achou: conta como enviada.
- Deu certo:
  - o disparo fica como **enviado**, com o **id da mensagem**
    (`external_message_id`) e o número que enviou;
  - a mensagem aparece no chat do sistema (`chat_messages`);
  - a especialidade do card multidisciplinar passa para "Em Captação".
- O popup termina com, por exemplo, "Captação enviada via WhatsApp. Grupo: …
  3 profissional(is) adicionado(s) antes do envio."

> No código: `demands_dispatch_whatsapp_post.php` (montagem da mensagem,
> `dispatch_pick_sender_for_group()`, `sendTextToGroup`,
> `dispatch_find_sent_by_token()`).

---

## 8. A reação do profissional vira interesse

1. O profissional reage com qualquer emoji na mensagem do grupo.
2. O serviço do WhatsApp avisa o sistema (webhook):
   - **GOWA:** `gowa_webhook.php`. Confere a assinatura e ignora eventos de
     aparelhos do outro sistema (beta x produção);
   - **Baileys/Evolution:** `chat_webhook.php`;
   - **API oficial:** `whatsapp_cloud_webhook.php`.

   Todos convertem o evento para o mesmo formato e gravam numa fila de entrada.
   Ela é processada na hora e, se algo cair, pelo cron
   `cron/chat_webhook_inbox.php`.
3. A reação é gravada em `chat_reactions`. Uma reação antiga que chega atrasada
   nunca desfaz uma mais nova.
4. Reação do próprio número do sistema é só gravada, não vira interesse.
5. O sistema descobre **qual captação** recebeu a reação, nesta ordem:
   1. pelo id da mensagem gravado no disparo;
   2. pela captação direta da API oficial;
   3. pelo código #CAP no texto da mensagem guardada no chat do sistema;
   4. pelo código #CAP buscando as últimas mensagens do grupo direto no WhatsApp.
      Cobre o caso em que o envio ficou sem o id.
6. Se o card já estiver **admitido, concluído ou cancelado**, a reação é ignorada.
7. Registra o interesse em `demand_interested_professionals`:
   - quem reagiu: número real, ou o LID quando o WhatsApp não manda o número;
   - nome no WhatsApp, emoji e hora original da reação;
   - o usuário do sistema, se o telefone bater com um cadastro (pelos 8 últimos
     dígitos);
   - status **"interessado"**;
   - um interesse por profissional, por card e por disparo. Reagir de novo não
     duplica.

Cada passo fica registrado no rastreio do webhook ("interesse registrado:
captação #…", "msg não é captação", etc.).

> No código: `app/whatsapp_webhook_handler.php` → `wa_wh_handle_reaction()` e
> `wa_wh_find_dispatch_for_message()`; `app/whatsapp_gowa_inbound.php` (reação do
> GOWA).

---

## 9. Lista de Espera e conversa com o profissional

**Chat ao Vivo → aba do reloginho (Lista de Espera)**
- Mostra os interesses com status "interessado", **do mais recente para o mais
  antigo**, agrupados por grupo e por card.
- Mostra 200 de cada vez, com "Mostrar mais".
- A busca procura no número do card, no título/paciente, na especialidade, no
  nome do grupo e no nome/telefone de quem reagiu.
- ⚠️ **A busca é guardada e acompanha a troca de abas.** Se você pesquisou um
  número em Conversas e depois abriu o reloginho, ele mostra só as reações desse
  número ("Resultado para …"). Para ver tudo, apague a busca.

**Abrir a conversa:** clicar no profissional abre o privado dele, **pelo mesmo
WhatsApp que enviou a captação**, se esse número for do atendente. Se não for,
aparece "(não é um WhatsApp seu)". Quando a reação veio só com LID, o sistema
tenta achar o número real pelo cadastro.

**Dentro da conversa:** o seletor **"📋 Demanda…"** já lista primeiro os cards em
que esse profissional reagiu ("Reagiu / interessado"). Escolher um card
preenche o começo da mensagem: "Sobre a demanda #… – especialidade,
frequência, em cidade (bairro): ". O nome do paciente não vai.

> No código: `chat_web.php` (aba `lista_espera` e seletor de demanda).

---

## 10. Fechar a captação: o profissional escolhido

O caminho principal hoje:

1. Na conversa com o profissional, painel lateral → **Atribuir Paciente**. O
   atendente informa o card, o paciente, a especialidade, o serviço, as sessões, a
   frequência e os valores. Isso cria uma atribuição em `patient_assignments`
   (status "confirmado").
2. Segue o fluxo de **autorização** com a operadora ou o cliente.
3. Na **Pré-admissão**, a aprovação muda a atribuição para "admitido", muda o card
   para **Admitido**, cria as pendências de documentos por sessão, faz o vínculo
   paciente ↔ profissional e registra no prontuário.

Existe também uma rotina de "card admitido" (`demand_on_admitted`). Ela:
- marca o profissional como **selecionado** na lista de interessados;
- cria o vínculo paciente ↔ profissional;
- manda no grupo "✅ [CAPTAÇÃO FINALIZADA] … Obrigado a todos que demonstraram
  interesse!".

Essa rotina **só roda** quando a admissão é feita por:
- `appointments_create_post.php` (agendamento ligado ao card);
- `chat_confirm_admission_post.php`;
- `appointment_value_authorizations_approve_post.php` (aprovação de valor).

Ela **não roda** na aprovação da Pré-admissão (ver "Pontos de atenção").

> No código: `chat_assign_patient.php`, `chat_web_functions.js`
> (`openAssignmentModal`), `pre_admissao_approve.php`,
> `app/demand_captation_handler.php`.

---

## 11. Caminhos paralelos

| Caminho | O que faz | Onde |
|---|---|---|
| **API oficial: "Direto para cada profissional"** | Sem grupo. Manda a captação no privado de cada profissional, com o botão "Tenho interesse". Fora da janela de 24 h usa o modelo aprovado "Captação". Botão ou reação viram interesse do mesmo jeito. Vale quando a API oficial cuida das conversas ou só dos grupos. | `app/demand_dispatch_direct.php`, configuração `cloud.captacao_mode` |
| **Recaptação sigilosa** | Card sigiloso não vai para grupo. A recaptação é por mensagem direta. | `demands_recaptar_sigiloso_post.php` |
| **Substituição de profissional** | Monitoramento: troca o profissional usando a lista de interessados (o antigo fica "recusado", o novo "selecionado"). | `monitoramento_substituicao_post.php` |
| **Cobrança com IA** | Para card já captado: manda mensagens diferentes, geradas por IA, no privado de profissionais que não reagiram, em lotes de 2 a cada 5 min, com tripla confirmação por risco de bloqueio. | `app/demand_followup_helper.php`, `demand_followup_enqueue_post.php` |
| **Auto-arquivamento** | Cron: card em captação ou aguardando captação, criado há mais de X dias (padrão 7) sem reação e sem disparo nesse período, vira **Cancelado**. | `cron/demands_auto_archive.php` |
| **Reativação** | Cron: card arquivado que recebe reação nova volta para Em Captação. | `cron/demands_auto_reactivate.php` |
| **Captação automática (teste)** | Faz o clique em Realizar Captação sozinho, card por card, com intervalos. Mostra grupo, mensagem, reações e interesses. | `admin_captacao_automatica.php`, `app/captacao_auto.php` (só na branch) |

---

## 12. Tabelas principais

| Tabela | Para que serve |
|---|---|
| `demands` | O card (status: aguardando_captacao → em_captacao → admitido/concluido/cancelado) |
| `demand_sub_requests` | Especialidades de um card multidisciplinar, cada uma com status próprio |
| `demand_dispatch_runs` | Acompanhamento de cada clique (fase, mensagem, resultado), lido pelo popup |
| `integration_jobs` | Fila de trabalhos em segundo plano (`demand_dispatch_run`) |
| `whatsapp_groups` | Grupos de captação (especialidade, cidade, UF, zona, número dono) |
| `demand_dispatch_logs` | Cada envio: grupo, texto, código #CAP, status, id da mensagem, número que enviou |
| `chat_messages` | Cópia da mensagem enviada, para aparecer no chat |
| `chat_reactions` | Todas as reações recebidas (de qualquer mensagem) |
| `demand_interested_professionals` | Interesses: quem reagiu, em qual card/disparo, emoji, hora, status |
| `patient_assignments` | Profissional atribuído ao paciente do card (pré-admissão) |

---

## 13. Pontos de atenção e o que está faltando

Itens encontrados lendo o código. Nenhum foi alterado ainda.

1. **Quem não foi escolhido nunca é avisado.** A rotina que avisa os interessados
   não escolhidos ("Captação encerrada… atribuída a outro profissional") existe
   (`demand_on_closed`), mas **nada chama essa rotina**.
2. **A Pré-admissão não fecha a captação por completo.** Aprovar a pré-admissão
   muda o card para Admitido, mas não roda `demand_on_admitted`. Por isso:
   - o profissional não fica "selecionado" na lista de interessados;
   - o grupo não recebe "CAPTAÇÃO FINALIZADA".
3. **A Lista de Espera mostra cards já fechados.** Ela filtra só pelo status do
   interesse ("interessado"), não pelo status do card. Com o item 2, os interesses
   de cards admitidos continuam aparecendo no reloginho.
4. **A mensagem "CAPTAÇÃO FINALIZADA" sai pelo número padrão**, e não pelo número
   dono do grupo. Se o número padrão não for administrador daquele grupo fechado, a
   mensagem pode não sair.
5. **Tirar a reação não tira o interesse.** A reação some de `chat_reactions`, mas o
   profissional continua na Lista de Espera.
6. **Reação de alguém da equipe vira interesse.** Só a reação do próprio número
   que enviou é ignorada. Outro número da equipe que reagir entra como interessado.
7. **O card fica "Em Captação" mesmo se a mensagem não sair.** O status muda antes
   do envio e só volta quando não há nenhum WhatsApp disponível. Erro no envio
   deixa o card em captação sem mensagem no grupo.
8. **Remetente sem ser administrador só gera aviso no log.** Em grupo fechado, o
   WhatsApp pode descartar a mensagem em silêncio. Não há aviso na tela.
9. **O auto-arquivamento cancela e a reativação nunca acontece.** O arquivamento
   muda o card para "Cancelado" sem preencher a data de arquivamento. A
   reativação procura cards com essa data e ainda em captação, então nunca
   encontra nenhum. Além disso, a reação em card cancelado é ignorada (seção 8,
   passo 6).
10. **O auto-arquivamento também pega card que nunca foi captado.** Um card em
    "Aguardando Captação" criado há mais de 7 dias, sem disparo, é cancelado.
    Isso vale também para os cards de teste.
11. **A busca da Lista de Espera passa de uma aba para outra.** Isso confunde: o
    reloginho mostra só as reações de um número e parece que faltam reações.
