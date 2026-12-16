<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Troca as duas conexões do SQL Server por SQLite em memória, separados
 * (sqlsrv = ERP, sqlsrv_secondary = promofarma_api), e cria as tabelas.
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

        // Models sem $connection (ex.: Logs) caem aqui; em produção LOG_IMPRESSOES_PLACAS fica em promofarma_api.
        config(['database.default' => 'sqlsrv_secondary']);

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
            $t->boolean('DOWNLOAD_REALIZADO')->default(false);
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

        // Tabelas novas (spec, seção 7)
        $api->create('GERADOR_LOJAS', function (Blueprint $t) {
            $t->integer('LOJA')->primary();
            $t->string('HORA_LIBERACAO', 8)->default('07:00');
            $t->string('ATIVA', 1)->default('S');
            $t->dateTime('ATUALIZADO_EM')->nullable();
        });
        $api->create('GERADOR_CICLOS', function (Blueprint $t) {
            $t->increments('CICLO_ID');
            $t->dateTime('INICIO')->nullable();
            $t->dateTime('FIM')->nullable();
            $t->integer('LOTES_PUBLICADOS')->default(0);
        });
        $api->create('GERADOR_NOTIFICACOES', function (Blueprint $t) {
            $t->increments('NOTIFICACAO_ID');
            $t->integer('LOJA');
            $t->string('MODO', 20);
            $t->string('TIPO', 20);
            $t->string('STATUS', 20);
            $t->dateTime('CRIADA_EM')->nullable();
            $t->dateTime('ENVIADA_EM')->nullable();
            $t->integer('TENTATIVAS')->default(0);
            $t->text('ERRO_MSG')->nullable();
            $t->string('RESPOSTA', 200)->nullable();
        });
        $api->create('GERADOR_LOTES', function (Blueprint $t) {
            $t->increments('LOTE_ID');
            $t->decimal('LOTE_ERP', 15, 0);
            $t->integer('LOJA');
            $t->string('ORIGEM', 20);
            $t->integer('CICLO_ID')->nullable();
            $t->string('MODO', 20);
            $t->string('STATUS', 20)->default('PENDENTE');
            $t->date('LIBERAR_A_PARTIR')->nullable();
            $t->integer('TENTATIVAS')->default(0);
            $t->text('ERRO_MSG')->nullable();
            $t->dateTime('PUBLICADO_EM')->nullable();
            $t->dateTime('PREPARADO_EM')->nullable();
            $t->dateTime('LIBERADO_EM')->nullable();
            $t->integer('NOTIFICACAO_ID')->nullable();
            $t->unique(['LOTE_ERP', 'LOJA', 'ORIGEM', 'MODO']);
            $t->index(['STATUS', 'LOJA']);
        });
        $api->create('GERADOR_GONDOLA_VIGENTE', function (Blueprint $t) {
            $t->integer('LOJA');
            $t->integer('PRODUTO');
            $t->integer('ID_TEMPLATE');
            $t->decimal('PRECO_VENDA', 15, 2)->nullable();
            $t->dateTime('LIBERADO_EM')->nullable();
            $t->integer('NOTIFICACAO_ID')->nullable();
            $t->primary(['LOJA', 'PRODUTO', 'ID_TEMPLATE']);
        });
        $api->create('GERADOR_LOTE_REQUISICOES', function (Blueprint $t) {
            $t->integer('LOTE_ID');
            $t->integer('REQUISICAO_GERADOR_PLACAS');
        });

        // Tabelas da fila do Laravel
        $api->create('jobs', function (Blueprint $t) {
            $t->id();
            $t->string('queue')->index();
            $t->longText('payload');
            $t->unsignedTinyInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });
        $api->create('job_batches', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('name');
            $t->integer('total_jobs');
            $t->integer('pending_jobs');
            $t->integer('failed_jobs');
            $t->longText('failed_job_ids');
            $t->mediumText('options')->nullable();
            $t->integer('cancelled_at')->nullable();
            $t->integer('created_at');
            $t->integer('finished_at')->nullable();
        });
        $api->create('failed_jobs', function (Blueprint $t) {
            $t->id();
            $t->string('uuid')->unique();
            $t->text('connection');
            $t->text('queue');
            $t->longText('payload');
            $t->longText('exception');
            $t->timestamp('failed_at')->useCurrent();
        });
        $api->create('cache', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->integer('expiration');
        });
        $api->create('cache_locks', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->string('owner');
            $t->integer('expiration');
        });
    }
}
