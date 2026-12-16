<?php

declare(strict_types=1);

namespace App\Gerador;

use Illuminate\Support\Collection;

/** Resultado do Consolidador: o que vai para os PDFs da loja e o que ficou de fora, com o motivo */
final readonly class Consolidacao
{
    /**
     * @param Collection<int, object>  $linhas      as linhas que vão para o PDF, na ordem de entrada
     * @param array<int, string>       $descartadas ID da linha => SUBSTITUIDA | PRECO_IGUAL | FORA_DE_VIGENCIA | ID_REPETIDO
     */
    public function __construct(
        public Collection $linhas,
        public array $descartadas,
    ) {
    }

    /**
     * Os LOTE_ID que não têm nenhuma linha nos PDFs: lote cujas linhas foram todas descartadas.
     *
     * @param Collection<int, mixed> $lotes ids dos lotes, ou objetos com ID
     * @return array<int, int>
     */
    public function lotesSubstituidos(Collection $lotes): array
    {
        $comLinha = $this->linhas->map(fn (object $linha): int => (int) $linha->LOTE_ID)->flip();

        return $lotes
            ->map(fn (mixed $lote): int => (int) (is_object($lote) ? ($lote->ID ?? $lote->id) : $lote))
            ->reject(fn (int $id): bool => $comLinha->has($id))
            ->values()
            ->all();
    }
}
