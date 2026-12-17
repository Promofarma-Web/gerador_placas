# Estrutura de dependências — gerador de placas

Gerado em 2026-12-17T08:58:41 (commit `538eecd`), a partir do código real: `graphify update .` + varredura dos `use App\...` e das referências no mesmo namespace em `app/` (comentários ignorados) + `composer.json`/`package.json`.
O graphify não resolve namespaces PHP entre arquivos (relata "nenhum ciclo"); os ciclos abaixo vêm da varredura dos imports reais.

```mermaid
flowchart LR
  subgraph Interface_API["Interface/API"]
    Http["app/Http (controllers)"]
    Rules["app/Rules"]
  end
  subgraph Aplicacao["Aplicação"]
    Console["app/Console (comandos finos)"]
    Jobs["app/Jobs (só orquestram)"]
    Providers["app/Providers (GeradorServiceProvider)"]
    Listeners["app/Listeners (legado)"]
    Events["app/Events (legado)"]
  end
  subgraph Motores
    Despacho["app/Gerador/Despacho"]
    Vigia["app/Gerador/Vigia"]
    Liberacao["app/Gerador/Liberacao"]
    Reserva["app/Gerador/Reserva"]
    Montagem["app/Gerador/Montagem (Gravacao: produção | sombra)"]
    Envio["app/Gerador/Envio (interface + intranet + trava)"]
    Regras["app/Gerador (regras, consolidação)"]
    Services["app/Services (PDF, imagem, aviso, registro)"]
  end
  subgraph Core
    Enums["app/Enums"]
    Dto["app/Dto"]
  end
  subgraph Dados
    Models["app/Models"]
    Query["app/Query"]
    Mig["database/migrations/gerador"]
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
  Console --> Despacho
  Console --> Vigia
  Console -->|3| Envio
  Console --> Events
  Jobs -->|2| Liberacao
  Jobs --> Reserva
  Jobs -->|3| Regras
  Providers -->|2| Envio
  Providers --> Regras
  Despacho -->|4| Regras
  Despacho -->|2| Jobs
  Vigia -->|12| Regras
  Vigia --> Jobs
  Liberacao -->|2| Montagem
  Liberacao -->|2| Envio
  Liberacao --> Reserva
  Reserva -->|2| Regras
  Regras -->|7| Montagem
  Montagem -->|7| Regras
  Montagem -->|4| Envio
  Montagem -->|3| Services
  Envio --> Query
  Query --> Envio
  Envio -->|3| Services
  Regras -->|11| Enums
  Regras -->|9| Models
  Montagem -->|11| Models
  Vigia -->|12| Models
  Http -->|7| Models
  Http -->|3| Query
  Http -->|2| Services
  Listeners -->|4| Query
  Listeners -->|3| Events
  Listeners -->|2| Services
  Services -->|8| Dto
  Services -->|5| Models
  Services --> Events
  Query -->|13| Models
  Models -->|3| Query
  Rules --> Models
  Services --> fpdf
  Services --> dompdf
  Services --> tpl
  Services --> intra
  Models --> sqlsrv
  Query --> sqlsrv
  SQL --> sqlsrv
  Mig --> sqlsrv
  Http --> laravel
  Http --> sanctum
  class Query,Models,Envio ciclo;
  classDef ext fill:#eef2ff,stroke:#6366f1,color:#1e1b4b;
  classDef ciclo fill:#7f1d1d,stroke:#ef4444,color:#fff;
  linkStyle 21,22,36,37,38 stroke:#ef4444,stroke-width:2px;
```

Legenda: setas = "usa"; número = quantos arquivos usam. Vermelho = ciclo ou violação. Azul = externo.

## Arestas que exigem atenção

| Aresta | Tipo | Por quê |
|---|---|---|
| `app/Models/DailyProductsControl.php` ↔ `app/Query/DailyProductsQuery.php` | ciclo (arquivo) | modelo chama a consulta e a consulta usa o modelo — caminho antigo do timer; sai na Fase 3 |
| `app/Models/DailyProducts.php` ↔ `app/Query/TypePages.php` | ciclo/violação | modelo dependendo de consulta (camada Dados invertida), legado |
| `RequestGeneratorImage` ↔ `RequestGeneratorImageProduct` / `RequestGeneretorPath` | ciclo (relações Eloquent) | ida e volta de `hasMany`/`belongsTo`; esperado, não é problema |
| `app/Gerador/Envio` ↔ `app/Query` | ciclo (pasta) | `EnvioNotificacaoIntranet` → `PendingDownloadQuery` → devolve `RegistroRequisicao` (Envio); não é ciclo entre arquivos |
| `app/Gerador` ↔ `app/Gerador/Montagem` | mão dupla (pasta) | Montagem usa as regras (Consolidador, RegistrosNotificacao); `MontadorLoja` (fachada em app/Gerador) usa a Montagem. Sem ciclo entre arquivos |
| `app/Services` → `app/Events` | violação (legado) | `BatchLabelGenerator` dispara `PaperGenerated` quando `isSend=true`; a fila nova sempre passa `false` |
| `app/Models/Gerador/GeradorLote.php`, `GeradorNotificacao.php` | hubs (21 / 19) | núcleo de estado da fila nova |
| `app/Enums/Gerador/LoteStatus.php` | hub (18) | status do lote usado em toda a fila |
| `app/Gerador/Montagem/Montagem.php` | hub (17) | resultado da montagem, contrato entre montagem, liberação e testes |
| `app/Models/RequestGeneratorImage.php` | hub (14) | mexer nele afeta API, legado e fila |
| `app/Http/Controllers/Controller.php` | hub (14) | base de todas as ações da API |
| `app/Enums/TypePages.php` | hub (14) | tipo de folha usado em toda parte |
| `app/Gerador/Envio/RegistroRequisicao.php` | hub (11) | registro tipado que vai ao envio; mudar o formato muda o HTML enviado (há snapshot) |
| `app/Http/Middleware/TokenAuth.php` | órfão | nenhuma rota usa: a API não tem autenticação aplicada |
| `app/Rules/ProductExists.php`, `app/Enums/ColorRules.php`, `app/Query/DownloadPdfQuery.php` | órfãos | sem uso (código antigo) |

## Fronteiras

| Regra | Situação |
|---|---|
| app/Gerador nunca usa app/Listeners | respeitada |
| app/Gerador nunca usa app/Events | respeitada |
| app/Jobs nunca usa app/Listeners | respeitada |
| app/Gerador nunca usa app/Http | respeitada |
| Dados (Models) não deveria depender de Query | VIOLAÇÃO no legado: DailyProducts/DailyProductsControl → DailyProductsQuery |
| Services não deveria disparar Events | VIOLAÇÃO no legado: BatchLabelGenerator dispara PaperGenerated quando isSend=true (a fila nova sempre usa false) |
| app/Console/Commands/Gerador só chama serviços de app/Gerador (sem consulta própria) | respeitada |
| app/Gerador/Montagem nunca usa app/Services/Notification (envio só em app/Gerador/Envio) | respeitada |
| app/Gerador/Vigia e app/Gerador/Despacho nunca enviam aviso | respeitada |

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
