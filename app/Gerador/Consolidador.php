<?php

declare(strict_types=1);

namespace App\Gerador;

use App\Enums\TypePages;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Decide quais linhas de resultado de uma loja entram nos PDFs (corrige as placas duplicadas e triplicadas):
 * gôndola fica só a linha mais recente de cada PRODUTO + ID_TEMPLATE, e some se o preço já foi liberado;
 * promoção só entra dentro da vigência e uma vez por ID. Classe pura: sem banco nem HTTP.
 */
final class Consolidador
{
    public function __construct(private readonly PayloadBuilder $builder = new PayloadBuilder())
    {
    }

    /**
     * @param Collection<int, object>  $linhas  linhas normalizadas, cada uma com LOTE_ID
     * @param array<string, string>    $vigente "PRODUTO|ID_TEMPLATE" => preço já liberado
     */
    public function consolidar(Collection $linhas, array $vigente, CarbonImmutable $hoje): Consolidacao
    {
        $hoje = $hoje->startOfDay();
        $descartadas = [];
        $unicas = [];
        $maisRecente = [];

        foreach ($linhas as $linha) {
            $id = (int) $linha->ID;

            /** O mesmo ID em dois lotes sai uma vez só (vale o primeiro que chegou) */
            if (isset($unicas[$id])) {
                $descartadas[$id] = 'ID_REPETIDO';

                continue;
            }
            $unicas[$id] = $linha;

            if ($this->ehGondola($linha)) {
                $chave = $this->chave($linha);
                if (! isset($maisRecente[$chave]) || $id > $maisRecente[$chave]) {
                    $maisRecente[$chave] = $id;
                }
            }
        }

        $mantidas = [];

        foreach ($unicas as $id => $linha) {
            $motivo = $this->ehGondola($linha)
                ? $this->motivoGondola($linha, $id, $maisRecente, $vigente)
                : ($this->vigente($linha, $hoje) ? null : 'FORA_DE_VIGENCIA');

            if ($motivo !== null) {
                $descartadas[$id] = $motivo;
            } else {
                $mantidas[$id] = true;
            }
        }

        /** Ordem de entrada preservada */
        $saida = $linhas
            ->filter(fn (object $linha): bool => isset($mantidas[(int) $linha->ID]) && $unicas[(int) $linha->ID] === $linha)
            ->values();

        return new Consolidacao($saida, $descartadas);
    }

    private function motivoGondola(object $linha, int $id, array $maisRecente, array $vigente): ?string
    {
        $chave = $this->chave($linha);

        if ($maisRecente[$chave] !== $id) {
            return 'SUBSTITUIDA';
        }

        return isset($vigente[$chave]) && $this->mesmoPreco($this->builder->precoGondola($linha), $vigente[$chave])
            ? 'PRECO_IGUAL'
            : null;
    }

    /**
     * Mesma regra de DailyProductsQuery: precisa das duas datas e inicial <= hoje <= final, por dia.
     * A data final é a da tabela (DATA_FINAL_ORIGINAL), não a preenchida com a validade do produto.
     */
    private function vigente(object $linha, CarbonImmutable $hoje): bool
    {
        $inicial = $this->dia($linha->DATA_INICIAL ?? null);
        $final = $this->dia(property_exists($linha, 'DATA_FINAL_ORIGINAL') ? $linha->DATA_FINAL_ORIGINAL : ($linha->DATA_FINAL ?? null));

        return $inicial !== null && $final !== null && $inicial <= $hoje && $final >= $hoje;
    }

    private function dia(mixed $data): ?CarbonImmutable
    {
        return $data === null || $data === '' ? null : CarbonImmutable::parse($data)->startOfDay();
    }

    private function ehGondola(object $linha): bool
    {
        return $linha->PROCFIT_TIPO === TypePages::ETIQUETAS_GONDULA->value;
    }

    private function chave(object $linha): string
    {
        /** Inteiros: o driver pode devolver número ou texto, e a chave de $vigente é montada assim */
        return (int) $linha->PRODUTO . '|' . (int) $linha->ID_TEMPLATE;
    }

    /** "55,90" e "55.9" são o mesmo preço */
    private function mesmoPreco(?string $impresso, string $liberado): bool
    {
        if ($impresso === null) {
            return false;
        }

        $numero = fn (string $valor): float => (float) str_replace(',', '.', trim($valor));

        return abs($numero($impresso) - $numero($liberado)) < 0.005;
    }
}
