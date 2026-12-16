<?php

declare(strict_types=1);

namespace App\Gerador;

use App\Dto\Payload;
use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\Modo;
use App\Enums\Gerador\NotificacaoStatus;
use App\Enums\Gerador\NotificacaoTipo;
use App\Enums\PrintOrigin;
use App\Enums\TypePages;
use App\Models\Gerador\GeradorGondolaVigente;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use App\Models\Logs;
use App\Models\RequestGeneratorImage;
use App\Services\Generetor\BatchLabelGenerator;
use App\Services\RequestLogger\RequestLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Monta a liberação de uma loja (spec 8.5, passos 1 a 4): reserva os lotes liberáveis numa notificação
 * MONTANDO, consolida as linhas, gera os PDFs e grava REQUISICOES_* e GERADOR_LOTE_REQUISICOES.
 *
 * Não envia nada: o envio é só do EnvioNotificacao, chamado pelo job depois que tudo aqui foi gravado.
 * O BatchLabelGenerator é chamado sempre com isSend = false, para nunca disparar os eventos antigos
 * (os listeners deles notificam a loja sem a trava dupla).
 */
class MontadorLoja
{
    /** Limite de parâmetros do SQL Server é 2.100: blocos de 2.000 */
    private const BLOCO = 2000;

    /** Linhas por INSERT de duas colunas (2 × 1.000 = 2.000 parâmetros) */
    private const BLOCO_INSERT = 1000;

    public function __construct(
        private readonly LoteQuery $query,
        private readonly Consolidador $consolidador,
        private readonly PayloadBuilder $builder,
        private readonly Folhas $folhas,
        private readonly BatchLabelGenerator $gerador,
        private readonly RequestLogger $requestLogger,
        private readonly LotesLiberaveis $liberaveis,
    ) {
    }

    /**
     * Cria a notificação MONTANDO e grava o NOTIFICACAO_ID nos lotes liberáveis da loja (spec 8.4),
     * numa transação em sqlsrv_secondary. Se o UPDATE não pegar nenhum lote (outro worker chegou antes),
     * desfaz tudo e devolve null: a notificação não chega a existir.
     */
    public function reservar(int $loja, CarbonImmutable $agora): ?GeradorNotificacao
    {
        $modo = Modo::atual();
        $tipos = $this->liberaveis->daLoja($loja, $agora);
        $agora = $agora->setTimezone((string) config('app.timezone'));

        if ($tipos->isEmpty()) {
            return null;
        }

        $conexao = DB::connection('sqlsrv_secondary');
        $conexao->beginTransaction();

        try {
            $n = GeradorNotificacao::create([
                'LOJA' => $loja,
                'MODO' => $modo,
                'TIPO' => $this->tipoDe($tipos),
                'STATUS' => NotificacaoStatus::MONTANDO,
                'CRIADA_EM' => $agora,
                'TENTATIVAS' => 0,
            ]);

            $reservados = 0;
            foreach ($tipos->keys()->chunk(self::BLOCO) as $bloco) {
                $reservados += GeradorLote::query()
                    ->whereIn('LOTE_ID', $bloco->values()->all())
                    ->where('LOJA', $loja)
                    ->whereNull('NOTIFICACAO_ID')
                    ->where('STATUS', LoteStatus::PREPARADO->value)
                    ->update(['NOTIFICACAO_ID' => $n->NOTIFICACAO_ID]);
            }

            if ($reservados === 0) {
                $conexao->rollBack();

                return null;
            }

            /** Reserva parcial (outro worker levou parte): o tipo vem só dos lotes que ficaram */
            if ($reservados < $tipos->count()) {
                $meus = GeradorLote::query()->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)->pluck('LOTE_ID')->map(fn ($id): int => (int) $id);
                $n->update(['TIPO' => $this->tipoDe($tipos->only($meus->all()))]);
            }

            $conexao->commit();
        } catch (Throwable $e) {
            $conexao->rollBack();

            throw $e;
        }

        return $n;
    }

    /**
     * Consolida as linhas dos lotes reservados, gera os PDFs (fora de transação, em pasta provisória) e
     * grava tudo numa transação curta em sqlsrv_secondary: REQUISICOES_* (RequestLogger, ORIGEM_IMPRESSAO
     * da config), caminhos, GERADOR_LOTE_REQUISICOES, o log M3 e os lotes SUBSTITUIDO/SEM_ITENS. Uma falha
     * não deixa requisição órfã (os PDFs gerados ficam na pasta provisória, como prevê a spec 8.5).
     *
     * Em sombra: PDFs em config('gerador.sombra_dir')/img, sem REQUISICOES_*, sem ligação e sem log M3.
     *
     * @return array{
     *     registros: list<array{requisicao: ?int, paths: list<string>, folhas: Collection, gondola: list<array>}>,
     *     gondola: list<array{PRODUTO: int, ID_TEMPLATE: int, PRECO_VENDA: ?string}>,
     *     metricas: array{imagens_cache: int, imagens_api: int, pdfs: int, ciclo_id: ?int},
     * }
     */
    public function montar(GeradorNotificacao $n): array
    {
        $lotes = GeradorLote::query()
            ->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)
            ->where('STATUS', LoteStatus::PREPARADO->value)
            ->orderBy('LOTE_ID')
            ->get();

        $linhas = $this->linhasComLote($lotes);
        $consolidacao = $this->consolidador->consolidar($linhas, $this->vigente((int) $n->LOJA, $linhas), CarbonImmutable::now());

        $comLinhas = $linhas->pluck('LOTE_ID')->unique()->flip();
        $semItens = $lotes->reject(fn (GeradorLote $l): bool => $comLinhas->has((int) $l->LOTE_ID))->map(fn (GeradorLote $l): int => (int) $l->LOTE_ID)->values()->all();
        $substituidos = $consolidacao->lotesSubstituidos($lotes->filter(fn (GeradorLote $l): bool => $comLinhas->has((int) $l->LOTE_ID))->values());

        $grupos = $this->builder->grupos($consolidacao->linhas)->values();
        $payloads = $grupos->map(fn (Collection $grupo): Payload => $this->builder->payload($grupo))->all();

        /** As imagens vêm do cache aquecido pelo PrepararLote; o que faltar é baixado aqui, fora da transação */
        $aquecimento = $payloads === [] ? ['cached' => 0, 'downloaded' => 0, 'failed' => 0, 'falhas' => []] : $this->gerador->image->aquecer($payloads);
        if ($aquecimento['failed'] > 0) {
            $chave = array_key_first($aquecimento['falhas']);

            throw new RuntimeException(sprintf('%d imagem(ns) falharam (ex.: %s): %s', $aquecimento['failed'], $chave, $aquecimento['falhas'][$chave]));
        }

        $conexao = DB::connection('sqlsrv_secondary');
        $registros = $n->MODO === Modo::PRODUCAO
            ? $this->gravarProducao($conexao, $n, $grupos, $payloads, $substituidos, $semItens)
            : $this->gerarSombra($conexao, $n, $grupos, $payloads, $substituidos, $semItens);

        return [
            'registros' => $registros,
            'gondola' => collect($registros)->flatMap(fn (array $r): array => $r['gondola'])->values()->all(),
            'metricas' => [
                'imagens_cache' => (int) $aquecimento['cached'],
                'imagens_api' => (int) $aquecimento['downloaded'],
                'pdfs' => collect($registros)->sum(fn (array $r): int => count($r['paths'])),
                'ciclo_id' => $lotes->max('CICLO_ID') === null ? null : (int) $lotes->max('CICLO_ID'),
            ],
        ];
    }

    /**
     * Falha antes do envio: devolve os lotes à fila (NOTIFICACAO_ID nulo) e marca a notificação DESFEITA,
     * status que o EnvioNotificacao nunca envia (não depende do EXISTS da reivindicação nem do isolamento).
     * Só mexe em notificação ainda MONTANDO. ERRO fica só para recusa definitiva do serviço (4xx), que é reenviável.
     */
    public function desfazer(GeradorNotificacao $n, Throwable|string $motivo): void
    {
        $mensagem = $motivo instanceof Throwable ? get_class($motivo).': '.$motivo->getMessage() : $motivo;

        DB::connection('sqlsrv_secondary')->transaction(function () use ($n, $mensagem): void {
            $marcada = GeradorNotificacao::query()
                ->whereKey($n->NOTIFICACAO_ID)
                ->where('STATUS', NotificacaoStatus::MONTANDO->value)
                ->increment('TENTATIVAS', 1, [
                    'STATUS' => NotificacaoStatus::DESFEITA->value,
                    'ERRO_MSG' => mb_substr($mensagem, 0, 4000),
                ]);

            if ($marcada !== 1) {
                return;
            }

            /*
             * Os lotes voltam para a fila contando a tentativa: uma falha permanente na montagem
             * não fica em laço o dia todo. Ao chegar em gerador.tentativas_max, o lote vira ERRO
             * (a reserva só pega PREPARADO).
             */
            $ids = GeradorLote::query()
                ->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)
                ->where('STATUS', LoteStatus::PREPARADO->value)
                ->pluck('LOTE_ID')
                ->map(fn ($id): int => (int) $id);
            $erroLote = mb_substr('Liberação falhou: '.$mensagem, 0, 1000);

            foreach ($ids->chunk(self::BLOCO) as $bloco) {
                GeradorLote::query()
                    ->whereIn('LOTE_ID', $bloco->values()->all())
                    ->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)
                    ->increment('TENTATIVAS', 1, ['NOTIFICACAO_ID' => null, 'ERRO_MSG' => $erroLote]);

                GeradorLote::query()
                    ->whereIn('LOTE_ID', $bloco->values()->all())
                    ->whereNull('NOTIFICACAO_ID')
                    ->where('STATUS', LoteStatus::PREPARADO->value)
                    ->where('TENTATIVAS', '>=', (int) config('gerador.tentativas_max'))
                    ->update(['STATUS' => LoteStatus::ERRO->value]);
            }
        });

        $n->refresh();
        Log::warning('gerador.liberar.desfeita', ['notificacao_id' => $n->NOTIFICACAO_ID, 'loja' => (int) $n->LOJA, 'erro' => $mensagem]);
    }

    /** A notificação já tem requisições gravadas (montar terminou): só falta enviar */
    public function montada(GeradorNotificacao $n): bool
    {
        return DB::connection('sqlsrv_secondary')
            ->table('GERADOR_LOTE_REQUISICOES as LR')
            ->join('GERADOR_LOTES as L', 'L.LOTE_ID', '=', 'LR.LOTE_ID')
            ->where('L.NOTIFICACAO_ID', $n->NOTIFICACAO_ID)
            ->exists();
    }

    /**
     * Produção em duas fases, para a transação não segurar locks durante a geração dos PDFs (RCSI desligado
     * no promofarma_api: leitores de REQUISICOES_* — /download, PdfByStoreQuery, passo do job do ERP —
     * esperariam a geração inteira):
     *
     * 1. Fora de transação: gera os PDFs de cada grupo numa pasta provisória da notificação
     *    (gerador.montando_dir/{NOTIFICACAO_ID}/{grupo}/img), com requisição 0 no nome.
     * 2. Numa transação curta: REQUISICOES_* (RequestLogger), move cada PDF para public/img com o nome de
     *    sempre (print-data-loja-tipo-REQUISICAO[-N]_YmdHis.pdf — o que CAMINHO, PATH_PDF, /download e
     *    a notificação esperam), caminhos, GERADOR_LOTE_REQUISICOES, log M3, lotes e confirmarPosse.
     *
     * Se a transação falhar antes do commit, os PDFs já movidos voltam para a pasta provisória: public/img
     * não fica com arquivo de requisição desfeita. A pasta provisória fica no disco (órfãos aceitos, não
     * são apagados aqui); um retry gera tudo de novo, com requisições e nomes novos.
     *
     * @param Collection<int, Collection<int, object>> $grupos
     * @param list<Payload>                            $payloads
     */
    private function gravarProducao(Connection $conexao, GeradorNotificacao $n, Collection $grupos, array $payloads, array $substituidos, array $semItens): array
    {
        if ($conexao->transactionLevel() > 0 || DB::connection()->transactionLevel() > 0) {
            throw new LogicException('MontadorLoja: os PDFs não podem ser gerados dentro de uma transação');
        }

        $provisorios = $this->gerarProvisorios($n, $grupos, $payloads);

        /** @var array<string, string> $movidos destino em public/img => origem provisória */
        $movidos = [];
        $fechado = false;

        try {
            $registros = $conexao->transaction(function () use ($conexao, $n, $grupos, $payloads, $substituidos, $semItens, $provisorios, &$movidos, &$fechado): array {
                $registros = $this->gravarRequisicoes($conexao, $n, $grupos, $payloads, $provisorios, $movidos);

                $this->marcarLotes($n, $substituidos, $semItens);
                $this->confirmarPosse($n);
                // Daqui em diante só o commit: se ele falhar, não se sabe se gravou, e os PDFs ficam em public/img
                $fechado = true;

                return $registros;
            });
        } catch (Throwable $e) {
            if (! $fechado) {
                $this->devolverProvisorios($n, $movidos);
            }

            throw $e;
        }

        return $registros;
    }

    /**
     * Fase 1, fora de transação: um PDF (ou mais, -N) por grupo na pasta provisória do grupo.
     * Requisição só em memória, com número 0 (nenhuma requisição real tem 0): o nome final troca só esse número.
     *
     * @return list<array{dir: string, paths: list<string>}>
     */
    private function gerarProvisorios(GeradorNotificacao $n, Collection $grupos, array $payloads): array
    {
        $publica = app()->publicPath();
        $provisorios = [];

        try {
            foreach ($grupos as $i => $grupo) {
                // Uma pasta por grupo: dois grupos do mesmo tipo no mesmo segundo teriam o mesmo nome provisório
                $raiz = rtrim((string) config('gerador.montando_dir'), '/').'/'.(int) $n->NOTIFICACAO_ID.'/'.$i;
                app()->usePublicPath($raiz);

                $ficticia = (new RequestGeneratorImage())->forceFill([
                    'REQUISICAO_GERADOR_PLACAS' => 0,
                    'LOJA' => (int) $n->LOJA,
                ]);
                // isSend = false: nunca dispara o evento antigo de PDF gerado (as listeners dele notificariam sem a trava)
                $paths = $this->gerador->handle($ficticia, $payloads[$i], false, null, false);
                $provisorios[] = ['dir' => $raiz.'/img', 'paths' => array_values($paths)];
            }
        } finally {
            app()->usePublicPath($publica);
        }

        return $provisorios;
    }

    /**
     * Fase 2, dentro da transação: grava as requisições e move os PDFs provisórios para public/img com o nome final.
     *
     * @param array<string, string> $movidos preenchido com destino => origem de cada PDF movido
     */
    private function gravarRequisicoes(Connection $conexao, GeradorNotificacao $n, Collection $grupos, array $payloads, array $provisorios, array &$movidos): array
    {
        $origem = PrintOrigin::from((string) config('gerador.origem_impressao'));
        $registros = [];
        $caminhos = [];
        $ligacoes = [];
        $logs = [];
        $destinoDir = public_path('img');

        if (! is_dir($destinoDir) && ! mkdir($destinoDir, 0755, true) && ! is_dir($destinoDir)) {
            throw new RuntimeException("Não foi possível criar {$destinoDir}");
        }

        foreach ($grupos as $i => $grupo) {
            $requisicao = $this->requestLogger->handle($payloads[$i], $origem);
            $id = (int) $requisicao->REQUISICAO_GERADOR_PLACAS;

            $paths = [];
            foreach ($provisorios[$i]['paths'] as $provisorio) {
                $final = $this->nomeFinal($provisorio, $id);
                $de = $provisorios[$i]['dir'].'/'.$provisorio;
                $para = $destinoDir.'/'.$final;

                // Mesmo destino já existente só com identity reiniciada; como antes (FPDF Output 'F'), sobrescreve
                if (! rename($de, $para)) {
                    throw new RuntimeException("Não foi possível mover o PDF {$de} para {$para}");
                }
                $movidos[$para] = $de;
                $paths[] = $final;
            }

            if ($paths !== []) {
                /** O mesmo que a listener SavePath grava */
                $requisicao->update(['PATH_PDF' => public_path('img/'.$paths[0])]);
            }
            foreach ($paths as $path) {
                $caminhos[] = ['REQUISICAO_GERADOR_PLACAS' => $id, 'CAMINHO' => $path];
            }
            foreach ($grupo->pluck('LOTE_ID')->unique() as $loteId) {
                $ligacoes[] = ['LOTE_ID' => (int) $loteId, 'REQUISICAO_GERADOR_PLACAS' => $id];
            }
            $logs[] = $this->logCompacto($n, $grupo, $id);

            $registros[] = $this->registro($id, $paths, $grupo);
        }

        foreach (array_chunk($caminhos, self::BLOCO_INSERT) as $bloco) {
            $conexao->table('REQUISICOES_GERADOR_PLACA_CAMINHOS')->insert($bloco);
        }
        foreach (array_chunk($ligacoes, self::BLOCO_INSERT) as $bloco) {
            $conexao->table('GERADOR_LOTE_REQUISICOES')->insert($bloco);
        }
        if (config('gerador.log_impressoes') === 'compacto') {
            foreach (array_chunk($logs, self::BLOCO_INSERT) as $bloco) {
                Logs::query()->insert($bloco);
            }
        }

        return $registros;
    }

    /**
     * Nome provisório (requisição 0) → nome que a loja recebe, igual ao do BatchLabelGenerator com a requisição real:
     * print-dd-mm-aaaa-LOJA-tipo-0[-N]_YmdHis.pdf → print-dd-mm-aaaa-LOJA-tipo-REQUISICAO[-N]_YmdHis.pdf
     */
    private function nomeFinal(string $provisorio, int $requisicao): string
    {
        if (preg_match('/\A(print-\d{2}-\d{2}-\d{4}-\d+-[a-z0-9_]+)-0((?:-\d+)?_\d{14}\.pdf)\z/', $provisorio, $m) !== 1) {
            throw new LogicException("Nome de PDF provisório fora do formato esperado: {$provisorio}");
        }

        return $m[1].'-'.$requisicao.$m[2];
    }

    /** Transação desfeita: os PDFs já movidos voltam para a pasta provisória (não ficam em public/img sem requisição) */
    private function devolverProvisorios(GeradorNotificacao $n, array $movidos): void
    {
        foreach ($movidos as $para => $de) {
            if (! @rename($para, $de)) {
                Log::warning('gerador.liberar.pdf_orfao', ['notificacao_id' => $n->NOTIFICACAO_ID, 'arquivo' => $para]);
            }
        }
    }

    /** Sombra: PDFs fora de public/img, nada em REQUISICOES_*, só os status dos lotes */
    private function gerarSombra(Connection $conexao, GeradorNotificacao $n, Collection $grupos, array $payloads, array $substituidos, array $semItens): array
    {
        $registros = [];
        $publica = app()->publicPath();

        /** O GridPaper grava em public_path('img'): durante a sombra a pasta pública aponta para sombra_dir */
        app()->usePublicPath((string) config('gerador.sombra_dir'));

        try {
            foreach ($grupos as $i => $grupo) {
                // Requisição só em memória (nunca salva): dá o número do nome do PDF
                $ficticia = (new RequestGeneratorImage())->forceFill([
                    'REQUISICAO_GERADOR_PLACAS' => (int) $n->NOTIFICACAO_ID * 1000 + $i + 1,
                    'LOJA' => (int) $n->LOJA,
                ]);
                $paths = $this->gerador->handle($ficticia, $payloads[$i], false, null, false);
                $registros[] = $this->registro(null, $paths, $grupo);
            }
        } finally {
            app()->usePublicPath($publica);
        }

        $conexao->transaction(function () use ($n, $substituidos, $semItens): void {
            $this->marcarLotes($n, $substituidos, $semItens);
            $this->confirmarPosse($n);
        });

        return $registros;
    }

    /**
     * Última escrita antes do commit: confirma que a notificação ainda é desta execução (MONTANDO).
     * Se outra execução a desfez no meio da montagem, lança e a transação volta atrás inteira:
     * nenhuma requisição fica gravada para uma notificação que não é mais nossa.
     */
    private function confirmarPosse(GeradorNotificacao $n): void
    {
        $confirmada = GeradorNotificacao::query()
            ->whereKey($n->NOTIFICACAO_ID)
            ->where('STATUS', NotificacaoStatus::MONTANDO->value)
            ->update(['ERRO_MSG' => null]);

        if ($confirmada !== 1) {
            throw new RuntimeException("Notificação {$n->NOTIFICACAO_ID} deixou de estar MONTANDO durante a montagem: sem posse, nada é gravado");
        }
    }

    private function marcarLotes(GeradorNotificacao $n, array $substituidos, array $semItens): void
    {
        foreach ([[LoteStatus::SUBSTITUIDO, $substituidos, null], [LoteStatus::SEM_ITENS, $semItens, 'Sem linhas elegíveis na liberação']] as [$status, $ids, $msg]) {
            foreach (array_chunk($ids, self::BLOCO) as $bloco) {
                GeradorLote::query()
                    ->whereIn('LOTE_ID', $bloco)
                    ->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)
                    ->where('STATUS', LoteStatus::PREPARADO->value)
                    ->update(['STATUS' => $status->value, 'ERRO_MSG' => $msg]);
            }
        }
    }

    /** @return array{requisicao: ?int, paths: list<string>, folhas: Collection, gondola: list<array>} */
    private function registro(?int $requisicao, array $paths, Collection $grupo): array
    {
        return [
            'requisicao' => $requisicao,
            'paths' => array_values($paths),
            'folhas' => $this->folhas->deLinhas($grupo),
            'gondola' => $grupo
                ->filter(fn (object $linha): bool => $linha->PROCFIT_TIPO === TypePages::ETIQUETAS_GONDULA->value)
                ->map(fn (object $linha): array => [
                    'PRODUTO' => (int) $linha->PRODUTO,
                    'ID_TEMPLATE' => (int) $linha->ID_TEMPLATE,
                    'PRECO_VENDA' => $this->builder->precoGondola($linha),
                ])
                ->values()
                ->all(),
        ];
    }

    /** M3: uma linha curta por requisição, JSON sem quebra de linha */
    private function logCompacto(GeradorNotificacao $n, Collection $grupo, int $requisicao): array
    {
        $primeira = $grupo->first();

        return [
            'DATA_EXECUCAO' => now()->format('d-m-Y'),
            'COMANDO_EXECUTADO' => json_encode([
                'loja' => (int) $n->LOJA,
                'template' => (int) $primeira->ID_TEMPLATE,
                'tipo' => $primeira->PROCFIT_TIPO,
                'quantidade' => $grupo->count(),
                'requisicao' => $requisicao,
                'ids' => $grupo->map(fn (object $l): int => (int) $l->ID)->values()->all(),
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * Linhas dos lotes, cada uma com o LOTE_ID de GERADOR_LOTES. Dois lotes com o mesmo LOTE_ERP
     * (origens diferentes) leem as mesmas linhas: elas ficam com o lote de menor LOTE_ID.
     */
    private function linhasComLote(Collection $lotes): Collection
    {
        $porErp = [];
        foreach ($lotes as $lote) {
            $porErp[$this->erp($lote->LOTE_ERP)] ??= (int) $lote->LOTE_ID;
        }

        return $this->query->linhasDeVarios($lotes)
            ->map(function (object $linha) use ($porErp): object {
                $linha->LOTE_ID = $porErp[$this->erp($linha->IMPRESSAO_ETIQUETA_PLACA)] ?? null;

                return $linha;
            })
            ->filter(fn (object $linha): bool => $linha->LOTE_ID !== null)
            ->sortBy(fn (object $linha): string => sprintf('%012d%015d', $linha->LOTE_ID, (int) $linha->ID))
            ->values();
    }

    /**
     * GERADOR_GONDOLA_VIGENTE da loja, só dos produtos de gôndola em jogo.
     * Chave "PRODUTO|ID_TEMPLATE" no formato do Consolidador (inteiros, sem espaço).
     *
     * @return array<string, string>
     */
    private function vigente(int $loja, Collection $linhas): array
    {
        $produtos = $linhas
            ->filter(fn (object $l): bool => $l->PROCFIT_TIPO === TypePages::ETIQUETAS_GONDULA->value)
            ->map(fn (object $l): int => (int) $l->PRODUTO)
            ->unique()
            ->values();

        $vigente = [];
        foreach ($produtos->chunk(self::BLOCO) as $bloco) {
            GeradorGondolaVigente::query()
                ->where('LOJA', $loja)
                ->whereIn('PRODUTO', $bloco->values()->all())
                ->whereNotNull('PRECO_VENDA')
                ->get(['PRODUTO', 'ID_TEMPLATE', 'PRECO_VENDA'])
                ->each(function (GeradorGondolaVigente $g) use (&$vigente): void {
                    $vigente[(int) $g->PRODUTO.'|'.(int) $g->ID_TEMPLATE] = (string) $g->PRECO_VENDA;
                });
        }

        return $vigente;
    }

    /** Uma notificação com algum lote da noite é MANHA (leva os pendentes); senão AVULSA */
    private function tipoDe(Collection $tipos): NotificacaoTipo
    {
        return $tipos->contains(NotificacaoTipo::MANHA) ? NotificacaoTipo::MANHA : NotificacaoTipo::AVULSA;
    }

    /** LOTE_ERP / IMPRESSAO_ETIQUETA_PLACA (numeric(15,0)) como texto sem casas decimais */
    private function erp(mixed $valor): string
    {
        return sprintf('%.0f', (float) $valor);
    }
}
