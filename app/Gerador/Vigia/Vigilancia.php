<?php

declare(strict_types=1);

namespace App\Gerador\Vigia;

use App\Gerador\LotesLiberaveis;
use App\Models\Gerador\GeradorLoja;
use Carbon\CarbonImmutable;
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
final readonly class Vigilancia
{
    /** Alertas sobre notificações e ERRO só olham os últimos dias, para o histórico não alertar para sempre */
    private const DIAS_ALERTA = 2;

    /** @var list<Verificacao> na ordem em que os alertas vão para o log */
    private array $verificacoes;

    public function __construct(
        private LotesLiberaveis $liberaveis,
        private LotesDaNoite $lotesDaNoite,
        private ResumoDaManha $resumoDaManha,
        LojasAtrasadas $lojasAtrasadas,
        PreparandoDemorado $preparandoDemorado,
        ErroEsgotado $erroEsgotado,
        CicloAtrasado $cicloAtrasado,
        NotificacoesAbertas $notificacoesAbertas,
        NotificacaoErroEsgotada $notificacaoErroEsgotada,
        LojaSemCadastro $lojaSemCadastro,
    ) {
        $this->verificacoes = [
            $lojasAtrasadas,
            $preparandoDemorado,
            $erroEsgotado,
            $cicloAtrasado,
            $notificacoesAbertas,
            $notificacaoErroEsgotada,
            $lojaSemCadastro,
        ];
    }

    /** Roda todas as verificações e o resumo da manhã; devolve quantos alertas foram para o log */
    public function rodar(CarbonImmutable $agora): int
    {
        $contexto = $this->contexto($agora);
        $alertas = 0;

        foreach ($this->verificacoes as $verificacao) {
            foreach ($verificacao->alertas($contexto) as $alerta) {
                $alertas++;
                Log::channel('stack')->alert($alerta->situacao, $alerta->contexto);
            }
        }

        $resumo = $this->resumoDaManha->calcular($contexto);
        if ($resumo !== null && $this->resumoDaManha->marcarEmitido($contexto->agora)) {
            // Resumo não é alerta: nível info, no mesmo canal
            Log::channel('stack')->info('gerador.vigia.resumo_manha', $resumo);
        }

        return $alertas;
    }

    private function contexto(CarbonImmutable $agora): ContextoVigia
    {
        $lojas = GeradorLoja::query()
            ->where('ATIVA', 'S')
            ->get(['LOJA', 'HORA_LIBERACAO'])
            ->mapWithKeys(fn (GeradorLoja $l): array => [(int) $l->LOJA => $this->liberaveis->horaValida((int) $l->LOJA, $l->HORA_LIBERACAO, $agora)]);

        return new ContextoVigia(
            agora: $agora,
            desde: $agora->startOfDay()->subDays(self::DIAS_ALERTA - 1),
            lojas: $lojas,
            daNoite: $this->lotesDaNoite->porLoja($lojas, $agora),
        );
    }
}
