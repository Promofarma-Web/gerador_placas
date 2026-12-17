/* =============================================================================
   040_proc_passo1_d1.sql — D1: a segunda troca de preço da noite vira etiqueta
   -----------------------------------------------------------------------------
   *** SÓ APLICAR SE A DECISÃO D1 FOR APROVADA (Lucas + Marcos) ***

   ORDEM DOS SCRIPTS
     fase sombra : 010 → 011 → 020 → 030 (@MODO = 'SOMBRA')
     virada      : 040 (só se D1 aprovado, com @SO_MOSTRAR = 0) → 032 → 030 (@MODO = 'PRODUCAO', com @CORTE) → 031
     volta atrás : 099 (não desfaz o D1; para desfazer: 040_proc_passo1_d1_volta.sql)

   O QUE FAZ (spec 6.1)
     Em PBS_PROMOFARMA_DADOS.dbo.GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS,
     no bloco de inserção em REGISTROS_PROMOCOES_AGRUPAMENTO_ETIQUETAS, o
     LEFT JOIN E (anti-join com E.REG_MASTER_ORIGEM IS NULL) termina em
         ... = CONVERT(DATE, B.VALIDADE_DE)
     Logo depois dessa âncora, o script soma
         AND E.PRECO_VENDA = CAST(A.PRECO_VENDA AS numeric(15,2)) /* 16/12/2026 D1: ... (spec 6.1) */
     O CAST deixa o preço de A no tipo da coluna de destino
     (REGISTROS_PROMOCOES_AGRUPAMENTO_ETIQUETAS.PRECO_VENDA é numeric(15,2));
     o primeiro bloco abaixo mostra o tipo de PRODUTOS_PARAMETROS_EMPRESAS.PRECO_VENDA.
     Assim uma nova troca de preço do mesmo produto/encarte/loja/dia gera uma
     nova linha (e um novo lote), em vez de ser bloqueada pela primeira.

   COMO (sem redigitar a procedure)
     O ALTER é montado a partir de OBJECT_DEFINITION da procedure atual:
       - a âncora 'CONVERT(DATE, B.VALIDADE_DE)' precisa aparecer EXATAMENTE uma
         vez (os blocos comentados usam B.MOVIMENTO/B.DATA_ATUALIZACAO);
       - a âncora precisa estar dentro do LEFT JOIN E: depois de
         'LEFT JOIN REGISTROS_PROMOCOES_AGRUPAMENTO_ETIQUETAS E' e antes do
         'E.REG_MASTER_ORIGEM IS NULL' seguinte; senão, para;
       - se a definição já tiver 'E.PRECO_VENDA = CAST(A.PRECO_VENDA', para (já aplicado);
       - o primeiro 'CREATE PROCEDURE' vira 'ALTER PROCEDURE' (permissões ficam);
       - ANSI_NULLS e QUOTED_IDENTIFIER da procedure precisam estar ON (são os
         que este script usa no ALTER); se não estiverem, para.
     Qualquer conferência que falhe → RAISERROR e nada é alterado.

   MODO CONFERÊNCIA
     @SO_MOSTRAR = 1 (padrão): só imprime (aba Mensagens) o tamanho da
     definição e o trecho de ~200 caracteres em volta da âncora, antes e
     depois. NÃO altera nada. Conferir o trecho; para aplicar, trocar para 0
     e rodar de novo.
     Recomendado antes de aplicar: no SSMS, botão direito na procedure →
     "Gerar Script como → CREATE para → Arquivo", e guardar a cópia.

   VALIDAÇÃO FUNCIONAL (spec 6.1, ambiente de teste ou com o Marcos)
     Rodar a procedure duas vezes seguidas sem troca de preço: a segunda não
     insere nada. Com troca de preço de um produto num encarte de teste:
     insere exatamente uma linha nova.

   QUANDO RODAR
     Primeiro passo da virada, só se o D1 for aprovado: uma vez com
     @SO_MOSTRAR = 1 (conferir) e depois com @SO_MOSTRAR = 0 (aplicar).
   ============================================================================= */

USE PBS_PROMOFARMA_DADOS;
GO

/* -----------------------------------------------------------------------------
   Só leitura: tipo do PRECO_VENDA dos dois lados da comparação do D1
   ----------------------------------------------------------------------------- */
WITH colunas AS (
    SELECT c.TABLE_NAME, c.COLUMN_NAME, c.DATA_TYPE, c.NUMERIC_PRECISION, c.NUMERIC_SCALE
    FROM INFORMATION_SCHEMA.COLUMNS AS c
    WHERE c.TABLE_SCHEMA = N'dbo'
      AND c.TABLE_NAME IN (N'PRODUTOS_PARAMETROS_EMPRESAS', N'REGISTROS_PROMOCOES_AGRUPAMENTO_ETIQUETAS')
      AND c.COLUMN_NAME = N'PRECO_VENDA'
)
SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, NUMERIC_PRECISION, NUMERIC_SCALE
FROM colunas
ORDER BY TABLE_NAME;
PRINT 'Conferir na grade: PRECO_VENDA de PRODUTOS_PARAMETROS_EMPRESAS (lado A) e da tabela de agrupamento (lado E, numeric(15,2)).';
GO
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

SET NOCOUNT ON;

DECLARE @SO_MOSTRAR bit = 1;   -- 1 = modo conferência (só mostra); 0 = aplica o ALTER

DECLARE @proc   nvarchar(300) = N'dbo.GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS';
DECLARE @ancora nvarchar(100) = N'CONVERT(DATE, B.VALIDADE_DE)';
DECLARE @ja     nvarchar(100) = N'E.PRECO_VENDA = CAST(A.PRECO_VENDA';
DECLARE @join   nvarchar(100) = N'LEFT JOIN REGISTROS_PROMOCOES_AGRUPAMENTO_ETIQUETAS E';
DECLARE @master nvarchar(100) = N'E.REG_MASTER_ORIGEM IS NULL';
-- NCHAR(231) = "ç": o texto inserido fica igual mesmo se o SSMS abrir este arquivo com outra codificação
DECLARE @texto  nvarchar(400) = N' AND E.PRECO_VENDA = CAST(A.PRECO_VENDA AS numeric(15,2)) /* 16/12/2026 D1: segunda troca de pre'
                                + NCHAR(231) + N'o da noite gera nova linha (spec 6.1) */';
DECLARE @create nvarchar(50)  = N'CREATE PROCEDURE';
DECLARE @alter  nvarchar(50)  = N'ALTER PROCEDURE';

DECLARE @def nvarchar(max) = OBJECT_DEFINITION(OBJECT_ID(@proc));
DECLARE @novo nvarchar(max);
DECLARE @ocorrencias int;
DECLARE @pos int;
DECLARE @pos_create int;
DECLARE @pos_ancora int;
DECLARE @pos_join int = 0;
DECLARE @p int;
DECLARE @pos_master int;
DECLARE @ansi bit;
DECLARE @quoted bit;

/* ---------- conferências (abortam sem mudar nada) ---------- */
IF @def IS NULL
BEGIN
    RAISERROR('Definicao da procedure nao encontrada (nome errado ou sem VIEW DEFINITION). Nada foi alterado.', 16, 1);
    RETURN;
END;

WITH modulo AS (
    SELECT m.uses_ansi_nulls, m.uses_quoted_identifier
    FROM sys.sql_modules AS m
    WHERE m.object_id = OBJECT_ID(@proc)
)
SELECT @ansi = uses_ansi_nulls, @quoted = uses_quoted_identifier FROM modulo;

IF @ansi = 0 OR @quoted = 0
BEGIN
    RAISERROR('A procedure foi criada com ANSI_NULLS ou QUOTED_IDENTIFIER OFF; ajustar os SET do topo antes. Nada foi alterado.', 16, 1);
    RETURN;
END;

IF CHARINDEX(@ja, @def) > 0
BEGIN
    RAISERROR('A definicao ja contem "E.PRECO_VENDA = CAST(A.PRECO_VENDA": D1 ja aplicada. Nada foi alterado.', 16, 1);
    RETURN;
END;

-- ocorrências da âncora (DATALENGTH, e não LEN, para não perder espaço no fim)
SET @ocorrencias = (DATALENGTH(@def) - DATALENGTH(REPLACE(@def, @ancora, N''))) / DATALENGTH(@ancora);

IF @ocorrencias <> 1
BEGIN
    RAISERROR('A ancora "CONVERT(DATE, B.VALIDADE_DE)" aparece %d vez(es); precisa ser exatamente 1. Nada foi alterado.', 16, 1, @ocorrencias);
    RETURN;
END;

SET @pos_ancora = CHARINDEX(@ancora, @def);

-- a âncora precisa estar no LEFT JOIN E: último 'LEFT JOIN ... E' antes dela,
-- e o primeiro 'E.REG_MASTER_ORIGEM IS NULL' depois desse JOIN vem depois da âncora
SET @p = CHARINDEX(@join, @def);
WHILE @p > 0 AND @p < @pos_ancora
BEGIN
    SET @pos_join = @p;
    SET @p = CHARINDEX(@join, @def, @p + 1);
END;
SET @pos_master = CASE WHEN @pos_join > 0 THEN CHARINDEX(@master, @def, @pos_join) ELSE 0 END;

IF @pos_join = 0 OR @pos_master <= @pos_ancora
BEGIN
    RAISERROR('A ancora nao esta entre "LEFT JOIN REGISTROS_PROMOCOES_AGRUPAMENTO_ETIQUETAS E" e o "E.REG_MASTER_ORIGEM IS NULL" seguinte (espacos/quebras diferentes?). Nada foi alterado: mandar o trecho.', 16, 1);
    RETURN;
END;

SET @pos = @pos_ancora + LEN(@ancora);   -- primeira posição depois da âncora
SET @novo = STUFF(@def, @pos, 0, @texto);

SET @pos_create = CHARINDEX(@create, @novo);
IF @pos_create = 0 OR @pos_create > @pos
BEGIN
    RAISERROR('"CREATE PROCEDURE" nao encontrado antes da ancora. Nada foi alterado.', 16, 1);
    RETURN;
END;

SET @novo = STUFF(@novo, @pos_create, LEN(@create), @alter);
SET @pos = @pos - (LEN(@create) - LEN(@alter));   -- a troca encurtou o texto antes da âncora

/* ---------- o que muda ---------- */
PRINT CONCAT('Tamanho da definicao atual: ', LEN(@def), ' caracteres; depois do D1: ', LEN(@novo), '.');
PRINT 'Inicio do comando que sera executado:';
PRINT SUBSTRING(@novo, 1, 200);
PRINT '';
PRINT '----- ANTES (200 caracteres em volta da ancora) -----';
PRINT SUBSTRING(@def, CHARINDEX(@ancora, @def) - 100, 200 + LEN(@ancora));
PRINT '----- DEPOIS -----';
PRINT SUBSTRING(@novo, @pos - LEN(@ancora) - 100, 200 + LEN(@ancora) + LEN(@texto));
PRINT '-------------------';

IF @SO_MOSTRAR = 1
BEGIN
    PRINT 'MODO CONFERENCIA (@SO_MOSTRAR = 1): nada foi alterado. Conferir o trecho acima; para aplicar, @SO_MOSTRAR = 0.';
    RETURN;
END;

/* ---------- aplica ---------- */
BEGIN TRY
    EXEC sys.sp_executesql @novo;
    PRINT 'ALTER PROCEDURE aplicado (D1).';
END TRY
BEGIN CATCH
    DECLARE @erro nvarchar(4000) = ERROR_MESSAGE();
    RAISERROR('ALTER falhou; a procedure ficou como estava. Erro: %s', 16, 1, @erro);
    RETURN;
END CATCH;
GO

/* -----------------------------------------------------------------------------
   DEPOIS — validação
   Situação do D1 no texto gravado em sys.sql_modules e data da última
   alteração. Esperado depois de aplicar: d1 = 'APLICADA', ancora = 1,
   modify_date de agora (o ALTER só grava se a procedure compilar).
   ----------------------------------------------------------------------------- */
WITH modulo AS (
    SELECT o.name, o.modify_date, m.definition AS def
    FROM sys.objects AS o
    JOIN sys.sql_modules AS m ON m.object_id = o.object_id
    WHERE o.object_id = OBJECT_ID(N'dbo.GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS')
)
SELECT name,
       modify_date,
       CASE WHEN CHARINDEX(N'E.PRECO_VENDA = CAST(A.PRECO_VENDA', def) > 0 THEN 'APLICADA' ELSE 'AUSENTE' END AS d1,
       (DATALENGTH(def) - DATALENGTH(REPLACE(def, N'CONVERT(DATE, B.VALIDADE_DE)', N''))) / DATALENGTH(N'CONVERT(DATE, B.VALIDADE_DE)') AS ancora,
       LEN(def) AS tamanho
FROM modulo;

GO
