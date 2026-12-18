/* =============================================================================
   092_jobs_da_madrugada.sql — quais jobs do SQL Agent rodaram entre 01:00 e 07:00
   nos últimos 7 dias (só leitura). Usado para decidir o encadeamento do gerador
   no fim da "PROMOFARMA - PRICING - Precificação Processamento" (docs/backlog-gerador.md §3).
   run_time / run_duration vêm como número HHMMSS (13500 = 01:35:00).
   ========================================================================== */
DECLARE @desde int = CONVERT(int, CONVERT(char(8), DATEADD(DAY, -7, GETDATE()), 112));

WITH execucoes AS (
    SELECT h.job_id, h.run_date, h.run_time, h.run_duration, h.run_status
    FROM msdb.dbo.sysjobhistory AS h
    WHERE h.step_id = 0
      AND h.run_date >= @desde
      AND h.run_time BETWEEN 10000 AND 70000
),
por_job AS (
    SELECT e.job_id,
           COUNT(*)            AS EXECUCOES,
           MIN(e.run_time)     AS PRIMEIRO_INICIO,
           MAX(e.run_time)     AS ULTIMO_INICIO,
           MAX(e.run_duration) AS MAIOR_DURACAO_HHMMSS,
           SUM(CASE WHEN e.run_status = 1 THEN 1 ELSE 0 END) AS COM_EXITO
    FROM execucoes AS e
    GROUP BY e.job_id
)
SELECT j.name AS JOB, j.enabled AS HABILITADO,
       p.EXECUCOES, p.COM_EXITO, p.PRIMEIRO_INICIO, p.ULTIMO_INICIO, p.MAIOR_DURACAO_HHMMSS
FROM por_job AS p
JOIN msdb.dbo.sysjobs AS j ON j.job_id = p.job_id
ORDER BY j.name;
