<?php

declare(strict_types=1);

namespace App\Console\Commands\Gerador;

use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\Modo;
use App\Enums\Gerador\NotificacaoStatus;
use App\Enums\Gerador\NotificacaoTipo;
use App\Gerador\DataSql;
use App\Gerador\LotesLiberaveis;
use App\Jobs\LiberarLoja;
use App\Models\Gerador\GeradorCiclo;
use App\Models\Gerador\GeradorLoja;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Vigia (spec 8.2, item 3), a cada 5 min. Só lê o banco e escreve no log (canal stack, nível alert),
 * uma linha por situação, sempre com `loja` e `minutos`. Nunca muda status, nunca despacha e nunca envia.
 *
 * Situações: loja ativa com lote da noite sem liberação depois de H + atraso_min; lote PREPARANDO há mais de
 * preparando_min; lote ERRO esgotado; ciclo do job atrasado; notificação ENVIO_INCERTO (conferência humana);
 * MONTANDO de execução morta; notificação SOMBRA em modo PRODUCAO com lote parado (notificar_lojas desligado);
 * notificação ERRO esgotada ou sem lote reservado (ninguém reenvia); lote em aberto de loja sem cadastro em GERADOR_LOJAS.
 * DESFEITA é estado normal e nunca gera alerta. Uma vez por dia, o resumo da manhã (spec 8.8), em nível info.
 */
class Vigia extends Command
{
    protected $signature = 'gerador:vigia';

    protected $description = 'Registra no log os alertas da fila do gerador e o resumo da manhã';

    /** Status de lote que já terminou: não está atrasado */
    private const FINAIS = [LoteStatus::LIBERADO, LoteStatus::SUBSTITUIDO, LoteStatus::SEM_ITENS];

    /** Alertas sobre notificações e ERRO só olham os últimos dias, para o histórico não alertar para sempre */
    private const DIAS_ALERTA = 2;

    /** Minutos depois de H em que a loja ainda conta como notificada no horário (spec 8.8: até 07:15) */
    private const NO_HORARIO_MIN = 15;

    private int $alertas = 0;

    public function handle(LotesLiberaveis $liberaveis): int
    {
        $agora = CarbonImmutable::now();
        $desde = $agora->startOfDay()->subDays(self::DIAS_ALERTA - 1);

        $lojas = GeradorLoja::query()
            ->where('ATIVA', 'S')
            ->get(['LOJA', 'HORA_LIBERACAO'])
            ->mapWithKeys(fn (GeradorLoja $l): array => [(int) $l->LOJA => $liberaveis->horaValida((int) $l->LOJA, $l->HORA_LIBERACAO, $agora)]);

        $daNoite = $this->lotesDaNoite($lojas, $agora);

        $this->lojasAtrasadas($daNoite, $lojas, $agora);
        $this->preparandoDemorado($agora);
        $this->erroEsgotado($agora, $desde);
        $this->cicloAtrasado($agora);
        $this->notificacoes($agora, $desde);
        $this->notificacaoErroEsgotada($agora, $desde);
        $this->lojaSemCadastro($agora, $desde);
        $this->resumoDaManha($daNoite, $lojas, $agora);

        $this->info("Alertas: {$this->alertas}");

        return self::SUCCESS;
    }

    private function alertar(string $situacao, array $contexto): void
    {
        $this->alertas++;
        Log::channel('stack')->alert($situacao, $contexto);
    }

    private static function minutos(mixed $desde, CarbonImmutable $agora): int
    {
        return (int) floor(CarbonImmutable::instance($desde)->diffInMinutes($agora, false));
    }

    /**
     * Lotes do modo atual publicados na janela desta noite (janela_inicio de ontem até o H de hoje da loja),
     * de lojas ativas cujo H de hoje já passou, com LIBERAR_A_PARTIR até hoje. Inclui os já finalizados.
     *
     * @param  Collection<int, string>  $lojas
     * @return Collection<int, Collection<int, GeradorLote>> por loja
     */
    private function lotesDaNoite(Collection $lojas, CarbonImmutable $agora): Collection
    {
        $inicio = $agora->subDay()->setTimeFromTimeString((string) config('gerador.janela_inicio'));

        return GeradorLote::query()
            ->where('MODO', Modo::atual()->value)
            ->where('PUBLICADO_EM', '>=', DataSql::de($inicio))
            ->where('PUBLICADO_EM', '<', DataSql::de($agora))
            ->whereExists(fn (Builder $q) => $q->select(DB::raw(1))
                ->from('GERADOR_LOJAS')
                ->whereColumn('GERADOR_LOJAS.LOJA', 'GERADOR_LOTES.LOJA')
                ->where('GERADOR_LOJAS.ATIVA', 'S'))
            ->orderBy('LOTE_ID')
            ->get(['LOTE_ID', 'LOJA', 'STATUS', 'PUBLICADO_EM', 'LIBERAR_A_PARTIR', 'NOTIFICACAO_ID'])
            ->filter(function (GeradorLote $l) use ($lojas, $agora): bool {
                $h = LotesLiberaveis::hojeAs($lojas->get((int) $l->LOJA, '07:00'), $agora);

                return $h->lte($agora)
                    && CarbonImmutable::instance($l->PUBLICADO_EM)->lt($h)
                    && ($l->LIBERAR_A_PARTIR === null || CarbonImmutable::instance($l->LIBERAR_A_PARTIR)->startOfDay()->lte($agora->startOfDay()));
            })
            ->groupBy(fn (GeradorLote $l): int => (int) $l->LOJA);
    }

    /** Spec 8.2 item 3: depois de H + atraso_min, loja ativa com lote da noite ainda não liberado */
    private function lojasAtrasadas(Collection $daNoite, Collection $lojas, CarbonImmutable $agora): void
    {
        $atraso = (int) config('gerador.vigia.atraso_min');

        foreach ($daNoite as $loja => $lotes) {
            $h = LotesLiberaveis::hojeAs($lojas->get($loja), $agora);
            $pendentes = $lotes->reject(fn (GeradorLote $l): bool => in_array($l->STATUS, self::FINAIS, true))->values();

            if ($pendentes->isEmpty() || $agora->lt($h->addMinutes($atraso))) {
                continue;
            }

            $this->alertar('gerador.vigia.loja_atrasada', [
                'loja' => $loja,
                'lote_id' => (int) $pendentes->first()->LOTE_ID,
                'lotes' => $pendentes->map(fn (GeradorLote $l): int => (int) $l->LOTE_ID)->all(),
                'hora_liberacao' => $h->format('H:i'),
                'minutos' => self::minutos($h, $agora),
            ]);
        }
    }

    /**
     * Lote PREPARANDO há mais de preparando_min. Não há coluna com o início da preparação:
     * a referência é PUBLICADO_EM (o despachante marca PREPARANDO no minuto seguinte à publicação).
     */
    private function preparandoDemorado(CarbonImmutable $agora): void
    {
        $limite = $agora->subMinutes((int) config('gerador.vigia.preparando_min'));

        GeradorLote::query()
            ->where('STATUS', LoteStatus::PREPARANDO->value)
            ->where('PUBLICADO_EM', '<', DataSql::de($limite))
            ->orderBy('LOTE_ID')
            ->get(['LOTE_ID', 'LOJA', 'PUBLICADO_EM', 'TENTATIVAS'])
            ->each(fn (GeradorLote $l) => $this->alertar('gerador.vigia.preparando_demorado', [
                'loja' => (int) $l->LOJA,
                'lote_id' => (int) $l->LOTE_ID,
                'tentativas' => (int) $l->TENTATIVAS,
                'minutos' => self::minutos($l->PUBLICADO_EM, $agora),
            ]));
    }

    /** Lote ERRO sem tentativa sobrando (o despachante não tenta mais) */
    private function erroEsgotado(CarbonImmutable $agora, CarbonImmutable $desde): void
    {
        GeradorLote::query()
            ->where('STATUS', LoteStatus::ERRO->value)
            ->where('TENTATIVAS', '>=', (int) config('gerador.tentativas_max'))
            ->where('PUBLICADO_EM', '>=', DataSql::de($desde))
            ->orderBy('LOTE_ID')
            ->get(['LOTE_ID', 'LOJA', 'PUBLICADO_EM', 'ERRO_MSG'])
            ->each(fn (GeradorLote $l) => $this->alertar('gerador.vigia.erro_esgotado', [
                'loja' => (int) $l->LOJA,
                'lote_id' => (int) $l->LOTE_ID,
                'erro' => mb_substr((string) $l->ERRO_MSG, 0, 300),
                'minutos' => self::minutos($l->PUBLICADO_EM, $agora),
            ]));
    }

    /** Último FIM de ciclo do job do ERP há mais de ciclo_atrasado_min, só dentro do horário configurado do job */
    private function cicloAtrasado(CarbonImmutable $agora): void
    {
        if (! self::dentroDoHorario($agora->format('H:i'), (string) config('gerador.vigia_ciclo_inicio', '00:00'), (string) config('gerador.vigia_ciclo_fim', '24:00'))) {
            return;
        }

        $fim = GeradorCiclo::query()->whereNotNull('FIM')->orderByDesc('FIM')->value('FIM');

        if ($fim === null) {
            return;
        }

        $minutos = self::minutos(CarbonImmutable::parse($fim), $agora);
        if ($minutos > (int) config('gerador.vigia.ciclo_atrasado_min')) {
            $this->alertar('gerador.vigia.ciclo_atrasado', ['loja' => null, 'ultimo_fim' => (string) $fim, 'minutos' => $minutos]);
        }
    }

    /**
     * Lote em aberto de loja que não está em GERADOR_LOJAS: o despachante não prepara nem libera
     * (só loja com ATIVA = 'S'), então precisa de cadastro. Uma linha por loja.
     */
    private function lojaSemCadastro(CarbonImmutable $agora, CarbonImmutable $desde): void
    {
        GeradorLote::query()
            ->whereIn('STATUS', [LoteStatus::PENDENTE->value, LoteStatus::PREPARADO->value])
            ->whereNull('NOTIFICACAO_ID')
            ->where('PUBLICADO_EM', '>=', DataSql::de($desde))
            ->whereNotExists(fn (Builder $q) => $q->select(DB::raw(1))
                ->from('GERADOR_LOJAS')
                ->whereColumn('GERADOR_LOJAS.LOJA', 'GERADOR_LOTES.LOJA'))
            ->orderBy('LOTE_ID')
            ->get(['LOTE_ID', 'LOJA', 'PUBLICADO_EM'])
            ->groupBy(fn (GeradorLote $l): int => (int) $l->LOJA)
            ->each(fn (Collection $lotes, int $loja) => $this->alertar('gerador.vigia.loja_sem_cadastro', [
                'loja' => $loja,
                'lote_id' => (int) $lotes->first()->LOTE_ID,
                'lotes' => $lotes->count(),
                'minutos' => self::minutos($lotes->first()->PUBLICADO_EM, $agora),
            ]));
    }

    /** $hora em [inicio, fim) com HH:MM; inicio > fim atravessa a meia-noite; inicio == fim é o dia todo */
    private static function dentroDoHorario(string $hora, string $inicio, string $fim): bool
    {
        $inicio = str_pad(trim($inicio), 5, '0', STR_PAD_LEFT);
        $fim = str_pad(trim($fim), 5, '0', STR_PAD_LEFT);

        if ($inicio === $fim) {
            return true;
        }

        return $inicio < $fim
            ? $hora >= $inicio && $hora < $fim
            : $hora >= $inicio || $hora < $fim;
    }

    /**
     * Notificação ERRO que ninguém mais reenvia: tentativas esgotadas, ou sem lote PREPARADO reservado
     * (ex.: "Montagem interrompida com requisições gravadas e sem lote pendente; conferir" do LiberarLoja).
     * O despachante só retoma ERRO com tentativa sobrando e lote reservado; estas ficam caladas sem o alerta.
     */
    private function notificacaoErroEsgotada(CarbonImmutable $agora, CarbonImmutable $desde): void
    {
        GeradorNotificacao::query()
            ->where('STATUS', NotificacaoStatus::ERRO->value)
            ->where('CRIADA_EM', '>=', DataSql::de($desde))
            ->where(fn ($q) => $q->where('TENTATIVAS', '>=', (int) config('gerador.tentativas_max'))
                ->orWhereNotExists(fn (Builder $q) => $q->select(DB::raw(1))
                    ->from('GERADOR_LOTES')
                    ->whereColumn('GERADOR_LOTES.NOTIFICACAO_ID', 'GERADOR_NOTIFICACOES.NOTIFICACAO_ID')
                    ->where('GERADOR_LOTES.STATUS', LoteStatus::PREPARADO->value)))
            ->orderBy('NOTIFICACAO_ID')
            ->get(['NOTIFICACAO_ID', 'LOJA', 'TIPO', 'TENTATIVAS', 'CRIADA_EM', 'ERRO_MSG'])
            ->each(fn (GeradorNotificacao $n) => $this->alertar('gerador.vigia.notificacao_erro_esgotada', [
                'loja' => (int) $n->LOJA,
                'notificacao_id' => (int) $n->NOTIFICACAO_ID,
                'tipo' => $n->TIPO?->value,
                'tentativas' => (int) $n->TENTATIVAS,
                'erro' => mb_substr((string) $n->ERRO_MSG, 0, 300),
                'minutos' => self::minutos($n->CRIADA_EM, $agora),
            ]));
    }

    /** ENVIO_INCERTO, MONTANDO de execução morta e SOMBRA em modo PRODUCAO com lote parado */
    private function notificacoes(CarbonImmutable $agora, CarbonImmutable $desde): void
    {
        $morta = $agora->subSeconds((int) config('gerador.job_timeout') + LiberarLoja::FOLGA_SEGUNDOS);

        $abertas = GeradorNotificacao::query()
            ->where('CRIADA_EM', '>=', DataSql::de($desde))
            ->where(fn ($q) => $q
                ->where('STATUS', NotificacaoStatus::ENVIO_INCERTO->value)
                ->orWhere(fn ($q) => $q->where('STATUS', NotificacaoStatus::MONTANDO->value)->where('CRIADA_EM', '<', DataSql::de($morta)))
                ->orWhere(fn ($q) => $q->where('STATUS', NotificacaoStatus::SOMBRA->value)
                    ->where('MODO', Modo::PRODUCAO->value)
                    ->whereExists(fn (Builder $q) => $q->select(DB::raw(1))
                        ->from('GERADOR_LOTES')
                        ->whereColumn('GERADOR_LOTES.NOTIFICACAO_ID', 'GERADOR_NOTIFICACOES.NOTIFICACAO_ID')
                        ->where('GERADOR_LOTES.STATUS', LoteStatus::PREPARADO->value))))
            ->orderBy('NOTIFICACAO_ID')
            ->get(['NOTIFICACAO_ID', 'LOJA', 'STATUS', 'TIPO', 'CRIADA_EM', 'ERRO_MSG']);

        foreach ($abertas as $n) {
            $situacao = match ($n->STATUS) {
                NotificacaoStatus::ENVIO_INCERTO => 'gerador.vigia.envio_incerto',
                NotificacaoStatus::MONTANDO => 'gerador.vigia.montando_parada',
                default => 'gerador.vigia.bloqueado_notificar_lojas',
            };

            $this->alertar($situacao, [
                'loja' => (int) $n->LOJA,
                'notificacao_id' => (int) $n->NOTIFICACAO_ID,
                'tipo' => $n->TIPO?->value,
                'erro' => mb_substr((string) $n->ERRO_MSG, 0, 300),
                'minutos' => self::minutos($n->CRIADA_EM, $agora),
            ]);
        }
    }

    /**
     * Spec 8.8: uma linha por dia, quando toda loja ativa com H passado e lote da noite estiver notificada
     * (MANHA de hoje ENVIADA, ou SOMBRA/VAZIA) ou atrasada há mais de atraso_min. A chave em cache por data
     * impede repetir. Lojas sem lote da noite ficam fora da conta.
     */
    private function resumoDaManha(Collection $daNoite, Collection $lojas, CarbonImmutable $agora): void
    {
        $chave = 'gerador:vigia:resumo:'.$agora->toDateString();
        if ($daNoite->isEmpty() || Cache::has($chave)) {
            return;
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
                    return; // ainda dentro do prazo: o resumo espera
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

        if ($consideradas === 0 || ! Cache::add($chave, true, now()->addDays(2))) {
            return;
        }

        sort($atrasadas);
        // Resumo não é alerta: nível info, no mesmo canal
        Log::channel('stack')->info('gerador.vigia.resumo_manha', [
            'loja' => null,
            'data' => $agora->toDateString(),
            'lojas' => $consideradas,
            'notificadas_ate_h15' => $noHorario,
            'atrasadas' => $atrasadas,
            'tempo_total_min' => $ultimo === null ? null : self::minutos($primeiroH, $ultimo),
            'minutos' => self::minutos($primeiroH, $agora),
        ]);
    }
}
