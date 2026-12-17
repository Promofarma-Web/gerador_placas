<?php

namespace App\Services\Paper;

class LabelPaper extends GridPaper
{
    private const PICOTE_G_X = 28.0;

    private const PICOTE_G_Y = 30.0;

    private const PICOTE_P_X = 7.5;

    private const PICOTE_P_Y = 10;

    private const MARGIN_X = self::PICOTE_P_X;

    private const MARGIN_Y = self::PICOTE_P_Y;

    private const COLS = 3;

    private const ROWS = 9;

    private const GAP_X = 3;

    private const GAP_Y = 2.4;

    private const IMG_W = (self::PICOTE_G_X * 2) - 2;

    private const IMG_H = self::PICOTE_G_Y - 1.4;

    protected function perPage(): int
    {
        return self::COLS * self::ROWS;
    }

    protected function cellSize(): array
    {
        return [self::IMG_W, self::IMG_H];
    }

    protected function cellPosition(int $pos): array
    {
        $col = $pos % self::COLS;
        $row = intdiv($pos, self::COLS);

        $x = self::MARGIN_X + ($col * (self::IMG_W + self::GAP_X));
        $y = self::MARGIN_Y + ($row * (self::IMG_H + self::GAP_Y));

        return [$x, $y];
    }
}
