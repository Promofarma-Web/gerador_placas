<?php

declare(strict_types=1);

namespace App\Gerador\Vigia;

use App\Models\Gerador\GeradorCiclo;
use Carbon\CarbonImmutable;

/** Último FIM de ciclo do job do ERP há mais de ciclo_atrasado_min, só dentro do horário configurado do job */
final class CicloAtrasado implements Verificacao
{
    public function alertas(ContextoVigia $contexto): array
    {
        $agora = $contexto->agora;

        if (! self::dentroDoHorario($agora->format('H:i'), (string) config('gerador.vigia_ciclo_inicio', '00:00'), (string) config('gerador.vigia_ciclo_fim', '24:00'))) {
            return [];
        }

        $fim = GeradorCiclo::query()->whereNotNull('FIM')->orderByDesc('FIM')->value('FIM');

        if ($fim === null) {
            return [];
        }

        $minutos = Minutos::entre(CarbonImmutable::parse($fim), $agora);
        if ($minutos > (int) config('gerador.vigia.ciclo_atrasado_min')) {
            return [new Alerta('gerador.vigia.ciclo_atrasado', ['loja' => null, 'ultimo_fim' => (string) $fim, 'minutos' => $minutos])];
        }

        return [];
    }

    /** $hora em [inicio, fim) com HH:MM; inicio > fim atravessa a meia-noite; inicio == fim é o dia todo */
    public static function dentroDoHorario(string $hora, string $inicio, string $fim): bool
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
}
