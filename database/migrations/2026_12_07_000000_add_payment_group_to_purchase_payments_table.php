<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_payments', function (Blueprint $table) {
            // One value shared by every row created by a single "Pay Now" action from the
            // supplier screen (a payment can be split across cash/online/bank and across bills).
            $table->string('payment_group', 40)->nullable()->after('reference')->index();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_payments', function (Blueprint $table) {
            $table->dropIndex(['payment_group']);
            $table->dropColumn('payment_group');
        });
    }
};