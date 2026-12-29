# Configurar o WhatsApp pelo GOWA v9

O GOWA (go-whatsapp-web-multidevice, Go/Whatsmeow) é a quarta opção de integração do WhatsApp, ao lado do Baileys, da Evolution e da API oficial. Ele roda num servidor próprio (Docker). O sistema fala com ele pela API REST com usuário e senha (Basic Auth), e cada número do WhatsApp é um **aparelho** (device) dentro do GOWA.

Nada precisa ser feito em terminal na hospedagem: tudo é configurado pelas telas do sistema.

## 1. Servidor

1. Abra **Configurações → WhatsApp Conexão → Integração** e clique em **Configurar o GOWA v9**, ou abra `/admin_whatsapp_gowa.php`.
2. No passo **1. Servidor do GOWA**, preencha:
   - **Endereço do GOWA**: o mesmo do painel, com a porta (ex.: `http://IP-DO-SERVIDOR:8084`);
   - **Usuário** e **Senha**: os do Basic Auth do GOWA.
3. Clique em **Salvar e testar**. A tela mostra se o GOWA respondeu e quantos aparelhos existem nele.

A senha fica gravada criptografada no banco. Se preferir não guardar no banco, defina no servidor do sistema as variáveis de ambiente `GOWA_URL`, `GOWA_USER`, `GOWA_PASSWORD` e `GOWA_WEBHOOK_SECRET`. Elas têm prioridade sobre a tela, que mostra "vem do ambiente" ao lado do campo.

**Nunca coloque a senha do GOWA em arquivo do repositório.**

## 2. Webhook (mensagens recebidas)

O sistema grava sozinho, em cada aparelho do GOWA, o endereço `https://<sistema>/gowa_webhook.php?inst=<nome do número>`, um segredo e a lista de eventos (mensagem, reação, entrega, apagada, editada, grupos, aparelho desconectado ou bloqueado).

- Todo evento chega assinado (`X-Hub-Signature-256`). Evento com assinatura errada é recusado e aparece em **Eventos do WhatsApp** como `assinatura_invalida`.
- A cada 10 minutos o sistema confere se o webhook de cada número ainda aponta para ele e corrige sozinho.
- Trocou o domínio do sistema? Clique em **Gravar webhook em todos os números**.
- **Trocar o segredo** gera um segredo novo e grava em todos os números de uma vez.

O endereço do sistema vem de **Configurações → Operacional → "App - Base URL pública"**. Se precisar de outro, use "Usar outro endereço para o webhook".

## 3. Conectar os números

**Antes de conectar um número no GOWA, desconecte esse número da Evolution ou do Baileys.** O mesmo número em dois lugares derruba as duas conexões.

No passo **3. Números (aparelhos)**, cada WhatsApp do sistema aparece com a situação dele no GOWA:

- **Criar e conectar (QR) / Conectar (QR Code)**: cria o aparelho no GOWA com o mesmo nome do número (se ainda não existir), grava o webhook e mostra o QR Code. No celular: WhatsApp → Aparelhos conectados → Conectar aparelho. A tela atualiza sozinha quando o número conecta.
- **Código de pareamento**: para conectar sem câmera. Informe o número do celular, gere o código e, no celular, vá em WhatsApp → Aparelhos conectados → Conectar aparelho → **Conectar com número de telefone** e digite o código.
- **Reconectar**: religa a sessão salva no GOWA (sem QR).
- **Desconectar**: encerra a sessão no WhatsApp (para voltar, precisa de QR ou código).
- **Usar outro aparelho que já existe no GOWA**: liga o número do sistema a um aparelho com outro nome (ex.: o aparelho de teste criado direto no painel do GOWA).
- **Novo número**: cria o número no sistema e o aparelho no GOWA.
- **Aparelhos no GOWA fora do sistema → Trazer para o sistema**: cadastra no sistema um aparelho que já existia só no GOWA.

Usuários e apelido de cada número continuam em **Configurações → WhatsApp Conexão → Instâncias**. A tela de QR Code dessa aba e a de **Meu WhatsApp** também funcionam com o GOWA.

## 4. Ativar

Quando o servidor estiver testado e os números conectados, clique em **Usar o GOWA agora** (ou escolha "GOWA v9" em Configurações → WhatsApp Conexão → Integração). Chat ao Vivo, captação, avisos automáticos, grupos e cron passam a sair pelo GOWA.

Use o passo **4. Teste de envio** para mandar uma mensagem e conferir a cópia no Chat ao Vivo.

## Como fica cada parte

- **Chat ao Vivo**: texto, resposta citando mensagem, imagem, vídeo, áudio (o áudio gravado no navegador vira nota de voz), documento, contato, localização, reação, editar e apagar (botão da lixeira ao lado da mensagem):
  - **Apagar para todos**: só mensagem enviada por nós, até cerca de 2 dias e meio depois do envio (prazo do WhatsApp).
  - **Apagar para mim**: some do sistema e do celular daquele WhatsApp; a outra pessoa continua vendo.
  - O conteúdo original fica guardado em `chat_deleted_messages`, com quem apagou e quando.
- **Mensagens recebidas**: o GOWA já baixa a mídia; o sistema copia o arquivo para `uploads/chat_media` depois de responder ao webhook. Mensagem apagada pelo contato fica guardada no sistema (só aparece no log).
- **Captação**: igual ao Baileys, em grupo. A reação do profissional chega como evento próprio do GOWA (`message.reaction`, com o id da mensagem reagida) e registra o interesse na Lista de Espera.
- **Proteções de grupo** (as mesmas do serviço Baileys):
  - no máximo 1 consulta ao WhatsApp por grupo a cada 30 s, e 1 lista de todos os grupos a cada 2 min;
  - quem já está no grupo (pelo número ou pelo LID) e o próprio número nunca são adicionados de novo;
  - se o WhatsApp responder "rate-overlimit", as ações de grupo daquele número param por 10 minutos (as mensagens continuam saindo).
- **Número de celular brasileiro**: antes da primeira mensagem para um número, o sistema confere no WhatsApp qual versão existe (com ou sem o 9) e guarda o resultado por 30 dias.
- **Botões e listas**: o WhatsApp comum não mostra; saem como texto com as opções. Modelos (templates) só existem na API oficial.

## Quedas e diagnóstico

- **Aparelho desconectado pelo WhatsApp** (`device.logged_out`): o número fica como "Desconectado do celular", os administradores recebem aviso no sino e é preciso conectar de novo.
- **Bloqueio temporário** (`device.temporary_ban`): aparece em Eventos do WhatsApp com o motivo e o prazo. O número volta sozinho depois do prazo.
- **Restrição para iniciar conversas** (`device.reachout_timelock`): mensagens para quem nunca conversou com o número falham até o fim do prazo.
- A situação de cada número é conferida no GOWA a cada minuto e aparece em **Eventos do WhatsApp → Agora, por número**.
- O monitor de 72 h e o botão Sincronizar são do serviço Baileys e não se aplicam ao GOWA.

## No servidor do GOWA (equipe de infraestrutura)

- Logs: `docker compose logs --since=30m -f gowa` (na pasta do GOWA).
- Reiniciar mantendo as sessões: `docker compose restart gowa`.
- **Nunca** rode `docker compose down -v`: apaga as sessões e todos os números desconectam.
- O volume de sessões é a credencial dos números: faça backup dele.
- A nota de voz usa o ffmpeg do GOWA. Sem ele, o sistema manda o áudio como áudio comum.
