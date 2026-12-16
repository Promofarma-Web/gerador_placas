<?php

declare(strict_types=1);

namespace App\Services\TemplatePlacas;

use App\Dto\Payload;
use App\Dto\PayloadProduct;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class GenerateImage
{
    /** Qualidade menor deixa a conversão, o cache e os PDFs mais leves */
    private const JPEG_QUALITY = 75;

    /** Diretório do cache de imagens (config gerador.cache_dir); o cache está sempre ativo */
    private string $cacheDir;

    public function __construct()
    {
        $this->cacheDir = (string) config('gerador.cache_dir');
    }

    /**
     * Troca o diretório do cache. Só o caminho antigo (products:recover) usa isto;
     * nulo volta ao diretório da configuração.
     */
    public function cacheIn(?string $dir): void
    {
        $this->cacheDir = $dir ?? (string) config('gerador.cache_dir');
    }

    /**
     * Baixa para o cache as imagens ainda não baixadas, sem mantê-las em memória.
     * Falhas ficam de fora do cache e são reportadas em `falhas` (chave do cache => mensagem).
     *
     * @param  Payload[]  $payloads
     * @return array{total: int, cached: int, downloaded: int, failed: int, falhas: array<string, string>}
     */
    public function aquecer(array $payloads): array
    {
        $bodies = [];

        foreach ($payloads as $payload) {
            foreach ($this->bodies($payload) as $body) {
                $bodies[$this->key($body)] = $body;
            }
        }

        $pending = array_filter($bodies, fn (string $key): bool => ! is_file($this->path($key)), ARRAY_FILTER_USE_KEY);

        $falhas = $this->request($pending);

        return [
            'total' => count($bodies),
            'cached' => count($bodies) - count($pending),
            'downloaded' => count($pending) - count($falhas),
            'failed' => count($falhas),
            'falhas' => $falhas,
        ];
    }

    /**
     * Mesmo que aquecer(); nome do caminho antigo (products:recover).
     *
     * @param  Payload[]  $payloads
     * @return array{total: int, cached: int, downloaded: int, failed: int, falhas: array<string, string>}
     */
    public function download(array $payloads): array
    {
        return $this->aquecer($payloads);
    }

    /**
     * Um caminho absoluto de JPEG por cópia (quantity, mínimo 1), agrupado por produto.
     * Baixa o que faltar no cache; falha da API lança RuntimeException.
     *
     * @return Collection<int, string>
     */
    public function caminhos(Payload $payload): Collection
    {
        $bodies = $this->bodies($payload);
        $keys = array_map(fn (array $body): string => $this->key($body), $bodies);

        /** Produtos com o mesmo conteúdo compartilham a chave e geram uma única requisição */
        $pending = array_filter(
            array_combine($keys, $bodies),
            fn (string $key): bool => ! is_file($this->path($key)),
            ARRAY_FILTER_USE_KEY,
        );

        $falhas = $this->request($pending);

        if ($falhas !== []) {
            throw new RuntimeException(reset($falhas));
        }

        $results = [];

        foreach ($payload->payloads as $index => $product) {
            $results[$product->product] ??= [];

            array_push($results[$product->product], ...array_fill(0, max(1, $product->quantity), $this->path($keys[$index])));
        }

        return collect($results)->collapse()->values();
    }

    /** Corpo enviado à API para cada produto do payload */
    private function bodies(Payload $payload): array
    {
        return array_map(fn (PayloadProduct $product): array => [
            ...$payload->toArray(),
            'payload' => $product->toArray(),
        ], $payload->payloads);
    }

    /**
     * Busca as imagens na API com janela deslizante de config('gerador.api_concorrencia')
     * requisições simultâneas e grava cada uma, já em JPEG, no cache.
     *
     * @param  array<string, array>  $bodies  corpo da requisição indexado pela chave do cache
     * @return array<string, string> mensagem de erro por chave do cache
     */
    private function request(array $bodies): array
    {
        if ($bodies === []) {
            return [];
        }

        File::ensureDirectoryExists($this->cacheDir);

        $concurrency = max(1, (int) config('gerador.api_concorrencia'));
        $timeout = (int) config('gerador.api_timeout');

        /** O segundo argumento do Http::pool é a janela: uma requisição nova entra assim que outra termina */
        $responses = Http::pool(fn (Pool $pool): array => array_map(
            fn (string $key, array $body) => $pool->as($key)
                ->baseUrl(config('services.template_placas.url'))
                ->timeout($timeout)
                ->acceptJson()
                /** format=jpg: a API devolve JPEG pronto; fora da chave do cache */
                ->post('/generate-image-product', [...$body, 'format' => 'jpg', 'quality' => self::JPEG_QUALITY]),
            array_keys($bodies),
            $bodies,
        ), $concurrency);

        $falhas = [];

        foreach ($responses as $key => $response) {
            try {
                $this->toCache((string) $key, $this->toJpeg($this->image($response)));
            } catch (\Throwable $th) {
                $falhas[(string) $key] = $th->getMessage();
            }
        }

        return $falhas;
    }

    /** O pool devolve a exceção no lugar da resposta quando a conexão falha */
    private function image(mixed $response): string
    {
        if ($response instanceof \Throwable) {
            throw new RuntimeException('Invalid response for api: '.$response->getMessage(), previous: $response);
        }

        if ($response->failed() || $response->json('status') !== 'success' || $response->json('image') === null) {
            throw new RuntimeException(sprintf(
                'Invalid response for api [%d]: %s',
                $response->status(),
                $response->json('image') ?? $response->json('message') ?? mb_substr($response->body(), 0, 300),
            ));
        }

        return $response->json('image');
    }

    /**
     * A API devolve JPEG (format=jpg), gravado como veio. Versões sem suporte ainda devolvem PNG
     * com transparência, que o FPDF desmonta pixel a pixel (~0,5 s por etiqueta): nesse caso a GD
     * converte, e a transparência vira fundo branco. Devolve os bytes do JPEG.
     */
    private function toJpeg(string $dataUrl): string
    {
        $bytes = base64_decode(substr($dataUrl, (int) strpos($dataUrl, ',') + 1), true);

        if ($bytes === false || $bytes === '') {
            throw new RuntimeException('Invalid image returned by api');
        }

        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return $bytes;
        }

        $source = imagecreatefromstring($bytes);

        if ($source === false) {
            throw new RuntimeException('Invalid image returned by api');
        }

        $width = imagesx($source);
        $height = imagesy($source);

        $jpeg = imagecreatetruecolor($width, $height);
        imagefill($jpeg, 0, 0, imagecolorallocate($jpeg, 255, 255, 255));
        imagecopy($jpeg, $source, 0, 0, 0, 0, $width, $height);

        ob_start();
        imagejpeg($jpeg, null, self::JPEG_QUALITY);

        return (string) ob_get_clean();
    }

    /** Loja, ID da linha e quantidade não aparecem na imagem, então ficam fora da chave */
    private function key(array $body): string
    {
        unset($body['store'], $body['payload']['nameplate_label_printing'], $body['payload']['quantity']);

        return sha1(json_encode($body));
    }

    private function path(string $key): string
    {
        return "{$this->cacheDir}/{$key}.jpg";
    }

    /** Grava em um arquivo temporário e renomeia, para outro processo nunca ler uma imagem pela metade */
    private function toCache(string $key, string $bytes): void
    {
        $tmp = "{$this->cacheDir}/{$key}.".getmypid().'.tmp';

        File::put($tmp, $bytes);
        File::move($tmp, $this->path($key));
    }
}
