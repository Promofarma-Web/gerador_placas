# Redesenho do gerador de placas: plano de implementação

> **Para agentes:** SUB-SKILL OBRIGATÓRIA: usar `superpowers:subagent-driven-development` (recomendado) ou `superpowers:executing-plans` para executar este plano tarefa a tarefa. Os passos usam caixas `- [ ]` para acompanhamento.

**Objetivo:** trocar o timer, a tabela de controle e o `products:recover` por uma fila de lotes do ERP. Cada loja recebe uma notificação na hora de liberação dela, com a gôndola consolidada no preço vigente. O código reaproveitado ganha as melhorias M1 a M7.

**Arquitetura:** um passo novo no job do SQL Agent publica cada lote criado em `promofarma_api.dbo.GERADOR_LOTES`. O scheduler do Laravel despacha dois jobs de fila (driver `database` em `sqlsrv_secondary`):
- `PrepararLote`: lê o lote e aquece o cache de imagens;
- `LiberarLoja`: consolida, gera os PDFs, grava `REQUISICOES_*` e notifica.

A lógica de decisão (consolidação e regra de liberação) fica em classes puras, testadas sem banco.

**Tecnologia:** Laravel 13 / PHP 8.3, SQL Server (`sqlsrv` = ERP, `sqlsrv_secondary` = `promofarma_api`), FPDF, Guzzle (cliente HTTP do Laravel), PHPUnit 12 com SQLite em memória, Docker Compose.

**Spec:** `docs/superpowers/specs/2026-12-16-redesenho-gerador-placas-design.md`. Ler junto: este plano cita a seção da spec em vez de repeti-la.

## Restrições globais

- **NENHUMA NOTIFICAÇÃO REAL PARA LOJA. Nunca, em nenhuma tarefa.** (exigência do Lucas, 16/12)
  - Nos testes, `Tests\TestCase::setUp()` chama `Http::preventStrayRequests()`: toda chamada HTTP sem `Http::fake` falha. Nenhum teste chama o `NotificationSender` real.
  - Em produção, o envio da fila só acontece com `config('gerador.modo') === 'producao'` **e** `config('gerador.notificar_lojas') === true` (`GERADOR_NOTIFICAR_LOJAS`, padrão `false`). Se faltar qualquer uma das duas, `EnvioNotificacao` não chama o sender e marca `SOMBRA`.
  - Nenhum agente roda `artisan`, `docker compose up`, `curl` ou qualquer outro comando contra o servidor de produção, o serviço de notificação ou a API de templates real. Deploy e virada são do Lucas.

- **Nenhum agente executa SQL em banco real.** Todo DDL, job ou procedure vai como script em `database/sql/` para o Lucas rodar no SSMS. Cada script leva a consulta de validação de antes e depois e o script de volta atrás.
- **SQL dos scripts:** CTE (`WITH`) em cada etapa, nunca `SELECT *`, nunca subconsulta dentro de agregação (Msg 130), filtro sargável (`col >= @ini AND col < @fim`, sem função na coluna).
- **Nunca apagar nada sem ok explícito do Lucas.** Não vale para arquivo criado pela própria tarefa na mesma tarefa. Nada de `rm -rf`, `git clean`, `DROP`, `TRUNCATE` ou `DELETE` em dado real. Os `DROP` dos scripts de volta atrás são entregues, não executados.
- **Nunca editar `.env`.** Variável nova vai em `.env.example`.
- **Commits sem `Co-Authored-By`** e sem assinatura de ferramenta.
- **Testes:** SQLite em memória. As duas conexões (`sqlsrv` e `sqlsrv_secondary`) apontam para SQLite em memória separados nos testes. Consultas da aplicação só por Query Builder ou Eloquent, nada de SQL próprio do SQL Server em código PHP.
  Rodar com `scripts/testar.sh [filtro]` (Tarefa 1).
- **Limite de parâmetros do SQL Server:** `whereIn` em blocos de no máximo 2.000.
- **Log estruturado:** `PrepararLote` e `LiberarLoja` registram, ao terminar, uma linha JSON (`Log::info('gerador.etapa', [...])`) com `etapa`, `lote_id`/`notificacao_id`, `loja`, `ciclo_id`, `duracao_ms`, `imagens_cache`, `imagens_api` e `pdfs` (spec 8.8). É isso que a sombra usa para medir.
- **Datas para o SQL Server:** usar `format('Ymd')` nas comparações (o login está em português, ver o comentário em `DailyProductsQuery`).
- **Nome de PDF:** precisa casar com `\Aprint-[0-9A-Za-z_-]+\.pdf\Z` (contrato do PriceHub).
- **`ORIGEM_IMPRESSAO` da fila:** `FILA`, vindo de `config('gerador.origem_impressao')`, porque depende da decisão D2. Valor atual de `PrintOrigin`: `PADRAO`, `COMANDO`.
- **Modo:** `config('gerador.modo')` ∈ {`sombra`, `producao`}, com `sombra` como padrão.
- **Hora de liberação padrão:** `07:00`. Janela de retenção: `config('gerador.janela_inicio')` = `22:00` (D3).
- **Não mexer em:** `/download`, `/img/*.pdf` e `/visualizar` (PR #45). As rotas `api/*` mudam só o que as melhorias M1, M4 e M7 exigem, com o mesmo contrato.

## Foco da revisão

Situações que a spec implica e que nenhum teste de tarefa cobre de saída. Cada uma ganhou um teste na tarefa dona:
1. **Dois `LiberarLoja` da mesma loja ao mesmo tempo** (dois workers, lock expirado). Esperado: uma notificação só. Teste na Tarefa 11: a reserva de lotes é condicional (`whereNull('NOTIFICACAO_ID')`), e a segunda execução não reserva nada.
2. **Lote publicado enquanto a liberação está montando.** Esperado: não entra nesta notificação, sai na próxima. Teste na Tarefa 11: um lote `PREPARADO` criado depois da reserva fica com `NOTIFICACAO_ID` nulo.
3. **Gôndola sem `PRECO_VENDA`** (nulo, cai no `PRECO_MAXIMO`, como no payload atual). Esperado: comparar com o mesmo valor que vai no `sail_price`. Teste na Tarefa 9.
4. **Imagem que a API recusa em um item do lote.** Esperado: o lote vai para `ERRO` com a mensagem, tenta de novo e não trava os outros lotes da loja. Teste na Tarefa 8.
5. **Virada do dia** (lote às 23:50, loja com H = 07:00; lote às 00:05). Esperado: os dois retidos até o ciclo de 07:00 do dia seguinte e liberados na mesma `MANHA`. Teste na Tarefa 10.

---

## Mapa de arquivos

| Arquivo | Responsabilidade |
|---|---|
| `scripts/testar.sh` | roda o PHPUnit no container `composer:2` |
| `tests/Support/BancoGerador.php` | trait: SQLite para as duas conexões e criação das tabelas usadas nos testes |
| `tests/Support/Fabrica.php` | cria linhas de `ETIQUETA_PLACAS_RESULTADO`, lotes, ciclos e lojas para os testes |
| `database/sql/0xx_*.sql` | scripts de produção (DDL, job, procedure, volta atrás, acompanhamento) |
| `config/gerador.php` | parâmetros da fila |
| `app/Enums/Gerador/{Modo,LoteStatus,LoteOrigem,NotificacaoStatus,NotificacaoTipo}.php` | estados |
| `app/Models/Gerador/{GeradorLoja,GeradorCiclo,GeradorLote,GeradorNotificacao,GeradorGondolaVigente,GeradorLoteRequisicao}.php` | tabelas novas |
| `app/Services/Paper/GridPaper.php` | base dos três formatos de PDF (M6 + M1) |
| `app/Services/TemplatePlacas/GenerateImage.php` | cache `.jpg`, caminhos e janela deslizante (M1 + M2) |
| `app/Gerador/LinhaResultado.php` | normaliza uma linha da `ETIQUETA_PLACAS_RESULTADO` (regras hoje em `DailyProductsQuery::getDailyProducts`) |
| `app/Gerador/PayloadBuilder.php` | monta o `Payload` de um grupo (hoje `StorePapersGenerator::payload`), com o clube em memória (M4/M7) |
| `app/Gerador/Folhas.php` | tipos de folha a partir das linhas em memória (M4) |
| `app/Gerador/LoteQuery.php` | lê as linhas de um lote |
| `app/Gerador/Consolidador.php` | regra da gôndola e da vigência (puro) |
| `app/Gerador/RegraLiberacao.php` | quais lotes e que tipo de notificação (puro) |
| `app/Gerador/MontadorLoja.php` | PDFs, requisições, vínculos e log (M3/M5) |
| `app/Gerador/EnvioNotificacao.php` | envio e falha ambígua |
| `app/Jobs/{PrepararLote,LiberarLoja}.php` | jobs de fila |
| `app/Console/Commands/Gerador/{Despachar,Vigia,LimparCache,Status,Reenviar}.php` | scheduler e operação |
| `routes/console.php` | agenda |
| `docker-compose.yaml` | serviços `gerador_placas_scheduler` e `gerador_placas_worker`, volume do cache |
| `docs/runbook-gerador-fila.md` | sombra, virada, volta atrás e roteiro de validação |

---

### Tarefa 1: Base de testes

**Arquivos:**
- Criar: `scripts/testar.sh`, `tests/Support/BancoGerador.php`, `tests/Support/Fabrica.php`, `tests/Unit/.gitkeep`, `tests/Feature/BancoGeradorTest.php`
- Modificar: `phpunit.xml` (nenhuma mudança se `tests/Unit` existir)

**Interfaces:**
- Produz:
  - o trait `Tests\Support\BancoGerador` com `usarBancoGerador(): void`, que configura `database.connections.sqlsrv` e `sqlsrv_secondary` como `sqlite` `:memory:` distintos, faz purge e reconnect e cria as tabelas:
    - `ETIQUETA_PLACAS_RESULTADO` com as colunas de `LinhaResultado` (Tarefa 6) mais `IMPRESSAO_ETIQUETA_PLACA` e `CRIADO_EM`;
    - `REQUISICOES_GERADOR_PLACAS`, `_PRODUTOS` e `REQUISICOES_GERADOR_PLACA_CAMINHOS` com as colunas dos modelos atuais;
    - `LOG_IMPRESSOES_PLACAS`;
    - as tabelas novas da seção 7 da spec;
    - `jobs`, `failed_jobs`, `cache` e `cache_locks`.
  - `Tests\Support\Fabrica` com:
    - `resultado(array $campos = []): int`, que insere e devolve o `ID`;
    - `lote(array $campos = []): GeradorLote`;
    - `ciclo(string $inicio, string $fim): GeradorCiclo`;
    - `loja(int $loja, string $hora = '07:00'): GeradorLoja`.

- [ ] **Passo 1:** escrever `scripts/testar.sh`: `docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:/app" -w /app composer:2 sh -c '[ -d vendor ] || composer install -q --ignore-platform-reqs; php vendor/bin/phpunit "$@"'`, repassando os argumentos.
- [ ] **Passo 2:** escrever `tests/Feature/BancoGeradorTest::test_cria_as_duas_conexoes_isoladas`. Inserir uma linha com `Fabrica::resultado()` em `sqlsrv` e conferir que `DB::connection('sqlsrv')->table('ETIQUETA_PLACAS_RESULTADO')->count() === 1` e que a tabela não existe em `sqlsrv_secondary`.
- [ ] **Passo 3:** rodar `scripts/testar.sh --filter BancoGeradorTest`. Esperado: FAIL (trait inexistente).
- [ ] **Passo 4:** implementar o trait e a fábrica. Em `tests/TestCase.php`, `setUp()` chama `Http::preventStrayRequests()`. Escrever `test_http_sem_fake_falha` (um `Http::get('http://notificacao_http/x')` sem fake lança exceção). Criar `tests/Unit/.gitkeep`, porque o `phpunit.xml` referencia a pasta.
- [ ] **Passo 5:** rodar `scripts/testar.sh`. Esperado: PASS, incluindo os 8 testes do `/visualizar` se a branch do PR #45 já estiver na base.
- [ ] **Passo 6:** commit `":test base de testes com SQLite para as duas conexões"`.

### Tarefa 2: Scripts SQL de produção

**Arquivos:**
- Criar em `database/sql/`:
  - `000_conferencias.sql`, só leitura: colunas e tipos de `ETIQUETA_PLACAS_RESULTADO`, texto do passo 1 do job (como `@MOVIMENTO` é calculado), agenda atual do job e leitores de `LOG_IMPRESSOES_PLACAS` (busca em `sys.sql_modules`);
  - `010_tabelas_gerador.sql`, as tabelas da seção 7 e as da fila do Laravel em `promofarma_api`;
  - `011_carga_lojas.sql`, carga de `GERADOR_LOJAS` a partir de `LOJAS.ATIVA = 'S'`;
  - `020_indice_resultado.sql`, `IX_EPR_CRIADO_EM` em `ETIQUETA_PLACAS_RESULTADO (CRIADO_EM) INCLUDE (IMPRESSAO_ETIQUETA_PLACA, LOJA, PROCFIT_TIPO)`, com `ONLINE = ON` se a edição permitir;
  - `030_passo_publicar_lotes.sql`, o SQL do passo (seção 6.2), com `@MODO` no topo, mais o `msdb.dbo.sp_add_jobstep` que o coloca depois do resultado;
  - `031_agenda_job.sql`, a agenda nova (a cada 10 min, 24 h) e a remoção do antigo passo 2;
  - `032_remover_passo4.sql`, usado só na virada;
  - `040_proc_passo1_d1.sql`, o `ALTER PROCEDURE` do D1, gerado a partir da definição atual que o Lucas colar (ver os passos abaixo);
  - `090_acompanhamento.sql`, lotes e notificações do dia por loja, com horário de cada etapa;
  - `099_volta_atras.sql`, que recoloca a agenda antiga e o passo 4, tira o passo publicar e traz os `DROP` das tabelas novas **comentados**, com o aviso "só com ok do Lucas".

**Interfaces:**
- Produz:
  - nomes e colunas de tabela iguais aos dos modelos da Tarefa 3;
  - `ORIGEM` derivada de `PROCFIT_TIPO`: `ETIQUETAS_GONDULA` → `GONDOLA`, `PROMOCLUBE` → `PROMOCLUBE`, qualquer outro → `PLACA`; PV fica fora;
  - status inicial `PENDENTE`.

- [ ] **Passo 1:** escrever o `000_conferencias.sql` e **parar**. Pedir ao Lucas que rode e cole o resultado. As colunas reais de `ETIQUETA_PLACAS_RESULTADO` (nome de `LOJA`, tipo de `CRIADO_EM`) e o cálculo de `@MOVIMENTO` decidem os scripts 020, 030 e 031.
- [ ] **Passo 2:** escrever os scripts 010 a 032 e o 090. Cada um começa com `USE`, explica o que faz em comentário e termina com o bloco de validação: contagens e existência antes e depois. O 030 publica num `BEGIN TRAN` com `INSERT ... SELECT` a partir de CTEs, usa `NOT EXISTS` pela chave única (`LOTE_ERP`, `LOJA`, `ORIGEM`, `MODO`) e filtra `CRIADO_EM >= @inicio_ontem`, com `@inicio_ontem = DATEADD(day, -1, CAST(CAST(SYSDATETIME() AS date) AS datetime2))`.
- [ ] **Passo 3:** para o 040, pedir ao Lucas o `OBJECT_DEFINITION` completo da procedure. A versão colada na conversa estava cortada. Produzir o `ALTER` mudando **só** o `LEFT JOIN E` do bloco de inserção (somar `AND E.PRECO_VENDA = A.PRECO_VENDA`), com o comentário `-- 16/12/2026 D1: ...`, e o `040_proc_passo1_d1_volta.sql` com a definição original.
- [ ] **Passo 4:** reler cada script procurando agregação sobre subconsulta, `SELECT *` e função aplicada sobre coluna filtrada. Corrigir o que aparecer.
- [ ] **Passo 5:** commit `":sql scripts da fila do gerador (tabelas, passo publicar, agenda, D1, volta atrás)"`. **Não executar nenhum.**

### Tarefa 3: Configuração, enums e modelos

**Arquivos:**
- Criar: `config/gerador.php`, `app/Enums/Gerador/*.php`, `app/Models/Gerador/*.php`, `tests/Unit/Gerador/ConfigTest.php`
- Modificar: `.env.example`

**Interfaces:**
- Produz:
  - `config('gerador')`:
    - `modo` (`GERADOR_MODO`, `sombra`);
    - `notificar_lojas` (`GERADOR_NOTIFICAR_LOJAS`, `false`), a segunda chave do envio;
    - `origem_impressao` (`GERADOR_ORIGEM_IMPRESSAO`, `FILA`);
    - `janela_inicio` (`GERADOR_JANELA_INICIO`, `22:00`);
    - `hora_liberacao_padrao` (`07:00`);
    - `tentativas_max` (`3`);
    - `backoff` (`[60, 300, 900]`);
    - `cache_dir` (`storage_path('app/cache-imagens')`);
    - `sombra_dir` (`storage_path('app/sombra')`);
    - `api_concorrencia` (`TEMPLATE_API_MAX_CONCORRENCIA`, `16`);
    - `api_timeout` (`60`);
    - `vigia` (`atraso_min` `20`, `preparando_min` `30`, `ciclo_atrasado_min` `25`);
    - `log_impressoes` (`GERADOR_LOG_IMPRESSOES`, `compacto` | `desligado`, padrão `compacto`).
  - Enums (string backed):
    - `Modo` {`SOMBRA`, `PRODUCAO`};
    - `LoteStatus` {`PENDENTE`, `PREPARANDO`, `PREPARADO`, `LIBERADO`, `SUBSTITUIDO`, `SEM_ITENS`, `ERRO`};
    - `LoteOrigem` {`GONDOLA`, `PLACA`, `PROMOCLUBE`};
    - `NotificacaoStatus` {`MONTANDO`, `ENVIADA`, `ERRO`, `ENVIO_INCERTO`, `VAZIA`, `SOMBRA`};
    - `NotificacaoTipo` {`MANHA`, `AVULSA`}.
    - `Modo::atual(): Modo` lê a configuração.
  - Modelos em `sqlsrv_secondary`, sem timestamps, com cast para os enums e as datas. `GeradorLote` tem `belongsTo` para `GeradorNotificacao` e `GeradorCiclo`.

- [ ] **Passo 1:** teste `ConfigTest::test_padroes`. `config('gerador.notificar_lojas') === false`, `config('gerador.modo') === 'sombra'`, `janela_inicio === '22:00'`, `origem_impressao === 'FILA'` e `Modo::atual() === Modo::SOMBRA`.
- [ ] **Passo 2:** rodar o teste. Esperado: FAIL.
- [ ] **Passo 3:** implementar. Acrescentar ao `.env.example` as chaves acima, com os valores padrão.
- [ ] **Passo 4:** rodar o teste. Esperado: PASS.
- [ ] **Passo 5:** commit.

### Tarefa 4: `GridPaper` (M6), recebendo caminhos de JPEG (parte do M1)

**Arquivos:**
- Criar: `app/Services/Paper/GridPaper.php`, `tests/Unit/Paper/GridPaperTest.php`, `tests/fixtures/etiqueta.jpg` (JPEG pequeno gerado com GD no próprio teste, se não houver)
- Modificar: `PdfPaper.php`, `LabelPaper.php`, `TinyPaper.php`, `Contracts/PaperInterface.php`

**Interfaces:**
- Produz:
  - `PaperInterface::generate(array $imagePaths, string $filename): string`: caminhos absolutos de arquivos JPEG, um por etiqueta (repetidos para as cópias); devolve o nome do PDF;
  - `GridPaper` abstrata com:
    - `abstract protected function cellPosition(int $pos): array` (`[x, y]`);
    - `abstract protected function perPage(): int`;
    - `abstract protected function cellSize(): array` (`[w, h]`);
    - `protected function onPage(\FPDF $pdf): void {}` como gancho;
    - `protected function autoPageBreak(): bool`.
  - Cada formato mantém as constantes atuais.

- [ ] **Passo 1:** **antes de refatorar**, escrever `test_posicoes_identicas_ao_atual` para os três formatos. Fixar como literais as posições (x, y) das células 0 até `perPage - 1` e o `perPage`, calculados pelas classes atuais com reflexão (`cellPosition`; no `TinyPaper`, `imagePosition` se for o que o `generate` usa). Rodar e conferir que passa **no código atual**.
- [ ] **Passo 2:** escrever:
  - `test_gera_pdf_a_partir_de_caminhos`: 10 caminhos para o mesmo JPEG; o PDF existe em `public_path('img')`, o nome casa com `print-…\.pdf` quando o `$filename` começa com `print-`, e nenhum arquivo `_tmp_` foi criado;
  - `test_numero_de_paginas`: `perPage + 1` imagens resultam em 2 páginas (contar `/Type /Page` no PDF).
  Usar `public_path` temporário como no `VisualizarPdfTest` (`usePublicPath` com `/dev/shm`).
- [ ] **Passo 3:** rodar. Esperado: os testes novos falham; o de posições passa.
- [ ] **Passo 4:** implementar o `GridPaper` com o laço de páginas e imagens (`Image($path, $x, $y, $w, $h, 'JPEG')`). O FPDF reaproveita a imagem pelo caminho, então as cópias não duplicam o arquivo. Reduzir os três formatos às constantes e aos métodos abstratos. Remover os `saveTempImage`. O `drawGrid` do `TinyPaper` continua comentado como está, no gancho `onPage`.
- [ ] **Passo 5:** rodar. Esperado: PASS, inclusive o de posições.
- [ ] **Passo 6:** commit `":refactor GridPaper: PDFs a partir de caminhos JPEG, sem arquivo temporário"`.

### Tarefa 5: `GenerateImage` com cache `.jpg` e janela deslizante (M1 + M2)

**Arquivos:**
- Modificar: `app/Services/TemplatePlacas/GenerateImage.php`, `app/Services/Generetor/BatchLabelGenerator.php`, `app/Http/Controllers/GenerateImage.php`
- Teste: `tests/Unit/TemplatePlacas/GenerateImageTest.php`, `tests/Feature/GerarImagemApiTest.php`

**Interfaces:**
- Consome: `PaperInterface` (Tarefa 4).
- Produz:
  - `GenerateImage::__construct()` lê `config('gerador.cache_dir')`; o cache fica sempre ativo e `cacheIn()` sai;
  - `GenerateImage::aquecer(array $payloads): array{total:int, cached:int, downloaded:int, failed:int, falhas: array<string,string>}`, em que `falhas` é chave → mensagem;
  - `GenerateImage::caminhos(Payload $payload): Collection<int,string>`: um caminho absoluto `.jpg` por cópia (respeita `quantity`, mínimo 1), na ordem atual (agrupada por produto); baixa o que faltar; erro de API lança `RuntimeException`;
  - `BatchLabelGenerator::handle(...)` passa a usar `caminhos()` (mesma assinatura pública).

- [ ] **Passo 1:** testes com `Http::fake`:
  - `test_grava_jpeg_puro_no_cache`: a resposta é `{"status":"success","image":"data:image/jpeg;base64,<b64>"}` e o arquivo `<sha1>.jpg` contém os bytes decodificados, começando com `"\xFF\xD8\xFF"`;
  - `test_png_vira_jpeg_no_cache`: a resposta é PNG e o cache guarda JPEG;
  - `test_caminhos_repete_por_quantidade`: 2 produtos, quantidades 3 e 1, resultam em 4 caminhos, os 3 primeiros iguais;
  - `test_mesma_imagem_em_lojas_diferentes_um_pedido`: dois payloads que diferem só em `store` e `nameplate_label_printing` geram `Http::assertSentCount(1)`;
  - `test_falha_num_item_nao_impede_os_outros`: 3 corpos, o 2º com 500; os outros 2 ficam no cache e `falhas` tem 1;
  - `test_concorrencia_vem_da_config`: com `api_concorrencia = 2` e 5 corpos, os 5 são enviados.
- [ ] **Passo 2:** rodar. Esperado: FAIL.
- [ ] **Passo 3:** implementar. A janela deslizante usa `GuzzleHttp\Pool` com `concurrency` (pegar o cliente Guzzle pelo `Http::buildClient()` ou equivalente no Laravel 13, para o `Http::fake` continuar funcionando; se o fake não alcançar o `Pool`, usar o `Http::pool` do Laravel com concorrência, se a 13.3 tiver).
  - O callback de sucesso grava `<chave>.jpg` (tmp + rename, como hoje).
  - A chave continua `sha1(json_encode($body))`, sem `store`, `nameplate_label_printing` e `quantity`.
  - Timeout de `config('gerador.api_timeout')`.
- [ ] **Passo 4:** `tests/Feature/GerarImagemApiTest::test_rota_api_continua_gerando_pdf`: POST na rota atual de geração com payload mínimo e `Http::fake`. A resposta tem `status=success` e `pdf` não nulo. O teste garante o contrato da rota manual.
- [ ] **Passo 5:** rodar tudo. Esperado: PASS.
- [ ] **Passo 6:** commit `":perf cache de imagens em JPEG e janela deslizante na API de templates"`.

### Tarefa 6: `LinhaResultado`, `PayloadBuilder` e `Folhas` (M4 + M7)

**Arquivos:**
- Criar: `app/Gerador/LinhaResultado.php`, `app/Gerador/PayloadBuilder.php`, `app/Gerador/Folhas.php`, `tests/Unit/Gerador/PayloadBuilderTest.php`, `tests/Unit/Gerador/FolhasTest.php`
- Modificar: `app/Dto/Payload.php` (`withClubMaxPrice` com `array_flip` + `isset`)

**Interfaces:**
- Produz:
  - `LinhaResultado::COLUNAS`: a lista de colunas lidas da `ETIQUETA_PLACAS_RESULTADO`. São as que o `StorePapersGenerator::payload()` e o `NotificationPaperQuery` usam, mais `ID`, `LOJA`, `IMPRESSAO_ETIQUETA_PLACA`, `CRIADO_EM`, `TIPO_FOLHA` e `COR_PLANO_FUNDO`;
  - `LinhaResultado::normalizar(object $linha): object`: as mesmas transformações de hoje em `DailyProductsQuery::getDailyProducts()` (`TIPO_TEMPLATE` por `ID_TEMPLATE`, `PRECO_PROMOCAO_ORIGINAL`, `TypePages::precoPromocao`, `DATA_FINAL ??= DATA_VALIDADE_PRODUTO`);
  - `PayloadBuilder::grupos(Collection $linhas): Collection`: chave `ID_TEMPLATE_LOJA_PROCFIT_TIPO`, como hoje;
  - `PayloadBuilder::payload(Collection $grupo): Payload`: o mesmo mapeamento de `StorePapersGenerator::payload()`. O clube vem das próprias linhas (`PROCFIT_TIPO === 'PROMOCLUBE'`), **sem consulta**;
  - `PayloadBuilder::precoGondola(object $linha): ?string`: o mesmo valor do `sail_price` (`PRECO_VENDA ?: PRECO_MAXIMO`, com vírgula);
  - `Folhas::deLinhas(Collection $linhas): Collection`: a mesma saída de `NotificationPaperQuery::getPapersByRequest()` (`tipo_folha`, `cor`, `cor_nome`, `promocao`, `tipo`), com o mesmo `unique`.

- [ ] **Passo 1:** testes:
  - `test_payload_igual_ao_atual`: as mesmas linhas passadas pelo `StorePapersGenerator::payload()` atual (via reflexão) e pelo `PayloadBuilder::payload()` dão `toArray()` igual. Incluir uma linha `PROMOCLUBE`: o atual consulta `ClubProductsQuery` com a fábrica no SQLite; o novo, não;
  - `test_payload_nao_consulta_banco`: zero queries com `DB::listen`;
  - `test_folhas_igual_ao_atual`: `Folhas::deLinhas` contra `NotificationPaperQuery::getPapersByRequest` sobre os mesmos dados de fábrica;
  - `test_preco_gondola_cai_no_maximo`: `PRECO_VENDA` nulo e `PRECO_MAXIMO` 12.5 resultam em `'12,5'`.
- [ ] **Passo 2:** rodar. Esperado: FAIL.
- [ ] **Passo 3:** implementar, extraindo do código atual sem mudar regra.
- [ ] **Passo 4:** rodar. Esperado: PASS.
- [ ] **Passo 5:** commit.

### Tarefa 7: Leitura do lote

**Arquivos:**
- Criar: `app/Gerador/LoteQuery.php`, `tests/Feature/Gerador/LoteQueryTest.php`

**Interfaces:**
- Consome: `LinhaResultado` (Tarefa 6), `GeradorLote` (Tarefa 3).
- Produz:
  - `LoteQuery::linhas(GeradorLote $lote): Collection`: linhas normalizadas com `IMPRESSAO_ETIQUETA_PLACA = LOTE_ERP` e `LOJA = LOJA`, `PROCFIT_TIPO <> PRODUTOS_PV`, `ID_TEMPLATE` não nulo, colunas `LinhaResultado::COLUNAS`;
  - `LoteQuery::linhasDeVarios(Collection $lotes): Collection`: o mesmo para vários lotes da mesma loja, numa consulta por bloco de 2.000;
  - `LoteQuery::liberarAPartir(Collection $linhas, CarbonImmutable $publicadoEm): CarbonImmutable`: menor `DATA_INICIAL` das linhas que não são gôndola, ou a data de publicação se só houver gôndola.

- [ ] **Passo 1:** testes:
  - `test_le_so_o_lote_e_a_loja`: lote 500 na loja 8 com 3 linhas, lote 500 na loja 9 com 1 e lote 501 na loja 8 com 1 → 3 linhas;
  - `test_ignora_pv_e_sem_template`;
  - `test_liberar_a_partir_promocao_futura`: `DATA_INICIAL` daqui a 3 dias resulta nessa data;
  - `test_liberar_a_partir_so_gondola`: resulta na data de publicação.
- [ ] **Passo 2:** rodar. Esperado: FAIL.
- [ ] **Passo 3:** implementar.
- [ ] **Passo 4:** rodar. Esperado: PASS.
- [ ] **Passo 5:** commit.

### Tarefa 8: Job `PrepararLote`

**Arquivos:**
- Criar: `app/Jobs/PrepararLote.php`, `tests/Feature/Gerador/PrepararLoteTest.php`

**Interfaces:**
- Consome: `LoteQuery`, `PayloadBuilder`, `GenerateImage::aquecer`.
- Produz: o job `PrepararLote(int $loteId)`, que implementa `ShouldQueue` com fila `preparar`, `$tries = config('gerador.tentativas_max')` e `backoff()` da configuração. Efeito:
  - `PREPARADO` e `PREPARADO_EM`, com `LIBERAR_A_PARTIR`;
  - ou `SEM_ITENS`;
  - ou `ERRO` com `ERRO_MSG` e `TENTATIVAS + 1`; relança se ainda tiver tentativa.

- [ ] **Passo 1:** testes com `Http::fake`:
  - `test_prepara_e_aquece_cache`: o status fica `PREPARADO` e os arquivos `.jpg` existem;
  - `test_sem_linhas_vira_sem_itens`;
  - `test_falha_na_api_vira_erro_e_conta_tentativa` (foco da revisão, item 4);
  - `test_nao_grava_requisicoes`: `REQUISICOES_GERADOR_PLACAS` continua com 0 linhas;
  - `test_lote_ja_preparado_nao_refaz`: o job rodado duas vezes faz uma só chamada à API.
- [ ] **Passo 2:** rodar. Esperado: FAIL.
- [ ] **Passo 3:** implementar. Ao começar, o job confere o status e só segue de `PREPARANDO`.
- [ ] **Passo 4:** rodar. Esperado: PASS.
- [ ] **Passo 5:** commit.

### Tarefa 9: `Consolidador` (puro)

**Arquivos:**
- Criar: `app/Gerador/Consolidador.php`, `app/Gerador/Consolidacao.php` (DTO readonly), `tests/Unit/Gerador/ConsolidadorTest.php`

**Interfaces:**
- Consome: `PayloadBuilder::precoGondola`.
- Produz:
  - `Consolidador::consolidar(Collection $linhas, array $vigente, CarbonImmutable $hoje): Consolidacao`, em que `$vigente` é `array<string,string>` com chave `"PRODUTO|ID_TEMPLATE"` e valor o preço já liberado;
  - `Consolidacao` com:
    - `linhas: Collection` (as que vão para o PDF);
    - `descartadas: array<int,string>` (`ID` → motivo `SUBSTITUIDA` | `PRECO_IGUAL` | `FORA_DE_VIGENCIA` | `ID_REPETIDO`);
    - `lotesSubstituidos(Collection $lotes): array<int>`, os `LOTE_ID` sem nenhuma linha em `linhas`.

- [ ] **Passo 1:** testes:
  - `test_gondola_fica_so_a_mais_recente`: o produto 1030335 no template 95 com `ID` 10, 20 e 30 (preços 49,90, 52,90 e 55,90) fica só no 30;
  - `test_gondola_templates_diferentes_nao_se_engolem`: o mesmo produto nos templates 94 e 95 mantém as 2 linhas;
  - `test_gondola_preco_igual_ao_liberado_nao_sai`;
  - `test_gondola_sem_preco_venda_compara_maximo` (foco da revisão, item 3);
  - `test_promocao_fora_de_vigencia_descartada`: `DATA_FINAL` ontem é descartada; `DATA_INICIAL` amanhã, também;
  - `test_promocao_vigente_sai_uma_vez_por_id`: o mesmo `ID` em dois lotes sai 1 vez;
  - `test_lote_todo_descartado_e_substituido`.
- [ ] **Passo 2:** rodar. Esperado: FAIL.
- [ ] **Passo 3:** implementar. As comparações de data usam `CarbonImmutable` com `startOfDay`.
- [ ] **Passo 4:** rodar. Esperado: PASS.
- [ ] **Passo 5:** commit.

### Tarefa 10: `RegraLiberacao` (puro)

**Arquivos:**
- Criar: `app/Gerador/RegraLiberacao.php`, `tests/Unit/Gerador/RegraLiberacaoTest.php`

**Interfaces:**
- Produz:
  - `RegraLiberacao::__construct(string $janelaInicio)` (`'22:00'`);
  - `RegraLiberacao::liberavel(CarbonImmutable $publicadoEm, CarbonImmutable $liberarAPartir, string $horaLoja, ?CarbonImmutable $fimPrimeiroCicloAposH, CarbonImmutable $agora): bool`, em que `$fimPrimeiroCicloAposH` é o `FIM` do primeiro ciclo concluído com `INICIO >=` hoje às H, ou nulo se ainda não houver;
  - `RegraLiberacao::tipo(CarbonImmutable $publicadoEm, string $horaLoja, CarbonImmutable $agora): NotificacaoTipo`: `MANHA` se o lote foi publicado dentro da janela que termina no H de hoje; senão, `AVULSA`.

  A regra é a da seção 8.4 da spec:
  - lote dentro da janela [22:00 de D-1, H de D) só é liberável se `$fimPrimeiroCicloAposH` não for nulo;
  - lote fora da janela é liberável na hora;
  - sempre exige `liberarAPartir <= hoje`.

- [ ] **Passo 1:** testes, com `agora` fixo:
  - `test_lote_da_noite_retido_antes_do_ciclo_das_7`: publicado às 23:00, agora 07:02, sem ciclo → `false`;
  - `test_lote_da_noite_libera_apos_ciclo_das_7`: com ciclo 07:00–07:04 → `true` e tipo `MANHA`;
  - `test_lote_do_dia_libera_na_hora`: publicado às 10:00 → `true` e `AVULSA`;
  - `test_lote_18h_sai_na_hora`: publicado às 18:30 → `true` (D3);
  - `test_virada_do_dia` (foco da revisão, item 5): 23:50 e 00:05 retidos até o ciclo das 07:00 e ambos `MANHA`;
  - `test_loja_24h_hora_2`: H = 02:00, publicado às 23:00, ciclo 02:00–02:03 → libera e é `MANHA`; publicado às 03:00 → `AVULSA`;
  - `test_promocao_futura_nao_libera`: `liberarAPartir` amanhã → `false`.
- [ ] **Passo 2:** rodar. Esperado: FAIL.
- [ ] **Passo 3:** implementar.
- [ ] **Passo 4:** rodar. Esperado: PASS.
- [ ] **Passo 5:** commit.

### Tarefa 11: `MontadorLoja` e job `LiberarLoja` (M3, M5)

**Arquivos:**
- Criar: `app/Gerador/MontadorLoja.php`, `app/Jobs/LiberarLoja.php`, `tests/Feature/Gerador/LiberarLojaTest.php`
- Modificar: `app/Services/RequestLogger/RequestLogger.php` (`DB::connection('sqlsrv_secondary')->transaction`), `app/Enums/PrintOrigin.php` (acrescentar `FILA = 'FILA'`; o valor gravado vem de `config('gerador.origem_impressao')`)

**Interfaces:**
- Consome: `LoteQuery::linhasDeVarios`, `Consolidador`, `RegraLiberacao`, `PayloadBuilder`, `BatchLabelGenerator`, `RequestLogger`, `Folhas`, `EnvioNotificacao` (Tarefa 12).
- Produz:
  - `LiberarLoja(int $loja)`: `ShouldQueue`, `ShouldBeUnique` (`uniqueId = loja`), fila `liberar`;
  - `MontadorLoja::reservar(int $loja, CarbonImmutable $agora): ?GeradorNotificacao`: cria a notificação `MONTANDO` com o tipo e grava `NOTIFICACAO_ID` nos lotes liberáveis com `UPDATE ... WHERE NOTIFICACAO_ID IS NULL AND STATUS = 'PREPARADO' AND LOTE_ID IN (...)`. Tudo numa transação em `sqlsrv_secondary`: se o `UPDATE` não afetou nenhuma linha, faz rollback (a notificação não chega a existir) e devolve `null`;
  - `MontadorLoja::montar(GeradorNotificacao $n): array{registros: array, gondola: array}`: consolida, gera os PDFs (em produção em `public/img` via `BatchLabelGenerator`; em sombra em `config('gerador.sombra_dir')`, sem `RequestLogger`), grava `GERADOR_LOTE_REQUISICOES`, marca `SUBSTITUIDO` e grava o log M3 conforme `config('gerador.log_impressoes')`;
  - `registros` tem o formato que a view `notification-content` espera (`paths`, `folhas`).

- [ ] **Passo 1:** testes com `Http::fake`, `Fabrica` e um `NotificationSender` falso no container:
  - `test_manha_gera_uma_notificacao_com_gondola_consolidada`: 3 lotes da noite com o mesmo produto de gôndola resultam em 1 notificação `ENVIADA`, 1 linha de gôndola no `_PRODUTOS` (o ID mais recente), 2 lotes `SUBSTITUIDO` e 1 `LIBERADO`;
  - `test_requisicao_compativel_com_pricehub`: `ORIGEM_IMPRESSAO = 'FILA'`, `_PRODUTOS.ETIQUETA_PLACAS_RESULTADO_ID` preenchido e o nome em `CAMINHOS` casando com a regex `print-*`;
  - `test_duas_execucoes_concorrentes_uma_notificacao` (foco da revisão, item 1): duas chamadas a `reservar` seguidas; a segunda devolve `null`;
  - `test_lote_que_chega_durante_a_montagem_fica_para_a_proxima` (foco da revisão, item 2);
  - `test_avulsa_nao_leva_pendentes` e `test_manha_leva_pendentes`;
  - `test_modo_sombra_nao_grava_requisicoes_nem_notifica`: status `SOMBRA`, `REQUISICOES_GERADOR_PLACAS` vazia, PDFs em `sombra_dir` e `GERADOR_GONDOLA_VIGENTE` vazia;
  - `test_consultas_nao_crescem_com_requisicoes` (M4): o número de queries com `DB::listen` é igual para 2 e para 6 grupos;
  - `test_log_compacto` (M3): uma linha por requisição em `LOG_IMPRESSOES_PLACAS`, sem quebra de linha no JSON;
  - `test_request_logger_transacao_na_conexao_certa` (M5): uma falha forçada no insert dos produtos não deixa a requisição gravada.
- [ ] **Passo 2:** rodar. Esperado: FAIL.
- [ ] **Passo 3:** implementar o `MontadorLoja` e o `LiberarLoja::handle()`: `reservar` → `montar` → `EnvioNotificacao::enviar` → estados finais (8.5 da spec). Falha antes do envio desfaz a reserva (`NOTIFICACAO_ID = null` nos lotes, notificação `ERRO`).
- [ ] **Passo 4:** rodar. Esperado: PASS.
- [ ] **Passo 5:** commit.

### Tarefa 12: `EnvioNotificacao` e pendentes (M4)

**Arquivos:**
- Criar: `app/Gerador/EnvioNotificacao.php`, `tests/Feature/Gerador/EnvioNotificacaoTest.php`
- Modificar: `app/Query/PendingDownloadQuery.php` (uma consulta com `paths` + uma consulta em bloco das linhas de resultado para `Folhas::deLinhas`; não precisa de filtro de origem, porque a sombra não grava `REQUISICOES_*`), `app/Services/Notification/NotificationSender.php` (timeout configurável; `ConnectionException` sobe sem ser embrulhada)

**Interfaces:**
- Produz `EnvioNotificacao::enviar(GeradorNotificacao $n, array $registros, bool $comPendentes): void`. **Primeiro confere as duas chaves (modo `producao` e `notificar_lojas` `true`); sem elas, marca `SOMBRA` e não chama o sender.** Efeitos:
  - resposta 2xx → `ENVIADA`, `ENVIADA_EM`, `RESPOSTA`; lotes `LIBERADO`; `GERADOR_GONDOLA_VIGENTE` atualizada (upsert);
  - resposta 4xx/5xx → `ERRO` e `TENTATIVAS + 1`; relança para o retry reenviar **sem remontar**. O job, ao rodar de novo, vê a notificação `ERRO` com registros gravados e só reenvia;
  - timeout ou conexão → `ENVIO_INCERTO`, sem relançar.
  - Nunca envia uma notificação que já está `ENVIADA`.

- [ ] **Passo 1:** testes com `Http::fake`:
  - `test_sem_as_duas_chaves_nunca_envia`: as combinações (sombra, false), (sombra, true) e (producao, false) resultam em `Http::assertNothingSent()` e status `SOMBRA`;
  - `test_sucesso_marca_enviada_e_atualiza_gondola`;
  - `test_erro_500_reenvia_sem_remontar`: na 2ª execução, o número de PDFs em `public/img` não muda e o envio acontece;
  - `test_timeout_vira_envio_incerto_sem_reenvio`;
  - `test_enviada_nao_reenvia`;
  - `test_pendentes_uma_consulta_por_bloco`: 5 requisições pendentes, número de queries constante.
- [ ] **Passo 2:** rodar. Esperado: FAIL.
- [ ] **Passo 3:** implementar. Verificar no código do serviço de notificação (`notificacao_http`, outro repositório) se ele aceita chave de idempotência. Se aceitar, enviar `NOTIFICACAO_ID` e tratar o timeout como erro com reenvio; se não, manter `ENVIO_INCERTO`. Registrar a conclusão no commit.
- [ ] **Passo 4:** rodar. Esperado: PASS.
- [ ] **Passo 5:** commit.

### Tarefa 13: Scheduler, vigia, limpeza e comandos de operação

**Arquivos:**
- Criar: `app/Console/Commands/Gerador/Despachar.php` (`gerador:despachar`), `Vigia.php` (`gerador:vigia`), `LimparCache.php` (`gerador:limpar-cache`), `Status.php` (`gerador:status`), `Reenviar.php` (`gerador:reenviar`), `tests/Feature/Gerador/ComandosTest.php`
- Modificar: `routes/console.php`

**Interfaces:**
- Produz:
  - `gerador:despachar`:
    - marca `PENDENTE` (e `ERRO` com `TENTATIVAS < tentativas_max`) como `PREPARANDO` com `UPDATE` condicional e despacha `PrepararLote`;
    - para cada loja ativa com lote `PREPARADO` liberável e `NOTIFICACAO_ID` nulo, despacha `LiberarLoja`;
    - reenvia as notificações `ERRO` com registros gravados;
    - **lojas inativas:** lotes delas vão para `SEM_ITENS` com o motivo;
  - `gerador:vigia`: registra no log (canal `stack`, nível `alert`) cada situação da spec 8.2 item 3, uma linha por situação, com `loja`, `lote_id` e `minutos`. Uma vez por manhã, quando todas as lojas com H passado estiverem `ENVIADA` ou atrasadas há mais de `atraso_min`, registra o resumo da spec 8.8 (lojas notificadas até H + 15 min, atrasadas, tempo total);
  - `gerador:limpar-cache`: apaga **só** arquivos `*.jpg` de `config('gerador.cache_dir')` com `fileatime` acima de 7 dias e devolve a contagem. É limpeza da própria aplicação, prevista na spec;
  - `gerador:status {--loja=} {--data=}`: tabela de lotes por status e notificações;
  - `gerador:reenviar {notificacao}`: reenvia uma `ENVIO_INCERTO` depois da conferência humana;
  - agenda: `despachar` a cada minuto com `withoutOverlapping()`; `vigia` a cada 5 min; `limpar-cache` diário às 03:00.

- [ ] **Passo 1:** testes:
  - `test_despachar_marca_e_enfileira` (`Queue::fake`);
  - `test_despachar_nao_duplica_preparacao`: dois `despachar` seguidos enfileiram 1 job por lote;
  - `test_vigia_alerta_loja_atrasada`: `Log::spy` às 07:25 com lote da noite não liberado;
  - `test_limpar_cache_so_arquivos_velhos`: um `.jpg` velho e um novo; apaga 1 e mantém o outro e qualquer arquivo que não seja `.jpg`;
  - `test_reenviar_so_envio_incerto`;
  - `test_agenda_registrada`: `Schedule` contém os três comandos com as frequências acima.
- [ ] **Passo 2:** rodar. Esperado: FAIL.
- [ ] **Passo 3:** implementar.
- [ ] **Passo 4:** rodar. Esperado: PASS.
- [ ] **Passo 5:** commit.

### Tarefa 14: Containers

**Arquivos:**
- Modificar: `docker-compose.yaml`, `.env.example`

**Interfaces:**
- Produz:
  - serviço `gerador_placas_scheduler`: mesma imagem do `gerador_placas_php`, `command: php artisan schedule:work`;
  - serviço `gerador_placas_worker`: mesma imagem, `command: php artisan queue:work --queue=liberar,preparar --max-time=3600 --memory=512`, `deploy.replicas: 3`, `restart: unless-stopped`.
  - O cache fica em `storage/app/cache-imagens`, dentro do volume do projeto (`./:/var/www/html/`), e é compartilhado entre os serviços.
  - `.env.example` ganha `QUEUE_CONNECTION=database`, `DB_QUEUE_CONNECTION=sqlsrv_secondary` e `CACHE_STORE=database` com `DB_CACHE_CONNECTION=sqlsrv_secondary`, para os locks do `ShouldBeUnique`.

- [ ] **Passo 1:** rodar `docker compose config -q`. Esperado: sem erro.
- [ ] **Passo 2:** commit `":infra scheduler e workers da fila do gerador"`.

### Tarefa 15: Correção da junção da reimpressão (Fase 0 da spec)

**Arquivos:**
- Modificar: `app/Http/Controllers/Concerns/RecoversPdfData.php` (`buildPdfQuery`)
- Teste: `tests/Feature/RecoverPdfJoinTest.php`

- [ ] **Passo 1:** teste `test_reimpressao_liga_pelo_id_da_linha`. Duas linhas de resultado em que o `IMPRESSAO_ETIQUETA_PLACA` de uma é igual ao `ID` da outra; a consulta devolve só o produto certo da requisição. Rodar. Esperado: FAIL no código atual.
- [ ] **Passo 2:** trocar `C.IMPRESSAO_ETIQUETA_PLACA` por `C.ID` na junção com `ETIQUETA_PLACAS_RESULTADO_ID`, no mesmo padrão do commit `57ccb2d`.
- [ ] **Passo 3:** rodar. Esperado: PASS.
- [ ] **Passo 4:** commit `":fix reimpressão liga o produto pelo ID da linha de resultado"`.

### Tarefa 16: Runbook, qualidade e roteiro de validação

**Arquivos:**
- Criar: `docs/runbook-gerador-fila.md`

- [ ] **Passo 1:** escrever o runbook seguindo a seção 11 da spec, com os comandos prontos em blocos `bash` e a ordem dos scripts de `database/sql/`. Cobrir:
  - **sombra** (`GERADOR_MODO=sombra`, script 030 com `@MODO='SOMBRA'`, como comparar com o timer usando o 090);
  - **virada** (desligar o timer, 032, 031, 040 se D1 for aprovado, 030 com `PRODUCAO`, `GERADOR_MODO=producao`);
  - **volta atrás** (099 e religar o timer);
  - **roteiro de validação da manhã seguinte:** onde ir, o que fazer e o que deve aparecer, com horário e valores.
- [ ] **Passo 2:** rodar `/qualidade` e anexar o veredito ao runbook. Gate que estiver `NÃO MEDIDO` deixa o resultado `PASSA (parcial)`.
- [ ] **Passo 3:** rodar a suíte inteira com `scripts/testar.sh`. Esperado: PASS.
- [ ] **Passo 4:** commit.

---

## Fora deste plano

- **Fase 3 da spec** (remover `products:recover`, `DailyProductsQuery`, `DailyProductsControl`, a tabela de controle, o timer e o script): é outro plano, depois de 2 semanas estável e com o ok do Lucas para apagar.
- **D1, D2 e D3:** o plano entrega os scripts e a configuração. Aplicar o D1 e mudar o valor de `FILA` ou da janela depende da decisão.
- **API de templates devolver JPEG em binário (M7, opcional):** é de outro projeto.
