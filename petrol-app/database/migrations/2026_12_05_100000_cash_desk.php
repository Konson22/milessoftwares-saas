<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The cash desk: who receives attendants' cash on a shift. Attendants hand
 * in to the cashier on duty without choosing a person; a cashier takes the
 * desk from the cash desk page. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->uuid('cashier_user_id')->nullable()->after('opened_by');
            $table->timestamp('cashier_since')->nullable()->after('cashier_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropColumn(['cashier_user_id', 'cashier_since']);
        });
    }
};
