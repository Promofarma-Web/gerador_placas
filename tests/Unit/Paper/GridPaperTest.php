<?php

namespace Tests\Unit\Paper;

use App\Services\Paper\LabelPaper;
use App\Services\Paper\PdfPaper;
use App\Services\Paper\TinyPaper;
use Tests\TestCase;

class GridPaperTest extends TestCase
{
    private string $publico;

    private string $jpeg;

    protected function setUp(): void
    {
        parent::setUp();

        // Pasta única e descartável em memória; fica lá depois do teste (quem limpa é o Lucas).
        $base = is_dir('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $this->publico = $this->criarPasta($base);
        $this->app->usePublicPath($this->publico);

        $this->jpeg = base_path('tests/fixtures/etiqueta.jpg');
    }

    private function criarPasta(string $base): string
    {
        $dir = $base.'/gridpaper-'.bin2hex(random_bytes(6));
        mkdir($dir, 0755, true);

        return $dir;
    }

    public static function formatos(): array
    {
        return [
            'grande' => [PdfPaper::class, 10],
            'reduzida' => [LabelPaper::class, 27],
            'unica' => [TinyPaper::class, 63],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('formatos')]
    public function test_gera_pdf_a_partir_de_caminhos(string $classe, int $perPage): void
    {
        $nome = (new $classe())->generate(array_fill(0, 10, $this->jpeg), 'print-teste-1');

        $this->assertMatchesRegularExpression('/\Aprint-[0-9A-Za-z_-]+\.pdf\z/', $nome);
        $this->assertFileExists($this->publico.'/img/'.$nome);
        $this->assertSame([], glob($this->publico.'/img/*_tmp_*') ?: []);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('formatos')]
    public function test_numero_de_paginas(string $classe, int $perPage): void
    {
        $nome = (new $classe())->generate(array_fill(0, $perPage + 1, $this->jpeg), 'print-paginas');

        $pdf = file_get_contents($this->publico.'/img/'.$nome);

        $this->assertSame(2, preg_match_all('#/Type /Page\b(?!s)#', $pdf));
    }
}
