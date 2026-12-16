<?php

declare(strict_types=1);

namespace App\Services\Paper;

use App\Services\Paper\Contracts\PaperInterface;

/**
 * Base dos três formatos de folha: cada um só informa tamanho da célula,
 * posição e quantas etiquetas cabem por página. As imagens chegam como
 * caminhos de arquivos JPEG; o FPDF embute cada arquivo uma única vez,
 * então as cópias da mesma etiqueta não duplicam nada no PDF.
 */
abstract class GridPaper implements PaperInterface
{
    /** @return array{float, float} posição [x, y] da imagem na célula $pos da página, em mm */
    abstract protected function cellPosition(int $pos): array;

    /** Quantas etiquetas cabem por página */
    abstract protected function perPage(): int;

    /** @return array{float, float} largura e altura da imagem impressa, em mm */
    abstract protected function cellSize(): array;

    /** Gancho chamado após cada AddPage (ex.: serrilhado de teste) */
    protected function onPage(\FPDF $pdf): void {}

    protected function autoPageBreak(): bool
    {
        return false;
    }

    /**
     * @param  string[]  $imagePaths  caminhos absolutos de JPEG, um por etiqueta (repetidos para as cópias)
     * @return string nome do arquivo PDF gerado em public/img
     */
    public function generate(array $imagePaths, string $filename): string
    {
        $dir = public_path('img');

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $filePath = $dir.'/'.$filename.'_'.now()->format('YmdHis').'.pdf';

        [$w, $h] = $this->cellSize();

        $pdf = new \FPDF('P', 'mm', 'A4');

        /** Sem chamar, o FPDF mantém a quebra automática padrão */
        if (! $this->autoPageBreak()) {
            $pdf->SetAutoPageBreak(false);
        }

        foreach (array_chunk(array_values($imagePaths), $this->perPage()) as $chunk) {
            $pdf->AddPage();
            $this->onPage($pdf);

            foreach ($chunk as $pos => $path) {
                [$x, $y] = $this->cellPosition($pos);
                $pdf->Image($path, $x, $y, $w, $h, 'JPEG');
            }
        }

        $pdf->Output('F', $filePath);

        return basename($filePath);
    }
}
