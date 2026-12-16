<?php

declare(strict_types=1);

namespace App\Gerador;

use App\Enums\TypePages;
use App\Models\Gerador\GeradorNotificacao;
use App\Models\RequestGeneratorImage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Monta os `$registros` de uma notificação a partir do que já está gravado em REQUISICOES_*,
 * com número fixo de consultas (sem N+1). Formato de cada registro:
 *
 *     [
 *         'requisicao' => int,                 // REQUISICAO_GERADOR_PLACAS
 *         'paths'      => list<string>,        // CAMINHO dos PDFs (REQUISICOES_GERADOR_PLACA_CAMINHOS)
 *         'folhas'     => Collection<array>,   // Folhas::deLinhas: tipo_folha, cor, cor_nome, promocao, tipo
 *         'gondola'    => list<array{PRODUTO: int, ID_TEMPLATE: int, PRECO_VENDA: ?string}>,
 *     ]
 *
 * `paths` e `folhas` são o que a view notification-table lê. `gondola` são as linhas de gôndola que
 * foram no PDF, com PRECO_VENDA = PayloadBuilder::precoGondola (o sail_price, com vírgula).
 */
final class RegistrosNotificacao
{
    /** Limite de parâmetros do SQL Server é 2.100: blocos de 2.000 */
    private const BLOCO = 2000;

    /** Colunas de ETIQUETA_PLACAS_RESULTADO que Folhas, LinhaResultado::normalizar e a gôndola usam */
    private const COLUNAS = [
        'ID',
        'ID_TEMPLATE',
        'PROCFIT_TIPO',
        'PRODUTO',
        'PRECO_MAXIMO',
        'PRECO_VENDA',
        'PRECO_PROMOCAO',
        'SUBTITULO_2',
        'TIPO_FOLHA',
        'COR_PLANO_FUNDO',
    ];

    public function __construct(
        private readonly Folhas $folhas = new Folhas(),
        private readonly PayloadBuilder $builder = new PayloadBuilder(),
    ) {
    }

    /**
     * Registros já gravados de uma notificação: requisições ligadas, por GERADOR_LOTE_REQUISICOES,
     * aos lotes reservados por ela. É o que o retry usa para reenviar sem remontar.
     */
    public function daNotificacao(GeradorNotificacao $notificacao): array
    {
        $ids = DB::connection('sqlsrv_secondary')
            ->table('GERADOR_LOTE_REQUISICOES as LR')
            ->join('GERADOR_LOTES as L', 'L.LOTE_ID', '=', 'LR.LOTE_ID')
            ->where('L.NOTIFICACAO_ID', $notificacao->NOTIFICACAO_ID)
            ->distinct()
            ->orderBy('LR.REQUISICAO_GERADOR_PLACAS')
            ->pluck('LR.REQUISICAO_GERADOR_PLACAS');

        $requisicoes = $ids->chunk(self::BLOCO)
            ->flatMap(fn (Collection $bloco) => self::comRelacoes(RequestGeneratorImage::query())
                ->whereIn('REQUISICAO_GERADOR_PLACAS', $bloco->values()->all())
                ->orderBy('REQUISICAO_GERADOR_PLACAS')
                ->get());

        return $this->deRequisicoes($requisicoes);
    }

    /** Carrega, junto com a requisição, só as colunas de caminhos e produtos que os registros usam */
    public static function comRelacoes($query)
    {
        return $query->with([
            'paths:REQUISICAO_GERADOR_PLACA_CAMINHO,REQUISICAO_GERADOR_PLACAS,CAMINHO',
            'products:REQUISICAO_GERADOR_PLACAS_IMAGEM,REQUISICAO_GERADOR_PLACAS,ETIQUETA_PLACAS_RESULTADO_ID',
        ]);
    }

    /**
     * @param Collection<int, RequestGeneratorImage> $requisicoes com `paths` e `products` carregados (comRelacoes)
     */
    public function deRequisicoes(Collection $requisicoes): array
    {
        $idsDe = fn (RequestGeneratorImage $r): Collection => $r->products
            ->pluck('ETIQUETA_PLACAS_RESULTADO_ID')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values();

        $linhas = $this->linhas($requisicoes->flatMap($idsDe)->unique()->values());

        return $requisicoes
            ->map(function (RequestGeneratorImage $r) use ($idsDe, $linhas): array {
                $daRequisicao = $idsDe($r)->map(fn (int $id) => $linhas->get($id))->filter()->values();

                return [
                    'requisicao' => (int) $r->REQUISICAO_GERADOR_PLACAS,
                    'paths' => $r->paths->pluck('CAMINHO')->all(),
                    'folhas' => $this->folhas->deLinhas($daRequisicao),
                    'gondola' => $this->gondola($daRequisicao),
                ];
            })
            ->values()
            ->all();
    }

    /** ETIQUETA_PLACAS_RESULTADO fica no outro banco: uma consulta por bloco de ids, chave = ID */
    private function linhas(Collection $ids): Collection
    {
        return $ids->chunk(self::BLOCO)
            ->flatMap(fn (Collection $bloco) => DB::connection('sqlsrv')
                ->table('ETIQUETA_PLACAS_RESULTADO')
                ->select(self::COLUNAS)
                ->whereIn('ID', $bloco->values()->all())
                ->get()
                ->map(fn (object $linha): object => LinhaResultado::normalizar($linha)))
            ->keyBy(fn (object $linha): int => (int) $linha->ID);
    }

    private function gondola(Collection $linhas): array
    {
        return $linhas
            ->filter(fn (object $linha): bool => $linha->PROCFIT_TIPO === TypePages::ETIQUETAS_GONDULA->value)
            ->map(fn (object $linha): array => [
                'PRODUTO' => (int) $linha->PRODUTO,
                'ID_TEMPLATE' => (int) $linha->ID_TEMPLATE,
                'PRECO_VENDA' => $this->builder->precoGondola($linha),
            ])
            ->values()
            ->all();
    }
}
