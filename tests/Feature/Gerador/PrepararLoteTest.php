<?php

namespace Tests\Feature\Gerador;

use App\Enums\Gerador\LoteStatus;
use App\Jobs\PrepararLote;
use App\Models\Gerador\GeradorLote;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\BancoGerador;
use Tests\Support\Fabrica;
use Tests\TestCase;

class PrepararLoteTest extends TestCase
{
    use BancoGerador;

    private string $cache;

    protected function setUp(): void
    {
        parent::setUp();
        $base = is_dir('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $this->cache = $base.'/cache-imagens-'.bin2hex(random_bytes(6));
        config([
            'gerador.cache_dir' => $this->cache,
            'services.template_placas.url' => 'http://templates.test',
        ]);
        $this->usarBancoGerador();
    }

    private function imagem(): array
    {
        return [
            'status' => 'success',
            'image' => 'data:image/jpeg;base64,'.base64_encode(file_get_contents(base_path('tests/fixtures/etiqueta.jpg'))),
        ];
    }

    private function loteComLinha(array $campos = []): GeradorLote
    {
        Fabrica::resultado(['IMPRESSAO_ETIQUETA_PLACA' => 500]);

        return Fabrica::lote(['LOTE_ERP' => 500, 'STATUS' => LoteStatus::PREPARANDO, ...$campos]);
    }

    private function rodar(GeradorLote $lote): void
    {
        app()->call([new PrepararLote($lote->LOTE_ID), 'handle']);
    }

    public function test_prepara_e_aquece_cache(): void
    {
        Http::fake(['*' => Http::response($this->imagem())]);
        $lote = $this->loteComLinha();

        $this->rodar($lote);

        $lote->refresh();
        $this->assertSame(LoteStatus::PREPARADO, $lote->STATUS);
        $this->assertNotNull($lote->PREPARADO_EM);
        $this->assertNotNull($lote->LIBERAR_A_PARTIR);
        $this->assertCount(1, glob($this->cache.'/*.jpg'));
    }

    public function test_sem_linhas_vira_sem_itens(): void
    {
        $lote = Fabrica::lote(['LOTE_ERP' => 500, 'STATUS' => LoteStatus::PREPARANDO]);

        $this->rodar($lote);

        $this->assertSame(LoteStatus::SEM_ITENS, $lote->refresh()->STATUS);
    }

    public function test_falha_na_api_vira_erro_e_conta_tentativa(): void
    {
        config(['gerador.tentativas_max' => 1]);
        Http::fake(['*' => Http::response('erro', 500)]);
        $lote = $this->loteComLinha();

        $this->rodar($lote);

        $lote->refresh();
        $this->assertSame(LoteStatus::ERRO, $lote->STATUS);
        $this->assertSame(1, (int) $lote->TENTATIVAS);
        $this->assertNotEmpty($lote->ERRO_MSG);
    }

    public function test_falha_com_tentativa_sobrando_volta_a_preparando_e_a_segunda_funciona(): void
    {
        Http::fake(['*' => Http::sequence()->push('erro', 500)->push($this->imagem())]);
        $lote = $this->loteComLinha();

        try {
            $this->rodar($lote);
            $this->fail('Devia relançar');
        } catch (\RuntimeException) {
        }

        $lote->refresh();
        $this->assertSame(LoteStatus::PREPARANDO, $lote->STATUS);
        $this->assertSame(1, (int) $lote->TENTATIVAS);
        $this->assertNotEmpty($lote->ERRO_MSG);

        $this->rodar($lote);

        $lote->refresh();
        $this->assertSame(LoteStatus::PREPARADO, $lote->STATUS);
        $this->assertNull($lote->ERRO_MSG);
    }

    public function test_nao_grava_requisicoes(): void
    {
        Http::fake(['*' => Http::response($this->imagem())]);
        $lote = $this->loteComLinha();

        $this->rodar($lote);

        $this->assertSame(0, DB::connection('sqlsrv_secondary')->table('REQUISICOES_GERADOR_PLACAS')->count());
    }

    public function test_lote_ja_preparado_nao_refaz(): void
    {
        Http::fake(['*' => Http::response($this->imagem())]);
        $lote = $this->loteComLinha();

        $this->rodar($lote);
        $this->rodar($lote);

        Http::assertSentCount(1);
    }

    public function test_lote_fora_de_preparando_nao_faz_nada(): void
    {
        $lote = $this->loteComLinha(['STATUS' => LoteStatus::PENDENTE]);

        $this->rodar($lote);

        $this->assertSame(LoteStatus::PENDENTE, $lote->refresh()->STATUS);
        Http::assertNothingSent();
    }

    public function test_failed_tira_o_lote_de_preparando(): void
    {
        $lote = $this->loteComLinha();

        (new PrepararLote($lote->LOTE_ID))->failed(null);

        $lote->refresh();
        $this->assertSame(LoteStatus::ERRO, $lote->STATUS);
        $this->assertSame('job falhou sem exceção', $lote->ERRO_MSG);
        $this->assertSame(1, (int) $lote->TENTATIVAS);
    }

    public function test_failed_nao_mexe_em_lote_fora_de_preparando(): void
    {
        $lote = $this->loteComLinha(['STATUS' => LoteStatus::PREPARADO]);

        (new PrepararLote($lote->LOTE_ID))->failed(new \RuntimeException('x'));

        $this->assertSame(LoteStatus::PREPARADO, $lote->refresh()->STATUS);
    }

    public function test_configuracao_da_fila(): void
    {
        $job = new PrepararLote(1);

        $this->assertSame('preparar', $job->queue);
        $this->assertSame(3, $job->tries);
        $this->assertSame(600, $job->timeout);
        $this->assertTrue($job->failOnTimeout);
        $this->assertSame([60, 300, 900], $job->backoff());
    }
}
