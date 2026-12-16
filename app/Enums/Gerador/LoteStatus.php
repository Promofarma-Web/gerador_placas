<?php

namespace App\Enums\Gerador;

enum LoteStatus: string
{
    case PENDENTE = 'PENDENTE';
    case PREPARANDO = 'PREPARANDO';
    case PREPARADO = 'PREPARADO';
    case LIBERADO = 'LIBERADO';
    case SUBSTITUIDO = 'SUBSTITUIDO';
    case SEM_ITENS = 'SEM_ITENS';
    case ERRO = 'ERRO';
}
