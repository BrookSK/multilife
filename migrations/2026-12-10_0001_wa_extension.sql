-- Migration: extensão do WhatsApp (Chrome, WhatsApp Web) na captação em grupo
-- Data: 2026-12-10
-- O sistema também cria tudo sozinho (app/wa_extension.php -> wa_ext_ensure_schema()).
-- ADD COLUMN IF NOT EXISTS é sintaxe do MariaDB (servidor).

CREATE TABLE IF NOT EXISTS wa_extension_tasks (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  task_id VARCHAR(64) NOT NULL,
  type VARCHAR(20) NOT NULL COMMENT 'captacao | mensagem_grupo',
  purpose VARCHAR(30) NULL COMMENT 'finalizacao',
  card_id BIGINT UNSIGNED NULL,
  sub_request_id BIGINT UNSIGNED NULL,
  run_id BIGINT UNSIGNED NULL COMMENT 'demand_dispatch_runs (popup da captação)',
  dispatch_log_id BIGINT UNSIGNED NULL,
  group_id BIGINT UNSIGNED NULL,
  user_id INT UNSIGNED NULL,
  cap_code VARCHAR(64) NULL,
  sender_phone VARCHAR(20) NULL COMMENT 'número que deve executar (NULL = qualquer extensão)',
  payload MEDIUMTEXT NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'pendente' COMMENT 'pendente, entregue, recebida, executando, concluida, falhou, expirada',
  phase VARCHAR(40) NULL,
  claimed_by_phone VARCHAR(20) NULL,
  claimed_at DATETIME NULL,
  received_at DATETIME NULL,
  finished_at DATETIME NULL,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  result MEDIUMTEXT NULL,
  error_code VARCHAR(40) NULL,
  error VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_wa_ext_task_id (task_id),
  KEY idx_wa_ext_task_status (status, sender_phone),
  KEY idx_wa_ext_task_card (card_id),
  KEY idx_wa_ext_task_run (run_id),
  KEY idx_wa_ext_task_log (dispatch_log_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS wa_extension_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  event_id VARCHAR(191) NOT NULL,
  type VARCHAR(40) NOT NULL,
  phone VARCHAR(20) NULL,
  task_id VARCHAR(64) NULL,
  payload MEDIUMTEXT NOT NULL,
  received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_at DATETIME NULL,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  error VARCHAR(500) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_wa_ext_event_id (event_id),
  KEY idx_wa_ext_event_pending (processed_at, attempts),
  KEY idx_wa_ext_event_task (task_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS wa_extension_devices (
  phone VARCHAR(20) NOT NULL,
  last_claim_at DATETIME NULL,
  last_event_at DATETIME NULL,
  wa_ready TINYINT(1) NOT NULL DEFAULT 0,
  version VARCHAR(20) NULL,
  ip VARCHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS wa_extension_reaction_state (
  msg_key VARCHAR(191) NOT NULL,
  person VARCHAR(100) NOT NULL,
  updated_ms BIGINT NOT NULL DEFAULT 0,
  removed TINYINT(1) NOT NULL DEFAULT 0,
  emoji VARCHAR(20) NULL,
  PRIMARY KEY (msg_key, person)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE whatsapp_groups
  ADD COLUMN IF NOT EXISTS via VARCHAR(20) NULL COMMENT 'extensao = grupo da extensão do WhatsApp',
  ADD COLUMN IF NOT EXISTS ext_group_ref VARCHAR(40) NULL COMMENT 'ID do grupo na extensão (GRP-...)',
  ADD COLUMN IF NOT EXISTS owner_phone VARCHAR(20) NULL COMMENT 'número que criou o grupo';

ALTER TABLE demand_dispatch_logs
  ADD COLUMN IF NOT EXISTS via VARCHAR(20) NULL COMMENT 'extensao = enviado pela extensão do WhatsApp',
  ADD COLUMN IF NOT EXISTS sender_phone VARCHAR(20) NULL,
  ADD COLUMN IF NOT EXISTS ext_msg_serialized VARCHAR(255) NULL COMMENT 'id da mensagem como a extensão manda',
  ADD COLUMN IF NOT EXISTS ext_ack TINYINT NULL,
  ADD COLUMN IF NOT EXISTS ext_ack_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS ext_members TEXT NULL COMMENT 'quem entrou, quem não entrou, convites';

INSERT INTO admin_settings (setting_key, setting_value) VALUES ('captacao.groups_via', 'gowa')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
