<?php

namespace App\Services;

use App\Services\WhatsApp\HttpWhatsAppSender;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Support\Facades\Log;

/**
 * Sends an OTP on WhatsApp first and falls back to the caller's SMS sender.
 *
 *  - Login OTP (customer portal, online store login, admin approval) uses the
 *    AUTHENTICATION template config('whatsapp.otp.login_template'): the code
 *    goes into the body and into the "Copy code" button.
 *  - Delivery OTP uses config('whatsapp.otp.delivery_template') with
 *    order no, OTP and cash due. Until that template is approved WhatsApp
 *    refuses it and the SMS goes out instead, so nothing has to change in
 *    code once it is approved.
 *
 * WhatsApp's API can accept a message for a number that is not on WhatsApp
 * and never deliver it. So when the user asks again ($preferSms = true) the
 * SMS is tried first.
 *
 * Returns the channel that worked ('whatsapp' or 'sms') or null if both failed.
 */
class OtpMessenger
{
    public function sendLogin(string $mobile, string $otp, callable $sms, bool $preferSms = false): ?string
    {
        $template = (string) config('whatsapp.otp.login_template');

        return $this->deliver(
            fn () => $this->whatsapp(
                $mobile,
                $template,
                (string) config('whatsapp.otp.login_language', 'en'),
                [$otp],
                [$otp],
                'login'
            ),
            $sms,
            $preferSms
        );
    }

    public function sendDelivery(string $mobile, string $orderNo, string $otp, string $cashDue, callable $sms, bool $preferSms = false): ?string
    {
        $template = (string) config('whatsapp.otp.delivery_template');

        return $this->deliver(
            fn () => $this->whatsapp(
                $mobile,
                $template,
                (string) config('whatsapp.otp.delivery_language', 'en'),
                [$orderNo, $otp, $cashDue],
                [],
                'delivery'
            ),
            $sms,
            $preferSms
        );
    }

    /** Text for responses: "on WhatsApp" or "by SMS". */
    public static function viaText(?string $channel): string
    {
        return $channel === 'whatsapp' ? 'on WhatsApp' : 'by SMS';
    }

    /** True when a WhatsApp OTP can be tried (driver http, URL set, OTP on). */
    public static function whatsappReady(): bool
    {
        return config('whatsapp.otp.enabled', true)
            && config('whatsapp.driver') === 'http'
            && (string) config('whatsapp.http.url') !== '';
    }

    private function deliver(callable $whatsapp, callable $sms, bool $preferSms): ?string
    {
        $order = $preferSms
            ? ['sms' => $sms, 'whatsapp' => $whatsapp]
            : ['whatsapp' => $whatsapp, 'sms' => $sms];

        foreach ($order as $channel => $send) {
            if ($send()) {
                return $channel;
            }
        }

        return null;
    }

    private function whatsapp(string $mobile, string $template, string $language, array $bodyParams, array $buttonParams, string $kind): bool
    {
        // Driver "log" only pretends to send, so never count that as delivered.
        if ($template === '' || ! self::whatsappReady()) {
            return false;
        }

        $to = WhatsAppService::normalizeNumber($mobile);
        if ($to === null) {
            return false;
        }

        $cfg = (array) config('whatsapp.http', []);
        // Keep the user waiting as little as possible before the SMS fallback.
        $cfg['timeout'] = min((int) ($cfg['timeout'] ?? 15), (int) config('whatsapp.otp.timeout', 8));

        $sender = new HttpWhatsAppSender($cfg);
        $result = $sender->post($sender->templatePayload($to, $template, $bodyParams, $language, $buttonParams));

        if (! $result->success) {
            Log::warning("WhatsApp {$kind} OTP failed, trying SMS.", [
                'template' => $template,
                'to' => substr($to, 0, 4).'XXXX'.substr($to, -3),
                'error' => $result->error,
            ]);
        }

        return $result->success;
    }
}
