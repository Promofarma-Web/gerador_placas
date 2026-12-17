<?php

declare(strict_types=1);

namespace App\Gerador\Despacho;

use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\Modo;
use App\Enums\Gerador\NotificacaoStatus;
use App\Gerador\DataSql;
use App\Gerador\FiltroLojaAtiva;
use App\Gerador\LotesLiberaveis;
use App\Jobs\LiberarLoja;
use App\Models\Gerador\GeradorLoja;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Um LiberarLoja (ShouldBeUnique por loja) para cada loja ativa com:
 * (a) lote PREPARADO sem notificação que a regra libera agora (LotesLiberaveis, a mesma leitura da reserva);
 * (b) notificação MONTANDO de execução morta (CRIADA_EM antes de agora − job_timeout − folga);
 * (c) notificação ERRO com lote PREPARADO ainda reservado e tentativas sobrando.
 * Retomada e reenvio são do próprio LiberarLoja::handle; aqui só se decide despachar.
 */
final readonly class DespachoLiberacao
{
    public function __construct(private LotesLiberaveis $liberaveis) {}

    /** @return int jobs LiberarLoja enfileirados (um por loja) */
    public function despachar(CarbonImmutable $agora): int
    {
        $lojas = $this->comPreparadoLiberavel($agora)
            ->merge($this->comNotificacaoMorta($agora))
            ->merge($this->comErroReenviavel())
            ->unique()
            ->sort()
            ->values();

        foreach ($lojas as $loja) {
            LiberarLoja::dispatch($loja);
        }

        return $lojas->count();
    }

    /** @return Collection<int, int> (a) */
    private function comPreparadoLiberavel(CarbonImmutable $agora): Collection
    {
        // Custo fixo: GERADOR_LOJAS uma vez, o ciclo uma vez por H distinto; por loja, só a consulta dos lotes dela
        $horas = GeradorLoja::query()
            ->where('ATIVA', 'S')
            ->get(['LOJA', 'HORA_LIBERACAO'])
            ->mapWithKeys(fn (GeradorLoja $l): array => [(int) $l->LOJA => $l->HORA_LIBERACAO]);
        $fimCiclo = [];

        return GeradorLote::query()
            ->where('STATUS', LoteStatus::PREPARADO->value)
            ->where('MODO', Modo::atual()->value)
            ->whereNull('NOTIFICACAO_ID')
            ->whereExists(fn (Builder $q) => FiltroLojaAtiva::deLotes($q))
            ->distinct()
            ->pluck('LOJA')
            ->map(fn ($l): int => (int) $l)
            ->filter(fn (int $loja): bool => $horas->has($loja))
            ->filter(function (int $loja) use ($horas, $agora, &$fimCiclo): bool {
                $hora = $this->liberaveis->horaValida($loja, $horas->get($loja), $agora);
                if (! array_key_exists($hora, $fimCiclo)) {
                    $fimCiclo[$hora] = $this->liberaveis->fimPrimeiroCicloAposH($hora, $agora);
                }

                return $this->liberaveis->liberaveis($loja, $agora, $hora, $fimCiclo[$hora])->isNotEmpty();
            });
    }

    /** @return Collection<int, int> (b) */
    private function comNotificacaoMorta(CarbonImmutable $agora): Collection
    {
        $limite = $agora->subSeconds((int) config('gerador.job_timeout') + LiberarLoja::FOLGA_SEGUNDOS);

        return $this->lojasDeNotificacoes(GeradorNotificacao::query()
            ->where('STATUS', NotificacaoStatus::MONTANDO->value)
            ->where('CRIADA_EM', '<', DataSql::de($limite)));
    }

    /** @return Collection<int, int> (c) */
    private function comErroReenviavel(): Collection
    {
        return $this->lojasDeNotificacoes(GeradorNotificacao::query()
            ->where('STATUS', NotificacaoStatus::ERRO->value)
            ->where('TENTATIVAS', '<', (int) config('gerador.tentativas_max'))
            ->whereExists(fn (Builder $q) => $q->select(DB::raw(1))
                ->from('GERADOR_LOTES')
                ->whereColumn('GERADOR_LOTES.NOTIFICACAO_ID', 'GERADOR_NOTIFICACOES.NOTIFICACAO_ID')
                ->where('GERADOR_LOTES.STATUS', LoteStatus::PREPARADO->value)));
    }

    /** @return Collection<int, int> lojas ativas das notificações da consulta */
    private function lojasDeNotificacoes(EloquentBuilder $query): Collection
    {
        return $query
            ->whereExists(fn (Builder $q) => FiltroLojaAtiva::deNotificacoes($q))
            ->distinct()
            ->pluck('LOJA')
            ->map(fn ($l): int => (int) $l);
    }
}
