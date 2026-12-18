-- Migration: encaminhar mensagem no Chat ao Vivo
-- Data: 2026-12-11
-- O sistema também cria a coluna sozinho (app/chat_forward.php -> chat_forward_column()).
-- ADD COLUMN IF NOT EXISTS é sintaxe do MariaDB (servidor).

ALTER TABLE chat_messages
  ADD COLUMN IF NOT EXISTS is_forwarded TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'mensagem encaminhada pelo sistema (mostra "Encaminhada" no chat)';
