<?php

declare(strict_types=1);

namespace App\Gerador;

use App\Models\Gerador\GeradorLote;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/** Resultado do Consolidador: o que vai para os PDFs da loja e o que ficou de fora, com o motivo */
final readonly class Consolidacao
{
    /**
     * @param  Collection<int, object>  $linhas  as linhas que vão para o PDF, na ordem de entrada
     *                                           `descartadas` é diagnóstico por ID de linha, não um complemento de `linhas`: um ID mantido em `linhas`
     *                                           pode aparecer também em `descartadas` como ID_REPETIDO, pela cópia duplicada dele.
     * @param  array<int, string>  $descartadas  ID da linha => SUBSTITUIDA | PRECO_IGUAL | FORA_DE_VIGENCIA | ID_REPETIDO
     */
    public function __construct(
        public Collection $linhas,
        public array $descartadas,
    ) {}

    /**
     * Os LOTE_ID que não têm nenhuma linha nos PDFs: lote cujas linhas foram todas descartadas.
     *
     * @param  Collection<int, int|GeradorLote>  $lotes  ids dos lotes ou models GeradorLote
     * @return array<int, int>
     */
    public function lotesSubstituidos(Collection $lotes): array
    {
        $comLinha = $this->linhas->map(fn (object $linha): int => (int) $linha->LOTE_ID)->flip();

        return $lotes
            ->map(fn (mixed $lote): int => match (true) {
                is_int($lote) => $lote,
                $lote instanceof GeradorLote => (int) $lote->getKey(),
                default => throw new InvalidArgumentException('Lote deve ser int ou GeradorLote'),
            })
            ->reject(fn (int $id): bool => $comLinha->has($id))
            ->values()
            ->all();
    }
}
