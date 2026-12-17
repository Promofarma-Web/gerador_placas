<?php

/*
 * Gera o SQL (SQL Server) das migrations de database/migrations/gerador/ sem
 * conectar em banco nenhum: aponta a conexão sqlsrv_secondary para um host falso
 * e roda cada up() dentro de pretend(). A saída vai para o SSMS ou para conferir
 * contra database/sql/010_tabelas_gerador.sql.
 *
 *   docker run --rm -u "$(id -u):$(id -g)" -e APP_ENV=local -v "$PWD:/app" -w /app \
 *     composer:2 php scripts/sql-das-migrations.php > database/sql/010_tabelas_gerador.migrations-pretend.sql
 *
 * As consultas de hasTable() não saem (no pretend elas "não acham" a tabela, por
 * isso a saída é sempre o CREATE completo, sem os IF NOT EXISTS do 010).
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config(['database.connections.sqlsrv_secondary' => [
    'driver' => 'sqlsrv', 'host' => '127.0.0.1', 'port' => '1', 'database' => 'PROMOFARMA_API',
    'username' => 'pretend', 'password' => 'pretend', 'prefix' => '',
]]);
DB::purge('sqlsrv_secondary');
$conexao = DB::connection('sqlsrv_secondary');

$arquivos = glob(__DIR__.'/../database/migrations/gerador/*.php');
sort($arquivos);

foreach ($arquivos as $arquivo) {
    $migration = require $arquivo;
    echo '-- ===== '.basename($arquivo)." =====\n";
    foreach ($conexao->pretend(fn () => $migration->up()) as $consulta) {
        $sql = $consulta['query'];
        if (stripos($sql, 'select') === 0 && stripos($sql, 'object_id') !== false) {
            continue; // hasTable()
        }
        echo rtrim($sql, ';').";\n";
    }
}
