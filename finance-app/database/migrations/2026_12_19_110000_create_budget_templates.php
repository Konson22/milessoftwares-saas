<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reusable budget templates (App\Finance\BudgetTemplates): a donor's budget
 * categories as shares of a total, with an optional ceiling on indirect
 * costs, versioned. New tables only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budget_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('name', 100);
            $table->unsignedSmallInteger('version')->default(1);
            $table->foreignUuid('donor_id')->nullable()->constrained('donors');
            $table->unsignedSmallInteger('indirect_limit_bp')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->unique(['organization_id', 'name', 'version']);
        });

        Schema::create('budget_template_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('budget_template_id')->constrained('budget_templates');
            $table->foreignUuid('account_id')->constrained('accounts');
            $table->string('category', 100);
            $table->unsignedSmallInteger('share_bp');
            $table->boolean('indirect')->default(false);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_template_lines');
        Schema::dropIfExists('budget_templates');
    }
};
