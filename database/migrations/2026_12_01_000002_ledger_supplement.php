<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Idempotency key, e.g. "sales_bill:123:sale" or "sales_bill_payment:55".
        // Nullable unique: manual journals may have no key.
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->string('posting_key', 120)->nullable()->after('entry_number');
            $table->unique(['store_id', 'posting_key'], 'journal_store_posting_key_uq');
        });

        Schema::create('ledger_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->unique();
            $table->date('start_date')->nullable();
            $table->timestamp('opening_posted_at')->nullable();
            $table->timestamps();

            $table->foreign('store_id')->references('id')->on('stores')->onDelete('cascade');
        });

        Schema::create('ledger_posting_failures', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('posting_key', 120);
            $table->text('error');
            $table->unsignedInteger('attempts')->default(1);
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->foreign('store_id')->references('id')->on('stores')->onDelete('cascade');
            $table->unique(['store_id', 'posting_key'], 'ledger_fail_key_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_posting_failures');
        Schema::dropIfExists('ledger_settings');
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropUnique('journal_store_posting_key_uq');
            $table->dropColumn('posting_key');
        });
    }
};