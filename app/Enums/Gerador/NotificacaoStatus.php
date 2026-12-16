<?php

namespace App\Enums\Gerador;

enum NotificacaoStatus: string
{
    case MONTANDO = 'MONTANDO';
    case ENVIADA = 'ENVIADA';
    case ERRO = 'ERRO';
    case ENVIO_INCERTO = 'ENVIO_INCERTO';
    case VAZIA = 'VAZIA';
    case SOMBRA = 'SOMBRA';
}
