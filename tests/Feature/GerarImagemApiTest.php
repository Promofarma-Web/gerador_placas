<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\Support\BancoGerador;
use Tests\TestCase;

class GerarImagemApiTest extends TestCase
{
    use BancoGerador;

    public function test_rota_api_continua_gerando_pdf(): void
    {
        $base = is_dir('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $publico = $base.'/publico-'.bin2hex(random_bytes(6));
        mkdir($publico, 0755, true);
        $this->app->usePublicPath($publico);

        config([
            'gerador.cache_dir' => $base.'/cache-imagens-'.bin2hex(random_bytes(6)),
            'services.template_placas.url' => 'http://templates.test',
        ]);
        $this->usarBancoGerador();

        Http::fake(['*' => Http::response([
            'status' => 'success',
            'image' => 'data:image/jpeg;base64,'.base64_encode(file_get_contents(base_path('tests/fixtures/etiqueta.jpg'))),
        ])]);

        $resposta = $this->postJson('/api/generate-image', [
            'template_id' => 95,
            'store' => 8,
            'type' => 2,
            'impression_date' => null,
            'payload' => [[
                'product' => 1001,
                'family' => 1,
                'quantity' => 2,
                'description' => 'PRODUTO TESTE',
                'ean' => '7890000000001',
            ]],
        ]);

        $resposta->assertOk()->assertJsonPath('status', 'success');
        $pdf = $resposta->json('pdf');
        $this->assertNotNull($pdf);
        $this->assertMatchesRegularExpression('/\Aprint-[0-9A-Za-z_-]+\.pdf\z/', $pdf);
        $this->assertFileExists($publico.'/img/'.$pdf);
        Http::assertSentCount(1);
    }
}
