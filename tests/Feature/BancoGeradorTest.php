<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BancoGerador;
use Tests\Support\Fabrica;
use Tests\TestCase;

class BancoGeradorTest extends TestCase
{
    use BancoGerador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usarBancoGerador();
    }

    public function test_cria_as_duas_conexoes_isoladas(): void
    {
        $id = Fabrica::resultado();

        $this->assertSame(1, $id);
        $this->assertSame(1, DB::connection('sqlsrv')->table('ETIQUETA_PLACAS_RESULTADO')->count());
        $this->assertFalse(Schema::connection('sqlsrv_secondary')->hasTable('ETIQUETA_PLACAS_RESULTADO'));
        $this->assertTrue(Schema::connection('sqlsrv_secondary')->hasTable('GERADOR_LOTES'));
        $this->assertFalse(Schema::connection('sqlsrv')->hasTable('GERADOR_LOTES'));
    }

    public function test_http_sem_fake_falha(): void
    {
        $this->expectException(\RuntimeException::class);

        Http::get('http://notificacao_http/x');
    }
}
