# Relatório de qualidade — 16/12/2026 (11ef7ab)
**Modo:** observacao · **Veredito:** PASSA (parcial) — não medidos: cobertura, complexidade, dependências, carga

> ⚠️ **Nenhum gate foi medido.** Este veredito não garante nada sobre cobertura, complexidade, dependências ou carga: só registra que nada falhou porque nada pôde ser medido. Comandos para medir estão na coluna "Situação".

| Gate | Resultado | vs. baseline | Situação |
|---|---|---|---|
| Cobertura (gerador, jobs, listeners, events, http) | NÃO MEDIDO | — | a imagem de teste `composer:2` não tem driver de cobertura (nem pcov nem xdebug). Medir com uma imagem de teste com pcov: `docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:/app" -w /app php:8.3-cli sh -c 'pecl install pcov && docker-php-ext-enable pcov && php vendor/bin/phpunit --coverage-text'` (ou acrescentar pcov ao `scripts/testar.sh`) |
| Complexidade (todos os módulos) | NÃO MEDIDO | — | nenhuma ferramenta de complexidade PHP no `vendor/` (phpmd, phpmetrics, pdepend). Instalar: `composer require --dev phpmd/phpmd` e rodar `vendor/bin/phpmd app text codesize` |
| Dependências | NÃO MEDIDO | — | o `deps.py` da skill só entende Python e Node: rodou com exit 0, mas devolveu **0 nós e 0 arestas** para PHP — número vazio não é medição. Alternativa: `composer require --dev qossmic/deptrac` com as mesmas fronteiras |
| Carga | **CARGA: NÃO MEDIDA** | — | o app não está rodando neste ambiente (nenhum container do gerador ativo). Medir depois do deploy com o container no ar |

## Conferência complementar (não é o gate)
Busca por texto de `App\Listeners`, `App\Events` e `App\Http` em `app/Gerador` e `app/Jobs`: **nenhuma referência**. As fronteiras do config (`gerador !-> listeners`, `gerador !-> events`, `jobs !-> listeners`, `gerador !-> http`) estão respeitadas por esse critério, mas uma busca por texto não substitui o gate.

Suíte de testes (`scripts/testar.sh`): 169 testes, 1 skip (o teste de GD; a imagem de teste não tem GD).

## O que fazer primeiro
1. Cobertura: rodar a suíte com pcov (comando acima). É o gate que mais diz sobre o código novo.
2. Complexidade: `phpmd` em `app/Gerador` e `app/Jobs`.
3. Dependências: `deptrac` com as fronteiras do `config.json`.
4. Carga: depois do deploy, em `/visualizar`.

## Dependências
Sem diagrama: o `deps.py` não lê PHP (0 nós).
