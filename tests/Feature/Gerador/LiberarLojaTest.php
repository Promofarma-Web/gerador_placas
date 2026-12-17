<?php

namespace Tests\Feature\Gerador;

use App\Dto\Payload;
use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\Modo;
use App\Enums\Gerador\NotificacaoStatus;
use App\Enums\Gerador\NotificacaoTipo;
use App\Events\PaperGenerated;
use App\Events\StorePapersGenerated;
use App\Gerador\Envio\EnvioNotificacaoIntranet;
use App\Gerador\Envio\RegistroRequisicao;
use App\Gerador\MontadorLoja;
use App\Gerador\Reserva\ReservaLotes;
use App\Jobs\LiberarLoja;
use App\Jobs\PrepararLote;
use App\Models\Gerador\GeradorGondolaVigente;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use App\Models\RequestGeneratorImage;
use App\Services\Generetor\BatchLabelGenerator;
use App\Services\Notification\NotificationRejectedException;
use App\Services\RequestLogger\RequestLogger;
use App\Services\TemplatePlacas\GenerateImage;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BancoGerador;
use Tests\Support\Fabrica;
use Tests\TestCase;

class LiberarLojaTest extends TestCase
{
    use BancoGerador;

    private const URL_TEMPLATES = 'http://templates.test';

    private const URL_NOTIFICACAO = 'http://notificacao.test/api/v1';

    private string $publico;

    private string $sombra;

    private string $raiz;

    protected function setUp(): void
    {
        parent::setUp();
        // Pastas novas por teste (nunca as do projeto); ficam no disco, não são apagadas.
        $base = is_dir('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $raiz = $this->raiz = $base.'/liberar-loja-'.bin2hex(random_bytes(6));
        $this->publico = $raiz.'/public';
        $this->sombra = $raiz.'/sombra';
        mkdir($this->publico.'/img', 0777, true);
        $this->app->usePublicPath($this->publico);

        config([
            'gerador.modo' => 'producao',
            'gerador.notificar_lojas' => true,
            'gerador.cache_dir' => $raiz.'/cache',
            'gerador.sombra_dir' => $this->sombra,
            'gerador.montando_dir' => $raiz.'/montando',
            'gerador.log_impressoes' => 'compacto',
            'services.template_placas.url' => self::URL_TEMPLATES,
            'services.notification.url' => self::URL_NOTIFICACAO,
        ]);
        $this->usarBancoGerador();
        $this->travelTo(CarbonImmutable::parse('2026-12-16 07:15:00'));
    }

    private function imagem(): array
    {
        return [
            'status' => 'success',
            'image' => 'data:image/jpeg;base64,'.base64_encode(file_get_contents(base_path('tests/fixtures/etiqueta.jpg'))),
        ];
    }

    /** API de templates e serviço de notificação falsos; $notificacao é a resposta (ou sequência) do serviço */
    private function fakeHttp(mixed $notificacao = null): void
    {
        Http::fake([
            'templates.test/*' => Http::response($this->imagem()),
            'notificacao.test/*' => $notificacao ?? Http::response(['id' => 777], 201),
        ]);
    }

    private function cicloDasSete(): void
    {
        Fabrica::ciclo('2026-12-16 07:00:00', '2026-12-16 07:10:00');
    }

    /** Lote PREPARADO da loja 8 com uma linha (gôndola, por padrão) */
    private function lote(string $publicado, array $linha = [], array $lote = []): GeradorLote
    {
        $l = Fabrica::lote([
            'STATUS' => LoteStatus::PREPARADO,
            'MODO' => Modo::atual(),
            'PUBLICADO_EM' => $publicado,
            'PREPARADO_EM' => $publicado,
            'LIBERAR_A_PARTIR' => substr($publicado, 0, 10),
            ...$lote,
        ]);
        $this->linha($l, $linha);

        return $l;
    }

    private function linha(GeradorLote $lote, array $campos = []): int
    {
        return Fabrica::resultado([
            'IMPRESSAO_ETIQUETA_PLACA' => $lote->LOTE_ERP,
            'COR_PLANO_FUNDO' => 'FFFFFF',
            'TIPO_FOLHA' => 'A4',
            ...$campos,
        ]);
    }

    private function rodar(int $loja = 8): void
    {
        app()->call([new LiberarLoja($loja), 'handle']);
    }

    private function envios(): array
    {
        return Http::recorded(fn (Request $r) => str_starts_with($r->url(), self::URL_NOTIFICACAO))->values()->all();
    }

    private function api()
    {
        return DB::connection('sqlsrv_secondary');
    }

    public function test_manha_gera_uma_notificacao_com_gondola_consolidada(): void
    {
        $this->fakeHttp();
        $this->cicloDasSete();
        $a = $this->lote('2026-12-15 23:00:00', ['PRECO_VENDA' => 9.90]);
        $b = $this->lote('2026-12-16 01:00:00', ['PRECO_VENDA' => 10.90]);
        $c = $this->lote('2026-12-16 03:00:00', ['PRECO_VENDA' => 11.90]);
        $maisRecente = (int) DB::connection('sqlsrv')->table('ETIQUETA_PLACAS_RESULTADO')->max('ID');

        $this->rodar();

        $n = GeradorNotificacao::query()->sole();
        $this->assertSame(NotificacaoStatus::ENVIADA, $n->STATUS);
        $this->assertSame(NotificacaoTipo::MANHA, $n->TIPO);
        $this->assertCount(1, $this->envios());

        $produtos = $this->api()->table('REQUISICOES_GERADOR_PLACAS_PRODUTOS')->get();
        $this->assertCount(1, $produtos);
        $this->assertSame($maisRecente, (int) $produtos[0]->ETIQUETA_PLACAS_RESULTADO_ID);

        $this->assertSame(LoteStatus::SUBSTITUIDO, $a->fresh()->STATUS);
        $this->assertSame(LoteStatus::SUBSTITUIDO, $b->fresh()->STATUS);
        $this->assertSame(LoteStatus::LIBERADO, $c->fresh()->STATUS);
        foreach ([$a, $b, $c] as $lote) {
            $this->assertSame($n->NOTIFICACAO_ID, (int) $lote->fresh()->NOTIFICACAO_ID);
        }

        $vigente = GeradorGondolaVigente::query()->sole();
        $this->assertEqualsWithDelta(11.90, (float) $vigente->PRECO_VENDA, 0.001);
    }

    public function test_requisicao_compativel_com_pricehub(): void
    {
        $this->fakeHttp();
        $this->cicloDasSete();
        $lote = $this->lote('2026-12-15 23:00:00');
        $idResultado = (int) DB::connection('sqlsrv')->table('ETIQUETA_PLACAS_RESULTADO')->max('ID');

        $this->rodar();

        $requisicao = RequestGeneratorImage::query()->sole();
        $this->assertSame('FILA', $requisicao->ORIGEM_IMPRESSAO);
        $this->assertSame(8, (int) $requisicao->LOJA);
        $this->assertNotNull($requisicao->PATH_PDF);

        $produto = $this->api()->table('REQUISICOES_GERADOR_PLACAS_PRODUTOS')->sole();
        $this->assertSame($idResultado, (int) $produto->ETIQUETA_PLACAS_RESULTADO_ID);
        $this->assertSame((int) $requisicao->REQUISICAO_GERADOR_PLACAS, (int) $produto->REQUISICAO_GERADOR_PLACAS);

        $caminho = $this->api()->table('REQUISICOES_GERADOR_PLACA_CAMINHOS')->sole();
        $this->assertMatchesRegularExpression('/\Aprint-[0-9A-Za-z_-]+\.pdf\Z/', $caminho->CAMINHO);
        $this->assertFileExists($this->publico.'/img/'.$caminho->CAMINHO);

        $ligacao = $this->api()->table('GERADOR_LOTE_REQUISICOES')->sole();
        $this->assertSame($lote->LOTE_ID, (int) $ligacao->LOTE_ID);
        $this->assertSame((int) $requisicao->REQUISICAO_GERADOR_PLACAS, (int) $ligacao->REQUISICAO_GERADOR_PLACAS);

        // O conteúdo da notificação leva o link do PDF gerado
        $this->assertStringContainsString($caminho->CAMINHO, $this->envios()[0][0]['content']);
    }

    public function test_duas_execucoes_concorrentes_uma_notificacao(): void
    {
        $this->fakeHttp();
        $this->cicloDasSete();
        $this->lote('2026-12-15 23:00:00');
        $agora = CarbonImmutable::now();

        $primeira = app(ReservaLotes::class)->reservar(8, $agora);
        $segunda = app(ReservaLotes::class)->reservar(8, $agora);

        $this->assertInstanceOf(GeradorNotificacao::class, $primeira);
        $this->assertNull($segunda);
        $this->assertSame(1, GeradorNotificacao::query()->count());
        $this->assertSame(NotificacaoStatus::MONTANDO, $primeira->STATUS);
        $this->assertSame(Modo::PRODUCAO, $primeira->MODO);
    }

    public function test_reserva_que_perde_a_corrida_nao_deixa_notificacao(): void
    {
        $this->fakeHttp();
        $this->cicloDasSete();
        $lote = $this->lote('2026-12-15 23:00:00');
        // Outro worker reserva o lote entre a leitura dos candidatos e o UPDATE (fora da nossa transação)
        $uma = false;
        GeradorLote::retrieved(function () use ($lote, &$uma) {
            if (! $uma) {
                $uma = true;
                GeradorLote::query()->whereKey($lote->LOTE_ID)->update(['NOTIFICACAO_ID' => 999]);
            }
        });

        $this->assertNull(app(ReservaLotes::class)->reservar(8, CarbonImmutable::now()));
        $this->assertSame(0, GeradorNotificacao::query()->count());
        $this->assertSame(999, (int) $lote->fresh()->NOTIFICACAO_ID);
    }

    public function test_lote_que_chega_durante_a_montagem_fica_para_a_proxima(): void
    {
        $this->cicloDasSete();
        $this->lote('2026-12-15 23:00:00');
        $novo = null;
        Http::fake(function (Request $r) use (&$novo) {
            if (str_starts_with($r->url(), self::URL_TEMPLATES)) {
                // Chega um lote novo, já PREPARADO, enquanto a loja está sendo montada
                $novo ??= $this->lote('2026-12-16 07:16:00', ['PRODUTO' => 2002]);

                return Http::response($this->imagem());
            }

            return Http::response(['id' => 1], 201);
        });

        $this->travelTo(CarbonImmutable::parse('2026-12-16 07:20:00'));
        $this->rodar();

        $this->assertNotNull($novo);
        $novo->refresh();
        $this->assertSame(LoteStatus::PREPARADO, $novo->STATUS);
        $this->assertNull($novo->NOTIFICACAO_ID);
        $this->assertSame(1, GeradorNotificacao::query()->count());

        // A próxima liberação leva o lote novo, como AVULSA
        $this->rodar();

        $this->assertSame(LoteStatus::LIBERADO, $novo->fresh()->STATUS);
        $segunda = GeradorNotificacao::query()->orderByDesc('NOTIFICACAO_ID')->first();
        $this->assertSame((int) $segunda->NOTIFICACAO_ID, (int) $novo->fresh()->NOTIFICACAO_ID);
        $this->assertSame(NotificacaoTipo::AVULSA, $segunda->TIPO);
        $this->assertCount(2, $this->envios());
    }

    /** Requisição de ontem, ainda não baixada: é o que entra como "pendente de download" */
    private function pendenteDeOntem(): void
    {
        $id = Fabrica::resultado(['PRODUTO' => 3003, 'COR_PLANO_FUNDO' => 'FFFFFF', 'TIPO_FOLHA' => 'A4']);
        $r = RequestGeneratorImage::create([
            'TEMPLATE_ID' => 95,
            'LOJA' => 8,
            'DATA_REQUISICAO' => '2026-12-15',
            'PATH_PDF' => 'print-ontem-pendente.pdf',
            'ORIGEM_IMPRESSAO' => 'FILA',
        ]);
        $this->api()->table('REQUISICOES_GERADOR_PLACA_CAMINHOS')->insert(['REQUISICAO_GERADOR_PLACAS' => $r->REQUISICAO_GERADOR_PLACAS, 'CAMINHO' => 'print-ontem-pendente.pdf']);
        $this->api()->table('REQUISICOES_GERADOR_PLACAS_PRODUTOS')->insert(['REQUISICAO_GERADOR_PLACAS' => $r->REQUISICAO_GERADOR_PLACAS, 'PRODUTO' => 3003, 'ETIQUETA_PLACAS_RESULTADO_ID' => $id]);
    }

    public function test_avulsa_nao_leva_pendentes(): void
    {
        $this->fakeHttp();
        $this->pendenteDeOntem();
        $this->travelTo(CarbonImmutable::parse('2026-12-16 10:30:00'));
        $this->lote('2026-12-16 10:00:00');

        $this->rodar();

        $this->assertSame(NotificacaoTipo::AVULSA, GeradorNotificacao::query()->sole()->TIPO);
        $this->assertCount(1, $this->envios());
        $this->assertStringNotContainsString('print-ontem-pendente.pdf', $this->envios()[0][0]['content']);
    }

    public function test_manha_leva_pendentes(): void
    {
        $this->fakeHttp();
        $this->pendenteDeOntem();
        $this->cicloDasSete();
        $this->lote('2026-12-15 23:00:00');

        $this->rodar();

        $this->assertSame(NotificacaoTipo::MANHA, GeradorNotificacao::query()->sole()->TIPO);
        $this->assertStringContainsString('print-ontem-pendente.pdf', $this->envios()[0][0]['content']);
    }

    public function test_modo_sombra_nao_grava_requisicoes_nem_notifica(): void
    {
        config(['gerador.modo' => 'sombra', 'gerador.notificar_lojas' => true]);
        $this->fakeHttp();
        $this->cicloDasSete();
        $lote = $this->lote('2026-12-15 23:00:00');
        $this->assertSame(Modo::SOMBRA, $lote->MODO);

        $this->rodar();

        $n = GeradorNotificacao::query()->sole();
        $this->assertSame(NotificacaoStatus::SOMBRA, $n->STATUS);
        $this->assertSame(Modo::SOMBRA, $n->MODO);
        $this->assertSame([], $this->envios());
        $this->assertSame(0, RequestGeneratorImage::query()->count());
        $this->assertSame(0, $this->api()->table('REQUISICOES_GERADOR_PLACAS_PRODUTOS')->count());
        $this->assertSame(0, $this->api()->table('REQUISICOES_GERADOR_PLACA_CAMINHOS')->count());
        $this->assertSame(0, $this->api()->table('GERADOR_LOTE_REQUISICOES')->count());
        $this->assertSame(0, $this->api()->table('LOG_IMPRESSOES_PLACAS')->count());
        $this->assertSame(0, GeradorGondolaVigente::query()->count());
        $this->assertCount(1, glob($this->sombra.'/img/print-*.pdf'));
        $this->assertSame([], glob($this->publico.'/img/*.pdf'), 'PDF da sombra não pode ir para public/img');
        $this->assertSame($this->publico, public_path(), 'A pasta pública volta ao normal depois da sombra');
        $lote->refresh();
        $this->assertSame(LoteStatus::LIBERADO, $lote->STATUS, 'Lote da sombra não fica PREPARADO para sempre');
        $this->assertNotNull($lote->LIBERADO_EM);
    }

    /**
     * Comportamento (complementa o SemEnvioTest, que só lê o fonte): montar, gravar e enviar uma notificação
     * SOMBRA, espionando todo comando no banco, as chamadas HTTP e os eventos antigos de PDF gerado.
     */
    public function test_sombra_montada_e_enviada_nao_insere_requisicao_nem_envia(): void
    {
        config(['gerador.modo' => 'sombra', 'gerador.notificar_lojas' => true]);
        $this->fakeHttp();
        Event::fake([PaperGenerated::class, StorePapersGenerated::class]);
        $this->cicloDasSete();
        $this->lote('2026-12-15 23:00:00');
        $n = app(ReservaLotes::class)->reservar(8, CarbonImmutable::now());
        $this->assertSame(Modo::SOMBRA, $n->MODO);

        $escritas = [];
        DB::listen(function ($q) use (&$escritas) {
            if (preg_match('/^\s*(insert|update|delete|merge)\b.*\b(REQUISICOES_\w*|GERADOR_LOTE_REQUISICOES|LOG_IMPRESSOES_PLACAS|GERADOR_GONDOLA_VIGENTE)\b/is', $q->sql, $m) === 1) {
                $escritas[] = $m[2];
            }
        });

        $montagem = app(MontadorLoja::class)->montar($n);
        $this->assertCount(1, $montagem->registros);
        $this->assertNull($montagem->registros[0]->requisicao);
        app(EnvioNotificacaoIntranet::class)->enviar($n->fresh(), $montagem->registros, true);

        $this->assertSame([], $escritas, 'A sombra não pode escrever em REQUISICOES_* nem nas tabelas que dependem delas');
        $this->assertSame([], $this->envios(), 'Nada pode ir para o serviço de notificação');
        Event::assertNotDispatched(PaperGenerated::class);
        Event::assertNotDispatched(StorePapersGenerated::class);
        $this->assertSame(NotificacaoStatus::SOMBRA, $n->fresh()->STATUS);
    }

    public function test_lote_de_producao_nao_entra_na_sombra(): void
    {
        config(['gerador.modo' => 'sombra']);
        $this->fakeHttp();
        $lote = $this->lote('2026-12-16 06:00:00', lote: ['MODO' => Modo::PRODUCAO, 'PUBLICADO_EM' => '2026-12-15 10:00:00']);

        $this->rodar();

        $this->assertSame(0, GeradorNotificacao::query()->count());
        $this->assertNull($lote->fresh()->NOTIFICACAO_ID);
    }

    public function test_nenhum_evento_legado_e_no_maximo_um_envio(): void
    {
        foreach ([['sombra', true, 0], ['producao', true, 1]] as [$modo, $notificar, $esperado]) {
            $this->usarBancoGerador();
            Event::fake([PaperGenerated::class, StorePapersGenerated::class]);
            config(['gerador.modo' => $modo, 'gerador.notificar_lojas' => $notificar]);
            $this->fakeHttp();
            $this->cicloDasSete();
            $this->lote('2026-12-15 23:00:00');
            $this->lote('2026-12-15 23:30:00', ['PRODUTO' => 2002, 'ID_TEMPLATE' => 91]);

            $this->rodar();
            $this->rodar(); // uma segunda execução não envia de novo

            Event::assertNotDispatched(PaperGenerated::class);
            Event::assertNotDispatched(StorePapersGenerated::class);
            $this->assertCount($esperado, $this->envios(), "modo={$modo}");
        }
    }

    public function test_consultas_nao_crescem_com_requisicoes(): void
    {
        $this->fakeHttp();
        $consultas = 0;
        DB::listen(function ($q) use (&$consultas) {
            if (str_starts_with(strtolower(ltrim($q->sql)), 'select')) {
                $consultas++;
            }
        });

        $medir = function (array $templates) use (&$consultas): int {
            $this->usarBancoGerador();
            $this->cicloDasSete();
            foreach ($templates as $i => $template) {
                $this->lote('2026-12-15 23:00:00', ['PRODUTO' => 5000 + $i, 'ID_TEMPLATE' => $template]);
            }
            $consultas = 0;
            $this->rodar();
            $this->assertSame(count($templates), RequestGeneratorImage::query()->count());

            return $consultas;
        };

        $duas = $medir([95, 91]);
        $seis = $medir([95, 91, 92, 93, 94, 96]);

        $this->assertSame($duas, $seis, 'O número de consultas não pode crescer com as requisições.');
    }

    public function test_log_compacto(): void
    {
        $this->fakeHttp();
        $this->cicloDasSete();
        $this->lote('2026-12-15 23:00:00');
        $this->lote('2026-12-15 23:00:00', ['PRODUTO' => 2002, 'ID_TEMPLATE' => 91]);

        $this->rodar();

        $logs = $this->api()->table('LOG_IMPRESSOES_PLACAS')->get();
        $this->assertCount(2, $logs);
        $requisicoes = RequestGeneratorImage::query()->pluck('REQUISICAO_GERADOR_PLACAS')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $logadas = [];
        foreach ($logs as $log) {
            $this->assertStringNotContainsString("\n", $log->COMANDO_EXECUTADO);
            $dados = json_decode($log->COMANDO_EXECUTADO, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(8, $dados['loja']);
            $this->assertArrayHasKey('template', $dados);
            $this->assertArrayHasKey('tipo', $dados);
            $this->assertSame(1, $dados['quantidade']);
            $this->assertCount(1, $dados['ids']);
            $logadas[] = $dados['requisicao'];
            $this->assertSame('16-12-2026', $log->DATA_EXECUCAO);
        }
        sort($logadas);
        $this->assertSame($requisicoes, $logadas);
    }

    public function test_log_desligado_nao_grava(): void
    {
        config(['gerador.log_impressoes' => 'desligado']);
        $this->fakeHttp();
        $this->cicloDasSete();
        $this->lote('2026-12-15 23:00:00');

        $this->rodar();

        $this->assertSame(1, RequestGeneratorImage::query()->count());
        $this->assertSame(0, $this->api()->table('LOG_IMPRESSOES_PLACAS')->count());
    }

    public function test_request_logger_transacao_na_conexao_certa(): void
    {
        // Falha forçada no insert dos produtos: a tabela some do SQLite em memória deste teste
        Schema::connection('sqlsrv_secondary')->rename('REQUISICOES_GERADOR_PLACAS_PRODUTOS', 'PRODUTOS_FORA');
        $payload = Payload::fromArray([
            'template_id' => 95,
            'store' => 8,
            'impression_date' => '16/12/2026',
            'type' => 3,
            'payload' => [['product' => 1, 'family' => 1, 'quantity' => 1, 'description' => 'X', 'ean' => '1', 'nameplate_label_printing' => 10]],
        ]);

        try {
            app(RequestLogger::class)->handle($payload);
            $this->fail('O insert dos produtos devia falhar.');
        } catch (QueryException) {
        }

        $this->assertSame(0, RequestGeneratorImage::query()->count());
    }

    public function test_falha_antes_do_envio_desfaz_a_reserva(): void
    {
        $foraDoAr = true;
        Http::fake(function (Request $r) use (&$foraDoAr) {
            if (str_starts_with($r->url(), self::URL_TEMPLATES)) {
                return $foraDoAr ? Http::response('fora do ar', 500) : Http::response($this->imagem());
            }

            return Http::response(['id' => 1], 201);
        });
        $this->cicloDasSete();
        $lote = $this->lote('2026-12-15 23:00:00');

        try {
            $this->rodar();
            $this->fail('A falha da montagem precisa subir para o retry do job.');
        } catch (\RuntimeException) {
        }

        $lote->refresh();
        $this->assertSame(LoteStatus::PREPARADO, $lote->STATUS);
        $this->assertNull($lote->NOTIFICACAO_ID);
        $n = GeradorNotificacao::query()->sole();
        $this->assertSame(NotificacaoStatus::DESFEITA, $n->STATUS);
        $this->assertNotEmpty($n->ERRO_MSG);
        $this->assertSame([], $this->envios());
        $this->assertSame(0, RequestGeneratorImage::query()->count());

        // A tentativa seguinte monta de novo e envia
        $foraDoAr = false;
        $this->rodar();
        $this->assertSame(LoteStatus::LIBERADO, $lote->fresh()->STATUS);
        $this->assertCount(1, $this->envios());
    }

    public function test_falha_no_meio_da_gravacao_nao_deixa_requisicao_orfa(): void
    {
        $this->fakeHttp();
        $this->cicloDasSete();
        $lote = $this->lote('2026-12-15 23:00:00');
        $this->lote('2026-12-15 23:00:00', ['PRODUTO' => 2002, 'ID_TEMPLATE' => 91]);
        // O log M3 é a última escrita da montagem: sem a tabela, a montagem falha depois das requisições
        Schema::connection('sqlsrv_secondary')->rename('LOG_IMPRESSOES_PLACAS', 'LOG_FORA');

        try {
            $this->rodar();
            $this->fail('A montagem devia falhar.');
        } catch (QueryException) {
        }

        $this->assertSame(0, RequestGeneratorImage::query()->count());
        $this->assertSame(0, $this->api()->table('REQUISICOES_GERADOR_PLACA_CAMINHOS')->count());
        $this->assertSame(0, $this->api()->table('GERADOR_LOTE_REQUISICOES')->count());
        $this->assertNull($lote->fresh()->NOTIFICACAO_ID);
        $this->assertSame(LoteStatus::PREPARADO, $lote->fresh()->STATUS);
        $this->assertSame([], $this->envios());
    }

    /**
     * Espião do BatchLabelGenerator: registra, a cada geração de PDF, o nível de transação das duas
     * conexões. Com RCSI desligado no promofarma_api, uma transação aberta durante a geração seguraria
     * os leitores de REQUISICOES_* (/download, PdfByStoreQuery, passo do job do ERP) pelo tempo todo.
     *
     * @return \ArrayObject<int, array{api: int, erp: int, isSend: bool}>
     */
    private function espiarGerador(): \ArrayObject
    {
        $chamadas = new \ArrayObject;
        $original = app(BatchLabelGenerator::class);
        $this->app->instance(BatchLabelGenerator::class, new class($original->image, $chamadas) extends BatchLabelGenerator
        {
            public function __construct(GenerateImage $image, private \ArrayObject $chamadas)
            {
                parent::__construct($image);
            }

            public function handle(RequestGeneratorImage $logger, Payload $payload, bool $isSend = false, ?int $perPaper = null, bool $notify = true): array
            {
                $this->chamadas[] = [
                    'api' => DB::connection('sqlsrv_secondary')->transactionLevel(),
                    'erp' => DB::connection('sqlsrv')->transactionLevel(),
                    'isSend' => $isSend,
                ];

                return parent::handle($logger, $payload, $isSend, $perPaper, $notify);
            }
        });

        return $chamadas;
    }

    public function test_pdf_e_gerado_fora_de_transacao_e_o_link_aponta_para_o_arquivo_final(): void
    {
        $this->fakeHttp();
        $this->cicloDasSete();
        $this->lote('2026-12-15 23:00:00');
        $this->lote('2026-12-15 23:00:00', ['PRODUTO' => 2002, 'ID_TEMPLATE' => 91]);
        $chamadas = $this->espiarGerador();

        $this->rodar();

        $this->assertCount(2, $chamadas);
        foreach ($chamadas as $c) {
            $this->assertSame(0, $c['api'], 'PDF gerado com transação aberta no promofarma_api');
            $this->assertSame(0, $c['erp'], 'PDF gerado com transação aberta no ERP');
            $this->assertFalse($c['isSend']);
        }

        // Nome que a loja recebe: o mesmo de sempre, com o número da requisição gravada
        $requisicoes = RequestGeneratorImage::query()->orderBy('REQUISICAO_GERADOR_PLACAS')->get();
        $this->assertCount(2, $requisicoes);
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]); // só para a rota web do /download
        foreach ($requisicoes as $r) {
            $caminho = $this->api()->table('REQUISICOES_GERADOR_PLACA_CAMINHOS')->where('REQUISICAO_GERADOR_PLACAS', $r->REQUISICAO_GERADOR_PLACAS)->sole()->CAMINHO;
            $this->assertMatchesRegularExpression('/\Aprint-16-12-2026-8-[a-z_]+-'.$r->REQUISICAO_GERADOR_PLACAS.'_\d{14}\.pdf\z/', $caminho);
            $this->assertFileExists($this->publico.'/img/'.$caminho);
            $this->assertSame(public_path('img/'.$caminho), $r->PATH_PDF);
            $this->assertStringContainsString($caminho, $this->envios()[0][0]['content']);
            $this->get('/download/'.$caminho)->assertOk();
        }
        $this->assertCount(2, glob($this->publico.'/img/*.pdf'), 'Nenhum PDF provisório em public/img');
    }

    public function test_falha_depois_da_geracao_nao_grava_requisicao_e_o_retry_grava_uma_vez(): void
    {
        $this->fakeHttp();
        $this->cicloDasSete();
        $lote = $this->lote('2026-12-15 23:00:00');
        $chamadas = $this->espiarGerador();
        // O log M3 é gravado dentro da transação, depois das requisições: sem a tabela, a gravação falha
        Schema::connection('sqlsrv_secondary')->rename('LOG_IMPRESSOES_PLACAS', 'LOG_FORA');

        try {
            $this->rodar();
            $this->fail('A gravação devia falhar.');
        } catch (QueryException) {
        }

        $this->assertCount(1, $chamadas, 'O PDF foi gerado antes da falha');
        $this->assertSame(0, $chamadas[0]['api']);
        $this->assertSame(0, RequestGeneratorImage::query()->count());
        $this->assertSame(0, $this->api()->table('REQUISICOES_GERADOR_PLACAS_PRODUTOS')->count());
        $this->assertSame(0, $this->api()->table('REQUISICOES_GERADOR_PLACA_CAMINHOS')->count());
        $this->assertSame(0, $this->api()->table('GERADOR_LOTE_REQUISICOES')->count());
        $this->assertSame([], glob($this->publico.'/img/*.pdf'), 'PDF de requisição desfeita não fica em public/img');
        $this->assertSame([], $this->envios());

        // Redelivery: grava uma vez só e envia o arquivo que existe
        Schema::connection('sqlsrv_secondary')->rename('LOG_FORA', 'LOG_IMPRESSOES_PLACAS');
        $this->rodar();

        $this->assertSame(1, RequestGeneratorImage::query()->count());
        $caminho = $this->api()->table('REQUISICOES_GERADOR_PLACA_CAMINHOS')->sole()->CAMINHO;
        $this->assertFileExists($this->publico.'/img/'.$caminho);
        $this->assertSame(1, $this->api()->table('GERADOR_LOTE_REQUISICOES')->count());
        $this->assertCount(1, $this->envios());
        $this->assertStringContainsString($caminho, $this->envios()[0][0]['content']);
        $this->assertSame(LoteStatus::LIBERADO, $lote->fresh()->STATUS);
    }

    public function test_erro_4xx_reenvia_sem_remontar(): void
    {
        $this->fakeHttp(Http::sequence()->push(['erro' => 'recusada'], 422)->push(['id' => 9], 201));
        $this->cicloDasSete();
        $lote = $this->lote('2026-12-15 23:00:00');

        try {
            $this->rodar();
            $this->fail('A resposta 4xx precisa subir para o retry do job.');
        } catch (NotificationRejectedException) {
        }

        $n = GeradorNotificacao::query()->sole();
        $this->assertSame(NotificacaoStatus::ERRO, $n->STATUS);
        $this->assertSame((int) $n->NOTIFICACAO_ID, (int) $lote->fresh()->NOTIFICACAO_ID);
        $pdfs = glob($this->publico.'/img/*.pdf');
        $this->assertCount(1, $pdfs);

        // Retry do job: só reenvia a mesma notificação
        $this->travelTo(CarbonImmutable::parse('2026-12-16 07:17:00'));
        $this->rodar();

        $this->assertCount(2, $this->envios());
        $this->assertSame(1, GeradorNotificacao::query()->count());
        $this->assertSame(NotificacaoStatus::ENVIADA, $n->fresh()->STATUS);
        $this->assertSame($pdfs, glob($this->publico.'/img/*.pdf'));
        $this->assertSame(1, RequestGeneratorImage::query()->count());
        $this->assertSame(LoteStatus::LIBERADO, $lote->fresh()->STATUS);
        $this->assertSame($this->envios()[0][0]['content'], $this->envios()[1][0]['content']);
    }

    public function test_erro_5xx_fica_incerto_e_a_retomada_nao_reenvia(): void
    {
        $this->fakeHttp(Http::sequence()->push(['erro' => 'gateway'], 502)->push(['id' => 9], 201));
        $this->cicloDasSete();
        $lote = $this->lote('2026-12-15 23:00:00');

        $this->rodar(); // não relança: nada de retry automático

        $n = GeradorNotificacao::query()->sole();
        $this->assertSame(NotificacaoStatus::ENVIO_INCERTO, $n->STATUS);

        // Próxima execução (despachante/retry) com o serviço de volta: não reenvia
        $this->travelTo(CarbonImmutable::parse('2026-12-16 07:30:00'));
        $this->rodar();

        $this->assertCount(1, $this->envios());
        $this->assertSame(NotificacaoStatus::ENVIO_INCERTO, $n->fresh()->STATUS);
        $this->assertSame(LoteStatus::PREPARADO, $lote->fresh()->STATUS);
        $this->assertSame(1, RequestGeneratorImage::query()->count());
    }

    public function test_erro_com_tentativas_esgotadas_nao_reenvia(): void
    {
        config(['gerador.tentativas_max' => 1]);
        $this->fakeHttp(Http::sequence()->push(['erro' => 'recusada'], 400)->push(['id' => 9], 201));
        $this->cicloDasSete();
        $this->lote('2026-12-15 23:00:00');

        try {
            $this->rodar();
        } catch (NotificationRejectedException) {
        }
        $this->rodar();

        $this->assertCount(1, $this->envios());
        $this->assertSame(NotificacaoStatus::ERRO, GeradorNotificacao::query()->sole()->STATUS);
    }

    public function test_montando_interrompida_sem_registros_desfaz_e_monta_de_novo(): void
    {
        $this->fakeHttp();
        $this->cicloDasSete();
        $lote = $this->lote('2026-12-15 23:00:00');
        // Worker morto depois da reserva e antes de gravar as requisições
        $antiga = app(ReservaLotes::class)->reservar(8, CarbonImmutable::now());
        $this->travelTo(CarbonImmutable::parse('2026-12-16 07:28:00')); // 13 min depois: passou de job_timeout + 120 s

        $this->rodar();

        $antiga->refresh();
        $this->assertSame(NotificacaoStatus::DESFEITA, $antiga->STATUS);
        $nova = GeradorNotificacao::query()->orderByDesc('NOTIFICACAO_ID')->first();
        $this->assertNotSame($antiga->NOTIFICACAO_ID, $nova->NOTIFICACAO_ID);
        $this->assertSame(NotificacaoStatus::ENVIADA, $nova->STATUS);
        $this->assertSame((int) $nova->NOTIFICACAO_ID, (int) $lote->fresh()->NOTIFICACAO_ID);
        $this->assertCount(1, $this->envios());
    }

    public function test_montando_com_registros_gravados_so_envia(): void
    {
        $this->fakeHttp();
        $this->cicloDasSete();
        $lote = $this->lote('2026-12-15 23:00:00');
        // Worker morto depois de gravar as requisições e antes do envio
        $montador = app(MontadorLoja::class);
        $n = app(ReservaLotes::class)->reservar(8, CarbonImmutable::now());
        $montador->montar($n);
        $this->travelTo(CarbonImmutable::parse('2026-12-16 07:28:00'));

        $this->rodar();

        $this->assertSame(1, GeradorNotificacao::query()->count());
        $this->assertSame(NotificacaoStatus::ENVIADA, $n->fresh()->STATUS);
        $this->assertSame(1, RequestGeneratorImage::query()->count());
        $this->assertSame(LoteStatus::LIBERADO, $lote->fresh()->STATUS);
        $this->assertCount(1, $this->envios());
    }

    public function test_tudo_substituido_vira_vazia_sem_envio(): void
    {
        $this->fakeHttp();
        $this->cicloDasSete();
        GeradorGondolaVigente::query()->insert(['LOJA' => 8, 'PRODUTO' => 1001, 'ID_TEMPLATE' => 95, 'PRECO_VENDA' => 9.90, 'NOTIFICACAO_ID' => 1]);
        $lote = $this->lote('2026-12-15 23:00:00', ['PRECO_VENDA' => 9.90]);
        $semLinhas = Fabrica::lote(['STATUS' => LoteStatus::PREPARADO, 'PUBLICADO_EM' => '2026-12-15 23:00:00', 'LIBERAR_A_PARTIR' => '2026-12-15']);

        $this->rodar();

        $this->assertSame(NotificacaoStatus::VAZIA, GeradorNotificacao::query()->sole()->STATUS);
        $this->assertSame(LoteStatus::SUBSTITUIDO, $lote->fresh()->STATUS);
        $this->assertSame(LoteStatus::SEM_ITENS, $semLinhas->fresh()->STATUS);
        $this->assertSame([], $this->envios());
        $this->assertSame(0, RequestGeneratorImage::query()->count());
    }

    public function test_lote_da_noite_espera_o_ciclo_apos_h(): void
    {
        $this->fakeHttp();
        $this->travelTo(CarbonImmutable::parse('2026-12-16 07:05:00'));
        $lote = $this->lote('2026-12-15 23:00:00');
        Fabrica::ciclo('2026-12-16 06:50:00', '2026-12-16 07:01:00'); // começou antes de H: não conta

        $this->rodar();
        $this->assertSame(0, GeradorNotificacao::query()->count());

        Fabrica::ciclo('2026-12-16 07:00:00', '2026-12-16 07:08:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-16 07:09:00'));
        $this->rodar();

        $this->assertSame(LoteStatus::LIBERADO, $lote->fresh()->STATUS);
    }

    public function test_hora_da_loja_respeitada(): void
    {
        $this->fakeHttp();
        Fabrica::loja(8, '09:00');
        $this->cicloDasSete();
        $lote = $this->lote('2026-12-15 23:00:00');

        $this->rodar();

        $this->assertNull($lote->fresh()->NOTIFICACAO_ID, 'Com H = 09:00, o ciclo das 07:00 não libera');
    }

    public function test_hora_invalida_usa_o_padrao_e_loga(): void
    {
        $this->fakeHttp();
        Log::spy();
        Fabrica::loja(8, '23:00');
        $this->cicloDasSete();
        $lote = $this->lote('2026-12-15 23:00:00');

        $this->rodar();

        Log::shouldHaveReceived('error')->withArgs(fn ($msg, $ctx = []) => $msg === 'gerador.loja.hora_invalida' && $ctx['loja'] === 8)->once();
        $this->assertSame(LoteStatus::LIBERADO, $lote->fresh()->STATUS);
    }

    public function test_promocao_futura_espera_o_dia(): void
    {
        $this->fakeHttp();
        $this->cicloDasSete();
        $lote = $this->lote('2026-12-15 23:00:00', lote: ['LIBERAR_A_PARTIR' => '2026-12-18']);

        $this->rodar();

        $this->assertNull($lote->fresh()->NOTIFICACAO_ID);
    }

    public function test_log_estruturado_da_etapa(): void
    {
        $this->fakeHttp();
        Log::spy();
        $this->cicloDasSete();
        $this->lote('2026-12-15 23:00:00');

        $this->rodar();

        Log::shouldHaveReceived('info')->withArgs(fn ($msg, $ctx = []) => $msg === 'gerador.etapa'
            && $ctx['etapa'] === 'liberar'
            && $ctx['loja'] === 8
            && $ctx['pdfs'] === 1
            && $ctx['imagens_api'] === 1
            && $ctx['imagens_cache'] === 0
            && array_key_exists('notificacao_id', $ctx)
            && array_key_exists('ciclo_id', $ctx)
            && is_int($ctx['duracao_ms']))->once();
    }

    public function test_configuracao_da_fila(): void
    {
        $job = new LiberarLoja(8);

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame('liberar', $job->queue);
        $this->assertSame('8', (string) $job->uniqueId());
        $this->assertSame(3, $job->tries);
        $this->assertSame(600, $job->timeout);
        $this->assertSame([60, 300, 900], $job->backoff());
    }

    public function test_w2_nao_mexe_em_montagem_recente_de_w1(): void
    {
        $this->fakeHttp();
        $this->cicloDasSete();
        $lote = $this->lote('2026-12-15 23:00:00');
        $montador = app(MontadorLoja::class);
        // W1 reservou e está gerando os PDFs
        $n1 = app(ReservaLotes::class)->reservar(8, CarbonImmutable::now());

        // A fila entrega o mesmo job a W2 (retry_after): 5 min depois, W1 ainda está dentro do timeout
        $this->travelTo(CarbonImmutable::parse('2026-12-16 07:20:00'));
        $this->rodar();

        $this->assertSame(NotificacaoStatus::MONTANDO, $n1->fresh()->STATUS);
        $this->assertSame((int) $n1->NOTIFICACAO_ID, (int) $lote->fresh()->NOTIFICACAO_ID);
        $this->assertSame(1, GeradorNotificacao::query()->count());
        Http::assertSentCount(0);

        // W1 termina normalmente: um envio só
        $montagem = $montador->montar($n1);
        app(EnvioNotificacaoIntranet::class)->enviar($n1->fresh(), $montagem->registros, true);

        $this->assertCount(1, $this->envios());
        $this->assertSame(NotificacaoStatus::ENVIADA, $n1->fresh()->STATUS);
    }

    public function test_w1_atrasado_nao_envia_depois_que_w2_desfez(): void
    {
        $this->fakeHttp();
        $this->cicloDasSete();
        $lote = $this->lote('2026-12-15 23:00:00');
        $montador = app(MontadorLoja::class);
        $n1 = app(ReservaLotes::class)->reservar(8, CarbonImmutable::now());
        $registrosDeW1 = null;

        // 13 min depois W1 é dado como morto: W2 desfaz n1, reserva de novo e envia n2
        $this->travelTo(CarbonImmutable::parse('2026-12-16 07:28:00'));
        $this->rodar();

        $this->assertSame(NotificacaoStatus::DESFEITA, $n1->fresh()->STATUS);
        $n2 = GeradorNotificacao::query()->whereKeyNot($n1->NOTIFICACAO_ID)->sole();
        $this->assertSame(NotificacaoStatus::ENVIADA, $n2->STATUS);
        $this->assertCount(1, $this->envios());

        // W1 acorda: a montagem não confirma a posse e falha; o envio atrasado de n1 não sai
        try {
            $registrosDeW1 = $montador->montar($n1)->registros;
            $this->fail('A montagem de uma notificação desfeita não pode ser confirmada.');
        } catch (\RuntimeException) {
        }
        $this->assertNull($registrosDeW1);
        $n1Antigo = GeradorNotificacao::find($n1->NOTIFICACAO_ID);
        app(EnvioNotificacaoIntranet::class)->enviar($n1Antigo, [new RegistroRequisicao(1, ['print-x.pdf'], collect(), [])], true);

        $this->assertCount(1, $this->envios());
        $this->assertSame(NotificacaoStatus::DESFEITA, $n1->fresh()->STATUS);
        $this->assertSame((int) $n2->NOTIFICACAO_ID, (int) $lote->fresh()->NOTIFICACAO_ID);
    }

    public function test_montagem_sem_posse_nao_grava_requisicoes(): void
    {
        $montador = app(MontadorLoja::class);
        $n = null;
        // Enquanto W1 baixa as imagens, W2 desfaz a notificação
        Http::fake(function (Request $r) use (&$n) {
            if (str_starts_with($r->url(), self::URL_TEMPLATES)) {
                app(ReservaLotes::class)->desfazer($n, 'W2 desfez');

                return Http::response($this->imagem());
            }

            return Http::response(['id' => 1], 201);
        });
        $this->cicloDasSete();
        $this->lote('2026-12-15 23:00:00');
        $n = app(ReservaLotes::class)->reservar(8, CarbonImmutable::now());
        // A montagem lê os lotes antes de baixar as imagens: o desfazer de W2 chega depois da leitura

        try {
            $montador->montar($n);
            $this->fail('A montagem sem posse precisa falhar.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('posse', $e->getMessage());
        }

        $this->assertSame(0, RequestGeneratorImage::query()->count());
        $this->assertSame(0, $this->api()->table('GERADOR_LOTE_REQUISICOES')->count());
        $this->assertSame(NotificacaoStatus::DESFEITA, $n->fresh()->STATUS);
        $this->assertSame([], $this->envios());
    }

    public function test_falha_permanente_na_montagem_esgota_o_lote(): void
    {
        config(['gerador.tentativas_max' => 2]);
        Http::fake(['templates.test/*' => Http::response('fora do ar', 500), 'notificacao.test/*' => Http::response(['id' => 1], 201)]);
        $this->cicloDasSete();
        $lote = $this->lote('2026-12-15 23:00:00');

        foreach ([1, 2] as $tentativa) {
            try {
                $this->rodar();
                $this->fail('Devia falhar');
            } catch (\RuntimeException) {
            }
            $this->assertSame($tentativa, (int) $lote->fresh()->TENTATIVAS);
        }

        $lote->refresh();
        $this->assertSame(LoteStatus::ERRO, $lote->STATUS);
        $this->assertNotEmpty($lote->ERRO_MSG);
        $this->assertNull($lote->NOTIFICACAO_ID);

        // O lote esgotado não é mais reservado: nenhuma notificação nova
        $this->rodar();
        $this->assertSame(2, GeradorNotificacao::query()->count());
        $this->assertSame([], $this->envios());
    }

    public function test_montando_antiga_sem_lotes_pendentes_vira_vazia(): void
    {
        $this->fakeHttp();
        $n = GeradorNotificacao::create(['LOJA' => 8, 'MODO' => Modo::PRODUCAO, 'TIPO' => NotificacaoTipo::MANHA, 'STATUS' => NotificacaoStatus::MONTANDO, 'CRIADA_EM' => '2026-12-16 06:00:00']);
        Fabrica::lote(['STATUS' => LoteStatus::SUBSTITUIDO, 'NOTIFICACAO_ID' => $n->NOTIFICACAO_ID]);

        $this->rodar();

        $this->assertSame(NotificacaoStatus::VAZIA, $n->fresh()->STATUS);
        $this->assertSame([], $this->envios());
    }

    public function test_fila_e_lock_cobrem_o_timeout(): void
    {
        $job = new LiberarLoja(8);

        $this->assertSame(600 * 3 + 60 + 300 + 900, $job->uniqueFor);
        $this->assertGreaterThan(600, (int) config('queue.connections.database.retry_after'));
        $middleware = $job->middleware();
        $this->assertCount(1, $middleware);
        $this->assertInstanceOf(WithoutOverlapping::class, $middleware[0]);
        $this->assertSame('8', $middleware[0]->key);
        $this->assertGreaterThanOrEqual(720, $middleware[0]->expiresAfter);
        $this->assertNull($middleware[0]->releaseAfter, 'A cópia repetida é descartada, não volta para a fila');
    }

    public function test_lote_preparado_na_terceira_tentativa_tem_orcamento_cheio_na_liberacao(): void
    {
        // PrepararLote: duas falhas na API de templates e sucesso na terceira
        $templates = Http::sequence()->push('erro', 500)->push('erro', 500)->push($this->imagem());
        $falhaNaMontagem = false;
        Http::fake(function (Request $r) use ($templates, &$falhaNaMontagem) {
            if (str_starts_with($r->url(), self::URL_TEMPLATES)) {
                return $falhaNaMontagem ? Http::response('fora do ar', 500) : $templates($r);
            }

            return Http::response(['id' => 1], 201);
        });
        $this->cicloDasSete();
        $lote = $this->lote('2026-12-15 23:00:00', lote: ['STATUS' => LoteStatus::PREPARANDO]);
        foreach ([1, 2, 3] as $tentativa) {
            try {
                app()->call([new PrepararLote($lote->LOTE_ID), 'handle']);
            } catch (\RuntimeException) {
            }
        }
        $lote->refresh();
        $this->assertSame(LoteStatus::PREPARADO, $lote->STATUS);
        $this->assertSame(0, (int) $lote->TENTATIVAS, 'A preparação bem-sucedida zera o contador');

        // Montagem: cache apontado para uma pasta nova (vazia), então a montagem chama a API, que falha
        config(['gerador.cache_dir' => config('gerador.cache_dir').'-vazio']);
        $falhaNaMontagem = true;
        foreach ([1, 2] as $tentativa) {
            try {
                $this->rodar();
            } catch (\RuntimeException) {
            }
            $this->assertSame(LoteStatus::PREPARADO, $lote->fresh()->STATUS, "Ainda com orçamento na tentativa {$tentativa}");
        }
        try {
            $this->rodar();
        } catch (\RuntimeException) {
        }
        $this->assertSame(LoteStatus::ERRO, $lote->fresh()->STATUS);
        $this->assertSame(3, (int) $lote->fresh()->TENTATIVAS);
    }

    public function test_envio_so_pelo_envio_notificacao(): void
    {
        // Garantia estrutural: o montador e o job não conhecem o sender nem os eventos antigos
        foreach (['app/Gerador/MontadorLoja.php', 'app/Jobs/LiberarLoja.php', 'app/Gerador/Liberacao/RetomadaLiberacao.php', 'app/Gerador/Liberacao/ConclusaoLiberacao.php', 'app/Gerador/Reserva/ReservaLotes.php'] as $arquivo) {
            $codigo = file_get_contents(base_path($arquivo));
            $this->assertStringNotContainsString('NotificationSender', $codigo, $arquivo);
            $this->assertStringNotContainsString('PaperGenerated', $codigo, $arquivo);
            $this->assertStringNotContainsString('StorePapersGenerated', $codigo, $arquivo);
        }
        $this->assertTrue(class_exists(EnvioNotificacaoIntranet::class));
    }
}
