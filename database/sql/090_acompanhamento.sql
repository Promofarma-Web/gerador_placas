/* =============================================================================
   090_acompanhamento.sql — acompanhamento do dia da fila do gerador (SÓ LEITURA)
   -----------------------------------------------------------------------------
   ORDEM DOS SCRIPTS
     fase sombra : 010 → 011 → 020 → 030 (@MODO = 'SOMBRA')
     virada      : 040 (só se D1 aprovado, com @SO_MOSTRAR = 0) → 032 → 030 (@MODO = 'PRODUCAO', com @CORTE) → 031
     volta atrás : 099 (remoções definitivas: 099b, só com ok do Lucas)
     Este 090 não muda nada: pode rodar a qualquer hora, em qualquer fase.

   O QUE MOSTRA (cada bloco é independente: selecionar e F5)
     A. ciclos do passo publicar hoje (quantos, intervalo, duração, lotes);
     B. por loja: lotes publicados hoje, por status, com o horário de cada
        etapa (publicado, preparado, liberado);
     C. notificações de hoje, por loja, com horários (criada, enviada),
        status, tentativas e quantos lotes cada uma levou;
     D. manhã: primeira notificação MANHA de cada loja e se passou das 07:15;
     E. fase sombra — fila × timer, por loja: itens que a fila soltaria
        (linhas do ERP dos lotes SOMBRA liberados hoje) × itens do timer
        (ETIQUETA_PLACAS_RESULTADO_CONTROLE, que o passo antigo de controle
        mantém só com o dia de hoje), com a diferença nos dois sentidos;
     F. detalhe de uma loja (@LOJA): lote a lote.

   PARÂMETROS
     @MODO  NULL = os dois; 'SOMBRA' ou 'PRODUCAO' para filtrar (blocos B, C, D).
     @LOJA  loja do bloco F.

   COMO LER O BLOCO E
     A fila consolida (só a última gôndola de cada produto sai), então "linhas
     da fila" conta as linhas dos lotes antes da consolidação, e
     "gondola_substituida" mostra os lotes descartados por substituição.
     O lado da fila usa os mesmos filtros do passo "Registro controle diario"
     (ID_TEMPLATE e loja não nulos, sem PRODUTOS_PV, gôndola ou promoção
     vigente hoje). Diferença que fica: o timer só pega linhas com CRIADO_EM
     de hoje (filtro do Marcos de 16/12), e a fila também solta hoje lotes
     criados ontem (ex.: promoção que começa hoje). A coluna
     "linhas_fila_criadas_ontem" mostra quantas são; elas entram em
     "so_na_fila" sem ser erro.
     Diferença grande em "so_no_timer" = item que o timer soltou e a fila não
     pegou: me mandar a loja.
   ============================================================================= */

USE PROMOFARMA_API;
GO

/* =============================================================================
   A. Ciclos de hoje
   ============================================================================= */
DECLARE @inicio_hoje datetime2(3) = CAST(CAST(SYSDATETIME() AS date) AS datetime2(3));

WITH ciclos AS (
    SELECT c.CICLO_ID, c.INICIO, c.FIM, c.LOTES_PUBLICADOS,
           DATEDIFF(millisecond, c.INICIO, c.FIM) AS duracao_ms
    FROM dbo.GERADOR_CICLOS AS c
    WHERE c.INICIO >= @inicio_hoje
)
SELECT COUNT(1)                AS ciclos,
       SUM(CASE WHEN FIM IS NULL THEN 1 ELSE 0 END) AS sem_fim,
       MIN(INICIO)             AS primeiro_inicio,
       MAX(FIM)                AS ultimo_fim,
       SUM(LOTES_PUBLICADOS)   AS lotes_publicados,
       MAX(duracao_ms)         AS maior_duracao_ms,
       AVG(duracao_ms)         AS media_duracao_ms
FROM ciclos;
GO

/* =============================================================================
   B. Lotes de hoje por loja, com horário de cada etapa
   ============================================================================= */
DECLARE @MODO varchar(10) = NULL;   -- NULL = os dois
DECLARE @inicio_hoje datetime2(3) = CAST(CAST(SYSDATETIME() AS date) AS datetime2(3));

WITH lotes AS (
    SELECT l.LOJA, l.MODO, l.STATUS, l.ORIGEM, l.PUBLICADO_EM, l.PREPARADO_EM, l.LIBERADO_EM, l.TENTATIVAS
    FROM dbo.GERADOR_LOTES AS l
    WHERE l.PUBLICADO_EM >= @inicio_hoje
      AND (@MODO IS NULL OR l.MODO = @MODO)
),
por_loja AS (
    SELECT LOJA, MODO,
           COUNT(1) AS lotes,
           SUM(CASE WHEN ORIGEM = 'GONDOLA'    THEN 1 ELSE 0 END) AS gondola,
           SUM(CASE WHEN ORIGEM = 'PLACA'      THEN 1 ELSE 0 END) AS placa,
           SUM(CASE WHEN ORIGEM = 'PROMOCLUBE' THEN 1 ELSE 0 END) AS promoclube,
           SUM(CASE WHEN STATUS = 'PENDENTE'    THEN 1 ELSE 0 END) AS pendente,
           SUM(CASE WHEN STATUS = 'PREPARANDO'  THEN 1 ELSE 0 END) AS preparando,
           SUM(CASE WHEN STATUS = 'PREPARADO'   THEN 1 ELSE 0 END) AS preparado,
           SUM(CASE WHEN STATUS = 'LIBERADO'    THEN 1 ELSE 0 END) AS liberado,
           SUM(CASE WHEN STATUS = 'SUBSTITUIDO' THEN 1 ELSE 0 END) AS substituido,
           SUM(CASE WHEN STATUS = 'SEM_ITENS'   THEN 1 ELSE 0 END) AS sem_itens,
           SUM(CASE WHEN STATUS = 'ERRO'        THEN 1 ELSE 0 END) AS erro,
           MIN(PUBLICADO_EM) AS primeiro_publicado,
           MAX(PUBLICADO_EM) AS ultimo_publicado,
           MAX(PREPARADO_EM) AS ultimo_preparado,
           MIN(LIBERADO_EM)  AS primeiro_liberado,
           MAX(LIBERADO_EM)  AS ultimo_liberado,
           MAX(TENTATIVAS)   AS max_tentativas
    FROM lotes
    GROUP BY LOJA, MODO
)
SELECT LOJA, MODO, lotes, gondola, placa, promoclube,
       pendente, preparando, preparado, liberado, substituido, sem_itens, erro,
       primeiro_publicado, ultimo_publicado, ultimo_preparado, primeiro_liberado, ultimo_liberado,
       max_tentativas
FROM por_loja
ORDER BY LOJA, MODO;
GO

/* =============================================================================
   C. Notificações de hoje por loja, com horários e lotes levados
   ============================================================================= */
DECLARE @MODO varchar(10) = NULL;   -- NULL = os dois
DECLARE @inicio_hoje datetime2(3) = CAST(CAST(SYSDATETIME() AS date) AS datetime2(3));

WITH notificacoes AS (
    SELECT n.NOTIFICACAO_ID, n.LOJA, n.MODO, n.TIPO, n.STATUS, n.CRIADA_EM, n.ENVIADA_EM,
           n.TENTATIVAS, n.RESPOSTA, LEFT(n.ERRO_MSG, 200) AS erro
    FROM dbo.GERADOR_NOTIFICACOES AS n
    WHERE n.CRIADA_EM >= @inicio_hoje
      AND (@MODO IS NULL OR n.MODO = @MODO)
),
lotes_por_notificacao AS (
    SELECT l.NOTIFICACAO_ID,
           COUNT(1) AS lotes,
           SUM(CASE WHEN l.STATUS = 'LIBERADO'    THEN 1 ELSE 0 END) AS liberados,
           SUM(CASE WHEN l.STATUS = 'SUBSTITUIDO' THEN 1 ELSE 0 END) AS substituidos,
           SUM(CASE WHEN l.STATUS = 'SEM_ITENS'   THEN 1 ELSE 0 END) AS sem_itens,
           MAX(l.PREPARADO_EM) AS ultimo_preparado
    FROM dbo.GERADOR_LOTES AS l
    JOIN notificacoes AS n ON n.NOTIFICACAO_ID = l.NOTIFICACAO_ID
    GROUP BY l.NOTIFICACAO_ID
)
SELECT n.LOJA, n.NOTIFICACAO_ID, n.MODO, n.TIPO, n.STATUS,
       lp.ultimo_preparado, n.CRIADA_EM, n.ENVIADA_EM,
       DATEDIFF(second, n.CRIADA_EM, n.ENVIADA_EM) AS segundos_ate_envio,
       n.TENTATIVAS, lp.lotes, lp.liberados, lp.substituidos, lp.sem_itens,
       n.RESPOSTA, n.erro
FROM notificacoes AS n
LEFT JOIN lotes_por_notificacao AS lp ON lp.NOTIFICACAO_ID = n.NOTIFICACAO_ID
ORDER BY n.LOJA, n.CRIADA_EM;
GO

/* =============================================================================
   D. Manhã: primeira notificação MANHA de cada loja ativa (meta: até 07:15)
   ============================================================================= */
DECLARE @MODO varchar(10) = NULL;   -- NULL = os dois
DECLARE @inicio_hoje datetime2(3) = CAST(CAST(SYSDATETIME() AS date) AS datetime2(3));
DECLARE @meta        datetime2(3) = DATEADD(minute, 15, DATEADD(hour, 7, @inicio_hoje));

WITH lojas AS (
    SELECT g.LOJA, g.HORA_LIBERACAO
    FROM dbo.GERADOR_LOJAS AS g
    WHERE g.ATIVA = 'S'
),
manha AS (
    SELECT n.LOJA, n.MODO,
           MIN(n.CRIADA_EM)  AS criada_em,
           MIN(n.ENVIADA_EM) AS enviada_em
    FROM dbo.GERADOR_NOTIFICACOES AS n
    WHERE n.CRIADA_EM >= @inicio_hoje
      AND n.TIPO = 'MANHA'
      AND (@MODO IS NULL OR n.MODO = @MODO)
    GROUP BY n.LOJA, n.MODO
)
SELECT lj.LOJA, lj.HORA_LIBERACAO, m.MODO, m.criada_em, m.enviada_em,
       CASE
           WHEN m.LOJA IS NULL THEN 'SEM NOTIFICACAO MANHA'
           WHEN COALESCE(m.enviada_em, m.criada_em) > @meta THEN 'DEPOIS DAS 07:15'
           ELSE 'OK'
       END AS situacao
FROM lojas AS lj
LEFT JOIN manha AS m ON m.LOJA = lj.LOJA
ORDER BY situacao, lj.LOJA;
GO

/* =============================================================================
   E. Fase sombra — fila × timer, por loja (hoje)
      fila  : linhas do ERP dos lotes SOMBRA cuja notificação foi criada hoje
              (o que a fila teria soltado), antes da consolidação;
      timer : linhas de ETIQUETA_PLACAS_RESULTADO_CONTROLE (o passo de
              controle apaga tudo que não é de hoje a cada ciclo).
      A comparação é pelo ID da linha de resultado.
   ============================================================================= */
DECLARE @inicio_hoje  datetime2(3) = CAST(CAST(SYSDATETIME() AS date) AS datetime2(3));
-- CRIADO_EM é datetime: variável datetime para o seek em IX_EPR_CRIADO_EM sem conversão
DECLARE @inicio_ontem datetime     = DATEADD(day, -1, CAST(CAST(GETDATE() AS date) AS datetime));
DECLARE @inicio_hoje_erp datetime  = CAST(CAST(GETDATE() AS date) AS datetime);
DECLARE @hoje date                 = CAST(GETDATE() AS date);

WITH notificacoes_hoje AS (
    SELECT n.NOTIFICACAO_ID
    FROM dbo.GERADOR_NOTIFICACOES AS n
    WHERE n.CRIADA_EM >= @inicio_hoje
      AND n.MODO = 'SOMBRA'
),
lotes_sombra AS (
    SELECT l.LOTE_ERP, l.LOJA, l.ORIGEM, l.STATUS
    FROM dbo.GERADOR_LOTES AS l
    JOIN notificacoes_hoje AS nh ON nh.NOTIFICACAO_ID = l.NOTIFICACAO_ID
    WHERE l.MODO = 'SOMBRA'
),
resultado AS (
    SELECT r.ID, r.IMPRESSAO_ETIQUETA_PLACA, CAST(r.loja AS int) AS LOJA, r.PRODUTO,
           CASE WHEN r.CRIADO_EM < @inicio_hoje_erp THEN 1 ELSE 0 END AS criada_ontem,
           CASE r.PROCFIT_TIPO
               WHEN 'ETIQUETAS_GONDULA' THEN 'GONDOLA'
               WHEN 'PROMOCLUBE'        THEN 'PROMOCLUBE'
               ELSE 'PLACA'
           END AS ORIGEM
    FROM PBS_PROMOFARMA_DADOS.dbo.ETIQUETA_PLACAS_RESULTADO AS r
    WHERE r.CRIADO_EM >= @inicio_ontem
      AND r.loja IS NOT NULL
      AND r.PROCFIT_TIPO <> 'PRODUTOS_PV'
      AND r.ID_TEMPLATE IS NOT NULL
      -- como o passo de controle: gôndola, ou promoção vigente hoje (DATA_INICIAL/DATA_FINAL são date)
      AND (   r.PROCFIT_TIPO = 'ETIQUETAS_GONDULA'
           OR (r.DATA_INICIAL <= @hoje AND r.DATA_FINAL >= @hoje))
),
fila_ids AS (
    SELECT r.ID, r.LOJA, r.PRODUTO, r.criada_ontem
    FROM resultado AS r
    JOIN lotes_sombra AS ls
      ON ls.LOTE_ERP = r.IMPRESSAO_ETIQUETA_PLACA
     AND ls.LOJA     = r.LOJA
     AND ls.ORIGEM COLLATE DATABASE_DEFAULT = r.ORIGEM COLLATE DATABASE_DEFAULT
    WHERE ls.STATUS = 'LIBERADO'
),
substituidos AS (
    SELECT ls.LOJA, COUNT(1) AS gondola_substituida
    FROM lotes_sombra AS ls
    WHERE ls.STATUS = 'SUBSTITUIDO'
    GROUP BY ls.LOJA
),
timer_ids AS (
    SELECT c.ID, CAST(c.loja AS int) AS LOJA, c.PRODUTO
    FROM PBS_PROMOFARMA_DADOS.dbo.ETIQUETA_PLACAS_RESULTADO_CONTROLE AS c
    WHERE c.loja IS NOT NULL
),
fila_por_loja AS (
    SELECT LOJA, COUNT(1) AS linhas_fila, COUNT(DISTINCT PRODUTO) AS produtos_fila,
           SUM(criada_ontem) AS linhas_fila_criadas_ontem
    FROM fila_ids
    GROUP BY LOJA
),
timer_por_loja AS (
    SELECT LOJA, COUNT(1) AS linhas_timer, COUNT(DISTINCT PRODUTO) AS produtos_timer
    FROM timer_ids
    GROUP BY LOJA
),
so_timer AS (
    SELECT t.LOJA, COUNT(1) AS so_no_timer
    FROM timer_ids AS t
    LEFT JOIN fila_ids AS f ON f.ID = t.ID
    WHERE f.ID IS NULL
    GROUP BY t.LOJA
),
so_fila AS (
    SELECT f.LOJA, COUNT(1) AS so_na_fila
    FROM fila_ids AS f
    LEFT JOIN timer_ids AS t ON t.ID = f.ID
    WHERE t.ID IS NULL
    GROUP BY f.LOJA
),
lojas AS (
    SELECT LOJA FROM fila_por_loja
    UNION
    SELECT LOJA FROM timer_por_loja
)
SELECT lj.LOJA,
       ISNULL(fp.linhas_fila, 0)          AS linhas_fila,
       ISNULL(tp.linhas_timer, 0)         AS linhas_timer,
       ISNULL(fp.linhas_fila_criadas_ontem, 0) AS linhas_fila_criadas_ontem,
       ISNULL(fp.produtos_fila, 0)        AS produtos_fila,
       ISNULL(tp.produtos_timer, 0)       AS produtos_timer,
       ISNULL(st.so_no_timer, 0)          AS so_no_timer,
       ISNULL(sf.so_na_fila, 0)           AS so_na_fila,
       ISNULL(sb.gondola_substituida, 0)  AS gondola_substituida
FROM lojas AS lj
LEFT JOIN fila_por_loja  AS fp ON fp.LOJA = lj.LOJA
LEFT JOIN timer_por_loja AS tp ON tp.LOJA = lj.LOJA
LEFT JOIN so_timer       AS st ON st.LOJA = lj.LOJA
LEFT JOIN so_fila        AS sf ON sf.LOJA = lj.LOJA
LEFT JOIN substituidos   AS sb ON sb.LOJA = lj.LOJA
ORDER BY so_no_timer DESC, lj.LOJA;
GO

/* =============================================================================
   F. Detalhe de uma loja: lotes de hoje, lote a lote
   ============================================================================= */
DECLARE @LOJA int = 1;   -- trocar pela loja
DECLARE @inicio_hoje datetime2(3) = CAST(CAST(SYSDATETIME() AS date) AS datetime2(3));

WITH lotes AS (
    SELECT l.LOTE_ID, l.LOTE_ERP, l.ORIGEM, l.MODO, l.STATUS, l.CICLO_ID, l.LIBERAR_A_PARTIR,
           l.PUBLICADO_EM, l.PREPARADO_EM, l.LIBERADO_EM, l.TENTATIVAS, l.NOTIFICACAO_ID,
           LEFT(l.ERRO_MSG, 200) AS erro
    FROM dbo.GERADOR_LOTES AS l
    WHERE l.LOJA = @LOJA
      AND l.PUBLICADO_EM >= @inicio_hoje
),
notificacoes AS (
    SELECT n.NOTIFICACAO_ID, n.TIPO, n.STATUS AS status_notificacao, n.CRIADA_EM, n.ENVIADA_EM
    FROM dbo.GERADOR_NOTIFICACOES AS n
    WHERE n.LOJA = @LOJA
)
SELECT l.LOTE_ID, l.LOTE_ERP, l.ORIGEM, l.MODO, l.STATUS, l.CICLO_ID, l.LIBERAR_A_PARTIR,
       l.PUBLICADO_EM, l.PREPARADO_EM, l.LIBERADO_EM, l.TENTATIVAS,
       l.NOTIFICACAO_ID, n.TIPO, n.status_notificacao, n.CRIADA_EM, n.ENVIADA_EM, l.erro
FROM lotes AS l
LEFT JOIN notificacoes AS n ON n.NOTIFICACAO_ID = l.NOTIFICACAO_ID
ORDER BY l.PUBLICADO_EM, l.LOTE_ID;
GO
