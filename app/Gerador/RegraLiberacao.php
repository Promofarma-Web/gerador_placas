<?php

namespace App\Gerador;

use App\Enums\Gerador\NotificacaoTipo;
use Carbon\CarbonImmutable;

/**
 * Regra pura (sem banco, sem HTTP) que decide se um lote publicado já pode ser
 * liberado para uma loja e se a notificação é MANHA ou AVULSA (spec 8.4).
 *
 * Janela do lote: fimJanela é a primeira ocorrência de H estritamente depois de
 * publicadoEm; inicioJanela é a janelaInicio (22:00) do dia anterior à data de
 * fimJanela. (Se H >= 22:00 a janela continua começando na janelaInicio do dia
 * anterior à data de fimJanela.) O lote está "na janela" quando
 * inicioJanela <= publicadoEm < fimJanela.
 */
class RegraLiberacao
{
    public function __construct(private readonly string $janelaInicio)
    {
    }

    /**
     * @param ?CarbonImmutable $fimPrimeiroCicloAposH FIM do primeiro ciclo concluído com
     *                                                INICIO >= hoje às H, ou nulo se ainda não houver
     */
    public function liberavel(
        CarbonImmutable $publicadoEm,
        CarbonImmutable $liberarAPartir,
        string $horaLoja,
        ?CarbonImmutable $fimPrimeiroCicloAposH,
        CarbonImmutable $agora,
    ): bool {
        if ($liberarAPartir->startOfDay()->gt($agora->startOfDay())) {
            return false;
        }

        [$inicio, $fim] = $this->janela($publicadoEm, $horaLoja);

        if (! $this->naJanela($publicadoEm, $inicio, $fim)) {
            return true;
        }
        if ($fim->gt($agora)) {
            return false; // ainda antes de H
        }
        if ($fim->isSameDay($agora)) {
            return $fimPrimeiroCicloAposH !== null;
        }

        return true; // lote atrasado: a manhã de H já passou
    }

    public function tipo(CarbonImmutable $publicadoEm, string $horaLoja, CarbonImmutable $agora): NotificacaoTipo
    {
        [$inicio, $fim] = $this->janela($publicadoEm, $horaLoja);

        return $this->naJanela($publicadoEm, $inicio, $fim) ? NotificacaoTipo::MANHA : NotificacaoTipo::AVULSA;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} [inicioJanela, fimJanela] */
    private function janela(CarbonImmutable $publicadoEm, string $horaLoja): array
    {
        $fim = $publicadoEm->setTimeFromTimeString($horaLoja);
        if ($fim->lte($publicadoEm)) {
            $fim = $fim->addDay();
        }
        $inicio = $fim->subDay()->setTimeFromTimeString($this->janelaInicio);

        return [$inicio, $fim];
    }

    private function naJanela(CarbonImmutable $publicadoEm, CarbonImmutable $inicio, CarbonImmutable $fim): bool
    {
        return $publicadoEm->gte($inicio) && $publicadoEm->lt($fim);
    }
}
