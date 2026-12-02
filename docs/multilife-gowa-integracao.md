# Multilife — Integração GOWA (guia completo, PHP)

**Data:** 27/11/2026 · **Para:** dev multilife · **GOWA:** v9.11.0 (Docker, porta 8084, Eveo) · **API:** verificada ao vivo + [docs oficiais](https://github.com/aldinokemal/go-whatsapp-web-multidevice)

---

## 1. Contexto em 4 linhas

O GOWA é um gateway WhatsApp REST (Go/Whatsmeow) instalado na Eveo como **terceira opção** ao lado da Evolution. Ele é o **piloto de isolamento**: se o número de teste receber mensagens/reações por 72h sem emudecer (o que a Evolution não consegue), migramos os números pra ele. Este MD cobre **tudo** que o multilife precisa: parear, receber (webhook), enviar, grupos e operação.

## 2. Dados de acesso

| Item | Valor |
|---|---|
| URL base (API e painel) | `http://177.104.185.7:8084` |
| Autenticação API | **Basic Auth** — usuário `admin`, senha `21561d391c7b34dccb8aafe9df92d3980379f35f85af9b36` |
| Painel web | `http://177.104.185.7:8084` (mesma credencial) |
| Health | `GET /health` → `OK` |
| Quem responde | 156 handlers REST (OpenAPI oficial em `docs/openapi.yaml` do repo) |

> ⚠️ Acesso decidido como **aberto à internet com basic auth** (HTTP plano). Guarde a senha em variável de ambiente do servidor PHP, nunca no git.

## 3. Modelo mental: Devices (multi-conta nativo)

Diferente da Evolution (1 instância = 1 número com apikey própria), o GOWA é **uma API com vários dispositivos**:

- **Device** = um número WhatsApp conectado (com nome amigável);
- Toda chamada de mensagens leva o header **`X-Device-Id: <device_id>`** (o ID retornado na criação);
- A autenticação do GOWA é **uma só** (basic auth global); o device identifica QUAL número.

```php
<?php
// ===== Cliente base =====
define('GOWA_URL', 'http://177.104.185.7:8084');
define('GOWA_USER', 'admin');
define('GOWA_PASS', getenv('GOWA_PASSWORD')); // 21561d39... (no servidor, via env)

function gowa_call(string $method, string $path, ?array $body = null, ?string $deviceId = null): object {
    $headers = "Authorization: Basic " . base64_encode(GOWA_USER . ':' . GOWA_PASS) . "\r\n"
             . "Content-Type: application/json\r\n";
    if ($deviceId) $headers .= "X-Device-Id: $deviceId\r\n";
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => $headers,
        'content' => $body ? json_encode($body) : null,
        'timeout' => 30,
        'ignore_errors' => true,
    ]]);
    $raw = file_get_contents(GOWA_URL . $path, false, $ctx);
    if ($raw === false) throw new RuntimeException("GOWA sem resposta em $path");
    return json_decode($raw);
}
```

## 4. Ciclo de vida do dispositivo (pareamento e sessão)

Endpoints verificados no OpenAPI v9 (todos com basic auth; os de device levam `X-Device-Id`):

| Operação | Chamada | Observação |
|---|---|---|
| Criar device | `POST /devices` body `{"name":"ml-teste"}` | retorna `results.id` (UUID) — **guarde** |
| Listar | `GET /devices` | cada um com `state` (`disconnected`/`connected`...) |
| QR de pareamento | `GET /devices/{id}/login` | retorna `results.qr_link` (PNG pra escanear) |
| **Pairing code** | `POST /devices/{id}/login/code?phone=5517991429485` | retorna código de 8 dígitos → digitar no celular (WhatsApp → Aparelhos conectados → Conectar com número) — **sem câmera** |
| Status | `GET /devices/{id}/status` | use pra polling após scan |
| Reconectar | `POST /devices/{id}/reconnect` | religa sessão salva |
| Deslogar | `POST /devices/{id}/logout` | apara a sessão (QR novo pra voltar) |
| Estado no painel | painel web | mesmo fluxo com interface |

**Fluxo de pareamento recomendado pro painel de vocês:**

```php
// 1. criar (ou pegar ID do device salvo no CRM)
$dev = gowa_call('POST', '/devices', ['name' => 'Multilife Teste']);
$deviceId = $dev->results->id;

// 2. QR (telefone escaneia) — ou pairing code, ver abaixo
$qr = gowa_call('GET', "/devices/$deviceId/login");
$qrLink = $qr->results->qr_link;
// ⚠️ se $qrLink vier com host interno (localhost:3000), troque o host:
$qrLink = str_replace('://localhost:3000', '://177.104.185.7:8084', $qrLink);

// 3. polling até conectar (QR expira rápido — re-chame /login p/ gerar outro)
do {
    sleep(3);
    $st = gowa_call('GET', "/devices/$deviceId/status", null, $deviceId);
} while (($st->results->state ?? '') !== 'connected'); // ajuste pelo campo retornado
```

**Pairing code (preferido pra operação remota — sem depender de imagem):**

```php
$resp = gowa_call('POST', "/devices/$deviceId/login/code?phone=5517991429485");
// $resp->results contém o código de 8 dígitos → exiba pro operador digitar no celular
```

## 5. Receber mensagens e reações (webhook)

### 5.1 Configuração — POR DISPOSITIVO (ideal pra vocês)

Cada device tem webhook próprio (URL, segredo e filtro de eventos):

```php
gowa_call('PUT', "/devices/$deviceId/webhook", [
    'webhook_url'    => 'https://multilife.onsolutionsbrasil.com.br/gowa_webhook.php',
    'webhook_secret' => getenv('GOWA_WEBHOOK_SECRET'), // gere um segredo forte
    'webhook_events' => ['message', 'message.reaction', 'message.ack', 'device.logged_out'],
]);
// consultas: gowa_call('GET', "/devices/$deviceId/webhook")
```

> Alternativa global (não usar em paralelo com a por-device): env `WHATSAPP_WEBHOOK` + `WHATSAPP_WEBHOOK_EVENTS` + `WHATSAPP_WEBHOOK_SECRET` no compose. Para o multilife, **use a por-device**.

### 5.2 Eventos que interessam ao multilife

| Evento | Uso no CRM |
|---|---|
| `message` | texto/mídia recebidos (grupos e 1:1) |
| **`message.reaction`** | **reação — evento NATIVO e separado** (na Evolution vinha embutida no upsert). Traz `reacted_message_id` direto — o casamento com a captação fica trivial |
| `message.ack` | receipt de entrega/leitura (`sent`/`delivered`/`read`) |
| `message.revoked` | mensagem apagada |
| `device.logged_out` | **o WhatsApp deslogou o número** → dispare alerta/QR no painel |
| `device.temporary_ban` | número banido temporariamente → alerta humano |
| `group.participants`, `group.joined` | entrada/saída de membros nos grupos de captação |

### 5.3 Estrutura do payload (schema oficial — verificado)

Todas as chamadas seguem o mesmo envelope:

```json
{
  "event": "message.reaction",
  "device_id": "5517991429485@s.whatsapp.net",
  "session_id": "org_2",
  "payload": { ... }
}
```

**Mensagem de texto (`event: message`):**

```json
{
  "event": "message",
  "device_id": "5517991429485@s.whatsapp.net",
  "payload": {
    "id": "3EB0C127D7BACC83D6A1",
    "chat_id": "120363012345678901@g.us",
    "from": "5517996344641@s.whatsapp.net",
    "from_lid": "251556368777322@lid",
    "sender_display_name": "Maria Souza",
    "from_name": "Maria",
    "timestamp": "2026-11-27T10:30:00Z",
    "is_from_me": false,
    "body": "Tenho interesse na CAP20743"
  }
}
```

- `chat_id` → JID do chat (`@s.whatsapp.net` = 1:1, `@g.us` = grupo);
- `from` → JID de quem enviou (em grupo: o participante);
- `is_from_me` → mensagem enviada pelo próprio número (as captações disparadas voltam com `true` — filtre se quiser só entrada);
- respostas trazem `replied_to_id` + `quoted_body`;
- mídias chegam como `message` com campos do tipo (imagem/áudio/etc. — ver `docs/webhook-payload.md`).

**Reação (`event: message.reaction`) — a peça que faltava na Evolution:**

```json
{
  "event": "message.reaction",
  "device_id": "5517991429485@s.whatsapp.net",
  "payload": {
    "id": "88760C69D1F35FEB239102699AE9XXXX",
    "chat_id": "120363012345678901@g.us",
    "from": "5517996344641@s.whatsapp.net",
    "sender_display_name": "Maria Souza",
    "timestamp": "2026-11-27T10:40:00Z",
    "is_from_me": false,
    "reaction": "👍",
    "reacted_message_id": "3EB0C127D7BACC83D6A1"
  }
}
```

**`reacted_message_id` é o ID da mensagem reagida** → cruze com o ID salvo no envio da captação (seção 6) e o lead está identificado: `from` (número) + `reaction` + captação. Reação removida: `reaction` vem como string vazia.

### 5.4 Segurança do webhook (HMAC — implementar no PHP)

Todo POST do GOWA assina o corpo com HMAC-SHA256 no header **`X-Hub-Signature-256: sha256=<hex>`**, usando o `webhook_secret` configurado no device:

```php
function gowa_verify_webhook(string $rawBody, string $signatureHeader, string $secret): bool {
    $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
    return hash_equals($expected, $signatureHeader);
}

// no gowa_webhook.php (use php://input CRU — a assinatura é sobre o body original):
$raw  = file_get_contents('php://input');
$sig  = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
if (!gowa_verify_webhook($raw, $sig, getenv('GOWA_WEBHOOK_SECRET'))) { http_response_code(401); exit; }
$event = json_decode($raw);
```

**Importante**: o `chat_webhook.php` atual NÃO serve — o schema é diferente do da Evolution. Crie um **`gowa_webhook.php`** novo (e registre no device via `/devices/{id}/webhook`).

### 5.5 Adaptador — reaproveitando a lógica interna de vocês

O mapa mental Evolution → GOWA pra portar o handler:

| Conceito | Evolution | GOWA |
|---|---|---|
| Instância/número | `instance` | `device_id` (header) / `payload.device_id` |
| Chave da mensagem | `data.key.id` + `data.key.remoteJid` | `payload.id` + `payload.chat_id` |
| Remetente | `data.key.participant` / `data.key.fromMe` | `payload.from` / `payload.is_from_me` |
| Texto | `data.message.conversation` | `payload.body` |
| Reação | embutida em `messages.upsert` (`messageType=reactionMessage`) | **evento próprio `message.reaction`** |
| ID da msg reagida | `data.message.reactionMessage.key.id` | `payload.reacted_message_id` |
| Timestamp | epoch (`messageTimestamp`) | RFC3339 (`payload.timestamp`) |
| Evento de envio | `SEND_MESSAGE` | retorno do POST /send + `message.ack` |

```php
// gowa_webhook.php — esqueleto
switch ($event->event) {
    case 'message':
        if ($event->payload->is_from_me) break;                  // eco das captações enviadas
        $numero = explode('@', $event->payload->from)[0];
        $texto   = $event->payload->body ?? '';
        $chatId  = $event->payload->chat_id;                      // @g.us = grupo, @s.whatsapp.net = pv
        // ... sua lógica atual de mensagens
        break;

    case 'message.reaction':
        $numero        = explode('@', $event->payload->from)[0];
        $emoji         = $event->payload->reaction;               // '' = removida
        $msgReagidaId  = $event->payload->reacted_message_id;    // casa com a captação salva
        // ... sua lógica atual de reações (a mesma de hoje, com os campos acima)
        break;

    case 'message.ack':
        // payload: message_id + status (sent/delivered/read) — atualiza o CRM
        break;

    case 'device.logged_out':
    case 'device.temporary_ban':
        // alerta + exibir QR/pairing code no painel
        break;
}
```

## 6. Enviar mensagens (disparo de captação)

```php
// texto simples — ID do device + basic auth
$resp = gowa_call('POST', '/send/message', [
    'phone'    => '5517996344641',        // ou JID de grupo: '120363...@g.us'
    'message' => '[CAPTAÇÃO #20743] ...texto... https://wa.me/5517991429485?text=Interesse%20CAP20743',
    // 'reply_message_id' => 'ID opcional pra responder'
], $deviceId);

$msgId = $resp->results->id ?? null;  // GUARDE: é este ID que volta no reacted_message_id da reação
```

Outros envios disponíveis (mesmo padrão): `/send/image` (imagem+caption), `/send/audio`, `/send/video`, `/send/file`, `/send/link` (prévia de link), `/send/contact`, `/send/location`, `/send/poll`, `/send/presence` (digitando...), e agendamentos em `/send/schedules`.

**Dedup por `payload.id`** também aqui (o WhatsApp às vezes re-entrega; a regra é a mesma que recomendamos na Evolution).

### Grupos (fluxo de captação completo no GOWA)

| Passo | Chamada |
|---|---|
| Criar grupo com membros | `POST /group` body `{"name": "Captação 20743 - Fisioterapia RJ", "participants": ["5517996344641", ...]}` |
| Adicionar mais participantes | `POST /group/participants` body `{"group_id": "<jid@g.us>", "participants": [...]}` |
| Listar membros | `GET /group/participants?group_id=<jid@g.us>` |
| Enviar captação no grupo | `POST /send/message` com `phone = <jid@g.us>` (retorna o `id` da mensagem) |
| Reação chegando | webhook `message.reaction` → `reacted_message_id` = o `id` salvo acima |

O GOWA também tem `/group/join-with-link`, `/group/participant-requests/approve` (pedidos de entrada), `/group/leave` etc. — ver OpenAPI seção `group`.

## 7. Monitoração e o piloto de 72h

1. **Badge de status real no painel**: polling `GET /devices` (1x/min) → `state` por device;
2. **Termômetro de recepção**: no `gowa_webhook.php`, registre em tabela/CSV `evento, device, timestamp` a cada `message`/`message.reaction` recebido — o mesmo `inboundSilentMinutes` que usamos no watchdog da Evolution; se `device_id` ficar >30 min sem evento de entrada com `state=connected`, é o mesmo sintoma de zumbi;
3. **Critério do piloto** (número de teste, 5517991429485): 72h recebendo mensagens + reações sem emudecer = GOWA aprovado pra migração dos demais números;
4. `device.logged_out`/`device.temporary_ban` → alerta imediato no painel.

**Antes de parear**: faça logout do número de teste na Evolution (a sessão corrompida dela não pode influenciar o teste).

## 8. Operação (na Eveo — para a infra)

| Ação | Comando |
|---|---|
| Logs | `cd /root/gowa && docker compose logs --since=30m -f gowa` |
| Restart (mantém sessão) | `docker compose restart gowa` |
| Estado | `docker compose ps` / `curl -u admin:... http://127.0.0.1:8084/health` |
| Credenciais | `/root/gowa/.env` (senha basic auth) |
| ⚠️ NUNCA | `docker compose down -v` (apaga as sessões = todos os números desconectam) |

- Volume `sessions` = credenciais dos números → **backup = credencial**;
- Bind atual: `0.0.0.0:8084` aberto (ufw allow 8084), basic auth como barreira; plano futuro: proxy HTTPS com subdomínio + restrição por IP (troca de URL transparente pro PHP);
- O GOWA não tem auto-logout de zumbi — e não deve precisar: esse é exatamente o teste.

## 9. Diferenças e vantagens vs. Evolution (resumo pra decisão)

| Aspecto | Evolution (atual) | GOWA |
|---|---|---|
| Lib WhatsApp | Baileys (JS) | Whatsmeow (Go) |
| Reação | embutida no `messages.upsert` | **evento nativo `message.reaction`** com `reacted_message_id` |
| Multi-conta | instância por número, apikey cada | devices numa API, basic auth + `X-Device-Id` |
| Webhook | por instância, sem assinatura | **por device + HMAC SHA256** |
| Pareamento remoto | QR no manager | **pairing code por API** (operador digita, sem câmera) |
| Eventos de conta | connection.update | `device.logged_out`, `device.temporary_ban` (alertas claros) |
| Webhook trava recepção? | já corrigido com patch | por design nunca afetou (Go, desacoplado) |

## 10. Fontes

- [Repositório oficial](https://github.com/aldinokemal/go-whatsapp-web-multidevice) · [Webhook payload docs](https://github.com/aldinokemal/go-whatsapp-web-multidevice/blob/main/docs/webhook-payload.md) · OpenAPI `docs/openapi.yaml` (base deste guia)
- Instância verificada ao vivo na Eveo: criação de device, basic auth (401 sem credencial), `/health OK`.
