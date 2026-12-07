<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chart_of_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('account_code', 30);
            $table->string('name', 150);
            $table->enum('account_type', ['asset', 'liability', 'equity', 'income', 'expense']);
            $table->enum('normal_balance', ['debit', 'credit']);
            $table->boolean('is_system')->default(false);
            $table->boolean('allow_transactions')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->foreign('store_id')->references('id')->on('stores')->onDelete('cascade');
            $table->foreign('parent_id')->references('id')->on('chart_of_accounts')->onDelete('restrict');
            $table->unique(['store_id', 'account_code'], 'coa_store_code_uq');
            $table->index(['store_id', 'account_type', 'is_active'], 'coa_store_type_idx');
            $table->index(['store_id', 'parent_id'], 'coa_parent_idx');
        });

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('entry_number', 40);
            $table->date('entry_date');
            $table->string('voucher_type', 40)->default('journal');
            $table->string('reference_type', 100)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('narration', 500)->nullable();
            $table->enum('status', ['draft', 'posted', 'reversed'])->default('draft');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->unsignedBigInteger('reversed_entry_id')->nullable();
            $table->timestamps();

            $table->foreign('store_id')->references('id')->on('stores')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('restrict');
            $table->foreign('created_by')->references('id')->on('users')->onDelete('set null');
            $table->foreign('posted_by')->references('id')->on('users')->onDelete('set null');
            $table->foreign('reversed_entry_id')->references('id')->on('journal_entries')->onDelete('set null');
            $table->unique(['store_id', 'entry_number'], 'journal_store_number_uq');
            $table->index(['store_id', 'entry_date', 'status'], 'journal_store_date_status_idx');
            $table->index(['store_id', 'branch_id', 'entry_date'], 'journal_branch_date_idx');
            $table->index(['reference_type', 'reference_id'], 'journal_reference_idx');
        });

        Schema::create('journal_entry_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('journal_entry_id');
            $table->unsignedBigInteger('account_id');
            $table->string('party_type', 40)->nullable(); // customer, supplier, etc.
            $table->unsignedBigInteger('party_id')->nullable();
            $table->string('description', 255)->nullable();
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
            $table->timestamps();

            $table->foreign('store_id')->references('id')->on('stores')->onDelete('cascade');
            $table->foreign('journal_entry_id')->references('id')->on('journal_entries')->onDelete('cascade');
            $table->foreign('account_id')->references('id')->on('chart_of_accounts')->onDelete('restrict');
            $table->index(['store_id', 'account_id'], 'journal_line_account_idx');
            $table->index(['store_id', 'party_type', 'party_id'], 'journal_line_party_idx');
        });

        Schema::create('account_mappings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('scope_key', 40)->default('store'); // store OR branch:BRANCH_ID
            $table->string('mapping_key', 60);
            $table->unsignedBigInteger('account_id');
            $table->timestamps();

            $table->foreign('store_id')->references('id')->on('stores')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('account_id')->references('id')->on('chart_of_accounts')->onDelete('restrict');
            $table->unique(['store_id', 'scope_key', 'mapping_key'], 'account_mapping_scope_uq');
            $table->index(['store_id', 'branch_id'], 'account_mapping_branch_idx');
        });

        Schema::create('accounting_periods', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('name', 30);
            $table->date('start_date');
            $table->date('end_date');
            $table->enum('status', ['open', 'closed'])->default('open');
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamps();

            $table->foreign('store_id')->references('id')->on('stores')->onDelete('cascade');
            $table->foreign('closed_by')->references('id')->on('users')->onDelete('set null');
            $table->unique(['store_id', 'name'], 'account_period_store_name_uq');
            $table->index(['store_id', 'start_date', 'end_date'], 'account_period_dates_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_periods');
        Schema::dropIfExists('account_mappings');
        Schema::dropIfExists('journal_entry_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('chart_of_accounts');
    }
};
