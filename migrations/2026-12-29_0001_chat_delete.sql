-- Migration: apagar mensagem no Chat ao Vivo (para mim / para todos)
-- Data: 2026-12-29
-- O sistema também cria a tabela sozinho (app/chat_delete.php -> chat_delete_ensure_table()).

CREATE TABLE IF NOT EXISTS chat_deleted_messages (
  message_id BIGINT UNSIGNED NOT NULL COMMENT 'chat_messages.id',
  remote_jid VARCHAR(100) NOT NULL,
  external_message_id VARCHAR(255) NULL,
  scope VARCHAR(5) NOT NULL COMMENT 'all = para todos, me = para mim',
  original LONGTEXT NULL COMMENT 'linha original de chat_messages (JSON)',
  deleted_by_user_id INT UNSIGNED NULL,
  deleted_at INT UNSIGNED NOT NULL COMMENT 'unix',
  PRIMARY KEY (message_id),
  INDEX idx_jid_deleted (remote_jid, deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
