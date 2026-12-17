# SDD ledger — plan: docs/superpowers/plans/2026-12-16-redesenho-gerador-placas.md
Spec: docs/superpowers/specs/2026-12-16-redesenho-gerador-placas-design.md
Worktree: /var/docker/apps/gerador-placas/.worktrees/fila (branch feat/fila-gerador, base 35302d3)

## Regra do Lucas (16/12): NENHUMA notificação real para loja. Trava dupla no plano (35302d3). Vai em todo dispatch.

## Pre-flight
| Tarefas | Ponto | Achado | Ruling |
|---|---|---|---|
| T4 x T5 | PaperInterface vira caminhos (T4); BatchLabelGenerator só se adapta na T5 | suíte quebrada entre as duas | Ruling: T4 e T5 no mesmo dispatch, commits separados — evita estado quebrado — custo: diff de review maior |
| T11 x T12 | T11 consome EnvioNotificacao, que só nasce na T12 | ordem invertida | Ruling: executar T12 antes de T11; o teste "erro_500 reenvia sem remontar" (depende do job) vai para a T11 — custo: nenhum |
| T1 x T6 | T1 cria ETIQUETA_PLACAS_RESULTADO com colunas de LinhaResultado (T6) | T6 não existe ainda | Ruling: T1 usa o superconjunto das colunas lidas hoje por StorePapersGenerator::payload, NotificationPaperQuery e DailyProductsQuery + ID, LOJA, IMPRESSAO_ETIQUETA_PLACA, CRIADO_EM, TIPO_FOLHA, COR_PLANO_FUNDO, DATA_VALIDADE_PRODUTO, SUBTITULO_2 |
| T2 | depende de consulta do Lucas (000) e da definição da procedure | bloqueio humano | Ruling: T2 passo 1 primeiro (só 000_conferencias.sql); demais passos da T2 por último, com o retorno do Lucas |
| T13 | gerador:limpar-cache apaga arquivos | regra de não apagar | ok: prevista na spec 8.2 item 4, só *.jpg do cache da própria aplicação; testes em /dev/shm |
| demais | texto interno consistente | — | — |

Ordem: T2a, T1, T3, T4+T5, T6, T7, T8, T9, T10, T12, T11, T13, T14, T15, T2b, T16
Task 2a: complete (daa6507, só leitura; conferido pelo controlador: sem DML/DDL, sem SELECT *). Aguardando retorno do Lucas para T2b.
T1 BASE=daa6507 dispatched (sonnet)
T1 impl d2b7825 DONE_WITH_CONCERNS.
Ruling: testes rodam em PHP 8.5 (composer:2); revisão final roda a suíte também em php:8.3 — custo se errado: uso de sintaxe 8.4+ só apareceria no deploy.
Ruling: coluna loja/LOJA — caixa real a confirmar no bloco 1 do 000; T6 LinhaResultado lê sem depender da caixa — custo: nenhum.
T1 review: Needs fixes (1 Important: LOG_IMPRESSOES_PLACAS em sqlsrv_secondary mas Logs usa a conexão default).
Ruling: nos testes, database.default aponta para sqlsrv_secondary — o diagnóstico (15.1) viu LOG_IMPRESSOES_PLACAS no promofarma_api; bloco 4 do 000 confirma — custo se errado: trocar 1 linha do trait.
Task 1: minor (deferred): CONTROLE com PK ID (model usa ID_CONTROLE) — incluído no round 1 por ser trivial.
Task 1: minor (deferred): Fabrica sem helper para CONTROLE; tipos frouxos no SQLite; job_batches extra (coerente com spec 7).
T1 fix round 1/5 (2 addressed, 0 open; d2b7825..d2b97b4). Nota: o achado Important partiu de premissa falsa — Logs.php já declara $connection = 'sqlsrv_secondary' (conferido pelo controlador).
Ruling: remover o database.default = sqlsrv_secondary do trait (esconde model sem conexão) — feito na T3, que já mexe em tests/Support — custo: nenhum.
Task 1: complete (commits daa6507..d2b97b4, review clean)
T3 BASE=d2b97b4
T3 impl fe4018d; review Approved. Minor elevado a fix (chave de segurança): notificar_lojas com (bool) env aceita "off" como true.
Task 3: minor (deferred): relação notificacao() só testa getRelated; ordem de use (Pint); random_int no LOTE_ERP da Fabrica.
T3 fix round 1/5 (2 addressed, 0 open; fe4018d..2e975d7)
Task 3: minor (deferred): teste de notificar_lojas não confere se o env set surtiu efeito (repo imutável).
Task 3: complete (commits d2b97b4..2e975d7, review clean)
T4+T5 BASE=2e975d7
T4+T5 impl 2efbc1a, 12623c5 DONE_WITH_CONCERNS (GD ausente no composer:2; PdfPaper COLS=3.5 preservado — 10ª etiqueta quase fora da folha, bug pré-existente a relatar ao Lucas; Http::pool segura respostas em memória até o fim).
T4+T5 review: Needs fixes (1 Important: Http::pool acumula respostas antes de gravar). Fix round 1 enviado (+ minors: mensagem de caminhos() com a chave; toJpeg sem vírgula).
Task 4-5: minor (deferred): cache permanente sem invalidação/limpeza (decisão do Lucas; T13 cuida da limpeza); teste de concorrência não mede a janela; CI precisa de GD; PdfPaper 10ª etiqueta y≈287,67 (bug herdado, avisado ao Lucas).
T4+T5 fix round 1/5 (3 addressed, 0 open; 12623c5..4dafa9a)
Task 4-5: minor (deferred): indentação da cadeia no closure do pool; array_search com chave sha1 só-dígitos (desprezível).
Task 4: complete (commits 2e975d7..2efbc1a, review clean)
Task 5: complete (commits 2efbc1a..4dafa9a, review clean)
T6 BASE=4dafa9a
T6 impl 2f153df; review Approved.
Ruling: PROCFIT_TIPO pode ser CHAR com espaço à direita no SQL Server — LinhaResultado::normalizar passa a aplicar trim nas colunas de texto-chave (PROCFIT_TIPO, TIPO_FOLHA); feito na T7 — custo se errado: nenhum (trim é inofensivo).
Task 6: minor (deferred): FolhasTest compara com todas as linhas da tabela; (int) ID nulo vira 0; ?? null inconsistente; testes de equivalência dependem do código antigo.
Task 6: complete (commits 4dafa9a..2f153df, review clean)
T7 BASE=2f153df
T7 impl ee0fd3c, 0ef1770; review Approved.
Task 7: minor (deferred): linhasDeVarios não valida "mesma loja"; teste de blocos não conta consultas; liberarAPartir assume linhas normalizadas; data no passado tratada pelo chamador (T9/T11).
Task 7: complete (commits 2f153df..0ef1770, review clean)
T8 BASE=0ef1770
T8 impl b0a7d54; review Needs fixes (3 Important: relança na última tentativa; sem failed()/timeout → lote preso em PREPARANDO; contadores divergentes).
Ruling: última tentativa decidida por attempts() >= tries; TENTATIVAS só informativo; failed() grava ERRO; timeout = gerador.job_timeout (600) com failOnTimeout — custo se errado: ajuste de config.
Ruling: varredura de lote parado em PREPARANDO/LIBERANDO há mais de N min vai para a T9 (despachante) — custo: nenhum, só escopo.
Task 8: minor (deferred): relógios diferentes em PREPARADO_EM/liberarAPartir; SEM_ITENS zera ERRO_MSG sem teste; exceção de linhas() sem teste.
T8 fix round 1/5 (4 addressed, 0 open; b0a7d54..40fbcb9)
Task 8: complete (commits 0ef1770..40fbcb9, review clean)
T9 BASE=40fbcb9
Ruling (corrige o anterior): a varredura de lote parado em PREPARANDO vai para a T13 (vigia), não para a T9 (Consolidador é puro).
T9 impl aa36ef0 DONE_WITH_CONCERNS (sem RED separado; gôndola sem data não filtra vigência; antiga SUBSTITUIDA mesmo se a recente é PRECO_IGUAL).
T9 review (opus): Needs fixes (1 Important: promoção com data nula entrava; regra atual exclui).
Ruling: normalizar guarda DATA_FINAL_ORIGINAL; não-gôndola com DATA_INICIAL ou DATA_FINAL_ORIGINAL nula = FORA_DE_VIGENCIA — igual ao DailyProductsQuery atual; custo se errado: promoção sem data não sai (como hoje).
Task 9: para T11 — chave de $vigente = PRODUTO|ID_TEMPLATE no mesmo formato (cast/trim), $vigente filtrado por loja, lotesSubstituidos só com lotes que têm linhas (sem linhas = SEM_ITENS).
T9 fix round 1/5 (5 addressed, 0 open; aa36ef0..e7bbf3e)
Task 9: minor (deferred): docblock fora do lugar; ordem de use no teste.
Task 9: complete (commits 40fbcb9..e7bbf3e, review clean)
T10 BASE=e7bbf3e
Ruling T10: a janela é relativa à publicação — fimJanela = primeira ocorrência de H > publicadoEm; inicioJanela = 22:00 do dia anterior a fimJanela. Na janela: se fimJanela > agora → false; se fimJanela é hoje → exige fimPrimeiroCicloAposH; se fimJanela foi antes de hoje → liberável (lote atrasado). Teste extra: publicado 23:00, agora 23:30 do mesmo dia, ciclo das 07:00 de hoje presente → false. Custo se errado: lote da noite saindo antes do H.
T10 impl fb2a6cc; review (opus) Approved. Minors puxados para uma rodada curta (segurança da liberação):
Ruling: H >= 22:00 é configuração inválida (InvalidArgumentException); fuso normalizado para o de agora; fronteiras testadas — custo se errado: loja 24h com H >= 22:00 teria de mudar a janela (nenhuma conhecida).
T12 BASE=ba83e5f (dispatch opus; T10 re-review em paralelo, só leitura)
T10 fix round 1/5 (4 addressed; 1 novo Important no fix: regex exige HH e rejeita '7:00'; minors: $ aceita \n; validação de H depois do retorno antecipado).
Ruling: round 2 da T10 (\d{1,2}, \z, validar H antes de tudo) fica para logo depois da T12 terminar — dois implementadores no mesmo worktree arriscam commit misturado. Custo: nenhum, T11 só usa a classe depois.
T12 impl bc1c42b DONE (sem idempotência no serviço → ENVIO_INCERTO; travas extras: MODO da notificação, só envia de MONTANDO/ERRO).
T10 fix round 2/5 (3 addressed, 0 open; ba83e5f..9554fcd, só 9554fcd)
Task 10: minor (deferred): analisarHora roda 2x; validação de tipo() sem teste próprio para H inválido.
Task 10: complete (commits e7bbf3e..9554fcd exceto bc1c42b da T12, review clean)
T12 review (opus): Needs fixes (1 Important: sem reivindicação atômica → envio duplicado). Trava dupla confirmada; nenhum caminho novo fora da trava; listeners antigas sem trava = fluxo de produção atual (pré-existente).
Ruling: claim MONTANDO/ERRO→ENVIO_INCERTO antes do send; 4xx/5xx volta a ERRO; resto fica ENVIO_INCERTO. Trava usa Modo::atual() + notificar_lojas === true; warning quando só o modo está em produção.
Task 12: minor (deferred): catch Throwable pré-HTTP vira ENVIO_INCERTO (lado seguro); keyBy da gôndola por ordem e não por ID; PendingDownloadQuery sem filtro de ORIGEM (ok enquanto a sombra não grava REQUISICOES_*).
PARA T11 (obrigatório): MontadorLoja chama o BatchLabelGenerator com isSend=false; teste com Event::fake + assertNotDispatched(PaperGenerated::class) e StorePapersGenerated em sombra E em produção; ShouldBeUnique no LiberarLoja; retry usa RegistrosNotificacao::daNotificacao sem remontar.
T12 fix round 1/5 (3 addressed, 0 open; bc1c42b..5d7369f)
Task 12: minor (deferred): concluir não exige ENVIO_INCERTO no update; falta teste de 'producao ' e '1' bloqueados; filter_var aceita yes/on no .env.
Task 12: complete (commits ba83e5f..5d7369f, review clean)
PARA T11 (obrigatório, além do anterior): enviar() roda FORA de DB::transaction (rollback desfaria a reivindicação).
T11 BASE=5d7369f
T11 impl 456a13f DONE_WITH_CONCERNS (lotes de sombra ficam PREPARADO; retry_after 90 < job_timeout 600; sem failed(); montar persistente cria ERRO a cada tentativa).
T11 review (opus): Needs fixes — 1 CRITICAL (execução duplicada desfaz MONTANDO viva → 2 POSTs), 2 Important (falha permanente sem limite; lotes de sombra PREPARADO para sempre).
Ruling: desfazer só MONTANDO mais velha que job_timeout+120s; confirmação de posse antes do commit; retry_after 660 > job_timeout; WithoutOverlapping por loja; uniqueFor; claim do EnvioNotificacao exige lote PREPARADO com o NOTIFICACAO_ID; desfazer conta tentativas no lote; SOMBRA marca lotes LIBERADO.
Task 11: minor (deferred): transação segura locks durante a geração (pedir RCSI ao Lucas antes da virada); M4 só conta SELECT; dataSql sem teste.
PARA T13: despachante inclui lojas com notificação MONTANDO/ERRO pendente; DDL com datetime2 (ou $dateFormat) — login em pt-BR lê Y-m-d como ano-dia-mês em datetime.
Ruling: aceito o desvio do Important 3 — só MODO=SOMBRA vira LIBERADO; lote de produção bloqueado por notificar_lojas fica PREPARADO com notificação SOMBRA (não reenvia; warning no log). Custo: lote preso se alguém rodar modo producao sem notificar_lojas — vai no runbook.
T11 fix round 1/5 (5 addressed, 0 open; 456a13f..f588b59). Nova Important: redelivery consumido (dontRelease/MONTANDO recente) sem redespacho.
Ruling: redespacho fica na T13 — gerador:despachar também despacha loja com MONTANDO mais velha que job_timeout+120s e loja com notificação ERRO com lote PREPARADO reservado e TENTATIVAS < max. Custo se errado: loja sem aviso até lote novo (sem duplicidade).
Round 2 da T11: status DESFEITA fora de ENVIAVEIS; PrepararLote zera TENTATIVAS ao preparar; keyBy da gôndola com cast.
PARA T13/runbook: lote de produção bloqueado por notificar_lojas=false fica preso (notificação SOMBRA) — runbook: nunca rodar modo producao sem notificar_lojas; vigia alerta. Pedir ao Lucas o RCSI do promofarma_api.
T11 fix round 2/5 (3 addressed, 0 open; f588b59..7142bd1)
Task 11: minor (deferred): DDL precisa aceitar DESFEITA (sem CHECK); zerar TENTATIVAS só no caminho de sucesso.
Task 11: complete (commits 5d7369f..7142bd1, review clean)
PARA T13: vigia trata DESFEITA como estado normal.
T13 BASE=7142bd1
T13 impl cb36599 DONE_WITH_CONCERNS (regra extraída para LotesLiberaveis; DataSql; sem PREPARANDO_EM; loja sem cadastro só alerta).
T13 review (opus): Needs fixes (1 Important: notificação ERRO esgotada/"conferir" sem alerta). Nada chega à loja; LimparCache fixo em storage_path, não aponta para public/img.
Round 1 com minors baratos: Reenviar checa transação antes do UPDATE; ERRO de loja inativa → SEM_ITENS; despachante carrega lojas e ciclo uma vez; janela do ciclo_atrasado configurável; resumo sem falso atrasado; teste do canal stack.
Task 13: minor (deferred): sem PREPARANDO_EM (alerta mede de PUBLICADO_EM — DDL futuro); janela de 2 dias do vigia (runbook); noatime.
PARA runbook: HORA_LIBERACAO vem '07:00:00.0000000' — RegraLiberacao aceita (testado na T10).
T13 nota: arquivos de teste deixados em /dev/shm (reenviar-antigo.php, reenviar-smdR/, comandos-gerador-*) — listar ao Lucas para ele decidir; não apagar.
T13 fix round 1/5 (7 addressed, 0 open; cb36599..f91c2ef)
Task 13: minor (deferred): $agora sem setTimezone no Despachar.
Task 13: complete (commits 7142bd1..f91c2ef, review clean)
T14 BASE=f91c2ef
T14 impl 1be66c4, T15 impl 8afb28a; review Approved.
Task 14: minor (deferred): --memory=512 sem folga; build sem image compartilhada; conferir UID do storage em produção e DB_*_CONNECTION no .env real (runbook).
Task 14: complete (commits f91c2ef..1be66c4, review clean)
Task 15: complete (commits 1be66c4..8afb28a, review clean)
Conferências recebidas (resultados-conferencias.md). RCSI OFF no promofarma_api.
Ruling: 040 gera o ALTER por SQL dinâmico a partir de OBJECT_DEFINITION (insere a condição após a âncora única, troca CREATE→ALTER, aborta se a âncora não aparecer exatamente 1 vez) — evita redigitar 600 linhas de procedure; volta faz a remoção inversa — custo se errado: o script aborta sem alterar nada.
T2b BASE=8afb28a
T2b impl 8b1a0c1 (+001 commit by controller)
T2b review: Needs fixes — Important 1 (@CORTE automático perde lotes), 2 (@COM_D1=1 padrão liga 24h sem D1), 3 (GO dentro de /* */ no 099), 4 (failed_jobs/batching na conexão do ERP em config/queue.php); 7 minors.
Ruling: virada = 040 (se D1) → 032 → 030 PRODUCAO com @CORTE explícito (fim da última execução do timer), recusa sem corte → 031 — custo se errado: Lucas digita o corte errado; o runbook mostra como obter.
Ruling: D1 compara com CAST(A.PRECO_VENDA AS numeric(15,2)) (coluna de destino é numeric(15,2)) — evita linha nova a cada ciclo se a origem tiver mais casas.
T2b fix round 1 a4e85c5
T2b re-review: todos addressed; 2 minors (avisos) corrigidos pelo controle.
Task 2b: complete (commits 8afb28a..HEAD, review clean). Decisão pendente do Lucas: @CORTE pelo fim ou início da última execução do timer.
T16 BASE=HEAD
T16 qualidade: PASSA (parcial), nenhum gate medido; commit 8646016
Final review (cac0a4c..8646016): pronto para merge/sombra; I-1 (PDF dentro da transação com RCSI OFF), I-2 (5xx vira ERRO e reenvia), I-3 (failed_at datetime); M-1..M-5. Suíte PHP 8.3+GD: 169 OK, 1 skip (o teste sem-GD).
Ruling: I-2 → todo 5xx e erro de conexão/timeout viram ENVIO_INCERTO; só 4xx volta para ERRO — dono prefere atrasar a duplicar — custo se errado: falha real de servidor exige gerador:reenviar manual.
Ruling: corrigir I-1, I-3, testes de 'producao ' e '1', runbook M-2/M-3/M-4 numa onda só; M-1 e M-5 ficam para depois.
FINAL FIX BASE=8646016
Final fix wave 8646016..19605d7 (29fa8cb c208624 45269dc 92e01a9 19605d7); 186 OK 1 skip
Final re-review: 5/5 addressed, sem Critical/Important. Ruling: 3 minors (guarda na conexão padrão, órfãos em public/img se o commit falhar, exemplo de data no runbook 4.2) e a corrida antiga retomada×worker vivo ficam registrados para depois — custo se errado: no pior caso, requisição duplicada sem envio duplicado.
Plano completo.
