<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0040 O5 (brief §22): verification by branch and subcategory as well
 * as place (an office or store, including what is assigned to it),
 * department, category and custodian; each item keeps the expected branch,
 * assignment and accountable custodian, and the branch it was actually
 * found in, with an optional photo. Findings are still resolved by an
 * authorized person; nothing is overwritten by the count itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_verifications', function (Blueprint $table) {
            $table->uuid('branch_id')->nullable();
            $table->uuid('subcategory_id')->nullable();
            TenantSchema::foreign($table, 'branch_id', 'log_branches');
            TenantSchema::foreign($table, 'subcategory_id', 'log_resource_subcategories');
        });
        Schema::table('log_verification_items', function (Blueprint $table) {
            $table->uuid('expected_branch_id')->nullable();
            $table->string('expected_assignment', 16)->nullable();
            $table->string('expected_custodian', 200)->nullable();
            $table->uuid('seen_branch_id')->nullable();
            $table->string('photo_path', 300)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('log_verification_items', function (Blueprint $table) {
            $table->dropColumn(['expected_branch_id', 'expected_assignment', 'expected_custodian', 'seen_branch_id', 'photo_path']);
        });
        Schema::table('log_verifications', function (Blueprint $table) {
            $table->dropForeign('log_verifications_branch_id_tenant_fk');
            $table->dropForeign('log_verifications_subcategory_id_tenant_fk');
            $table->dropColumn(['branch_id', 'subcategory_id']);
        });
    }
};
