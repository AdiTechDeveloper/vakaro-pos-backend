<?php

namespace App\Http\Controllers\Api;

use App\Exports\PurchaseBillTemplateExport;
use App\Http\Controllers\Controller;
use App\Imports\PurchaseBillRowsImport;
use App\Models\Branch;
use App\Models\GstRate;
use App\Models\Product;
use App\Models\PurchaseBill;
use App\Models\Supplier;
use App\Services\FeatureService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Bulk purchase bill import from Excel.
 *
 * Yahan sirf file padhi aur check hoti hai (wahi rules jo purchase bill form me hain). Har bill
 * PurchaseBillController::store() se hi save hota hai, taaki GST, stock, batch, inward number,
 * ITC aur payment ka hisaab form se bane bill jaisa hi rahe.
 */
class PurchaseBillImportController extends Controller
{
    private const MAX_ROWS = 2000;

    private const MAX_LINES = 200;

    private const MAX_MONEY = 99999999;

    private const MAX_QTY = 999999;

    private const CODE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9\/\-_. ]*$/';

    private const REFERENCE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9\/\-_. #]*$/';

    private const REQUIRED_HEADINGS = ['supplier_name', 'bill_no', 'bill_date', 'qty', 'purchase_rate', 'mrp', 'selling_price'];

    /** Bill numbers and suppliers of the template's sample rows. */
    private const SAMPLE_BILLS = ['SAMPLE-001', 'SAMPLE-002'];

    private const SAMPLE_SUPPLIERS = ['sample supplier 1', 'sample supplier 2', 'abc traders', 'xyz distributors'];

    /** Bill level columns: written once per bill, or repeated with the same value on every row. */
    private const BILL_FIELDS = [
        'branch', 'bill_date', 'bill_available', 'tax_type', 'settlement_amount', 'notes',
    ];

    private const PAYMENT_FIELDS = ['payment_method', 'payment_amount', 'payment_reference', 'payment_date'];

    /** Same limit as the near-expiry warning of the purchase bill form. */
    private const NEAR_EXPIRY_DAYS = 90;

    private bool $isPharmacy = false;

    private Collection $branches;

    private Collection $gstRates;

    /** Lookup key => list of records, so that a name used twice can be reported. */
    private array $suppliersByName = [];

    private array $suppliersByGstin = [];

    private array $productsByBarcode = [];

    private array $productsBySku = [];

    private array $productsByName = [];

    public function template()
    {
        $user = Auth::user();

        if ($denied = $this->denyUnlessAllowed($user)) {
            return $denied;
        }

        return Excel::download(
            new PurchaseBillTemplateExport(
                $this->accessibleBranches($user)->pluck('name')->all(),
                Supplier::where('store_id', $user->store_id)->orderBy('name')->pluck('name')->all(),
                Product::where('store_id', $user->store_id)->orderBy('name')->toBase()->get(['name', 'barcode'])
                    ->map(fn ($p) => [$p->name, $p->barcode])->all(),
                $this->activeGstRates($user->store_id)->map(fn ($g) => (string) (float) $g->rate)->all(),
                $this->isPharmacyStore($user->store_id),
                FeatureService::userHasFeature($user, 'batch_entry')
            ),
            'purchase-bill-import-template.xlsx'
        );
    }

    public function import(Request $request)
    {
        $user = Auth::user();

        if ($denied = $this->denyUnlessAllowed($user)) {
            return $denied;
        }

        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt|max:10240',
        ]);

        set_time_limit(300);

        try {
            $sheetRows = Excel::toCollection(new PurchaseBillRowsImport, $request->file('file'))->first() ?? collect();
        } catch (\Throwable $e) {
            report($e);

            return $this->fail('The Excel file could not be read. Please use the sample template.');
        }

        // Empty rows are dropped, but the real Excel row number is kept (row 1 = headings).
        $rows = [];
        foreach ($sheetRows as $index => $row) {
            $cells = array_map(fn ($value) => $this->text($value), $row->toArray());

            if (implode('', $cells) !== '') {
                $rows[] = ['row' => $index + 2, 'cells' => $cells];
            }
        }

        if (! $rows) {
            return $this->fail('The file has no purchase bill rows.');
        }

        $missing = array_diff(self::REQUIRED_HEADINGS, array_keys($rows[0]['cells']));
        if ($missing) {
            return $this->fail('Column "'.implode('", "', $missing).'" was not found. Please download the template and keep its headings unchanged.');
        }

        if (count($rows) > self::MAX_ROWS) {
            return $this->fail('Too many rows. Please import at most '.self::MAX_ROWS.' rows at a time.');
        }

        $this->loadLookups($user);

        [$bills, $errors] = $this->groupIntoBills($rows);

        if (! $bills && ! $errors) {
            return $this->fail('This file has only the sample rows (bill_no SAMPLE-001 / SAMPLE-002), so nothing was imported. Write your own bills in the "Purchase Bills" sheet, save the file and upload it again.');
        }

        $skipped = 0;
        $created = [];
        $warnings = [];

        foreach ($bills as $bill) {
            [$payload, $billErrors, $billWarnings] = $this->buildPayload($bill);
            $saved = null;

            if (! $billErrors) {
                [$saved, $message] = $this->saveBill($payload);

                if (! $saved) {
                    $billErrors[] = $this->issue($bill['rows'][0]['row'], $bill['bill_no'], [$message]);
                }
            }

            if ($billErrors) {
                $skipped++;
                array_push($errors, ...$billErrors);

                continue;
            }

            $created[] = [
                'id' => $saved->id,
                'bill_no' => $saved->bill_no,
                'inward_no' => $saved->inward_no,
                'supplier' => $bill['supplier']->name,
                'lines' => count($payload['lines']),
                'total_amount' => (float) $saved->total_amount,
            ];
            array_push($warnings, ...$billWarnings);
        }

        usort($errors, fn ($a, $b) => $a['row'] <=> $b['row']);

        return response()->json([
            'status' => true,
            'message' => 'Purchase bill import completed.',
            'summary' => [
                'total_rows' => count($rows),
                'total_bills' => count($bills),
                'created' => count($created),
                'skipped' => $skipped,
            ],
            'created_bills' => $created,
            'errors' => $errors,
            'warnings' => $warnings,
        ]);
    }

    /* ---------------------------------------------------------------- */
    /*  Rows -> bills */
    /* ---------------------------------------------------------------- */

    /** Rows with the same supplier + bill_no form one bill. Returns [bills, errors]. */
    private function groupIntoBills(array $rows): array
    {
        $bills = [];
        $errors = [];
        $current = null; // bill that a row with blank supplier + bill_no belongs to

        foreach ($rows as $item) {
            $cells = $item['cells'];
            $billNo = $cells['bill_no'] ?? '';
            $hasSupplier = ($cells['supplier_name'] ?? '') !== '' || ($cells['supplier_gstin'] ?? '') !== '';
            $isLost = $this->isLost($cells['bill_available'] ?? '') === true;

            if (in_array(strtoupper($billNo), self::SAMPLE_BILLS, true)) {
                $current = null;

                // Sample rows filled with real data but still with the sample bill number: do not drop them silently
                if (! in_array($this->key($cells['supplier_name'] ?? ''), self::SAMPLE_SUPPLIERS, true)) {
                    $errors[] = $this->issue($item['row'], $billNo, ['Replace the sample bill number with the real bill number.']);
                }

                continue;
            }

            if ($billNo === '' && ! $hasSupplier && $current !== null) {
                $bills[$current]['rows'][] = $item;

                continue;
            }

            if (($billNo === '' && ! $isLost) || ! $hasSupplier) {
                $errors[] = $this->issue($item['row'], $billNo, [
                    $hasSupplier ? 'Bill number is required.' : 'Supplier name or GSTIN is required.',
                ]);
                // Rows below with blank bill details must not join an earlier bill.
                $current = null;

                continue;
            }

            [$supplier, $supplierError] = $this->findSupplier($cells['supplier_name'] ?? '', $cells['supplier_gstin'] ?? '');
            $supplierKey = $supplier ? $supplier->id : 'unknown:'.$this->key(($cells['supplier_gstin'] ?? '').'|'.($cells['supplier_name'] ?? ''));
            $key = $supplierKey.'|'.$this->key($billNo);

            // Lost bill without a number: only rows directly below each other with the same
            // supplier, branch and date are one bill.
            if ($billNo === '') {
                $key .= '|'.$this->key($cells['branch'] ?? '').'|'.$this->key($cells['bill_date'] ?? '').'|';
                $key = $current !== null && str_starts_with($current, $key) ? $current : $key.$item['row'];
            }
            $current = $key;

            $bills[$current] ??= [
                'bill_no' => $billNo,
                'supplier' => $supplier,
                'supplier_error' => $supplierError,
                'rows' => [],
            ];
            $bills[$current]['rows'][] = $item;
        }

        foreach ($bills as &$bill) {
            if ($bill['bill_no'] === '') {
                $bill['bill_no'] = $this->lostReference($bill['rows']);
            }
        }
        unset($bill);

        return [$bills, $errors];
    }

    /**
     * LOST-20261225-1A2B3C, like the reference of the form. The last part comes from the rows
     * themselves, so uploading the same file again finds the bill instead of saving it twice.
     */
    private function lostReference(array $rows): string
    {
        $date = $this->date($rows[0]['cells']['bill_date'] ?? '') ?? now()->toDateString();
        $content = json_encode(array_map(fn ($item) => array_map($this->key(...), array_filter($item['cells'], fn ($v) => $v !== '')), $rows));

        return 'LOST-'.str_replace('-', '', $date).'-'.strtoupper(substr(sha1($content), 0, 6));
    }

    /** bill_available column: true = lost, false = available, null = not understood. */
    private function isLost(string $value): ?bool
    {
        return match (strtolower($value)) {
            '', 'yes', 'y', '1', 'true', 'available' => false,
            'no', 'n', '0', 'false', 'lost' => true,
            default => null,
        };
    }

    /** Checks one bill and returns [payload for store(), errors, warnings]. */
    private function buildPayload(array $bill): array
    {
        $errors = [];
        $warnings = [];
        $billNo = $bill['bill_no'];
        $firstRow = $bill['rows'][0]['row'];

        [$header, $headerErrors] = $this->billFields($bill['rows']);

        if ($bill['supplier_error']) {
            $headerErrors[] = $bill['supplier_error'];
        }

        if (mb_strlen($billNo) > 20 || ! preg_match(self::CODE_PATTERN, $billNo)) {
            $headerErrors[] = 'Bill number can have at most 20 characters: letters, numbers and / - _ .';
        } elseif ($bill['supplier'] && PurchaseBill::withTrashed()
            ->where('supplier_id', $bill['supplier']->id)->where('bill_no', $billNo)->exists()) {
            $headerErrors[] = 'This bill number is already saved for this supplier.';
        }

        $branchId = $this->findBranchId($header['branch'], $headerErrors);

        $today = now()->toDateString();
        $billDate = $this->date($header['bill_date']);
        if ($header['bill_date'] === '') {
            $headerErrors[] = 'Bill date is required.';
        } elseif (! $billDate) {
            $headerErrors[] = "Bill date is not valid (use day/month/year): {$header['bill_date']}";
        } elseif ($billDate > $today) {
            $headerErrors[] = "Bill date cannot be in the future: {$header['bill_date']}";
        } elseif ($billDate < '2000-01-01') {
            $headerErrors[] = "Bill date is too old, check the year: {$header['bill_date']}";
        }

        $taxType = strtolower($header['tax_type']) ?: 'exclusive';
        if (! in_array($taxType, ['inclusive', 'exclusive'], true)) {
            $headerErrors[] = "Tax type must be inclusive or exclusive: {$header['tax_type']}";
        }

        $isLost = $this->isLost($header['bill_available']);
        if ($isLost === null) {
            $headerErrors[] = "Bill available must be yes or no: {$header['bill_available']}";
        }

        $settlement = $this->number($header['settlement_amount'], 'Settlement amount', $headerErrors);

        if (mb_strlen($header['notes']) > 500) {
            $headerErrors[] = 'Notes can have at most 500 characters.';
        }

        if (count($bill['rows']) > self::MAX_LINES) {
            $headerErrors[] = 'A bill can have at most '.self::MAX_LINES.' products.';
        }

        // Lines
        $lines = [];
        $seen = [];
        $total = 0.0;

        foreach ($bill['rows'] as $item) {
            $lineErrors = [];
            $lineWarnings = [];
            [$line, $rate] = $this->buildLine($item['cells'], $billDate, $lineErrors, $lineWarnings);

            if (! $lineErrors) {
                $lineKey = implode('|', [$line['product_id'], strtoupper((string) $line['batch_no']), $line['expiry_date']]);

                if (isset($seen[$lineKey])) {
                    $lineErrors[] = "Same product, batch and expiry as row {$seen[$lineKey]}. Merge the quantities.";
                }
                $seen[$lineKey] ??= $item['row'];
            }

            if ($lineErrors) {
                $errors[] = $this->issue($item['row'], $billNo, $lineErrors);

                continue;
            }

            if ($lineWarnings) {
                $warnings[] = $this->issue($item['row'], $billNo, $lineWarnings);
            }

            $base = $taxType === 'inclusive' ? $line['purchase_rate'] / (1 + $rate / 100) : $line['purchase_rate'];
            $gross = $line['qty'] * $base;
            $discount = $line['discount_type'] === 'percent' ? $gross * $line['discount'] / 100 : $line['discount'];
            $total += max(0, $gross - $discount) * (1 + $rate / 100);
            $lines[] = $line;
        }

        // A payment can be compared with the bill total only when every line is valid.
        $billTotal = $errors ? null : ($settlement ?? $total);
        $payments = [];
        foreach ($this->paymentEntries($bill['rows']) as $entry) {
            $paymentErrors = [];
            $payments[] = $this->buildPayment($entry, $billDate, $paymentErrors);

            if ($paymentErrors) {
                $errors[] = $this->issue($entry['row'], $billNo, $paymentErrors);
            }
        }

        $paid = array_sum(array_column($payments, 'amount'));
        if ($billTotal !== null && $paid - $billTotal > 1) {
            $headerErrors[] = 'Total payments ('.number_format($paid, 2).') are more than the bill total ('.number_format($billTotal, 2).').';
        }

        if ($settlement !== null && $total > 0 && abs($settlement - $total) > max(10, $total * 0.05)) {
            $warnings[] = $this->issue($firstRow, $billNo, [
                'Settlement amount ('.number_format($settlement, 2).') differs a lot from the calculated total ('.number_format($total, 2).').',
            ]);
        }

        if ($headerErrors) {
            array_unshift($errors, $this->issue($firstRow, $billNo, $headerErrors));
        }

        if ($errors) {
            return [null, $errors, []];
        }

        return [[
            'branch_id' => $branchId,
            'supplier_id' => $bill['supplier']->id,
            'bill_no' => $billNo,
            'bill_date' => $billDate,
            'tax_type' => $taxType,
            'settlement_amount' => $settlement,
            'notes' => $header['notes'] !== '' ? $header['notes'] : null,
            'is_lost' => $isLost ? 1 : 0,
            'lines' => $lines,
            'payments' => $payments,
        ], [], $warnings];
    }

    /** First non-empty value of every bill level column; different values in one bill are an error. */
    private function billFields(array $rows): array
    {
        $header = array_fill_keys(self::BILL_FIELDS, '');
        $errors = [];

        foreach ($rows as $item) {
            foreach (self::BILL_FIELDS as $field) {
                $value = $item['cells'][$field] ?? '';

                if ($value === '') {
                    continue;
                }

                if ($header[$field] === '') {
                    $header[$field] = $value;
                } elseif ($this->key($header[$field]) !== $this->key($value)) {
                    $errors[] = "Row {$item['row']} has a different {$field} for the same bill: {$value}";
                }
            }
        }

        return [$header, $errors];
    }

    /**
     * Every different payment written on the rows of a bill is one payment entry. When the bill
     * details are repeated on each row, the same payment comes again and must count only once:
     * a row is a repeat if none of its filled payment cells differ from an entry already found.
     */
    private function paymentEntries(array $rows): array
    {
        $entries = [];

        foreach ($rows as $item) {
            $payment = [];
            foreach (self::PAYMENT_FIELDS as $field) {
                $payment[$field] = $item['cells'][$field] ?? '';
            }

            if (implode('', $payment) === '') {
                continue;
            }

            foreach ($entries as &$entry) {
                $same = true;
                foreach (self::PAYMENT_FIELDS as $field) {
                    $same = $same && ($payment[$field] === '' || $entry[$field] === ''
                        || $this->comparable($field, $payment[$field]) === $this->comparable($field, $entry[$field]));
                }

                if ($same) {
                    foreach (self::PAYMENT_FIELDS as $field) {
                        $entry[$field] = $entry[$field] !== '' ? $entry[$field] : $payment[$field];
                    }

                    continue 2;
                }
            }
            unset($entry);

            $entries[] = $payment + ['row' => $item['row']];
        }

        return $entries;
    }

    /** 500 and 500.00, or 25/12/2026 and 25-12-2026, are the same value. */
    private function comparable(string $field, string $value): string
    {
        $ignored = [];

        return match ($field) {
            'payment_amount' => (string) ($this->number($value, '', $ignored) ?? $value),
            'payment_date' => $this->date($value) ?? $value,
            default => $this->key($value),
        };
    }

    /** Returns [line payload, GST rate %]. The payload is usable only when no error was added. */
    private function buildLine(array $cells, ?string $billDate, array &$errors, array &$warnings): array
    {
        $product = $this->findProduct($cells, $errors);
        $isWeight = $product && $product->sale_type === 'weight';

        $qty = $this->number($cells['qty'] ?? '', 'Quantity', $errors, 3, self::MAX_QTY);
        $freeQty = $this->number($cells['free_qty'] ?? '', 'Free quantity', $errors, 3, self::MAX_QTY) ?? 0.0;
        if (($cells['qty'] ?? '') === '' || $qty === 0.0) {
            $errors[] = 'Quantity must be greater than 0.';
        }
        if ($product && ! $isWeight && (floor((float) $qty) != $qty || floor($freeQty) != $freeQty)) {
            $errors[] = 'Quantity must be a whole number for this product.';
        }

        $purchaseRate = $this->number($cells['purchase_rate'] ?? '', 'Purchase rate', $errors, 4);
        if (($cells['purchase_rate'] ?? '') === '' || $purchaseRate === 0.0) {
            $errors[] = 'Purchase rate must be greater than 0.';
        }

        $mrp = $this->number($cells['mrp'] ?? '', 'MRP', $errors);
        if (($cells['mrp'] ?? '') === '') {
            $errors[] = 'MRP is required.';
        }

        $sellingPrice = $this->number($cells['selling_price'] ?? '', 'Selling price', $errors);
        if ($isWeight && (float) $product->price_per_kg > 0) {
            $sellingPrice = (float) $product->price_per_kg; // store() bhi weight product me yahi lagata hai
        } elseif (($cells['selling_price'] ?? '') === '') {
            $errors[] = 'Selling price is required.';
        }

        if ($mrp && $purchaseRate > $mrp) {
            $errors[] = "Purchase rate ({$purchaseRate}) cannot be greater than MRP ({$mrp}).";
        }
        if ($mrp && $sellingPrice > $mrp) {
            $errors[] = "Selling price ({$sellingPrice}) cannot be greater than MRP ({$mrp}).";
        }
        if ($sellingPrice && $purchaseRate && $sellingPrice < $purchaseRate) {
            $warnings[] = "Selling price ({$sellingPrice}) is lower than purchase rate ({$purchaseRate}).";
        }

        $gst = $this->findGstRate($cells['gst_rate'] ?? '', $product, $errors);

        // Discount
        $discount = $this->number(str_replace('%', '', $cells['discount'] ?? ''), 'Discount', $errors) ?? 0.0;
        $discountType = strtolower($cells['discount_type'] ?? '');
        $discountType = ['%' => 'percent', 'percentage' => 'percent', 'amount' => 'fixed'][$discountType] ?? $discountType;
        if ($discountType !== '' && ! in_array($discountType, ['percent', 'fixed'], true)) {
            $errors[] = "Discount type must be percent or fixed: {$cells['discount_type']}";
        } elseif ($discount > 0) {
            if ($discountType === '') {
                $errors[] = 'Discount type (percent or fixed) is required when a discount is given.';
            } elseif ($discountType === 'percent' && $discount > 100) {
                $errors[] = 'Percent discount cannot be more than 100.';
            } elseif ($discountType === 'percent' && $discount < 1) {
                // Excel stores a cell typed as "10%" as 0.1: do not save that as 0.1 percent
                $errors[] = "Discount {$discount} percent looks wrong. Write 10 for 10%, or use a fixed discount.";
            } elseif ($discountType === 'fixed' && $qty && $purchaseRate && $discount > $qty * $purchaseRate) {
                $errors[] = 'Discount cannot be more than the line amount.';
            }
        }

        $hsn = $cells['hsn_code'] ?? '';
        if ($hsn !== '' && ! preg_match('/^\d{4,8}$/', $hsn)) {
            $errors[] = "HSN code must be 4 to 8 digits: {$hsn}";
        }

        $batch = strtoupper($cells['batch_no'] ?? '');
        if ($batch === '' && $this->isPharmacy) {
            $errors[] = 'Batch number is required.';
        } elseif ($batch !== '' && (strlen($batch) > 50 || ! preg_match(self::CODE_PATTERN, $batch))) {
            $errors[] = 'Batch number can have at most 50 characters: letters, numbers and / - _ .';
        }

        $expiry = $this->expiryDate($cells['expiry_date'] ?? '', $billDate, $errors);
        if ($expiry && $expiry <= now()->addDays(self::NEAR_EXPIRY_DAYS)->toDateString()) {
            $warnings[] = 'This item expires within '.self::NEAR_EXPIRY_DAYS." days ({$expiry}).";
        }

        return [[
            'product_id' => $product?->id,
            'qty' => $qty,
            'free_qty' => $freeQty,
            'purchase_rate' => $purchaseRate,
            'mrp' => $mrp,
            'selling_price' => $sellingPrice,
            'discount_type' => $discount > 0 ? $discountType : null,
            'discount' => $discount,
            'gst_rate_id' => $gst?->id,
            'batch_no' => $batch !== '' ? $batch : null,
            'expiry_date' => $expiry,
            'hsn_code' => $hsn !== '' ? $hsn : null,
            'is_opening' => 0,
        ], (float) ($gst?->rate ?? 0)];
    }

    private function expiryDate(string $value, ?string $billDate, array &$errors): ?string
    {
        if ($value === '') {
            if ($this->isPharmacy) {
                $errors[] = 'Expiry date is required.';
            }

            return null;
        }

        $expiry = $this->date($value, true);
        $today = now()->toDateString();

        if (! $expiry) {
            $errors[] = "Expiry date is not valid (use day/month/year): {$value}";
        } elseif ($expiry < $today || ($this->isPharmacy && $expiry === $today)) {
            $errors[] = "This item is already expired: {$value}";
        } elseif ($billDate && $expiry < $billDate) {
            $errors[] = 'Expiry date cannot be before the bill date.';
        } elseif ($expiry > now()->addDays(3650)->toDateString()) {
            $errors[] = "Expiry date is too far ahead (max 10 years), check the year: {$value}";
        }

        return $expiry;
    }

    private function buildPayment(array $header, ?string $billDate, array &$errors): array
    {
        $amount = $this->number($header['payment_amount'], 'Payment amount', $errors);
        $method = strtolower($header['payment_method']);
        $reference = $header['payment_reference'];

        if ($header['payment_amount'] === '' || $amount === 0.0) {
            $errors[] = 'Payment amount must be greater than 0 when payment details are given.';
        }

        if (! in_array($method, ['cash', 'online', 'bank'], true)) {
            $errors[] = 'Payment method must be cash, online or bank.';
        } elseif ($method !== 'cash' && mb_strlen($reference) < 4) {
            $errors[] = 'Payment reference (at least 4 characters) is required for online and bank payments.';
        }

        if ($reference !== '' && (mb_strlen($reference) > 50 || ! preg_match(self::REFERENCE_PATTERN, $reference))) {
            $errors[] = 'Payment reference can have at most 50 characters: letters, numbers and / - _ . #';
        }

        $date = $this->date($header['payment_date']);
        if ($header['payment_date'] !== '') {
            if (! $date) {
                $errors[] = "Payment date is not valid (use day/month/year): {$header['payment_date']}";
            } elseif ($date > now()->toDateString()) {
                $errors[] = 'Payment date cannot be in the future.';
            } elseif ($billDate && $date < $billDate) {
                $errors[] = 'Payment date cannot be before the bill date.';
            }
        }

        return [
            'amount' => $amount,
            'method' => $method,
            'reference' => $reference !== '' ? $reference : null,
            'payment_date' => $date,
        ];
    }

    /** Saves one bill exactly like the purchase bill form does. Returns [bill|null, error message]. */
    private function saveBill(array $payload): array
    {
        $level = DB::transactionLevel();

        try {
            $response = app(PurchaseBillController::class)->store(
                Request::create('/api/purchase-bill', 'POST', $payload)
            );

            if ($response->getStatusCode() === 201) {
                return [$response->getOriginalContent()['bill'], null];
            }

            $message = $response->getOriginalContent()['message'] ?? '';

            if ($response->getStatusCode() < 500) {
                return [null, $message];
            }

            report(new \RuntimeException("Purchase bill import ({$payload['bill_no']}): {$message}"));
        } catch (ValidationException $e) {
            return [null, implode(' ', $e->validator->errors()->all())];
        } catch (\Throwable $e) {
            // store() catches only Exception: close its transaction before the next bill
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }
            report($e);
        }

        return [null, 'This bill could not be saved because of a server error.'];
    }

    /* ---------------------------------------------------------------- */
    /*  Lookups */
    /* ---------------------------------------------------------------- */

    private function loadLookups($user): void
    {
        $this->isPharmacy = $this->isPharmacyStore($user->store_id);
        $this->branches = $this->accessibleBranches($user);
        $this->gstRates = $this->activeGstRates($user->store_id);
        $this->suppliersByName = $this->suppliersByGstin = [];
        $this->productsByBarcode = $this->productsBySku = $this->productsByName = [];

        foreach (Supplier::where('store_id', $user->store_id)->get(['id', 'name', 'gstin']) as $supplier) {
            $this->suppliersByName[$this->key($supplier->name)][] = $supplier;
            $this->suppliersByGstin[$this->key($supplier->gstin)][] = $supplier;
        }

        $products = Product::where('store_id', $user->store_id)->toBase()->get([
            'id', 'name', 'sku', 'barcode', 'gst_rate_id', 'sale_type', 'price_per_kg',
        ]);
        foreach ($products as $product) {
            $this->productsByBarcode[$this->key($product->barcode)][] = $product;
            $this->productsBySku[$this->key($product->sku)][] = $product;
            $this->productsByName[$this->key($product->name)][] = $product;
        }
    }

    /** Returns [supplier|null, error|null]. */
    private function findSupplier(string $name, string $gstin): array
    {
        [$found, $label] = $gstin !== ''
            ? [$this->suppliersByGstin[$this->key($gstin)] ?? [], "GSTIN {$gstin}"]
            : [$this->suppliersByName[$this->key($name)] ?? $this->suppliersByGstin[$this->key($name)] ?? [], $name];

        // Same GSTIN on two suppliers: the name decides
        if (count($found) > 1 && $gstin !== '' && $name !== '') {
            $found = array_values(array_filter($found, fn ($s) => $this->key($s->name) === $this->key($name)));
        }

        return match (count($found)) {
            1 => [$found[0], null],
            0 => [null, "Supplier not found: {$label}. Please create the supplier first."],
            default => [null, "More than one supplier matches {$label}. Please write its GSTIN in supplier_name."],
        };
    }

    private function findProduct(array $cells, array &$errors): ?object
    {
        $lookups = [
            'barcode' => [$cells['product_barcode'] ?? '', $this->productsByBarcode],
            'SKU' => [$cells['product_sku'] ?? '', $this->productsBySku],
            'name' => [$cells['product_name'] ?? '', $this->productsByName],
        ];

        foreach ($lookups as $label => [$value, $list]) {
            if ($value === '') {
                continue;
            }

            $found = $list[$this->key($value)] ?? [];
            if ($label === 'name' && ! $found) {
                // product_name me barcode ya SKU bhi likh sakte hain
                $found = $this->productsByBarcode[$this->key($value)] ?? $this->productsBySku[$this->key($value)] ?? [];
            }
            if (count($found) === 1) {
                return $found[0];
            }

            $errors[] = $found
                ? "More than one product has the {$label} {$value}. Please write its barcode in product_name."
                : "Product not found by {$label}: {$value}. Please create the product first or correct the {$label}.";

            return null;
        }

        $errors[] = 'Product barcode, SKU or name is required.';

        return null;
    }

    private function findBranchId(string $name, array &$errors): ?int
    {
        if ($name === '' && $this->branches->count() === 1) {
            return $this->branches->first()->id;
        }

        if ($name === '') {
            $errors[] = 'Branch is required.';

            return null;
        }

        $found = $this->branches->filter(fn ($b) => $this->key($b->name) === $this->key($name));

        if ($found->count() !== 1) {
            $errors[] = $found->isEmpty()
                ? "Branch not found or not assigned to you: {$name}"
                : "More than one branch has the name {$name}.";

            return null;
        }

        return $found->first()->id;
    }

    private function findGstRate(string $value, ?object $product, array &$errors): ?GstRate
    {
        if ($value === '') {
            $gst = $product ? $this->gstRates->firstWhere('id', $product->gst_rate_id) : null;

            if ($product && ! $gst) {
                $errors[] = 'GST rate is required (this product has no active GST rate saved).';
            }

            return $gst;
        }

        $clean = trim(str_replace('%', '', $value));
        if (is_numeric($clean)) {
            $match = fn (float $rate) => $this->gstRates->first(fn ($g) => abs((float) $g->rate - $rate) < 0.001);
            // Excel stores a cell typed as "5%" as 0.05
            $gst = $match((float) $clean) ?? ((float) $clean < 1 ? $match((float) $clean * 100) : null);

            if ($gst) {
                return $gst;
            }
        }

        $errors[] = "GST rate {$value} is not in your GST rates.";

        return null;
    }

    private function accessibleBranches($user): Collection
    {
        $query = $user->role === 'manager' ? $user->branches() : Branch::query();

        return $query->where('branches.store_id', $user->store_id)
            ->orderBy('branches.id')
            ->get(['branches.id', 'branches.name']);
    }

    private function activeGstRates($storeId): Collection
    {
        return GstRate::where('store_id', $storeId)->where('active', 1)->orderBy('rate')->get();
    }

    private function isPharmacyStore($storeId): bool
    {
        return collect(FeatureService::storeFeatures($storeId))->contains('pharmacy');
    }

    /* ---------------------------------------------------------------- */
    /*  Cell helpers */
    /* ---------------------------------------------------------------- */

    /** Excel gives numbers as float (a barcode too), so every cell becomes clean text first. */
    private function text($value): string
    {
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }

        if (is_float($value) && floor($value) == $value && abs($value) < 1e15) {
            return (string) (int) $value;
        }

        return trim((string) $value);
    }

    /** Case and extra spaces do not matter when names are compared. */
    private function key(?string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $value) ?? (string) $value));
    }

    /** "1,250.50", "Rs. 80", "₹80" -> float. Blank gives null; a wrong or negative value adds an error. */
    private function number(string $value, string $label, array &$errors, int $decimals = 2, float $max = self::MAX_MONEY): ?float
    {
        if ($value === '') {
            return null;
        }

        $clean = preg_replace('/^(₹|rs\.?|inr)|[,\s]/iu', '', $value);

        if (! is_numeric($clean) || (float) $clean < 0) {
            $errors[] = "{$label} must be a positive number: {$value}";

            return null;
        }

        if ((float) $clean > $max) {
            $errors[] = "{$label} is too large: {$value}";

            return null;
        }

        return round((float) $clean, $decimals);
    }

    /**
     * Excel date cell, day/month/year or year-month-day -> "Y-m-d"; anything else null.
     * With $monthYear also 12/27 and 12/2027, saved as the 1st like the purchase bill form does.
     */
    private function date(string $value, bool $monthYear = false): ?string
    {
        // Excel date cell = days since 1900 (20000..80000 = years 1954..2119)
        if (is_numeric($value)) {
            return $value >= 20000 && $value <= 80000
                ? ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d')
                : null;
        }

        $value = preg_replace('/[T ]\d{1,2}:\d{2}.*$/', '', str_replace(['/', '.'], '-', $value));

        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $value, $m)) {
            [, $year, $month, $day] = $m;
        } elseif (preg_match('/^(\d{1,2})-(\d{1,2})-(\d{4}|\d{2})$/', $value, $m)) {
            [, $day, $month, $year] = $m;
        } elseif ($monthYear && preg_match('/^(\d{1,2})-(\d{4}|\d{2})$/', $value, $m)) {
            [, $month, $year] = $m;
            $day = 1;
        } else {
            return null;
        }

        $year = (int) $year < 100 ? 2000 + (int) $year : (int) $year;

        return checkdate((int) $month, (int) $day, $year)
            ? Carbon::create($year, (int) $month, (int) $day)->toDateString()
            : null;
    }

    private function issue(int $row, string $billNo, array $messages): array
    {
        return ['row' => $row, 'bill_no' => $billNo !== '' ? $billNo : null, 'errors' => array_values(array_unique($messages))];
    }

    private function denyUnlessAllowed($user)
    {
        return $user && in_array($user->role, ['admin', 'manager'], true)
            ? null
            : response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
    }

    private function fail(string $message)
    {
        return response()->json(['status' => false, 'message' => $message], 422);
    }
}
