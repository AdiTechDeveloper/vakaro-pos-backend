<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per store: when and what to send
        Schema::create('daily_report_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->unique()->constrained('stores')->cascadeOnDelete();

            $table->boolean('is_enabled')->default(false)->index();

            // Shop closing time. The report goes out at this time (+ delay).
            $table->time('closing_time')->default('22:00:00');
            $table->unsignedTinyInteger('send_delay_minutes')->default(0);
            $table->string('timezone', 50)->default('Asia/Kolkata');

            // Days of the week the report is sent (0 = Sunday ... 6 = Saturday). NULL = every day.
            $table->json('send_days')->nullable();

            $table->string('language', 10)->default('en'); // en | hinglish
            $table->boolean('skip_if_no_sales')->default(false);

            // What goes into the message
            $table->boolean('show_profit')->default(true);
            $table->boolean('show_payments')->default(true);
            $table->boolean('show_returns')->default(true);
            $table->boolean('show_expenses')->default(true);
            $table->boolean('show_dues')->default(true);
            $table->boolean('show_top_products')->default(true);
            $table->unsignedTinyInteger('top_products_count')->default(5);
            $table->boolean('show_branch_breakdown')->default(true);

            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        // Who receives the report. branch_id NULL = the combined report of all branches.
        Schema::create('daily_report_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('whatsapp_number', 20);
            $table->boolean('is_active')->default(true);
            $table->boolean('can_see_profit')->default(true);
            $table->timestamps();

            $table->index(['store_id', 'is_active']);
        });

        // Every message that was (or was meant to be) sent
        Schema::create('daily_report_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('recipient_id')->nullable()->index();
            $table->string('recipient_name', 100)->nullable();
            $table->string('whatsapp_number', 20);
            $table->date('report_date');

            $table->string('trigger', 10)->default('auto');   // auto | manual | test
            $table->string('status', 10)->default('pending'); // pending | sent | failed | skipped

            $table->string('provider', 20)->nullable();       // log | http
            $table->string('provider_message_id', 100)->nullable();
            $table->longText('message')->nullable();
            $table->text('error')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);

            // "auto:{recipient}:{date}" so the same report can never be sent twice automatically
            $table->string('dedupe_key', 80)->nullable()->unique();

            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['store_id', 'report_date']);
            $table->index(['store_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_report_logs');
        Schema::dropIfExists('daily_report_recipients');
        Schema::dropIfExists('daily_report_settings');
    }
};