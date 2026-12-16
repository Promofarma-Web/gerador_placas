<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Fábrica de dados de teste. lote()/ciclo()/loja() entram na Tarefa 3,
 * quando os modelos GERADOR_* existirem.
 */
class Fabrica
{
    /** Insere uma linha de gôndola válida em ETIQUETA_PLACAS_RESULTADO e devolve o ID. */
    public static function resultado(array $campos = []): int
    {
        return (int) DB::connection('sqlsrv')->table('ETIQUETA_PLACAS_RESULTADO')->insertGetId([
            'PROCFIT_TIPO' => 'ETIQUETAS_GONDULA',
            'ID_TEMPLATE' => 95,
            'LOJA' => 8,
            'PRODUTO' => 1001,
            'FAMILIA_PRODUTO' => 1,
            'EAN' => '7890000000001',
            'DESCRICAO_REDUZIDA' => 'PRODUTO TESTE',
            'TOTAL_IMPRESSOES' => 1,
            'PRECO_MAXIMO' => 12.90,
            'PRECO_VENDA' => 9.90,
            'CRIADO_EM' => now()->format('Y-m-d H:i:s'),
            ...$campos,
        ], 'ID');
    }
}
