<?php

declare(strict_types=1);

namespace App\Console\Commands\Gerador;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Limpeza do cache de imagens (spec 8.2, item 4), diária às 03:00. É limpeza da própria aplicação, prevista na spec.
 *
 * Apaga só arquivos regulares `*.jpg` diretamente dentro de config('gerador.cache_dir') com último acesso
 * (fileatime) há mais de 7 dias. Sem recursão, nunca segue link simbólico, nunca apaga diretório.
 * Recusa rodar (código 1) se o diretório estiver vazio na config, for a raiz ou não for um diretório.
 */
class LimparCache extends Command
{
    protected $signature = 'gerador:limpar-cache';

    protected $description = 'Apaga do cache de imagens os .jpg sem acesso há mais de 7 dias';

    public const DIAS = 7;

    public function handle(): int
    {
        $dir = (string) config('gerador.cache_dir');
        $real = $dir === '' ? false : realpath($dir);

        if ($real === false || $real === '/' || ! is_dir($real) || is_link($dir)) {
            $this->error("Diretório de cache inválido: '{$dir}'. Nada foi apagado.");
            Log::error('gerador.limpar_cache.recusado', ['dir' => $dir]);

            return self::FAILURE;
        }

        $limite = time() - self::DIAS * 86400;
        $apagados = 0;

        foreach (scandir($real) ?: [] as $nome) {
            if (! str_ends_with($nome, '.jpg')) {
                continue;
            }
            $caminho = $real.DIRECTORY_SEPARATOR.$nome;
            clearstatcache(true, $caminho);

            // is_link antes de is_file: is_file segue o link
            if (is_link($caminho) || ! is_file($caminho)) {
                continue;
            }
            $acesso = fileatime($caminho);
            if ($acesso === false || $acesso >= $limite) {
                continue;
            }
            if (@unlink($caminho)) {
                $apagados++;
            }
        }

        $this->info("Arquivos apagados: {$apagados}");
        Log::info('gerador.limpar_cache', ['dir' => $real, 'apagados' => $apagados]);

        return self::SUCCESS;
    }
}
