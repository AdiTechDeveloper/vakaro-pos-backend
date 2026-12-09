<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * ============================================================================
 *  THE ONLY FILE YOU MAY NEED TO EDIT WHEN THE WHATSAPP API IS READY
 * ============================================================================
 *
 * 1) Put these in .env:
 *        WHATSAPP_DRIVER=http
 *        WHATSAPP_API_URL=https://...        (the "send message" URL of your provider)
 *        WHATSAPP_API_TOKEN=xxxxxxxx
 *        WHATSAPP_SEND_AS=text               (or "template" if your provider needs templates)
 *        WHATSAPP_TEMPLATE_NAME=daily_sales_report
 *    then run: php artisan config:clear
 *
 * 2) If your provider's JSON is different from the default below (which follows the WhatsApp
 *    Cloud API format that many providers copy), change ONLY these three methods:
 *        textPayload()      what is sent for a normal text message
 *        templatePayload()  what is sent for a template message
 *        messageIdFrom()    where the message id is in the response (optional)
 *
 * Everything else (scheduling, retries, delivery log, screens) already works.
 */
class HttpWhatsAppSender implements WhatsAppSender
{
    public function __construct(private readonly array $cfg = []) {}

    public function name(): string
    {
        return 'http';
    }

    public function isLive(): bool
    {
        return true;
    }

    public function sendText(string $to, string $message): WhatsAppResult
    {
        return $this->post($this->textPayload($to, $message));
    }

    public function sendTemplate(string $to, string $template, array $bodyParams, string $language = 'en'): WhatsAppResult
    {
        return $this->post($this->templatePayload($to, $template, $bodyParams, $language));
    }

    /* ───────────────────────── ADJUST HERE ───────────────────────── */

    /** JSON body for a plain text message. */
    protected function textPayload(string $to, string $message): array
    {
        return [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'text',
            'text' => ['preview_url' => false, 'body' => $message],
        ];
    }

    /** JSON body for a template message. */
    protected function templatePayload(string $to, string $template, array $bodyParams, string $language): array
    {
        return [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'template',
            'template' => [
                'name' => $template,
                'language' => ['code' => $language],
                'components' => [[
                    'type' => 'body',
                    'parameters' => array_map(
                        fn ($p) => ['type' => 'text', 'text' => (string) $p],
                        array_values($bodyParams)
                    ),
                ]],
            ],
        ];
    }

    /** Pull the provider's message id out of the response (used only for the delivery log). */
    protected function messageIdFrom(array $json): ?string
    {
        $id = data_get($json, 'messages.0.id')
            ?? data_get($json, 'message_id')
            ?? data_get($json, 'messageId')
            ?? data_get($json, 'id');

        return $id !== null ? (string) $id : null;
    }

    /* ─────────────────────────────────────────────────────────────── */

    private function post(array $payload): WhatsAppResult
    {
        $url = $this->cfg['url'] ?? null;
        $token = $this->cfg['token'] ?? null;

        if (! $url || ! $token) {
            return WhatsAppResult::fail($this->name(), 'WhatsApp API is not configured (set WHATSAPP_API_URL and WHATSAPP_API_TOKEN in .env).');
        }

        try {
            $request = Http::acceptJson()->asJson()->timeout((int) ($this->cfg['timeout'] ?? 15));

            $request = ($this->cfg['auth_style'] ?? 'bearer') === 'header'
                ? $request->withHeaders([($this->cfg['auth_header'] ?? 'apikey') => $token])
                : $request->withToken($token);

            $response = $request->post($url, $payload);
            $json = $response->json() ?? [];

            if ($response->successful()) {
                return WhatsAppResult::ok($this->name(), $this->messageIdFrom(is_array($json) ? $json : []), is_array($json) ? $json : []);
            }

            $error = data_get($json, 'error.message')
                ?? data_get($json, 'message')
                ?? data_get($json, 'error')
                ?? $response->body();

            return WhatsAppResult::fail($this->name(), 'HTTP '.$response->status().': '.(is_string($error) ? $error : json_encode($error)));
        } catch (Throwable $e) {
            return WhatsAppResult::fail($this->name(), $e->getMessage());
        }
    }
}