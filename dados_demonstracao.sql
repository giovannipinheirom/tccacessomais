-- ============================================================================
-- Dados de DEMONSTRAÇÃO do Acesso+ (apresentação do TCC)
-- Como usar: Supabase > SQL Editor > cole tudo > Run.
-- Pode rodar mais de uma vez: usa ON CONFLICT DO NOTHING (não duplica).
--
-- Observação: o site está em "modo apresentação", então QUALQUER senha entra
-- nessas contas. A senha gravada aqui é "Acesso123!" (serve quando o modo for desligado).
-- Todos os profissionais ficam perto da Etec Lauro Gomes (Rudge Ramos, São Bernardo do Campo).
-- ============================================================================

-- PACIENTE de demonstração (plano Plus, já ATIVO para poder agendar na hora)
-- Login do paciente: CPF 390.415.728-05
INSERT INTO Cadastro_Users
    (Nome_User, Dta_Nasc_User, Genero_User, CPF_User, Est_Civil_User, Num_Tel_User,
     CEP_User, Numero_User, Rua_User, Bairro_User, Cidade_User, Latitude_User, Longitude_User,
     Email_User, Senha_User, Id_Plano, Status_Pagamento)
VALUES
    ('Maria Aparecida Souza', '1990-04-12', 'Feminino', '39041572805', 'casado(a)', '(11) 98888-7777',
     '09780-110', '171', 'Rua Áurea', 'Rudge Ramos', 'São Bernardo do Campo', '-23.6508', '-46.5614',
     'maria.demo@acessomais.com', '$2y$10$IiPkH6CYEH98VbheWJ7LhebTKk8CllWv4WoPWyNfEfu/MdMYTtcjW', 2, 'Ativo')
ON CONFLICT DO NOTHING;

-- PROFISSIONAIS credenciados perto da Etec Lauro Gomes
-- Login de qualquer um: pelo CPF correspondente (ver coluna CPF_Profissional)
INSERT INTO Cadastro_Profissionais
    (Nome_Profissional, Email_Profissional, CPF_Profissional, Registro_Profissional, UF_Registro_Profissional,
     CEP_Profissional, Numero_Profissional, Rua_Profissional, Bairro_Profissional, Cidade_Profissional,
     Latitude_Profissional, Longitude_Profissional, Especialidade_Profissional,
     Dta_Nasc_Profissional, Genero_Profissional, Num_Tel_Profissional, Senha_Profissional)
VALUES
    ('Ana Beatriz Rocha',   'ana.rocha@acessomais.com',   '28471639564', 'CREFITO-3/12345', 'SP',
     '09780-120', '250', 'Rua Marechal Deodoro',  'Rudge Ramos',  'São Bernardo do Campo', '-23.6535', '-46.5585', 'Fisioterapia',
     '1985-02-02', 'Feminino',  '(11) 4330-1001', '$2y$10$IiPkH6CYEH98VbheWJ7LhebTKk8CllWv4WoPWyNfEfu/MdMYTtcjW'),

    ('Rafael Nunes',        'rafael.nunes@acessomais.com','51723890405', 'CRM/SP 112233',   'SP',
     '09781-000', '90',  'Avenida Caminho do Mar',  'Rudge Ramos',  'São Bernardo do Campo', '-23.6480', '-46.5640', 'Neurologia',
     '1980-07-10', 'Masculino', '(11) 4330-1002', '$2y$10$IiPkH6CYEH98VbheWJ7LhebTKk8CllWv4WoPWyNfEfu/MdMYTtcjW'),

    ('Carla Menezes',       'carla.menezes@acessomais.com','62814937022','CRFa 6-7788',      'SP',
     '09720-000', '40',  'Rua Jurubatuba',          'Centro',       'São Bernardo do Campo', '-23.6610', '-46.5650', 'Fonoaudiologia',
     '1988-11-21', 'Feminino',  '(11) 4330-1003', '$2y$10$IiPkH6CYEH98VbheWJ7LhebTKk8CllWv4WoPWyNfEfu/MdMYTtcjW'),

    ('Thiago Prado',        'thiago.prado@acessomais.com','19305724841', 'CRM/SP 445566',   'SP',
     '09750-000', '500', 'Avenida Kennedy',         'Jardim do Mar','São Bernardo do Campo', '-23.6700', '-46.5700', 'Ortopedia',
     '1979-05-30', 'Masculino', '(11) 4330-1004', '$2y$10$IiPkH6CYEH98VbheWJ7LhebTKk8CllWv4WoPWyNfEfu/MdMYTtcjW'),

    ('Juliana Alves',       'juliana.alves@acessomais.com','47290531841','CREFITO-3/22446',  'SP',
     '09530-000', '120', 'Rua Santo Antônio',       'Santo Antônio','São Caetano do Sul',    '-23.6450', '-46.5450', 'Terapia Ocupacional',
     '1991-09-14', 'Feminino',  '(11) 4330-1005', '$2y$10$IiPkH6CYEH98VbheWJ7LhebTKk8CllWv4WoPWyNfEfu/MdMYTtcjW'),

    ('Marcos Vinícius Dias','marcos.dias@acessomais.com', '30582719488', 'CRP 06/99887',    'SP',
     '09560-000', '77',  'Rua Alegre',              'Santa Paula',  'São Caetano do Sul',    '-23.6280', '-46.5560', 'Psicologia',
     '1983-03-03', 'Masculino', '(11) 4330-1006', '$2y$10$IiPkH6CYEH98VbheWJ7LhebTKk8CllWv4WoPWyNfEfu/MdMYTtcjW'),

    ('Patrícia Gomes',      'patricia.gomes@acessomais.com','86143097593','CRM/SP 778899',   'SP',
     '09015-000', '300', 'Rua Coronel Oliveira Lima','Centro',      'Santo André',           '-23.6639', '-46.5383', 'Oftalmologia',
     '1982-12-05', 'Feminino',  '(11) 4330-1007', '$2y$10$IiPkH6CYEH98VbheWJ7LhebTKk8CllWv4WoPWyNfEfu/MdMYTtcjW')
ON CONFLICT DO NOTHING;

-- ============================================================================
-- Fim dos dados de demonstração.
-- ============================================================================
