<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

use App\Dto\Payload;
use Illuminate\Support\Collection;

/**
 * Um grupo de linhas que vira uma requisição (REQUISICOES_GERADOR_PLACAS) e o seu payload para o gerador de PDF.
 * O índice é a posição do grupo na montagem: dá a pasta provisória (produção) e o número fictício (sombra).
 */
final readonly class GrupoRequisicao
{
    /** @param  Collection<int, object>  $linhas  linhas consolidadas de ETIQUETA_PLACAS_RESULTADO, com LOTE_ID */
    public function __construct(
        public int $indice,
        public Collection $linhas,
        public Payload $payload,
    ) {}

    /** @return list<int> lotes de GERADOR_LOTES que têm linha neste grupo, na ordem das linhas */
    public function loteIds(): array
    {
        return $this->linhas->pluck('LOTE_ID')->unique()->map(fn ($id): int => (int) $id)->values()->all();
    }
}
