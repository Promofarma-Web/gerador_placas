<?php

declare(strict_types=1);

namespace App\Console\Commands\Gerador;

use App\Enums\Gerador\NotificacaoStatus;
use App\Enums\Gerador\NotificacaoTipo;
use App\Gerador\Envio\EnvioNotificacao;
use App\Gerador\Envio\RegistroRequisicao;
use App\Gerador\Envio\TravaNotificacao;
use App\Gerador\RegistrosNotificacao;
use App\Models\Gerador\GeradorNotificacao;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reenvio manual de uma notificação ENVIO_INCERTO, depois que a TI conferiu na intranet que ela não chegou
 * (spec 8.5, item 6). Sem --confirmar, só mostra o que seria enviado.
 *
 * Passa ENVIO_INCERTO → ERRO com UPDATE condicional e chama EnvioNotificacao::enviar, fora de transação:
 * a trava dupla e a reivindicação atômica continuam valendo (em sombra, ou sem notificar_lojas, nada sai).
 */
class Reenviar extends Command
{
    protected $signature = 'gerador:reenviar
        {notificacao : NOTIFICACAO_ID}
        {--confirmar : Reenvia de fato (sem a opção, só mostra o que seria enviado)}';

    protected $description = 'Reenvia uma notificação ENVIO_INCERTO depois da conferência humana';

    public function handle(EnvioNotificacao $envio, RegistrosNotificacao $registros, TravaNotificacao $trava): int
    {
        $id = (string) $this->argument('notificacao');
        $n = ctype_digit($id) ? GeradorNotificacao::find((int) $id) : null;

        if ($n === null) {
            $this->error("Notificação {$id} não encontrada.");

            return self::FAILURE;
        }
        if ($n->STATUS !== NotificacaoStatus::ENVIO_INCERTO) {
            $this->error("Notificação {$n->NOTIFICACAO_ID} está {$n->STATUS?->value}: só ENVIO_INCERTO pode ser reenviada.");

            return self::FAILURE;
        }

        $dados = $registros->daNotificacao($n);
        $this->line("Notificação {$n->NOTIFICACAO_ID}: loja {$n->LOJA}, {$n->MODO?->value}, {$n->TIPO?->value}, criada em {$n->CRIADA_EM?->format('d/m/Y H:i:s')}");
        $this->line('Erro registrado: '.($n->ERRO_MSG ?? '-'));
        $this->table(
            ['Requisição', 'PDFs'],
            array_map(fn (RegistroRequisicao $r): array => [$r->requisicao, implode(', ', $r->paths)], $dados),
        );

        if (! $this->option('confirmar')) {
            $this->warn('Nada foi enviado. Confira na intranet que a notificação não chegou e rode de novo com --confirmar.');

            return self::FAILURE;
        }

        if (! $trava->permite()) {
            $this->warn('Trava dupla desligada (modo sombra ou notificar_lojas falso): a notificação vai para SOMBRA, nada é enviado à loja.');
        }

        // Antes de mexer no status: dentro de uma transação, um rollback depois do POST abriria o envio duplicado
        if (DB::connection('sqlsrv_secondary')->transactionLevel() > 0) {
            $this->error('Reenvio não pode rodar dentro de uma transação.');

            return self::FAILURE;
        }

        $liberada = GeradorNotificacao::query()
            ->whereKey($n->NOTIFICACAO_ID)
            ->where('STATUS', NotificacaoStatus::ENVIO_INCERTO->value)
            ->update([
                'STATUS' => NotificacaoStatus::ERRO->value,
                'ERRO_MSG' => mb_substr('Reenvio manual em '.now()->format('d/m/Y H:i:s').'. Antes: '.$n->ERRO_MSG, 0, 4000),
            ]);

        if ($liberada !== 1) {
            $this->error("Notificação {$n->NOTIFICACAO_ID} mudou de status no meio do caminho; nada foi enviado.");

            return self::FAILURE;
        }
        $n->refresh();
        Log::warning('gerador.reenviar', ['notificacao_id' => $n->NOTIFICACAO_ID, 'loja' => (int) $n->LOJA]);

        try {
            $envio->enviar($n, $dados, $n->TIPO === NotificacaoTipo::MANHA);
        } catch (Throwable $e) {
            $this->error('Falha no reenvio: '.$e->getMessage());

            return self::FAILURE;
        }

        $status = $n->fresh()?->STATUS;
        $this->info("Notificação {$n->NOTIFICACAO_ID} agora está {$status?->value}.");

        return $status === NotificacaoStatus::ENVIADA || $status === NotificacaoStatus::SOMBRA
            ? self::SUCCESS
            : self::FAILURE;
    }
}
