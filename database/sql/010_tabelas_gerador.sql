/* =============================================================================
   010_tabelas_gerador.sql — tabelas novas da fila do gerador (spec, seção 7)
   FONTE DE VERDADE: as migrations em database/migrations/gerador/; este script é a rota SSMS equivalente (os dois andam juntos).
   -----------------------------------------------------------------------------
   ORDEM DOS SCRIPTS
     fase sombra : 010 → 011 → 020 → 030 (@MODO = 'SOMBRA')
     virada      : 040 (só se D1 aprovado, com @SO_MOSTRAR = 0) → 032 → 030 (@MODO = 'PRODUCAO', com @CORTE) → 031
     volta atrás : 099 (remoções definitivas: 099b, só com ok do Lucas)

   O QUE FAZ
     Cria em PROMOFARMA_API, só se ainda não existirem:
       - GERADOR_LOJAS, GERADOR_CICLOS, GERADOR_NOTIFICACOES, GERADOR_LOTES,
         GERADOR_GONDOLA_VIGENTE, GERADOR_LOTE_REQUISICOES;
       - as tabelas da fila e do cache do Laravel (conexão sqlsrv_secondary):
         jobs, job_batches, failed_jobs, cache, cache_locks — com a mesma forma
         das migrations padrão do Laravel (database/migrations/0001_01_01_*).
     Não apaga, não altera e não renomeia nada que já exista. Pode rodar de novo:
     cada CREATE e cada índice tem o seu IF NOT EXISTS.

   QUANDO RODAR
     Primeiro script da fase sombra, antes de subir os containers da fila.

   DECISÕES
     - Datas em datetime2(3): o login do app está em português e lê 'Y-m-d' em
       datetime como ano-dia-mês; datetime2 não tem esse problema.
     - STATUS, MODO, TIPO e ORIGEM sem CHECK: o código usa valores como
       DESFEITA, ENVIO_INCERTO e SOMBRA e pode ganhar outros (enums em
       app/Enums/Gerador).
     - LOJA em int (o app trata como int; no ERP é numeric(15,0), cabe).
     - HORA_LIBERACAO em time(0): o app lê '07:00:00' (RegraLiberacao aceita).

   ATENÇÃO — RCSI DESLIGADO
     PROMOFARMA_API está com READ_COMMITTED_SNAPSHOT = OFF (conferência 001).
     Enquanto uma loja está sendo liberada, as gravações em REQUISICOES_* e nas
     tabelas GERADOR_* seguram os leitores (PriceHub, /download) até o COMMIT.
     O app mantém essas transações curtas. NÃO mudar a opção do banco aqui.
   ============================================================================= */

USE PROMOFARMA_API;
GO

/* -----------------------------------------------------------------------------
   ANTES — quais tabelas já existem (rodar e guardar o resultado)
   ----------------------------------------------------------------------------- */
WITH esperadas AS (
    SELECT nome
    FROM (VALUES
        (N'GERADOR_LOJAS'), (N'GERADOR_CICLOS'), (N'GERADOR_NOTIFICACOES'),
        (N'GERADOR_LOTES'), (N'GERADOR_GONDOLA_VIGENTE'), (N'GERADOR_LOTE_REQUISICOES'),
        (N'jobs'), (N'job_batches'), (N'failed_jobs'), (N'cache'), (N'cache_locks')
    ) AS v (nome)
),
existentes AS (
    SELECT t.name AS nome, t.create_date
    FROM sys.tables AS t
    WHERE t.schema_id = SCHEMA_ID(N'dbo')
)
SELECT
    e.nome,
    CASE WHEN x.nome IS NULL THEN 'NAO EXISTE (sera criada)' ELSE 'JA EXISTE (fica como esta)' END AS situacao,
    x.create_date
FROM esperadas AS e
LEFT JOIN existentes AS x ON x.nome = e.nome
ORDER BY e.nome;
GO

/* -----------------------------------------------------------------------------
   GERADOR_LOJAS — parâmetros por loja (carga no 011)
   ----------------------------------------------------------------------------- */
IF OBJECT_ID(N'dbo.GERADOR_LOJAS', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.GERADOR_LOJAS (
        LOJA            int          NOT NULL,
        HORA_LIBERACAO  time(0)      NOT NULL CONSTRAINT DF_GERADOR_LOJAS_HORA  DEFAULT ('07:00'),
        ATIVA           char(1)      NULL     CONSTRAINT DF_GERADOR_LOJAS_ATIVA DEFAULT ('S'),
        ATUALIZADO_EM   datetime2(3) NULL     CONSTRAINT DF_GERADOR_LOJAS_ATUALIZADO DEFAULT (SYSDATETIME()),
        CONSTRAINT PK_GERADOR_LOJAS PRIMARY KEY CLUSTERED (LOJA)
    );
END;
GO

/* -----------------------------------------------------------------------------
   GERADOR_CICLOS — uma linha por execução do passo publicar (030)
   ----------------------------------------------------------------------------- */
IF OBJECT_ID(N'dbo.GERADOR_CICLOS', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.GERADOR_CICLOS (
        CICLO_ID          int IDENTITY(1, 1) NOT NULL,
        INICIO            datetime2(3) NULL,
        FIM               datetime2(3) NULL,
        LOTES_PUBLICADOS  int          NOT NULL CONSTRAINT DF_GERADOR_CICLOS_LOTES DEFAULT (0),
        CONSTRAINT PK_GERADOR_CICLOS PRIMARY KEY CLUSTERED (CICLO_ID)
    );
END;
GO
-- Vigia: último ciclo fechado (ORDER BY FIM DESC); LotesLiberaveis: primeiro ciclo com INICIO >= H
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID(N'dbo.GERADOR_CICLOS') AND name = N'IX_GERADOR_CICLOS_INICIO')
    CREATE NONCLUSTERED INDEX IX_GERADOR_CICLOS_INICIO ON dbo.GERADOR_CICLOS (INICIO) INCLUDE (FIM);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID(N'dbo.GERADOR_CICLOS') AND name = N'IX_GERADOR_CICLOS_FIM')
    CREATE NONCLUSTERED INDEX IX_GERADOR_CICLOS_FIM ON dbo.GERADOR_CICLOS (FIM);
GO

/* -----------------------------------------------------------------------------
   GERADOR_NOTIFICACOES — uma por loja a cada liberação
   STATUS: MONTANDO, ENVIADA, ERRO, ENVIO_INCERTO, VAZIA, SOMBRA, DESFEITA (sem CHECK)
   ----------------------------------------------------------------------------- */
IF OBJECT_ID(N'dbo.GERADOR_NOTIFICACOES', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.GERADOR_NOTIFICACOES (
        NOTIFICACAO_ID  int IDENTITY(1, 1) NOT NULL,
        LOJA            int           NOT NULL,
        MODO            varchar(20)   NOT NULL,
        TIPO            varchar(20)   NOT NULL,
        STATUS          varchar(20)   NOT NULL,
        CRIADA_EM       datetime2(3)  NULL CONSTRAINT DF_GERADOR_NOTIFICACOES_CRIADA DEFAULT (SYSDATETIME()),
        ENVIADA_EM      datetime2(3)  NULL,
        TENTATIVAS      int           NOT NULL CONSTRAINT DF_GERADOR_NOTIFICACOES_TENTATIVAS DEFAULT (0),
        ERRO_MSG        nvarchar(max) NULL,
        RESPOSTA        nvarchar(200) NULL,
        CONSTRAINT PK_GERADOR_NOTIFICACOES PRIMARY KEY CLUSTERED (NOTIFICACAO_ID)
    );
END;
GO
-- Despachante e vigia: STATUS + CRIADA_EM; notificação da manhã por loja: LOJA + CRIADA_EM
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID(N'dbo.GERADOR_NOTIFICACOES') AND name = N'IX_GERADOR_NOTIFICACOES_STATUS')
    CREATE NONCLUSTERED INDEX IX_GERADOR_NOTIFICACOES_STATUS ON dbo.GERADOR_NOTIFICACOES (STATUS, CRIADA_EM) INCLUDE (LOJA, MODO, TIPO, TENTATIVAS);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID(N'dbo.GERADOR_NOTIFICACOES') AND name = N'IX_GERADOR_NOTIFICACOES_LOJA')
    CREATE NONCLUSTERED INDEX IX_GERADOR_NOTIFICACOES_LOJA ON dbo.GERADOR_NOTIFICACOES (LOJA, CRIADA_EM) INCLUDE (MODO, TIPO, STATUS);
GO

/* -----------------------------------------------------------------------------
   GERADOR_LOTES — a fila e o histórico (1 linha por lote do ERP × loja × origem × modo)
   STATUS: PENDENTE, PREPARANDO, PREPARADO, LIBERADO, SUBSTITUIDO, SEM_ITENS, ERRO (sem CHECK)
   ----------------------------------------------------------------------------- */
IF OBJECT_ID(N'dbo.GERADOR_LOTES', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.GERADOR_LOTES (
        LOTE_ID           int IDENTITY(1, 1) NOT NULL,
        LOTE_ERP          numeric(15, 0) NOT NULL,   -- ETIQUETA_PLACAS_RESULTADO.IMPRESSAO_ETIQUETA_PLACA
        LOJA              int            NOT NULL,
        ORIGEM            varchar(20)    NOT NULL,   -- GONDOLA | PLACA | PROMOCLUBE
        CICLO_ID          int            NULL,
        MODO              varchar(20)    NOT NULL,   -- SOMBRA | PRODUCAO
        STATUS            varchar(20)    NOT NULL CONSTRAINT DF_GERADOR_LOTES_STATUS DEFAULT ('PENDENTE'),
        LIBERAR_A_PARTIR  date           NULL,
        TENTATIVAS        int            NOT NULL CONSTRAINT DF_GERADOR_LOTES_TENTATIVAS DEFAULT (0),
        ERRO_MSG          nvarchar(max)  NULL,
        PUBLICADO_EM      datetime2(3)   NULL,
        PREPARADO_EM      datetime2(3)   NULL,
        LIBERADO_EM       datetime2(3)   NULL,
        NOTIFICACAO_ID    int            NULL,
        CONSTRAINT PK_GERADOR_LOTES PRIMARY KEY CLUSTERED (LOTE_ID),
        CONSTRAINT UQ_GERADOR_LOTES_CHAVE UNIQUE NONCLUSTERED (LOTE_ERP, LOJA, ORIGEM, MODO),
        CONSTRAINT FK_GERADOR_LOTES_CICLO FOREIGN KEY (CICLO_ID) REFERENCES dbo.GERADOR_CICLOS (CICLO_ID),
        CONSTRAINT FK_GERADOR_LOTES_NOTIFICACAO FOREIGN KEY (NOTIFICACAO_ID) REFERENCES dbo.GERADOR_NOTIFICACOES (NOTIFICACAO_ID)
    );
END;
GO
-- Despachante: STATUS + LOJA (spec 7); vigia: PUBLICADO_EM; liberação/envio: NOTIFICACAO_ID
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID(N'dbo.GERADOR_LOTES') AND name = N'IX_GERADOR_LOTES_STATUS_LOJA')
    CREATE NONCLUSTERED INDEX IX_GERADOR_LOTES_STATUS_LOJA ON dbo.GERADOR_LOTES (STATUS, LOJA) INCLUDE (MODO, TENTATIVAS, NOTIFICACAO_ID, PUBLICADO_EM, LIBERAR_A_PARTIR);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID(N'dbo.GERADOR_LOTES') AND name = N'IX_GERADOR_LOTES_PUBLICADO_EM')
    CREATE NONCLUSTERED INDEX IX_GERADOR_LOTES_PUBLICADO_EM ON dbo.GERADOR_LOTES (PUBLICADO_EM) INCLUDE (LOJA, STATUS, MODO);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID(N'dbo.GERADOR_LOTES') AND name = N'IX_GERADOR_LOTES_NOTIFICACAO')
    CREATE NONCLUSTERED INDEX IX_GERADOR_LOTES_NOTIFICACAO ON dbo.GERADOR_LOTES (NOTIFICACAO_ID) INCLUDE (STATUS);
GO

/* -----------------------------------------------------------------------------
   GERADOR_GONDOLA_VIGENTE — último preço de gôndola liberado (só MODO = PRODUCAO)
   ----------------------------------------------------------------------------- */
IF OBJECT_ID(N'dbo.GERADOR_GONDOLA_VIGENTE', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.GERADOR_GONDOLA_VIGENTE (
        LOJA            int            NOT NULL,
        PRODUTO         int            NOT NULL,
        ID_TEMPLATE     int            NOT NULL,
        PRECO_VENDA     decimal(15, 2) NULL,
        LIBERADO_EM     datetime2(3)   NULL,
        NOTIFICACAO_ID  int            NULL,
        CONSTRAINT PK_GERADOR_GONDOLA_VIGENTE PRIMARY KEY CLUSTERED (LOJA, PRODUTO, ID_TEMPLATE)
    );
END;
GO

/* -----------------------------------------------------------------------------
   GERADOR_LOTE_REQUISICOES — lote × requisição (N:N)
   ----------------------------------------------------------------------------- */
IF OBJECT_ID(N'dbo.GERADOR_LOTE_REQUISICOES', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.GERADOR_LOTE_REQUISICOES (
        LOTE_ID                    int NOT NULL,
        REQUISICAO_GERADOR_PLACAS  int NOT NULL,
        CONSTRAINT PK_GERADOR_LOTE_REQUISICOES PRIMARY KEY CLUSTERED (LOTE_ID, REQUISICAO_GERADOR_PLACAS),
        CONSTRAINT FK_GERADOR_LOTE_REQUISICOES_LOTE FOREIGN KEY (LOTE_ID) REFERENCES dbo.GERADOR_LOTES (LOTE_ID)
    );
END;
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID(N'dbo.GERADOR_LOTE_REQUISICOES') AND name = N'IX_GERADOR_LOTE_REQUISICOES_REQ')
    CREATE NONCLUSTERED INDEX IX_GERADOR_LOTE_REQUISICOES_REQ ON dbo.GERADOR_LOTE_REQUISICOES (REQUISICAO_GERADOR_PLACAS);
GO

/* -----------------------------------------------------------------------------
   Fila e cache do Laravel (config/queue.php e config/cache.php: jobs,
   job_batches, failed_jobs, cache, cache_locks). Mesmos tipos que o Laravel
   gera no SQL Server: string → nvarchar(255), longText/mediumText → nvarchar(max),
   id() → bigint identity. Exceção: failed_at em datetime2(3), não datetime —
   o Laravel grava 'Y-m-d H:i:s.v' e o login em português lê isso em datetime
   como ano-dia-mês (falha no dia > 12 ou grava a data trocada). As datas de
   jobs/job_batches são int (Unix), sem o problema. Só cria se não existir.
   ----------------------------------------------------------------------------- */
IF OBJECT_ID(N'dbo.jobs', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.jobs (
        id            bigint IDENTITY(1, 1) NOT NULL,
        queue         nvarchar(255) NOT NULL,
        payload       nvarchar(max) NOT NULL,
        attempts      tinyint       NOT NULL,
        reserved_at   int           NULL,
        available_at  int           NOT NULL,
        created_at    int           NOT NULL,
        CONSTRAINT jobs_id_primary PRIMARY KEY CLUSTERED (id)
    );
    CREATE NONCLUSTERED INDEX jobs_queue_index ON dbo.jobs (queue);
END;
GO
IF OBJECT_ID(N'dbo.job_batches', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.job_batches (
        id              nvarchar(255) NOT NULL,
        name            nvarchar(255) NOT NULL,
        total_jobs      int           NOT NULL,
        pending_jobs    int           NOT NULL,
        failed_jobs     int           NOT NULL,
        failed_job_ids  nvarchar(max) NOT NULL,
        options         nvarchar(max) NULL,
        cancelled_at    int           NULL,
        created_at      int           NOT NULL,
        finished_at     int           NULL,
        CONSTRAINT job_batches_id_primary PRIMARY KEY CLUSTERED (id)
    );
END;
GO
IF OBJECT_ID(N'dbo.failed_jobs', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.failed_jobs (
        id          bigint IDENTITY(1, 1) NOT NULL,
        uuid        nvarchar(255) NOT NULL,
        [connection] nvarchar(max) NOT NULL,
        [queue]     nvarchar(max) NOT NULL,
        payload     nvarchar(max) NOT NULL,
        exception   nvarchar(max) NOT NULL,
        failed_at   datetime2(3)  NOT NULL CONSTRAINT DF_failed_jobs_failed_at DEFAULT (SYSDATETIME()),
        CONSTRAINT failed_jobs_id_primary PRIMARY KEY CLUSTERED (id),
        CONSTRAINT failed_jobs_uuid_unique UNIQUE NONCLUSTERED (uuid)
    );
END;
GO
IF OBJECT_ID(N'dbo.cache', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.cache (
        [key]       nvarchar(255) NOT NULL,
        value       nvarchar(max) NOT NULL,
        expiration  bigint        NOT NULL,
        CONSTRAINT cache_key_primary PRIMARY KEY CLUSTERED ([key])
    );
    CREATE NONCLUSTERED INDEX cache_expiration_index ON dbo.cache (expiration);
END;
GO
IF OBJECT_ID(N'dbo.cache_locks', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.cache_locks (
        [key]       nvarchar(255) NOT NULL,
        owner       nvarchar(255) NOT NULL,
        expiration  bigint        NOT NULL,
        CONSTRAINT cache_locks_key_primary PRIMARY KEY CLUSTERED ([key])
    );
    CREATE NONCLUSTERED INDEX cache_locks_expiration_index ON dbo.cache_locks (expiration);
END;
GO

/* -----------------------------------------------------------------------------
   DEPOIS — validação
   1) as 11 tabelas existem, com contagem de linhas (sys.partitions, sem varrer);
   2) colunas e tipos (conferir com a lista acima; se uma tabela do Laravel
      já existia com outra forma, aparece aqui — me avise);
   3) índices e restrições.
   ----------------------------------------------------------------------------- */
WITH esperadas AS (
    SELECT nome
    FROM (VALUES
        (N'GERADOR_LOJAS'), (N'GERADOR_CICLOS'), (N'GERADOR_NOTIFICACOES'),
        (N'GERADOR_LOTES'), (N'GERADOR_GONDOLA_VIGENTE'), (N'GERADOR_LOTE_REQUISICOES'),
        (N'jobs'), (N'job_batches'), (N'failed_jobs'), (N'cache'), (N'cache_locks')
    ) AS v (nome)
),
tabelas AS (
    SELECT t.object_id, t.name AS nome, t.create_date
    FROM sys.tables AS t
    WHERE t.schema_id = SCHEMA_ID(N'dbo')
),
linhas AS (
    SELECT p.object_id, SUM(p.rows) AS linhas
    FROM sys.partitions AS p
    WHERE p.index_id IN (0, 1)
    GROUP BY p.object_id
)
SELECT
    e.nome,
    CASE WHEN t.nome IS NULL THEN 'FALTANDO' ELSE 'OK' END AS situacao,
    t.create_date,
    l.linhas
FROM esperadas AS e
LEFT JOIN tabelas AS t ON t.nome = e.nome
LEFT JOIN linhas  AS l ON l.object_id = t.object_id
ORDER BY e.nome;
-- Esperado: 11 linhas com situacao = OK. As GERADOR_* nascem com 0 linhas.

WITH colunas AS (
    SELECT c.TABLE_NAME, c.ORDINAL_POSITION, c.COLUMN_NAME, c.DATA_TYPE,
           c.CHARACTER_MAXIMUM_LENGTH, c.NUMERIC_PRECISION, c.NUMERIC_SCALE,
           c.DATETIME_PRECISION, c.IS_NULLABLE, c.COLUMN_DEFAULT
    FROM INFORMATION_SCHEMA.COLUMNS AS c
    WHERE c.TABLE_SCHEMA = N'dbo'
      AND c.TABLE_NAME IN (N'GERADOR_LOJAS', N'GERADOR_CICLOS', N'GERADOR_NOTIFICACOES',
                           N'GERADOR_LOTES', N'GERADOR_GONDOLA_VIGENTE', N'GERADOR_LOTE_REQUISICOES',
                           N'jobs', N'job_batches', N'failed_jobs', N'cache', N'cache_locks')
)
SELECT TABLE_NAME, ORDINAL_POSITION, COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH,
       NUMERIC_PRECISION, NUMERIC_SCALE, DATETIME_PRECISION, IS_NULLABLE, COLUMN_DEFAULT
FROM colunas
ORDER BY TABLE_NAME, ORDINAL_POSITION;
-- Esperado: nenhuma coluna com DATA_TYPE = 'datetime' (as datas são datetime2, DATETIME_PRECISION = 3;
-- jobs/job_batches usam int). Se failed_jobs.failed_at aparecer como datetime, a tabela já existia antes
-- deste script: me avise antes de a fila rodar (falha de job gravaria a data trocada ou daria erro).

WITH indices AS (
    SELECT OBJECT_NAME(i.object_id) AS tabela, i.name AS indice, i.type_desc,
           i.is_primary_key, i.is_unique_constraint, i.is_unique
    FROM sys.indexes AS i
    WHERE i.object_id IN (OBJECT_ID(N'dbo.GERADOR_LOJAS'), OBJECT_ID(N'dbo.GERADOR_CICLOS'),
                          OBJECT_ID(N'dbo.GERADOR_NOTIFICACOES'), OBJECT_ID(N'dbo.GERADOR_LOTES'),
                          OBJECT_ID(N'dbo.GERADOR_GONDOLA_VIGENTE'), OBJECT_ID(N'dbo.GERADOR_LOTE_REQUISICOES'),
                          OBJECT_ID(N'dbo.jobs'), OBJECT_ID(N'dbo.failed_jobs'),
                          OBJECT_ID(N'dbo.cache'), OBJECT_ID(N'dbo.cache_locks'), OBJECT_ID(N'dbo.job_batches'))
      AND i.index_id > 0
)
SELECT tabela, indice, type_desc, is_primary_key, is_unique_constraint, is_unique
FROM indices
ORDER BY tabela, indice;
-- Esperado em GERADOR_LOTES: PK_GERADOR_LOTES, UQ_GERADOR_LOTES_CHAVE (unique),
-- IX_GERADOR_LOTES_STATUS_LOJA, IX_GERADOR_LOTES_PUBLICADO_EM, IX_GERADOR_LOTES_NOTIFICACAO.

-- Collation dos bancos envolvidos (o passo publicar compara texto entre
-- PBS_PROMOFARMA_DADOS, tempdb e PROMOFARMA_API; os scripts usam
-- COLLATE DATABASE_DEFAULT nos dois lados, mas é bom saber se diferem).
WITH bancos AS (
    SELECT d.name, d.collation_name
    FROM sys.databases AS d
    WHERE d.name IN (N'PBS_PROMOFARMA_DADOS', N'PROMOFARMA_API', N'tempdb')
)
SELECT name, collation_name
FROM bancos
UNION ALL
SELECT N'(servidor)', CAST(SERVERPROPERTY('Collation') AS nvarchar(128));
GO
