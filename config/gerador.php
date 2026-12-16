<?php

return [
    // 'sombra' (padrão) ou 'producao'.
    'modo' => env('GERADOR_MODO', 'sombra'),

    // Segunda chave do envio de notificação às lojas: só envia com modo=producao E esta chave true.
    'notificar_lojas' => filter_var(env('GERADOR_NOTIFICAR_LOJAS', false), FILTER_VALIDATE_BOOLEAN),

    'origem_impressao' => env('GERADOR_ORIGEM_IMPRESSAO', 'FILA'),
    'janela_inicio' => env('GERADOR_JANELA_INICIO', '22:00'),
    'hora_liberacao_padrao' => '07:00',

    'tentativas_max' => 3,
    'backoff' => [60, 300, 900],

    // Tempo máximo, em segundos, de uma execução do job PrepararLote.
    'job_timeout' => (int) env('GERADOR_JOB_TIMEOUT', 600),

    'cache_dir' => storage_path('app/cache-imagens'),
    'sombra_dir' => storage_path('app/sombra'),

    'api_concorrencia' => (int) env('TEMPLATE_API_MAX_CONCORRENCIA', 16),
    'api_timeout' => 60,

    // Limites do vigia, em minutos.
    'vigia' => [
        'atraso_min' => 20,
        'preparando_min' => 30,
        'ciclo_atrasado_min' => 25,
    ],

    // 'compacto' ou 'desligado'.
    'log_impressoes' => env('GERADOR_LOG_IMPRESSOES', 'compacto'),
];
