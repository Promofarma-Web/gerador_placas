<?php

namespace Tests\Unit\TemplatePlacas;

use App\Dto\Payload;
use App\Services\TemplatePlacas\GenerateImage;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GenerateImageTest extends TestCase
{
    private string $cache;

    protected function setUp(): void
    {
        parent::setUp();

        // Pasta única em memória; fica lá depois do teste (quem limpa é o Lucas).
        $base = is_dir('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $this->cache = $base.'/cache-imagens-'.bin2hex(random_bytes(6));
        mkdir($this->cache, 0755, true);

        config([
            'gerador.cache_dir' => $this->cache,
            'gerador.api_concorrencia' => 4,
            'services.template_placas.url' => 'http://templates.test',
        ]);
    }

    private function jpegBytes(): string
    {
        return file_get_contents(base_path('tests/fixtures/etiqueta.jpg'));
    }

    private function resposta(string $bytes, string $mime = 'jpeg'): PromiseInterface
    {
        return Http::response([
            'status' => 'success',
            'image' => "data:image/{$mime};base64,".base64_encode($bytes),
        ]);
    }

    /** @param array<int, array{product?: int, quantity?: int, nameplate_label_printing?: int}> $produtos */
    private function payload(array $produtos, int $store = 8): Payload
    {
        return Payload::fromArray([
            'template_id' => 95,
            'store' => $store,
            'type' => 2,
            'impression_date' => null,
            'payload' => array_map(fn (array $p): array => [
                'product' => 1001,
                'family' => 1,
                'quantity' => 1,
                'description' => 'PRODUTO '.($p['product'] ?? 1001),
                'ean' => '789'.($p['product'] ?? 1001),
                ...$p,
            ], $produtos),
        ]);
    }

    public function test_grava_jpeg_puro_no_cache(): void
    {
        Http::fake(['*' => $this->resposta($this->jpegBytes())]);

        $paths = app(GenerateImage::class)->caminhos($this->payload([['product' => 1]]));

        $this->assertCount(1, $paths);
        $this->assertStringEndsWith('.jpg', $paths[0]);
        $this->assertSame($this->cache, dirname($paths[0]));
        $conteudo = file_get_contents($paths[0]);
        $this->assertSame($this->jpegBytes(), $conteudo);
        $this->assertStringStartsWith("\xFF\xD8\xFF", $conteudo);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{40}\.jpg\z/', basename($paths[0]));
    }

    public function test_png_vira_jpeg_no_cache(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('A extensão GD não está disponível neste ambiente.');
        }

        Http::fake(['*' => $this->resposta(file_get_contents(base_path('tests/fixtures/etiqueta.png')), 'png')]);

        $paths = app(GenerateImage::class)->caminhos($this->payload([['product' => 1]]));

        $this->assertStringStartsWith("\xFF\xD8\xFF", file_get_contents($paths[0]));
    }

    public function test_png_sem_gd_falha_sem_gravar_no_cache(): void
    {
        if (extension_loaded('gd')) {
            $this->markTestSkipped('Só vale onde a GD não existe.');
        }

        Http::fake(['*' => $this->resposta(file_get_contents(base_path('tests/fixtures/etiqueta.png')), 'png')]);

        $r = app(GenerateImage::class)->aquecer([$this->payload([['product' => 1]])]);

        $this->assertSame(1, $r['failed']);
        $this->assertSame([], glob($this->cache.'/*.jpg') ?: []);
    }

    public function test_caminhos_repete_por_quantidade(): void
    {
        Http::fake(['*' => $this->resposta($this->jpegBytes())]);

        $paths = app(GenerateImage::class)->caminhos($this->payload([
            ['product' => 1, 'quantity' => 3],
            ['product' => 2, 'quantity' => 1],
        ]));

        $this->assertCount(4, $paths);
        $this->assertSame($paths[0], $paths[1]);
        $this->assertSame($paths[0], $paths[2]);
        $this->assertNotSame($paths[0], $paths[3]);
    }

    public function test_mesma_imagem_em_lojas_diferentes_um_pedido(): void
    {
        Http::fake(['*' => $this->resposta($this->jpegBytes())]);
        $gerador = app(GenerateImage::class);

        $a = $this->payload([['product' => 1, 'nameplate_label_printing' => 10]], store: 8);
        $b = $this->payload([['product' => 1, 'nameplate_label_printing' => 99]], store: 9);

        $r = $gerador->aquecer([$a, $b]);

        Http::assertSentCount(1);
        $this->assertSame(1, $r['total']);
        $this->assertSame(1, $r['downloaded']);
        $this->assertSame($gerador->caminhos($a)[0], $gerador->caminhos($b)[0]);
        Http::assertSentCount(1);
    }

    public function test_falha_num_item_nao_impede_os_outros(): void
    {
        Http::fake(fn (Request $request) => ($request['payload']['product'] ?? null) === 2
            ? Http::response('erro', 500)
            : $this->resposta($this->jpegBytes()));

        $payload = $this->payload([['product' => 1], ['product' => 2], ['product' => 3]]);
        $r = app(GenerateImage::class)->aquecer([$payload]);

        $this->assertSame(3, $r['total']);
        $this->assertSame(2, $r['downloaded']);
        $this->assertSame(1, $r['failed']);
        $this->assertCount(1, $r['falhas']);
        $this->assertCount(2, glob($this->cache.'/*.jpg'));
        $this->assertStringContainsString('500', array_values($r['falhas'])[0]);
    }

    public function test_caminhos_lanca_quando_a_api_falha(): void
    {
        Http::fake(['*' => Http::response('erro', 500)]);

        $this->expectException(\RuntimeException::class);

        app(GenerateImage::class)->caminhos($this->payload([['product' => 1]]));
    }

    public function test_cache_existente_nao_chama_a_api(): void
    {
        Http::fake(['*' => $this->resposta($this->jpegBytes())]);
        $payload = $this->payload([['product' => 1]]);
        $gerador = app(GenerateImage::class);

        $gerador->caminhos($payload);
        $r = $gerador->aquecer([$payload]);

        Http::assertSentCount(1);
        $this->assertSame(1, $r['cached']);
        $this->assertSame(0, $r['downloaded']);
    }

    public function test_concorrencia_vem_da_config(): void
    {
        config(['gerador.api_concorrencia' => 2]);
        Http::fake(['*' => $this->resposta($this->jpegBytes())]);

        $payload = $this->payload(array_map(fn (int $p): array => ['product' => $p], [1, 2, 3, 4, 5]));
        $r = app(GenerateImage::class)->aquecer([$payload]);

        Http::assertSentCount(5);
        $this->assertSame(5, $r['downloaded']);
    }

    public function test_pedido_pede_formato_jpg(): void
    {
        Http::fake(['*' => $this->resposta($this->jpegBytes())]);

        app(GenerateImage::class)->caminhos($this->payload([['product' => 1]]));

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://templates.test/generate-image-product'
            && $request['format'] === 'jpg');
    }

    public function test_grava_cada_imagem_ao_chegar_sem_esperar_o_fim_do_pool(): void
    {
        // Janela de 1: ao atender a requisição N, as N-1 anteriores já devem estar gravadas no cache.
        // Se a gravação só acontecesse depois do pool (como antes), todas as contagens seriam 0.
        config(['gerador.api_concorrencia' => 1]);
        $vistos = [];
        Http::fake(function () use (&$vistos) {
            $vistos[] = count(glob($this->cache.'/*.jpg'));

            return $this->resposta($this->jpegBytes());
        });

        $r = app(GenerateImage::class)->aquecer([
            $this->payload(array_map(fn (int $p): array => ['product' => $p], range(1, 4))),
        ]);

        $this->assertSame([0, 1, 2, 3], $vistos);
        $this->assertSame(4, $r['downloaded']);
        foreach (glob($this->cache.'/*.jpg') as $arquivo) {
            $this->assertSame($this->jpegBytes(), file_get_contents($arquivo));
        }
    }

    public function test_falha_de_conexao_vira_falha_da_chave(): void
    {
        Http::fake(fn (Request $request) => ($request['payload']['product'] ?? null) === 2
            ? throw new ConnectionException('timeout simulado')
            : $this->resposta($this->jpegBytes()));

        $r = app(GenerateImage::class)->aquecer([$this->payload([['product' => 1], ['product' => 2]])]);

        $this->assertSame(1, $r['downloaded']);
        $this->assertSame(1, $r['failed']);
        $this->assertStringContainsString('timeout simulado', array_values($r['falhas'])[0]);
    }

    public function test_excecao_de_caminhos_nomeia_o_produto(): void
    {
        Http::fake(['*' => Http::response('erro', 500)]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/produto 77 /');

        app(GenerateImage::class)->caminhos($this->payload([['product' => 77]]));
    }

    public function test_blocos_nao_perdem_imagens_nem_falhas(): void
    {
        // Bloco de 2 com 5 imagens: 3 pools; a falha cai no último bloco e mantém a chave certa.
        config(['gerador.api_bloco' => 2]);
        Http::fake(fn (Request $request) => ($request['payload']['product'] ?? null) === 5
            ? Http::response('erro', 500)
            : $this->resposta($this->jpegBytes()));

        $r = app(GenerateImage::class)->aquecer([
            $this->payload(array_map(fn (int $p): array => ['product' => $p], range(1, 5))),
        ]);

        Http::assertSentCount(5);
        $this->assertSame(5, $r['total']);
        $this->assertSame(4, $r['downloaded']);
        $this->assertSame(1, $r['failed']);
        $this->assertCount(4, glob($this->cache.'/*.jpg'));
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{40}\z/', (string) array_key_first($r['falhas']));
    }

    public function test_memoria_nao_cresce_com_o_numero_de_imagens(): void
    {
        // Sem Http::fake (ele guarda toda resposta de propósito): um middleware responde no lugar da API
        // e chama o on_stats como o Guzzle faz de verdade. O PendingRequest guarda esse TransferStats,
        // com a resposta inteira dentro; o Http::pool segura todos os PendingRequest até terminar.
        // Em produção (18/12) isso estourou 256 MB perto de 2.500 imagens de ~100 KB.
        $imagem = json_encode([
            'status' => 'success',
            'image' => 'data:image/jpeg;base64,'.base64_encode($this->jpegBytes().str_repeat("\0", 200_000)),
        ]);

        Http::globalMiddleware(fn (callable $handler) => function ($request, array $options) use ($imagem) {
            $response = new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], $imagem);

            if (isset($options['on_stats'])) {
                ($options['on_stats'])(new \GuzzleHttp\TransferStats($request, $response, 0.01));
            }

            return \GuzzleHttp\Promise\Create::promiseFor($response);
        });

        config(['gerador.api_bloco' => 20]);
        $payload = $this->payload(array_map(fn (int $p): array => ['product' => $p], range(1, 300)));

        gc_collect_cycles();
        memory_reset_peak_usage();
        $antes = memory_get_usage();

        $r = app(GenerateImage::class)->aquecer([$payload]);

        $pico = memory_get_peak_usage() - $antes;

        $this->assertSame(300, $r['downloaded']);
        // 300 respostas de ~270 KB presas dariam ~80 MB; em blocos de 20, poucos MB.
        $this->assertLessThan(30 * 1024 * 1024, $pico, sprintf('Pico de %.1f MB', $pico / 1024 / 1024));
    }

    public function test_data_url_sem_virgula_e_invalida(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success', 'image' => 'semvirgula'])]);

        $r = app(GenerateImage::class)->aquecer([$this->payload([['product' => 1]])]);

        $this->assertSame(1, $r['failed']);
        $this->assertStringContainsString('Invalid image', array_values($r['falhas'])[0]);
    }
}
