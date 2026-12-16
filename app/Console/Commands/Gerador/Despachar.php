<?php

declare(strict_types=1);

namespace App\Console\Commands\Gerador;

use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\Modo;
use App\Enums\Gerador\NotificacaoStatus;
use App\Gerador\DataSql;
use App\Gerador\LotesLiberaveis;
use App\Jobs\LiberarLoja;
use App\Jobs\PrepararLote;
use App\Models\Gerador\GeradorLoja;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Despachante da fila (spec 8.2, itens 1 e 2), agendado a cada minuto sem sobreposição.
 *
 * Não envia nada nem chama o serviço de notificação: só muda status com UPDATE condicional e põe jobs
 * na fila. Quem envia é o LiberarLoja, pelo EnvioNotificacao (trava dupla).
 */
class Despachar extends Command
{
    protected $signature = 'gerador:despachar';

    protected $description = 'Marca lotes para preparação, despacha PrepararLote e LiberarLoja e encerra os lotes de lojas inativas';

    /** Motivo gravado em ERRO_MSG dos lotes de loja inativa */
    public const MOTIVO_INATIVA = 'loja inativa';

    public function handle(LotesLiberaveis $liberaveis): int
    {
        $inativos = $this->encerrarLojasInativas();
        $preparar = $this->despacharPreparacao();
        $liberar = $this->despacharLiberacao($liberaveis);

        $this->info("Lotes de lojas inativas: {$inativos}; preparação: {$preparar}; liberação: {$liberar}");
        Log::info('gerador.despachar', ['inativas' => $inativos, 'preparar' => $preparar, 'liberar' => $liberar]);

        return self::SUCCESS;
    }

    /** Loja que existe em GERADOR_LOJAS com ATIVA = 'S' (carga de LOJAS.ATIVA, spec 7) */
    private static function lojaAtiva(Builder $q): void
    {
        $q->select(DB::raw(1))
            ->from('GERADOR_LOJAS')
            ->whereColumn('GERADOR_LOJAS.LOJA', 'GERADOR_LOTES.LOJA')
            ->where('GERADOR_LOJAS.ATIVA', 'S');
    }

    /**
     * Spec 7: loja que ficou inativa leva os lotes pendentes para SEM_ITENS com o motivo.
     * Só PENDENTE/PREPARADO/ERRO sem reserva: lote reservado numa notificação segue o caminho dela.
     * Loja que não está em GERADOR_LOJAS não é tocada (o vigia avisa).
     */
    private function encerrarLojasInativas(): int
    {
        return GeradorLote::query()
            ->whereIn('STATUS', [LoteStatus::PENDENTE->value, LoteStatus::PREPARADO->value, LoteStatus::ERRO->value])
            ->whereNull('NOTIFICACAO_ID')
            ->whereExists(fn (Builder $q) => $q->select(DB::raw(1))
                ->from('GERADOR_LOJAS')
                ->whereColumn('GERADOR_LOJAS.LOJA', 'GERADOR_LOTES.LOJA')
                ->where(fn (Builder $q) => $q->where('GERADOR_LOJAS.ATIVA', '<>', 'S')->orWhereNull('GERADOR_LOJAS.ATIVA')))
            ->update(['STATUS' => LoteStatus::SEM_ITENS->value, 'ERRO_MSG' => self::MOTIVO_INATIVA]);
    }

    /**
     * PENDENTE (e ERRO com TENTATIVAS < máximo) → PREPARANDO, um UPDATE condicional por lote:
     * só o despachante cujo UPDATE mudou a linha enfileira o PrepararLote (nunca dois jobs para o mesmo lote).
     */
    private function despacharPreparacao(): int
    {
        $max = (int) config('gerador.tentativas_max');

        $candidatos = GeradorLote::query()
            ->whereNull('NOTIFICACAO_ID')
            ->where(fn ($q) => $q->where('STATUS', LoteStatus::PENDENTE->value)
                ->orWhere(fn ($q) => $q->where('STATUS', LoteStatus::ERRO->value)->where('TENTATIVAS', '<', $max)))
            ->whereExists(fn (Builder $q) => self::lojaAtiva($q))
            ->orderBy('LOTE_ID')
            ->get(['LOTE_ID', 'STATUS']);

        $despachados = 0;
        foreach ($candidatos as $lote) {
            $mudou = GeradorLote::query()
                ->whereKey($lote->LOTE_ID)
                ->whereNull('NOTIFICACAO_ID')
                ->where('STATUS', $lote->STATUS->value)
                ->when($lote->STATUS === LoteStatus::ERRO, fn ($q) => $q->where('TENTATIVAS', '<', $max))
                ->update(['STATUS' => LoteStatus::PREPARANDO->value]);

            if ($mudou !== 1) {
                continue;
            }

            try {
                PrepararLote::dispatch((int) $lote->LOTE_ID);
                $despachados++;
            } catch (Throwable $e) {
                // Sem job na fila o lote ficaria PREPARANDO para sempre: volta ao status de antes
                GeradorLote::query()
                    ->whereKey($lote->LOTE_ID)
                    ->where('STATUS', LoteStatus::PREPARANDO->value)
                    ->update(['STATUS' => $lote->STATUS->value]);

                throw $e;
            }
        }

        return $despachados;
    }

    /**
     * Um LiberarLoja (ShouldBeUnique por loja) para cada loja ativa com:
     * (a) lote PREPARADO sem notificação que a regra libera agora (LotesLiberaveis, a mesma leitura da reserva);
     * (b) notificação MONTANDO de execução morta (CRIADA_EM antes de agora − job_timeout − folga);
     * (c) notificação ERRO com lote PREPARADO ainda reservado e tentativas sobrando.
     * Retomada e reenvio são do próprio LiberarLoja::handle; aqui só se decide despachar.
     */
    private function despacharLiberacao(LotesLiberaveis $liberaveis): int
    {
        $agora = CarbonImmutable::now();

        // Custo fixo: GERADOR_LOJAS uma vez, o ciclo uma vez por H distinto; por loja, só a consulta dos lotes dela
        $horas = GeradorLoja::query()
            ->where('ATIVA', 'S')
            ->get(['LOJA', 'HORA_LIBERACAO'])
            ->mapWithKeys(fn (GeradorLoja $l): array => [(int) $l->LOJA => $l->HORA_LIBERACAO]);
        $fimCiclo = [];

        $comPreparado = GeradorLote::query()
            ->where('STATUS', LoteStatus::PREPARADO->value)
            ->where('MODO', Modo::atual()->value)
            ->whereNull('NOTIFICACAO_ID')
            ->whereExists(fn (Builder $q) => self::lojaAtiva($q))
            ->distinct()
            ->pluck('LOJA')
            ->map(fn ($l): int => (int) $l)
            ->filter(fn (int $loja): bool => $horas->has($loja))
            ->filter(function (int $loja) use ($liberaveis, $horas, $agora, &$fimCiclo): bool {
                $hora = $liberaveis->horaValida($loja, $horas->get($loja), $agora);
                if (! array_key_exists($hora, $fimCiclo)) {
                    $fimCiclo[$hora] = $liberaveis->fimPrimeiroCicloAposH($hora, $agora);
                }

                return $liberaveis->liberaveis($loja, $agora, $hora, $fimCiclo[$hora])->isNotEmpty();
            });

        $limite = $agora->subSeconds((int) config('gerador.job_timeout') + LiberarLoja::FOLGA_SEGUNDOS);
        $mortas = $this->lojasDeNotificacoes(GeradorNotificacao::query()
            ->where('STATUS', NotificacaoStatus::MONTANDO->value)
            ->where('CRIADA_EM', '<', DataSql::de($limite)));

        $comErro = $this->lojasDeNotificacoes(GeradorNotificacao::query()
            ->where('STATUS', NotificacaoStatus::ERRO->value)
            ->where('TENTATIVAS', '<', (int) config('gerador.tentativas_max'))
            ->whereExists(fn (Builder $q) => $q->select(DB::raw(1))
                ->from('GERADOR_LOTES')
                ->whereColumn('GERADOR_LOTES.NOTIFICACAO_ID', 'GERADOR_NOTIFICACOES.NOTIFICACAO_ID')
                ->where('GERADOR_LOTES.STATUS', LoteStatus::PREPARADO->value)));

        $lojas = $comPreparado->merge($mortas)->merge($comErro)->unique()->sort()->values();

        foreach ($lojas as $loja) {
            LiberarLoja::dispatch($loja);
        }

        return $lojas->count();
    }

    /** @return Collection<int, int> lojas ativas das notificações da consulta */
    private function lojasDeNotificacoes($query): Collection
    {
        return $query
            ->whereExists(fn (Builder $q) => $q->select(DB::raw(1))
                ->from('GERADOR_LOJAS')
                ->whereColumn('GERADOR_LOJAS.LOJA', 'GERADOR_NOTIFICACOES.LOJA')
                ->where('GERADOR_LOJAS.ATIVA', 'S'))
            ->distinct()
            ->pluck('LOJA')
            ->map(fn ($l): int => (int) $l);
    }
}
