<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

use App\Gerador\Envio\RegistroRequisicao;

/**
 * O que muda entre os modos da notificação (GERADOR_NOTIFICACOES.MODO) depois que o plano está pronto:
 * onde os PDFs são gerados e o que é gravado. Escolhida por Gravacoes::para. Nenhuma implementação envia nada.
 */
interface Gravacao
{
    /**
     * Gera os PDFs, grava e fecha os lotes (FechamentoLotes) numa transação em sqlsrv_secondary.
     *
     * @return list<RegistroRequisicao> um por grupo, para EnvioNotificacao::enviar
     */
    public function gravar(PlanoMontagem $plano): array;
}
