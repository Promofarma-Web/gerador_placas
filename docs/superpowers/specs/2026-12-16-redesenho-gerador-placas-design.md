# Redesenho do gerador de placas: fila por lote com liberação por loja

**Data:** 16/12/2026 · **Status:** rascunho para aprovação · **Caminho escolhido:** A (fila por lote)
**Base:** diagnóstico em `docs/diagnostico-duplicacao-e-lentidao.md` e `docs/diagnostico-gerador-placas.html`;
contratos do PriceHub obtidos com a sessão "Dúvida sobre contratos" em 16/12/2026.

---

## 1. Intenção

O gerador tem uma tarefa: **quando o ERP cria etiquetas e placas para uma loja, gerar os PDFs e avisar a loja uma única vez, com o preço vigente**.
Hoje ele adivinha quando isso aconteceu: o job a cada 30 min, uma tabela de controle apagada e recarregada, e um timer que percorre as 110 lojas 6 vezes por dia.
Essa adivinhação produz três sintomas:
- etiqueta de gôndola repetida e com preço antigo, porque o controle é feito por ID e não por placa;
- execuções de horas, porque o volume é artificial, o trabalho é sequencial e o cache é jogado fora;
- execuções vazias ou pela metade, porque os três relógios não conversam.

O redesenho troca a adivinhação por um fluxo explícito:

```
ERP cria o lote ──► o job publica "lote pronto" ──► o gerador prepara (imagens) ──► na hora de liberação da loja:
                                                                                     monta os PDFs consolidados e notifica 1 vez
```

**Quem usa:** as 110 lojas, pela notificação da intranet ("Precificação - Loja N", com links por tipo de folha); o Pricing e o Comercial, pelo PriceHub.

## 2. Objetivos, não-objetivos e anti-objetivos

**Objetivos**
1. Cada loja recebe **uma notificação** na hora de liberação, por padrão às 07:00, com tudo o que nasceu na noite. Depois disso, recebe no máximo uma notificação por ciclo do job, só com o que é novo.
2. **Etiqueta de gôndola sai uma vez por produto, com o preço vigente.** Versões intermediárias da noite são descartadas. Se o preço voltou ao último impresso, não sai nada.
3. **Um lote do ERP é processado uma vez.** Repetir um passo não gera PDF nem notificação em dobro (idempotência).
4. A notificação da manhã sai até **07:15** num dia normal, com as 110 lojas.
5. O horário de liberação é **configurável por loja** (lojas 24 h), sem deploy. Todas começam em 07:00.
6. **Nada quebra para o PriceHub:** as tabelas `REQUISICOES_GERADOR_PLACAS*`, o padrão `print-*.pdf` e as rotas `/download` e `/visualizar` continuam como estão.
7. Dá para responder em segundos, por SQL ou comando, "qual a situação do lote X / da loja Y hoje".

**Não-objetivos (ficam para depois)**
- PriceHub exibir placas de encarte e etiquetas arquivo a arquivo, e placa sob demanda.
- Autenticação nas rotas `api/*`, `/download` e `/visualizar`.
- Mudar o conteúdo ou o layout dos templates e dos PDFs.
- Mudar como o ERP decide o que vira etiqueta, salvo a correção pontual da seção 6.1.
- Etiquetas de PV (`PROCFIT_TIPO = PRODUTOS_PV`), que hoje já ficam fora.
- Corrigir a junção da reimpressão em `RecoversPdfData.php`. É correção separada (item do diagnóstico), mas deve sair antes ou junto.

**Anti-objetivos (se acontecer, falhou, mesmo funcionando)**
- A loja recebe uma etiqueta de gôndola com preço que não é o vigente na hora da notificação.
- A loja recebe duas notificações com os mesmos PDFs.
- Um clique do PriceHub ou de qualquer conferência marca `DOWNLOAD_REALIZADO`. Conferência usa só `/visualizar` (PR #45); o `/download` continua marcando, porque é o link da loja.
- Um lote some sem rastro: toda linha publicada termina com um status final visível.

## 3. Restrições

- **Banco:** SQL Server, dois bancos na mesma instância (`PBS_PROMOFARMA_DADOS` é o ERP; `promofarma_api` é o do gerador). Consultas entre os dois bancos funcionam.
  Todo SQL de produção (DDL, job, procedure) é **entregue como script** para o Lucas rodar no SSMS, com validação de antes e depois. Os agentes não executam SQL em banco real.
- **ERP:** as procedures `GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS` e `PROC_TABELA_RESULTADO_NOTIFICACAO_PLACAS_INTRANET` são do Marcos.
  Alterá-las está autorizado pelo Lucas, mas cada alteração fica **mínima**, comentada com data e motivo, e combinada com o Marcos.
- **Janela de preços do ERP** (pela sessão do PriceHub; horários ainda não conferidos no `msdb`):
  - 22:00 às 07:00: "Processamento Madrugada", a cada 10 min, pode alterar preço;
  - 00:01: viradas do PromoClube e do convênio;
  - 00:30: retorno de promoções;
  - 01:00 (~35 min): "Precificação Processamento";
  - o regular do PriceHub tem piso de D+1;
  - **durante o dia** ainda entram precificação manual, encarte e o retorno de promoção rodado à mão.
- **API de templates** (`templates-promocionais`): uma chamada por etiqueta distinta. É a etapa cara do processo, e o limite de concorrência que ela aguenta não foi medido.
- **Infra:** um servidor (`srv-ubuntu`, 12 CPUs, 23 GB, swap quase cheia), Docker Compose. O PHP 8.3 usa os drivers `sqlsrv` da imagem `.docker/Dockerfile`.
- **Contrato PriceHub** (script 122, job "PRICING - Carga Placas por Loja (15min)"), que lê pelo servidor vinculado:
  - `REQUISICOES_GERADOR_PLACAS`, `_PRODUTOS` (inclusive `ETIQUETA_PLACAS_RESULTADO_ID`) e `ETIQUETA_PLACAS_RESULTADO` dos últimos 10 dias;
  - `ARQUIVO_PDF` (só o nome), `DOWNLOAD_REALIZADO` e `MOVIMENTO`;
  - a ligação com a promoção pelo `REGISTRO_CONTROLE`;
  - o nome do arquivo precisa casar com `\Aprint-[0-9A-Za-z_-]+\.pdf\Z`.
  Mudança nessa forma exige aviso prévio ao PriceHub.

## 4. Abordagens consideradas

| | Como funciona | Troca | Decisão |
|---|---|---|---|
| **A. Fila por lote + liberação por loja** | O job publica cada lote criado numa tabela de fila. Workers preparam as imagens assim que o lote chega. Na hora de liberação, monta os PDFs consolidados e notifica. | Uma tabela e um passo de job novos, workers sempre ativos. Em troca: idempotente por lote, paralelo, rastreável, aguenta troca de preço de madrugada. | **Escolhida** pelo Lucas em 16/12 |
| B. Duas rodadas por agenda (madrugada e de hora em hora) | Execução às ~02:30 e de hora em hora, controle por lote numa tabela do gerador. | Sem worker. Mas a rodada da madrugada pega preço intermediário (a madrugada vai até 07:00) e acaba tendo de rodar às 07:00 com pressa. Mudança no meio do dia demora até 1 h. | Descartada |
| C. Manter a arquitetura e corrigir (janela no passo 4, dedupe no comando) | Mantém a tabela de controle, o timer e o comando. | Os três relógios continuam. Corrige o sintoma, não a causa. | Descartada pelo Lucas |

## 5. Visão geral

```
PBS_PROMOFARMA_DADOS (ERP)                         promofarma_api (gerador)                       Laravel (containers)
────────────────────────────                       ────────────────────────                       ─────────────────────
Job etiquetas, a cada 10 min, 24 h
  passo 1  GERACAO_AUTOMATICA_...       (lotes)
  passo 2  PROC_TABELA_RESULTADO_...    (linhas em ETIQUETA_PLACAS_RESULTADO)
  passo 3  NOVO: publicar lotes   ───────────────►  GERADOR_CICLOS   (1 linha por ciclo)
                                                    GERADOR_LOTES    (1 linha por lote×loja)
                                                                              ▲   │
                                                                              │   ▼
                                                                    scheduler (a cada minuto)
                                                                     ├─ PrepararLote (fila "preparar")
                                                                     │    lê as linhas do lote, aquece o cache de imagens
                                                                     └─ LiberarLoja (fila "liberar")
                                                                          consolida, gera PDFs, grava REQUISICOES_*,
                                                                          notifica a loja, fecha os lotes
                                                    GERADOR_NOTIFICACOES (1 por loja × liberação)
                                                    GERADOR_LOJAS        (hora de liberação)
                                                    REQUISICOES_GERADOR_PLACAS*  (como hoje: compatível com o PriceHub)
```

**O que sai:**
- o `products:recover` como rotina agendada;
- o `gerador-placas-recover.timer` e `/usr/local/bin/recuperar-produtos.sh`;
- o antigo passo 2 do job (`USP_EMAIL_PLACAS_NAO_GERADAS` comentado);
- o antigo passo 4 "Registro controle diario";
- a tabela `ETIQUETA_PLACAS_RESULTADO_CONTROLE`, que deixa de ser usada. Apagar a tabela é decisão à parte, depois da estabilização, e só com o ok do Lucas.

**O que fica:** os templates, a geração de imagem e de PDF (`GenerateImage`, `BatchLabelGenerator`, `PaperFactory`), o `RequestLogger`, a view `notification-content`, o `NotificationSender`, as rotas `/download`, `/img/*.pdf` e `/visualizar` e as rotas `api/*`.

## 6. Lado do ERP (`PBS_PROMOFARMA_DADOS`)

### 6.1 Passo 1: deixar a segunda troca de preço da noite virar etiqueta
**Problema que o novo horário cria.** Hoje o passo 1 só roda a partir das 07:00, depois de todas as trocas da madrugada. Ao rodar durante a noite, ele cria o lote de gôndola com o preço daquele momento.
Se o mesmo produto do mesmo encarte mudar de preço de novo às 05:00, o `LEFT JOIN REGISTROS_PROMOCOES_AGRUPAMENTO_ETIQUETAS E ... WHERE E.REG_MASTER_ORIGEM IS NULL`
**bloqueia a segunda inserção**: a chave é encarte + loja + produto + `MOVIMENTO`, sem o preço. Nenhuma linha nova nasce e a loja ficaria com o preço das 01:40.

**Mudança:** incluir o preço na condição de existência do bloco de inserção (`AND E.PRECO_VENDA = A.PRECO_VENDA` no `LEFT JOIN E`).
Assim, uma nova troca gera uma nova linha de agrupamento, um novo lote e uma nova linha de resultado. A consolidação (8.3) fica só com a última.
- Script entregue como `ALTER PROCEDURE` com a definição atual inteira, a linha alterada comentada com data e motivo, e o script de volta (a definição original salva antes).
- Validação: rodar a procedure duas vezes seguidas sem troca de preço não insere nada na segunda vez. Com troca de preço de um produto num encarte de teste, insere exatamente uma linha nova.
- **Decisão D1 (Lucas/Marcos):** ver a seção 13. Se não for aceita, o passo 1 só pode rodar a partir das 07:00 (seção 6.3, alternativa).
- **Premissa a confirmar com o Marcos:** o bloqueio vale para o **mesmo encarte e a mesma `VALIDADE_DE`**. As várias linhas por produto vistas no diagnóstico (12.2) vêm de trocas de preço em dias ou encartes diferentes, então não contradizem a premissa, mas ela precisa ser confirmada antes da mudança.

### 6.2 Novo passo 3 do job: publicar os lotes
Passo **set-based**, sem laço, logo depois do `PROC_TABELA_RESULTADO_NOTIFICACAO_PLACAS_INTRANET`. Ele não altera nenhuma procedure existente.
1. Insere um ciclo em `promofarma_api.dbo.GERADOR_CICLOS` (início).
2. Insere em `promofarma_api.dbo.GERADOR_LOTES` cada par distinto (`IMPRESSAO_ETIQUETA_PLACA`, `LOJA`, origem) da `ETIQUETA_PLACAS_RESULTADO`:
   - com `CRIADO_EM` desde o início do dia anterior;
   - com `PROCFIT_TIPO` diferente de PV;
   - que ainda não esteja em `GERADOR_LOTES` (`NOT EXISTS` pela chave única).
   A chave inclui a **origem** (placa, PromoClube, gôndola), porque `IMPRESSAO_ETIQUETA_PLACA` vem de sequências diferentes conforme a procedure de resultado.
3. Fecha o ciclo (`FIM = SYSDATETIME()`, quantidade de lotes publicados).

Tudo numa transação. O script segue o padrão da casa: CTE, sem `SELECT *`, filtro sargável em `CRIADO_EM` e nenhuma subconsulta dentro de agregação.
Índice de apoio na origem: `ETIQUETA_PLACAS_RESULTADO (CRIADO_EM) INCLUDE (IMPRESSAO_ETIQUETA_PLACA, LOJA, PROCFIT_TIPO)`. Sem ele, o passo lê os 367 MB a cada 10 min.
**A confirmar antes de escrever o script:**
- o nome exato e o tipo das colunas de data, origem e loja na `ETIQUETA_PLACAS_RESULTADO`;
- se a procedure de resultado grava as linhas de um lote numa transação só. Se não gravar, o passo 3, por rodar depois dela no mesmo job, já garante que o lote está completo.

### 6.3 Agenda do job
- **Hoje:** a cada 30 min, das 07:00 às 23:59.
- **Novo:** a cada 10 min, 24 h por dia.
  - Com D1 aceita: rodar a noite toda espalha o trabalho pesado das 07:00 (hoje até 17 min no passo 1) e deixa os lotes da noite prontos antes da liberação.
  - Sem D1: a cada 10 min das 07:00 às 23:59, e a liberação das 07:00 espera o ciclo das 07:00.
- **Remover:** o antigo passo 2 (o `--EXEC USP_EMAIL_PLACAS_NAO_GERADAS` comentado) e o antigo passo 4 (este só na virada, seção 11). Ordem final: geração → resultado → publicar.
- **Conferir** como o `@MOVIMENTO` do passo 1 é calculado no job (data de hoje?) e se faz sentido para os ciclos entre 00:00 e 01:40.

## 7. Dados novos (`promofarma_api`)

Nomes provisórios. Tipos e índices finais ficam com o construtor, seguindo o padrão do banco.

**`GERADOR_LOJAS`**: parâmetros por loja.
- `LOJA` (PK)
- `HORA_LIBERACAO time NOT NULL DEFAULT '07:00'`
- `ATIVA char(1)`
- `ATUALIZADO_EM`
- Carga inicial: `LOJAS.ATIVA = 'S'` do ERP (o mesmo critério das procedures), todas às 07:00. Uma loja que fica inativa leva seus lotes pendentes ao status `SEM_ITENS` com o motivo em `ERRO_MSG`.

**`GERADOR_CICLOS`**: um registro por execução do passo 3.
- `CICLO_ID` (identity)
- `INICIO`
- `FIM`
- `LOTES_PUBLICADOS`

**`GERADOR_LOTES`**: a fila e o histórico.
- `LOTE_ID` (identity, PK)
- `LOTE_ERP numeric(15,0)` (`IMPRESSAO_ETIQUETA_PLACA`)
- `LOJA`
- `ORIGEM varchar(20)`
- `CICLO_ID`
- `MODO`: `PRODUCAO` | `SOMBRA` (seção 11)
- `STATUS`: `PENDENTE` → `PREPARANDO` → `PREPARADO` → `LIBERADO` | `SUBSTITUIDO` | `SEM_ITENS` | `ERRO`
- `LIBERAR_A_PARTIR date`: o dia em que o lote pode ser liberado. Para gôndola, é a data de publicação. Para promoção, é a menor `DATA_INICIAL` das linhas do lote (8.3)
- `TENTATIVAS`
- `ERRO_MSG`
- `PUBLICADO_EM`
- `PREPARADO_EM`
- `LIBERADO_EM`
- `NOTIFICACAO_ID` (FK, nulo até liberar)
- Restrição única em (`LOTE_ERP`, `LOJA`, `ORIGEM`, `MODO`).
- Índice em (`STATUS`, `LOJA`).

**`GERADOR_NOTIFICACOES`**: um registro por loja a cada liberação.
- `NOTIFICACAO_ID`
- `LOJA`
- `MODO`: `PRODUCAO` | `SOMBRA`
- `TIPO`: `MANHA` | `AVULSA`
- `STATUS`: `MONTANDO` → `ENVIADA` | `ERRO` | `ENVIO_INCERTO` | `VAZIA` | `SOMBRA` | `DESFEITA` (montagem desfeita antes do envio; nunca enviada)
- `CRIADA_EM`
- `ENVIADA_EM`
- `TENTATIVAS`
- `ERRO_MSG`
- `RESPOSTA` (id devolvido pelo serviço de notificação)

**`GERADOR_GONDOLA_VIGENTE`**: o último preço de gôndola liberado, por loja, produto e template.
- `LOJA`, `PRODUTO`, `ID_TEMPLATE` (PK composta)
- `PRECO_VENDA`: o mesmo valor que vai no `sail_price` do payload
- `LIBERADO_EM`
- `NOTIFICACAO_ID`
- Atualizada só por liberações em `MODO = PRODUCAO`. Começa vazia: no primeiro dia, toda gôndola de lote novo sai, o que está certo, porque só lotes nascidos depois da virada entram na fila.

**`GERADOR_LOTE_REQUISICOES`**: liga o lote às requisições geradas, N:N, porque uma liberação junta vários lotes num PDF.
- `LOTE_ID`
- `REQUISICAO_GERADOR_PLACAS`

**Tabelas da fila do Laravel** (`jobs`, `job_batches`, `failed_jobs`, `cache` e `cache_locks`, para os locks) na conexão `sqlsrv_secondary`.

## 8. Lado do gerador (Laravel)

### 8.1 Processos
- **`gerador_placas_scheduler`**: container com `php artisan schedule:work`, que roda as tarefas de minuto em minuto.
- **`gerador_placas_worker`**: container com `php artisan queue:work --queue=liberar,preparar`. A fila `liberar` tem prioridade.
  O número de réplicas e o `--max-jobs`/`--max-time` são configuráveis. Ponto de partida: **3 réplicas**.
- **Fila: driver `database` no `promofarma_api`** (decisão do construtor marcada aqui como escolha minha). Não exige infraestrutura nova, guarda estado entre reinícios e fica visível por SQL.
  O Laravel usa `READPAST`/`UPDLOCK` no SQL Server. Trocar para Redis depois é só configuração.

### 8.2 Tarefas agendadas (a cada minuto, sem sobreposição)
1. **Despachar preparação.** Para cada lote `PENDENTE` (ou `ERRO` com `TENTATIVAS < N`), marca `PREPARANDO` e despacha `PrepararLote(lote_id)`.
2. **Despachar liberação.** Para cada loja ativa que tenha lotes `PREPARADO` liberáveis (8.4) e nenhuma liberação em andamento, despacha `LiberarLoja(loja)`.
   Job único por loja (`ShouldBeUnique`, com lock em cache no banco).
3. **Vigia** (a cada 5 min). Alerta se, depois de `HORA_LIBERACAO + 20 min`, uma loja ativa tem lotes da noite sem notificação. Também alerta sobre lote `PREPARANDO` há mais de 30 min, `ERRO` esgotado ou ciclo do job atrasado (último `FIM` há mais de 25 min).
   Canal do alerta: log estruturado + e-mail ou Teams para a TI. O canal é escolha do construtor; o conteúdo segue 8.8.
4. **Limpeza do cache de imagens** (diária, 03:00): remove arquivos do cache com mais de 7 dias sem acesso. É limpeza do próprio sistema, por projeto.

### 8.3 `PrepararLote(lote_id)`
1. Lê da `ETIQUETA_PLACAS_RESULTADO` as linhas do lote (`IMPRESSAO_ETIQUETA_PLACA = LOTE_ERP AND LOJA = LOJA`), com as mesmas colunas que o `DailyProductsQuery` usa hoje e o mesmo filtro de vigência para promoções.
   **Vigência:** para promoção, o lote não depende de estar vigente na preparação. Grava `LIBERAR_A_PARTIR` = menor `DATA_INICIAL` das linhas. A vigência (`DATA_INICIAL <= hoje <= DATA_FINAL`) é conferida **na liberação**, linha a linha.
   Assim, uma promoção criada hoje para começar daqui a 3 dias sai na liberação da manhã do dia em que começa, que é o comportamento de hoje. Promoção com `DATA_FINAL` já passada na liberação é descartada.
   Os filtros de data usam a forma sargável (`coluna >= @inicio AND coluna < @fim`), sem `whereDate`.
   Se o lote não tiver nenhuma linha elegível (só PV, por exemplo): `SEM_ITENS`.
2. Monta os payloads do mesmo jeito que o `StorePapersGenerator::payload()`, agrupando por template + tipo.
3. **Aquece o cache de imagens:** chama a API de templates só para os corpos que ainda não estão no cache persistente (8.5).
4. Marca `PREPARADO`. Erro → `ERRO` com a mensagem, `TENTATIVAS + 1` e nova tentativa com espera crescente (1, 5 e 15 min).
   A preparação **não gera PDF nem grava `REQUISICOES_*`**.

### 8.4 Quais lotes uma liberação leva
- Só entram lotes com `LIBERAR_A_PARTIR <= hoje`. Um lote de promoção futura fica `PREPARADO` até o dia de começar e entra na liberação `MANHA` desse dia.
- Cada loja tem `HORA_LIBERACAO` (H). Existe uma **janela de retenção** global que começa às **22:00**, configurável, alinhada ao início do "Processamento Madrugada".
- Lote publicado **dentro da janela** (entre 22:00 e o H seguinte): fica retido até o **primeiro ciclo do job concluído com `INICIO >= H`**.
  Exemplo: com H = 07:00, a liberação espera o ciclo das 07:00 terminar, que pega a última rodada da madrugada. Tipo `MANHA`.
- Lote publicado **fora da janela** (depois de H e antes das 22:00): liberável assim que estiver `PREPARADO`. A liberação junta todos os lotes liberáveis da loja naquele momento. Tipo `AVULSA`.
  Na prática, no máximo uma notificação por loja a cada ciclo do job (10 min).
- Se H cair dentro da janela (loja 24 h com H = 02:00, por exemplo), a regra é a mesma: libera no primeiro ciclo depois de H, e o que nascer até 07:00 sai como `AVULSA`.

### 8.5 `LiberarLoja(loja)`
1. Cria a `GERADOR_NOTIFICACOES` (`MONTANDO`) e reserva os lotes liberáveis da loja: grava `NOTIFICACAO_ID` neles, numa transação na conexão `sqlsrv_secondary`.
2. Lê as linhas de todos os lotes reservados e **consolida**:
   - **Gôndola** (`PROCFIT_TIPO = ETIQUETAS_GONDULA`): uma linha por **`PRODUTO` + `ID_TEMPLATE`**, a de maior `ID`, ou seja, a mais recente. Descarta a linha se o `PRECO_VENDA` dela for igual ao de `GERADOR_GONDOLA_VIGENTE` para loja + produto + template.
     Um lote cujas linhas foram todas descartadas fica `SUBSTITUIDO`.
   - **Placas promocionais e PromoClube:** uma linha por `ID`, como hoje. Se o mesmo `ID` aparecer em dois lotes, ele sai uma vez.
3. Agrupa por template + tipo e gera os PDFs com o `BatchLabelGenerator` (300 etiquetas por PDF, nome `print-<data>-<loja>-<tipo>-<requisicao>[-N].pdf`). As imagens vêm do cache.
4. Grava as `REQUISICOES_GERADOR_PLACAS`, `_PRODUTOS` e `CAMINHOS` com o `RequestLogger`, como hoje. Uma requisição por template + tipo, e `_PRODUTOS.ETIQUETA_PLACAS_RESULTADO_ID` com o ID de origem.
   `ORIGEM_IMPRESSAO`: valor novo `FILA` (**a confirmar com o PriceHub**, seção 13). Liga cada requisição aos lotes em `GERADOR_LOTE_REQUISICOES`.
   **Corrigir** a transação do `RequestLogger` para abrir na conexão `sqlsrv_secondary`.
5. Envia **uma** notificação à loja com o `NotificationSender` e a view `notification-content` atual. **Só a `MANHA` leva a lista de "pendentes de download"**; a `AVULSA` leva só os registros novos, para não repetir PDFs.
   O `PendingDownloadQuery` passa a considerar só requisições com `ORIGEM_IMPRESSAO` de produção.
   Depois do envio, atualiza `GERADOR_GONDOLA_VIGENTE` com as linhas de gôndola enviadas.
   Só depois do envio: lotes `LIBERADO`, notificação `ENVIADA` com o id de resposta.
   - Nada a enviar (tudo substituído): notificação `VAZIA`, sem envio.
6. **Falhas e idempotência:**
   - Falha antes do envio: desfaz a reserva (`NOTIFICACAO_ID` nulo, notificação `DESFEITA`, que nunca é enviada) e tenta de novo. PDFs órfãos de uma tentativa que falhou ficam no disco, e a nova tentativa gera novos nomes.
   - Falha **no** envio com resposta de erro do serviço (4xx/5xx): os PDFs e as requisições ficam; a próxima tentativa **só reenvia** a mesma notificação. Uma notificação nunca é remontada depois de ter registros gravados.
   - Falha **ambígua** (timeout, conexão caída depois do envio): `ENVIO_INCERTO`, **sem reenvio automático**, e o vigia alerta a TI, que confere na intranet e reenvia com `php artisan gerador:reenviar {notificacao}`. Prefiro um aviso atrasado a um aviso duplicado.
     Se o serviço de notificação aceitar chave de idempotência (a conferir no código dele), envia `NOTIFICACAO_ID` como chave e o reenvio passa a ser automático.
   - O envio de uma notificação já `ENVIADA` nunca se repete.

### 8.6 Cache de imagens persistente
- O diretório fica em `storage/app/cache-imagens` (volume persistente), com a mesma chave de hoje: o sha1 do corpo sem loja, ID e quantidade. Cada entrada é um arquivo **`<chave>.jpg` com o JPEG puro**, e não mais o texto base64 (8.9, M1).
  Assim, uma imagem fica compartilhada entre lojas e entre ciclos, e quase toda liberação não chama a API.
- **A concorrência com a API de templates tem um limite global**, não por processo: `TEMPLATE_API_MAX_CONCORRENCIA`, que começa em 16 e é dividido entre os workers.
  O construtor mede a latência por imagem no primeiro dia de sombra (seção 11) e ajusta.

### 8.7 Último preço liberado (gôndola)
Fica na tabela `GERADOR_GONDOLA_VIGENTE` (seção 7), porque o `_PRODUTOS` não guarda preço (`PayloadProduct::toAttributes` grava só `PRODUTO`, `FAMILIA` e `ETIQUETA_PLACAS_RESULTADO_ID`).
O que o timer antigo imprimiu não entra: a fila só trata lotes nascidos depois da virada, e a regra só serve para não reimprimir um preço que voltou ao valor já liberado.

### 8.8 Observabilidade
- **`php artisan gerador:status [--loja=N] [--data=AAAA-MM-DD]`**: lotes por status, notificações da loja e erros.
- **Consulta SQL de acompanhamento** entregue pronta: lotes e notificações do dia por loja, com o horário de cada etapa.
- **Log estruturado (JSON) por etapa**: `lote_id`, `loja`, `ciclo_id`, duração, imagens do cache e da API, PDFs gerados.
- **Uma linha de resumo por manhã:** lojas notificadas até 07:15, lojas atrasadas e tempo total.

### 8.9 Melhorias no código reaproveitado
Levantadas em 16/12 na leitura do código atual e incluídas a pedido do Lucas. **Nenhum ganho foi medido ainda.** A fase de sombra (seção 11) mede cada etapa antes e depois e serve de linha de base.
A ordem é de impacto no caminho crítico, que é a montagem da manhã.

**M1. O PDF lê a imagem direto do cache (alto impacto).**
*Hoje:*
- O `GenerateImage` guarda no cache e devolve o *data URL* base64 de cada imagem, cerca de 33% maior que o JPEG.
- O `handle()` monta uma lista com uma string por cópia.
- Os `*Paper::generate()` calculam `md5` de **cada** cópia, decodificam o base64, gravam um arquivo temporário em `public/img`, passam ao FPDF e apagam.
- Tudo isso fica em memória ao mesmo tempo, daí o `memory_limit 512M`.

*Novo:*
- O cache guarda `<chave>.jpg` em binário.
- O `GenerateImage` devolve, para cada etiqueta, **o caminho do arquivo no cache**.
- Os geradores de PDF passam esse caminho direto a `FPDF::Image()`. O FPDF já embute cada arquivo uma vez só, mesmo com várias cópias.

Saem a decodificação, o arquivo temporário, o `unlink`, o `md5` por cópia e quase toda a memória.
A conversão PNG→JPEG (`toJpeg`) fica só como plano B, para versões da API sem `format=jpg`, e grava o resultado já como `.jpg`.
*Arquivos:* `app/Services/TemplatePlacas/GenerateImage.php`, `app/Services/Paper/{PdfPaper,LabelPaper,TinyPaper}.php`, `app/Services/Generetor/BatchLabelGenerator.php`.
*Compatibilidade:* a geração manual pelas rotas `api/*` usa o mesmo caminho e passa a usar o cache também, o que hoje está desligado nela. O contrato das rotas não muda.

**M2. Chamadas à API de templates com janela deslizante (alto impacto).**
*Hoje:* `request()` divide os pedidos em blocos de 16 (`array_chunk` + `Http::pool`) e espera a resposta mais lenta do bloco antes de disparar o próximo. Uma imagem lenta deixa 15 vagas paradas.
*Novo:* um pool com concorrência fixa, em que uma vaga liberada já dispara o próximo pedido. Usar o `Pool` do Guzzle com `concurrency` ou o recurso equivalente do cliente HTTP do Laravel 13, o que for mais simples.
- A concorrência vem de `TEMPLATE_API_MAX_CONCORRENCIA` (8.6).
- Cada resposta é gravada no cache assim que chega, sem esperar o lote.
- Timeout por pedido configurável.

**M3. Log de impressão enxuto (médio impacto).**
*Hoje:* `StorePapersGenerator` grava em `LOG_IMPRESSOES_PLACAS` o payload inteiro de cada grupo em `JSON_PRETTY_PRINT`. A tabela tem **10,6 mil linhas e 600 MB** (cerca de 56 KB por linha) e só é escrita.
*Novo:* o rastreio passa a ser feito pela `GERADOR_LOTES`/`GERADOR_LOTE_REQUISICOES`. Na fila, o `LOG_IMPRESSOES_PLACAS` recebe só uma linha compacta por requisição (loja, template, tipo, quantidade, `REQUISICAO_GERADOR_PLACAS` e a lista de IDs em JSON compacto), ou não recebe nada se ninguém ler essa tabela.
*A conferir pelo construtor:* se alguém lê essa tabela (busca no código, nas procedures do ERP e no PriceHub). A rota `api/*` (`CreateLog`) continua como está.

**M4. Nenhuma consulta repetida na liberação (médio impacto).**
*Hoje, três pontos voltam ao banco por dados que já foram lidos:*
- `ClubProductsQuery::clubIds()` relê a `ETIQUETA_PLACAS_RESULTADO` para saber quais IDs são PromoClube, mas o `PROCFIT_TIPO` já vem na linha;
- `NotificationPaperQuery::getPapersByRequest()` relê `TIPO_FOLHA`, `COR_PLANO_FUNDO`, `PROCFIT_TIPO` e `PRECO_PROMOCAO`, uma vez por requisição;
- `PendingDownloadQuery::getByStore()` faz uma consulta ao outro banco **para cada** requisição pendente (N+1).

*Novo:*
- a leitura das linhas do lote (8.3) já traz essas colunas;
- clube e folhas são calculados em memória;
- os pendentes vêm numa consulta só, com `paths`, mais uma consulta em bloco para as folhas de todas as requisições pendentes.

Na liberação de uma loja, o total de consultas fica fixo e não cresce com o número de requisições.
*Compatibilidade:* as rotas `api/*` que usam essas consultas continuam usando as versões atuais, ou passam a usar as novas se o comportamento for idêntico. A escolha fica com o construtor.

**M5. Transação do `RequestLogger` na conexão certa (correção, com ganho).**
Já prevista em 8.5, passo 4. Com a transação de verdade em `sqlsrv_secondary`, os inserts de uma requisição fazem um commit só.

**M6. Uma classe base para os geradores de PDF (estrutura).**
`PdfPaper`, `LabelPaper` e `TinyPaper` repetem `generate()` e `saveTempImage()` quase iguais; muda só a grade, e o `TinyPaper` tem o `drawGrid`.
*Novo:* uma classe base abstrata (`GridPaper`) com o laço de páginas e imagens. Cada formato declara só o tamanho da célula, colunas, linhas, margens e espaçamento e, se precisar, um gancho por página (`drawGrid`).
- O M1 passa a ser feito num lugar só.
- O `saveTempImage` deixa de existir.
- *Teste de não-regressão obrigatório:* para cada formato, as posições (x, y) de todas as células de uma página e o número de páginas, antes e depois, têm de ser **idênticos**.

**M7. Ajustes menores.**
- `Payload::withClubMaxPrice()` procura com `in_array` dentro do `array_map`. Trocar por um mapa (`array_flip` + `isset`).
- **Fora deste projeto, opcional:** a API de templates devolver o JPEG em binário (`Content-Type: image/jpeg`) em vez de base64 dentro de JSON. Corta cerca de 33% do tráfego e a decodificação do JSON. Depende de quem cuida da API `templates-promocionais` e entra aqui só como recomendação.

## 9. Compatibilidade

| Consumidor | O que lê | Muda? |
|---|---|---|
| PriceHub (script 122) | `REQUISICOES_GERADOR_PLACAS*` (`MOVIMENTO`, `DOWNLOAD_REALIZADO`, nome do PDF), `_PRODUTOS.ETIQUETA_PLACAS_RESULTADO_ID` → `REGISTRO_CONTROLE` | Não. O valor novo de `ORIGEM_IMPRESSAO` precisa ser confirmado |
| PriceHub (Vitrine) | `/download/print-*.pdf`, `/visualizar/print-*.pdf` (PR #45) | Não |
| Lojas | notificação da intranet e links `/download` e `/img/*.pdf` antigos | Uma notificação por liberação, em vez de várias por execução |
| Rotas `api/*` (geração manual, reimpressão) | geração sob demanda, `PrintOrigin::PADRAO` | Não. A geração manual continua independente da fila |

## 10. Testes

- **Unidade e feature** (PHPUnit, SQLite em memória; a pasta `tests/Unit` referenciada no `phpunit.xml` não existe e precisa ser criada):
  - consolidação de gôndola: três versões de preço de um produto na noite resultam só na última; preço igual ao último liberado não sai nada;
  - regra de liberação: lote às 23:00 fica retido; às 07:05, depois do ciclo das 07:00, libera; lote às 10:00 libera no ciclo seguinte; loja com H = 02:00;
  - idempotência: a mesma liberação despachada duas vezes gera uma notificação; falha no envio reenvia sem gerar PDF de novo;
  - a preparação não grava `REQUISICOES_*`;
  - os nomes de arquivo casam com a regex do PriceHub;
  - M1: o PDF gerado a partir dos caminhos do cache tem as mesmas páginas e as mesmas imagens que o gerado pelo caminho antigo, e nenhum arquivo temporário é criado em `public/img`;
  - M2: com uma API falsa em que uma resposta demora, as outras continuam sendo pedidas (a vaga não fica presa ao bloco);
  - M4: na liberação de uma loja, o número de consultas não cresce com o número de requisições (contar com `DB::listen`);
  - M6: as posições das células e o número de páginas são idênticos aos atuais para os três formatos.
- **Integração** com o SQL Server de homologação, se houver (**a confirmar**): o script de publicação com dados reais de um dia.
- **Carga:** simular 110 lojas × 500 linhas com a API de templates de homologação e medir o tempo até a última notificação.
- **`/qualidade`** antes de produção (cobertura, complexidade, dependências e carga), como em toda entrega.

## 11. Virada e volta atrás

1. **Fase 0 (antes):** sair o PR #45 (`/visualizar`) e a correção da junção da reimpressão.
2. **Fase 1, sombra (2 dias úteis):**
   - criar as tabelas, o passo 3 do job (publicando com `MODO = 'SOMBRA'`) e os containers, com `GERADOR_MODO=sombra`;
   - em sombra, a fila prepara (aquece o cache de verdade) e simula a liberação: consolida e gera os PDFs em `storage/app/sombra/` (fora de `public/`), **sem gravar `REQUISICOES_*`, sem notificar e sem tocar em `GERADOR_GONDOLA_VIGENTE`**. Grava só `GERADOR_NOTIFICACOES` com `STATUS = 'SOMBRA'`, contagens e tempos;
   - nada da sombra aparece para as lojas, para o PriceHub nem para o `PendingDownloadQuery`;
   - o timer antigo continua sendo a produção.
   - Comparar, por loja e por dia: itens que a fila soltaria × itens do timer, gôndola descartada por substituição e tempo até 07:15.
3. **Fase 2, virada (um dia útil, antes das 22:00):**
   - desligar o timer (`systemctl disable --now gerador-placas-recover.timer`);
   - tirar o passo 4 do job;
   - aplicar o D1 e a nova agenda do job;
   - o passo 3 passa a publicar com `MODO = 'PRODUCAO'`. Só lotes nascidos a partir desse momento entram; o acúmulo anterior já foi tratado pelo dev em 16/12, e o que ainda estiver pendente na tabela de controle **não** é migrado;
   - `GERADOR_MODO=producao`.
   O Lucas acompanha a manhã seguinte pelo roteiro de validação.
4. **Volta atrás (minutos):**
   - `GERADOR_MODO=sombra` e parar os workers;
   - religar o timer;
   - recolocar o passo 4 e a agenda antiga do job (scripts entregues junto);
   - o D1 pode ficar, porque é inofensivo para o fluxo antigo;
   - as tabelas novas ficam, sem uso.
5. **Fase 3 (depois de 2 semanas estável):** remover do código `products:recover`, `DailyProductsQuery` (controle) e o modelo `DailyProductsControl`.
   Propor ao Lucas o destino da tabela `ETIQUETA_PLACAS_RESULTADO_CONTROLE`, do script e da unit do systemd. **Nada disso é apagado sem o ok dele.**

## 12. Fica com o construtor

- Nomes finais de classes, tabelas e colunas, dentro dos padrões do repositório e do banco.
- Tamanho dos blocos de leitura (limite de 2.100 parâmetros), número de workers e `--max-jobs`.
- Canal do alerta (e-mail ou Teams) e formato do log.
- Se o "último preço liberado" fica em consulta ou em tabela (8.7).
- Ajuste da concorrência da API depois da medição.
- Os índices finais das tabelas novas.
- Como implementar a janela deslizante do M2 (Guzzle `Pool` ou recurso do Laravel 13).
- Se o `LOG_IMPRESSOES_PLACAS` recebe a linha compacta ou nada (M3), depois de conferir quem lê a tabela.

## 13. Decisões em aberto

- **D1 (Lucas + Marcos):** incluir o preço na condição de existência do passo 1 (6.1). Isso permite rodar o job a noite toda e entregar às 07:00.
  Sem D1, o passo 1 continua começando às 07:00 e a notificação da manhã sai por volta das 07:20–07:40, conforme a medição.
- **D2 (PriceHub):** duas confirmações para a script 122:
  - ela filtra por `ORIGEM_IMPRESSAO`? O valor novo seria `FILA`;
  - de onde ela lê `MOVIMENTO`? O app não grava esse campo em `REQUISICOES_GERADOR_PLACAS` (o `Payload::toAttributes` grava `DATA_REQUISICAO`/`HORA_REQUISICAO`). Se vier da `ETIQUETA_PLACAS_RESULTADO`, nada muda; se vier de um default da tabela, ele passa a ser a data da liberação.
- **D3 (Lucas):** a janela de retenção começa às 22:00. Uma troca de preço entre 18:00 e 22:00 sai na hora, como `AVULSA`.

## 14. Escolhas feitas depois da revisão independente

Um leitor independente leu esta spec como construtor em 16/12 e levantou 8 perguntas. As que o projeto ou a conversa respondem viraram texto nas seções acima.
Estas são **escolhas minhas**, para o Lucas conferir:
1. **Promoção futura:** o lote espera `LIBERAR_A_PARTIR` e a vigência é conferida na liberação (8.3/8.4). Mantém o comportamento de hoje: a promoção sai na manhã do dia em que começa.
2. **Acúmulo antigo:** não é migrado. A fila começa com os lotes nascidos depois da virada (seção 11). O dev já tratou o acúmulo em 16/12.
3. **Sombra isolada:** em sombra não grava `REQUISICOES_*`, não notifica e não mexe na base de preço. Por isso o valor `SOMBRA` em `ORIGEM_IMPRESSAO` não é necessário.
4. **Base do último preço:** tabela própria `GERADOR_GONDOLA_VIGENTE`, comparando `PRECO_VENDA`, alimentada só pela fila.
5. **Chave da gôndola:** `PRODUTO + ID_TEMPLATE`, para que um template não engula o outro (o mesmo produto aparece nos templates 94 e 95).
6. **Pendentes de download:** só na notificação `MANHA`.
7. **Envio ambíguo:** sem reenvio automático. Vira `ENVIO_INCERTO` com alerta. O reenvio automático só se o serviço aceitar chave de idempotência.
8. **Lojas ativas:** `LOJAS.ATIVA = 'S'`, como nas procedures.
