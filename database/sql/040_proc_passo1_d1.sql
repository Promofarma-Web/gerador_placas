/* =============================================================================
   040_proc_passo1_d1.sql — D1: a segunda troca de preço da noite vira etiqueta
   -----------------------------------------------------------------------------
   *** SÓ APLICAR SE A DECISÃO D1 FOR APROVADA (Lucas + Marcos) ***

   ORDEM DOS SCRIPTS
     fase sombra : 010 → 011 → 020 → 030 (@MODO = 'SOMBRA')
     virada      : 032 → 031 → 040 (só se D1) → 030 (@MODO = 'PRODUCAO')
     volta atrás : 099 (não desfaz o D1; para desfazer: 040_proc_passo1_d1_volta.sql)

   O QUE FAZ (spec 6.1)
     Em PBS_PROMOFARMA_DADOS.dbo.GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS,
     no bloco de inserção em REGISTROS_PROMOCOES_AGRUPAMENTO_ETIQUETAS, o
     LEFT JOIN E (anti-join com E.REG_MASTER_ORIGEM IS NULL) termina em
         ... = CONVERT(DATE, B.VALIDADE_DE)
     Logo depois dessa âncora, o script soma
         AND E.PRECO_VENDA = A.PRECO_VENDA /* 16/12/2026 D1: ... (spec 6.1) */
     Assim uma nova troca de preço do mesmo produto/encarte/loja/dia gera uma
     nova linha (e um novo lote), em vez de ser bloqueada pela primeira.

   COMO (sem redigitar a procedure)
     O ALTER é montado a partir de OBJECT_DEFINITION da procedure atual:
       - a âncora 'CONVERT(DATE, B.VALIDADE_DE)' precisa aparecer EXATAMENTE uma
         vez (os blocos comentados usam B.MOVIMENTO/B.DATA_ATUALIZACAO);
       - se a definição já tiver 'E.PRECO_VENDA = A.PRECO_VENDA', para (já aplicado);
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
   ============================================================================= */

USE PBS_PROMOFARMA_DADOS;
GO
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

SET NOCOUNT ON;

DECLARE @SO_MOSTRAR bit = 1;   -- 1 = modo conferência (só mostra); 0 = aplica o ALTER

DECLARE @proc   nvarchar(300) = N'dbo.GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS';
DECLARE @ancora nvarchar(100) = N'CONVERT(DATE, B.VALIDADE_DE)';
DECLARE @ja     nvarchar(100) = N'E.PRECO_VENDA = A.PRECO_VENDA';
-- NCHAR(231) = "ç": o texto inserido fica igual mesmo se o SSMS abrir este arquivo com outra codificação
DECLARE @texto  nvarchar(400) = N' AND E.PRECO_VENDA = A.PRECO_VENDA /* 16/12/2026 D1: segunda troca de pre'
                                + NCHAR(231) + N'o da noite gera nova linha (spec 6.1) */';
DECLARE @create nvarchar(50)  = N'CREATE PROCEDURE';
DECLARE @alter  nvarchar(50)  = N'ALTER PROCEDURE';

DECLARE @def nvarchar(max) = OBJECT_DEFINITION(OBJECT_ID(@proc));
DECLARE @novo nvarchar(max);
DECLARE @ocorrencias int;
DECLARE @pos int;
DECLARE @pos_create int;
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
    RAISERROR('A definicao ja contem "E.PRECO_VENDA = A.PRECO_VENDA": D1 ja aplicada. Nada foi alterado.', 16, 1);
    RETURN;
END;

-- ocorrências da âncora (DATALENGTH, e não LEN, para não perder espaço no fim)
SET @ocorrencias = (DATALENGTH(@def) - DATALENGTH(REPLACE(@def, @ancora, N''))) / DATALENGTH(@ancora);

IF @ocorrencias <> 1
BEGIN
    RAISERROR('A ancora "CONVERT(DATE, B.VALIDADE_DE)" aparece %d vez(es); precisa ser exatamente 1. Nada foi alterado.', 16, 1, @ocorrencias);
    RETURN;
END;

SET @pos = CHARINDEX(@ancora, @def) + LEN(@ancora);   -- primeira posição depois da âncora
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
   1) situação do D1 na definição atual e data da última alteração
      (esperado depois de aplicar: d1 = 'APLICADA', ancora = 1, modify_date de agora);
   2) a procedure compila e resolve as dependências: a consulta de
      referências abaixo dá erro se algum objeto citado não existir.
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
-- Esperado: uma linha (a coluna PRECO_VENDA da tabela de agrupamento é referenciada) e nenhum erro.
GO
