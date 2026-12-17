<?php

namespace Tests\Unit\Gerador\Montagem;

use App\Enums\Gerador\Modo;
use App\Gerador\Montagem\GravacaoProducao;
use App\Gerador\Montagem\GravacaoSombra;
use App\Gerador\Montagem\Gravacoes;
use Tests\TestCase;

class GravacoesTest extends TestCase
{
    public function test_producao_grava_requisicoes(): void
    {
        $this->assertInstanceOf(GravacaoProducao::class, app(Gravacoes::class)->para(Modo::PRODUCAO));
    }

    public function test_sombra_nao_grava_requisicoes(): void
    {
        $this->assertInstanceOf(GravacaoSombra::class, app(Gravacoes::class)->para(Modo::SOMBRA));
    }

    public function test_modo_ausente_cai_em_sombra(): void
    {
        // Como no MontadorLoja original: só PRODUCAO grava; qualquer outro valor é sombra (o lado seguro)
        $this->assertInstanceOf(GravacaoSombra::class, app(Gravacoes::class)->para(null));
    }
}
