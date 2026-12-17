<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

/** Números da montagem para o log gerador.etapa */
final readonly class MetricasMontagem
{
    public function __construct(
        public int $imagensCache,
        public int $imagensApi,
        public int $pdfs,
        public ?int $cicloId,
    ) {}

    /** Reenvio sem remontar: nada foi gerado nem baixado */
    public static function zeradas(): self
    {
        return new self(0, 0, 0, null);
    }
}
