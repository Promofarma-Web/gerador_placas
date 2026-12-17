<?php

namespace App\Services\Paper;

class PdfPaper extends GridPaper
{
    private const IMG_W = 56;

    private const IMG_H = 92;

    /** Usada só nas margens (valor fracionário histórico, mantido para as posições não mudarem) */
    private const COLS = 3.5;

    /** Colunas reais: o código antigo truncava 3.5 para 3 */
    private const COLS_REAIS = 3;

    private const ROWS = 3;

    /** Etiquetas por página: o código antigo truncava 3.5 * 3 = 10.5 para 10 */
    private const PER_PAGE = 10;

    private const PAGE_W = 210;

    private const PAGE_H = 297;

    private const MARGIN_X = (self::PAGE_W - (self::COLS * self::IMG_W)) / 2.6;

    private const MARGIN_Y = (self::PAGE_H - (self::ROWS * self::IMG_H)) / 1.8;

    protected function autoPageBreak(): bool
    {
        return true;
    }

    protected function perPage(): int
    {
        return self::PER_PAGE;
    }

    protected function cellSize(): array
    {
        return [self::IMG_W, self::IMG_H];
    }

    protected function cellPosition(int $pos): array
    {
        $col = $pos % self::COLS_REAIS;
        $row = intdiv($pos, self::COLS_REAIS);

        return [
            self::MARGIN_X + ($col * self::IMG_W),
            self::MARGIN_Y + ($row * self::IMG_H),
        ];
    }
}
