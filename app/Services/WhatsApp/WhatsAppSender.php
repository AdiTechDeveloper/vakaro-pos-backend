<?php

namespace App\Services\WhatsApp;

interface WhatsAppSender
{
    /** Short name stored in the delivery log: "log", "http", ... */
    public function name(): string;

    /** false = messages are NOT really delivered (simulation only). */
    public function isLive(): bool;

    /** $to is digits only with country code, e.g. 919876501002. */
    public function sendText(string $to, string $message): WhatsAppResult;

    /** Pre-approved template message. $bodyParams fill {{1}}, {{2}}, ... in order. */
    public function sendTemplate(string $to, string $template, array $bodyParams, string $language = 'en'): WhatsAppResult;
}