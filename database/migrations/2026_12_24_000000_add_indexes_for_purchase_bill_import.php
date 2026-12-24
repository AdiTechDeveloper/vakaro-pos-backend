<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Purchase bill save har bill / line par inhi columns me dhundhta hai. Index ke bina hazaaron
// bills ke import me har agla bill aur dheema hota jaata hai.
return new class extends Migration
{
    private const INDEXES = [
        'pb_supplier_bill_no_idx' => ['purchase_bills', ['supplier_id', 'bill_no']],
        'pb_store_branch_inward_idx' => ['purchase_bills', ['store_id', 'branch_id', 'inward_sequence']],
        'inv_batch_barcode_idx' => ['inventories', ['batch_barcode']],
    ];

    private function hasIndex(string $table, string $index): bool
    {
        return count(DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$index])) > 0;
    }

    public function up(): void
    {
        foreach (self::INDEXES as $index => [$table, $columns]) {
            if (! $this->hasIndex($table, $index)) {
                Schema::table($table, fn (Blueprint $t) => $t->index($columns, $index));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $index => [$table]) {
            if ($this->hasIndex($table, $index)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex($index));
            }
        }
    }
};
