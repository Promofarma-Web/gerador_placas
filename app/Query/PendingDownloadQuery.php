<?php

declare(strict_types=1);

namespace App\Query;

use App\Gerador\RegistrosNotificacao;
use App\Models\RequestGeneratorImage;

final class PendingDownloadQuery
{
    public function __construct(private readonly RegistrosNotificacao $registros) {}

    /**
     * Requisições da loja com PDF ainda não baixado nos últimos dias (exceto hoje), no mesmo formato de registros da notificação.
     * Número fixo de consultas: requisições, caminhos, produtos e um bloco de ETIQUETA_PLACAS_RESULTADO (antes, uma por requisição).
     * A sombra não grava REQUISICOES_*, por isso não há filtro de origem.
     */
    public function getByStore(int $store): array
    {
        $requisicoes = RegistrosNotificacao::comRelacoes(RequestGeneratorImage::query())
            ->where('LOJA', $store)
            ->whereNull('DOWNLOAD_REALIZADO')
            ->whereNotNull('PATH_PDF')
            ->where('DATA_REQUISICAO', '>=', today()->subDays(4)->toDateString())
            ->where('DATA_REQUISICAO', '<>', today()->toDateString())
            ->get();

        return $this->registros->deRequisicoes($requisicoes);
    }
}
