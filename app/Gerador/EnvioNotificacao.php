<?php

declare(strict_types=1);

namespace App\Gerador;

use App\Dto\Notification;
use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\Modo;
use App\Enums\Gerador\NotificacaoStatus;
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
 * Trava dupla: só envia com config('gerador.modo') === 'producao' E config('gerador.notificar_lojas') === true
 * (e a notificação gravada em MODO PRODUCAO). Faltando qualquer uma, marca SOMBRA e não chama o sender.
 *
 * Idempotência: o serviço de notificação (notificacao_http, outro repositório) não foi encontrado para
 * conferir se aceita chave de idempotência. Por isso timeout/conexão viram ENVIO_INCERTO, sem reenvio
 * automático (spec 8.5, item 6). O reenvio manual precisa voltar a notificação para ERRO antes de chamar enviar().
 */
final class EnvioNotificacao
{
    /** Só estes status podem ir para o serviço; ENVIADA, ENVIO_INCERTO, VAZIA e SOMBRA nunca são enviados de novo aqui */
    private const ENVIAVEIS = [NotificacaoStatus::MONTANDO, NotificacaoStatus::ERRO];

    /** Linhas por comando no upsert da gôndola: 6 colunas × 300 = 1.800 parâmetros (limite do SQL Server é 2.100) */
    private const BLOCO_UPSERT = 300;

    public function __construct(private readonly NotificationSender $sender)
    {
    }

    /**
     * @param GeradorNotificacao $n          a notificação da loja, já com os lotes reservados (NOTIFICACAO_ID) em PREPARADO
     * @param array              $registros  o que o chamador já gravou, um item por requisição (REQUISICOES_GERADOR_PLACAS):
     *     [
     *         'requisicao' => int,               // REQUISICAO_GERADOR_PLACAS
     *         'paths'      => list<string>,      // nomes dos PDFs em public/img (CAMINHO)
     *         'folhas'     => Collection|array,  // Folhas::deLinhas das linhas da requisição
     *         'gondola'    => list<array{PRODUTO: int, ID_TEMPLATE: int, PRECO_VENDA: ?string}>,
     *                                            // linhas de gôndola no PDF; PRECO_VENDA = PayloadBuilder::precoGondola
     *     ]
     *     RegistrosNotificacao::daNotificacao($n) monta exatamente isso a partir do banco (1ª vez e retry).
     * @param bool               $comPendentes true só na liberação MANHA: junta os "pendentes de download" da loja
     *
     * Efeitos: 2xx → ENVIADA, ENVIADA_EM, RESPOSTA, lotes PREPARADO → LIBERADO, upsert em GERADOR_GONDOLA_VIGENTE.
     * 4xx/5xx → ERRO, TENTATIVAS + 1 e relança NotificationRejectedException (o retry só reenvia).
     * Timeout, conexão ou qualquer falha durante o envio → ENVIO_INCERTO, sem relançar.
     */
    public function enviar(GeradorNotificacao $n, array $registros, bool $comPendentes): void
    {
        if (! in_array($n->STATUS, self::ENVIAVEIS, true)) {
            Log::info('gerador.envio', ['notificacao_id' => $n->NOTIFICACAO_ID, 'loja' => $n->LOJA, 'ignorada' => $n->STATUS?->value]);

            return;
        }

        if (! self::podeNotificarLojas() || $n->MODO !== Modo::PRODUCAO) {
            $n->update(['STATUS' => NotificacaoStatus::SOMBRA]);

            return;
        }

        // Montado antes do envio: uma falha aqui é certeza de que nada saiu
        $base = Notification::fromStore(
            store: (int) $n->LOJA,
            content: view('notification-content', [
                'registros' => $registros,
                'pendentes' => $comPendentes ? PendingDownloadQuery::getByStore((int) $n->LOJA) : [],
            ]),
        );
        $payload = new Notification($base->title, $base->content->render(), $base->categoryId, $base->userId, $base->recipientIds);

        try {
            $resposta = $this->sender->send($payload);
        } catch (NotificationRejectedException $e) {
            $n->update([
                'STATUS' => NotificacaoStatus::ERRO,
                'TENTATIVAS' => (int) $n->TENTATIVAS + 1,
                'ERRO_MSG' => mb_substr($e->getMessage() . ' ' . $e->body, 0, 4000),
            ]);

            throw $e;
        } catch (Throwable $e) {
            // Timeout, conexão caída ou resposta ilegível: pode ter chegado. Prefiro um aviso atrasado a um duplicado.
            $n->update([
                'STATUS' => NotificacaoStatus::ENVIO_INCERTO,
                'ERRO_MSG' => mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, 4000),
            ]);
            Log::warning('gerador.envio_incerto', ['notificacao_id' => $n->NOTIFICACAO_ID, 'loja' => $n->LOJA, 'erro' => $e->getMessage()]);

            return;
        }

        $this->concluir($n, $registros, $this->idResposta($resposta));
    }

    /** As duas chaves, comparadas estritamente: 'producao' minúsculo e true booleano */
    public static function podeNotificarLojas(): bool
    {
        return config('gerador.modo') === 'producao' && config('gerador.notificar_lojas') === true;
    }

    private function concluir(GeradorNotificacao $n, array $registros, ?string $resposta): void
    {
        $agora = now();
        $enviada = ['STATUS' => NotificacaoStatus::ENVIADA, 'ENVIADA_EM' => $agora, 'RESPOSTA' => $resposta];

        try {
            DB::connection('sqlsrv_secondary')->transaction(function () use ($n, $registros, $agora, $enviada): void {
                $n->update($enviada);

                GeradorLote::query()
                    ->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)
                    ->where('STATUS', LoteStatus::PREPARADO)
                    ->update(['STATUS' => LoteStatus::LIBERADO, 'LIBERADO_EM' => $agora]);

                $this->atualizarGondola($n, $registros, $agora);
            });
        } catch (Throwable $e) {
            // O aviso já saiu: o que impede um segundo envio é a notificação ficar ENVIADA
            GeradorNotificacao::query()->whereKey($n->NOTIFICACAO_ID)->update([
                ...$enviada,
                'STATUS' => NotificacaoStatus::ENVIADA->value,
                'ERRO_MSG' => mb_substr('Enviada; falha ao concluir: ' . $e->getMessage(), 0, 4000),
            ]);

            throw $e;
        }
    }

    private function atualizarGondola(GeradorNotificacao $n, array $registros, $agora): void
    {
        // Uma linha por produto + template (o MERGE do SQL Server não aceita chave repetida na origem)
        $linhas = collect($registros)
            ->flatMap(fn (array $registro): array => $registro['gondola'] ?? [])
            ->keyBy(fn (array $g): string => $g['PRODUTO'] . '|' . $g['ID_TEMPLATE'])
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
