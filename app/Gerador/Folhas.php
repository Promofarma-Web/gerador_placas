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
            ->map(fn (object $linha): array => $this->item($linha))
            ->unique(fn (array $item): string => self::chave($item))
            ->values();
    }

    /**
     * Mesmas folhas de deLinhas, com quantas linhas (etiquetas/placas) caem em cada uma.
     *
     * @return Collection<int, array{tipo_folha: mixed, cor: string, cor_nome: mixed, promocao: mixed, tipo: mixed, procfit_tipo: ?string, etiquetas: int}>
     */
    public function comQuantidade(Collection $linhas): Collection
    {
        return $this->agrupar($linhas)
            ->map(fn (array $grupo): array => $grupo['folha'] + ['etiquetas' => $grupo['linhas']->count()])
            ->values();
    }

    /**
     * Linhas separadas por folha (mesma chave de deLinhas). Usado pela API do PriceHub, que precisa
     * do volume e da origem no ERP de cada folha.
     *
     * @return Collection<int, array{folha: array<string, mixed>, linhas: Collection<int, object>}>
     */
    public function agrupar(Collection $linhas): Collection
    {
        return $linhas
            ->groupBy(fn (object $linha): string => self::chave($this->item($linha)))
            ->map(fn (Collection $grupo): array => [
                'folha' => $this->item($grupo->first()) + ['procfit_tipo' => $grupo->first()->PROCFIT_TIPO],
                'linhas' => $grupo->values(),
            ])
            ->values();
    }

    private function item(object $linha): array
    {
        return [
            'tipo_folha' => PaperColor::paperFrom($linha->COR_PLANO_FUNDO) ?? $linha->TIPO_FOLHA,
            'cor' => '#'.$linha->COR_PLANO_FUNDO,
            'cor_nome' => PaperColor::labelFrom($linha->COR_PLANO_FUNDO),
            /** Linha normalizada troca PRECO_PROMOCAO; a descrição usa o valor da tabela */
            'promocao' => TypePages::descricaoPromocao(
                $linha->PROCFIT_TIPO,
                property_exists($linha, 'PRECO_PROMOCAO_ORIGINAL') ? $linha->PRECO_PROMOCAO_ORIGINAL : $linha->PRECO_PROMOCAO,
            ),
            'tipo' => TypePages::notificacao($linha->PROCFIT_TIPO),
        ];
    }

    private static function chave(array $item): string
    {
        return $item['tipo_folha'].'|'.$item['cor'].'|'.$item['tipo'];
    }
}
