<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_returns', function (Blueprint $table) {
            // Cash / online money actually handed back to the customer for this return.
            // NULL = an older return made before this column existed (the dashboard estimates it).
            $table->decimal('cash_refunded', 15, 2)->nullable()->after('refund_type');
        });
    }

    public function down(): void
    {
        Schema::table('sales_returns', function (Blueprint $table) {
            $table->dropColumn('cash_refunded');
        });
    }
};