<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Online store par har branch ka apna on/off (POS > Online Settings > Branch status).
 * Default 1 = ON, taaki purani branches jaisi thi waisi khuli rahein.
 *
 * This file ran on dev machines but was never committed, so live had no column and
 * "Close branch" failed with "Branch on/off is not set up yet". The name is kept the same
 * so databases that already ran it skip it; the hasColumn check covers any other copy.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('branches', 'online_enabled')) {
            return;
        }

        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('online_enabled')->default(true);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('branches', 'online_enabled')) {
            return;
        }

        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn('online_enabled');
        });
    }
};
