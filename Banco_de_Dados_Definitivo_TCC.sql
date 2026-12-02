-- ============================================================================
--  ACESSO+  —  BANCO DE DADOS DEFINITIVO (TCC)
--  Convênio médico voltado para pessoas com deficiência
--
--  Curso......: Técnico em Desenvolvimento de Sistemas
--  Instituição: Etec Lauro Gomes — São Bernardo do Campo/SP
--  SGBD.......: PostgreSQL (hospedado no Supabase)
--
--  COMO EXECUTAR:
--    1. Acesse o painel do Supabase do projeto.
--    2. Menu lateral: "SQL Editor".
--    3. Cole este arquivo inteiro e clique em "Run".
--  Este script é completo e idempotente: pode ser executado mais de uma vez
--  sem gerar erro nem apagar dados (usa CREATE TABLE IF NOT EXISTS / ON CONFLICT).
--
--  OBSERVAÇÃO: o PostgreSQL guarda os nomes sem aspas em minúsculas
--  (id_user, cadastro_users...). A camada PHP (conexao.php) devolve os nomes
--  originais para a aplicação. O site e o aplicativo Android usam este MESMO banco.
-- ============================================================================


-- ----------------------------------------------------------------------------
-- TABELA 1 — PLANOS
-- Planos do convênio oferecidos ao beneficiário (tabela de domínio).
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Planos (
    Id_Plano   SERIAL        PRIMARY KEY,                 -- identificador do plano
    Nome_Plano VARCHAR(100)  NOT NULL UNIQUE,             -- Essencial, Plus, Premium
    Preco      NUMERIC(10,2) NOT NULL                     -- mensalidade em reais
);

-- Dados iniciais (os mesmos valores exibidos na página de Planos do site)
INSERT INTO Planos (Id_Plano, Nome_Plano, Preco) VALUES
    (1, 'Essencial',  89.90),
    (2, 'Plus',      149.90),
    (3, 'Premium',   219.90)
ON CONFLICT DO NOTHING;

-- Acerta o contador do SERIAL para o próximo id continuar após os planos inseridos
SELECT setval(pg_get_serial_sequence('planos', 'id_plano'), (SELECT MAX(Id_Plano) FROM Planos));


-- ----------------------------------------------------------------------------
-- TABELA 2 — CADASTRO_USERS (Pacientes / beneficiários)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Cadastro_Users (
    Id_User            SERIAL        PRIMARY KEY,
    Nome_User          VARCHAR(255)  NOT NULL,
    Dta_Nasc_User      DATE          NOT NULL,
    Genero_User        VARCHAR(50)   NOT NULL,
    CPF_User           VARCHAR(15)   NOT NULL UNIQUE,      -- CPF (somente dígitos)
    Est_Civil_User     VARCHAR(50)   NOT NULL,
    Num_Tel_User       VARCHAR(20)   NOT NULL,
    CEP_User           VARCHAR(10)   NOT NULL,
    Numero_User        VARCHAR(10)   NOT NULL,
    Rua_User           VARCHAR(255),
    Bairro_User        VARCHAR(100),
    Cidade_User        VARCHAR(100),
    Latitude_User      VARCHAR(50),                        -- preenchido pelo CEP (Nominatim) — usado no mapa
    Longitude_User     VARCHAR(50),
    Email_User         VARCHAR(255)  NOT NULL UNIQUE,
    Senha_User         VARCHAR(255)  NOT NULL,             -- hash bcrypt (nunca em texto puro)
    Id_Plano           INT           REFERENCES Planos(Id_Plano),
    Status_Pagamento   VARCHAR(50)   DEFAULT 'Pendente',   -- 'Pendente' | 'Ativo'
    -- Recuperação de senha (link enviado por e-mail)
    Token_Senha        VARCHAR(100)  NULL,
    Expiracao_Token    TIMESTAMP     NULL,
    -- Verificação em duas etapas do aplicativo (código de 6 dígitos por e-mail)
    Dois_Fatores       BOOLEAN       DEFAULT FALSE,        -- 2FA ligado/desligado
    Codigo_Verificacao VARCHAR(255)  NULL,                 -- hash do código de 6 dígitos
    Finalidade_Codigo  VARCHAR(20)   NULL,                 -- 'login' | 'recuperar_senha'
    Expiracao_Codigo   TIMESTAMP     NULL,
    Tentativas_Codigo  INT           DEFAULT 0,            -- tentativas erradas do código
    Envio_Codigo       TIMESTAMP     NULL                  -- horário do último envio (limita reenvio)
);


-- ----------------------------------------------------------------------------
-- TABELA 3 — CADASTRO_PROFISSIONAIS (Médicos e terapeutas da rede credenciada)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Cadastro_Profissionais (
    Id_Profissional            SERIAL        PRIMARY KEY,
    Nome_Profissional          VARCHAR(255)  NOT NULL,
    Email_Profissional         VARCHAR(255)  NOT NULL UNIQUE,
    CPF_Profissional           VARCHAR(14)   NOT NULL UNIQUE,
    Registro_Profissional      VARCHAR(50)   NOT NULL UNIQUE,  -- CRM, CREFITO, CRP, etc.
    UF_Registro_Profissional   VARCHAR(2)    NOT NULL,
    CEP_Profissional           VARCHAR(10)   NOT NULL,
    Numero_Profissional        VARCHAR(10)   NOT NULL,
    Rua_Profissional           VARCHAR(255),
    Bairro_Profissional        VARCHAR(100),
    Cidade_Profissional        VARCHAR(100),
    Latitude_Profissional      VARCHAR(50),                    -- localização no mapa da rede credenciada
    Longitude_Profissional     VARCHAR(50),
    Especialidade_Profissional VARCHAR(100)  NOT NULL,
    Dta_Nasc_Profissional      DATE          NOT NULL,
    Genero_Profissional        VARCHAR(50)   NOT NULL,
    Num_Tel_Profissional       VARCHAR(20)   NOT NULL,
    Senha_Profissional         VARCHAR(255)  NOT NULL,         -- hash bcrypt
    Token_Senha                VARCHAR(100)  NULL,             -- recuperação de senha
    Expiracao_Token            TIMESTAMP     NULL
);


-- ----------------------------------------------------------------------------
-- TABELA 4 — CONSULTAS (Agendamentos e bloqueios de agenda)
-- Id_User NULL = horário bloqueado pelo profissional (férias/indisponibilidade).
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Consultas (
    Id_Consulta           SERIAL     PRIMARY KEY,
    Id_User               INT        NULL REFERENCES Cadastro_Users(Id_User)         ON DELETE CASCADE,
    Id_Profissional       INT        NOT NULL REFERENCES Cadastro_Profissionais(Id_Profissional) ON DELETE CASCADE,
    Data_Consulta         DATE       NOT NULL,
    Hora_Consulta         TIME       NOT NULL,
    Status_Consulta       VARCHAR(50) DEFAULT 'Pendente',   -- Pendente | Confirmado | Realizada | Cancelada | Bloqueado
    Observacoes_Medico    TEXT,                              -- prontuário preenchido após o atendimento
    Data_Criacao_Consulta TIMESTAMP   DEFAULT CURRENT_TIMESTAMP
);


-- ----------------------------------------------------------------------------
-- TABELA 5 — MENSAGENS_CONTATO (formulário "Fale Conosco" do site)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Mensagens_Contato (
    Id_Mensagem      SERIAL       PRIMARY KEY,
    Nome_Contato     VARCHAR(255) NOT NULL,
    Email_Contato    VARCHAR(255) NOT NULL,
    Assunto_Contato  VARCHAR(150) NOT NULL,
    Mensagem_Contato TEXT         NOT NULL,
    Data_Envio       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    Lida             BOOLEAN      DEFAULT FALSE
);


-- ----------------------------------------------------------------------------
-- TABELA 6 — FATURAS (mensalidades pagas pelo Mercado Pago — área Financeiro)
-- Descricao vazia = mensalidade do mês; preenchida = diferença de troca de plano.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Faturas (
    Id_Fatura       SERIAL        PRIMARY KEY,
    Id_User         INT           NOT NULL REFERENCES Cadastro_Users(Id_User) ON DELETE CASCADE,
    Mes_Referencia  VARCHAR(7)    NOT NULL,              -- formato MM/AAAA (ex.: 11/2026)
    Valor           NUMERIC(10,2) NOT NULL,
    Data_Vencimento DATE          NOT NULL,
    Status_Fatura   VARCHAR(50)   DEFAULT 'Pendente',    -- Pendente | Pago
    Id_Pagamento_MP VARCHAR(100)  NULL,                  -- id do pagamento no Mercado Pago (comprovante)
    Data_Pagamento  TIMESTAMP     NULL,
    Descricao       VARCHAR(150)  NULL
);


-- ----------------------------------------------------------------------------
-- ÍNDICES
-- ----------------------------------------------------------------------------
-- Garante no máximo UMA mensalidade por paciente por mês
-- (as faturas de diferença de troca de plano ficam fora desta regra).
CREATE UNIQUE INDEX IF NOT EXISTS idx_faturas_mensalidade
    ON Faturas (Id_User, Mes_Referencia) WHERE Descricao IS NULL;

-- Acelera a busca de horários livres e da agenda do profissional
CREATE INDEX IF NOT EXISTS idx_consultas_profissional_data ON Consultas (Id_Profissional, Data_Consulta);
CREATE INDEX IF NOT EXISTS idx_consultas_user              ON Consultas (Id_User);


-- ----------------------------------------------------------------------------
-- SEGURANÇA (Row Level Security)
-- O site e o app acessam o banco SOMENTE pela aplicação PHP (usuário postgres).
-- Ativar o RLS sem políticas bloqueia o acesso direto pela API pública do
-- Supabase (chave anônima), protegendo os dados dos beneficiários.
-- ----------------------------------------------------------------------------
ALTER TABLE Planos                ENABLE ROW LEVEL SECURITY;
ALTER TABLE Cadastro_Users        ENABLE ROW LEVEL SECURITY;
ALTER TABLE Cadastro_Profissionais ENABLE ROW LEVEL SECURITY;
ALTER TABLE Consultas             ENABLE ROW LEVEL SECURITY;
ALTER TABLE Mensagens_Contato     ENABLE ROW LEVEL SECURITY;
ALTER TABLE Faturas               ENABLE ROW LEVEL SECURITY;

-- ============================================================================
--  FIM DO SCRIPT — banco pronto para uso pelo site e pelo aplicativo Android.
-- ============================================================================
