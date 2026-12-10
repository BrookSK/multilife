# Fluxo completo do atendimento: da criação do card ao financeiro

Este documento descreve o caminho de um pedido de atendimento domiciliar dentro
do MultiLife Care, desde a chegada do pedido até o pagamento. Ele foi escrito a
partir do código da branch `feature/whatsapp-gowa` (dezembro/2026), e não a
partir de documentos antigos de requisitos.

Cada etapa traz um bloco "No código" com os arquivos, para quem for mexer. A
seção 19 lista o que hoje não funciona como se espera ou está faltando.

## Sumário

0. [Visão geral](#0-visão-geral)
1. [Antes de tudo: cadastros que o fluxo usa](#1-antes-de-tudo-cadastros-que-o-fluxo-usa)
2. [Criação do card](#2-criação-do-card)
3. [Assumir o card](#3-assumir-o-card)
4. [Realizar Captação (o clique)](#4-realizar-captação-o-clique)
5. [Fila e processamento em segundo plano](#5-fila-e-processamento-em-segundo-plano)
6. [Quem recebe a captação](#6-quem-recebe-a-captação)
7. [Achar ou criar o grupo](#7-achar-ou-criar-o-grupo)
8. [Colocar os profissionais no grupo](#8-colocar-os-profissionais-no-grupo)
9. [Montar e enviar a mensagem](#9-montar-e-enviar-a-mensagem)
10. [A reação vira interesse](#10-a-reação-vira-interesse)
11. [Lista de Espera e conversa com o profissional](#11-lista-de-espera-e-conversa-com-o-profissional)
12. [Selecionar o profissional (proposta)](#12-selecionar-o-profissional-proposta)
13. [Autorização da operadora / cliente](#13-autorização-da-operadora--cliente)
14. [Pré-admissão](#14-pré-admissão)
15. [Monitoramento](#15-monitoramento)
16. [Profissional envia os documentos das sessões](#16-profissional-envia-os-documentos-das-sessões)
17. [Faturamento e Fechamento Mensal](#17-faturamento-e-fechamento-mensal)
18. [Financeiro](#18-financeiro)
19. [Pontos de atenção e o que está faltando](#19-pontos-de-atenção-e-o-que-está-faltando)
- [Anexo A: rotinas automáticas (cron)](#anexo-a-rotinas-automáticas-cron)
- [Anexo B: tabelas principais](#anexo-b-tabelas-principais)

---

## 0. Visão geral

```mermaid
flowchart TD
    subgraph ENTRADA[Entrada do pedido]
        E1[E-mail da operadora / cliente<br/>lido pela IA]
        E2[Card criado à mão<br/>'Novo card' + 'Preencher com IA']
        E3[Importar planilha]
        E4[Retorno de internação > 3 dias]
    end
    E1 & E2 & E3 & E4 --> C{Card tem especialidade,<br/>cidade, UF e zona?}
    C -- não --> TM[Tratamento Manual]
    TM -- equipe completa --> AC
    C -- sim --> AC[Aguardando Captação]
    AC --> AS[Captador assume ou clica<br/>em Realizar Captação]
    AS --> EC[Em Captação]
    EC --> G[Grupo do WhatsApp:<br/>acha ou cria, adiciona profissionais,<br/>envia a mensagem]
    G --> R[Profissional reage]
    R --> LE[Lista de Espera no Chat ao Vivo]
    LE --> CV[Conversa no privado]
    CV --> SP[Selecionar Profissional:<br/>proposta para a operadora]
    SP --> AA[Aguardando Autorização]
    AA -- operadora nega --> NG[Negativas]
    NG -- reenviar com novo valor --> AA
    AA -- operadora aprova --> AP[Autorização aprovada<br/>atendimento criado]
    AP --> PA[Pré-admissão:<br/>agenda, operadora, polo, orientação]
    PA --> AD[Admitido<br/>sessões geradas]
    AD --> MO[Monitoramento:<br/>calendário, desmame, substituição,<br/>finalizar]
    AD --> DOC[Profissional envia as fichas<br/>de cada sessão]
    DOC --> REV[Faturamento confere<br/>e aprova cada sessão]
    REV --> FM[Fechamento Mensal:<br/>conferência por cliente e operadora]
    FM --> FF[Fechamento Financeiro:<br/>gera Contas a Receber e a Pagar]
    FF --> PG[Recebido / Pago]
```

### Status do card (tabela `demands`)

| Status | Onde aparece | Quando entra |
|---|---|---|
| `tratamento_manual` | Captação → coluna "Tratamento Manual" | Falta especialidade, cidade, UF ou zona (SP/RJ), ou a IA não leu o e-mail |
| `aguardando_captacao` | Captação → coluna "Recebimento de E-mail" | Card completo, ninguém assumiu |
| `em_captacao` | Captação → "Em Captação" | Alguém assumiu ou clicou em Realizar Captação |
| `aguardando_autorizacao` | Tela **Autorização** (não tem coluna no Kanban) | Profissional selecionado, proposta enviada |
| `autorizacao_negada` | Captação → "Negativas" e Autorização | Operadora / cliente recusou |
| `autorizacao_aprovada` | Tela **Pré-admissão** (não tem coluna no Kanban) | Operadora / cliente aprovou |
| `admitido` | Captação → "Admitido" | Pré-admissão aprovada |
| `concluido` | Captação → "Concluídos" | Faturamento concluído (fatura paga) |
| `cancelado` | Captação → "Cancelado" | Cancelado à mão, "não é captação" ou auto-arquivamento |

### Status do atendimento (tabela `patient_assignments`)

O atendimento é a ligação paciente + profissional + card. Ele nasce na
aprovação da autorização.

| Status | Significado |
|---|---|
| `confirmed` | Autorização aprovada, esperando a Pré-admissão |
| `admitted` | Pré-admissão aprovada, sessões em andamento (aparece no Monitoramento) |
| `awaiting_financial_approval` | O profissional enviou as fichas de todas as sessões |
| `approved` | O Faturamento aprovou todas as sessões |
| `completed` | Atendimento finalizado (no Monitoramento ou no Faturamento) |

### Telas, na ordem do fluxo

| Etapa | Tela | Arquivo |
|---|---|---|
| E-mails recebidos | Inbox - Demandas (E-mails) | `inbound_emails_list.php` |
| Cards | Captação (Kanban) e o card | `demands_list.php`, `demands_view.php` |
| Reações e conversa | Chat ao Vivo (aba do reloginho = Lista de Espera) | `chat_web.php` |
| Proposta e resposta | Autorização de Propostas | `authorization_list.php`, `authorization_view.php` |
| Admissão | Pré-admissão de Pacientes | `pre_admissao.php` |
| Acompanhamento | Monitoramento de Atendimentos | `monitoramento.php` |
| Encerrados | Atendimentos Finalizados | `atendimentos_finalizados.php` |
| Profissional | Meus Registros, Minhas Pendências de Faturamento, Recebimentos | `profissional_registros.php`, `faturamento_profissional.php`, `profissional_recebimentos.php` |
| Conferência das sessões | Faturamento | `faturamento_list.php`, `faturamento_view.php` |
| Fechamento | Fechamento Mensal — Conferência | `faturamento_fechamento.php` |
| Financeiro | Fechamento Financeiro, Contas a Receber, Contas a Pagar, Dashboard | `financeiro_fechamento.php`, `finance_*` |

---

## 1. Antes de tudo: cadastros que o fluxo usa

O fluxo depende destes cadastros. Sem eles a captação não acha ninguém ou o
faturamento sai errado.

**Profissionais**
- **Candidatura pública** (`apply_professional.php`): o profissional preenche os
  dados, as cidades onde atende e as especializações. O sistema evita candidatura
  duplicada e usuário já existente.
- **Aprovação** (tela Candidaturas, `professional_applications_approve_post.php`):
  cria o usuário com o papel "profissional" e senha provisória, e envia o
  onboarding por WhatsApp e e-mail. A equipe também pode pedir mais informações
  ou reprovar.
- **Cadastro rápido** pelo Chat ao Vivo, e **link de atualização da ficha**
  (`/atualizar-cadastro?token=…`), enviado por e-mail e WhatsApp.
- Para a captação valem: telefone, especialidade, cidade, UF, bairro/zona e o
  papel "profissional". A marca "profissional de teste" vale no modo de teste.

**Contatos importados** (`contacts_import.php`, `imported_contacts_list.php`):
profissionais da agenda que ainda não são usuários. Também recebem captação
(ver seção 6).

**Pacientes**: o card pode trazer o nome do paciente. Se ele não existir, o sistema
cria uma pendência "Pré-cadastrar paciente". O cadastro rápido (pré-cadastro) é
feito no Chat ao Vivo ou na tela de Autorização (`patient_quick_create_post.php`),
com checagem de nome parecido e telefone igual.

**Configurações de negócio**: especialidades e serviços, valor mínimo por
especialidade, operadoras, clientes e polos (o cliente vem da operadora, o polo
padrão também), orientações por operadora, documentos da operadora e o modelo da
mensagem de captação (`demands.whatsapp_template`).

**WhatsApp**: números conectados (GOWA, Baileys ou API oficial) e qual integração
cuida das conversas e qual cuida dos grupos.

---

## 2. Criação do card

Existem cinco portas de entrada. Em todas, a regra do status inicial é a mesma.

**Regra do status inicial** (`demand_missing_fields()`):
- vai para **Tratamento Manual** se faltar especialidade, cidade, UF com 2
  letras ou, em São Paulo e Rio de Janeiro, a zona. A zona pode vir do campo ou
  ser deduzida pelo bairro;
- senão, vai para **Aguardando Captação** (coluna "Recebimento de E-mail");
- paciente, rua, bairro, frequência e quadro clínico são recomendados, não
  obrigatórios.

O card mostra em vermelho "⚠️ Falta: …". Ao editar e completar, o card passa
sozinho de Tratamento Manual para Aguardando Captação (e volta, se apagar um
campo obrigatório).

### 2.1 E-mail da operadora ou do cliente (automático)

1. **Leitura da caixa** (`cron/smtp_poll.php`, a cada minuto): busca os e-mails
   pelo IMAP, guarda em `inbound_emails` com os anexos e arquiva na caixa.
2. **Processamento com IA** (`cron/openai_extract_email_to_demand.php`):
   1. Se o corpo veio vazio, busca de novo no IMAP.
   2. Lê também os **anexos** (imagens, PDF, Word, Excel), porque muitos pedidos
      trazem paciente e endereço só na imagem.
   3. Verifica se o e-mail é **resposta de uma proposta de autorização**, pelos
      cabeçalhos técnicos da conversa (Message-ID, thread e, por último, o
      e-mail da operadora). Se for, ele não vira card: vai para a etapa 13.
   4. A triagem "é captação ou não" existe, mas **vem desligada**
      (`demands.captation_filter_enabled`), porque a caixa recebe só pedidos.
   5. A IA extrai os dados. Um e-mail pode ter **vários pacientes**: vira um card
      por paciente, sem duplicar pacientes repetidos. Um paciente pode ter
      **várias especialidades**: vira um card multidisciplinar com uma linha em
      `demand_sub_requests` por especialidade, cada uma com descrição, valor,
      urgência e frequência.
   6. Calcula a zona (bairro, distrito, complemento, rua, CEP e, por último, a
      zona que a IA indicou).
   7. Detecta o **cliente / operadora pelo domínio** do e-mail de origem.
   8. Reprocessar um e-mail não duplica: pacientes que já têm card (não cancelado)
      são pulados.
   9. Cria a pendência de pré-cadastro do paciente, se ele não existir.
   10. Grava o histórico do card com a origem e o que falta.
3. Na Inbox dá para reprocessar um e-mail ou todos. Para filas grandes, o
   processamento se encadeia em lotes.
4. **Feedback "não é captação"** (no e-mail ou no card): o sistema aprende pelo
   remetente/domínio e cancela o card. Marcar "é captação" num e-mail descartado
   faz o card ser criado.

> No código: `cron/smtp_poll.php`, `cron/openai_extract_email_to_demand.php`,
> `cron/openai_extract_email_async.php`, `inbound_emails_classify_post.php`,
> `demands_classify_post.php`, `app/email_classification_helper.php`.

### 2.2 Card criado à mão

- Captação → **Novo card** (`demands_create.php`).
- **Preencher com IA** (`demands_ai_parse_post.php`): cola o texto do e-mail e a IA
  devolve os campos para o captador conferir. Não grava nada sozinha. Também
  sugere a zona e lista todas as especialidades com a frequência de cada uma.

### 2.3 Ler anexos e completar o card

Botão no card (`demands_fill_from_attachments_post.php`): busca os anexos de novo,
lê com a IA e preenche **só os campos vazios**. Nunca sobrescreve o que a equipe
digitou. Se o card ficou completo, sai de Tratamento Manual para Aguardando
Captação. Avisa quando o e-mail tem outros pacientes ainda sem card.

### 2.4 Importar planilha

Captação → **Importar planilha** (`captation_import_post.php`). Serve para trazer o
histórico. Cada linha vira um card com status vindo da planilha: "cancelado/óbito/
desistência" → Cancelado, "fechado/admitido/ativo/internado" → Admitido,
"captação/andamento/aberto" → Em Captação. Pré-cadastra paciente e profissional,
mas não cria o atendimento. Tem a opção de **cancelar os cards em andamento
anteriores** à importação.

### 2.5 Retorno de internação

Em Atendimentos Finalizados, **Retomar** (`assignment_resume_post.php`):
- internação de **até 3 dias** (ou outro motivo): o mesmo atendimento volta ao
  Monitoramento e o card volta para Admitido;
- internação de **mais de 3 dias**: cria um **card novo em Captação** e o fluxo
  recomeça;
- óbito não pode ser retomado.

### 2.6 Outras ações no card

- **Cancelar** (com motivo) e **Reativar** (volta para Em Captação).
- **Observação da captação**: vai na mensagem do grupo.
- **Indicação**: lançar um contato indicado por um profissional
  (`demand_referral_create_post.php`).

---

## 3. Assumir o card

- **Assumir** (`demands_assume_post.php`): o card fica com o captador e passa de
  Aguardando Captação para Em Captação. Faixa verde "✓ Assumida por …".
- **Liberar** (`demands_release_post.php`): volta para Aguardando Captação.
- Card em Aguardando Captação **há mais de 10 minutos sem ninguém** ganha borda
  vermelha no Kanban.
- **Timeout** (`cron/demands_assume_timeout.php`): card assumido sem andamento por
  `demands.assume_timeout_hours` horas (padrão 4) volta ao pool.
- Clicar em Realizar Captação também assume o card para quem clicou.
- **Importante para depois:** no Chat ao Vivo, só aparecem para selecionar
  profissional os cards **assumidos por você** (seção 12).

---

## 4. Realizar Captação (o clique)

**Card com uma especialidade:** o botão já dispara.

**Card multidisciplinar:** abre "Selecionar Solicitação para Captação" e o
atendente clica em **Captar esta** na especialidade. Cada especialidade é uma
captação separada, com grupo e mensagem próprios. As que já estão "Em Captação"
ou "Concluído" ficam bloqueadas.

Antes de enfileirar, o sistema confere:

1. Se o card existe.
2. Se o card não é **sigiloso**. Captação sigilosa nunca vai para grupo, porque o
   profissional atual poderia estar nele. Ela usa a "Recaptar sigiloso", que manda
   mensagem direta.
3. Se a especialidade escolhida ainda não está em captação ou concluída.
4. Se o card tem os dados obrigatórios (seção 2).
5. Se existe **pelo menos um profissional** da especialidade para o local.
   - Sem ninguém na cidade/zona, mas com gente no estado, aparece
     **"Ampliar para o estado e captar (N profissionais)"**. Confirmando, entram os
     profissionais da UF inteira, mas o grupo continua sendo o da cidade.
   - Sem ninguém nem no estado, a captação não sai.
6. Se já não existe uma captação igual rodando há menos de 5 minutos (duplo
   clique, duas abas).

Passou em tudo: cria o registro de acompanhamento (run), põe na fila e responde na
hora. O popup **"Captação em andamento…"** acompanha as fases: na fila →
iniciando → criando grupo → verificando profissionais → adicionando membros →
enviando. Ele aparece em qualquer tela, sobrevive a recarregar a página e some no
fim.

> No código: `demands_view.php`, `demands_dispatch_whatsapp_post.php` (modo
> navegador), `app/demand_dispatch_batch.php` → `demand_dispatch_enqueue_full()`,
> `app/dispatch_tracker_widget.php`, `demands_dispatch_status.php`.

---

## 5. Fila e processamento em segundo plano

- O trabalho vira um job `demand_dispatch_run` em `integration_jobs`.
- Logo depois do clique, o sistema chama o processador só para esse job. Se isso
  falhar, o cron `cron/integration_jobs_run.php` (a cada minuto) pega o job.
- Job **3 minutos na fila sem começar**: o popup avisa que o processamento em
  segundo plano não está rodando (cron parado ou token errado).
- Processador que morre no meio: depois de 10 minutos o job volta para a fila,
  dentro do limite de tentativas. Isso não duplica a mensagem (seção 9.2).

---

## 6. Quem recebe a captação

**a) Profissionais cadastrados**
- usuário ativo, papel "profissional", com telefone;
- especialidade compatível. A comparação é flexível: "Fisioterapia Domiciliar"
  casa com "Fisioterapia"; "Fono", "Fga" e "Fonoaudiologia" são a mesma;
- local compatível:
  - com cidade: mesma cidade (e mesma UF, se informada); em SP/RJ, se a zona do
    profissional for conhecida, mesma zona;
  - sem cidade, com UF (cadastro ou DDD): mesma UF;
  - sem nenhuma informação de local: entra, para não esvaziar os grupos;
  - sem cidade no cadastro, usa a cidade da candidatura.

**b) Contatos importados** (categoria "profissional", sem usuário, não marcados
como "não atende"): mesma regra de especialidade, mas só entram com **cidade
informada e compatível**. Ficam de fora no modo de teste e podem ser desligados
(`demands.dispatch_include_contacts`).

**Equipe MultiLife**, em todo grupo: os números de WhatsApp conectados, quem clicou
e os usuários com permissão de gerenciar captações.

**Modo de teste da captação** (Configurações → Funcionalidades): só entram
"profissionais de teste" e a equipe não entra.

Sem nenhum profissional, a captação para com aviso e o grupo não é criado.

> No código: `app/dispatch_targets.php`, `app/location_zones.php`.

---

## 7. Achar ou criar o grupo

**Procurar um grupo existente** (`dispatch_find_group()`): o grupo é por
**especialidade + cidade + UF (+ zona em SP/RJ)**. Nunca reaproveita grupo de
outra cidade ou zona. Só grupos ativos e da integração que hoje cuida dos grupos.
Especialidade equivalente vale. Empate: prefere o grupo do WhatsApp do captador.

**Trava contra grupo duplicado**: se não achou, a captação pega uma trava daquele
grupo. Outra captação igual espera (até 3 minutos) e usa o grupo criado pela
primeira.

**Criar o grupo:**
1. Escolhe o WhatsApp que cria: o do captador, depois os outros conectados. Pula
   números com problema de conexão.
2. Confere se já existe no WhatsApp um grupo com o mesmo nome. Se existir, usa.
3. Nome: `Especialidade - Cidade/UF - Zona - N` (N = sequência daquela
   especialidade e cidade).
4. Cria com a equipe + os 20 primeiros profissionais. O resto entra na seção 8.
5. Se falhar, tenta pelos outros números conectados.
6. Grava em `whatsapp_groups` (e `chat_groups`).
7. Fecha o grupo: "somente administradores enviam".
8. Promove a administrador a equipe e os WhatsApps conectados que já estão no
   grupo. Profissional nunca vira administrador.
9. Espera 3 segundos.

Mensagens próprias para: API oficial recusando grupo (precisa de Conta Comercial
Oficial; orienta usar "Direto para cada profissional") e nenhum WhatsApp
disponível.

---

## 8. Colocar os profissionais no grupo

Primeiro entra quem falta, depois sai a mensagem, para os novos também receberem.

1. Escolhe um WhatsApp **conectado e dentro do grupo**.
2. Rebaixa profissional que esteja como administrador.
3. Adiciona **só quem ainda não está**. Nunca o próprio número. Se não der para
   ler os membros, não adiciona ninguém, por segurança.
4. Lotes de **50**, com 2 segundos entre eles.
5. Se entrou alguém, espera 3 segundos.

---

## 9. Montar e enviar a mensagem

### 9.1 Texto
Modelo `demands.whatsapp_template` ou o padrão: título, local (rua, bairro e
cidade, **sem número da casa**), especialidade, frequência, quadro clínico,
observação e "Reaja a esta mensagem com qualquer emoji…". Antes de enviar:
- o **nome do paciente vira a inicial**;
- **valores em dinheiro são removidos**;
- em card multidisciplinar, **só fica a especialidade captada**.

No fim vai o **código da captação**, ex.: `#CAP20717-1A2B3C4D5E`.

### 9.2 Anti-duplicidade
Captação igual nos últimos 60 segundos não sai de novo ("envio duplicado
evitado").

### 9.3 Registro
Grava o envio em `demand_dispatch_logs` (com o código #CAP) e muda o card para
**Em Captação**, assumido por quem clicou.

### 9.4 Quem envia
Um WhatsApp **conectado e dentro do grupo**, nesta ordem: dono do grupo, captador,
outros conectados, padrão.

### 9.5 Envio
- Se o serviço demorar a responder, o sistema **não reenvia**: procura no grupo,
  por até 40 segundos, a mensagem com o código #CAP.
- Deu certo: guarda o **id da mensagem** e o número que enviou, copia a mensagem
  para o chat do sistema e marca a especialidade do multidisciplinar como "Em
  Captação".

### 9.6 Caminhos sem grupo
- **API oficial, "Direto para cada profissional"**: manda no privado de cada um,
  com o botão "Tenho interesse"; fora das 24 h usa o modelo aprovado "Captação"
  (`app/demand_dispatch_direct.php`).
- **Recaptação sigilosa**: mensagem direta (`demands_recaptar_sigiloso_post.php`).
- **Cobrança com IA** (para card já captado): mensagens diferentes no privado de
  quem não reagiu, em lotes de 2 a cada 5 min, com tripla confirmação por risco de
  bloqueio (`app/demand_followup_helper.php`).

---

## 10. A reação vira interesse

1. O profissional reage com qualquer emoji.
2. O webhook recebe: **GOWA** (`gowa_webhook.php`, confere a assinatura e ignora
   aparelhos do outro sistema), **Baileys/Evolution** (`chat_webhook.php`) ou **API
   oficial** (`whatsapp_cloud_webhook.php`). Todos gravam numa fila de entrada,
   processada na hora e, se algo cair, pelo cron `cron/chat_webhook_inbox.php`.
3. A reação vai para `chat_reactions`. Reação antiga atrasada não desfaz a nova.
4. Reação do próprio número do sistema não vira interesse.
5. Descobre a captação: pelo id da mensagem; pela captação direta; pelo código
   #CAP no chat do sistema; ou buscando as últimas mensagens do grupo no WhatsApp.
6. Card admitido, concluído ou cancelado: a reação é ignorada.
7. Grava o interesse em `demand_interested_professionals`: número (ou LID), nome
   no WhatsApp, emoji, hora original e o usuário, se o telefone bater com um
   cadastro. Status **"interessado"**. Um por profissional, card e envio.

> No código: `app/whatsapp_webhook_handler.php`, `app/whatsapp_gowa_inbound.php`.

---

## 11. Lista de Espera e conversa com o profissional

**Chat ao Vivo → aba do reloginho**
- Interesses com status "interessado", do mais recente para o mais antigo,
  agrupados por grupo e por card; 200 por vez, com "Mostrar mais".
- A busca procura no número do card, título/paciente, especialidade, grupo e
  nome/telefone de quem reagiu.
- ⚠️ A busca fica guardada e passa de uma aba para outra ("Resultado para …").

**Abrir a conversa**: clicar no profissional abre o privado dele **pelo mesmo
WhatsApp que enviou a captação**, se o número for do atendente; senão aparece
"(não é um WhatsApp seu)".

**Na conversa**:
- **"📋 Demanda…"**: lista primeiro os cards em que o profissional reagiu e
  preenche o começo da mensagem ("Sobre a demanda #… – especialidade, frequência,
  em cidade (bairro): "). O nome do paciente não vai.
- Se o número não for de um profissional cadastrado: **cadastro rápido do
  profissional** (ou do paciente).
- **Concluir / reabrir** a conversa (aba Concluídos). Uma mensagem nova do contato
  reabre sozinha.
- Conversa sem resposta há mais de `chat.unanswered_timeout_minutes` (padrão 60)
  vira pendência (`cron/chat_unanswered_sla.php`).

---

## 12. Selecionar o profissional (proposta)

Na conversa com o profissional, painel lateral → seção **"Atribuir Paciente"**:

1. Escolha o card. Só aparecem cards **assumidos por você** em Tratamento Manual,
   Em Captação, Aguardando Autorização ou Admitido.
2. Clique em **Selecionar Profissional**. Abre a "Proposta de Autorização":
   - profissional (com busca por nome, especialidade, cidade ou telefone, e
     cadastro rápido sem sair da janela);
   - especialidade e serviço;
   - e-mail da operadora / cliente;
   - frequência, datas e valor que o profissional recebe por sessão.
   - O **paciente não é escolhido aqui**: ele é vinculado na Autorização.
3. Ao confirmar (`chat_select_professional_post.php`):
   - calcula as datas das sessões pela tabela de frequências;
   - cria a proposta em `authorization_requests`;
   - muda o card para **Aguardando Autorização**;
   - **envia o e-mail para a operadora / cliente como resposta ao e-mail original
     do pedido** ("Re: assunto"), para ficar na mesma conversa. O envio roda
     depois de responder à tela;
   - o profissional **ainda não é avisado**: só depois da aprovação.
   - Se o envio automático estiver desligado (`feature.auto_send_authorization`),
     o e-mail não sai e a equipe marca a resposta à mão.

---

## 13. Autorização da operadora / cliente

Tela **Autorização de Propostas** (`authorization_list.php`): mostra as propostas
aguardando e as negadas, com o tempo de espera e o botão de reenviar.

**Vincular o paciente** (`authorization_set_patient_post.php`): escolher com busca
ou fazer o cadastro rápido, que já vem preenchido com os dados do card. CEP
completa o endereço.

**Resposta automática por e-mail**: a resposta da operadora chega na caixa, é
reconhecida como resposta da proposta (seção 2.1, passo 3) e a **IA decide se é
aprovação ou negação**. Só decide sozinha com confiança ≥ 0,7
(`app/process_single_authorization.php`, `cron/process_authorization_responses.php`).
- Aprovada **sem paciente vinculado**: fica pendente até a equipe vincular o
  paciente e concluir.

**Aprovar à mão** (`authorization_mark_responded_post.php`): exige o **valor total
autorizado** e o paciente.

**Ao aprovar** (automático ou à mão):
- cria o **atendimento** (`patient_assignments`, status `confirmed`) com cliente,
  operadora e polo do card;
- cria dois lançamentos financeiros pendentes: receita (valor autorizado) e
  despesa (valor do profissional × sessões);
- proposta e card ficam **Autorização aprovada**;
- na aprovação automática, avisa o profissional pelo evento de WhatsApp
  `attendance_assigned` ("novo paciente autorizado"), com link público.

**Negar** (`authorization_mark_denied_post.php`): card vai para **Negativas**, com
motivo. Não cria atendimento nem financeiro.

**Reenviar** (`authorization_resend_post.php`): cria uma nova proposta (com valores
novos ou os mesmos), cancela a anterior, volta o card para Aguardando Autorização
e manda o e-mail na mesma conversa.

**Cancelar** (`authorization_cancel.php`): cancela a proposta e o card.

---

## 14. Pré-admissão

Tela **Pré-admissão de Pacientes** (`pre_admissao.php`): lista os atendimentos
`confirmed` ainda não aprovados. Para cada um, a equipe confere:
- **agendamento**: data de início, frequência, término por data (ou **tempo
  indefinido**); o total de sessões é calculado pelos dias da frequência;
- **operadora e polo** (detectados pelo e-mail de origem ou pelo card);
- **credenciais de sistemas externos** que o profissional vai usar (login/senha
  da operadora, não do MultiLife), guardadas criptografadas;
- **orientação ao profissional** (variação da operadora);
- o que vai para o profissional ao aprovar (texto e arquivos do evento).

**Aprovar** (`pre_admissao_approve.php`):
1. Atendimento → `admitted`; card → **Admitido**.
2. **Gera as sessões** em `billing_document_requirements`, com datas (prioridade:
   agenda da tela, datas da proposta, dias da semana, tabela de frequências).
   Tempo indefinido gera 4 semanas iniciais.
3. **Recalcula os valores** com o número real de sessões (receita e despesa
   pendentes).
4. Vínculo paciente ↔ profissional e registro no prontuário.
5. WhatsApp ao profissional (evento `preadmission_approved`): endereço e contatos
   do paciente, agenda, tabela de dias, orientação da operadora, credenciais,
   link de atualização cadastral e link dos documentos da operadora.
6. **"✅ CAPTAÇÃO FINALIZADA"** nos grupos onde a captação saiu.
7. E-mail de confirmação para a operadora / cliente, na mesma conversa do pedido.
8. E-mail para o profissional com o botão da página pública dos documentos da
   operadora (o envio fica registrado).

---

## 15. Monitoramento

Tela **Monitoramento de Atendimentos** (`monitoramento.php`): calendário com as
sessões dos atendimentos `admitted`, `awaiting_documents` e
`awaiting_financial_approval`, com cores por situação e filtros. Atendimento sem
operadora aparece em vermelho-escuro, com alerta.

Ações em cada atendimento:
- **Definir operadora** que faltou (o cliente e o polo vêm dela).
- **Confirmar profissional**: lembrete do atendimento do dia por WhatsApp e
  e-mail.
- **Novo atendimento manual**: registra uma sessão feita fora do sistema, já
  aprovada, que entra no Fechamento do mês.
- **Desmame**: troca a frequência (inclusive quinzenal/mensal por dia do mês ou
  "1ª quinta-feira"), remarca as sessões futuras, guarda a data do desmame, pode
  valer para todos os atendimentos do paciente e avisa profissional e paciente.
- **Substituição de profissional**: novo profissional, valor, frequência e data de
  início; recalcula todas as sessões pendentes; pode ser **cobertura por tempo
  determinado** (o cron `restore_coverages.php` devolve ao profissional original
  no fim). O novo é avisado com link; o antigo recebe só um aviso neutro de
  encerramento. Atualiza a lista de interessados do card.
- **Finalizar atendimento**: motivo, data e hora (`assignment_finalize.php`).
  Atendimento → `completed`; o profissional é avisado conforme o motivo. Vai para
  **Atendimentos Finalizados**, de onde pode ser **retomado** (seção 2.5).

---

## 16. Profissional envia os documentos das sessões

No portal do profissional:
- **Meus Registros** (`profissional_registros.php`): pacientes, sessões com
  documento pendente e documentos da operadora (manuais, formulários, termos).
- **Minhas Pendências de Faturamento** (`faturamento_profissional.php`).
- Para cada sessão, envia as **fichas de produtividade e de evolução**
  (`faturamento_upload_doc_post.php`). Os arquivos ficam no documento do paciente
  e do profissional, e no prontuário.
- Sessão enviada → `uploaded`. Quando **todas** as sessões do atendimento foram
  enviadas, o atendimento vai para `awaiting_financial_approval`.
- **Recebimentos** (`profissional_recebimentos.php`): sessões aprovadas, pendentes
  e pagas, com valores.

---

## 17. Faturamento e Fechamento Mensal

**Faturamento** (`faturamento_list.php`, permissão financeira): abas por situação
do atendimento (admitido, aguardando aprovação, aprovado, concluído), com o número
de documentos pendentes e enviados.

**Conferir cada sessão** (`faturamento_review_doc_post.php`):
- **aprovar**: sessão → `approved` e cria um lançamento de receita e um de despesa
  daquela sessão;
- **reprovar**: sessão → `rejected`, com motivo; o profissional reenvia;
- todas aprovadas → atendimento `approved`.

**Aprovar o faturamento do atendimento** (`faturamento_approve_post.php`): cria a
fatura (`billing_invoices`) e lançamentos de receita e despesa.
**Concluir** (`faturamento_complete_post.php`): fatura paga, atendimento
`completed` e card **Concluído**.

**Fechamento Mensal — Conferência** (`faturamento_fechamento.php`, sem valores):
1. Sessões **aprovadas e ainda não faturadas** do mês, agrupadas por **cliente →
   polo → operadora**, com o dia de fechamento de cada um.
2. A equipe confere as quantidades e ajusta o atendimento se precisar (PAD,
   datas, polo, operadora, observação interna; com aviso de agenda e opção de
   desmame).
3. **Fecha cada operadora**.
4. **Consolida o cliente** quando todas as operadoras dele fecharam. Daí ele fica
   disponível para o Financeiro.

---

## 18. Financeiro

**Fechamento Financeiro** (`financeiro_fechamento.php`): o "OK final" de um cliente
consolidado gera, a partir das sessões do mês:
- **Contas a Receber**: um lançamento por **paciente** (soma do valor autorizado
  das sessões);
- **Contas a Pagar**: um lançamento por **profissional** (soma do valor acordado);
- marca as sessões como faturadas (não entram em outro fechamento) e o fechamento
  como "enviado ao financeiro".

**Contas a Receber / Contas a Pagar** (`finance_receivable_list.php`,
`finance_payable_list.php`): abas pendente / recebido ou pago, busca, período,
resumo e gráficos de 12 meses. Marcar como recebido ou pago.

**Dashboard financeiro** (`finance_dashboard.php`): receitas, despesas, recebido,
pago, a receber, a pagar, por especialidade, por operadora e por centro de custo.
Tudo vem de `financial_entries`.

Também: lançamentos manuais, notas fiscais e o webhook do **Zoho Forms** de
faturamento, que manda mensagem por WhatsApp ao telefone recebido.

---

## 19. Pontos de atenção e o que está faltando

Encontrados lendo o código. Nada foi alterado.

**Captação e Lista de Espera**
1. **Quem não foi escolhido nunca é avisado.** A rotina "Captação encerrada… atribuída
   a outro profissional" (`demand_on_closed`) existe, mas nada a chama.
2. **O profissional escolhido não fica "selecionado".** A Pré-admissão manda
   "CAPTAÇÃO FINALIZADA" no grupo, mas não marca o interesse dele como
   selecionado. A marcação só acontece pelos caminhos antigos (agendamento e
   "confirmar admissão" do chat).
3. **A Lista de Espera mostra cards já fechados**, porque filtra só pelo status do
   interesse. Com o item 2, os interessados de cards admitidos continuam lá.
4. **"CAPTAÇÃO FINALIZADA" sai pelo número padrão**, e não pelo dono do grupo. Se ele
   não for administrador do grupo fechado, a mensagem pode não chegar.
5. **Tirar a reação não tira o interesse.**
6. **Reação de alguém da equipe vira interesse.** Só o número que enviou é ignorado.
7. **O card fica "Em Captação" mesmo se a mensagem não sair.**
8. **Remetente que não é administrador só gera aviso no log**, sem aviso na tela.
9. **A busca da Lista de Espera passa de uma aba para outra**, e parece que faltam
   reações.

**Card e Kanban**
10. **O card some do Kanban durante a autorização.** `aguardando_autorizacao` e
    `autorizacao_aprovada` não têm coluna em Captação; o card só aparece nas telas
    Autorização e Pré-admissão.
11. **O auto-arquivamento cancela e a reativação nunca acontece.** O arquivamento
    (`cron/demands_auto_archive.php`) muda o card para Cancelado sem preencher a data
    de arquivamento; a reativação procura essa data em cards ainda em captação, então
    nunca acha nada. E a reação em card cancelado é ignorada.
12. **O auto-arquivamento pega card que nunca foi captado.** Card em Aguardando
    Captação criado há mais de 7 dias, sem envio, é cancelado (inclui cards de
    teste).

**Autorização**
13. **Só a aprovação automática avisa o profissional.** O evento `attendance_assigned`
    é disparado em `app/process_single_authorization.php`, mas não na aprovação à mão
    (`authorization_mark_responded_post.php`) nem no cron
    `process_authorization_responses.php`.
14. **Dois processadores de resposta com regras diferentes.** O cron
    `process_authorization_responses.php` ainda cria paciente básico quando falta,
    enquanto o resto do fluxo exige vincular o paciente na tela de Autorização.

**Financeiro**
15. **Lançamentos financeiros nascem em vários pontos e podem somar em dobro.** São
    criados lançamentos:
    - na aprovação da autorização (receita e despesa do atendimento inteiro);
    - em cada sessão aprovada no Faturamento;
    - na aprovação e na conclusão do faturamento do atendimento;
    - no Fechamento Financeiro (por paciente e por profissional).

    Contas a Receber, Contas a Pagar e o Dashboard somam todos os lançamentos
    ativos. Vale conferir nos dados reais se o mesmo atendimento aparece mais de uma
    vez.
16. **Telas do Faturamento sem checagem de permissão própria.** Conferir e aprovar
    documentos (`faturamento_review_doc*.php`, `faturamento_approve_post.php`,
    `faturamento_complete_post.php`) estão com a checagem `billing.manage` comentada
    ("TODO").

**Código sem uso**
17. A janela antiga "Atribuir Paciente" (`chat_assign_patient.php` +
    `chat_web_functions.js`) não é carregada por nenhuma tela. O caminho em uso é o
    "Selecionar Profissional" da seção 12.

---

## Anexo A: rotinas automáticas (cron)

| Rotina | O que faz |
|---|---|
| `smtp_poll.php` | Lê a caixa de e-mail e guarda os pedidos |
| `openai_extract_email_to_demand.php` | Transforma e-mails em cards e reconhece respostas de proposta |
| `integration_jobs_run.php` | Fila em segundo plano: captação, adições em lote, avisos, captação automática de teste |
| `chat_webhook_inbox.php` | Reprocessa eventos do WhatsApp que ficaram para trás |
| `whatsapp_watchdog.php` | Vigia a conexão dos números |
| `whatsapp_groups_enforce_announcement.php` | Mantém os grupos como "somente administradores" |
| `demands_assume_timeout.php` | Devolve ao pool cards assumidos sem andamento (padrão 4 h) |
| `demands_auto_archive.php` | Cancela cards parados (padrão 7 dias) e propostas sem resposta |
| `demands_auto_reactivate.php` | Reativa card arquivado com reação nova (ver item 11) |
| `demand_followup_dispatch.php` | Envia a cobrança com IA em lotes |
| `process_authorization_responses.php` | Analisa respostas de proposta |
| `chat_unanswered_sla.php` | Pendência para conversa sem resposta |
| `restore_coverages.php` | Devolve o atendimento ao profissional original no fim da cobertura |
| `professional_docs_sla.php` | Lembretes e cobrança diária de documentação do profissional |
| `professional_docs_validity.php`, `documents_validity_monitor.php` | Avisos de documento vencendo (30 dias) e vencido |
| `appointments_status_transition.php`, `appointments_cycle_renewal.php` | Prazos e renovação do módulo antigo de Agendamentos |

---

## Anexo B: tabelas principais

| Tabela | Para que serve |
|---|---|
| `inbound_emails` | E-mails recebidos e o resultado do processamento |
| `demands` | O card |
| `demand_sub_requests` | Especialidades de um card multidisciplinar |
| `demand_status_logs` | Histórico de status do card |
| `pending_items` | Pendências da equipe (pré-cadastro, conversa sem resposta, documentos…) |
| `demand_dispatch_runs` | Acompanhamento de cada clique em Realizar Captação |
| `integration_jobs` | Fila em segundo plano |
| `whatsapp_groups` | Grupos de captação |
| `demand_dispatch_logs` | Cada envio: grupo, texto, código #CAP, id da mensagem, número que enviou |
| `chat_messages`, `chat_reactions` | Mensagens e reações do WhatsApp |
| `demand_interested_professionals` | Interesses (Lista de Espera) |
| `authorization_requests` (+ `_history`) | Propostas para a operadora / cliente |
| `patient_assignments` | O atendimento (paciente + profissional + card) |
| `billing_document_requirements` | Cada sessão: data, documento, aprovação, fechamento |
| `billing_document_files` | Fichas enviadas pelo profissional |
| `patient_professional_substitutions`, `assignment_coverages`, `patient_frequency_changes` | Substituições, coberturas e desmames |
| `billing_monthly_closures` (+ `_items`) | Fechamentos por operadora, cliente e competência |
| `billing_invoices` | Faturas |
| `financial_entries` | Lançamentos de Contas a Receber e a Pagar |
