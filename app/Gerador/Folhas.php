<?php

declare(strict_types=1);

namespace App\Gerador;

use App\Enums\PaperColor;
use App\Enums\TypePages;
use Illuminate\Support\Collection;

/** Tipo de folha, cor e promoção a partir das linhas já lidas (extraído de NotificationPaperQuery) */
final class Folhas
{
    public function deLinhas(Collection $linhas): Collection
    {
        return $linhas
            ->map(fn (object $linha): array => [
                'tipo_folha' => PaperColor::paperFrom($linha->COR_PLANO_FUNDO) ?? $linha->TIPO_FOLHA,
                'cor' => '#' . $linha->COR_PLANO_FUNDO,
                'cor_nome' => PaperColor::labelFrom($linha->COR_PLANO_FUNDO),
                /** Linha normalizada troca PRECO_PROMOCAO; a descrição usa o valor da tabela */
                'promocao' => TypePages::descricaoPromocao(
                    $linha->PROCFIT_TIPO,
                    property_exists($linha, 'PRECO_PROMOCAO_ORIGINAL') ? $linha->PRECO_PROMOCAO_ORIGINAL : $linha->PRECO_PROMOCAO,
                ),
                'tipo' => TypePages::notificacao($linha->PROCFIT_TIPO),
            ])
            ->unique(fn (array $item): string => $item['tipo_folha'] . '|' . $item['cor'] . '|' . $item['tipo'])
            ->values();
    }
}
