<?php

declare(strict_types=1);

namespace App\Gerador;

use App\Enums\Gerador\LoteStatus;
use App\Gerador\Envio\RegistroRequisicao;
use App\Gerador\Montagem\GravacaoProducao;
use App\Gerador\Montagem\GravacaoSombra;
use App\Gerador\Montagem\Gravacoes;
use App\Gerador\Montagem\MetricasMontagem;
use App\Gerador\Montagem\Montagem;
use App\Gerador\Montagem\PlanejadorMontagem;
use App\Gerador\Montagem\PlanoMontagem;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use App\Services\Generetor\BatchLabelGenerator;
use RuntimeException;

/**
 * Monta a liberação de uma loja já reservada (spec 8.5, passos 2 a 4; a reserva é do ReservaLotes):
 * PlanejadorMontagem (linhas, consolidação, grupos) → imagens → Gravacao do modo da notificação
 * (GravacaoProducao grava REQUISICOES_* e GERADOR_LOTE_REQUISICOES; GravacaoSombra não grava requisição).
 *
 * Não reserva, não desfaz e não envia: o job LiberarLoja chama ReservaLotes antes e ConclusaoLiberacao
 * (que chama o EnvioNotificacao) depois que tudo aqui foi gravado.
 *
 * O BatchLabelGenerator é chamado sempre com isSend = false, para nunca disparar os eventos antigos
 * (os listeners deles notificam a loja sem a trava dupla).
 */
final readonly class MontadorLoja
{
    public function __construct(
        private PlanejadorMontagem $planejador,
        private BatchLabelGenerator $gerador,
        private Gravacoes $gravacoes,
    ) {}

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
            pdfs: collect($registros)->sum(fn (RegistroRequisicao $r): int => count($r->paths)),
            cicloId: $cicloId === null ? null : (int) $cicloId,
        ));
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
