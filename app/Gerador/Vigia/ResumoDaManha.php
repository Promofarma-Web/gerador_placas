<?php

declare(strict_types=1);

namespace App\Gerador\Vigia;

use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\Modo;
use App\Enums\Gerador\NotificacaoStatus;
use App\Enums\Gerador\NotificacaoTipo;
use App\Gerador\DataSql;
use App\Gerador\LotesLiberaveis;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Spec 8.8: uma linha por dia, quando toda loja ativa com H passado e lote da noite estiver notificada
 * (MANHA de hoje ENVIADA, ou SOMBRA/VAZIA) ou atrasada há mais de atraso_min. Lojas sem lote da noite ficam
 * fora da conta. A chave em cache por data impede repetir: calcular() só a consulta, marcarEmitido() a grava
 * (a Vigilancia só escreve o resumo no log se marcarEmitido() ganhar a chave).
 */
final class ResumoDaManha
{
    /** Minutos depois de H em que a loja ainda conta como notificada no horário (spec 8.8: até 07:15) */
    private const NO_HORARIO_MIN = 15;

    /**
     * Sem efeito colateral: só lê o banco e a chave do dia.
     *
     * @return ?array<string, mixed> contexto da linha do resumo, ou nulo quando ainda não é hora ou já saiu hoje
     */
    public function calcular(ContextoVigia $contexto): ?array
    {
        $agora = $contexto->agora;
        $daNoite = $contexto->daNoite;
        $lojas = $contexto->lojas;

        if ($daNoite->isEmpty() || Cache::has($this->chave($agora))) {
            return null;
        }

        $feitas = [NotificacaoStatus::ENVIADA, NotificacaoStatus::SOMBRA, NotificacaoStatus::VAZIA];
        $manhas = GeradorNotificacao::query()
            ->where('TIPO', NotificacaoTipo::MANHA->value)
            ->where('MODO', Modo::atual()->value)
            ->whereIn('STATUS', array_map(fn (NotificacaoStatus $s): string => $s->value, $feitas))
            ->where('CRIADA_EM', '>=', DataSql::de($agora->startOfDay()))
            ->whereIn('LOJA', $daNoite->keys()->all())
            ->get(['LOJA', 'CRIADA_EM', 'ENVIADA_EM'])
            ->groupBy(fn (GeradorNotificacao $n): int => (int) $n->LOJA);

        $atraso = (int) config('gerador.vigia.atraso_min');
        $noHorario = 0;
        $atrasadas = [];
        $ultimo = null;
        $primeiroH = null;
        $consideradas = $daNoite->count();

        foreach ($daNoite->keys() as $loja) {
            $h = LotesLiberaveis::hojeAs($lojas->get($loja), $agora);
            $instante = $manhas->get($loja)
                ?->map(fn (GeradorNotificacao $n): CarbonImmutable => CarbonImmutable::instance($n->ENVIADA_EM ?? $n->CRIADA_EM))
                ->filter(fn (CarbonImmutable $i): bool => $i->gte($h))
                ->min();

            if ($instante === null) {
                // Lotes da noite todos SEM_ITENS/SUBSTITUIDO e nenhuma MANHA: nada a notificar, fica fora da conta
                if ($daNoite->get($loja)->every(fn (GeradorLote $l): bool => in_array($l->STATUS, [LoteStatus::SEM_ITENS, LoteStatus::SUBSTITUIDO], true))) {
                    $consideradas--;

                    continue;
                }
                if ($agora->lt($h->addMinutes($atraso))) {
                    return null; // ainda dentro do prazo: o resumo espera
                }
                $atrasadas[] = $loja;
                $primeiroH = $primeiroH === null || $h->lt($primeiroH) ? $h : $primeiroH;

                continue;
            }

            $primeiroH = $primeiroH === null || $h->lt($primeiroH) ? $h : $primeiroH;
            $ultimo = $ultimo === null || $instante->gt($ultimo) ? $instante : $ultimo;
            if ($instante->lte($h->addMinutes(self::NO_HORARIO_MIN))) {
                $noHorario++;
            } else {
                $atrasadas[] = $loja;
            }
        }

        if ($consideradas === 0) {
            return null;
        }

        sort($atrasadas);

        return [
            'loja' => null,
            'data' => $agora->toDateString(),
            'lojas' => $consideradas,
            'notificadas_ate_h15' => $noHorario,
            'atrasadas' => $atrasadas,
            'tempo_total_min' => $ultimo === null ? null : Minutos::entre($primeiroH, $ultimo),
            'minutos' => Minutos::entre($primeiroH, $agora),
        ];
    }

    /**
     * Grava a chave do dia (Cache::add, atômico). Devolve false se outra execução já gravou: o resumo não sai duas vezes.
     */
    public function marcarEmitido(CarbonImmutable $agora): bool
    {
        return Cache::add($this->chave($agora), true, now()->addDays(2));
    }

    private function chave(CarbonImmutable $agora): string
    {
        return 'gerador:vigia:resumo:'.$agora->toDateString();
    }
}
