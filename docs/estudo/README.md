# Material de estudo — o que aconteceu com o gerador e como foi corrigido

Leia nesta ordem:

1. **[diagnostico-gerador-placas.html](diagnostico-gerador-placas.html)** — o resumo visual do problema (abra no navegador).
2. **[diagnostico-duplicacao-e-lentidao.md](diagnostico-duplicacao-e-lentidao.md)** — o diagnóstico completo, com as consultas e os resultados: por que as etiquetas saíam duplicadas/triplicadas e por que a geração demorava.
3. **[../superpowers/specs/2026-12-16-redesenho-gerador-placas-design.md](../superpowers/specs/2026-12-16-redesenho-gerador-placas-design.md)** — a solução escolhida (fila por lote com liberação por loja) e as melhorias de desempenho M1–M7.
4. **[../superpowers/plans/2026-12-16-redesenho-gerador-placas.md](../superpowers/plans/2026-12-16-redesenho-gerador-placas.md)** — o plano, tarefa por tarefa (cada tarefa virou commits próprios no histórico).
5. **[registro-de-decisoes.md](registro-de-decisoes.md)** — o registro da execução: cada tarefa, as revisões e as decisões tomadas no caminho (linhas `Ruling:`), com o porquê e o custo se estiver errada.
6. **[resultados-conferencias-banco.md](resultados-conferencias-banco.md)** — o que foi conferido em produção antes de escrever os scripts (RCSI, tipos de coluna, índices, edição, horários do job).
7. **[../runbook-gerador-fila.md](../runbook-gerador-fila.md)** — como a fila entra em produção, como volta atrás e como validar.

O código antigo (timer → `products:recover` → listeners) continua no repositório e em produção até a virada; nada foi apagado.
