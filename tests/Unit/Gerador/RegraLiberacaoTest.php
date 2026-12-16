<?php

namespace Tests\Unit\Gerador;

use App\Enums\Gerador\NotificacaoTipo;
use App\Gerador\RegraLiberacao;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class RegraLiberacaoTest extends TestCase
{
    private function t(string $quando): CarbonImmutable
    {
        return CarbonImmutable::parse($quando, 'America/Sao_Paulo');
    }

    private function regra(): RegraLiberacao
    {
        return new RegraLiberacao('22:00');
    }

    public function test_lote_da_noite_retido_antes_do_ciclo_das_7(): void
    {
        $agora = $this->t('2026-12-16 07:02');
        $publicado = $this->t('2026-12-15 23:00');

        $this->assertFalse($this->regra()->liberavel($publicado, $agora->startOfDay(), '07:00', null, $agora));
    }

    public function test_lote_da_noite_libera_apos_ciclo_das_7(): void
    {
        $agora = $this->t('2026-12-16 07:05');
        $publicado = $this->t('2026-12-15 23:00');

        $this->assertTrue($this->regra()->liberavel($publicado, $agora->startOfDay(), '07:00', $this->t('2026-12-16 07:04'), $agora));
        $this->assertSame(NotificacaoTipo::MANHA, $this->regra()->tipo($publicado, '07:00', $agora));
    }

    public function test_lote_do_dia_libera_na_hora(): void
    {
        $agora = $this->t('2026-12-16 10:05');
        $publicado = $this->t('2026-12-16 10:00');

        $this->assertTrue($this->regra()->liberavel($publicado, $agora->startOfDay(), '07:00', $this->t('2026-12-16 07:04'), $agora));
        $this->assertSame(NotificacaoTipo::AVULSA, $this->regra()->tipo($publicado, '07:00', $agora));
    }

    public function test_lote_18h_sai_na_hora(): void
    {
        $agora = $this->t('2026-12-16 18:35');
        $publicado = $this->t('2026-12-16 18:30');

        $this->assertTrue($this->regra()->liberavel($publicado, $agora->startOfDay(), '07:00', $this->t('2026-12-16 07:04'), $agora));
    }

    public function test_virada_do_dia(): void
    {
        $antes = $this->t('2026-12-16 07:02');
        $depois = $this->t('2026-12-16 07:05');
        $ciclo = $this->t('2026-12-16 07:04');

        foreach (['2026-12-15 23:50', '2026-12-16 00:05'] as $quando) {
            $publicado = $this->t($quando);
            $this->assertFalse($this->regra()->liberavel($publicado, $antes->startOfDay(), '07:00', null, $antes), $quando);
            $this->assertTrue($this->regra()->liberavel($publicado, $depois->startOfDay(), '07:00', $ciclo, $depois), $quando);
            $this->assertSame(NotificacaoTipo::MANHA, $this->regra()->tipo($publicado, '07:00', $depois), $quando);
        }
    }

    public function test_loja_24h_hora_2(): void
    {
        $agora = $this->t('2026-12-16 02:10');
        $ciclo = $this->t('2026-12-16 02:03');

        $noite = $this->t('2026-12-15 23:00');
        $this->assertFalse($this->regra()->liberavel($noite, $agora->startOfDay(), '02:00', null, $agora));
        $this->assertTrue($this->regra()->liberavel($noite, $agora->startOfDay(), '02:00', $ciclo, $agora));
        $this->assertSame(NotificacaoTipo::MANHA, $this->regra()->tipo($noite, '02:00', $agora));

        $depoisDeH = $this->t('2026-12-16 03:00');
        $this->assertSame(NotificacaoTipo::AVULSA, $this->regra()->tipo($depoisDeH, '02:00', $this->t('2026-12-16 03:05')));
        $this->assertTrue($this->regra()->liberavel($depoisDeH, $agora->startOfDay(), '02:00', null, $this->t('2026-12-16 03:05')));
    }

    public function test_promocao_futura_nao_libera(): void
    {
        $agora = $this->t('2026-12-16 10:05');
        $publicado = $this->t('2026-12-16 10:00');

        $this->assertFalse($this->regra()->liberavel($publicado, $this->t('2026-12-17 00:00'), '07:00', null, $agora));
    }

    public function test_lote_da_noite_nao_usa_ciclo_de_hoje_cedo(): void
    {
        $agora = $this->t('2026-12-16 23:30');
        $publicado = $this->t('2026-12-16 23:00');

        $this->assertFalse($this->regra()->liberavel($publicado, $agora->startOfDay(), '07:00', $this->t('2026-12-16 07:04'), $agora));
    }

    public function test_lote_atrasado_de_dias_atras_libera(): void
    {
        $agora = $this->t('2026-12-16 10:00');
        $publicado = $this->t('2026-12-14 23:00');

        $this->assertTrue($this->regra()->liberavel($publicado, $agora->startOfDay(), '07:00', null, $agora));
    }

    public function test_antes_de_h_ainda_retido_mesmo_com_ciclo_nao_nulo(): void
    {
        $agora = $this->t('2026-12-16 06:00');
        $publicado = $this->t('2026-12-15 23:00');

        $this->assertFalse($this->regra()->liberavel($publicado, $agora->startOfDay(), '07:00', $this->t('2026-12-16 07:04'), $agora));
    }

    public function test_h_igual_ou_depois_da_janela_lanca_excecao(): void
    {
        foreach (['22:00', '23:00'] as $h) {
            try {
                $this->regra()->tipo($this->t('2026-12-16 10:00'), $h, $this->t('2026-12-16 10:05'));
                $this->fail("Era esperada exceção para H {$h}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($h, $e->getMessage());
            }
        }
    }

    public function test_h_vazio_ou_invalido_lanca_excecao(): void
    {
        foreach (['', 'abc', '25:00', '7h', "07:00\n"] as $h) {
            $agora = $this->t('2026-12-16 10:05');
            try {
                $this->regra()->liberavel($agora, $agora->startOfDay(), $h, null, $agora);
                $this->fail("Era esperada exceção para H '{$h}'");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("'{$h}'", $e->getMessage());
            }
        }
    }

    public function test_hora_com_um_digito_equivale_a_dois(): void
    {
        $agora = $this->t('2026-12-16 07:05');
        $publicado = $this->t('2026-12-15 23:00');

        $this->assertSame(NotificacaoTipo::MANHA, $this->regra()->tipo($publicado, '7:00', $agora));
        $this->assertFalse($this->regra()->liberavel($publicado, $agora->startOfDay(), '7:00', null, $agora));
        $this->assertTrue($this->regra()->liberavel($publicado, $agora->startOfDay(), '7:00', $this->t('2026-12-16 07:04'), $agora));
    }

    public function test_h_invalido_lanca_mesmo_com_promocao_futura(): void
    {
        $agora = $this->t('2026-12-16 10:05');
        $this->expectException(\InvalidArgumentException::class);
        $this->regra()->liberavel($agora, $this->t('2026-12-17 00:00'), 'abc', null, $agora);
    }

    public function test_fuso_diferente_e_convertido_para_o_de_agora(): void
    {
        $publicado = CarbonImmutable::parse('2026-12-15 23:00', 'UTC'); // 20:00 em São Paulo
        $agora = $this->t('2026-12-16 10:00');

        $this->assertSame(NotificacaoTipo::AVULSA, $this->regra()->tipo($publicado, '07:00', $agora));
        $this->assertTrue($this->regra()->liberavel($publicado, $agora->startOfDay(), '07:00', null, $agora));
    }

    public function test_fronteiras_da_janela(): void
    {
        $agora = $this->t('2026-12-17 08:00');

        $this->assertSame(NotificacaoTipo::MANHA, $this->regra()->tipo($this->t('2026-12-16 22:00'), '07:00', $agora));
        $this->assertSame(NotificacaoTipo::AVULSA, $this->regra()->tipo($this->t('2026-12-16 21:59:59'), '07:00', $agora));
        $this->assertSame(NotificacaoTipo::AVULSA, $this->regra()->tipo($this->t('2026-12-17 07:00'), '07:00', $agora));
    }

    public function test_h_com_segundos_e_fracao(): void
    {
        $agora = $this->t('2026-12-16 07:05');
        $publicado = $this->t('2026-12-15 23:00');

        $this->assertSame(NotificacaoTipo::MANHA, $this->regra()->tipo($publicado, '07:00:00.0000000', $agora));
        $this->assertFalse($this->regra()->liberavel($publicado, $agora->startOfDay(), '07:00:00.0000000', null, $agora));
    }
}
