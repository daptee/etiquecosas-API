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

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'mercadopago' => [
        'token' => env('MERCADO_PAGO_ACCESS_TOKEN'),
        'platform_id' => env('MP_PLATFORM_ID'),
    ],

    'meta' => [
        'pixel_id' => env('META_PIXEL_ID'),
        'capi_token' => env('META_CAPI_TOKEN'),
    ],

    // Exportación diaria de ventas a Google Sheets (ver GOOGLE_SHEETS_EXPORT.md).
    'google_sheets' => [
        // JSON de la service account. Fuera del repo (storage/ está en .gitignore).
        'credentials' => env('GOOGLE_SHEETS_CREDENTIALS') ?: storage_path('app/google/service-account.json'),
        // Si está seteado, GET /export-sales-sheets exige ?token= igual a este valor.
        'cron_token' => env('GOOGLE_SHEETS_CRON_TOKEN'),
    ],

    // Activar recién cuando la web refresque el carrito con el precio mayorista
    // (ver VALIDACION_PRECIO_MAYORISTA_FRONT.md, mejora 1).
    'wholesale_cart_price_refresh' => env('WHOLESALE_CART_PRICE_REFRESH', false),

    'front_url' => env('FRONT_URL', 'http://localhost:3000'),
];
