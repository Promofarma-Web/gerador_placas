<?php

declare(strict_types=1);

namespace App\Gerador\Envio;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Collection;

/**
 * Uma requisição a avisar à loja: o que a montagem (RegistroEnvio) ou o banco (RegistrosNotificacao)
 * entregam ao EnvioNotificacao. É a fronteira montagem → envio.
 *
 * A view notification-table lê arrays (`$registro['paths']`, `$registro['folhas']`), porque os listeners
 * antigos NotifyStore e NotifyStoreGrouped também a usam: o envio converte com toArray() só ao montar a view.
 *
 * @implements Arrayable<string, mixed>
 */
final readonly class RegistroRequisicao implements Arrayable
{
    /**
     * @param  ?int  $requisicao  REQUISICAO_GERADOR_PLACAS; nulo na sombra (nenhuma requisição é gravada)
     * @param  list<string>  $paths  nomes dos PDFs em public/img (CAMINHO), ou na pasta da sombra
     * @param  Collection<int, array{tipo_folha: mixed, cor: string, cor_nome: mixed, promocao: mixed, tipo: mixed}>  $folhas  Folhas::deLinhas
     * @param  list<array{PRODUTO: int, ID_TEMPLATE: int, PRECO_VENDA: ?string}>  $gondola  linhas de gôndola no PDF; PRECO_VENDA = PayloadBuilder::precoGondola
     */
    public function __construct(
        public ?int $requisicao,
        public array $paths,
        public Collection $folhas,
        public array $gondola,
    ) {}

    /** @return array{requisicao: ?int, paths: list<string>, folhas: Collection, gondola: list<array{PRODUTO: int, ID_TEMPLATE: int, PRECO_VENDA: ?string}>} formato que a view lê */
    public function toArray(): array
    {
        return [
            'requisicao' => $this->requisicao,
            'paths' => $this->paths,
            'folhas' => $this->folhas,
            'gondola' => $this->gondola,
        ];
    }
}
