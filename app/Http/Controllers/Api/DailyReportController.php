<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\DailyReportLog;
use App\Models\DailyReportRecipient;
use App\Models\DailyReportSetting;
use App\Services\DailyReportDispatcher;
use App\Services\DailySalesReportService;
use App\Services\WhatsApp\WhatsAppService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Settings screen for the daily WhatsApp sales report (admin of a store only).
 */
class DailyReportController extends Controller
{
    private const MAX_RECIPIENTS = 10;

    public function __construct(
        private readonly DailyReportDispatcher $dispatcher,
        private readonly DailySalesReportService $reports,
    ) {}

    /* ───────────────────────── settings + recipients ───────────────────────── */

    public function show(Request $request)
    {
        $storeId = (int) $request->user()->store_id;

        return response()->json([
            'status' => true,
            'settings' => $this->settingsPayload($this->settingFor($storeId)),
            'recipients' => $this->recipientsPayload($storeId),
            'branches' => Branch::where('store_id', $storeId)->orderBy('name')->get(['id', 'name']),
            'provider' => $this->providerInfo(),
        ]);
    }

    public function update(Request $request)
    {
        $storeId = (int) $request->user()->store_id;

        $data = $request->validate([
            'is_enabled' => 'required|boolean',
            'closing_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'send_delay_minutes' => 'required|integer|min:0|max:120',
            'timezone' => 'required|timezone',
            'send_days' => 'nullable|array|min:1',
            'send_days.*' => 'integer|between:0,6',
            'language' => 'required|in:en,hinglish',
            'skip_if_no_sales' => 'required|boolean',
            'show_profit' => 'required|boolean',
            'show_payments' => 'required|boolean',
            'show_returns' => 'required|boolean',
            'show_expenses' => 'required|boolean',
            'show_dues' => 'required|boolean',
            'show_top_products' => 'required|boolean',
            'top_products_count' => 'required|integer|min:1|max:10',
            'show_branch_breakdown' => 'required|boolean',
        ]);

        $days = collect($data['send_days'] ?? [])->map(fn ($d) => (int) $d)->unique()->sort()->values()->all();

        $setting = DailyReportSetting::updateOrCreate(
            ['store_id' => $storeId],
            array_merge($data, [
                'closing_time' => $data['closing_time'].':00',
                'send_days' => (count($days) === 0 || count($days) === 7) ? null : $days, // all days = NULL
                'updated_by' => $request->user()->id,
            ])
        );

        return response()->json([
            'status' => true,
            'message' => 'Daily report settings saved.',
            'settings' => $this->settingsPayload($setting),
        ]);
    }

    public function storeRecipient(Request $request)
    {
        $storeId = (int) $request->user()->store_id;

        if (DailyReportRecipient::where('store_id', $storeId)->count() >= self::MAX_RECIPIENTS) {
            throw ValidationException::withMessages([
                'name' => ['You can add up to '.self::MAX_RECIPIENTS.' WhatsApp numbers.'],
            ]);
        }

        $payload = $this->validatedRecipient($request, $storeId);

        $recipient = DailyReportRecipient::create($payload + ['store_id' => $storeId]);

        return response()->json([
            'status' => true,
            'message' => 'WhatsApp number added.',
            'recipient' => $this->recipientRow($recipient->load('branch')),
        ], 201);
    }

    public function updateRecipient(Request $request, $id)
    {
        $storeId = (int) $request->user()->store_id;
        $recipient = DailyReportRecipient::where('store_id', $storeId)->findOrFail($id);

        $recipient->update($this->validatedRecipient($request, $storeId, $recipient->id));

        return response()->json([
            'status' => true,
            'message' => 'WhatsApp number updated.',
            'recipient' => $this->recipientRow($recipient->load('branch')),
        ]);
    }

    public function destroyRecipient(Request $request, $id)
    {
        $recipient = DailyReportRecipient::where('store_id', (int) $request->user()->store_id)->findOrFail($id);
        $recipient->delete();

        return response()->json(['status' => true, 'message' => 'WhatsApp number removed.']);
    }

    /* ───────────────────────── preview / send now / logs ───────────────────────── */

    /** The message exactly as it would be sent, for any date. Nothing is sent. */
    public function preview(Request $request)
    {
        $storeId = (int) $request->user()->store_id;
        $setting = $this->settingFor($storeId);

        $request->validate([
            'date' => 'nullable|date',
            'branch_id' => 'nullable|integer',
            'can_see_profit' => 'nullable|boolean',
        ]);

        $branchId = $this->ownBranchId($storeId, $request->input('branch_id'));
        $date = $this->businessDate($setting, $request->input('date'));

        $composed = $this->reports->compose($setting, $branchId, $date, $request->boolean('can_see_profit', true));

        return response()->json([
            'status' => true,
            'date' => $date->toDateString(),
            'text' => $composed['text'],
            'summary' => [
                'bills' => $composed['data']['bills'],
                'sales' => $composed['data']['sales'],
                'profit' => $composed['data']['profit'],
            ],
        ]);
    }

    /** "Send now" for one recipient (also used as a test). */
    public function sendNow(Request $request)
    {
        $storeId = (int) $request->user()->store_id;

        $request->validate([
            'recipient_id' => 'required|integer',
            'date' => 'nullable|date',
        ]);

        $recipient = DailyReportRecipient::where('store_id', $storeId)->findOrFail($request->input('recipient_id'));
        $setting = $this->settingFor($storeId);
        $date = $this->businessDate($setting, $request->input('date'));

        $log = $this->dispatcher->sendToRecipient($setting, $recipient, $date, 'manual');

        return response()->json($this->sendResponse($log));
    }

    public function logs(Request $request)
    {
        $storeId = (int) $request->user()->store_id;

        $request->validate(['status' => 'nullable|in:pending,sent,failed,skipped']);

        $logs = DailyReportLog::where('store_id', $storeId)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->orderByDesc('id')
            ->paginate(15);

        return response()->json([
            'status' => true,
            'live' => WhatsAppService::isLive(),
            'logs' => $logs->through(fn ($l) => [
                'id' => $l->id,
                'report_date' => $l->report_date?->toDateString(),
                'recipient_name' => $l->recipient_name,
                'whatsapp_number' => $l->whatsapp_number,
                'trigger' => $l->trigger,
                'status' => $l->status,
                'provider' => $l->provider,
                'error' => $l->error,
                'attempts' => $l->attempts,
                'message' => $l->message,
                'sent_at' => $l->sent_at?->toDateTimeString(),
                'created_at' => $l->created_at?->toDateTimeString(),
            ]),
        ]);
    }

    /** Send a failed report again (creates a new log row). */
    public function retry(Request $request, $id)
    {
        $storeId = (int) $request->user()->store_id;
        $log = DailyReportLog::where('store_id', $storeId)->findOrFail($id);

        $recipient = $log->recipient_id
            ? DailyReportRecipient::where('store_id', $storeId)->find($log->recipient_id)
            : null;

        if (! $recipient) {
            return response()->json(['status' => false, 'message' => 'This WhatsApp number was removed. Add it again to resend.'], 404);
        }

        $new = $this->dispatcher->sendToRecipient(
            $this->settingFor($storeId),
            $recipient,
            Carbon::parse($log->report_date),
            'manual'
        );

        return response()->json($this->sendResponse($new));
    }

    /* ───────────────────────── helpers ───────────────────────── */

    private function settingFor(int $storeId): DailyReportSetting
    {
        return DailyReportSetting::where('store_id', $storeId)->first() ?? DailyReportSetting::defaultsFor($storeId);
    }

    private function settingsPayload(DailyReportSetting $s): array
    {
        return [
            'is_enabled' => (bool) $s->is_enabled,
            'closing_time' => substr((string) $s->closing_time, 0, 5),
            'send_delay_minutes' => (int) $s->send_delay_minutes,
            'timezone' => $s->timezone,
            'send_days' => $s->send_days ?? [0, 1, 2, 3, 4, 5, 6],
            'language' => $s->language,
            'skip_if_no_sales' => (bool) $s->skip_if_no_sales,
            'show_profit' => (bool) $s->show_profit,
            'show_payments' => (bool) $s->show_payments,
            'show_returns' => (bool) $s->show_returns,
            'show_expenses' => (bool) $s->show_expenses,
            'show_dues' => (bool) $s->show_dues,
            'show_top_products' => (bool) $s->show_top_products,
            'top_products_count' => (int) $s->top_products_count,
            'show_branch_breakdown' => (bool) $s->show_branch_breakdown,
        ];
    }

    private function recipientsPayload(int $storeId): array
    {
        return DailyReportRecipient::with('branch:id,name')
            ->where('store_id', $storeId)
            ->orderBy('id')
            ->get()
            ->map(fn ($r) => $this->recipientRow($r))
            ->all();
    }

    private function recipientRow(DailyReportRecipient $r): array
    {
        return [
            'id' => $r->id,
            'name' => $r->name,
            'whatsapp_number' => $r->whatsapp_number,
            'branch_id' => $r->branch_id,
            'branch_name' => $r->branch?->name,
            'is_active' => (bool) $r->is_active,
            'can_see_profit' => (bool) $r->can_see_profit,
        ];
    }

    private function providerInfo(): array
    {
        return [
            'driver' => config('whatsapp.driver', 'log'),
            'live' => WhatsAppService::isLive(),
            'send_as' => config('whatsapp.send_as', 'text'),
        ];
    }

    private function validatedRecipient(Request $request, int $storeId, ?int $ignoreId = null): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'whatsapp_number' => 'required|string|max:25',
            'branch_id' => 'nullable|integer',
            'is_active' => 'nullable|boolean',
            'can_see_profit' => 'nullable|boolean',
        ]);

        $number = WhatsAppService::normalizeNumber($data['whatsapp_number']);
        if (! $number) {
            throw ValidationException::withMessages([
                'whatsapp_number' => ['Enter a valid WhatsApp number (10 digit mobile number, or with country code).'],
            ]);
        }

        $branchId = $this->ownBranchId($storeId, $data['branch_id'] ?? null);

        $duplicate = DailyReportRecipient::where('store_id', $storeId)
            ->where('whatsapp_number', $number)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId), fn ($q) => $q->whereNull('branch_id'))
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'whatsapp_number' => ['This number is already added for the same report.'],
            ]);
        }

        return [
            'name' => trim($data['name']),
            'whatsapp_number' => $number,
            'branch_id' => $branchId,
            'is_active' => $data['is_active'] ?? true,
            'can_see_profit' => $data['can_see_profit'] ?? true,
        ];
    }

    /** A branch id of this store, or null (= all branches). Anything else is rejected. */
    private function ownBranchId(int $storeId, $branchId): ?int
    {
        if (empty($branchId)) {
            return null;
        }

        if (! Branch::where('store_id', $storeId)->whereKey($branchId)->exists()) {
            throw ValidationException::withMessages(['branch_id' => ['Invalid branch.']]);
        }

        return (int) $branchId;
    }

    /** Date in the shop's timezone (today when not given). */
    private function businessDate(DailyReportSetting $s, ?string $date): Carbon
    {
        $tz = $s->timezone ?: config('app.timezone');

        return $date
            ? Carbon::parse($date, $tz)->startOfDay()
            : Carbon::now($tz)->startOfDay();
    }

    private function sendResponse(?\App\Models\DailyReportLog $log): array
    {
        if (! $log) {
            return ['status' => false, 'message' => 'Nothing was sent.'];
        }

        $live = WhatsAppService::isLive();
        $ok = $log->status === 'sent';

        return [
            'status' => $ok,
            'simulated' => $ok && ! $live,
            'message' => ! $ok
                ? 'Sending failed: '.($log->error ?: 'unknown error')
                : ($live ? 'Report sent on WhatsApp.' : 'Report prepared (simulated). WhatsApp API is not connected yet, so nothing was delivered.'),
            'log_id' => $log->id,
        ];
    }
}