-- Migration: pausa sorteada entre tarefas do mesmo número (extensão do WhatsApp 0.7.1)
-- Data: 2026-12-10
-- O sistema também cria tudo sozinho (app/wa_extension_safety.php -> wa_ext_safety_ensure_schema()).
-- ADD COLUMN IF NOT EXISTS é sintaxe do MariaDB (servidor).

ALTER TABLE wa_extension_devices
  ADD COLUMN IF NOT EXISTS task_gap_until DATETIME NULL COMMENT 'próxima tarefa do número só depois disto (pausa sorteada após cada task_result)',
  ADD COLUMN IF NOT EXISTS ext_next_task_at DATETIME NULL COMMENT 'next_task_at informado pela extensão no claim (vale o maior)',
  ADD COLUMN IF NOT EXISTS recent_gaps VARCHAR(100) NULL COMMENT 'últimas pausas sorteadas (s), para não repetir';
