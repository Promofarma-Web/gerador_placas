<?php

declare(strict_types=1);

namespace App\Gerador;

use App\Dto\Notification;
use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\Modo;
use App\Enums\Gerador\NotificacaoStatus;
use App\Gerador\Envio\EnviaNotificacao;
use App\Models\Gerador\GeradorGondolaVigente;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use App\Query\PendingDownloadQuery;
use App\Services\Notification\NotificationRejectedException;
use App\Services\Notification\NotificationSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Único ponto da fila que pode enviar a notificação da intranet a uma loja.
 *
 * Trava dupla: só envia com Modo::atual() === PRODUCAO E config('gerador.notificar_lojas') === true
 * (e a notificação gravada em MODO PRODUCAO). Faltando qualquer uma, marca SOMBRA e não chama o sender.
 *
 * Idempotência: o serviço de notificação (notificacao_http, outro repositório) não foi encontrado para
 * conferir se aceita chave de idempotência. Por isso 5xx, timeout e conexão viram ENVIO_INCERTO, sem reenvio
 * automático (spec 8.5, item 6); só a recusa 4xx volta para ERRO. O reenvio manual precisa voltar a notificação para ERRO antes de chamar enviar().
 */
final class EnvioNotificacao implements EnviaNotificacao
{
    /** Só estes status podem ir para o serviço; ENVIADA, ENVIO_INCERTO, VAZIA, SOMBRA e DESFEITA nunca são enviados aqui */
    private const ENVIAVEIS = [NotificacaoStatus::MONTANDO, NotificacaoStatus::ERRO];

    /** Linhas por comando no upsert da gôndola: 6 colunas × 300 = 1.800 parâmetros (limite do SQL Server é 2.100) */
    private const BLOCO_UPSERT = 300;

    public function __construct(
        private readonly NotificationSender $sender,
        private readonly PendingDownloadQuery $pendentes,
    ) {}

    /**
     * @param  GeradorNotificacao  $n  a notificação da loja, já com os lotes reservados (NOTIFICACAO_ID) em PREPARADO
     * @param  array  $registros  o que o chamador já gravou, um item por requisição (REQUISICOES_GERADOR_PLACAS):
     *                            [
     *                            'requisicao' => int,               // REQUISICAO_GERADOR_PLACAS
     *                            'paths'      => list<string>,      // nomes dos PDFs em public/img (CAMINHO)
     *                            'folhas'     => Collection|array,  // Folhas::deLinhas das linhas da requisição
     *                            'gondola'    => list<array{PRODUTO: int, ID_TEMPLATE: int, PRECO_VENDA: ?string}>,
     *                            // linhas de gôndola no PDF; PRECO_VENDA = PayloadBuilder::precoGondola
     *                            ]
     *                            RegistrosNotificacao::daNotificacao($n) monta exatamente isso a partir do banco (1ª vez e retry).
     * @param  bool  $comPendentes  true só na liberação MANHA: junta os "pendentes de download" da loja
     *
     * Antes do POST, reivindica no banco (MONTANDO/ERRO → ENVIO_INCERTO); sem a reivindicação, não envia.
     * Efeitos: 2xx → ENVIADA, ENVIADA_EM, RESPOSTA, lotes PREPARADO → LIBERADO, upsert em GERADOR_GONDOLA_VIGENTE.
     * 4xx (recusa definitiva) → ERRO, TENTATIVAS + 1 e relança NotificationRejectedException (o retry só reenvia).
     * 5xx, timeout, conexão, qualquer falha durante o envio, processo morto ou falha ao gravar o 2xx → fica
     * ENVIO_INCERTO (o dono prefere atrasar a duplicar; o reenvio é o gerador:reenviar, depois de conferir).
     */
    public function enviar(GeradorNotificacao $n, array $registros, bool $comPendentes): void
    {
        // Atalho pelo modelo em memória; a garantia de verdade é a reivindicação atômica abaixo
        if (! in_array($n->STATUS, self::ENVIAVEIS, true)) {
            Log::info('gerador.envio', ['notificacao_id' => $n->NOTIFICACAO_ID, 'loja' => $n->LOJA, 'ignorada' => $n->STATUS?->value]);

            return;
        }

        if (! self::podeNotificarLojas() || $n->MODO !== Modo::PRODUCAO) {
            if (Modo::atual() === Modo::PRODUCAO && config('gerador.notificar_lojas') !== true) {
                Log::warning('gerador.envio.bloqueado_notificar_lojas', ['notificacao_id' => $n->NOTIFICACAO_ID, 'loja' => $n->LOJA]);
            }
            // Condicional no banco: uma cópia antiga em memória nunca rebaixa uma notificação já enviada
            DB::connection('sqlsrv_secondary')->transaction(function () use ($n): void {
                $sombra = GeradorNotificacao::query()
                    ->whereKey($n->NOTIFICACAO_ID)
                    ->whereIn('STATUS', self::valores(self::ENVIAVEIS))
                    ->update(['STATUS' => NotificacaoStatus::SOMBRA->value]);

                // Lotes da sombra encerram aqui (nada foi enviado). Lote de PRODUCAO bloqueado pela
                // segunda chave continua PREPARADO e reservado: não é dado como liberado sem ter saído.
                if ($sombra === 1 && $n->MODO === Modo::SOMBRA) {
                    GeradorLote::query()
                        ->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)
                        ->where('STATUS', LoteStatus::PREPARADO->value)
                        ->update(['STATUS' => LoteStatus::LIBERADO->value, 'LIBERADO_EM' => now()]);
                }
            });
            $n->refresh();

            return;
        }

        // Montado antes da reivindicação: uma falha aqui é certeza de que nada saiu e não deixa a notificação presa
        $base = Notification::fromStore(
            store: (int) $n->LOJA,
            content: view('notification-content', [
                'registros' => $registros,
                'pendentes' => $comPendentes ? $this->pendentes->getByStore((int) $n->LOJA) : [],
            ]),
        );
        $payload = new Notification($base->title, $base->content->render(), $base->categoryId, $base->userId, $base->recipientIds);

        /*
         * Reivindicação atômica: só um worker passa de MONTANDO/ERRO para ENVIO_INCERTO. Se o processo morrer
         * depois do POST, ou o banco falhar ao gravar o resultado, a notificação já está ENVIO_INCERTO e
         * nenhum retry reenvia. Só uma resposta 4xx (o serviço recusou de vez) volta para ERRO; 5xx fica incerto.
         */
        $reivindicada = GeradorNotificacao::query()
            ->whereKey($n->NOTIFICACAO_ID)
            ->whereIn('STATUS', self::valores(self::ENVIAVEIS))
            // Só com lote ainda reservado e PREPARADO: uma notificação desfeita nunca é reivindicável
            ->whereExists(fn ($q) => $q->select(DB::raw(1))
                ->from('GERADOR_LOTES')
                ->whereColumn('GERADOR_LOTES.NOTIFICACAO_ID', 'GERADOR_NOTIFICACOES.NOTIFICACAO_ID')
                ->where('GERADOR_LOTES.STATUS', LoteStatus::PREPARADO->value))
            ->update([
                'STATUS' => NotificacaoStatus::ENVIO_INCERTO->value,
                'ERRO_MSG' => 'Envio em andamento desde '.now()->format('Y-m-d H:i:s').'; se ficar assim, conferir na intranet.',
            ]);

        if ($reivindicada !== 1) {
            Log::info('gerador.envio', ['notificacao_id' => $n->NOTIFICACAO_ID, 'loja' => $n->LOJA, 'ignorada' => 'JA_REIVINDICADA']);
            $n->refresh();

            return;
        }
        $n->refresh();

        try {
            $resposta = $this->sender->send($payload);
        } catch (NotificationRejectedException $e) {
            // Só 4xx chega aqui (NotificationSender): 5xx é NotificationServerErrorException e cai no incerto
            GeradorNotificacao::query()->whereKey($n->NOTIFICACAO_ID)->increment('TENTATIVAS', 1, [
                'STATUS' => NotificacaoStatus::ERRO->value,
                'ERRO_MSG' => mb_substr($e->getMessage().' '.$e->body, 0, 4000),
            ]);
            $n->refresh();

            throw $e;
        } catch (Throwable $e) {
            // 5xx, timeout, conexão caída ou resposta ilegível: pode ter chegado. Fica ENVIO_INCERTO de propósito
            // (qualquer Throwable, não só ConnectionException): prefiro um aviso atrasado a um duplicado.
            $n->update(['ERRO_MSG' => mb_substr(get_class($e).': '.$e->getMessage(), 0, 4000)]);
            Log::warning('gerador.envio_incerto', ['notificacao_id' => $n->NOTIFICACAO_ID, 'loja' => $n->LOJA, 'erro' => $e->getMessage()]);

            return;
        }

        $this->concluir($n, $registros, $this->idResposta($resposta));
    }

    /**
     * Trava dupla: modo produção (sem diferença de caixa, como o MODO é gravado) e
     * gerador.notificar_lojas estritamente true.
     */
    public static function podeNotificarLojas(): bool
    {
        return Modo::atual() === Modo::PRODUCAO && config('gerador.notificar_lojas') === true;
    }

    /** @param list<NotificacaoStatus> $status */
    private static function valores(array $status): array
    {
        return array_map(fn (NotificacaoStatus $s): string => $s->value, $status);
    }

    private function concluir(GeradorNotificacao $n, array $registros, ?string $resposta): void
    {
        $agora = now();

        try {
            DB::connection('sqlsrv_secondary')->transaction(function () use ($n, $registros, $agora, $resposta): void {
                $n->update(['STATUS' => NotificacaoStatus::ENVIADA, 'ENVIADA_EM' => $agora, 'RESPOSTA' => $resposta, 'ERRO_MSG' => null]);

                GeradorLote::query()
                    ->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)
                    ->where('STATUS', LoteStatus::PREPARADO)
                    ->update(['STATUS' => LoteStatus::LIBERADO, 'LIBERADO_EM' => $agora]);

                $this->atualizarGondola($n, $registros, $agora);
            });
        } catch (Throwable $e) {
            // O aviso saiu, mas o banco não registrou: fica ENVIO_INCERTO (gravado na reivindicação), nenhum retry reenvia
            $lotes = rescue(fn () => GeradorLote::query()->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)->pluck('LOTE_ID')->map(fn ($id) => (int) $id)->all(), [], false);
            Log::error('gerador.envio.conclusao_falhou', [
                'notificacao_id' => $n->NOTIFICACAO_ID,
                'loja' => (int) $n->LOJA,
                'lotes' => $lotes,
                'resposta' => $resposta,
                'erro' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    private function atualizarGondola(GeradorNotificacao $n, array $registros, $agora): void
    {
        // Uma linha por produto + template (o MERGE do SQL Server não aceita chave repetida na origem)
        $linhas = collect($registros)
            ->flatMap(fn (array $registro): array => $registro['gondola'] ?? [])
            // Mesma chave de Consolidador::chave: inteiros, para '1001 ' e 1001 não virarem duas linhas
            ->keyBy(fn (array $g): string => (int) $g['PRODUTO'].'|'.(int) $g['ID_TEMPLATE'])
            ->map(fn (array $g): array => [
                'LOJA' => (int) $n->LOJA,
                'PRODUTO' => (int) $g['PRODUTO'],
                'ID_TEMPLATE' => (int) $g['ID_TEMPLATE'],
                'PRECO_VENDA' => $g['PRECO_VENDA'] === null ? null : str_replace(',', '.', (string) $g['PRECO_VENDA']),
                'LIBERADO_EM' => $agora,
                'NOTIFICACAO_ID' => (int) $n->NOTIFICACAO_ID,
            ])
            ->values();

        foreach ($linhas->chunk(self::BLOCO_UPSERT) as $bloco) {
            GeradorGondolaVigente::query()->upsert(
                $bloco->values()->all(),
                ['LOJA', 'PRODUTO', 'ID_TEMPLATE'],
                ['PRECO_VENDA', 'LIBERADO_EM', 'NOTIFICACAO_ID'],
            );
        }
    }

    /** Id devolvido pelo serviço; sem id, o corpo (cortado no tamanho da coluna) */
    private function idResposta(mixed $resposta): ?string
    {
        $id = is_array($resposta) ? ($resposta['id'] ?? $resposta['data']['id'] ?? null) : null;

        if ($id !== null && is_scalar($id)) {
            return (string) $id;
        }

        return $resposta === null ? null : mb_substr((string) json_encode($resposta), 0, 200);
    }
}
