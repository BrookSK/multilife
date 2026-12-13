-- =============================================================================
-- PROFISSIONAIS DE TESTE EM NOVOS LOCAIS (para a captação criar grupos novos)
-- Gerado em 2026-12-13. Rodar no phpMyAdmin (aba SQL) do banco certo.
--
-- Pega cada PESSOA de teste (telefone distinto com is_test_professional = 1) e cria
-- 1 cadastro dela para cada especialidade x local abaixo, se ainda não existir:
--   Especialidades: Fisioterapia, Fonoaudiologia, Enfermagem, Técnico de Enfermagem,
--                   Nutrição, Psicologia, Terapia Ocupacional
--   Locais: Rio de Janeiro/RJ (Centro, Zona Norte, Zona Sul, Zona Oeste)
--           São Paulo/SP (Centro, Zona Norte, Zona Sul, Zona Leste, Zona Oeste)
--           Niterói/RJ, Campinas/SP, Santos/SP (sem zona)
-- Todos ativos, perfil profissional, profissional de teste. Senha: Teste@2026.
-- E-mail: teste.<telefone>.<esp>.<local>@teste.multilife.local
-- Pode rodar de novo: não duplica (pula o que já existe).
--
-- Depois: na Captação automática, "Alternar" passa a achar esses locais sem grupo.
-- =============================================================================

-- 1) ANTES: quem são os profissionais de teste hoje (1 linha por pessoa)
SELECT u.phone AS telefone, MAX(u.name) AS nome, COUNT(*) AS cadastros,
       GROUP_CONCAT(DISTINCT CONCAT(u.specialty, ' - ', COALESCE(u.city, '?'), '/', COALESCE(u.state, '?'),
                    IF(COALESCE(u.zone, '') <> '', CONCAT(' - ', u.zone), ''))
                    ORDER BY u.city, u.specialty, u.zone SEPARATOR ' | ') AS onde
FROM users u
WHERE u.is_test_professional = 1 AND u.status = 'active' AND u.phone IS NOT NULL AND u.phone <> ''
GROUP BY u.phone
ORDER BY nome;

-- 2) Cria os cadastros
DROP TABLE IF EXISTS zz_dup_people, zz_dup_specs, zz_dup_places;
CREATE TABLE zz_dup_people (phone VARCHAR(30), name VARCHAR(120));
CREATE TABLE zz_dup_specs (specialty VARCHAR(120), spec_slug VARCHAR(20));
CREATE TABLE zz_dup_places (city VARCHAR(120), state CHAR(2), zone VARCHAR(40), place_slug VARCHAR(20), neighborhood VARCHAR(120));

INSERT INTO zz_dup_people (phone, name)
SELECT u.phone, MAX(u.name)
FROM users u
WHERE u.is_test_professional = 1 AND u.status = 'active' AND u.phone IS NOT NULL AND u.phone <> ''
GROUP BY u.phone;

INSERT INTO zz_dup_specs (specialty, spec_slug) VALUES
  ('Fisioterapia', 'fisio'), ('Fonoaudiologia', 'fono'), ('Enfermagem', 'enf'),
  ('Técnico de Enfermagem', 'tecenf'), ('Nutrição', 'nutri'), ('Psicologia', 'psico'),
  ('Terapia Ocupacional', 'to');

INSERT INTO zz_dup_places (city, state, zone, place_slug, neighborhood) VALUES
  ('Rio de Janeiro', 'RJ', 'Centro',     'rj.centro', 'Centro'),
  ('Rio de Janeiro', 'RJ', 'Zona Norte', 'rj.zn',     'Tijuca'),
  ('Rio de Janeiro', 'RJ', 'Zona Sul',   'rj.zs',     'Botafogo'),
  ('Rio de Janeiro', 'RJ', 'Zona Oeste', 'rj.zo',     'Barra da Tijuca'),
  ('São Paulo',      'SP', 'Centro',     'sp.centro', 'Bela Vista'),
  ('São Paulo',      'SP', 'Zona Norte', 'sp.zn',     'Santana'),
  ('São Paulo',      'SP', 'Zona Sul',   'sp.zs',     'Vila Mariana'),
  ('São Paulo',      'SP', 'Zona Leste', 'sp.zl',     'Tatuapé'),
  ('São Paulo',      'SP', 'Zona Oeste', 'sp.zo',     'Pinheiros'),
  ('Niterói',        'RJ', NULL,         'niteroi',   'Icaraí'),
  ('Campinas',       'SP', NULL,         'campinas',  'Cambuí'),
  ('Santos',         'SP', NULL,         'santos',    'Gonzaga');

INSERT INTO users (name, email, phone, password_hash, status, specialty, city, state, neighborhood, zone,
                   is_test_professional, professional_type, is_pre_registration)
SELECT p.name,
       CONCAT('teste.', p.phone, '.', s.spec_slug, '.', l.place_slug, '@teste.multilife.local'),
       p.phone, '$2y$10$q5mGL1tBdqaoS3bW16DHnO0X/DnmfRkzfqwYMizvR/E5y299FAbni', 'active',
       s.specialty, l.city, l.state, l.neighborhood, l.zone, 1, 'new', 0
FROM zz_dup_people p
CROSS JOIN zz_dup_specs s
CROSS JOIN zz_dup_places l
WHERE NOT EXISTS (
        SELECT 1 FROM users u
        WHERE u.phone = p.phone AND u.specialty = s.specialty AND u.city = l.city AND u.state = l.state
          AND u.zone <=> l.zone AND u.status = 'active')
  AND NOT EXISTS (
        SELECT 1 FROM users u2
        WHERE u2.email = CONCAT('teste.', p.phone, '.', s.spec_slug, '.', l.place_slug, '@teste.multilife.local'));

-- Perfil "profissional" para os novos
INSERT INTO user_roles (user_id, role_id)
SELECT u.id, r.id
FROM users u
INNER JOIN roles r ON r.slug = 'profissional'
WHERE u.email LIKE 'teste.%@teste.multilife.local'
  AND NOT EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id = u.id AND ur.role_id = r.id);

DROP TABLE IF EXISTS zz_dup_people, zz_dup_specs, zz_dup_places;

-- 3) DEPOIS: profissionais de teste por local/especialidade e se já tem grupo da extensão
SELECT u.city AS cidade, u.state AS uf, COALESCE(u.zone, '-') AS zona, u.specialty AS especialidade,
       COUNT(DISTINCT u.phone) AS pessoas,
       IF(EXISTS (SELECT 1 FROM whatsapp_groups g
                  WHERE g.via = 'extensao' AND g.status = 'active' AND g.city = u.city AND g.state = u.state
                    AND g.zone <=> u.zone AND g.specialty = u.specialty), 'já tem', 'SEM GRUPO') AS grupo
FROM users u
WHERE u.is_test_professional = 1 AND u.status = 'active'
GROUP BY u.city, u.state, u.zone, u.specialty
ORDER BY grupo DESC, u.city, u.zone, u.specialty;

-- Para desfazer só os cadastros criados por este arquivo:
--   UPDATE users SET status = 'inactive' WHERE email LIKE 'teste.%@teste.multilife.local';
