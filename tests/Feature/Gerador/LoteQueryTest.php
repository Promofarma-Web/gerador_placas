<?php

namespace Tests\Feature\Gerador;

use App\Gerador\LoteQuery;
use Carbon\CarbonImmutable;
use Tests\Support\BancoGerador;
use Tests\Support\Fabrica;
use Tests\TestCase;

class LoteQueryTest extends TestCase
{
    use BancoGerador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usarBancoGerador();
    }

    public function test_le_so_o_lote_e_a_loja(): void
    {
        foreach ([1, 2, 3] as $i) {
            Fabrica::resultado(['IMPRESSAO_ETIQUETA_PLACA' => 500, 'LOJA' => 8, 'PRODUTO' => $i]);
        }
        Fabrica::resultado(['IMPRESSAO_ETIQUETA_PLACA' => 500, 'LOJA' => 9]);
        Fabrica::resultado(['IMPRESSAO_ETIQUETA_PLACA' => 501, 'LOJA' => 8]);

        $linhas = (new LoteQuery)->linhas(Fabrica::lote(['LOTE_ERP' => 500, 'LOJA' => 8]));

        $this->assertCount(3, $linhas);
        $this->assertSame(8, (int) $linhas->first()->LOJA);
        $this->assertSame(3, (int) $linhas->first()->TIPO_TEMPLATE);
    }

    public function test_ignora_pv_e_sem_template(): void
    {
        Fabrica::resultado(['IMPRESSAO_ETIQUETA_PLACA' => 500]);
        Fabrica::resultado(['IMPRESSAO_ETIQUETA_PLACA' => 500, 'PROCFIT_TIPO' => 'PRODUTOS_PV']);
        Fabrica::resultado(['IMPRESSAO_ETIQUETA_PLACA' => 500, 'ID_TEMPLATE' => null]);

        $this->assertCount(1, (new LoteQuery)->linhas(Fabrica::lote(['LOTE_ERP' => 500])));
    }

    public function test_linhas_de_varios_lotes_da_mesma_loja(): void
    {
        Fabrica::resultado(['IMPRESSAO_ETIQUETA_PLACA' => 500]);
        Fabrica::resultado(['IMPRESSAO_ETIQUETA_PLACA' => 501]);
        Fabrica::resultado(['IMPRESSAO_ETIQUETA_PLACA' => 502]);
        Fabrica::resultado(['IMPRESSAO_ETIQUETA_PLACA' => 501, 'LOJA' => 9]);

        $lotes = collect([Fabrica::lote(['LOTE_ERP' => 500]), Fabrica::lote(['LOTE_ERP' => 501])]);

        $this->assertCount(2, (new LoteQuery)->linhasDeVarios($lotes));
        $this->assertCount(0, (new LoteQuery)->linhasDeVarios(collect()));
    }

    public function test_linhas_de_varios_em_blocos(): void
    {
        $lotes = collect();
        foreach (range(1, 5) as $i) {
            Fabrica::resultado(['IMPRESSAO_ETIQUETA_PLACA' => $i]);
            $lotes->push(Fabrica::lote(['LOTE_ERP' => $i]));
        }

        $query = new class extends LoteQuery
        {
            protected const BLOCO = 2;
        };

        $this->assertCount(5, $query->linhasDeVarios($lotes));
    }

    public function test_liberar_a_partir_promocao_futura(): void
    {
        $futura = now()->addDays(3)->startOfDay();
        Fabrica::resultado(['IMPRESSAO_ETIQUETA_PLACA' => 500]);
        Fabrica::resultado([
            'IMPRESSAO_ETIQUETA_PLACA' => 500,
            'PROCFIT_TIPO' => 'PROMOCAO',
            'DATA_INICIAL' => $futura->copy()->addDays(2)->format('Y-m-d H:i:s'),
        ]);
        Fabrica::resultado([
            'IMPRESSAO_ETIQUETA_PLACA' => 500,
            'PROCFIT_TIPO' => 'PROMOCLUBE   ',
            'DATA_INICIAL' => $futura->format('Y-m-d H:i:s'),
        ]);
        $query = new LoteQuery;

        $resultado = $query->liberarAPartir(
            $query->linhas(Fabrica::lote(['LOTE_ERP' => 500])),
            CarbonImmutable::now(),
        );

        $this->assertTrue($resultado->equalTo($futura));
    }

    public function test_liberar_a_partir_so_gondola(): void
    {
        Fabrica::resultado(['IMPRESSAO_ETIQUETA_PLACA' => 500, 'DATA_INICIAL' => now()->addDays(9)->format('Y-m-d H:i:s')]);
        $publicado = CarbonImmutable::parse('2026-12-16 10:30:00');
        $query = new LoteQuery;

        $resultado = $query->liberarAPartir($query->linhas(Fabrica::lote(['LOTE_ERP' => 500])), $publicado);

        $this->assertTrue($resultado->equalTo($publicado));
    }
}
