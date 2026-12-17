# Gerador de Placas — diagnóstico de lentidão e duplicação

Leitura do código em `main` (último commit `cac0a4c`, 07/12/2026). Nada foi alterado nem executado no banco.
As hipóteses abaixo **precisam ser confirmadas** com as consultas da seção 4.

## 1. Como a ferramenta funciona

É uma API Laravel (PHP 8.3) em Docker (`gerador_placas_php` + nginx na porta 8181), ligada a **dois bancos SQL Server**:

| conexão | tabelas | papel |
|---|---|---|
| `sqlsrv` (principal) | `ETIQUETA_PLACAS_RESULTADO`, `ETIQUETA_PLACAS_RESULTADO_CONTROLE` | o que precisa virar placa |
| `sqlsrv_secondary` | `REQUISICOES_GERADOR_PLACAS`, `..._PRODUTOS`, `REQUISICOES_GERADOR_PLACA_CAMINHOS`, `LOG_IMPRESSOES_PLACAS` | o que já foi gerado (histórico) |

Há duas portas de entrada:

1. **API** `POST /api/generate-image`: o front manda os produtos e recebe o PDF.
2. **Comando** `php artisan products:recover`, disparado por `scripts/recover-todas-lojas.sh`
   (lojas 1,2,3,5, duas por vez). **Nada no repositório agenda esse comando**: ele roda por um cron/agendador externo ou à mão.

Fluxo do comando (`app/Console/Commands/RecoverProducts.php`):

```
ETIQUETA_PLACAS_RESULTADO_CONTROLE (produtos vigentes da loja, últimos 30 dias)
   └─ remove os IDs que já aparecem em REQUISICOES_GERADOR_PLACAS_PRODUTOS   ← "já gerado?"
       └─ agrupa por template + loja + tipo
           Fase 1: baixa as imagens de cada etiqueta na API de templates (1 chamada HTTP por etiqueta, 16 simultâneas)
           Fase 2: para cada grupo:
                   1. grava a requisição + os produtos (REQUISICOES_GERADOR_PLACAS / _PRODUTOS)   ← marca como "gerado"
                   2. monta o PDF (FPDF, 300 etiquetas por arquivo)
                   3. grava os caminhos do PDF e um log
           Ao final: envia a notificação para cada loja
```

**Ponto central:** a única proteção contra gerar de novo é a etapa "já gerado?", e ela compara **apenas o `ID`** da linha
de `ETIQUETA_PLACAS_RESULTADO` (`app/Query/DailyProductsQuery.php:75`). Não existe chave única no banco,
nem trava de execução, nem checagem por produto.

## 2. Causas prováveis da duplicação (por ordem de suspeita)

### 2.1 Duas execuções ao mesmo tempo (sem trava)
`products:recover` não tem `withoutOverlapping`, `Cache::lock` nem `flock`. A lista do que falta gerar é lida **uma vez, no começo**,
e cada produto só é marcado como gerado **quando o grupo dele é processado**, minutos ou horas depois.
Se uma segunda execução começa nesse intervalo (o cron dispara de novo porque a anterior ainda não terminou, ou alguém roda à mão),
ela lê a mesma lista e **gera tudo de novo**. Três execuções sobrepostas = triplicado.
Como o comando é lento, a sobreposição fica cada vez mais provável: a lentidão alimenta a duplicação.

### 2.2 A tabela `ETIQUETA_PLACAS_RESULTADO_CONTROLE` com linhas repetidas
Desde 07/12 o comando lê dessa tabela, que (pelo commit) é **limpa e recarregada todo dia** por outra rotina, fora deste repositório.
Se essa carga roda duas vezes, não limpa antes ou faz um JOIN que multiplica linhas, o mesmo `ID` aparece 2–3 vezes, e o código
**não remove repetidos**: as linhas entram no mesmo grupo, viram etiquetas repetidas no mesmo PDF e cada uma é gravada em `_PRODUTOS`.
Se a carga roda **enquanto** o comando está rodando, o resultado é imprevisível.

### 2.3 O mesmo produto com outro `ID`
A checagem é por `ID` da linha, não por produto. Se `ETIQUETA_PLACAS_RESULTADO` é recalculada e ganha IDs novos
para a mesma promoção (mesmo produto, loja e template), o produto parece "nunca gerado" e sai de novo todo dia.
Existe um método pronto que checava por produto + template + loja + data
(`RequestGeneratorImageProduct::alreadyExists`), mas **ninguém o chama mais**.

### 2.4 Execução manual com `--todos`
`--todos` ignora a checagem e gera tudo de novo, por definição. Se alguém usou o script com `--todos`, isso também duplica.

### 2.5 API sem proteção contra repetição
`POST /api/generate-image` grava uma requisição nova a cada chamada (duplo clique, retry do front ou do proxy = duas gravações).
As rotas `api/*` também **não usam o middleware `TokenAuth`**: qualquer um na rede consegue chamar.

## 3. Causas prováveis da lentidão

1. **Uma chamada HTTP por etiqueta** à API de templates (16 em paralelo). Milhares de etiquetas = milhares de chamadas.
   O cache só evita repetir conteúdo idêntico **dentro da mesma execução** (ele é apagado no final).
2. **A duplicação aumenta o volume**: tudo o que é regerado à toa passa de novo pela API, pelo PDF e pelo banco.
3. **Consulta "já gerado?"** (`DailyProductsQuery::idsGerados`) faz `EXISTS` entre `_PRODUTOS` e `REQUISICOES_GERADOR_PLACAS`
   em blocos de 2000 IDs. Sem índice em `ETIQUETA_PLACAS_RESULTADO_ID` e em `DATA_REQUISICAO`, varre o histórico inteiro
   (o commit de 07/12 cita ~437 mil linhas) a cada bloco e a cada loja.
4. **`whereDate(DATA_INICIAL/DATA_FINAL)`** vira `CAST(coluna AS date)` no SQL: o índice nessas colunas não é usado.
5. **Tudo é consultado duas vezes**: a fase 1 e a fase 2 repetem a mesma consulta de produtos e de "já gerado" por loja.
6. **Notificação com N+1**: para cada requisição pendente da loja, uma consulta extra (`PendingDownloadQuery` → `NotificationPaperQuery`).
7. Lojas de 2 em 2 e o PDF montado inteiro em memória (FPDF): isso é limite de projeto, não bug.

### Outros problemas encontrados de passagem
- `RequestLogger` abre a transação na conexão `sqlsrv`, mas grava em `sqlsrv_secondary`: na prática **não há transação**,
  e uma falha no meio deixa requisição pela metade.
- ~~`PendingDownloadQuery` compara `DATA_REQUISICAO` com `'Y-m-d'`~~ **descartado** em 16/12: a coluna é `date`, que lê `'Y-m-d'` corretamente.
- `Route::post('print', [GenerateImage::class, 'print'])` aponta para um método que não existe (dá erro 500).

## 4. Consultas para confirmar (rodar no SSMS/DBeaver e colar o resultado)

### 4.1 [banco principal] A tabela de controle tem ID repetido? E o mesmo produto com IDs diferentes?
```sql
WITH controle AS (
    SELECT ID, LOJA, PRODUTO, ID_TEMPLATE, PROCFIT_TIPO
    FROM ETIQUETA_PLACAS_RESULTADO_CONTROLE
    WHERE CRIADO_EM >= DATEADD(DAY, -30, CAST(GETDATE() AS date))
),
id_repetido AS (
    SELECT LOJA, ID, COUNT(*) AS VEZES
    FROM controle
    GROUP BY LOJA, ID
    HAVING COUNT(*) > 1
),
produto_varios_ids AS (
    SELECT LOJA, PRODUTO, ID_TEMPLATE, PROCFIT_TIPO, COUNT(DISTINCT ID) AS QTD_IDS
    FROM controle
    GROUP BY LOJA, PRODUTO, ID_TEMPLATE, PROCFIT_TIPO
    HAVING COUNT(DISTINCT ID) > 1
),
resumo_id AS (
    SELECT LOJA, COUNT(*) AS IDS_REPETIDOS, MAX(VEZES) AS MAX_VEZES
    FROM id_repetido
    GROUP BY LOJA
),
resumo_produto AS (
    SELECT LOJA, COUNT(*) AS PRODUTOS_COM_VARIOS_IDS, MAX(QTD_IDS) AS MAX_IDS
    FROM produto_varios_ids
    GROUP BY LOJA
)
SELECT COALESCE(i.LOJA, p.LOJA) AS LOJA,
       ISNULL(i.IDS_REPETIDOS, 0) AS IDS_REPETIDOS, i.MAX_VEZES,
       ISNULL(p.PRODUTOS_COM_VARIOS_IDS, 0) AS PRODUTOS_COM_VARIOS_IDS, p.MAX_IDS
FROM resumo_id i
FULL JOIN resumo_produto p ON p.LOJA = i.LOJA
ORDER BY LOJA;
```
- `IDS_REPETIDOS > 0` → confirma a causa **2.2** (problema na carga da tabela de controle).
- `PRODUTOS_COM_VARIOS_IDS > 0` → aponta para a causa **2.3**.

### 4.2 [banco secundário] O mesmo ID foi gerado mais de uma vez? No mesmo dia ou em dias diferentes?
```sql
WITH req AS (
    SELECT REQUISICAO_GERADOR_PLACAS, LOJA, DATA_REQUISICAO, ORIGEM_IMPRESSAO
    FROM REQUISICOES_GERADOR_PLACAS
    WHERE DATA_REQUISICAO >= DATEADD(DAY, -15, CAST(GETDATE() AS date))
),
itens AS (
    SELECT p.ETIQUETA_PLACAS_RESULTADO_ID, r.LOJA, r.DATA_REQUISICAO, r.ORIGEM_IMPRESSAO, r.REQUISICAO_GERADOR_PLACAS
    FROM REQUISICOES_GERADOR_PLACAS_PRODUTOS p
    INNER JOIN req r ON r.REQUISICAO_GERADOR_PLACAS = p.REQUISICAO_GERADOR_PLACAS
    WHERE p.ETIQUETA_PLACAS_RESULTADO_ID IS NOT NULL
),
por_id AS (
    SELECT ETIQUETA_PLACAS_RESULTADO_ID, LOJA,
           COUNT(DISTINCT REQUISICAO_GERADOR_PLACAS) AS REQUISICOES,
           COUNT(DISTINCT DATA_REQUISICAO) AS DIAS,
           COUNT(DISTINCT ORIGEM_IMPRESSAO) AS ORIGENS
    FROM itens
    GROUP BY ETIQUETA_PLACAS_RESULTADO_ID, LOJA
    HAVING COUNT(DISTINCT REQUISICAO_GERADOR_PLACAS) > 1
)
SELECT LOJA,
       COUNT(*) AS IDS_GERADOS_MAIS_DE_UMA_VEZ,
       SUM(CASE WHEN DIAS = 1 THEN 1 ELSE 0 END) AS NO_MESMO_DIA,
       SUM(CASE WHEN DIAS > 1 THEN 1 ELSE 0 END) AS EM_DIAS_DIFERENTES,
       SUM(CASE WHEN ORIGENS > 1 THEN 1 ELSE 0 END) AS API_E_COMANDO,
       MAX(REQUISICOES) AS MAX_VEZES
FROM por_id
GROUP BY LOJA
ORDER BY LOJA;
```
- Muito `NO_MESMO_DIA` → execuções sobrepostas (**2.1**) ou controle repetido (**2.2**).
- Muito `EM_DIAS_DIFERENTES` → a checagem "já gerado?" está falhando (ver 4.4: tipo da coluna de data).

### 4.3 [banco secundário] Quando o comando rodou nos últimos 7 dias (mostra sobreposição)
```sql
WITH req AS (
    SELECT DATA_REQUISICAO, HORA_REQUISICAO, LOJA, TOTAL_PRODUTOS
    FROM REQUISICOES_GERADOR_PLACAS
    WHERE ORIGEM_IMPRESSAO = 'COMANDO'
      AND DATA_REQUISICAO >= DATEADD(DAY, -7, CAST(GETDATE() AS date))
)
SELECT DATA_REQUISICAO, LOJA,
       COUNT(*) AS REQUISICOES,
       SUM(TOTAL_PRODUTOS) AS PRODUTOS,
       MIN(HORA_REQUISICAO) AS PRIMEIRA,
       MAX(HORA_REQUISICAO) AS ULTIMA
FROM req
GROUP BY DATA_REQUISICAO, LOJA
ORDER BY DATA_REQUISICAO DESC, LOJA;
```
Mostra o horário da primeira e da última requisição por dia e por loja. Uma janela muito longa ou horários espalhados indicam execuções sobrepostas.

### 4.4 [nos dois bancos] Tipos das colunas de data e índices existentes
```sql
WITH colunas AS (
    SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_NAME IN ('REQUISICOES_GERADOR_PLACAS', 'REQUISICOES_GERADOR_PLACAS_PRODUTOS',
                         'ETIQUETA_PLACAS_RESULTADO_CONTROLE')
      AND COLUMN_NAME IN ('DATA_REQUISICAO', 'HORA_REQUISICAO', 'ETIQUETA_PLACAS_RESULTADO_ID',
                          'REQUISICAO_GERADOR_PLACAS', 'CRIADO_EM', 'DATA_INICIAL', 'DATA_FINAL', 'LOJA', 'ID')
),
indices AS (
    SELECT t.name AS TABLE_NAME, i.name AS INDICE, i.is_unique, c.name AS COLUMN_NAME, ic.key_ordinal
    FROM sys.indexes i
    INNER JOIN sys.tables t ON t.object_id = i.object_id
    INNER JOIN sys.index_columns ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id
    INNER JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
    WHERE t.name IN ('REQUISICOES_GERADOR_PLACAS', 'REQUISICOES_GERADOR_PLACAS_PRODUTOS',
                     'ETIQUETA_PLACAS_RESULTADO_CONTROLE')
)
SELECT c.TABLE_NAME, c.COLUMN_NAME, c.DATA_TYPE, x.INDICE, x.is_unique, x.key_ordinal
FROM colunas c
LEFT JOIN indices x ON x.TABLE_NAME = c.TABLE_NAME AND x.COLUMN_NAME = c.COLUMN_NAME
ORDER BY c.TABLE_NAME, c.COLUMN_NAME;
```
Se `DATA_REQUISICAO` for `varchar`, a comparação `>= '20261116'` com valores `'16-12-2026'` é feita **como texto**
e a checagem "já gerado?" deixa de achar quase tudo, o que regeraria tudo a cada execução.
Se for `datetime`, confirma o problema do `PendingDownloadQuery` (2.x "outros problemas").

### 4.5 Fora do banco: como o comando é disparado
No servidor de produção:
```bash
crontab -l; sudo crontab -l; ls /etc/cron.d
```
```bash
ps -ef | grep "products:recover" | grep -v grep
```
Procurar também no agendador que a empresa usa (n8n, Jenkins etc.). Saber **quem** dispara, **de quanto em quanto tempo**
e **quanto tempo cada execução leva** (o log em `storage/logs/products-recover-AAAA-MM-DD.log` traz início e fim).

## 5. Correções propostas (depois da confirmação)

| # | correção | resolve | esforço |
|---|---|---|---|
| 1 | Trava de execução única no `products:recover` (`Cache::lock` / `flock`): a segunda execução sai sem fazer nada | 2.1 | pequeno |
| 2 | Remover IDs repetidos ao ler a tabela de controle (`unique('ID')`) e corrigir a carga diária dela | 2.2 | pequeno |
| 3 | Checagem "já gerado?" também por produto + loja + template + vigência, além do ID | 2.3 | médio |
| 4 | Índices em `_PRODUTOS(ETIQUETA_PLACAS_RESULTADO_ID)` e `REQUISICOES_GERADOR_PLACAS(DATA_REQUISICAO)`; trocar `whereDate` por intervalo | lentidão | pequeno (DBA) |
| 5 | Fazer a fase 2 reaproveitar a lista da fase 1 em vez de consultar de novo | lentidão | pequeno |
| 6 | Transação na conexão certa (`sqlsrv_secondary`) | consistência | pequeno |
| 7 | Proteger as rotas `api/*` com `TokenAuth` e evitar gravação dupla na API | 2.5 + segurança | médio |

A correção 1 é a de maior retorno imediato: impede duplicação por sobreposição, qualquer que seja a causa do disparo.

## 6. Diagnóstico da lentidão: onde o tempo vai

### 6.1 Como uma execução gasta tempo (lido do código)

```
products:recover (lojas X, Y, Z...)
│
├─ Fase 1: SEQUENCIAL, uma loja depois da outra, no processo principal
│    para cada loja:
│      [A] consulta os produtos elegíveis na tabela de controle (SELECT de todas as colunas)
│      [B] consulta "já gerado?" no banco secundário, em blocos de 2000 IDs
│      [C] 1 consulta "é Promoclube?" por grupo (template+tipo)
│      [D] baixa as imagens que faltam na API de templates: 1 POST por etiqueta distinta,
│          16 de cada vez; cada lote espera a mais lenta das 16 (timeout padrão de 30s, sem retry)
│
├─ Fase 2: lojas em PARALELO, de N em N (script: 2; padrão: 3); o lote seguinte espera o mais lento
│    para cada loja, de novo:
│      [A] e [B] repetidos (mesmas consultas da fase 1)
│      para cada grupo, em sequência:
│        [C] consulta "é Promoclube?"
│        [E] grava a requisição + os produtos (banco secundário)
│        [F] lê as imagens do cache; refaz na API as que falharam na fase 1
│        [G] monta o PDF no FPDF (300 etiquetas por arquivo, tudo em memória)
│        [H] grava os caminhos e o log (o payload inteiro em JSON formatado)
│
└─ Notificação: para cada loja, 1 consulta por requisição pendente dos últimos 4 dias (N+1)
```

Os suspeitos, em ordem:
1. **[D] Chamadas à API de templates.** É o volume dominante: o tempo é aproximadamente `etiquetas distintas ÷ 16 × tempo médio de resposta`.
   Com 0,5 s por resposta, 10 mil imagens levam ~5 min; com 3 s, ~31 min. **A fase 1 não roda em paralelo entre lojas.**
2. **[B] Consulta "já gerado?"** feita 2× por loja. Sem índice, cada execução varre o histórico de requisições.
3. **[A] Filtro de vigência** com `CAST(DATA_INICIAL AS date)`, que não usa índice, e trazendo todas as colunas.
4. **Fase 2 em lotes:** a loja mais pesada de cada lote segura as outras.
5. **Volume inflado pela duplicação**, e pelo `--todos` se for usado.

As medições abaixo dizem qual desses pesa de verdade.

### 6.2 [banco principal] Volume de trabalho por loja

Quantos produtos, etiquetas e PDFs cada loja tem hoje. É o teto, antes de descontar o que já foi gerado.
```sql
WITH elegiveis AS (
    SELECT ID, LOJA, ID_TEMPLATE, PROCFIT_TIPO, PRODUTO, TOTAL_IMPRESSOES
    FROM ETIQUETA_PLACAS_RESULTADO_CONTROLE
    WHERE ID_TEMPLATE IS NOT NULL
      AND LOJA IS NOT NULL
      AND CRIADO_EM >= DATEADD(DAY, -30, CAST(GETDATE() AS date))
      AND PROCFIT_TIPO <> 'PRODUTOS_PV'
      AND (
            PROCFIT_TIPO = 'ETIQUETAS_GONDULA'
         OR (DATA_INICIAL IS NOT NULL AND DATA_FINAL IS NOT NULL
             AND DATA_INICIAL < DATEADD(DAY, 1, CAST(GETDATE() AS date))
             AND DATA_FINAL >= CAST(GETDATE() AS date))
      )
),
por_loja AS (
    SELECT LOJA,
           COUNT(*) AS LINHAS,
           COUNT(DISTINCT ID) AS IDS_DISTINTOS,
           COUNT(DISTINCT PRODUTO) AS PRODUTOS_DISTINTOS,
           SUM(TOTAL_IMPRESSOES) AS ETIQUETAS_NO_PDF,
           COUNT(DISTINCT CONCAT(ID_TEMPLATE, '_', PROCFIT_TIPO)) AS GRUPOS
    FROM elegiveis
    GROUP BY LOJA
)
SELECT LOJA, LINHAS, IDS_DISTINTOS, PRODUTOS_DISTINTOS, ETIQUETAS_NO_PDF, GRUPOS
FROM por_loja
ORDER BY LINHAS DESC;
```
- `LINHAS` maior que `IDS_DISTINTOS` → linhas repetidas na tabela de controle (causa 2.2), que viram trabalho em dobro.
- Uma loja com volume muito acima das outras segura o lote inteiro na fase 2.

### 6.3 [banco principal] Custo da consulta de produtos, como o código faz × versão com índice

Antes de rodar, no SSMS: **Ctrl+M** (incluir plano de execução real). Rode os dois blocos juntos e compare,
na aba *Messages*, `logical reads` e `elapsed time`; na aba *Execution plan*, procure *Index Scan / Table Scan* e *Key Lookup*.
Troque `1` pela loja de maior volume do 6.2.
```sql
SET STATISTICS IO, TIME ON;

-- A) como o código faz hoje (CAST na coluna)
WITH elegiveis AS (
    SELECT ID, LOJA, ID_TEMPLATE, PROCFIT_TIPO, PRODUTO, TOTAL_IMPRESSOES, DESCRICAO_REDUZIDA, EAN,
           PRECO_MAXIMO, PRECO_VENDA, PRECO_PROMOCAO, SUBTITULO_1, SUBTITULO_2, DATA_INICIAL, DATA_FINAL,
           DATA_VALIDADE_PRODUTO, LEVE, PAGUE, TITULO_PROMOCAO_2, VALIDADE, FAMILIA_PRODUTO
    FROM ETIQUETA_PLACAS_RESULTADO_CONTROLE
    WHERE ID_TEMPLATE IS NOT NULL AND LOJA IS NOT NULL
      AND CRIADO_EM >= DATEADD(DAY, -30, CAST(GETDATE() AS date))
      AND PROCFIT_TIPO <> 'PRODUTOS_PV'
      AND (PROCFIT_TIPO = 'ETIQUETAS_GONDULA'
           OR (DATA_INICIAL IS NOT NULL AND DATA_FINAL IS NOT NULL
               AND CAST(DATA_INICIAL AS date) <= CAST(GETDATE() AS date)
               AND CAST(DATA_FINAL AS date) >= CAST(GETDATE() AS date)))
      AND LOJA IN (1)
)
SELECT COUNT(ID) AS LINHAS FROM elegiveis;

-- B) mesma regra, com intervalo de datas (sargável)
WITH elegiveis AS (
    SELECT ID, LOJA, ID_TEMPLATE, PROCFIT_TIPO, PRODUTO, TOTAL_IMPRESSOES, DESCRICAO_REDUZIDA, EAN,
           PRECO_MAXIMO, PRECO_VENDA, PRECO_PROMOCAO, SUBTITULO_1, SUBTITULO_2, DATA_INICIAL, DATA_FINAL,
           DATA_VALIDADE_PRODUTO, LEVE, PAGUE, TITULO_PROMOCAO_2, VALIDADE, FAMILIA_PRODUTO
    FROM ETIQUETA_PLACAS_RESULTADO_CONTROLE
    WHERE ID_TEMPLATE IS NOT NULL AND LOJA IS NOT NULL
      AND CRIADO_EM >= DATEADD(DAY, -30, CAST(GETDATE() AS date))
      AND PROCFIT_TIPO <> 'PRODUTOS_PV'
      AND (PROCFIT_TIPO = 'ETIQUETAS_GONDULA'
           OR (DATA_INICIAL < DATEADD(DAY, 1, CAST(GETDATE() AS date))
               AND DATA_FINAL >= CAST(GETDATE() AS date)))
      AND LOJA IN (1)
)
SELECT COUNT(ID) AS LINHAS FROM elegiveis;

SET STATISTICS IO, TIME OFF;
```
As duas devem trazer o **mesmo número de linhas**. Se não trouxerem, me avise antes de qualquer conclusão.
Se a tabela de controle for pequena (só os pendentes do dia), essa consulta provavelmente **não** é o gargalo. O 6.2 já mostra o tamanho.

### 6.4 [banco secundário] Custo da consulta "já gerado?"

Simula um bloco de 2000 IDs, igual ao que o código manda. Com **Ctrl+M** ligado:
```sql
SET STATISTICS IO, TIME ON;

WITH amostra AS (
    SELECT TOP (2000) ETIQUETA_PLACAS_RESULTADO_ID
    FROM REQUISICOES_GERADOR_PLACAS_PRODUTOS
    WHERE ETIQUETA_PLACAS_RESULTADO_ID IS NOT NULL
    GROUP BY ETIQUETA_PLACAS_RESULTADO_ID
    ORDER BY MAX(REQUISICAO_GERADOR_PLACAS_IMAGEM) DESC
),
requisicoes_janela AS (
    SELECT REQUISICAO_GERADOR_PLACAS
    FROM REQUISICOES_GERADOR_PLACAS
    WHERE DATA_REQUISICAO >= DATEADD(DAY, -30, CAST(GETDATE() AS date))
),
gerados AS (
    SELECT DISTINCT p.ETIQUETA_PLACAS_RESULTADO_ID
    FROM REQUISICOES_GERADOR_PLACAS_PRODUTOS p
    INNER JOIN amostra a ON a.ETIQUETA_PLACAS_RESULTADO_ID = p.ETIQUETA_PLACAS_RESULTADO_ID
    INNER JOIN requisicoes_janela r ON r.REQUISICAO_GERADOR_PLACAS = p.REQUISICAO_GERADOR_PLACAS
)
SELECT COUNT(ETIQUETA_PLACAS_RESULTADO_ID) AS IDS_JA_GERADOS
FROM gerados;

SET STATISTICS IO, TIME OFF;
```
- Na aba *Messages*, olhe só o tempo do `SELECT` final, não o da CTE `amostra` (ela existe só para montar os IDs de teste).
- *Table Scan / Clustered Index Scan* em `REQUISICOES_GERADOR_PLACAS_PRODUTOS` = sem índice em `ETIQUETA_PLACAS_RESULTADO_ID`.
  Multiplique o tempo por `2 × blocos de 2000 × lojas`.

### 6.5 [banco secundário] Ritmo da fase 2, grupo a grupo

Cada grupo grava uma requisição ao começar. O intervalo entre requisições seguidas da mesma loja é,
aproximadamente, o tempo gasto no grupo anterior (precisão de minuto). Troque a data pelo dia de uma execução lenta.
```sql
WITH req AS (
    SELECT REQUISICAO_GERADOR_PLACAS, LOJA, TEMPLATE_ID, TOTAL_PRODUTOS,
           TRY_CAST(HORA_REQUISICAO AS time) AS HORA
    FROM REQUISICOES_GERADOR_PLACAS
    WHERE ORIGEM_IMPRESSAO = 'COMANDO'
      AND DATA_REQUISICAO = '20261215'
),
sequencia AS (
    SELECT LOJA, TEMPLATE_ID, TOTAL_PRODUTOS, HORA,
           LEAD(HORA) OVER (PARTITION BY LOJA ORDER BY REQUISICAO_GERADOR_PLACAS) AS PROXIMA_HORA
    FROM req
)
SELECT LOJA, TEMPLATE_ID, TOTAL_PRODUTOS, HORA,
       DATEDIFF(MINUTE, HORA, PROXIMA_HORA) AS MINUTOS_ATE_O_PROXIMO
FROM sequencia
ORDER BY LOJA, HORA;
```
- Se `MINUTOS_ATE_O_PROXIMO` cresce junto com `TOTAL_PRODUTOS` → o custo está nas etiquetas (API/PDF).
- Se é alto mesmo com poucos produtos → o custo é fixo por grupo (banco, consultas).
- Se `HORA` sai `NULL`, o formato da coluna é outro: me mande 3 valores de exemplo de `HORA_REQUISICAO`.
- Se não vier nenhuma linha e o 4.4 mostrar `DATA_REQUISICAO` como `varchar`, troque `'20261215'` por `'15-12-2026'`.

### 6.6 Fora do banco: log da execução e recursos do servidor

O próprio comando registra hora a hora o que fez. No servidor de produção, na pasta do projeto:
```bash
grep -E "Fase|Loja [0-9]+: [0-9]+ imagens|Gerando PDFs|Enviando|Erro|Concluído|Término|Duração" storage/logs/products-recover-2026-12-15.log
```
Troque a data pelo dia de uma execução lenta. Com isso dá para separar:
- **duração da fase 1** e, por loja, quantas imagens foram **baixadas**, o que dá o tempo médio por imagem na API;
- **duração de cada lote da fase 2**;
- **erros e novas tentativas**.

E, **durante** uma execução:
```bash
docker stats --no-stream gerador_placas_php
```
```bash
nproc; free -h
```
CPU em 100% aponta para o PDF/JPEG. CPU baixa com a execução demorando aponta para espera na API ou no banco.

Também preciso saber:
- **como o comando é chamado**: pelo script, com quais lojas e com quais opções (`--todos`? `--paralelo`?) e se é sem `--loja` (todas as lojas da base);
- **quantas lojas** entram numa execução "de todas as lojas" e **quanto tempo** ela leva hoje.

## 7. Resultados de 16/12/2026 e o que eles mostram

Bancos: principal = `PBS_PROMOFARMA_DADOS`; secundário = `promofarma_api`. Servidor: `srv-ubuntu`, projeto em `/var/docker/nginx/apps/gerador_placas`.

### 7.1 Descartado
- **Problema de formato de data**: `DATA_REQUISICAO` é `date` e `HORA_REQUISICAO` é `time`. As comparações do código funcionam.
- **ID repetido na tabela de controle (2.2)**: existe, mas é residual (1 ID por loja, repetido 2 a 4 vezes).
- **Mesmo ID gerado de novo (2.1/2.4)**: existe, mas em pequena escala (dezenas por loja em 15 dias). Na maioria dos casos são 2 vezes no mesmo dia (lojas 34–99).
  Nas lojas 23, 39, 78, 87 e 100, a repetição vem da **API (impressão manual) + comando**: a API não checa se o ID já foi impresso.
- **Consulta de produtos (6.3)**: lê a tabela de controle inteira (26.547 páginas, ~207 MB), mas leva ~0,2–0,3 s. **Não é o gargalo.**

### 7.2 Confirmado: a duplicação real é o MESMO produto com IDs diferentes (causa 2.3)
- **4.1**: em quase todas as lojas, **~700 a ~1.270 produtos** aparecem na tabela de controle com **vários IDs para o mesmo produto + template + tipo** (até **7 IDs**).
- **6.2**: hoje cada loja tem **~6.000 a 7.250 linhas elegíveis** para **~3.500 a 4.300 produtos distintos**.
- Como o código só descarta o que já foi gerado **pelo ID**, cada ID novo do mesmo produto vira **uma etiqueta nova**. É daí que vem o "duplicado, triplicado".

### 7.3 O que aconteceu hoje (16/12)
- **08:22–08:42**: uma execução passou por **todas as lojas** gerando ~6 PDFs e ~1.000 linhas por loja (~15 s por loja).
- **Depois, até 11:38**: **outra execução** reprocessou só as lojas **4 a 34**, uma depois da outra, a cada ~3,5 min,
  gerando **5.000–9.000 linhas por loja** (loja 4: 9.407 linhas em 16 PDFs). Esses IDs **não** tinham sido impressos antes (o 4.2 não os pega),
  então são **IDs novos de produtos que já existiam**.
- Ela parou na loja 34. O `docker stats` mostrou o container parado (CPU 0,01%). **Por que parou ainda não se sabe**: alguém interrompeu, deu erro, ou foi chamada só para essas lojas.
- Nos dias 14 e 15, o volume foi **200–600 linhas por loja** e a geração de todas as lojas levou **~6 minutos**.
  **O volume de hoje é 10–30× maior** que o normal.

**Conclusão provisória:** entre 08:42 e ~10:00 de hoje, entraram na tabela de controle milhares de linhas com **IDs novos para produtos que já tinham placa**.
O comando tratou tudo como novo. A lentidão de hoje é consequência direta desse volume: ~3,5 min por loja × 86 lojas ≈ **5 horas**.
**A origem está na carga da tabela de controle ou na `ETIQUETA_PLACAS_RESULTADO`, que ficam fora deste repositório.** O 7.5 abaixo verifica isso.

### 7.4 Outros sinais
- Nenhum índice em `REQUISICOES_GERADOR_PLACAS_PRODUTOS` (nem em `ETIQUETA_PLACAS_RESULTADO_ID`, nem em `REQUISICOES_GERADOR_PLACAS`)
  e nenhum em `ETIQUETA_PLACAS_RESULTADO_CONTROLE`. Toda checagem "já gerado?" lê a tabela de produtos gerados inteira.
- O log `storage/logs/products-recover-2026-12-15.log` não existe: **o comando não é disparado pelo `scripts/recover-todas-lojas.sh`**
  (o script grava esse log). Também não há workflow com "placa" ou "etiqueta" no n8n. O disparo vem de outro lugar.
- O servidor está com **swap quase cheio** (1,3 de 1,9 GB) e 2,6 GB livres. Isso não é causa, mas deixa tudo mais lento quando aperta.

## 8. Próxima rodada de consultas

### 8.1 [PBS_PROMOFARMA_DADOS] Tabela de controle: o que entrou em cada dia
```sql
WITH controle AS (
    SELECT ID, LOJA, PRODUTO, CRIADO_EM, CAST(CRIADO_EM AS date) AS DIA
    FROM ETIQUETA_PLACAS_RESULTADO_CONTROLE
)
SELECT DIA,
       COUNT(*) AS LINHAS,
       COUNT(DISTINCT ID) AS IDS,
       COUNT(DISTINCT CONCAT(LOJA, '_', PRODUTO)) AS LOJA_PRODUTO,
       MIN(CRIADO_EM) AS PRIMEIRA,
       MAX(CRIADO_EM) AS ULTIMA
FROM controle
GROUP BY DIA
ORDER BY DIA DESC;
```
Mostra se a tabela realmente guarda só os pendentes do dia ou se está acumulando, e **a que horas** as linhas de hoje entraram.

### 8.2 [PBS_PROMOFARMA_DADOS] Tabela de origem (`ETIQUETA_PLACAS_RESULTADO`): o que entrou em cada dia
```sql
WITH resultado AS (
    SELECT ID, LOJA, PRODUTO, CRIADO_EM, CAST(CRIADO_EM AS date) AS DIA
    FROM ETIQUETA_PLACAS_RESULTADO
    WHERE CRIADO_EM >= DATEADD(DAY, -14, CAST(GETDATE() AS date))
)
SELECT DIA,
       COUNT(*) AS LINHAS,
       COUNT(DISTINCT CONCAT(LOJA, '_', PRODUTO)) AS LOJA_PRODUTO,
       MIN(CRIADO_EM) AS PRIMEIRA,
       MAX(CRIADO_EM) AS ULTIMA
FROM resultado
GROUP BY DIA
ORDER BY DIA DESC;
```
Se hoje aparece um salto de linhas, os IDs novos nasceram **na origem**. Se a origem está normal e só o controle saltou, o problema está **na carga do controle**.

### 8.3 [PBS_PROMOFARMA_DADOS] Quantas etiquetas de hoje são o mesmo produto repetido
```sql
WITH elegiveis AS (
    SELECT ID, LOJA, PRODUTO, ID_TEMPLATE, PROCFIT_TIPO
    FROM ETIQUETA_PLACAS_RESULTADO_CONTROLE
    WHERE ID_TEMPLATE IS NOT NULL
      AND LOJA IS NOT NULL
      AND CRIADO_EM >= DATEADD(DAY, -30, CAST(GETDATE() AS date))
      AND PROCFIT_TIPO <> 'PRODUTOS_PV'
      AND (PROCFIT_TIPO = 'ETIQUETAS_GONDULA'
           OR (DATA_INICIAL < DATEADD(DAY, 1, CAST(GETDATE() AS date))
               AND DATA_FINAL >= CAST(GETDATE() AS date)))
),
por_placa AS (
    SELECT LOJA, PRODUTO, ID_TEMPLATE, PROCFIT_TIPO, COUNT(DISTINCT ID) AS QTD_IDS
    FROM elegiveis
    GROUP BY LOJA, PRODUTO, ID_TEMPLATE, PROCFIT_TIPO
)
SELECT LOJA,
       COUNT(*) AS PLACAS_UNICAS,
       SUM(QTD_IDS) AS IDS,
       SUM(QTD_IDS) - COUNT(*) AS IDS_EXTRAS,
       MAX(QTD_IDS) AS MAX_IDS
FROM por_placa
GROUP BY LOJA
ORDER BY IDS_EXTRAS DESC;
```
`IDS_EXTRAS` é quantas etiquetas sairiam a mais, só por causa de IDs repetidos para a mesma placa.

### 8.4 [PBS_PROMOFARMA_DADOS] Exemplos: os 3 produtos com mais IDs na loja 4
```sql
WITH controle AS (
    SELECT ID_CONTROLE, ID, PRODUTO, ID_TEMPLATE, PROCFIT_TIPO, CRIADO_EM,
           DATA_INICIAL, DATA_FINAL, PRECO_VENDA, PRECO_PROMOCAO, TOTAL_IMPRESSOES
    FROM ETIQUETA_PLACAS_RESULTADO_CONTROLE
    WHERE LOJA = 4
      AND CRIADO_EM >= DATEADD(DAY, -30, CAST(GETDATE() AS date))
),
contagem AS (
    SELECT PRODUTO, ID_TEMPLATE, PROCFIT_TIPO, COUNT(DISTINCT ID) AS QTD_IDS
    FROM controle
    GROUP BY PRODUTO, ID_TEMPLATE, PROCFIT_TIPO
),
alvo AS (
    SELECT TOP (3) PRODUTO, ID_TEMPLATE, PROCFIT_TIPO
    FROM contagem
    ORDER BY QTD_IDS DESC, PRODUTO
)
SELECT c.PRODUTO, c.ID_TEMPLATE, c.PROCFIT_TIPO, c.ID, c.ID_CONTROLE, c.CRIADO_EM,
       c.DATA_INICIAL, c.DATA_FINAL, c.PRECO_VENDA, c.PRECO_PROMOCAO, c.TOTAL_IMPRESSOES
FROM controle c
INNER JOIN alvo a ON a.PRODUTO = c.PRODUTO AND a.ID_TEMPLATE = c.ID_TEMPLATE AND a.PROCFIT_TIPO = c.PROCFIT_TIPO
ORDER BY c.PRODUTO, c.CRIADO_EM;
```
Responde à pergunta central: os vários IDs são **a mesma promoção** (mesmo preço e vigência, ou seja, duplicata) ou **promoções diferentes** (preço ou datas diferentes, ou seja, legítimas)?

### 8.5 [PBS_PROMOFARMA_DADOS + msdb] Quem carrega a tabela de controle e quando
```sql
WITH objetos AS (
    SELECT OBJECT_SCHEMA_NAME(m.object_id) AS ESQUEMA, OBJECT_NAME(m.object_id) AS OBJETO,
           o.type_desc AS TIPO, o.modify_date AS ALTERADO_EM
    FROM sys.sql_modules m
    INNER JOIN sys.objects o ON o.object_id = m.object_id
    WHERE m.definition LIKE '%ETIQUETA_PLACAS_RESULTADO_CONTROLE%'
)
SELECT ESQUEMA, OBJETO, TIPO, ALTERADO_EM
FROM objetos
ORDER BY ALTERADO_EM DESC;
```
```sql
WITH passos AS (
    SELECT j.job_id, j.name AS JOB, j.enabled, s.step_id, s.step_name, s.database_name
    FROM msdb.dbo.sysjobs j
    INNER JOIN msdb.dbo.sysjobsteps s ON s.job_id = j.job_id
    WHERE s.command LIKE '%ETIQUETA_PLACAS%'
       OR s.command LIKE '%products:recover%'
       OR s.command LIKE '%gerador_placas%'
),
historico AS (
    SELECT h.job_id, h.step_id, h.run_date, h.run_time, h.run_duration, h.run_status,
           ROW_NUMBER() OVER (PARTITION BY h.job_id, h.step_id ORDER BY h.run_date DESC, h.run_time DESC) AS ORDEM
    FROM msdb.dbo.sysjobhistory h
    WHERE h.run_date >= CONVERT(int, CONVERT(char(8), DATEADD(DAY, -3, GETDATE()), 112))
)
SELECT p.JOB, p.enabled, p.step_id, p.step_name, p.database_name,
       h.run_date, h.run_time, h.run_duration, h.run_status
FROM passos p
LEFT JOIN historico h ON h.job_id = p.job_id AND h.step_id = p.step_id AND h.ORDEM <= 5
ORDER BY p.JOB, p.step_id, h.run_date DESC, h.run_time DESC;
```
`run_time` vem como HHMMSS (ex.: `93000` = 09:30:00). Se o msdb negar acesso, pule e me avise.

### 8.6 [promofarma_api] A segunda execução de hoje: quando começou, se continua
```sql
WITH req AS (
    SELECT LOJA, HORA_REQUISICAO, TOTAL_PRODUTOS
    FROM REQUISICOES_GERADOR_PLACAS
    WHERE ORIGEM_IMPRESSAO = 'COMANDO'
      AND DATA_REQUISICAO = CAST(GETDATE() AS date)
      AND HORA_REQUISICAO >= '08:45'
)
SELECT LOJA, COUNT(*) AS REQUISICOES, SUM(TOTAL_PRODUTOS) AS PRODUTOS,
       MIN(HORA_REQUISICAO) AS INICIO, MAX(HORA_REQUISICAO) AS FIM
FROM req
GROUP BY LOJA
ORDER BY INICIO;
```

### 8.7 [rodar nos dois bancos] Tamanho das tabelas
```sql
WITH tamanhos AS (
    SELECT t.name AS TABELA,
           SUM(CASE WHEN ps.index_id IN (0, 1) THEN ps.row_count ELSE 0 END) AS LINHAS,
           SUM(ps.used_page_count) * 8 / 1024 AS MB
    FROM sys.dm_db_partition_stats ps
    INNER JOIN sys.tables t ON t.object_id = ps.object_id
    WHERE t.name IN ('ETIQUETA_PLACAS_RESULTADO', 'ETIQUETA_PLACAS_RESULTADO_CONTROLE',
                     'REQUISICOES_GERADOR_PLACAS', 'REQUISICOES_GERADOR_PLACAS_PRODUTOS',
                     'REQUISICOES_GERADOR_PLACA_CAMINHOS', 'LOG_IMPRESSOES_PLACAS')
    GROUP BY t.name
)
SELECT TABELA, LINHAS, MB
FROM tamanhos
ORDER BY LINHAS DESC;
```

### 8.8 [promofarma_api] Reenviar o 6.4 com a aba Messages
Rodar o 6.4 de novo e colar a aba *Messages* (leituras lógicas e tempo do `SELECT` final).

### 8.9 Servidor: quem dispara o comando e qual versão está rodando
```bash
cd /var/docker/nginx/apps/gerador_placas && git log -1 --format='%h %ad %s' --date=iso && git status --short | head
```
```bash
ls -la /var/docker/nginx/apps/gerador_placas/storage/logs | tail -20
```
```bash
crontab -l; sudo crontab -l; ls -la /etc/cron.d; systemctl list-timers --all | head -30
```
```bash
sudo grep -rn "recover\|gerador_placas" /etc/crontab /etc/cron.d /var/spool/cron 2>/dev/null
```
```bash
docker exec gerador_placas_php ps aux | grep -v "php-fpm"
```

## 9. Segunda rodada (16/12, ~12h): o que fechou

### 9.1 Quem dispara o quê
- **Comando**: `gerador-placas-recover.timer` (systemd, no `srv-ubuntu`) → `gerador-placas-recover.service`.
  Última execução hoje às **08:45:01**, próxima às **12:00**. A saída vai para o **journald**, não para arquivo; por isso não há log em `storage/logs`.
- **Carga da tabela de controle**: job do SQL Agent **"PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS"**, passo 4 "Registro controle diario".
  Apesar do nome, **roda a cada 30 minutos** (hoje: 09:30, 10:00, 10:30, 11:01, 11:30). Nenhuma procedure cita a tabela: o SQL está **dentro do passo do job**.
- **Versão em produção**: `cac0a4c`, a mesma do `main` analisado.

### 9.2 A execução das 08:45 imprimiu TUDO o que era elegível, sem descontar nada
Comparando o 6.2 (elegíveis na tabela de controle) com o 8.6 (o que a execução imprimiu depois das 09:00):

| loja | elegíveis (6.2) | impressos (8.6) |
|---|---|---|
| 6 | 4.906 | 4.906 |
| 8 | 7.093 | 7.093 |
| 9 | 6.619 | 6.619 |
| 10 | 5.741 | 5.741 |
| 30 | 4.128 | 4.128 |

**Bate exato.** A checagem "já gerado?" não descartou **nenhuma** linha. Mas nos dias 14 e 15 cada loja imprimiu só 200–600 linhas,
e o 4.2 mostra que esses IDs **nunca tinham sido impressos antes**. Logo, os IDs da tabela de controle não são IDs que o sistema já conhecia.

E o volume não fecha com a origem: a `ETIQUETA_PLACAS_RESULTADO` recebeu **27.590 linhas hoje** (≈ 320 por loja) e cerca de 128 mil nos últimos 15 dias, somadas as 86 lojas.
Só as 25 lojas da execução das 08:45 imprimiram **~155 mil** linhas. **A tabela de controle tinha muito mais linhas do que a origem gerou.**

**Hipótese principal (REFUTADA na seção 11: os IDs são os originais):** o passo 4 do job, que roda a cada 30 minutos, **reinsere os pendentes com um `ID` que não é o original** da `ETIQUETA_PLACAS_RESULTADO`
(ou insere de novo os mesmos produtos a cada carga). Isso explicaria tudo ao mesmo tempo:
- vários IDs para o mesmo produto (até 7);
- quase nenhum ID repetido;
- "já gerado?" sem descartar nada;
- volume maior que o da origem.

**Precisa ser confirmada pelo SQL do job (10.1) e pelo cruzamento 10.3.**

### 9.3 Por que demorou
- Do disparo às 08:45 até o primeiro PDF, às **09:12** (~27 min), foi a fase 1, baixando imagens loja a loja.
- **Loja 4: 1 hora** (09:12–10:12, 8.510 linhas). As outras levaram **~3,5 min cada, uma depois da outra**, sem paralelismo (o timer deve chamar o comando com `--paralelo=1` ou equivalente; ver 10.5).
- A execução **parou na loja 34, às 11:38**, e às ~11:57 não havia processo no container. A causa sai do journald (10.5).
  As 08:45 + ~3h coincidem com um limite de tempo do systemd, se houver (`RuntimeMaxSec`/`TimeoutStartSec`).
- **O banco não é o gargalo**: `REQUISICOES_GERADOR_PLACAS_PRODUTOS` tem 209 mil linhas e 18 MB; a consulta de produtos leva 0,3 s.
  O tempo vai na **quantidade de etiquetas** (imagem + PDF), que hoje foi **10–30× o normal** por causa do 9.2.
- `LOG_IMPRESSOES_PLACAS`: **593 MB para 10 mil linhas** (~57 KB por linha, o payload inteiro em JSON). Não é o gargalo, mas cresce rápido.

### 9.4 Situação da tabela de controle às ~12h
Os 8.1, 8.3 e 8.4 voltaram **vazios**: a tabela de controle estava sem linhas nesse momento (às 11:51 ela ainda tinha ~207 MB).
~~Ou seja, o job também apaga a tabela.~~ **Corrigido na seção 11:** o job só apaga linhas de dias anteriores; o resultado vazio ainda não tem explicação.
Uma execução do comando que leia a tabela no meio de uma carga pega um retrato parcial.
**E a fase 2 relê a tabela loja a loja**, então uma execução longa atravessa várias cargas.

## 10. Terceira rodada

### 10.1 [msdb] O SQL do job, passo a passo, e quando ele foi alterado
Para ver o texto inteiro: **Query → Results To → Results to Text** (Ctrl+T) e, em *Tools → Options → Query Results → SQL Server → Results to Text*,
aumente *Maximum number of characters* para 8192. Ou clique na célula `command` e copie.
```sql
WITH job AS (
    SELECT job_id, name, enabled, date_created, date_modified
    FROM msdb.dbo.sysjobs
    WHERE name = 'PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS'
),
passos AS (
    SELECT s.job_id, s.step_id, s.step_name, s.subsystem, s.database_name,
           s.on_success_action, s.on_fail_action, s.command
    FROM msdb.dbo.sysjobsteps s
    INNER JOIN job j ON j.job_id = s.job_id
)
SELECT j.name AS JOB, j.date_created, j.date_modified,
       p.step_id, p.step_name, p.subsystem, p.database_name,
       p.on_success_action, p.on_fail_action, p.command
FROM passos p
INNER JOIN job j ON j.job_id = p.job_id
ORDER BY p.step_id;
```

### 10.2 [msdb] Agenda do job e histórico de todos os passos desde 14/12
```sql
WITH job AS (
    SELECT job_id
    FROM msdb.dbo.sysjobs
    WHERE name = 'PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS'
),
agenda AS (
    SELECT sc.name, sc.enabled, sc.freq_type, sc.freq_interval, sc.freq_subday_type,
           sc.freq_subday_interval, sc.active_start_time, sc.active_end_time
    FROM msdb.dbo.sysjobschedules js
    INNER JOIN msdb.dbo.sysschedules sc ON sc.schedule_id = js.schedule_id
    INNER JOIN job j ON j.job_id = js.job_id
)
SELECT name, enabled, freq_type, freq_interval, freq_subday_type, freq_subday_interval,
       active_start_time, active_end_time
FROM agenda;
```
```sql
WITH job AS (
    SELECT job_id
    FROM msdb.dbo.sysjobs
    WHERE name = 'PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS'
),
historico AS (
    SELECT h.step_id, h.step_name, h.run_date, h.run_time, h.run_duration, h.run_status
    FROM msdb.dbo.sysjobhistory h
    INNER JOIN job j ON j.job_id = h.job_id
    WHERE h.run_date >= 20261214
)
SELECT run_date, run_time, step_id, step_name, run_duration, run_status
FROM historico
ORDER BY run_date DESC, run_time DESC, step_id;
```

### 10.3 [promofarma_api] Os IDs impressos hoje na loja 8 existem na origem? De que dia?
Funciona se os dois bancos estiverem **no mesmo servidor** SQL. Se der erro de nome de objeto, me avise.
Se a tabela não estiver no esquema `dbo`, troque.
```sql
WITH req AS (
    SELECT REQUISICAO_GERADOR_PLACAS
    FROM REQUISICOES_GERADOR_PLACAS
    WHERE ORIGEM_IMPRESSAO = 'COMANDO'
      AND DATA_REQUISICAO = CAST(GETDATE() AS date)
      AND HORA_REQUISICAO >= '09:00'
      AND LOJA = 8
),
impressos AS (
    SELECT p.ETIQUETA_PLACAS_RESULTADO_ID AS ID, p.PRODUTO
    FROM REQUISICOES_GERADOR_PLACAS_PRODUTOS p
    INNER JOIN req r ON r.REQUISICAO_GERADOR_PLACAS = p.REQUISICAO_GERADOR_PLACAS
),
origem AS (
    SELECT e.ID, e.PRODUTO, CAST(e.CRIADO_EM AS date) AS DIA_ORIGEM
    FROM PBS_PROMOFARMA_DADOS.dbo.ETIQUETA_PLACAS_RESULTADO e
    WHERE e.LOJA = 8
),
cruzamento AS (
    SELECT i.ID,
           CASE
               WHEN o.ID IS NULL THEN 'ID NAO EXISTE NA ORIGEM'
               WHEN o.PRODUTO <> i.PRODUTO THEN 'ID DE OUTRO PRODUTO'
               ELSE 'OK'
           END AS SITUACAO,
           o.DIA_ORIGEM
    FROM impressos i
    LEFT JOIN origem o ON o.ID = i.ID
)
SELECT SITUACAO, DIA_ORIGEM, COUNT(ID) AS QTD
FROM cruzamento
GROUP BY SITUACAO, DIA_ORIGEM
ORDER BY SITUACAO, DIA_ORIGEM DESC;
```
- Maioria **"ID NAO EXISTE NA ORIGEM"** ou **"ID DE OUTRO PRODUTO"** → confirma que o job grava um ID que não é o original.
  Nesse caso, a placa também pode estar saindo com **preço ou cor errados**, porque o Promoclube e a notificação buscam os dados na origem por esse ID.
- Maioria **"OK"** com `DIA_ORIGEM` espalhado por vários dias → os IDs são legítimos, e o problema é a origem guardar o mesmo produto várias vezes.

### 10.4 [PBS_PROMOFARMA_DADOS] O mesmo produto com vários IDs na própria origem
Refaz o 8.3 direto na `ETIQUETA_PLACAS_RESULTADO`, já que a tabela de controle está vazia agora.
```sql
WITH elegiveis AS (
    SELECT ID, LOJA, PRODUTO, ID_TEMPLATE, PROCFIT_TIPO
    FROM ETIQUETA_PLACAS_RESULTADO
    WHERE ID_TEMPLATE IS NOT NULL
      AND LOJA IS NOT NULL
      AND CRIADO_EM >= DATEADD(DAY, -30, CAST(GETDATE() AS date))
      AND PROCFIT_TIPO <> 'PRODUTOS_PV'
      AND (PROCFIT_TIPO = 'ETIQUETAS_GONDULA'
           OR (DATA_INICIAL < DATEADD(DAY, 1, CAST(GETDATE() AS date))
               AND DATA_FINAL >= CAST(GETDATE() AS date)))
),
por_placa AS (
    SELECT LOJA, PRODUTO, ID_TEMPLATE, PROCFIT_TIPO, COUNT(DISTINCT ID) AS QTD_IDS
    FROM elegiveis
    GROUP BY LOJA, PRODUTO, ID_TEMPLATE, PROCFIT_TIPO
)
SELECT LOJA,
       COUNT(*) AS PLACAS_UNICAS,
       SUM(QTD_IDS) AS IDS,
       SUM(QTD_IDS) - COUNT(*) AS IDS_EXTRAS,
       MAX(QTD_IDS) AS MAX_IDS
FROM por_placa
GROUP BY LOJA
ORDER BY IDS_EXTRAS DESC;
```

### 10.5 Servidor: configuração do timer e o log das execuções
```bash
systemctl cat gerador-placas-recover.timer gerador-placas-recover.service
```
```bash
journalctl -u gerador-placas-recover.service --since "2026-12-14" --no-pager | grep -E "Started|Finished|Stopped|Fase|Gerando PDFs|Lojas encontradas|imagens|Enviando|Erro|rro|Killed|timeout|Timeout|Main process|Deactivated|Consumed|Duração" | head -300
```
Se o `grep` não trouxer nada, rode sem ele e com `| tail -300`.

## 11. Terceira rodada (16/12, tarde): o mecanismo completo

### 11.1 O que o job do SQL Agent faz (a cada 30 min, das 07:00 às 23:59)
| passo | o que faz |
|---|---|
| 1 | `EXEC GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS @MOVIMENTO = hoje`: gera as linhas de `ETIQUETA_PLACAS_RESULTADO`. **Às 07:00 leva 13–29 min** (hoje: 1.734 s) |
| 2 | desativado (comentado) |
| 3 | `PROC_TABELA_RESULTADO_NOTIFICACAO_PLACAS_INTRANET` |
| 4 | "Registro controle diario": apaga do controle o que **não é de hoje** e insere os pendentes |

O passo 4 insere em `ETIQUETA_PLACAS_RESULTADO_CONTROLE` **toda** linha da `ETIQUETA_PLACAS_RESULTADO` que:
- é elegível hoje (mesma regra de vigência do comando);
- **nunca foi impressa por aquele `ID`** (`NOT EXISTS` em `PROMOFARMA_API..REQUISICOES_GERADOR_PLACAS_PRODUTOS`);
- ainda não está no controle.

**Não há nenhum filtro de data de criação**: entra qualquer linha ainda vigente e nunca impressa, **desde a primeira linha da tabela**.

Histórico: o passo 4 **não existia no dia 14** e aparece a partir de **15/12, 11:00**. O job foi **alterado de novo hoje às 09:08:42**.
**O SQL Server não guarda a versão anterior.** Quem alterou e o que mudou precisa vir de quem fez a mudança.

### 11.2 Os IDs são legítimos (hipótese 9.2 refutada)
O 10.3 mostra que **todos** os 7.093 IDs impressos hoje na loja 8 existem na origem, com o produto certo.
Eles foram criados entre **01/10 e hoje**:

| quando a linha foi criada na origem | linhas impressas hoje (loja 8) |
|---|---|
| hoje | 383 |
| últimos 30 dias (inclui hoje) | 4.434 |
| **antes de 16/11 (mais de 30 dias)** | **2.659** |
| total | 7.093 |

O número de 4.434 bate exatamente com o 10.4 (IDs elegíveis dos últimos 30 dias, loja 8). Ou seja:
1. **~37% do que saiu hoje são linhas com mais de 30 dias**, vigentes e nunca impressas pelo ID. O comando nunca tinha visto essas linhas,
   porque desde 07/12 ele só olhava os últimos 30 dias (`DIAS_ANALISE`). O passo 4, sem janela de data, trouxe todas de volta.
2. **~15–20% são a mesma placa com outro ID** (10.4: 600–800 IDs extras por loja, até 6 IDs para a mesma placa só nos últimos 30 dias).
   O passo 1 do job grava **uma linha nova** quando a mesma promoção é reprocessada, e ninguém, nem o job nem o comando, compara por placa.

**Ainda falta saber** quantas dessas linhas são placas que a loja **já recebeu** com outro ID e quantas são promoções que **começaram hoje** (placas novas de verdade). O 12.1 responde.

### 11.3 A linha do tempo de hoje
| hora | evento |
|---|---|
| 07:00 | o timer dispara o comando. **No mesmo minuto** começa o passo 1 do job (29 min de carga pesada no banco) |
| 07:00–08:22 | comando na fase 1 (imagens): **1h22** |
| 07:21 | passo 4: o controle é recarregado com os dados de hoje |
| 08:22–08:42 | comando na fase 2: as 86 lojas, ~1.000 linhas cada, **em 20 min** |
| 08:45 | o timer dispara de novo: fase 1 até 09:12 |
| 09:08 | **alguém altera o job** |
| 09:12–10:12 | loja 4: **1 hora**. A fase 2 relê o controle, encontra 8.510 linhas cujas imagens a fase 1 não tinha baixado e baixa tudo ali |
| 10:15–11:38 | lojas 6 a 34, ~3,5 min cada (as imagens já estão no cache) |
| 11:38 | a execução para na loja 34. **Motivo desconhecido** (ver 12.4) |
| 12:00 | o timer dispara de novo |

### 11.4 O que isso diz sobre a lentidão
- **O que pesa é a fase 1 (imagens da API de templates)**: 1h22 na execução das 07:00, contra 20 min da fase 2 para as 86 lojas.
  O cache de imagens **é apagado no fim de cada execução**, e o timer roda 6 vezes por dia (07:00, 08:45, 12:00, 15:00, 18:00, 22:00):
  **cada execução baixa tudo de novo**.
- **Às 07:00 o comando disputa o banco com o passo 1 do job**, que leva 13–29 min nesse horário, e lê o controle **antes** da carga do dia (07:21).
- **Volume**: o 11.2 multiplica o trabalho. Sem janela de data no passo 4 e sem checagem por placa, entram milhares de linhas por loja.
- O systemd não deixa o timer abrir uma segunda execução enquanto a anterior não termina (`Type=oneshot`). **Execuções manuais (`docker exec`) não têm essa proteção.**

### 11.5 Correção de leituras anteriores
- **9.2**: os IDs **são** os originais (refutado acima).
- **9.4**: o job apaga **só linhas de dias anteriores** (`CRIADO_EM <> hoje`). O controle vazio por volta de 12h **não é explicado pelo job**. Pode ter sido o resultado colado incompleto, ou alguém apagou à mão. O 12.3 verifica.

## 12. Rodada decisiva

### 12.1 [promofarma_api] O que saiu hoje na loja 8: placa nova, placa já impressa ou repetida no próprio lote?
```sql
WITH req_hoje AS (
    SELECT REQUISICAO_GERADOR_PLACAS
    FROM REQUISICOES_GERADOR_PLACAS
    WHERE ORIGEM_IMPRESSAO = 'COMANDO'
      AND DATA_REQUISICAO = CAST(GETDATE() AS date)
      AND HORA_REQUISICAO >= '09:00'
      AND LOJA = 8
),
req_antes AS (
    SELECT REQUISICAO_GERADOR_PLACAS
    FROM REQUISICOES_GERADOR_PLACAS
    WHERE LOJA = 8
      AND DATA_REQUISICAO < CAST(GETDATE() AS date)
),
ids_hoje AS (
    SELECT DISTINCT p.ETIQUETA_PLACAS_RESULTADO_ID AS ID
    FROM REQUISICOES_GERADOR_PLACAS_PRODUTOS p
    INNER JOIN req_hoje r ON r.REQUISICAO_GERADOR_PLACAS = p.REQUISICAO_GERADOR_PLACAS
),
ids_antes AS (
    SELECT DISTINCT p.ETIQUETA_PLACAS_RESULTADO_ID AS ID
    FROM REQUISICOES_GERADOR_PLACAS_PRODUTOS p
    INNER JOIN req_antes r ON r.REQUISICAO_GERADOR_PLACAS = p.REQUISICAO_GERADOR_PLACAS
    WHERE p.ETIQUETA_PLACAS_RESULTADO_ID IS NOT NULL
),
origem AS (
    SELECT e.ID, e.PRODUTO, e.ID_TEMPLATE, e.PROCFIT_TIPO, e.PRECO_PROMOCAO, e.DATA_INICIAL
    FROM PBS_PROMOFARMA_DADOS.dbo.ETIQUETA_PLACAS_RESULTADO e
    WHERE e.LOJA = 8
),
hoje AS (
    SELECT o.ID, o.PRODUTO, o.ID_TEMPLATE, o.PROCFIT_TIPO, o.PRECO_PROMOCAO, o.DATA_INICIAL,
           ROW_NUMBER() OVER (PARTITION BY o.PRODUTO, o.ID_TEMPLATE, o.PROCFIT_TIPO, o.PRECO_PROMOCAO
                              ORDER BY o.ID) AS ORDEM_NO_LOTE
    FROM ids_hoje i
    INNER JOIN origem o ON o.ID = i.ID
),
placas_antes AS (
    SELECT DISTINCT o.PRODUTO, o.ID_TEMPLATE, o.PROCFIT_TIPO, o.PRECO_PROMOCAO
    FROM ids_antes a
    INNER JOIN origem o ON o.ID = a.ID
),
classificado AS (
    SELECT h.ID,
           CASE
               WHEN h.DATA_INICIAL IS NULL THEN '0 SEM VIGENCIA (GONDOLA)'
               WHEN h.DATA_INICIAL >= CAST(GETDATE() AS date) THEN '1 PROMO COMECA HOJE'
               WHEN h.DATA_INICIAL >= DATEADD(DAY, -7, CAST(GETDATE() AS date)) THEN '2 COMECOU NOS ULTIMOS 7 DIAS'
               ELSE '3 COMECOU HA MAIS DE 7 DIAS'
           END AS INICIO_PROMO,
           CASE
               WHEN h.ORDEM_NO_LOTE > 1 THEN 'C REPETIDA NO PROPRIO LOTE'
               WHEN pa.PRODUTO IS NOT NULL THEN 'B MESMA PLACA JA IMPRESSA ANTES (OUTRO ID)'
               ELSE 'A PLACA NOVA'
           END AS SITUACAO
    FROM hoje h
    LEFT JOIN placas_antes pa
           ON pa.PRODUTO = h.PRODUTO
          AND pa.ID_TEMPLATE = h.ID_TEMPLATE
          AND pa.PROCFIT_TIPO = h.PROCFIT_TIPO
          AND pa.PRECO_PROMOCAO = h.PRECO_PROMOCAO
)
SELECT INICIO_PROMO, SITUACAO, COUNT(ID) AS QTD
FROM classificado
GROUP BY INICIO_PROMO, SITUACAO
ORDER BY INICIO_PROMO, SITUACAO;
```
"Mesma placa" aqui = mesmo produto, template, tipo e **preço promocional**. Com preço diferente, é placa nova de verdade.
Linhas com `PRECO_PROMOCAO` nulo contam como "placa nova", então o número de duplicadas é **mínimo**, não exagerado.

### 12.2 [PBS_PROMOFARMA_DADOS] Exemplos: as 3 placas da loja 8 com mais IDs na origem
```sql
WITH origem AS (
    SELECT ID, PRODUTO, ID_TEMPLATE, PROCFIT_TIPO, CRIADO_EM, IMPRESSAO_ETIQUETA_PLACA, REGISTRO_CONTROLE,
           DATA_INICIAL, DATA_FINAL, PRECO_VENDA, PRECO_PROMOCAO, TOTAL_IMPRESSOES
    FROM ETIQUETA_PLACAS_RESULTADO
    WHERE LOJA = 8
      AND ID_TEMPLATE IS NOT NULL
      AND PROCFIT_TIPO <> 'PRODUTOS_PV'
      AND (PROCFIT_TIPO = 'ETIQUETAS_GONDULA'
           OR (DATA_INICIAL < DATEADD(DAY, 1, CAST(GETDATE() AS date))
               AND DATA_FINAL >= CAST(GETDATE() AS date)))
),
contagem AS (
    SELECT PRODUTO, ID_TEMPLATE, PROCFIT_TIPO, COUNT(DISTINCT ID) AS QTD_IDS
    FROM origem
    GROUP BY PRODUTO, ID_TEMPLATE, PROCFIT_TIPO
),
alvo AS (
    SELECT TOP (3) PRODUTO, ID_TEMPLATE, PROCFIT_TIPO
    FROM contagem
    ORDER BY QTD_IDS DESC, PRODUTO
)
SELECT o.PRODUTO, o.ID_TEMPLATE, o.PROCFIT_TIPO, o.ID, o.CRIADO_EM, o.IMPRESSAO_ETIQUETA_PLACA, o.REGISTRO_CONTROLE,
       o.DATA_INICIAL, o.DATA_FINAL, o.PRECO_VENDA, o.PRECO_PROMOCAO, o.TOTAL_IMPRESSOES
FROM origem o
INNER JOIN alvo a ON a.PRODUTO = o.PRODUTO AND a.ID_TEMPLATE = o.ID_TEMPLATE AND a.PROCFIT_TIPO = o.PROCFIT_TIPO
ORDER BY o.PRODUTO, o.CRIADO_EM;
```
Mostra **por que** a mesma placa tem vários IDs: mesma promoção regravada (mesmo preço e datas) ou promoções diferentes.

### 12.3 [PBS_PROMOFARMA_DADOS] A tabela de controle agora, e o valor padrão do `CRIADO_EM`
```sql
WITH controle AS (
    SELECT ID, CRIADO_EM
    FROM ETIQUETA_PLACAS_RESULTADO_CONTROLE
)
SELECT COUNT(ID) AS LINHAS, MIN(CRIADO_EM) AS PRIMEIRA, MAX(CRIADO_EM) AS ULTIMA
FROM controle;
```
```sql
WITH padrao AS (
    SELECT c.name AS COLUNA, dc.definition AS VALOR_PADRAO
    FROM sys.columns c
    LEFT JOIN sys.default_constraints dc ON dc.object_id = c.default_object_id
    WHERE c.object_id = OBJECT_ID('dbo.ETIQUETA_PLACAS_RESULTADO_CONTROLE')
      AND c.name = 'CRIADO_EM'
)
SELECT COLUNA, VALOR_PADRAO
FROM padrao;
```

### 12.4 Servidor: o script que o timer chama e o log (precisa de sudo)
```bash
cat /usr/local/bin/recuperar-produtos.sh
```
```bash
sudo journalctl -u gerador-placas-recover.service --since "2026-12-16" --no-pager | grep -E "Started|Finished|Stopped|Fase|Gerando PDFs|Lojas encontradas|imagens|Enviando|rro|Killed|imeout|Main process|Deactivated|Consumed|Duração" | head -300
```
```bash
systemctl status gerador-placas-recover.service --no-pager | head -20
```

### 12.5 Perguntas para as pessoas
- **Quem alterou o job hoje às 09:08 e o que mudou?** E quem criou o passo 4 em 15/12?
- Hoje alguém rodou o comando **à mão** (`docker exec ... products:recover`)?
- As lojas reclamaram de placas repetidas em **que dias**? Só hoje ou desde antes de 15/12?

## 13. Conclusão do diagnóstico (16/12, ~12h)

### 13.1 A causa: etiquetas de gôndola não expiram, e cada mudança de preço vira uma linha nova
O 12.1 separou o que a execução das 08:45 imprimiu na loja 8 (7.093 linhas):

| tipo | situação | linhas |
|---|---|---|
| **Etiqueta de gôndola** (sem vigência) | primeira linha da placa | 4.665 |
| **Etiqueta de gôndola** | **mesma placa repetida no próprio lote** | **1.926** |
| Promoção que começa hoje | nova | 133 (+6 já impressas) |
| Promoção antiga | nova | 362 (+1 já impressa) |

**93% do volume é etiqueta de gôndola.** O 12.2 mostra o motivo, com a loja 8 como exemplo:

| produto | template | linhas na origem | preço de venda em cada linha, da mais antiga para a mais nova |
|---|---|---|---|
| 1029825 | 95 | 6 (01/10 → 04/12) | 26,90 → 20,00 → 20,00 → 25,48 → 26,90 → 26,90 |
| 1030335 | 95 | 7 (01/10 → 01/12) | 49,90 → 52,90 → 50,90 → 48,90 → 46,90 → 44,90 → 55,90 |
| 1033317 | 94 | 6 (14/11 → 16/12) | 228,40 → 228,90 → 229,40 → 229,90 → 230,40 → 230,40 |

- A procedure do passo 1 grava **uma linha nova a cada mudança de preço** (ou a cada reprocessamento: há linhas com o mesmo preço).
- Etiqueta de gôndola **não tem `DATA_INICIAL`/`DATA_FINAL`**. A regra de elegibilidade, a mesma no job e no comando, aceita gôndola **sempre**.
  Por isso **todas as linhas antigas continuam elegíveis para sempre**.
- O passo 4 (desde 15/12) e o comando só descartam o que já foi impresso **por aquele `ID`**. Toda linha antiga nunca impressa entra.
- O passo 4 não tem janela de data e o comando também não: o filtro de 30 dias olha o `CRIADO_EM` do **controle**, que é sempre "hoje" (`DEFAULT getdate()`).

**Consequência grave: o sistema está imprimindo etiquetas de gôndola com PREÇOS ANTIGOS.** A loja recebe, no mesmo lote,
a etiqueta do produto 1030335 a R$ 49,90, 52,90, 50,90, 48,90, 46,90, 44,90 **e** 55,90. Só a última é a válida.
O problema não é só papel desperdiçado: **preço divergente na gôndola** é um risco para a loja (o cliente tem direito ao menor preço exibido).

### 13.2 A tabela de controle foi recarregada inteira às 11:54
O 12.3 mostra **380.396 linhas**, todas com `CRIADO_EM` entre **11:54:14 e 12:01:06** de hoje. O job não rodou nesse horário
(o passo 4 rodou às 11:30:48 e às ~12:01). Então **alguém apagou e recarregou a tabela à mão por volta de 11:54**.
Isso explica o resultado vazio do 8.1. A conta bate: ~530 mil linhas antes (6.2), menos as ~155 mil impressas pela execução das 08:45, dá ~375 mil.

**A execução do timer das 12:00 lê essa tabela:** cerca de **4.300 linhas por loja, nas 86 lojas**, quase tudo gôndola com preço antigo.
No ritmo de hoje, são horas de execução. **No fim, ela notifica todas as lojas.**

### 13.3 Lentidão: resumo
1. **Volume artificial** (13.1): a loja 8 tinha ~500 linhas legítimas hoje e recebeu 7.093.
2. **Fase 1 (imagens)**: o cache é apagado a cada execução, e o timer roda 6×/dia baixando tudo de novo. Às 07:00 levou 1h22.
3. **Às 07:00** o comando disputa o banco com o passo 1 do job (13–29 min) e lê o controle antes da carga do dia (07:21).
4. A fase 2 relê o controle loja a loja: se ele cresce no meio da execução, as imagens novas são baixadas ali, uma loja por vez (loja 4: 1 hora).

### 13.4 O que a correção precisará fazer (para decidir depois, nada foi alterado)
- **Gôndola**: considerar só a **linha mais recente** de cada loja + produto + template e descartar as anteriores, no job e no comando.
- **Checagem "já impresso"** pela placa (loja + produto + template + preço), não só pelo `ID`.
- **Janela de data** no passo 4 pelo `CRIADO_EM` da **origem**.
- **Trava de execução única** no comando, inclusive contra `docker exec` manual.
- **Cache de imagens persistente** entre execuções, e o timer das 07:00 deslocado para depois da carga do job.

## 14. O script real do timer muda a leitura (16/12, ~12h15)

`/usr/local/bin/recuperar-produtos.sh` (fora do repositório) faz um laço `for loja in 1..110` e chama
`products:recover --loja=$loja --agrupar --paralelo=1` **uma vez por loja**. Consequências:
- **Cada loja é uma execução separada**: fases 1 e 2, cache de imagens (apagado no fim) e **notificação logo ao terminar a loja**.
  A notificação não espera as outras lojas. **Corrige 11.3, 11.4 e 13.2**: cada loja já recebe os PDFs assim que a vez dela termina.
- **Não há cache entre lojas nem paralelismo**: as otimizações do comando (duas fases, cache compartilhado, lojas em paralelo) ficam anuladas.
- **07:00**: as 110 lojas rodaram em ~1 s cada, com 0 imagens, porque o controle ainda tinha só linhas de ontem, já impressas. A carga do dia só entra às 07:21. **Essa execução é inútil.**
- **08:22–08:42**: não veio do timer (o das 07:00 acabou em minutos, e o próximo era às 08:45). **Foi uma execução manual.**
- **08:45**: loja 4 das 08:45 às 10:12 (download + PDF de 8.510 linhas), depois ~3,5 min por loja até a 34.
  A "parada" na loja 34 se explica pela tabela de controle ter sido **esvaziada à mão** por volta de 11:4x. As lojas 35–110 encontraram 0 linhas e terminaram em segundos.
- **11:54–12:01**: a tabela de controle foi recarregada à mão (380.396 linhas).
- **12:00**: o timer disparou e, às 12:12, estava na **loja 44**, lendo essa tabela recarregada.

## 15. Etapa 1: índices

O que já se sabe (4.4, que olhou só algumas colunas): `REQUISICOES_GERADOR_PLACAS` só tem a PK; em `REQUISICOES_GERADOR_PLACAS_PRODUTOS`
não há índice em `ETIQUETA_PLACAS_RESULTADO_ID` nem em `REQUISICOES_GERADOR_PLACAS`; na tabela de controle, nenhuma das colunas consultadas tem índice.
Faltam o inventário completo (todas as colunas, as PKs e as tabelas sem índice clusterizado) e a `ETIQUETA_PLACAS_RESULTADO`, que nunca foi verificada.

Quem consulta o quê, e por qual coluna:

| tabela | quem lê | filtro/junção |
|---|---|---|
| `ETIQUETA_PLACAS_RESULTADO` | job passo 4; comando (Promoclube, notificação) | `ID`; `LOJA`; `ID_TEMPLATE`; `PROCFIT_TIPO`; `DATA_INICIAL`/`DATA_FINAL` |
| `ETIQUETA_PLACAS_RESULTADO_CONTROLE` | job passo 4 (`DELETE` + junção); comando | `ID` (+`IMPRESSAO_ETIQUETA_PLACA`, `REGISTRO_CONTROLE`, `PRODUTO`); `LOJA`; `CRIADO_EM` |
| `PRODUTOS_PARAMETROS_EMPRESAS` | job passo 4 | `EMPRESA`, `PRODUTO` |
| `REQUISICOES_GERADOR_PLACAS_PRODUTOS` | job passo 4 (`NOT EXISTS`); comando ("já gerado?", notificação) | `ETIQUETA_PLACAS_RESULTADO_ID`; `REQUISICAO_GERADOR_PLACAS` |
| `REQUISICOES_GERADOR_PLACAS` | comando | `REQUISICAO_GERADOR_PLACAS`; `LOJA`; `DATA_REQUISICAO`; `DOWNLOAD_REALIZADO` |
| `REQUISICOES_GERADOR_PLACA_CAMINHOS` | comando, download | `REQUISICAO_GERADOR_PLACAS`; `CAMINHO` |

### 15.1 [rodar nos DOIS bancos] Inventário de índices, tamanho e uso
Precisa de SQL Server 2017 ou mais novo (`STRING_AGG`). Se der erro nessa função, me mande o resultado de `SELECT @@VERSION`.
```sql
WITH tabelas AS (
    SELECT object_id, name
    FROM sys.tables
    WHERE name IN ('ETIQUETA_PLACAS_RESULTADO', 'ETIQUETA_PLACAS_RESULTADO_CONTROLE', 'PRODUTOS_PARAMETROS_EMPRESAS',
                   'REQUISICOES_GERADOR_PLACAS', 'REQUISICOES_GERADOR_PLACAS_PRODUTOS',
                   'REQUISICOES_GERADOR_PLACA_CAMINHOS', 'LOG_IMPRESSOES_PLACAS')
),
indices AS (
    SELECT i.object_id, i.index_id, i.name AS INDICE, i.type_desc AS TIPO, i.is_primary_key, i.is_unique, i.is_disabled
    FROM sys.indexes i
    INNER JOIN tabelas t ON t.object_id = i.object_id
),
colunas AS (
    SELECT ic.object_id, ic.index_id,
           STRING_AGG(CASE WHEN ic.is_included_column = 0 THEN c.name END, ', ')
               WITHIN GROUP (ORDER BY ic.key_ordinal) AS CHAVE,
           STRING_AGG(CASE WHEN ic.is_included_column = 1 THEN c.name END, ', ') AS INCLUIDAS
    FROM sys.index_columns ic
    INNER JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
    INNER JOIN tabelas t ON t.object_id = ic.object_id
    GROUP BY ic.object_id, ic.index_id
),
tamanho AS (
    SELECT ps.object_id, ps.index_id, SUM(ps.row_count) AS LINHAS, SUM(ps.used_page_count) * 8 / 1024 AS MB
    FROM sys.dm_db_partition_stats ps
    INNER JOIN tabelas t ON t.object_id = ps.object_id
    GROUP BY ps.object_id, ps.index_id
),
uso AS (
    SELECT us.object_id, us.index_id, us.user_seeks, us.user_scans, us.user_lookups, us.user_updates,
           us.last_user_seek, us.last_user_scan
    FROM sys.dm_db_index_usage_stats us
    INNER JOIN tabelas t ON t.object_id = us.object_id
    WHERE us.database_id = DB_ID()
)
SELECT t.name AS TABELA, i.INDICE, i.TIPO, i.is_primary_key, i.is_unique, i.is_disabled,
       c.CHAVE, c.INCLUIDAS, s.LINHAS, s.MB,
       u.user_seeks, u.user_scans, u.user_lookups, u.user_updates, u.last_user_seek, u.last_user_scan
FROM tabelas t
INNER JOIN indices i ON i.object_id = t.object_id
LEFT JOIN colunas c ON c.object_id = i.object_id AND c.index_id = i.index_id
LEFT JOIN tamanho s ON s.object_id = i.object_id AND s.index_id = i.index_id
LEFT JOIN uso u ON u.object_id = i.object_id AND u.index_id = i.index_id
ORDER BY t.name, i.index_id;
```
Como ler:
- `TIPO = HEAP` → a tabela **não tem índice clusterizado** (as linhas ficam soltas, sem ordem).
- `user_scans` alto e `user_seeks` baixo → a tabela é lida inteira a cada consulta.
- Os contadores de uso **zeram quando o SQL Server reinicia**: vale como retrato desde o último restart.

### 15.2 [rodar nos DOIS bancos] Índices que o próprio SQL Server sente falta
```sql
WITH faltando AS (
    SELECT d.statement AS TABELA, d.equality_columns, d.inequality_columns, d.included_columns,
           s.user_seeks, s.user_scans, s.avg_total_user_cost, s.avg_user_impact, s.last_user_seek
    FROM sys.dm_db_missing_index_details d
    INNER JOIN sys.dm_db_missing_index_groups g ON g.index_handle = d.index_handle
    INNER JOIN sys.dm_db_missing_index_group_stats s ON s.group_handle = g.index_group_handle
    WHERE d.database_id = DB_ID()
      AND (d.statement LIKE '%ETIQUETA_PLACAS%'
        OR d.statement LIKE '%REQUISICOES_GERADOR%'
        OR d.statement LIKE '%PRODUTOS_PARAMETROS_EMPRESAS%')
)
SELECT TABELA, equality_columns, inequality_columns, included_columns,
       user_seeks, user_scans, avg_total_user_cost, avg_user_impact, last_user_seek,
       (user_seeks + user_scans) * avg_total_user_cost * avg_user_impact AS PESO
FROM faltando
ORDER BY PESO DESC;
```
São sugestões do otimizador, não ordens: a decisão de criar índice sai do cruzamento com o 15.1.

## 16. Etapa 2: o job (depois da etapa 1)

### 16.1 O que já dá para ver
| ponto | observação |
|---|---|
| Agenda | a cada 30 min, das 07:00 às 23:59 (34 execuções por dia), todos os dias |
| Passo 1 | às 07:00 leva **13–29 min**; no resto do dia, 7 s–2 min |
| Passo 2 | **comentado**: roda e não faz nada |
| Passo 3 | às 07:00 leva 3,5–7 min; no resto do dia, 7 s–2 min |
| Passo 4 | 1 s–2 min. Criado em 15/12; alterado hoje às 09:08 |
| Fluxo | passos 1–3 seguem para o próximo; qualquer falha encerra o job **sem rodar o passo 4** |
| Choque com o timer | o timer do comando dispara às 07:00, **no mesmo minuto** do passo 1 mais pesado, e antes do passo 4 (~07:21–07:30). A execução das 07:00 sempre encontra 0 linhas |
| Choque durante o dia | o comando roda loja por loja por horas; o passo 4 recarrega o controle a cada 30 min no meio da execução, então as lojas do começo e do fim leem retratos diferentes |

No SQL do passo 4:
- **Sem janela de data** na origem: entra tudo o que é vigente e nunca foi impresso, desde o início da tabela (seção 11).
- **Gôndola sem "última linha"**: entram todas as versões de preço do produto (seção 13).
- **`LEFT JOIN PRODUTOS_PARAMETROS_EMPRESAS G` não é usado** em nenhum lugar (nem no `SELECT`, nem no `WHERE`).
  Se essa tabela tiver mais de uma linha para a mesma `EMPRESA` + `PRODUTO`, o `JOIN` **multiplica** a linha da origem
  e o mesmo `ID` entra 2, 3, 4 vezes no controle. Isso bate com o "1 ID repetido 2–4 vezes por loja" do 4.1. **A verificar no 16.2.**
- `CAST(DATA_INICIAL AS DATE)` e `CAST(DATA_FINAL AS DATE)` impedem índice nessas colunas (e elas já são `date`, o `CAST` é desnecessário).
- `WITH (NOLOCK)` na origem enquanto os passos 1 e 3 podem estar gravando: leitura suja possível, com linhas pela metade ou contadas duas vezes.
- O `DELETE` usa `CAST(CRIADO_EM AS DATE) <> hoje`, que varre a tabela inteira a cada 30 min.

### 16.2 [PBS_PROMOFARMA_DADOS] O `JOIN` sem uso multiplica linhas?
```sql
WITH repetidos AS (
    SELECT EMPRESA, PRODUTO, COUNT(*) AS QTD
    FROM PRODUTOS_PARAMETROS_EMPRESAS
    GROUP BY EMPRESA, PRODUTO
    HAVING COUNT(*) > 1
)
SELECT COUNT(*) AS PARES_REPETIDOS, MAX(QTD) AS MAX_REPETICOES
FROM repetidos;
```

### 16.3 [msdb] Duração de cada passo por horário, últimos 7 dias
```sql
WITH job AS (
    SELECT job_id
    FROM msdb.dbo.sysjobs
    WHERE name = 'PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS'
),
historico AS (
    SELECT h.step_id, h.step_name, h.run_time / 10000 AS HORA, h.run_status,
           (h.run_duration / 10000) * 3600 + (h.run_duration / 100 % 100) * 60 + h.run_duration % 100 AS SEGUNDOS
    FROM msdb.dbo.sysjobhistory h
    INNER JOIN job j ON j.job_id = h.job_id
    WHERE h.step_id > 0
      AND h.run_date >= CONVERT(int, CONVERT(char(8), DATEADD(DAY, -7, GETDATE()), 112))
)
SELECT HORA, step_id, step_name,
       COUNT(*) AS EXECUCOES,
       SUM(CASE WHEN run_status <> 1 THEN 1 ELSE 0 END) AS FALHAS,
       AVG(SEGUNDOS) AS MEDIA_S,
       MAX(SEGUNDOS) AS MAX_S
FROM historico
GROUP BY HORA, step_id, step_name
ORDER BY HORA, step_id;
```

### 16.4 [PBS_PROMOFARMA_DADOS] O código das duas procedures do job
Textos longos: use *Results to Text* (Ctrl+T) ou, no Object Explorer, botão direito na procedure → *Script Procedure as → CREATE To → New Query Window*.
```sql
WITH procs AS (
    SELECT name, create_date, modify_date, OBJECT_DEFINITION(object_id) AS DEFINICAO
    FROM sys.procedures
    WHERE name IN ('GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS',
                   'PROC_TABELA_RESULTADO_NOTIFICACAO_PLACAS_INTRANET')
)
SELECT name, create_date, modify_date, DEFINICAO
FROM procs;
```
É no passo 1 (`GERACAO_AUTOMATICA_...`) que nasce a linha nova a cada mudança de preço. Para corrigir a duplicação na origem, é preciso ler essa procedure.

## 17. Resultado da etapa 1 (índices)

### 17.1 O que existe
| tabela | linhas | MB | índices | leituras desde o restart |
|---|---|---|---|---|
| `REQUISICOES_GERADOR_PLACAS_PRODUTOS` | 218.877 | 19 | só a PK (`REQUISICAO_GERADOR_PLACAS_IMAGEM`) | **0 seeks, 31.542 varreduras completas** |
| `REQUISICOES_GERADOR_PLACAS` | 10.047 | 2 | só a PK | 34.522 seeks, 11.113 varreduras |
| `REQUISICOES_GERADOR_PLACA_CAMINHOS` | 10.564 | 1 | só a PK | **0 seeks, 7.845 varreduras** |
| `LOG_IMPRESSOES_PLACAS` | 10.625 | 600 | só a PK | quase não é lida (só escrita) |
| `ETIQUETA_PLACAS_RESULTADO` | 793.624 | 367 | só a PK (`ID`) | 15.829 seeks, **31.546 varreduras** |
| `ETIQUETA_PLACAS_RESULTADO_CONTROLE` | **0** (às ~12:15) | **358** | só a PK (`ID_CONTROLE`) | **0 seeks, 13.727 varreduras** |
| `PRODUTOS_PARAMETROS_EMPRESAS` (ERP) | 10,4 milhões | 2.197 | PK + 33 não clusterizados | é a tabela do ERP, fora do escopo |

### 17.2 O que isso significa
- **Nenhuma das tabelas do gerador tem índice além da chave primária.** Toda busca por outra coluna lê a tabela inteira:
  - `_PRODUTOS` por `ETIQUETA_PLACAS_RESULTADO_ID` (job passo 4 a cada 30 min, "já gerado?" do comando a cada loja) e por `REQUISICAO_GERADOR_PLACAS` (notificação, reimpressão);
  - `CAMINHOS` por `REQUISICAO_GERADOR_PLACAS` (notificação) e por `CAMINHO` (cada download marca o PDF como baixado);
  - `ETIQUETA_PLACAS_RESULTADO` (367 MB) pela regra de elegibilidade, a cada 30 min no passo 4.
- **Mas isso não explica a lentidão de hoje.** As tabelas do gerador são pequenas (19 MB, 2 MB, 1 MB) e o passo 4 inteiro leva de 1 s a 2 min.
  O tempo do comando está no volume de etiquetas (seções 13 e 14). Os índices são **higiene e escala**: o `_PRODUTOS` cresce ~7 mil linhas por dia normal e ganhou ~150 mil só hoje.
- **A tabela de controle está com 0 linhas e 358 MB alocados** às ~12:15: foi esvaziada de novo (provavelmente pelo dev).
  O espaço de um `DELETE` não volta sozinho, e cada varredura passa pelas páginas vazias.
- **Hipótese 16.2 descartada**: `PRODUTOS_PARAMETROS_EMPRESAS` tem índice **único** em (`PRODUTO`, `EMPRESA`), então o `LEFT JOIN G` do passo 4 **não multiplica linhas**.
  Ele continua inútil (não é usado), mas só custa uma busca por linha. **Não precisa rodar o 16.2.**
  A origem dos poucos IDs repetidos no controle fica em aberto. As recargas manuais e o `NOLOCK` são candidatos.
- Na tabela do ERP há índices **duplicados** (`IX_..._001` e `UQ_...` com a mesma chave `PRODUTO, EMPRESA`; `IX_..._03` e `IX_..._10` com a mesma chave `PRODUTO`).
  Cada duplicata custa em toda gravação. **Não é deste projeto**, mas vale avisar o DBA ou o responsável pelo ERP.

### 17.3 Achado novo no código: junção suspeita na reimpressão
`app/Http/Controllers/Concerns/RecoversPdfData.php` (rotas `recoverPdf`, `recoverPdfTemplate`, `recoverFamilias`) liga
`ETIQUETA_PLACAS_RESULTADO.IMPRESSAO_ETIQUETA_PLACA` com `REQUISICOES_GERADOR_PLACAS_PRODUTOS.ETIQUETA_PLACAS_RESULTADO_ID`.
Em todo o resto do sistema essa coluna é ligada a `ETIQUETA_PLACAS_RESULTADO.ID`.
O 12.2 mostra que `IMPRESSAO_ETIQUETA_PLACA` é um número de **lote** (ex.: 635121, o mesmo para vários produtos) e que as faixas de valores dos dois campos se sobrepõem.
A junção pode estar casando produtos que não têm nada a ver e **repetindo linhas na reimpressão**.
O commit `57ccb2d` ("FIX: JOIN INCORRETO", 17/08) corrigiu exatamente isso em **outra** junção do mesmo arquivo, mas não nesta.
Além disso, não existe índice em `IMPRESSAO_ETIQUETA_PLACA`, então cada chamada varre os 367 MB. **A confirmar com o dev.**

### 17.4 Proposta de índices: NÃO executar agora
Só para as tabelas do gerador no `promofarma_api`, que são pequenas (criação em segundos). As da origem
(`ETIQUETA_PLACAS_RESULTADO` e controle) **ficam para depois da correção da lógica**, porque o índice certo depende de como a regra
"última linha por placa" e a janela de data forem escritas.

Antes de criar, confira o tipo de `CAMINHO`: se for `varchar(max)`/`nvarchar(max)`, ele não pode ser chave de índice.
```sql
WITH colunas AS (
    SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_NAME IN ('REQUISICOES_GERADOR_PLACA_CAMINHOS', 'REQUISICOES_GERADOR_PLACAS')
      AND COLUMN_NAME IN ('CAMINHO', 'PATH_PDF', 'ORIGEM_IMPRESSAO', 'DOWNLOAD_REALIZADO')
)
SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH
FROM colunas;
```

Script proposto (rodar fora do horário do job, entre 00:00 e 06:50, com o "pode" de quem responde pelo banco):
```sql
USE promofarma_api;

-- "já gerado?" do comando e NOT EXISTS do job (passo 4)
CREATE NONCLUSTERED INDEX IX_RGPP_ETIQUETA_RESULTADO_ID
    ON dbo.REQUISICOES_GERADOR_PLACAS_PRODUTOS (ETIQUETA_PLACAS_RESULTADO_ID)
    INCLUDE (REQUISICAO_GERADOR_PLACAS);

-- produtos de uma requisição (notificação, reimpressão)
CREATE NONCLUSTERED INDEX IX_RGPP_REQUISICAO
    ON dbo.REQUISICOES_GERADOR_PLACAS_PRODUTOS (REQUISICAO_GERADOR_PLACAS)
    INCLUDE (ETIQUETA_PLACAS_RESULTADO_ID, PRODUTO, FAMILIA);

-- requisições por loja e data (pendentes de download, consultas por loja)
CREATE NONCLUSTERED INDEX IX_RGP_LOJA_DATA
    ON dbo.REQUISICOES_GERADOR_PLACAS (LOJA, DATA_REQUISICAO)
    INCLUDE (ORIGEM_IMPRESSAO, TEMPLATE_ID, DOWNLOAD_REALIZADO);

-- caminhos de uma requisição (notificação)
CREATE NONCLUSTERED INDEX IX_RGPC_REQUISICAO
    ON dbo.REQUISICOES_GERADOR_PLACA_CAMINHOS (REQUISICAO_GERADOR_PLACAS)
    INCLUDE (CAMINHO);

-- download marca o PDF como baixado pelo nome do arquivo
-- (só se CAMINHO NÃO for (max); se for, pular este)
CREATE NONCLUSTERED INDEX IX_RGPC_CAMINHO
    ON dbo.REQUISICOES_GERADOR_PLACA_CAMINHOS (CAMINHO);
```

Validação (antes e depois):
- rodar o **6.4** com `SET STATISTICS IO ON` antes e depois: as leituras lógicas de `REQUISICOES_GERADOR_PLACAS_PRODUTOS` devem cair de "a tabela inteira" para poucas dezenas de páginas, e o plano deve trocar *Clustered Index Scan* por *Index Seek*;
- rodar o **15.1** de novo alguns dias depois: os novos índices devem ter `user_seeks` > 0. Índice com `user_seeks = 0` após uma semana não está servindo e pode ser revisto.

Reverter, se precisar (com autorização):
```sql
USE promofarma_api;
DROP INDEX IX_RGPP_ETIQUETA_RESULTADO_ID ON dbo.REQUISICOES_GERADOR_PLACAS_PRODUTOS;
DROP INDEX IX_RGPP_REQUISICAO ON dbo.REQUISICOES_GERADOR_PLACAS_PRODUTOS;
DROP INDEX IX_RGP_LOJA_DATA ON dbo.REQUISICOES_GERADOR_PLACAS;
DROP INDEX IX_RGPC_REQUISICAO ON dbo.REQUISICOES_GERADOR_PLACA_CAMINHOS;
DROP INDEX IX_RGPC_CAMINHO ON dbo.REQUISICOES_GERADOR_PLACA_CAMINHOS;
```

## 18. Etapa 2: o job, passo a passo

### 18.1 Tempo de cada passo por horário (últimos 7 dias, 0 falhas)
| horário | passo 1 (média / máx) | passo 3 (média / máx) | passo 4 (média / máx) |
|---|---|---|---|
| 07h | **180 s / 1.054 s** | **99 s / 262 s** | 5 s / 8 s |
| 08h–23h | 11–23 s / até 94 s | 10–35 s / até 90 s | 2–36 s / até 78 s |

- O peso do dia está todo **na primeira execução, às 07:00**: o passo 1 chega a 17 min e o passo 3 a 4 min. No resto do dia, cada ciclo leva de 30 s a 2 min.
- O passo 2 roda 34 vezes por dia e não faz nada (comentado).
- O passo 4 só tem 2 dias de histórico (criado em 15/12).

### 18.2 Como as linhas nascem (passo 1: `GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS`, alterada em 01/12/2026)
Para **etiquetas de gôndola**:
1. Coloca em `REGISTROS_PROMOCOES_AGRUPAMENTO_ETIQUETAS` cada produto de encarte cuja **troca de preço é de hoje**
   (`ULTIMA_ALTERACAO_PRECO = @MOVIMENTO` e `PRECO_VENDA_ANTIGO <> PRECO_VENDA`), com valor base e estoque no CD.
   Não repete a mesma combinação de encarte + loja + produto + `VALIDADE_DE` do encarte.
2. Para as linhas com `ETIQUETA_GERADA = 'N'` e `MOVIMENTO = hoje`, cria **um lote por loja** (`IMPRESSAO_ETIQUETAS_LOJAS`)
   com o preço **atual** e marca as linhas como geradas.

Depois, o passo 3 (`PROC_TABELA_RESULTADO_NOTIFICACAO_PLACAS_INTRANET`) pega cada lote de hoje que ainda não está na `ETIQUETA_PLACAS_RESULTADO`
e chama a procedure de resultado do tipo (`PROC_RRESULTADOS_ETIQUETAS_GONDULAS`, `PROC_RESULTADOS_PLACAS_PROMOCIONAIS`, etc.).
Essa procedure grava uma linha por produto, com `IMPRESSAO_ETIQUETA_PLACA` = **número do lote**.

**Conclusão: cada troca de preço gera, legitimamente, uma linha nova na origem.** Até aqui não há erro: o produto mudou de preço e precisa de etiqueta nova.
**O erro está depois:** a etiqueta de gôndola não tem vigência. Quando o preço muda de novo, a linha antiga **não é encerrada nem marcada como substituída**,
e tanto o passo 4 quanto o comando continuam tratando-a como pendente se ela nunca foi impressa por aquele `ID`.
Por isso a loja recebe hoje a etiqueta de 01/10 a R$ 49,90 junto com a de 01/12 a R$ 55,90.

Isso também confirma o 17.3: `IMPRESSAO_ETIQUETA_PLACA` é o **número do lote** e não o ID da linha.
A junção em `RecoversPdfData.php` está errada (casa um ID de linha com um número de lote).

### 18.3 Outros pontos nas procedures
- No passo 1, as linhas entram com `MOVIMENTO = VALIDADE_DE` do encarte, mas a etapa 2 só gera o lote para `MOVIMENTO = hoje`.
  Linha de encarte com `VALIDADE_DE` no passado **nunca** vira etiqueta; com `VALIDADE_DE` no futuro, vira etiqueta nesse dia, com o preço daquele dia. **Comportamento a confirmar com o negócio.**
- No passo 1, o lote grava `REG_MASTER_ORIGEM = SCOPE_IDENTITY()` **antes** do `INSERT`, ou seja, o ID do insert anterior da sessão. Parece engano, mas é inofensivo para este problema.
- O envio de e-mail da procedure está desligado desde 01/12/2026 15:00: "a notificação para a loja será realizada através da rotina do Viktor na intranet".
  **A notificação agora depende só do comando.** Se ele notifica errado, ninguém mais corrige.
- O passo 3 roda um `EXEC` por lote dentro de um laço. O código das procedures de resultado (`PROC_RRESULTADOS_ETIQUETAS_GONDULAS` e outras) ainda não foi visto.
- Uso intenso de `WITH (NOLOCK)` em tabelas que estão sendo gravadas no mesmo ciclo.

### 18.4 Agenda: o que não conversa
| | quando | o que faz |
|---|---|---|
| Job (passos 1–4) | a cada 30 min, 07:00–23:59 | cria lotes de hoje → linhas na origem → **apaga e recarrega** o controle |
| Timer do comando | 07:00, 08:45, 12:00, 15:00, 18:00, 22:00 | 110 execuções seguidas (uma por loja); cada loja lê o controle **na hora em que chega a vez dela** |

- **07:00**: o comando começa junto com o ciclo mais pesado do job e lê o controle ainda com as linhas de ontem. **Sempre sai vazio.**
- **No resto do dia**: uma passada de 110 lojas pode levar horas e atravessa várias recargas do controle.
  O passo 4 faz `DELETE` + `INSERT` **sem transação**: uma loja que lê nesse intervalo pode ver a tabela pela metade.
- O passo 4 roda 34 vezes por dia, mas só 6 delas antecedem um disparo do comando.
- **Hoje houve recargas manuais** (11:4x, 11:54) **e uma execução manual** (08:22), além do timer.

### 18.5 O que a revisão do job deveria decidir (proposta, nada alterado)
1. **Passo 4, regra:** para gôndola, considerar **só a linha mais recente** de cada loja + produto + template.
   Para tudo, aplicar uma **janela de data** pela origem (`E.CRIADO_EM`) e trocar o `CAST` nas datas por comparação direta (as colunas já são `date`).
2. **Passo 4, consistência:** `DELETE` + `INSERT` numa transação, ou carregar numa tabela de apoio e trocar de uma vez, para o comando nunca ler pela metade.
   Remover o `LEFT JOIN PRODUTOS_PARAMETROS_EMPRESAS G`, que não é usado.
3. **Passo 2:** remover, ou desativar o passo, em vez de rodar um comentário 34 vezes por dia.
4. **Horários:** tirar o disparo das 07:00 do comando, ou levá-lo para depois do primeiro ciclo completo do job (~07:30–07:45).
   Alinhar os demais disparos para **depois** de um ciclo do job terminar (ex.: :10 ou :40), nunca em cima de :00/:30.
5. **Origem:** decidir com o negócio se uma linha de gôndola antiga deve ser **encerrada** quando o preço muda de novo (ex.: preencher uma data de fim ou um status).
   Assim, qualquer consumidor (job, comando, reimpressão) deixa de enxergá-la, sem cada um reimplementar a regra.

### 18.6 Ajuste na proposta de índices (17.4)
`CAMINHO` é `nvarchar(255)`, então pode ser chave de índice: o `IX_RGPC_CAMINHO` vale.
`PATH_PDF` é `varchar(max)` e não entra em nenhum índice proposto.
