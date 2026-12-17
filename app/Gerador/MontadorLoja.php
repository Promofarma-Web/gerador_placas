<?php

declare(strict_types=1);

namespace App\Gerador;

use App\Enums\Gerador\LoteStatus;
use App\Gerador\Montagem\GravacaoProducao;
use App\Gerador\Montagem\GravacaoSombra;
use App\Gerador\Montagem\Gravacoes;
use App\Gerador\Montagem\MetricasMontagem;
use App\Gerador\Montagem\Montagem;
use App\Gerador\Montagem\PlanejadorMontagem;
use App\Gerador\Montagem\PlanoMontagem;
use App\Gerador\Montagem\ReservaLotes;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use App\Services\Generetor\BatchLabelGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Monta a liberação de uma loja (spec 8.5, passos 1 a 4). Fachada usada pelo job LiberarLoja:
 *
 * - reservar/desfazer: ReservaLotes (notificação MONTANDO com os lotes liberáveis; devolução à fila);
 * - montar: PlanejadorMontagem (linhas, consolidação, grupos) → imagens → Gravacao do modo da notificação
 *   (GravacaoProducao grava REQUISICOES_* e GERADOR_LOTE_REQUISICOES; GravacaoSombra não grava requisição).
 *
 * Não envia nada: o envio é só do EnvioNotificacao, chamado pelo job depois que tudo aqui foi gravado.
 * O BatchLabelGenerator é chamado sempre com isSend = false, para nunca disparar os eventos antigos
 * (os listeners deles notificam a loja sem a trava dupla).
 */
final readonly class MontadorLoja
{
    public function __construct(
        private ReservaLotes $reserva,
        private PlanejadorMontagem $planejador,
        private BatchLabelGenerator $gerador,
        private Gravacoes $gravacoes,
    ) {}

    /** @see ReservaLotes::reservar */
    public function reservar(int $loja, CarbonImmutable $agora): ?GeradorNotificacao
    {
        return $this->reserva->reservar($loja, $agora);
    }

    /**
     * Consolida as linhas dos lotes reservados, baixa as imagens que faltam (fora de transação) e grava
     * conforme o modo da notificação. Uma falha não deixa requisição órfã (os PDFs gerados ficam na pasta
     * provisória, como prevê a spec 8.5).
     *
     * @see GravacaoProducao
     * @see GravacaoSombra
     */
    public function montar(GeradorNotificacao $n): Montagem
    {
        $lotes = GeradorLote::query()
            ->where('NOTIFICACAO_ID', $n->NOTIFICACAO_ID)
            ->where('STATUS', LoteStatus::PREPARADO->value)
            ->orderBy('LOTE_ID')
            ->get();

        $plano = $this->planejador->planejar($n, $lotes);
        $aquecimento = $this->aquecerImagens($plano);
        $registros = $this->gravacoes->para($n->MODO)->gravar($plano);
        $cicloId = $lotes->max('CICLO_ID');

        return new Montagem($registros, new MetricasMontagem(
            imagensCache: (int) $aquecimento['cached'],
            imagensApi: (int) $aquecimento['downloaded'],
            pdfs: collect($registros)->sum(fn (array $r): int => count($r['paths'])),
            cicloId: $cicloId === null ? null : (int) $cicloId,
        ));
    }

    /** @see ReservaLotes::desfazer */
    public function desfazer(GeradorNotificacao $n, Throwable|string $motivo): void
    {
        $this->reserva->desfazer($n, $motivo);
    }

    /** A notificação já tem requisições gravadas (montar terminou): só falta enviar */
    public function montada(GeradorNotificacao $n): bool
    {
        return DB::connection('sqlsrv_secondary')
            ->table('GERADOR_LOTE_REQUISICOES as LR')
            ->join('GERADOR_LOTES as L', 'L.LOTE_ID', '=', 'LR.LOTE_ID')
            ->where('L.NOTIFICACAO_ID', $n->NOTIFICACAO_ID)
            ->exists();
    }

    /**
     * As imagens vêm do cache aquecido pelo PrepararLote; o que faltar é baixado aqui, fora da transação.
     *
     * @return array{cached: int, downloaded: int, failed: int, falhas: array<string, string>}
     */
    private function aquecerImagens(PlanoMontagem $plano): array
    {
        $payloads = $plano->payloads();
        $aquecimento = $payloads === [] ? ['cached' => 0, 'downloaded' => 0, 'failed' => 0, 'falhas' => []] : $this->gerador->image->aquecer($payloads);

        if ($aquecimento['failed'] > 0) {
            $chave = array_key_first($aquecimento['falhas']);

            throw new RuntimeException(sprintf('%d imagem(ns) falharam (ex.: %s): %s', $aquecimento['failed'], $chave, $aquecimento['falhas'][$chave]));
        }

        return $aquecimento;
    }
}
