<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Troca as duas conexões do SQL Server por SQLite em memória, separados
 * (sqlsrv = ERP, sqlsrv_secondary = promofarma_api), e cria as tabelas:
 * as legadas à mão, as do gerador e da fila pelas migrations.
 */
trait BancoGerador
{
    protected function usarBancoGerador(): void
    {
        foreach (['sqlsrv', 'sqlsrv_secondary'] as $conexao) {
            config(["database.connections.{$conexao}" => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => false,
            ]]);
            DB::purge($conexao);
            DB::reconnect($conexao);
        }

        $this->criarTabelasErp();
        $this->criarTabelasApi();
    }

    private function criarTabelasErp(): void
    {
        $erp = Schema::connection('sqlsrv');

        foreach (['ETIQUETA_PLACAS_RESULTADO', 'ETIQUETA_PLACAS_RESULTADO_CONTROLE'] as $tabela) {
            $controle = $tabela === 'ETIQUETA_PLACAS_RESULTADO_CONTROLE';
            $erp->create($tabela, function (Blueprint $t) use ($controle) {
                if ($controle) {
                    $t->increments('ID_CONTROLE');
                    $t->integer('ID')->nullable();
                } else {
                    $t->increments('ID');
                }
                $t->decimal('IMPRESSAO_ETIQUETA_PLACA', 15, 0)->nullable();
                $t->text('REGISTRO_CONTROLE')->nullable();
                $t->integer('LOJA')->nullable();
                $t->integer('PRODUTO')->nullable();
                $t->integer('FAMILIA_PRODUTO')->nullable();
                $t->string('EAN', 20)->nullable();
                $t->string('DESCRICAO_REDUZIDA', 100)->nullable();
                $t->integer('ID_TEMPLATE')->nullable();
                $t->string('PROCFIT_TIPO', 50)->nullable();
                $t->integer('TOTAL_IMPRESSOES')->nullable();
                $t->decimal('PRECO_MAXIMO', 15, 2)->nullable();
                $t->decimal('PRECO_VENDA', 15, 2)->nullable();
                $t->decimal('PRECO_PROMOCAO', 15, 2)->nullable();
                $t->string('SUBTITULO_1', 100)->nullable();
                $t->string('SUBTITULO_2', 100)->nullable();
                $t->dateTime('DATA_INICIAL')->nullable();
                $t->dateTime('DATA_FINAL')->nullable();
                $t->string('LEVE', 20)->nullable();
                $t->string('PAGUE', 20)->nullable();
                $t->string('TITULO_PROMOCAO_2', 100)->nullable();
                $t->string('VALIDADE', 50)->nullable();
                $t->dateTime('DATA_VALIDADE_PRODUTO')->nullable();
                $t->string('TIPO_FOLHA', 50)->nullable();
                $t->string('COR_PLANO_FUNDO', 20)->nullable();
                $t->dateTime('CRIADO_EM')->nullable();
            });
        }
    }

    private function criarTabelasApi(): void
    {
        $api = Schema::connection('sqlsrv_secondary');

        // Tabelas existentes (colunas dos modelos atuais)
        $api->create('REQUISICOES_GERADOR_PLACAS', function (Blueprint $t) {
            $t->increments('REQUISICAO_GERADOR_PLACAS');
            $t->integer('TEMPLATE_ID')->nullable();
            $t->string('REQUISICAO', 50)->nullable();
            $t->string('DATA_REQUISICAO', 20)->nullable();
            $t->string('HORA_REQUISICAO', 10)->nullable();
            $t->integer('LOJA')->nullable();
            $t->string('PATH_PDF', 500)->nullable();
            $t->integer('TOTAL_PRODUTOS')->nullable();
            // Produção grava 'S' ao baixar (DownloadPdfQuery); pendente é nulo
            $t->string('DOWNLOAD_REALIZADO', 1)->nullable();
            $t->string('ORIGEM_IMPRESSAO', 20)->nullable();
        });
        $api->create('REQUISICOES_GERADOR_PLACAS_PRODUTOS', function (Blueprint $t) {
            $t->increments('REQUISICAO_GERADOR_PLACAS_IMAGEM');
            $t->integer('REQUISICAO_GERADOR_PLACAS')->nullable();
            $t->integer('PRODUTO')->nullable();
            $t->integer('FAMILIA')->nullable();
            $t->integer('ETIQUETA_PLACAS_RESULTADO_ID')->nullable();
        });
        $api->create('REQUISICOES_GERADOR_PLACA_CAMINHOS', function (Blueprint $t) {
            $t->increments('REQUISICAO_GERADOR_PLACA_CAMINHO');
            $t->integer('REQUISICAO_GERADOR_PLACAS')->nullable();
            $t->string('CAMINHO', 500)->nullable();
        });
        $api->create('LOG_IMPRESSOES_PLACAS', function (Blueprint $t) {
            $t->increments('id');
            $t->string('DATA_EXECUCAO', 20)->nullable();
            $t->text('COMANDO_EXECUTADO')->nullable();
        });

        // Tabelas novas (spec, seção 7) e fila/cache do Laravel: as mesmas
        // migrations que rodam em produção (database/migrations/gerador).
        Artisan::call('migrate', [
            '--database' => 'sqlsrv_secondary',
            '--path' => 'database/migrations/gerador',
            '--force' => true,
        ]);
    }
}
