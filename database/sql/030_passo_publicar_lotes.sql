/* =============================================================================
   030_passo_publicar_lotes.sql — passo "Publicar lotes do gerador" no job do ERP
   -----------------------------------------------------------------------------
   ORDEM DOS SCRIPTS
     fase sombra : 010 → 011 → 020 → 030 (@MODO = 'SOMBRA')
     virada      : 040 (só se D1 aprovado, com @SO_MOSTRAR = 0) → 032 → 030 (@MODO = 'PRODUCAO', com @CORTE) → 031
     volta atrás : 099 (remoções definitivas: 099b, só com ok do Lucas)

   O QUE FAZ (spec 6.2)
     Coloca no job "PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS"
     um passo novo, logo DEPOIS de "Criação da tabela resultado" (hoje o passo
     3, então o novo vira o 4 e o "Registro controle diario" passa a ser o 5).
     A cada execução do job, o passo:
       1. lê de ETIQUETA_PLACAS_RESULTADO os pares distintos
          (IMPRESSAO_ETIQUETA_PLACA, loja, origem) com CRIADO_EM desde o início
          de ontem (e não antes do corte, ver @CORTE), sem PRODUTOS_PV e sem
          loja nula;
            origem: ETIQUETAS_GONDULA → GONDOLA, PROMOCLUBE → PROMOCLUBE,
                    qualquer outro tipo (não PV) → PLACA;
       2. numa transação só (XACT_ABORT ON): abre o ciclo em
          PROMOFARMA_API.dbo.GERADOR_CICLOS (INICIO), insere em
          PROMOFARMA_API.dbo.GERADOR_LOTES os pares que ainda não estão lá
          (NOT EXISTS pela chave única LOTE_ERP, LOJA, ORIGEM, MODO), com
          STATUS = 'PENDENTE', e fecha o ciclo (FIM, LOTES_PUBLICADOS).
     A leitura do ERP é feita ANTES da transação, numa tabela temporária: a
     transação que segura as tabelas GERADOR_* fica só com os INSERTs
     (PROMOFARMA_API está sem RCSI: leitores esperam a gravação).

   O PASSO NUNCA QUEBRA O FLUXO ANTIGO
     on_success_action = 3 (vai para o próximo) e on_fail_action = 3 (vai para
     o próximo): se a publicação falhar, o "Registro controle diario" roda do
     mesmo jeito e o timer antigo segue sendo a produção. O 032 (virada) muda
     isso; o 099 (volta atrás) desfaz.

   PARÂMETROS (topo do script)
     @MODO  'SOMBRA' na fase sombra; 'PRODUCAO' na virada (depois do 032).
     @CORTE os lotes com CRIADO_EM anterior ao corte NÃO são publicados.
            Formato ISO, sem ambiguidade com o login em português:
            '2026-12-17T21:30:00'.
            NA VIRADA (@MODO = 'PRODUCAO' com o passo ainda em SOMBRA, ou sem
            passo) o @CORTE é OBRIGATÓRIO: o script para se estiver NULL.
            Use o horário em que TERMINOU a última execução do timer antigo
            (o que o timer não pegou até ali é da fila; spec 11.3). Com
            "agora", os lotes nascidos entre a última execução do timer e a
            hora do 030 ficariam sem dono. Para ver o horário, no servidor:
                systemctl show gerador-placas-recover.service -p ExecMainExitTimestamp
                journalctl -u gerador-placas-recover.service -n 30 --no-pager -o short-iso
            NULL nos outros casos = automático:
              - passo novo em SOMBRA, ou volta para SOMBRA: agora;
              - rodando de novo com o MESMO modo: mantém o corte que já está
                no passo (não perde lote nascido entre o último ciclo e agora).

   TRAVAS
     - @MODO = 'PRODUCAO' só roda depois do 032 (publicar com
       on_success_action = 1); senão o "Registro controle diario" ainda
       alimentaria o timer junto com a fila.
     - Não roda com o job em execução: esperar o ciclo terminar.

   IDEMPOTENTE
     Se o passo (pelo nome) já existe, só o COMANDO é atualizado (modo e
     corte). A ordem e o desvio (on_success/on_fail) NÃO são mexidos aqui, para
     não desfazer o 032 quando o 030 roda de novo com 'PRODUCAO'.

   PERMISSÃO
     O passo roda no banco PBS_PROMOFARMA_DADOS com o dono do job e grava em
     PROMOFARMA_API. A validação mostra o dono: ele precisa de INSERT/UPDATE
     em GERADOR_CICLOS e GERADOR_LOTES (sa/sysadmin já tem).

   QUANDO RODAR
     Fase sombra: depois do 010, 011 e 020, com @MODO = 'SOMBRA'.
     Virada: depois do 040 (se D1) e do 032, antes do 031, com
     @MODO = 'PRODUCAO' e @CORTE preenchido.
   ============================================================================= */

USE msdb;
GO

SET NOCOUNT ON;
SET XACT_ABORT ON;

DECLARE @MODO  varchar(10) = 'SOMBRA';   -- 'SOMBRA' | 'PRODUCAO'
DECLARE @CORTE datetime    = NULL;       -- obrigatório na virada (ver cabeçalho); ex.: '2026-12-17T21:30:00'

DECLARE @JOB        sysname = N'PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS';
DECLARE @PASSO      sysname = N'Publicar lotes do gerador';
DECLARE @job_id     uniqueidentifier;
DECLARE @id_result  int;
DECLARE @id_publica int;
DECLARE @qtd        int;
DECLARE @cmd_atual  nvarchar(max);
DECLARE @modo_atual varchar(10);
DECLARE @pos        int;
DECLARE @cmd        nvarchar(max);
DECLARE @rodando    int;
DECLARE @sucesso_publica tinyint;

/* ---------- conferências (abortam sem mudar nada) ---------- */
IF @MODO NOT IN ('SOMBRA', 'PRODUCAO')
BEGIN
    RAISERROR('@MODO deve ser SOMBRA ou PRODUCAO. Nada foi alterado.', 16, 1);
    RETURN;
END;

WITH job AS (
    SELECT j.job_id
    FROM dbo.sysjobs AS j
    WHERE j.name = @JOB
)
SELECT @job_id = job_id FROM job;

IF @job_id IS NULL
BEGIN
    RAISERROR('Job nao encontrado pelo nome. Nada foi alterado.', 16, 1);
    RETURN;
END;

-- job em execução agora? (última sessão do Agent, início sem fim)
WITH sessao AS (
    SELECT TOP (1) ss.session_id
    FROM dbo.syssessions AS ss
    ORDER BY ss.agent_start_date DESC
),
ativa AS (
    SELECT a.job_id
    FROM dbo.sysjobactivity AS a
    JOIN sessao AS se ON se.session_id = a.session_id
    WHERE a.job_id = @job_id
      AND a.start_execution_date IS NOT NULL
      AND a.stop_execution_date IS NULL
)
SELECT @rodando = COUNT(1) FROM ativa;

IF @rodando > 0
BEGIN
    RAISERROR('O job esta rodando agora. Esperar o ciclo terminar e rodar este script de novo. Nada foi alterado.', 16, 1);
    RETURN;
END;

-- "Criação da tabela resultado": busca com % no lugar das letras acentuadas
-- (o arquivo pode ser aberto no SSMS com outra codificação).
WITH passo AS (
    SELECT s.step_id
    FROM dbo.sysjobsteps AS s
    WHERE s.job_id = @job_id
      AND s.step_name LIKE N'Cria%o da tabela resultado'
)
SELECT @qtd = COUNT(1), @id_result = MAX(step_id) FROM passo;

IF @qtd <> 1
BEGIN
    RAISERROR('Passo "Criacao da tabela resultado" nao encontrado (ou mais de um). Nada foi alterado.', 16, 1);
    RETURN;
END;

WITH passo AS (
    SELECT s.step_id, s.command, s.on_success_action
    FROM dbo.sysjobsteps AS s
    WHERE s.job_id = @job_id
      AND s.step_name = @PASSO
)
SELECT @qtd = COUNT(1), @id_publica = MAX(step_id), @cmd_atual = MAX(command),
       @sucesso_publica = MAX(on_success_action)
FROM passo;

IF @qtd > 1
BEGIN
    RAISERROR('Mais de um passo "Publicar lotes do gerador" no job. Nada foi alterado: conferir a mao.', 16, 1);
    RETURN;
END;

-- PRODUCAO só depois do 032: o publicar precisa encerrar o job (on_success_action = 1)
IF @MODO = 'PRODUCAO' AND (@id_publica IS NULL OR @sucesso_publica <> 1)
BEGIN
    RAISERROR('@MODO = PRODUCAO exige o 032 aplicado antes (publicar com on_success_action = 1). Nada foi alterado.', 16, 1);
    RETURN;
END;

/* ---------- corte ---------- */
IF @cmd_atual IS NOT NULL
BEGIN
    SET @modo_atual = CASE
        WHEN CHARINDEX(N'@MODO varchar(10) = ''PRODUCAO''', @cmd_atual) > 0 THEN 'PRODUCAO'
        WHEN CHARINDEX(N'@MODO varchar(10) = ''SOMBRA''',   @cmd_atual) > 0 THEN 'SOMBRA'
    END;
END;

-- virada: corte explícito obrigatório (fim da última execução do timer)
IF @MODO = 'PRODUCAO' AND ISNULL(@modo_atual, 'SOMBRA') = 'SOMBRA' AND @CORTE IS NULL
BEGIN
    RAISERROR('Virada para PRODUCAO: preencher @CORTE com o horario em que terminou a ultima execucao do timer (ver cabecalho). Nada foi alterado.', 16, 1);
    RETURN;
END;

IF @CORTE IS NULL AND @modo_atual = @MODO
BEGIN
    SET @pos = CHARINDEX(N'@corte datetime = ''', @cmd_atual);
    IF @pos > 0
        SET @CORTE = TRY_CONVERT(datetime, SUBSTRING(@cmd_atual, @pos + LEN(N'@corte datetime = '''), 19), 126);
    IF @CORTE IS NOT NULL
        PRINT CONCAT('Mesmo modo (', @MODO, '): mantido o corte do passo atual, ', CONVERT(char(19), @CORTE, 126));
END;

IF @CORTE IS NULL
BEGIN
    SET @CORTE = CONVERT(datetime, CONVERT(char(19), GETDATE(), 126), 126);   -- agora, sem milissegundos
    PRINT CONCAT('Corte novo (agora): ', CONVERT(char(19), @CORTE, 126));
END;

/* ---------- comando do passo ----------
   Roda no banco PBS_PROMOFARMA_DADOS. {{MODO}} e {{CORTE}} são trocados abaixo.
   CRIADO_EM é datetime(3): @desde é datetime para o seek em IX_EPR_CRIADO_EM
   não ter conversão implícita. */
SET @cmd = N'/* Passo "Publicar lotes do gerador" (spec 6.2).
   Gerado por database/sql/030_passo_publicar_lotes.sql: nao editar aqui, rodar o 030 de novo. */
SET NOCOUNT ON;
SET XACT_ABORT ON;
SET LOCK_TIMEOUT 60000;   -- 60 s: nao fica preso atras de uma liberacao longa

DECLARE @MODO varchar(10) = ''{{MODO}}'';
DECLARE @corte datetime = ''{{CORTE}}'';
DECLARE @inicio_ciclo datetime2(3) = SYSDATETIME();
DECLARE @inicio_ontem datetime = DATEADD(day, -1, CAST(CAST(GETDATE() AS date) AS datetime));
DECLARE @desde datetime = CASE WHEN @corte > @inicio_ontem THEN @corte ELSE @inicio_ontem END;
DECLARE @ciclo int;
DECLARE @publicados int;

CREATE TABLE #novos (
    LOTE_ERP numeric(15, 0) NOT NULL,
    LOJA     int            NOT NULL,
    ORIGEM   varchar(20)    COLLATE DATABASE_DEFAULT NOT NULL,
    PRIMARY KEY (LOTE_ERP, LOJA, ORIGEM)
);

/* 1. leitura do ERP, fora da transacao */
WITH recentes AS (
    SELECT r.IMPRESSAO_ETIQUETA_PLACA, r.loja, r.PROCFIT_TIPO
    FROM dbo.ETIQUETA_PLACAS_RESULTADO AS r
    WHERE r.CRIADO_EM >= @desde
      AND r.loja IS NOT NULL
      AND r.PROCFIT_TIPO <> ''PRODUTOS_PV''
),
com_origem AS (
    SELECT
        r.IMPRESSAO_ETIQUETA_PLACA AS LOTE_ERP,
        CAST(r.loja AS int) AS LOJA,
        CASE r.PROCFIT_TIPO
            WHEN ''ETIQUETAS_GONDULA'' THEN ''GONDOLA''
            WHEN ''PROMOCLUBE''        THEN ''PROMOCLUBE''
            ELSE ''PLACA''
        END AS ORIGEM
    FROM recentes AS r
),
distintos AS (
    SELECT DISTINCT c.LOTE_ERP, c.LOJA, c.ORIGEM
    FROM com_origem AS c
)
INSERT INTO #novos (LOTE_ERP, LOJA, ORIGEM)
SELECT d.LOTE_ERP, d.LOJA, d.ORIGEM
FROM distintos AS d
WHERE NOT EXISTS (
    SELECT 1
    FROM PROMOFARMA_API.dbo.GERADOR_LOTES AS g
    WHERE g.LOTE_ERP = d.LOTE_ERP
      AND g.LOJA     = d.LOJA
      AND g.ORIGEM COLLATE DATABASE_DEFAULT = d.ORIGEM COLLATE DATABASE_DEFAULT
      AND g.MODO   COLLATE DATABASE_DEFAULT = @MODO  COLLATE DATABASE_DEFAULT
)
OPTION (RECOMPILE);

/* 2. ciclo + lotes, numa transacao so */
BEGIN TRANSACTION;

INSERT INTO PROMOFARMA_API.dbo.GERADOR_CICLOS (INICIO, FIM, LOTES_PUBLICADOS)
VALUES (@inicio_ciclo, NULL, 0);
SET @ciclo = SCOPE_IDENTITY();

WITH novos AS (
    SELECT n.LOTE_ERP, n.LOJA, n.ORIGEM
    FROM #novos AS n
)
INSERT INTO PROMOFARMA_API.dbo.GERADOR_LOTES
    (LOTE_ERP, LOJA, ORIGEM, CICLO_ID, MODO, STATUS, TENTATIVAS, PUBLICADO_EM)
SELECT n.LOTE_ERP, n.LOJA, n.ORIGEM, @ciclo, @MODO, ''PENDENTE'', 0, SYSDATETIME()
FROM novos AS n
WHERE NOT EXISTS (
    SELECT 1
    FROM PROMOFARMA_API.dbo.GERADOR_LOTES AS g
    WHERE g.LOTE_ERP = n.LOTE_ERP
      AND g.LOJA     = n.LOJA
      AND g.ORIGEM COLLATE DATABASE_DEFAULT = n.ORIGEM COLLATE DATABASE_DEFAULT
      AND g.MODO   COLLATE DATABASE_DEFAULT = @MODO  COLLATE DATABASE_DEFAULT
);
SET @publicados = @@ROWCOUNT;

/* 3. fecha o ciclo */
UPDATE PROMOFARMA_API.dbo.GERADOR_CICLOS
SET FIM = SYSDATETIME(),
    LOTES_PUBLICADOS = @publicados
WHERE CICLO_ID = @ciclo;

COMMIT TRANSACTION;

PRINT CONCAT(''Ciclo '', @ciclo, '' ('', @MODO, ''): '', @publicados, '' lote(s) publicado(s) desde '', CONVERT(char(19), @desde, 126));
';

SET @cmd = REPLACE(REPLACE(@cmd, N'{{MODO}}', @MODO), N'{{CORTE}}', CONVERT(nchar(19), @CORTE, 126));

/* ---------- grava no job ---------- */
BEGIN TRY
    BEGIN TRANSACTION;

    IF @id_publica IS NULL
    BEGIN
        SET @id_publica = @id_result + 1;
        -- sp_add_jobstep com um step_id já ocupado empurra os passos seguintes
        -- (o "Registro controle diario" vira o 5) e corrige os desvios deles.
        EXEC dbo.sp_add_jobstep
            @job_id            = @job_id,
            @step_id           = @id_publica,
            @step_name         = @PASSO,
            @subsystem         = N'TSQL',
            @database_name     = N'PBS_PROMOFARMA_DADOS',
            @command           = @cmd,
            @on_success_action = 3,   -- vai para o próximo (fluxo antigo segue)
            @on_fail_action    = 3,   -- vai para o próximo (falha aqui não para o fluxo antigo)
            @retry_attempts    = 0;
        PRINT CONCAT('Passo criado como step ', @id_publica, ' com @MODO = ', @MODO, '.');
    END
    ELSE
    BEGIN
        EXEC dbo.sp_update_jobstep
            @job_id        = @job_id,
            @step_id       = @id_publica,
            @database_name = N'PBS_PROMOFARMA_DADOS',
            @command       = @cmd;
        PRINT CONCAT('Passo ja existia (step ', @id_publica, '): comando atualizado para @MODO = ', @MODO,
                     ' (antes: ', ISNULL(@modo_atual, '?'), '). Desvios nao foram mexidos.');
    END;

    -- O passo do resultado precisa seguir para o publicar: "vai para o próximo"
    -- (3) já serve, porque o publicar é o step seguinte. Qualquer outro desvio
    -- é apontado para o publicar.
    IF NOT EXISTS (
        SELECT 1
        FROM dbo.sysjobsteps AS s
        WHERE s.job_id = @job_id
          AND s.step_id = @id_result
          AND (    (s.on_success_action = 3 AND @id_publica = @id_result + 1)
                OR (s.on_success_action = 4 AND s.on_success_step_id = @id_publica))
    )
    BEGIN
        EXEC dbo.sp_update_jobstep
            @job_id             = @job_id,
            @step_id            = @id_result,
            @on_success_action  = 4,
            @on_success_step_id = @id_publica;
        PRINT CONCAT('Passo do resultado (step ', @id_result, ') apontado para o publicar (step ', @id_publica, ').');
    END;

    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
    DECLARE @erro nvarchar(4000) = ERROR_MESSAGE();
    RAISERROR('Falha ao gravar o passo no job; nada foi alterado. Erro: %s', 16, 1, @erro);
    RETURN;
END CATCH;
GO

/* -----------------------------------------------------------------------------
   DEPOIS — validação
   1) passos do job em ordem. Esperado (fase sombra):
        1 Exec Procedure Placas                 sucesso 3  falha 2
        2 Exec Procedure Placas não criadas     sucesso 3  falha 2
        3 Criação da tabela resultado           sucesso 3  falha 2
        4 Publicar lotes do gerador             sucesso 3  falha 3   ← novo
        5 Registro controle diario              sucesso 1  falha 2
      (1 = sai com sucesso, 2 = sai com falha, 3 = próximo, 4 = vai para o step)
   2) modo e corte gravados no comando do passo;
   3) dono do job (precisa poder gravar em PROMOFARMA_API);
   4) depois do próximo ciclo do job: últimos ciclos e lotes por modo/origem.
   ----------------------------------------------------------------------------- */
USE msdb;
GO

WITH job AS (
    SELECT j.job_id, j.name, SUSER_SNAME(j.owner_sid) AS dono, j.start_step_id
    FROM dbo.sysjobs AS j
    WHERE j.name = N'PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS'
),
passos AS (
    SELECT s.job_id, s.step_id, s.step_name, s.database_name,
           s.on_success_action, s.on_success_step_id, s.on_fail_action, s.on_fail_step_id,
           s.command
    FROM dbo.sysjobsteps AS s
)
SELECT j.dono, j.start_step_id, p.step_id, p.step_name, p.database_name,
       p.on_success_action, p.on_success_step_id, p.on_fail_action, p.on_fail_step_id,
       CASE
           WHEN CHARINDEX(N'@MODO varchar(10) = ''PRODUCAO''', p.command) > 0 THEN 'PRODUCAO'
           WHEN CHARINDEX(N'@MODO varchar(10) = ''SOMBRA''',   p.command) > 0 THEN 'SOMBRA'
       END AS modo_no_comando,
       SUBSTRING(p.command, NULLIF(CHARINDEX(N'@corte datetime = ''', p.command), 0) + 19, 19) AS corte_no_comando,
       LEFT(p.command, 120) AS inicio_comando
FROM job AS j
JOIN passos AS p ON p.job_id = j.job_id
ORDER BY p.step_id;
GO

-- Depois do próximo ciclo do job (até 30 min na agenda antiga, 10 min na nova):
USE PROMOFARMA_API;
GO
DECLARE @inicio_hoje datetime2(3) = CAST(CAST(SYSDATETIME() AS date) AS datetime2(3));

WITH ciclos AS (
    SELECT TOP (10) c.CICLO_ID, c.INICIO, c.FIM, c.LOTES_PUBLICADOS,
           DATEDIFF(millisecond, c.INICIO, c.FIM) AS duracao_ms
    FROM dbo.GERADOR_CICLOS AS c
    ORDER BY c.CICLO_ID DESC
)
SELECT CICLO_ID, INICIO, FIM, LOTES_PUBLICADOS, duracao_ms
FROM ciclos
ORDER BY CICLO_ID DESC;
-- Esperado: um ciclo por execução do job, FIM preenchido, duração de poucos segundos.

WITH lotes_hoje AS (
    SELECT l.MODO, l.ORIGEM, l.STATUS, l.LOJA
    FROM dbo.GERADOR_LOTES AS l
    WHERE l.PUBLICADO_EM >= @inicio_hoje
)
SELECT MODO, ORIGEM, STATUS, COUNT(1) AS lotes, COUNT(DISTINCT LOJA) AS lojas
FROM lotes_hoje
GROUP BY MODO, ORIGEM, STATUS
ORDER BY MODO, ORIGEM, STATUS;
-- Esperado na sombra: só MODO = SOMBRA; ORIGEM em GONDOLA, PLACA, PROMOCLUBE.
GO
