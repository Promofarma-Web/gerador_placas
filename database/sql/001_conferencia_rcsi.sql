/*
  001_conferencia_rcsi.sql — SOMENTE LEITURA.
  Responde: o promofarma_api usa leitura por snapshot (READ_COMMITTED_SNAPSHOT)?
  - is_read_committed_snapshot_on = 1 → leitores (PriceHub) não esperam a gravação das requisições;
    a reserva da notificação depende do status DESFEITA (já implementado).
  - = 0 → leitores podem esperar enquanto os PDFs de uma loja são gravados.
*/
USE master;

WITH bd AS (
    SELECT name, is_read_committed_snapshot_on, snapshot_isolation_state_desc
    FROM sys.databases
    WHERE name = 'promofarma_api'
)
SELECT name, is_read_committed_snapshot_on, snapshot_isolation_state_desc
FROM bd;
