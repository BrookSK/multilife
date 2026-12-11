-- Migration: segurança do número na extensão do WhatsApp (ritmo, tetos, freio, números tratados)
-- Data: 2026-12-10
-- O sistema também cria tudo sozinho (app/wa_extension_safety.php -> wa_ext_safety_ensure_schema()).
-- ADD COLUMN IF NOT EXISTS é sintaxe do MariaDB (servidor).

ALTER TABLE wa_extension_devices
  ADD COLUMN IF NOT EXISTS next_task_at DATETIME NULL COMMENT 'próxima captação só depois disto (intervalo sorteado)',
  ADD COLUMN IF NOT EXISTS limit_until DATETIME NULL COMMENT 'teto local da extensão (limit_reached)',
  ADD COLUMN IF NOT EXISTS suspended_at DATETIME NULL COMMENT 'parado por aviso de limite do WhatsApp (liberação manual)',
  ADD COLUMN IF NOT EXISTS suspended_until DATETIME NULL,
  ADD COLUMN IF NOT EXISTS suspended_reason VARCHAR(255) NULL,
  ADD COLUMN IF NOT EXISTS warmup_started_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS ext_paused TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS ext_paused_until VARCHAR(40) NULL,
  ADD COLUMN IF NOT EXISTS ext_counters VARCHAR(500) NULL;

ALTER TABLE wa_extension_tasks
  ADD COLUMN IF NOT EXISTS not_before DATETIME NULL,
  ADD COLUMN IF NOT EXISTS pool MEDIUMTEXT NULL COMMENT 'todos os profissionais do card (a entrega leva só quem falta)',
  ADD COLUMN IF NOT EXISTS new_group TINYINT(1) NULL,
  ADD COLUMN IF NOT EXISTS adds_count INT NULL,
  ADD COLUMN IF NOT EXISTS invites_count INT NULL,
  ADD COLUMN IF NOT EXISTS lookups INT NULL COMMENT 'consultas da extensão ao WhatsApp nesta tarefa',
  ADD COLUMN IF NOT EXISTS wa_error_code VARCHAR(60) NULL;

CREATE TABLE IF NOT EXISTS wa_extension_contacts (
  phone VARCHAR(20) NOT NULL,
  wid VARCHAR(60) NULL COMMENT 'id que funcionou no WhatsApp (resolved_ids)',
  wid_source VARCHAR(40) NULL,
  wid_at DATETIME NULL,
  last_invite_at DATETIME NULL,
  last_invite_by VARCHAR(20) NULL,
  no_whatsapp_at DATETIME NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS wa_extension_group_members (
  group_id BIGINT UNSIGNED NOT NULL,
  phone VARCHAR(20) NOT NULL,
  status VARCHAR(20) NOT NULL COMMENT 'in_group | fora | convidado | sem_whatsapp',
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (group_id, phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
