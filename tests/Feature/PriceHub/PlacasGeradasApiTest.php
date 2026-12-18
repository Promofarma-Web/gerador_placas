<?php

namespace Tests\Feature\PriceHub;

use App\Models\RequestGeneratorImage;
use Illuminate\Support\Facades\DB;
use Tests\Support\BancoGerador;
use Tests\Support\Fabrica;
use Tests\TestCase;

class PlacasGeradasApiTest extends TestCase
{
    use BancoGerador;

    private const TOKEN = 'token-de-teste-pricehub';

    private const ROTA = '/api/pricehub/placas-geradas';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.pricehub.api_token' => self::TOKEN]);
        $this->usarBancoGerador();
    }

    private function consultar(string $query, ?string $token = self::TOKEN)
    {
        $headers = ['Accept' => 'application/json'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $this->getJson(self::ROTA.$query, $headers);
    }

    /** Requisição com produtos (ids de ETIQUETA_PLACAS_RESULTADO) e caminhos */
    private function requisicao(array $campos, array $ids, array $caminhos = []): int
    {
        $req = RequestGeneratorImage::create([
            'TEMPLATE_ID' => 95,
            'DATA_REQUISICAO' => '2026-12-18',
            'HORA_REQUISICAO' => '08:46:12',
            'LOJA' => 102,
            'TOTAL_PRODUTOS' => count($ids),
            ...$campos,
        ]);
        $api = DB::connection('sqlsrv_secondary');
        foreach ($ids as $id) {
            $api->table('REQUISICOES_GERADOR_PLACAS_PRODUTOS')->insert([
                'REQUISICAO_GERADOR_PLACAS' => $req->REQUISICAO_GERADOR_PLACAS,
                'PRODUTO' => 1,
                'ETIQUETA_PLACAS_RESULTADO_ID' => $id,
            ]);
        }
        foreach ($caminhos as $caminho) {
            $api->table('REQUISICOES_GERADOR_PLACA_CAMINHOS')->insert([
                'REQUISICAO_GERADOR_PLACAS' => $req->REQUISICAO_GERADOR_PLACAS,
                'CAMINHO' => $caminho,
            ]);
        }

        return (int) $req->REQUISICAO_GERADOR_PLACAS;
    }

    public function test_sem_token_devolve_401(): void
    {
        $this->consultar('?de=2026-12-18', null)->assertStatus(401);
        $this->consultar('?de=2026-12-18', 'errado')->assertStatus(401);
    }

    public function test_token_nao_configurado_fecha_a_rota(): void
    {
        config(['services.pricehub.api_token' => null]);

        $this->consultar('?de=2026-12-18', '')->assertStatus(401);
        $this->consultar('?de=2026-12-18', 'qualquer')->assertStatus(401);
    }

    public function test_valida_periodo(): void
    {
        $this->consultar('')->assertStatus(422)->assertJsonValidationErrors('de');
        $this->consultar('?de=18/12/2026')->assertStatus(422)->assertJsonValidationErrors('de');
        $this->consultar('?de=2026-12-18&ate=2026-12-17')->assertStatus(422)->assertJsonValidationErrors('ate');
        $this->consultar('?de=2026-12-01&ate=2026-12-08')->assertStatus(422)->assertJsonValidationErrors('ate');
        $this->consultar('?de=2026-12-01&ate=2026-12-07')->assertOk();
        $this->consultar('?de=2026-12-18&loja[]=abc')->assertStatus(422)->assertJsonValidationErrors('loja.0');
    }

    public function test_devolve_folhas_e_quantidades_como_na_notificacao(): void
    {
        $gondola1 = Fabrica::resultado(['LOJA' => 102, 'COR_PLANO_FUNDO' => 'FFFFFF']);
        $gondola2 = Fabrica::resultado(['LOJA' => 102, 'COR_PLANO_FUNDO' => 'FFFFFF', 'PRODUTO' => 1002]);
        $dePor = Fabrica::resultado([
            'LOJA' => 102, 'PRODUTO' => 2001, 'ID_TEMPLATE' => 10,
            'PROCFIT_TIPO' => 'TABELAS_ENCARTES_TABLOIDE', 'COR_PLANO_FUNDO' => 'FFFF00',
        ]);

        $gondola = $this->requisicao(['TEMPLATE_ID' => 95, 'DOWNLOAD_REALIZADO' => 'S'], [$gondola1, $gondola2], ['print-gondola-1.pdf']);
        $placa = $this->requisicao(['TEMPLATE_ID' => 10, 'ORIGEM_IMPRESSAO' => 'COMANDO', 'HORA_REQUISICAO' => '12:01:00'], [$dePor], ['print-placa-1.pdf']);

        $resposta = $this->consultar('?de=2026-12-18')->assertOk();

        $resposta->assertJsonPath('periodo', ['de' => '2026-12-18', 'ate' => '2026-12-18']);
        $resposta->assertJsonCount(2, 'registros');
        $resposta->assertJsonPath('registros.0', [
            'requisicao' => $gondola,
            'data' => '2026-12-18',
            'hora' => '08:46:12',
            'loja' => 102,
            'formato' => 'unica',
            'template' => 95,
            'origem' => 'PADRAO',
            'baixado' => true,
            'etiquetas' => 2,
            'etiquetas_sem_detalhe' => 0,
            'folhas' => [[
                'tipo_folha' => 'Folha Picotada Branca',
                'cor' => '#FFFFFF',
                'cor_nome' => 'Branca',
                'tipo' => 'Alterações de Preço',
                'procfit_tipo' => 'ETIQUETAS_GONDULA',
                'etiquetas' => 2,
            ]],
            'pdfs' => [[
                'arquivo' => 'print-gondola-1.pdf',
                'url' => route('pdf.visualizar', 'print-gondola-1.pdf'),
            ]],
        ]);
        $resposta->assertJsonPath('registros.1.requisicao', $placa);
        $resposta->assertJsonPath('registros.1.formato', 'grande');
        $resposta->assertJsonPath('registros.1.origem', 'COMANDO');
        $resposta->assertJsonPath('registros.1.baixado', false);
        $resposta->assertJsonPath('registros.1.folhas.0.tipo_folha', 'Folha Picotada Amarela');
        $resposta->assertJsonPath('registros.1.folhas.0.tipo', 'De/Por');
    }

    public function test_uma_requisicao_com_duas_folhas_separa_as_quantidades(): void
    {
        $ids = [
            Fabrica::resultado(['PROCFIT_TIPO' => 'PROMOCOES_AGRUPAMENTOS', 'COR_PLANO_FUNDO' => 'FFFF00']),
            Fabrica::resultado(['PROCFIT_TIPO' => 'PROMOCOES_AGRUPAMENTOS', 'COR_PLANO_FUNDO' => 'FFFF00', 'PRODUTO' => 2]),
            Fabrica::resultado(['PROCFIT_TIPO' => 'PROMOCLUBE', 'COR_PLANO_FUNDO' => 'F7ADAF', 'PRODUTO' => 3]),
        ];
        $this->requisicao(['TEMPLATE_ID' => 91], $ids);

        $resposta = $this->consultar('?de=2026-12-18')->assertOk();

        $resposta->assertJsonPath('registros.0.formato', 'reduzida');
        $resposta->assertJsonPath('registros.0.etiquetas', 3);
        $folhas = collect($resposta->json('registros.0.folhas'))->keyBy('tipo');
        $this->assertSame(2, $folhas['Desconto % na Segunda Unidade']['etiquetas']);
        $this->assertSame('Folha Picotada Rosa', $folhas['PromoClube']['tipo_folha']);
        $this->assertSame(1, $folhas['PromoClube']['etiquetas']);
    }

    public function test_linha_que_sumiu_do_erp_conta_como_sem_detalhe(): void
    {
        $existe = Fabrica::resultado();
        $this->requisicao([], [$existe, 999999]);

        $resposta = $this->consultar('?de=2026-12-18')->assertOk();

        $resposta->assertJsonPath('registros.0.etiquetas', 2);
        $resposta->assertJsonPath('registros.0.etiquetas_sem_detalhe', 1);
        $resposta->assertJsonPath('registros.0.folhas.0.etiquetas', 1);
    }

    public function test_filtra_periodo_e_lojas(): void
    {
        $id = Fabrica::resultado();
        $this->requisicao(['LOJA' => 102, 'DATA_REQUISICAO' => '2026-12-18'], [$id]);
        $this->requisicao(['LOJA' => 40, 'DATA_REQUISICAO' => '2026-12-18'], [$id]);
        $this->requisicao(['LOJA' => 102, 'DATA_REQUISICAO' => '2026-12-17'], [$id]);
        $this->requisicao(['LOJA' => 102, 'DATA_REQUISICAO' => '2026-12-19'], [$id]);

        $this->consultar('?de=2026-12-18')->assertJsonCount(2, 'registros');
        $this->consultar('?de=2026-12-18&loja[]=102')
            ->assertJsonCount(1, 'registros')
            ->assertJsonPath('lojas', [102]);
        $this->consultar('?de=2026-12-17&ate=2026-12-19&loja[]=102&loja[]=102')
            ->assertJsonCount(3, 'registros')
            ->assertJsonPath('registros.0.data', '2026-12-17')
            ->assertJsonPath('registros.2.data', '2026-12-19');
        $this->consultar('?de=2026-12-20')->assertOk()->assertJsonPath('registros', []);
    }

    public function test_so_le_nao_marca_download(): void
    {
        $this->requisicao([], [Fabrica::resultado()], ['print-gondola-1.pdf']);

        $this->consultar('?de=2026-12-18')->assertOk();

        $this->assertNull(RequestGeneratorImage::query()->value('DOWNLOAD_REALIZADO'));
        $this->assertSame(1, RequestGeneratorImage::query()->count());
    }
}
