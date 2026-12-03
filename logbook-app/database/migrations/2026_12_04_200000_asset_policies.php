<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0039 phase A3, additive: acceptable-use and asset policies (brief §19).
 *
 * - log_asset_policies: one policy (title, topic, audience).
 * - log_asset_policy_versions: its versions; a published version is never
 *   edited, a new one supersedes it. At most one draft at a time.
 * - log_policy_acknowledgements: who acknowledged which version, when and
 *   how (in the app, or a signed paper form recorded by an officer).
 *   Rows reference the version, so a new version keeps the old history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_asset_policies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('title', 200);
            $table->string('topic', 24)->default('other');
            // everyone, or the departments listed (Central's ids).
            $table->string('audience', 12)->default('everyone');
            $table->json('department_ids')->nullable();
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestampTz('archived_at')->nullable();
            $table->timestamps();
            TenantSchema::key($table);
            $table->index(['organization_id', 'archived_at']);
        });

        Schema::create('log_asset_policy_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('policy_id');
            $table->unsignedInteger('version');
            $table->text('content');
            $table->string('change_note', 500)->nullable();
            $table->date('effective_from');
            // draft, published, superseded.
            $table->string('status', 12)->default('draft');
            $table->foreignUuid('created_by')->constrained('users');
            $table->foreignUuid('published_by')->nullable()->constrained('users');
            $table->timestampTz('published_at')->nullable();
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'policy_id', 'log_asset_policies');
            $table->unique(['organization_id', 'policy_id', 'version']);
        });

        Schema::create('log_policy_acknowledgements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('policy_id');
            $table->uuid('policy_version_id');
            // user (a member, by account) or person (a profile without a login).
            $table->string('holder_type', 8);
            $table->uuid('holder_id');
            $table->timestampTz('acknowledged_at');
            // in_app, or paper (a signed form recorded by an officer).
            $table->string('method', 8);
            $table->foreignUuid('recorded_by')->constrained('users');
            $table->string('note', 500)->nullable();
            $table->timestampTz('created_at')->nullable();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'policy_id', 'log_asset_policies');
            TenantSchema::foreign($table, 'policy_version_id', 'log_asset_policy_versions');
            $table->unique(['organization_id', 'policy_version_id', 'holder_type', 'holder_id'], 'log_policy_ack_once');
            $table->index(['organization_id', 'holder_type', 'holder_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE log_asset_policies ADD CONSTRAINT log_asset_policies_audience_check CHECK (audience IN ('everyone', 'departments'))");
            DB::statement("ALTER TABLE log_asset_policy_versions ADD CONSTRAINT log_asset_policy_versions_status_check CHECK (status IN ('draft', 'published', 'superseded'))");
            // One draft and one published version at a time per policy.
            DB::statement("CREATE UNIQUE INDEX log_asset_policy_versions_one_draft ON log_asset_policy_versions (policy_id) WHERE status = 'draft'");
            DB::statement("CREATE UNIQUE INDEX log_asset_policy_versions_one_published ON log_asset_policy_versions (policy_id) WHERE status = 'published'");
            DB::statement("ALTER TABLE log_policy_acknowledgements ADD CONSTRAINT log_policy_ack_holder_check CHECK (holder_type IN ('user', 'person'))");
            DB::statement("ALTER TABLE log_policy_acknowledgements ADD CONSTRAINT log_policy_ack_method_check CHECK (method IN ('in_app', 'paper'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('log_policy_acknowledgements');
        Schema::dropIfExists('log_asset_policy_versions');
        Schema::dropIfExists('log_asset_policies');
    }
};
