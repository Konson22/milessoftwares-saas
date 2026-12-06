<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * ADR-0041 D7 (Phase 2): structured procurement categories.
 *
 * - procurement_categories: each organization's own category tree
 *   (category → subcategory), goods, services or works, deactivated rather
 *   than deleted. name_key/parent_key make names unique per level.
 * - supplier_categories: which categories a supplier serves.
 * - sourcing_events.category_id: what an event buys (reports, supplier
 *   suggestions).
 *
 * Backfill: every name in the free-text suppliers.categories becomes a
 * category of that name (one per organization, flagged needs_review) and
 * links its suppliers. The text column stays, kept in step, for one release.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('procurement_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('parent_id')->nullable();
            $table->string('name', 120);
            $table->string('name_key', 120);
            // The parent's id, or '' at the top: keeps names unique per level (NULLs are never equal).
            $table->string('parent_key', 36)->default('');
            $table->string('code', 20)->nullable();
            $table->string('kind', 10)->default('goods');
            $table->text('description')->nullable();
            $table->boolean('active')->default(true);
            $table->boolean('needs_review')->default(false);
            $table->unsignedInteger('sort')->default(0);
            $table->timestampsTz();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'parent_id', 'procurement_categories');
            $table->unique(['organization_id', 'parent_key', 'name_key']);
        });

        Schema::create('supplier_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('supplier_id');
            $table->uuid('category_id');
            $table->timestampTz('created_at')->nullable();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'supplier_id', 'suppliers');
            TenantSchema::foreign($table, 'category_id', 'procurement_categories');
            $table->unique(['organization_id', 'supplier_id', 'category_id']);
            $table->index(['organization_id', 'category_id']);
        });

        Schema::table('sourcing_events', function (Blueprint $table) {
            $table->uuid('category_id')->nullable();
            TenantSchema::foreign($table, 'category_id', 'procurement_categories');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared("ALTER TABLE procurement_categories ADD CONSTRAINT procurement_categories_kind_check CHECK (kind IN ('goods', 'services', 'works', 'mixed'))");
        }

        // Backfill from the free text, without losing any of it.
        $made = [];
        foreach (DB::table('suppliers')->whereNotNull('categories')->orderBy('id')->get(['id', 'organization_id', 'categories']) as $supplier) {
            foreach ((array) json_decode((string) $supplier->categories, true) as $name) {
                $name = trim((string) $name);
                if ($name === '') {
                    continue;
                }
                $key = mb_strtolower(preg_replace('/\s+/', ' ', $name) ?? $name);
                $categoryId = $made[$supplier->organization_id][$key] ??= (function () use ($supplier, $name, $key) {
                    $existing = DB::table('procurement_categories')->where('organization_id', $supplier->organization_id)->where('parent_key', '')->where('name_key', $key)->value('id');
                    if ($existing !== null) {
                        return (string) $existing;
                    }
                    $id = (string) Str::uuid7();
                    DB::table('procurement_categories')->insert([
                        'id' => $id, 'organization_id' => $supplier->organization_id, 'name' => mb_substr($name, 0, 120), 'name_key' => mb_substr($key, 0, 120),
                        'parent_key' => '', 'kind' => 'goods', 'needs_review' => true, 'created_at' => now(), 'updated_at' => now(),
                    ]);

                    return $id;
                })();
                DB::table('supplier_categories')->insertOrIgnore([
                    'id' => (string) Str::uuid7(), 'organization_id' => $supplier->organization_id, 'supplier_id' => $supplier->id,
                    'category_id' => $categoryId, 'created_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('sourcing_events', function (Blueprint $table) {
            $table->dropForeign('sourcing_events_category_id_tenant_fk');
            $table->dropColumn('category_id');
        });
        Schema::dropIfExists('supplier_categories');
        Schema::dropIfExists('procurement_categories');
    }
};
