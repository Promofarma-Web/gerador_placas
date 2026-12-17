<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

/** PDFs de um grupo gerados na pasta provisória (requisição 0 no nome), à espera da requisição real */
final readonly class PdfsProvisorios
{
    /** @param  list<string>  $paths  nomes dos arquivos dentro de $dir */
    public function __construct(
        public GrupoRequisicao $grupo,
        public string $dir,
        public array $paths,
    ) {}
}
