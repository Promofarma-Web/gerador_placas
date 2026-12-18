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
        $gondola1 = Fabrica::resultado(['LOJA' => 102, 'COR_PLANO_FUNDO' => 'FFFFFF', 'IMPRESSAO_ETIQUETA_PLACA' => 635121]);
        $gondola2 = Fabrica::resultado(['LOJA' => 102, 'COR_PLANO_FUNDO' => 'FFFFFF', 'PRODUTO' => 1002, 'IMPRESSAO_ETIQUETA_PLACA' => 635121, 'TOTAL_IMPRESSOES' => 2]);
        $dePor = Fabrica::resultado([
            'LOJA' => 102, 'PRODUTO' => 2001, 'ID_TEMPLATE' => 10,
            'PROCFIT_TIPO' => 'TABELAS_ENCARTES_TABLOIDE', 'COR_PLANO_FUNDO' => 'FFFF00',
        ]);

        $gondola = $this->requisicao(['TEMPLATE_ID' => 95, 'DOWNLOAD_REALIZADO' => 'S'], [$gondola1, $gondola2], ['print-gondola-1.pdf']);
        $placa = $this->requisicao(['TEMPLATE_ID' => 10, 'ORIGEM_IMPRESSAO' => 'COMANDO', 'HORA_REQUISICAO' => '12:01:00.0000000'], [$dePor], ['print-placa-1.pdf']);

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
            'impressoes' => 3,
            'etiquetas_sem_detalhe' => 0,
            'folhas' => [[
                'tipo_folha' => 'Folha Picotada Branca',
                'cor' => '#FFFFFF',
                'cor_nome' => 'Branca',
                'tipo' => 'Alterações de Preço',
                'procfit_tipo' => 'ETIQUETAS_GONDULA',
                'etiquetas' => 2,
                'impressoes' => 3,
                'origens' => [[
                    'lote_erp' => 635121,
                    'registro_controle' => null,
                    'registros' => [],
                    'etiquetas' => 2,
                    'impressoes' => 3,
                ]],
            ]],
            'pdfs' => [[
                'arquivo' => 'print-gondola-1.pdf',
                'url' => route('pdf.visualizar', 'print-gondola-1.pdf'),
            ]],
        ]);
        $resposta->assertJsonPath('registros.1.requisicao', $placa);
        $resposta->assertJsonPath('registros.1.formato', 'grande');
        $resposta->assertJsonPath('registros.1.origem', 'COMANDO');
        $resposta->assertJsonPath('registros.1.hora', '12:01:00');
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

    public function test_loja_de_teste_fica_fora_da_listagem_e_do_detalhe(): void
    {
        config(['services.pricehub.lojas_ignoradas' => [1]]);
        $id = Fabrica::resultado();
        $daLoja1 = $this->requisicao(['LOJA' => 1], [$id]);
        $this->requisicao(['LOJA' => 102], [$id]);

        $this->consultar('?de=2026-12-18')
            ->assertJsonCount(1, 'registros')
            ->assertJsonPath('registros.0.loja', 102);
        $this->consultar('?de=2026-12-18&loja[]=1')->assertOk()->assertJsonPath('registros', []);
        $this->consultar('/'.$daLoja1)->assertStatus(404);

        config(['services.pricehub.lojas_ignoradas' => []]);
        $this->consultar('?de=2026-12-18')->assertJsonCount(2, 'registros');
        $this->consultar('/'.$daLoja1)->assertOk();
    }

    public function test_so_le_nao_marca_download(): void
    {
        $this->requisicao([], [Fabrica::resultado()], ['print-gondola-1.pdf']);

        $this->consultar('?de=2026-12-18')->assertOk();

        $this->assertNull(RequestGeneratorImage::query()->value('DOWNLOAD_REALIZADO'));
        $this->assertSame(1, RequestGeneratorImage::query()->count());
    }

    public function test_folha_separa_as_origens_no_erp(): void
    {
        $ids = [
            Fabrica::resultado(['PROCFIT_TIPO' => 'PROMOCOES_FLEXIVEIS', 'COR_PLANO_FUNDO' => 'FFFF00', 'IMPRESSAO_ETIQUETA_PLACA' => 10, 'REGISTRO_CONTROLE' => ' 4512 ']),
            Fabrica::resultado(['PROCFIT_TIPO' => 'PROMOCOES_FLEXIVEIS', 'COR_PLANO_FUNDO' => 'FFFF00', 'IMPRESSAO_ETIQUETA_PLACA' => 10, 'REGISTRO_CONTROLE' => '4512', 'PRODUTO' => 2]),
            Fabrica::resultado(['PROCFIT_TIPO' => 'PROMOCOES_FLEXIVEIS', 'COR_PLANO_FUNDO' => 'FFFF00', 'IMPRESSAO_ETIQUETA_PLACA' => 11, 'REGISTRO_CONTROLE' => '4600, 4601,abc,4600', 'PRODUTO' => 3]),
        ];
        $this->requisicao(['TEMPLATE_ID' => 10], $ids);

        $origens = $this->consultar('?de=2026-12-18')->assertOk()->json('registros.0.folhas.0.origens');

        $this->assertSame([
            ['lote_erp' => 10, 'registro_controle' => '4512', 'registros' => [4512], 'etiquetas' => 2, 'impressoes' => 2],
            ['lote_erp' => 11, 'registro_controle' => '4600, 4601,abc,4600', 'registros' => [4600, 4601], 'etiquetas' => 1, 'impressoes' => 1],
        ], $origens);
    }

    public function test_detalhe_traz_os_produtos_de_cada_origem(): void
    {
        $ids = [
            Fabrica::resultado(['PROCFIT_TIPO' => 'PROMOCLUBE', 'COR_PLANO_FUNDO' => 'F7ADAF', 'IMPRESSAO_ETIQUETA_PLACA' => 77, 'REGISTRO_CONTROLE' => '9001', 'PRODUTO' => 3002, 'TOTAL_IMPRESSOES' => 2]),
            Fabrica::resultado(['PROCFIT_TIPO' => 'PROMOCLUBE', 'COR_PLANO_FUNDO' => 'F7ADAF', 'IMPRESSAO_ETIQUETA_PLACA' => 77, 'REGISTRO_CONTROLE' => '9001', 'PRODUTO' => 3001]),
        ];
        $requisicao = $this->requisicao(['TEMPLATE_ID' => 91], $ids, ['print-promoclube.pdf']);

        $resposta = $this->consultar('/'.$requisicao)->assertOk();

        $resposta->assertJsonPath('requisicao', $requisicao);
        $resposta->assertJsonPath('folhas.0.tipo', 'PromoClube');
        $resposta->assertJsonPath('folhas.0.origens.0.produtos', [
            ['produto' => 3001, 'descricao' => 'PRODUTO TESTE', 'impressoes' => 1],
            ['produto' => 3002, 'descricao' => 'PRODUTO TESTE', 'impressoes' => 2],
        ]);
        $resposta->assertJsonPath('pdfs.0.arquivo', 'print-promoclube.pdf');

        // A listagem não traz produtos (fica leve); só o detalhe
        $this->assertArrayNotHasKey('produtos', $this->consultar('?de=2026-12-18')->json('registros.0.folhas.0.origens.0'));
    }

    public function test_detalhe_inexistente_e_sem_token(): void
    {
        $this->consultar('/999')->assertStatus(404);
        $this->consultar('/999', null)->assertStatus(401);
        $this->consultar('/abc')->assertStatus(404);
    }

    public function test_registro_controle_em_texto_nao_vira_numero(): void
    {
        $this->requisicao([], [Fabrica::resultado(['REGISTRO_CONTROLE' => 'GONDOLA-XYZ'])]);

        $this->consultar('?de=2026-12-18')
            ->assertJsonPath('registros.0.folhas.0.origens.0.registro_controle', 'GONDOLA-XYZ')
            ->assertJsonPath('registros.0.folhas.0.origens.0.registros', []);
    }
}
