<?php

declare(strict_types=1);

namespace App\Services\Generetor;

use App\Dto\Payload;
use App\Events\PaperGenerated;
use App\Models\RequestGeneratorImage;
use App\Services\Paper\PaperFactory;
use App\Services\TemplatePlacas\GenerateImage;
use Illuminate\Support\Collection;

/** Não é final: os testes da fila trocam por um espião que confere a transação durante a geração */
class BatchLabelGenerator
{
    private const PER_PAPER = 300;

    public function __construct(
        public GenerateImage $image,
    ) {}

    //
    public function handle(RequestGeneratorImage $logger, Payload $payload, bool $isSend = false, ?int $perPaper = null, bool $notify = true): array
    {

        /** Print resolve via factory qual é tipo de papel será gerado */
        $print = PaperFactory::make($payload->type);

        /** Chamada via api para template de placa devolve o caminho dos JPEG no cache */
        $results = $this->image->caminhos($payload);

        /** Faz nivelamento do array de produtos e quebra em 25 (50 items são 2 arrays com 25 produtos cada) */
        $chunks = $results->chunk($perPaper ?? self::PER_PAPER);

        /** Nome do pdf: print-data-loja-tipo_etiqueta-requisicao (com sufixo -N quando houver mais de um pdf); a requisição garante nome único */
        $filename = sprintf(
            'print-%s-%d-%s-%d',
            now()->format('d-m-Y'),
            $payload->store,
            strtolower($payload->type->name),
            $logger->REQUISICAO_GERADOR_PLACAS,
        );

        $paths = $chunks
            ->map(fn (Collection $items, int $key): string => $print->generate(
                $items->values()->all(),
                $chunks->count() > 1 ? sprintf('%s-%d', $filename, $key + 1) : $filename,
            ))
            ->toArray();

        PaperGenerated::dispatchIf($isSend, $logger, $paths, $notify);

        return $paths;
    }
}
