<?php

namespace Tests\Unit\Gerador\Montagem;

use Tests\TestCase;

class SemEnvioTest extends TestCase
{
    public function test_montagem_nao_conhece_o_sender_nem_os_eventos_antigos(): void
    {
        // Garantia estrutural (lê o fonte). O comportamento da sombra é testado em
        // LiberarLojaTest::test_sombra_montada_e_enviada_nao_insere_requisicao_nem_envia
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
