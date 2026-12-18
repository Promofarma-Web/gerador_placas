# Backlog do gerador de placas: estado em 18/12/2026 (tarde)

Este arquivo serve de handoff para retomar o trabalho em outra conta ou sessão. Para os detalhes, consulte:
- o runbook da fila: `docs/runbook-gerador-fila.md`;
- a spec: `docs/superpowers/specs/2026-12-16-redesenho-gerador-placas-design.md`;
- o contrato do PriceHub: `docs/api-pricehub-placas-geradas.md`;
- o diagnóstico: `docs/estudo/`.

Regras da casa, que valem para qualquer sessão:
- **Nenhum SQL é executado por agente.** Todo SQL vai como script para o Lucas rodar no SSMS, junto com as consultas de validação.
- **Nada é apagado sem autorização.**
- **O `.env` é editado à mão pelo Lucas.**
- **Nenhuma notificação vai para loja** fora do fluxo normal do timer. A exceção é a **loja 1**, fechada, que é a loja de teste (seção 4.4).

---

## 1. Onde estamos

| Item | Estado |
|---|---|
| Servidor `srv-ubuntu` (`/var/docker/nginx/apps/gerador_placas`) | `main` em **`02897a7`**, subido em 18/12 por volta das 14:25. Contém a #46 (fila, ainda desligada), a #47 e a #48 (API do PriceHub), a **#50** (download de imagens em blocos, sem estouro de memória) e a **#51** (API do PriceHub ignora a loja 1) |
| Volta para o código anterior | `git -C /var/docker/nginx/apps/gerador_placas checkout 90f75b7` (sem a #50/#51), `0be3b10` (sem a #48) ou `39a471a` (sem a #46/#47), **só com o timer `inactive`** e só se o journal mostrar erro. Para voltar ao código novo: `git ... switch main` |
| Ambiente | `.env` do servidor com **`APP_ENV=production`** e **`APP_DEBUG=false`** desde 18/12 por volta das 11:00. O backup está em `.env.bak-20261218`. A config não está em cache (não existe `bootstrap/cache/config.php`), então mudança no `.env` vale na hora |
| Timer `gerador-placas-recover.timer` | Roda às **07:15, 07:30**, 08:45, 12:00, 15:00, 18:00 e 22:00. Até 18/12 a primeira execução era às 07:00. Backups: `.timer.bak-20261218` (original) e `.timer.bak-20261218-0715` (sem as 07:30). O script `/usr/local/bin/recuperar-produtos.sh` tem trava `flock` e chama só `php -d memory_limit=1024M artisan products:recover --loja=N --agrupar --paralelo=1`, das lojas 1 a 110. O **1 GB** entrou em 18/12 por volta das 14:50 (backup `recuperar-produtos.sh.bak-20261218-mem`). Para disparar à mão, use **só** `sudo systemctl start gerador-placas-recover.service` |
| Fila nova (#46) | No código, mas **desligada**: `modo=sombra` e `notificar_lojas=false`. Os scripts SQL e os containers ainda não subiram |
| API do PriceHub (#47 + #48 + #51) | **No ar** em `http://gerador-placas.promofarma.int/api/pricehub/placas-geradas` e `/{requisicao}`. Validada em 18/12: 401 sem token, 404 para requisição inexistente, listagem e detalhe com dados reais. Desde a #51, a loja 1 (`PRICEHUB_LOJAS_IGNORADAS`, padrão `1`) fica de fora |
| Sessão do Pricehub | Tem o contrato, foi avisada de que a #48 está no ar e ajustou a tela na branch `feat/impressao-lojas`, ainda não em produção, atrás da chave `IMPRESSAO_LOJAS_ATIVO`. Na gôndola, a tela ignora o número de `registros` que é igual ao lote. Foi avisada de que, nas promoções, `registros` tem de 9 a 12 números e que precisa ligar **todos** |

### Validação do código novo em 18/12
- **10:27 (manual, sem volume):** percorreu as 110 lojas em 1 min 22 s, sem erro.
- **11:39 (loja 1, com volume, em `production`):**
  - Foram copiadas 4 linhas vigentes da `ETIQUETA_PLACAS_RESULTADO` para a `_CONTROLE`, com `LOJA = 1` e `CRIADO_EM = agora`.
  - Depois, `products:recover --loja=1 --todos` gerou 4 PDFs: gôndola 94, PromoClube 88, 2ª unidade 89 e De/Por 90.
  - A notificação saiu com as 4 cores certas, e a API trouxe origem, folhas e lotes certos.
  - **Não foram testados** Leve X Pague Y e Leve e Pague, porque nenhuma promoção desses tipos estava vigente.
  - As linhas de teste somem sozinhas no passo 4 do job do dia seguinte.
  - A requisição 12848 (gôndola) ficou com `baixado = true` porque foi aberta pelo download.

### Teste de carga em 18/12 (loja 1, etiquetas copiadas das lojas 43 e 40)

| Hora | Código e memória | Fase 1 (imagens) | Falhas | Resultado |
|---|---|---|---|---|
| 14:03 | antes da #50, 256 MB | caiu com 2.506 | — | `Allowed memory size of 268435456 bytes exhausted` |
| 14:09 | antes da #50, 1 GB | 63 s (~79 img/s) | 0 | 7 templates, 21 PDFs, notificação ok |
| 14:26 | #50 (blocos de 500), 256 MB | 139 s (~36 img/s) | 1 (refeita na fase 2) | ok |
| 14:41 | #50 com bloco único, 1 GB | 133 s | 0 | ok |
| 16:14 | #50, 1 GB, **10.004 etiquetas** (43 + 40) | 120 s para **5.675 imagens** (~47 img/s) | 0 | fase 2 em **6 s**, inclusive o template 94 com 7.270 etiquetas; 7 templates, notificação ok |

- **A #50 resolve a memória**, e os blocos custam ~5% de tempo (139 s × 133 s no mesmo horário).
- **A velocidade varia com a carga da API de templates**: as mesmas 5.000 imagens levaram 63 s e 133 s com meia hora de diferença.
- **A fase 2 (PDFs) aguenta o volume de 01/01**: 10 mil etiquetas em 6 s, ainda com 256 MB no processo filho.
- **O cache aproveita imagem entre lojas**, ao contrário do que este backlog dizia antes: a chave (`GenerateImage::key`) ignora `store`, `nameplate_label_printing` e `quantity`. Mesmo produto, mesmo preço e mesmo template viram uma imagem só: as 10.004 etiquetas das lojas 43 e 40 deram 5.675 imagens (43% reaproveitadas).
- **Por que o timer mostra "0 já baixadas por outra loja"**: o script roda cada loja num `docker exec` separado, e cada processo tem o próprio cache (`storage/app/image-cache/<uuid>`, apagado no fim). Sem `--loja`, o `products:recover` baixa as imagens de todas as lojas no mesmo cache.
- A loja 1 recebeu 5 notificações de teste nessa tarde, que não aparecem no PriceHub (#51). As 10.004 linhas saem da `_CONTROLE` no passo 4 do job de 19/12.

### Histórico de 01/12 (o ensaio de 01/01)
- Virada de mês com troca grande: **17 GB de PDF** no dia, ~400 mil etiquetas.
- A execução das 07:00 levou 2 h (até 09:01) e falhou em quase todas as lojas com volume: `Tried to bind parameter number 2101` (limite de 2.100 parâmetros do SQL Server). No dia foram 411 "ERRO na recuperação". Corrigido no mesmo dia (`41563b5`, consultas por ID em blocos de 2.000) e validado em 18/12 com ~4 mil e ~7 mil IDs num template.
- Depois da correção, execuções manuais às 17:58 e 18:16 (interrompidas) e a das 18:28, que terminou às 21:26: **~3 h** para o que faltava.

### Disco em 18/12
- `/` com 491 GB: **85 GB livres** (83%) depois do `docker builder prune -f` (liberou ~12 GB de cache de build).
- `public/img`: 37 GB, quase tudo de dois dias, **01/12 (17 GB)** e **16/12 (11 GB)**. Um dia normal gera de 0,03 a 0,3 GB.
- PDF: ~43 KB por etiqueta (216 MB para 5.000). 01/01 com ~900 mil etiquetas ≈ **39 GB**, deixando ~46 GB livres (~91%).
- Ainda recuperável: 73,6 GB de imagens Docker sem container, mas o servidor é compartilhado; só com quem cuida das outras aplicações.

---

## 2. Próximos passos, em ordem

1. **19/12, a partir das 07:35:** conferir as execuções das 07:15 e 07:30 (roteiro na seção 4.1). Ver também se a das 12:00 e a das 15:00 de 18/12 terminaram sem `ERRO`.
2. **01/01/2027, etiquetas da Reforma Tributária** (linha "Tributos contidos no preço: R$ xx,xx" em todas as etiquetas e placas):
   - **Entrega:** as lojas recebem às **07:00**, e **não antes**, porque os preços mudam na madrugada. Em 01/01 fica **só o timer**; a fila em sombra pode ser parada em 31/12.
   - **Volume:** todos os itens com estoque + demanda > 0 mudam de preço: ~10 mil etiquetas por loja, **~900 mil** na rede (10 mil produtos × 90 lojas). Cada loja recebe ~35 links (300 etiquetas por PDF) e imprime ~400 folhas.
   - **Tempo, pelo timer normal** (uma loja por processo, sem cache entre lojas): **3 a 6 h** de imagens a partir das 07:15, conforme a carga da API de templates; as lojas recebem uma a uma.
   - **Tempo, num processo só** (`products:recover --agrupar` sem `--loja`, ou com a lista das lojas): o cache vale entre lojas, e as lojas de SP têm quase os mesmos preços. As ~900 mil etiquetas devem cair para dezenas de milhares de imagens: **minutos** de imagens e ~10 min de PDFs. Cuidados: todas as lojas recebem juntas, no fim; e um erro fatal derruba todas, não só uma. **Decidir antes da virada**; dá para medir as imagens únicas de uma manhã sem gerar nada, com uma alteração pequena no código.
   - **Valor do imposto:** gravado pelo Lucas na procedure do ERP, a partir da `PRODUTOS_PARAMETROS_TRIBUTARIOS_TERCEIROS` (retorno da iMendes; CBS e IBS `*_ALIQUOTA_EFETIVA`, com vigência). O gerador só repassa um campo novo no payload.
   - **Pendências:** fórmula do Fernando (cobrada desde 16/12); operação fiscal de venda (o "F16 saída SP-SP"); alíquotas de 2027 na tabela (em 18/12, tudo com vigência 2026); teste de impressão dos layouts novos, já criados pelo Marketing; template novo no `Type::doTemplate`.
   - **Para encurtar a manhã (com o Vini):** escalar a API de templates na virada, se 01/01 ficar no timer normal.
3. **Fase sombra** (runbook §2, depois de 1 ou 2 dias estáveis com o código novo): rodar os scripts 010 → 011 → 020 → 030 com `@MODO='SOMBRA'`, subir os containers da fila e fazer a comparação 090 toda manhã até 30/12.
4. **Virada para a fila:** segunda semana de janeiro (seção 5).
5. **Medir carga** (o gate que ficou `NÃO MEDIDO` no `/qualidade`):
   ```bash
   docker run --rm --network host williamyeh/hey -z 30s -c 10 http://localhost:8383/visualizar/inexistente.pdf
   ```
   Fazer mais um teste com o token em `/api/pricehub/placas-geradas`. O `docs/qualidade/relatorio.md` ainda mostra a porta 8080, mas a certa é a **8383**.

### Feito em 18/12
- ~~Validar o código novo no timer~~: validado na loja 1 (seção 1).
- ~~Encadear o gerador na "Precificação Processamento"~~: **descartado** (seção 3).
- ~~Timer das 07:00 para 07:15~~: feito, com reforço às 07:30.
- ~~Resolver a #48~~: revisada, testada (228 testes), mesclada (`6a43b4b`), no servidor e com o Pricehub avisado.
- ~~D2 (script 122 do PriceHub)~~: respondida (seção 5).
- `APP_DEBUG=false` e `APP_ENV=production` no servidor.
- ~~Estouro de memória acima de ~2.500 imagens por loja~~: #50 mesclada (`78e919c`), no servidor e validada com 5.000 imagens em 256 MB. Script do timer com 1 GB de folga.
- ~~Loja 1 nos números do PriceHub~~: #51 mesclada (`02897a7`) e no servidor.

### Pendências menores
- Perguntar ao Viktor quem gerou PDFs à mão para a loja 87 entre 01:08 e 01:56 de 18/12 (20 etiquetas, até 3 vezes) e as reimpressões de 16/12.
- `storage/app/cache-imagens` cresce sem limpeza até o scheduler da fila subir. Conferir uma vez por dia com `du -sh .../storage/app/cache-imagens`.
- `storage/app/image-cache/<uuid>`: cada `products:recover` cria uma pasta e apaga no fim. A execução que caiu por memória em 18/12 às 14:03 deixou uma pasta com 2.506 imagens, aguardando o "pode" do Lucas.
- Levar ao Marcos os pontos de estoque do CD.
- Avisar o time de pricing: as etapas 1 a 6 da "Precificação Processamento" estão com "Ao falhar → ir para a próxima" (`on_fail_action = 3`). Só a 7 sai com falha. Então o preço é aplicado mesmo que uma etapa anterior falhe.
- Na virada, pedir ao PriceHub o rótulo de `FILA` em `promocoes_vitrine.ROTULO_ORIGEM_PLACA`. Sem ele, a Vitrine mostra "Outra".
- Problemas antigos, cada um para uma PR própria:
  - a API legada (`routes/api.php`) não tem autenticação, porque o `TokenAuth` está órfão;
  - o login reescreve o `.env`;
  - limpar nomes em inglês e `Generetor`;
  - API do PriceHub: `impressoes` do registro não conta as `etiquetas_sem_detalhe`, e um id gigante no detalhe dá 500 em vez de 404.
- Aguardando o "pode" do Lucas: remover a rede `gerador_placas_default`, os arquivos de teste em `/tmp` do container http e as cópias temporárias da sessão em `/tmp/claude-1000/.../scratchpad/` (`pr48-*`, `backlog-*`, este último um `git worktree`).

---

## 3. Encadear o gerador na "Precificação Processamento": DESCARTADO (18/12)

A ideia era acrescentar uma etapa 8 na "PROMOFARMA - PRICING - Precificação Processamento" (01:00, 7 etapas,
termina entre 01:22 e 02:41) para disparar o job do gerador de madrugada. **Não vamos fazer isso.** As agendas do
`msdb`, conferidas em 18/12, mostram dois jobs que rodam **depois** da precificação:

| Job | Quando roda | Problema se a placa nascer às ~02:00 |
|---|---|---|
| `PRICING - Cancelamento Promocoes ERP (15 min)` | a cada 15 min, das **01:05 às 03:20** e das **04:35 às 23:50** | Uma promoção cancelada depois da placa sai impressa |
| `PROMOFARMA - CRM - OPTIN PROMO CLUBE - CORRIGE PREÇOS CLUBE` | das **06:00 às 07:00** | A folha rosa sai com o preço do Clube antes da correção |

Os jobs abaixo rodam antes da 01:00 ou em horários que não atrapalham:
- Gravar PromoClube (00:10);
- Retorna Preço e Replica Encarte (00:30);
- Replicação ERP (22:00);
- replicações das 06:00 em diante, que entram no job das 07:00.

Outros jobs da madrugada não foram abertos (por exemplo "SUPPLY - 99 - Procfit - Processamentos" e
"DEV - PROCESSAMENTO DIARIO").

**O que ficou no lugar:** o timer às 07:15 e às 07:30. A primeira rodada do job do gerador (07:00) terminou até
07:11 em 7 de 9 dias (05/12 a 18/12) e passou disso em dois: 07:16:47 e 07:21:59. As 07:15 pegam a leva na maioria
dos dias, e as 07:30 pegam o atraso. Não há placa repetida, porque o gerador ignora os IDs já gerados e a `flock`
impede execuções sobrepostas.

**Na virada da fila**, a mesma lógica vale para a hora de liberação da `MANHA`: ela deve sair depois que o job das
07:00 termina.

---

## 4. Como validar

### 4.1 Execuções do timer (a cada mudança de código ou de horário)
```bash
systemctl is-active gerador-placas-recover.service
```
```bash
sudo journalctl -u gerador-placas-recover.service --since "AAAA-MM-DD HH:MM:SS" --no-pager -o short-iso | grep -vE "Nenhum produto encontrado|: 0 imagens|Fase [12]|Gerando PDFs das lojas|Enviando notificações|=====|Iniciando recuperação|executada com sucesso"
```
- O `--since` precisa de data completa. `today 11:50` não funciona.
- **Só rode depois que a execução terminar** (`inactive`).
- ✅ O esperado é `Starting`, as lojas com imagens e PDFs, e `Succeeded`/`Finished`, sem `ERRO na recuperação da loja N`. Para comparar: em 17/12, a de 08:45 levou 2 min 3 s para ~80 lojas, e em 18/12 levou 3 min 12 s para 87 lojas e 172 PDFs.
- **Manhã (07:15 e 07:30):** o esperado são dois `Starting`, com a maioria das lojas na das 07:15. "Já existe uma recuperação em andamento" às 07:30 não é problema.
- Abra uma notificação de loja gerada depois da mudança. As cores, os tipos e o link de download devem estar como sempre.
- **Se der erro:** rode o `checkout` da versão anterior (seção 1) e mande o journal.
- **Nunca faça `git pull` com o serviço `active`.**

### 4.2 Consultas de conferência no SSMS (em CTE)
Estão em `database/sql/091_conferencia_geracao_do_dia.sql`, em três blocos:
1. Resumo por hora × origem: lojas, PDFs e etiquetas.
2. Etiqueta repetida em mais de um PDF hoje. O esperado é nenhuma com `COMANDO`.
3. Linhas da `_CONTROLE` de hoje sem PDF. O esperado é nenhuma, ou só as que entraram depois da última execução.

### 4.3 API do PriceHub
```bash
curl -s -o /dev/null -w "%{http_code}\n" "http://localhost:8383/api/pricehub/placas-geradas?de=$(date +%F)"
```
```bash
T=$(grep '^PRICEHUB_API_TOKEN=' /var/docker/nginx/apps/gerador_placas/.env | cut -d= -f2- | tr -d '"\r'); curl -s -H "Authorization: Bearer $T" -H "Accept: application/json" "http://localhost:8383/api/pricehub/placas-geradas?de=$(date +%F)&loja[]=102" | head -c 1500
```
```bash
T=$(grep '^PRICEHUB_API_TOKEN=' /var/docker/nginx/apps/gerador_placas/.env | cut -d= -f2- | tr -d '"\r'); curl -s -H "Authorization: Bearer $T" -H "Accept: application/json" "http://localhost:8383/api/pricehub/placas-geradas/NNN" | head -c 1500
```
- ✅ O primeiro comando deve devolver `401`.
- ✅ O segundo deve devolver `registros` com `hora` em `HH:MM:SS`, `impressoes` e `folhas[].origens[]`.
- ✅ O terceiro (troque `NNN` por uma `requisicao` real) deve trazer `produtos[]` em cada origem. Uma requisição inexistente dá `404`.
- ✅ Um erro (por exemplo `/abc`) devolve só `{"message": ...}`, **sem trace**. Se aparecer `exception`/`trace`, o `APP_DEBUG` voltou para `true`.

### 4.4 Teste ponta a ponta na loja 1 (fechada)
Serve quando é preciso validar a geração com volume e o timer não tem pendências. A notificação aparece em
`notificacao.promofarma.int/recipient/1`.
1. **SSMS:** copiar uma linha vigente por tipo × formato da `ETIQUETA_PLACAS_RESULTADO` para a `_CONTROLE`, com
   `LOJA = 1` e `CRIADO_EM = GETDATE()`. Usar `INSERT ... SELECT` com a lista de colunas montada por `sys.columns`
   (sem a identity `ID_CONTROLE`), dentro de uma transação, com conferência antes do `COMMIT`. O `ID` original é
   mantido, então a notificação e a API acham a folha certa. Só a `_CONTROLE` é alterada, e o passo 4 do job apaga
   as linhas no dia seguinte.
2. **Servidor:**
   ```bash
   sudo flock -n /var/lock/recuperar-produtos.lock docker exec gerador_placas_php php artisan products:recover --loja=1 --agrupar --paralelo=1 --todos
   ```
   Rode logo depois do `INSERT`: se um ID ainda não foi gerado em nenhuma loja, a próxima execução do timer pega a
   loja 1, e com milhares de linhas isso atrasa todas as outras lojas (a loja 1 é a primeira do laço).
3. Conferir a notificação. A API do PriceHub **não mostra a loja 1** desde a #51; para conferir por ela, rode com
   `PRICEHUB_LOJAS_IGNORADAS` vazio, ou confira no SSMS. Abrir os PDFs pelo link `/visualizar`, que não marca download.

---

## 5. Com o que se preocupar na virada (segunda semana de janeiro)

Roteiro completo: runbook §3 (virada), §4 (volta atrás) e §6 (validação da manhã seguinte).

### Decisões que precisam estar fechadas antes (runbook §7)
- **D1 (Lucas + Marcos):** incluir o preço na condição de existência do passo 1 (`040`). Sem D1, o job fica das 07:00 às 23:59 (`@COM_D1 = 0`, vigia `07:00`).
- ~~**D2 (PriceHub)**~~: **respondida em 18/12.** A script 122 (`api/scripts/migracoes/122_impressao_intranet.sql`) não filtra por `ORIGEM_IMPRESSAO`, só por `DATA_REQUISICAO` (10 dias), `PROCFIT_TIPO` e `DOWNLOAD_REALIZADO = 'S'`. `FILA` entra nas contagens sem mudança. Falta só o rótulo de `FILA` na Vitrine (pendências menores).
- **D3:** a janela de retenção começa às 22:00.
- **`@CORTE`:** usar o fim ou o início da última execução do timer.
- **Lojas 24 h:** lista e horário de liberação.
- **Hora da `MANHA`:** a liberação deve sair depois que o job das 07:00 termina (seção 3).

### Riscos

| Risco | Como se proteger |
|---|---|
| **Notificar loja sem querer** | A sombra tem duas travas (`GERADOR_MODO=sombra` e `GERADOR_NOTIFICAR_LOJAS=false`), e a `GravacaoSombra` nunca grava `REQUISICOES_*`. Só mudar o `.env` na virada (runbook §3.7) |
| **Timer e fila juntos** (placa em dobro) | Desligar o timer **antes** do 030 em produção (§3.2) e anotar o `@CORTE` |
| Job SQL alterado com o job rodando | Esperar o ciclo terminar. Os scripts acham os passos pelo nome e param se não acharem |
| `retry_after` × `job_timeout` | `DB_QUEUE_RETRY_AFTER=660` precisa ser maior que `GERADOR_JOB_TIMEOUT=600` |
| `optimize:clear` / `cache:clear` | **Nunca.** O cache é `database` na conexão do ERP |
| Restart do `gerador_placas_http` | O proxy `nginx` dá 502 até `docker exec nginx nginx -t && docker exec nginx nginx -s reload` |
| Containers novos (scheduler/worker) | Entram no compose de `/var/docker/nginx`, não no do repositório |
| Disco | `cache-imagens` e `sombra_dir` crescem. O `gerador:limpar-cache` roda às 03:00 pelo scheduler |
| RCSI desligado no `promofarma_api` | Transações do `LiberarLoja` precisam ser curtas, então não fazer `ALTER DATABASE` |
| Rollback de migration | Com `APP_ENV=production` (desde 18/12), o `down()` das migrations da fila é bloqueado. A volta atrás é sempre o `099` |

### Volta atrás
- O roteiro está no runbook §4: `099_volta_atras.sql`, religar o timer e o `.env` em sombra.
- As remoções definitivas (`099b`) **só com o ok do Lucas**.
