# API PriceHub: placas e etiquetas geradas

O PriceHub consulta aqui o que o gerador **já gerou e mandou para as lojas**. A regional, os agrupamentos e a tela ficam do lado do PriceHub.

- É só o **realizado**. Não é previsão: o que ainda não foi gerado não aparece.
- Só lê. Não gera PDF, não notifica loja e não marca download.

## Chamada

```
GET /api/pricehub/placas-geradas?de=2026-12-18&ate=2026-12-18&loja[]=102&loja[]=40
Authorization: Bearer <PRICEHUB_API_TOKEN>
Accept: application/json
```

| Parâmetro | Obrigatório | Regra |
|---|---|---|
| `de` | sim | `AAAA-MM-DD` |
| `ate` | não (padrão = `de`) | `AAAA-MM-DD`, maior ou igual a `de`, **no máximo 7 dias** contando `de` |
| `loja[]` | não (padrão = todas) | inteiros, até 500 |

### Respostas

| Situação | Código | Corpo |
|---|---|---|
| Consulta válida | 200 | JSON abaixo |
| Token ausente, errado ou não configurado no gerador | 401 | `{"message":"Não autorizado."}` |
| Parâmetro inválido ou período acima de 7 dias | 422 | `{"message":…, "errors":{campo:[…]}}` |

O token é um segredo compartilhado. O gerador lê de `PRICEHUB_API_TOKEN` e o PriceHub guarda o mesmo valor. Se o valor estiver vazio no gerador, a rota fica fechada.

## Resposta

```json
{
  "periodo": {"de": "2026-12-18", "ate": "2026-12-18"},
  "lojas": [102],
  "registros": [
    {
      "requisicao": 845120,
      "data": "2026-12-18",
      "hora": "08:46:12",
      "loja": 102,
      "formato": "unica",
      "template": 95,
      "origem": "PADRAO",
      "baixado": true,
      "etiquetas": 14,
      "etiquetas_sem_detalhe": 0,
      "folhas": [
        {"tipo_folha": "Folha Picotada Branca", "cor": "#FFFFFF", "cor_nome": "Branca",
         "tipo": "Alterações de Preço", "procfit_tipo": "ETIQUETAS_GONDULA", "etiquetas": 14}
      ],
      "pdfs": [
        {"arquivo": "print-18-12-2026-102-gondola-845120_20261218084612.pdf",
         "url": "https://<gerador>/visualizar/print-18-12-2026-102-gondola-845120_20261218084612.pdf"}
      ]
    },
    {
      "requisicao": 845121,
      "data": "2026-12-18",
      "hora": "08:46:15",
      "loja": 102,
      "formato": "grande",
      "template": 10,
      "origem": "PADRAO",
      "baixado": false,
      "etiquetas": 3,
      "etiquetas_sem_detalhe": 0,
      "folhas": [
        {"tipo_folha": "Folha Picotada Amarela", "cor": "#FFFF00", "cor_nome": "Amarela",
         "tipo": "Desconto % na Segunda Unidade", "procfit_tipo": "PROMOCOES_AGRUPAMENTOS", "etiquetas": 2},
        {"tipo_folha": "Folha Picotada Amarela", "cor": "#FFFF00", "cor_nome": "Amarela",
         "tipo": "De/Por", "procfit_tipo": "TABELAS_ENCARTES_TABLOIDE", "etiquetas": 1}
      ],
      "pdfs": [{"arquivo": "…pdf", "url": "https://<gerador>/visualizar/…pdf"}]
    }
  ]
}
```

Os números do exemplo são ilustrativos.

- A ordem é data, depois loja, depois requisição.
- Sem dado no período, a resposta traz `"registros": []`. Nunca vem `null`.

### Campos de cada registro

Cada registro é **um PDF gerado**, a mesma unidade de uma linha da notificação da loja.

| Campo | Significado |
|---|---|
| `requisicao` | Id de `REQUISICOES_GERADOR_PLACAS` |
| `data`, `hora` | Quando o PDF foi gerado (`DATA_REQUISICAO`, `HORA_REQUISICAO`) |
| `loja` | Código da loja (o mesmo de `LOJAS.LOJA` no ERP; a regional sai daí, no PriceHub) |
| `formato` | Layout pelo template: `reduzida` (91–93), `unica` (94–95) ou `grande` (os demais, placas) |
| `origem` | `PADRAO` = geração normal (timer); `COMANDO` = reimpressão manual; `FILA` = geração pela fila nova |
| `baixado` | `true` se a loja clicou em "Clique aqui para o Download" (`DOWNLOAD_REALIZADO = 'S'`) |
| `etiquetas` | Quantas etiquetas ou placas entraram no PDF (uma por produto) |
| `etiquetas_sem_detalhe` | Quantas delas não foram encontradas no ERP para dizer a folha. Normalmente 0 |
| `folhas[]` | Folhas do PDF, com a quantidade de etiquetas em cada uma (soma = `etiquetas - etiquetas_sem_detalhe`) |
| `pdfs[]` | Arquivos do PDF; `url` abre o PDF só para visualizar (`/visualizar`, pode ir em iframe), sem marcar download |

### Campos de cada folha

Os textos são os mesmos que a loja vê na notificação. A cor vem do ERP (`COR_PLANO_FUNDO`), não é fixa no gerador; na prática é assim:

| `tipo_folha` (cor do papel) | `tipo` | `procfit_tipo` |
|---|---|---|
| Folha Picotada Branca | Alterações de Preço | `ETIQUETAS_GONDULA` |
| Folha Picotada Amarela | De/Por | `TABELAS_ENCARTES_TABLOIDE` |
| Folha Picotada Amarela | Desconto % na Segunda Unidade | `PROMOCOES_AGRUPAMENTOS` |
| Folha Picotada Amarela | Leve X Pague Y | `LEVEX_PAGUEY` |
| Folha Picotada Amarela | Leve e Pague | `PROMOCOES_FLEXIVEIS` |
| Folha Picotada Rosa | PromoClube | `PROMOCLUBE` |

A regra de cor que a loja recebe no topo do e-mail é:
- **branca** para alteração de preço;
- **amarela** para promoção;
- **rosa** para PromoClube.

Uma cor fora dessas três vem com `tipo_folha` igual ao `TIPO_FOLHA` do ERP e `cor_nome` igual ao hexadecimal.

## Como a loja vê hoje (para a tela espelhar)

A loja recebe a notificação "Precificação - Loja N" com o título "Registros de impressão de placas/etiquetas criadas".

- A tabela tem três colunas: **Tipo de Folha**, **Tipo** e **PDF**.
- Cada linha é um PDF × folha, e a linha vem pintada com a cor da folha.
- Embaixo fica "Registros não impressos nas últimas 72 horas". São os PDFs dos dias anteriores com `baixado = false`.

Sugestões para a tela do PriceHub:
- pintar a linha com `cor`;
- separar `baixado = false` como pendência da loja;
- destacar `origem = COMANDO`, que é reimpressão e pode indicar duplicidade.

## Limites

- **Dado:** só o que já foi gerado. Não traz datas futuras, nem promoções que ainda não viraram PDF.
- **Defasagem:** o timer gera às 07:00, 08:45, 12:00, 15:00, 18:00 e 22:00. Um PDF aparece na API no mesmo segundo em que é gravado.
- **Período:** no máximo 7 dias por chamada. Para um mês, o PriceHub faz várias chamadas.
- **Modo sombra** da fila nova não grava `REQUISICOES_*`, então nunca aparece aqui.

## Implementação

| Peça | Arquivo |
|---|---|
| Rota | `routes/api.php` |
| Token | `app/Http/Middleware/TokenPriceHub.php` |
| Controller | `app/Http/Controllers/PriceHub/PlacasGeradas.php` |
| Consulta | `app/PriceHub/PlacasGeradasQuery.php`, que reusa `RegistrosNotificacao` e `Folhas`, as mesmas classes da notificação |
| Testes | `tests/Feature/PriceHub/PlacasGeradasApiTest.php` |

O número de consultas é fixo:
- as requisições, com caminhos e produtos, em blocos de 2.000;
- as linhas de `ETIQUETA_PLACAS_RESULTADO`, em blocos de 2.000 ids.
