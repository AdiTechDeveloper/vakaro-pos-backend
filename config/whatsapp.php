<?php

/*
|--------------------------------------------------------------------------
| WhatsApp sending (used by the Daily Sales Report)
|--------------------------------------------------------------------------
|
| WHATSAPP_DRIVER=log   -> nothing is sent. The message is only written to the delivery log
|                          (and laravel.log). Use this until the WhatsApp API is available.
| WHATSAPP_DRIVER=http  -> the message is sent through App\Services\WhatsApp\HttpWhatsAppSender.
|
| To go live later you only need to:
|   1) put the values below in .env
|   2) (if your provider's JSON is different) adjust the 3 small methods marked "ADJUST HERE"
|      in app/Services/WhatsApp/HttpWhatsAppSender.php
*/

return [
    'driver' => env('WHATSAPP_DRIVER', 'log'),

    // Added in front of 10 digit Indian numbers
    'default_country_code' => env('WHATSAPP_DEFAULT_COUNTRY_CODE', '91'),

    // text     -> plain message (works inside the 24 hour window / with providers that allow it)
    // template -> pre-approved template message (WhatsApp Business API needs this for messages
    //             a business starts, such as a daily report)
    'send_as' => env('WHATSAPP_SEND_AS', 'text'),

    'template' => [
        'name' => env('WHATSAPP_TEMPLATE_NAME', 'daily_sales_report'),
        'language' => env('WHATSAPP_TEMPLATE_LANG', 'en'),
    ],

    'http' => [
        // Full URL of the "send message" endpoint of your provider
        'url' => env('WHATSAPP_API_URL'),

        'token' => env('WHATSAPP_API_TOKEN'),

        // bearer -> "Authorization: Bearer <token>"
        // header -> "<auth_header>: <token>"  (for providers that use e.g. "apikey: xxxx")
        'auth_style' => env('WHATSAPP_AUTH_STYLE', 'bearer'),
        'auth_header' => env('WHATSAPP_AUTH_HEADER', 'apikey'),

        'timeout' => (int) env('WHATSAPP_TIMEOUT', 15),
    ],
];