<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

use App\Models\RequestGeneratorImage;
use App\Services\Generetor\BatchLabelGenerator;
use Illuminate\Support\Facades\DB;

/**
 * Sombra: PDFs em config('gerador.sombra_dir')/img (fora de public/img), nada em REQUISICOES_*, sem
 * GERADOR_LOTE_REQUISICOES e sem log M3; só os status dos lotes e a confirmação de posse.
 */
final readonly class GravacaoSombra implements Gravacao
{
    public function __construct(
        private BatchLabelGenerator $gerador,
        private RegistroEnvio $registro,
        private FechamentoLotes $fechamento,
    ) {}

    public function gravar(PlanoMontagem $plano): array
    {
        $n = $plano->notificacao;
        $registros = [];
        /*
         * usePublicPath troca a pasta pública do container inteiro (estado global), porque o BatchLabelGenerator
         * (código antigo) grava em public_path('img') sem aceitar destino. Por isso o finally restaura a pasta.
         * Correção futura: o BatchLabelGenerator/GridPaper receber a pasta de destino como parâmetro.
         */
        $publica = app()->publicPath();

        /** O GridPaper grava em public_path('img'): durante a sombra a pasta pública aponta para sombra_dir */
        app()->usePublicPath((string) config('gerador.sombra_dir'));

        try {
            foreach ($plano->grupos as $grupo) {
                // Requisição só em memória (nunca salva): dá o número do nome do PDF
                $ficticia = (new RequestGeneratorImage)->forceFill([
                    'REQUISICAO_GERADOR_PLACAS' => (int) $n->NOTIFICACAO_ID * 1000 + $grupo->indice + 1,
                    'LOJA' => (int) $n->LOJA,
                ]);
                $paths = $this->gerador->handle($ficticia, $grupo->payload, false, null, false);
                $registros[] = $this->registro->doGrupo(null, $paths, $grupo);
            }
        } finally {
            app()->usePublicPath($publica);
        }

        DB::connection('sqlsrv_secondary')->transaction(function () use ($plano): void {
            $this->fechamento->fechar($plano);
        });

        return $registros;
    }
}
