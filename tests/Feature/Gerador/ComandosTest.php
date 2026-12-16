<?php

namespace Tests\Feature\Gerador;

use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\Modo;
use App\Enums\Gerador\NotificacaoStatus;
use App\Enums\Gerador\NotificacaoTipo;
use App\Events\PaperGenerated;
use App\Events\StorePapersGenerated;
use App\Jobs\LiberarLoja;
use App\Jobs\PrepararLote;
use App\Models\Gerador\GeradorLoja;
use App\Models\Gerador\GeradorNotificacao;
use App\Models\RequestGeneratorImage;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BancoGerador;
use Tests\Support\Fabrica;
use Tests\TestCase;

class ComandosTest extends TestCase
{
    use BancoGerador;

    private string $raiz;

    /** @var list<array{0: string, 1: array}> */
    private array $alertas = [];

    /** @var list<array{0: string, 1: array}> */
    private array $infos = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Pastas novas por teste (nunca as do projeto); ficam no disco, não são apagadas.
        $base = is_dir('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $this->raiz = $base.'/comandos-gerador-'.bin2hex(random_bytes(6));
        mkdir($this->raiz.'/public/img', 0777, true);
        mkdir($this->raiz.'/cache', 0777, true);
        $this->app->usePublicPath($this->raiz.'/public');

        config([
            'gerador.modo' => 'sombra',
            'gerador.notificar_lojas' => false,
            'gerador.cache_dir' => $this->raiz.'/cache',
            'gerador.sombra_dir' => $this->raiz.'/sombra',
            'gerador.montando_dir' => $this->raiz.'/montando',
            'services.notification.url' => 'http://notificacao.test/api/v1',
        ]);
        $this->usarBancoGerador();
        $this->travelTo(CarbonImmutable::parse('2026-12-16 07:15:00'));
        Event::fake([PaperGenerated::class, StorePapersGenerated::class]);
    }

    protected function tearDown(): void
    {
        Event::assertNotDispatched(PaperGenerated::class);
        Event::assertNotDispatched(StorePapersGenerated::class);
        parent::tearDown();
    }

    private function api()
    {
        return DB::connection('sqlsrv_secondary');
    }

    /**
     * Log::spy; Log::channel('stack') devolve um spy separado, e só o que passa por ele entra em
     * $this->alertas / $this->infos. Alerta escrito direto no Log (outro canal) não conta.
     */
    private function espiarLog(): void
    {
        Log::spy();
        $stack = \Mockery::spy();
        $stack->shouldReceive('alert')->andReturnUsing(function (string $mensagem, array $contexto = []): void {
            $this->alertas[] = [$mensagem, $contexto];
        });
        $stack->shouldReceive('info')->andReturnUsing(function (string $mensagem, array $contexto = []): void {
            $this->infos[] = [$mensagem, $contexto];
        });
        Log::shouldReceive('channel')->with('stack')->andReturn($stack);
    }

    /** @return list<array> contextos dos alertas com esta mensagem */
    private function alertas(string $mensagem): array
    {
        return array_values(array_map(fn (array $a): array => $a[1], array_filter($this->alertas, fn (array $a): bool => $a[0] === $mensagem)));
    }

    private function resumos(): array
    {
        return array_values(array_map(fn (array $a): array => $a[1], array_filter($this->infos, fn (array $a): bool => $a[0] === 'gerador.vigia.resumo_manha')));
    }

    private function notificacao(int $loja, NotificacaoStatus $status, array $campos = []): GeradorNotificacao
    {
        return GeradorNotificacao::create([
            'LOJA' => $loja,
            'MODO' => Modo::PRODUCAO,
            'TIPO' => NotificacaoTipo::MANHA,
            'STATUS' => $status,
            'CRIADA_EM' => now(),
            'TENTATIVAS' => 0,
            ...$campos,
        ]);
    }

    // ---------------------------------------------------------------- despachar

    public function test_despachar_marca_e_enfileira(): void
    {
        Queue::fake();
        Fabrica::loja(8);
        $pendente = Fabrica::lote();
        $erroComTentativa = Fabrica::lote(['STATUS' => LoteStatus::ERRO, 'TENTATIVAS' => 1]);
        $erroEsgotado = Fabrica::lote(['STATUS' => LoteStatus::ERRO, 'TENTATIVAS' => 3]);
        $preparado = Fabrica::lote(['STATUS' => LoteStatus::PREPARADO, 'PUBLICADO_EM' => '2026-12-16 10:00:00']);

        $this->artisan('gerador:despachar')->assertExitCode(0);

        $this->assertSame(LoteStatus::PREPARANDO, $pendente->fresh()->STATUS);
        $this->assertSame(LoteStatus::PREPARANDO, $erroComTentativa->fresh()->STATUS);
        $this->assertSame(LoteStatus::ERRO, $erroEsgotado->fresh()->STATUS);
        $this->assertSame(LoteStatus::PREPARADO, $preparado->fresh()->STATUS);

        Queue::assertPushed(PrepararLote::class, 2);
        Queue::assertPushed(PrepararLote::class, fn (PrepararLote $j) => $j->loteId === (int) $pendente->LOTE_ID);
        Queue::assertPushed(PrepararLote::class, fn (PrepararLote $j) => $j->loteId === (int) $erroComTentativa->LOTE_ID);
        Http::assertNothingSent();
    }

    public function test_despachar_nao_duplica_preparacao(): void
    {
        Queue::fake();
        Fabrica::loja(8);
        $a = Fabrica::lote();
        $b = Fabrica::lote();

        $this->artisan('gerador:despachar')->assertExitCode(0);
        $this->artisan('gerador:despachar')->assertExitCode(0);

        Queue::assertPushed(PrepararLote::class, 2);
        Queue::assertPushed(PrepararLote::class, fn (PrepararLote $j) => $j->loteId === (int) $a->LOTE_ID);
        Queue::assertPushed(PrepararLote::class, fn (PrepararLote $j) => $j->loteId === (int) $b->LOTE_ID);
    }

    public function test_despachar_so_enfileira_o_que_o_update_mudou(): void
    {
        Queue::fake();
        Fabrica::loja(8);
        $lote = Fabrica::lote();
        // Outro despachante chegou antes: o lote já está PREPARANDO
        $this->api()->table('GERADOR_LOTES')->where('LOTE_ID', $lote->LOTE_ID)->update(['STATUS' => 'PREPARANDO']);

        $this->artisan('gerador:despachar')->assertExitCode(0);

        Queue::assertNotPushed(PrepararLote::class);
    }

    public function test_despachar_libera_so_loja_com_lote_liberavel(): void
    {
        Queue::fake();
        Fabrica::ciclo('2026-12-16 07:00:00', '2026-12-16 07:10:00');
        Fabrica::loja(8);
        Fabrica::loja(9, '08:00');
        Fabrica::loja(10);
        $base = ['STATUS' => LoteStatus::PREPARADO, 'MODO' => Modo::SOMBRA, 'PUBLICADO_EM' => '2026-12-15 23:00:00', 'LIBERAR_A_PARTIR' => '2026-12-15'];
        Fabrica::lote(['LOJA' => 8, ...$base]);
        Fabrica::lote(['LOJA' => 8, ...$base]);
        Fabrica::lote(['LOJA' => 9, ...$base]); // H = 08:00: ainda retido
        Fabrica::lote(['LOJA' => 10, ...$base, 'LIBERAR_A_PARTIR' => '2026-12-18']); // promoção futura
        Fabrica::lote(['LOJA' => 10, ...$base, 'MODO' => Modo::PRODUCAO]); // outro modo: a reserva não pega

        $this->artisan('gerador:despachar')->assertExitCode(0);
        $this->artisan('gerador:despachar')->assertExitCode(0);

        Queue::assertPushed(LiberarLoja::class, 1);
        Queue::assertPushed(LiberarLoja::class, fn (LiberarLoja $j) => $j->loja === 8);
        Http::assertNothingSent();
    }

    public function test_despachar_retoma_montando_morta_e_erro_com_lote_reservado(): void
    {
        Queue::fake();
        foreach ([10, 11, 12, 13, 14, 15] as $loja) {
            Fabrica::loja($loja);
        }
        // 10: MONTANDO há 20 min (> job_timeout + 120 s) → execução morta
        $this->notificacao(10, NotificacaoStatus::MONTANDO, ['CRIADA_EM' => now()->subMinutes(20)]);
        // 11: MONTANDO há 5 min → pode estar viva
        $this->notificacao(11, NotificacaoStatus::MONTANDO, ['CRIADA_EM' => now()->subMinutes(5)]);
        // 12: ERRO com lote PREPARADO reservado → reenvio
        $n12 = $this->notificacao(12, NotificacaoStatus::ERRO, ['TENTATIVAS' => 1]);
        Fabrica::lote(['LOJA' => 12, 'STATUS' => LoteStatus::PREPARADO, 'NOTIFICACAO_ID' => $n12->NOTIFICACAO_ID, 'PUBLICADO_EM' => '2026-12-16 10:00:00']);
        // 13: ERRO com tentativas esgotadas → não
        $n13 = $this->notificacao(13, NotificacaoStatus::ERRO, ['TENTATIVAS' => 3]);
        Fabrica::lote(['LOJA' => 13, 'STATUS' => LoteStatus::PREPARADO, 'NOTIFICACAO_ID' => $n13->NOTIFICACAO_ID, 'PUBLICADO_EM' => '2026-12-16 10:00:00']);
        // 14: ERRO sem lote reservado → não
        $this->notificacao(14, NotificacaoStatus::ERRO);
        // 15: ENVIO_INCERTO e DESFEITA → nunca
        $n15 = $this->notificacao(15, NotificacaoStatus::ENVIO_INCERTO, ['CRIADA_EM' => now()->subHour()]);
        Fabrica::lote(['LOJA' => 15, 'STATUS' => LoteStatus::PREPARADO, 'NOTIFICACAO_ID' => $n15->NOTIFICACAO_ID, 'PUBLICADO_EM' => '2026-12-16 10:00:00']);
        $this->notificacao(15, NotificacaoStatus::DESFEITA, ['CRIADA_EM' => now()->subHour()]);

        $this->artisan('gerador:despachar')->assertExitCode(0);

        Queue::assertPushed(LiberarLoja::class, 2);
        Queue::assertPushed(LiberarLoja::class, fn (LiberarLoja $j) => $j->loja === 10);
        Queue::assertPushed(LiberarLoja::class, fn (LiberarLoja $j) => $j->loja === 12);
        $this->assertSame(NotificacaoStatus::ENVIO_INCERTO, $n15->fresh()->STATUS);
    }

    public function test_despachar_custo_nao_cresce_por_loja_alem_da_consulta_de_lotes(): void
    {
        Queue::fake();
        Fabrica::ciclo('2026-12-16 07:00:00', '2026-12-16 07:10:00');
        $consultas = function (array $lojas): int {
            foreach ($lojas as $loja) {
                Fabrica::loja($loja);
                // Promoção futura: PREPARADO sem reserva, mas não liberável (nada é despachado nem muda)
                Fabrica::lote(['LOJA' => $loja, 'STATUS' => LoteStatus::PREPARADO, 'MODO' => Modo::SOMBRA, 'PUBLICADO_EM' => '2026-12-15 23:00:00', 'LIBERAR_A_PARTIR' => '2026-12-20']);
            }
            $conexao = DB::connection('sqlsrv_secondary');
            $conexao->flushQueryLog();
            $conexao->enableQueryLog();
            $this->artisan('gerador:despachar')->assertExitCode(0);
            $conexao->disableQueryLog();

            return count($conexao->getQueryLog());
        };

        $duas = $consultas([30, 31]);
        $quatro = $consultas([32, 33]); // agora 4 lojas, todas com o mesmo H

        $this->assertSame($duas + 2, $quatro, 'Cada loja a mais custa só a consulta dos lotes dela');
        Queue::assertNotPushed(LiberarLoja::class);
    }

    public function test_despachar_hora_invalida_loga_uma_vez_por_loja_por_hora(): void
    {
        Queue::fake();
        Log::spy();
        Fabrica::loja(8, '23:00');
        Fabrica::lote(['STATUS' => LoteStatus::PREPARADO, 'MODO' => Modo::SOMBRA, 'PUBLICADO_EM' => '2026-12-16 06:00:00', 'LIBERAR_A_PARTIR' => '2026-12-20']);

        $this->artisan('gerador:despachar')->assertExitCode(0);
        $this->artisan('gerador:despachar')->assertExitCode(0);
        Log::shouldHaveReceived('error')->withArgs(fn ($msg, $ctx = []) => $msg === 'gerador.loja.hora_invalida' && $ctx['loja'] === 8)->once();

        $this->travelTo(CarbonImmutable::parse('2026-12-16 08:15:00'));
        $this->artisan('gerador:despachar')->assertExitCode(0);
        Log::shouldHaveReceived('error')->withArgs(fn ($msg, $ctx = []) => $msg === 'gerador.loja.hora_invalida' && $ctx['loja'] === 8)->twice();
    }

    public function test_despachar_loja_inativa_vai_para_sem_itens(): void
    {
        Queue::fake();
        GeradorLoja::create(['LOJA' => 20, 'HORA_LIBERACAO' => '07:00', 'ATIVA' => 'N']);
        $pendente = Fabrica::lote(['LOJA' => 20]);
        $preparado = Fabrica::lote(['LOJA' => 20, 'STATUS' => LoteStatus::PREPARADO, 'MODO' => Modo::SOMBRA, 'PUBLICADO_EM' => '2026-12-16 06:00:00']);
        $n = $this->notificacao(20, NotificacaoStatus::ENVIO_INCERTO);
        $reservado = Fabrica::lote(['LOJA' => 20, 'STATUS' => LoteStatus::PREPARADO, 'NOTIFICACAO_ID' => $n->NOTIFICACAO_ID]);
        $erro = Fabrica::lote(['LOJA' => 20, 'STATUS' => LoteStatus::ERRO, 'TENTATIVAS' => 1]);
        $erroEsgotado = Fabrica::lote(['LOJA' => 20, 'STATUS' => LoteStatus::ERRO, 'TENTATIVAS' => 3]);
        $erroReservado = Fabrica::lote(['LOJA' => 20, 'STATUS' => LoteStatus::ERRO, 'NOTIFICACAO_ID' => $n->NOTIFICACAO_ID]);

        $this->artisan('gerador:despachar')->assertExitCode(0);

        foreach ([$pendente, $preparado, $erro, $erroEsgotado] as $lote) {
            $this->assertSame(LoteStatus::SEM_ITENS, $lote->fresh()->STATUS);
            $this->assertSame('loja inativa', $lote->fresh()->ERRO_MSG);
        }
        $this->assertSame(LoteStatus::PREPARADO, $reservado->fresh()->STATUS);
        $this->assertSame(LoteStatus::ERRO, $erroReservado->fresh()->STATUS);
        Queue::assertNothingPushed();
    }

    // ---------------------------------------------------------------- vigia

    public function test_vigia_alerta_loja_atrasada(): void
    {
        Fabrica::loja(8);
        Fabrica::loja(9, '08:00');
        $lote = Fabrica::lote(['LOJA' => 8, 'MODO' => Modo::SOMBRA, 'STATUS' => LoteStatus::PREPARADO, 'PUBLICADO_EM' => '2026-12-15 23:00:00', 'LIBERAR_A_PARTIR' => '2026-12-15']);
        Fabrica::lote(['LOJA' => 9, 'MODO' => Modo::SOMBRA, 'STATUS' => LoteStatus::PREPARADO, 'PUBLICADO_EM' => '2026-12-15 23:00:00', 'LIBERAR_A_PARTIR' => '2026-12-15']);
        // Lote liberado da mesma noite não conta
        Fabrica::lote(['LOJA' => 8, 'MODO' => Modo::SOMBRA, 'STATUS' => LoteStatus::LIBERADO, 'PUBLICADO_EM' => '2026-12-16 01:00:00']);

        // 07:15: ainda dentro dos 20 min
        $this->espiarLog();
        $this->artisan('gerador:vigia')->assertExitCode(0);
        $this->assertSame([], $this->alertas('gerador.vigia.loja_atrasada'));

        $this->travelTo(CarbonImmutable::parse('2026-12-16 07:25:00'));
        $this->artisan('gerador:vigia')->assertExitCode(0);

        $atrasadas = $this->alertas('gerador.vigia.loja_atrasada');
        $this->assertCount(1, $atrasadas, 'Só a loja 8 (H 07:00); a 9 tem H 08:00');
        $this->assertSame(8, $atrasadas[0]['loja']);
        $this->assertSame((int) $lote->LOTE_ID, $atrasadas[0]['lote_id']);
        $this->assertSame(25, $atrasadas[0]['minutos']);
    }

    public function test_vigia_alerta_cada_situacao_e_nunca_desfeita(): void
    {
        config(['gerador.modo' => 'producao']);
        Fabrica::loja(8);
        Fabrica::ciclo('2026-12-16 06:40:00', '2026-12-16 06:45:00'); // último FIM há 30 min
        $preparando = Fabrica::lote(['STATUS' => LoteStatus::PREPARANDO, 'PUBLICADO_EM' => '2026-12-16 06:35:00']);
        Fabrica::lote(['STATUS' => LoteStatus::PREPARANDO, 'PUBLICADO_EM' => '2026-12-16 07:00:00']); // 15 min: ok
        $esgotado = Fabrica::lote(['STATUS' => LoteStatus::ERRO, 'TENTATIVAS' => 3, 'PUBLICADO_EM' => '2026-12-16 06:00:00']);
        Fabrica::lote(['STATUS' => LoteStatus::ERRO, 'TENTATIVAS' => 1, 'PUBLICADO_EM' => '2026-12-16 06:00:00']); // ainda tenta
        $incerta = $this->notificacao(8, NotificacaoStatus::ENVIO_INCERTO, ['CRIADA_EM' => '2026-12-16 07:05:00']);
        $montando = $this->notificacao(8, NotificacaoStatus::MONTANDO, ['CRIADA_EM' => '2026-12-16 06:55:00']);
        $this->notificacao(8, NotificacaoStatus::MONTANDO, ['CRIADA_EM' => '2026-12-16 07:10:00']); // viva
        $bloqueada = $this->notificacao(8, NotificacaoStatus::SOMBRA, ['CRIADA_EM' => '2026-12-16 07:12:00']);
        Fabrica::lote(['STATUS' => LoteStatus::PREPARADO, 'NOTIFICACAO_ID' => $bloqueada->NOTIFICACAO_ID, 'PUBLICADO_EM' => '2026-12-16 10:00:00']);
        $this->notificacao(8, NotificacaoStatus::DESFEITA, ['CRIADA_EM' => '2026-12-16 06:00:00']);

        $this->espiarLog();
        $this->artisan('gerador:vigia')->assertExitCode(0);

        $this->assertSame([(int) $preparando->LOTE_ID], array_column($this->alertas('gerador.vigia.preparando_demorado'), 'lote_id'));
        $this->assertSame(40, $this->alertas('gerador.vigia.preparando_demorado')[0]['minutos']);
        $this->assertSame([(int) $esgotado->LOTE_ID], array_column($this->alertas('gerador.vigia.erro_esgotado'), 'lote_id'));
        $this->assertSame(30, $this->alertas('gerador.vigia.ciclo_atrasado')[0]['minutos']);
        $this->assertSame([(int) $incerta->NOTIFICACAO_ID], array_column($this->alertas('gerador.vigia.envio_incerto'), 'notificacao_id'));
        $this->assertSame(10, $this->alertas('gerador.vigia.envio_incerto')[0]['minutos']);
        $this->assertSame([(int) $montando->NOTIFICACAO_ID], array_column($this->alertas('gerador.vigia.montando_parada'), 'notificacao_id'));
        $this->assertSame([(int) $bloqueada->NOTIFICACAO_ID], array_column($this->alertas('gerador.vigia.bloqueado_notificar_lojas'), 'notificacao_id'));
        foreach ($this->alertas as [$mensagem, $contexto]) {
            $this->assertArrayHasKey('loja', $contexto, $mensagem);
            $this->assertArrayHasKey('minutos', $contexto, $mensagem);
            $this->assertStringNotContainsString('desfeita', $mensagem);
        }
        Http::assertNothingSent();
    }

    public function test_vigia_alerta_notificacao_erro_esgotada_ou_sem_lote(): void
    {
        Fabrica::loja(8);
        // Tentativas esgotadas, ainda com lote reservado
        $esgotada = $this->notificacao(8, NotificacaoStatus::ERRO, ['TENTATIVAS' => 3, 'CRIADA_EM' => '2026-12-16 07:00:00']);
        Fabrica::lote(['STATUS' => LoteStatus::PREPARADO, 'NOTIFICACAO_ID' => $esgotada->NOTIFICACAO_ID, 'PUBLICADO_EM' => '2026-12-16 06:00:00']);
        // "Montagem interrompida ... conferir": ERRO sem lote PREPARADO reservado
        $semLote = $this->notificacao(8, NotificacaoStatus::ERRO, ['TENTATIVAS' => 0, 'CRIADA_EM' => '2026-12-16 06:45:00']);
        Fabrica::lote(['STATUS' => LoteStatus::LIBERADO, 'NOTIFICACAO_ID' => $semLote->NOTIFICACAO_ID, 'PUBLICADO_EM' => '2026-12-16 06:00:00']);
        // ERRO com tentativas sobrando e lote reservado: o despachante ainda reenvia, sem alerta
        $reenviavel = $this->notificacao(8, NotificacaoStatus::ERRO, ['TENTATIVAS' => 1]);
        Fabrica::lote(['STATUS' => LoteStatus::PREPARADO, 'NOTIFICACAO_ID' => $reenviavel->NOTIFICACAO_ID, 'PUBLICADO_EM' => '2026-12-16 06:00:00']);

        $this->espiarLog();
        $this->artisan('gerador:vigia')->assertExitCode(0);

        $alertas = $this->alertas('gerador.vigia.notificacao_erro_esgotada');
        $this->assertSame([(int) $esgotada->NOTIFICACAO_ID, (int) $semLote->NOTIFICACAO_ID], array_column($alertas, 'notificacao_id'));
        $this->assertSame([8, 8], array_column($alertas, 'loja'));
        $this->assertSame([15, 30], array_column($alertas, 'minutos'));
    }

    public function test_vigia_ciclo_atrasado_so_na_janela_configurada(): void
    {
        Fabrica::ciclo('2026-12-16 06:00:00', '2026-12-16 06:05:00');

        // Padrão: o dia todo
        $this->espiarLog();
        $this->artisan('gerador:vigia')->assertExitCode(0);
        $this->assertCount(1, $this->alertas('gerador.vigia.ciclo_atrasado'));

        // Sem D1: job só das 07:30 às 23:59 → 07:15 fica fora
        config(['gerador.vigia_ciclo_inicio' => '07:30', 'gerador.vigia_ciclo_fim' => '23:59']);
        $this->alertas = [];
        $this->artisan('gerador:vigia')->assertExitCode(0);
        $this->assertSame([], $this->alertas('gerador.vigia.ciclo_atrasado'));

        $this->travelTo(CarbonImmutable::parse('2026-12-16 08:00:00'));
        $this->artisan('gerador:vigia')->assertExitCode(0);
        $this->assertCount(1, $this->alertas('gerador.vigia.ciclo_atrasado'));

        // Janela que atravessa a meia-noite (22:00 → 06:00)
        config(['gerador.vigia_ciclo_inicio' => '22:00', 'gerador.vigia_ciclo_fim' => '06:00']);
        $this->alertas = [];
        $this->artisan('gerador:vigia')->assertExitCode(0);
        $this->assertSame([], $this->alertas('gerador.vigia.ciclo_atrasado'));
        $this->travelTo(CarbonImmutable::parse('2026-12-16 23:00:00'));
        $this->artisan('gerador:vigia')->assertExitCode(0);
        $this->assertCount(1, $this->alertas('gerador.vigia.ciclo_atrasado'));
    }

    public function test_vigia_alerta_lote_de_loja_sem_cadastro(): void
    {
        Fabrica::loja(8);
        Fabrica::lote(['LOJA' => 8]);
        $semCadastro = Fabrica::lote(['LOJA' => 77, 'PUBLICADO_EM' => '2026-12-16 07:00:00']);
        Fabrica::lote(['LOJA' => 78, 'STATUS' => LoteStatus::LIBERADO]);

        $this->espiarLog();
        $this->artisan('gerador:vigia')->assertExitCode(0);

        $alertas = $this->alertas('gerador.vigia.loja_sem_cadastro');
        $this->assertCount(1, $alertas);
        $this->assertSame(77, $alertas[0]['loja']);
        $this->assertSame((int) $semCadastro->LOTE_ID, $alertas[0]['lote_id']);
        $this->assertSame(15, $alertas[0]['minutos']);
    }

    public function test_vigia_resumo_da_manha_uma_vez_por_dia(): void
    {
        config(['gerador.modo' => 'producao']);
        Fabrica::loja(8);
        Fabrica::loja(9);
        Fabrica::loja(10, '09:00'); // H ainda não passou: fora do resumo
        $n8 = $this->notificacao(8, NotificacaoStatus::ENVIADA, ['CRIADA_EM' => '2026-12-16 07:11:00', 'ENVIADA_EM' => '2026-12-16 07:12:00']);
        Fabrica::lote(['LOJA' => 8, 'STATUS' => LoteStatus::LIBERADO, 'NOTIFICACAO_ID' => $n8->NOTIFICACAO_ID, 'PUBLICADO_EM' => '2026-12-15 23:00:00']);
        Fabrica::lote(['LOJA' => 9, 'STATUS' => LoteStatus::PREPARADO, 'PUBLICADO_EM' => '2026-12-15 23:00:00', 'LIBERAR_A_PARTIR' => '2026-12-15']);
        // Loja 11: tudo substituído / sem itens, nenhuma MANHA → nada a notificar, não é atrasada
        Fabrica::loja(11);
        Fabrica::lote(['LOJA' => 11, 'STATUS' => LoteStatus::SEM_ITENS, 'PUBLICADO_EM' => '2026-12-15 23:00:00']);
        Fabrica::lote(['LOJA' => 11, 'STATUS' => LoteStatus::SUBSTITUIDO, 'PUBLICADO_EM' => '2026-12-16 01:00:00']);

        $this->espiarLog();
        // 07:15: loja 9 ainda não está atrasada (H + 20 min) → sem resumo
        $this->artisan('gerador:vigia')->assertExitCode(0);
        $this->assertSame([], $this->resumos());

        $this->travelTo(CarbonImmutable::parse('2026-12-16 07:25:00'));
        $this->artisan('gerador:vigia')->assertExitCode(0);
        $this->travelTo(CarbonImmutable::parse('2026-12-16 07:30:00'));
        $this->artisan('gerador:vigia')->assertExitCode(0);

        $this->assertSame([], $this->alertas('gerador.vigia.resumo_manha'), 'Resumo não é alerta');
        $resumos = $this->resumos();
        $this->assertCount(1, $resumos);
        $this->assertSame(1, $resumos[0]['notificadas_ate_h15']);
        $this->assertSame([9], $resumos[0]['atrasadas']);
        $this->assertSame(2, $resumos[0]['lojas'], 'A loja 11 (nada a notificar) fica fora da conta');
        $this->assertSame(12, $resumos[0]['tempo_total_min']);
    }

    // ---------------------------------------------------------------- limpar-cache

    public function test_limpar_cache_so_arquivos_velhos(): void
    {
        $dir = $this->raiz.'/cache';
        $velho = time() - 8 * 86400;
        $novo = time() - 86400;

        touch($dir.'/velho.jpg', $velho, $velho);
        touch($dir.'/novo.jpg', $novo, $novo);
        touch($dir.'/velho.png', $velho, $velho);
        mkdir($dir.'/sub.jpg');
        touch($dir.'/sub.jpg/dentro.jpg', $velho, $velho);
        touch($dir.'/sub.jpg', $velho, $velho);
        mkdir($this->raiz.'/fora');
        touch($this->raiz.'/fora/alvo.jpg', $velho, $velho);
        symlink($this->raiz.'/fora/alvo.jpg', $dir.'/link.jpg');

        $this->artisan('gerador:limpar-cache')->expectsOutputToContain('1')->assertExitCode(0);

        clearstatcache();
        $this->assertFileDoesNotExist($dir.'/velho.jpg');
        $this->assertFileExists($dir.'/novo.jpg');
        $this->assertFileExists($dir.'/velho.png');
        $this->assertDirectoryExists($dir.'/sub.jpg');
        $this->assertFileExists($dir.'/sub.jpg/dentro.jpg');
        $this->assertTrue(is_link($dir.'/link.jpg'));
        $this->assertFileExists($this->raiz.'/fora/alvo.jpg');
        $this->assertDirectoryExists($dir);
    }

    public function test_limpar_cache_recusa_diretorio_invalido(): void
    {
        foreach (['', '/', $this->raiz.'/nao-existe', $this->raiz.'/public/img/../../cache/../arquivo.txt'] as $dir) {
            if (str_ends_with($dir, '.txt')) {
                touch($this->raiz.'/arquivo.txt');
            }
            config(['gerador.cache_dir' => $dir]);
            $this->artisan('gerador:limpar-cache')->assertExitCode(1);
        }
        $this->assertFileExists($this->raiz.'/arquivo.txt');
    }

    // ---------------------------------------------------------------- reenviar

    /** Notificação da loja 8 com um lote PREPARADO reservado, uma requisição gravada e o PDF em public/img */
    private function notificacaoMontada(NotificacaoStatus $status): GeradorNotificacao
    {
        $n = $this->notificacao(8, $status, ['TIPO' => NotificacaoTipo::AVULSA]);
        $lote = Fabrica::lote(['STATUS' => LoteStatus::PREPARADO, 'NOTIFICACAO_ID' => $n->NOTIFICACAO_ID]);
        $idResultado = Fabrica::resultado(['IMPRESSAO_ETIQUETA_PLACA' => $lote->LOTE_ERP, 'PRECO_VENDA' => 9.90, 'COR_PLANO_FUNDO' => 'FFFFFF', 'TIPO_FOLHA' => 'A4']);

        $pdf = 'print-20261216-8-gondola-'.$n->NOTIFICACAO_ID.'.pdf';
        file_put_contents($this->raiz.'/public/img/'.$pdf, '%PDF-1.4 teste');
        $requisicao = RequestGeneratorImage::create([
            'TEMPLATE_ID' => 95,
            'LOJA' => 8,
            'DATA_REQUISICAO' => '2026-12-16',
            'PATH_PDF' => $pdf,
            'ORIGEM_IMPRESSAO' => 'FILA',
        ]);
        $this->api()->table('REQUISICOES_GERADOR_PLACA_CAMINHOS')->insert(['REQUISICAO_GERADOR_PLACAS' => $requisicao->REQUISICAO_GERADOR_PLACAS, 'CAMINHO' => $pdf]);
        $this->api()->table('REQUISICOES_GERADOR_PLACAS_PRODUTOS')->insert(['REQUISICAO_GERADOR_PLACAS' => $requisicao->REQUISICAO_GERADOR_PLACAS, 'PRODUTO' => 1001, 'ETIQUETA_PLACAS_RESULTADO_ID' => $idResultado]);
        $this->api()->table('GERADOR_LOTE_REQUISICOES')->insert(['LOTE_ID' => $lote->LOTE_ID, 'REQUISICAO_GERADOR_PLACAS' => $requisicao->REQUISICAO_GERADOR_PLACAS]);

        return $n;
    }

    public function test_reenviar_so_envio_incerto(): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        config(['gerador.modo' => 'producao', 'gerador.notificar_lojas' => true]);

        foreach ([NotificacaoStatus::ENVIADA, NotificacaoStatus::ERRO, NotificacaoStatus::MONTANDO, NotificacaoStatus::DESFEITA, NotificacaoStatus::SOMBRA] as $status) {
            $n = $this->notificacaoMontada($status);
            $this->artisan('gerador:reenviar', ['notificacao' => $n->NOTIFICACAO_ID, '--confirmar' => true])->assertExitCode(1);
            $this->assertSame($status, $n->fresh()->STATUS);
        }
        $this->artisan('gerador:reenviar', ['notificacao' => 999999, '--confirmar' => true])->assertExitCode(1);

        // ENVIO_INCERTO sem --confirmar: só mostra o que sairia
        $incerta = $this->notificacaoMontada(NotificacaoStatus::ENVIO_INCERTO);
        $this->artisan('gerador:reenviar', ['notificacao' => $incerta->NOTIFICACAO_ID])
            ->expectsOutputToContain('print-20261216-8-gondola-'.$incerta->NOTIFICACAO_ID.'.pdf')
            ->assertExitCode(1);
        $this->assertSame(NotificacaoStatus::ENVIO_INCERTO, $incerta->fresh()->STATUS);

        Http::assertNothingSent();
    }

    public function test_reenviar_dentro_de_transacao_nao_mexe_no_status(): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        config(['gerador.modo' => 'producao', 'gerador.notificar_lojas' => true]);
        $n = $this->notificacaoMontada(NotificacaoStatus::ENVIO_INCERTO);

        $this->api()->beginTransaction();
        try {
            $this->artisan('gerador:reenviar', ['notificacao' => $n->NOTIFICACAO_ID, '--confirmar' => true])->assertExitCode(1);
            $this->assertSame(NotificacaoStatus::ENVIO_INCERTO, $n->fresh()->STATUS);
        } finally {
            $this->api()->rollBack();
        }
        Http::assertNothingSent();
    }

    public function test_reenviar_em_sombra_nao_envia(): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        foreach ([['sombra', true], ['producao', false]] as [$modo, $notificar]) {
            config(['gerador.modo' => $modo, 'gerador.notificar_lojas' => $notificar]);
            $n = $this->notificacaoMontada(NotificacaoStatus::ENVIO_INCERTO);

            $this->artisan('gerador:reenviar', ['notificacao' => $n->NOTIFICACAO_ID, '--confirmar' => true]);

            $this->assertSame(NotificacaoStatus::SOMBRA, $n->fresh()->STATUS);
        }
        Http::assertNothingSent();
    }

    public function test_reenviar_em_producao_envia_uma_vez(): void
    {
        Http::fake(['*' => Http::response(['id' => 4242], 201)]);
        config(['gerador.modo' => 'producao', 'gerador.notificar_lojas' => true]);
        $n = $this->notificacaoMontada(NotificacaoStatus::ENVIO_INCERTO);

        $this->artisan('gerador:reenviar', ['notificacao' => $n->NOTIFICACAO_ID, '--confirmar' => true])->assertExitCode(0);
        // Segunda chamada: já ENVIADA, recusada
        $this->artisan('gerador:reenviar', ['notificacao' => $n->NOTIFICACAO_ID, '--confirmar' => true])->assertExitCode(1);

        Http::assertSentCount(1);
        $this->assertSame(NotificacaoStatus::ENVIADA, $n->fresh()->STATUS);
        $this->assertSame('4242', $n->fresh()->RESPOSTA);
    }

    // ---------------------------------------------------------------- status

    public function test_status_mostra_lotes_e_notificacoes(): void
    {
        Fabrica::lote(['LOJA' => 8, 'STATUS' => LoteStatus::PREPARADO, 'PUBLICADO_EM' => '2026-12-16 01:00:00']);
        Fabrica::lote(['LOJA' => 8, 'STATUS' => LoteStatus::ERRO, 'ERRO_MSG' => 'falha de teste', 'PUBLICADO_EM' => '2026-12-16 02:00:00']);
        Fabrica::lote(['LOJA' => 9, 'STATUS' => LoteStatus::PENDENTE, 'PUBLICADO_EM' => '2026-12-16 02:00:00']);
        Fabrica::lote(['LOJA' => 8, 'STATUS' => LoteStatus::PENDENTE, 'PUBLICADO_EM' => '2026-12-14 02:00:00']); // outro dia
        $this->notificacao(8, NotificacaoStatus::ENVIO_INCERTO, ['CRIADA_EM' => '2026-12-16 07:05:00']);
        $antes = $this->api()->table('GERADOR_LOTES')->orderBy('LOTE_ID')->get()->toArray();

        $this->artisan('gerador:status', ['--loja' => 8, '--data' => '2026-12-16'])
            ->expectsOutputToContain('PREPARADO')
            ->expectsOutputToContain('falha de teste')
            ->expectsOutputToContain('ENVIO_INCERTO')
            ->doesntExpectOutputToContain('PENDENTE')
            ->assertExitCode(0);

        $this->artisan('gerador:status', ['--data' => '16/12/2026'])->assertExitCode(1);
        $this->assertEquals($antes, $this->api()->table('GERADOR_LOTES')->orderBy('LOTE_ID')->get()->toArray());
    }

    // ---------------------------------------------------------------- agenda

    public function test_agenda_registrada(): void
    {
        $eventos = collect(app(Schedule::class)->events());
        $evento = fn (string $comando) => $eventos->first(fn ($e) => str_contains((string) $e->command, $comando));

        $despachar = $evento('gerador:despachar');
        $this->assertNotNull($despachar);
        $this->assertSame('* * * * *', $despachar->expression);
        $this->assertTrue($despachar->withoutOverlapping);

        $vigia = $evento('gerador:vigia');
        $this->assertNotNull($vigia);
        $this->assertSame('*/5 * * * *', $vigia->expression);

        $limpar = $evento('gerador:limpar-cache');
        $this->assertNotNull($limpar);
        $this->assertSame('0 3 * * *', $limpar->expression);
    }
}
