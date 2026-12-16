<?php

namespace Tests\Unit\Gerador;

use App\Gerador\Folhas;
use App\Gerador\LinhaResultado;
use App\Models\RequestGeneratorImage;
use App\Query\NotificationPaperQuery;
use Illuminate\Support\Facades\DB;
use Tests\Support\BancoGerador;
use Tests\Support\Fabrica;
use Tests\TestCase;

class FolhasTest extends TestCase
{
    use BancoGerador;

    public function test_folhas_igual_ao_atual(): void
    {
        $this->usarBancoGerador();
        $hoje = now()->format('Y-m-d 00:00:00');
        $ids = [
            Fabrica::resultado(['COR_PLANO_FUNDO' => 'FFFF00', 'TIPO_FOLHA' => 'A4']),
            Fabrica::resultado(['COR_PLANO_FUNDO' => 'FFFF00', 'TIPO_FOLHA' => 'A4', 'PRODUTO' => 1002]),
            Fabrica::resultado(['COR_PLANO_FUNDO' => 'FF0000', 'TIPO_FOLHA' => 'A3', 'PRODUTO' => 1003]),
            Fabrica::resultado([
                'PROCFIT_TIPO' => 'PROMOCLUBE', 'COR_PLANO_FUNDO' => '0000FF', 'TIPO_FOLHA' => 'A4', 'PRODUTO' => 2001,
                'PRECO_PROMOCAO' => 10.5, 'DATA_INICIAL' => $hoje, 'DATA_FINAL' => $hoje,
            ]),
        ];

        $requisicao = RequestGeneratorImage::create(['TEMPLATE_ID' => 95, 'LOJA' => 8]);
        foreach ($ids as $id) {
            DB::connection('sqlsrv_secondary')->table('REQUISICOES_GERADOR_PLACAS_PRODUTOS')->insert([
                'REQUISICAO_GERADOR_PLACAS' => $requisicao->REQUISICAO_GERADOR_PLACAS,
                'PRODUTO' => 1,
                'ETIQUETA_PLACAS_RESULTADO_ID' => $id,
            ]);
        }

        $atual = NotificationPaperQuery::getPapersByRequest($requisicao);

        $linhas = DB::connection('sqlsrv')->table('ETIQUETA_PLACAS_RESULTADO')->select(LinhaResultado::COLUNAS)->orderBy('ID')->get()
            ->map(fn ($linha) => LinhaResultado::normalizar($linha));
        $novo = (new Folhas)->deLinhas($linhas);

        $this->assertGreaterThanOrEqual(3, $atual->count());
        $this->assertEquals(
            $atual->sortBy(fn ($f) => $f['tipo_folha'] . $f['cor'] . $f['tipo'])->values()->all(),
            $novo->sortBy(fn ($f) => $f['tipo_folha'] . $f['cor'] . $f['tipo'])->values()->all(),
        );
    }
}
