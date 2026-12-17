<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

use App\Enums\TypePages;
use App\Gerador\Folhas;
use App\Gerador\PayloadBuilder;
use Illuminate\Support\Collection;

/** Monta o registro de um grupo no formato que EnvioNotificacao::enviar recebe (igual ao de RegistrosNotificacao) */
final readonly class RegistroEnvio
{
    public function __construct(
        private Folhas $folhas,
        private PayloadBuilder $builder,
    ) {}

    /**
     * @param  array<int|string, string>  $paths  nomes dos PDFs em public/img (ou na pasta da sombra)
     * @return array{requisicao: ?int, paths: list<string>, folhas: Collection, gondola: list<array{PRODUTO: int, ID_TEMPLATE: int, PRECO_VENDA: ?string}>}
     */
    public function doGrupo(?int $requisicao, array $paths, GrupoRequisicao $grupo): array
    {
        return [
            'requisicao' => $requisicao,
            'paths' => array_values($paths),
            'folhas' => $this->folhas->deLinhas($grupo->linhas),
            'gondola' => $grupo->linhas
                ->filter(fn (object $linha): bool => $linha->PROCFIT_TIPO === TypePages::ETIQUETAS_GONDULA->value)
                ->map(fn (object $linha): array => [
                    'PRODUTO' => (int) $linha->PRODUTO,
                    'ID_TEMPLATE' => (int) $linha->ID_TEMPLATE,
                    'PRECO_VENDA' => $this->builder->precoGondola($linha),
                ])
                ->values()
                ->all(),
        ];
    }
}
