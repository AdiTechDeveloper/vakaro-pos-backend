<?php

namespace App\Services\Ledger;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class LedgerHooks
{
    /** Ledger is active for a store only after its opening entry has been posted. */
    private static function started(int $storeId): bool
    {
        return DB::table('ledger_settings')
            ->where('store_id', $storeId)->whereNotNull('opening_posted_at')->exists();
    }

    /** Run after the outer transaction commits; never break billing if posting fails. */
    private static function run(int $storeId, string $key, Closure $fn): void
    {
        DB::afterCommit(function () use ($storeId, $key, $fn) {
            try {
                $fn();

                DB::table('ledger_posting_failures')
                    ->where(['store_id' => $storeId, 'posting_key' => $key])
                    ->whereNull('resolved_at')
                    ->update(['resolved_at' => now(), 'updated_at' => now()]);
            } catch (Throwable $e) {
                Log::error('Ledger posting failed', ['key' => $key, 'error' => $e->getMessage()]);

                $row = DB::table('ledger_posting_failures')
                    ->where(['store_id' => $storeId, 'posting_key' => $key])->first();

                if ($row) {
                    DB::table('ledger_posting_failures')->where('id', $row->id)->update([
                        'error' => $e->getMessage(), 'attempts' => $row->attempts + 1,
                        'resolved_at' => null, 'updated_at' => now(),
                    ]);
                } else {
                    DB::table('ledger_posting_failures')->insert([
                        'store_id' => $storeId, 'posting_key' => $key, 'error' => $e->getMessage(),
                        'attempts' => 1, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        });
    }

    /** Sale (invoice) entry: revenue, GST output, loyalty discount, receivable, COGS. */
    public static function postSale(int $billId): void
    {
        $bill = DB::table('sales_bills')->where('id', $billId)->first();
        if (!$bill || !self::started($bill->store_id)) {
            return;
        }

        self::run($bill->store_id, 'sales_bill:' . $billId, function () use ($billId) {
            $bill = DB::table('sales_bills')->where('id', $billId)->first();
            $acc = app(AccountResolver::class);
            $s = $bill->store_id;

            $gst = DB::table('sales_bill_lines')->where('sales_bill_id', $billId)
                ->selectRaw('COALESCE(SUM(cgst),0) c, COALESCE(SUM(sgst),0) s, COALESCE(SUM(igst),0) i')->first();

            $cgst = round($gst->c, 2);
            $sgst = round($gst->s, 2);
            $igst = round($gst->i, 2);
            $total = round($bill->total_amount, 2);
            $points = round($bill->points_discount_amount, 2);
            $revenue = round($total - $cgst - $sgst - $igst, 2);
            $cogs = round($bill->total_cogs, 2);
            $party = $bill->customer_id ? ['party_type' => 'customer', 'party_id' => $bill->customer_id] : [];

            $lines = [
                ['account_id' => $acc->account($s, 'accounts_receivable'), 'debit' => round($total - $points, 2), 'credit' => 0, 'description' => "Sale {$bill->bill_no}"] + $party,
                ['account_id' => $acc->account($s, 'loyalty_discount'), 'debit' => $points, 'credit' => 0, 'description' => 'Loyalty points redeemed'],
                ['account_id' => $acc->account($s, 'sales_revenue'), 'debit' => 0, 'credit' => $revenue, 'description' => 'Sales'],
                ['account_id' => $acc->account($s, 'output_cgst'), 'debit' => 0, 'credit' => $cgst],
                ['account_id' => $acc->account($s, 'output_sgst'), 'debit' => 0, 'credit' => $sgst],
                ['account_id' => $acc->account($s, 'output_igst'), 'debit' => 0, 'credit' => $igst],
                ['account_id' => $acc->account($s, 'cogs'), 'debit' => $cogs, 'credit' => 0, 'description' => 'Cost of goods sold'],
                ['account_id' => $acc->account($s, 'inventory'), 'debit' => 0, 'credit' => $cogs, 'description' => 'Stock out'],
            ];

            app(LedgerPostingService::class)->post(
                $s, $bill->branch_id, substr((string) $bill->created_at, 0, 10), 'sale',
                'sales_bill:' . $billId, $lines, "Sale {$bill->bill_no}",
                'sales_bill', $billId, $bill->created_by
            );
        });
    }

    /** Receipt entry for one successful SalesBillPayment row. */
    public static function postPayment(int $paymentId): void
    {
        $p = DB::table('sales_bill_payments')->where('id', $paymentId)->first();
        $bill = $p ? DB::table('sales_bills')->where('id', $p->sales_bill_id)->first() : null;
        if (!$p || !$bill || $p->status !== 'success' || !self::started($bill->store_id)) {
            return;
        }

        self::run($bill->store_id, 'sales_bill_payment:' . $paymentId, function () use ($paymentId) {
            $p = DB::table('sales_bill_payments')->where('id', $paymentId)->first();
            $bill = DB::table('sales_bills')->where('id', $p->sales_bill_id)->first();
            $acc = app(AccountResolver::class);
            $s = $bill->store_id;
            $amount = round($p->amount, 2);
            $party = $bill->customer_id ? ['party_type' => 'customer', 'party_id' => $bill->customer_id] : [];

            $debitAccount = strtolower($p->method) === 'wallet'
                ? $acc->account($s, 'customer_advances')
                : $acc->forPaymentMethod($s, $bill->branch_id, $p->method);

            $lines = [
                ['account_id' => $debitAccount, 'debit' => $amount, 'credit' => 0, 'description' => "Receipt ({$p->method}) {$bill->bill_no}"] + (strtolower($p->method) === 'wallet' ? $party : []),
                ['account_id' => $acc->account($s, 'accounts_receivable'), 'debit' => 0, 'credit' => $amount, 'description' => "Receipt {$bill->bill_no}"] + $party,
            ];

            app(LedgerPostingService::class)->post(
                $s, $bill->branch_id, substr((string) ($p->created_at ?? now()), 0, 10), 'receipt',
                'sales_bill_payment:' . $paymentId, $lines, "Receipt against {$bill->bill_no}",
                'sales_bill_payment', $paymentId, null
            );
        });
    }

    /** Reverse the receipt entry when a payment row is marked as reversed (payment edit). */
    public static function reversePayment(int $paymentId): void
    {
        $p = DB::table('sales_bill_payments')->where('id', $paymentId)->first();
        $storeId = $p ? DB::table('sales_bills')->where('id', $p->sales_bill_id)->value('store_id') : null;
        if (!$storeId || !self::started($storeId)) {
            return;
        }

        self::run($storeId, 'sales_bill_payment:' . $paymentId . ':reversal', function () use ($storeId, $paymentId) {
            $entry = DB::table('journal_entries')
                ->where(['store_id' => $storeId, 'posting_key' => 'sales_bill_payment:' . $paymentId])->first();

            if ($entry && $entry->status === 'posted') {
                app(LedgerPostingService::class)->reverse($entry->id, now()->toDateString(), 'Payment edited');
            }
        });
    }

    /** Advance deposit: Dr Cash/Bank, Cr Customer Advances. */
    public static function postAdvance(int $depositId): void
    {
        $d = DB::table('customer_advance_deposits as d')
            ->join('customers as c', 'c.id', '=', 'd.customer_id')
            ->where('d.id', $depositId)->first(['d.*', 'c.store_id as store_id']);
        if (!$d || !self::started($d->store_id)) {
            return;
        }

        self::run($d->store_id, 'advance_deposit:' . $depositId, function () use ($d, $depositId) {
            $acc = app(AccountResolver::class);
            $s = $d->store_id;
            $amount = round($d->amount, 2);

            $lines = [
                ['account_id' => $acc->forPaymentMethod($s, $d->branch_id, $d->method), 'debit' => $amount, 'credit' => 0, 'description' => 'Advance received'],
                ['account_id' => $acc->account($s, 'customer_advances'), 'debit' => 0, 'credit' => $amount, 'party_type' => 'customer', 'party_id' => $d->customer_id, 'description' => 'Advance received'],
            ];

            app(LedgerPostingService::class)->post(
                $s, $d->branch_id, substr((string) $d->created_at, 0, 10), 'receipt',
                'advance_deposit:' . $depositId, $lines, 'Customer advance deposit',
                'customer_advance_deposit', $depositId, $d->received_by
            );
        });
    }
}