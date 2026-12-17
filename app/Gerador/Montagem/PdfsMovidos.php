<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

use App\Models\Gerador\GeradorNotificacao;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Move os PDFs provisórios para public/img e lembra de cada movimento, para devolvê-los se a transação
 * da gravação for desfeita (public/img não fica com arquivo de requisição que não existe).
 * Um objeto por gravação: guarda estado, não é serviço do container.
 */
final class PdfsMovidos
{
    /** @var array<string, string> destino em public/img => origem provisória */
    private array $movidos = [];

    /** Depois do fechamento só falta o commit: se ele falhar, não se sabe se gravou, e os PDFs ficam em public/img */
    private bool $fixados = false;

    public function mover(string $de, string $para): void
    {
        // Mesmo destino já existente só com identity reiniciada; como antes (FPDF Output 'F'), sobrescreve
        if (! rename($de, $para)) {
            throw new RuntimeException("Não foi possível mover o PDF {$de} para {$para}");
        }
        $this->movidos[$para] = $de;
    }

    public function fixar(): void
    {
        $this->fixados = true;
    }

    /** Transação desfeita antes do fechamento: os PDFs já movidos voltam para a pasta provisória */
    public function devolver(GeradorNotificacao $n): void
    {
        if ($this->fixados) {
            return;
        }

        foreach ($this->movidos as $para => $de) {
            if (! @rename($para, $de)) {
                Log::warning('gerador.liberar.pdf_orfao', ['notificacao_id' => $n->NOTIFICACAO_ID, 'arquivo' => $para]);
            }
        }
    }
}
