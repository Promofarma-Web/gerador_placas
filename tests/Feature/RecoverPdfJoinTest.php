<?php

namespace Tests\Feature;

use App\Http\Controllers\Concerns\RecoversPdfData;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BancoGerador;
use Tests\TestCase;

class RecoverPdfJoinTest extends TestCase
{
    use BancoGerador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usarBancoGerador();

        // A consulta cruza bancos no SQL Server (PBS_PROMOFARMA_DADOS.dbo.*); no SQLite
        // de teste as tabelas do ERP precisam existir na mesma conexão da consulta.
        $api = Schema::connection('sqlsrv_secondary');
        $api->create('ETIQUETA_PLACAS_RESULTADO', function (Blueprint $t) {
            $t->increments('ID');
            $t->decimal('IMPRESSAO_ETIQUETA_PLACA', 15, 0)->nullable();
            $t->string('PROCFIT_TIPO', 50)->nullable();
            $t->decimal('PRECO_PROMOCAO', 15, 2)->nullable();
            $t->string('DATA_INICIAL', 10)->nullable();
            $t->string('DATA_FINAL', 10)->nullable();
        });
        $api->create('FAMILIAS_PRODUTOS', function (Blueprint $t) {
            $t->integer('FAMILIA_PRODUTO')->nullable();
            $t->string('DESCRICAO', 100)->nullable();
        });
    }

    public function test_reimpressao_liga_pelo_id_da_linha(): void
    {
        $api = DB::connection('sqlsrv_secondary');

        // A linha 1 tem IMPRESSAO_ETIQUETA_PLACA = 2, igual ao ID da linha 2.
        $api->table('ETIQUETA_PLACAS_RESULTADO')->insert([
            ['ID' => 1, 'IMPRESSAO_ETIQUETA_PLACA' => 2, 'PROCFIT_TIPO' => 'PRODUTOS_PV', 'DATA_INICIAL' => '2000-01-01', 'DATA_FINAL' => '2999-12-31'],
            ['ID' => 2, 'IMPRESSAO_ETIQUETA_PLACA' => 900, 'PROCFIT_TIPO' => 'ETIQUETAS_GONDULA', 'DATA_INICIAL' => '2000-01-01', 'DATA_FINAL' => '2999-12-31'],
        ]);
        $api->table('REQUISICOES_GERADOR_PLACAS')->insert([
            'REQUISICAO_GERADOR_PLACAS' => 1, 'LOJA' => 8, 'DATA_REQUISICAO' => '2026-12-16',
        ]);
        // A requisição aponta para a linha de resultado de ID 2 (e só ela).
        $api->table('REQUISICOES_GERADOR_PLACAS_PRODUTOS')->insert([
            'REQUISICAO_GERADOR_PLACAS' => 1, 'PRODUTO' => 111, 'FAMILIA' => 1, 'ETIQUETA_PLACAS_RESULTADO_ID' => 2,
        ]);

        $request = Request::create('/', 'GET', [
            'store' => 8,
            'requisition_initial_date' => '2026-12-16',
            'requisition_final_date' => '2026-12-16',
        ]);

        $consulta = (new class
        {
            use RecoversPdfData;

            public function montar(Request $r)
            {
                return $this->buildPdfQuery($r);
            }
        })->montar($request);

        // Adapta só o que é dialeto do SQL Server para o SQLite do teste.
        $sql = str_replace(
            ['"PBS_PROMOFARMA_DADOS"."dbo".', 'CAST(GETDATE() AS DATE)'],
            ['', "date('now')"],
            $consulta->toSql(),
        );
        $linhas = $api->select($sql, $consulta->getBindings());

        // Pela IMPRESSAO_ETIQUETA_PLACA (bug) a requisição casaria com a linha 1 (PRODUTOS PV);
        // pelo ID casa com a linha 2, que é a certa.
        $this->assertCount(1, $linhas);
        $this->assertSame('ETIQUETAS DE GONDULA', $linhas[0]->DESCRICAO_PROMOCAO);
    }
}
