<?php

return [
    /*
     |--------------------------------------------------------------------------
     | Third Party Services
     |--------------------------------------------------------------------------
     |
     | This file is for storing the credentials for third party services such
     | as Mailgun, Postmark, AWS and more. This file provides the de facto
     | location for this type of information, allowing packages to have
     | a conventional file to locate the various service credentials.
     |
     */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'template_placas' => [
        'url' => env('TEMPLATE_PLACAS_URL', 'http://templates_promocionais:80/templates-promocionais/public'),
    ],

    'notification' => [
        'url' => env('NOTIFICATION_URL', 'http://notificacao_http:80/api/v1'),
        // Segundos até desistir do envio; estourou, a notificação vira ENVIO_INCERTO na fila.
        'timeout' => (int) env('NOTIFICATION_TIMEOUT', 30),
    ],

    // Origens que podem exibir o PDF de /visualizar dentro de um iframe (separadas por espaço).
    'pdf_viewer' => [
        'frame_ancestors' => env('PDF_FRAME_ANCESTORS', 'http://pricehub.promofarma.int'),
    ],

    // Token Bearer que o PriceHub envia em /api/pricehub/*. Vazio = rota fechada (401).
    'pricehub' => [
        'api_token' => env('PRICEHUB_API_TOKEN'),
        // Lojas que a API não mostra (ex.: loja 1, fechada, usada para teste). Lista separada por vírgula.
        'lojas_ignoradas' => array_values(array_map('intval', array_filter(
            array_map('trim', explode(',', (string) env('PRICEHUB_LOJAS_IGNORADAS', '1'))),
            'ctype_digit',
        ))),
    ],
];
