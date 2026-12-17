<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fila e cache do Laravel na conexão do gerador (config/queue.php e
 * config/cache.php: jobs, job_batches, failed_jobs, cache, cache_locks).
 *
 * Mesma forma das migrations padrão (database/migrations/0001_01_01_*), que
 * rodam na conexão default (o ERP) e não aqui. Espelho da parte final de
 * database/sql/010_tabelas_gerador.sql: os dois andam juntos.
 *
 * Exceção: failed_at em datetime2(3) com DEFAULT SYSDATETIME(), não datetime.
 * O Laravel grava 'Y-m-d H:i:s.v' e o login em português lê isso em datetime
 * como ano-dia-mês. jobs/job_batches usam int (Unix), sem o problema.
 *
 * Só cria o que não existe. Rodar com:
 *   php artisan migrate --database=sqlsrv_secondary --path=database/migrations/gerador
 */
return new class extends Migration
{
    protected $connection = 'sqlsrv_secondary';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);
        $sqlServer = DB::connection($this->connection)->getDriverName() === 'sqlsrv';

        if (! $schema->hasTable('jobs')) {
            $schema->create('jobs', function (Blueprint $t) use ($sqlServer) {
                $t->bigIncrements('id');
                $t->string('queue')->index();
                $t->longText('payload');
                $t->unsignedTinyInteger('attempts');
                $t->unsignedInteger('reserved_at')->nullable();
                $t->unsignedInteger('available_at');
                $t->unsignedInteger('created_at');
                if ($sqlServer) {
                    $t->primary('id', 'jobs_id_primary');
                }
            });
        }

        if (! $schema->hasTable('job_batches')) {
            $schema->create('job_batches', function (Blueprint $t) {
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
        }

        if (! $schema->hasTable('failed_jobs')) {
            $schema->create('failed_jobs', function (Blueprint $t) use ($sqlServer) {
                $t->bigIncrements('id');
                $t->string('uuid')->unique();
                $t->text('connection');
                $t->text('queue');
                $t->longText('payload');
                $t->longText('exception');
                $failedAt = $t->dateTime('failed_at', 3);
                if ($sqlServer) {
                    $t->primary('id', 'failed_jobs_id_primary');
                } else {
                    $failedAt->default(new Expression('CURRENT_TIMESTAMP'));
                }
            });
            if ($sqlServer) {
                DB::connection($this->connection)->statement(
                    'ALTER TABLE [failed_jobs] ADD CONSTRAINT [DF_failed_jobs_failed_at] DEFAULT (SYSDATETIME()) FOR [failed_at]'
                );
            }
        }

        if (! $schema->hasTable('cache')) {
            $schema->create('cache', function (Blueprint $t) {
                $t->string('key')->primary();
                $t->mediumText('value');
                $t->bigInteger('expiration')->index();
            });
        }

        if (! $schema->hasTable('cache_locks')) {
            $schema->create('cache_locks', function (Blueprint $t) {
                $t->string('key')->primary();
                $t->string('owner');
                $t->bigInteger('expiration')->index();
            });
        }
    }

    public function down(): void
    {
        // Rollback apaga as tabelas COM os dados da fila e do histórico. Em
        // produção, nunca por comando: a volta atrás é o 099 (sem remoção).
        if (app()->isProduction()) {
            throw new RuntimeException('Rollback desta migration bloqueado em produção: use database/sql/099_volta_atras.sql.');
        }

        $schema = Schema::connection($this->connection);
        foreach (['cache_locks', 'cache', 'failed_jobs', 'job_batches', 'jobs'] as $tabela) {
            $schema->dropIfExists($tabela);
        }
    }
};
