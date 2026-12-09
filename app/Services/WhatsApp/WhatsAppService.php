<?php

namespace App\Services\WhatsApp;

/**
 * Single entry point used by the rest of the app. Picks the driver from config/whatsapp.php.
 */
class WhatsAppService
{
    public static function sender(): WhatsAppSender
    {
        return config('whatsapp.driver', 'log') === 'http'
            ? new HttpWhatsAppSender((array) config('whatsapp.http', []))
            : new LogWhatsAppSender();
    }

    /** true when messages are really delivered (driver = http). */
    public static function isLive(): bool
    {
        return self::sender()->isLive();
    }

    /**
     * Send the daily report text. When WHATSAPP_SEND_AS=template the message is sent as the
     * approved template and $templateParams fill {{1}}, {{2}}, ... in order.
     */
    public static function sendReport(string $to, string $message, array $templateParams = []): WhatsAppResult
    {
        $sender = self::sender();

        if (config('whatsapp.send_as', 'text') === 'template') {
            return $sender->sendTemplate(
                $to,
                (string) config('whatsapp.template.name', 'daily_sales_report'),
                $templateParams,
                (string) config('whatsapp.template.language', 'en')
            );
        }

        return $sender->sendText($to, $message);
    }

    /**
     * "98765 01002", "+91 98765-01002", "09876501002" -> "919876501002".
     * Returns null when the number cannot be a valid mobile number.
     */
    public static function normalizeNumber(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw);
        $cc = preg_replace('/\D+/', '', (string) config('whatsapp.default_country_code', '91'));

        if ($digits === '' || $digits === null) {
            return null;
        }

        // Remove "00" international prefix / single leading zero of a local number
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        if (strlen($digits) === 10) {
            $digits = $cc.$digits;
        }

        return (strlen($digits) >= 11 && strlen($digits) <= 15) ? $digits : null;
    }
}