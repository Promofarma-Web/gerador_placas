<?php

namespace Tests\Unit\Gerador\Montagem;

use App\Gerador\Montagem\PdfsMovidos;
use App\Models\Gerador\GeradorNotificacao;
use Tests\TestCase;

class PdfsMovidosTest extends TestCase
{
    private function pasta(): string
    {
        $dir = sys_get_temp_dir().'/pdfs-movidos-'.bin2hex(random_bytes(6));
        mkdir($dir.'/de', 0755, true);
        mkdir($dir.'/para', 0755, true);

        return $dir;
    }

    public function test_devolver_traz_de_volta_so_o_que_foi_movido(): void
    {
        $dir = $this->pasta();
        file_put_contents($dir.'/de/a.pdf', 'a');
        file_put_contents($dir.'/de/b.pdf', 'b');
        $movidos = new PdfsMovidos;

        $movidos->mover($dir.'/de/a.pdf', $dir.'/para/a.pdf');
        $this->assertFileExists($dir.'/para/a.pdf');

        $movidos->devolver((new GeradorNotificacao)->forceFill(['NOTIFICACAO_ID' => 1]));

        $this->assertFileExists($dir.'/de/a.pdf');
        $this->assertFileDoesNotExist($dir.'/para/a.pdf');
        $this->assertFileExists($dir.'/de/b.pdf');
    }

    public function test_depois_de_fixados_nao_devolve(): void
    {
        $dir = $this->pasta();
        file_put_contents($dir.'/de/a.pdf', 'a');
        $movidos = new PdfsMovidos;

        $movidos->mover($dir.'/de/a.pdf', $dir.'/para/a.pdf');
        $movidos->fixar();
        $movidos->devolver((new GeradorNotificacao)->forceFill(['NOTIFICACAO_ID' => 1]));

        $this->assertFileExists($dir.'/para/a.pdf');
        $this->assertFileDoesNotExist($dir.'/de/a.pdf');
    }

    public function test_falha_ao_mover_lanca(): void
    {
        $dir = $this->pasta();

        // rename() sem @: o aviso do PHP vira ErrorException no Laravel; sem ele, RuntimeException
        $this->expectException(\Exception::class);
        (new PdfsMovidos)->mover($dir.'/de/nao-existe.pdf', $dir.'/para/x.pdf');
    }
}
