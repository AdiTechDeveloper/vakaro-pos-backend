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

    // OTP on WhatsApp (needs driver "http"). If WhatsApp fails, the OTP goes by
    // TextBee SMS as before. Leave a template name empty to send that OTP by SMS only.
    'otp' => [
        'enabled' => (bool) env('WHATSAPP_OTP_ENABLED', true),

        // AUTHENTICATION template: body {{1}} = OTP, plus a "Copy code" button.
        // Used for customer portal login, online store login and admin approval OTP.
        'login_template' => env('WHATSAPP_LOGIN_OTP_TEMPLATE', 'vakaro_login_otp'),
        'login_language' => env('WHATSAPP_LOGIN_OTP_LANG', 'en'),

        // Delivery confirm template: {{1}} order no, {{2}} OTP, {{3}} cash to collect (or "-").
        // Until it is approved, WhatsApp refuses it and the delivery OTP goes by SMS.
        'delivery_template' => env('WHATSAPP_DELIVERY_OTP_TEMPLATE', 'vakaro_delivery_otp'),
        'delivery_language' => env('WHATSAPP_DELIVERY_OTP_LANG', 'en'),

        // Seconds to wait for WhatsApp before trying SMS.
        'timeout' => (int) env('WHATSAPP_OTP_TIMEOUT', 8),
    ],

    'http' => [
        // Full URL of the "send message" endpoint of your provider.
        // {phone_id} and {waba_id} in the URL are replaced with the values below.
        // Smartping / Pinbot (The Adi Tech): https://partnersv1.pinbot.ai/v3/{phone_id}/messages
        // Left empty on purpose: while it is empty nothing is sent for real.
        'url' => env('WHATSAPP_API_URL'),

        // Base of the provider's API. Used only by `php artisan whatsapp:test`
        // (--check, --templates, and as the test URL when WHATSAPP_API_URL is empty).
        'base_url' => env('WHATSAPP_API_BASE', 'https://partnersv1.pinbot.ai/v3'),

        // WHATSAPP_API_KEY (provider panel -> Manage API Keys). WHATSAPP_API_TOKEN still works.
        'token' => env('WHATSAPP_API_TOKEN', env('WHATSAPP_API_KEY')),

        'phone_id' => env('WHATSAPP_PHONE_ID'),
        'waba_id' => env('WHATSAPP_WABA_ID'),

        // header -> "<auth_header>: <token>"  (Smartping / Pinbot: "apikey: xxxx")
        // bearer -> "Authorization: Bearer <token>"
        // query  -> "?<auth_header>=<token>" added to the URL
        'auth_style' => env('WHATSAPP_AUTH_STYLE', 'header'),
        'auth_header' => env('WHATSAPP_AUTH_HEADER', 'apikey'),

        'timeout' => (int) env('WHATSAPP_TIMEOUT', 15),
    ],
];