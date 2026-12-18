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
 * com as folhas no mesmo texto da notificação ("Folha Picotada Amarela" / "De/Por") e quantas
 * etiquetas caem em cada uma. Só lê: não marca download, não gera e não notifica.
 *
 * Consultas: requisições em blocos de 2.000 (com caminhos e produtos) e ETIQUETA_PLACAS_RESULTADO
 * em blocos de 2.000 ids, no ERP. A sombra não grava REQUISICOES_*, então só aparece o que foi à loja.
 */
final class PlacasGeradasQuery
{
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
            ->select([
                'REQUISICAO_GERADOR_PLACAS', 'TEMPLATE_ID', 'DATA_REQUISICAO', 'HORA_REQUISICAO',
                'LOJA', 'TOTAL_PRODUTOS', 'DOWNLOAD_REALIZADO', 'ORIGEM_IMPRESSAO',
            ])
            ->where('DATA_REQUISICAO', '>=', $de)
            ->where('DATA_REQUISICAO', '<=', $ate)
            ->when($lojas !== [], fn ($q) => $q->whereIn('LOJA', $lojas))
            ->lazyById(SqlServer::MAX_PARAMETROS_POR_BLOCO, 'REQUISICAO_GERADOR_PLACAS')
            ->collect();

        $idsDe = fn (RequestGeneratorImage $r): Collection => $r->products
            ->pluck('ETIQUETA_PLACAS_RESULTADO_ID')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->values();

        $linhas = $this->registros->linhas($requisicoes->flatMap($idsDe)->unique()->values());

        return $requisicoes
            ->map(function (RequestGeneratorImage $r) use ($idsDe, $linhas): array {
                $ids = $idsDe($r);
                $achadas = $ids->map(fn (int $id) => $linhas->get($id))->filter()->values();

                return [
                    'requisicao' => (int) $r->REQUISICAO_GERADOR_PLACAS,
                    'data' => substr((string) $r->DATA_REQUISICAO, 0, 10),
                    'hora' => $r->HORA_REQUISICAO,
                    'loja' => (int) $r->LOJA,
                    'formato' => Type::doTemplate($r->TEMPLATE_ID === null ? null : (int) $r->TEMPLATE_ID)->chave(),
                    'template' => $r->TEMPLATE_ID === null ? null : (int) $r->TEMPLATE_ID,
                    // Requisições anteriores à coluna ORIGEM_IMPRESSAO ficam nulas e vieram da geração padrão
                    'origem' => $r->ORIGEM_IMPRESSAO ?: PrintOrigin::PADRAO->value,
                    'baixado' => $r->DOWNLOAD_REALIZADO === 'S',
                    'etiquetas' => $r->products->count(),
                    'etiquetas_sem_detalhe' => $r->products->count() - $achadas->count(),
                    'folhas' => $this->folhas->comQuantidade($achadas)
                        ->map(fn (array $f): array => [
                            'tipo_folha' => $f['tipo_folha'],
                            'cor' => $f['cor'],
                            'cor_nome' => $f['cor_nome'],
                            'tipo' => $f['tipo'],
                            'procfit_tipo' => $f['procfit_tipo'],
                            'etiquetas' => $f['etiquetas'],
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
}
