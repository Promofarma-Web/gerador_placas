<?php

namespace Tests\Feature\Gerador\Vigia;

use App\Enums\Gerador\LoteStatus;
use App\Gerador\Vigia\Alerta;
use App\Gerador\Vigia\CicloAtrasado;
use App\Gerador\Vigia\ContextoVigia;
use App\Gerador\Vigia\PreparandoDemorado;
use Carbon\CarbonImmutable;
use Tests\Support\BancoGerador;
use Tests\Support\Fabrica;
use Tests\TestCase;

class VerificacoesVigiaTest extends TestCase
{
    use BancoGerador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usarBancoGerador();
    }

    private function contexto(string $agora): ContextoVigia
    {
        $agora = CarbonImmutable::parse($agora);

        return new ContextoVigia($agora, $agora->startOfDay()->subDay(), collect(), collect());
    }

    public function test_preparando_demorado_isolado(): void
    {
        $velho = Fabrica::lote(['LOJA' => 8, 'STATUS' => LoteStatus::PREPARANDO, 'TENTATIVAS' => 1, 'PUBLICADO_EM' => '2026-12-16 06:35:00']);
        Fabrica::lote(['LOJA' => 8, 'STATUS' => LoteStatus::PREPARANDO, 'PUBLICADO_EM' => '2026-12-16 07:10:00']);

        $alertas = app(PreparandoDemorado::class)->alertas($this->contexto('2026-12-16 07:15:00'));

        $this->assertEquals([new Alerta('gerador.vigia.preparando_demorado', [
            'loja' => 8,
            'lote_id' => (int) $velho->LOTE_ID,
            'tentativas' => 1,
            'minutos' => 40,
        ])], $alertas);
    }

    public function test_ciclo_atrasado_respeita_o_horario_do_job(): void
    {
        Fabrica::ciclo('2026-12-16 06:00:00', '2026-12-16 06:05:00');
        $ciclo = app(CicloAtrasado::class);

        $this->assertCount(1, $ciclo->alertas($this->contexto('2026-12-16 07:15:00')));

        config(['gerador.vigia_ciclo_inicio' => '07:30', 'gerador.vigia_ciclo_fim' => '23:59']);
        $this->assertSame([], $ciclo->alertas($this->contexto('2026-12-16 07:15:00')));
        $this->assertSame(115, $ciclo->alertas($this->contexto('2026-12-16 08:00:00'))[0]->contexto['minutos']);
    }

    public function test_dentro_do_horario(): void
    {
        $this->assertTrue(CicloAtrasado::dentroDoHorario('07:15', '00:00', '24:00'));
        $this->assertTrue(CicloAtrasado::dentroDoHorario('23:00', '22:00', '06:00'));
        $this->assertFalse(CicloAtrasado::dentroDoHorario('07:15', '22:00', '06:00'));
        $this->assertTrue(CicloAtrasado::dentroDoHorario('12:00', '7:00', '7:00'));
    }
}
