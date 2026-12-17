<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

use App\Gerador\Envio\RegistroRequisicao;

/**
 * Resultado de MontadorLoja::montar.
 *
 * Os registros são o que EnvioNotificacao::enviar recebe (o mesmo de RegistrosNotificacao::daNotificacao):
 * é o contrato com o envio, não um detalhe interno.
 */
final readonly class Montagem
{
    /**
     * @param  list<RegistroRequisicao>  $registros
     */
    public function __construct(
        public array $registros,
        public MetricasMontagem $metricas,
    ) {}

    /** Tudo substituído ou sem itens: não há o que enviar */
    public function vazia(): bool
    {
        return $this->registros === [];
    }
}
