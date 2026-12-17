/* =============================================================================
   020_indice_resultado.sql — índice de apoio ao passo publicar (spec 6.2)
   -----------------------------------------------------------------------------
   ORDEM DOS SCRIPTS
     fase sombra : 010 → 011 → 020 → 030 (@MODO = 'SOMBRA')
     virada      : 040 (só se D1 aprovado, com @SO_MOSTRAR = 0) → 032 → 030 (@MODO = 'PRODUCAO', com @CORTE) → 031
     volta atrás : 099 (remoções definitivas: 099b, só com ok do Lucas)

   O QUE FAZ
     Cria IX_EPR_CRIADO_EM em PBS_PROMOFARMA_DADOS.dbo.ETIQUETA_PLACAS_RESULTADO
     (CRIADO_EM) INCLUDE (IMPRESSAO_ETIQUETA_PLACA, loja, PROCFIT_TIPO).
     Hoje a tabela só tem a PK clustered em ID: sem este índice o passo
     publicar varreria a tabela inteira (~367 MB) a cada 10 minutos.
     A coluna de loja se chama "loja" (minúsculo) na tabela real; a collation
     é CI, então LOJA e loja funcionam nas consultas.

   COMO
     ONLINE = ON (a edição é Enterprise, conferência 1b): o job e o app
     continuam lendo e gravando durante a criação. SORT_IN_TEMPDB = ON tira a
     ordenação do arquivo de dados. Só cria se o índice ainda não existir.

   QUANDO RODAR
     Fase sombra, antes do 030. De preferência fora do horário de pico do job
     (07:00–07:30). Volta atrás: o índice pode ficar (não muda nenhum
     resultado); se for preciso tirar, o DROP está no 099, comentado.
   ============================================================================= */

USE PBS_PROMOFARMA_DADOS;
GO

/* -----------------------------------------------------------------------------
   ANTES — índices que a tabela tem hoje (esperado: só PK_ETIQUETA_PLACAS_RESULTADO)
   ----------------------------------------------------------------------------- */
WITH indices AS (
    SELECT i.name AS indice, i.type_desc, i.is_primary_key
    FROM sys.indexes AS i
    WHERE i.object_id = OBJECT_ID(N'dbo.ETIQUETA_PLACAS_RESULTADO')
      AND i.index_id > 0
)
SELECT indice, type_desc, is_primary_key
FROM indices
ORDER BY indice;
GO

/* -----------------------------------------------------------------------------
   CRIAÇÃO
   ----------------------------------------------------------------------------- */
IF NOT EXISTS (
    SELECT 1
    FROM sys.indexes AS i
    WHERE i.object_id = OBJECT_ID(N'dbo.ETIQUETA_PLACAS_RESULTADO')
      AND i.name = N'IX_EPR_CRIADO_EM'
)
BEGIN
    CREATE NONCLUSTERED INDEX IX_EPR_CRIADO_EM
        ON dbo.ETIQUETA_PLACAS_RESULTADO (CRIADO_EM)
        INCLUDE (IMPRESSAO_ETIQUETA_PLACA, loja, PROCFIT_TIPO)
        WITH (ONLINE = ON, SORT_IN_TEMPDB = ON);
    PRINT 'IX_EPR_CRIADO_EM criado.';
END
ELSE
    PRINT 'IX_EPR_CRIADO_EM ja existia: nada feito.';
GO

/* -----------------------------------------------------------------------------
   DEPOIS — validação
   1) o índice existe, com CRIADO_EM na chave e as 3 colunas no INCLUDE;
   2) tamanho do índice (páginas e MB);
   3) teste de uso: a consulta abaixo tem a mesma forma do passo publicar.
      Rodar com "Incluir plano de execução real" (Ctrl+M): o plano deve
      mostrar Index Seek em IX_EPR_CRIADO_EM, sem Key Lookup e sem
      CONVERT_IMPLICIT em CRIADO_EM.
   ----------------------------------------------------------------------------- */
WITH colunas AS (
    SELECT i.name AS indice, c.name AS coluna, ic.key_ordinal, ic.is_included_column
    FROM sys.indexes AS i
    JOIN sys.index_columns AS ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id
    JOIN sys.columns AS c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
    WHERE i.object_id = OBJECT_ID(N'dbo.ETIQUETA_PLACAS_RESULTADO')
      AND i.name = N'IX_EPR_CRIADO_EM'
)
SELECT indice, coluna, key_ordinal, is_included_column
FROM colunas
ORDER BY is_included_column, key_ordinal, coluna;
-- Esperado: CRIADO_EM (key_ordinal 1, is_included_column 0) + IMPRESSAO_ETIQUETA_PLACA, loja, PROCFIT_TIPO (incluídas).

WITH tamanho AS (
    SELECT ps.index_id, ps.used_page_count, ps.row_count
    FROM sys.dm_db_partition_stats AS ps
    JOIN sys.indexes AS i ON i.object_id = ps.object_id AND i.index_id = ps.index_id
    WHERE ps.object_id = OBJECT_ID(N'dbo.ETIQUETA_PLACAS_RESULTADO')
      AND i.name = N'IX_EPR_CRIADO_EM'
)
SELECT SUM(used_page_count) AS paginas,
       CAST(SUM(used_page_count) * 8 / 1024.0 AS decimal(10, 1)) AS mb,
       SUM(row_count) AS linhas
FROM tamanho;

DECLARE @inicio_ontem datetime = DATEADD(day, -1, CAST(CAST(GETDATE() AS date) AS datetime));

WITH recentes AS (
    SELECT r.IMPRESSAO_ETIQUETA_PLACA, r.loja, r.PROCFIT_TIPO
    FROM dbo.ETIQUETA_PLACAS_RESULTADO AS r
    WHERE r.CRIADO_EM >= @inicio_ontem
)
SELECT PROCFIT_TIPO, COUNT(1) AS linhas, COUNT(DISTINCT IMPRESSAO_ETIQUETA_PLACA) AS lotes
FROM recentes
GROUP BY PROCFIT_TIPO
ORDER BY PROCFIT_TIPO;
GO
