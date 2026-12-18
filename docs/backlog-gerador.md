# Backlog do gerador de placas — estado em 18/12/2026

Este arquivo serve de handoff para retomar o trabalho em outra conta ou sessão. Para os detalhes, consulte:
- o runbook da fila: `docs/runbook-gerador-fila.md`;
- a spec: `docs/superpowers/specs/2026-12-16-redesenho-gerador-placas-design.md`;
- o contrato do PriceHub: `docs/api-pricehub-placas-geradas.md`;
- o diagnóstico: `docs/estudo/`.

Regras da casa, que valem para qualquer sessão:
- **Nenhum SQL é executado por agente.** Todo SQL vai como script para o Lucas rodar no SSMS, junto com as consultas de validação.
- **Nada é apagado sem autorização.**
- **O `.env` é editado à mão pelo Lucas.**
- **Nenhuma notificação vai para loja** fora do fluxo normal do timer.

---

## 1. Onde estamos

| Item | Estado |
|---|---|
| Servidor `srv-ubuntu` (`/var/docker/nginx/apps/gerador_placas`) | `main` em **`0be3b10`**, subido em 18/12 por volta das 10:00. Contém a #46 (fila, ainda desligada) e a #47 (API do PriceHub) |
| Volta para o código anterior | `git -C /var/docker/nginx/apps/gerador_placas checkout 39a471a`, só se o journal de uma execução mostrar erro. Para voltar ao código novo: `git ... switch main` |
| Timer `gerador-placas-recover.timer` | Roda às 07:00, 08:45, 12:00, 15:00, 18:00 e 22:00, com a trava `flock` no script (desde 17/12). Disparar à mão **só** com `sudo systemctl start gerador-placas-recover.service` |
| Fila nova (#46) | No código, mas **desligada**: `modo=sombra` e `notificar_lojas=false` (conferido com `config:show gerador` em 18/12). Os scripts SQL e os containers ainda não subiram |
| API do PriceHub (#47) | **No ar.** `GET http://gerador-placas.promofarma.int/api/pricehub/placas-geradas`, com `PRICEHUB_API_TOKEN` nos dois `.env`. Testada em 18/12: 401 sem token e JSON real da loja 102 com token. O http publica a porta **8383** no servidor |
| PR #48 (origem no ERP por folha, `registros[]`, rota de detalhe, hora `HH:MM:SS`, origem corrigida) | **Aberta, sem merge.** 228 testes passando |
| Sessão do Pricehub | Recebeu o contrato e as correções: `COMANDO` = timer, `PADRAO` = manual; hora com fração até a #48 subir. Está montando a tela com a coluna "Origem no ERP" por folha |

### Conferências de 18/12 (antes da 1ª execução com o código novo)

- **08:45 (timer, `COMANDO`):** 87 lojas, 172 PDFs, 2.853 etiquetas. Volume normal.
- **Repetidas hoje:** só geração manual (`PADRAO`).
  - Loja 87: 20 etiquetas, até 3 vezes, entre 01:08 e 01:56.
  - Loja 29: 1 etiqueta.
  - Loja 40: 1 etiqueta.
  - O timer não repetiu nenhuma.
- **Pendentes da `_CONTROLE` sem PDF:** nenhuma.
- O Lucas adiantou a execução das 12:00 via `systemctl start`. **O journal dessa execução ainda não foi conferido.**

---

## 2. Próximos passos, em ordem

1. **Validar o código novo no timer.** Use a primeira execução com volume, a das 12:00 ou a das 15:00 (roteiro na seção 4.1).
2. **Encadear o job do gerador no fim da "Precificação Processamento".** Está em decisão (seção 3).
3. **Timer das 07:00 para 07:15.** É ganho imediato para 01/01: a primeira leva do dia sai às 07:15 em vez de 08:45. Pedir a saída de `sudo systemctl cat gerador-placas-recover.timer` e entregar a alteração com o comando de volta. Com o encadeamento (passo 2), o ganho é ainda maior.
4. **Resolver a #48.** Revisar, fazer o merge e dar `git pull` com o timer `inactive`. Depois, avisar a sessão do Pricehub de que a origem está no ar.
5. **01/01/2027 (etiquetas novas em todas as lojas, mesmos preços, volume muito alto):**
   - **Pergunta aberta:** como essas etiquetas entram no sistema? Pelo job normal, com encarte de `VALIDADE_DE` 01/01, ou por carga em massa? Dá para gerar em 31/12 à noite?
   - Quando houver a resposta, montar a consulta (em CTE) que estima as etiquetas por loja e o tempo do timer. A referência é 2 min para ~80 lojas com 1 a 15 imagens cada.
   - Em 01/01 fica **só o timer**. A fila em sombra pode ser parada em 31/12 se o servidor estiver apertado.
6. **Fase sombra** (runbook §2, depois de 1 ou 2 dias estáveis com o código novo): rodar os scripts 010 → 011 → 020 → 030 com `@MODO='SOMBRA'`, subir os containers da fila e fazer a comparação 090 toda manhã até 30/12.
7. **Virada para a fila:** segunda semana de janeiro (seção 5).
8. **Medir carga** depois do deploy:
   ```bash
   docker run --rm --network host williamyeh/hey -z 30s -c 10 http://localhost:8383/visualizar/inexistente.pdf
   ```
   Mais um teste com o token em `/api/pricehub/placas-geradas`. Esse é o gate que ficou `NÃO MEDIDO` no `/qualidade`.

### Pendências menores
- Perguntar ao Viktor quem gerou PDFs à mão para a loja 87 entre 01:08 e 01:56 de 18/12 (20 etiquetas, até 3 vezes) e as reimpressões de 16/12.
- `storage/app/cache-imagens` cresce sem limpeza até o scheduler da fila subir. Conferir uma vez por dia com `du -sh .../storage/app/cache-imagens`.
- Levar ao Marcos os pontos de estoque do CD.
- Avisar o time de pricing: as etapas 1 a 6 da "Precificação Processamento" estão com "Ao falhar → ir para a próxima", então o preço é aplicado mesmo que uma etapa anterior falhe.
- Problemas antigos, cada um para uma PR própria:
  - a API legada (`routes/api.php`) não tem autenticação, porque o `TokenAuth` está órfão;
  - o login reescreve o `.env`;
  - limpar nomes em inglês e `Generetor`.
- Aguardando o "pode" do Lucas: remover a rede `gerador_placas_default` e os arquivos de teste em `/tmp` do container http.

---

## 3. Encadear o gerador na "Precificação Processamento" (em decisão)

**O que se sabe:**
- A **"PROMOFARMA - PRICING - Precificação Processamento"** roda todo dia às 01:00, tem 7 etapas e a última é "4.0 Aplica Preço da Precificação". Leva de 22 min a 1h40 (em 18/12, 1h40, terminando às 02:41).
- O "Processamento Madrugada" está **desabilitado e morto**, segundo o Lucas. Também estão desabilitados: Processa Precificação Manual, Auto Precificação Margem e Tier, Atualização Semanal e Proffer Formulários.
- Ficam habilitados: Cancelamento Promoções ERP (15 min), Gravar PromoClube (madrugada), Replicação PromoClube (15 min) e Replicação Contratos Marketing (15 min). Ainda falta confirmar Promoções Retorna Preço, Replica Encarte/Flexíveis e Replicação ERP (lotes pendentes).

**A proposta:**
- Acrescentar a **etapa 8** `EXEC msdb.dbo.sp_start_job @job_name = 'PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS'` e mudar a etapa 7 para "No êxito → próxima".
- O job do gerador roda às ~01:40, o passo 4 grava a `_CONTROLE` com data de hoje, e o **timer das 07:00 já notifica** (hoje a primeira leva só sai às 08:45). Funciona com o timer antigo.

**Falta, antes do script:**
1. O Lucas rodar `database/sql/092_jobs_da_madrugada.sql`, que lista os jobs executados entre 01:00 e 07:00 nos últimos 7 dias. Objetivo: confirmar que nenhum job altera **preço de venda** depois da precificação.
2. Ver se o **Cancelamento de Promoções** cancela de madrugada. Se cancelar depois das ~02:00, a placa da promoção já teria sido criada e a loja imprimiria uma placa cancelada.
3. Ver o horário do **Gravar PromoClube**. Se for depois da precificação, a folha rosa continua saindo às 08:45, o que não piora nada.
4. Avisar o dono do job de pricing. A etapa nova só dispara o job do gerador.

O script entregue precisa ter: a consulta "antes" (etapas e ações da 7), a alteração, a consulta "depois" e o script de volta (remover a etapa 8 e devolver a etapa 7 para "Sair com êxito"). Os passos são achados pelo nome, nunca pelo número.

**Na virada da fila,** o encadeamento continua valendo como gatilho extra. A fila (gôndola vigente + D1) é o que protege contra uma troca de preço que aconteça depois da etiqueta já criada.

---

## 4. Como validar

### 4.1 Execução do timer com o código novo (a cada deploy)
```bash
systemctl is-active gerador-placas-recover.service
sudo journalctl -u gerador-placas-recover.service --since "-15 min" --no-pager -o short-iso | tail -40
```
- **Só rode depois que a execução terminar** (`inactive`).
- ✅ O esperado é terminar em `Deactivated successfully`, sem `ERROR`, `Exception` ou `failed`. Na referência de 17/12, 08:45 levou 2 min 3 s para ~80 lojas, sem falhas.
- Abra uma notificação de loja gerada depois do deploy. As cores, os tipos e o link de download devem estar como sempre.
- **Se der erro:** rode o `checkout 39a471a` e mande o journal.
- **Nunca faça `git pull` com o serviço `active`.**

### 4.2 Consultas de conferência no SSMS (em CTE)
Estão em `database/sql/091_conferencia_geracao_do_dia.sql`, em três blocos:
1. Resumo por hora × origem: lojas, PDFs e etiquetas.
2. Etiqueta repetida em mais de um PDF hoje. O esperado é nenhuma com `COMANDO`.
3. Linhas da `_CONTROLE` de hoje sem PDF. O esperado é nenhuma, ou só as que entraram depois da última execução.

### 4.3 API do PriceHub
```bash
curl -s -o /dev/null -w "%{http_code}\n" "http://localhost:8383/api/pricehub/placas-geradas?de=$(date +%F)"
T=$(grep '^PRICEHUB_API_TOKEN=' /var/docker/nginx/apps/gerador_placas/.env | cut -d= -f2- | tr -d '"\r'); curl -s -H "Authorization: Bearer $T" -H "Accept: application/json" "http://localhost:8383/api/pricehub/placas-geradas?de=$(date +%F)&loja[]=102" | head -c 1500
```
- ✅ O primeiro comando deve devolver `401`.
- ✅ O segundo deve devolver o JSON com `registros` batendo com a notificação da loja.
- Depois da #48, cada folha também traz `origens[]`, e a `hora` vem como `HH:MM:SS`.

---

## 5. Com o que se preocupar na virada (segunda semana de janeiro)

Roteiro completo: runbook §3 (virada), §4 (volta atrás) e §6 (validação da manhã seguinte).

### Decisões que precisam estar fechadas antes (runbook §7)
- **D1 (Lucas + Marcos):** incluir o preço na condição de existência do passo 1 (`040`). Sem D1, o job fica das 07:00 às 23:59 (`@COM_D1 = 0`, vigia `07:00`).
- **D2 (PriceHub):** a script 122 filtra por `ORIGEM_IMPRESSAO`? O valor novo é `FILA`.
- **D3:** a janela de retenção começa às 22:00.
- **`@CORTE`:** usar o fim ou o início da última execução do timer.
- **Lojas 24 h:** lista e horário de liberação.
- **Encadeamento** na precificação (seção 3).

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

### Volta atrás
- O roteiro está no runbook §4: `099_volta_atras.sql`, religar o timer e o `.env` em sombra.
- As remoções definitivas (`099b`) **só com o ok do Lucas**.
