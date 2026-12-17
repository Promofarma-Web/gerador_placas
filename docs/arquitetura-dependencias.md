# Estrutura de dependências — gerador de placas

Gerado em 2026-12-16T21:16:50 (commit `3c1b8db`), a partir do código real: `graphify update .` + varredura dos `use App\...` em `app/` + `composer.json`/`package.json`.
O graphify não resolve namespaces PHP entre arquivos (relata "nenhum ciclo"); os ciclos abaixo vêm da varredura dos imports reais.

```mermaid
flowchart LR
  subgraph Interface_API["Interface/API"]
    Http["app/Http (controllers)"]
    Rules["app/Rules"]
  end
  subgraph Aplicacao["Aplicação"]
    Console["app/Console (comandos)"]
    Jobs["app/Jobs"]
    Listeners["app/Listeners (legado)"]
    Events["app/Events (legado)"]
  end
  subgraph Motores
    Gerador["app/Gerador (regras da fila)"]
    Services["app/Services (PDF, imagem, aviso, registro)"]
  end
  subgraph Core
    Enums["app/Enums"]
    Dto["app/Dto"]
  end
  subgraph Dados
    Models["app/Models"]
    Query["app/Query"]
    SQL["database/sql"]
  end
  subgraph Externos
    laravel["laravel/framework ^13"]:::ext
    fpdf["setasign/fpdf ^1.8"]:::ext
    dompdf["barryvdh/laravel-dompdf ^3.1"]:::ext
    sanctum["laravel/sanctum ^4.3"]:::ext
    sqlsrv[("SQL Server: ERP + promofarma_api")]:::ext
    tpl["API de templates (HTTP)"]:::ext
    intra["Notificação da intranet (HTTP)"]:::ext
  end
  Console -->|7| Gerador
  Console -->|3| Jobs
  Console --> Events
  Jobs -->|5| Gerador
  Jobs --> Services
  Gerador -->|4| Services
  Gerador -->|19| Enums
  Gerador -->|15| Models
  Gerador -->|4| Dto
  Gerador --> Query
  Query --> Gerador
  Http -->|7| Models
  Http -->|3| Query
  Http -->|2| Services
  Listeners -->|4| Query
  Listeners -->|3| Events
  Listeners --> Services
  Services -->|8| Dto
  Services -->|6| Models
  Services --> Events
  Query -->|13| Models
  Models -->|3| Query
  Models -->|6| Enums
  Rules --> Models
  Services --> fpdf
  Services --> dompdf
  Services --> tpl
  Services --> intra
  Models --> sqlsrv
  Query --> sqlsrv
  SQL --> sqlsrv
  Http --> laravel
  Http --> sanctum
  class Query,Models,Gerador ciclo;
  classDef ext fill:#eef2ff,stroke:#6366f1,color:#1e1b4b;
  classDef ciclo fill:#7f1d1d,stroke:#ef4444,color:#fff;
  linkStyle 9,10,19,20,21 stroke:#ef4444,stroke-width:2px;
```

Legenda: setas = "usa"; número = quantos arquivos usam. Vermelho = ciclo ou violação. Azul = externo.

## Arestas que exigem atenção

| Aresta | Tipo | Por quê |
|---|---|---|
| `app/Models/DailyProductsControl.php` ↔ `app/Query/DailyProductsQuery.php` | ciclo (arquivo) | modelo chama a consulta e a consulta usa o modelo — caminho antigo do timer; sai na Fase 3 |
| `app/Models/DailyProducts.php` → `app/Query/*` | ciclo/violação | modelo dependendo de consulta (camada Dados invertida), legado |
| `app/Gerador` ↔ `app/Query` | ciclo (pasta) | `EnvioNotificacao` → `PendingDownloadQuery` → `RegistrosNotificacao`; não é ciclo entre arquivos |
| `app/Services` → `app/Events` | violação (legado) | `BatchLabelGenerator` dispara `PaperGenerated` quando `isSend=true`; a fila nova sempre passa `false` |
| `app/Models/RequestGeneratorImage.php` | hub (15) | mexer nele afeta API, legado e fila |
| `app/Http/Controllers/Controller.php` | hub (14) | base de todas as ações da API |
| `app/Enums/TypePages.php` | hub (13) | tipo de folha usado em toda parte |
| `app/Models/Gerador/GeradorLote.php`, `GeradorNotificacao.php` | hubs (10 / 9) | núcleo de estado da fila nova |
| `app/Http/Middleware/TokenAuth.php` | órfão | nenhuma rota usa: a API não tem autenticação aplicada |
| `app/Rules/ProductExists.php`, `app/Enums/ColorRules.php` | órfãos | sem uso |

## Fronteiras

| Regra | Situação |
|---|---|
| app/Gerador nunca usa app/Listeners | respeitada |
| app/Gerador nunca usa app/Events | respeitada |
| app/Jobs nunca usa app/Listeners | respeitada |
| app/Gerador nunca usa app/Http | respeitada |
| Dados (Models) não deveria depender de Query | VIOLAÇÃO no legado: DailyProducts/DailyProductsControl → DailyProductsQuery |
| Services não deveria disparar Events | VIOLAÇÃO no legado: BatchLabelGenerator dispara PaperGenerated quando isSend=true (a fila nova sempre usa false) |

## Dependências externas

| Camada | Pacote | Versão | Papel |
|---|---|---|---|
| Interface/API | laravel/framework | ^13.0 | framework web, fila, agendador, ORM |
| Interface/API | laravel/sanctum | ^4.3 | tokens de API (instalado) |
| Motores | setasign/fpdf | ^1.8 | desenha os PDFs das etiquetas e placas |
| Motores | barryvdh/laravel-dompdf | ^3.1 | PDF a partir de HTML |
| Frontend | vite | ^8.0.0 | build dos assets (mínimo) |
| Frontend | tailwindcss | ^4.0.0 | estilo |
| Frontend | axios | >=1.11.0 <=1.14.0 | cliente HTTP do front (pouco usado) |
| Infra | php | ^8.3 (imagem Alpine com php83-gd, php83-pcntl, sqlsrv) | runtime |
| Testes | phpunit/phpunit | ^12.5.12 | suíte |
| Testes | mockery/mockery | ^1.6 | dublês |
