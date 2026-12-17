<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

use App\Enums\PrintOrigin;
use App\Gerador\Envio\RegistroRequisicao;
use App\Models\Gerador\GeradorNotificacao;
use App\Models\Logs;
use App\Services\RequestLogger\RequestLogger;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use LogicException;
use RuntimeException;

/**
 * Produção, fase 2, dentro da transação do chamador: grava REQUISICOES_* (RequestLogger, ORIGEM_IMPRESSAO da
 * config), move cada PDF provisório para public/img com o nome final, e grava PATH_PDF, os caminhos,
 * GERADOR_LOTE_REQUISICOES e o log M3.
 */
final readonly class GravadorRequisicoes
{
    /** Linhas por INSERT de duas colunas (2 × 1.000 = 2.000 parâmetros) */
    private const BLOCO_INSERT = 1000;

    public function __construct(
        private RequestLogger $requestLogger,
        private RegistroEnvio $registro,
    ) {}

    /**
     * @param  list<PdfsProvisorios>  $provisorios
     * @param  PdfsMovidos  $movidos  recebe cada PDF movido, para o chamador devolver se a transação cair
     * @return list<RegistroRequisicao> um por grupo, para EnvioNotificacao::enviar
     */
    public function gravar(Connection $conexao, GeradorNotificacao $n, array $provisorios, PdfsMovidos $movidos): array
    {
        $origem = PrintOrigin::from((string) config('gerador.origem_impressao'));
        $registros = [];
        $caminhos = [];
        $ligacoes = [];
        $logs = [];
        $destinoDir = public_path('img');

        if (! is_dir($destinoDir) && ! mkdir($destinoDir, 0755, true) && ! is_dir($destinoDir)) {
            throw new RuntimeException("Não foi possível criar {$destinoDir}");
        }

        foreach ($provisorios as $pdfs) {
            $grupo = $pdfs->grupo;
            $requisicao = $this->requestLogger->handle($grupo->payload, $origem);
            $id = (int) $requisicao->REQUISICAO_GERADOR_PLACAS;

            $paths = [];
            foreach ($pdfs->paths as $provisorio) {
                $final = $this->nomeFinal($provisorio, $id);
                $movidos->mover($pdfs->dir.'/'.$provisorio, $destinoDir.'/'.$final);
                $paths[] = $final;
            }

            if ($paths !== []) {
                /** O mesmo que a listener SavePath grava */
                $requisicao->update(['PATH_PDF' => public_path('img/'.$paths[0])]);
            }
            foreach ($paths as $path) {
                $caminhos[] = ['REQUISICAO_GERADOR_PLACAS' => $id, 'CAMINHO' => $path];
            }
            foreach ($grupo->loteIds() as $loteId) {
                $ligacoes[] = ['LOTE_ID' => $loteId, 'REQUISICAO_GERADOR_PLACAS' => $id];
            }
            $logs[] = $this->logCompacto($n, $grupo->linhas, $id);

            $registros[] = $this->registro->doGrupo($id, $paths, $grupo);
        }

        foreach (array_chunk($caminhos, self::BLOCO_INSERT) as $bloco) {
            $conexao->table('REQUISICOES_GERADOR_PLACA_CAMINHOS')->insert($bloco);
        }
        foreach (array_chunk($ligacoes, self::BLOCO_INSERT) as $bloco) {
            $conexao->table('GERADOR_LOTE_REQUISICOES')->insert($bloco);
        }
        if (config('gerador.log_impressoes') === 'compacto') {
            foreach (array_chunk($logs, self::BLOCO_INSERT) as $bloco) {
                Logs::query()->insert($bloco);
            }
        }

        return $registros;
    }

    /**
     * Nome provisório (requisição 0) → nome que a loja recebe, igual ao do BatchLabelGenerator com a requisição real:
     * print-dd-mm-aaaa-LOJA-tipo-0[-N]_YmdHis.pdf → print-dd-mm-aaaa-LOJA-tipo-REQUISICAO[-N]_YmdHis.pdf
     */
    private function nomeFinal(string $provisorio, int $requisicao): string
    {
        if (preg_match('/\A(print-\d{2}-\d{2}-\d{4}-\d+-[a-z0-9_]+)-0((?:-\d+)?_\d{14}\.pdf)\z/', $provisorio, $m) !== 1) {
            throw new LogicException("Nome de PDF provisório fora do formato esperado: {$provisorio}");
        }

        return $m[1].'-'.$requisicao.$m[2];
    }

    /** M3: uma linha curta por requisição, JSON sem quebra de linha */
    private function logCompacto(GeradorNotificacao $n, Collection $grupo, int $requisicao): array
    {
        $primeira = $grupo->first();

        return [
            'DATA_EXECUCAO' => now()->format('d-m-Y'),
            'COMANDO_EXECUTADO' => json_encode([
                'loja' => (int) $n->LOJA,
                'template' => (int) $primeira->ID_TEMPLATE,
                'tipo' => $primeira->PROCFIT_TIPO,
                'quantidade' => $grupo->count(),
                'requisicao' => $requisicao,
                'ids' => $grupo->map(fn (object $l): int => (int) $l->ID)->values()->all(),
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
    }
}
