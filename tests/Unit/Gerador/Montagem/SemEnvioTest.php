<?php

namespace Tests\Unit\Gerador\Montagem;

use Tests\TestCase;

class SemEnvioTest extends TestCase
{
    public function test_montagem_nao_conhece_o_sender_nem_os_eventos_antigos(): void
    {
        // Mesma garantia estrutural do LiberarLojaTest, para as classes que saíram do MontadorLoja
        $arquivos = glob(base_path('app/Gerador/Montagem/*.php'));
        $this->assertNotEmpty($arquivos);

        foreach ($arquivos as $arquivo) {
            $codigo = file_get_contents($arquivo);
            $this->assertStringNotContainsString('NotificationSender', $codigo, $arquivo);
            $this->assertStringNotContainsString('PaperGenerated', $codigo, $arquivo);
            $this->assertStringNotContainsString('StorePapersGenerated', $codigo, $arquivo);
            $this->assertStringNotContainsString('EnvioNotificacao->', $codigo, $arquivo);
        }
    }

    public function test_sombra_nao_grava_requisicao(): void
    {
        $codigo = file_get_contents(base_path('app/Gerador/Montagem/GravacaoSombra.php'));

        $this->assertStringNotContainsString('RequestLogger', $codigo);
        $this->assertStringNotContainsString('GravadorRequisicoes', $codigo);
        $this->assertStringNotContainsString('->table(', $codigo);
    }
}
