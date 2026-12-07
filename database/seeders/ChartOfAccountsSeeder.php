<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ChartOfAccountsSeeder extends Seeder
{
    /**
     * Seed a separate standard chart for every existing store.
     * Safe to run more than once: account_code is the stable key.
     */
    public function run(): void
    {
        DB::table('stores')->orderBy('id')->pluck('id')->each(function ($storeId) {
            DB::transaction(function () use ($storeId) {
                $accounts = [
                    // code, name, type, normal balance, parent code, postable
                    ['1000', 'Assets', 'asset', 'debit', null, false],
                    ['1100', 'Current Assets', 'asset', 'debit', '1000', false],
                    ['1110', 'Cash in Hand - Branches', 'asset', 'debit', '1100', false],
                    ['1120', 'Bank Accounts', 'asset', 'debit', '1100', false],
                    ['1121', 'Bank Account - Main', 'asset', 'debit', '1120', true],
                    ['1130', 'UPI / Payment Gateway Clearing', 'asset', 'debit', '1100', true],
                    ['1140', 'Accounts Receivable - Customers', 'asset', 'debit', '1100', true],
                    ['1150', 'Inventory', 'asset', 'debit', '1100', true],
                    ['1160', 'Input CGST', 'asset', 'debit', '1100', true],
                    ['1170', 'Input SGST', 'asset', 'debit', '1100', true],
                    ['1180', 'Input IGST', 'asset', 'debit', '1100', true],
                    ['1190', 'Supplier Advances', 'asset', 'debit', '1100', true],
                    ['1200', 'Other Current Assets', 'asset', 'debit', '1000', false],

                    ['2000', 'Liabilities', 'liability', 'credit', null, false],
                    ['2100', 'Current Liabilities', 'liability', 'credit', '2000', false],
                    ['2110', 'Accounts Payable - Suppliers', 'liability', 'credit', '2100', true],
                    ['2120', 'Output CGST', 'liability', 'credit', '2100', true],
                    ['2130', 'Output SGST', 'liability', 'credit', '2100', true],
                    ['2140', 'Output IGST', 'liability', 'credit', '2100', true],
                    ['2150', 'Customer Advances', 'liability', 'credit', '2100', true],
                    ['2160', 'Other Current Liabilities', 'liability', 'credit', '2100', true],

                    ['3000', 'Equity', 'equity', 'credit', null, false],
                    ['3100', 'Owner Capital', 'equity', 'credit', '3000', true],
                    ['3200', 'Owner Drawings', 'equity', 'debit', '3000', true],
                    ['3300', 'Retained Earnings', 'equity', 'credit', '3000', true],
                    ['3400', 'Opening Balance Suspense', 'equity', 'credit', '3000', true],

                    ['4000', 'Income', 'income', 'credit', null, false],
                    ['4100', 'Sales Revenue', 'income', 'credit', '4000', true],
                    ['4200', 'Other Operating Income', 'income', 'credit', '4000', true],
                    ['4300', 'Purchase Discount Received', 'income', 'credit', '4000', true],

                    ['5000', 'Expenses', 'expense', 'debit', null, false],
                    ['5100', 'Cost of Goods Sold', 'expense', 'debit', '5000', true],
                    ['5200', 'Sales Returns and Allowances', 'expense', 'debit', '5000', true],
                    ['5210', 'Loyalty Points Discount', 'expense', 'debit', '5000', true],
                    ['5300', 'Purchase Returns', 'expense', 'credit', '5000', true],
                    ['5400', 'Operating Expenses', 'expense', 'debit', '5000', false],
                    ['5410', 'Rent Expense', 'expense', 'debit', '5400', true],
                    ['5420', 'Salary and Wages', 'expense', 'debit', '5400', true],
                    ['5430', 'Electricity and Utilities', 'expense', 'debit', '5400', true],
                    ['5440', 'Internet and Telephone', 'expense', 'debit', '5400', true],
                    ['5450', 'Repairs and Maintenance', 'expense', 'debit', '5400', true],
                    ['5460', 'Transportation and Delivery', 'expense', 'debit', '5400', true],
                    ['5470', 'Bank and Payment Gateway Charges', 'expense', 'debit', '5400', true],
                    ['5480', 'Expired / Damaged Stock Expense', 'expense', 'debit', '5400', true],
                    ['5490', 'Miscellaneous Expense', 'expense', 'debit', '5400', true],
                    ['5495', 'Round Off', 'expense', 'debit', '5400', true],
                    ['5500', 'Depreciation Expense', 'expense', 'debit', '5000', true],
                ];

                $ids = [];

                foreach ($accounts as $row) {
                    [$code, $name, $type, $normal, $parentCode, $postable] = $row;

                    $parentId = $parentCode ? ($ids[$parentCode] ?? null) : null;

                    $existing = DB::table('chart_of_accounts')
                        ->where('store_id', $storeId)
                        ->where('account_code', $code)
                        ->first();

                    $values = [
                        'parent_id' => $parentId,
                        'name' => $name,
                        'account_type' => $type,
                        'normal_balance' => $normal,
                        'is_system' => true,
                        'allow_transactions' => $postable,
                        'is_active' => true,
                        'updated_at' => now(),
                    ];

                    if ($existing) {
                        DB::table('chart_of_accounts')->where('id', $existing->id)->update($values);
                        $ids[$code] = $existing->id;
                    } else {
                        $values['store_id'] = $storeId;
                        $values['account_code'] = $code;
                        $values['created_at'] = now();
                        $ids[$code] = DB::table('chart_of_accounts')->insertGetId($values);
                    }
                }

                // Store-level mappings. Cash is intentionally NOT mapped here:
                // each branch gets its own Cash-in-Hand account below.
                $storeMappings = [
                    'bank' => '1121',
                    'upi_clearing' => '1130',
                    'accounts_receivable' => '1140',
                    'inventory' => '1150',
                    'input_cgst' => '1160',
                    'input_sgst' => '1170',
                    'input_igst' => '1180',
                    'supplier_advances' => '1190',
                    'accounts_payable' => '2110',
                    'output_cgst' => '2120',
                    'output_sgst' => '2130',
                    'output_igst' => '2140',
                    'customer_advances' => '2150',
                    'sales_revenue' => '4100',
                    'other_income' => '4200',
                    'cogs' => '5100',
                    'sales_returns' => '5200',
                    'purchase_returns' => '5300',
                    'rent_expense' => '5410',
                    'salary_expense' => '5420',
                    'utilities_expense' => '5430',
                    'internet_expense' => '5440',
                    'repairs_expense' => '5450',
                    'transport_expense' => '5460',
                    'gateway_charges' => '5470',
                    'expired_stock_expense' => '5480',
                    'misc_expense' => '5490',
                    'opening_balance_suspense' => '3400',
                    'online_receipts' => '1121',   // can be remapped to 1130 (UPI clearing) later
                    'loyalty_discount' => '5210',
                    'round_off' => '5495',
                ];

                foreach ($storeMappings as $key => $code) {
                    $this->saveMapping($storeId, null, 'store', $key, $ids[$code]);
                }

                // Create a distinct cash ledger for every branch in this store.
                $branches = DB::table('branches')->where('store_id', $storeId)->orderBy('id')->get();

                foreach ($branches as $branch) {
                    $cashCode = '1110-B'.$branch->id;
                    $cashName = 'Cash in Hand - '.$branch->name;

                    $cash = DB::table('chart_of_accounts')
                        ->where('store_id', $storeId)
                        ->where('account_code', $cashCode)
                        ->first();

                    $cashValues = [
                        'parent_id' => $ids['1110'],
                        'name' => $cashName,
                        'account_type' => 'asset',
                        'normal_balance' => 'debit',
                        'is_system' => true,
                        'allow_transactions' => true,
                        'is_active' => true,
                        'updated_at' => now(),
                    ];

                    if ($cash) {
                        DB::table('chart_of_accounts')->where('id', $cash->id)->update($cashValues);
                        $cashId = $cash->id;
                    } else {
                        $cashValues['store_id'] = $storeId;
                        $cashValues['account_code'] = $cashCode;
                        $cashValues['created_at'] = now();
                        $cashId = DB::table('chart_of_accounts')->insertGetId($cashValues);
                    }

                    $this->saveMapping(
                        $storeId,
                        $branch->id,
                        'branch:'.$branch->id,
                        'cash',
                        $cashId
                    );
                }
            });
        });
    }

    private function saveMapping(
        int $storeId,
        ?int $branchId,
        string $scopeKey,
        string $mappingKey,
        int $accountId
    ): void {
        DB::table('account_mappings')->updateOrInsert(
            [
                'store_id' => $storeId,
                'scope_key' => $scopeKey,
                'mapping_key' => $mappingKey,
            ],
            [
                'branch_id' => $branchId,
                'account_id' => $accountId,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
    }
}
