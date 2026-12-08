-- =============================================================================
-- MAIS 40 CARDS DE TESTE: [TESTE 81] a [TESTE 120] (Recebimento de E-mail, Rio de Janeiro/RJ)
-- Gerado em 2026-12-08. Rodar de uma vez no phpMyAdmin (aba SQL) do banco certo.
--
-- - Só INSERE cards novos. Não apaga nem altera nada que já existe.
-- - 20 cards com uma especialidade ([TESTE 81] a [TESTE 100]) e 20 multidisciplinares
--   ([TESTE 101] a [TESTE 120], 2 a 4 especialidades cada), nas 4 zonas do Rio.
-- - Especialidades com profissional de teste no Rio: Fisioterapia, Fonoaudiologia,
--   Enfermagem, Técnico de Enfermagem, Nutrição e Psicologia.
-- - Nenhum card com Enfermagem / Técnico de Enfermagem na Zona Sul (mesma regra do lote 41-80).
-- - TRAVA: se já existir algum card [TESTE 81] a [TESTE 120], PARA sem inserir nada.
-- - Feito para a Captação automática (Configurações → WhatsApp → Captação automática).
-- =============================================================================

DROP PROCEDURE IF EXISTS zz_cards120_guard;
DELIMITER $$
CREATE PROCEDURE zz_cards120_guard()
BEGIN
  IF EXISTS (SELECT 1 FROM demands WHERE title LIKE '[TESTE %]%' AND CAST(SUBSTRING_INDEX(SUBSTRING(title, 8), ']', 1) AS UNSIGNED) BETWEEN 81 AND 120) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'PARADO: ja existem cards [TESTE 81] a [TESTE 120]. Nada foi inserido.';
  END IF;
END$$
DELIMITER ;
CALL zz_cards120_guard();
DROP PROCEDURE IF EXISTS zz_cards120_guard;

-- [TESTE 81] Abel Albuquerque Figueiredo - Fisioterapia - Centro (Centro)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 81] Fisioterapia - Abel Albuquerque Figueiredo',
  'Abel Albuquerque Figueiredo',
  'Fisioterapia',
  '3x_semana',
  'normal',
  1800.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua do Riachuelo',
  '100',
  'Apto 201',
  'Centro',
  '20230010',
  'Centro',
  'Rua do Riachuelo, 100 - Apto 201 - Centro - Rio de Janeiro/RJ - CEP 20230-010',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 58 anos, pós-AVC isquêmico há 45 dias, hemiparesia à direita, afasia leve, marcha com andador.

Serviços: Fisioterapia 3x por semana.

Dispositivos: nenhum. Convênio Unimed.',
  'Filho acompanha nos atendimentos.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 81]

PAD: Fisioterapia 3x por semana.

POSSÍVEL DATA: 10/12/2026
HORA: 08h00

SOLICITANTE: Mariana Oliveira

NOME DO PACIENTE: Abel Albuquerque Figueiredo

IDADE: 58 anos

CONVÊNIO: Unimed

ENDEREÇO: Rua do Riachuelo, 100 - Apto 201 - Centro - Rio de Janeiro/RJ - CEP 20230-010

TELEFONE: (21) 90000-3000

HD: AVC isquêmico com hemiparesia à direita.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Filho acompanha nos atendimentos.

SERVIÇOS SOLICITADOS:
- Fisioterapia (3x por semana): Fisioterapia motora: fortalecimento, equilíbrio e treino de marcha.

Atenciosamente,
Mariana Oliveira
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Unimed%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Unimed%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 82] Beatriz Barreto Guimarães - Fonoaudiologia - Tijuca (Zona Norte)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 82] Fonoaudiologia - Beatriz Barreto Guimarães',
  'Beatriz Barreto Guimarães',
  'Fonoaudiologia',
  '1x_semana',
  'urgente',
  560.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Conde de Bonfim',
  '137',
  'Casa 2',
  'Tijuca',
  '20520053',
  'Zona Norte',
  'Rua Conde de Bonfim, 137 - Casa 2 - Tijuca - Rio de Janeiro/RJ - CEP 20520-053',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 65 anos, Parkinson há 8 anos, rigidez e bradicinesia, quedas recentes, disfagia leve.

Serviços: Fonoaudiologia 1x por semana.

Dispositivos: nenhum. Convênio Bradesco Saúde.',
  'Mora com a esposa. Casa com escadas.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 82]

PAD: Fonoaudiologia 1x por semana.

POSSÍVEL DATA: 11/12/2026
HORA: 09h30

SOLICITANTE: Fernanda Ribeiro Santos

NOME DO PACIENTE: Beatriz Barreto Guimarães

IDADE: 65 anos

CONVÊNIO: Bradesco Saúde

ENDEREÇO: Rua Conde de Bonfim, 137 - Casa 2 - Tijuca - Rio de Janeiro/RJ - CEP 20520-053

TELEFONE: (21) 90000-3001

HD: Doença de Parkinson em fase moderada.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Mora com a esposa. Casa com escadas.

SERVIÇOS SOLICITADOS:
- Fonoaudiologia (1x por semana): Estimulação da linguagem e da comunicação.

Atenciosamente,
Fernanda Ribeiro Santos
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Bradesco%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Bradesco%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 83] Celso Cardoso Henriques - Nutrição - Botafogo (Zona Sul)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 83] Nutrição - Celso Cardoso Henriques',
  'Celso Cardoso Henriques',
  'Nutrição',
  'quinzenal',
  'normal',
  200.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Voluntários da Pátria',
  '174',
  NULL,
  'Botafogo',
  '22270010',
  'Zona Sul',
  'Rua Voluntários da Pátria, 174 - Botafogo - Rio de Janeiro/RJ - CEP 22270-010',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 72 anos, DPOC grave, O2 domiciliar 2 L/min, dispneia aos pequenos esforços.

Serviços: Nutrição quinzenal.

Dispositivos: Concentrador de O2. Convênio SulAmérica Saúde.',
  'Ex-tabagista. Apartamento térreo.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 83]

PAD: Nutrição quinzenal.

POSSÍVEL DATA: 12/12/2026
HORA: 10h00

SOLICITANTE: Daniela de Assis Silva

NOME DO PACIENTE: Celso Cardoso Henriques

IDADE: 72 anos

CONVÊNIO: SulAmérica Saúde

ENDEREÇO: Rua Voluntários da Pátria, 174 - Botafogo - Rio de Janeiro/RJ - CEP 22270-010

TELEFONE: (21) 90000-3002

HD: DPOC com dependência de oxigênio domiciliar.

DISPOSITIVO: (X) SIM = QUAL? Concentrador de O2  ( ) NÃO

INFORMAÇÕES COMPLEMENTARES: Ex-tabagista. Apartamento térreo.

SERVIÇOS SOLICITADOS:
- Nutrição (quinzenal): Ajuste da dieta e acompanhamento do peso.

Atenciosamente,
Daniela de Assis Silva
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'SulAm%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'SulAm%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 84] Dirce Damasceno Irineu - Técnico de Enfermagem - Barra da Tijuca (Zona Oeste)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 84] Técnico de Enfermagem - Dirce Damasceno Irineu',
  'Dirce Damasceno Irineu',
  'Técnico de Enfermagem',
  '7x_semana',
  'baixa',
  5040.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Avenida das Américas',
  '211',
  'Apto 1003, Bloco B',
  'Barra da Tijuca',
  '22640100',
  'Zona Oeste',
  'Avenida das Américas, 211 - Apto 1003, Bloco B - Barra da Tijuca - Rio de Janeiro/RJ - CEP 22640-100',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 79 anos, pós-operatório de artroplastia total de quadril há 15 dias, carga parcial com andador.

Serviços: Técnico de Enfermagem diariamente.

Dispositivos: nenhum. Convênio Amil.',
  'Precisa de horário pela manhã.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 84]

PAD: Técnico de Enfermagem diariamente.

POSSÍVEL DATA: 13/12/2026
HORA: 13h30

SOLICITANTE: Camila Duarte

NOME DO PACIENTE: Dirce Damasceno Irineu

IDADE: 79 anos

CONVÊNIO: Amil

ENDEREÇO: Avenida das Américas, 211 - Apto 1003, Bloco B - Barra da Tijuca - Rio de Janeiro/RJ - CEP 22640-100

TELEFONE: (21) 90000-3003

HD: Pós-operatório de artroplastia de quadril.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Precisa de horário pela manhã.

SERVIÇOS SOLICITADOS:
- Técnico de Enfermagem (diariamente): Plantão 12h: mudança de decúbito, dieta e cuidados gerais.

Atenciosamente,
Camila Duarte
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Amil%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Amil%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 85] Elias Esteves Junqueira - Nutrição - Catumbi (Centro)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 85] Nutrição - Elias Esteves Junqueira',
  'Elias Esteves Junqueira',
  'Nutrição',
  'quinzenal',
  'normal',
  200.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Frei Caneca',
  '248',
  'Fundos',
  'Catumbi',
  '20211010',
  'Centro',
  'Rua Frei Caneca, 248 - Fundos - Catumbi - Rio de Janeiro/RJ - CEP 20211-010',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 86 anos, sequela de TCE há 6 meses, déficit motor e cognitivo, acamado parcial.

Serviços: Nutrição quinzenal.

Dispositivos: GTT. Convênio Porto Seguro Saúde.',
  'Cama hospitalar já instalada.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 85]

PAD: Nutrição quinzenal.

POSSÍVEL DATA: 14/12/2026
HORA: 14h00

SOLICITANTE: Patrícia Gomes

NOME DO PACIENTE: Elias Esteves Junqueira

IDADE: 86 anos

CONVÊNIO: Porto Seguro Saúde

ENDEREÇO: Rua Frei Caneca, 248 - Fundos - Catumbi - Rio de Janeiro/RJ - CEP 20211-010

TELEFONE: (21) 90000-3004

HD: Sequela de traumatismo cranioencefálico.

DISPOSITIVO: (X) SIM = QUAL? GTT  ( ) NÃO

INFORMAÇÕES COMPLEMENTARES: Cama hospitalar já instalada.

SERVIÇOS SOLICITADOS:
- Nutrição (quinzenal): Ajuste da dieta e acompanhamento do peso.

Atenciosamente,
Patrícia Gomes
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Porto%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Porto%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 86] Flávia Figueiredo Lacerda - Psicologia - Méier (Zona Norte)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 86] Psicologia - Flávia Figueiredo Lacerda',
  'Flávia Figueiredo Lacerda',
  'Psicologia',
  '1x_semana',
  'urgente',
  520.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Dias da Cruz',
  '285',
  'Apto 201',
  'Méier',
  '20720011',
  'Zona Norte',
  'Rua Dias da Cruz, 285 - Apto 201 - Méier - Rio de Janeiro/RJ - CEP 20720-011',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 60 anos, diabetes tipo 2 descompensado, úlcera plantar em cicatrização, insulinodependente.

Serviços: Psicologia 1x por semana.

Dispositivos: nenhum. Convênio Prevent Senior.',
  'Família pede orientação sobre alimentação.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 86]

PAD: Psicologia 1x por semana.

POSSÍVEL DATA: 15/12/2026
HORA: 15h30

SOLICITANTE: Juliana Prado

NOME DO PACIENTE: Flávia Figueiredo Lacerda

IDADE: 60 anos

CONVÊNIO: Prevent Senior

ENDEREÇO: Rua Dias da Cruz, 285 - Apto 201 - Méier - Rio de Janeiro/RJ - CEP 20720-011

TELEFONE: (21) 90000-3005

HD: Diabetes com lesão de pé diabético.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Família pede orientação sobre alimentação.

SERVIÇOS SOLICITADOS:
- Psicologia (1x por semana): Estimulação cognitiva e orientação familiar.

Atenciosamente,
Juliana Prado
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Prevent%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Prevent%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 87] Gustavo Guimarães Macedo - Nutrição - Ipanema (Zona Sul)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 87] Nutrição - Gustavo Guimarães Macedo',
  'Gustavo Guimarães Macedo',
  'Nutrição',
  'quinzenal',
  'normal',
  200.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Visconde de Pirajá',
  '322',
  'Casa 2',
  'Ipanema',
  '22410002',
  'Zona Sul',
  'Rua Visconde de Pirajá, 322 - Casa 2 - Ipanema - Rio de Janeiro/RJ - CEP 22410-002',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 67 anos, ELA com 2 anos de evolução, fraqueza nos quatro membros, BiPAP noturno.

Serviços: Nutrição quinzenal.

Dispositivos: BiPAP noturno. Convênio NotreDame Intermédica.',
  'Troca de prestador. Família muito presente.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 87]

PAD: Nutrição quinzenal.

POSSÍVEL DATA: 16/12/2026
HORA: 16h00

SOLICITANTE: Mariana Oliveira

NOME DO PACIENTE: Gustavo Guimarães Macedo

IDADE: 67 anos

CONVÊNIO: NotreDame Intermédica

ENDEREÇO: Rua Visconde de Pirajá, 322 - Casa 2 - Ipanema - Rio de Janeiro/RJ - CEP 22410-002

TELEFONE: (21) 90000-3006

HD: Esclerose lateral amiotrófica (ELA).

DISPOSITIVO: (X) SIM = QUAL? BiPAP noturno  ( ) NÃO

INFORMAÇÕES COMPLEMENTARES: Troca de prestador. Família muito presente.

SERVIÇOS SOLICITADOS:
- Nutrição (quinzenal): Ajuste da dieta e acompanhamento do peso.

Atenciosamente,
Mariana Oliveira
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Notre%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Notre%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 88] Heloísa Henriques Nogueira - Fonoaudiologia - Freguesia de Jacarepaguá (Zona Oeste)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 88] Fonoaudiologia - Heloísa Henriques Nogueira',
  'Heloísa Henriques Nogueira',
  'Fonoaudiologia',
  '1x_semana',
  'baixa',
  560.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Estrada dos Três Rios',
  '359',
  NULL,
  'Freguesia de Jacarepaguá',
  '22745005',
  'Zona Oeste',
  'Estrada dos Três Rios, 359 - Freguesia de Jacarepaguá - Rio de Janeiro/RJ - CEP 22745-005',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 74 anos, Alzheimer moderado, desorientação, agitação ao entardecer, deambula com supervisão.

Serviços: Fonoaudiologia 1x por semana.

Dispositivos: nenhum. Convênio Hapvida.',
  'Família pede profissional com experiência em demência.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 88]

PAD: Fonoaudiologia 1x por semana.

POSSÍVEL DATA: 17/12/2026
HORA: 08h00

SOLICITANTE: Fernanda Ribeiro Santos

NOME DO PACIENTE: Heloísa Henriques Nogueira

IDADE: 74 anos

CONVÊNIO: Hapvida

ENDEREÇO: Estrada dos Três Rios, 359 - Freguesia de Jacarepaguá - Rio de Janeiro/RJ - CEP 22745-005

TELEFONE: (21) 90000-3007

HD: Doença de Alzheimer em fase moderada.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Família pede profissional com experiência em demência.

SERVIÇOS SOLICITADOS:
- Fonoaudiologia (1x por semana): Estimulação da linguagem e da comunicação.

Atenciosamente,
Fernanda Ribeiro Santos
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Hapvida%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Hapvida%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 89] Ivan Irineu Oliveira - Enfermagem - Centro (Centro)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 89] Enfermagem - Ivan Irineu Oliveira',
  'Ivan Irineu Oliveira',
  'Enfermagem',
  '1x_semana',
  'normal',
  360.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua do Senado',
  '396',
  'Apto 1003, Bloco B',
  'Centro',
  '20231000',
  'Centro',
  'Rua do Senado, 396 - Apto 1003, Bloco B - Centro - Rio de Janeiro/RJ - CEP 20231-000',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 81 anos, pós-AVC isquêmico há 45 dias, hemiparesia à direita, afasia leve, marcha com andador.

Serviços: Enfermagem 1x por semana.

Dispositivos: nenhum. Convênio Unimed.',
  'Filho acompanha nos atendimentos.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 89]

PAD: Enfermagem 1x por semana.

POSSÍVEL DATA: 18/12/2026
HORA: 09h30

SOLICITANTE: Daniela de Assis Silva

NOME DO PACIENTE: Ivan Irineu Oliveira

IDADE: 81 anos

CONVÊNIO: Unimed

ENDEREÇO: Rua do Senado, 396 - Apto 1003, Bloco B - Centro - Rio de Janeiro/RJ - CEP 20231-000

TELEFONE: (21) 90000-3008

HD: AVC isquêmico com hemiparesia à direita.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Filho acompanha nos atendimentos.

SERVIÇOS SOLICITADOS:
- Enfermagem (1x por semana): Curativo, avaliação clínica e orientação à família.

Atenciosamente,
Daniela de Assis Silva
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Unimed%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Unimed%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 90] Jandira Junqueira Albuquerque - Técnico de Enfermagem - Andaraí (Zona Norte)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 90] Técnico de Enfermagem - Jandira Junqueira Albuquerque',
  'Jandira Junqueira Albuquerque',
  'Técnico de Enfermagem',
  '7x_semana',
  'urgente',
  5040.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Uruguai',
  '433',
  'Fundos',
  'Andaraí',
  '20510054',
  'Zona Norte',
  'Rua Uruguai, 433 - Fundos - Andaraí - Rio de Janeiro/RJ - CEP 20510-054',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 88 anos, Parkinson há 8 anos, rigidez e bradicinesia, quedas recentes, disfagia leve.

Serviços: Técnico de Enfermagem diariamente.

Dispositivos: nenhum. Convênio Bradesco Saúde.',
  'Mora com a esposa. Casa com escadas.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 90]

PAD: Técnico de Enfermagem diariamente.

POSSÍVEL DATA: 19/12/2026
HORA: 10h00

SOLICITANTE: Camila Duarte

NOME DO PACIENTE: Jandira Junqueira Albuquerque

IDADE: 88 anos

CONVÊNIO: Bradesco Saúde

ENDEREÇO: Rua Uruguai, 433 - Fundos - Andaraí - Rio de Janeiro/RJ - CEP 20510-054

TELEFONE: (21) 90000-3009

HD: Doença de Parkinson em fase moderada.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Mora com a esposa. Casa com escadas.

SERVIÇOS SOLICITADOS:
- Técnico de Enfermagem (diariamente): Plantão 12h: mudança de decúbito, dieta e cuidados gerais.

Atenciosamente,
Camila Duarte
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Bradesco%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Bradesco%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 91] Kléber Lacerda Barreto - Nutrição - Flamengo (Zona Sul)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 91] Nutrição - Kléber Lacerda Barreto',
  'Kléber Lacerda Barreto',
  'Nutrição',
  'quinzenal',
  'normal',
  200.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Marquês de Abrantes',
  '470',
  'Apto 201',
  'Flamengo',
  '22230061',
  'Zona Sul',
  'Rua Marquês de Abrantes, 470 - Apto 201 - Flamengo - Rio de Janeiro/RJ - CEP 22230-061',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 62 anos, DPOC grave, O2 domiciliar 2 L/min, dispneia aos pequenos esforços.

Serviços: Nutrição quinzenal.

Dispositivos: Concentrador de O2. Convênio SulAmérica Saúde.',
  'Ex-tabagista. Apartamento térreo.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 91]

PAD: Nutrição quinzenal.

POSSÍVEL DATA: 10/12/2026
HORA: 13h30

SOLICITANTE: Patrícia Gomes

NOME DO PACIENTE: Kléber Lacerda Barreto

IDADE: 62 anos

CONVÊNIO: SulAmérica Saúde

ENDEREÇO: Rua Marquês de Abrantes, 470 - Apto 201 - Flamengo - Rio de Janeiro/RJ - CEP 22230-061

TELEFONE: (21) 90000-3010

HD: DPOC com dependência de oxigênio domiciliar.

DISPOSITIVO: (X) SIM = QUAL? Concentrador de O2  ( ) NÃO

INFORMAÇÕES COMPLEMENTARES: Ex-tabagista. Apartamento térreo.

SERVIÇOS SOLICITADOS:
- Nutrição (quinzenal): Ajuste da dieta e acompanhamento do peso.

Atenciosamente,
Patrícia Gomes
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'SulAm%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'SulAm%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 92] Laura Macedo Cardoso - Psicologia - Campo Grande (Zona Oeste)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 92] Psicologia - Laura Macedo Cardoso',
  'Laura Macedo Cardoso',
  'Psicologia',
  '1x_semana',
  'baixa',
  520.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Campo Grande',
  '507',
  'Casa 2',
  'Campo Grande',
  '23050000',
  'Zona Oeste',
  'Rua Campo Grande, 507 - Casa 2 - Campo Grande - Rio de Janeiro/RJ - CEP 23050-000',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 69 anos, pós-operatório de artroplastia total de quadril há 15 dias, carga parcial com andador.

Serviços: Psicologia 1x por semana.

Dispositivos: nenhum. Convênio Amil.',
  'Precisa de horário pela manhã.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 92]

PAD: Psicologia 1x por semana.

POSSÍVEL DATA: 11/12/2026
HORA: 14h00

SOLICITANTE: Juliana Prado

NOME DO PACIENTE: Laura Macedo Cardoso

IDADE: 69 anos

CONVÊNIO: Amil

ENDEREÇO: Rua Campo Grande, 507 - Casa 2 - Campo Grande - Rio de Janeiro/RJ - CEP 23050-000

TELEFONE: (21) 90000-3011

HD: Pós-operatório de artroplastia de quadril.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Precisa de horário pela manhã.

SERVIÇOS SOLICITADOS:
- Psicologia (1x por semana): Estimulação cognitiva e orientação familiar.

Atenciosamente,
Juliana Prado
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Amil%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Amil%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 93] Murilo Nogueira Damasceno - Fisioterapia - Glória (Centro)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 93] Fisioterapia - Murilo Nogueira Damasceno',
  'Murilo Nogueira Damasceno',
  'Fisioterapia',
  '3x_semana',
  'normal',
  1800.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Santo Amaro',
  '544',
  NULL,
  'Glória',
  '22211230',
  'Centro',
  'Rua Santo Amaro, 544 - Glória - Rio de Janeiro/RJ - CEP 22211-230',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 76 anos, sequela de TCE há 6 meses, déficit motor e cognitivo, acamado parcial.

Serviços: Fisioterapia 3x por semana.

Dispositivos: GTT. Convênio Porto Seguro Saúde.',
  'Cama hospitalar já instalada.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 93]

PAD: Fisioterapia 3x por semana.

POSSÍVEL DATA: 12/12/2026
HORA: 15h30

SOLICITANTE: Mariana Oliveira

NOME DO PACIENTE: Murilo Nogueira Damasceno

IDADE: 76 anos

CONVÊNIO: Porto Seguro Saúde

ENDEREÇO: Rua Santo Amaro, 544 - Glória - Rio de Janeiro/RJ - CEP 22211-230

TELEFONE: (21) 90000-3012

HD: Sequela de traumatismo cranioencefálico.

DISPOSITIVO: (X) SIM = QUAL? GTT  ( ) NÃO

INFORMAÇÕES COMPLEMENTARES: Cama hospitalar já instalada.

SERVIÇOS SOLICITADOS:
- Fisioterapia (3x por semana): Fisioterapia motora: fortalecimento, equilíbrio e treino de marcha.

Atenciosamente,
Mariana Oliveira
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Porto%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Porto%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 94] Neusa Oliveira Esteves - Fonoaudiologia - Madureira (Zona Norte)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 94] Fonoaudiologia - Neusa Oliveira Esteves',
  'Neusa Oliveira Esteves',
  'Fonoaudiologia',
  '1x_semana',
  'urgente',
  560.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Estrada do Portela',
  '581',
  'Apto 1003, Bloco B',
  'Madureira',
  '21351050',
  'Zona Norte',
  'Estrada do Portela, 581 - Apto 1003, Bloco B - Madureira - Rio de Janeiro/RJ - CEP 21351-050',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 83 anos, diabetes tipo 2 descompensado, úlcera plantar em cicatrização, insulinodependente.

Serviços: Fonoaudiologia 1x por semana.

Dispositivos: nenhum. Convênio Prevent Senior.',
  'Família pede orientação sobre alimentação.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 94]

PAD: Fonoaudiologia 1x por semana.

POSSÍVEL DATA: 13/12/2026
HORA: 16h00

SOLICITANTE: Fernanda Ribeiro Santos

NOME DO PACIENTE: Neusa Oliveira Esteves

IDADE: 83 anos

CONVÊNIO: Prevent Senior

ENDEREÇO: Estrada do Portela, 581 - Apto 1003, Bloco B - Madureira - Rio de Janeiro/RJ - CEP 21351-050

TELEFONE: (21) 90000-3013

HD: Diabetes com lesão de pé diabético.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Família pede orientação sobre alimentação.

SERVIÇOS SOLICITADOS:
- Fonoaudiologia (1x por semana): Estimulação da linguagem e da comunicação.

Atenciosamente,
Fernanda Ribeiro Santos
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Prevent%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Prevent%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 95] Otávio Albuquerque Figueiredo - Nutrição - Jardim Botânico (Zona Sul)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 95] Nutrição - Otávio Albuquerque Figueiredo',
  'Otávio Albuquerque Figueiredo',
  'Nutrição',
  'quinzenal',
  'normal',
  200.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Jardim Botânico',
  '618',
  'Fundos',
  'Jardim Botânico',
  '22461000',
  'Zona Sul',
  'Rua Jardim Botânico, 618 - Fundos - Jardim Botânico - Rio de Janeiro/RJ - CEP 22461-000',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 90 anos, ELA com 2 anos de evolução, fraqueza nos quatro membros, BiPAP noturno.

Serviços: Nutrição quinzenal.

Dispositivos: BiPAP noturno. Convênio NotreDame Intermédica.',
  'Troca de prestador. Família muito presente.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 95]

PAD: Nutrição quinzenal.

POSSÍVEL DATA: 14/12/2026
HORA: 08h00

SOLICITANTE: Daniela de Assis Silva

NOME DO PACIENTE: Otávio Albuquerque Figueiredo

IDADE: 90 anos

CONVÊNIO: NotreDame Intermédica

ENDEREÇO: Rua Jardim Botânico, 618 - Fundos - Jardim Botânico - Rio de Janeiro/RJ - CEP 22461-000

TELEFONE: (21) 90000-3014

HD: Esclerose lateral amiotrófica (ELA).

DISPOSITIVO: (X) SIM = QUAL? BiPAP noturno  ( ) NÃO

INFORMAÇÕES COMPLEMENTARES: Troca de prestador. Família muito presente.

SERVIÇOS SOLICITADOS:
- Nutrição (quinzenal): Ajuste da dieta e acompanhamento do peso.

Atenciosamente,
Daniela de Assis Silva
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Notre%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Notre%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 96] Paula Barreto Guimarães - Técnico de Enfermagem - Pechincha (Zona Oeste)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 96] Técnico de Enfermagem - Paula Barreto Guimarães',
  'Paula Barreto Guimarães',
  'Técnico de Enfermagem',
  '7x_semana',
  'baixa',
  5040.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Avenida Geremário Dantas',
  '655',
  'Apto 201',
  'Pechincha',
  '22743011',
  'Zona Oeste',
  'Avenida Geremário Dantas, 655 - Apto 201 - Pechincha - Rio de Janeiro/RJ - CEP 22743-011',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 64 anos, Alzheimer moderado, desorientação, agitação ao entardecer, deambula com supervisão.

Serviços: Técnico de Enfermagem diariamente.

Dispositivos: nenhum. Convênio Hapvida.',
  'Família pede profissional com experiência em demência.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 96]

PAD: Técnico de Enfermagem diariamente.

POSSÍVEL DATA: 15/12/2026
HORA: 09h30

SOLICITANTE: Camila Duarte

NOME DO PACIENTE: Paula Barreto Guimarães

IDADE: 64 anos

CONVÊNIO: Hapvida

ENDEREÇO: Avenida Geremário Dantas, 655 - Apto 201 - Pechincha - Rio de Janeiro/RJ - CEP 22743-011

TELEFONE: (21) 90000-3015

HD: Doença de Alzheimer em fase moderada.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Família pede profissional com experiência em demência.

SERVIÇOS SOLICITADOS:
- Técnico de Enfermagem (diariamente): Plantão 12h: mudança de decúbito, dieta e cuidados gerais.

Atenciosamente,
Camila Duarte
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Hapvida%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Hapvida%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 97] Quitéria Cardoso Henriques - Nutrição - Centro (Centro)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 97] Nutrição - Quitéria Cardoso Henriques',
  'Quitéria Cardoso Henriques',
  'Nutrição',
  'quinzenal',
  'normal',
  200.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua do Riachuelo',
  '692',
  'Casa 2',
  'Centro',
  '20230010',
  'Centro',
  'Rua do Riachuelo, 692 - Casa 2 - Centro - Rio de Janeiro/RJ - CEP 20230-010',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 71 anos, pós-AVC isquêmico há 45 dias, hemiparesia à direita, afasia leve, marcha com andador.

Serviços: Nutrição quinzenal.

Dispositivos: nenhum. Convênio Unimed.',
  'Filho acompanha nos atendimentos.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 97]

PAD: Nutrição quinzenal.

POSSÍVEL DATA: 16/12/2026
HORA: 10h00

SOLICITANTE: Patrícia Gomes

NOME DO PACIENTE: Quitéria Cardoso Henriques

IDADE: 71 anos

CONVÊNIO: Unimed

ENDEREÇO: Rua do Riachuelo, 692 - Casa 2 - Centro - Rio de Janeiro/RJ - CEP 20230-010

TELEFONE: (21) 90000-3016

HD: AVC isquêmico com hemiparesia à direita.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Filho acompanha nos atendimentos.

SERVIÇOS SOLICITADOS:
- Nutrição (quinzenal): Ajuste da dieta e acompanhamento do peso.

Atenciosamente,
Patrícia Gomes
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Unimed%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Unimed%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 98] Rubens Damasceno Irineu - Psicologia - Tijuca (Zona Norte)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 98] Psicologia - Rubens Damasceno Irineu',
  'Rubens Damasceno Irineu',
  'Psicologia',
  '1x_semana',
  'urgente',
  520.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Conde de Bonfim',
  '729',
  NULL,
  'Tijuca',
  '20520053',
  'Zona Norte',
  'Rua Conde de Bonfim, 729 - Tijuca - Rio de Janeiro/RJ - CEP 20520-053',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 78 anos, Parkinson há 8 anos, rigidez e bradicinesia, quedas recentes, disfagia leve.

Serviços: Psicologia 1x por semana.

Dispositivos: nenhum. Convênio Bradesco Saúde.',
  'Mora com a esposa. Casa com escadas.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 98]

PAD: Psicologia 1x por semana.

POSSÍVEL DATA: 17/12/2026
HORA: 13h30

SOLICITANTE: Juliana Prado

NOME DO PACIENTE: Rubens Damasceno Irineu

IDADE: 78 anos

CONVÊNIO: Bradesco Saúde

ENDEREÇO: Rua Conde de Bonfim, 729 - Tijuca - Rio de Janeiro/RJ - CEP 20520-053

TELEFONE: (21) 90000-3017

HD: Doença de Parkinson em fase moderada.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Mora com a esposa. Casa com escadas.

SERVIÇOS SOLICITADOS:
- Psicologia (1x por semana): Estimulação cognitiva e orientação familiar.

Atenciosamente,
Juliana Prado
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Bradesco%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Bradesco%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 99] Sandra Esteves Junqueira - Nutrição - Botafogo (Zona Sul)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 99] Nutrição - Sandra Esteves Junqueira',
  'Sandra Esteves Junqueira',
  'Nutrição',
  'quinzenal',
  'normal',
  200.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Voluntários da Pátria',
  '766',
  'Apto 1003, Bloco B',
  'Botafogo',
  '22270010',
  'Zona Sul',
  'Rua Voluntários da Pátria, 766 - Apto 1003, Bloco B - Botafogo - Rio de Janeiro/RJ - CEP 22270-010',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 85 anos, DPOC grave, O2 domiciliar 2 L/min, dispneia aos pequenos esforços.

Serviços: Nutrição quinzenal.

Dispositivos: Concentrador de O2. Convênio SulAmérica Saúde.',
  'Ex-tabagista. Apartamento térreo.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 99]

PAD: Nutrição quinzenal.

POSSÍVEL DATA: 18/12/2026
HORA: 14h00

SOLICITANTE: Mariana Oliveira

NOME DO PACIENTE: Sandra Esteves Junqueira

IDADE: 85 anos

CONVÊNIO: SulAmérica Saúde

ENDEREÇO: Rua Voluntários da Pátria, 766 - Apto 1003, Bloco B - Botafogo - Rio de Janeiro/RJ - CEP 22270-010

TELEFONE: (21) 90000-3018

HD: DPOC com dependência de oxigênio domiciliar.

DISPOSITIVO: (X) SIM = QUAL? Concentrador de O2  ( ) NÃO

INFORMAÇÕES COMPLEMENTARES: Ex-tabagista. Apartamento térreo.

SERVIÇOS SOLICITADOS:
- Nutrição (quinzenal): Ajuste da dieta e acompanhamento do peso.

Atenciosamente,
Mariana Oliveira
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'SulAm%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'SulAm%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 100] Telmo Figueiredo Lacerda - Fonoaudiologia - Barra da Tijuca (Zona Oeste)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 100] Fonoaudiologia - Telmo Figueiredo Lacerda',
  'Telmo Figueiredo Lacerda',
  'Fonoaudiologia',
  '1x_semana',
  'baixa',
  560.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Avenida das Américas',
  '803',
  'Fundos',
  'Barra da Tijuca',
  '22640100',
  'Zona Oeste',
  'Avenida das Américas, 803 - Fundos - Barra da Tijuca - Rio de Janeiro/RJ - CEP 22640-100',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 59 anos, pós-operatório de artroplastia total de quadril há 15 dias, carga parcial com andador.

Serviços: Fonoaudiologia 1x por semana.

Dispositivos: nenhum. Convênio Amil.',
  'Precisa de horário pela manhã.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 100]

PAD: Fonoaudiologia 1x por semana.

POSSÍVEL DATA: 19/12/2026
HORA: 15h30

SOLICITANTE: Fernanda Ribeiro Santos

NOME DO PACIENTE: Telmo Figueiredo Lacerda

IDADE: 59 anos

CONVÊNIO: Amil

ENDEREÇO: Avenida das Américas, 803 - Fundos - Barra da Tijuca - Rio de Janeiro/RJ - CEP 22640-100

TELEFONE: (21) 90000-3019

HD: Pós-operatório de artroplastia de quadril.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Precisa de horário pela manhã.

SERVIÇOS SOLICITADOS:
- Fonoaudiologia (1x por semana): Estimulação da linguagem e da comunicação.

Atenciosamente,
Fernanda Ribeiro Santos
Assistente de Operações',
  0,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Amil%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Amil%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 101] Úrsula Guimarães Macedo - 3 especialidades - Catumbi (Centro)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 101] Multidisciplinar - Úrsula Guimarães Macedo',
  'Úrsula Guimarães Macedo',
  'Enfermagem',
  '1x_semana',
  'normal',
  3560.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Frei Caneca',
  '840',
  'Apto 201',
  'Catumbi',
  '20211010',
  'Centro',
  'Rua Frei Caneca, 840 - Apto 201 - Catumbi - Rio de Janeiro/RJ - CEP 20211-010',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 66 anos, sequela de TCE há 6 meses, déficit motor e cognitivo, acamado parcial.

Serviços: Enfermagem 1x por semana, Nutrição quinzenal, Fisioterapia 5x por semana.

Dispositivos: GTT. Convênio Porto Seguro Saúde.',
  'Cama hospitalar já instalada.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 101]

PAD: Enfermagem 1x por semana + Nutrição quinzenal + Fisioterapia 5x por semana.

POSSÍVEL DATA: 10/12/2026
HORA: 16h00

SOLICITANTE: Daniela de Assis Silva

NOME DO PACIENTE: Úrsula Guimarães Macedo

IDADE: 66 anos

CONVÊNIO: Porto Seguro Saúde

ENDEREÇO: Rua Frei Caneca, 840 - Apto 201 - Catumbi - Rio de Janeiro/RJ - CEP 20211-010

TELEFONE: (21) 90000-3020

HD: Sequela de traumatismo cranioencefálico.

DISPOSITIVO: (X) SIM = QUAL? GTT  ( ) NÃO

INFORMAÇÕES COMPLEMENTARES: Cama hospitalar já instalada.

SERVIÇOS SOLICITADOS:
- Enfermagem (1x por semana): Curativo, avaliação clínica e orientação à família.
- Nutrição (quinzenal): Plano alimentar para dieta enteral e controle glicêmico.
- Fisioterapia (5x por semana): Fisioterapia motora: fortalecimento, equilíbrio e treino de marcha.

Atenciosamente,
Daniela de Assis Silva
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Porto%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Porto%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Enfermagem', 'Curativo, avaliação clínica e orientação à família.', 'Rio de Janeiro', 'RJ', 'Rua Frei Caneca', 'Catumbi', '840', 'Apto 201', 360.00, 'normal', '1x_semana', 'pendente'),
  (@zz_d, 'Nutrição', 'Plano alimentar para dieta enteral e controle glicêmico.', 'Rio de Janeiro', 'RJ', 'Rua Frei Caneca', 'Catumbi', '840', 'Apto 201', 200.00, 'normal', 'quinzenal', 'pendente'),
  (@zz_d, 'Fisioterapia', 'Fisioterapia motora: fortalecimento, equilíbrio e treino de marcha.', 'Rio de Janeiro', 'RJ', 'Rua Frei Caneca', 'Catumbi', '840', 'Apto 201', 3000.00, 'normal', '5x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 102] Valter Henriques Nogueira - 2 especialidades - Méier (Zona Norte)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 102] Multidisciplinar - Valter Henriques Nogueira',
  'Valter Henriques Nogueira',
  'Técnico de Enfermagem',
  '7x_semana',
  'urgente',
  5560.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Dias da Cruz',
  '877',
  'Casa 2',
  'Méier',
  '20720011',
  'Zona Norte',
  'Rua Dias da Cruz, 877 - Casa 2 - Méier - Rio de Janeiro/RJ - CEP 20720-011',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 73 anos, diabetes tipo 2 descompensado, úlcera plantar em cicatrização, insulinodependente.

Serviços: Técnico de Enfermagem diariamente, Psicologia 1x por semana.

Dispositivos: nenhum. Convênio Prevent Senior.',
  'Família pede orientação sobre alimentação.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 102]

PAD: Técnico de Enfermagem diariamente + Psicologia 1x por semana.

POSSÍVEL DATA: 11/12/2026
HORA: 08h00

SOLICITANTE: Camila Duarte

NOME DO PACIENTE: Valter Henriques Nogueira

IDADE: 73 anos

CONVÊNIO: Prevent Senior

ENDEREÇO: Rua Dias da Cruz, 877 - Casa 2 - Méier - Rio de Janeiro/RJ - CEP 20720-011

TELEFONE: (21) 90000-3021

HD: Diabetes com lesão de pé diabético.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Família pede orientação sobre alimentação.

SERVIÇOS SOLICITADOS:
- Técnico de Enfermagem (diariamente): Plantão 12h: mudança de decúbito, dieta e cuidados gerais.
- Psicologia (1x por semana): Suporte emocional ao paciente e à família cuidadora.

Atenciosamente,
Camila Duarte
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Prevent%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Prevent%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Técnico de Enfermagem', 'Plantão 12h: mudança de decúbito, dieta e cuidados gerais.', 'Rio de Janeiro', 'RJ', 'Rua Dias da Cruz', 'Méier', '877', 'Casa 2', 5040.00, 'urgente', '7x_semana', 'pendente'),
  (@zz_d, 'Psicologia', 'Suporte emocional ao paciente e à família cuidadora.', 'Rio de Janeiro', 'RJ', 'Rua Dias da Cruz', 'Méier', '877', 'Casa 2', 520.00, 'urgente', '1x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 103] Wanda Irineu Oliveira - 2 especialidades - Ipanema (Zona Sul)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 103] Multidisciplinar - Wanda Irineu Oliveira',
  'Wanda Irineu Oliveira',
  'Nutrição',
  'quinzenal',
  'normal',
  1400.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Visconde de Pirajá',
  '914',
  NULL,
  'Ipanema',
  '22410002',
  'Zona Sul',
  'Rua Visconde de Pirajá, 914 - Ipanema - Rio de Janeiro/RJ - CEP 22410-002',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 80 anos, ELA com 2 anos de evolução, fraqueza nos quatro membros, BiPAP noturno.

Serviços: Nutrição quinzenal, Fisioterapia 2x por semana.

Dispositivos: BiPAP noturno. Convênio NotreDame Intermédica.',
  'Troca de prestador. Família muito presente.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 103]

PAD: Nutrição quinzenal + Fisioterapia 2x por semana.

POSSÍVEL DATA: 12/12/2026
HORA: 09h30

SOLICITANTE: Patrícia Gomes

NOME DO PACIENTE: Wanda Irineu Oliveira

IDADE: 80 anos

CONVÊNIO: NotreDame Intermédica

ENDEREÇO: Rua Visconde de Pirajá, 914 - Ipanema - Rio de Janeiro/RJ - CEP 22410-002

TELEFONE: (21) 90000-3022

HD: Esclerose lateral amiotrófica (ELA).

DISPOSITIVO: (X) SIM = QUAL? BiPAP noturno  ( ) NÃO

INFORMAÇÕES COMPLEMENTARES: Troca de prestador. Família muito presente.

SERVIÇOS SOLICITADOS:
- Nutrição (quinzenal): Ajuste da dieta e acompanhamento do peso.
- Fisioterapia (2x por semana): Fisioterapia respiratória: higiene brônquica e reexpansão pulmonar.

Atenciosamente,
Patrícia Gomes
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Notre%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Notre%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Nutrição', 'Ajuste da dieta e acompanhamento do peso.', 'Rio de Janeiro', 'RJ', 'Rua Visconde de Pirajá', 'Ipanema', '914', NULL, 200.00, 'normal', 'quinzenal', 'pendente'),
  (@zz_d, 'Fisioterapia', 'Fisioterapia respiratória: higiene brônquica e reexpansão pulmonar.', 'Rio de Janeiro', 'RJ', 'Rua Visconde de Pirajá', 'Ipanema', '914', NULL, 1200.00, 'normal', '2x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 104] Xavier Junqueira Albuquerque - 3 especialidades - Freguesia de Jacarepaguá (Zona Oeste)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 104] Multidisciplinar - Xavier Junqueira Albuquerque',
  'Xavier Junqueira Albuquerque',
  'Psicologia',
  '1x_semana',
  'baixa',
  6680.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Estrada dos Três Rios',
  '951',
  'Apto 1003, Bloco B',
  'Freguesia de Jacarepaguá',
  '22745005',
  'Zona Oeste',
  'Estrada dos Três Rios, 951 - Apto 1003, Bloco B - Freguesia de Jacarepaguá - Rio de Janeiro/RJ - CEP 22745-005',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 87 anos, Alzheimer moderado, desorientação, agitação ao entardecer, deambula com supervisão.

Serviços: Psicologia 1x por semana, Fonoaudiologia 2x por semana, Técnico de Enfermagem diariamente.

Dispositivos: nenhum. Convênio Hapvida.',
  'Família pede profissional com experiência em demência.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 104]

PAD: Psicologia 1x por semana + Fonoaudiologia 2x por semana + Técnico de Enfermagem diariamente.

POSSÍVEL DATA: 13/12/2026
HORA: 10h00

SOLICITANTE: Juliana Prado

NOME DO PACIENTE: Xavier Junqueira Albuquerque

IDADE: 87 anos

CONVÊNIO: Hapvida

ENDEREÇO: Estrada dos Três Rios, 951 - Apto 1003, Bloco B - Freguesia de Jacarepaguá - Rio de Janeiro/RJ - CEP 22745-005

TELEFONE: (21) 90000-3023

HD: Doença de Alzheimer em fase moderada.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Família pede profissional com experiência em demência.

SERVIÇOS SOLICITADOS:
- Psicologia (1x por semana): Estimulação cognitiva e orientação familiar.
- Fonoaudiologia (2x por semana): Reabilitação da deglutição e adaptação de consistências.
- Técnico de Enfermagem (diariamente): Plantão 12h: mudança de decúbito, dieta e cuidados gerais.

Atenciosamente,
Juliana Prado
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Hapvida%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Hapvida%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Psicologia', 'Estimulação cognitiva e orientação familiar.', 'Rio de Janeiro', 'RJ', 'Estrada dos Três Rios', 'Freguesia de Jacarepaguá', '951', 'Apto 1003, Bloco B', 520.00, 'baixa', '1x_semana', 'pendente'),
  (@zz_d, 'Fonoaudiologia', 'Reabilitação da deglutição e adaptação de consistências.', 'Rio de Janeiro', 'RJ', 'Estrada dos Três Rios', 'Freguesia de Jacarepaguá', '951', 'Apto 1003, Bloco B', 1120.00, 'baixa', '2x_semana', 'pendente'),
  (@zz_d, 'Técnico de Enfermagem', 'Plantão 12h: mudança de decúbito, dieta e cuidados gerais.', 'Rio de Janeiro', 'RJ', 'Estrada dos Três Rios', 'Freguesia de Jacarepaguá', '951', 'Apto 1003, Bloco B', 5040.00, 'baixa', '7x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 105] Yolanda Lacerda Barreto - 2 especialidades - Centro (Centro)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 105] Multidisciplinar - Yolanda Lacerda Barreto',
  'Yolanda Lacerda Barreto',
  'Fisioterapia',
  '3x_semana',
  'normal',
  2160.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua do Senado',
  '988',
  'Fundos',
  'Centro',
  '20231000',
  'Centro',
  'Rua do Senado, 988 - Fundos - Centro - Rio de Janeiro/RJ - CEP 20231-000',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 61 anos, pós-AVC isquêmico há 45 dias, hemiparesia à direita, afasia leve, marcha com andador.

Serviços: Fisioterapia 3x por semana, Enfermagem 1x por semana.

Dispositivos: nenhum. Convênio Unimed.',
  'Filho acompanha nos atendimentos.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 105]

PAD: Fisioterapia 3x por semana + Enfermagem 1x por semana.

POSSÍVEL DATA: 14/12/2026
HORA: 13h30

SOLICITANTE: Mariana Oliveira

NOME DO PACIENTE: Yolanda Lacerda Barreto

IDADE: 61 anos

CONVÊNIO: Unimed

ENDEREÇO: Rua do Senado, 988 - Fundos - Centro - Rio de Janeiro/RJ - CEP 20231-000

TELEFONE: (21) 90000-3024

HD: AVC isquêmico com hemiparesia à direita.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Filho acompanha nos atendimentos.

SERVIÇOS SOLICITADOS:
- Fisioterapia (3x por semana): Fisioterapia motora: fortalecimento, equilíbrio e treino de marcha.
- Enfermagem (1x por semana): Supervisão, troca de dispositivos e controle de sinais vitais.

Atenciosamente,
Mariana Oliveira
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Unimed%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Unimed%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Fisioterapia', 'Fisioterapia motora: fortalecimento, equilíbrio e treino de marcha.', 'Rio de Janeiro', 'RJ', 'Rua do Senado', 'Centro', '988', 'Fundos', 1800.00, 'normal', '3x_semana', 'pendente'),
  (@zz_d, 'Enfermagem', 'Supervisão, troca de dispositivos e controle de sinais vitais.', 'Rio de Janeiro', 'RJ', 'Rua do Senado', 'Centro', '988', 'Fundos', 360.00, 'normal', '1x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 106] Zélia Macedo Cardoso - 3 especialidades - Andaraí (Zona Norte)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 106] Multidisciplinar - Zélia Macedo Cardoso',
  'Zélia Macedo Cardoso',
  'Fonoaudiologia',
  '1x_semana',
  'urgente',
  6120.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Uruguai',
  '1025',
  'Apto 201',
  'Andaraí',
  '20510054',
  'Zona Norte',
  'Rua Uruguai, 1025 - Apto 201 - Andaraí - Rio de Janeiro/RJ - CEP 20510-054',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 68 anos, Parkinson há 8 anos, rigidez e bradicinesia, quedas recentes, disfagia leve.

Serviços: Fonoaudiologia 1x por semana, Técnico de Enfermagem diariamente, Psicologia 1x por semana.

Dispositivos: nenhum. Convênio Bradesco Saúde.',
  'Mora com a esposa. Casa com escadas.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 106]

PAD: Fonoaudiologia 1x por semana + Técnico de Enfermagem diariamente + Psicologia 1x por semana.

POSSÍVEL DATA: 15/12/2026
HORA: 14h00

SOLICITANTE: Fernanda Ribeiro Santos

NOME DO PACIENTE: Zélia Macedo Cardoso

IDADE: 68 anos

CONVÊNIO: Bradesco Saúde

ENDEREÇO: Rua Uruguai, 1025 - Apto 201 - Andaraí - Rio de Janeiro/RJ - CEP 20510-054

TELEFONE: (21) 90000-3025

HD: Doença de Parkinson em fase moderada.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Mora com a esposa. Casa com escadas.

SERVIÇOS SOLICITADOS:
- Fonoaudiologia (1x por semana): Estimulação da linguagem e da comunicação.
- Técnico de Enfermagem (diariamente): Plantão diurno 12h: higiene, alimentação e administração de medicação.
- Psicologia (1x por semana): Estimulação cognitiva e orientação familiar.

Atenciosamente,
Fernanda Ribeiro Santos
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Bradesco%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Bradesco%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Fonoaudiologia', 'Estimulação da linguagem e da comunicação.', 'Rio de Janeiro', 'RJ', 'Rua Uruguai', 'Andaraí', '1025', 'Apto 201', 560.00, 'urgente', '1x_semana', 'pendente'),
  (@zz_d, 'Técnico de Enfermagem', 'Plantão diurno 12h: higiene, alimentação e administração de medicação.', 'Rio de Janeiro', 'RJ', 'Rua Uruguai', 'Andaraí', '1025', 'Apto 201', 5040.00, 'urgente', '7x_semana', 'pendente'),
  (@zz_d, 'Psicologia', 'Estimulação cognitiva e orientação familiar.', 'Rio de Janeiro', 'RJ', 'Rua Uruguai', 'Andaraí', '1025', 'Apto 201', 520.00, 'urgente', '1x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 107] Aurélio Nogueira Damasceno - 2 especialidades - Flamengo (Zona Sul)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 107] Multidisciplinar - Aurélio Nogueira Damasceno',
  'Aurélio Nogueira Damasceno',
  'Nutrição',
  'quinzenal',
  'normal',
  2000.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Marquês de Abrantes',
  '1062',
  'Casa 2',
  'Flamengo',
  '22230061',
  'Zona Sul',
  'Rua Marquês de Abrantes, 1062 - Casa 2 - Flamengo - Rio de Janeiro/RJ - CEP 22230-061',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 75 anos, DPOC grave, O2 domiciliar 2 L/min, dispneia aos pequenos esforços.

Serviços: Nutrição quinzenal, Fisioterapia 3x por semana.

Dispositivos: Concentrador de O2. Convênio SulAmérica Saúde.',
  'Ex-tabagista. Apartamento térreo.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 107]

PAD: Nutrição quinzenal + Fisioterapia 3x por semana.

POSSÍVEL DATA: 16/12/2026
HORA: 15h30

SOLICITANTE: Daniela de Assis Silva

NOME DO PACIENTE: Aurélio Nogueira Damasceno

IDADE: 75 anos

CONVÊNIO: SulAmérica Saúde

ENDEREÇO: Rua Marquês de Abrantes, 1062 - Casa 2 - Flamengo - Rio de Janeiro/RJ - CEP 22230-061

TELEFONE: (21) 90000-3026

HD: DPOC com dependência de oxigênio domiciliar.

DISPOSITIVO: (X) SIM = QUAL? Concentrador de O2  ( ) NÃO

INFORMAÇÕES COMPLEMENTARES: Ex-tabagista. Apartamento térreo.

SERVIÇOS SOLICITADOS:
- Nutrição (quinzenal): Ajuste da dieta e acompanhamento do peso.
- Fisioterapia (3x por semana): Fisioterapia respiratória: higiene brônquica e reexpansão pulmonar.

Atenciosamente,
Daniela de Assis Silva
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'SulAm%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'SulAm%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Nutrição', 'Ajuste da dieta e acompanhamento do peso.', 'Rio de Janeiro', 'RJ', 'Rua Marquês de Abrantes', 'Flamengo', '1062', 'Casa 2', 200.00, 'normal', 'quinzenal', 'pendente'),
  (@zz_d, 'Fisioterapia', 'Fisioterapia respiratória: higiene brônquica e reexpansão pulmonar.', 'Rio de Janeiro', 'RJ', 'Rua Marquês de Abrantes', 'Flamengo', '1062', 'Casa 2', 1800.00, 'normal', '3x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 108] Bianca Oliveira Esteves - 2 especialidades - Campo Grande (Zona Oeste)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 108] Multidisciplinar - Bianca Oliveira Esteves',
  'Bianca Oliveira Esteves',
  'Técnico de Enfermagem',
  '7x_semana',
  'baixa',
  5560.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Campo Grande',
  '1099',
  NULL,
  'Campo Grande',
  '23050000',
  'Zona Oeste',
  'Rua Campo Grande, 1099 - Campo Grande - Rio de Janeiro/RJ - CEP 23050-000',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 82 anos, pós-operatório de artroplastia total de quadril há 15 dias, carga parcial com andador.

Serviços: Técnico de Enfermagem diariamente, Psicologia 1x por semana.

Dispositivos: nenhum. Convênio Amil.',
  'Precisa de horário pela manhã.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 108]

PAD: Técnico de Enfermagem diariamente + Psicologia 1x por semana.

POSSÍVEL DATA: 17/12/2026
HORA: 16h00

SOLICITANTE: Camila Duarte

NOME DO PACIENTE: Bianca Oliveira Esteves

IDADE: 82 anos

CONVÊNIO: Amil

ENDEREÇO: Rua Campo Grande, 1099 - Campo Grande - Rio de Janeiro/RJ - CEP 23050-000

TELEFONE: (21) 90000-3027

HD: Pós-operatório de artroplastia de quadril.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Precisa de horário pela manhã.

SERVIÇOS SOLICITADOS:
- Técnico de Enfermagem (diariamente): Plantão 12h: mudança de decúbito, dieta e cuidados gerais.
- Psicologia (1x por semana): Suporte emocional ao paciente e à família cuidadora.

Atenciosamente,
Camila Duarte
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Amil%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Amil%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Técnico de Enfermagem', 'Plantão 12h: mudança de decúbito, dieta e cuidados gerais.', 'Rio de Janeiro', 'RJ', 'Rua Campo Grande', 'Campo Grande', '1099', NULL, 5040.00, 'baixa', '7x_semana', 'pendente'),
  (@zz_d, 'Psicologia', 'Suporte emocional ao paciente e à família cuidadora.', 'Rio de Janeiro', 'RJ', 'Rua Campo Grande', 'Campo Grande', '1099', NULL, 520.00, 'baixa', '1x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 109] Caio Albuquerque Figueiredo - 3 especialidades - Glória (Centro)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 109] Multidisciplinar - Caio Albuquerque Figueiredo',
  'Caio Albuquerque Figueiredo',
  'Nutrição',
  'quinzenal',
  'normal',
  1760.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Santo Amaro',
  '1136',
  'Apto 1003, Bloco B',
  'Glória',
  '22211230',
  'Centro',
  'Rua Santo Amaro, 1136 - Apto 1003, Bloco B - Glória - Rio de Janeiro/RJ - CEP 22211-230',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 89 anos, sequela de TCE há 6 meses, déficit motor e cognitivo, acamado parcial.

Serviços: Nutrição quinzenal, Fisioterapia 2x por semana, Enfermagem 1x por semana.

Dispositivos: GTT. Convênio Porto Seguro Saúde.',
  'Cama hospitalar já instalada.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 109]

PAD: Nutrição quinzenal + Fisioterapia 2x por semana + Enfermagem 1x por semana.

POSSÍVEL DATA: 18/12/2026
HORA: 08h00

SOLICITANTE: Patrícia Gomes

NOME DO PACIENTE: Caio Albuquerque Figueiredo

IDADE: 89 anos

CONVÊNIO: Porto Seguro Saúde

ENDEREÇO: Rua Santo Amaro, 1136 - Apto 1003, Bloco B - Glória - Rio de Janeiro/RJ - CEP 22211-230

TELEFONE: (21) 90000-3028

HD: Sequela de traumatismo cranioencefálico.

DISPOSITIVO: (X) SIM = QUAL? GTT  ( ) NÃO

INFORMAÇÕES COMPLEMENTARES: Cama hospitalar já instalada.

SERVIÇOS SOLICITADOS:
- Nutrição (quinzenal): Ajuste da dieta e acompanhamento do peso.
- Fisioterapia (2x por semana): Fisioterapia respiratória: higiene brônquica e reexpansão pulmonar.
- Enfermagem (1x por semana): Curativo, avaliação clínica e orientação à família.

Atenciosamente,
Patrícia Gomes
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Porto%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Porto%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Nutrição', 'Ajuste da dieta e acompanhamento do peso.', 'Rio de Janeiro', 'RJ', 'Rua Santo Amaro', 'Glória', '1136', 'Apto 1003, Bloco B', 200.00, 'normal', 'quinzenal', 'pendente'),
  (@zz_d, 'Fisioterapia', 'Fisioterapia respiratória: higiene brônquica e reexpansão pulmonar.', 'Rio de Janeiro', 'RJ', 'Rua Santo Amaro', 'Glória', '1136', 'Apto 1003, Bloco B', 1200.00, 'normal', '2x_semana', 'pendente'),
  (@zz_d, 'Enfermagem', 'Curativo, avaliação clínica e orientação à família.', 'Rio de Janeiro', 'RJ', 'Rua Santo Amaro', 'Glória', '1136', 'Apto 1003, Bloco B', 360.00, 'normal', '1x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 110] Débora Barreto Guimarães - 3 especialidades - Madureira (Zona Norte)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 110] Multidisciplinar - Débora Barreto Guimarães',
  'Débora Barreto Guimarães',
  'Psicologia',
  '1x_semana',
  'urgente',
  6680.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Estrada do Portela',
  '1173',
  'Fundos',
  'Madureira',
  '21351050',
  'Zona Norte',
  'Estrada do Portela, 1173 - Fundos - Madureira - Rio de Janeiro/RJ - CEP 21351-050',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 63 anos, diabetes tipo 2 descompensado, úlcera plantar em cicatrização, insulinodependente.

Serviços: Psicologia 1x por semana, Fonoaudiologia 2x por semana, Técnico de Enfermagem diariamente.

Dispositivos: nenhum. Convênio Prevent Senior.',
  'Família pede orientação sobre alimentação.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 110]

PAD: Psicologia 1x por semana + Fonoaudiologia 2x por semana + Técnico de Enfermagem diariamente.

POSSÍVEL DATA: 19/12/2026
HORA: 09h30

SOLICITANTE: Juliana Prado

NOME DO PACIENTE: Débora Barreto Guimarães

IDADE: 63 anos

CONVÊNIO: Prevent Senior

ENDEREÇO: Estrada do Portela, 1173 - Fundos - Madureira - Rio de Janeiro/RJ - CEP 21351-050

TELEFONE: (21) 90000-3029

HD: Diabetes com lesão de pé diabético.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Família pede orientação sobre alimentação.

SERVIÇOS SOLICITADOS:
- Psicologia (1x por semana): Estimulação cognitiva e orientação familiar.
- Fonoaudiologia (2x por semana): Reabilitação da deglutição e adaptação de consistências.
- Técnico de Enfermagem (diariamente): Plantão 12h: mudança de decúbito, dieta e cuidados gerais.

Atenciosamente,
Juliana Prado
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Prevent%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Prevent%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Psicologia', 'Estimulação cognitiva e orientação familiar.', 'Rio de Janeiro', 'RJ', 'Estrada do Portela', 'Madureira', '1173', 'Fundos', 520.00, 'urgente', '1x_semana', 'pendente'),
  (@zz_d, 'Fonoaudiologia', 'Reabilitação da deglutição e adaptação de consistências.', 'Rio de Janeiro', 'RJ', 'Estrada do Portela', 'Madureira', '1173', 'Fundos', 1120.00, 'urgente', '2x_semana', 'pendente'),
  (@zz_d, 'Técnico de Enfermagem', 'Plantão 12h: mudança de decúbito, dieta e cuidados gerais.', 'Rio de Janeiro', 'RJ', 'Estrada do Portela', 'Madureira', '1173', 'Fundos', 5040.00, 'urgente', '7x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 111] Emílio Cardoso Henriques - 2 especialidades - Jardim Botânico (Zona Sul)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 111] Multidisciplinar - Emílio Cardoso Henriques',
  'Emílio Cardoso Henriques',
  'Nutrição',
  'quinzenal',
  'normal',
  3200.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Jardim Botânico',
  '1210',
  'Apto 201',
  'Jardim Botânico',
  '22461000',
  'Zona Sul',
  'Rua Jardim Botânico, 1210 - Apto 201 - Jardim Botânico - Rio de Janeiro/RJ - CEP 22461-000',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 70 anos, ELA com 2 anos de evolução, fraqueza nos quatro membros, BiPAP noturno.

Serviços: Nutrição quinzenal, Fisioterapia 5x por semana.

Dispositivos: BiPAP noturno. Convênio NotreDame Intermédica.',
  'Troca de prestador. Família muito presente.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 111]

PAD: Nutrição quinzenal + Fisioterapia 5x por semana.

POSSÍVEL DATA: 10/12/2026
HORA: 10h00

SOLICITANTE: Mariana Oliveira

NOME DO PACIENTE: Emílio Cardoso Henriques

IDADE: 70 anos

CONVÊNIO: NotreDame Intermédica

ENDEREÇO: Rua Jardim Botânico, 1210 - Apto 201 - Jardim Botânico - Rio de Janeiro/RJ - CEP 22461-000

TELEFONE: (21) 90000-3030

HD: Esclerose lateral amiotrófica (ELA).

DISPOSITIVO: (X) SIM = QUAL? BiPAP noturno  ( ) NÃO

INFORMAÇÕES COMPLEMENTARES: Troca de prestador. Família muito presente.

SERVIÇOS SOLICITADOS:
- Nutrição (quinzenal): Ajuste da dieta e acompanhamento do peso.
- Fisioterapia (5x por semana): Fisioterapia respiratória: higiene brônquica e reexpansão pulmonar.

Atenciosamente,
Mariana Oliveira
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Notre%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Notre%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Nutrição', 'Ajuste da dieta e acompanhamento do peso.', 'Rio de Janeiro', 'RJ', 'Rua Jardim Botânico', 'Jardim Botânico', '1210', 'Apto 201', 200.00, 'normal', 'quinzenal', 'pendente'),
  (@zz_d, 'Fisioterapia', 'Fisioterapia respiratória: higiene brônquica e reexpansão pulmonar.', 'Rio de Janeiro', 'RJ', 'Rua Jardim Botânico', 'Jardim Botânico', '1210', 'Apto 201', 3000.00, 'normal', '5x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 112] Fernanda Damasceno Irineu - 3 especialidades - Pechincha (Zona Oeste)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 112] Multidisciplinar - Fernanda Damasceno Irineu',
  'Fernanda Damasceno Irineu',
  'Fonoaudiologia',
  '1x_semana',
  'baixa',
  6120.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Avenida Geremário Dantas',
  '1247',
  'Casa 2',
  'Pechincha',
  '22743011',
  'Zona Oeste',
  'Avenida Geremário Dantas, 1247 - Casa 2 - Pechincha - Rio de Janeiro/RJ - CEP 22743-011',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 77 anos, Alzheimer moderado, desorientação, agitação ao entardecer, deambula com supervisão.

Serviços: Fonoaudiologia 1x por semana, Técnico de Enfermagem diariamente, Psicologia 1x por semana.

Dispositivos: nenhum. Convênio Hapvida.',
  'Família pede profissional com experiência em demência.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 112]

PAD: Fonoaudiologia 1x por semana + Técnico de Enfermagem diariamente + Psicologia 1x por semana.

POSSÍVEL DATA: 11/12/2026
HORA: 13h30

SOLICITANTE: Fernanda Ribeiro Santos

NOME DO PACIENTE: Fernanda Damasceno Irineu

IDADE: 77 anos

CONVÊNIO: Hapvida

ENDEREÇO: Avenida Geremário Dantas, 1247 - Casa 2 - Pechincha - Rio de Janeiro/RJ - CEP 22743-011

TELEFONE: (21) 90000-3031

HD: Doença de Alzheimer em fase moderada.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Família pede profissional com experiência em demência.

SERVIÇOS SOLICITADOS:
- Fonoaudiologia (1x por semana): Estimulação da linguagem e da comunicação.
- Técnico de Enfermagem (diariamente): Plantão diurno 12h: higiene, alimentação e administração de medicação.
- Psicologia (1x por semana): Estimulação cognitiva e orientação familiar.

Atenciosamente,
Fernanda Ribeiro Santos
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Hapvida%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Hapvida%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Fonoaudiologia', 'Estimulação da linguagem e da comunicação.', 'Rio de Janeiro', 'RJ', 'Avenida Geremário Dantas', 'Pechincha', '1247', 'Casa 2', 560.00, 'baixa', '1x_semana', 'pendente'),
  (@zz_d, 'Técnico de Enfermagem', 'Plantão diurno 12h: higiene, alimentação e administração de medicação.', 'Rio de Janeiro', 'RJ', 'Avenida Geremário Dantas', 'Pechincha', '1247', 'Casa 2', 5040.00, 'baixa', '7x_semana', 'pendente'),
  (@zz_d, 'Psicologia', 'Estimulação cognitiva e orientação familiar.', 'Rio de Janeiro', 'RJ', 'Avenida Geremário Dantas', 'Pechincha', '1247', 'Casa 2', 520.00, 'baixa', '1x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 113] Gerson Esteves Junqueira - 3 especialidades - Centro (Centro)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 113] Multidisciplinar - Gerson Esteves Junqueira',
  'Gerson Esteves Junqueira',
  'Enfermagem',
  '1x_semana',
  'normal',
  3560.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua do Riachuelo',
  '1284',
  NULL,
  'Centro',
  '20230010',
  'Centro',
  'Rua do Riachuelo, 1284 - Centro - Rio de Janeiro/RJ - CEP 20230-010',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 84 anos, pós-AVC isquêmico há 45 dias, hemiparesia à direita, afasia leve, marcha com andador.

Serviços: Enfermagem 1x por semana, Nutrição quinzenal, Fisioterapia 5x por semana.

Dispositivos: nenhum. Convênio Unimed.',
  'Filho acompanha nos atendimentos.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 113]

PAD: Enfermagem 1x por semana + Nutrição quinzenal + Fisioterapia 5x por semana.

POSSÍVEL DATA: 12/12/2026
HORA: 14h00

SOLICITANTE: Daniela de Assis Silva

NOME DO PACIENTE: Gerson Esteves Junqueira

IDADE: 84 anos

CONVÊNIO: Unimed

ENDEREÇO: Rua do Riachuelo, 1284 - Centro - Rio de Janeiro/RJ - CEP 20230-010

TELEFONE: (21) 90000-3032

HD: AVC isquêmico com hemiparesia à direita.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Filho acompanha nos atendimentos.

SERVIÇOS SOLICITADOS:
- Enfermagem (1x por semana): Curativo, avaliação clínica e orientação à família.
- Nutrição (quinzenal): Plano alimentar para dieta enteral e controle glicêmico.
- Fisioterapia (5x por semana): Fisioterapia motora: fortalecimento, equilíbrio e treino de marcha.

Atenciosamente,
Daniela de Assis Silva
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Unimed%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Unimed%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Enfermagem', 'Curativo, avaliação clínica e orientação à família.', 'Rio de Janeiro', 'RJ', 'Rua do Riachuelo', 'Centro', '1284', NULL, 360.00, 'normal', '1x_semana', 'pendente'),
  (@zz_d, 'Nutrição', 'Plano alimentar para dieta enteral e controle glicêmico.', 'Rio de Janeiro', 'RJ', 'Rua do Riachuelo', 'Centro', '1284', NULL, 200.00, 'normal', 'quinzenal', 'pendente'),
  (@zz_d, 'Fisioterapia', 'Fisioterapia motora: fortalecimento, equilíbrio e treino de marcha.', 'Rio de Janeiro', 'RJ', 'Rua do Riachuelo', 'Centro', '1284', NULL, 3000.00, 'normal', '5x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 114] Hilda Figueiredo Lacerda - 2 especialidades - Tijuca (Zona Norte)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 114] Multidisciplinar - Hilda Figueiredo Lacerda',
  'Hilda Figueiredo Lacerda',
  'Técnico de Enfermagem',
  '7x_semana',
  'urgente',
  5560.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Conde de Bonfim',
  '1321',
  'Apto 1003, Bloco B',
  'Tijuca',
  '20520053',
  'Zona Norte',
  'Rua Conde de Bonfim, 1321 - Apto 1003, Bloco B - Tijuca - Rio de Janeiro/RJ - CEP 20520-053',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 58 anos, Parkinson há 8 anos, rigidez e bradicinesia, quedas recentes, disfagia leve.

Serviços: Técnico de Enfermagem diariamente, Psicologia 1x por semana.

Dispositivos: nenhum. Convênio Bradesco Saúde.',
  'Mora com a esposa. Casa com escadas.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 114]

PAD: Técnico de Enfermagem diariamente + Psicologia 1x por semana.

POSSÍVEL DATA: 13/12/2026
HORA: 15h30

SOLICITANTE: Camila Duarte

NOME DO PACIENTE: Hilda Figueiredo Lacerda

IDADE: 58 anos

CONVÊNIO: Bradesco Saúde

ENDEREÇO: Rua Conde de Bonfim, 1321 - Apto 1003, Bloco B - Tijuca - Rio de Janeiro/RJ - CEP 20520-053

TELEFONE: (21) 90000-3033

HD: Doença de Parkinson em fase moderada.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Mora com a esposa. Casa com escadas.

SERVIÇOS SOLICITADOS:
- Técnico de Enfermagem (diariamente): Plantão 12h: mudança de decúbito, dieta e cuidados gerais.
- Psicologia (1x por semana): Suporte emocional ao paciente e à família cuidadora.

Atenciosamente,
Camila Duarte
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Bradesco%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Bradesco%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Técnico de Enfermagem', 'Plantão 12h: mudança de decúbito, dieta e cuidados gerais.', 'Rio de Janeiro', 'RJ', 'Rua Conde de Bonfim', 'Tijuca', '1321', 'Apto 1003, Bloco B', 5040.00, 'urgente', '7x_semana', 'pendente'),
  (@zz_d, 'Psicologia', 'Suporte emocional ao paciente e à família cuidadora.', 'Rio de Janeiro', 'RJ', 'Rua Conde de Bonfim', 'Tijuca', '1321', 'Apto 1003, Bloco B', 520.00, 'urgente', '1x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 115] Ícaro Guimarães Macedo - 2 especialidades - Botafogo (Zona Sul)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 115] Multidisciplinar - Ícaro Guimarães Macedo',
  'Ícaro Guimarães Macedo',
  'Nutrição',
  'quinzenal',
  'normal',
  1400.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Voluntários da Pátria',
  '1358',
  'Fundos',
  'Botafogo',
  '22270010',
  'Zona Sul',
  'Rua Voluntários da Pátria, 1358 - Fundos - Botafogo - Rio de Janeiro/RJ - CEP 22270-010',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 65 anos, DPOC grave, O2 domiciliar 2 L/min, dispneia aos pequenos esforços.

Serviços: Nutrição quinzenal, Fisioterapia 2x por semana.

Dispositivos: Concentrador de O2. Convênio SulAmérica Saúde.',
  'Ex-tabagista. Apartamento térreo.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 115]

PAD: Nutrição quinzenal + Fisioterapia 2x por semana.

POSSÍVEL DATA: 14/12/2026
HORA: 16h00

SOLICITANTE: Patrícia Gomes

NOME DO PACIENTE: Ícaro Guimarães Macedo

IDADE: 65 anos

CONVÊNIO: SulAmérica Saúde

ENDEREÇO: Rua Voluntários da Pátria, 1358 - Fundos - Botafogo - Rio de Janeiro/RJ - CEP 22270-010

TELEFONE: (21) 90000-3034

HD: DPOC com dependência de oxigênio domiciliar.

DISPOSITIVO: (X) SIM = QUAL? Concentrador de O2  ( ) NÃO

INFORMAÇÕES COMPLEMENTARES: Ex-tabagista. Apartamento térreo.

SERVIÇOS SOLICITADOS:
- Nutrição (quinzenal): Ajuste da dieta e acompanhamento do peso.
- Fisioterapia (2x por semana): Fisioterapia respiratória: higiene brônquica e reexpansão pulmonar.

Atenciosamente,
Patrícia Gomes
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'SulAm%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'SulAm%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Nutrição', 'Ajuste da dieta e acompanhamento do peso.', 'Rio de Janeiro', 'RJ', 'Rua Voluntários da Pátria', 'Botafogo', '1358', 'Fundos', 200.00, 'normal', 'quinzenal', 'pendente'),
  (@zz_d, 'Fisioterapia', 'Fisioterapia respiratória: higiene brônquica e reexpansão pulmonar.', 'Rio de Janeiro', 'RJ', 'Rua Voluntários da Pátria', 'Botafogo', '1358', 'Fundos', 1200.00, 'normal', '2x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 116] Joana Henriques Nogueira - 3 especialidades - Barra da Tijuca (Zona Oeste)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 116] Multidisciplinar - Joana Henriques Nogueira',
  'Joana Henriques Nogueira',
  'Psicologia',
  '1x_semana',
  'baixa',
  6680.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Avenida das Américas',
  '1395',
  'Apto 201',
  'Barra da Tijuca',
  '22640100',
  'Zona Oeste',
  'Avenida das Américas, 1395 - Apto 201 - Barra da Tijuca - Rio de Janeiro/RJ - CEP 22640-100',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 72 anos, pós-operatório de artroplastia total de quadril há 15 dias, carga parcial com andador.

Serviços: Psicologia 1x por semana, Fonoaudiologia 2x por semana, Técnico de Enfermagem diariamente.

Dispositivos: nenhum. Convênio Amil.',
  'Precisa de horário pela manhã.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 116]

PAD: Psicologia 1x por semana + Fonoaudiologia 2x por semana + Técnico de Enfermagem diariamente.

POSSÍVEL DATA: 15/12/2026
HORA: 08h00

SOLICITANTE: Juliana Prado

NOME DO PACIENTE: Joana Henriques Nogueira

IDADE: 72 anos

CONVÊNIO: Amil

ENDEREÇO: Avenida das Américas, 1395 - Apto 201 - Barra da Tijuca - Rio de Janeiro/RJ - CEP 22640-100

TELEFONE: (21) 90000-3035

HD: Pós-operatório de artroplastia de quadril.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Precisa de horário pela manhã.

SERVIÇOS SOLICITADOS:
- Psicologia (1x por semana): Estimulação cognitiva e orientação familiar.
- Fonoaudiologia (2x por semana): Reabilitação da deglutição e adaptação de consistências.
- Técnico de Enfermagem (diariamente): Plantão 12h: mudança de decúbito, dieta e cuidados gerais.

Atenciosamente,
Juliana Prado
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Amil%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Amil%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Psicologia', 'Estimulação cognitiva e orientação familiar.', 'Rio de Janeiro', 'RJ', 'Avenida das Américas', 'Barra da Tijuca', '1395', 'Apto 201', 520.00, 'baixa', '1x_semana', 'pendente'),
  (@zz_d, 'Fonoaudiologia', 'Reabilitação da deglutição e adaptação de consistências.', 'Rio de Janeiro', 'RJ', 'Avenida das Américas', 'Barra da Tijuca', '1395', 'Apto 201', 1120.00, 'baixa', '2x_semana', 'pendente'),
  (@zz_d, 'Técnico de Enfermagem', 'Plantão 12h: mudança de decúbito, dieta e cuidados gerais.', 'Rio de Janeiro', 'RJ', 'Avenida das Américas', 'Barra da Tijuca', '1395', 'Apto 201', 5040.00, 'baixa', '7x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 117] Leandro Irineu Oliveira - 2 especialidades - Catumbi (Centro)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 117] Multidisciplinar - Leandro Irineu Oliveira',
  'Leandro Irineu Oliveira',
  'Fisioterapia',
  '3x_semana',
  'normal',
  2160.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Frei Caneca',
  '1432',
  'Casa 2',
  'Catumbi',
  '20211010',
  'Centro',
  'Rua Frei Caneca, 1432 - Casa 2 - Catumbi - Rio de Janeiro/RJ - CEP 20211-010',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 79 anos, sequela de TCE há 6 meses, déficit motor e cognitivo, acamado parcial.

Serviços: Fisioterapia 3x por semana, Enfermagem 1x por semana.

Dispositivos: GTT. Convênio Porto Seguro Saúde.',
  'Cama hospitalar já instalada.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 117]

PAD: Fisioterapia 3x por semana + Enfermagem 1x por semana.

POSSÍVEL DATA: 16/12/2026
HORA: 09h30

SOLICITANTE: Mariana Oliveira

NOME DO PACIENTE: Leandro Irineu Oliveira

IDADE: 79 anos

CONVÊNIO: Porto Seguro Saúde

ENDEREÇO: Rua Frei Caneca, 1432 - Casa 2 - Catumbi - Rio de Janeiro/RJ - CEP 20211-010

TELEFONE: (21) 90000-3036

HD: Sequela de traumatismo cranioencefálico.

DISPOSITIVO: (X) SIM = QUAL? GTT  ( ) NÃO

INFORMAÇÕES COMPLEMENTARES: Cama hospitalar já instalada.

SERVIÇOS SOLICITADOS:
- Fisioterapia (3x por semana): Fisioterapia motora: fortalecimento, equilíbrio e treino de marcha.
- Enfermagem (1x por semana): Supervisão, troca de dispositivos e controle de sinais vitais.

Atenciosamente,
Mariana Oliveira
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Porto%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Porto%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Fisioterapia', 'Fisioterapia motora: fortalecimento, equilíbrio e treino de marcha.', 'Rio de Janeiro', 'RJ', 'Rua Frei Caneca', 'Catumbi', '1432', 'Casa 2', 1800.00, 'normal', '3x_semana', 'pendente'),
  (@zz_d, 'Enfermagem', 'Supervisão, troca de dispositivos e controle de sinais vitais.', 'Rio de Janeiro', 'RJ', 'Rua Frei Caneca', 'Catumbi', '1432', 'Casa 2', 360.00, 'normal', '1x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 118] Marta Junqueira Albuquerque - 3 especialidades - Méier (Zona Norte)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 118] Multidisciplinar - Marta Junqueira Albuquerque',
  'Marta Junqueira Albuquerque',
  'Fonoaudiologia',
  '1x_semana',
  'urgente',
  6120.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Dias da Cruz',
  '1469',
  NULL,
  'Méier',
  '20720011',
  'Zona Norte',
  'Rua Dias da Cruz, 1469 - Méier - Rio de Janeiro/RJ - CEP 20720-011',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 86 anos, diabetes tipo 2 descompensado, úlcera plantar em cicatrização, insulinodependente.

Serviços: Fonoaudiologia 1x por semana, Técnico de Enfermagem diariamente, Psicologia 1x por semana.

Dispositivos: nenhum. Convênio Prevent Senior.',
  'Família pede orientação sobre alimentação.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 118]

PAD: Fonoaudiologia 1x por semana + Técnico de Enfermagem diariamente + Psicologia 1x por semana.

POSSÍVEL DATA: 17/12/2026
HORA: 10h00

SOLICITANTE: Fernanda Ribeiro Santos

NOME DO PACIENTE: Marta Junqueira Albuquerque

IDADE: 86 anos

CONVÊNIO: Prevent Senior

ENDEREÇO: Rua Dias da Cruz, 1469 - Méier - Rio de Janeiro/RJ - CEP 20720-011

TELEFONE: (21) 90000-3037

HD: Diabetes com lesão de pé diabético.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Família pede orientação sobre alimentação.

SERVIÇOS SOLICITADOS:
- Fonoaudiologia (1x por semana): Estimulação da linguagem e da comunicação.
- Técnico de Enfermagem (diariamente): Plantão diurno 12h: higiene, alimentação e administração de medicação.
- Psicologia (1x por semana): Estimulação cognitiva e orientação familiar.

Atenciosamente,
Fernanda Ribeiro Santos
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Prevent%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Prevent%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Fonoaudiologia', 'Estimulação da linguagem e da comunicação.', 'Rio de Janeiro', 'RJ', 'Rua Dias da Cruz', 'Méier', '1469', NULL, 560.00, 'urgente', '1x_semana', 'pendente'),
  (@zz_d, 'Técnico de Enfermagem', 'Plantão diurno 12h: higiene, alimentação e administração de medicação.', 'Rio de Janeiro', 'RJ', 'Rua Dias da Cruz', 'Méier', '1469', NULL, 5040.00, 'urgente', '7x_semana', 'pendente'),
  (@zz_d, 'Psicologia', 'Estimulação cognitiva e orientação familiar.', 'Rio de Janeiro', 'RJ', 'Rua Dias da Cruz', 'Méier', '1469', NULL, 520.00, 'urgente', '1x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 119] Nelson Lacerda Barreto - 2 especialidades - Ipanema (Zona Sul)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 119] Multidisciplinar - Nelson Lacerda Barreto',
  'Nelson Lacerda Barreto',
  'Nutrição',
  'quinzenal',
  'normal',
  2000.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Rua Visconde de Pirajá',
  '1506',
  'Apto 1003, Bloco B',
  'Ipanema',
  '22410002',
  'Zona Sul',
  'Rua Visconde de Pirajá, 1506 - Apto 1003, Bloco B - Ipanema - Rio de Janeiro/RJ - CEP 22410-002',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 60 anos, ELA com 2 anos de evolução, fraqueza nos quatro membros, BiPAP noturno.

Serviços: Nutrição quinzenal, Fisioterapia 3x por semana.

Dispositivos: BiPAP noturno. Convênio NotreDame Intermédica.',
  'Troca de prestador. Família muito presente.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 119]

PAD: Nutrição quinzenal + Fisioterapia 3x por semana.

POSSÍVEL DATA: 18/12/2026
HORA: 13h30

SOLICITANTE: Daniela de Assis Silva

NOME DO PACIENTE: Nelson Lacerda Barreto

IDADE: 60 anos

CONVÊNIO: NotreDame Intermédica

ENDEREÇO: Rua Visconde de Pirajá, 1506 - Apto 1003, Bloco B - Ipanema - Rio de Janeiro/RJ - CEP 22410-002

TELEFONE: (21) 90000-3038

HD: Esclerose lateral amiotrófica (ELA).

DISPOSITIVO: (X) SIM = QUAL? BiPAP noturno  ( ) NÃO

INFORMAÇÕES COMPLEMENTARES: Troca de prestador. Família muito presente.

SERVIÇOS SOLICITADOS:
- Nutrição (quinzenal): Ajuste da dieta e acompanhamento do peso.
- Fisioterapia (3x por semana): Fisioterapia respiratória: higiene brônquica e reexpansão pulmonar.

Atenciosamente,
Daniela de Assis Silva
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Notre%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Notre%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Nutrição', 'Ajuste da dieta e acompanhamento do peso.', 'Rio de Janeiro', 'RJ', 'Rua Visconde de Pirajá', 'Ipanema', '1506', 'Apto 1003, Bloco B', 200.00, 'normal', 'quinzenal', 'pendente'),
  (@zz_d, 'Fisioterapia', 'Fisioterapia respiratória: higiene brônquica e reexpansão pulmonar.', 'Rio de Janeiro', 'RJ', 'Rua Visconde de Pirajá', 'Ipanema', '1506', 'Apto 1003, Bloco B', 1800.00, 'normal', '3x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- [TESTE 120] Odete Macedo Cardoso - 2 especialidades - Freguesia de Jacarepaguá (Zona Oeste)
INSERT INTO demands (title, patient_name, specialty, frequency, urgency, procedure_value, status,
  location_city, location_state, location_street, location_number, location_complement, location_neighborhood,
  location_zip, location_zone, location_raw, origin_email, ai_summary, captation_note, description,
  has_multiple_requests, health_insurer_id, client_id, created_at, updated_at)
VALUES (
  '[TESTE 120] Multidisciplinar - Odete Macedo Cardoso',
  'Odete Macedo Cardoso',
  'Técnico de Enfermagem',
  '7x_semana',
  'baixa',
  5560.00,
  'aguardando_captacao',
  'Rio de Janeiro',
  'RJ',
  'Estrada dos Três Rios',
  '1543',
  'Fundos',
  'Freguesia de Jacarepaguá',
  '22745005',
  'Zona Oeste',
  'Estrada dos Três Rios, 1543 - Fundos - Freguesia de Jacarepaguá - Rio de Janeiro/RJ - CEP 22745-005',
  'lucas.vacari+operadora@lrvweb.com.br',
  'Paciente de 67 anos, Alzheimer moderado, desorientação, agitação ao entardecer, deambula com supervisão.

Serviços: Técnico de Enfermagem diariamente, Psicologia 1x por semana.

Dispositivos: nenhum. Convênio Hapvida.',
  'Família pede profissional com experiência em demência.',
  'COMUNICADO DE PROSPECÇÃO [CARD DE TESTE 120]

PAD: Técnico de Enfermagem diariamente + Psicologia 1x por semana.

POSSÍVEL DATA: 19/12/2026
HORA: 14h00

SOLICITANTE: Camila Duarte

NOME DO PACIENTE: Odete Macedo Cardoso

IDADE: 67 anos

CONVÊNIO: Hapvida

ENDEREÇO: Estrada dos Três Rios, 1543 - Fundos - Freguesia de Jacarepaguá - Rio de Janeiro/RJ - CEP 22745-005

TELEFONE: (21) 90000-3039

HD: Doença de Alzheimer em fase moderada.

DISPOSITIVO: ( ) SIM  (X) NÃO

INFORMAÇÕES COMPLEMENTARES: Família pede profissional com experiência em demência.

SERVIÇOS SOLICITADOS:
- Técnico de Enfermagem (diariamente): Plantão 12h: mudança de decúbito, dieta e cuidados gerais.
- Psicologia (1x por semana): Suporte emocional ao paciente e à família cuidadora.

Atenciosamente,
Camila Duarte
Assistente de Operações',
  1,
  (SELECT hi.id FROM health_insurers hi WHERE hi.name LIKE 'Hapvida%' ORDER BY hi.is_active DESC, hi.id LIMIT 1),
  (SELECT hi2.client_id FROM health_insurers hi2 WHERE hi2.name LIKE 'Hapvida%' ORDER BY hi2.is_active DESC, hi2.id LIMIT 1),
  NOW(),
  NOW()
);
SET @zz_d = LAST_INSERT_ID();
INSERT INTO demand_sub_requests (demand_id, specialty, description, location_city, location_state, location_street,
  location_neighborhood, location_number, location_complement, procedure_value, urgency, frequency, status) VALUES
  (@zz_d, 'Técnico de Enfermagem', 'Plantão 12h: mudança de decúbito, dieta e cuidados gerais.', 'Rio de Janeiro', 'RJ', 'Estrada dos Três Rios', 'Freguesia de Jacarepaguá', '1543', 'Fundos', 5040.00, 'baixa', '7x_semana', 'pendente'),
  (@zz_d, 'Psicologia', 'Suporte emocional ao paciente e à família cuidadora.', 'Rio de Janeiro', 'RJ', 'Estrada dos Três Rios', 'Freguesia de Jacarepaguá', '1543', 'Fundos', 520.00, 'baixa', '1x_semana', 'pendente');
INSERT INTO demand_status_logs (demand_id, old_status, new_status, user_id, note) VALUES (@zz_d, NULL, 'aguardando_captacao', NULL, 'card de teste criado via SQL (lote 81-120)');

-- =============================================================================
-- RESULTADO
-- =============================================================================
SELECT d.id, d.title AS titulo, d.location_neighborhood AS bairro, d.location_zone AS zona,
       (SELECT GROUP_CONCAT(s.specialty ORDER BY s.id SEPARATOR ', ') FROM demand_sub_requests s WHERE s.demand_id = d.id) AS especialidades,
       hi.name AS operadora
FROM demands d
LEFT JOIN health_insurers hi ON hi.id = d.health_insurer_id
WHERE d.title LIKE '[TESTE %]%' AND CAST(SUBSTRING_INDEX(SUBSTRING(d.title, 8), ']', 1) AS UNSIGNED) BETWEEN 81 AND 120
ORDER BY d.id;

-- PARA APAGAR SÓ ESTE LOTE DEPOIS (rodar separado, se precisar):
--   CREATE TEMPORARY TABLE zz_lote AS SELECT id FROM demands
--     WHERE title LIKE '[TESTE %]%' AND CAST(SUBSTRING_INDEX(SUBSTRING(title, 8), ']', 1) AS UNSIGNED) BETWEEN 81 AND 120;
--   DELETE FROM demand_sub_requests WHERE demand_id IN (SELECT id FROM zz_lote);
--   DELETE FROM demand_status_logs WHERE demand_id IN (SELECT id FROM zz_lote);
--   DELETE FROM demands WHERE id IN (SELECT id FROM zz_lote);
