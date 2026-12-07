<?php

namespace App\Http\Controllers\Api;

use App\Exports\SupplierTemplateExport;
use App\Http\Controllers\Controller;
use App\Imports\SupplierRowsImport;
use App\Models\PurchaseBill;
use App\Models\PurchaseLine;
use App\Models\PurchasePayment;
use App\Models\Product;
use App\Models\PurchaseReturn;
use App\Models\Supplier;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

class SupplierController extends Controller
{
    private const IMPORT_MAX_ROWS = 2000;

    private const GSTIN_REGEX = '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/';

    /** First two digits of a GSTIN = state code. Names match the state dropdown in the supplier form. */
    private const GST_STATE_CODES = [
        '01' => 'Jammu and Kashmir',
        '02' => 'Himachal Pradesh',
        '03' => 'Punjab',
        '04' => 'Chandigarh',
        '05' => 'Uttarakhand',
        '06' => 'Haryana',
        '07' => 'Delhi',
        '08' => 'Rajasthan',
        '09' => 'Uttar Pradesh',
        '10' => 'Bihar',
        '11' => 'Sikkim',
        '12' => 'Arunachal Pradesh',
        '13' => 'Nagaland',
        '14' => 'Manipur',
        '15' => 'Mizoram',
        '16' => 'Tripura',
        '17' => 'Meghalaya',
        '18' => 'Assam',
        '19' => 'West Bengal',
        '20' => 'Jharkhand',
        '21' => 'Odisha',
        '22' => 'Chhattisgarh',
        '23' => 'Madhya Pradesh',
        '24' => 'Gujarat',
        '25' => 'Dadra and Nagar Haveli and Daman and Diu',
        '26' => 'Dadra and Nagar Haveli and Daman and Diu',
        '27' => 'Maharashtra',
        '29' => 'Karnataka',
        '30' => 'Goa',
        '31' => 'Lakshadweep',
        '32' => 'Kerala',
        '33' => 'Tamil Nadu',
        '34' => 'Puducherry',
        '35' => 'Andaman and Nicobar Islands',
        '36' => 'Telangana',
        '37' => 'Andhra Pradesh',
        '38' => 'Ladakh',
    ];

   
public function index(Request $request)
{
    $user = Auth::user();

    if (! in_array($user->role, ['admin', 'manager'], true)) {
        return response()->json([
            'status' => false,
            'message' => 'Unauthorized',
        ], 403);
    }

    $branchIds = null;

    // Manager can only access assigned branches
    if ($user->role === 'manager') {
        $branchIds = $user->branches()
            ->pluck('branches.id')
            ->toArray();
    }

    $requestedBranchId = $request->input('branch_id');

    // Admin can filter by selected branch
    if ($user->role === 'admin' && !empty($requestedBranchId)) {
        $branchIds = [(int) $requestedBranchId];
    }

    // Manager can filter only within assigned branches
    if (
        $user->role === 'manager' &&
        !empty($requestedBranchId)
    ) {
        $requestedBranchId = (int) $requestedBranchId;

        if (in_array($requestedBranchId, $branchIds)) {
            $branchIds = [$requestedBranchId];
        } else {
            $branchIds = [];
        }
    }

    $suppliers = Supplier::where('store_id', $user->store_id)
        ->with('store')
        ->get()
        ->map(function ($supplier) use ($user, $branchIds) {

            $billsQuery = PurchaseBill::where('store_id', $user->store_id)
                ->where('supplier_id', $supplier->id);

            if ($branchIds !== null) {
                $billsQuery->whereIn('branch_id', $branchIds);
            }

            $bills = $billsQuery->get([
                'id',
                'total_amount',
            ]);

            $billIds = $bills->pluck('id');

            $totalPurchase = (float) $bills->sum('total_amount');

            $totalPaid = $billIds->isEmpty()
                ? 0
                : (float) PurchasePayment::whereIn(
                    'purchase_bill_id',
                    $billIds
                )
                    ->where('status', 'success')
                    ->sum('amount');

            $totalReturned = $billIds->isEmpty()
                ? 0
                : (float) PurchaseReturn::whereIn(
                    'purchase_bill_id',
                    $billIds
                )
                    ->where('return_type', 'return')
                    ->sum('total_amount');

            $outstandingDue = max(
                0,
                $totalPurchase - $totalReturned - $totalPaid
            );

            // Existing fields retained
            $supplier->total_purchase = round($totalPurchase, 2);
            $supplier->total_paid = round($totalPaid, 2);
            $supplier->total_returned = round($totalReturned, 2);
            $supplier->outstanding_due = round($outstandingDue, 2);
            $supplier->purchase_bill_count = $bills->count();

            // Frontend-compatible field names
            $supplier->total_amount = round($totalPurchase, 2);
            $supplier->bill_count = $bills->count();

            return $supplier;
        });

    // Highest outstanding due first
    $suppliers = $suppliers
        ->sortByDesc('outstanding_due')
        ->values();

    return response()->json([
        'status' => true,
        'grand_total' => round(
            $suppliers->sum('total_amount'),
            2
        ),
        'suppliers' => $suppliers,
    ], 200);
}


    public function show($id)
    {
        $storeId = Auth::user()->store_id;
        $supplier = Supplier::where('store_id', $storeId)->where('id', $id)->first();

        if (! $supplier) {
            return response()->json([
                'status' => false,
                'message' => 'Supplier not found',
            ], 404);
        }

        return response()->json([
            'status' => true,
            'supplier' => $supplier,
        ], 200);
    }

    public function purchaseHistory($id)
    {
        $user = Auth::user();

        if (! in_array($user->role, ['admin', 'manager'], true)) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        $supplier = Supplier::where('store_id', $user->store_id)
            ->where('id', $id)
            ->first();

        if (! $supplier) {
            return response()->json([
                'status' => false,
                'message' => 'Supplier not found',
            ], 404);
        }

        $query = PurchaseBill::with([
            'branch:id,name',
            'payments' => fn ($q) => $q->where('status', 'success'),
            'lines.product:id,name,sku',
        ])
            ->where('store_id', $user->store_id)
            ->where('supplier_id', $supplier->id);

        if ($user->role === 'manager') {
            $branchIds = $user->branches()->pluck('branches.id')->toArray();
            $query->whereIn('branch_id', $branchIds);
        }

        $bills = $query->orderByDesc('bill_date')->get();

        $returnedByBill = PurchaseReturn::whereIn('purchase_bill_id', $bills->pluck('id'))
            ->where('return_type', 'return')
            ->selectRaw('purchase_bill_id, SUM(total_amount) AS total')
            ->groupBy('purchase_bill_id')
            ->pluck('total', 'purchase_bill_id');

        $history = $bills->map(function ($bill) use ($returnedByBill) {
            $paid = (float) $bill->payments->sum('amount');
            $total = (float) $bill->total_amount;
            $returned = (float) ($returnedByBill[$bill->id] ?? 0);

            return [
                'id' => $bill->id,
                'bill_no' => $bill->bill_no,
                'bill_date' => $bill->bill_date,
                'branch' => $bill->branch?->name,
                'total_amount' => round($total, 2),
                'paid_amount' => round($paid, 2),
                'returned_amount' => round($returned, 2),
                'due_amount' => round(max(0, $total - $returned - $paid), 2),
                'products' => $bill->lines->map(fn ($line) => [
                    'product_id' => $line->product_id,
                    'product_name' => $line->product?->name ?? 'Deleted product',
                    'qty' => $line->qty,
                    'purchase_rate' => $line->purchase_rate,
                ])->values(),
            ];
        });

        return response()->json([
            'status' => true,
            'supplier' => $supplier,
            'purchase_history' => $history,
        ]);
    }

    /* ───────────── Supplier profile / comparison ───────────── */

    /** null = all branches, array = restricted branch ids (same rules as index()). */
    private function branchScope($user, $requestedBranchId): ?array
    {
        $branchIds = null;

        if ($user->role === 'manager') {
            $branchIds = $user->branches()->pluck('branches.id')->map(fn ($v) => (int) $v)->toArray();
        }

        if (! empty($requestedBranchId)) {
            $requestedBranchId = (int) $requestedBranchId;

            if ($user->role === 'admin') {
                $branchIds = [$requestedBranchId];
            } else {
                $branchIds = in_array($requestedBranchId, $branchIds ?? [], true) ? [$requestedBranchId] : [];
            }
        }

        return $branchIds;
    }

    /**
     * Real cost per unit: after discount, excluding GST, with free quantity counted as units.
     * This is what makes the comparison between suppliers fair.
     * Falls back to the entered purchase rate when the line has no taxable value.
     */
    private function effectiveRate($taxable, $qty, $free, $rate = null): ?float
    {
        $units = (float) $qty + (float) $free;

        if ($units <= 0) {
            return null;
        }

        if ((float) $taxable > 0) {
            return round((float) $taxable / $units, 2);
        }

        return ($rate !== null && (float) $rate > 0) ? round((float) $rate, 2) : null;
    }

    /**
     * Products are matched across suppliers by a normalised product name, so the same item
     * is compared even when it exists as separate product records (e.g. one per supplier).
     */
    private function productKey(?string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $name)));
    }

    /** All purchase lines (newest first) used by the comparison screens. */
    private function fetchComparisonLines($user, ?array $branchIds, array $f = [])
    {
        $query = PurchaseLine::query()
            ->join('purchase_bills', 'purchase_lines.purchase_bill_id', '=', 'purchase_bills.id')
            ->join('products', 'purchase_lines.product_id', '=', 'products.id')
            ->join('suppliers', 'purchase_bills.supplier_id', '=', 'suppliers.id')
            ->whereNull('purchase_bills.deleted_at')
            ->whereNull('purchase_lines.deleted_at')
            ->where('purchase_bills.store_id', $user->store_id)
            ->where('suppliers.store_id', $user->store_id)
            ->when($branchIds !== null, fn ($q) => $q->whereIn('purchase_bills.branch_id', $branchIds))
            ->orderByDesc('purchase_bills.bill_date')
            ->orderByDesc('purchase_bills.id')
            ->select([
                'purchase_lines.product_id',
                'products.name as product_name',
                'products.sku',
                'purchase_bills.supplier_id',
                'suppliers.name as supplier_name',
                'suppliers.credit_days',
                'purchase_lines.purchase_rate',
                'purchase_lines.qty',
                'purchase_lines.free_qty',
                'purchase_lines.taxable_value',
                'purchase_lines.mrp',
                'purchase_bills.bill_no',
                'purchase_bills.bill_date',
            ]);

        if (! empty($f['product_name'])) {
            $query->where('products.name', $f['product_name']);
        }

        if (! empty($f['search'])) {
            $term = '%'.$f['search'].'%';
            $query->where(function ($q) use ($term) {
                $q->where('products.name', 'like', $term)
                    ->orWhere('products.sku', 'like', $term)
                    ->orWhere('products.barcode', 'like', $term);
            });
        }

        if (! empty($f['supplier_ids'])) {
            $query->whereIn('purchase_bills.supplier_id', $f['supplier_ids']);
        }

        if (! empty($f['date_from'])) {
            $query->whereDate('purchase_bills.bill_date', '>=', $f['date_from']);
        }

        if (! empty($f['date_to'])) {
            $query->whereDate('purchase_bills.bill_date', '<=', $f['date_to']);
        }

        $lines = $query->get();

        foreach ($lines as $line) {
            $line->product_key = $this->productKey($line->product_name);
        }

        return $lines;
    }

    /** Groups lines into products, each with one row per supplier ranked from cheapest to costliest. */
    private function buildProductGroups($lines)
    {
        return $lines
            ->groupBy('product_key')
            ->map(function ($productLines, $productKey) {
                $supplierRates = $productLines
                    ->groupBy('supplier_id')
                    ->map(function ($supplierLines, $supplierId) {
                        $latest = $supplierLines->first(); // lines are newest first
                        $effs = $supplierLines
                            ->map(fn ($l) => $this->effectiveRate($l->taxable_value, $l->qty, $l->free_qty, $l->purchase_rate))
                            ->filter(fn ($v) => $v !== null);
                        $units = (float) $supplierLines->sum(fn ($l) => (float) $l->qty + (float) $l->free_qty);
                        $value = (float) $supplierLines->sum('taxable_value');

                        return [
                            'supplier_id' => (int) $supplierId,
                            'supplier_name' => $latest->supplier_name,
                            'credit_days' => $latest->credit_days,
                            'latest_rate' => round((float) $latest->purchase_rate, 2),
                            'latest_effective_rate' => $this->effectiveRate($latest->taxable_value, $latest->qty, $latest->free_qty, $latest->purchase_rate),
                            'lowest_rate' => $effs->isEmpty() ? null : round($effs->min(), 2),
                            'highest_rate' => $effs->isEmpty() ? null : round($effs->max(), 2),
                            'average_rate' => $units > 0 && $value > 0 ? round($value / $units, 2) : null,
                            'mrp' => $latest->mrp !== null ? round((float) $latest->mrp, 2) : null,
                            'last_purchase_date' => Carbon::parse($latest->bill_date)->toDateString(),
                            'last_bill_no' => $latest->bill_no,
                            'purchase_count' => $supplierLines->count(),
                            'total_qty' => round($units, 3),
                            'total_value' => round($value, 2),
                        ];
                    })
                    ->sortBy(fn ($r) => $r['latest_effective_rate'] ?? PHP_INT_MAX)
                    ->values();

                $best = $supplierRates->first()['latest_effective_rate'] ?? null;

                $supplierRates = $supplierRates->map(function ($r) use ($best) {
                    $rate = $r['latest_effective_rate'];
                    $r['is_cheapest'] = $rate !== null && $best !== null && $rate <= $best + 0.005;
                    $r['vs_cheapest_pct'] = ($best && $rate !== null && $best > 0)
                        ? round((($rate - $best) / $best) * 100, 1)
                        : null;

                    return $r;
                });

                $worst = $supplierRates->pluck('latest_effective_rate')->filter(fn ($v) => $v !== null)->max();

                return [
                    'product_key' => (string) $productKey,
                    'product_id' => (int) $productLines->first()->product_id,
                    'product_name' => $productLines->first()->product_name,
                    'sku' => $productLines->first()->sku,
                    'supplier_count' => $supplierRates->count(),
                    'price_gap_pct' => ($best && $worst && $best > 0) ? round((($worst - $best) / $best) * 100, 1) : 0,
                    'lowest_current_supplier' => $supplierRates->first(),
                    'supplier_rates' => $supplierRates,
                ];
            })
            ->values();
    }

    public function profile(Request $request, $id)
    {
        $user = Auth::user();

        if (! $user || ! in_array($user->role, ['admin', 'manager'], true)) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
        }

        $supplier = Supplier::where('store_id', $user->store_id)->where('id', $id)->first();

        if (! $supplier) {
            return response()->json(['status' => false, 'message' => 'Supplier not found'], 404);
        }

        $branchIds = $this->branchScope($user, $request->input('branch_id'));
        $today = Carbon::today();
        $creditDays = $supplier->credit_days;

        /* ---------- Bills, payments, returns ---------- */
        $bills = PurchaseBill::where('store_id', $user->store_id)
            ->where('supplier_id', $supplier->id)
            ->when($branchIds !== null, fn ($q) => $q->whereIn('branch_id', $branchIds))
            ->with('branch:id,name')
            ->orderByDesc('bill_date')
            ->orderByDesc('id')
            ->get(['id', 'branch_id', 'bill_no', 'bill_date', 'total_amount']);

        $billIds = $bills->pluck('id');

        $payments = $billIds->isEmpty()
            ? collect()
            : PurchasePayment::whereIn('purchase_bill_id', $billIds)
                ->where('status', 'success')
                ->get(['id', 'purchase_bill_id', 'amount', 'method', 'reference', 'payment_date', 'payment_group', 'remarks', 'created_at']);

        $paidByBill = $payments->groupBy('purchase_bill_id')->map(fn ($g) => (float) $g->sum('amount'));

        $returnedByBill = $billIds->isEmpty()
            ? collect()
            : PurchaseReturn::whereIn('purchase_bill_id', $billIds)
                ->where('return_type', 'return')
                ->selectRaw('purchase_bill_id, SUM(total_amount) AS total')
                ->groupBy('purchase_bill_id')
                ->pluck('total', 'purchase_bill_id');

        $billDateById = $bills->mapWithKeys(fn ($b) => [$b->id => Carbon::parse($b->bill_date)->startOfDay()]);

        // Average number of days we take to pay this supplier (weighted by amount)
        $weightedDays = 0.0;
        $weightedAmount = 0.0;
        foreach ($payments as $p) {
            if (! $p->payment_date || ! isset($billDateById[$p->purchase_bill_id])) {
                continue;
            }
            $days = max(0, (int) $billDateById[$p->purchase_bill_id]->diffInDays(Carbon::parse($p->payment_date)->startOfDay(), false));
            $weightedDays += $days * (float) $p->amount;
            $weightedAmount += (float) $p->amount;
        }

        // Totals by payment mode (cash / online / bank)
        $paidByMethod = ['cash' => 0.0, 'online' => 0.0, 'bank' => 0.0];
        foreach ($payments->groupBy('method') as $method => $rows) {
            $paidByMethod[$method] = round((float) $rows->sum('amount'), 2);
        }

        // Payment history: rows created by one "Pay Now" share a payment_group and show as one entry
        $billNoById = $bills->pluck('bill_no', 'id');
        $paymentHistory = $payments
            ->groupBy(fn ($p) => $p->payment_group ?: 'row-'.$p->id)
            ->map(function ($rows, $key) use ($billNoById) {
                $first = $rows->first();

                return [
                    'id' => (string) $key,
                    'payment_date' => $first->payment_date ? Carbon::parse($first->payment_date)->toDateString() : null,
                    'created_at' => $first->created_at ? Carbon::parse($first->created_at)->toDateTimeString() : null,
                    'total' => round((float) $rows->sum('amount'), 2),
                    'splits' => $rows->groupBy('method')->map(fn ($g) => round((float) $g->sum('amount'), 2)),
                    'references' => $rows->pluck('reference')->filter()->unique()->values(),
                    'bills' => $rows->groupBy('purchase_bill_id')->map(fn ($g, $billId) => [
                        'bill_no' => $billNoById[$billId] ?? null,
                        'amount' => round((float) $g->sum('amount'), 2),
                    ])->values(),
                    'source' => $first->payment_group ? 'supplier' : 'bill',
                    'remarks' => $first->remarks,
                ];
            })
            ->sortByDesc(fn ($h) => ($h['payment_date'] ?? '').'|'.($h['created_at'] ?? ''))
            ->values();

        $aging = ['not_due' => 0.0, 'overdue_1_30' => 0.0, 'overdue_31_60' => 0.0, 'overdue_60_plus' => 0.0, 'no_terms' => 0.0];
        $dueSoon = 0.0;

        $billRows = $bills->map(function ($bill) use ($paidByBill, $returnedByBill, $creditDays, $today, &$aging, &$dueSoon) {
            $total = (float) $bill->total_amount;
            $paid = (float) ($paidByBill[$bill->id] ?? 0);
            $returned = (float) ($returnedByBill[$bill->id] ?? 0);
            $due = max(0, round($total - $returned - $paid, 2));

            $billDate = Carbon::parse($bill->bill_date)->startOfDay();
            $dueDate = $creditDays !== null ? $billDate->copy()->addDays($creditDays) : null;
            $daysOverdue = 0;

            if ($due > 0.009) {
                if ($dueDate === null) {
                    $aging['no_terms'] += $due;
                } elseif ($today->gt($dueDate)) {
                    $daysOverdue = (int) $dueDate->diffInDays($today);
                    $bucket = $daysOverdue <= 30 ? 'overdue_1_30' : ($daysOverdue <= 60 ? 'overdue_31_60' : 'overdue_60_plus');
                    $aging[$bucket] += $due;
                } else {
                    $aging['not_due'] += $due;
                    if ($today->diffInDays($dueDate) <= 7) {
                        $dueSoon += $due;
                    }
                }
            }

            $status = $due <= 0.009 ? 'paid' : ($daysOverdue > 0 ? 'overdue' : ($paid > 0 ? 'partial' : 'due'));

            return [
                'id' => $bill->id,
                'bill_no' => $bill->bill_no,
                'bill_date' => $billDate->toDateString(),
                'branch' => $bill->branch?->name,
                'total_amount' => round($total, 2),
                'paid_amount' => round($paid, 2),
                'returned_amount' => round($returned, 2),
                'due_amount' => $due,
                'due_date' => $dueDate?->toDateString(),
                'days_overdue' => $daysOverdue,
                'status' => $status,
            ];
        })->values();

        $totalPurchase = (float) $bills->sum('total_amount');
        $totalPaid = (float) $paidByBill->sum();
        $totalReturned = (float) collect($returnedByBill)->sum();
        $outstanding = max(0, round($totalPurchase - $totalReturned - $totalPaid, 2));
        $overdueAmount = $aging['overdue_1_30'] + $aging['overdue_31_60'] + $aging['overdue_60_plus'];

        /* ---------- Products supplied by this supplier ---------- */
        $lineRows = PurchaseLine::query()
            ->join('purchase_bills', 'purchase_lines.purchase_bill_id', '=', 'purchase_bills.id')
            ->join('products', 'purchase_lines.product_id', '=', 'products.id')
            ->whereNull('purchase_bills.deleted_at')
            ->whereNull('purchase_lines.deleted_at')
            ->where('purchase_bills.store_id', $user->store_id)
            ->where('purchase_bills.supplier_id', $supplier->id)
            ->when($branchIds !== null, fn ($q) => $q->whereIn('purchase_bills.branch_id', $branchIds))
            ->orderByDesc('purchase_bills.bill_date')
            ->orderByDesc('purchase_bills.id')
            ->get([
                'purchase_lines.product_id',
                'products.name as product_name',
                'products.sku',
                'purchase_lines.qty',
                'purchase_lines.free_qty',
                'purchase_lines.purchase_rate',
                'purchase_lines.taxable_value',
                'purchase_lines.mrp',
                'purchase_bills.bill_date',
                'purchase_bills.bill_no',
            ]);

        foreach ($lineRows as $line) {
            $line->product_key = $this->productKey($line->product_name);
        }

        $productNames = $lineRows->pluck('product_name')->unique()->values();

        // Latest rate of every other supplier for the same products, to show who is cheapest
        $otherLatest = [];
        if ($productNames->isNotEmpty()) {
            $others = PurchaseLine::query()
                ->join('purchase_bills', 'purchase_lines.purchase_bill_id', '=', 'purchase_bills.id')
                ->join('products', 'purchase_lines.product_id', '=', 'products.id')
                ->join('suppliers', 'purchase_bills.supplier_id', '=', 'suppliers.id')
                ->whereNull('purchase_bills.deleted_at')
                ->whereNull('purchase_lines.deleted_at')
                ->where('purchase_bills.store_id', $user->store_id)
                ->where('purchase_bills.supplier_id', '!=', $supplier->id)
                ->whereIn('products.name', $productNames)
                ->orderByDesc('purchase_bills.bill_date')
                ->orderByDesc('purchase_bills.id')
                ->get([
                    'products.name as product_name',
                    'purchase_bills.supplier_id',
                    'suppliers.name as supplier_name',
                    'purchase_lines.qty',
                    'purchase_lines.free_qty',
                    'purchase_lines.purchase_rate',
                    'purchase_lines.taxable_value',
                ]);

            foreach ($others as $o) {
                $key = $this->productKey($o->product_name);
                $mapKey = $key.'|'.$o->supplier_id;

                if (isset($otherLatest[$mapKey])) {
                    continue; // rows are newest first, so the first one is the latest
                }

                $rate = $this->effectiveRate($o->taxable_value, $o->qty, $o->free_qty, $o->purchase_rate);
                if ($rate !== null) {
                    $otherLatest[$mapKey] = [
                        'product_key' => $key,
                        'supplier_id' => $o->supplier_id,
                        'supplier_name' => $o->supplier_name,
                        'rate' => $rate,
                    ];
                }
            }
        }

        $bestOtherByProduct = collect($otherLatest)->groupBy('product_key')->map(fn ($g) => $g->sortBy('rate')->first());

        $products = $lineRows->groupBy('product_key')->map(function ($lines, $productKey) use ($bestOtherByProduct) {
            $latest = $lines->first();
            $effs = $lines
                ->map(fn ($l) => $this->effectiveRate($l->taxable_value, $l->qty, $l->free_qty, $l->purchase_rate))
                ->filter(fn ($v) => $v !== null);
            $units = (float) $lines->sum(fn ($l) => (float) $l->qty + (float) $l->free_qty);
            $value = (float) $lines->sum('taxable_value');
            $lastEff = $this->effectiveRate($latest->taxable_value, $latest->qty, $latest->free_qty, $latest->purchase_rate);

            $bestOther = $bestOtherByProduct[$productKey] ?? null;
            $cheapest = ($bestOther === null || $lastEff === null) ? null : $lastEff <= $bestOther['rate'] + 0.005;
            $diffPct = ($bestOther && $lastEff !== null && $bestOther['rate'] > 0)
                ? round((($lastEff - $bestOther['rate']) / $bestOther['rate']) * 100, 1)
                : null;

            return [
                'product_id' => (int) $latest->product_id,
                'product_name' => $latest->product_name,
                'sku' => $latest->sku,
                'total_qty' => round($units, 3),
                'total_value' => round($value, 2),
                'purchase_count' => $lines->count(),
                'last_rate' => round((float) $latest->purchase_rate, 2),
                'last_effective_rate' => $lastEff,
                'avg_effective_rate' => ($units > 0 && $value > 0) ? round($value / $units, 2) : null,
                'lowest_effective_rate' => $effs->isEmpty() ? null : round($effs->min(), 2),
                'highest_effective_rate' => $effs->isEmpty() ? null : round($effs->max(), 2),
                'last_purchase_date' => Carbon::parse($latest->bill_date)->toDateString(),
                'last_bill_no' => $latest->bill_no,
                'mrp' => $latest->mrp !== null ? round((float) $latest->mrp, 2) : null,
                'best_other_supplier' => $bestOther ? [
                    'supplier_id' => $bestOther['supplier_id'],
                    'supplier_name' => $bestOther['supplier_name'],
                    'rate' => $bestOther['rate'],
                ] : null,
                'is_cheapest' => $cheapest,
                'diff_vs_best_pct' => $diffPct,
            ];
        })->sortByDesc('total_value')->values();

        /* ---------- Monthly purchase trend (last 12 months) ---------- */
        $monthly = collect(range(11, 0))->map(function ($i) use ($bills) {
            $m = Carbon::today()->startOfMonth()->subMonthsNoOverflow($i);
            $total = $bills
                ->filter(fn ($b) => Carbon::parse($b->bill_date)->format('Y-m') === $m->format('Y-m'))
                ->sum('total_amount');

            return ['month' => $m->format('M y'), 'total' => round((float) $total, 2)];
        })->values();

        return response()->json([
            'status' => true,
            'supplier' => $supplier,
            'summary' => [
                'total_purchase' => round($totalPurchase, 2),
                'total_paid' => round($totalPaid, 2),
                'total_returned' => round($totalReturned, 2),
                'outstanding_due' => $outstanding,
                'overdue_amount' => round($overdueAmount, 2),
                'due_in_7_days' => round($dueSoon, 2),
                'credit_days' => $creditDays,
                'credit_limit' => $supplier->credit_limit,
                'credit_used_pct' => $supplier->credit_limit > 0 ? round(($outstanding / $supplier->credit_limit) * 100, 1) : null,
                'bill_count' => $bills->count(),
                'product_count' => $products->count(),
                'first_bill_date' => $bills->isEmpty() ? null : Carbon::parse($bills->last()->bill_date)->toDateString(),
                'last_bill_date' => $bills->isEmpty() ? null : Carbon::parse($bills->first()->bill_date)->toDateString(),
                'avg_payment_days' => $weightedAmount > 0 ? round($weightedDays / $weightedAmount, 1) : null,
                'paid_by_method' => $paidByMethod,
            ],
            'aging' => array_map(fn ($v) => round($v, 2), $aging),
            'products' => $products,
            'bills' => $billRows,
            'monthly' => $monthly,
            'payments' => $paymentHistory,
        ]);
    }

    /**
     * Product-wise supplier comparison.
     * Filters: product_id, search (name/sku/barcode), supplier_id, supplier_ids[], common_only=1, date_from/date_to.
     * Rates are "effective": after discount, excluding GST, free quantity counted as units.
     * Products are matched by name, so duplicate product records of the same item are compared together.
     */
    public function rateComparison(Request $request)
    {
        $user = Auth::user();

        if (! $user || ! in_array($user->role, ['admin', 'manager'], true)) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'product_id' => 'nullable|integer',
            'supplier_id' => 'nullable|integer',
            'supplier_ids' => 'nullable|array|max:10',
            'supplier_ids.*' => 'integer',
            'search' => 'nullable|string|max:100',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
        ]);

        $filters = [
            'search' => $validated['search'] ?? null,
            'date_from' => $validated['date_from'] ?? null,
            'date_to' => $validated['date_to'] ?? null,
            'supplier_ids' => $validated['supplier_ids'] ?? [],
        ];

        if (! empty($validated['supplier_id'])) {
            $filters['supplier_ids'] = [(int) $validated['supplier_id']];
        }

        if (! empty($validated['product_id'])) {
            $filters['product_name'] = Product::where('store_id', $user->store_id)
                ->where('id', $validated['product_id'])
                ->value('name');
        }

        $branchIds = $this->branchScope($user, $request->input('branch_id'));
        $lines = $this->fetchComparisonLines($user, $branchIds, $filters);
        $products = $this->buildProductGroups($lines);
        $totalProducts = $products->count();

        if ($request->boolean('common_only')) {
            $products = $products->filter(fn ($p) => $p['supplier_count'] >= 2)->sortByDesc('price_gap_pct')->values();
        } else {
            $products = $products->sortBy('product_name', SORT_NATURAL | SORT_FLAG_CASE)->values();
        }

        return response()->json([
            'status' => true,
            'filters' => $validated,
            'rate_basis' => 'Per-unit rate after discount, excluding GST, free quantity counted as units',
            'total_products_purchased' => $totalProducts,
            'total_products' => $products->count(),
            'products' => $products->take(200)->values(),
        ]);
    }

    /**
     * Overview of every supplier: on how many shared products is each one the cheapest,
     * and how much more than the cheapest supplier does it charge on average.
     */
    public function comparisonSummary(Request $request)
    {
        $user = Auth::user();

        if (! $user || ! in_array($user->role, ['admin', 'manager'], true)) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
        ]);

        $branchIds = $this->branchScope($user, $request->input('branch_id'));
        $lines = $this->fetchComparisonLines($user, $branchIds, $validated);
        $all = $this->buildProductGroups($lines);
        $shared = $all->filter(fn ($p) => $p['supplier_count'] >= 2)->values();

        $stats = [];
        foreach ($shared as $group) {
            foreach ($group['supplier_rates'] as $r) {
                $sid = $r['supplier_id'];

                if (! isset($stats[$sid])) {
                    $stats[$sid] = [
                        'supplier_id' => $sid,
                        'supplier_name' => $r['supplier_name'],
                        'credit_days' => $r['credit_days'],
                        'products_compared' => 0,
                        'cheapest_count' => 0,
                        'premium_sum' => 0.0,
                        'premium_n' => 0,
                    ];
                }

                $stats[$sid]['products_compared']++;

                if ($r['is_cheapest']) {
                    $stats[$sid]['cheapest_count']++;
                }

                if ($r['vs_cheapest_pct'] !== null) {
                    $stats[$sid]['premium_sum'] += $r['vs_cheapest_pct'];
                    $stats[$sid]['premium_n']++;
                }
            }
        }

        $suppliers = collect($stats)->map(function ($s) {
            $s['avg_premium_pct'] = $s['premium_n'] > 0 ? round($s['premium_sum'] / $s['premium_n'], 1) : null;
            unset($s['premium_sum'], $s['premium_n']);

            return $s;
        })->sortBy(fn ($s) => $s['avg_premium_pct'] ?? PHP_INT_MAX)->values();

        return response()->json([
            'status' => true,
            'total_products_purchased' => $all->count(),
            'shared_products' => $shared->count(),
            'suppliers' => $suppliers,
        ]);
    }

    /**
     * "Pay Now" from the supplier screen.
     *
     * Body: payments[] = [{method: cash|online|bank, amount, reference?}] (several entries = split payment),
     *       bill_ids[]? (only pay these bills; default = every unpaid bill), payment_date?, remarks?, branch_id?
     *
     * The total is applied to the oldest unpaid bills first and saved as normal purchase_payments rows,
     * so the purchase bill screen, reports and the supplier profile always show the same numbers.
     */
    public function pay(Request $request, $id)
    {
        $user = Auth::user();

        if (! $user || ! in_array($user->role, ['admin', 'manager'], true)) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
        }

        $supplier = Supplier::where('store_id', $user->store_id)->where('id', $id)->first();

        if (! $supplier) {
            return response()->json(['status' => false, 'message' => 'Supplier not found'], 404);
        }

        $validated = $request->validate([
            'payments' => 'required|array|min:1|max:6',
            'payments.*.method' => 'required|string|in:cash,online,bank',
            'payments.*.amount' => 'required|numeric|min:0.01|max:99999999',
            'payments.*.reference' => 'nullable|string|max:50',
            'payment_date' => 'nullable|date|before_or_equal:today',
            'bill_ids' => 'nullable|array',
            'bill_ids.*' => 'integer',
            'remarks' => 'nullable|string|max:255',
        ]);

        // Same reference rules as the purchase bill screen
        foreach ($validated['payments'] as $i => $p) {
            if ($p['method'] === 'cash') {
                continue;
            }

            $ref = trim((string) ($p['reference'] ?? ''));

            if (strlen($ref) < 4) {
                throw ValidationException::withMessages([
                    "payments.$i.reference" => ['Reference / transaction ID is required for online and bank payments (min 4 characters).'],
                ]);
            }

            if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9\/\-_. #]*$/', $ref)) {
                throw ValidationException::withMessages([
                    "payments.$i.reference" => ['Reference can contain only letters, numbers and / - _ . #'],
                ]);
            }
        }

        $branchIds = $this->branchScope($user, $request->input('branch_id'));
        $billIds = array_values(array_unique($validated['bill_ids'] ?? []));
        $paymentDate = $validated['payment_date'] ?? Carbon::today()->toDateString();
        $group = (string) Str::uuid();

        return DB::transaction(function () use ($user, $supplier, $validated, $branchIds, $billIds, $paymentDate, $group) {
            // Lock the bills so two people cannot pay the same bill at the same moment
            $bills = PurchaseBill::where('store_id', $user->store_id)
                ->where('supplier_id', $supplier->id)
                ->when($branchIds !== null, fn ($q) => $q->whereIn('branch_id', $branchIds))
                ->when(! empty($billIds), fn ($q) => $q->whereIn('id', $billIds))
                ->orderBy('bill_date')
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'bill_no', 'bill_date', 'total_amount']);

            if (! empty($billIds) && $bills->count() !== count($billIds)) {
                return response()->json(['status' => false, 'message' => 'Some selected bills were not found for this supplier.'], 422);
            }

            $ids = $bills->pluck('id');

            $paidByBill = $ids->isEmpty() ? collect() : PurchasePayment::whereIn('purchase_bill_id', $ids)
                ->where('status', 'success')
                ->selectRaw('purchase_bill_id, SUM(amount) AS total')
                ->groupBy('purchase_bill_id')
                ->pluck('total', 'purchase_bill_id');

            $returnedByBill = $ids->isEmpty() ? collect() : PurchaseReturn::whereIn('purchase_bill_id', $ids)
                ->where('return_type', 'return')
                ->selectRaw('purchase_bill_id, SUM(total_amount) AS total')
                ->groupBy('purchase_bill_id')
                ->pluck('total', 'purchase_bill_id');

            // Work in paise (integers) so splits never drift by a fraction of a rupee
            $dueByBill = [];
            foreach ($bills as $bill) {
                $due = (int) round(((float) $bill->total_amount - (float) ($returnedByBill[$bill->id] ?? 0) - (float) ($paidByBill[$bill->id] ?? 0)) * 100);
                if ($due > 0) {
                    $dueByBill[$bill->id] = $due;
                }
            }

            $totalDue = array_sum($dueByBill);

            if ($totalDue <= 0) {
                return response()->json(['status' => false, 'message' => 'There is no outstanding amount to pay for this supplier.'], 422);
            }

            $chunks = array_map(fn ($p) => [
                'method' => $p['method'],
                'reference' => trim((string) ($p['reference'] ?? '')) ?: null,
                'left' => (int) round((float) $p['amount'] * 100),
            ], $validated['payments']);

            $totalPay = array_sum(array_column($chunks, 'left'));

            if ($totalPay > $totalDue) {
                return response()->json([
                    'status' => false,
                    'message' => 'Payment of ₹'.number_format($totalPay / 100, 2).' is more than the outstanding amount of ₹'.number_format($totalDue / 100, 2).'.',
                ], 422);
            }

            $remarks = $validated['remarks'] ?? null;
            $applied = [];
            $pointer = 0;

            foreach ($bills as $bill) {
                if ($pointer >= count($chunks)) {
                    break;
                }

                $need = $dueByBill[$bill->id] ?? 0;
                $billApplied = 0;

                while ($need > 0 && $pointer < count($chunks)) {
                    $take = min($need, $chunks[$pointer]['left']);

                    PurchasePayment::create([
                        'purchase_bill_id' => $bill->id,
                        'amount' => $take / 100,
                        'method' => $chunks[$pointer]['method'],
                        'reference' => $chunks[$pointer]['reference'],
                        'payment_date' => $paymentDate,
                        'status' => 'success',
                        'updated_by' => $user->id,
                        'remarks' => $remarks ?: 'Paid from supplier profile',
                        'payment_group' => $group,
                    ]);

                    $chunks[$pointer]['left'] -= $take;
                    $need -= $take;
                    $billApplied += $take;

                    if ($chunks[$pointer]['left'] <= 0) {
                        $pointer++;
                    }
                }

                if ($billApplied > 0) {
                    $bill->update(['received' => $need <= 0]);

                    $applied[] = [
                        'bill_id' => $bill->id,
                        'bill_no' => $bill->bill_no,
                        'applied' => $billApplied / 100,
                        'remaining_due' => $need / 100,
                    ];
                }
            }

            return response()->json([
                'status' => true,
                'message' => 'Payment of ₹'.number_format($totalPay / 100, 2).' recorded successfully.',
                'payment_group' => $group,
                'total_paid' => $totalPay / 100,
                'outstanding_before' => $totalDue / 100,
                'outstanding_after' => ($totalDue - $totalPay) / 100,
                'applied' => $applied,
            ], 201);
        });
    }

    public function store(Request $request)
    {
        try {
            $request->validate([
                'name' => 'required|string|max:255',
                // 'gstin' => 'required|string|max:15',
                // 'contact' => 'required|string|max:20',
                // 'address' => 'required|string',
                'state' => 'required|string|max:20',
                'credit_days' => 'nullable|integer|min:0|max:365',
                'credit_limit' => 'nullable|numeric|min:0',
                'payment_terms' => 'nullable|string|max:255',
            ]);

            $user = Auth::user();

            if (! in_array($user->role, ['admin', 'manager'])) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized',
                ], 403);
            }

            $storeId = Auth::user()->store_id;

            $supplier = Supplier::create([
                'store_id' => $storeId,
                'name' => $request->name,
                'gstin' => $request->gstin,
                'contact' => $request->contact,
                'address' => $request->address,
                'state' => $request->state,
                'credit_days' => $request->credit_days,
                'credit_limit' => $request->credit_limit,
                'payment_terms' => $request->payment_terms,
                'created_by' => Auth::id(),
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Supplier created successfully',
                'supplier' => $supplier,
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'An error occurred while creating the supplier.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $request->validate([
                'name' => 'required|string|max:255',
                // 'gstin' => 'required|string|max:15',
                // 'contact' => 'required|string|max:20',
                // 'address' => 'required|string',
                'state' => 'required|string|max:20',
                'credit_days' => 'nullable|integer|min:0|max:365',
                'credit_limit' => 'nullable|numeric|min:0',
                'payment_terms' => 'nullable|string|max:255',
            ]);

            $user = Auth::user();

            if (! in_array($user->role, ['admin', 'manager'])) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized',
                ], 403);
            }

            $storeId = Auth::user()->store_id;

            $supplier = Supplier::where('store_id', $storeId)->where('id', $id)->first();

            if (! $supplier) {
                return response()->json([
                    'status' => false,
                    'message' => 'Supplier not found',
                ], 404);
            }

            $supplier->update([
                'name' => $request->name,
                'gstin' => $request->gstin,
                'contact' => $request->contact,
                'address' => $request->address,
                'state' => $request->state,
                'credit_days' => $request->credit_days,
                'credit_limit' => $request->credit_limit,
                'payment_terms' => $request->payment_terms,
                'updated_by' => Auth::id(),
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Supplier updated successfully',
                'supplier' => $supplier,
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'An error occurred while updating the supplier.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function destroy($id)
    {
        try {
            $user = Auth::user();

            if (! in_array($user->role, ['admin', 'manager'])) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized',
                ], 403);
            }

            $storeId = Auth::user()->store_id;

            $supplier = Supplier::where('store_id', $storeId)->where('id', $id)->first();

            if (! $supplier) {
                return response()->json([
                    'status' => false,
                    'message' => 'Supplier not found',
                ], 404);
            }
            $hasPurchaseHistory = PurchaseBill::where('store_id', $storeId)
                ->where('supplier_id', $supplier->id)
                ->exists();

            if ($hasPurchaseHistory) {
                return response()->json([
                    'status' => false,
                    'message' => 'Supplier cannot be deleted because purchase history exists.',
                ], 409);
            }
            $supplier->delete();

            return response()->json([
                'status' => true,
                'message' => 'Supplier deleted successfully',
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'An error occurred while deleting the supplier.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /* ───────────── Excel import ───────────── */

    /**
     * Empty Excel template (headings only) so a new user knows the exact columns.
     */
    public function downloadImportTemplate()
    {
        $user = Auth::user();

        if (! $user || ! in_array($user->role, ['admin', 'manager'], true)) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        return Excel::download(
            new SupplierTemplateExport,
            'supplier-import-template.xlsx'
        );
    }

    public function importExcel(Request $request)
    {
        $user = Auth::user();

        if (! $user || ! in_array($user->role, ['admin', 'manager'], true)) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt|max:10240',
        ]);

        set_time_limit(120);

        try {
            $storeId = $user->store_id;

            $sheetRows = Excel::toCollection(
                new SupplierRowsImport,
                $request->file('file')
            )->first() ?? collect();

            // Drop completely empty rows, but remember the real Excel row number
            // (+2 because row 1 is the heading row).
            $items = [];
            foreach ($sheetRows as $index => $row) {
                $raw = $row->toArray();

                if (collect($raw)->every(
                    fn ($value) => $value === null || trim((string) $value) === ''
                )) {
                    continue;
                }

                $items[] = ['row' => $index + 2, 'raw' => $raw];
            }

            if (empty($items)) {
                return response()->json([
                    'status' => false,
                    'message' => 'The file has no supplier rows.',
                ], 422);
            }

            if (! array_key_exists('name', $items[0]['raw'])) {
                return response()->json([
                    'status' => false,
                    'message' => 'Column "name" was not found. Please download the template and keep its headings unchanged.',
                ], 422);
            }

            if (count($items) > self::IMPORT_MAX_ROWS) {
                return response()->json([
                    'status' => false,
                    'message' => 'Too many rows. Please import at most '.self::IMPORT_MAX_ROWS.' suppliers at a time.',
                ], 422);
            }

            // Suppliers already in this store (to detect duplicates).
            $existingGstins = [];
            $existingNames = [];
            foreach (Supplier::where('store_id', $storeId)->get(['name', 'gstin']) as $existing) {
                if (trim((string) $existing->gstin) !== '') {
                    $existingGstins[strtoupper(trim($existing->gstin))] = true;
                }
                $existingNames[mb_strtolower(trim((string) $existing->name))] = true;
            }

            $stateLookup = [];
            foreach (array_unique(array_values(self::GST_STATE_CODES)) as $stateName) {
                $stateLookup[mb_strtolower($stateName)] = $stateName;
            }

            $seenGstins = [];
            $seenNames = [];
            $created = 0;
            $errors = [];

            foreach ($items as $item) {
                $rowNumber = $item['row'];
                $data = $this->normalizeSupplierRow($item['raw']);
                $rowErrors = [];

                if ($data['name'] === '') {
                    $rowErrors[] = 'Name is required.';
                } elseif (mb_strlen($data['name']) > 255) {
                    $rowErrors[] = 'Name cannot exceed 255 characters.';
                }

                $gstinValid = $data['gstin'] !== '' && preg_match(self::GSTIN_REGEX, $data['gstin']) === 1;

                if ($data['gstin'] !== '' && ! $gstinValid) {
                    $rowErrors[] = 'Invalid GSTIN format: '.$data['gstin'];
                }

                if ($data['contact'] !== '' && preg_match('/^[0-9]{10}$/', $data['contact']) !== 1) {
                    $rowErrors[] = 'Contact must be a 10 digit mobile number.';
                }

                if (mb_strlen($data['address']) > 255) {
                    $rowErrors[] = 'Address cannot exceed 255 characters.';
                }

                // Optional payment-term columns: may be left blank and added later by editing the supplier.
                $creditDays = null;
                if ($data['credit_days'] !== '') {
                    $creditDays = $this->parseCreditDays($data['credit_days']);

                    if ($creditDays === null) {
                        $rowErrors[] = 'Credit days must be a whole number from 0 to 365 (or "Immediate"): '.$data['credit_days'];
                    }
                }

                $creditLimit = null;
                if ($data['credit_limit'] !== '') {
                    $creditLimit = $this->parseMoney($data['credit_limit']);

                    if ($creditLimit === null) {
                        $rowErrors[] = 'Credit limit must be a positive number: '.$data['credit_limit'];
                    }
                }

                if (mb_strlen($data['payment_terms']) > 255) {
                    $rowErrors[] = 'Payment terms cannot exceed 255 characters.';
                }

                // State: use the given one, otherwise take it from a valid GSTIN.
                $state = '';
                if ($data['state'] !== '') {
                    $state = $stateLookup[mb_strtolower($data['state'])] ?? '';
                    if ($state === '') {
                        $rowErrors[] = 'Unknown state: '.$data['state'];
                    }
                } elseif ($gstinValid) {
                    $state = self::GST_STATE_CODES[substr($data['gstin'], 0, 2)] ?? '';
                }

                if ($state === '' && $data['state'] === '') {
                    $rowErrors[] = 'State is required (or give a valid GSTIN so the state can be taken from it).';
                }

                // Duplicates: by GSTIN when given, otherwise by name.
                if (empty($rowErrors)) {
                    $nameKey = mb_strtolower($data['name']);

                    if ($data['gstin'] !== '') {
                        if (isset($existingGstins[$data['gstin']])) {
                            $rowErrors[] = 'A supplier with this GSTIN already exists: '.$data['gstin'];
                        } elseif (isset($seenGstins[$data['gstin']])) {
                            $rowErrors[] = 'Duplicate GSTIN in this file: '.$data['gstin'];
                        }
                    } else {
                        if (isset($existingNames[$nameKey])) {
                            $rowErrors[] = 'A supplier with this name already exists: '.$data['name'];
                        } elseif (isset($seenNames[$nameKey])) {
                            $rowErrors[] = 'Duplicate supplier name in this file: '.$data['name'];
                        }
                    }
                }

                if (! empty($rowErrors)) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'name' => $data['name'] !== '' ? $data['name'] : null,
                        'errors' => $rowErrors,
                    ];

                    continue;
                }

                try {
                    Supplier::create([
                        'store_id' => $storeId,
                        'name' => $data['name'],
                        'gstin' => $data['gstin'] !== '' ? $data['gstin'] : null,
                        'contact' => $data['contact'] !== '' ? $data['contact'] : null,
                        'address' => $data['address'] !== '' ? $data['address'] : null,
                        'state' => $state,
                        'credit_days' => $creditDays,
                        'credit_limit' => $creditLimit,
                        'payment_terms' => $data['payment_terms'] !== '' ? $data['payment_terms'] : null,
                        'created_by' => $user->id,
                    ]);

                    if ($data['gstin'] !== '') {
                        $seenGstins[$data['gstin']] = true;
                    }
                    $seenNames[mb_strtolower($data['name'])] = true;

                    $created++;
                } catch (\Throwable $e) {
                    report($e);

                    $errors[] = [
                        'row' => $rowNumber,
                        'name' => $data['name'],
                        'errors' => ['Could not save this supplier. Check its database constraints.'],
                    ];
                }
            }

            return response()->json([
                'status' => true,
                'message' => 'Supplier import completed.',
                'summary' => [
                    'total_rows' => count($items),
                    'created' => $created,
                    'skipped' => count($errors),
                ],
                'errors' => $errors,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'status' => false,
                'message' => 'Excel import failed. Check the file format and server logs.',
            ], 422);
        }
    }

    /**
     * Excel gives numbers as int/float (a mobile number is a float), so every cell
     * is converted to clean text first.
     */
    private function normalizeSupplierRow(array $raw): array
    {
        $contact = preg_replace('/\D+/', '', $this->importText($raw['contact'] ?? null));

        // +91 98765 43210 -> 9876543210, 098765 43210 -> 9876543210
        if (strlen($contact) === 12 && substr($contact, 0, 2) === '91') {
            $contact = substr($contact, 2);
        } elseif (strlen($contact) === 11 && $contact[0] === '0') {
            $contact = substr($contact, 1);
        }

        return [
            'name' => $this->importText($raw['name'] ?? null),
            'gstin' => strtoupper(preg_replace('/\s+/', '', $this->importText($raw['gstin'] ?? null))),
            'contact' => $contact,
            'address' => $this->importText($raw['address'] ?? null),
            'state' => $this->importText($raw['state'] ?? null),
            'credit_days' => $this->importText($raw['credit_days'] ?? null),
            'credit_limit' => $this->importText($raw['credit_limit'] ?? null),
            'payment_terms' => $this->importText($raw['payment_terms'] ?? null),
        ];
    }

    /**
     * Accepts 30, "30", "30 days", "1 month", "2 months", or Immediate / Cash / Advance (= 0).
     * Returns null when the value cannot be understood.
     */
    private function parseCreditDays(string $text): ?int
    {
        $text = mb_strtolower(trim($text));

        if (preg_match('/^(immediate|immediately|cash|advance|cod|nil)$/', $text)) {
            return 0;
        }

        if (preg_match('/^(\d{1,3})\s*(days?|d)?$/', $text, $m)) {
            $days = (int) $m[1];
        } elseif (preg_match('/^(\d{1,2})\s*months?$/', $text, $m)) {
            $days = (int) $m[1] * 30;
        } else {
            return null;
        }

        return $days <= 365 ? $days : null;
    }

    /** "1,00,000", "Rs. 50000", "₹ 25000.50" -> float. Negative or non-numeric values return null. */
    private function parseMoney(string $text): ?float
    {
        if (str_contains($text, '-')) {
            return null;
        }

        $clean = preg_replace('/[^0-9.]/', '', $text);

        return ($clean !== '' && is_numeric($clean)) ? round((float) $clean, 2) : null;
    }

    private function importText($value): string
    {
        if ($value === null) {
            return '';
        }

        // 9876543210.0 -> "9876543210" (no ".0" / scientific notation)
        if (is_float($value) && floor($value) == $value && abs($value) < 1e15) {
            return (string) (int) $value;
        }

        return trim((string) $value);
    }
}