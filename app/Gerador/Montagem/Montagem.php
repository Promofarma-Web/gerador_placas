<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

use Illuminate\Support\Collection;

/**
 * Resultado de MontadorLoja::montar.
 *
 * Os registros ficam no formato de array que EnvioNotificacao::enviar recebe (o mesmo de
 * RegistrosNotificacao::daNotificacao): é o contrato com o envio, não um detalhe interno.
 */
final readonly class Montagem
{
    /**
     * @param  list<array{requisicao: ?int, paths: list<string>, folhas: Collection, gondola: list<array{PRODUTO: int, ID_TEMPLATE: int, PRECO_VENDA: ?string}>}>  $registros
     */
    public function __construct(
        public array $registros,
        public MetricasMontagem $metricas,
    ) {}

    /** Tudo substituído ou sem itens: não há o que enviar */
    public function vazia(): bool
    {
        return $this->registros === [];
    }

    /** @return list<array{PRODUTO: int, ID_TEMPLATE: int, PRECO_VENDA: ?string}> linhas de gôndola de todos os PDFs */
    public function gondola(): array
    {
        return collect($this->registros)->flatMap(fn (array $r): array => $r['gondola'])->values()->all();
    }
}
