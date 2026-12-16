<?php

namespace Tests\Unit\Gerador;

use App\Dto\Payload;
use App\Dto\PayloadProduct;
use App\Gerador\LinhaResultado;
use App\Gerador\PayloadBuilder;
use App\Models\DailyProductsControl;
use App\Services\Generetor\StorePapersGenerator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\Support\BancoGerador;
use Tests\Support\Fabrica;
use Tests\TestCase;

class PayloadBuilderTest extends TestCase
{
    use BancoGerador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usarBancoGerador();
    }

    /** Insere em RESULTADO e copia para CONTROLE (o código antigo lê a fila do CONTROLE e o clube do RESULTADO) */
    private function criarLinha(array $campos = []): int
    {
        $id = Fabrica::resultado($campos);
        $linha = (array) DB::connection('sqlsrv')->table('ETIQUETA_PLACAS_RESULTADO')->where('ID', $id)->first();
        DB::connection('sqlsrv')->table('ETIQUETA_PLACAS_RESULTADO_CONTROLE')->insert($linha);

        return $id;
    }

    private function dadosDeFabrica(): array
    {
        $hoje = now()->format('Y-m-d 00:00:00');
        $amanha = now()->addDay()->format('Y-m-d 00:00:00');
        $ids = [];
        $ids[] = $this->criarLinha();
        $ids[] = $this->criarLinha(['PRODUTO' => 1002, 'PRECO_VENDA' => null, 'PRECO_MAXIMO' => 12.5, 'EAN' => '7890000000002']);
        $ids[] = $this->criarLinha([
            'PROCFIT_TIPO' => 'PROMOCLUBE', 'ID_TEMPLATE' => 92, 'PRODUTO' => 2001, 'PRECO_MAXIMO' => 15.99,
            'PRECO_VENDA' => 15.99, 'PRECO_PROMOCAO' => 10.5, 'SUBTITULO_1' => '20.5', 'DATA_INICIAL' => $hoje, 'DATA_FINAL' => $amanha,
        ]);
        $ids[] = $this->criarLinha([
            'PROCFIT_TIPO' => 'PROMOCLUBE', 'ID_TEMPLATE' => 92, 'PRODUTO' => 2002, 'PRECO_MAXIMO' => 8.0,
            'PRECO_VENDA' => 7.0, 'PRECO_PROMOCAO' => 7.0, 'DATA_INICIAL' => $hoje, 'DATA_FINAL' => $amanha,
        ]);

        return $ids;
    }

    /** Linhas pelo caminho antigo (DailyProductsQuery) e pelo novo (LinhaResultado::normalizar sobre a tabela crua) */
    private function linhasAntigaENova(): array
    {
        $this->dadosDeFabrica();
        $antigas = DailyProductsControl::getDailyProducts([8], true);
        /** O código antigo lê `loja` em minúsculo; o SQL Server devolve a caixa declarada, o SQLite também (LOJA) */
        $antigas = $antigas->map(function ($linha) {
            $linha->loja = $linha->LOJA;

            return $linha;
        });
        $novas = DB::connection('sqlsrv')->table('ETIQUETA_PLACAS_RESULTADO')->select(LinhaResultado::COLUNAS)->orderBy('ID')->get()
            ->map(fn ($linha) => LinhaResultado::normalizar($linha));

        return [$antigas, $novas];
    }

    private function payloadAtual(Collection $grupo): Payload
    {
        $gerador = (new \ReflectionClass(StorePapersGenerator::class))->newInstanceWithoutConstructor();
        $metodo = new ReflectionMethod($gerador, 'payload');

        return $metodo->invoke($gerador, $grupo)['dto'];
    }

    private function normalizarPayload(Payload $payload): array
    {
        $atributos = $payload->toAttributes();
        unset($atributos['REQUISICAO']);

        return [
            'cabecalho' => $payload->toArray(),
            'atributos' => $atributos,
            'produtos' => array_map(fn (PayloadProduct $p) => $p->toArray(), $payload->payloads),
        ];
    }

    public function test_payload_igual_ao_atual(): void
    {
        [$antigas, $novas] = $this->linhasAntigaENova();
        $builder = new PayloadBuilder;

        $gruposAntigos = $antigas->groupBy(fn ($p) => $p->ID_TEMPLATE . '_' . $p->loja . '_' . $p->PROCFIT_TIPO);
        $gruposNovos = $builder->grupos($novas);

        $this->assertSame($gruposAntigos->keys()->all(), $gruposNovos->keys()->all());
        $this->assertCount(2, $gruposNovos->filter(fn ($g) => $g->first()->PROCFIT_TIPO === 'PROMOCLUBE')->first());

        foreach ($gruposAntigos as $chave => $grupoAntigo) {
            $this->assertSame(
                $this->normalizarPayload($this->payloadAtual($grupoAntigo)),
                $this->normalizarPayload($builder->payload($gruposNovos[$chave])),
                "grupo {$chave}",
            );
        }

        $clube = $builder->payload($gruposNovos['92_8_PROMOCLUBE']);
        $this->assertSame('de R$ 15,99', $clube->payloads[0]->max_price);
    }

    public function test_payload_nao_consulta_banco(): void
    {
        [, $novas] = $this->linhasAntigaENova();
        $builder = new PayloadBuilder;

        $consultas = 0;
        DB::listen(function () use (&$consultas) {
            $consultas++;
        });
        foreach ($builder->grupos($novas) as $grupo) {
            $builder->payload($grupo);
        }

        $this->assertSame(0, $consultas);
    }

    public function test_normalizar_aceita_colunas_em_qualquer_caixa(): void
    {
        $linha = LinhaResultado::normalizar((object) [
            'id' => 5, 'loja' => 8, 'ID_TEMPLATE' => 95, 'PROCFIT_TIPO' => 'ETIQUETAS_GONDULA',
            'PRECO_PROMOCAO' => null, 'PRECO_VENDA' => 9.9, 'PRECO_MAXIMO' => 12, 'SUBTITULO_2' => null,
            'DATA_FINAL' => null, 'DATA_VALIDADE_PRODUTO' => '2026-12-31',
        ]);

        $this->assertSame(8, $linha->LOJA);
        $this->assertSame(5, $linha->ID);
        $this->assertSame(3, $linha->TIPO_TEMPLATE);
        $this->assertSame('2026-12-31', $linha->DATA_FINAL);
    }

    public function test_preco_gondola_cai_no_maximo(): void
    {
        $builder = new PayloadBuilder;

        $this->assertSame('12,5', $builder->precoGondola((object) ['PRECO_VENDA' => null, 'PRECO_MAXIMO' => 12.5]));
        $this->assertSame('9,9', $builder->precoGondola((object) ['PRECO_VENDA' => 9.9, 'PRECO_MAXIMO' => 12.5]));
    }
}
