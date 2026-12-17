<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\NotificacaoStatus;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use RuntimeException;

/**
 * Últimas escritas da montagem, nos dois modos, dentro da transação do chamador: os lotes SUBSTITUIDO e
 * SEM_ITENS e, por fim, a confirmação de que a notificação ainda é desta execução.
 */
final class FechamentoLotes
{
    /** Limite de parâmetros do SQL Server é 2.100: blocos de 2.000 */
    private const BLOCO = 2000;

    public function fechar(PlanoMontagem $plano): void
    {
        $this->marcarLotes($plano);
        $this->confirmarPosse($plano->notificacao);
    }

    private function marcarLotes(PlanoMontagem $plano): void
    {
        $n = $plano->notificacao;

        foreach ([[LoteStatus::SUBSTITUIDO, $plano->substituidos, null], [LoteStatus::SEM_ITENS, $plano->semItens, 'Sem linhas elegíveis na liberação']] as [$status, $ids, $msg]) {
            foreach (array_chunk($ids, self::BLOCO) as $bloco) {
                GeradorLote::query()
                    ->whereIn('LOTE_ID', $bloco)
                    ->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)
                    ->where('STATUS', LoteStatus::PREPARADO->value)
                    ->update(['STATUS' => $status->value, 'ERRO_MSG' => $msg]);
            }
        }
    }

    /**
     * Última escrita antes do commit: confirma que a notificação ainda é desta execução (MONTANDO).
     * Se outra execução a desfez no meio da montagem, lança e a transação volta atrás inteira:
     * nenhuma requisição fica gravada para uma notificação que não é mais nossa.
     */
    private function confirmarPosse(GeradorNotificacao $n): void
    {
        $confirmada = GeradorNotificacao::query()
            ->whereKey($n->NOTIFICACAO_ID)
            ->where('STATUS', NotificacaoStatus::MONTANDO->value)
            ->update(['ERRO_MSG' => null]);

        if ($confirmada !== 1) {
            throw new RuntimeException("Notificação {$n->NOTIFICACAO_ID} deixou de estar MONTANDO durante a montagem: sem posse, nada é gravado");
        }
    }
}
