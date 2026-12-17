<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

use App\Dto\Payload;
use App\Models\Gerador\GeradorNotificacao;

/** O que a montagem de uma notificação vai gravar: os grupos (um por requisição) e os lotes que saem da fila sem PDF */
final readonly class PlanoMontagem
{
    /**
     * @param  list<GrupoRequisicao>  $grupos
     * @param  list<int>  $substituidos  lotes que ficam SUBSTITUIDO (todas as linhas trocadas por outro lote)
     * @param  list<int>  $semItens  lotes que ficam SEM_ITENS (nenhuma linha elegível)
     */
    public function __construct(
        public GeradorNotificacao $notificacao,
        public array $grupos,
        public array $substituidos,
        public array $semItens,
    ) {}

    /** @return list<Payload> */
    public function payloads(): array
    {
        return array_map(fn (GrupoRequisicao $g): Payload => $g->payload, $this->grupos);
    }
}
