<?php

declare(strict_types=1);

namespace App\PriceHub;

use App\Enums\PrintOrigin;
use App\Enums\Type;
use App\Gerador\Folhas;
use App\Gerador\RegistrosNotificacao;
use App\Gerador\SqlServer;
use App\Models\RequestGeneratorImage;
use Illuminate\Support\Collection;

/**
 * Placas e etiquetas já geradas, por requisição (um registro = uma linha da notificação da loja),
 * com as folhas no mesmo texto da notificação ("Folha Picotada Amarela" / "De/Por"), quantas
 * etiquetas caem em cada uma e de qual lote/registro do ERP elas vieram. Só lê: não marca
 * download, não gera e não notifica.
 *
 * Consultas: requisições em blocos de 2.000 (com caminhos e produtos) e ETIQUETA_PLACAS_RESULTADO
 * em blocos de 2.000 ids, no ERP. A sombra não grava REQUISICOES_*, então só aparece o que foi à loja.
 */
final class PlacasGeradasQuery
{
    /** Colunas a mais (além das da notificação) para a origem no ERP e o detalhe dos produtos */
    private const COLUNAS_ORIGEM = ['IMPRESSAO_ETIQUETA_PLACA', 'REGISTRO_CONTROLE', 'TOTAL_IMPRESSOES', 'DESCRICAO_REDUZIDA'];

    private const COLUNAS_REQUISICAO = [
        'REQUISICAO_GERADOR_PLACAS', 'TEMPLATE_ID', 'DATA_REQUISICAO', 'HORA_REQUISICAO',
        'LOJA', 'TOTAL_PRODUTOS', 'DOWNLOAD_REALIZADO', 'ORIGEM_IMPRESSAO',
    ];

    public function __construct(
        private readonly RegistrosNotificacao $registros = new RegistrosNotificacao,
        private readonly Folhas $folhas = new Folhas,
    ) {}

    /**
     * @param  string  $de  Y-m-d
     * @param  string  $ate  Y-m-d
     * @param  list<int>  $lojas  vazio = todas
     * @return list<array<string, mixed>>
     */
    public function buscar(string $de, string $ate, array $lojas = []): array
    {
        $requisicoes = RegistrosNotificacao::comRelacoes(RequestGeneratorImage::query())
            ->select(self::COLUNAS_REQUISICAO)
            ->where('DATA_REQUISICAO', '>=', $de)
            ->where('DATA_REQUISICAO', '<=', $ate)
            ->when($lojas !== [], fn ($q) => $q->whereIn('LOJA', $lojas))
            ->when(self::ignoradas() !== [], fn ($q) => $q->whereNotIn('LOJA', self::ignoradas()))
            ->lazyById(SqlServer::MAX_PARAMETROS_POR_BLOCO, 'REQUISICAO_GERADOR_PLACAS')
            ->collect();

        return $this->montar($requisicoes, produtos: false);
    }

    /** Uma requisição, com a lista de produtos de cada origem; nulo se não existe */
    public function detalhe(int $requisicao): ?array
    {
        $requisicoes = RegistrosNotificacao::comRelacoes(RequestGeneratorImage::query())
            ->select(self::COLUNAS_REQUISICAO)
            ->where('REQUISICAO_GERADOR_PLACAS', $requisicao)
            ->when(self::ignoradas() !== [], fn ($q) => $q->whereNotIn('LOJA', self::ignoradas()))
            ->get();

        return $this->montar($requisicoes, produtos: true)[0] ?? null;
    }

    /**
     * Lojas que a API não mostra (config services.pricehub.lojas_ignoradas): a loja 1, fechada,
     * recebe os testes de geração e não pode entrar nos números da rede.
     *
     * @return list<int>
     */
    private static function ignoradas(): array
    {
        return (array) config('services.pricehub.lojas_ignoradas', []);
    }

    /** @return list<array<string, mixed>> */
    private function montar(Collection $requisicoes, bool $produtos): array
    {
        $idsDe = fn (RequestGeneratorImage $r): Collection => $r->products
            ->pluck('ETIQUETA_PLACAS_RESULTADO_ID')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->values();

        $linhas = $this->registros->linhas($requisicoes->flatMap($idsDe)->unique()->values(), self::COLUNAS_ORIGEM);

        return $requisicoes
            ->map(function (RequestGeneratorImage $r) use ($idsDe, $linhas, $produtos): array {
                $achadas = $idsDe($r)->map(fn (int $id) => $linhas->get($id))->filter()->values();

                return [
                    'requisicao' => (int) $r->REQUISICAO_GERADOR_PLACAS,
                    'data' => substr((string) $r->DATA_REQUISICAO, 0, 10),
                    'hora' => self::hora($r->HORA_REQUISICAO),
                    'loja' => (int) $r->LOJA,
                    'formato' => Type::doTemplate($r->TEMPLATE_ID === null ? null : (int) $r->TEMPLATE_ID)->chave(),
                    'template' => $r->TEMPLATE_ID === null ? null : (int) $r->TEMPLATE_ID,
                    // COMANDO = timer (products:recover); PADRAO = gerado pela API (geração manual); FILA = fila nova.
                    // Requisições anteriores à coluna ORIGEM_IMPRESSAO ficam nulas e vieram da geração padrão
                    'origem' => $r->ORIGEM_IMPRESSAO ?: PrintOrigin::PADRAO->value,
                    'baixado' => $r->DOWNLOAD_REALIZADO === 'S',
                    'etiquetas' => $r->products->count(),
                    'impressoes' => self::impressoes($achadas),
                    'etiquetas_sem_detalhe' => $r->products->count() - $achadas->count(),
                    'folhas' => $this->folhas->agrupar($achadas)
                        ->map(fn (array $grupo): array => [
                            'tipo_folha' => $grupo['folha']['tipo_folha'],
                            'cor' => $grupo['folha']['cor'],
                            'cor_nome' => $grupo['folha']['cor_nome'],
                            'tipo' => $grupo['folha']['tipo'],
                            'procfit_tipo' => $grupo['folha']['procfit_tipo'],
                            'etiquetas' => $grupo['linhas']->count(),
                            'impressoes' => self::impressoes($grupo['linhas']),
                            'origens' => self::origens($grupo['linhas'], $produtos),
                        ])
                        ->all(),
                    'pdfs' => $r->paths
                        ->pluck('CAMINHO')
                        ->filter()
                        ->map(fn (string $arquivo): array => [
                            'arquivo' => $arquivo,
                            'url' => route('pdf.visualizar', basename($arquivo)),
                        ])
                        ->values()
                        ->all(),
                ];
            })
            ->sortBy([['data', 'asc'], ['loja', 'asc'], ['requisicao', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Lote (IMPRESSAO_ETIQUETA_PLACA) e registro do ERP (REGISTRO_CONTROLE: encarte, flexível ou convênio)
     * de onde as etiquetas da folha vieram.
     *
     * @return list<array<string, mixed>>
     */
    private static function origens(Collection $linhas, bool $produtos): array
    {
        return $linhas
            ->groupBy(fn (object $l): string => self::lote($l).'|'.self::registro($l))
            ->map(function (Collection $grupo) use ($produtos): array {
                $origem = [
                    'lote_erp' => self::lote($grupo->first()),
                    'registro_controle' => self::registro($grupo->first()),
                    'registros' => self::numeros(self::registro($grupo->first())),
                    'etiquetas' => $grupo->count(),
                    'impressoes' => self::impressoes($grupo),
                ];

                if ($produtos) {
                    $origem['produtos'] = $grupo
                        ->map(fn (object $l): array => [
                            'produto' => $l->PRODUTO === null ? null : (int) $l->PRODUTO,
                            'descricao' => $l->DESCRICAO_REDUZIDA === null ? null : trim((string) $l->DESCRICAO_REDUZIDA),
                            'impressoes' => self::copias($l),
                        ])
                        ->sortBy('produto')
                        ->values()
                        ->all();
                }

                return $origem;
            })
            ->sortBy([['lote_erp', 'asc'], ['registro_controle', 'asc']])
            ->values()
            ->all();
    }

    /** HORA_REQUISICAO é time no SQL Server e chega como "08:48:00.0000000": devolve HH:MM:SS */
    private static function hora(mixed $hora): ?string
    {
        return $hora === null ? null : substr((string) $hora, 0, 8);
    }

    private static function lote(object $linha): ?int
    {
        return $linha->IMPRESSAO_ETIQUETA_PLACA === null ? null : (int) $linha->IMPRESSAO_ETIQUETA_PLACA;
    }

    private static function registro(object $linha): ?string
    {
        $valor = trim((string) $linha->REGISTRO_CONTROLE);

        return $valor === '' ? null : $valor;
    }

    /**
     * REGISTRO_CONTROLE pode trazer uma lista separada por vírgula ("4512,4600"): devolve só os números
     * inteiros válidos, sem repetir, na ordem em que vieram. Texto que não é número fica de fora.
     *
     * @return list<int>
     */
    private static function numeros(?string $registro): array
    {
        if ($registro === null) {
            return [];
        }

        return array_values(array_unique(array_map(
            'intval',
            array_filter(array_map('trim', explode(',', $registro)), fn (string $parte): bool => ctype_digit($parte)),
        )));
    }

    /** Cópias de cada etiqueta (TOTAL_IMPRESSOES, que vai como quantity ao gerador); nulo ou zero conta 1 */
    private static function copias(object $linha): int
    {
        return max(1, (int) $linha->TOTAL_IMPRESSOES);
    }

    private static function impressoes(Collection $linhas): int
    {
        return $linhas->sum(fn (object $l): int => self::copias($l));
    }
}
