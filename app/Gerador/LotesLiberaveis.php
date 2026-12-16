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
use Illuminate\Support\Facades\Cache;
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
        $hora = $this->horaDaLoja($loja, $agora);

        return $this->liberaveis($loja, $agora, $hora, $this->fimPrimeiroCicloAposH($hora, $agora));
    }

    /**
     * Mesma leitura de daLoja, com H e o fim do ciclo já calculados por quem chama (o despachante lê
     * GERADOR_LOJAS uma vez e o ciclo uma vez por H distinto). Uma consulta: os lotes da loja.
     *
     * @param string               $hora     H já validado (horaValida)
     * @param ?CarbonImmutable     $fimCiclo fimPrimeiroCicloAposH($hora, $agora)
     * @return Collection<int, NotificacaoTipo>
     */
    public function liberaveis(int $loja, CarbonImmutable $agora, string $hora, ?CarbonImmutable $fimCiclo): Collection
    {
        $agora = $agora->setTimezone((string) config('app.timezone'));
        $regra = new RegraLiberacao((string) config('gerador.janela_inicio'));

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

    /** HORA_LIBERACAO da loja lida do banco, validada (horaValida) */
    public function horaDaLoja(int $loja, CarbonImmutable $agora): string
    {
        return $this->horaValida($loja, GeradorLoja::query()->whereKey($loja)->value('HORA_LIBERACAO'), $agora);
    }

    /**
     * H de uma HORA_LIBERACAO já lida; nula ou vazia = padrão. Hora inválida (ex.: >= 22:00) usa o padrão e
     * loga erro no máximo uma vez por loja por hora (o despachante passa aqui a cada minuto).
     */
    public function horaValida(int $loja, ?string $hora, CarbonImmutable $agora): string
    {
        $padrao = (string) config('gerador.hora_liberacao_padrao', '07:00');
        $hora = is_string($hora) && trim($hora) !== '' ? trim($hora) : $padrao;

        try {
            (new RegraLiberacao((string) config('gerador.janela_inicio')))->tipo($agora, $hora, $agora); // só valida H
        } catch (InvalidArgumentException $e) {
            if (Cache::add('gerador:loja:hora_invalida:'.$loja.':'.$agora->format('YmdH'), true, 3600)) {
                Log::error('gerador.loja.hora_invalida', ['loja' => $loja, 'hora' => $hora, 'padrao' => $padrao, 'erro' => $e->getMessage()]);
            }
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
    public function fimPrimeiroCicloAposH(string $hora, CarbonImmutable $agora): ?CarbonImmutable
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
