<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Used while no WhatsApp API is connected. Nothing leaves the server: the message is written to
 * storage/logs/laravel.log and the delivery log shows it as "Simulated".
 */
class LogWhatsAppSender implements WhatsAppSender
{
    public function name(): string
    {
        return 'log';
    }

    public function isLive(): bool
    {
        return false;
    }

    public function sendText(string $to, string $message): WhatsAppResult
    {
        Log::info('[WhatsApp simulated] text to '.$to."\n".$message);

        return WhatsAppResult::ok($this->name(), 'sim-'.Str::uuid());
    }

    public function sendTemplate(string $to, string $template, array $bodyParams, string $language = 'en'): WhatsAppResult
    {
        Log::info('[WhatsApp simulated] template '.$template.' ('.$language.') to '.$to, ['params' => $bodyParams]);

        return WhatsAppResult::ok($this->name(), 'sim-'.Str::uuid());
    }
}