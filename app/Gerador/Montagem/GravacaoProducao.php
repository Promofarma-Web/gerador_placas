<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Produção em duas fases, para a transação não segurar locks durante a geração dos PDFs (RCSI desligado
 * no promofarma_api: leitores de REQUISICOES_* — /download, PdfByStoreQuery, passo do job do ERP —
 * esperariam a geração inteira):
 *
 * 1. Fora de transação: GeracaoProvisoria gera os PDFs de cada grupo numa pasta provisória.
 * 2. Numa transação curta: GravadorRequisicoes (REQUISICOES_*, PDFs movidos para public/img com o nome de
 *    sempre, caminhos, GERADOR_LOTE_REQUISICOES, log M3) e FechamentoLotes (lotes e confirmação de posse).
 *
 * Se a transação falhar antes do commit, os PDFs já movidos voltam para a pasta provisória: public/img
 * não fica com arquivo de requisição desfeita. A pasta provisória fica no disco (órfãos aceitos, não
 * são apagados aqui); um retry gera tudo de novo, com requisições e nomes novos.
 */
final readonly class GravacaoProducao implements Gravacao
{
    public function __construct(
        private GeracaoProvisoria $provisoria,
        private GravadorRequisicoes $requisicoes,
        private FechamentoLotes $fechamento,
    ) {}

    public function gravar(PlanoMontagem $plano): array
    {
        $conexao = DB::connection('sqlsrv_secondary');

        if ($conexao->transactionLevel() > 0 || DB::connection()->transactionLevel() > 0) {
            throw new LogicException('GravacaoProducao: os PDFs não podem ser gerados dentro de uma transação');
        }

        $provisorios = $this->provisoria->gerar($plano);
        $movidos = new PdfsMovidos;

        try {
            $registros = $conexao->transaction(function () use ($conexao, $plano, $provisorios, $movidos): array {
                $registros = $this->requisicoes->gravar($conexao, $plano->notificacao, $provisorios, $movidos);

                $this->fechamento->fechar($plano);
                // Daqui em diante só o commit: se ele falhar, não se sabe se gravou, e os PDFs ficam em public/img
                $movidos->fixar();

                return $registros;
            });
        } catch (Throwable $e) {
            $movidos->devolver($plano->notificacao);

            throw $e;
        }

        return $registros;
    }
}
