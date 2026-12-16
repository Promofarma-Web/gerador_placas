<?php

declare(strict_types=1);

namespace App\Gerador;

use App\Dto\Payload;
use App\Dto\PayloadProduct;
use Illuminate\Support\Collection;

/** Monta o Payload de um grupo de linhas já normalizadas, sem consultar o banco (extraído de StorePapersGenerator) */
final class PayloadBuilder
{
    /** Um grupo por template + loja + tipo, cada um vira uma requisição (e seus PDFs) */
    public function grupos(Collection $linhas): Collection
    {
        return $linhas->groupBy(fn (object $linha): string => $linha->ID_TEMPLATE . '_' . $linha->LOJA . '_' . $linha->PROCFIT_TIPO);
    }

    public function payload(Collection $grupo): Payload
    {
        $primeira = $grupo->first();

        $produtos = $grupo
            ->map(fn (object $linha): array => [
                'product' => $linha->PRODUTO,
                'quantity' => $linha->TOTAL_IMPRESSOES,
                'description' => $linha->DESCRICAO_REDUZIDA,
                'ean' => $linha->EAN,
                'max_price' => $this->virgula($linha->PRECO_MAXIMO),
                'sail_price' => $this->precoGondola($linha),
                'promotion_price' => $this->virgula($linha->PRECO_PROMOCAO ?: $linha->PRECO_VENDA),
                'percentage_discount' => $this->virgula($linha->SUBTITULO_1),
                'initial_date' => $linha->DATA_INICIAL,
                'final_date' => $linha->DATA_FINAL,
                'buy' => $linha->LEVE,
                'get' => $linha->PAGUE,
                'promotion_title' => $linha->TITULO_PROMOCAO_2,
                'expiration_date' => $linha->VALIDADE,
                'x' => $linha->LEVE,
                'y' => $linha->PAGUE,
                'nameplate_label_printing' => $linha->ID,
                'family' => $linha->FAMILIA_PRODUTO,
                'club_sail_price' => $this->virgula(
                    PayloadProduct::clubSailPrice($linha->PRECO_VENDA, $linha->PRECO_PROMOCAO_ORIGINAL),
                ),
            ])
            ->values()
            ->toArray();

        $payload = Payload::fromArray([
            'template_id' => (int) $primeira->ID_TEMPLATE,
            'store' => (int) $primeira->LOJA,
            'impression_date' => now()->format('d/m/Y'),
            'type' => (int) $primeira->TIPO_TEMPLATE,
            'payload' => $produtos,
        ]);

        /** O clube vem das próprias linhas: nada de consultar o banco de novo */
        $idsClube = $grupo
            ->filter(fn (object $linha): bool => $linha->PROCFIT_TIPO === 'PROMOCLUBE')
            ->map(fn (object $linha): int => (int) $linha->ID)
            ->values()
            ->all();

        return $payload->withClubMaxPrice($idsClube);
    }

    /** O sail_price: PRECO_VENDA, ou PRECO_MAXIMO quando vazio, com vírgula */
    public function precoGondola(object $linha): ?string
    {
        return $this->virgula($linha->PRECO_VENDA ?: $linha->PRECO_MAXIMO);
    }

    /** Troca o ponto decimal por vírgula (15.99 => 15,99) para exibir no template */
    private function virgula(mixed $valor): ?string
    {
        return $valor === null ? null : str_replace('.', ',', (string) $valor);
    }
}
