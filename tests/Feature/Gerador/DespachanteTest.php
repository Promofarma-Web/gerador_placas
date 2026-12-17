<?php

namespace Tests\Feature\Gerador;

use App\Enums\Gerador\LoteStatus;
use App\Gerador\Despacho\Despachante;
use App\Gerador\Despacho\ResultadoDespacho;
use App\Jobs\PrepararLote;
use App\Models\Gerador\GeradorLoja;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BancoGerador;
use Tests\Support\Fabrica;
use Tests\TestCase;

class DespachanteTest extends TestCase
{
    use BancoGerador;

    public function test_despachante_devolve_as_contagens_sem_passar_pelo_comando(): void
    {
        $this->usarBancoGerador();
        $this->travelTo(CarbonImmutable::parse('2026-12-16 07:15:00'));
        Queue::fake();
        Fabrica::loja(8);
        GeradorLoja::create(['LOJA' => 20, 'HORA_LIBERACAO' => '07:00', 'ATIVA' => 'N']);
        Fabrica::lote(['LOJA' => 8]);
        $inativo = Fabrica::lote(['LOJA' => 20]);

        $resultado = app(Despachante::class)->despachar();

        $this->assertEquals(new ResultadoDespacho(inativas: 1, preparar: 1, liberar: 0), $resultado);
        $this->assertSame(LoteStatus::SEM_ITENS, $inativo->fresh()->STATUS);
        Queue::assertPushed(PrepararLote::class, 1);
    }
}
