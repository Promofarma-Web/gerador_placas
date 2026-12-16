<?php

declare(strict_types=1);

namespace App\Gerador;

use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\Modo;
use App\Enums\Gerador\NotificacaoTipo;
use App\Models\Gerador\GeradorCiclo;
use App\Models\Gerador\GeradorLoja;
use App\Models\Gerador\GeradorLote;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Quais lotes PREPARADO e sem notificação de uma loja a RegraLiberacao libera agora (spec 8.4), com o tipo
 * de cada um. É a mesma leitura que a reserva do LiberarLoja usa e que o gerador:despachar usa para decidir
 * se despacha o job: a regra fica num lugar só.
 */
class LotesLiberaveis
{
    /** @return Collection<int, NotificacaoTipo> LOTE_ID => tipo, só dos lotes liberáveis do modo atual */
    public function daLoja(int $loja, CarbonImmutable $agora): Collection
    {
        $agora = $agora->setTimezone((string) config('app.timezone'));
        $regra = new RegraLiberacao((string) config('gerador.janela_inicio'));
        $hora = $this->horaDaLoja($loja, $agora);
        $fimCiclo = $this->fimPrimeiroCicloAposH($hora, $agora);

        return GeradorLote::query()
            ->where('LOJA', $loja)
            ->where('MODO', Modo::atual()->value)
            ->where('STATUS', LoteStatus::PREPARADO->value)
            ->whereNull('NOTIFICACAO_ID')
            ->orderBy('LOTE_ID')
            ->get(['LOTE_ID', 'PUBLICADO_EM', 'PREPARADO_EM', 'LIBERAR_A_PARTIR'])
            ->mapWithKeys(function (GeradorLote $lote) use ($regra, $hora, $fimCiclo, $agora): array {
                $publicado = $this->instante($lote->PUBLICADO_EM ?? $lote->PREPARADO_EM) ?? $agora;
                $liberarAPartir = $this->instante($lote->LIBERAR_A_PARTIR) ?? $publicado;

                return $regra->liberavel($publicado, $liberarAPartir, $hora, $fimCiclo, $agora)
                    ? [(int) $lote->LOTE_ID => $regra->tipo($publicado, $hora, $agora)]
                    : [];
            });
    }

    /** HORA_LIBERACAO da loja; nula ou vazia = padrão. Hora inválida (ex.: >= 22:00) loga erro e usa o padrão */
    public function horaDaLoja(int $loja, CarbonImmutable $agora, mixed $hora = false): string
    {
        $padrao = (string) config('gerador.hora_liberacao_padrao', '07:00');
        if ($hora === false) {
            $hora = GeradorLoja::query()->whereKey($loja)->value('HORA_LIBERACAO');
        }
        $hora = is_string($hora) && trim($hora) !== '' ? trim($hora) : $padrao;

        try {
            (new RegraLiberacao((string) config('gerador.janela_inicio')))->tipo($agora, $hora, $agora); // só valida H
        } catch (InvalidArgumentException $e) {
            Log::error('gerador.loja.hora_invalida', ['loja' => $loja, 'hora' => $hora, 'padrao' => $padrao, 'erro' => $e->getMessage()]);
            $hora = $padrao;
        }

        return $hora;
    }

    /** Hoje às H, no fuso de $agora */
    public static function hojeAs(string $hora, CarbonImmutable $agora): CarbonImmutable
    {
        preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?/', $hora, $mt);

        return $agora->setTime((int) $mt[1], (int) $mt[2], (int) ($mt[3] ?? 0));
    }

    /** FIM do primeiro ciclo concluído com INICIO >= hoje às H (hoje = data de $agora no fuso da aplicação) */
    private function fimPrimeiroCicloAposH(string $hora, CarbonImmutable $agora): ?CarbonImmutable
    {
        $fim = GeradorCiclo::query()
            ->whereNotNull('FIM')
            ->where('INICIO', '>=', DataSql::de(self::hojeAs($hora, $agora)))
            ->orderBy('INICIO')
            ->first(['FIM'])
            ?->FIM;

        return $fim === null ? null : CarbonImmutable::instance($fim)->setTimezone($agora->getTimezone());
    }

    private function instante(mixed $valor): ?CarbonImmutable
    {
        return $valor === null ? null : CarbonImmutable::instance($valor);
    }
}
