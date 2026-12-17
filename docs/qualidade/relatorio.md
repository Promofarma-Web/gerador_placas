# Relatório de qualidade — 17/12/2026 (3a26446)
**Modo:** observacao · **Veredito:** PASSA (parcial) — não medidos: carga

> ⚠️ **CARGA: NÃO MEDIDA.** O app não está no ar neste ambiente (nenhum container do gerador, `localhost:8080` sem resposta) e não há ferramenta de carga instalada (`hey`, `wrk`, `ab`, `k6`). Medir depois do deploy, com o container no ar: `docker run --rm --network host williamyeh/hey -z 30s -c 10 http://localhost:8080/visualizar/inexistente.pdf`.

| Gate | Resultado | vs. baseline | Situação |
|---|---|---|---|
| Cobertura gerador | 97,5% (1033/1060) | primeira medição | OK |
| Cobertura jobs | 96,5% (83/86) | primeira medição | OK |
| Cobertura listeners | 25,0% (8/32) | primeira medição | abaixo do alvo de 85% (código legado do timer) |
| Cobertura events | 50,0% (1/2) | primeira medição | abaixo do alvo de 85% |
| Cobertura http | 28,1% (83/295) | primeira medição | abaixo do alvo de 85% (controllers legados) |
| Complexidade (5 módulos) | pior CC 12 (teto 15) | primeira medição | OK — nenhuma função acima de 15 no `app/` inteiro |
| Dependências | 0 violações, 0 ciclos nos módulos | — | OK |
| Carga | **NÃO MEDIDA** | — | ver aviso acima |

Suíte: 216 testes, 1189 asserções, 1 skip (GD), PHP 8.3 com pcov.

## Como foi medido
As ferramentas rodaram fora do projeto (pasta temporária), sem mexer no `composer.json`:
- Cobertura: `php:8.3-cli` + `pecl install pcov`, `vendor/bin/phpunit --coverage-clover`, agregado por módulo pelas linhas executáveis (statements) do Clover.
- Complexidade: `pdepend --summary-xml` sobre `app/`, CC por método, média e pior por módulo.
- Dependências: `deptrac analyse` com uma camada por módulo do `config.json` e as quatro fronteiras como regras (resultado: 0 violações, 0 erros). Ciclos: grafo de classes por `use` e referências do mesmo namespace, com Tarjan.

## Complexidade — top 10
| CC | Função |
|---|---|
| 12 | `app/Gerador/Vigia/ResumoDaManha.php:34` `ResumoDaManha::calcular` |
| 11 | `app/Gerador/Montagem/GravadorRequisicoes.php:37` `GravadorRequisicoes::gravar` |
| 10 | `app/Gerador/Liberacao/RetomadaLiberacao.php:39` `RetomadaLiberacao::retomar` |
| 9 | `app/Gerador/Envio/EnvioNotificacaoIntranet.php:58` `EnvioNotificacaoIntranet::enviar` |
| 9 | `app/Gerador/Consolidador.php:24` `Consolidador::consolidar` |
| 8 | `app/Jobs/PrepararLote.php:48` `PrepararLote::handle` |
| 6 | `app/Gerador/Reserva/ReservaLotes.php:31` `ReservaLotes::reservar` |
| 5 | `app/Gerador/RegraLiberacao.php:32` `RegraLiberacao::liberavel` |
| 4 | `app/Jobs/LiberarLoja.php:79` `LiberarLoja::handle` |
| 4 | `app/Http/Middleware/TokenAuth.php:10` `TokenAuth::handle` |

## Arquivos sem teste (módulos abaixo do alvo), por linhas descobertas
- http: `Controllers/Concerns/RecoversPdfData.php` (63), `Controllers/AuthController.php` (28), `Controllers/RecoverTemplatesProducts.php` (20), `Middleware/TokenAuth.php` (19, órfão), `Controllers/RecoverTemplates.php` (16)
- listeners: `NotifyStoreGrouped.php` (13), `NotifyStore.php` (11)
- events: `StorePapersGenerated.php` (1)

Todos são do caminho antigo (timer), que a fila substitui; o código novo (`gerador`, `jobs`) está acima de 96%.

## Observações (não mudam o veredito)
- **gerador ↔ jobs em nível de módulo:** `Despacho/DespachoPreparacao`, `Despacho/DespachoLiberacao` e `Vigia/NotificacoesAbertas` referenciam `App\Jobs`, e os jobs usam `App\Gerador`. Não há ciclo entre classes e a regra permite, mas é a aresta a vigiar.
- **Ciclos fora dos módulos medidos (legado, já no `docs/arquitetura.json`):** `Models\DailyProductsControl ↔ Query\DailyProductsQuery ↔ Models\DailyProducts ↔ Query\TypePages` e `Models\RequestGeneretorPath ↔ RequestGeneratorImage ↔ RequestGeneratorImageProduct`.

## O que fazer primeiro
1. Carga: depois do deploy, medir `/visualizar` com o comando do aviso.
2. Cobertura http: um teste de feature para `RecoversPdfData` (63 linhas) dá o maior ganho por esforço.
3. Cobertura listeners: `NotifyStore`/`NotifyStoreGrouped` saem de cena na virada; só vale testar se a virada atrasar.

## Dependências
Sem diagrama: nenhum ciclo nem violação nos módulos medidos.
