<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The project and cost centre (field office) an advance was requested for, copied from its payment
 * request, so outstanding advances can be reported by them (RFQ 5.11.12). Additive; existing advances
 * take what their request carried.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_advances', function (Blueprint $table) {
            $table->foreignUuid('cost_centre_id')->nullable()->constrained('dimension_values');
            $table->foreignUuid('project_id')->nullable()->constrained('dimension_values');
        });

        DB::table('staff_advances')->orderBy('id')->each(function ($advance) {
            $request = DB::table('payment_requests')->where('id', $advance->payment_request_id)->first(['cost_centre_id', 'project_id']);
            if ($request !== null) {
                DB::table('staff_advances')->where('id', $advance->id)->update(['cost_centre_id' => $request->cost_centre_id, 'project_id' => $request->project_id]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('staff_advances', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cost_centre_id');
            $table->dropConstrainedForeignId('project_id');
        });
    }
};
