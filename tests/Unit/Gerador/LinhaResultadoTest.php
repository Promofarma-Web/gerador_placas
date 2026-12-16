<?php

namespace Tests\Unit\Gerador;

use App\Gerador\LinhaResultado;
use Tests\TestCase;

class LinhaResultadoTest extends TestCase
{
    public function test_normalizar_tira_espacos_a_direita_de_tipo_e_folha(): void
    {
        $linha = LinhaResultado::normalizar((object) [
            'ID_TEMPLATE' => 95,
            'PROCFIT_TIPO' => 'PROMOCLUBE   ',
            'TIPO_FOLHA' => 'A4  ',
            'PRECO_VENDA' => 9.9,
        ]);

        $this->assertSame('PROMOCLUBE', $linha->PROCFIT_TIPO);
        $this->assertSame('A4', $linha->TIPO_FOLHA);
    }

    public function test_normalizar_mantem_nulos(): void
    {
        $linha = LinhaResultado::normalizar((object) ['ID_TEMPLATE' => 95, 'PROCFIT_TIPO' => null, 'TIPO_FOLHA' => null]);

        $this->assertNull($linha->PROCFIT_TIPO);
        $this->assertNull($linha->TIPO_FOLHA);
    }
}
