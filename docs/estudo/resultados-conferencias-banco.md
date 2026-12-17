# Resultados das conferências (colados pelo Lucas em 16/12/2026)

## RCSI (001)
PROMOFARMA_API: is_read_committed_snapshot_on = 0, snapshot_isolation_state_desc = OFF.
→ Leitores esperam gravações. Transações do LiberarLoja devem ser curtas; runbook avisa. NÃO propor ALTER DATABASE.

## ETIQUETA_PLACAS_RESULTADO (PBS_PROMOFARMA_DADOS.dbo)
- ID int NOT NULL (PK clustered, ÚNICO índice da tabela: PK_ETIQUETA_PLACAS_RESULTADO)
- IMPRESSAO_ETIQUETA_PLACA numeric(15,0) NOT NULL
- REGISTRO_CONTROLE varchar(max) NOT NULL
- loja numeric(15,0) NULL  (nome em minúsculo; collation é CI — o job usa E.loja e E.LOJA)
- TIPO_FOLHA varchar(50), COR_PLANO_FUNDO char(6), PRODUTO int, DESCRICAO varchar(200), DESCRICAO_REDUZIDA varchar(80), EAN varchar(20)
- PRECO_MAXIMO/PRECO_VENDA/PRECO_PROMOCAO decimal(10,2), DESCONTO_PERC decimal(5,2)
- DATA_INICIAL date, DATA_FINAL date
- PROCFIT_TIPO_ID numeric(15,0), PROCFIT_TIPO varchar(60)
- DATA_IMPRESSAO varchar(40) NOT NULL
- CRIADO_EM datetime NOT NULL (precisão 3)  → variáveis de data do 030 devem ser datetime (não datetime2) para o índice ser sargável sem conversão implícita
- ID_TEMPLATE numeric(15,0), TIPO_TEMPLATE numeric(15,0), TOTAL_IMPRESSOES numeric(5,0), SUBGRUPO_PRODUTO, FAMILIA_PRODUTO numeric(15,0), DATA_VALIDADE_PRODUTO date

## Edição
Enterprise Edition: Core-based Licensing (64-bit), 15.0.4236.7 (SQL Server 2019), ENGINE_EDITION 3 → ONLINE = ON permitido.

## REGISTROS_PROMOCOES_AGRUPAMENTO_ETIQUETAS
MOVIMENTO datetime NOT NULL; PRODUTO numeric(15,0); PRECO_VENDA numeric(15,2) NOT NULL; EMPRESA numeric(15,0); ETIQUETA_GERADA varchar(1); REG_MASTER_ORIGEM numeric(15,0).

## LOJAS
LOJA numeric(15,0) NOT NULL; ATIVA varchar(1) NULL. ATIVA='S': 90 lojas; 'N': 17.

## Job "PROMOFARMA - TI - GERACAO DE PLACAS/ETIQUETAS AUTOMATICAS" (ativo)
- step 1 "Exec Procedure Placas" (TSQL, PBS_PROMOFARMA_DADOS): `DECLARE @MOVIMENTO DATE SET @MOVIMENTO = CONVERT(DATE, GETDATE()) EXEC GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS @MOVIMENTO = @MOVIMENTO`; on_success 3 (próximo), on_fail 2 (sai com falha)
- step 2 "Exec Procedure Placas não criadas": só comentário (`--EXEC USP_EMAIL_PLACAS_NAO_GERADAS`); on_success 3, on_fail 2
- step 3 "Criação da tabela resultado": `exec PROC_TABELA_RESULTADO_NOTIFICACAO_PLACAS_INTRANET`; on_success 3, on_fail 2
- step 4 "Registro controle diario": DELETE da _CONTROLE fora de hoje + INSERT ... SELECT da RESULTADO (filtros: ID_TEMPLATE e LOJA não nulos, PROCFIT_TIPO <> 'PRODUTOS_PV', gôndola ou promoção vigente hoje, NOT EXISTS em PROMOFARMA_API.dbo.REQUISICOES_GERADOR_PLACAS_PRODUTOS, F.ID IS NULL, e — ADICIONADO POR MARCOS EM 16/12/2026 — CONVERT(DATE, E.CRIADO_EM) = CONVERT(DATE, GETDATE())); on_success 1 (sai com sucesso), on_fail 2
- Agenda 2367 "execução diária": freq_type 4 (diário), freq_subday_type 4 (minutos), a cada 30 min, das 07:00:00 às 23:59:59, desde 20241119.
  → HOJE o job só começa às 07:00. Primeiro ciclo do dia gera tudo entre 07:02 e ~07:22.

## Volume (últimos 2 dias, por PROCFIT_TIPO)
| PROCFIT_TIPO | linhas | lotes | primeiro | último |
|---|---|---|---|---|
| ETIQUETAS_GONDULA | 23234 | 260 | 2026-12-15 07:02:13 | 2026-12-16 07:21:10 |
| PRODUTOS_PV | 511 | 137 | 2026-12-15 08:01:11 | 2026-12-16 19:00:42 |
| PROMOCLUBE | 598 | 87 | 2026-12-16 07:17:44 | 2026-12-16 07:21:53 |
| PROMOCOES_AGRUPAMENTOS | 5748 | 86 | 2026-12-16 07:17:45 | 2026-12-16 07:21:54 |
| TABELAS_ENCARTES_TABLOIDE | 5178 | 86 | 2026-12-16 07:17:48 | 2026-12-16 07:21:56 |

## Leitores de LOG_IMPRESSOES_PLACAS / resultado (sys.sql_modules)
promofarma_api.dbo.vw_etiquetas_placas_resultados (VIEW).

## Procedure GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS (@MOVIMENTO DATE)
Definição completa colada. Pontos relevantes:
- Bloco de inserção em REGISTROS_PROMOCOES_AGRUPAMENTO_ETIQUETAS: o LEFT JOIN E (anti-join, `AND E.REG_MASTER_ORIGEM IS NULL`) termina com a linha
  `AND CONVERT(DATE, E.MOVIMENTO)    = CONVERT(DATE, B.VALIDADE_DE)` (espaços exatos incertos).
  A âncora `CONVERT(DATE, B.VALIDADE_DE)` aparece UMA vez em toda a definição (os blocos comentados usam B.MOVIMENTO / B.DATA_ATUALIZACAO).
- D1 = somar `AND E.PRECO_VENDA = A.PRECO_VENDA` logo depois dessa âncora.
- A definição começa com `CREATE PROCEDURE [dbo].[GERACAO_AUTOMATICA_ETIQUETAS_PLACAS_PROMOCIONAIS] @MOVIMENTO DATE AS`.
- A rotina de e-mail/intranet no fim está toda comentada (pausada por Marcos em 01/12/2026).
