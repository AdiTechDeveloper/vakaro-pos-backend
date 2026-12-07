<?php

namespace App\Console\Commands;

use App\Services\Ledger\AccountResolver;
use App\Services\Ledger\LedgerPostingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class LedgerOpening extends Command
{
    protected $signature = 'ledger:opening {store}
        {--date= : Ledger start date (YYYY-MM-DD), default today}
        {--cash= : Cash per branch, e.g. 1:5000,2:2500}
        {--bank=0 : Bank balance}
        {--stock= : Override stock value (default: sum of qty x cost_price)}
        {--post : Actually post the entry (otherwise preview only)}
        {--redo : Delete the existing opening entry first (only before other entries exist)}';

    protected $description = 'Preview or post the opening balance entry for a store ledger';

    public function handle(AccountResolver $acc, LedgerPostingService $poster): int
    {
        $storeId = (int) $this->argument('store');
        $date = $this->option('date') ?: now()->toDateString();

        $existing = DB::table('journal_entries')->where(['store_id' => $storeId, 'posting_key' => 'opening'])->first();
        if ($existing && !$this->option('redo')) {
            $this->error("Opening entry already posted ({$existing->entry_number}). Use --redo to replace it.");
            return self::FAILURE;
        }
        if ($existing && $this->option('redo')) {
            $others = DB::table('journal_entries')->where('store_id', $storeId)->where('id', '!=', $existing->id)->count();
            if ($others > 0 && $this->option('post')) {
                $this->error("Other entries exist ({$others}). Redo is only allowed before posting starts.");
                return self::FAILURE;
            }
        }

        $lines = [];

        // 1. Cash per branch
        $cashMap = [];
        foreach (array_filter(explode(',', (string) $this->option('cash'))) as $pair) {
            [$b, $amt] = array_pad(explode(':', $pair), 2, 0);
            $cashMap[(int) $b] = (float) $amt;
        }
        foreach ($cashMap as $branchId => $amt) {
            if ($amt > 0) {
                $lines[] = ['account_id' => $acc->cash($storeId, $branchId), 'debit' => $amt, 'credit' => 0, 'description' => "Opening cash - branch {$branchId}"];
            }
        }

        // 2. Bank
        $bank = (float) $this->option('bank');
        if ($bank > 0) {
            $lines[] = ['account_id' => $acc->account($storeId, 'bank'), 'debit' => $bank, 'credit' => 0, 'description' => 'Opening bank balance'];
        }

        // 3. Stock
        $suggested = (float) DB::table('inventories as i')
            ->join('branches as b', 'b.id', '=', 'i.branch_id')
            ->where('b.store_id', $storeId)->whereNull('i.deleted_at')->where('i.qty', '>', 0)
            ->selectRaw('COALESCE(SUM(i.qty * i.cost_price), 0) as v')->value('v');
        $stock = $this->option('stock') !== null ? (float) $this->option('stock') : round($suggested, 2);
        if ($stock > 0) {
            $lines[] = ['account_id' => $acc->account($storeId, 'inventory'), 'debit' => $stock, 'credit' => 0, 'description' => 'Opening stock'];
        }

        // 4. Customer dues (Debtors, one line per customer)
        $dues = DB::table('sales_bills')->where('store_id', $storeId)
            ->where('due_amount', '>', 0)->where('bill_status', '!=', 'cancelled')
            ->groupBy('customer_id')->selectRaw('customer_id, SUM(due_amount) as due')->get();
        foreach ($dues as $d) {
            $lines[] = [
                'account_id' => $acc->account($storeId, 'accounts_receivable'),
                'debit' => (float) $d->due, 'credit' => 0,
                'party_type' => $d->customer_id ? 'customer' : null, 'party_id' => $d->customer_id,
                'description' => 'Opening customer due',
            ];
        }

        // 5. Customer wallet balances (Customer Advances = liability)
        $wallets = DB::table('customers')->where('store_id', $storeId)->where('opening_balance', '>', 0)->get(['id', 'opening_balance']);
        foreach ($wallets as $w) {
            $lines[] = [
                'account_id' => $acc->account($storeId, 'customer_advances'),
                'debit' => 0, 'credit' => (float) $w->opening_balance,
                'party_type' => 'customer', 'party_id' => $w->id,
                'description' => 'Opening wallet balance',
            ];
        }

        // 6. Supplier payables = bill total - successful payments - purchase returns
        $payables = DB::table('purchase_bills as pb')
            ->where('pb.store_id', $storeId)->whereNull('pb.deleted_at')->whereNotNull('pb.supplier_id')
            ->selectRaw("pb.supplier_id,
                SUM(pb.total_amount
                    - COALESCE((SELECT SUM(pp.amount) FROM purchase_payments pp WHERE pp.purchase_bill_id = pb.id AND pp.status = 'success'), 0)
                    - COALESCE((SELECT SUM(pr.total_amount) FROM purchase_returns pr WHERE pr.purchase_bill_id = pb.id AND pr.return_type = 'return'), 0)
                ) AS payable")
            ->groupBy('pb.supplier_id')->get();
        foreach ($payables as $p) {
            $amt = round((float) $p->payable, 2);
            if (abs($amt) < 0.01) {
                continue;
            }
            $lines[] = $amt > 0
                ? ['account_id' => $acc->account($storeId, 'accounts_payable'), 'debit' => 0, 'credit' => $amt, 'party_type' => 'supplier', 'party_id' => $p->supplier_id, 'description' => 'Opening supplier payable']
                : ['account_id' => $acc->account($storeId, 'supplier_advances'), 'debit' => abs($amt), 'credit' => 0, 'party_type' => 'supplier', 'party_id' => $p->supplier_id, 'description' => 'Opening supplier advance'];
        }

        // 7. Balancing figure -> Opening Balance Suspense
        $debit = round(array_sum(array_column($lines, 'debit')), 2);
        $credit = round(array_sum(array_column($lines, 'credit')), 2);
        $diff = round($debit - $credit, 2);
        if ($diff > 0) {
            $lines[] = ['account_id' => $acc->account($storeId, 'opening_balance_suspense'), 'debit' => 0, 'credit' => $diff, 'description' => 'Opening balance (owner equity)'];
        } elseif ($diff < 0) {
            $lines[] = ['account_id' => $acc->account($storeId, 'opening_balance_suspense'), 'debit' => abs($diff), 'credit' => 0, 'description' => 'Opening balance (deficit)'];
        }

        $this->table(['Item', 'Amount'], [
            ['Cash (all branches)', number_format(array_sum($cashMap), 2)],
            ['Bank', number_format($bank, 2)],
            ['Stock (suggested qty x cost: ' . number_format($suggested, 2) . ')', number_format($stock, 2)],
            ['Customer dues (receivable)', number_format($dues->sum('due'), 2)],
            ['Customer wallet (liability)', number_format($wallets->sum('opening_balance'), 2)],
            ['Supplier payable (net)', number_format($payables->sum('payable'), 2)],
            ['Balancing figure -> Suspense / Equity', number_format($diff, 2)],
        ]);

        if (!$this->option('post')) {
            $this->warn('Preview only. Add --post to save.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($existing, $poster, $storeId, $date, $lines) {
            if ($existing) {
                DB::table('journal_entries')->where('id', $existing->id)->delete(); // lines cascade
            }
            $poster->post($storeId, null, $date, 'opening', 'opening', $lines, 'Opening balances', 'opening', null, null);

            DB::table('ledger_settings')->updateOrInsert(
                ['store_id' => $storeId],
                ['start_date' => $date, 'opening_posted_at' => now(), 'created_at' => now(), 'updated_at' => now()]
            );
        });

        $this->info('Opening entry posted.');
        return self::SUCCESS;
    }
}