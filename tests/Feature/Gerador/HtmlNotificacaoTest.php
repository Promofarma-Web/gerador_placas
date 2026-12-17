<?php

namespace Tests\Feature\Gerador;

use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * O HTML que a loja recebe não pode mudar com a refatoração dos registros: a view continua recebendo
 * arrays com `paths` e `folhas` (mesmo formato dos listeners antigos NotifyStore e NotifyStoreGrouped).
 */
class HtmlNotificacaoTest extends TestCase
{
    /** Registro fixo, no formato de array que a view lê */
    public static function registroFixo(): array
    {
        return [
            'requisicao' => 123,
            'paths' => ['print-16-12-2026-8-gondola-123_20261216070000.pdf', 'print-16-12-2026-8-gondola-123-1_20261216070000.pdf'],
            'folhas' => collect([
                ['tipo_folha' => 'A4', 'cor' => '#FFFFFF', 'cor_nome' => 'Branca', 'promocao' => false, 'tipo' => 'Etiqueta de gôndola'],
                ['tipo_folha' => 'A5', 'cor' => '#FFFF00', 'cor_nome' => 'Amarela', 'promocao' => true, 'tipo' => 'Placa <promo> & cia'],
            ]),
            'gondola' => [['PRODUTO' => 1001, 'ID_TEMPLATE' => 95, 'PRECO_VENDA' => '9,90']],
        ];
    }

    public static function pendenteFixo(): array
    {
        return [
            'requisicao' => 99,
            'paths' => ['print-15-12-2026-8-placa-99_20261215070000.pdf'],
            'folhas' => collect([['tipo_folha' => 'A4', 'cor' => '#FFC0CB', 'cor_nome' => 'Rosa', 'promocao' => true, 'tipo' => 'PromoClube']]),
            'gondola' => [],
        ];
    }

    public function test_html_da_notificacao_com_registro_fixo_nao_muda(): void
    {
        URL::forceRootUrl('http://gerador.test');
        $html = view('notification-content', [
            'registros' => [self::registroFixo()],
            'pendentes' => [self::pendenteFixo()],
        ])->render();

        $this->assertSame(file_get_contents(base_path('tests/fixtures/html/notification-content.html')), $html);
    }
}
