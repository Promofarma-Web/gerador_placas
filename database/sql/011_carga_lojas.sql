/* =============================================================================
   011_carga_lojas.sql — carga inicial de GERADOR_LOJAS
   -----------------------------------------------------------------------------
   ORDEM DOS SCRIPTS
     fase sombra : 010 → 011 → 020 → 030 (@MODO = 'SOMBRA')
     virada      : 040 (só se D1 aprovado, com @SO_MOSTRAR = 0) → 032 → 030 (@MODO = 'PRODUCAO', com @CORTE) → 031
     volta atrás : 099 (remoções definitivas: 099b, só com ok do Lucas)

   O QUE FAZ
     Insere em PROMOFARMA_API.dbo.GERADOR_LOJAS as lojas ativas do ERP
     (PBS_PROMOFARMA_DADOS.dbo.LOJAS com ATIVA = 'S', o mesmo critério das
     procedures; esperado: 90 lojas), todas com HORA_LIBERACAO = 07:00 e
     ATIVA = 'S'.
     Só insere loja que ainda NÃO está em GERADOR_LOJAS. Nunca altera uma linha
     que já existe (hora ajustada à mão fica como está). Pode rodar de novo.

   QUANDO RODAR
     Depois do 010, na fase sombra. Pode ser repetido depois para incluir loja
     nova. Loja que ficar inativa no ERP NÃO é desligada aqui: mudar ATIVA
     dela à mão em GERADOR_LOJAS (o despachante leva os lotes pendentes para
     SEM_ITENS).
   ============================================================================= */

USE PROMOFARMA_API;
GO

/* -----------------------------------------------------------------------------
   ANTES — quantas lojas o ERP tem ativas e quantas já estão em GERADOR_LOJAS
   ----------------------------------------------------------------------------- */
WITH erp AS (
    SELECT CAST(l.LOJA AS int) AS LOJA
    FROM PBS_PROMOFARMA_DADOS.dbo.LOJAS AS l
    WHERE l.ATIVA = 'S'
),
gerador AS (
    SELECT g.LOJA
    FROM dbo.GERADOR_LOJAS AS g
),
faltando AS (
    SELECT e.LOJA
    FROM erp AS e
    WHERE NOT EXISTS (SELECT 1 FROM gerador AS g WHERE g.LOJA = e.LOJA)
),
totais AS (
    SELECT 'ativas no ERP' AS item, COUNT(1) AS qtd FROM erp
    UNION ALL
    SELECT 'ja em GERADOR_LOJAS', COUNT(1) FROM gerador
    UNION ALL
    SELECT 'serao inseridas', COUNT(1) FROM faltando
)
SELECT item, qtd
FROM totais;
GO

/* -----------------------------------------------------------------------------
   CARGA
   ----------------------------------------------------------------------------- */
SET XACT_ABORT ON;
BEGIN TRANSACTION;

WITH erp AS (
    SELECT DISTINCT CAST(l.LOJA AS int) AS LOJA
    FROM PBS_PROMOFARMA_DADOS.dbo.LOJAS AS l
    WHERE l.ATIVA = 'S'
      AND l.LOJA IS NOT NULL
),
faltando AS (
    SELECT e.LOJA
    FROM erp AS e
    WHERE NOT EXISTS (
        SELECT 1
        FROM dbo.GERADOR_LOJAS AS g
        WHERE g.LOJA = e.LOJA
    )
)
INSERT INTO dbo.GERADOR_LOJAS (LOJA, HORA_LIBERACAO, ATIVA, ATUALIZADO_EM)
SELECT f.LOJA, CAST('07:00' AS time(0)), 'S', SYSDATETIME()
FROM faltando AS f;

PRINT CONCAT('Lojas inseridas: ', @@ROWCOUNT);

COMMIT TRANSACTION;
GO

/* -----------------------------------------------------------------------------
   DEPOIS — validação
   1) totais: GERADOR_LOJAS deve ter (pelo menos) as 90 ativas do ERP;
   2) diferenças nos dois sentidos (esperado: nenhuma "ativa no ERP e fora do
      gerador"; "no gerador e inativa no ERP" só se alguma loja mudou depois);
   3) distribuição por HORA_LIBERACAO (na carga, todas 07:00:00).
   ----------------------------------------------------------------------------- */
WITH erp AS (
    SELECT CAST(l.LOJA AS int) AS LOJA, l.ATIVA
    FROM PBS_PROMOFARMA_DADOS.dbo.LOJAS AS l
),
gerador AS (
    SELECT g.LOJA, g.ATIVA, g.HORA_LIBERACAO
    FROM dbo.GERADOR_LOJAS AS g
),
totais AS (
    SELECT 'ativas no ERP' AS item, COUNT(1) AS qtd FROM erp WHERE ATIVA = 'S'
    UNION ALL
    SELECT 'em GERADOR_LOJAS', COUNT(1) FROM gerador
    UNION ALL
    SELECT 'em GERADOR_LOJAS com ATIVA = S', COUNT(1) FROM gerador WHERE ATIVA = 'S'
)
SELECT item, qtd
FROM totais;

WITH erp AS (
    SELECT CAST(l.LOJA AS int) AS LOJA, l.ATIVA
    FROM PBS_PROMOFARMA_DADOS.dbo.LOJAS AS l
),
gerador AS (
    SELECT g.LOJA, g.ATIVA
    FROM dbo.GERADOR_LOJAS AS g
)
SELECT 'ativa no ERP e fora do gerador' AS diferenca, e.LOJA
FROM erp AS e
LEFT JOIN gerador AS g ON g.LOJA = e.LOJA
WHERE e.ATIVA = 'S' AND g.LOJA IS NULL
UNION ALL
SELECT 'no gerador e inativa/ausente no ERP', g.LOJA
FROM gerador AS g
LEFT JOIN erp AS e ON e.LOJA = g.LOJA
WHERE g.ATIVA = 'S' AND (e.LOJA IS NULL OR e.ATIVA <> 'S' OR e.ATIVA IS NULL)
ORDER BY diferenca, LOJA;

WITH gerador AS (
    SELECT g.HORA_LIBERACAO
    FROM dbo.GERADOR_LOJAS AS g
)
SELECT HORA_LIBERACAO, COUNT(1) AS lojas
FROM gerador
GROUP BY HORA_LIBERACAO
ORDER BY HORA_LIBERACAO;
GO
