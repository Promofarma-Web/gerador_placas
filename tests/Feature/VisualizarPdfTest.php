<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VisualizarPdfTest extends TestCase
{
    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();

        // Pasta pública própria do teste: nada é escrito em public/img do projeto.
        $base = is_dir('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $this->publicDir = $base . '/visualizar-' . bin2hex(random_bytes(6));
        mkdir($this->publicDir . '/img', 0777, true);
        file_put_contents($this->publicDir . '/img/print-123.pdf', "%PDF-1.4\n%teste\n");

        $this->app->usePublicPath($this->publicDir);
        config(['services.pdf_viewer.frame_ancestors' => 'http://pricehub.promofarma.int']);
    }

    public function test_abre_o_pdf_inline(): void
    {
        $response = $this->get('/visualizar/print-123.pdf');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('inline;', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('print-123.pdf', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_libera_o_pricehub_em_iframe(): void
    {
        $response = $this->get('/visualizar/print-123.pdf');

        $response->assertHeader(
            'Content-Security-Policy',
            "frame-ancestors 'self' http://pricehub.promofarma.int"
        );
        $this->assertFalse($response->headers->has('X-Frame-Options'));
    }

    public function test_nao_toca_no_banco(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->get('/visualizar/print-123.pdf')->assertOk();

        $this->assertSame([], $queries, 'A visualização não pode consultar nem alterar o banco (DOWNLOAD_REALIZADO).');
    }

    public function test_nao_abre_sessao_nem_manda_cookie(): void
    {
        $response = $this->get('/visualizar/print-123.pdf');

        $this->assertSame([], $response->headers->getCookies());
    }

    public function test_aceita_pedido_por_faixa(): void
    {
        $response = $this->get('/visualizar/print-123.pdf', ['Range' => 'bytes=0-3']);

        $response->assertStatus(206);
        $this->assertSame('%PDF', $response->streamedContent());
    }

    public function test_arquivo_inexistente_da_404(): void
    {
        $this->get('/visualizar/print-999.pdf')->assertNotFound();
    }

    public function test_so_aceita_pdf(): void
    {
        file_put_contents($this->publicDir . '/img/segredo.txt', 'x');

        $this->get('/visualizar/segredo.txt')->assertNotFound();
    }

    public function test_nao_sai_da_pasta_de_pdfs(): void
    {
        file_put_contents($this->publicDir . '/fora.pdf', "%PDF-1.4\n");

        $this->get('/visualizar/..%2Ffora.pdf')->assertNotFound();
        $this->get('/visualizar/../fora.pdf')->assertNotFound();
    }
}
