<?php

declare(strict_types=1);

namespace App\Gerador\Vigia;

/** Uma linha de alerta do vigia: a situação (mensagem do log) e o contexto, sempre com `loja` e `minutos` */
final readonly class Alerta
{
    /** @param array<string, mixed> $contexto */
    public function __construct(
        public string $situacao,
        public array $contexto,
    ) {}
}
