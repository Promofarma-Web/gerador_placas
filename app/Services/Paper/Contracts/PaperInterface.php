<?php

declare(strict_types=1);

namespace App\Services\Paper\Contracts;

interface PaperInterface
{
    /**
     * @param  string[]  $imagePaths  caminhos absolutos de arquivos JPEG, um por etiqueta (repetidos para as cópias)
     * @return string nome do PDF gerado
     */
    public function generate(array $imagePaths, string $filename): string;
}
