<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

use App\Enums\TypePages;
use App\Models\Gerador\GeradorGondolaVigente;
use Illuminate\Support\Collection;

/** Preço de gôndola que a loja já recebeu (GERADOR_GONDOLA_VIGENTE), para o Consolidador não repetir etiqueta igual */
final class GondolaVigente
{
    /** Limite de parâmetros do SQL Server é 2.100: blocos de 2.000 */
    private const BLOCO = 2000;

    /**
     * Só dos produtos de gôndola em jogo. Chave "PRODUTO|ID_TEMPLATE" no formato do Consolidador (inteiros, sem espaço).
     *
     * @param  Collection<int, object>  $linhas
     * @return array<string, string>
     */
    public function daLoja(int $loja, Collection $linhas): array
    {
        $produtos = $linhas
            ->filter(fn (object $l): bool => $l->PROCFIT_TIPO === TypePages::ETIQUETAS_GONDULA->value)
            ->map(fn (object $l): int => (int) $l->PRODUTO)
            ->unique()
            ->values();

        $vigente = [];
        foreach ($produtos->chunk(self::BLOCO) as $bloco) {
            $doBloco = GeradorGondolaVigente::query()
                ->where('LOJA', $loja)
                ->whereIn('PRODUTO', $bloco->values()->all())
                ->whereNotNull('PRECO_VENDA')
                ->get(['PRODUTO', 'ID_TEMPLATE', 'PRECO_VENDA']);

            foreach ($doBloco as $g) {
                $vigente[(int) $g->PRODUTO.'|'.(int) $g->ID_TEMPLATE] = (string) $g->PRECO_VENDA;
            }
        }

        return $vigente;
    }
}
