<?php

declare(strict_types=1);

namespace App\Gerador\Envio;

use App\Enums\Gerador\Modo;

/**
 * Trava dupla do envio às lojas: modo produção (Modo::atual, sem diferença de caixa, como o MODO é gravado)
 * E config('gerador.notificar_lojas') estritamente true. Faltando qualquer uma, nada sai para a loja.
 */
final class TravaNotificacao
{
    public function permite(): bool
    {
        return Modo::atual() === Modo::PRODUCAO && config('gerador.notificar_lojas') === true;
    }
}
