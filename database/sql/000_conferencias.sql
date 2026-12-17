/* =============================================================================
   000_conferencias.sql — conferências antes dos scripts da fila do gerador
   -----------------------------------------------------------------------------
   SOMENTE LEITURA. Nenhum INSERT, UPDATE, DELETE ou DDL neste arquivo.
   Rodar no SSMS, bloco a bloco (selecionar o bloco e F5), e colar o resultado
   de cada um na conversa, indicando o número do bloco.

   As respostas decidem:
     - bloco 1 e 5  → 020 (índice) e 030 (passo publicar): nome de LOJA,
                      tipo de CRIADO_EM, índices que já existem;
     - bloco 2      → 011 (carga de lojas) e 040 (D1);
     - bloco 3      → 030 e 031: como o @MOVIMENTO é calculado e a agenda atual;
     - bloco 4      → M3: se alguém lê LOG_IMPRESSOES_PLACAS;
     - bloco 6      → 040: definição completa da procedure do passo 1 (D1).
   ============================================================================= */


/* -----------------------------------------------------------------------------
   BLOCO 1a — colunas e tipos de ETIQUETA_PLACAS_RESULTADO
   ----------------------------------------------------------------------------- */
WITH colunas AS (
    SELECT
        c.ORDINAL_POSITION,
        c.COLUMN_NAME,
        c.DATA_TYPE,
        c.CHARACTER_MAXIMUM_LENGTH,
        c.NUMERIC_PRECISION,
        c.NUMERIC_SCALE,
        c.DATETIME_PRECISION,
        c.IS_NULLABLE
    FROM PBS_PROMOFARMA_DADOS.INFORMATION_SCHEMA.COLUMNS AS c
    WHERE c.TABLE_SCHEMA = N'dbo'
      AND c.TABLE_NAME   = N'ETIQUETA_PLACAS_RESULTADO'
)
SELECT
    ORDINAL_POSITION,
    COLUMN_NAME,
    DATA_TYPE,
    CHARACTER_MAXIMUM_LENGTH,
    NUMERIC_PRECISION,
    NUMERIC_SCALE,
    DATETIME_PRECISION,
    IS_NULLABLE
FROM colunas
ORDER BY ORDINAL_POSITION;


/* -----------------------------------------------------------------------------
   BLOCO 1b — índices que já existem em ETIQUETA_PLACAS_RESULTADO
   Uma linha por coluna de cada índice (chave na ordem de key_ordinal;
   colunas do INCLUDE aparecem com EH_INCLUDE = 1).
   ----------------------------------------------------------------------------- */
USE PBS_PROMOFARMA_DADOS;
GO

WITH tabela AS (
    SELECT t.object_id
    FROM sys.tables AS t
    INNER JOIN sys.schemas AS s ON s.schema_id = t.schema_id
    WHERE s.name = N'dbo'
      AND t.name = N'ETIQUETA_PLACAS_RESULTADO'
),
indices AS (
    SELECT
        i.object_id,
        i.index_id,
        i.name        AS INDICE,
        i.type_desc   AS TIPO,
        i.is_unique   AS EH_UNICO,
        i.is_primary_key AS EH_PK,
        i.has_filter  AS TEM_FILTRO,
        i.filter_definition AS FILTRO
    FROM sys.indexes AS i
    INNER JOIN tabela AS tb ON tb.object_id = i.object_id
    WHERE i.index_id > 0
),
colunas_indice AS (
    SELECT
        ic.object_id,
        ic.index_id,
        ic.key_ordinal,
        ic.is_included_column AS EH_INCLUDE,
        ic.is_descending_key  AS EH_DESC,
        col.name              AS COLUNA
    FROM sys.index_columns AS ic
    INNER JOIN tabela AS tb ON tb.object_id = ic.object_id
    INNER JOIN sys.columns AS col
            ON col.object_id = ic.object_id
           AND col.column_id = ic.column_id
)
SELECT
    ix.INDICE,
    ix.TIPO,
    ix.EH_UNICO,
    ix.EH_PK,
    ix.TEM_FILTRO,
    ix.FILTRO,
    ci.key_ordinal AS ORDEM_CHAVE,
    ci.COLUNA,
    ci.EH_INCLUDE,
    ci.EH_DESC
FROM indices AS ix
INNER JOIN colunas_indice AS ci
        ON ci.object_id = ix.object_id
       AND ci.index_id  = ix.index_id
ORDER BY ix.INDICE, ci.EH_INCLUDE, ci.key_ordinal, ci.COLUNA;
GO

/* Edição do SQL Server: diz se o 020 pode usar ONLINE = ON
   (Enterprise/Developer/Azure permitem; Standard não). */
SELECT
    SERVERPROPERTY('Edition')        AS EDICAO,
    SERVERPROPERTY('ProductVersion') AS VERSAO,
    SERVERPROPERTY('EngineEdition')  AS ENGINE_EDITION;
GO


/* -----------------------------------------------------------------------------
   BLOCO 2a — colunas e tipos de REGISTROS_PROMOCOES_AGRUPAMENTO_ETIQUETAS (D1)
   ----------------------------------------------------------------------------- */
WITH colunas AS (
    SELECT
        c.ORDINAL_POSITION,
        c.COLUMN_NAME,
        c.DATA_TYPE,
        c.CHARACTER_MAXIMUM_LENGTH,
        c.NUMERIC_PRECISION,
        c.NUMERIC_SCALE,
        c.IS_NULLABLE
    FROM PBS_PROMOFARMA_DADOS.INFORMATION_SCHEMA.COLUMNS AS c
    WHERE c.TABLE_SCHEMA = N'dbo'
      AND c.TABLE_NAME   = N'REGISTROS_PROMOCOES_AGRUPAMENTO_ETIQUETAS'
)
SELECT
    ORDINAL_POSITION,
    COLUMN_NAME,
    DATA_TYPE,
    CHARACTER_MAXIMUM_LENGTH,
    NUMERIC_PRECISION,
    NUMERIC_SCALE,
    IS_NULLABLE
FROM colunas
ORDER BY ORDINAL_POSITION;


/* -----------------------------------------------------------------------------
   BLOCO 2b — colunas LOJA e ATIVA da tabela LOJAS (carga do GERADOR_LOJAS)
   ----------------------------------------------------------------------------- */
WITH colunas AS (
    SELECT
        c.COLUMN_NAME,
        c.DATA_TYPE,
        c.CHARACTER_MAXIMUM_LENGTH,
        c.NUMERIC_PRECISION,
        c.IS_NULLABLE
    FROM PBS_PROMOFARMA_DADOS.INFORMATION_SCHEMA.COLUMNS AS c
    WHERE c.TABLE_SCHEMA = N'dbo'
      AND c.TABLE_NAME   = N'LOJAS'
      AND c.COLUMN_NAME IN (N'LOJA', N'ATIVA')
)
SELECT
    COLUMN_NAME,
    DATA_TYPE,
    CHARACTER_MAXIMUM_LENGTH,
    NUMERIC_PRECISION,
    IS_NULLABLE
FROM colunas
ORDER BY COLUMN_NAME;

/* Valores de ATIVA e quantas lojas em cada um (confere o 'S' do 011).
   Se o bloco acima não mostrar a coluna ATIVA, pular esta consulta. */
WITH lojas AS (
    SELECT l.ATIVA
    FROM PBS_PROMOFARMA_DADOS.dbo.LOJAS AS l
)
SELECT
    ATIVA,
    COUNT(1) AS QTD_LOJAS
FROM lojas
GROUP BY ATIVA
ORDER BY ATIVA;


/* -----------------------------------------------------------------------------
   BLOCO 3a — passos do job "PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS"
   O COMANDO de cada passo mostra como o @MOVIMENTO é calculado.
   Se o COMANDO aparecer cortado na grade, rodar com "Resultados em Texto"
   (Ctrl+T) ou copiar a célula (Ctrl+C) — a grade guarda até 65.535 caracteres.
   on_success_action: 1 = sair com sucesso, 2 = sair com falha,
                      3 = ir para o próximo passo, 4 = ir para o passo X.
   ----------------------------------------------------------------------------- */
WITH job AS (
    SELECT j.job_id, j.name, j.enabled
    FROM msdb.dbo.sysjobs AS j
    WHERE j.name = N'PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS'
),
passos AS (
    SELECT
        s.job_id,
        s.step_id,
        s.step_name,
        s.subsystem,
        s.database_name,
        s.command,
        s.on_success_action,
        s.on_success_step_id,
        s.on_fail_action,
        s.on_fail_step_id
    FROM msdb.dbo.sysjobsteps AS s
    INNER JOIN job AS jb ON jb.job_id = s.job_id
)
SELECT
    jb.name    AS JOB,
    jb.enabled AS JOB_ATIVO,
    p.step_id,
    p.step_name,
    p.subsystem,
    p.database_name,
    p.on_success_action,
    p.on_success_step_id,
    p.on_fail_action,
    p.on_fail_step_id,
    p.command
FROM job AS jb
INNER JOIN passos AS p ON p.job_id = jb.job_id
ORDER BY p.step_id;


/* -----------------------------------------------------------------------------
   BLOCO 3b — agendas do mesmo job
   freq_type: 4 = diário; freq_subday_type: 1 = uma vez, 4 = minutos, 8 = horas;
   horários no formato HHMMSS (ex.: 13000 = 01:30:00).
   ----------------------------------------------------------------------------- */
WITH job AS (
    SELECT j.job_id, j.name
    FROM msdb.dbo.sysjobs AS j
    WHERE j.name = N'PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS'
),
agendas AS (
    SELECT
        js.job_id,
        sc.schedule_id,
        sc.name AS AGENDA,
        sc.enabled,
        sc.freq_type,
        sc.freq_interval,
        sc.freq_subday_type,
        sc.freq_subday_interval,
        sc.active_start_date,
        sc.active_end_date,
        sc.active_start_time,
        sc.active_end_time
    FROM msdb.dbo.sysjobschedules AS js
    INNER JOIN job AS jb ON jb.job_id = js.job_id
    INNER JOIN msdb.dbo.sysschedules AS sc ON sc.schedule_id = js.schedule_id
)
SELECT
    jb.name AS JOB,
    a.schedule_id,
    a.AGENDA,
    a.enabled AS AGENDA_ATIVA,
    a.freq_type,
    a.freq_interval,
    a.freq_subday_type,
    a.freq_subday_interval,
    a.active_start_date,
    a.active_end_date,
    a.active_start_time,
    a.active_end_time
FROM job AS jb
INNER JOIN agendas AS a ON a.job_id = jb.job_id
ORDER BY a.schedule_id;


/* -----------------------------------------------------------------------------
   BLOCO 4 — quem lê LOG_IMPRESSOES_PLACAS (decide a melhoria M3)
   Busca o nome no texto de procedures, views, funções e triggers dos dois
   bancos, e nos comandos de todos os jobs. A busca por texto (LIKE com '%'
   na frente) não usa índice por natureza; as tabelas de sistema são pequenas.
   Nenhuma linha = nenhum objeto do banco cita a tabela (o app Laravel e
   relatórios externos não aparecem aqui).
   ----------------------------------------------------------------------------- */
WITH modulos_erp AS (
    SELECT
        N'PBS_PROMOFARMA_DADOS' AS BANCO,
        s.name  AS ESQUEMA,
        o.name  AS OBJETO,
        o.type_desc AS TIPO
    FROM PBS_PROMOFARMA_DADOS.sys.sql_modules AS m
    INNER JOIN PBS_PROMOFARMA_DADOS.sys.objects AS o ON o.object_id = m.object_id
    INNER JOIN PBS_PROMOFARMA_DADOS.sys.schemas AS s ON s.schema_id = o.schema_id
    WHERE m.definition LIKE N'%LOG[_]IMPRESSOES[_]PLACAS%'
),
modulos_api AS (
    SELECT
        N'promofarma_api' AS BANCO,
        s.name  AS ESQUEMA,
        o.name  AS OBJETO,
        o.type_desc AS TIPO
    FROM promofarma_api.sys.sql_modules AS m
    INNER JOIN promofarma_api.sys.objects AS o ON o.object_id = m.object_id
    INNER JOIN promofarma_api.sys.schemas AS s ON s.schema_id = o.schema_id
    WHERE m.definition LIKE N'%LOG[_]IMPRESSOES[_]PLACAS%'
),
passos_jobs AS (
    SELECT
        N'msdb (job)' AS BANCO,
        j.name        AS ESQUEMA,
        st.step_name  AS OBJETO,
        N'JOB_STEP'   AS TIPO
    FROM msdb.dbo.sysjobsteps AS st
    INNER JOIN msdb.dbo.sysjobs AS j ON j.job_id = st.job_id
    WHERE st.command LIKE N'%LOG[_]IMPRESSOES[_]PLACAS%'
)
SELECT BANCO, ESQUEMA, OBJETO, TIPO FROM modulos_erp
UNION ALL
SELECT BANCO, ESQUEMA, OBJETO, TIPO FROM modulos_api
UNION ALL
SELECT BANCO, ESQUEMA, OBJETO, TIPO FROM passos_jobs
ORDER BY BANCO, ESQUEMA, OBJETO;


/* -----------------------------------------------------------------------------
   BLOCO 5 — formato dos dados dos últimos 2 dias em ETIQUETA_PLACAS_RESULTADO
   (ontem 00:00 até hoje 23:59:59), por PROCFIT_TIPO.
   ATENÇÃO: só rodar se o BLOCO 1a mostrou a coluna CRIADO_EM. Se não mostrou,
   pular este bloco e avisar.
   Se CRIADO_EM for datetime2 ou date, trocar o tipo das duas variáveis para o
   mesmo tipo da coluna, para o filtro continuar sargável (sem conversão na
   coluna).
   ----------------------------------------------------------------------------- */
DECLARE @inicio datetime = DATEADD(day, -1, CAST(CAST(GETDATE() AS date) AS datetime));
DECLARE @fim    datetime = DATEADD(day,  1, CAST(CAST(GETDATE() AS date) AS datetime));

WITH recentes AS (
    SELECT
        r.PROCFIT_TIPO,
        r.IMPRESSAO_ETIQUETA_PLACA,
        r.CRIADO_EM
    FROM PBS_PROMOFARMA_DADOS.dbo.ETIQUETA_PLACAS_RESULTADO AS r
    WHERE r.CRIADO_EM >= @inicio
      AND r.CRIADO_EM <  @fim
)
SELECT
    PROCFIT_TIPO,
    COUNT(1)                                 AS QTD_LINHAS,
    COUNT(DISTINCT IMPRESSAO_ETIQUETA_PLACA) AS QTD_LOTES,
    MIN(CRIADO_EM)                           AS PRIMEIRO_CRIADO_EM,
    MAX(CRIADO_EM)                           AS ULTIMO_CRIADO_EM
FROM recentes
GROUP BY PROCFIT_TIPO
ORDER BY PROCFIT_TIPO;
GO


/* -----------------------------------------------------------------------------
   BLOCO 6 — definição COMPLETA de GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS
   (base do ALTER do D1 e do script de volta atrás).

   A grade do SSMS corta texto comum; por isso a definição volta como XML
   (processing-instruction), que não é cortado nem tem os caracteres < > &
   trocados. Como copiar inteira:
     1. Rodar o bloco. Aparece uma célula azul (link) na coluna DEFINICAO.
     2. Clicar no link: abre uma aba nova com o texto todo.
     3. Ctrl+A, Ctrl+C e colar na conversa (ou salvar num .sql e anexar).
     4. A primeira linha começa com "<?definicao" e a última termina com "?>":
        esses dois pedaços não fazem parte da procedure, pode deixar que eu tiro.
   Se a aba XML abrir cortada, aumentar em Ferramentas > Opções > Resultados
   da Consulta > SQL Server > Resultados para Grade > "Dados XML" para
   "Ilimitado" e rodar de novo.
   Alternativa: Ctrl+T (Resultados em Texto), aumentar "Número máximo de
   caracteres exibidos em cada coluna" para 8192 e rodar
       EXEC PBS_PROMOFARMA_DADOS.dbo.sp_helptext
            N'dbo.GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS';
   ----------------------------------------------------------------------------- */
USE PBS_PROMOFARMA_DADOS;
GO

WITH proc_alvo AS (
    SELECT OBJECT_ID(N'dbo.GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS') AS ID
)
SELECT
    p.ID AS OBJECT_ID_PROC,
    (
        SELECT OBJECT_DEFINITION(p.ID) AS [processing-instruction(definicao)]
        FOR XML PATH(''), TYPE
    ) AS DEFINICAO
FROM proc_alvo AS p;
GO
