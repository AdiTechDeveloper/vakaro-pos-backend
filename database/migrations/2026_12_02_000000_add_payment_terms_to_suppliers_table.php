<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            // Kitne din ka credit supplier deta hai (0 / null = immediate payment)
            $table->unsignedSmallInteger('credit_days')->nullable()->after('state');
            // Maximum udhaar limit (optional)
            $table->decimal('credit_limit', 14, 2)->nullable()->after('credit_days');
            // Free text: "30 din, 2% cash discount 10 din me" etc.
            $table->string('payment_terms')->nullable()->after('credit_limit');
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn(['credit_days', 'credit_limit', 'payment_terms']);
        });
    }
};