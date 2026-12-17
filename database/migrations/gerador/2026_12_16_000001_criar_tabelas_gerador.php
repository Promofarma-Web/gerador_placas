<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tabelas da fila do gerador em PROMOFARMA_API (spec, seção 7).
 *
 * Fonte de verdade do esquema. database/sql/010_tabelas_gerador.sql é a rota
 * SSMS equivalente: os dois andam juntos (mesmos nomes de tabela, coluna,
 * constraint e índice).
 *
 * Fica fora de database/migrations/ de propósito: o `migrate` comum roda na
 * conexão default (o ERP). Rodar com:
 *   php artisan migrate --database=sqlsrv_secondary --path=database/migrations/gerador
 *
 * Só cria o que não existe (o 010 pode já ter rodado pelo SSMS). Decisões
 * de tipo: ver o cabeçalho do 010 (datetime2(3), time(0), varchar sem CHECK).
 * No SQL Server, o que o Blueprint não expressa (nome de DEFAULT, índice com
 * INCLUDE) vai por SQL; no SQLite dos testes, o equivalente simples.
 */
return new class extends Migration
{
    protected $connection = 'sqlsrv_secondary';

    public function up(): void
    {
        $this->criar('GERADOR_LOJAS', function (Blueprint $t) {
            $t->integer('LOJA');
            $t->rawColumn('HORA_LIBERACAO', 'time(0)');
            $t->rawColumn('ATIVA', 'char(1)')->nullable();
            $t->dateTime('ATUALIZADO_EM', 3)->nullable();
            $t->primary('LOJA', 'PK_GERADOR_LOJAS');
        }, padroes: [
            ['HORA_LIBERACAO', 'DF_GERADOR_LOJAS_HORA', "('07:00')", '07:00'],
            ['ATIVA', 'DF_GERADOR_LOJAS_ATIVA', "('S')", 'S'],
            ['ATUALIZADO_EM', 'DF_GERADOR_LOJAS_ATUALIZADO', '(SYSDATETIME())', new Expression('CURRENT_TIMESTAMP')],
        ]);

        $this->criar('GERADOR_CICLOS', function (Blueprint $t) {
            $t->increments('CICLO_ID');
            $t->dateTime('INICIO', 3)->nullable();
            $t->dateTime('FIM', 3)->nullable();
            $t->integer('LOTES_PUBLICADOS');
            $this->chaveIdentity($t, 'CICLO_ID', 'PK_GERADOR_CICLOS');
        }, padroes: [
            ['LOTES_PUBLICADOS', 'DF_GERADOR_CICLOS_LOTES', '(0)', 0],
        ], indices: [
            // Vigia: último ciclo fechado (ORDER BY FIM DESC); LotesLiberaveis: primeiro ciclo com INICIO >= H
            ['IX_GERADOR_CICLOS_INICIO', ['INICIO'], ['FIM']],
            ['IX_GERADOR_CICLOS_FIM', ['FIM'], []],
        ]);

        // STATUS: MONTANDO, ENVIADA, ERRO, ENVIO_INCERTO, VAZIA, SOMBRA, DESFEITA (sem CHECK)
        $this->criar('GERADOR_NOTIFICACOES', function (Blueprint $t) {
            $t->increments('NOTIFICACAO_ID');
            $t->integer('LOJA');
            $t->rawColumn('MODO', 'varchar(20)');
            $t->rawColumn('TIPO', 'varchar(20)');
            $t->rawColumn('STATUS', 'varchar(20)');
            $t->dateTime('CRIADA_EM', 3)->nullable();
            $t->dateTime('ENVIADA_EM', 3)->nullable();
            $t->integer('TENTATIVAS');
            $t->text('ERRO_MSG')->nullable();
            $t->string('RESPOSTA', 200)->nullable();
            $this->chaveIdentity($t, 'NOTIFICACAO_ID', 'PK_GERADOR_NOTIFICACOES');
        }, padroes: [
            ['CRIADA_EM', 'DF_GERADOR_NOTIFICACOES_CRIADA', '(SYSDATETIME())', new Expression('CURRENT_TIMESTAMP')],
            ['TENTATIVAS', 'DF_GERADOR_NOTIFICACOES_TENTATIVAS', '(0)', 0],
        ], indices: [
            // Despachante e vigia: STATUS + CRIADA_EM; notificação da manhã por loja: LOJA + CRIADA_EM
            ['IX_GERADOR_NOTIFICACOES_STATUS', ['STATUS', 'CRIADA_EM'], ['LOJA', 'MODO', 'TIPO', 'TENTATIVAS']],
            ['IX_GERADOR_NOTIFICACOES_LOJA', ['LOJA', 'CRIADA_EM'], ['MODO', 'TIPO', 'STATUS']],
        ]);

        // A fila e o histórico (1 linha por lote do ERP × loja × origem × modo).
        // STATUS: PENDENTE, PREPARANDO, PREPARADO, LIBERADO, SUBSTITUIDO, SEM_ITENS, ERRO (sem CHECK)
        $this->criar('GERADOR_LOTES', function (Blueprint $t) {
            $t->increments('LOTE_ID');
            $t->rawColumn('LOTE_ERP', 'numeric(15, 0)'); // ETIQUETA_PLACAS_RESULTADO.IMPRESSAO_ETIQUETA_PLACA
            $t->integer('LOJA');
            $t->rawColumn('ORIGEM', 'varchar(20)'); // GONDOLA | PLACA | PROMOCLUBE
            $t->integer('CICLO_ID')->nullable();
            $t->rawColumn('MODO', 'varchar(20)'); // SOMBRA | PRODUCAO
            $t->rawColumn('STATUS', 'varchar(20)');
            $t->date('LIBERAR_A_PARTIR')->nullable();
            $t->integer('TENTATIVAS');
            $t->text('ERRO_MSG')->nullable();
            $t->dateTime('PUBLICADO_EM', 3)->nullable();
            $t->dateTime('PREPARADO_EM', 3)->nullable();
            $t->dateTime('LIBERADO_EM', 3)->nullable();
            $t->integer('NOTIFICACAO_ID')->nullable();
            $this->chaveIdentity($t, 'LOTE_ID', 'PK_GERADOR_LOTES');
            $t->unique(['LOTE_ERP', 'LOJA', 'ORIGEM', 'MODO'], 'UQ_GERADOR_LOTES_CHAVE');
            $t->foreign('CICLO_ID', 'FK_GERADOR_LOTES_CICLO')->references('CICLO_ID')->on('GERADOR_CICLOS');
            $t->foreign('NOTIFICACAO_ID', 'FK_GERADOR_LOTES_NOTIFICACAO')->references('NOTIFICACAO_ID')->on('GERADOR_NOTIFICACOES');
        }, padroes: [
            ['STATUS', 'DF_GERADOR_LOTES_STATUS', "('PENDENTE')", 'PENDENTE'],
            ['TENTATIVAS', 'DF_GERADOR_LOTES_TENTATIVAS', '(0)', 0],
        ], indices: [
            // Despachante: STATUS + LOJA (spec 7); vigia: PUBLICADO_EM; liberação/envio: NOTIFICACAO_ID
            ['IX_GERADOR_LOTES_STATUS_LOJA', ['STATUS', 'LOJA'], ['MODO', 'TENTATIVAS', 'NOTIFICACAO_ID', 'PUBLICADO_EM', 'LIBERAR_A_PARTIR']],
            ['IX_GERADOR_LOTES_PUBLICADO_EM', ['PUBLICADO_EM'], ['LOJA', 'STATUS', 'MODO']],
            ['IX_GERADOR_LOTES_NOTIFICACAO', ['NOTIFICACAO_ID'], ['STATUS']],
        ]);

        // Último preço de gôndola liberado (só MODO = PRODUCAO)
        $this->criar('GERADOR_GONDOLA_VIGENTE', function (Blueprint $t) {
            $t->integer('LOJA');
            $t->integer('PRODUTO');
            $t->integer('ID_TEMPLATE');
            $t->decimal('PRECO_VENDA', 15, 2)->nullable();
            $t->dateTime('LIBERADO_EM', 3)->nullable();
            $t->integer('NOTIFICACAO_ID')->nullable();
            $t->primary(['LOJA', 'PRODUTO', 'ID_TEMPLATE'], 'PK_GERADOR_GONDOLA_VIGENTE');
        });

        // Lote × requisição (N:N)
        $this->criar('GERADOR_LOTE_REQUISICOES', function (Blueprint $t) {
            $t->integer('LOTE_ID');
            $t->integer('REQUISICAO_GERADOR_PLACAS');
            $t->primary(['LOTE_ID', 'REQUISICAO_GERADOR_PLACAS'], 'PK_GERADOR_LOTE_REQUISICOES');
            $t->foreign('LOTE_ID', 'FK_GERADOR_LOTE_REQUISICOES_LOTE')->references('LOTE_ID')->on('GERADOR_LOTES');
        }, indices: [
            ['IX_GERADOR_LOTE_REQUISICOES_REQ', ['REQUISICAO_GERADOR_PLACAS'], []],
        ]);
    }

    public function down(): void
    {
        // Rollback apaga as tabelas COM os dados da fila e do histórico. Em
        // produção, nunca por comando: a volta atrás é o 099 (sem remoção).
        if (app()->isProduction()) {
            throw new RuntimeException('Rollback desta migration bloqueado em produção: use database/sql/099_volta_atras.sql.');
        }

        $schema = Schema::connection($this->connection);
        foreach (['GERADOR_LOTE_REQUISICOES', 'GERADOR_GONDOLA_VIGENTE', 'GERADOR_LOTES',
            'GERADOR_NOTIFICACOES', 'GERADOR_CICLOS', 'GERADOR_LOJAS'] as $tabela) {
            $schema->dropIfExists($tabela);
        }
    }

    private function sqlServer(): bool
    {
        return DB::connection($this->connection)->getDriverName() === 'sqlsrv';
    }

    /**
     * No SQL Server o increments() vira "int identity" e a PK entra com nome
     * (PK_...). No SQLite o increments() já é a chave ("integer primary key
     * autoincrement") e uma segunda PK daria erro.
     */
    private function chaveIdentity(Blueprint $t, string $coluna, string $nome): void
    {
        if ($this->sqlServer()) {
            $t->primary($coluna, $nome);
        }
    }

    /**
     * Cria a tabela só se ainda não existir.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: mixed}>  $padroes  [coluna, nome do DEFAULT, expressão no SQL Server, valor no SQLite]
     * @param  list<array{0: string, 1: list<string>, 2: list<string>}>  $indices  [nome, colunas, INCLUDE]
     */
    private function criar(string $tabela, Closure $colunas, array $padroes = [], array $indices = []): void
    {
        $schema = Schema::connection($this->connection);
        if ($schema->hasTable($tabela)) {
            return;
        }

        $sqlServer = $this->sqlServer();

        $schema->create($tabela, function (Blueprint $t) use ($colunas, $padroes, $indices, $sqlServer) {
            $colunas($t);

            if ($sqlServer) {
                return;
            }
            foreach ($padroes as [$coluna, , , $valor]) {
                collect($t->getColumns())->firstWhere('name', $coluna)->default($valor);
            }
            foreach ($indices as [$nome, $chave]) {
                $t->index($chave, $nome);
            }
        });

        if (! $sqlServer) {
            return;
        }

        $db = DB::connection($this->connection);
        foreach ($padroes as [$coluna, $nome, $expressao]) {
            $db->statement("ALTER TABLE [{$tabela}] ADD CONSTRAINT [{$nome}] DEFAULT {$expressao} FOR [{$coluna}]");
        }
        foreach ($indices as [$nome, $chave, $incluir]) {
            $sql = "CREATE NONCLUSTERED INDEX [{$nome}] ON [{$tabela}] (".$this->colunas($chave).')';
            if ($incluir !== []) {
                $sql .= ' INCLUDE ('.$this->colunas($incluir).')';
            }
            $db->statement($sql);
        }
    }

    /** @param  list<string>  $colunas */
    private function colunas(array $colunas): string
    {
        return implode(', ', array_map(fn (string $c) => "[{$c}]", $colunas));
    }
};
