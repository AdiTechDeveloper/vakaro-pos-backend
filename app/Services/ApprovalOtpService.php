<?php

namespace App\Services;

use App\Models\ApprovalOtp;
use App\Models\PurchaseBill;
use App\Models\SalesBill;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Manager ke sensitive kaam par ADMIN ke number par OTP jata hai (WhatsApp, fail ho to TextBee SMS).
 * Admin OTP manager ko batata hai, manager use daalta hai, tabhi kaam hota hai.
 *
 *   Actions : sales_return, purchase_bill_update
 *   Admin   : OTP ki zaroorat nahi
 *   OTP     : 6 digit, 10 min valid, hashed store hota hai, ek bill + ek manager + ek action ke liye
 *   Galat   : 5 galat try ke baad 15 min lock
 *   Resend  : 60 sec gap, ek ghante mein max 5 SMS
 *
 * Controller mein use:
 *   $gate = app(ApprovalOtpService::class)->gate($user, 'sales_return', $billId, $request->input('otp'));
 *   if (! $gate['pass']) return response()->json($gate['body'], $gate['status']);
 *   ... DB::beginTransaction(); ... $svc->consume($gate['row']);   // transaction ke andar
 */
class ApprovalOtpService
{
    public const LENGTH = 6;

    public const TTL_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public const LOCK_MINUTES = 15;

    public const RESEND_COOLDOWN_SECONDS = 60;

    public const MAX_SENDS_PER_HOUR = 5;

    public const ACTIONS = ['sales_return', 'purchase_bill_update'];

    /** Admin / superadmin ko OTP nahi chahiye, baaki sab (manager, cashier) ko chahiye. */
    public function required(User $user): bool
    {
        return ! in_array($user->role, ['admin', 'superadmin'], true);
    }

    /**
     * @return array{pass:bool,row:?ApprovalOtp,status:int,body:array}
     */
    public function gate(User $user, string $action, int $subjectId, ?string $otp): array
    {
        if (! $this->required($user)) {
            return $this->ok(null);
        }

        $code = preg_replace('/\D+/', '', (string) $otp);

        if ($code === '') {
            return $this->issue($user, $action, $subjectId);
        }

        return $this->verify($user, $action, $subjectId, $code);
    }

    /** OTP bhejo (ya pehle se bheja hua active OTP ho to dobara mat bhejo). */
    public function issue(User $user, string $action, int $subjectId, bool $forceNew = false): array
    {
        $subject = $this->subjectLabel($user->store_id, $action, $subjectId);
        if ($subject === null) {
            return $this->fail(404, 'Bill not found.');
        }

        $active = $this->activeRow($user, $action, $subjectId);

        if ($active && $active->locked_until && $active->locked_until->isFuture()) {
            return $this->locked($active);
        }

        if ($active && $active->sent_at && ! $forceNew) {
            $wait = self::RESEND_COOLDOWN_SECONDS - (int) $active->sent_at->diffInSeconds(now(), true);

            // Abhi abhi bheja hai -> dobara SMS mat bhejo, bas OTP maango
            if ($wait > 0) {
                return $this->otpRequired($active, 'OTP already sent to the admin. Enter it to continue.', $wait);
            }
        }

        $recent = ApprovalOtp::where('store_id', $user->store_id)
            ->where('user_id', $user->id)
            ->where('action', $action)
            ->where('created_at', '>=', now()->subHour())
            ->count();

        if ($recent >= self::MAX_SENDS_PER_HOUR) {
            return $this->fail(429, 'Too many OTP requests. Please try again after some time.');
        }

        $phone = $this->adminPhone((int) $user->store_id);
        if ($phone === null) {
            return $this->fail(422, 'Admin mobile number is not set for this store. Ask the admin to add it.', ['code' => 'ADMIN_PHONE_MISSING']);
        }

        $plain = str_pad((string) random_int(0, 10 ** self::LENGTH - 1), self::LENGTH, '0', STR_PAD_LEFT);

        // Purane unused OTP khatam
        ApprovalOtp::where('store_id', $user->store_id)
            ->where('user_id', $user->id)
            ->where('action', $action)
            ->where('subject_id', $subjectId)
            ->whereNull('used_at')
            ->update(['used_at' => now()]);

        $row = ApprovalOtp::create([
            'store_id' => $user->store_id,
            'user_id' => $user->id,
            'action' => $action,
            'subject_id' => $subjectId,
            'otp_hash' => $this->hash($plain),
            'sent_to' => $phone,
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ]);

        $what = $action === 'sales_return' ? 'sales return of bill' : 'edit of purchase bill';
        $who = mb_substr((string) $user->name, 0, 20);
        // 160 characters ke andar (ek hi SMS)
        $message = "Vakaro: OTP {$plain} to approve {$what} {$subject} by {$who}. Valid ".self::TTL_MINUTES.' min. Share only if you approve.';

        if (app()->environment('local')) {
            Log::info("Approval OTP [{$action}] for {$subject} ({$phone}): {$plain}");
        }

        // Pehle WhatsApp (vakaro_login_otp), fail ho to SMS. Agar 10 min ke andar
        // pehle bhi bheja tha (resend), to is baar SMS pehle.
        $isResend = $active && $active->sent_at && $active->sent_at->gte(now()->subMinutes(10));

        $channel = app(OtpMessenger::class)->sendLogin(
            $phone,
            $plain,
            fn () => $this->sendSms($phone, $message),
            (bool) $isResend
        );

        if ($channel === null) {
            $row->delete();

            return $this->fail(502, 'OTP could not be sent to the admin. Please try again.');
        }

        $row->forceFill(['sent_at' => now()])->save();

        $res = $this->otpRequired($row, 'OTP sent to the admin '.OtpMessenger::viaText($channel).' ('.$this->mask($phone).'). Enter it to continue.', self::RESEND_COOLDOWN_SECONDS);
        $res['body']['channel'] = $channel;

        return $res;
    }

    protected function verify(User $user, string $action, int $subjectId, string $code): array
    {
        $row = $this->activeRow($user, $action, $subjectId);

        // OTP nahi mila / expire -> naya bhejo
        if (! $row || $row->expires_at->isPast()) {
            $res = $this->issue($user, $action, $subjectId, true);

            if ($row && ! $res['pass'] && ($res['body']['otp_required'] ?? false)) {
                $res['body']['message'] = 'OTP expired. A new OTP has been sent to the admin.';
            }

            return $res;
        }

        if ($row->locked_until && $row->locked_until->isFuture()) {
            return $this->locked($row);
        }

        if (hash_equals($row->otp_hash, $this->hash($code))) {
            return $this->ok($row);
        }

        $attempts = (int) $row->attempts + 1;

        if ($attempts >= self::MAX_ATTEMPTS) {
            $row->forceFill(['attempts' => 0, 'locked_until' => now()->addMinutes(self::LOCK_MINUTES)])->save();

            return $this->locked($row);
        }

        $row->forceFill(['attempts' => $attempts])->save();
        $left = self::MAX_ATTEMPTS - $attempts;

        return [
            'pass' => false,
            'row' => null,
            'status' => 422,
            'body' => [
                'status' => false,
                'otp_required' => true,
                'otp_invalid' => true,
                'message' => "Wrong OTP. {$left} ".($left === 1 ? 'try' : 'tries').' left.',
                'attempts_left' => $left,
            ],
        ];
    }

    /** Kaam safal hone par OTP use ho gaya. DB transaction ke ANDAR call karo (rollback par OTP wapas valid). */
    public function consume(?ApprovalOtp $row): void
    {
        if ($row) {
            $row->forceFill(['used_at' => now(), 'attempts' => 0])->save();
        }
    }

    /**
     * Admin ka number: stores.otp_phone -> stores.phone -> .env APPROVAL_OTP_ADMIN_PHONE (sabke liye common).
     * E.164 (+91XXXXXXXXXX) ya null.
     */
    public function adminPhone(int $storeId): ?string
    {
        $store = Store::find($storeId);

        foreach ([$store?->otp_phone, $store?->phone, config('services.approval_otp.admin_phone')] as $candidate) {
            $e164 = $this->e164((string) $candidate);
            if ($e164 !== null) {
                return $e164;
            }
        }

        return null;
    }

    public function e164(string $mobile): ?string
    {
        $digits = preg_replace('/\D+/', '', $mobile);
        if (strlen($digits) < 10) {
            return null;
        }
        $last10 = substr($digits, -10);

        return preg_match('/^[6-9]\d{9}$/', $last10) ? '+91'.$last10 : null;
    }

    private function activeRow(User $user, string $action, int $subjectId): ?ApprovalOtp
    {
        return ApprovalOtp::where('store_id', $user->store_id)
            ->where('user_id', $user->id)
            ->where('action', $action)
            ->where('subject_id', $subjectId)
            ->whereNull('used_at')
            ->latest('id')
            ->first();
    }

    /** Bill number (SMS mein dikhane ke liye). Dusre store ka bill ho to null. */
    private function subjectLabel($storeId, string $action, int $subjectId): ?string
    {
        if (! in_array($action, self::ACTIONS, true)) {
            return null;
        }

        $bill = $action === 'sales_return'
            ? SalesBill::withoutGlobalScopes()->where('store_id', $storeId)->find($subjectId)
            : PurchaseBill::where('store_id', $storeId)->find($subjectId);

        return $bill ? (string) $bill->bill_no : null;
    }

    private function hash(string $plain): string
    {
        return hash_hmac('sha256', $plain, (string) config('app.key'));
    }

    private function mask(string $e164): string
    {
        return substr($e164, 0, 3).'XXXXXX'.substr($e164, -4);
    }

    private function sendSms(string $to, string $message): bool
    {
        $apiKey = config('services.textbee.api_key');
        $baseUrl = rtrim((string) config('services.textbee.base_url', ''), '/');
        $deviceId = config('services.textbee.device_id');

        if (! $apiKey || ! $baseUrl) {
            Log::error('TextBee configuration is incomplete (approval OTP).');

            return false;
        }

        // TextBee: POST /gateway/devices/{DEVICE_ID}/send-sms
        $url = $deviceId
            ? $baseUrl.'/gateway/devices/'.$deviceId.'/send-sms'
            : $baseUrl.'/gateway/send-sms';

        try {
            $response = Http::timeout(10)
                ->withHeaders(['x-api-key' => $apiKey])
                ->post($url, ['recipients' => [$to], 'message' => $message]);
        } catch (ConnectionException $e) {
            Log::error('TextBee connection failed (approval OTP).', ['error' => $e->getMessage()]);

            return false;
        }

        $body = $response->json();
        $d = data_get($body, 'data', []);
        $accepted = $response->successful() && (
            data_get($body, 'data.success') === true ||
            ((int) data_get($d, 'successCount', 0) > 0 && (int) data_get($d, 'failureCount', 0) === 0)
        );

        if (! $accepted) {
            Log::error('TextBee approval OTP SMS failed.', ['status' => $response->status(), 'response_body' => $body]);
        }

        return $accepted;
    }

    private function ok(?ApprovalOtp $row): array
    {
        return ['pass' => true, 'row' => $row, 'status' => 200, 'body' => []];
    }

    private function fail(int $status, string $message, array $extra = []): array
    {
        return [
            'pass' => false,
            'row' => null,
            'status' => $status,
            'body' => array_merge(['status' => false, 'message' => $message], $extra),
        ];
    }

    private function locked(ApprovalOtp $row): array
    {
        $mins = max(1, (int) ceil(now()->diffInSeconds($row->locked_until, true) / 60));

        return $this->fail(423, "Too many wrong OTP tries. Locked for {$mins} more minute(s).");
    }

    private function otpRequired(ApprovalOtp $row, string $message, int $retryAfter): array
    {
        return [
            'pass' => false,
            'row' => null,
            'status' => 428,
            'body' => [
                'status' => false,
                'otp_required' => true,
                'message' => $message,
                'sent_to' => $this->mask((string) $row->sent_to),
                'expires_in' => max(0, (int) now()->diffInSeconds($row->expires_at, false)),
                'retry_after' => $retryAfter,
            ],
        ];
    }
}