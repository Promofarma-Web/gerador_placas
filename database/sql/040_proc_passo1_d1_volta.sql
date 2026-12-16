/* =============================================================================
   040_proc_passo1_d1_volta.sql — desfaz o D1 (volta do 040_proc_passo1_d1.sql)
   -----------------------------------------------------------------------------
   *** SÓ FAZ SENTIDO SE O D1 TIVER SIDO APLICADO (decisão Lucas + Marcos) ***

   ORDEM DOS SCRIPTS
     fase sombra : 010 → 011 → 020 → 030 (@MODO = 'SOMBRA')
     virada      : 032 → 031 → 040 (só se D1) → 030 (@MODO = 'PRODUCAO')
     volta atrás : 099 (que NÃO desfaz o D1, spec 11.4: o D1 é inofensivo para o
                   fluxo antigo). Este script é a volta do D1, à parte.

   O QUE FAZ
     Tira da procedure GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS
     exatamente o trecho que o 040 inseriu:
         " AND E.PRECO_VENDA = A.PRECO_VENDA /* 16/12/2026 D1: ... (spec 6.1) */"
     e reaplica a definição com ALTER PROCEDURE (montado de OBJECT_DEFINITION,
     sem redigitar a procedure). O resto da definição fica idêntico.

   CONFERÊNCIAS (qualquer uma que falhe → RAISERROR e nada muda)
     - o trecho inserido aparece exatamente uma vez. Se o comentário tiver
       chegado com acentuação diferente, aceita o trecho que começa em
       " AND E.PRECO_VENDA = A.PRECO_VENDA /* 16/12/2026 D1:" e vai até o
       "*/" seguinte, também só se aparecer uma vez;
     - depois da remoção, a âncora 'CONVERT(DATE, B.VALIDADE_DE)' aparece uma
       vez e 'E.PRECO_VENDA = A.PRECO_VENDA' não aparece mais;
     - o primeiro 'CREATE PROCEDURE' vira 'ALTER PROCEDURE';
     - ANSI_NULLS e QUOTED_IDENTIFIER da procedure estão ON.

   MODO CONFERÊNCIA
     @SO_MOSTRAR = 1 (padrão): só imprime o trecho antes/depois. Para aplicar,
     trocar para 0 e rodar de novo.

   QUANDO RODAR
     Só se o D1 precisar sair (ex.: o Marcos não confirmar a premissa da spec
     6.1). Se o D1 sair, a agenda volta a começar às 07:00: rodar o 031 com
     @COM_D1 = 0 (ou o 099, que recoloca a agenda antiga).
   ============================================================================= */

USE PBS_PROMOFARMA_DADOS;
GO
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

SET NOCOUNT ON;

DECLARE @SO_MOSTRAR bit = 1;   -- 1 = modo conferência (só mostra); 0 = aplica o ALTER

DECLARE @proc     nvarchar(300) = N'dbo.GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS';
DECLARE @ancora   nvarchar(100) = N'CONVERT(DATE, B.VALIDADE_DE)';
DECLARE @ja       nvarchar(100) = N'E.PRECO_VENDA = A.PRECO_VENDA';
-- o mesmo texto do 040 (NCHAR(231) = "ç")
DECLARE @texto    nvarchar(400) = N' AND E.PRECO_VENDA = A.PRECO_VENDA /* 16/12/2026 D1: segunda troca de pre'
                                  + NCHAR(231) + N'o da noite gera nova linha (spec 6.1) */';
DECLARE @prefixo  nvarchar(100) = N' AND E.PRECO_VENDA = A.PRECO_VENDA /* 16/12/2026 D1:';
DECLARE @create   nvarchar(50)  = N'CREATE PROCEDURE';
DECLARE @alter    nvarchar(50)  = N'ALTER PROCEDURE';

DECLARE @def nvarchar(max) = OBJECT_DEFINITION(OBJECT_ID(@proc));
DECLARE @novo nvarchar(max);
DECLARE @ocorrencias int;
DECLARE @pos int;
DECLARE @fim int;
DECLARE @tam int;
DECLARE @pos_create int;
DECLARE @ansi bit;
DECLARE @quoted bit;

/* ---------- conferências ---------- */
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
    RAISERROR('A procedure esta com ANSI_NULLS ou QUOTED_IDENTIFIER OFF; ajustar os SET do topo antes. Nada foi alterado.', 16, 1);
    RETURN;
END;

-- 1º: o texto exato do 040
SET @ocorrencias = (DATALENGTH(@def) - DATALENGTH(REPLACE(@def, @texto, N''))) / DATALENGTH(@texto);

IF @ocorrencias = 1
BEGIN
    SET @pos = CHARINDEX(@texto, @def);
    SET @tam = LEN(@texto + N'x') - 1;   -- LEN sem perder espaço
END
ELSE IF @ocorrencias = 0
BEGIN
    -- 2º: o prefixo até o "*/" seguinte (comentário com acentuação diferente)
    SET @ocorrencias = (DATALENGTH(@def) - DATALENGTH(REPLACE(@def, @prefixo, N''))) / DATALENGTH(@prefixo);
    IF @ocorrencias <> 1
    BEGIN
        RAISERROR('Trecho do D1 nao encontrado (ou mais de um): %d. O D1 nao parece aplicado. Nada foi alterado.', 16, 1, @ocorrencias);
        RETURN;
    END;
    SET @pos = CHARINDEX(@prefixo, @def);
    SET @fim = CHARINDEX(N'*/', @def, @pos);
    IF @fim = 0
    BEGIN
        RAISERROR('Fim do comentario do D1 nao encontrado. Nada foi alterado.', 16, 1);
        RETURN;
    END;
    SET @tam = @fim + 2 - @pos;
END
ELSE
BEGIN
    RAISERROR('O trecho do D1 aparece %d vezes; precisa ser 1. Nada foi alterado.', 16, 1, @ocorrencias);
    RETURN;
END;

SET @novo = STUFF(@def, @pos, @tam, N'');

IF CHARINDEX(@ja, @novo) > 0
BEGIN
    RAISERROR('Depois da remocao ainda ha "E.PRECO_VENDA = A.PRECO_VENDA" na definicao. Nada foi alterado: conferir a mao.', 16, 1);
    RETURN;
END;

SET @ocorrencias = (DATALENGTH(@novo) - DATALENGTH(REPLACE(@novo, @ancora, N''))) / DATALENGTH(@ancora);
IF @ocorrencias <> 1
BEGIN
    RAISERROR('Depois da remocao a ancora aparece %d vez(es); precisa ser 1. Nada foi alterado.', 16, 1, @ocorrencias);
    RETURN;
END;

SET @pos_create = CHARINDEX(@create, @novo);
IF @pos_create = 0 OR @pos_create > @pos
BEGIN
    RAISERROR('"CREATE PROCEDURE" nao encontrado antes do trecho. Nada foi alterado.', 16, 1);
    RETURN;
END;

SET @novo = STUFF(@novo, @pos_create, LEN(@create), @alter);

/* ---------- o que muda ---------- */
PRINT CONCAT('Tamanho da definicao atual: ', LEN(@def), ' caracteres; depois da volta: ', LEN(@novo), '.');
PRINT '----- ANTES (com D1) -----';
PRINT SUBSTRING(@def, @pos - 100, 200 + @tam);
PRINT '----- DEPOIS (sem D1) -----';
PRINT SUBSTRING(@novo, @pos - 1 - 100, 200);
PRINT '--------------------------';

IF @SO_MOSTRAR = 1
BEGIN
    PRINT 'MODO CONFERENCIA (@SO_MOSTRAR = 1): nada foi alterado. Para aplicar, @SO_MOSTRAR = 0.';
    RETURN;
END;

BEGIN TRY
    EXEC sys.sp_executesql @novo;
    PRINT 'ALTER PROCEDURE aplicado: D1 removido.';
END TRY
BEGIN CATCH
    DECLARE @erro nvarchar(4000) = ERROR_MESSAGE();
    RAISERROR('ALTER falhou; a procedure ficou como estava. Erro: %s', 16, 1, @erro);
    RETURN;
END CATCH;
GO

/* -----------------------------------------------------------------------------
   DEPOIS — validação
   Esperado depois de aplicar: d1 = 'AUSENTE', ancora = 1, modify_date de agora,
   e a consulta de referências sem erro (a procedure compila).
   ----------------------------------------------------------------------------- */
WITH modulo AS (
    SELECT o.name, o.modify_date,
           OBJECT_DEFINITION(o.object_id) AS def
    FROM sys.objects AS o
    WHERE o.object_id = OBJECT_ID(N'dbo.GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS')
)
SELECT name,
       modify_date,
       CASE WHEN CHARINDEX(N'E.PRECO_VENDA = A.PRECO_VENDA', def) > 0 THEN 'APLICADA' ELSE 'AUSENTE' END AS d1,
       (DATALENGTH(def) - DATALENGTH(REPLACE(def, N'CONVERT(DATE, B.VALIDADE_DE)', N''))) / DATALENGTH(N'CONVERT(DATE, B.VALIDADE_DE)') AS ancora,
       LEN(def) AS tamanho
FROM modulo;

WITH referencias AS (
    SELECT r.referenced_schema_name, r.referenced_entity_name, r.referenced_minor_name
    FROM sys.dm_sql_referenced_entities(N'dbo.GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS', N'OBJECT') AS r
    WHERE r.referenced_entity_name = N'REGISTROS_PROMOCOES_AGRUPAMENTO_ETIQUETAS'
      AND r.referenced_minor_name = N'PRECO_VENDA'
)
SELECT referenced_schema_name, referenced_entity_name, referenced_minor_name
FROM referencias;
GO
