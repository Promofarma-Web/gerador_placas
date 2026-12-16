<?php

declare(strict_types=1);

namespace App\Services\Generetor;

use App\Dto\Payload;
use App\Events\PaperGenerated;
use App\Models\RequestGeneratorImage;
use App\Services\Paper\PaperFactory;
use App\Services\TemplatePlacas\GenerateImage;
use Illuminate\Support\Collection;

final class BatchLabelGenerator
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

        /** Chamada via api para template de placa devolve o base64 das imagens */
        $results = $this->image->handle($payload);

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

        /** Transitório (Tarefa 5 troca por caminhos direto do cache): o papel recebe caminhos de JPEG */
        $tmpFiles = [];

        try {
            $paths = $chunks
                ->map(fn(Collection $items, int $key): string => $print->generate(
                    $items->map(fn(string $image): string => $tmpFiles[md5($image)] ??= $this->toFile($image))->values()->all(),
                    $chunks->count() > 1 ? sprintf('%s-%d', $filename, $key + 1) : $filename,
                ))
                ->toArray();
        } finally {
            foreach ($tmpFiles as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }
        }


        PaperGenerated::dispatchIf($isSend, $logger, $paths, $notify);

        return $paths;
    }

    /** Grava o data URL (sempre JPEG, ver GenerateImage::toJpeg) em um arquivo temporário único */
    private function toFile(string $dataUrl): string
    {
        $bytes = base64_decode(substr($dataUrl, strpos($dataUrl, ',') + 1), true);

        if ($bytes === false || ! str_starts_with($bytes, "\xFF\xD8\xFF")) {
            throw new \RuntimeException('Imagem inválida devolvida pela API de templates');
        }

        $file = tempnam(sys_get_temp_dir(), 'placa');
        file_put_contents($file, $bytes);

        return $file;
    }
}
