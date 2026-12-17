<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\Modo;
use App\Enums\Gerador\NotificacaoStatus;
use App\Enums\Gerador\NotificacaoTipo;
use App\Gerador\LotesLiberaveis;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Reserva os lotes liberáveis de uma loja numa notificação MONTANDO (spec 8.4) e a desfaz quando a montagem falha */
final readonly class ReservaLotes
{
    /** Limite de parâmetros do SQL Server é 2.100: blocos de 2.000 */
    private const BLOCO = 2000;

    public function __construct(private LotesLiberaveis $liberaveis) {}

    /**
     * Cria a notificação MONTANDO e grava o NOTIFICACAO_ID nos lotes liberáveis da loja,
     * numa transação em sqlsrv_secondary. Se o UPDATE não pegar nenhum lote (outro worker chegou antes),
     * desfaz tudo e devolve null: a notificação não chega a existir.
     */
    public function reservar(int $loja, CarbonImmutable $agora): ?GeradorNotificacao
    {
        $modo = Modo::atual();
        $tipos = $this->liberaveis->daLoja($loja, $agora);
        $agora = $agora->setTimezone((string) config('app.timezone'));

        if ($tipos->isEmpty()) {
            return null;
        }

        $conexao = DB::connection('sqlsrv_secondary');
        $conexao->beginTransaction();

        try {
            $n = GeradorNotificacao::create([
                'LOJA' => $loja,
                'MODO' => $modo,
                'TIPO' => $this->tipoDe($tipos),
                'STATUS' => NotificacaoStatus::MONTANDO,
                'CRIADA_EM' => $agora,
                'TENTATIVAS' => 0,
            ]);

            $reservados = 0;
            foreach ($tipos->keys()->chunk(self::BLOCO) as $bloco) {
                $reservados += GeradorLote::query()
                    ->whereIn('LOTE_ID', $bloco->values()->all())
                    ->where('LOJA', $loja)
                    ->whereNull('NOTIFICACAO_ID')
                    ->where('STATUS', LoteStatus::PREPARADO->value)
                    ->update(['NOTIFICACAO_ID' => $n->NOTIFICACAO_ID]);
            }

            if ($reservados === 0) {
                $conexao->rollBack();

                return null;
            }

            /** Reserva parcial (outro worker levou parte): o tipo vem só dos lotes que ficaram */
            if ($reservados < $tipos->count()) {
                $meus = GeradorLote::query()->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)->pluck('LOTE_ID')->map(fn ($id): int => (int) $id);
                $n->update(['TIPO' => $this->tipoDe($tipos->only($meus->all()))]);
            }

            $conexao->commit();
        } catch (Throwable $e) {
            $conexao->rollBack();

            throw $e;
        }

        return $n;
    }

    /**
     * Falha antes do envio: devolve os lotes à fila (NOTIFICACAO_ID nulo) e marca a notificação DESFEITA,
     * status que o EnvioNotificacao nunca envia (não depende do EXISTS da reivindicação nem do isolamento).
     * Só mexe em notificação ainda MONTANDO. ERRO fica só para recusa definitiva do serviço (4xx), que é reenviável.
     */
    public function desfazer(GeradorNotificacao $n, Throwable|string $motivo): void
    {
        $mensagem = $motivo instanceof Throwable ? get_class($motivo).': '.$motivo->getMessage() : $motivo;

        DB::connection('sqlsrv_secondary')->transaction(function () use ($n, $mensagem): void {
            $marcada = GeradorNotificacao::query()
                ->whereKey($n->NOTIFICACAO_ID)
                ->where('STATUS', NotificacaoStatus::MONTANDO->value)
                ->increment('TENTATIVAS', 1, [
                    'STATUS' => NotificacaoStatus::DESFEITA->value,
                    'ERRO_MSG' => mb_substr($mensagem, 0, 4000),
                ]);

            if ($marcada !== 1) {
                return;
            }

            $this->devolverLotes($n, $mensagem);
        });

        $n->refresh();
        Log::warning('gerador.liberar.desfeita', ['notificacao_id' => $n->NOTIFICACAO_ID, 'loja' => (int) $n->LOJA, 'erro' => $mensagem]);
    }

    /**
     * Os lotes voltam para a fila contando a tentativa: uma falha permanente na montagem
     * não fica em laço o dia todo. Ao chegar em gerador.tentativas_max, o lote vira ERRO
     * (a reserva só pega PREPARADO).
     */
    private function devolverLotes(GeradorNotificacao $n, string $mensagem): void
    {
        $ids = GeradorLote::query()
            ->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)
            ->where('STATUS', LoteStatus::PREPARADO->value)
            ->pluck('LOTE_ID')
            ->map(fn ($id): int => (int) $id);
        $erroLote = mb_substr('Liberação falhou: '.$mensagem, 0, 1000);

        foreach ($ids->chunk(self::BLOCO) as $bloco) {
            GeradorLote::query()
                ->whereIn('LOTE_ID', $bloco->values()->all())
                ->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)
                ->increment('TENTATIVAS', 1, ['NOTIFICACAO_ID' => null, 'ERRO_MSG' => $erroLote]);

            GeradorLote::query()
                ->whereIn('LOTE_ID', $bloco->values()->all())
                ->whereNull('NOTIFICACAO_ID')
                ->where('STATUS', LoteStatus::PREPARADO->value)
                ->where('TENTATIVAS', '>=', (int) config('gerador.tentativas_max'))
                ->update(['STATUS' => LoteStatus::ERRO->value]);
        }
    }

    /** Uma notificação com algum lote da noite é MANHA (leva os pendentes); senão AVULSA */
    private function tipoDe(Collection $tipos): NotificacaoTipo
    {
        return $tipos->contains(NotificacaoTipo::MANHA) ? NotificacaoTipo::MANHA : NotificacaoTipo::AVULSA;
    }
}
