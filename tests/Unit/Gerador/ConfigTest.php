<?php

namespace Tests\Unit\Gerador;

use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\Modo;
use App\Models\Gerador\GeradorCiclo;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use Tests\Support\BancoGerador;
use Tests\Support\Fabrica;
use Tests\TestCase;

class ConfigTest extends TestCase
{
    use BancoGerador;

    public function test_padroes(): void
    {
        $this->assertFalse(config('gerador.notificar_lojas'));
        $this->assertSame('sombra', config('gerador.modo'));
        $this->assertSame('22:00', config('gerador.janela_inicio'));
        $this->assertSame('FILA', config('gerador.origem_impressao'));
        $this->assertSame(Modo::SOMBRA, Modo::atual());
    }

    public function test_lote_converte_enums_e_relaciona(): void
    {
        $this->usarBancoGerador();
        $ciclo = Fabrica::ciclo('2026-12-15 22:00:00', '2026-12-16 22:00:00');
        $lote = Fabrica::lote(['CICLO_ID' => $ciclo->CICLO_ID]);

        $lote = GeradorLote::find($lote->LOTE_ID);
        $this->assertSame(LoteStatus::PENDENTE, $lote->STATUS);
        $this->assertSame('sqlsrv_secondary', $lote->getConnectionName());
        $this->assertInstanceOf(GeradorCiclo::class, $lote->ciclo);
        $this->assertInstanceOf(GeradorNotificacao::class, (new GeradorLote)->notificacao()->getRelated());
        $this->assertSame('07:00', Fabrica::loja(8)->HORA_LIBERACAO);
    }
}
