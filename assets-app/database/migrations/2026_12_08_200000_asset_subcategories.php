<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * ADR-0040 O2, additive (brief §9–§10): two-level classification.
 *
 * - log_resource_categories gains a code, an icon and default
 *   specification fields every subcategory inherits.
 * - log_resource_subcategories: the category's types become records with
 *   a code, description, their own specification fields, maintenance
 *   interval and status. Created here from each category's type names and
 *   from the types assets already use, so every asset gets one.
 * - log_resources.subcategory_id; the free-text type stays (logbooks and
 *   older screens read it) and follows the subcategory's name.
 * - log_allocation_rules.subcategory_id: a rule may apply to one
 *   subcategory only (laptops, not all ICT).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_resource_categories', function (Blueprint $table) {
            $table->string('code', 20)->nullable();
            $table->string('icon', 32)->nullable();
            $table->json('fields')->nullable();
        });

        Schema::create('log_resource_subcategories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('category_id');
            $table->string('name', 60);
            $table->string('code', 20)->nullable();
            $table->string('description', 500)->nullable();
            $table->json('fields')->nullable();
            $table->unsignedSmallInteger('maintenance_interval_days')->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'category_id', 'log_resource_categories');
            $table->unique(['organization_id', 'category_id', 'name']);
        });

        Schema::table('log_resources', function (Blueprint $table) {
            $table->uuid('subcategory_id')->nullable();
            // The field definitions the asset was registered (or reclassified) with: its values stay
            // readable when the category's or subcategory's definitions change later (brief §10).
            $table->json('spec_fields')->nullable();
            TenantSchema::foreign($table, 'subcategory_id', 'log_resource_subcategories');
            $table->index(['organization_id', 'subcategory_id']);
        });

        Schema::table('log_allocation_rules', function (Blueprint $table) {
            $table->uuid('subcategory_id')->nullable();
            TenantSchema::foreign($table, 'subcategory_id', 'log_resource_subcategories');
        });

        // Backfill: one subcategory per type name a category lists or its assets use.
        $now = now();
        foreach (DB::table('log_resource_categories')->get() as $category) {
            $names = json_decode((string) ($category->types ?? '[]'), true) ?: [];
            $used = DB::table('log_resources')->where('organization_id', $category->organization_id)->where('category_id', $category->id)
                ->whereNotNull('type')->distinct()->pluck('type')->all();
            $seen = [];
            $sort = 0;
            foreach ([...$names, ...$used] as $name) {
                $name = mb_substr(trim((string) $name), 0, 60);
                $key = mb_strtolower($name);
                if ($name === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = (string) Str::uuid7();
                DB::table('log_resource_subcategories')->insert([
                    'id' => $seen[$key], 'organization_id' => $category->organization_id, 'category_id' => $category->id,
                    'name' => $name, 'sort' => $sort += 10, 'active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            foreach ($seen as $key => $id) {
                DB::table('log_resources')->where('organization_id', $category->organization_id)->where('category_id', $category->id)
                    ->whereRaw('lower(type) = ?', [$key])->update(['subcategory_id' => $id]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('log_allocation_rules', function (Blueprint $table) {
            $table->dropForeign('log_allocation_rules_subcategory_id_tenant_fk');
            $table->dropColumn('subcategory_id');
        });
        Schema::table('log_resources', function (Blueprint $table) {
            $table->dropForeign('log_resources_subcategory_id_tenant_fk');
            $table->dropIndex(['organization_id', 'subcategory_id']);
            $table->dropColumn(['subcategory_id', 'spec_fields']);
        });
        Schema::dropIfExists('log_resource_subcategories');
        Schema::table('log_resource_categories', function (Blueprint $table) {
            $table->dropColumn(['code', 'icon', 'fields']);
        });
    }
};
