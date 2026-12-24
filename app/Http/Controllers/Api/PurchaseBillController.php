<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ApprovalOtpService;
use App\Models\Branch;
use App\Models\GstRate;
use App\Models\Inventory;
use App\Models\ItcEntry;
use App\Models\Product;
use App\Models\PurchaseBill;
use App\Models\PurchaseLine;
use App\Models\PurchasePayment;
use App\Models\PurchaseReturn;
use App\Models\Store;
use App\Models\Supplier;
use App\Services\FeatureService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PurchaseBillController extends Controller
{
    public function index(Request $request)
    {
        try {
            $user = Auth::user();

            $query = PurchaseBill::with([
                'store',
                'supplier',
                'branch:id,name',
                'supplier:id,name',
                'lines.product:id,name,sku',
                'lines.inventory',
            ]);

            if ($user->role === 'manager') {
                $managerBranchIds = $user->branches()->pluck('branches.id');
                $query->whereIn('branch_id', $managerBranchIds);
            }

            if ($user->role === 'admin') {
                $query->whereHas('branch', function ($q) use ($user) {
                    $q->where('store_id', $user->store_id);
                });
            }

            if ($request->filled('search')) {
                $term = trim($request->query('search'));
                $query->where(function ($q) use ($term) {
                    $q->where('bill_no', 'like', "%{$term}%")
                        ->orWhere('inward_no', 'like', "%{$term}%")
                        ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', "%{$term}%"));
                });
            }

            $query->orderBy('id', 'DESC');

            if ($request->filled('page') || $request->filled('per_page')) {
                $perPage = min(max((int) $request->query('per_page', 25), 1), 100);
                $p = $query->paginate($perPage);

                return response()->json([
                    'status' => true,
                    'data' => $p->items(),
                    'meta' => [
                        'total' => $p->total(),
                        'current_page' => $p->currentPage(),
                        'per_page' => $p->perPage(),
                        'last_page' => $p->lastPage(),
                    ],
                ], 200);
            }

            return response()->json([
                'status' => true,
                'data' => $query->get(),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function show(int $id)
    {
        try {
            $user = Auth::user();

            $bill = PurchaseBill::with([
                'branch:id,name',
                'supplier:id,name',
                'lines.product:id,name,sku',
                'lines.inventory',
                'payments' => fn ($query) => $query->where('status', 'success'),
            ])->find($id);

            if (! $bill) {
                return response()->json([
                    'status' => false,
                    'message' => 'Purchase bill not found',
                ], 404);
            }

            if ($user->role === 'admin' && $bill->store_id != $user->store_id) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized - Admin can only access purchase bills of their own store',
                ], 403);
            }

            if ($user->role === 'manager') {
                if ($bill->store_id != $user->store_id) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Unauthorized - Manager can access only their store purchase bills',
                    ], 403);
                }

                $managerBranchIds = $user->branches()->pluck('branches.id');

                if (! $managerBranchIds->contains($bill->branch_id)) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Unauthorized - Manager can access purchase bills of their assigned branch only',
                    ], 403);
                }
            }

            if (! in_array($user->role, ['admin', 'manager'], true)) {
                return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
            }

            $totalPaid = round((float) PurchasePayment::where('purchase_bill_id', $bill->id)
                ->where('status', 'success')
                ->sum('amount'), 2);
            $totalAmount = round((float) $bill->total_amount, 2);

            $dueAmount = max(0, round($totalAmount - $totalPaid, 2));

            // Payment status
            $status = 'due';

            if ($totalPaid == 0) {
                $status = 'due';
            } elseif ($totalPaid < $totalAmount) {
                $status = 'partial';
            } else {
                $status = 'paid';
            }

            // Set the response values explicitly so reversed ledger rows cannot be counted.
            $bill->setAttribute('paid_amount', $totalPaid);
            $bill->setAttribute('due_amount', $dueAmount);
            $bill->payment_status = $status;

            if ($user->role === 'admin') {
                return response()->json(['status' => true, 'data' => $bill]);
            }

            if ($user->role === 'manager') {
                return response()->json(['status' => true, 'data' => $bill]);
            }

            return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    private function isPharmacyStore($storeId): bool
    {
        return collect(FeatureService::storeFeatures($storeId))->contains('pharmacy');
    }

    /**
     * Number of single units (tablets, capsules...) in one purchased pack.
     * Only products with "allow_loose" enabled are stocked in single units; every other
     * product (grocery etc.) keeps factor 1, so its behaviour is unchanged.
     */
    private function packFactor(Product $product): int
    {
        return ($product->allow_loose && (int) $product->units_per_pack >= 2)
            ? (int) $product->units_per_pack
            : 1;
    }

    public function generateBatchNo(int $productId)
    {
        $date = now()->format('Ymd');

        $lastBatch = Inventory::where('product_id', $productId)
            ->whereDate('created_at', now())
            ->where('batch_no', 'like', "POS-{$productId}-{$date}-%")
            ->orderByDesc('id')
            ->first();

        if ($lastBatch) {
            // Last part, not the last 3 digits: 1000 ke baad number wapas 001 na ho jaye
            $lastNumber = (int) Str::afterLast($lastBatch->batch_no, '-');
            $nextNumber = str_pad($lastNumber + 1, 3, '0', STR_PAD_LEFT);
        } else {
            $nextNumber = '001';
        }

        return "POS-{$productId}-{$date}-{$nextNumber}";
    }

    /**
     * Indian financial year code (Apr-Mar): Nov 2026 => "2627", Feb 2027 => "2627", Apr 2027 => "2728".
     */
    private function financialYearCode(?\Carbon\Carbon $date = null): string
    {
        $date = $date ?? now();
        $startYear = $date->month >= 4 ? $date->year : $date->year - 1;

        return substr((string) $startYear, -2).substr((string) ($startYear + 1), -2);
    }

    protected function generateInwardNumber($branchId)
    {
        $user = Auth::user();
        $storeId = $user->store_id;

        $financialYear = $this->financialYearCode();
        $prefix = "INW/{$storeId}/{$branchId}/{$financialYear}/";

        $lastBill = PurchaseBill::withTrashed()
            ->where('store_id', $storeId)
            ->where('branch_id', $branchId)
            ->where('inward_no', 'like', $prefix.'%')
            ->orderByDesc('inward_sequence')
            ->lockForUpdate()
            ->first();

        $sequence = $lastBill && $lastBill->inward_sequence
            ? (int) $lastBill->inward_sequence + 1
            : 1;

        return [
            'inward_no' => $prefix.str_pad($sequence, 4, '0', STR_PAD_LEFT),
            'inward_sequence' => $sequence,
        ];
    }

    private function syncProductStock(array $productIds, bool $updateCost = true): void
    {
        foreach (array_unique($productIds) as $pid) {
            $product = Product::find($pid);
            if (! $product) {
                continue;
            }

            $remaining = (float) Inventory::where('product_id', $pid)
                ->sum(DB::raw('qty - sold_qty - COALESCE(expired_qty, 0)'));

            $product->stock = $remaining;

            if ($updateCost) {
                $paidQty = (float) Inventory::where('product_id', $pid)->where('free', 0)->sum('qty');
                $totalValue = (float) Inventory::where('product_id', $pid)
                    ->where('free', 0)
                    ->sum(DB::raw('qty * rate'));

                if ($paidQty > 0) {
                    // inventory rate is per single unit for loose products; products.cost_price stays per pack
                    $product->cost_price = round(($totalValue / $paidQty) * $this->packFactor($product), 2);
                }
            }

            $product->save();
        }
    }

    private function assertInventoryRemovable(PurchaseBill $bill, $inventories): void
    {
        foreach ($inventories as $inv) {
            $name = DB::table('products')->where('id', $inv->product_id)->value('name') ?? "Product #{$inv->product_id}";

            $used = (float) $inv->sold_qty + (float) ($inv->expired_qty ?? 0);
            if ($used > 0) {
                throw new \DomainException(
                    "Cannot delete: {$used} unit(s) of {$name} (batch {$inv->batch_no}) are already sold/written off. Use a purchase return instead."
                );
            }

            $expected = (float) $bill->lines
                ->filter(fn ($l) => (int) $l->product_id === (int) $inv->product_id
                    && strtoupper((string) $l->batch_no) === strtoupper((string) $inv->batch_no))
                ->sum(fn ($l) => $inv->free ? (float) $l->free_qty : (float) $l->qty)
                * max(1, (int) $inv->units_per_pack);

            if (abs((float) $inv->qty - $expected) > 0.0001) {
                throw new \DomainException(
                    "Cannot delete: batch {$inv->batch_no} of {$name} was merged with another purchase. Use a purchase return instead."
                );
            }
        }
    }

    private function lineMessages(): array
    {
        return [
            'lines.*.batch_no.required' => 'Line :position: Batch number is required.',
            'lines.*.batch_no.max' => 'Line :position: Batch number can be at most 50 characters.',
            'lines.*.expiry_date.required' => 'Line :position: Expiry date is required.',
            'lines.*.expiry_date.date' => 'Line :position: Expiry date is not valid.',
            'lines.*.expiry_date.after' => 'Line :position: Expiry date must be a future date. Expired medicines cannot be purchased.',
        ];
    }

    public function store(Request $request)
    {
        $isPharmacy = $this->isPharmacyStore(Auth::user()->store_id);

        $validated = $request->validate([
            'branch_id' => 'required|integer',
            'supplier_id' => 'required|integer',
            'bill_no' => [
                'required',
                'string',
                \Illuminate\Validation\Rule::unique('purchase_bills')->where(
                    fn ($q) => $q->where('supplier_id', $request->supplier_id)
                ),
            ],
            'bill_date' => 'required|date',
            'is_lost' => 'sometimes|in:0,1',

            // New Global Fields
            'tax_type' => 'required|string|in:inclusive,exclusive',
            'settlement_amount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:1000',

            'lines' => 'required|array|min:1',
            'lines.*.product_id' => 'required|integer',
            'lines.*.qty' => 'required|numeric|min:0.0001',
            'lines.*.free_qty' => 'nullable|numeric|min:0',
            'lines.*.purchase_rate' => 'required|numeric|min:0',
            'lines.*.mrp' => 'required|numeric|min:0',
            'lines.*.selling_price' => 'required|numeric|min:0',
            'lines.*.gst_rate_id' => 'required|integer',
            'lines.*.batch_no' => $isPharmacy ? 'required|string|max:50' : 'nullable|string',
            'lines.*.expiry_date' => $isPharmacy ? 'required|date|after:today' : 'nullable|date',
            'lines.*.discount' => 'nullable|numeric|min:0',
            'lines.*.discount_type' => 'nullable|string|in:percent,fixed',
            'lines.*.hsn_code' => 'nullable|string',
            'lines.*.is_opening' => 'sometimes|in:0,1',

            'payments' => 'nullable|array',
            'payments.*.amount' => 'required_with:payments|numeric|min:0.01',
            'payments.*.method' => 'required_with:payments|string|in:cash,online,bank',
            'payments.*.reference' => 'nullable|string|max:255',
            'payments.*.payment_date' => 'nullable|date',
        ], $this->lineMessages());

        try {
            DB::beginTransaction();

            $user = Auth::user();
            $storeId = $user->store_id;
            $branchId = (int) $request->branch_id;
            // Supplier row lock: ek hi supplier ke bill ek-ek karke save hote hain
            $supplier = Supplier::where('store_id', $storeId)->lockForUpdate()->find($validated['supplier_id']);
            $branch = Branch::where('store_id', $storeId)->find($validated['branch_id']);

            if (! $supplier || ! $branch) {
                DB::rollBack();

                return response()->json([
                    'status' => false,
                    'message' => 'Invalid supplier or branch for this store.',
                ], 422);
            }

            // Double click se do request ek saath aayein to upar wala unique check dono ko pass kar deta hai
            // (dono ke waqt bill abhi bana nahi tha). Lock ke baad dobara dekho: doosri request yahan rukegi.
            // withTrashed: upar wala Rule::unique bhi deleted bills ginta hai.
            $alreadySaved = PurchaseBill::withTrashed()
                ->where('supplier_id', $supplier->id)
                ->where('bill_no', $validated['bill_no'])
                ->exists();

            if ($alreadySaved) {
                DB::rollBack();

                return response()->json([
                    'status' => false,
                    'message' => 'This bill number is already saved for this supplier.',
                    'errors' => ['bill_no' => ['This bill number is already saved for this supplier.']],
                ], 422);
            }

            if ($user->role === 'manager') {
                $allowedBranchIds = $user->branches()->pluck('branches.id')->toArray();
                if (! in_array((int) $validated['branch_id'], $allowedBranchIds, true)) {
                    DB::rollBack();

                    return response()->json([
                        'status' => false,
                        'message' => 'Unauthorized - You are not assigned to this branch.',
                    ], 403);
                }
            }

            // Generate Inward Details
            $inwardData = $this->generateInwardNumber($validated['branch_id']);

            $originState = ($user->role === 'admin')
                ? Store::findOrFail($storeId)->state
                : $branch->state;
            $isIntra = ($originState === $supplier->state);

            $taxType = $validated['tax_type']; // 'inclusive' or 'exclusive'

            // Initial Bill Creation with New Fields Included
            $bill = PurchaseBill::create([
                'store_id' => $storeId,
                'branch_id' => $validated['branch_id'],
                'supplier_id' => $validated['supplier_id'],
                'inward_no' => $inwardData['inward_no'],
                'inward_sequence' => $inwardData['inward_sequence'],
                'bill_no' => $validated['bill_no'],
                'bill_date' => $validated['bill_date'],
                'is_lost' => $validated['is_lost'] ?? 0,
                'tax_type' => $taxType,
                'settlement_amount' => $validated['settlement_amount'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'created_by' => $user->id,
            ]);

            $totals = ['taxable' => 0, 'cgst' => 0, 'sgst' => 0, 'igst' => 0];

            foreach ($validated['lines'] as $lineData) {
                $product = Product::where('store_id', $storeId)->find($lineData['product_id']);
                $gst = GstRate::where('store_id', $storeId)->find($lineData['gst_rate_id']);

                if (! $product || ! $gst) {
                    DB::rollBack();

                    return response()->json([
                        'status' => false,
                        'message' => 'Invalid product or GST rate for this store.',
                    ], 422);
                }

                $qty = (float) $lineData['qty'];
                $freeQty = (float) ($lineData['free_qty'] ?? 0);
                $enteredPurchaseRate = (float) $lineData['purchase_rate'];
                $mrp = (float) $lineData['mrp'];
                $sellingPrice = (float) $lineData['selling_price'];
                if ($product->sale_type === 'weight' && $product->price_per_kg) {
                    $sellingPrice = (float) $product->price_per_kg;
                }
                $taxRate = (float) $gst->rate;

                if ($isPharmacy && $sellingPrice > $mrp) {
                    DB::rollBack();

                    return response()->json([
                        'status' => false,
                        'message' => "Selling price cannot be more than MRP: {$product->name}",
                    ], 422);
                }

                $discount = isset($lineData['discount']) ? (float) $lineData['discount'] : 0.0;
                $discountType = $lineData['discount_type'] ?? null;

                // Tax Handling Core Logic
                if ($taxType === 'inclusive') {
                    $calculatedBaseRate = $enteredPurchaseRate / (1 + ($taxRate / 100));

                    $grossValue = round($qty * $calculatedBaseRate, 2);
                    $discountAmount = ($discountType === 'percent')
                        ? round($grossValue * ($discount / 100), 2)
                        : round($discount, 2);

                    $taxable = max(0, round($grossValue - $discountAmount, 2));

                    // Calculate taxes straight out of the computed taxable base
                    $cgst = $isIntra ? round(($taxable * ($taxRate / 2)) / 100, 2) : 0;
                    $sgst = $isIntra ? round(($taxable * ($taxRate / 2)) / 100, 2) : 0;
                    $igst = ! $isIntra ? round(($taxable * $taxRate) / 100, 2) : 0;

                    // Inventory value should represent the net raw cost before tax
                    $inventoryCostPrice = round($calculatedBaseRate, 4);
                } else {
                    // Standard Tax Exclusive Logic
                    $grossValue = round($qty * $enteredPurchaseRate, 2);
                    $discountAmount = ($discountType === 'percent')
                        ? round($grossValue * ($discount / 100), 2)
                        : round($discount, 2);

                    $taxable = max(0, round($grossValue - $discountAmount, 2));

                    $cgst = $isIntra ? round(($taxable * ($taxRate / 2)) / 100, 2) : 0;
                    $sgst = $isIntra ? round(($taxable * ($taxRate / 2)) / 100, 2) : 0;
                    $igst = ! $isIntra ? round(($taxable * $taxRate) / 100, 2) : 0;

                    $inventoryCostPrice = $enteredPurchaseRate;
                }

                // Purchase lines stay in packs. Stock of loose-enabled products is kept in single units.
                $factor = $this->packFactor($product);
                $unitQty = $qty * $factor;
                $unitFreeQty = $freeQty * $factor;
                $unitCost = round($inventoryCostPrice / $factor, 6);
                $unitMrp = round($mrp / $factor, 6);
                $unitSellingPrice = round($sellingPrice / $factor, 6);

                $rawBatch = isset($lineData['batch_no']) ? trim($lineData['batch_no']) : '';
                if ($isPharmacy) {
                    $rawBatch = strtoupper($rawBatch);
                }
                $hasBatch = $rawBatch !== '';
                $batchNo = $hasBatch ? $rawBatch : $this->generateBatchNo($product->id);

                // Purchase Line Item Insertion
                $purchaseLine = PurchaseLine::create([
                    'purchase_bill_id' => $bill->id,
                    'product_id' => $product->id,
                    'qty' => $qty,
                    'free_qty' => $freeQty,
                    'purchase_rate' => $enteredPurchaseRate,
                    'mrp' => $mrp,
                    'selling_price' => $sellingPrice,
                    'taxable_value' => $taxable,
                    'cgst' => $cgst,
                    'sgst' => $sgst,
                    'igst' => $igst,
                    'gst_rate_id' => $lineData['gst_rate_id'],
                    'discount_type' => $discountType,
                    'discount' => $discount,
                    'hsn_code' => $lineData['hsn_code'] ?? $product->hsn_code,
                    'batch_no' => $batchNo,
                    'expiry_date' => $lineData['expiry_date'] ?? null,
                    'is_opening' => (int) ($lineData['is_opening'] ?? 0),
                ]);

                // Setup or link Barcodes safely
                $existingBatch = Inventory::where('product_id', $product->id)
                    ->where('branch_id', $branchId)
                    ->where('selling_price', $unitSellingPrice)
                    ->where('mrp', $unitMrp)
                    ->where('batch_no', $batchNo)
                    ->where('cost_price', $unitCost)
                    ->where('units_per_pack', $factor)
                    ->where('free', 0)
                    ->when($isPharmacy, fn ($q) => $q->whereDate('expiry_date', $purchaseLine['expiry_date']))
                    ->first();

                if ($existingBatch) {
                    $existingBatch->increment('qty', $unitQty);
                    $existingBatch->amount = $existingBatch->qty * $existingBatch->cost_price;
                    // Re-point this batch at the current line so future edits can find it again
                    $existingBatch->purchase_line_id = $purchaseLine->id;
                    $existingBatch->save();
                    $batchBarcode = $existingBatch->batch_barcode;
                } else {
                    $batchBarcode = $product->barcode;
                    if (Inventory::where('batch_barcode', $batchBarcode)->exists()) {
                        $batchBarcode = $product->barcode.'-'.strtoupper(Str::random(4));
                    }

                    Inventory::create([
                        'product_id' => $product->id,
                        'branch_id' => $branchId,
                        'purchase_bill_id' => $bill->id,
                        'purchase_line_id' => $purchaseLine->id,
                        'batch_barcode' => $batchBarcode,
                        'batch_no' => $batchNo,
                        'mrp' => $unitMrp,
                        'selling_price' => $unitSellingPrice,
                        'cost_price' => $unitCost,
                        'units_per_pack' => $factor,
                        'qty' => $unitQty,
                        'sold_qty' => 0,
                        'free' => 0,
                        'rate' => $unitCost,
                        'amount' => $taxable,
                        'expiry_date' => $lineData['expiry_date'] ?? null,
                        'is_opening' => (int) ($lineData['is_opening'] ?? 0),
                    ]);
                }

                // Repopulate Free Promotional Stock Inventory
                if ($freeQty > 0) {
                    $existingFreeBatch = Inventory::where('product_id', $product->id)
                        ->where('branch_id', $branchId)
                        ->where('batch_no', $batchNo)
                        ->where('mrp', $unitMrp)
                        ->where('selling_price', $unitSellingPrice)
                        ->where('cost_price', 0)
                        ->where('units_per_pack', $factor)
                        ->where('free', 1)
                        ->first();

                    if ($existingFreeBatch) {
                        $existingFreeBatch->increment('qty', $unitFreeQty);
                        $existingFreeBatch->purchase_line_id = $purchaseLine->id;
                        $existingFreeBatch->save();
                    } else {
                        Inventory::create([
                            'product_id' => $product->id,
                            'branch_id' => $branchId,
                            'purchase_bill_id' => $bill->id,
                            'purchase_line_id' => $purchaseLine->id,
                            'batch_barcode' => $batchBarcode,
                            'batch_no' => $batchNo,
                            'mrp' => $unitMrp,
                            'selling_price' => $unitSellingPrice,
                            'cost_price' => 0,
                            'units_per_pack' => $factor,
                            'qty' => $unitFreeQty,
                            'sold_qty' => 0,
                            'free' => 1,
                            'rate' => 0,
                            'amount' => 0,
                            'expiry_date' => $lineData['expiry_date'] ?? null,
                            'is_opening' => (int) ($lineData['is_opening'] ?? 0),
                        ]);
                    }
                }

                // ITC Record keeping
                ItcEntry::create([
                    'purchase_bill_id' => $bill->id,
                    'purchase_line_id' => $purchaseLine->id,
                    'product_id' => $product->id,
                    'cgst' => $cgst,
                    'sgst' => $sgst,
                    'igst' => $igst,
                    'total_itc' => round($cgst + $sgst + $igst, 2),
                    'created_by' => $user->id,
                ]);

                $totals['taxable'] += $taxable;
                $totals['cgst'] += $cgst;
                $totals['sgst'] += $sgst;
                $totals['igst'] += $igst;
            }

            $totalPaid = 0;

            if (! empty($validated['payments'])) {
                foreach ($validated['payments'] as $payment) {

                    $amount = (float) $payment['amount'];

                    PurchasePayment::create([
                        'purchase_bill_id' => $bill->id,
                        'amount' => $amount,
                        'method' => $payment['method'],
                        'reference' => $payment['reference'] ?? null,
                        'payment_date' => $payment['payment_date'] ?? now(),
                    ]);

                    $totalPaid += $amount;
                }
            }

            $totalTax = $totals['cgst'] + $totals['sgst'] + $totals['igst'];
            $calculatedGrandTotal = round($totals['taxable'] + $totalTax, 2);
            $dueAmount = max(0, $calculatedGrandTotal - $totalPaid);

            // Final Bill Summary Update
            $bill->update([
                'taxable_value' => $totals['taxable'],
                'cgst_amount' => $totals['cgst'],
                'sgst_amount' => $totals['sgst'],
                'igst_amount' => $totals['igst'],
                'total_tax' => $totalTax,
                'total_amount' => $calculatedGrandTotal,
                'received' => $dueAmount == 0, // fully paid or not
            ]);

            DB::commit();

            return response()->json(['status' => true, 'message' => 'Success', 'bill' => $bill], 201);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json(['status' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function update(Request $request, int $id)
    {
        // Admin aur manager dono bill edit kar sakte hain. Manager ke liye admin ke number par OTP lagta hai.
        $user = Auth::user();

        if (! in_array($user?->role, ['admin', 'manager'], true)) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        $isPharmacy = $this->isPharmacyStore($user->store_id);

        $request->validate([
            'supplier_id' => 'required|integer',
            'bill_no' => 'sometimes|string',
            'bill_date' => 'required|date',
            'tax_type' => 'required|in:inclusive,exclusive',
            'settlement_amount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'is_lost' => 'sometimes|in:0,1',
            'lines' => 'required|array|min:1',
            'lines.*.product_id' => 'required|integer',
            'lines.*.qty' => 'required|numeric|min:0.0001',
            'lines.*.free_qty' => 'nullable|numeric|min:0',
            'lines.*.purchase_rate' => 'required|numeric|min:0',
            'lines.*.mrp' => 'required|numeric|min:0',
            'lines.*.selling_price' => 'required|numeric|min:0',
            'lines.*.gst_rate_id' => 'required|integer',
            'lines.*.batch_no' => $isPharmacy ? 'required|string|max:50' : 'nullable|string',
            'lines.*.expiry_date' => $isPharmacy ? 'required|date' : 'nullable|date',
            'lines.*.discount' => 'nullable|numeric|min:0',
            'lines.*.discount_type' => 'nullable|in:percent,fixed',
            'lines.*.hsn_code' => 'nullable|string',
            'lines.*.is_opening' => 'sometimes|in:0,1',
            'payments' => 'sometimes|nullable|array',
            'payments.*.id' => [
                'nullable',
                'integer',
                \Illuminate\Validation\Rule::exists('purchase_payments', 'id')
                    ->where(fn ($query) => $query->where('purchase_bill_id', $id)),
            ],
            'payments.*.amount' => 'required_with:payments|numeric|min:0.01',
            'payments.*.method' => 'required_with:payments|string|in:cash,online,bank',
            'payments.*.reference' => 'nullable|string|max:255',
            'payments.*.payment_date' => 'nullable|date',
        ], $this->lineMessages());

        // OTP bhejne se pehle store / branch check, taaki manager dusre store ke bill par OTP trigger na kar sake.
        $billForAuth = PurchaseBill::findOrFail($id);

        if ($billForAuth->store_id != $user->store_id) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized - You can update purchase bills of your own store only',
            ], 403);
        }

        if ($user->role === 'manager' && ! $user->branches()->whereKey($billForAuth->branch_id)->exists()) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized - Manager can update purchase bills of their assigned branch only',
            ], 403);
        }

        // Manager: update se pehle admin ke number par OTP jata hai.
        $otpService = app(ApprovalOtpService::class);
        $gate = $otpService->gate($user, 'purchase_bill_update', $id, $request->input('otp'));

        if (! $gate['pass']) {
            return response()->json($gate['body'], $gate['status']);
        }

        DB::beginTransaction();

        try {
            $otpService->consume($gate['row']);
            $bill = PurchaseBill::with('lines.inventory')->findOrFail($id);

            if (PurchaseReturn::where('purchase_bill_id', $bill->id)->exists()) {
                throw new \DomainException('This purchase bill has a supplier return, so it can no longer be edited or deleted.');
            }

            $branchId = $bill->branch_id;
            $supplier = Supplier::where('store_id', $user->store_id)->find($request->supplier_id);
            $branch = Branch::where('store_id', $user->store_id)->find($branchId);

            if (! $supplier || ! $branch) {
                DB::rollBack();

                return response()->json([
                    'status' => false,
                    'message' => 'Invalid supplier or branch for this store.',
                ], 422);
            }
            $originState = $user->role === 'admin'
                ? Store::findOrFail($user->store_id)->state
                : $branch->state;
            $isIntra = $originState === $supplier->state;

            $oldInventory = Inventory::where('purchase_bill_id', $bill->id)
                ->get();

            $oldInventoryIds = $oldInventory->pluck('id')->toArray();

            PurchaseLine::where('purchase_bill_id', $bill->id)->delete();

            ItcEntry::where('purchase_bill_id', $bill->id)->delete();

            $bill->update([
                'supplier_id' => $request->supplier_id,
                'bill_no' => $request->bill_no ?? $bill->bill_no,
                'bill_date' => $request->bill_date,
                'tax_type' => $request->tax_type,
                'settlement_amount' => $request->settlement_amount,
                'notes' => $request->notes,
                'is_lost' => $request->is_lost ?? 0,
                'updated_by' => $user->id,
            ]);

            $totalTaxable = $totalCgst = $totalSgst = $totalIgst = 0;
            $processedProducts = [];
            $keptInventoryIds = [];

            foreach ($request->lines as $line) {
                $product = Product::where('store_id', $user->store_id)->find($line['product_id']);

                if (! $product) {
                    DB::rollBack();

                    return response()->json([
                        'status' => false,
                        'message' => 'Invalid product for this store.',
                    ], 422);
                }

                $qty = (float) $line['qty'];
                $freeQty = (float) ($line['free_qty'] ?? 0);
                $enteredRate = (float) $line['purchase_rate']; // The rate printed on invoice paper
                $mrp = (float) $line['mrp'];
                $sellingPrice = (float) $line['selling_price'];
                $gstRateId = $line['gst_rate_id'];

                if ($isPharmacy && $sellingPrice > $mrp) {
                    DB::rollBack();

                    return response()->json([
                        'status' => false,
                        'message' => "Selling price cannot be more than MRP: {$product->name}",
                    ], 422);
                }

                $gstRate = optional(GstRate::where('store_id', $user->store_id)->find($gstRateId))->rate ?? 0;
                $discountType = $line['discount_type'] ?? null;
                $discount = (float) ($line['discount'] ?? 0);

                // Calculate Base Value, Deductibles & Taxes based on Billing Mode
                if ($request->tax_type === 'inclusive') {
                    // De-escalate tax rate component back to clean item net-rate
                    $cleanRateWithoutTax = $enteredRate / (1 + ($gstRate / 100));

                    $gross = round($qty * $cleanRateWithoutTax, 2);
                    $discountAmount = $discountType === 'percent'
                        ? round($gross * $discount / 100, 2)
                        : round($discount, 2);

                    $taxable = round(max(0, $gross - $discountAmount), 2);
                    $totalTaxValue = round(($taxable * $gstRate) / 100, 2);

                    $inventoryCostRate = round($cleanRateWithoutTax, 4);
                } else {
                    // Traditional exclusive transaction calculation pipeline
                    $gross = $qty * $enteredRate;
                    $discountAmount = $discountType === 'percent'
                        ? round($gross * $discount / 100, 2)
                        : round($discount, 2);

                    $taxable = round(max(0, $gross - $discountAmount), 2);
                    $totalTaxValue = round(($taxable * $gstRate) / 100, 2);

                    $inventoryCostRate = $enteredRate;
                }

                if ($isIntra) {
                    $cgst = round($totalTaxValue / 2, 2);
                    $sgst = round($totalTaxValue / 2, 2);
                    $igst = 0;
                } else {
                    $cgst = 0;
                    $sgst = 0;
                    $igst = $totalTaxValue;
                }

                $totalGst = $cgst + $sgst + $igst;

                // Purchase lines stay in packs. Stock of loose-enabled products is kept in single units.
                $factor = $this->packFactor($product);
                $unitQty = $qty * $factor;
                $unitFreeQty = $freeQty * $factor;
                $unitCost = round($inventoryCostRate / $factor, 6);
                $unitMrp = round($mrp / $factor, 6);
                $unitSellingPrice = round($sellingPrice / $factor, 6);

                // Manage batches
                $rawBatch = isset($line['batch_no']) ? trim($line['batch_no']) : '';
                if ($isPharmacy) {
                    $rawBatch = strtoupper($rawBatch);
                }
                $hasBatch = $rawBatch !== '';
                $batchNo = $hasBatch ? $rawBatch : $this->generateBatchNo($product->id);

                // Recreate Purchase Line entry
                $purchaseLine = PurchaseLine::create([
                    'purchase_bill_id' => $bill->id,
                    'product_id' => $product->id,
                    'gst_rate_id' => $gstRateId,
                    'hsn_code' => $line['hsn_code'] ?? $product->hsn_code,
                    'taxable_value' => $taxable,
                    'qty' => $qty,
                    'free_qty' => $freeQty,
                    'purchase_rate' => $enteredRate, // Keep original input reference
                    'mrp' => $mrp,
                    'selling_price' => $sellingPrice,
                    'discount_type' => $discountType,
                    'discount' => $discount,
                    'amount' => $taxable,
                    'cgst' => $cgst,
                    'sgst' => $sgst,
                    'igst' => $igst,
                    'total_gst' => $totalGst,
                    'batch_no' => $batchNo,
                    'expiry_date' => $line['expiry_date'] ?? null,
                    'is_opening' => (int) ($line['is_opening'] ?? 0),
                ]);

                // Setup or link Barcodes safely
                $batchBarcode = $product->barcode;
                if (Inventory::where('batch_barcode', $batchBarcode)->exists()) {
                    $batchBarcode = $product->barcode.'-'.strtoupper(Str::random(4));
                }

                $existingInventory = Inventory::where('purchase_bill_id', $bill->id)
                    ->where('product_id', $product->id)
                    ->where('branch_id', $branchId)
                    ->where('batch_no', $batchNo)
                    ->where('free', 0)
                    ->whereIn('id', $oldInventoryIds)
                    ->orderBy('id')
                    ->first();

                if ($existingInventory) {

                    if ((int) $existingInventory->units_per_pack !== $factor) {
                        throw new \Exception(
                            "Pack size of {$product->name} changed after this bill was created, so this bill cannot be edited."
                        );
                    }

                    $minimumQty = (float) $existingInventory->sold_qty
                        + (float) ($existingInventory->expired_qty ?? 0);

                    if ($unitQty < $minimumQty) {
                        throw new \Exception(
                            "Purchase quantity cannot be less than sold/expired quantity for {$product->name}"
                        );
                    }

                    // Update same inventory row with edited purchase details
                    $existingInventory->qty = $unitQty;
                    $existingInventory->purchase_line_id = $purchaseLine->id;
                    $existingInventory->mrp = $unitMrp;
                    $existingInventory->selling_price = $unitSellingPrice;
                    $existingInventory->cost_price = $unitCost;
                    $existingInventory->rate = $unitCost;
                    $existingInventory->amount = $unitQty * $unitCost;
                    $existingInventory->expiry_date = $line['expiry_date'] ?? null;
                    $existingInventory->is_opening = (int) ($line['is_opening'] ?? 0);
                    $existingInventory->save();
                    $keptInventoryIds[] = $existingInventory->id;

                } else {
                    $batchBarcode = $product->barcode;

                    if (Inventory::where('batch_barcode', $batchBarcode)->exists()) {
                        $batchBarcode = $product->barcode.'-'.strtoupper(Str::random(4));
                    }
                    $expiryDate = $line['expiry_date'] ?? null;

                    Inventory::create([
                        'product_id' => $product->id,
                        'branch_id' => $branchId,
                        'purchase_bill_id' => $bill->id,
                        'purchase_line_id' => $purchaseLine->id,
                        'batch_barcode' => $batchBarcode,
                        'batch_no' => $batchNo,
                        'mrp' => $unitMrp,
                        'selling_price' => $unitSellingPrice,
                        'cost_price' => $unitCost,
                        'units_per_pack' => $factor,
                        'qty' => $unitQty,
                        'sold_qty' => 0,
                        'expired_qty' => 0,
                        'free' => 0,
                        'rate' => $unitCost,
                        'amount' => $unitQty * $unitCost,
                        'expiry_date' => $expiryDate,
                        'is_opening' => (int) ($line['is_opening'] ?? 0),
                    ]);
                }

                if ($freeQty > 0) {
                    $existingFreeInventory = Inventory::where('purchase_bill_id', $bill->id)
                        ->where('product_id', $product->id)
                        ->where('branch_id', $branchId)
                        ->where('batch_no', $batchNo)
                        ->where('free', 1)
                        ->whereIn('id', $oldInventoryIds)
                        ->first();

                    if ($existingFreeInventory) {

                        if ((int) $existingFreeInventory->units_per_pack !== $factor) {
                            throw new \Exception(
                                "Pack size of {$product->name} changed after this bill was created, so this bill cannot be edited."
                            );
                        }

                        $minimumQty = (float) $existingFreeInventory->sold_qty
                            + (float) ($existingFreeInventory->expired_qty ?? 0);

                        if ($unitFreeQty < $minimumQty) {
                            throw new \Exception(
                                "Free stock cannot be less than sold/expired quantity for {$product->name}"
                            );
                        }

                        $existingFreeInventory->qty = $unitFreeQty;
                        $existingFreeInventory->purchase_line_id = $purchaseLine->id;
                        $existingFreeInventory->mrp = $unitMrp;
                        $existingFreeInventory->selling_price = $unitSellingPrice;
                        $existingFreeInventory->expiry_date = $line['expiry_date'] ?? null;
                        $existingFreeInventory->save();
                        $keptInventoryIds[] = $existingFreeInventory->id;
                    } else {
                        Inventory::create([
                            'product_id' => $product->id,
                            'branch_id' => $branchId,
                            'purchase_bill_id' => $bill->id,
                            'purchase_line_id' => $purchaseLine->id,
                            'batch_barcode' => $batchBarcode,
                            'batch_no' => $batchNo,
                            'mrp' => $unitMrp,
                            'selling_price' => $unitSellingPrice,
                            'cost_price' => 0,
                            'units_per_pack' => $factor,
                            'qty' => $unitFreeQty,
                            'sold_qty' => 0,
                            'free' => 1,
                            'rate' => 0,
                            'amount' => 0,
                            'expiry_date' => $line['expiry_date'] ?? null,
                            'is_opening' => (int) ($line['is_opening'] ?? 0),
                        ]);
                    }
                }

                // Document modern ITC Records
                ItcEntry::create([
                    'purchase_bill_id' => $bill->id,
                    'purchase_line_id' => $purchaseLine->id,
                    'product_id' => $product->id,
                    'gst_rate_id' => $gstRateId,
                    'cgst' => $cgst,
                    'sgst' => $sgst,
                    'igst' => $igst,
                    'total_itc' => $totalGst,
                    'created_by' => $user->id,
                ]);

                $totalTaxable += $taxable;
                $totalCgst += $cgst;
                $totalSgst += $sgst;
                $totalIgst += $igst;

                $processedProducts[] = $product->id;
            }

            $staleIds = array_values(array_diff($oldInventoryIds, $keptInventoryIds));

            if (! empty($staleIds)) {
                $staleRows = Inventory::whereIn('id', $staleIds)
                    ->lockForUpdate()
                    ->get();

                foreach ($staleRows as $stale) {
                    $used = (float) $stale->sold_qty
                        + (float) ($stale->expired_qty ?? 0);

                    // Sold / written-off inventory must be preserved.
                    // Do not fail the entire bill update just because a row
                    // was not matched during reconciliation.
                    if ($used > 0) {
                        $processedProducts[] = $stale->product_id;

                        continue;
                    }

                    $processedProducts[] = $stale->product_id;
                    $stale->delete();
                }
            }

            if ($request->has('payments')) {
                PurchasePayment::where('purchase_bill_id', $bill->id)
                    ->where('status', 'success')
                    ->update([
                        'status' => 'reversed',
                        'updated_by' => $user->id,
                        'remarks' => 'Reversed during purchase bill payment update',
                    ]);

                foreach ($request->payments ?? [] as $payment) {
                    $amount = round((float) $payment['amount'], 2);

                    PurchasePayment::create([
                        'purchase_bill_id' => $bill->id,
                        'amount' => $amount,
                        'method' => $payment['method'],
                        'reference' => $payment['reference'] ?? null,
                        'payment_date' => $payment['payment_date'] ?? now(),
                        'status' => 'success',
                        'updated_by' => $user->id,
                        'remarks' => 'Created during purchase bill payment update',
                    ]);
                }
            }

            $totalPaid = (float) PurchasePayment::where('purchase_bill_id', $bill->id)
                ->where('status', 'success')
                ->sum('amount');

            $totalTax = $totalCgst + $totalSgst + $totalIgst;
            $calculatedGrandTotal = round($totalTaxable + $totalTax, 2);
            $dueAmount = max(0, round($calculatedGrandTotal - $totalPaid, 2));

            if ($totalPaid > $calculatedGrandTotal) {
                throw new \Exception('Payment exceeds bill amount');
            }

            $bill->update([
                'taxable_value' => $totalTaxable,
                'cgst_amount' => $totalCgst,
                'sgst_amount' => $totalSgst,
                'igst_amount' => $totalIgst,
                'total_tax' => $totalTax,
                'total_amount' => $calculatedGrandTotal,
                'received' => $dueAmount == 0,
            ]);

            $this->syncProductStock($processedProducts);

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Purchase bill updated successfully',
                'data' => $bill->load(['lines.product']),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'status' => false,
                'message' => 'Error updating purchase bill',
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
            ], 500);
        }
    }

    public function destroy(int $id)
    {
        DB::beginTransaction();

        try {
            $user = Auth::user();
            $bill = PurchaseBill::with('lines')->findOrFail($id);

            if (PurchaseReturn::where('purchase_bill_id', $bill->id)->exists()) {
                throw new \DomainException('This purchase bill has a supplier return, so it can no longer be edited or deleted.');
            }

            if (! in_array($user->role, ['admin', 'manager'], true) || $bill->store_id != $user->store_id) {
                DB::rollBack();

                return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
            }

            if ($user->role === 'manager' && ! $user->branches()->whereKey($bill->branch_id)->exists()) {
                DB::rollBack();

                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized - Manager can delete purchase bills of their assigned branch only',
                ], 403);
            }

            $processedProducts = $bill->lines->pluck('product_id')->unique()->toArray();

            $inventories = Inventory::where('purchase_bill_id', $bill->id)->lockForUpdate()->get();
            $this->assertInventoryRemovable($bill, $inventories);

            foreach ($inventories as $inv) {
                $processedProducts[] = $inv->product_id;
                $inv->delete();
            }

            ItcEntry::where('purchase_bill_id', $bill->id)->delete();

            $bill->update([
                'deleted_by' => $user->id,
            ]);

            $bill->delete();

            $this->syncProductStock($processedProducts);

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Purchase bill deleted and its stock removed successfully',
            ]);
        } catch (\DomainException $e) {
            DB::rollBack();

            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'status' => false,
                'message' => 'Error processing soft deletion sequence',
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
            ], 500);
        }
    }


    public function supplierRanking(Request $request)
    {
        $query = PurchaseBill::query()
            ->select(
                'supplier_id',
                'store_id',
                DB::raw('SUM(total_amount) as total_amount'),
                DB::raw('SUM(total_tax) as total_tax'),
                DB::raw('COUNT(*) as bill_count')
            )
            ->groupBy('supplier_id', 'store_id');

        if ($request->filled('date_from') && $request->filled('date_to')) {
            $query->whereBetween('bill_date', [
                $request->date_from,
                $request->date_to
            ]);
        }

        if ($request->filled('branch_id')) {
            $query->where('branch_id', $request->branch_id);
        }

        if ($request->filled('store_id')) {
            $query->where('store_id', $request->store_id);
        }

        $rows = $query->get();

        $grandTotal = $rows->sum('total_amount');

        $supplierIds = $rows->pluck('supplier_id')->unique();

        $suppliers = Supplier::whereIn('id', $supplierIds)
            ->pluck('name', 'id');

        $result = $rows->map(function ($row) use ($suppliers, $grandTotal) {

            $billIds = PurchaseBill::where('supplier_id', $row->supplier_id)
                ->where('store_id', $row->store_id)
                ->when(request()->filled('date_from') && request()->filled('date_to'), function ($q) {
                    $q->whereBetween('bill_date', [
                        request('date_from'),
                        request('date_to')
                    ]);
                })
                ->when(request()->filled('branch_id'), function ($q) {
                    $q->where('branch_id', request('branch_id'));
                })
                ->pluck('id');

            $totalPaid = PurchasePayment::whereIn('purchase_bill_id', $billIds)
                ->where('status', 'success')
                ->sum('amount');

            $totalReturned = PurchaseReturn::whereIn('purchase_bill_id', $billIds)
                ->where('return_type', 'return')
                ->sum('total_amount');

            $totalAmount = (float) $row->total_amount;
            $totalPaid = (float) $totalPaid;
            $totalReturned = (float) $totalReturned;

            $outstandingDue = max(
                0,
                $totalAmount - $totalReturned - $totalPaid
            );

            return [
                'supplier_id' => $row->supplier_id,
                'supplier_name' => $suppliers[$row->supplier_id] ?? 'Unknown Supplier',
                'total_amount' => round($totalAmount, 2),
                'total_tax' => (float) $row->total_tax,
                'total_paid' => round($totalPaid, 2),
                'total_returned' => round($totalReturned, 2),
                'outstanding_due' => round($outstandingDue, 2),
                'bill_count' => (int) $row->bill_count,
                'share_pct' => $grandTotal > 0
                    ? round(($totalAmount / $grandTotal) * 100, 1)
                    : 0,
            ];
        });

        // Highest outstanding due first
        $result = $result->sortByDesc('outstanding_due')->values();

        return response()->json([
            'suppliers' => $result,
            'grand_total' => (float) $grandTotal,
        ]);
    }


    public function supplierDetail(Request $request, $supplier)
    {
        $year = $request->get('year', now()->year);

        $query = PurchaseBill::query()
            ->where('supplier_id', $supplier)
            ->whereYear('bill_date', $year);

        if ($request->filled('branch_id')) {
            $query->where('branch_id', $request->branch_id);
        }
        if ($request->filled('store_id')) {
            $query->where('store_id', $request->store_id);
        }

        $bills = $query
            ->withSum(['payments as paid_sum' => fn ($q) => $q->where('status', 'success')], 'amount')
            ->orderByDesc('bill_date')
            ->get([
                'id', 'bill_no', 'bill_date', 'taxable_value', 'total_tax', 'total_amount', 'received',
            ])
            ->each(function ($b) {
                $total = round((float) $b->total_amount, 2);
                $paid = round((float) ($b->paid_sum ?? 0), 2);

                $b->setAppends([]);
                $b->setAttribute('paid_amount', $paid);
                $b->setAttribute('due_amount', max(0, round($total - $paid, 2)));
                $b->setAttribute('payment_status', $paid <= 0 ? 'due' : ($paid < $total ? 'partial' : 'paid'));
            });

        $monthly = $bills
            ->groupBy(fn ($b) => (int) date('n', strtotime($b->bill_date)))
            ->map(fn ($group) => $group->sum('total_amount'));

        $monthlyData = collect(range(1, 12))->map(fn ($m) => [
            'month' => $m,
            'total' => (float) ($monthly[$m] ?? 0),
        ]);

        return response()->json([
            'supplier_name' => Supplier::find($supplier)?->name,
            'year' => (int) $year,
            'yearly_total' => (float) $bills->sum('total_amount'),
            'monthly' => $monthlyData,
            'bills' => $bills,
        ]);
    }
}