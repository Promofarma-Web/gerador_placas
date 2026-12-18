# Relatório de qualidade — 18/12/2026 (feat/pricehub-placas-geradas, sobre 99b50ac)
**Modo:** observacao · **Veredito:** PASSA (parcial) — não medido: carga

| Gate | Resultado | vs. baseline | Situação |
|---|---|---|---|
| Cobertura gerador | 97,5% (1040/1067) | 0,0pp | OK |
| Cobertura jobs | 96,5% (83/86) | 0,0pp | OK |
| Cobertura listeners | 25,0% (8/32) | 0,0pp | abaixo do alvo de 85% (legado) |
| Cobertura events | 50,0% (1/2) | 0,0pp | abaixo do alvo de 85% (legado) |
| Cobertura http | 33,5% (107/319) | +5,4pp | abaixo do alvo de 85% (legado); o código novo do PriceHub está 100% |
| Cobertura pricehub | 100,0% (56/56) | novo | OK |
| Complexidade | pior CC 12 (`app/Gerador/Vigia/ResumoDaManha.php` `calcular`) | médias iguais ou menores | OK — nada acima de 15; pricehub média 2,5, pior 4 |
| Dependências | 0 violações, 0 ciclos novos | — | OK — `pricehub` só usa `gerador`; `http` → `pricehub` permitido |
| Carga | NÃO MEDIDO | — | **CARGA: NÃO MEDIDA** — sem app local no ar. Depois do deploy: `docker run --rm --network host williamyeh/hey -z 30s -c 10 http://localhost:8080/visualizar/inexistente.pdf` |

## Como foi medido
- **Cobertura:** container `php:8.3-cli` com pcov, rodando `phpunit --coverage-clover`. Foram 224 testes e 1240 asserções, com 1 pulado e saída 0.
- **Complexidade:** pdepend (`--summary-xml`), com o CCN de cada método agregado por módulo.
- **Dependências:** deptrac com uma camada por módulo de `config.json`. A camada nova é `pricehub`, com a regra `pricehub !-> http`.

## Arquivos novos ou alterados por esta entrega
Todos estão 100% cobertos:
- `app/PriceHub/PlacasGeradasQuery.php`
- `app/Http/Controllers/PriceHub/PlacasGeradas.php`
- `app/Http/Middleware/TokenPriceHub.php`
- `app/Gerador/Folhas.php`
- `app/Enums/Type.php`

## O que fazer primeiro
1. Medir a carga depois do deploy, com o comando acima e também em `/api/pricehub/placas-geradas` usando um token.
2. Legado, fora desta entrega: `http` (`Controllers/Concerns/RecoversPdfData.php`) e `listeners` continuam com cobertura baixa.

O projeto está em modo **observação**. Para travar o deploy em REPROVA, troque `"modo"` para `"bloqueio"` em `docs/qualidade/config.json`.
