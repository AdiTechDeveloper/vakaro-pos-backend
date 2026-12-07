<?php

namespace App\Services\Ledger;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class AccountResolver
{
    private array $cache = [];

    /** Resolve a store-level mapping key to a chart_of_accounts id. */
    public function account(int $storeId, string $key): int
    {
        return $this->lookup($storeId, 'store', $key);
    }

    /** Cash-in-hand account of one branch (created on first use). */
    public function cash(int $storeId, int $branchId): int
    {
        $scope = 'branch:' . $branchId;
        $cacheKey = "$storeId|$scope|cash";
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $existing = DB::table('account_mappings')
            ->where(['store_id' => $storeId, 'scope_key' => $scope, 'mapping_key' => 'cash'])
            ->value('account_id');

        if (!$existing) {
            $existing = $this->createBranchCash($storeId, $branchId, $scope);
        }

        return $this->cache[$cacheKey] = (int) $existing;
    }

    /** Cash method goes to branch cash; every other method goes to the online/bank account. */
    public function forPaymentMethod(int $storeId, int $branchId, ?string $method): int
    {
        return strtolower((string) $method) === 'cash'
            ? $this->cash($storeId, $branchId)
            : $this->account($storeId, 'online_receipts');
    }

    /** Expense account for a category; falls back to Miscellaneous Expense. */
    public function expense(int $storeId, int $categoryId): int
    {
        $id = DB::table('account_mappings')
            ->where(['store_id' => $storeId, 'scope_key' => 'store', 'mapping_key' => 'expense_category:' . $categoryId])
            ->value('account_id');

        return (int) ($id ?: $this->account($storeId, 'misc_expense'));
    }

    private function lookup(int $storeId, string $scope, string $key): int
    {
        $cacheKey = "$storeId|$scope|$key";
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $id = DB::table('account_mappings')
            ->where(['store_id' => $storeId, 'scope_key' => $scope, 'mapping_key' => $key])
            ->value('account_id');

        if (!$id) {
            throw new RuntimeException("Ledger mapping '{$key}' is missing for store {$storeId}. Run the ChartOfAccountsSeeder.");
        }

        return $this->cache[$cacheKey] = (int) $id;
    }

    private function createBranchCash(int $storeId, int $branchId, string $scope): int
    {
        $parentId = DB::table('chart_of_accounts')
            ->where(['store_id' => $storeId, 'account_code' => '1110'])->value('id');

        if (!$parentId) {
            throw new RuntimeException("Chart of accounts is not seeded for store {$storeId}.");
        }

        $name = DB::table('branches')->where('id', $branchId)->value('name') ?? ('Branch ' . $branchId);

        $accountId = DB::table('chart_of_accounts')->insertGetId([
            'store_id' => $storeId,
            'parent_id' => $parentId,
            'account_code' => '1110-B' . $branchId,
            'name' => 'Cash in Hand - ' . $name,
            'account_type' => 'asset',
            'normal_balance' => 'debit',
            'is_system' => true,
            'allow_transactions' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('account_mappings')->updateOrInsert(
            ['store_id' => $storeId, 'scope_key' => $scope, 'mapping_key' => 'cash'],
            ['branch_id' => $branchId, 'account_id' => $accountId, 'created_at' => now(), 'updated_at' => now()]
        );

        return $accountId;
    }
}