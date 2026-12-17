<?php

namespace Tests\Unit\Gerador;

use App\Gerador\Consolidador;
use App\Gerador\LinhaResultado;
use App\Models\Gerador\GeradorLote;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Tests\TestCase;

class ConsolidadorTest extends TestCase
{
    private function gondola(int $id, string $preco, array $extra = []): object
    {
        return (object) array_merge([
            'ID' => $id, 'LOTE_ID' => 1, 'LOJA' => 5, 'PRODUTO' => 1030335, 'ID_TEMPLATE' => 95,
            'PROCFIT_TIPO' => 'ETIQUETAS_GONDULA', 'PRECO_VENDA' => $preco, 'PRECO_MAXIMO' => '99.99',
            'DATA_INICIAL' => null, 'DATA_FINAL' => null,
        ], $extra);
    }

    private function promocao(int $id, array $extra = []): object
    {
        return (object) array_merge([
            'ID' => $id, 'LOTE_ID' => 1, 'LOJA' => 5, 'PRODUTO' => 777, 'ID_TEMPLATE' => 91,
            'PROCFIT_TIPO' => 'PROMOCAO', 'PRECO_VENDA' => '10.00', 'PRECO_MAXIMO' => '12.00',
            'DATA_INICIAL' => '2026-12-10 00:00:00', 'DATA_FINAL' => '2026-12-20 00:00:00',
        ], $extra);
    }

    private function hoje(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-16 15:30:00');
    }

    private function ids(Collection $linhas): array
    {
        return $linhas->pluck('ID')->all();
    }

    public function test_gondola_fica_so_a_mais_recente(): void
    {
        $r = (new Consolidador)->consolidar(
            collect([$this->gondola(20, '52.90'), $this->gondola(30, '55.90'), $this->gondola(10, '49.90')]),
            [],
            $this->hoje(),
        );

        $this->assertSame([30], $this->ids($r->linhas));
        $this->assertSame([20 => 'SUBSTITUIDA', 10 => 'SUBSTITUIDA'], $r->descartadas);
    }

    public function test_gondola_templates_diferentes_nao_se_engolem(): void
    {
        $r = (new Consolidador)->consolidar(
            collect([$this->gondola(10, '49.90', ['ID_TEMPLATE' => 94]), $this->gondola(20, '49.90')]),
            [],
            $this->hoje(),
        );

        $this->assertSame([10, 20], $this->ids($r->linhas));
    }

    public function test_gondola_preco_igual_ao_liberado_nao_sai(): void
    {
        $r = (new Consolidador)->consolidar(
            collect([$this->gondola(10, '49.90'), $this->gondola(20, '55.90')]),
            ['1030335|95' => '55,90'],
            $this->hoje(),
        );

        $this->assertSame([], $this->ids($r->linhas));
        $this->assertSame([10 => 'SUBSTITUIDA', 20 => 'PRECO_IGUAL'], $r->descartadas);
    }

    public function test_gondola_preco_diferente_do_liberado_sai(): void
    {
        $r = (new Consolidador)->consolidar(collect([$this->gondola(20, '55.90')]), ['1030335|95' => '49,90'], $this->hoje());

        $this->assertSame([20], $this->ids($r->linhas));
    }

    public function test_gondola_sem_preco_venda_compara_maximo(): void
    {
        $linha = $this->gondola(20, '0', ['PRECO_VENDA' => null, 'PRECO_MAXIMO' => '60.00']);

        $igual = (new Consolidador)->consolidar(collect([$linha]), ['1030335|95' => '60,00'], $this->hoje());
        $this->assertSame([], $this->ids($igual->linhas));
        $this->assertSame([20 => 'PRECO_IGUAL'], $igual->descartadas);

        $diferente = (new Consolidador)->consolidar(collect([$linha]), ['1030335|95' => '55,90'], $this->hoje());
        $this->assertSame([20], $this->ids($diferente->linhas));
    }

    public function test_promocao_fora_de_vigencia_descartada(): void
    {
        $r = (new Consolidador)->consolidar(
            collect([
                $this->promocao(1, ['DATA_FINAL' => '2026-12-15 00:00:00']),
                $this->promocao(2, ['DATA_INICIAL' => '2026-12-17 00:00:00']),
                $this->promocao(3, ['DATA_FINAL' => '2026-12-16 00:00:00']),
                $this->promocao(4, ['DATA_INICIAL' => '2026-12-16 00:00:00']),
            ]),
            [],
            $this->hoje(),
        );

        $this->assertSame([3, 4], $this->ids($r->linhas));
        $this->assertSame([1 => 'FORA_DE_VIGENCIA', 2 => 'FORA_DE_VIGENCIA'], $r->descartadas);
    }

    public function test_promocao_vigente_sai_uma_vez_por_id(): void
    {
        $r = (new Consolidador)->consolidar(
            collect([$this->promocao(1, ['LOTE_ID' => 1]), $this->promocao(1, ['LOTE_ID' => 2])]),
            [],
            $this->hoje(),
        );

        $this->assertCount(1, $r->linhas);
        $this->assertSame([1 => 'ID_REPETIDO'], $r->descartadas);
    }

    public function test_lote_todo_descartado_e_substituido(): void
    {
        $r = (new Consolidador)->consolidar(
            collect([
                $this->gondola(10, '49.90', ['LOTE_ID' => 1]),
                $this->gondola(20, '55.90', ['LOTE_ID' => 2]),
                $this->promocao(5, ['LOTE_ID' => 3]),
            ]),
            [],
            $this->hoje(),
        );

        $this->assertSame([1], $r->lotesSubstituidos(collect([1, 2, 3])));
    }

    public function test_promocao_sem_data_inicial_fica_fora(): void
    {
        $r = (new Consolidador)->consolidar(collect([$this->promocao(1, ['DATA_INICIAL' => null])]), [], $this->hoje());

        $this->assertSame([], $this->ids($r->linhas));
        $this->assertSame([1 => 'FORA_DE_VIGENCIA'], $r->descartadas);
    }

    public function test_promocao_sem_data_final_original_fica_fora_mesmo_com_validade_do_produto(): void
    {
        $linha = $this->promocao(1, [
            'DATA_FINAL_ORIGINAL' => null,
            'DATA_FINAL' => '2026-12-30 00:00:00',
            'DATA_VALIDADE_PRODUTO' => '2026-12-30 00:00:00',
        ]);

        $r = (new Consolidador)->consolidar(collect([$linha]), [], $this->hoje());

        $this->assertSame([1 => 'FORA_DE_VIGENCIA'], $r->descartadas);
    }

    public function test_normalizar_guarda_data_final_original(): void
    {
        $linha = LinhaResultado::normalizar((object) [
            'ID_TEMPLATE' => 91, 'PROCFIT_TIPO' => 'PROMOCAO', 'DATA_FINAL' => null, 'DATA_VALIDADE_PRODUTO' => '2026-12-30',
        ]);

        $this->assertNull($linha->DATA_FINAL_ORIGINAL);
        $this->assertSame('2026-12-30', $linha->DATA_FINAL);
    }

    public function test_gondola_com_data_final_no_passado_sai(): void
    {
        $linha = $this->gondola(20, '55.90', ['DATA_FINAL' => '2026-12-01 00:00:00', 'DATA_FINAL_ORIGINAL' => '2026-12-01 00:00:00']);

        $r = (new Consolidador)->consolidar(collect([$linha]), [], $this->hoje());

        $this->assertSame([20], $this->ids($r->linhas));
    }

    public function test_promocao_com_inicio_hoje_as_18h_sai_as_15h30(): void
    {
        $r = (new Consolidador)->consolidar(collect([$this->promocao(1, ['DATA_INICIAL' => '2026-12-16 18:00:00'])]), [], $this->hoje());

        $this->assertSame([1], $this->ids($r->linhas));
    }

    public function test_lotes_substituidos_aceita_models(): void
    {
        $r = (new Consolidador)->consolidar(collect([$this->gondola(10, '49.90', ['LOTE_ID' => 7])]), [], $this->hoje());
        $lote = fn (int $id) => (new GeradorLote)->forceFill(['LOTE_ID' => $id]);

        $this->assertSame([8], $r->lotesSubstituidos(collect([$lote(7), $lote(8)])));
    }

    public function test_lotes_substituidos_recusa_outro_tipo(): void
    {
        $r = (new Consolidador)->consolidar(collect(), [], $this->hoje());

        $this->expectException(InvalidArgumentException::class);
        $r->lotesSubstituidos(collect([(object) ['ID' => 1]]));
    }
}
