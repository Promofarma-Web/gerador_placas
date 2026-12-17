<?php

namespace Tests\Feature\Gerador;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BancoGerador;
use Tests\TestCase;

/**
 * As migrations de database/migrations/gerador/ (espelho do 010_tabelas_gerador.sql)
 * rodam na conexão sqlsrv_secondary, podem rodar de novo sem erro e o down() desfaz.
 */
class MigrationsGeradorTest extends TestCase
{
    use BancoGerador;

    private const TABELAS = [
        'GERADOR_LOJAS', 'GERADOR_CICLOS', 'GERADOR_NOTIFICACOES', 'GERADOR_LOTES',
        'GERADOR_GONDOLA_VIGENTE', 'GERADOR_LOTE_REQUISICOES',
        'jobs', 'job_batches', 'failed_jobs', 'cache', 'cache_locks',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->usarBancoGerador();
    }

    /** @return list<Migration> */
    private function migrations(): array
    {
        $arquivos = glob(database_path('migrations/gerador/*.php'));
        sort($arquivos);

        return array_map(fn (string $arquivo) => require $arquivo, $arquivos);
    }

    public function test_cria_as_tabelas_so_na_conexao_do_gerador(): void
    {
        $api = Schema::connection('sqlsrv_secondary');
        foreach (self::TABELAS as $tabela) {
            $this->assertTrue($api->hasTable($tabela), $tabela);
            $this->assertFalse(Schema::connection('sqlsrv')->hasTable($tabela), $tabela);
        }

        $indices = array_column($api->getIndexes('GERADOR_LOTES'), 'name');
        foreach (['uq_gerador_lotes_chave', 'ix_gerador_lotes_status_loja', 'ix_gerador_lotes_publicado_em', 'ix_gerador_lotes_notificacao'] as $nome) {
            $this->assertContains($nome, array_map('strtolower', $indices));
        }
    }

    public function test_up_de_novo_nao_falha_e_down_desfaz(): void
    {
        $migrations = $this->migrations();
        $this->assertCount(2, $migrations);

        foreach ($migrations as $migration) {
            $migration->up();
        }

        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }
        foreach (self::TABELAS as $tabela) {
            $this->assertFalse(Schema::connection('sqlsrv_secondary')->hasTable($tabela), $tabela);
        }

        foreach ($migrations as $migration) {
            $migration->up();
        }
        foreach (self::TABELAS as $tabela) {
            $this->assertTrue(Schema::connection('sqlsrv_secondary')->hasTable($tabela), $tabela);
        }
    }

    public function test_down_bloqueado_em_producao_e_tabelas_ficam(): void
    {
        $this->app['env'] = 'production';

        foreach (array_reverse($this->migrations()) as $migration) {
            try {
                $migration->down();
                $this->fail('down() deveria ser bloqueado em produção.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('bloqueado em produção', $e->getMessage());
            }
        }

        foreach (self::TABELAS as $tabela) {
            $this->assertTrue(Schema::connection('sqlsrv_secondary')->hasTable($tabela), $tabela);
        }
    }

    public function test_defaults_do_010(): void
    {
        $api = Schema::connection('sqlsrv_secondary')->getConnection();
        $api->table('GERADOR_LOJAS')->insert(['LOJA' => 8]);
        $api->table('GERADOR_LOTES')->insert(['LOTE_ERP' => 1, 'LOJA' => 8, 'ORIGEM' => 'PLACA', 'MODO' => 'SOMBRA']);

        $loja = $api->table('GERADOR_LOJAS')->first();
        $this->assertSame('07:00', substr($loja->HORA_LIBERACAO, 0, 5));
        $this->assertSame('S', $loja->ATIVA);
        $this->assertNotNull($loja->ATUALIZADO_EM);

        $lote = $api->table('GERADOR_LOTES')->first();
        $this->assertSame('PENDENTE', $lote->STATUS);
        $this->assertSame(0, (int) $lote->TENTATIVAS);
    }
}
