<?php

declare(strict_types=1);

namespace App\Gerador\Vigia;

/** Uma situação que o vigia procura. Só lê o banco: nunca muda status, nunca despacha, nunca envia. */
interface Verificacao
{
    /** @return list<Alerta> na ordem em que vão para o log */
    public function alertas(ContextoVigia $contexto): array;
}
