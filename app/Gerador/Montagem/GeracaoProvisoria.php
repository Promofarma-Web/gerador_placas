<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

use App\Models\RequestGeneratorImage;
use App\Services\Generetor\BatchLabelGenerator;

/**
 * Produção, fase 1, fora de transação: um PDF (ou mais, -N) por grupo na pasta provisória do grupo
 * (gerador.montando_dir/{NOTIFICACAO_ID}/{grupo}/img). Requisição só em memória, com número 0 (nenhuma
 * requisição real tem 0): o nome final troca só esse número.
 */
final readonly class GeracaoProvisoria
{
    public function __construct(private BatchLabelGenerator $gerador) {}

    /** @return list<PdfsProvisorios> na ordem dos grupos */
    public function gerar(PlanoMontagem $plano): array
    {
        $n = $plano->notificacao;
        /*
         * usePublicPath troca a pasta pública do container inteiro (estado global), porque o BatchLabelGenerator
         * (código antigo) grava em public_path('img') sem aceitar destino. Por isso o finally restaura a pasta.
         * Correção futura: o BatchLabelGenerator/GridPaper receber a pasta de destino como parâmetro.
         */
        $publica = app()->publicPath();
        $provisorios = [];

        try {
            foreach ($plano->grupos as $grupo) {
                // Uma pasta por grupo: dois grupos do mesmo tipo no mesmo segundo teriam o mesmo nome provisório
                $raiz = rtrim((string) config('gerador.montando_dir'), '/').'/'.(int) $n->NOTIFICACAO_ID.'/'.$grupo->indice;
                app()->usePublicPath($raiz);

                $ficticia = (new RequestGeneratorImage)->forceFill([
                    'REQUISICAO_GERADOR_PLACAS' => 0,
                    'LOJA' => (int) $n->LOJA,
                ]);
                // isSend = false: nunca dispara o evento antigo de PDF gerado (as listeners dele notificariam sem a trava)
                $paths = $this->gerador->handle($ficticia, $grupo->payload, false, null, false);
                $provisorios[] = new PdfsProvisorios($grupo, $raiz.'/img', array_values($paths));
            }
        } finally {
            app()->usePublicPath($publica);
        }

        return $provisorios;
    }
}
