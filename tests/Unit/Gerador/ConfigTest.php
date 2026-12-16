<?php

namespace Tests\Unit\Gerador;

use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\Modo;
use App\Models\Gerador\GeradorCiclo;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use Illuminate\Support\Env;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public static function valoresNotificarLojas(): array
    {
        return [
            'off' => ['off', false],
            'nao' => ['nao', false],
            'lixo' => ['xyz', false],
            'vazio' => ['', false],
            'true' => ['true', true],
            'um' => ['1', true],
        ];
    }

    #[DataProvider('valoresNotificarLojas')]
    public function test_notificar_lojas_so_liga_com_valor_explicito(string $valor, bool $esperado): void
    {
        $repo = Env::getRepository();
        $antes = $repo->get('GERADOR_NOTIFICAR_LOJAS');
        $repo->set('GERADOR_NOTIFICAR_LOJAS', $valor);

        try {
            $config = require base_path('config/gerador.php');
        } finally {
            $antes === null ? $repo->clear('GERADOR_NOTIFICAR_LOJAS') : $repo->set('GERADOR_NOTIFICAR_LOJAS', $antes);
        }

        $this->assertSame($esperado, $config['notificar_lojas']);
    }

    public function test_failed_jobs_e_batches_usam_a_conexao_da_fila(): void
    {
        $repo = Env::getRepository();
        $antes = $repo->get('DB_QUEUE_CONNECTION');
        $repo->set('DB_QUEUE_CONNECTION', 'sqlsrv_secondary');

        try {
            $config = require base_path('config/queue.php');
        } finally {
            $antes === null ? $repo->clear('DB_QUEUE_CONNECTION') : $repo->set('DB_QUEUE_CONNECTION', $antes);
        }

        $this->assertSame('sqlsrv_secondary', $config['connections']['database']['connection']);
        $this->assertSame('sqlsrv_secondary', $config['failed']['database']);
        $this->assertSame('sqlsrv_secondary', $config['batching']['database']);
    }

    public function test_modo_atual_le_a_configuracao(): void
    {
        config(['gerador.modo' => 'producao']);
        $this->assertSame(Modo::PRODUCAO, Modo::atual());

        config(['gerador.modo' => 'invalido']);
        $this->assertSame(Modo::SOMBRA, Modo::atual());
    }
}
