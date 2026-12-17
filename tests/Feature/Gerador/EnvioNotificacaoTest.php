<?php

namespace Tests\Feature\Gerador;

use App\Dto\Notification;
use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\Modo;
use App\Enums\Gerador\NotificacaoStatus;
use App\Enums\Gerador\NotificacaoTipo;
use App\Gerador\Envio\EnvioNotificacaoIntranet;
use App\Gerador\Envio\RegistroRequisicao;
use App\Gerador\Envio\TravaNotificacao;
use App\Gerador\RegistrosNotificacao;
use App\Models\Gerador\GeradorGondolaVigente;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use App\Models\RequestGeneratorImage;
use App\Query\PendingDownloadQuery;
use App\Services\Notification\NotificationRejectedException;
use App\Services\Notification\NotificationSender;
use App\Services\Notification\NotificationServerErrorException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BancoGerador;
use Tests\Support\Fabrica;
use Tests\TestCase;

class EnvioNotificacaoTest extends TestCase
{
    use BancoGerador;

    private string $publico;

    protected function setUp(): void
    {
        parent::setUp();
        // Pasta pública nova por teste (nunca a public/ do projeto); fica no disco, não é apagada.
        $base = is_dir('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $this->publico = $base.'/envio-notificacao-'.bin2hex(random_bytes(6));
        mkdir($this->publico.'/img', 0777, true);
        $this->app->usePublicPath($this->publico);

        config([
            'gerador.modo' => 'sombra',
            'gerador.notificar_lojas' => false,
            'services.notification.url' => 'http://notificacao.test/api/v1',
        ]);
        $this->usarBancoGerador();
    }

    private function ligarEnvio(): void
    {
        config(['gerador.modo' => 'producao', 'gerador.notificar_lojas' => true]);
    }

    /** Notificação MONTANDO da loja 8 com um lote PREPARADO reservado, uma requisição gravada e o PDF em public/img */
    private function notificacaoMontada(NotificacaoTipo $tipo = NotificacaoTipo::MANHA): GeradorNotificacao
    {
        $n = GeradorNotificacao::create([
            'LOJA' => 8,
            'MODO' => Modo::PRODUCAO,
            'TIPO' => $tipo,
            'STATUS' => NotificacaoStatus::MONTANDO,
            'CRIADA_EM' => now(),
        ]);
        $lote = Fabrica::lote(['STATUS' => LoteStatus::PREPARADO, 'NOTIFICACAO_ID' => $n->NOTIFICACAO_ID]);
        $idResultado = Fabrica::resultado(['IMPRESSAO_ETIQUETA_PLACA' => $lote->LOTE_ERP, 'PRECO_VENDA' => 9.90, 'COR_PLANO_FUNDO' => 'FFFFFF', 'TIPO_FOLHA' => 'A4']);

        $pdf = 'print-'.now()->format('Ymd').'-8-gondola-'.$n->NOTIFICACAO_ID.'.pdf';
        file_put_contents($this->publico.'/img/'.$pdf, '%PDF-1.4 teste');
        $requisicao = $this->requisicao(now()->toDateString(), $pdf, [$idResultado]);

        DB::connection('sqlsrv_secondary')->table('GERADOR_LOTE_REQUISICOES')->insert([
            'LOTE_ID' => $lote->LOTE_ID,
            'REQUISICAO_GERADOR_PLACAS' => $requisicao->REQUISICAO_GERADOR_PLACAS,
        ]);

        return $n;
    }

    private function requisicao(string $data, string $pdf, array $idsResultado, ?string $baixado = null): RequestGeneratorImage
    {
        $requisicao = RequestGeneratorImage::create([
            'TEMPLATE_ID' => 95,
            'LOJA' => 8,
            'DATA_REQUISICAO' => $data,
            'PATH_PDF' => $pdf,
            'ORIGEM_IMPRESSAO' => 'FILA',
            'DOWNLOAD_REALIZADO' => $baixado,
        ]);

        $api = DB::connection('sqlsrv_secondary');
        $api->table('REQUISICOES_GERADOR_PLACA_CAMINHOS')->insert([
            'REQUISICAO_GERADOR_PLACAS' => $requisicao->REQUISICAO_GERADOR_PLACAS,
            'CAMINHO' => $pdf,
        ]);
        foreach ($idsResultado as $id) {
            $api->table('REQUISICOES_GERADOR_PLACAS_PRODUTOS')->insert([
                'REQUISICAO_GERADOR_PLACAS' => $requisicao->REQUISICAO_GERADOR_PLACAS,
                'PRODUTO' => 1001,
                'ETIQUETA_PLACAS_RESULTADO_ID' => $id,
            ]);
        }

        return $requisicao;
    }

    private function enviar(GeradorNotificacao $n, bool $comPendentes = true): void
    {
        app(EnvioNotificacaoIntranet::class)->enviar($n, (new RegistrosNotificacao)->daNotificacao($n), $comPendentes);
    }

    private function pdfs(): int
    {
        return count(glob($this->publico.'/img/*.pdf'));
    }

    public function test_sem_as_duas_chaves_nunca_envia(): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);

        foreach ([['sombra', false], ['sombra', true], ['producao', false], ['producao', 'true'], ['PRODUCAO', false], ['producao', 1]] as [$modo, $notificar]) {
            config(['gerador.modo' => $modo, 'gerador.notificar_lojas' => $notificar]);
            $n = $this->notificacaoMontada();

            $this->enviar($n);

            $this->assertSame(NotificacaoStatus::SOMBRA, $n->fresh()->STATUS, "modo={$modo}");
        }

        Http::assertNothingSent();
        $this->assertSame(0, GeradorGondolaVigente::query()->count());
        $this->assertSame(0, GeradorLote::query()->where('STATUS', LoteStatus::LIBERADO)->count());
    }

    public static function chavesDoEnvQueNaoEnviam(): array
    {
        return [
            'modo com espaço' => ['producao ', 'true'],
            'modo maiúsculo com espaço' => ['PRODUCAO ', 'true'],
            'modo desconhecido' => ['produção', 'true'],
            'modo vazio' => ['', 'true'],
            'notificar off' => ['producao', 'off'],
            'notificar vazio' => ['producao', ''],
            'notificar false' => ['producao', 'false'],
            'notificar 0' => ['producao', '0'],
        ];
    }

    /**
     * Valores do .env passando pelo config/gerador.php de verdade: modo com espaço ou desconhecido cai em
     * SOMBRA; notificar_lojas off/vazio/false/0 desliga. Nenhum chega ao serviço.
     * ('1' é aceito como true pelo filter_var de propósito; coberto no ConfigTest.)
     */
    #[DataProvider('chavesDoEnvQueNaoEnviam')]
    public function test_valores_do_env_fora_do_padrao_nunca_enviam(string $modo, string $notificar): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        $this->configDoEnv($modo, $notificar);
        $n = $this->notificacaoMontada();

        $this->assertFalse(app(TravaNotificacao::class)->permite());
        $this->enviar($n);

        Http::assertNothingSent();
        $this->assertSame(NotificacaoStatus::SOMBRA, $n->fresh()->STATUS);
        $this->assertSame(0, GeradorLote::query()->where('STATUS', LoteStatus::LIBERADO)->count());
    }

    /** Controle do teste acima: os valores corretos do .env, pelo mesmo caminho, enviam */
    public function test_valores_do_env_corretos_enviam(): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        $this->configDoEnv('producao', 'true');

        $this->enviar($this->notificacaoMontada());

        Http::assertSentCount(1);
    }

    /** config('gerador.modo'/'gerador.notificar_lojas') como o config/gerador.php leria do .env */
    private function configDoEnv(string $modo, string $notificar): void
    {
        $repo = Env::getRepository();
        $antes = ['GERADOR_MODO' => $repo->get('GERADOR_MODO'), 'GERADOR_NOTIFICAR_LOJAS' => $repo->get('GERADOR_NOTIFICAR_LOJAS')];
        $repo->set('GERADOR_MODO', $modo);
        $repo->set('GERADOR_NOTIFICAR_LOJAS', $notificar);

        try {
            $config = require base_path('config/gerador.php');
        } finally {
            foreach ($antes as $chave => $valor) {
                $valor === null ? $repo->clear($chave) : $repo->set($chave, $valor);
            }
        }
        config(['gerador.modo' => $config['modo'], 'gerador.notificar_lojas' => $config['notificar_lojas']]);
    }

    public function test_notificacao_gravada_em_sombra_nunca_envia(): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        $this->ligarEnvio();
        $n = $this->notificacaoMontada();
        $n->update(['MODO' => Modo::SOMBRA]);

        $this->enviar($n);

        Http::assertNothingSent();
        $this->assertSame(NotificacaoStatus::SOMBRA, $n->fresh()->STATUS);
    }

    public function test_sucesso_marca_enviada_e_atualiza_gondola(): void
    {
        Http::fake(['*' => Http::response(['id' => 777], 201)]);
        $this->ligarEnvio();
        $n = $this->notificacaoMontada();

        $this->enviar($n);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === 'http://notificacao.test/api/v1/notifications'
            && $r['title'] === 'Precificação - Loja 8'
            && $r['category_id'] === 13
            && $r['user_id'] === 2
            && $r['recipient_ids'] === [8]
            && str_contains($r['content'], 'print-'.now()->format('Ymd').'-8-gondola-'.$n->NOTIFICACAO_ID.'.pdf'));

        $n->refresh();
        $this->assertSame(NotificacaoStatus::ENVIADA, $n->STATUS);
        $this->assertNotNull($n->ENVIADA_EM);
        $this->assertSame('777', $n->RESPOSTA);

        $lote = GeradorLote::query()->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)->sole();
        $this->assertSame(LoteStatus::LIBERADO, $lote->STATUS);
        $this->assertNotNull($lote->LIBERADO_EM);

        $vigente = GeradorGondolaVigente::query()->where(['LOJA' => 8, 'PRODUTO' => 1001, 'ID_TEMPLATE' => 95])->sole();
        $this->assertEqualsWithDelta(9.90, (float) $vigente->PRECO_VENDA, 0.001);
        $this->assertSame($n->NOTIFICACAO_ID, (int) $vigente->NOTIFICACAO_ID);
        $this->assertNotNull($vigente->LIBERADO_EM);
    }

    public function test_sucesso_atualiza_preco_de_gondola_ja_existente(): void
    {
        Http::fake(['*' => Http::response(['id' => 5], 200)]);
        $this->ligarEnvio();
        GeradorGondolaVigente::query()->insert(['LOJA' => 8, 'PRODUTO' => 1001, 'ID_TEMPLATE' => 95, 'PRECO_VENDA' => 7.50, 'NOTIFICACAO_ID' => 1]);
        $n = $this->notificacaoMontada();

        $this->enviar($n);

        $vigente = GeradorGondolaVigente::query()->where(['LOJA' => 8, 'PRODUTO' => 1001, 'ID_TEMPLATE' => 95])->sole();
        $this->assertEqualsWithDelta(9.90, (float) $vigente->PRECO_VENDA, 0.001);
        $this->assertSame(1, GeradorGondolaVigente::query()->count());
    }

    public function test_erro_4xx_reenvia_sem_remontar(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['erro' => 'recusada'], 422)
            ->push(['id' => 9], 201)]);
        $this->ligarEnvio();
        $n = $this->notificacaoMontada();
        $pdfsAntes = $this->pdfs();
        $requisicoesAntes = RequestGeneratorImage::query()->count();

        try {
            $this->enviar($n);
            $this->fail('A resposta 4xx precisa subir para o retry do job.');
        } catch (NotificationRejectedException $e) {
            $this->assertSame(422, $e->status);
        }

        $n->refresh();
        $this->assertSame(NotificacaoStatus::ERRO, $n->STATUS);
        $this->assertSame(1, (int) $n->TENTATIVAS);
        $this->assertSame(LoteStatus::PREPARADO, GeradorLote::query()->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)->sole()->STATUS);
        $this->assertSame(0, GeradorGondolaVigente::query()->count());

        // 2ª execução do job: lê os registros gravados e só reenvia
        $this->enviar($n);

        Http::assertSentCount(2);
        $this->assertSame($pdfsAntes, $this->pdfs());
        $this->assertSame($requisicoesAntes, RequestGeneratorImage::query()->count());
        $this->assertSame(NotificacaoStatus::ENVIADA, $n->fresh()->STATUS);
        $this->assertSame(1, GeradorGondolaVigente::query()->count());
    }

    public static function respostas5xx(): array
    {
        return ['500' => [500], '502' => [502], '503' => [503], '504' => [504]];
    }

    /** 5xx: o serviço pode ter gravado antes de falhar (ex.: 504 do proxy). Fica ENVIO_INCERTO, nunca reenvia sozinho */
    #[DataProvider('respostas5xx')]
    public function test_erro_5xx_vira_envio_incerto_sem_reenvio(int $status): void
    {
        Http::fake(['*' => Http::response(['erro' => 'falhou'], $status)]);
        $this->ligarEnvio();
        $n = $this->notificacaoMontada();

        $this->enviar($n); // não relança: o job não tenta de novo

        $n->refresh();
        $this->assertSame(NotificacaoStatus::ENVIO_INCERTO, $n->STATUS);
        $this->assertSame(0, (int) $n->TENTATIVAS);
        $this->assertStringContainsString((string) $status, (string) $n->ERRO_MSG);
        $this->assertSame(LoteStatus::PREPARADO, GeradorLote::query()->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)->sole()->STATUS);
        $this->assertSame(0, GeradorGondolaVigente::query()->count());

        // Nova chamada automática (retry/retomada) com o serviço de volta: não reenvia
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        $this->enviar($n);
        $n->STATUS = NotificacaoStatus::ERRO; // nem com cópia antiga em memória
        $this->enviar($n);
        Http::assertNothingSent();
        $this->assertSame(NotificacaoStatus::ENVIO_INCERTO, $n->fresh()->STATUS);
    }

    public function test_sender_separa_4xx_de_5xx(): void
    {
        $sender = app(NotificationSender::class);
        $payload = Notification::fromStore(8, view('notification-content', ['registros' => [], 'pendentes' => []]));

        Http::fake(['*' => Http::sequence()->push('não', 404)->push('caiu', 503)]);
        try {
            $sender->send($payload);
            $this->fail('4xx precisa lançar NotificationRejectedException.');
        } catch (NotificationRejectedException $e) {
            $this->assertSame(404, $e->status);
        }

        try {
            $sender->send($payload);
            $this->fail('5xx precisa lançar exceção.');
        } catch (\RuntimeException $e) {
            $this->assertNotInstanceOf(NotificationRejectedException::class, $e, '5xx não é recusa definitiva');
            $this->assertInstanceOf(NotificationServerErrorException::class, $e);
            $this->assertSame(503, $e->status);
        }
    }

    public function test_timeout_vira_envio_incerto_sem_reenvio(): void
    {
        Http::fake(['*' => Http::failedConnection('cURL error 28: Operation timed out after 30000 milliseconds')]);
        $this->ligarEnvio();
        $n = $this->notificacaoMontada();

        $this->enviar($n); // não relança: o job não tenta de novo

        $n->refresh();
        $this->assertSame(NotificacaoStatus::ENVIO_INCERTO, $n->STATUS);
        $this->assertStringContainsString('timed out', (string) $n->ERRO_MSG);
        $this->assertSame(LoteStatus::PREPARADO, GeradorLote::query()->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)->sole()->STATUS);

        // Uma nova chamada automática também não reenvia
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        $this->enviar($n);
        Http::assertNothingSent();
        $this->assertSame(NotificacaoStatus::ENVIO_INCERTO, $n->fresh()->STATUS);
    }

    public function test_modo_maiusculo_bloqueado_por_notificar_lojas_avisa_no_log(): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        Log::spy();
        config(['gerador.modo' => 'PRODUCAO', 'gerador.notificar_lojas' => false]);
        $n = $this->notificacaoMontada();

        $this->enviar($n);

        Http::assertNothingSent();
        $this->assertSame(NotificacaoStatus::SOMBRA, $n->fresh()->STATUS);
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => $msg === 'gerador.envio.bloqueado_notificar_lojas')->once();
    }

    public function test_modo_maiusculo_com_notificar_lojas_envia(): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        config(['gerador.modo' => 'PRODUCAO', 'gerador.notificar_lojas' => true]);
        $n = $this->notificacaoMontada();

        $this->enviar($n);

        Http::assertSentCount(1);
        $this->assertSame(NotificacaoStatus::ENVIADA, $n->fresh()->STATUS);
    }

    public function test_dois_workers_com_modelo_antigo_enviam_uma_vez(): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        $this->ligarEnvio();
        $n = $this->notificacaoMontada();
        $registros = (new RegistrosNotificacao)->daNotificacao($n);
        // As duas cópias foram lidas antes de qualquer envio: ambas acham que está MONTANDO
        $a = GeradorNotificacao::find($n->NOTIFICACAO_ID);
        $b = GeradorNotificacao::find($n->NOTIFICACAO_ID);

        app(EnvioNotificacaoIntranet::class)->enviar($a, $registros, true);
        app(EnvioNotificacaoIntranet::class)->enviar($b, $registros, true);

        Http::assertSentCount(1);
        $this->assertSame(NotificacaoStatus::ENVIADA, $n->fresh()->STATUS);
    }

    public function test_envio_incerto_nunca_envia(): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        $this->ligarEnvio();
        $n = $this->notificacaoMontada();
        $n->update(['STATUS' => NotificacaoStatus::ENVIO_INCERTO]);

        $this->enviar($n);
        // Mesmo com o modelo em memória dizendo ERRO (cópia antiga), o banco manda
        $n->STATUS = NotificacaoStatus::ERRO;
        app(EnvioNotificacaoIntranet::class)->enviar($n, [], true);

        Http::assertNothingSent();
        $this->assertSame(NotificacaoStatus::ENVIO_INCERTO, $n->fresh()->STATUS);
    }

    public function test_falha_do_banco_depois_do_envio_fica_incerto_e_nao_reenvia(): void
    {
        Http::fake(['*' => Http::response(['id' => 321], 201)]);
        Log::spy();
        $this->ligarEnvio();
        $n = $this->notificacaoMontada();
        $registros = (new RegistrosNotificacao)->daNotificacao($n);
        $lote = GeradorLote::query()->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)->sole();
        // O banco cai na hora de gravar ENVIADA
        GeradorNotificacao::updating(function (GeradorNotificacao $m) {
            if ($m->STATUS === NotificacaoStatus::ENVIADA) {
                throw new \RuntimeException('banco caiu');
            }
        });

        try {
            app(EnvioNotificacaoIntranet::class)->enviar($n, $registros, true);
            $this->fail('A falha ao concluir precisa subir.');
        } catch (\RuntimeException $e) {
            $this->assertSame('banco caiu', $e->getMessage());
        }

        $this->assertSame(NotificacaoStatus::ENVIO_INCERTO, $n->fresh()->STATUS);
        $this->assertSame(LoteStatus::PREPARADO, $lote->fresh()->STATUS);
        Log::shouldHaveReceived('error')->withArgs(fn ($msg, $ctx) => $msg === 'gerador.envio.conclusao_falhou'
            && $ctx['notificacao_id'] === $n->NOTIFICACAO_ID
            && $ctx['loja'] === 8
            && $ctx['lotes'] === [$lote->LOTE_ID])->once();

        // Retry do job: nada sai de novo
        app(EnvioNotificacaoIntranet::class)->enviar(GeradorNotificacao::find($n->NOTIFICACAO_ID), $registros, true);
        Http::assertSentCount(1);
    }

    /**
     * O HTML que sai para a loja (registros montados do banco + pendentes) é comparado com o gravado antes da
     * refatoração dos registros: o nome do PDF (que leva data e NOTIFICACAO_ID) vira {PDF}.
     */
    public function test_html_enviado_a_loja_nao_muda(): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        URL::forceRootUrl('http://gerador.test');
        $this->ligarEnvio();
        $n = $this->notificacaoMontada();
        $pdf = RequestGeneratorImage::query()->value('PATH_PDF');
        $pendente = Fabrica::resultado(['PRECO_VENDA' => 5.50, 'COR_PLANO_FUNDO' => 'FFFF00', 'TIPO_FOLHA' => 'A5']);
        $this->requisicao(now()->subDay()->toDateString(), 'print-pendente.pdf', [$pendente]);

        $this->enviar($n);

        Http::assertSentCount(1);
        $html = str_replace($pdf, '{PDF}', Http::recorded()->first()[0]['content']);
        $this->assertSame(file_get_contents(base_path('tests/fixtures/html/notification-envio.html')), $html);
    }

    public function test_enviada_nao_reenvia(): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        $this->ligarEnvio();
        $n = $this->notificacaoMontada();
        $n->update(['STATUS' => NotificacaoStatus::ENVIADA, 'RESPOSTA' => '55']);

        $this->enviar($n);
        // Mesmo com as chaves desligadas, ENVIADA não vira SOMBRA
        config(['gerador.modo' => 'sombra']);
        $this->enviar($n);

        Http::assertNothingSent();
        $this->assertSame(NotificacaoStatus::ENVIADA, $n->fresh()->STATUS);
        $this->assertSame('55', $n->fresh()->RESPOSTA);
    }

    public function test_avulsa_nao_leva_pendentes_e_manha_leva(): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        $this->ligarEnvio();
        $id = Fabrica::resultado(['PRODUTO' => 3003, 'COR_PLANO_FUNDO' => 'FFFFFF', 'TIPO_FOLHA' => 'A4']);
        $this->requisicao(now()->subDay()->toDateString(), 'print-ontem-pendente.pdf', [$id]);

        $this->enviar($this->notificacaoMontada(NotificacaoTipo::AVULSA), comPendentes: false);
        $this->enviar($this->notificacaoMontada(NotificacaoTipo::MANHA), comPendentes: true);

        $conteudos = Http::recorded()->map(fn ($par) => $par[0]['content'])->values();
        $this->assertStringNotContainsString('print-ontem-pendente.pdf', $conteudos[0]);
        $this->assertStringContainsString('print-ontem-pendente.pdf', $conteudos[1]);
    }

    public function test_pendentes_uma_consulta_por_bloco(): void
    {
        $consultas = function (int $quantidade): array {
            $this->usarBancoGerador();
            for ($i = 0; $i < $quantidade; $i++) {
                $ids = [
                    Fabrica::resultado(['PRODUTO' => 4000 + $i, 'COR_PLANO_FUNDO' => 'FFFFFF', 'TIPO_FOLHA' => 'A4']),
                    Fabrica::resultado(['PRODUTO' => 5000 + $i, 'PROCFIT_TIPO' => 'PROMOCLUBE', 'COR_PLANO_FUNDO' => '0000FF', 'TIPO_FOLHA' => 'A4', 'PRECO_PROMOCAO' => 10.5]),
                ];
                $this->requisicao(now()->subDay()->toDateString(), "print-pendente-{$i}.pdf", $ids);
            }
            // Já baixada e a de hoje ficam fora
            $this->requisicao(now()->subDay()->toDateString(), 'print-baixada.pdf', [], 'S');
            $this->requisicao(now()->toDateString(), 'print-hoje.pdf', []);

            $total = 0;
            DB::listen(function () use (&$total) {
                $total++;
            });
            $pendentes = app(PendingDownloadQuery::class)->getByStore(8);

            return [$total, $pendentes];
        };

        [$umaRequisicao] = $consultas(1);
        [$cincoRequisicoes, $pendentes] = $consultas(5);

        $this->assertCount(5, $pendentes);
        $this->assertSame(['print-pendente-0.pdf'], $pendentes[0]['paths']);
        $this->assertCount(2, $pendentes[0]['folhas']);
        $this->assertLessThanOrEqual(4, $umaRequisicao);
        $this->assertSame($umaRequisicao, $cincoRequisicoes, 'O número de consultas não pode crescer com as requisições.');
    }

    public function test_sender_usa_timeout_configurado_e_nao_embrulha_conexao(): void
    {
        config(['services.notification.timeout' => 12]);
        $timeout = null;
        Http::fake(function ($request, array $opcoes) use (&$timeout) {
            $timeout = $opcoes['timeout'] ?? null;

            return Http::response(['id' => 1], 201);
        });
        $this->ligarEnvio();
        $this->enviar($this->notificacaoMontada());
        $this->assertSame(12, $timeout);

        Http::fake(['*' => Http::failedConnection('cURL error 28: timed out')]);
        $this->expectException(ConnectionException::class);
        app(NotificationSender::class)->send(
            Notification::fromStore(8, view('notification-content', ['registros' => [], 'pendentes' => []])),
        );
    }

    public function test_notificacao_desfeita_nao_e_reivindicavel(): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        $this->ligarEnvio();
        $n = $this->notificacaoMontada();
        $registros = (new RegistrosNotificacao)->daNotificacao($n);
        // Outra execução desfez a reserva: ERRO e lotes de volta à fila
        $n->update(['STATUS' => NotificacaoStatus::ERRO]);
        GeradorLote::query()->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)->update(['NOTIFICACAO_ID' => null]);

        app(EnvioNotificacaoIntranet::class)->enviar($n, $registros, true);

        Http::assertNothingSent();
        $this->assertSame(NotificacaoStatus::ERRO, $n->fresh()->STATUS);
    }

    public function test_sombra_encerra_os_lotes_da_notificacao_de_sombra(): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        $n = $this->notificacaoMontada();
        $n->update(['MODO' => Modo::SOMBRA]);

        $this->enviar($n);

        Http::assertNothingSent();
        $this->assertSame(NotificacaoStatus::SOMBRA, $n->fresh()->STATUS);
        $lote = GeradorLote::query()->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)->sole();
        $this->assertSame(LoteStatus::LIBERADO, $lote->STATUS);
        $this->assertNotNull($lote->LIBERADO_EM);
        $this->assertSame(0, GeradorGondolaVigente::query()->count());
    }

    public function test_desfeita_nunca_e_enviada_mesmo_com_lotes_reservados(): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        $this->ligarEnvio();
        $n = $this->notificacaoMontada();
        $registros = (new RegistrosNotificacao)->daNotificacao($n);
        // Estado artificial: DESFEITA, mas o lote ainda PREPARADO com o NOTIFICACAO_ID dela
        $n->update(['STATUS' => NotificacaoStatus::DESFEITA]);

        app(EnvioNotificacaoIntranet::class)->enviar($n, $registros, true);
        // Nem uma cópia antiga em memória que ainda diga MONTANDO
        $n->STATUS = NotificacaoStatus::MONTANDO;
        app(EnvioNotificacaoIntranet::class)->enviar($n, $registros, true);
        // Nem com as chaves desligadas ela vira SOMBRA
        config(['gerador.modo' => 'sombra']);
        app(EnvioNotificacaoIntranet::class)->enviar($n, $registros, true);

        Http::assertNothingSent();
        $this->assertSame(NotificacaoStatus::DESFEITA, $n->fresh()->STATUS);
        $this->assertSame(LoteStatus::PREPARADO, GeradorLote::query()->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)->sole()->STATUS);
    }

    public function test_gondola_vigente_usa_a_chave_inteira(): void
    {
        Http::fake(['*' => Http::response(['id' => 1], 201)]);
        $this->ligarEnvio();
        $n = $this->notificacaoMontada();
        // O mesmo produto + template chegando como número e como texto com espaço (CHAR) é uma linha só no upsert
        $registros = [
            new RegistroRequisicao(1, ['print-a.pdf'], collect(), [['PRODUTO' => 1001, 'ID_TEMPLATE' => 95, 'PRECO_VENDA' => '9,90']]),
            new RegistroRequisicao(2, ['print-b.pdf'], collect(), [['PRODUTO' => '1001 ', 'ID_TEMPLATE' => ' 95', 'PRECO_VENDA' => '9,90']]),
        ];
        $linhasNoUpsert = null;
        DB::listen(function ($q) use (&$linhasNoUpsert) {
            if (str_contains($q->sql, 'GERADOR_GONDOLA_VIGENTE') && str_starts_with(strtolower($q->sql), 'insert')) {
                $linhasNoUpsert = count($q->bindings) / 6;
            }
        });

        app(EnvioNotificacaoIntranet::class)->enviar($n, $registros, true);

        $this->assertSame(1, $linhasNoUpsert);
        $this->assertSame(1, GeradorGondolaVigente::query()->count());
    }
}
