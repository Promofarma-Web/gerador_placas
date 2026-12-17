<?php

declare(strict_types=1);

namespace App\Gerador;

/** Limites do SQL Server que o código do gerador respeita ao montar comandos */
final class SqlServer
{
    /** O limite de parâmetros por comando é 2.100: listas de WHERE IN vão em blocos de 2.000 */
    public const MAX_PARAMETROS_POR_BLOCO = 2000;
}
