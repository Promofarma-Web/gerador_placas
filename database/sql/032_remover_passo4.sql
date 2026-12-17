/* =============================================================================
   032_remover_passo4.sql — virada: o "Registro controle diario" deixa de rodar
   -----------------------------------------------------------------------------
   ORDEM DOS SCRIPTS
     fase sombra : 010 → 011 → 020 → 030 (@MODO = 'SOMBRA')
     virada      : 040 (só se D1 aprovado, com @SO_MOSTRAR = 0) → 032 → 030 (@MODO = 'PRODUCAO', com @CORTE) → 031
     volta atrás : 099 (remoções definitivas: 099b, só com ok do Lucas)

   O QUE FAZ (spec 6.3 e 11.3)
     O antigo passo 4 "Registro controle diario" (hoje o step 5, depois do
     publicar) alimenta ETIQUETA_PLACAS_RESULTADO_CONTROLE, que é a entrada do
     timer antigo. Na virada ele precisa parar.
     Decisão do controle: NÃO apagar o passo (sp_delete_jobstep). O passo
     "Publicar lotes do gerador" passa a:
       on_success_action = 1  (sai com sucesso) → o step seguinte nunca roda;
       on_fail_action    = 2  (sai com falha)   → falha no publicar aparece no
                                                  histórico do job e o vigia
                                                  alerta (ciclo atrasado), em
                                                  vez de cair no fluxo antigo.
     O passo antigo fica no job, intacto, sem ser alcançado. O 099 devolve os
     dois desvios para "vai para o próximo" (3) e o fluxo antigo volta.
     Os passos são achados pelo NOME; se não forem encontrados, nada muda.

   QUANDO RODAR
     Na virada, depois do 040 (se D1) e antes do 030 (PRODUCAO), com o timer
     antigo já desligado (systemctl disable --now gerador-placas-recover.timer).
     Anotar o horário em que a última execução do timer terminou: é o @CORTE
     do 030 (comando no cabeçalho do 030).
     Não roda com o job em execução: esperar o ciclo terminar.
   ============================================================================= */

USE msdb;
GO

SET NOCOUNT ON;
SET XACT_ABORT ON;

DECLARE @JOB         sysname = N'PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS';
DECLARE @PASSO       sysname = N'Publicar lotes do gerador';
DECLARE @job_id      uniqueidentifier;
DECLARE @qtd         int;
DECLARE @id_publica  int;
DECLARE @id_controle int;
DECLARE @rodando     int;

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

WITH passo AS (
    SELECT s.step_id
    FROM dbo.sysjobsteps AS s
    WHERE s.job_id = @job_id
      AND s.step_name = @PASSO
)
SELECT @qtd = COUNT(1), @id_publica = MAX(step_id) FROM passo;

IF @qtd <> 1
BEGIN
    RAISERROR('Passo "Publicar lotes do gerador" nao encontrado (rodar o 030 antes). Nada foi alterado.', 16, 1);
    RETURN;
END;

WITH passo AS (
    SELECT s.step_id
    FROM dbo.sysjobsteps AS s
    WHERE s.job_id = @job_id
      AND s.step_name LIKE N'Registro controle di%rio'
)
SELECT @qtd = COUNT(1), @id_controle = MAX(step_id) FROM passo;

IF @qtd <> 1
BEGIN
    RAISERROR('Passo "Registro controle diario" nao encontrado (ou mais de um). Nada foi alterado.', 16, 1);
    RETURN;
END;

IF @id_controle <> @id_publica + 1
BEGIN
    RAISERROR('O "Registro controle diario" nao e o step logo depois do publicar. Conferir a ordem dos passos; nada foi alterado.', 16, 1);
    RETURN;
END;

/* ---------- ANTES ---------- */
WITH passos AS (
    SELECT s.step_id, s.step_name, s.on_success_action, s.on_success_step_id, s.on_fail_action, s.on_fail_step_id
    FROM dbo.sysjobsteps AS s
    WHERE s.job_id = @job_id
)
SELECT 'ANTES' AS momento, step_id, step_name, on_success_action, on_success_step_id, on_fail_action, on_fail_step_id
FROM passos
ORDER BY step_id;

/* ---------- mudança ---------- */
BEGIN TRY
    BEGIN TRANSACTION;

    EXEC dbo.sp_update_jobstep
        @job_id            = @job_id,
        @step_id           = @id_publica,
        @on_success_action = 1,   -- sai com sucesso: "Registro controle diario" não roda mais
        @on_fail_action    = 2;   -- sai com falha: aparece no histórico, não cai no fluxo antigo

    COMMIT TRANSACTION;
    PRINT CONCAT('Publicar (step ', @id_publica, ') agora encerra o job. Step ', @id_controle,
                 ' (Registro controle diario) fica no job sem ser alcancado.');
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
   1) "Publicar lotes do gerador": on_success_action 1, on_fail_action 2;
      "Registro controle diario" continua listado (não foi apagado).
   2) Depois do próximo ciclo do job: o histórico mostra o publicar como
      último passo executado (o step do controle não aparece).
   3) ETIQUETA_PLACAS_RESULTADO_CONTROLE para de receber linhas novas
      (contagem igual antes e depois do ciclo seguinte).
   ----------------------------------------------------------------------------- */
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
SELECT 'DEPOIS' AS momento, p.step_id, p.step_name, p.on_success_action, p.on_success_step_id,
       p.on_fail_action, p.on_fail_step_id
FROM job AS j
JOIN passos AS p ON p.job_id = j.job_id
ORDER BY p.step_id;

-- Histórico das últimas execuções (por passo), para conferir depois do próximo ciclo.
WITH job AS (
    SELECT j.job_id
    FROM dbo.sysjobs AS j
    WHERE j.name = N'PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS'
),
historico AS (
    SELECT TOP (30) h.job_id, h.instance_id, h.step_id, h.step_name, h.run_status, h.run_date, h.run_time, h.run_duration
    FROM dbo.sysjobhistory AS h
    JOIN job AS j ON j.job_id = h.job_id
    ORDER BY h.instance_id DESC
)
SELECT instance_id, step_id, step_name, run_status, run_date, run_time, run_duration
FROM historico
ORDER BY instance_id DESC;
GO

-- Linhas da tabela de controle (rodar agora e de novo depois do próximo ciclo: não deve crescer).
USE PBS_PROMOFARMA_DADOS;
GO
WITH linhas AS (
    SELECT SUM(p.rows) AS linhas
    FROM sys.partitions AS p
    WHERE p.object_id = OBJECT_ID(N'dbo.ETIQUETA_PLACAS_RESULTADO_CONTROLE')
      AND p.index_id IN (0, 1)
)
SELECT linhas AS linhas_controle
FROM linhas;
GO
