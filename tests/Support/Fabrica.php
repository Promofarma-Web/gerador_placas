<?php

namespace Tests\Support;

use App\Enums\Gerador\LoteOrigem;
use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\Modo;
use App\Models\Gerador\GeradorCiclo;
use App\Models\Gerador\GeradorLoja;
use App\Models\Gerador\GeradorLote;
use Illuminate\Support\Facades\DB;

/**
 * Fábrica de dados de teste.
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

    /** Cria um lote (padrão: PENDENTE, PRODUCAO, GONDOLA, loja 8). */
    public static function lote(array $campos = []): GeradorLote
    {
        return GeradorLote::create([
            'LOTE_ERP' => random_int(1, 999999999),
            'LOJA' => 8,
            'ORIGEM' => LoteOrigem::GONDOLA,
            'MODO' => Modo::PRODUCAO,
            'STATUS' => LoteStatus::PENDENTE,
            'PUBLICADO_EM' => now(),
            ...$campos,
        ]);
    }

    public static function ciclo(string $inicio, string $fim): GeradorCiclo
    {
        return GeradorCiclo::create(['INICIO' => $inicio, 'FIM' => $fim]);
    }

    public static function loja(int $loja, string $hora = '07:00'): GeradorLoja
    {
        return GeradorLoja::create(['LOJA' => $loja, 'HORA_LIBERACAO' => $hora, 'ATIVA' => 'S']);
    }
}
