-- Migration: extensão do WhatsApp 0.7.0 (heartbeat, pausa entre tarefas, tentativas, adiamento, uso real)
-- Data: 2026-12-10
-- O sistema também cria tudo sozinho (app/wa_extension_safety.php -> wa_ext_safety_ensure_schema()).
-- ADD COLUMN IF NOT EXISTS é sintaxe do MariaDB (servidor).

ALTER TABLE wa_extension_devices
  ADD COLUMN IF NOT EXISTS ext_reason VARCHAR(30) NULL COMMENT 'motivo informado pela extensão no claim (cooldown, paused, cap_reached...)',
  ADD COLUMN IF NOT EXISTS ext_until VARCHAR(40) NULL,
  ADD COLUMN IF NOT EXISTS ext_next_create_at DATETIME NULL COMMENT 'a partir de quando a extensão aceita criar outro grupo',
  ADD COLUMN IF NOT EXISTS ext_heartbeat_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS last_result_at DATETIME NULL COMMENT 'último task_result do número (pausa entre tarefas)';

ALTER TABLE wa_extension_tasks
  ADD COLUMN IF NOT EXISTS result_attempt INT NULL COMMENT 'maior attempt de resultado já aplicado',
  ADD COLUMN IF NOT EXISTS postponed_reason VARCHAR(255) NULL COMMENT 'adiada (retry_later): motivo',
  ADD COLUMN IF NOT EXISTS postponed_count INT NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS group_created_at DATETIME NULL COMMENT 'grupo criado por esta tarefa (conta uma vez)';

CREATE TABLE IF NOT EXISTS wa_extension_usage (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  phone VARCHAR(20) NOT NULL,
  kind VARCHAR(10) NOT NULL COMMENT 'group | add | invite',
  qty INT NOT NULL DEFAULT 1,
  task_id VARCHAR(64) NULL,
  at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_wa_ext_usage_phone (phone, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
