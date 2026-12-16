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
    /**
     * Formato de $horaLoja: H:i[:s[.f]]. Quem chama aplica o padrão 07:00;
     * H precisa ser anterior a janelaInicio, senão lança InvalidArgumentException.
     * Os horários recebidos são convertidos para o fuso de $agora (referência
     * também em tipo(), que por isso mantém $agora no contrato).
     */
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
        $this->analisarHora($horaLoja); // valida H antes de qualquer retorno antecipado

        $tz = $agora->getTimezone();
        $publicadoEm = $publicadoEm->setTimezone($tz);
        $liberarAPartir = $liberarAPartir->setTimezone($tz);
        $fimPrimeiroCicloAposH = $fimPrimeiroCicloAposH?->setTimezone($tz);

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
        $this->analisarHora($horaLoja);

        $publicadoEm = $publicadoEm->setTimezone($agora->getTimezone());
        [$inicio, $fim] = $this->janela($publicadoEm, $horaLoja);

        return $this->naJanela($publicadoEm, $inicio, $fim) ? NotificacaoTipo::MANHA : NotificacaoTipo::AVULSA;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} [inicioJanela, fimJanela] */
    private function janela(CarbonImmutable $publicadoEm, string $horaLoja): array
    {
        [$h, $m, $seg] = $this->analisarHora($horaLoja);
        $fim = $publicadoEm->setTime($h, $m, $seg);
        if ($fim->lte($publicadoEm)) {
            $fim = $fim->addDay();
        }
        $inicio = $fim->subDay()->setTimeFromTimeString($this->janelaInicio);

        return [$inicio, $fim];
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function analisarHora(string $horaLoja): array
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?\z/', $horaLoja, $mt)
            || (int) $mt[1] > 23 || (int) $mt[2] > 59 || (int) ($mt[3] ?? 0) > 59) {
            throw new \InvalidArgumentException("Hora da loja inválida: '{$horaLoja}'");
        }
        $h = [(int) $mt[1], (int) $mt[2], (int) ($mt[3] ?? 0)];

        if (! preg_match('/^(\d{2}):(\d{2})/', $this->janelaInicio, $ji)) {
            throw new \InvalidArgumentException("Início da janela inválido: '{$this->janelaInicio}'");
        }
        if ($h[0] * 3600 + $h[1] * 60 + $h[2] >= (int) $ji[1] * 3600 + (int) $ji[2] * 60) {
            throw new \InvalidArgumentException("Hora da loja '{$horaLoja}' deve ser anterior ao início da janela ({$this->janelaInicio})");
        }

        return $h;
    }

    private function naJanela(CarbonImmutable $publicadoEm, CarbonImmutable $inicio, CarbonImmutable $fim): bool
    {
        return $publicadoEm->gte($inicio) && $publicadoEm->lt($fim);
    }
}
