<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Manager ke sensitive kaam (sales return, purchase bill update) ke liye admin ko jane wala OTP.
        Schema::create('approval_otps', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->index();
            $table->unsignedBigInteger('user_id'); // jis manager ne request ki
            $table->string('action', 40);          // sales_return | purchase_bill_update
            $table->unsignedBigInteger('subject_id'); // sales_bills.id / purchase_bills.id
            $table->string('otp_hash', 64);        // plain OTP kabhi store nahi hota
            $table->string('sent_to', 20)->nullable(); // admin ka number (E.164)
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
          $table->timestamp('expires_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->index(['store_id', 'user_id', 'action', 'subject_id'], 'approval_otps_lookup');
        });

        // Admin ka mobile jis par approval OTP jayega (khali ho to stores.phone use hota hai).
        if (! Schema::hasColumn('stores', 'otp_phone')) {
            Schema::table('stores', function (Blueprint $table) {
                $table->string('otp_phone', 20)->nullable()->after('phone');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_otps');

        if (Schema::hasColumn('stores', 'otp_phone')) {
            Schema::table('stores', function (Blueprint $table) {
                $table->dropColumn('otp_phone');
            });
        }
    }
};