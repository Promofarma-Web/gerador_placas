/* =============================================================================
   031_agenda_job.sql — agenda nova do job e desvio do antigo passo 2 (virada)
   -----------------------------------------------------------------------------
   ORDEM DOS SCRIPTS
     fase sombra : 010 → 011 → 020 → 030 (@MODO = 'SOMBRA')
     virada      : 040 (só se D1 aprovado, com @SO_MOSTRAR = 0) → 032 → 030 (@MODO = 'PRODUCAO', com @CORTE) → 031
     volta atrás : 099 (remoções definitivas: 099b, só com ok do Lucas)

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
     Último script da virada, depois do 030 (PRODUCAO).
     @COM_D1 = 0 é o padrão. @COM_D1 = 1 só com o 040 (D1) já aplicado: o
     script confere o texto do D1 na procedure (sys.sql_modules do
     PBS_PROMOFARMA_DADOS) e para se não achar. Sem D1, rodar o passo 1 de
     madrugada cria lote de gôndola com o preço da madrugada e bloqueia a
     segunda troca (spec 6.1).
     Não roda com o job em execução: esperar o ciclo terminar.

   GUARDAR A SAÍDA "ANTES"
     O script mostra a agenda como está antes de mudar. SALVAR essa saída
     (copiar a grade ou "Salvar resultados como") da PRIMEIRA execução na
     virada — numa segunda execução o "antes" já é a agenda nova. É a referência do 099 se a
     agenda real for diferente da que o 099 recoloca (30 min, 07:00–23:59).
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

DECLARE @COM_D1 bit = 0;   -- 0 = das 07:00 às 23:59 (padrão); 1 = 24 h, só com o D1 aplicado pelo 040

DECLARE @JOB         sysname = N'PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS';
DECLARE @SCHEDULE_ID int     = 2367;
DECLARE @job_id      uniqueidentifier;
DECLARE @qtd         int;
DECLARE @id_passo1   int;
DECLARE @id_result   int;
DECLARE @rodando     int;
DECLARE @def_proc    nvarchar(max);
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

-- 24 h só com o D1 aplicado (texto do 040 na definição, lida no próprio PBS_PROMOFARMA_DADOS)
IF @COM_D1 = 1
BEGIN
    WITH modulo AS (
        SELECT m.definition
        FROM PBS_PROMOFARMA_DADOS.sys.sql_modules AS m
        JOIN PBS_PROMOFARMA_DADOS.sys.objects AS o ON o.object_id = m.object_id
        JOIN PBS_PROMOFARMA_DADOS.sys.schemas AS sc ON sc.schema_id = o.schema_id
        WHERE sc.name = N'dbo'
          AND o.name = N'GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS'
    )
    SELECT @def_proc = definition FROM modulo;

    IF @def_proc IS NULL OR CHARINDEX(N'E.PRECO_VENDA = CAST(A.PRECO_VENDA', @def_proc) = 0
    BEGIN
        RAISERROR('@COM_D1 = 1, mas o D1 nao esta na procedure (rodar o 040 com @SO_MOSTRAR = 0 antes, ou usar @COM_D1 = 0). Nada foi alterado.', 16, 1);
        RETURN;
    END;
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
PRINT 'SALVAR a grade "ANTES" acima: e a referencia do 099 se a agenda real for diferente da que ele recoloca.';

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
