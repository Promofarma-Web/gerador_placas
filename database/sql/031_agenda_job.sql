/* =============================================================================
   031_agenda_job.sql — agenda nova do job e desvio do antigo passo 2 (virada)
   -----------------------------------------------------------------------------
   ORDEM DOS SCRIPTS
     fase sombra : 010 → 011 → 020 → 030 (@MODO = 'SOMBRA')
     virada      : 032 → 031 → 040 (só se D1) → 030 (@MODO = 'PRODUCAO')
     volta atrás : 099

   O QUE FAZ (spec 6.3)
     1. Agenda 2367 "execução diária" do job
        "PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS":
          hoje : diário, a cada 30 min, das 07:00:00 às 23:59:59;
          nova : diário, a cada 10 min,
                   @COM_D1 = 1 → das 00:00:00 às 23:59:59 (24 h, D1 aprovada);
                   @COM_D1 = 0 → das 07:00:00 às 23:59:59 (sem D1).
     2. Antigo passo 2 "Exec Procedure Placas não criadas" (só um comentário,
        não faz nada): em vez de APAGAR o passo, o passo 1 passa a desviar
        direto para "Criação da tabela resultado" (on_success_action = 4,
        "vai para o step"). Decisão do controle: preferir desvio reversível a
        sp_delete_jobstep. O 099 devolve o passo 1 para "vai para o próximo".
     Os passos são achados pelo NOME, nunca pelo número; se um nome não for
     encontrado, o script para sem mudar nada.

   QUANDO RODAR
     Na virada, depois do 032. Se @COM_D1 = 1, rodar também o 040 (D1) na
     mesma virada: sem D1, rodar o passo 1 de madrugada cria lote de gôndola
     com o preço da madrugada e bloqueia a segunda troca (spec 6.1).
     Conferir no app: com @COM_D1 = 0, o vigia precisa de
     GERADOR_VIGIA_CICLO_INICIO=07:00 (senão alerta "ciclo atrasado" de
     madrugada). O padrão do app (00:00–24:00) corresponde a @COM_D1 = 1.

   VOLTA ATRÁS
     099 recoloca exatamente a agenda antiga (30 min, 07:00:00–23:59:59) e o
     desvio do passo 1.
   ============================================================================= */

USE msdb;
GO

SET NOCOUNT ON;
SET XACT_ABORT ON;

DECLARE @COM_D1 bit = 1;   -- 1 = 24 h (D1 aprovada e aplicada pelo 040); 0 = das 07:00 às 23:59

DECLARE @JOB         sysname = N'PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS';
DECLARE @SCHEDULE_ID int     = 2367;
DECLARE @job_id      uniqueidentifier;
DECLARE @qtd         int;
DECLARE @id_passo1   int;
DECLARE @id_result   int;
DECLARE @inicio      int = CASE WHEN @COM_D1 = 1 THEN 0 ELSE 70000 END;   -- HHMMSS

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

-- a agenda 2367 precisa existir, ser a "execução diária" e estar ligada a este job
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

/* ---------- ANTES ---------- */
WITH agenda AS (
    SELECT sc.schedule_id, sc.name, sc.enabled, sc.freq_type, sc.freq_interval,
           sc.freq_subday_type, sc.freq_subday_interval, sc.active_start_time, sc.active_end_time
    FROM dbo.sysschedules AS sc
    WHERE sc.schedule_id = @SCHEDULE_ID
)
SELECT 'ANTES' AS momento, schedule_id, name, enabled, freq_type, freq_interval,
       freq_subday_type, freq_subday_interval, active_start_time, active_end_time
FROM agenda;

/* ---------- mudança ---------- */
BEGIN TRY
    BEGIN TRANSACTION;

    EXEC dbo.sp_update_schedule
        @schedule_id          = @SCHEDULE_ID,
        @freq_type            = 4,      -- diário
        @freq_interval        = 1,      -- todo dia
        @freq_subday_type     = 4,      -- em minutos
        @freq_subday_interval = 10,     -- a cada 10 min
        @active_start_time    = @inicio,
        @active_end_time      = 235959;

    -- passo 1 → direto para "Criação da tabela resultado" (pula o antigo passo 2, sem apagá-lo)
    EXEC dbo.sp_update_jobstep
        @job_id             = @job_id,
        @step_id            = @id_passo1,
        @on_success_action  = 4,
        @on_success_step_id = @id_result;

    COMMIT TRANSACTION;
    PRINT CONCAT('Agenda: a cada 10 min a partir de ', @inicio, ' (HHMMSS) ate 235959. Passo ',
                 @id_passo1, ' desvia para o passo ', @id_result, '.');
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
   1) agenda: freq_type 4, freq_subday_type 4, freq_subday_interval 10,
      active_start_time 0 (com D1) ou 70000 (sem D1), active_end_time 235959;
   2) passos: o passo 1 com on_success_action 4 e on_success_step_id = step de
      "Criação da tabela resultado" (3); o antigo passo 2 continua lá, sem uso;
   3) próxima execução prevista (sysjobschedules é atualizado pelo Agent em
      até ~20 min; se ainda mostrar o horário antigo, conferir de novo depois).
   ----------------------------------------------------------------------------- */
WITH agenda AS (
    SELECT sc.schedule_id, sc.name, sc.enabled, sc.freq_type, sc.freq_interval,
           sc.freq_subday_type, sc.freq_subday_interval, sc.active_start_time, sc.active_end_time
    FROM dbo.sysschedules AS sc
    WHERE sc.schedule_id = 2367
)
SELECT 'DEPOIS' AS momento, schedule_id, name, enabled, freq_type, freq_interval,
       freq_subday_type, freq_subday_interval, active_start_time, active_end_time
FROM agenda;

WITH job AS (
    SELECT j.job_id
    FROM dbo.sysjobs AS j
    WHERE j.name = N'PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS'
),
passos AS (
    SELECT s.job_id, s.step_id, s.step_name, s.on_success_action, s.on_success_step_id,
           s.on_fail_action, s.on_fail_step_id
    FROM dbo.sysjobsteps AS s
)
SELECT p.step_id, p.step_name, p.on_success_action, p.on_success_step_id, p.on_fail_action, p.on_fail_step_id
FROM job AS j
JOIN passos AS p ON p.job_id = j.job_id
ORDER BY p.step_id;

WITH proxima AS (
    SELECT js.schedule_id, js.next_run_date, js.next_run_time
    FROM dbo.sysjobschedules AS js
    WHERE js.schedule_id = 2367
)
SELECT schedule_id, next_run_date, next_run_time
FROM proxima;
GO
