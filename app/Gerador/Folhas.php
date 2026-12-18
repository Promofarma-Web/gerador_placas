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
     * Usado pela API do PriceHub, que precisa do volume e não só da lista.
     *
     * @return Collection<int, array{tipo_folha: mixed, cor: string, cor_nome: mixed, promocao: mixed, tipo: mixed, procfit_tipo: ?string, etiquetas: int}>
     */
    public function comQuantidade(Collection $linhas): Collection
    {
        return $linhas
            ->map(fn (object $linha): array => $this->item($linha) + ['procfit_tipo' => $linha->PROCFIT_TIPO])
            ->groupBy(fn (array $item): string => self::chave($item))
            ->map(fn (Collection $grupo): array => $grupo->first() + ['etiquetas' => $grupo->count()])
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
