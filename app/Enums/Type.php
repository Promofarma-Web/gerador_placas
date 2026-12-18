<?php

namespace App\Enums;

enum Type: int
{
    case Reduzida = 1;
    case Grande = 2;
    case Unica = 3;

    /** Formato do PDF pelo template: 91–93 reduzida, 94–95 única, os demais grande */
    public static function doTemplate(?int $template): self
    {
        return match (true) {
            in_array($template, [91, 92, 93], true) => self::Reduzida,
            in_array($template, [94, 95], true) => self::Unica,
            default => self::Grande,
        };
    }

    /** Nome em minúsculas e sem acento, usado na API do PriceHub */
    public function chave(): string
    {
        return match ($this) {
            self::Reduzida => 'reduzida',
            self::Grande => 'grande',
            self::Unica => 'unica',
        };
    }
}
