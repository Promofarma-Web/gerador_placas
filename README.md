# Gerador de placas

Serviço Laravel que gera os PDFs de **etiquetas de gôndola** e **placas promocionais** de cada loja a partir das
mudanças de preço do ERP, e avisa a loja pela intranet.

- [1. O que é](#1-o-que-é)
- [2. Como funciona hoje e como funciona a fila nova](#2-como-funciona-hoje-e-como-funciona-a-fila-nova)
- [3. Segurança das notificações](#3-segurança-das-notificações)
- [4. Estrutura do código](#4-estrutura-do-código)
- [5. API e rotas](#5-api-e-rotas) (inclui a [API do PriceHub](#api-do-pricehub))
- [6. Comandos artisan](#6-comandos-artisan)
- [7. Containers e deploy](#7-containers-e-deploy)
- [8. Configuração](#8-configuração)
- [9. Banco de dados](#9-banco-de-dados)
- [10. Testes](#10-testes)
- [11. Operação](#11-operação)
- [12. Decisões em aberto](#12-decisões-em-aberto)

---

## 1. O que é

O gerador recebe do ERP as linhas de etiquetas e placas criadas para cada loja, monta os PDFs (consultando a API de
templates promocionais para desenhar cada etiqueta) e notifica **cada loja uma única vez**, pela intranet, com um link
de download por tipo de folha:

| Folha | Para que serve |
|---|---|
| **Branca** | troca de preço |
| **Amarela** | promoção |
| **Rosa** | PromoClube |

O **PriceHub** agenda os preços. O job do ERP aplica as mudanças e gera as linhas de etiqueta/placa por loja
(`ETIQUETA_PLACAS_RESULTADO`); o gerador transforma essas linhas em PDF e em notificação. Os PDFs ficam em
`public/img` e são baixados pelas rotas `/download/{arquivo}` e `/img/{arquivo}.pdf`. As tabelas
`REQUISICOES_GERADOR_PLACAS*` continuam no mesmo formato, porque o PriceHub as lê.

O redesenho (fila por lote, liberação por loja) existe para acabar com três problemas do desenho antigo: etiqueta
repetida e com preço antigo, execuções de horas e execuções vazias ou pela metade. A justificativa completa está na
spec `docs/superpowers/specs/2026-12-16-redesenho-gerador-placas-design.md`.

## 2. Como funciona hoje e como funciona a fila nova

### Caminho antigo (ainda em produção até a virada)

Um timer do systemd (`gerador-placas-recover.timer`: **07:15, 07:30**, 08:45, 12:00, 15:00, 18:00 e 22:00) roda
`/usr/local/bin/recuperar-produtos.sh`, que chama `php -d memory_limit=1024M artisan products:recover --loja=N
--agrupar --paralelo=1` loja a loja (1 a 110). O limite de 1 GB entrou em 18/12/2026 (backup do script em
`recuperar-produtos.sh.bak-20261218-mem`): com os 256 MB padrão, uma loja com ~2.500 imagens ou mais derrubava o
processo. A #50 corrigiu a causa (download em blocos, veja abaixo); o 1 GB fica como folga. O comando gera os PDFs e dispara os eventos e listeners de notificação (`NotifyStore`,
`NotifyStoreGrouped`). O timer e o script ficam **fora deste repositório**, no servidor. O script tem uma trava
`flock` (`/var/lock/recuperar-produtos.lock`), então duas execuções nunca rodam juntas. Para disparar à mão, use
`sudo systemctl start gerador-placas-recover.service`.

Os horários da manhã acompanham o job do ERP "GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS", que roda a cada 30 min
das 07:00 às 23:59. A primeira rodada do job termina até 07:11 na maioria dos dias, e no máximo às ~07:22:
- às **07:15** sai a primeira leva;
- às **07:30** entra o que atrasou.

Até 18/12/2026, a primeira execução do timer era às 07:00 e saía vazia.

Encadear o job do gerador no fim da "PRICING - Precificação Processamento" (01:00) foi **descartado** em
18/12/2026. Dois jobs rodam depois da precificação:
- o "Cancelamento Promocoes ERP", das 01:05 às 03:20 e a partir das 04:35;
- o "CRM - OPTIN PROMO CLUBE - CORRIGE PREÇOS CLUBE", das 06:00 às 07:00.

Uma placa gerada de madrugada sairia com promoção cancelada ou com o preço do Clube errado.

**Download das imagens.** A fase 1 do `products:recover` busca as imagens na API de templates com 16 pedidos
simultâneos (`TEMPLATE_API_MAX_CONCORRENCIA`), em blocos de `TEMPLATE_API_BLOCO` imagens (padrão 500). O
`Http::pool` do Laravel segura a resposta inteira de cada pedido (~100 KB em base64) até terminar; sem os blocos, a
memória crescia com o volume da loja. Teste de carga de 18/12/2026, loja 1, 5.000 imagens: 63 s às 14:09 e ~133 s
às 14:41. A velocidade depende da carga da API de templates, não do gerador. Cada PDF leva no máximo 300 etiquetas
(`BatchLabelGenerator::PER_PAPER`), então uma loja com muitas etiquetas recebe vários links na notificação.

**Cache de imagens.** A chave ignora a loja, o ID da linha e a quantidade: o mesmo produto, com o mesmo preço e o
mesmo template, vira uma imagem só. O cache dura um processo (`storage/app/image-cache/<uuid>`, apagado no fim). Como
o script do timer roda cada loja num processo, o timer não reaproveita imagem entre lojas; o `products:recover` sem
`--loja` reaproveita. Teste de 18/12: 10.004 etiquetas de duas lojas viraram 5.675 imagens.

### Caminho novo (fila por lote)

1. O job do ERP ganha um passo, **Publicar lotes do gerador**, que grava um registro por lote e loja em
   `GERADOR_LOTES` (e um ciclo em `GERADOR_CICLOS`).
2. O scheduler roda `gerador:despachar` **a cada minuto**. Ele marca lotes para preparação e despacha os jobs
   `PrepararLote` (fila `preparar`) e `LiberarLoja` (fila `liberar`).
3. `PrepararLote` aquece o cache de imagens do lote. Nunca grava requisições e nunca notifica.
4. Na hora de liberação da loja (padrão **07:00**), `LiberarLoja` consolida os lotes (fica só a última linha por
   placa), gera os PDFs, grava as requisições, move os PDFs para `public/img` e envia **uma** notificação por loja.
   Durante o dia, trocas de preço saem como notificação `AVULSA`; a da manhã é a `MANHA`.
5. O scheduler também roda `gerador:vigia` (alertas no log) e `gerador:limpar-cache`.

```mermaid
flowchart LR
    PH[PriceHub agenda preços] --> ERP[Job do ERP aplica preços e gera linhas de etiqueta]
    ERP --> PUB[Passo novo: publica lotes em GERADOR_LOTES]
    PUB --> DESP[gerador:despachar<br/>scheduler, todo minuto]
    DESP --> PREP[PrepararLote<br/>fila preparar: aquece cache de imagens]
    DESP --> LIB[LiberarLoja<br/>fila liberar: na hora de liberação da loja]
    PREP --> CACHE[(cache de imagens)]
    CACHE --> LIB
    LIB --> CONS[Consolidação: última linha por placa]
    CONS --> PDF[PDFs por tipo de folha]
    PDF --> REQ[(REQUISICOES_GERADOR_PLACAS)]
    PDF --> NOT{GERADOR_MODO=producao<br/>E NOTIFICAR_LOJAS=true?}
    NOT -- sim --> LOJA[Uma notificação por loja<br/>com um link por folha]
    NOT -- não --> SOMBRA[Registro SOMBRA: nada é enviado]
```

## 3. Segurança das notificações

> **Nada é enviado a uma loja a menos que `GERADOR_MODO=producao` E `GERADOR_NOTIFICAR_LOJAS=true`, as duas ao mesmo
> tempo.** O padrão é `sombra` / `false`. Em sombra, tudo roda (lotes, cache, PDFs), mas a notificação fica
> registrada como `SOMBRA` e nada chega à loja.

- **Reserva atômica.** Antes de enviar, o gerador reserva a notificação com um `UPDATE` atômico no banco. Dois
  workers nunca enviam a mesma notificação.
- **`ENVIO_INCERTO` nunca é reenviado sozinho.** Se o envio terminou em dúvida, só um humano decide, depois de
  conferir, com `gerador:reenviar`.
- **Dúvida x recusa.** Resposta 5xx ou tempo esgotado do serviço de notificação é **dúvida** (`ENVIO_INCERTO`: a
  loja pode ter recebido). Resposta 4xx é **recusa** (`ERRO`: o serviço rejeitou, pode voltar a tentar).
- Não deixe `GERADOR_MODO=producao` com `GERADOR_NOTIFICAR_LOJAS=false`: os lotes ficam presos em `PREPARADO` e o
  vigia alerta `gerador.vigia.bloqueado_notificar_lojas`.

Status de lote: `PENDENTE`, `PREPARANDO`, `PREPARADO`, `LIBERADO`, `SUBSTITUIDO`, `SEM_ITENS`, `ERRO`.
Status de notificação: `MONTANDO`, `ENVIADA`, `ERRO`, `ENVIO_INCERTO`, `VAZIA`, `SOMBRA`, `DESFEITA`.
O significado de cada um está na seção 5.3 do runbook.

## 4. Estrutura do código

Mapa completo e interativo: [`docs/arquitetura.html`](docs/arquitetura.html) (para pessoas),
[`docs/arquitetura.json`](docs/arquitetura.json) (para agentes) e
[`docs/arquitetura-dependencias.md`](docs/arquitetura-dependencias.md) (quem importa quem, com diagrama Mermaid).

| Pasta | Papel |
|---|---|
| `app/Console/Commands/Gerador/` | Comandos da fila nova: despachar, vigia, status, reenviar, limpar cache |
| `app/Console/Commands/RecoverProducts.php` | `products:recover`, o comando do caminho antigo |
| `app/Jobs/` | `PrepararLote` (aquece cache) e `LiberarLoja` (consolida, gera PDFs, notifica) |
| `app/Gerador/` | Regras da fila: lotes liberáveis, regra de liberação, consolidação, montagem por loja, envio e registro de notificações |
| `app/Models/Gerador/` | Modelos das tabelas `GERADOR_*` |
| `app/Enums/Gerador/` | Status de lote e de notificação, modo, tipo e origem |
| `app/Services/Generetor/` | Geração das folhas de etiquetas e dos PDFs por loja |
| `app/Services/Paper/` | Tipos de folha (grade, etiqueta, mini, PDF) e a fábrica |
| `app/Services/TemplatePlacas/` | Chamadas à API de templates promocionais que desenham cada etiqueta |
| `app/Services/Notification/` | Cliente do serviço de notificação da intranet e suas exceções |
| `app/Services/RequestLogger/` | Registro das requisições de impressão |
| `app/Http/Controllers/` | Controllers da API `api/*` (um por rota) |
| `app/Http/Middleware/` | `TokenAuth` (API legada, ainda órfão) e `TokenPriceHub` (API do PriceHub) |
| `app/PriceHub/`, `app/Http/Controllers/PriceHub/` | API só de leitura das placas geradas, consumida pelo PriceHub (`PlacasGeradasQuery`, `PlacasGeradas`) |
| `app/Query/` | Consultas de apoio (produtos do dia, PDFs por loja/promoção, downloads pendentes) |
| `app/Events/`, `app/Listeners/` | Eventos e listeners de notificação do caminho antigo |
| `app/Dto/`, `app/Rules/`, `app/Mail/` | Objetos de transporte, regra de validação e e-mail de falha do recover |
| `config/gerador.php` | Todas as chaves de configuração da fila |
| `database/sql/` | Scripts SQL rodados à mão no SSMS (seção 9) |
| `docs/` | Runbook, spec, qualidade e arquitetura |
| `scripts/testar.sh` | Roda a suíte de testes |
| `.docker/` | Dockerfile (PHP 8.3 com drivers `sqlsrv`) e configuração do nginx |

## 5. API e rotas

Rotas da API (prefixo `/api`, de `routes/api.php`):

| Método | Rota | Controller |
|---|---|---|
| POST | `/api/login` | `AuthController@login` |
| POST | `/api/create-log` | `CreateLog` |
| POST | `/api/generate-image` | `GenerateImage` |
| POST | `/api/print` | `GenerateImage@print` |
| GET | `/api/recoverFamilias` | `RecoverFamilias` |
| GET | `/api/recoverAllFamilias` | `RecoverAllFamilias` |
| GET | `/api/recoverPdf` | `RecoverPdf` |
| GET | `/api/recoverPdfByPromotion` | `RecoverPdfByPromotion` |
| GET | `/api/recoverPdfByStore` | `RecoverPdfByStore` |
| GET | `/api/recoverPdfTemplate` | `RecoverPdfTemplate` |
| GET | `/api/recoverPromotions` | `RecoverPromotions` |
| GET | `/api/recoverPromotionTypes` | `RecoverPromotionTypes` |
| GET | `/api/recoverTemplates` | `RecoverTemplates` |
| GET | `/api/recoverTemplatesProducts` | `RecoverTemplatesProducts` |
| GET | `/api/recoverTypePage` | `RecoverTypePage` |
| GET | `/api/pricehub/placas-geradas` | `PriceHub\PlacasGeradas` (token `TokenPriceHub`) |
| GET | `/api/pricehub/placas-geradas/{requisicao}` | `PriceHub\PlacasGeradas@detalhe` (token `TokenPriceHub`) |

As rotas legadas de `/api` **não têm autenticação**: o `TokenAuth` está órfão. A correção fica para uma PR própria.

### API do PriceHub

Contrato completo: [`docs/api-pricehub-placas-geradas.md`](docs/api-pricehub-placas-geradas.md). A API só lê: não gera,
não notifica e não marca download.

- **`GET /api/pricehub/placas-geradas?de=AAAA-MM-DD&ate=AAAA-MM-DD&loja[]=N`** lista o que já foi gerado. Cada registro
  é um PDF, a mesma linha da notificação da loja. O período vai até 7 dias e a lista até 500 lojas.
- **Campos do registro:** `origem` (`COMANDO` = timer, `PADRAO` = manual, `FILA` = fila nova), `baixado`, `etiquetas`
  (produtos), `impressoes` (cópias), `hora` (`HH:MM:SS`), `folhas[]` (tipo de folha, cor e tipo, como na notificação)
  e `pdfs[]` (link `/visualizar`).
- **`folhas[].origens[]`:** traz o lote do ERP (`lote_erp` = `IMPRESSAO_ETIQUETA_PLACA`), o `registro_controle` original
  e `registros[]`, com os números separados.
  - Na **gôndola** e no **PromoClube**, o `REGISTRO_CONTROLE` repete o lote.
  - Nas promoções (encarte e flexível), ele traz uma **lista**. Em 18/12, uma etiqueta trazia 9 a 12 números.
- **`GET /api/pricehub/placas-geradas/{requisicao}`** devolve o mesmo registro, com `produtos[]` em cada origem.
  Devolve 404 se a requisição não existe.
- **Lojas de teste ficam de fora** da listagem e do detalhe (404): `PRICEHUB_LOJAS_IGNORADAS`, padrão `1` (#51).
- **Respostas de erro:** 401 sem token ou com token errado; 422 para parâmetro inválido. O token vem de
  `PRICEHUB_API_TOKEN`. Se a chave estiver vazia, a rota fica fechada.

Rotas web (`routes/web.php`):

| Método | Rota | O que faz |
|---|---|---|
| GET | `/` | Página inicial padrão do Laravel |
| GET | `/download/{filename}` | Baixa o PDF de `public/img` e marca como baixado (`pdf.download`) |
| GET | `/img/{filename}` | Mesmo download, para links antigos já enviados (só `.pdf`); o nginx encaminha `/img/*.pdf` para o Laravel |
| GET | `/visualizar/{filename}` | Abre o PDF no navegador **sem** marcar download. Pode ir em iframe nas origens de `PDF_FRAME_ANCESTORS`. É o link que a API do PriceHub devolve |

Para conferir um PDF sem afetar a pendência da loja, use sempre `/visualizar`. O `/download` marca
`DOWNLOAD_REALIZADO = 'S'`.

## 6. Comandos artisan

| Comando | Opções | O que faz |
|---|---|---|
| `gerador:despachar` | nenhuma | Marca lotes para preparação, despacha `PrepararLote` e `LiberarLoja` e encerra os lotes de lojas inativas. Roda no scheduler a cada minuto, sem sobreposição |
| `gerador:vigia` | nenhuma | Registra no log os alertas da fila e o resumo da manhã. Roda a cada 5 minutos |
| `gerador:limpar-cache` | nenhuma | Apaga do cache de imagens os `.jpg` sem acesso há mais de 7 dias. Roda diariamente às 03:00 |
| `gerador:status` | `--loja=` (só esta loja), `--data=AAAA-MM-DD` (padrão: hoje) | Mostra os lotes por status e as notificações do dia |
| `gerador:reenviar {notificacao}` | `--confirmar` | Reenvia uma notificação `ENVIO_INCERTO` depois da conferência humana. Sem `--confirmar`, só mostra o que seria enviado |
| `products:recover` | `--loja=` (lojas separadas por vírgula), `--quantity=` (etiquetas por folha, padrão 25), `--paralelo=` (lojas ao mesmo tempo, padrão 3), `--agrupar` (uma notificação por loja), `--todos` (gera de novo todos os produtos) | Comando do caminho antigo, chamado pelo timer até a virada |

## 7. Containers e deploy

O `docker-compose.yaml` do repositório descreve os serviços (todos montam o projeto em `/var/www/html`), mas
**em produção eles rodam pelo compose de `/var/docker/nginx`** (projeto `nginx`, rede `nginx_server-network`),
o mesmo do proxy da frente. Ver "Containers" no topo do runbook.

| Serviço | Papel |
|---|---|
| `gerador_placas_php` | PHP-FPM da aplicação |
| `gerador_placas_http` | nginx 1.29. O acesso público é pelo proxy `nginx` (80/443). No servidor, ele publica a porta **8383**, e os testes locais usam `http://localhost:8383` (a 8181 do compose do repositório é de outro app) |
| `gerador_placas_scheduler` | `php artisan schedule:work`: despachante, vigia e limpeza de cache |
| `gerador_placas_worker` | `php artisan queue:work --queue=liberar,preparar --max-time=3600 --memory=512`, **3 réplicas**; `liberar` tem prioridade sobre `preparar` |

- A fila usa o driver `database`, na conexão `sqlsrv_secondary` (`DB_QUEUE_CONNECTION`); o cache (locks) também.
- O cache de imagens fica em `storage/app/cache-imagens`, dentro do volume do projeto, compartilhado entre as réplicas.
- Um deploy derruba o job em andamento; o despachante recupera o lote na rodada seguinte.
- O código fica em `srv-ubuntu`, em `/var/docker/nginx/apps/gerador_placas` (onde se faz o `git pull`). Os
  containers são do compose de `/var/docker/nginx`: use `docker exec`/`docker restart` pelo nome, e `docker compose`
  só dentro de `/var/docker/nginx`, sempre com o nome do serviço (runbook, seções 1.1, 2.2 e 3.8).
- Reiniciar o `gerador_placas_http` muda o IP dele: recarregue o proxy logo depois (`docker exec nginx nginx -t` e
  `docker exec nginx nginx -s reload`), senão o site inteiro responde `502`.
- Não use `php artisan optimize:clear` nem `cache:clear` em produção: o cache aponta para o banco do ERP.
- O README apenas documenta; subir, reiniciar ou parar containers é feito pelo operador, seguindo o runbook.

## 8. Configuração

O `.env` real é **editado à mão** por quem opera. O repositório só traz o modelo `.env.example`, sem segredos.
Chaves relevantes (nomes e significado; `config/gerador.php` tem os padrões):

| Chave | Significado |
|---|---|
| `GERADOR_MODO` | `sombra` (padrão) ou `producao` |
| `GERADOR_NOTIFICAR_LOJAS` | Segunda chave do envio: só notifica com modo `producao` **e** esta chave `true` |
| `GERADOR_ORIGEM_IMPRESSAO` | Valor gravado como origem das impressões geradas pela fila (`FILA`) |
| `GERADOR_JANELA_INICIO` | Hora (`HH:MM`) em que começa a retenção dos lotes para a liberação da manhã (padrão `22:00`) |
| `GERADOR_JOB_TIMEOUT` | Tempo máximo, em segundos, de uma execução de `PrepararLote` (padrão 600) |
| `DB_QUEUE_RETRY_AFTER` | Segundos até a fila reentregar um job; precisa ser maior que `GERADOR_JOB_TIMEOUT` |
| `DB_QUEUE_CONNECTION` | Conexão da tabela de jobs (`sqlsrv_secondary`) |
| `QUEUE_CONNECTION` | Driver da fila (`database`) |
| `DB_CACHE_CONNECTION` | Conexão do cache em banco (locks de `ShouldBeUnique`) |
| `TEMPLATE_API_MAX_CONCORRENCIA` | Chamadas simultâneas à API de templates (padrão 16) |
| `TEMPLATE_API_BLOCO` | Imagens por bloco de download (padrão 500); a memória do processo fica no tamanho de um bloco |
| `GERADOR_LOG_IMPRESSOES` | `compacto` (padrão) ou `desligado` |
| `GERADOR_VIGIA_CICLO_INICIO`, `GERADOR_VIGIA_CICLO_FIM` | Janela (`HH:MM`) em que o vigia alerta ciclo do job do ERP atrasado; padrão o dia todo |
| `NOTIFICATION_TIMEOUT` | Timeout, em segundos, do serviço de notificação (padrão 30) |
| `DB_*` e `DB_*_SECONDARY` | Conexões `sqlsrv` e `sqlsrv_secondary` (host, porta, banco, usuário, senha) |
| `APP_TOKEN`, `APP_TOKEN_EXPIRATION` | Token da API, gravado pelo login |
| `PRICEHUB_API_TOKEN` | Token Bearer da API do PriceHub (`openssl rand -hex 32`); vazio = rota fechada |
| `PRICEHUB_LOJAS_IGNORADAS` | Lojas fora da API do PriceHub, separadas por vírgula (padrão `1`, a loja de teste) |
| `PDF_FRAME_ANCESTORS` | Origens que podem abrir `/visualizar` em iframe, separadas por espaço |
| `APP_ENV`, `APP_DEBUG` | Em produção: `production` e `false` desde 18/12/2026. Com `local`, a trava das migrations da fila contra rollback não funciona. Com `APP_DEBUG=true`, todo erro devolve o trace |

Em produção, até a virada, ficam `GERADOR_MODO=sombra` e `GERADOR_NOTIFICAR_LOJAS=false`.

## 9. Banco de dados

Duas conexões SQL Server:

| Conexão | Uso |
|---|---|
| `sqlsrv` (`DB_*`) | Banco do ERP (`PBS_PROMOFARMA_DADOS`): origem das linhas de etiqueta/placa |
| `sqlsrv_secondary` (`DB_*_SECONDARY`) | Banco do gerador (`PROMOFARMA_API`): requisições, tabelas `GERADOR_*`, fila de jobs e cache |

Tabelas novas (criadas pelo `010`): `GERADOR_LOJAS` (hora de liberação por loja), `GERADOR_CICLOS`, `GERADOR_LOTES`,
`GERADOR_NOTIFICACOES`, `GERADOR_GONDOLA_VIGENTE` e `GERADOR_LOTE_REQUISICOES`.

**Os scripts de `database/sql/` são rodados à mão no SSMS e nunca pela aplicação.** Cada um traz no topo o que faz e,
no fim, um bloco de validação.

| Fase | Ordem |
|---|---|
| Conferências (só leitura) | `000_conferencias`, `001_conferencia_rcsi` |
| Sombra | `010` → `011` → `020` → `030` (com `@MODO = 'SOMBRA'`) |
| Virada | `040` (só se o D1 for aprovado, com `@SO_MOSTRAR = 0`) → `032` → `030` (com `@MODO = 'PRODUCAO'` e `@CORTE`) → `031` |
| Volta atrás | `099`; o `040_proc_passo1_d1_volta` desfaz o D1, à parte |
| Acompanhamento (só leitura, qualquer fase) | `090_acompanhamento` |

O `099b_remocoes_SO_COM_OK` faz remoções definitivas e **só roda com o ok do Lucas**.

## 10. Testes

```bash
scripts/testar.sh                          # suíte inteira
scripts/testar.sh --filter BancoGeradorTest  # um teste ou classe
```

O script roda o PHPUnit dentro de um container `composer:2` e instala o `vendor/` se faltar. Os testes usam **SQLite
em memória** (`DB_DATABASE=:memory:` no `phpunit.xml`), nunca um banco real, e `Http::preventStrayRequests()` no
`tests/TestCase.php`: qualquer chamada HTTP que o teste não simulou falha. Resultado em 18/12/2026, na `main` com a
#51: **231 testes, 1269 asserções, 1 ignorado** (depende da extensão GD).

## 11. Operação

O guia completo é o [`docs/runbook-gerador-fila.md`](docs/runbook-gerador-fila.md):

| Seção | Conteúdo |
|---|---|
| 1 | Pré-requisitos (checklist) |
| 2 | Fase sombra, 2 dias úteis, e comparação diária com o timer |
| 3 | Virada: desligar o timer, anotar o `@CORTE`, scripts, `.env`, reiniciar containers |
| 4 | Volta atrás, lotes `PRODUCAO` pendentes e liberação da manhã pela metade |
| 5 | Operação do dia a dia: situação da fila, alertas, status, `ENVIO_INCERTO`, limites |
| 6 | Roteiro de validação da manhã seguinte à virada |
| 7 | Decisões em aberto |

Estado atual, próximos passos e roteiro de validação depois de cada mudança: [`docs/backlog-gerador.md`](docs/backlog-gerador.md).

Qualidade: [`docs/qualidade/relatorio.md`](docs/qualidade/relatorio.md) (cobertura, complexidade, dependências e
carga, com os comandos para medir cada gate). Em 16/12/2026 o veredito foi **PASSA (parcial)**: os quatro gates não
puderam ser medidos no ambiente de teste. Rode ao menos a cobertura antes da virada.

## 12. Decisões em aberto

Detalhe na seção 7 do runbook.

| Item | Quem decide | Pergunta |
|---|---|---|
| **D1** | Lucas e Marcos | Incluir o preço na condição de existência do passo 1 (script `040`)? Com D1, o job roda 24 h e a `MANHA` sai perto das 07:00; sem D1, o job roda das 07:00 às 23:59 e a `MANHA` sai por volta de 07:20–07:40 |
| ~~D2~~ | PriceHub | **Respondida em 18/12/2026.** A script 122 não filtra por `ORIGEM_IMPRESSAO`, só por `DATA_REQUISICAO`, `PROCFIT_TIPO` e `DOWNLOAD_REALIZADO`. Com a fila, `FILA` entra nas contagens sem mudança. Falta só o rótulo de `FILA` em `promocoes_vitrine.ROTULO_ORIGEM_PLACA`, sem o qual a Vitrine mostra "Outra" (não bloqueia) |
| **D3** | Lucas | A retenção começa às 22:00: troca de preço entre 18:00 e 22:00 sai na hora, como `AVULSA` |
| **Corte da virada** | Lucas | Usar o fim ou o início da última execução do timer: fim pode faltar placa de lote nascido durante a execução; início pode repetir placa já solta |
| **Lojas 24 h** | Lucas | Todas as lojas começam com liberação às 07:00. Falta a lista de lojas com outro horário (muda `HORA_LIBERACAO` em `GERADOR_LOJAS`, antes das 22:00) |
