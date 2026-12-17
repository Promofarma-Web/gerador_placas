<?php

declare(strict_types=1);

namespace App\Console\Commands\Gerador;

use App\Gerador\DataSql;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Situação da fila num dia (spec 8.8): lotes por loja e status, lotes com erro e notificações.
 * Só leitura.
 */
class Status extends Command
{
    protected $signature = 'gerador:status
        {--loja= : Só esta loja}
        {--data= : Dia no formato AAAA-MM-DD (padrão: hoje)}';

    protected $description = 'Mostra os lotes por status e as notificações do dia';

    public function handle(): int
    {
        $data = (string) ($this->option('data') ?? '');
        $loja = $this->option('loja');

        if ($data !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}\z/', $data)) {
            $this->error('Data inválida: use AAAA-MM-DD.');

            return self::FAILURE;
        }
        if ($loja !== null && ! ctype_digit((string) $loja)) {
            $this->error('Loja inválida: use o número da loja.');

            return self::FAILURE;
        }

        try {
            $inicio = $data === '' ? CarbonImmutable::today() : CarbonImmutable::createFromFormat('!Y-m-d', $data);
        } catch (\Throwable) {
            $inicio = false;
        }
        if ($inicio === false || ($data !== '' && $inicio->format('Y-m-d') !== $data)) {
            $this->error('Data inválida: use AAAA-MM-DD.');

            return self::FAILURE;
        }
        $fim = $inicio->addDay();

        $lotes = GeradorLote::query()
            ->where('PUBLICADO_EM', '>=', DataSql::de($inicio))
            ->where('PUBLICADO_EM', '<', DataSql::de($fim))
            ->when($loja !== null, fn ($q) => $q->where('LOJA', (int) $loja))
            ->orderBy('LOJA')
            ->orderBy('LOTE_ID')
            ->get(['LOTE_ID', 'LOJA', 'ORIGEM', 'MODO', 'STATUS', 'TENTATIVAS', 'ERRO_MSG', 'NOTIFICACAO_ID']);

        $this->line("Lotes publicados em {$inicio->toDateString()}".($loja !== null ? " (loja {$loja})" : ''));
        $this->table(
            ['Loja', 'Status', 'Lotes'],
            $lotes->groupBy(fn ($l) => $l->LOJA.'|'.$l->STATUS->value)
                ->map(fn ($grupo) => [(int) $grupo->first()->LOJA, $grupo->first()->STATUS->value, $grupo->count()])
                ->values()
                ->all(),
        );

        $comErro = $lotes->filter(fn ($l) => $l->ERRO_MSG !== null && $l->ERRO_MSG !== '');
        if ($comErro->isNotEmpty()) {
            $this->line('Lotes com erro');
            $this->table(
                ['Lote', 'Loja', 'Origem', 'Status', 'Tentativas', 'Erro'],
                $comErro->map(fn ($l) => [(int) $l->LOTE_ID, (int) $l->LOJA, $l->ORIGEM?->value, $l->STATUS->value, (int) $l->TENTATIVAS, mb_substr((string) $l->ERRO_MSG, 0, 120)])->values()->all(),
            );
        }

        $notificacoes = GeradorNotificacao::query()
            ->where('CRIADA_EM', '>=', DataSql::de($inicio))
            ->where('CRIADA_EM', '<', DataSql::de($fim))
            ->when($loja !== null, fn ($q) => $q->where('LOJA', (int) $loja))
            ->orderBy('LOJA')
            ->orderBy('NOTIFICACAO_ID')
            ->get(['NOTIFICACAO_ID', 'LOJA', 'MODO', 'TIPO', 'STATUS', 'CRIADA_EM', 'ENVIADA_EM', 'TENTATIVAS', 'ERRO_MSG']);

        $this->line('Notificações');
        $this->table(
            ['Notificação', 'Loja', 'Modo', 'Tipo', 'Status', 'Criada', 'Enviada', 'Tentativas', 'Erro'],
            $notificacoes->map(fn ($n) => [
                (int) $n->NOTIFICACAO_ID,
                (int) $n->LOJA,
                $n->MODO?->value,
                $n->TIPO?->value,
                $n->STATUS?->value,
                $n->CRIADA_EM?->format('H:i:s'),
                $n->ENVIADA_EM?->format('H:i:s'),
                (int) $n->TENTATIVAS,
                mb_substr((string) $n->ERRO_MSG, 0, 120),
            ])->values()->all(),
        );

        return self::SUCCESS;
    }
}
