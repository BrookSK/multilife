# Multilife — Integração direta via Baileys (modelo cx-crm)

**Data:** 24/11/2026 · **Para:** dev multilife (PHP) + infra · **Base técnica:** cx-crm/Whaticket (Baileys `7.0.0-rc.9`, referência de produção estável)

---

## 1. Contexto — por que estamos avaliando isso

A Evolution v2 apresentou um modo de falha recorrente: **o registro do número para de RECEBER eventos (mensagens, reações) ~1 dia após o pareamento**, enquanto o envio continua funcionando (conexão válida, credenciais válidas — mas o servidor deixa de rotear a entrada para o dispositivo). Corrigimos bugs reais da Evolution (fila serializada travada por webhook), mas o ciclo de morte de entrada persistiu.

**Duas hipóteses em aberto:**

- **H1 — problema na Evolution**: alguma configuração/tratamento do fork degrada o registro (pinagem de versão WA Web, persistência de sessão por-chave, opções de socket);
- **H2 — problema no número**: o WhatsApp degrada registros com esse padrão de uso (dezenas de grupos criados por disparo + churn de pareamentos).

**O cx-crm usa a MESMA versão de Baileys com estabilidade de longo prazo — evidência forte a favor de H1.** Mas os números do cx-crm têm outro perfil de uso. **Por isso: piloto primeiro** (seção 3).

## 2. Arquitetura proposta (ml-baileys-service)

```
┌──────────────┐   REST (envio/QR/status)   ┌─────────────────────┐
│  Multilife    │ ──────────────────────────►│  ml-baileys-service  │
│  (PHP)        │                            │  (Node + Baileys)    │
│  chat_webhook │ ◄──────────────────────────│                      │
│  .php         │   webhook (eventos)        │  sessão: MySQL/JSON  │
└──────────────┘                            └──────────┬──────────┘
                                                       │ WebSocket
                                                       ▼
                                              WhatsApp (servidores)
```

Serviço Node pequeno e dedicado (pm2), **sem** as camadas da Evolution (webhook embutido no processamento, multi-channel, cache local). Modelo mental: "conector WhatsApp enxuto com contrato de API igual ao que o PHP já fala".

**Regra de ouro da integração: manter o CONTRATO do webhook e do envio idêntico ao da Evolution** (payload `messages.upsert` etc.). Assim o `chat_webhook.php` e o CRM continuam funcionando quase sem mudança — só trocam a URL base.

## 3. Fase 0 — PILOTO (obrigatório antes de migrar tudo)

- Subir o serviço com **1 número** (o de testes, 5517991429485);
- Rodar **72h** com o checklist de monitoração (seção 7);
- **Critério de sucesso**: entrada (mensagens 1:1 + grupos + reações) fluindo sem interrupção > 2h por 72h seguidas;
- **Se sobreviver** → H1 confirmada: migrar os números em blocos (o número que morrer na Evolution vira o próximo a migrar);
- **Se morrer igual** (entrada silencia ~24h, envio continua) → H2: o gargalo é o número/uso — aí a solução é arquitetural (fluxo `wa.me` para o sinal de lead + rotação matinal de QR), não troca de stack.

## 4. Como o cx-crm resolve cada peça (copiar daí)

### 4.1 Inicialização do socket (`wbot.ts`)

```ts
import makeWASocket, { fetchLatestBaileysVersion } from "baileys";

const { version, isLatest } = await fetchLatestBaileysVersion();
// pinar a versão buscada; se fetch falhar, subir SEM version fixa
// (cx-crm: evita erro 515 por versão desatualizada)

const sock = makeWASocket({
  version,                              // PINADA — diferença-chave vs. Evolution
  auth: state,                          // seção 4.2
  markOnlineOnConnect: true,            // cx-crm usa true e é estável
  shouldSyncHistoryMessage: () => false, // histórico não interessa no piloto
  // logger silencioso no prod
});
sock.ev.on("creds.update", saveState);  // persistência a cada atualização de creds
```

### 4.2 Persistência de sessão (`authState.ts` do cx-crm — o padrão mais robusto)

Sessão = **um único JSON** (`{creds, keys}`) salvo numa tabela, com `BufferJSON.replacer/reviver`:

```sql
CREATE TABLE baileys_session (
  number    VARCHAR(20) PRIMARY KEY,
  session   LONGTEXT,          -- JSON {creds, keys}
  updatedAt DATETIME
);
```

- `saveState()` = `UPDATE ... SET session = ?` — **atômico, um write por atualização** (sem gravação parcial por-chave como o Prisma da Evolution faz — elimina a classe de corrupção que vimos);
- Buckets de chaves preservados (do `KEY_MAP` do cx-crm): `preKeys, identityKeys, sessions, senderKeys, senderKeyMemory, appStateSyncKeys, appStateVersions, lidMappings, deviceList, tcTokens`;
- Sem Redis, sem cache em memória: no boot, lê o JSON do banco e reconecta.

### 4.3 Eventos → webhook (contrato Evolution-compatível)

```ts
sock.ev.on("messages.upsert", async ({ messages }) => {
  for (const m of messages) {
    await postToMultilife({
      event: "messages.upsert",
      instance: number,             // manter o conceito de "instância" = número
      data: {
        key: m.key,
        pushName: m.pushName,
        messageType: Object.keys(m.message || {})[0]?.replace("Message", "") || "unknown",
        message: m.message,
        messageTimestamp: m.messageTimestamp,
      },
      destination: ML_WEBHOOK_URL,
      date_time: new Date().toISOString(),
    });
  }
});
```

Eventos mínimos: `messages.upsert`, `messages.update` (acks), `connection.update` (estado), `QRCODE_UPDATED` (custom — ver 4.4). Entrega com retry 5x/backoff e **timeout de 10s** — e **sempre desacoplada do processamento** (nunca `await` na cadeia de eventos: a lição mais cara da Evolution).

### 4.4 QR / pareamento

- `connection.update` com `qr` → gerar base64 (`qrcode` lib) → POST `QRCODE_UPDATED` pro webhook do ML com `{instance, qrcode: base64}`;
- Painel do ML mostra o QR (o operador escaneia sem acessar manager de fora);
- Pairing code opcional (Baileys `requestPairingCode(phone)`) — o ML digitaria o código no celular: **sem câmera/manager**, ideal pra operação remota.

### 4.5 Envio (REST pra frente pro PHP)

```
POST /message/sendText/{numero}     body: { number, textMessage: { text } }
```

Retorno com o `key.id` gerado (o CRM usa pra casar reações/acks — igual Evolution).

## 5. Lado PHP (multilife) — o que muda

Quase nada, por design:

1. **Webhook**: zero mudança no formato (mesmo contrato Evolution). Só garantir dedup por `event.key.id` (já pedido);
2. **Envio**: trocar a URL base de `http://177.104.185.7:8082/...` para `http://<host-do-servico>:<porta>/...` — mesmas rotas/shape;
3. **QR**: passar a consumir o evento `QRCODE_UPDATED` pra exibir QR/código no painel deles;
4. **Novo (recomendado)**: consumir `GET /status/{numero}` do serviço (último evento de entrada, veredito saudável/silencioso) pra badge de conexão real — os aprendizados do watchdog embutidos no serviço novo desde o dia 1.

## 6. Operação (pm2) — com as lições da Evolution aplicadas

- `NODE_OPTIONS=--max-old-space-size=2048` (serviço enxuto) e **`--max-memory-restart 2G`** (escrever com sufixo G — bug de interpretar bytes é real);
- `pm2-logrotate`: 50M/arquivo, 7 cópias;
- LOG_LEVEL info (sem verbose de payload);
- **Sem logout automático** em silêncio — detectar e avisar, nunca agir sozinho (a lição de 22/11);
- 1 processo = piloto com 1 número; se migrar mais, avaliar por-processo-por-número (isolamento total) — barato nesse desenho.

## 7. Monitoração do piloto (o que prova/refuta H1)

O serviço expõe `GET /status`:

```json
{ "number": "5517991429485",
  "socket": "open",
  "lastInboundAt": "2026-11-24T20:10:32Z",   // último messages.upsert fromMe=false
  "inboundSilentMinutes": 0,
  "lastOutboundAt": "...", "uptime": "..." }
```

Registrar a cada 5 min (cron) num CSV/tabela: `timestamp, socket, inboundSilentMinutes`. **Gráfico de 72h**: se `inboundSilentMinutes` crescer até ∞ com socket open → H2 (número) e nada de stack resolve; se nunca passar de ~30 → H1 e a migração está justificada.

## 8. O que NÃO re-implementar do cx-crm

Chatbot, filas de campanha, tickets, multi-empresa — o serviço do ML é só o **conector** (conexão, sessão, envio, eventos, QR). Todo o negócio fica no PHP deles, como hoje.

---

## Resumo executivo

| Pergunta | Resposta |
|---|---|
| Baileys direto resolve? | **Pode** — se a culpa for da Evolution (provável, dado o cx-crm). Piloto de 72h com 1 número decide |
| Risco da migração | Baixo por fase (contrato idêntico = PHP quase intocado; números migram um a um) |
| Se o piloto morrer igual? | O gargalo é o número/padrão de uso → estratégia `wa.me` + rotação matinal vira o caminho |
| Custo | ~2-4 dias dev Node (conector) + ~0.5 dia PHP (URL base + QR no painel) |
