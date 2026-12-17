<?php

declare(strict_types=1);

namespace App\Providers;

use App\Gerador\Envio\EnvioNotificacao;
use App\Gerador\Envio\EnvioNotificacaoIntranet;
use App\Gerador\RegraLiberacao;
use Illuminate\Support\ServiceProvider;

/** Ligações do gerador de placas: o que depende de config e as interfaces com sua implementação */
final class GeradorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // bind (não singleton): a janela é lida da config a cada resolução, como antes de cada `new`
        $this->app->bind(RegraLiberacao::class, fn (): RegraLiberacao => new RegraLiberacao((string) config('gerador.janela_inicio')));

        $this->app->bind(EnvioNotificacao::class, EnvioNotificacaoIntranet::class);
    }
}
