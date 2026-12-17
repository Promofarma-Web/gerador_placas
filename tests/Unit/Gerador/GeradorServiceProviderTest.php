<?php

namespace Tests\Unit\Gerador;

use App\Gerador\Envio\EnvioNotificacao;
use App\Gerador\Envio\EnvioNotificacaoIntranet;
use App\Gerador\RegraLiberacao;
use App\Query\PendingDownloadQuery;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Tests\TestCase;

class GeradorServiceProviderTest extends TestCase
{
    public function test_interface_do_envio_resolve_o_envio_pela_intranet(): void
    {
        $this->assertInstanceOf(EnvioNotificacaoIntranet::class, app(EnvioNotificacao::class));
    }

    public function test_regra_liberacao_usa_a_janela_da_config(): void
    {
        $agora = CarbonImmutable::parse('2026-12-16 07:15:00');

        config(['gerador.janela_inicio' => '22:00']);
        app(RegraLiberacao::class)->tipo($agora, '21:00', $agora);

        config(['gerador.janela_inicio' => '06:00']);
        $this->expectException(InvalidArgumentException::class);
        app(RegraLiberacao::class)->tipo($agora, '07:00', $agora);
    }

    public function test_pendentes_de_download_vem_do_container(): void
    {
        $this->assertInstanceOf(PendingDownloadQuery::class, app(PendingDownloadQuery::class));
    }
}
