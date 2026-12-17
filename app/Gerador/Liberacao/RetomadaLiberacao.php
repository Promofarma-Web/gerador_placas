<?php

declare(strict_types=1);

namespace App\Gerador\Liberacao;

use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\NotificacaoStatus;
use App\Gerador\Reserva\ReservaLotes;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Retoma o que uma execução anterior do LiberarLoja deixou pela metade, sem nunca remontar o que já tem
 * requisições gravadas: MONTANDO/ERRO com requisições → só reenvia (ERRO até gerador.tentativas_max);
 * MONTANDO sem requisições (worker morto na montagem) → desfaz a reserva (DESFEITA). ENVIO_INCERTO e
 * DESFEITA nunca são tocadas; ERRO é só a recusa definitiva do serviço (4xx), reenviável; 5xx fica ENVIO_INCERTO.
 */
final readonly class RetomadaLiberacao
{
    /** Margem sobre o job_timeout para dar um worker como morto */
    public const FOLGA_SEGUNDOS = 120;

    public function __construct(
        private ReservaLotes $reserva,
        private ConclusaoLiberacao $conclusao,
    ) {}

    /**
     * Devolve false quando outra execução desta loja pode estar viva (MONTANDO mais nova que
     * job_timeout + FOLGA_SEGUNDOS): aí não mexe em nada. A fila database reentrega um job ainda em
     * execução depois do retry_after; desfazer a montagem de um worker vivo abriria espaço para dois envios.
     *
     * @param  int  $tentativasMax  tentativas do job: ERRO com TENTATIVAS nesse limite não é reenviada
     */
    public function retomar(int $loja, int $tentativasMax): bool
    {
        $limite = CarbonImmutable::now()->subSeconds((int) config('gerador.job_timeout') + self::FOLGA_SEGUNDOS);

        $abertas = GeradorNotificacao::query()
            ->where('LOJA', $loja)
            // Toda MONTANDO; ERRO (recusa do serviço) só com lote ainda reservado; DESFEITA nunca volta
            ->where(fn ($q) => $q->where('STATUS', NotificacaoStatus::MONTANDO->value)
                ->orWhere(fn ($q) => $q->where('STATUS', NotificacaoStatus::ERRO->value)
                    ->whereExists(fn ($q) => $q->select(DB::raw(1))
                        ->from('GERADOR_LOTES')
                        ->whereColumn('GERADOR_LOTES.NOTIFICACAO_ID', 'GERADOR_NOTIFICACOES.NOTIFICACAO_ID')
                        ->where('GERADOR_LOTES.STATUS', LoteStatus::PREPARADO->value))))
            ->orderBy('NOTIFICACAO_ID')
            ->get();

        $recente = $abertas->first(fn (GeradorNotificacao $n): bool => $n->STATUS === NotificacaoStatus::MONTANDO
            && ($n->CRIADA_EM === null || $n->CRIADA_EM->greaterThanOrEqualTo($limite)));

        if ($recente !== null) {
            Log::info('gerador.liberar.em_andamento', ['notificacao_id' => $recente->NOTIFICACAO_ID, 'loja' => $loja]);

            return false;
        }

        $comLotes = GeradorLote::query()
            ->whereIn('NOTIFICACAO_ID', $abertas->pluck('NOTIFICACAO_ID')->all() ?: [0])
            ->where('STATUS', LoteStatus::PREPARADO->value)
            ->distinct()
            ->pluck('NOTIFICACAO_ID')
            ->map(fn ($id): int => (int) $id)
            ->flip();

        foreach ($abertas as $n) {
            $montada = $this->montada($n);

            if (! $comLotes->has((int) $n->NOTIFICACAO_ID)) {
                // MONTANDO de execução morta sem lote pendente: não pode ficar MONTANDO para sempre
                if ($n->STATUS === NotificacaoStatus::MONTANDO) {
                    GeradorNotificacao::query()
                        ->whereKey($n->NOTIFICACAO_ID)
                        ->where('STATUS', NotificacaoStatus::MONTANDO->value)
                        ->update($montada
                            ? ['STATUS' => NotificacaoStatus::ERRO->value, 'ERRO_MSG' => 'Montagem interrompida com requisições gravadas e sem lote pendente; conferir']
                            : ['STATUS' => NotificacaoStatus::VAZIA->value, 'ERRO_MSG' => 'Montagem interrompida sem lote pendente']);
                }

                continue;
            }

            if (! $montada) {
                if ($n->STATUS === NotificacaoStatus::MONTANDO) {
                    $this->reserva->desfazer($n, 'Montagem interrompida antes de gravar as requisições');
                }

                continue;
            }

            if ($n->STATUS === NotificacaoStatus::ERRO && (int) $n->TENTATIVAS >= $tentativasMax) {
                Log::warning('gerador.liberar.tentativas_esgotadas', ['notificacao_id' => $n->NOTIFICACAO_ID, 'loja' => $loja]);

                continue;
            }

            $this->conclusao->reenviar($n, $loja);
        }

        return true;
    }

    /** A notificação já tem requisições gravadas (a montagem terminou): só falta enviar */
    private function montada(GeradorNotificacao $n): bool
    {
        return DB::connection('sqlsrv_secondary')
            ->table('GERADOR_LOTE_REQUISICOES as LR')
            ->join('GERADOR_LOTES as L', 'L.LOTE_ID', '=', 'LR.LOTE_ID')
            ->where('L.NOTIFICACAO_ID', $n->NOTIFICACAO_ID)
            ->exists();
    }
}
