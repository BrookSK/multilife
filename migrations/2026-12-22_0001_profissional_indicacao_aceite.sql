-- Migration: quem indicou o profissional e aceite de entrar no grupo de captação
-- Data: 2026-12-22
-- O sistema também cria as colunas sozinho ao salvar um profissional (professional_quick_create_post.php, users_edit.php).
-- ADD COLUMN IF NOT EXISTS é sintaxe do MariaDB (servidor).

ALTER TABLE users ADD COLUMN IF NOT EXISTS referred_by VARCHAR(160) NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS group_opt_in_at DATETIME NULL;
