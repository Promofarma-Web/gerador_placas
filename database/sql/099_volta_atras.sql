/* =============================================================================
   099_volta_atras.sql — volta atrás da virada (spec 11.4)
   -----------------------------------------------------------------------------
   ORDEM DOS SCRIPTS
     fase sombra : 010 → 011 → 020 → 030 (@MODO = 'SOMBRA')
     virada      : 032 → 031 → 040 (só se D1) → 030 (@MODO = 'PRODUCAO')
     volta atrás : 099

   ANTES DESTE SCRIPT (fora do banco, nesta ordem)
     1. GERADOR_MODO=sombra no app e parar os workers da fila;
     2. religar o timer: systemctl enable --now gerador-placas-recover.timer.

   O QUE FAZ (job "PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS")
     1. Agenda 2367 "execução diária" exatamente como era: diário
        (freq_type 4), a cada 30 min (freq_subday_type 4, intervalo 30), das
        07:00:00 às 23:59:59.
     2. Passo "Exec Procedure Placas": volta a "vai para o próximo" (desfaz o
        desvio do 031; o antigo passo 2, sem efeito, volta a ser executado).
     3. Passo "Publicar lotes do gerador": desvios de volta a "vai para o
        próximo" no sucesso e na falha (desfaz o 032) → o "Registro controle
        diario" volta a rodar a cada ciclo e o timer volta a ter entrada.
     4. O comando do passo publicar volta para @MODO = 'SOMBRA' (mesmo texto do
        030, só o modo trocado). A fila segue publicando em sombra, sem efeito
        para as lojas, como na fase 1.
     Os passos são achados pelo NOME. Se algum não for encontrado, nada muda.

   O QUE NÃO FAZ
     - NÃO desfaz o D1 (spec 11.4: é inofensivo para o fluxo antigo). Se for
       preciso: 040_proc_passo1_d1_volta.sql.
     - NÃO apaga nada. As tabelas novas ficam, sem uso. Os DROP estão no fim,
       COMENTADOS — só com ok do Lucas.

   QUANDO RODAR
     Só se a virada precisar ser desfeita. Leva segundos.
   ============================================================================= */

USE msdb;
GO

SET NOCOUNT ON;
SET XACT_ABORT ON;

DECLARE @JOB         sysname = N'PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS';
DECLARE @PASSO       sysname = N'Publicar lotes do gerador';
DECLARE @SCHEDULE_ID int     = 2367;
DECLARE @job_id      uniqueidentifier;
DECLARE @qtd         int;
DECLARE @id_passo1   int;
DECLARE @id_publica  int;
DECLARE @cmd         nvarchar(max);
DECLARE @marca_prod  nvarchar(100) = N'@MODO varchar(10) = ''PRODUCAO''';
DECLARE @marca_somb  nvarchar(100) = N'@MODO varchar(10) = ''SOMBRA''';

/* ---------- conferências (abortam sem mudar nada) ---------- */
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

WITH agenda AS (
    SELECT sc.schedule_id
    FROM dbo.sysschedules AS sc
    JOIN dbo.sysjobschedules AS js ON js.schedule_id = sc.schedule_id
    WHERE sc.schedule_id = @SCHEDULE_ID
      AND sc.name LIKE N'execu%o di%ria'
      AND js.job_id = @job_id
)
SELECT @qtd = COUNT(1) FROM agenda;

IF @qtd <> 1
BEGIN
    RAISERROR('Agenda 2367 "execucao diaria" nao encontrada neste job. Nada foi alterado.', 16, 1);
    RETURN;
END;

WITH passo AS (
    SELECT s.step_id
    FROM dbo.sysjobsteps AS s
    WHERE s.job_id = @job_id
      AND s.step_name = N'Exec Procedure Placas'
)
SELECT @qtd = COUNT(1), @id_passo1 = MAX(step_id) FROM passo;

IF @qtd <> 1
BEGIN
    RAISERROR('Passo "Exec Procedure Placas" nao encontrado (ou mais de um). Nada foi alterado.', 16, 1);
    RETURN;
END;

WITH passo AS (
    SELECT s.step_id, s.command
    FROM dbo.sysjobsteps AS s
    WHERE s.job_id = @job_id
      AND s.step_name = @PASSO
)
SELECT @qtd = COUNT(1), @id_publica = MAX(step_id), @cmd = MAX(command) FROM passo;

IF @qtd <> 1
BEGIN
    RAISERROR('Passo "Publicar lotes do gerador" nao encontrado (ou mais de um). Nada foi alterado.', 16, 1);
    RETURN;
END;

IF CHARINDEX(@marca_prod, @cmd) = 0 AND CHARINDEX(@marca_somb, @cmd) = 0
BEGIN
    RAISERROR('Comando do passo publicar sem a linha de @MODO esperada (foi editado a mao?). Nada foi alterado.', 16, 1);
    RETURN;
END;

/* ---------- ANTES ---------- */
WITH agenda AS (
    SELECT sc.schedule_id, sc.name, sc.freq_type, sc.freq_interval, sc.freq_subday_type,
           sc.freq_subday_interval, sc.active_start_time, sc.active_end_time
    FROM dbo.sysschedules AS sc
    WHERE sc.schedule_id = @SCHEDULE_ID
)
SELECT 'ANTES' AS momento, schedule_id, name, freq_type, freq_interval, freq_subday_type,
       freq_subday_interval, active_start_time, active_end_time
FROM agenda;

WITH passos AS (
    SELECT s.step_id, s.step_name, s.on_success_action, s.on_success_step_id, s.on_fail_action, s.on_fail_step_id
    FROM dbo.sysjobsteps AS s
    WHERE s.job_id = @job_id
)
SELECT 'ANTES' AS momento, step_id, step_name, on_success_action, on_success_step_id, on_fail_action, on_fail_step_id
FROM passos
ORDER BY step_id;

/* ---------- volta ---------- */
SET @cmd = REPLACE(@cmd, @marca_prod, @marca_somb);

BEGIN TRY
    BEGIN TRANSACTION;

    -- 1. agenda antiga
    EXEC dbo.sp_update_schedule
        @schedule_id          = @SCHEDULE_ID,
        @freq_type            = 4,       -- diário
        @freq_interval        = 1,
        @freq_subday_type     = 4,       -- em minutos
        @freq_subday_interval = 30,      -- a cada 30 min
        @active_start_time    = 70000,   -- 07:00:00
        @active_end_time      = 235959;  -- 23:59:59

    -- 2. passo 1 volta a seguir para o próximo
    EXEC dbo.sp_update_jobstep
        @job_id             = @job_id,
        @step_id            = @id_passo1,
        @on_success_action  = 3,
        @on_success_step_id = 0;

    -- 3 e 4. publicar: próximo no sucesso e na falha, e modo SOMBRA
    EXEC dbo.sp_update_jobstep
        @job_id            = @job_id,
        @step_id           = @id_publica,
        @on_success_action = 3,
        @on_success_step_id = 0,
        @on_fail_action    = 3,
        @on_fail_step_id   = 0,
        @command           = @cmd;

    COMMIT TRANSACTION;
    PRINT 'Volta atras aplicada: agenda de 30 min (07:00-23:59), fluxo antigo religado, publicar em SOMBRA.';
END TRY
BEGIN CATCH
    IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
    DECLARE @erro nvarchar(4000) = ERROR_MESSAGE();
    RAISERROR('Falha; nada foi alterado. Erro: %s', 16, 1, @erro);
    RETURN;
END CATCH;
GO

/* -----------------------------------------------------------------------------
   DEPOIS — validação
   1) agenda: freq_type 4, freq_interval 1, freq_subday_type 4,
      freq_subday_interval 30, active_start_time 70000, active_end_time 235959;
   2) passos: todos com on_success_action 3, menos o "Registro controle
      diario" (1, como sempre foi); publicar com on_fail_action 3; modo SOMBRA;
   3) depois do próximo ciclo: ETIQUETA_PLACAS_RESULTADO_CONTROLE volta a
      receber linhas e o timer volta a gerar (journalctl do timer).
   ----------------------------------------------------------------------------- */
WITH agenda AS (
    SELECT sc.schedule_id, sc.name, sc.freq_type, sc.freq_interval, sc.freq_subday_type,
           sc.freq_subday_interval, sc.active_start_time, sc.active_end_time
    FROM dbo.sysschedules AS sc
    WHERE sc.schedule_id = 2367
)
SELECT 'DEPOIS' AS momento, schedule_id, name, freq_type, freq_interval, freq_subday_type,
       freq_subday_interval, active_start_time, active_end_time
FROM agenda;

WITH job AS (
    SELECT j.job_id
    FROM dbo.sysjobs AS j
    WHERE j.name = N'PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS'
),
passos AS (
    SELECT s.job_id, s.step_id, s.step_name, s.on_success_action, s.on_success_step_id,
           s.on_fail_action, s.on_fail_step_id, s.command
    FROM dbo.sysjobsteps AS s
)
SELECT 'DEPOIS' AS momento, p.step_id, p.step_name, p.on_success_action, p.on_success_step_id,
       p.on_fail_action, p.on_fail_step_id,
       CASE
           WHEN CHARINDEX(N'@MODO varchar(10) = ''PRODUCAO''', p.command) > 0 THEN 'PRODUCAO'
           WHEN CHARINDEX(N'@MODO varchar(10) = ''SOMBRA''',   p.command) > 0 THEN 'SOMBRA'
       END AS modo_no_comando
FROM job AS j
JOIN passos AS p ON p.job_id = j.job_id
ORDER BY p.step_id;
GO

/* =============================================================================
   REMOÇÕES DEFINITIVAS — COMENTADAS. SÓ COM OK DO LUCAS.
   -----------------------------------------------------------------------------
   Nada abaixo roda sozinho. Cada bloco apaga algo sem volta (dados das tabelas
   novas, histórico de lotes e notificações). Spec 11.4: na volta atrás as
   tabelas novas FICAM, sem uso. Só descomentar depois de um "pode" explícito
   do Lucas, e depois de conferir as contagens (bloco de validação do 010).
   ============================================================================= */

/* -- (a) tirar o passo publicar do job (o 099 acima já o deixa inofensivo, em SOMBRA)
USE msdb;
GO
EXEC dbo.sp_delete_jobstep
    @job_name = N'PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS',
    @step_id  = 4;   -- CONFERIR antes, pelo nome, que o step 4 é "Publicar lotes do gerador"
GO
*/

/* -- (b) tabelas novas da fila — SÓ COM OK DO LUCAS (ordem por causa das FKs)
USE PROMOFARMA_API;
GO
DROP TABLE IF EXISTS dbo.GERADOR_LOTE_REQUISICOES;
DROP TABLE IF EXISTS dbo.GERADOR_LOTES;
DROP TABLE IF EXISTS dbo.GERADOR_NOTIFICACOES;
DROP TABLE IF EXISTS dbo.GERADOR_CICLOS;
DROP TABLE IF EXISTS dbo.GERADOR_GONDOLA_VIGENTE;
DROP TABLE IF EXISTS dbo.GERADOR_LOJAS;
GO
*/

/* -- (c) tabelas da fila/cache do Laravel — SÓ COM OK DO LUCAS
   Conferir antes se nenhuma outra aplicação usa estas tabelas em PROMOFARMA_API.
USE PROMOFARMA_API;
GO
DROP TABLE IF EXISTS dbo.jobs;
DROP TABLE IF EXISTS dbo.job_batches;
DROP TABLE IF EXISTS dbo.failed_jobs;
DROP TABLE IF EXISTS dbo.cache;
DROP TABLE IF EXISTS dbo.cache_locks;
GO
*/

/* -- (d) índice de apoio do 020 — SÓ COM OK DO LUCAS (não atrapalha o fluxo antigo)
USE PBS_PROMOFARMA_DADOS;
GO
DROP INDEX IF EXISTS IX_EPR_CRIADO_EM ON dbo.ETIQUETA_PLACAS_RESULTADO;
GO
*/
