# Runbook — fila do gerador de placas (sombra, virada, volta atrás)

Para: Lucas (operação). Base: spec `docs/superpowers/specs/2026-12-16-redesenho-gerador-placas-design.md`
(seções 8.8 e 11) e os scripts em `database/sql/`.

Convenções deste documento:
- **SQL**: sempre pelo nome do arquivo em `database/sql/`, aberto no SSMS. Cada script tem no topo o que faz,
  os parâmetros e, no fim, um bloco **DEPOIS — validação**. Rode o script, depois o bloco de validação, e
  compare com o que está escrito aqui.
- **Servidor**: `srv-ubuntu`, código em `/var/docker/nginx/apps/gerador_placas` (é ali que se faz o `git pull`).
- **Containers (conferido em 16/12/2026, no deploy da #45):**
  - `gerador_placas_php` e `gerador_placas_http` **não** vêm do `docker-compose.yaml` do repositório: são do
    projeto compose **`nginx`**, em **`/var/docker/nginx`**, na rede `nginx_server-network`. O `docker-compose.yaml`
    do repositório serve só de modelo; **não rode `docker compose` dentro da pasta do app** (ele cria rede nova e
    falha na rede `templates-promocionais_...`, que não existe no servidor).
  - Nos containers que já existem, use `docker exec <nome> ...` e `docker restart <nome>`, pelo nome.
  - Os containers novos da fila (`gerador_placas_scheduler`, `gerador_placas_worker`) entram no compose de
    `/var/docker/nginx` (seção 2.2), e os comandos deles rodam **dentro de `/var/docker/nginx`**, sempre com o
    nome do serviço. **Nunca** `docker compose up -d` sem nome de serviço ali: o compose é o do proxy de todos os
    sistemas do servidor.
  - O `gerador_placas_http` **não publica porta** no servidor. A porta `8181` que aparece no compose do repositório é
    do `data_decision_http`: `curl localhost:8181` testa outro sistema. Teste sempre pelo proxy:
    `curl -sI -H 'Host: gerador-placas.promofarma.int' http://localhost/...`.
  - **Reiniciou o `gerador_placas_http`? Recarregue o proxy logo em seguida** (o IP do container muda e o proxy
    `nginx` passa a responder `502` para o site inteiro até o reload):
    `docker exec nginx nginx -t` e, só com `test is successful`, `docker exec nginx nginx -s reload`.
  - **Nunca rode `php artisan optimize:clear` nem `cache:clear`** neste servidor: o cache do app em produção aponta
    para o banco do ERP e o comando tenta `delete from [cache]` lá. Se `bootstrap/cache/` tiver `config.php` ou
    `routes-v7.php`, use `config:clear` / `route:clear`, um de cada vez.
- **Timer antigo e o script dele (conferido em 17/12/2026):**
  - `gerador-placas-recover.timer` chama `gerador-placas-recover.service` (`Type=oneshot`), que roda
    `/usr/local/bin/recuperar-produtos.sh`: um `docker exec gerador_placas_php php artisan products:recover
    --loja=N --agrupar --paralelo=1` por loja, de 1 a 110. Nada disso está no repositório.
  - **Desde 17/12 o script tem trava** (linhas 2–3): `flock -n` em `/var/lock/recuperar-produtos.lock`. Uma segunda
    execução enquanto outra roda sai na hora com `Já existe uma recuperação em andamento; saindo.`, sem tocar em
    loja nenhuma. Cópia do script sem trava: `/usr/local/bin/recuperar-produtos.sh.antes-trava-20261217`.
  - **Por quê:** em 14/12, 12:04–12:32, o script rodado à mão (fora do systemd, então sem a proteção do
    `oneshot` e sem aparecer no journal) andou lado a lado com o timer das 12:00 e gerou **717 etiquetas em
    dobro em 18 lojas** (PDFs gêmeos, mesmo template e minuto, números de requisição intercalados).
  - **Disparar fora de hora: só `sudo systemctl start gerador-placas-recover.service`.** Nunca rode o script nem o
    `products:recover` direto. Sem `sudo`, o script nem roda (o arquivo da trava é do root).
  - A trava protege **só script contra script**. Ela não enxerga a fila nova: com a fila em produção, uma execução
    do script gera em dobro com ela (veja 3.2).
  - Testar a trava sem gerar nada (com o serviço `inactive`): `sudo flock -n /var/lock/recuperar-produtos.lock -c
    '/usr/local/bin/recuperar-produtos.sh'` → ✅ só a mensagem `Já existe uma recuperação em andamento; saindo.`
    **Nunca** teste rodando o script sozinho: com a trava livre ele processa as 110 lojas e notifica.
- **Job do ERP**: "PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS". Os scripts 030, 031, 032 e 099
  **se recusam a rodar com o job em execução** ("O job esta rodando agora..."). Se aparecer essa mensagem,
  espere o ciclo terminar e rode de novo — nada foi alterado.
- **`.env`**: só você edita. Nenhum agente mexe nele.

---

## 0. Resumo

1. A fila nova substitui o timer `gerador-placas-recover.timer` (07:00, 08:45, 12:00, 15:00, 18:00, 22:00).
2. O job do ERP ganha um passo "Publicar lotes do gerador" que grava lotes em `PROMOFARMA_API.dbo.GERADOR_LOTES`.
3. Os containers `gerador_placas_scheduler` e `gerador_placas_worker` preparam os lotes e liberam por loja.
4. Cada loja recebe **uma** notificação `MANHA` depois da hora de liberação (07:00) e `AVULSA` durante o dia.
5. **Fase sombra (2 dias úteis):** tudo roda, mas nada chega à loja; o timer continua sendo a produção.
6. Na sombra, a cada manhã, o 090 (bloco E) compara o que a fila soltaria com o que o timer soltou.
7. **Virada (dia útil, entre o fim da execução das 18:00 do timer e as 22:00):** timer desligado, job ajustado, fila em produção.
8. **Volta atrás (minutos):** `.env` de volta para sombra, workers parados, 099, timer religado.
9. Na manhã seguinte à virada, você segue o roteiro da seção 6 e me manda o retorno.
10. Decisões ainda abertas (D1, D2, D3, corte, lojas 24 h) estão na seção 7.

> **Regra de ouro.** As lojas só são notificadas com **`GERADOR_MODO=producao` E `GERADOR_NOTIFICAR_LOJAS=true`**,
> as duas no `.env`, ao mesmo tempo. Durante a sombra, as duas ficam **`sombra` / `false`**.
> Nunca deixe `GERADOR_MODO=producao` com `GERADOR_NOTIFICAR_LOJAS=false`: os lotes de produção ficam presos
> em `PREPARADO` (notificação `SOMBRA`, sem reenvio) e o vigia alerta `gerador.vigia.bloqueado_notificar_lojas`.

---

## 1. Pré-requisitos (checklist)

Marque cada item antes de começar a sombra.

- [x] **PR #45 (`/visualizar`) em produção** — feito em 16/12/2026 (merge `39a471a`), validado pelo proxy público:
  `200`, `application/pdf`, `inline`, `frame-ancestors 'self' http://pricehub.promofarma.int`, sem `X-Frame-Options`.
  O proxy da frente não acrescenta `X-Frame-Options` próprio (conferido no mesmo dia).
- [ ] **Correção da reimpressão em produção** (commit ":fix reimpressão liga o produto pelo ID da linha de resultado").
  Vem junto com esta branch.
- [ ] **Esta branch (`feat/fila-gerador`) em produção** — seção 1.1.

- [ ] **`/qualidade` com veredito** (seção 8 deste runbook; `PASSA` ou `PASSA (parcial)`).
- [ ] **Dono do `storage` é o UID 1000** (os containers rodam como `developer`, UID 1000; o cache de imagens e os
  PDFs da sombra são gravados em `storage/app/`):

```bash
cd /var/docker/nginx/apps/gerador_placas
```

```bash
stat -c '%u:%g %n' storage storage/app storage/logs
```

  ✅ `1000:1000` nas três. Se aparecer outro número, me avise antes de mudar qualquer coisa.

- [ ] **Chaves no `.env` real** (você edita; eu não). Para conferir sem mostrar senha nenhuma:

```bash
cd /var/docker/nginx/apps/gerador_placas
```

```bash
grep -E '^(QUEUE_CONNECTION|DB_QUEUE_CONNECTION|DB_QUEUE_RETRY_AFTER|CACHE_STORE|DB_CACHE_CONNECTION|GERADOR_[A-Z_]+|TEMPLATE_API_MAX_CONCORRENCIA|NOTIFICATION_TIMEOUT)=' .env
```

  Valores esperados na **sombra**:

  | chave | valor |
  |---|---|
  | `QUEUE_CONNECTION` | `database` |
  | `DB_QUEUE_CONNECTION` | `sqlsrv_secondary` (a fila fica no PROMOFARMA_API; **sem isto a fila não funciona**) |
  | `DB_QUEUE_RETRY_AFTER` | `660` (precisa ser maior que `GERADOR_JOB_TIMEOUT`) |
  | `CACHE_STORE` | `database` |
  | `DB_CACHE_CONNECTION` | `sqlsrv_secondary` (locks de "um job por loja"; **sem isto pode haver liberação dupla**) |
  | `GERADOR_MODO` | `sombra` |
  | `GERADOR_NOTIFICAR_LOJAS` | `false` |
  | `GERADOR_ORIGEM_IMPRESSAO` | `FILA` |
  | `GERADOR_JANELA_INICIO` | `22:00` |
  | `GERADOR_JOB_TIMEOUT` | `600` |
  | `TEMPLATE_API_MAX_CONCORRENCIA` | `16` |
  | `GERADOR_LOG_IMPRESSOES` | `compacto` |
  | `GERADOR_VIGIA_CICLO_INICIO` | `07:00` (o job ainda roda das 07:00 às 23:59; ver seção 3) |
  | `GERADOR_VIGIA_CICLO_FIM` | `24:00` |
  | `NOTIFICATION_TIMEOUT` | `30` |

  Faltou alguma? Copie a linha do `.env.example` para o `.env`.

- [ ] **Collation dos bancos** — é o último bloco da validação do **010** (roda junto, na seção 2). Anote as quatro
  linhas (PBS_PROMOFARMA_DADOS, PROMOFARMA_API, tempdb e servidor). Os scripts já se protegem com
  `COLLATE DATABASE_DEFAULT`; se forem diferentes, só me mande a grade.
- [ ] **RCSI do PROMOFARMA_API** já conferido (001): `is_read_committed_snapshot_on = 0`. Fica como está — **não**
  mudar a opção do banco. Consequência na seção 5.
- [ ] **`pcntl` no PHP de produção** (o `queue:work` só respeita o `GERADOR_JOB_TIMEOUT` com ele):

```bash
docker exec gerador_placas_php php -m | grep -i pcntl
```

  ✅ Aparece `pcntl`. Se não aparecer, me avise antes de subir os workers.

### 1.1 Deploy do código desta branch

**O que muda só com o `git pull`, antes de qualquer SQL ou container novo:** o timer antigo (`products:recover`)
passa a usar o código reaproveitado e melhorado (imagens pelo cache em disco, notificação com timeout de 30 s e
4xx/5xx separados, pendentes de download com menos consultas). O código entra no container na hora (volume), sem
rebuild. A fila nova **não** sobe sozinha, nada mexe no banco (não há migration) e nenhuma loja passa a receber nada
diferente.

**Quando:** dia calmo (sem falha do timer nos dias anteriores), **depois que a execução das 18:00 do timer terminar**.
Assim a das 22:00 já roda com o código novo e ainda dá tempo de voltar antes da manhã.

1. Merge da PR #46 no GitHub.
2. Anotar o commit atual, para a volta atrás:

```bash
git -C /var/docker/nginx/apps/gerador_placas log -1 --oneline
```

3. Puxar:

```bash
git -C /var/docker/nginx/apps/gerador_placas pull
```

4. Esta branch **não** muda `.docker/nginx/default.conf`: **não** reinicie o `gerador_placas_http` (e, portanto, não
   precisa recarregar o proxy). Também não rode `optimize:clear`.
5. Conferir que o app lê a configuração nova (sem `.env` novo, os padrões são `sombra` / `false`):

```bash
docker exec gerador_placas_php php artisan config:show gerador
```

   ✅ `modo` = `sombra`, `notificar_lojas` = `false`.

6. Na execução das 22:00 do timer, conferir o journal (as lojas sendo processadas, sem erro novo):

```bash
sudo journalctl -u gerador-placas-recover.service --since "21:55" --no-pager -o short-iso | tail -40
```

**Volta atrás do código (segundos):** troque `COMMIT` pelo que você anotou no passo 2. Não há nada a desfazer no
banco enquanto nenhum script desta pasta tiver rodado.

```bash
git -C /var/docker/nginx/apps/gerador_placas checkout COMMIT
```

Para voltar a acompanhar a `main` depois: `git -C /var/docker/nginx/apps/gerador_placas checkout main`.

---

## 2. Fase sombra (2 dias úteis)

Nada desta fase chega às lojas, ao PriceHub ou à lista de "pendentes de download". O timer continua sendo a produção.
Na sombra, a fila gera PDFs em `storage/app/sombra/` (fora da pasta pública) e grava notificações com status `SOMBRA`.

**Espaço em disco da sombra.** Os PDFs de `storage/app/sombra/img/` **não** são limpos pelo `gerador:limpar-cache`
(ele só mexe nos `.jpg` de `storage/app/cache-imagens`), nem por nada da fila: ficam até você decidir. Crescem todo
dia, sem parar, enquanto a sombra roda: um PDF por loja × tipo de etiqueta × liberação, e cada PDF carrega os JPEG
das etiquetas daquele dia. Ordem de grandeza por dia ≈ itens que a fila soltou no dia (bloco E do 090,
`linhas_fila`) × tamanho médio de uma etiqueta. Para medir de verdade (só leitura), no fim do primeiro dia:

```bash
du -sh storage/app/sombra/img
```

```bash
find storage/app/cache-imagens -name '*.jpg' -printf '%s\n' | awk '{s+=$1; n++} END {if (n) printf "%.0f KB por etiqueta (media de %d)\n", s/n/1024, n}'
```

O `du` do primeiro dia é o crescimento diário; 2 dias úteis de sombra ≈ o dobro (o fim de semana soma o que o job
publicar). Confira o espaço livre com `df -h storage/app`. **Quando limpar é decisão sua**: nada apaga esses
arquivos sozinho, e este runbook não traz comando de limpeza — se quiser liberar o espaço, me peça e eu mando o
comando exato para o seu "pode". O mesmo vale para `storage/app/montando/` (ver 5.5).

### 2.1 Scripts, nesta ordem (SSMS)

De preferência fora de 07:00–07:30 (pico do job). Antes de cada script, rode o bloco **ANTES** que ele traz.

**1) `010_tabelas_gerador.sql`** — cria as 6 tabelas `GERADOR_*` e as 5 do Laravel (`jobs`, `job_batches`,
`failed_jobs`, `cache`, `cache_locks`) no PROMOFARMA_API. Não altera nada que já exista.
- ✅ Validação: **11 linhas com `situacao = OK`**; as `GERADOR_*` com 0 linhas.
- ✅ Em `GERADOR_LOTES`: `PK_GERADOR_LOTES`, `UQ_GERADOR_LOTES_CHAVE` (unique), `IX_GERADOR_LOTES_STATUS_LOJA`,
  `IX_GERADOR_LOTES_PUBLICADO_EM`, `IX_GERADOR_LOTES_NOTIFICACAO`.
- Se uma tabela do Laravel já existia com outra forma, aparece na grade de colunas: me mande.
- Anote a grade de collation (pré-requisito).
- **Migrations (17/12/2026).** A fonte de verdade dessas 11 tabelas são as migrations Laravel em
  `database/migrations/gerador/` (conexão `sqlsrv_secondary`, fora do path padrão para o `migrate` comum não
  criar nada no ERP). O 010 é a rota SSMS equivalente e continua sendo a usada no deploy. Quem mudar uma
  tabela muda os dois e confere com o SQL das migrations, gerado sem conectar em banco:
  `docker run --rm -u "$(id -u):$(id -g)" -e APP_ENV=local -v "$PWD:/app" -w /app composer:2 php scripts/sql-das-migrations.php`
  (saída de referência em `database/sql/010_tabelas_gerador.migrations-pretend.sql`). As migrations só criam
  tabela que não existe, então rodá-las depois do 010 não muda nada. O `down()` delas é **bloqueado em
  produção** (apagaria os dados da fila): volta atrás é sempre o 099.

**2) `011_carga_lojas.sql`** — põe em `GERADOR_LOJAS` as lojas ativas do ERP, todas com liberação às 07:00.
- ✅ Validação: **90 lojas** (ativas no ERP em 16/12); nenhuma "ativa no ERP e fora do gerador"; todas com
  `HORA_LIBERACAO` 07:00:00. (Em algumas ferramentas aparece `07:00:00.0000000` — é a mesma coisa.)

**3) `020_indice_resultado.sql`** — índice `IX_EPR_CRIADO_EM` em `ETIQUETA_PLACAS_RESULTADO`, online (o job e o app
continuam funcionando durante a criação).
- ✅ Validação: o índice com `CRIADO_EM` na chave e `IMPRESSAO_ETIQUETA_PLACA`, `loja`, `PROCFIT_TIPO` no INCLUDE.
- ✅ Consulta de prova com "Incluir plano de execução real" (Ctrl+M): **Index Seek em `IX_EPR_CRIADO_EM`**, sem
  Key Lookup e sem `CONVERT_IMPLICIT` em `CRIADO_EM`.

**4) `030_passo_publicar_lotes.sql` com `@MODO = 'SOMBRA'`** e `@CORTE = NULL` (na sombra o corte é automático: agora).
- ✅ Validação, passos do job em ordem:

  | step | nome | sucesso | falha |
  |---|---|---|---|
  | 1 | Exec Procedure Placas | 3 | 2 |
  | 2 | Exec Procedure Placas não criadas | 3 | 2 |
  | 3 | Criação da tabela resultado | 3 | 2 |
  | 4 | **Publicar lotes do gerador** (novo) | 3 | 3 |
  | 5 | Registro controle diario | 1 | 2 |

  (1 = sai com sucesso, 2 = sai com falha, 3 = vai para o próximo, 4 = vai para o step indicado.)
- ✅ `modo_no_comando = SOMBRA`; o dono do job precisa gravar no PROMOFARMA_API (sa/sysadmin já pode).
- ✅ **Depois do próximo ciclo do job** (até 30 min), a segunda parte da validação: um ciclo por execução, `FIM`
  preenchido, poucos segundos; lotes de hoje só com `MODO = SOMBRA` e `ORIGEM` em GONDOLA, PLACA, PROMOCLUBE.
- O passo nunca quebra o fluxo antigo: se ele falhar, o "Registro controle diario" roda do mesmo jeito.

### 2.2 Subir os containers da fila

Só depois do 030. Confira antes que o `.env` está com `GERADOR_MODO=sombra` e `GERADOR_NOTIFICAR_LOJAS=false`.

Os dois serviços entram no compose de **`/var/docker/nginx`** (o mesmo do `gerador_placas_php`), não no do
repositório. Eles usam a **mesma imagem, o mesmo volume e as mesmas redes** do `gerador_placas_php`; não há build.

**a) Ver como o `gerador_placas_php` está declarado (só leitura):**

```bash
docker inspect gerador_placas_php --format '{{.Config.Image}} | {{index .Config.Labels "com.docker.compose.project.config_files"}}'
```

A saída traz a imagem e o arquivo do compose. Troque `ARQUIVO` pelo arquivo que apareceu:

```bash
grep -n -A20 'gerador_placas_php:' ARQUIVO
```

Me mande as duas saídas: eu devolvo o bloco pronto, com os valores reais. Se preferir montar sozinho, o modelo está
no passo c.

**b) Cópia de segurança do compose** (troque `ARQUIVO`):

```bash
cp ARQUIVO ARQUIVO.antes-fila-$(date +%Y%m%d)
```

**c) Acrescentar os dois serviços** no `ARQUIVO`, em `services:`. `IMAGEM` é a do passo a; `volumes`, `networks` e,
se o `gerador_placas_php` tiver, `environment` / `env_file` são **copiados do `gerador_placas_php`**:

```yaml
  gerador_placas_scheduler:
    image: IMAGEM
    command: php artisan schedule:work
    restart: unless-stopped
    volumes:
      - (a mesma linha de volume do gerador_placas_php)
    networks:
      - (as mesmas redes do gerador_placas_php)

  gerador_placas_worker:
    image: IMAGEM
    command: php artisan queue:work --queue=liberar,preparar --max-time=3600 --memory=512
    restart: unless-stopped
    stop_grace_period: 30s
    deploy:
      replicas: 3
    volumes:
      - (a mesma linha de volume do gerador_placas_php)
    networks:
      - (as mesmas redes do gerador_placas_php)
```

Sem `container_name` (com 3 réplicas o nome fixo conflita). Se um dia a imagem do `gerador_placas_php` for
reconstruída, rode de novo o passo e para os dois serviços pegarem a imagem nova.

**d) Validar o arquivo sem subir nada:**

```bash
cd /var/docker/nginx
```

```bash
docker compose config --quiet
```

✅ Nenhuma saída. Qualquer mensagem: **não siga**; volte a cópia do passo b e me mande a mensagem.

**e) Subir só os dois serviços** (dentro de `/var/docker/nginx`; `--no-deps` impede que o compose mexa em qualquer
outro container, inclusive no proxy):

```bash
docker compose up -d --no-deps gerador_placas_scheduler gerador_placas_worker
```

```bash
docker compose ps gerador_placas_scheduler gerador_placas_worker
```

✅ 1 `gerador_placas_scheduler` e 3 `gerador_placas_worker` em `running`. O proxy e os outros sistemas não
reiniciam; o `gerador_placas_http` também não, então **não** precisa recarregar o proxy.

Conferir o que o app está lendo do `.env`:

```bash
docker exec gerador_placas_php php artisan config:show gerador
```

✅ `modo` = `sombra` e `notificar_lojas` = `false`. Qualquer outra coisa: pare aqui e me mande a saída.

Logs dos containers, se precisar (dentro de `/var/docker/nginx`):

```bash
docker compose logs --tail=50 gerador_placas_worker
```

```bash
docker compose logs --tail=50 gerador_placas_scheduler
```

### 2.3 Comparação com o timer, toda manhã (por volta das 08:00)

Rode o **`090_acompanhamento.sql`** (só leitura; cada bloco é independente: selecionar e F5).

- **Bloco A (ciclos de hoje):** `sem_fim = 0`; um ciclo a cada 30 min desde as 07:00; `maior_duracao_ms` de
  poucos segundos.
- **Bloco D (manhã), com `@MODO = 'SOMBRA'`:** toda loja com uma `MANHA`. Sem D1 e com a agenda antiga, o
  primeiro ciclo do job termina por volta das 07:20, então **`DEPOIS DAS 07:15` é esperado na sombra**. O que
  não pode é `SEM NOTIFICACAO MANHA` em loja que tinha lote da noite.
- **Bloco E (fila × timer, por loja)** — o principal:
  - `so_no_timer`: item que o timer soltou e a fila não pegou. **Bom = 0** em todas as lojas. Diferente de 0:
    me mande a loja e o bloco F dela.
  - `so_na_fila`: pode ser maior que 0 sem erro. Inclui `linhas_fila_criadas_ontem` (a fila também solta hoje
    o que nasceu ontem, ex.: promoção que começa hoje; o timer só olha `CRIADO_EM` de hoje).
  - `gondola_substituida`: gôndolas descartadas porque veio um preço mais novo do mesmo produto. É o ganho
    esperado (menos placas repetidas).
- **`gerador:status`** (seção 5): nenhum lote em `ERRO` com 3 tentativas; nenhum `PREPARANDO` parado.

"Bom" ao fim dos 2 dias úteis: `so_no_timer = 0` nos dois dias, sem `ERRO` esgotado, ciclos sem `sem_fim`, e todas
as lojas com `MANHA` `SOMBRA`. Me mande as grades A, D e E dos dois dias antes de marcar a virada.

Ruído esperado só na sombra (o job ainda roda a cada 30 min, e o vigia espera um ciclo a cada 25):
`gerador.vigia.ciclo_atrasado` aparece alguns minutos a cada meia hora, e `gerador.vigia.loja_atrasada` pode
aparecer entre 07:20 e 07:40. Os dois somem depois da virada com a agenda nova (com D1, os dois somem; sem
D1, o `loja_atrasada` das 07:20 ainda pode aparecer — ver seção 7).

---

## 3. Virada (um dia útil, antes das 22:00)

**Quando:** depois que a execução das **18:00** do timer terminar (ela passa loja por loja, de 1 a 110) e antes da
execução das **22:00**. Faça cada script logo depois de um ciclo do job terminar (ele roda às :00 e às :30).

**Antes de começar:** decidir o D1 (seção 7) e o corte (3.3).

### 3.1 040 — só se o D1 for aprovado (Lucas + Marcos)

1. No SSMS, botão direito na procedure `GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS` → "Gerar Script como →
   CREATE para → Arquivo". Guarde a cópia.
2. **`040_proc_passo1_d1.sql` com `@SO_MOSTRAR = 1`** (padrão): só mostra. Na aba Mensagens, leia o trecho em volta
   da âncora `CONVERT(DATE, B.VALIDADE_DE)`: o "depois" deve ter `AND E.PRECO_VENDA = CAST(A.PRECO_VENDA AS numeric(15,2))`
   logo após a âncora, dentro do `LEFT JOIN ... E`. Na dúvida, me mande o texto.
3. **`040_proc_passo1_d1.sql` com `@SO_MOSTRAR = 0`**: aplica.
   - ✅ Validação: D1 `APLICADA`, âncora 1 vez, `modify_date` de agora, sem erro de referência.
   - Qualquer conferência que falhe → mensagem de erro e nada muda.

Sem D1: pule para 3.2.

### 3.2 Desligar o timer

Veja se ele está rodando agora:

```bash
systemctl is-active gerador-placas-recover.service
```

✅ `inactive`. Se for `active` ou `activating`, espere terminar e confira de novo.

```bash
sudo systemctl disable --now gerador-placas-recover.timer
```

```bash
systemctl list-timers gerador-placas-recover.timer --all
```

✅ Sem próxima execução (coluna NEXT vazia / `n/a`).

A partir daqui, **ninguém roda `recuperar-produtos.sh`, `systemctl start gerador-placas-recover.service` nem
`products:recover`**: a fila é a produção, e a trava do script não enxerga a fila (placa sairia em dobro). O
script fica no servidor, com a trava, para a volta atrás (seção 4, passo 4).

### 3.3 Anotar o `@CORTE`

O `@CORTE` diz ao passo publicar a partir de quando os lotes são da fila. Veja o início e o fim da última execução
do timer:

```bash
systemctl show gerador-placas-recover.service -p ExecMainStartTimestamp -p ExecMainExitTimestamp
```

```bash
sudo journalctl -u gerador-placas-recover.service -n 30 --no-pager -o short-iso
```

Escreva no formato ISO, sem fuso: por exemplo, `Thu 2026-12-17 18:41:12 -03` vira `'2026-12-17T18:41:12'`.

**Fim ou início? (decisão em aberto — seção 7)**
- **Fim** (o que o cabeçalho do 030 recomenda): o lote que nasceu **durante** a execução do timer, numa loja que o
  timer já tinha passado, não é pego por ninguém (fica sem placa).
- **Início:** esse lote entra na fila, mas o que o timer **já soltou** durante a execução pode sair de novo (placa
  repetida para algumas lojas).
- Com a virada logo depois da execução das 18:00, a janela entre início e fim é a duração dessa execução.

Guarde os dois horários: vão no retorno para mim.

### 3.4 032 — o "Registro controle diario" deixa de rodar

**`032_remover_passo4.sql`** (não apaga o passo; só desvia).
- ✅ Validação: "Publicar lotes do gerador" com `on_success_action = 1` e `on_fail_action = 2`; o
  "Registro controle diario" continua listado.
- ✅ Rode a contagem de `linhas_controle` agora e de novo depois do próximo ciclo: **não pode crescer**.
- ✅ Histórico, depois do próximo ciclo: o publicar é o último passo executado.

### 3.5 030 em produção

**`030_passo_publicar_lotes.sql` com `@MODO = 'PRODUCAO'` e `@CORTE = '<o horário de 3.3>'`**.
- Sem corte, o script para (de propósito). Sem o 032 antes, também para.
- ✅ Validação: `modo_no_comando = PRODUCAO`, `corte_no_comando` igual ao que você digitou, passos 1–3 iguais,
  passo 4 com sucesso 1 e falha 2.

### 3.6 031 — agenda nova

**`031_agenda_job.sql` com `@COM_D1`** igual à decisão do D1: `1` só se o 040 foi aplicado (o script confere e para se
não achar o D1); `0` sem D1.
- **Salve a grade "ANTES"** da primeira execução ("Salvar resultados como"). É a referência do 099. Numa segunda
  execução o "antes" já é a agenda nova.
- ✅ Validação: a cada 10 min (`freq_subday_interval 10`), `active_start_time 0` (com D1) ou `70000` (sem D1),
  `active_end_time 235959`; passo 1 com `on_success_action 4` apontando para "Criação da tabela resultado".
  A próxima execução pode levar até ~20 min para aparecer atualizada.

### 3.7 `.env` de produção (você edita)

Mude **as duas linhas juntas** e alinhe o vigia com o `@COM_D1`:

| chave | valor |
|---|---|
| `GERADOR_MODO` | `producao` |
| `GERADOR_NOTIFICAR_LOJAS` | `true` |
| `GERADOR_VIGIA_CICLO_INICIO` | `00:00` se `@COM_D1 = 1`; `07:00` se `@COM_D1 = 0` |
| `GERADOR_VIGIA_CICLO_FIM` | `24:00` |

### 3.8 Reiniciar scheduler e workers

```bash
cd /var/docker/nginx
```

```bash
docker compose restart gerador_placas_scheduler gerador_placas_worker
```

(Só os dois serviços da fila; o `gerador_placas_http` não é reiniciado, então o proxy não precisa de reload.)

```bash
docker exec gerador_placas_php php artisan config:show gerador
```

✅ `modo` = `producao`, `notificar_lojas` = `true`, `vigia_ciclo_inicio` igual ao que você pôs. Se aparecer o valor
antigo, não siga: me mande a saída.

### 3.9 Antes de dormir

Depois do próximo ciclo do job:

```bash
docker exec gerador_placas_php php artisan gerador:status
```

✅ Lotes de hoje com `MODO` PRODUCAO publicados depois do corte, indo para `PREPARADO`. Uma troca de preço depois
das 18:00 sai na hora como `AVULSA` (D3); o que nascer depois das 22:00 fica retido até a manhã.

---

## 4. Volta atrás (minutos)

Use se a manhã der errado e não houver correção rápida. Nada é apagado.

**1) `.env` (você edita):** `GERADOR_MODO=sombra` e `GERADOR_NOTIFICAR_LOJAS=false`.

**2) Parar a fila:**

```bash
cd /var/docker/nginx
```

```bash
docker compose stop gerador_placas_worker gerador_placas_scheduler
```

**3) `099_volta_atras.sql`** (SSMS; espere o ciclo do job terminar). Devolve a agenda antiga (30 min,
07:00–23:59), o passo 1 e o publicar para "vai para o próximo", e o publicar para `SOMBRA`.
- Se a grade "ANTES" salva no 031 for diferente de 30 min / 07:00–23:59, ajuste o `sp_update_schedule` do 099
  antes de rodar (está explicado no cabeçalho).
- ✅ Validação: agenda `freq_subday_interval 30`, `active_start_time 70000`, `active_end_time 235959`; todos os
  passos com sucesso 3, menos o "Registro controle diario" (1); publicar com falha 3 e modo SOMBRA.
- ✅ Depois do próximo ciclo: `ETIQUETA_PLACAS_RESULTADO_CONTROLE` volta a receber linhas.

**4) Religar o timer** (depois de ver o controle recebendo linhas):

```bash
sudo systemctl enable --now gerador-placas-recover.timer
```

```bash
systemctl list-timers gerador-placas-recover.timer --all
```

✅ Próxima execução listada. Confira que o script ainda tem a trava (linhas 2 e 3 com `exec 9>` e `flock`):

```bash
head -3 /usr/local/bin/recuperar-produtos.sh
```

Na próxima hora do timer, o journal mostra as lojas sendo processadas:

```bash
sudo journalctl -u gerador-placas-recover.service --since today --no-pager -o short-iso
```

**5) Opcional — continuar a sombra:** com o `.env` já em `sombra`/`false`, subir de novo (dentro de
`/var/docker/nginx`):

```bash
docker compose up -d --no-deps gerador_placas_scheduler gerador_placas_worker
```

**6) Conferir o que ficou da produção** — sempre, logo depois da volta atrás. Ver 4.1 e 4.2 abaixo.

**Só se for preciso:**
- **`040_proc_passo1_d1_volta.sql`** — tira o D1. O 099 não tira, porque o D1 não atrapalha o fluxo antigo.
  Antes dele a agenda precisa começar às 07:00 (o 099 já faz isso). Primeiro com `@SO_MOSTRAR = 1`, depois `0`.
- **`099b_remocoes_SO_COM_OK.sql`** — remoções definitivas (passo publicar, tabelas novas, índice). **Não faz parte
  da volta atrás.** Só com o seu "pode" explícito. A primeira linha é `SET NOEXEC ON`, que continua valendo na aba:
  feche a aba depois (ou rode `SET NOEXEC OFF;`) antes de usar outro script nela.

### 4.1 Lotes `PRODUCAO` que ficaram pendentes (antes de qualquer nova virada)

Com o `.env` em `sombra`, a fila não toca nos lotes e notificações gravados em `PRODUCAO`: o que não tinha sido
liberado **fica parado** (`PENDENTE`, `PREPARANDO`, `PREPARADO`, `ERRO`) — inclusive lote preso numa notificação
que virou `SOMBRA` depois da volta atrás. Nada disso sai sozinho enquanto o modo for `sombra`.

**O risco está na segunda virada:** ao voltar para `GERADOR_MODO=producao`, o despachante pega esses lotes antigos
(e as notificações `ERRO` com tentativa sobrando) e solta na primeira liberação — com preço de dias atrás.
Por isso, **antes de uma nova virada**, confira com o `090_acompanhamento.sql`:

1. **Bloco B**, com `@MODO = 'PRODUCAO'` e trocando, só nessa aba, a linha do `@inicio_hoje` pelo dia da
   primeira virada, por exemplo:
   `DECLARE @inicio_hoje datetime2(3) = '2026-12-17T00:00:00';`
   ✅ Bom: `pendente`, `preparando`, `preparado` e `erro` = 0 em todas as lojas.
2. **Bloco C**, com a mesma troca de data e `@MODO = 'PRODUCAO'`: notificações `ERRO`, `MONTANDO`, `ENVIO_INCERTO`
   ou `SOMBRA` são as que ficaram no meio.
3. Para cada loja com algo diferente de 0: **bloco F** com `@LOJA` e a mesma troca de data (lote a lote, com a
   notificação de cada um).

Me mande as grades B, C e F. **A decisão é sua, lote a lote** (soltar, se o preço ainda vale, ou deixar de fora): eu
preparo o script para o seu "pode". Nunca suba a segunda virada com lote `PRODUCAO` pendente sem essa conferência,
e nunca "solte tudo" para limpar a fila.

### 4.2 Volta atrás depois das 07:00, com a liberação da manhã pela metade

Se a volta atrás foi depois das 07:00 e só parte das lojas recebeu a `MANHA`, há um buraco: os itens que
**nasceram ontem depois do corte** (`@CORTE` da virada, 3.3) estavam só na fila. O timer não os pega de volta — o
passo "Registro controle diario" só leva `CRIADO_EM` de **hoje** (é o filtro do Marcos; ver 2.3). Resultado: as
lojas que **não** receberam a `MANHA` ficam sem as placas desses itens.

Como ver, por loja (`090_acompanhamento.sql`, só leitura):

1. **Bloco D** com `@MODO = 'PRODUCAO'`: lojas com `SEM NOTIFICACAO MANHA` ou com `enviada_em` vazio (a `MANHA`
   não saiu; o status dela — `ERRO`, `ENVIO_INCERTO`, `MONTANDO` — está no bloco C) são as candidatas.
2. **Bloco F** de cada candidata, trocando o `@inicio_hoje` para ontem
   (`DECLARE @inicio_hoje datetime2(3) = '2026-12-17T00:00:00';` — a data de ontem): os lotes com `MODO = PRODUCAO`,
   `PUBLICADO_EM` **de ontem** (e os do primeiro ciclo depois da meia-noite, que podem trazer linhas de ontem) e
   `STATUS` diferente de `LIBERADO`, `SUBSTITUIDO` e `SEM_ITENS` são os itens que a loja não recebeu e o timer não
   vai mandar.
3. Loja que recebeu a `MANHA` (`ENVIADA`): os itens de ontem chegaram. Os nascidos hoje podem vir de novo pelo
   timer (placa repetida, sem falta de placa).

O que fazer: me mande a lista (loja e `LOTE_ID`) do passo 2. **Não religue a produção da fila para "terminar a
manhã"**: ela soltaria também os lotes de hoje, que o timer já está soltando (placa repetida), e voltaria a mandar
aviso para todas as lojas pendentes. Com a lista, você decide: eu preparo a liberação só desses lotes para o seu
"pode", ou você avisa as lojas para gerar esses itens pela tela de impressão. Nada é solto automaticamente.

---

## 5. Operação do dia a dia

Os comandos `docker exec gerador_placas_php ...` rodam de qualquer pasta. Os de `docker compose` (scheduler e
workers) rodam dentro de `/var/docker/nginx`, sempre com o nome do serviço.

### 5.1 Situação da fila

```bash
docker exec gerador_placas_php php artisan gerador:status
```

Uma loja, ou um dia passado (`AAAA-MM-DD`):

```bash
docker exec gerador_placas_php php artisan gerador:status --loja=12
```

```bash
docker exec gerador_placas_php php artisan gerador:status --data=2026-12-18
```

Mostra: lotes publicados no dia por loja e status, lotes com erro (mensagem) e as notificações do dia (modo, tipo,
status, hora criada, hora enviada, tentativas).

Pelo SSMS: `090_acompanhamento.sql` (blocos A a F; o F detalha uma `@LOJA` lote a lote).

### 5.2 Alertas no log

O vigia roda a cada 5 min e escreve em `storage/logs/laravel.log` (nível `alert`). Ele só lê e avisa; nunca muda nada.

```bash
grep 'gerador.vigia' storage/logs/laravel.log | tail -n 30
```

| alerta | o que quer dizer | o que fazer |
|---|---|---|
| `gerador.vigia.loja_atrasada` | 20 min depois da hora de liberação, a loja ainda tem lote da noite sem liberar | `gerador:status --loja=N`; me mandar a saída |
| `gerador.vigia.preparando_demorado` | lote em `PREPARANDO` há mais de 30 min | me mandar o `lote_id` |
| `gerador.vigia.erro_esgotado` | lote em `ERRO` com 3 tentativas: ninguém tenta mais | me mandar `lote_id` e `erro` |
| `gerador.vigia.ciclo_atrasado` | o último ciclo do job terminou há mais de 25 min (dentro do horário do vigia) | conferir o histórico do job no SSMS |
| `gerador.vigia.envio_incerto` | notificação `ENVIO_INCERTO` (ver 5.4) | conferir com a loja; `gerador:reenviar` |
| `gerador.vigia.montando_parada` | montagem de uma loja morreu no meio | o despachante retoma sozinho; se repetir, me avise |
| `gerador.vigia.bloqueado_notificar_lojas` | `GERADOR_MODO=producao` com `GERADOR_NOTIFICAR_LOJAS=false` | corrigir o `.env` (regra de ouro) e me avisar: os lotes presos precisam de ajuste |
| `gerador.vigia.notificacao_erro_esgotada` | notificação em `ERRO` que ninguém mais reenvia | me mandar `notificacao_id` e `erro` |
| `gerador.vigia.loja_sem_cadastro` | lote de loja que não está em `GERADOR_LOJAS` | rodar o `011_carga_lojas.sql` de novo (só insere loja nova) |

Uma vez por manhã sai também `gerador.vigia.resumo_manha` (nível `info`): `lojas`, `notificadas_ate_h15`,
`atrasadas` e `tempo_total_min`.

```bash
grep 'gerador.vigia.resumo_manha' storage/logs/laravel.log | tail -n 1
```

### 5.3 O que cada status quer dizer

**Lote** (`GERADOR_LOTES.STATUS`, um por lote do ERP × loja × origem):

| status | significado |
|---|---|
| `PENDENTE` | publicado pelo job; esperando preparação |
| `PREPARANDO` | um worker está preparando (lendo linhas, aquecendo o cache de imagens) |
| `PREPARADO` | pronto; esperando a liberação da loja (ou o dia de começo da promoção) |
| `LIBERADO` | saiu numa notificação (na sombra: saiu numa notificação `SOMBRA`) |
| `SUBSTITUIDO` | todas as linhas de gôndola foram trocadas por um preço mais novo ou igual ao já liberado |
| `SEM_ITENS` | nada elegível no lote (ex.: só PV) ou loja inativa (`ERRO_MSG = loja inativa`) |
| `ERRO` | falhou; tenta de novo em 1, 5 e 15 min (até 3 tentativas) |

Origem do lote: `GONDOLA` (gôndola), `PLACA` (promoção), `PROMOCLUBE`.

**Notificação** (`GERADOR_NOTIFICACOES.STATUS`, uma por loja × liberação; tipo `MANHA` ou `AVULSA`):

| status | significado |
|---|---|
| `MONTANDO` | gerando os PDFs e gravando as requisições |
| `ENVIADA` | a loja recebeu |
| `ERRO` | o serviço de notificação recusou (resposta 4xx); o despachante reenvia a mesma notificação (sem remontar) |
| `ENVIO_INCERTO` | não se sabe se chegou (resposta 5xx, timeout ou conexão caída no envio). **Nunca é reenviada sozinha** |
| `VAZIA` | tudo foi substituído; nada a enviar |
| `SOMBRA` | simulada (modo sombra); nada foi enviado |
| `DESFEITA` | montagem desfeita antes do envio; os lotes voltaram para a fila. Normal, sem alerta |

`MANHA` é a primeira da manhã e leva a lista de "pendentes de download"; `AVULSA` é durante o dia e leva só o que é novo.

### 5.4 `ENVIO_INCERTO`: como resolver

1. Ver a notificação: `notificacao_id` e `loja` estão no alerta; ou no `gerador:status --loja=N`.
2. **Conferir com a loja** (ou na intranet) se a notificação daquele horário chegou.
3. **Chegou:** não faça nada. O alerta continua por até 2 dias (limite do vigia) — me avise o ID.
4. **Não chegou:** primeiro só ver o que seria enviado:

```bash
docker exec gerador_placas_php php artisan gerador:reenviar 123
```

   Depois, para enviar de fato:

```bash
docker exec gerador_placas_php php artisan gerador:reenviar 123 --confirmar
```

   ✅ "Notificação 123 agora está ENVIADA." (troque `123` pelo `notificacao_id`).
   O comando só aceita notificação em `ENVIO_INCERTO`, e respeita a regra de ouro: em sombra nada sai.

### 5.5 Limites e cuidados

- **RCSI desligado no PROMOFARMA_API:** os PDFs são gerados **fora** de transação; a transação de cada loja só
  segura as gravações das requisições (milissegundos a poucos segundos em loja grande). Quem lê as requisições
  (PriceHub, `/download`, o passo do job) pode esperar esse tanto. É esperado; não mude a opção do banco.
- **`storage/app/montando/`:** os PDFs de produção nascem aqui e vão para `public/img` com o nome final quando as
  requisições são gravadas. O que sobra nesta pasta é de montagem que falhou e foi refeita (órfão, nenhuma loja
  recebeu link para ele). Não é limpo sozinho; confira com `du -sh storage/app/montando` de vez em quando e me
  peça o comando se quiser liberar espaço.
- **O vigia só olha os últimos 2 dias** para alertas de notificação e de `ERRO`. Algo mais antigo não aparece no log:
  use o `gerador:status --data=...` ou o 090.
- **Lote de produção com `GERADOR_NOTIFICAR_LOJAS=false` fica em `PREPARADO` para sempre** (notificação `SOMBRA`,
  sem reenvio). Por isso a regra de ouro.
- **Loja nova** no ERP: rodar o `011_carga_lojas.sql` de novo. **Loja desativada:** mudar `ATIVA` dela em
  `GERADOR_LOJAS` (eu mando o script); o despachante leva os lotes pendentes para `SEM_ITENS`.
- **Datas no SSMS:** as colunas `GERADOR_*` são `datetime2`. Ao filtrar por data, use sempre o formato ISO
  `'2026-12-18T07:00:00'` (o login em português lê `'2026-12-18'` de outro jeito em `datetime`).
- **Deploy no meio do dia** derruba um job em andamento; o despachante retoma sozinho (sem envio duplicado).
- **Limpeza do cache de imagens** roda às 03:00 (`gerador:limpar-cache`): apaga só `.jpg` sem acesso há 7 dias,
  dentro de `storage/app/cache-imagens`.

---

## 6. Roteiro de validação da manhã seguinte à virada

Horários para lojas com liberação às 07:00. **Com D1** (job rodando a noite toda), a `MANHA` sai por volta de
07:05–07:15. **Sem D1**, por volta de 07:20–07:40 (espera o ciclo das 07:00 terminar).

**V1 — 07:00 · o timer não rodou**
- Onde: servidor.
- O que fazer:

```bash
systemctl list-timers gerador-placas-recover.timer --all
```

```bash
sudo journalctl -u gerador-placas-recover.service --since today --no-pager -o short-iso
```

- ✅ Timer sem próxima execução; journal **sem nenhuma linha de hoje**.
- Se não bater: me mande a saída dos dois comandos.

**V2 — 07:15 · o job está rodando a cada 10 min**
- Onde: SSMS, `090_acompanhamento.sql`, bloco A.
- ✅ `sem_fim = 0`; com D1, `primeiro_inicio` logo depois de 00:00; sem D1, às 07:00; `ultimo_fim` há menos de 10 min.
- Se não bater: print do bloco A e do histórico do job.

**V3 — 07:20 (D1) / 07:45 (sem D1) · cada loja recebeu uma `MANHA`**
- Onde: servidor.

```bash
cd /var/docker/nginx/apps/gerador_placas
```

```bash
docker exec gerador_placas_php php artisan gerador:status
```

- ✅ Uma notificação `MANHA` por loja, `Modo` PRODUCAO, `Status` **ENVIADA**, com hora em `Enviada`.
- ✅ Lotes de hoje até 07:00 em `LIBERADO`, `SUBSTITUIDO` ou `SEM_ITENS`; nenhum em `ERRO` com 3 tentativas.
  (Os publicados ontem depois das 22:00 aparecem com `--data=` da data de ontem.)
- Onde: SSMS, 090 bloco D com `@MODO = 'PRODUCAO'`.
- ✅ Com D1: `situacao = OK` em todas as lojas. Sem D1: `DEPOIS DAS 07:15` é esperado; **nenhuma** loja com
  `SEM NOTIFICACAO MANHA`.
- Se não bater: me mande a saída do `gerador:status` e o print do bloco D.

**V4 — 07:30 · a loja vê os links certos**
- Onde: intranet, notificação de hoje de **duas lojas** (uma grande e uma pequena).
- O que fazer: abrir a notificação e clicar em um link de cada tipo de folha que aparecer.
- ✅ Um registro por template/tipo, cada um com link; **Branca** = alterações de preço (gôndola), **Amarela** =
  promoção, **Rosa** = PromoClube. Cada link abre o PDF com os produtos daquela loja.
- ✅ A lista "REGISTROS NÃO IMPRESSOS NAS ÚLTIMAS 72 HORAS" aparece só na `MANHA`.
- Se não bater: print da notificação e do PDF.

**V5 — 07:30 · sem notificação duplicada**
- Onde: intranet das mesmas duas lojas, e `gerador:status --loja=N` de cada uma.

```bash
docker exec gerador_placas_php php artisan gerador:status --loja=12
```

- ✅ **Uma** notificação da manhã por loja (nenhuma do timer, nenhuma repetida). Na intranet, o mesmo número de
  notificações que o `gerador:status` mostra para a loja.
- Se não bater: print da intranet e a saída do comando.

**V6 — 08:00 · contagem por loja bate com o 090**
- Onde: SSMS, 090 bloco C (notificações de hoje por loja), e o `gerador:status --loja=N` de V5.
- ✅ Para as duas lojas: o mesmo número de notificações, os mesmos `NOTIFICACAO_ID`, status `ENVIADA` e as mesmas
  horas nos dois lados. No bloco C, `lotes = liberados + substituidos + sem_itens` em cada notificação.
  (A coluna `lotes` do bloco C inclui lotes publicados ontem depois das 22:00; o `gerador:status` do dia não os
  mostra — para vê-los, `--data=` com a data de ontem.)
- Se não bater: print do bloco C e do bloco F (`@LOJA` = a loja).

**V7 — 08:00 · log do vigia**

```bash
grep 'gerador.vigia.resumo_manha' storage/logs/laravel.log | tail -n 1
```

```bash
grep 'gerador.vigia' storage/logs/laravel.log | grep -v resumo_manha | tail -n 30
```

- ✅ Resumo com `notificadas_ate_h15` igual a `lojas` e `atrasadas: []` (com D1). Sem D1, `atrasadas` pode listar
  lojas — vale o horário do V3.
- ✅ Nenhum `envio_incerto`, `erro_esgotado`, `bloqueado_notificar_lojas` ou `notificacao_erro_esgotada`.
- Se não bater: me mande a saída dos dois comandos.

**V8 — durante o dia · `AVULSA`**
- Quando houver troca de preço depois das 07:00: no `gerador:status`, notificação `AVULSA` `ENVIADA` só para a loja
  afetada, em até ~20 min depois da troca (ciclo do job + preparação).
- Se não aparecer: me mande a loja e o horário da troca.

Me mande o retorno de V1 a V7 (OK ou o print). A virada só conta como fechada depois disso.

---

## 7. Decisões em aberto

- **D1 (Lucas + Marcos):** incluir o preço na condição de existência do passo 1 (040). Com D1, o job roda 24 h
  (`@COM_D1 = 1`, vigia `00:00`) e a `MANHA` sai perto das 07:00. Sem D1, o job fica das 07:00 às 23:59
  (`@COM_D1 = 0`, vigia `07:00`) e a `MANHA` sai por volta de 07:20–07:40. Premissa a confirmar com o Marcos:
  o bloqueio vale para o mesmo encarte e a mesma `VALIDADE_DE`.
- **D2 (PriceHub):** a script 122 filtra por `ORIGEM_IMPRESSAO`? (valor novo: `FILA`). De onde ela lê `MOVIMENTO`?
- **D3 (Lucas):** a janela de retenção começa às 22:00. Troca de preço entre 18:00 e 22:00 sai na hora, como `AVULSA`.
- **Corte da virada — fim ou início da última execução do timer** (3.3): fim = pode faltar placa de lote nascido
  durante a execução; início = pode repetir placa que o timer já soltou nessa execução.
- **Lojas 24 h:** todas começam com liberação às 07:00. Loja com outro horário muda `HORA_LIBERACAO` em
  `GERADOR_LOJAS` (precisa ser antes das 22:00). Falta a lista de quais lojas e qual horário.

---

## 8. Veredito de qualidade

**PASSA (parcial) — não medidos: cobertura, complexidade, dependências, carga** (16/12/2026, modo observação).

Nenhum gate pôde ser medido neste ambiente: a imagem de teste não tem driver de cobertura, não há ferramenta de complexidade PHP instalada, o medidor de dependências não lê PHP e o app não estava no ar para o teste de carga. Os comandos para medir cada gate estão em `docs/qualidade/relatorio.md`. Antes da virada, rode pelo menos a cobertura.

Suíte de testes: 186 testes, 1 skip (GD) — depois da onda de correções da revisão final (16/12/2026).
