<?php

namespace App\Services;

use App\Models\DailyReportLog;
use App\Models\DailyReportRecipient;
use App\Models\DailyReportSetting;
use App\Models\Store;
use App\Models\StoreFeature;
use App\Services\WhatsApp\WhatsAppService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Finds the stores whose closing time has come and sends their report to every recipient.
 * Safe to run every minute: a report can only be sent once per recipient per day, and failed
 * sends are retried a few times.
 */
class DailyReportDispatcher
{
    public const FEATURE_KEY = 'daily_report';

    public const MAX_ATTEMPTS = 3;

    /** If the server was down, a report is still sent up to this many hours late (same business day). */
    public const CATCH_UP_HOURS = 6;

    public function __construct(private readonly DailySalesReportService $reports) {}

    /** Called by the scheduler every minute. Returns counters for the console output. */
    public function runDue(?Carbon $now = null, ?int $onlyStoreId = null): array
    {
        $now ??= Carbon::now();
        $stats = ['stores' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];

        $settings = DailyReportSetting::where('is_enabled', true)
            ->when($onlyStoreId, fn ($q) => $q->where('store_id', $onlyStoreId))
            ->get();

        foreach ($settings as $setting) {
            if (! $this->storeCanSend($setting->store_id)) {
                continue;
            }

            $businessDate = $this->dueBusinessDate($setting, $now);
            if (! $businessDate) {
                continue;
            }

            $stats['stores']++;
            $result = $this->sendForStore($setting, $businessDate, 'auto');
            foreach (['sent', 'failed', 'skipped'] as $k) {
                $stats[$k] += $result[$k];
            }
        }

        return $stats;
    }

    /** Active store that has the "daily_report" feature switched on. */
    public function storeCanSend(int $storeId): bool
    {
        $store = Store::find($storeId);
        if (! $store || ! $store->isActive()) {
            return false;
        }

        return StoreFeature::where('store_id', $storeId)->where('feature_key', self::FEATURE_KEY)->exists();
    }

    /**
     * Which business date (if any) is due right now?
     * Looks at today and yesterday so shops closing around midnight work as well.
     */
    public function dueBusinessDate(DailyReportSetting $s, Carbon $now): ?Carbon
    {
        $tz = $s->timezone ?: config('app.timezone');
        $local = $now->copy()->setTimezone($tz);
        $closing = substr((string) $s->closing_time, 0, 8);
        $afterMidnight = DailySalesReportService::isAfterMidnight($s);

        foreach ([$local->copy()->startOfDay(), $local->copy()->subDay()->startOfDay()] as $candidate) {
            // Business days the shop is open (0 = Sunday ... 6 = Saturday)
            if (is_array($s->send_days) && ! in_array($candidate->dayOfWeek, $s->send_days, true)) {
                continue;
            }

            $sendAt = Carbon::parse($candidate->toDateString().' '.$closing, $tz);
            if ($afterMidnight) {
                $sendAt->addDay();
            }
            $sendAt->addMinutes((int) $s->send_delay_minutes);

            if ($local->gte($sendAt) && $local->lte($sendAt->copy()->addHours(self::CATCH_UP_HOURS))) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Send the report of $businessDate to every active recipient of the store (or just $only).
     * $trigger: auto (scheduler) | manual | test
     */
    public function sendForStore(DailyReportSetting $s, Carbon $businessDate, string $trigger = 'auto', ?DailyReportRecipient $only = null): array
    {
        $stats = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'logs' => []];

        $recipients = $only
            ? collect([$only])
            : DailyReportRecipient::where('store_id', $s->store_id)->where('is_active', true)->get();

        $built = []; // numbers are built once per branch, even for many recipients

        foreach ($recipients as $recipient) {
            $branchKey = $recipient->branch_id ?: 0;
            $built[$branchKey] ??= $this->reports->build($s, $recipient->branch_id ?: null, $businessDate);

            $log = $this->sendToRecipient($s, $recipient, $businessDate, $trigger, $built[$branchKey]);

            if ($log) {
                $status = in_array($log->status, ['sent', 'failed', 'skipped'], true) ? $log->status : 'failed';
                $stats[$status]++;
                $stats['logs'][] = $log;
            }
        }

        return $stats;
    }

    /** Returns the log row, or null when nothing had to be done (already sent / being sent). */
    public function sendToRecipient(DailyReportSetting $s, DailyReportRecipient $r, Carbon $businessDate, string $trigger, ?array $data = null): ?DailyReportLog
    {
        $log = $this->claimLog($s, $r, $businessDate, $trigger);
        if (! $log) {
            return null;
        }

        try {
            $composed = $this->reports->compose($s, $r->branch_id ?: null, $businessDate, (bool) $r->can_see_profit, $data);

            // Quiet day: nothing to report
            if ($trigger === 'auto' && $s->skip_if_no_sales && $composed['data']['bills'] === 0) {
                $log->update([
                    'status' => 'skipped',
                    'message' => $composed['text'],
                    'error' => 'No sales on this day (skip is switched on).',
                ]);

                return $log;
            }

            $result = WhatsAppService::sendReport($r->whatsapp_number, $composed['text'], $composed['template_params']);

            $log->update([
                'status' => $result->success ? 'sent' : 'failed',
                'provider' => $result->provider,
                'provider_message_id' => $result->messageId,
                'message' => $composed['text'],
                'error' => $result->success ? null : $result->error,
                'attempts' => $log->attempts + 1,
                'sent_at' => $result->success ? now() : null,
            ]);
        } catch (Throwable $e) {
            Log::error('Daily report failed for store '.$s->store_id.': '.$e->getMessage());

            $log->update([
                'status' => 'failed',
                'error' => mb_substr($e->getMessage(), 0, 1000),
                'attempts' => $log->attempts + 1,
            ]);
        }

        return $log->fresh();
    }

    /**
     * Auto reports use a unique key per recipient and day, so two scheduler runs can never send the
     * same report twice. Manual / test sends always create a new log row.
     */
    private function claimLog(DailyReportSetting $s, DailyReportRecipient $r, Carbon $businessDate, string $trigger): ?DailyReportLog
    {
        $base = [
            'store_id' => $s->store_id,
            'branch_id' => $r->branch_id,
            'recipient_id' => $r->id,
            'recipient_name' => $r->name,
            'whatsapp_number' => $r->whatsapp_number,
            'report_date' => $businessDate->toDateString(),
            'trigger' => $trigger,
            'status' => 'pending',
            'attempts' => 0,
        ];

        if ($trigger !== 'auto') {
            return DailyReportLog::create($base);
        }

        $key = 'auto:'.$r->id.':'.$businessDate->toDateString();

        return DB::transaction(function () use ($base, $key) {
            $existing = DailyReportLog::where('dedupe_key', $key)->lockForUpdate()->first();

            if (! $existing) {
                try {
                    return DailyReportLog::create($base + ['dedupe_key' => $key]);
                } catch (QueryException $e) {
                    return null; // another run created it a moment ago
                }
            }

            if (in_array($existing->status, ['sent', 'skipped'], true)) {
                return null;
            }

            // Another run is working on it right now
            if ($existing->status === 'pending' && $existing->updated_at->gt(now()->subMinutes(10))) {
                return null;
            }

            if ($existing->status === 'failed') {
                if ($existing->attempts >= self::MAX_ATTEMPTS) {
                    return null;
                }
                // Wait a little longer after every failure: 5, 10 minutes ...
                if ($existing->updated_at->gt(now()->subMinutes(5 * max(1, $existing->attempts)))) {
                    return null;
                }
            }

            $existing->update([
                'status' => 'pending',
                'recipient_name' => $base['recipient_name'],
                'whatsapp_number' => $base['whatsapp_number'],
            ]);

            return $existing;
        });
    }
}