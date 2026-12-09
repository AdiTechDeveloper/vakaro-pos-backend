<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\DailyReportSetting;
use App\Models\Store;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Collects the numbers of one business day for a store (or one branch).
 * It reuses SalesReportService, so the figures match the Sales Report screen.
 * Sales / profit are already net of returns made on those bills (SalesReturnController
 * lowers the bill totals when a return is processed).
 */
class DailySalesReportService
{
    public function __construct(
        private readonly SalesReportService $sales,
        private readonly DailyReportMessageFormatter $formatter,
    ) {}

    /** Shops that close after midnight (closing time 00:00 - 04:59) belong to the previous day. */
    public static function isAfterMidnight(DailyReportSetting $s): bool
    {
        return (int) substr((string) $s->closing_time, 0, 2) < 5;
    }

    /** [from, to] of the business day, converted to the app timezone (where created_at is stored). */
    public function window(DailyReportSetting $s, Carbon $businessDate): array
    {
        $tz = $s->timezone ?: config('app.timezone');
        $date = $businessDate->toDateString();

        $from = Carbon::parse($date.' 00:00:00', $tz);
        $to = self::isAfterMidnight($s)
            ? Carbon::parse($businessDate->copy()->addDay()->toDateString().' '.substr((string) $s->closing_time, 0, 8), $tz)
            : Carbon::parse($date.' 23:59:59', $tz);

        $appTz = config('app.timezone');

        return [$from->setTimezone($appTz), $to->setTimezone($appTz)];
    }

    /** All numbers for the message. $branchId = null means every branch together. */
    public function build(DailyReportSetting $s, ?int $branchId, Carbon $businessDate): array
    {
        [$from, $to] = $this->window($s, $businessDate);
        $storeId = (int) $s->store_id;

        $f = [
            'from' => $from,
            'to' => $to,
            'billStatus' => 'all',
            'storeId' => $storeId,
            'branchId' => $branchId,
            'branchIds' => null,
        ];

        $kpi = $this->sales->getKpis($f);
        $bills = (int) $kpi['total_bills'];
        $sales = (float) $kpi['gross_sales'];
        $profit = (float) $kpi['total_profit'];

        // Collections by method (payments of the bills made in this window)
        $cash = $online = $wallet = 0.0;
        foreach ($this->sales->getPaymentMethods($f)['rows'] as $row) {
            $amount = (float) $row->total_collected;
            $method = strtolower((string) $row->method);

            if ($method === 'cash') {
                $cash += $amount;
            } elseif ($method === 'wallet') {
                $wallet += $amount;
            } else {
                $online += $amount; // upi, card, online, ...
            }
        }

        // Top products
        $top = [];
        $topCount = max(0, min(10, (int) $s->top_products_count));
        if ($s->show_top_products && $topCount > 0 && $bills > 0) {
            $top = $this->sales->getProductPerformance($f)['rows']
                ->take($topCount)
                ->map(fn ($r) => [
                    'name' => (string) $r->product_name,
                    'qty' => (float) $r->qty_sold,
                    'amount' => (float) $r->net_revenue,
                ])->values()->all();
        }

        // Returns processed in the window (by the day the return was made)
        $returnsCount = 0;
        $returnsAmount = 0.0;
        if (Schema::hasTable('sales_returns')) {
            $r = DB::table('sales_returns')
                ->where('store_id', $storeId)
                ->whereBetween('created_at', [$from, $to])
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->selectRaw('COUNT(*) AS c, COALESCE(SUM(total_refund_amount), 0) AS a')
                ->first();
            $returnsCount = (int) $r->c;
            $returnsAmount = (float) $r->a;
        }

        // Expenses of the business date
        $expenses = DB::table('expenses')
            ->where('store_id', $storeId)
            ->whereNull('deleted_at')
            ->whereDate('expense_date', $businessDate->toDateString())
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw('COUNT(*) AS c, COALESCE(SUM(amount), 0) AS a')
            ->first();

        // Branch-wise split (only for the combined report)
        $branches = [];
        if (! $branchId && $s->show_branch_breakdown) {
            $branches = DB::table('sales_bills as sb')
                ->leftJoin('branches as b', 'b.id', '=', 'sb.branch_id')
                ->where('sb.store_id', $storeId)
                ->whereBetween('sb.created_at', [$from, $to])
                ->groupBy('sb.branch_id', 'b.name')
                ->orderByRaw('SUM(sb.total_amount) DESC')
                ->selectRaw("COALESCE(b.name, '-') AS name, COUNT(sb.id) AS bills, COALESCE(SUM(sb.total_amount), 0) AS sales")
                ->get()
                ->map(fn ($r) => ['name' => $r->name, 'bills' => (int) $r->bills, 'sales' => (float) $r->sales])
                ->all();
        }

        $closing = Carbon::createFromFormat('H:i:s', substr((string) $s->closing_time, 0, 5).':00');

        return [
            'store_name' => (string) (Store::whereKey($storeId)->value('name') ?? 'Store'),
            'branch_name' => $branchId ? Branch::whereKey($branchId)->value('name') : null,
            'date' => $businessDate->copy()->startOfDay(),
            'closing_label' => $closing->format('h:i A'),

            'bills' => $bills,
            'sales' => round($sales, 2),
            'avg_bill' => $bills > 0 ? round($sales / $bills, 2) : 0.0,
            'profit' => round($profit, 2),
            'margin' => $sales > 0 ? round(($profit / $sales) * 100, 1) : 0.0,

            'cash' => round($cash, 2),
            'online' => round($online, 2),
            'wallet' => round($wallet, 2),
            'credit_given' => round((float) $kpi['total_due'], 2),

            'returns_count' => $returnsCount,
            'returns_amount' => round($returnsAmount, 2),
            'expenses_count' => (int) $expenses->c,
            'expenses_amount' => round((float) $expenses->a, 2),

            'branches' => $branches,
            'top_products' => $top,
        ];
    }

    /** Numbers + final message text + template values for one recipient. */
    public function compose(DailyReportSetting $s, ?int $branchId, Carbon $businessDate, bool $recipientCanSeeProfit = true, ?array $data = null): array
    {
        $data ??= $this->build($s, $branchId, $businessDate);
        $options = DailyReportMessageFormatter::optionsFrom($s, $recipientCanSeeProfit);

        return [
            'data' => $data,
            'text' => $this->formatter->format($data, $options),
            'template_params' => $this->formatter->templateParams($data, $options),
        ];
    }
}