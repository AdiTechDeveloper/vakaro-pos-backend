<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_bill_wallet_payment_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_bill_id')->constrained()->cascadeOnDelete();
            $table->string('idempotency_key');
            $table->timestamps();

            $table->unique(
                ['sales_bill_id', 'idempotency_key'],
                'sales_bill_wallet_payment_requests_bill_key_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_bill_wallet_payment_requests');
    }
};
