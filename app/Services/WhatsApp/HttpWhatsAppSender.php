<?php

namespace App\Services\WhatsApp;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * ============================================================================
 *  THE ONLY FILE YOU MAY NEED TO EDIT WHEN THE WHATSAPP API IS READY
 * ============================================================================
 *
 * 1) Put these in .env (Smartping / Pinbot values shown):
 *        WHATSAPP_DRIVER=http
 *        WHATSAPP_API_URL=https://partnersv1.pinbot.ai/v3/{phone_id}/messages
 *        WHATSAPP_API_KEY=xxxxxxxx            (sent as header "apikey: xxxxxxxx")
 *        WHATSAPP_PHONE_ID=...
 *        WHATSAPP_WABA_ID=...
 *        WHATSAPP_SEND_AS=template
 *        WHATSAPP_TEMPLATE_NAME=daily_sales_report
 *    then run: php artisan config:clear
 *    Test first with: php artisan whatsapp:test --check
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
    public function textPayload(string $to, string $message): array
    {
        return [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'text',
            'text' => ['preview_url' => false, 'body' => $message],
        ];
    }

    /**
     * JSON body for a template message.
     * $urlButtonParams: value for each URL button that has {{1}} in its link, in button order.
     * An AUTHENTICATION (OTP) template's "Copy code" button is such a button: pass the OTP here too.
     */
    public function templatePayload(string $to, string $template, array $bodyParams, string $language, array $urlButtonParams = []): array
    {
        $tpl = [
            'name' => $template,
            'language' => ['code' => $language],
        ];

        // A template without placeholders (e.g. hello_world) must not get an empty body component
        if ($bodyParams !== []) {
            $tpl['components'] = [[
                'type' => 'body',
                'parameters' => array_map(
                    fn ($p) => ['type' => 'text', 'text' => (string) $p],
                    array_values($bodyParams)
                ),
            ]];
        }

        foreach (array_values($urlButtonParams) as $i => $value) {
            $tpl['components'][] = [
                'type' => 'button',
                'sub_type' => 'url',
                'index' => (string) $i,
                'parameters' => [['type' => 'text', 'text' => (string) $value]],
            ];
        }

        return [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'template',
            'template' => $tpl,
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

    /** The endpoint with {phone_id} / {waba_id} filled in (null when not configured). */
    public function url(): ?string
    {
        $url = $this->cfg['url'] ?? null;
        if (! $url) {
            return null;
        }

        return strtr($url, [
            '{phone_id}' => (string) ($this->cfg['phone_id'] ?? ''),
            '{waba_id}' => (string) ($this->cfg['waba_id'] ?? ''),
        ]);
    }

    /**
     * Send any JSON body as-is. Used by the senders above and by `php artisan whatsapp:test`.
     * The result's raw array always holds http_status and the provider's response body.
     */
    public function post(array $payload): WhatsAppResult
    {
        $url = $this->url();
        $token = $this->cfg['token'] ?? null;

        if (! $url || ! $token) {
            return WhatsAppResult::fail($this->name(), 'WhatsApp API is not configured (set WHATSAPP_API_URL and WHATSAPP_API_KEY in .env).');
        }

        try {
            $response = $this->request($token)->asJson()->post($url, $payload);
            $json = $response->json();
            $body = is_array($json) ? $json : [];
            $raw = ['http_status' => $response->status(), 'body' => is_array($json) ? $json : $response->body()];

            // Smartping answers HTTP 200 even on failure: {"code":100,"status":"failed","message":"Insufficient Balance"}
            $rejected = ! $response->successful() || self::bodySaysFailed($body);
            $messageId = $rejected ? null : $this->messageIdFrom($body);

            if ($messageId !== null) {
                return WhatsAppResult::ok($this->name(), $messageId, $raw);
            }

            $error = data_get($json, 'error.message')
                ?? data_get($json, 'message')
                ?? data_get($json, 'error')
                ?? ($rejected ? $response->body() : 'Provider did not return a message id, so the message was not accepted.');

            return WhatsAppResult::fail($this->name(), 'HTTP '.$response->status().': '.(is_string($error) ? $error : json_encode($error)), $raw);
        } catch (Throwable $e) {
            return WhatsAppResult::fail($this->name(), $e->getMessage());
        }
    }

    /**
     * Authenticated GET on any provider URL (account details, template list ...).
     *
     * @return array{ok: bool, status: int, body: mixed, error: ?string}
     */
    public function get(string $url, array $query = []): array
    {
        $token = $this->cfg['token'] ?? null;
        if (! $token) {
            return ['ok' => false, 'status' => 0, 'body' => null, 'error' => 'WHATSAPP_API_KEY is empty.'];
        }

        try {
            $response = $this->request($token)->get($url, $query);
            $json = $response->json();
            $ok = $response->successful() && ! self::bodySaysFailed(is_array($json) ? $json : []);

            return [
                'ok' => $ok,
                'status' => $response->status(),
                'body' => is_array($json) ? $json : $response->body(),
                'error' => $ok ? null : 'HTTP '.$response->status().(is_string(data_get($json, 'message')) ? ': '.data_get($json, 'message') : ''),
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'status' => 0, 'body' => null, 'error' => $e->getMessage()];
        }
    }

    /** True when a 2xx body still reports a failure ("status":"failed" / an "error" object). */
    private static function bodySaysFailed(array $body): bool
    {
        $status = strtolower((string) data_get($body, 'status', ''));

        return in_array($status, ['failed', 'fail', 'error'], true) || data_get($body, 'error') !== null;
    }

    /** HTTP client with timeout and the key attached the way the provider wants it. */
    private function request(string $token): PendingRequest
    {
        $request = Http::acceptJson()->timeout((int) ($this->cfg['timeout'] ?? 15));
        $authName = (string) ($this->cfg['auth_header'] ?? 'apikey');

        return match ($this->cfg['auth_style'] ?? 'header') {
            'bearer' => $request->withToken($token),
            'query' => $request->withQueryParameters([$authName => $token]),
            default => $request->withHeaders([$authName => $token]),
        };
    }
}