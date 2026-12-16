<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0044 Phases 5–7.
 *
 * Phase 5, dynamic supplier pools: pools stay open for applications;
 * admitted members are the only suppliers a pool's competitions invite.
 * Using pools at all needs the organization's approval (dps_enabled).
 *
 * Phase 6, frameworks (long-term arrangements) and demand aggregation:
 * an agreement with one supplier for a product range (items, accessories,
 * services, recommended defaults, configuration attributes) at fixed
 * prices, within dates and an optional ceiling; orders are called off
 * against it. sourcing_event_requisitions joins further approved
 * requisitions to one event, so recurring demand is bought together.
 *
 * Phase 7, reverse auctions: a timed round of price-only bids among the
 * suppliers whose offers passed evaluation, with a minimum decrement and an
 * extension against last-second bids. procurement_categories.sensitive
 * keeps price-only buying (and auctions) away from quality-critical goods.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->boolean('dps_enabled')->default(false);
        });
        Schema::table('procurement_categories', function (Blueprint $table) {
            $table->boolean('sensitive')->default(false);
        });

        Schema::create('supplier_pools', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('name');
            $table->uuid('category_id')->nullable();
            $table->text('description')->nullable();
            $table->text('admission_criteria');
            // Document types an applicant must hold verified and in date.
            $table->json('required_document_types')->nullable();
            // open (taking applications) or closed.
            $table->string('status', 16)->default('open');
            $table->date('valid_until')->nullable();
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'category_id', 'procurement_categories');
        });

        Schema::create('supplier_pool_members', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('pool_id');
            $table->uuid('supplier_id');
            // applied, admitted, rejected, suspended or withdrawn.
            $table->string('status', 16);
            $table->text('application_note')->nullable();
            $table->foreignUuid('applied_by')->nullable()->constrained('users');
            $table->timestampTz('applied_at')->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('users');
            $table->timestampTz('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'pool_id', 'supplier_pools');
            TenantSchema::foreign($table, 'supplier_id', 'suppliers');
            $table->unique(['pool_id', 'supplier_id']);
        });

        Schema::table('sourcing_events', function (Blueprint $table) {
            $table->uuid('pool_id')->nullable();
            TenantSchema::foreign($table, 'pool_id', 'supplier_pools');
            // Phase 7.
            $table->string('auction_status', 12)->nullable();
            $table->timestampTz('auction_starts_at')->nullable();
            $table->timestampTz('auction_ends_at')->nullable();
            // Minimum improvement on the supplier's own last bid, in basis points (100 = 1%).
            $table->unsignedSmallInteger('auction_decrement_bp')->nullable();
            $table->unsignedSmallInteger('auction_extension_minutes')->nullable();
            // What a bidder sees: rank (their position) or best (also the best price).
            $table->string('auction_shows', 8)->nullable();
        });

        Schema::create('sourcing_event_requisitions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('sourcing_event_id');
            $table->uuid('requisition_id');
            $table->timestampTz('created_at');
            TenantSchema::foreign($table, 'sourcing_event_id', 'sourcing_events');
            TenantSchema::foreign($table, 'requisition_id', 'requisitions');
            $table->unique(['sourcing_event_id', 'requisition_id']);
        });

        Schema::create('framework_agreements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('number', 24);
            $table->string('title');
            $table->uuid('supplier_id');
            $table->uuid('category_id')->nullable();
            $table->uuid('sourcing_event_id')->nullable();
            $table->char('currency', 3);
            $table->date('starts_on');
            $table->date('ends_on');
            // The most that may be ordered under it, in its currency; null for no ceiling.
            $table->bigInteger('ceiling_minor')->nullable();
            $table->text('terms')->nullable();
            // draft, active, expired or terminated.
            $table->string('status', 16);
            $table->text('status_reason')->nullable();
            $table->foreignUuid('created_by')->constrained('users');
            $table->foreignUuid('activated_by')->nullable()->constrained('users');
            $table->timestampTz('activated_at')->nullable();
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'supplier_id', 'suppliers');
            TenantSchema::foreign($table, 'category_id', 'procurement_categories');
            TenantSchema::foreign($table, 'sourcing_event_id', 'sourcing_events');
            $table->unique(['organization_id', 'number']);
        });

        Schema::create('framework_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('framework_agreement_id');
            $table->unsignedSmallInteger('line_no');
            // goods or service (as order lines).
            $table->string('kind', 8);
            // product, accessory, consumable, installation, training or service.
            $table->string('item_type', 16);
            $table->string('description');
            $table->text('specification')->nullable();
            $table->string('unit', 32)->nullable();
            $table->bigInteger('unit_price_minor');
            // Configuration attributes (power: "2 kW", head: "60 m"…), for comparing and choosing.
            $table->json('attributes')->nullable();
            // An accessory or service of another item of the agreement.
            $table->uuid('parent_item_id')->nullable();
            // Part of the recommended default package.
            $table->boolean('recommended')->default(false);
            $table->boolean('active')->default(true);
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'framework_agreement_id', 'framework_agreements');
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->uuid('framework_agreement_id')->nullable();
            TenantSchema::foreign($table, 'framework_agreement_id', 'framework_agreements');
        });

        Schema::create('auction_bids', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('sourcing_event_id');
            $table->uuid('quotation_id');
            $table->uuid('supplier_id');
            // In the offer's currency, and in the workspace currency for ranking.
            $table->bigInteger('total_minor');
            $table->bigInteger('total_base_minor');
            $table->foreignUuid('placed_by')->constrained('users');
            $table->timestampTz('placed_at', 6);
            TenantSchema::foreign($table, 'sourcing_event_id', 'sourcing_events');
            TenantSchema::foreign($table, 'quotation_id', 'quotations');
            TenantSchema::foreign($table, 'supplier_id', 'suppliers');
            $table->index(['sourcing_event_id', 'supplier_id', 'placed_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE supplier_pools ADD CONSTRAINT supplier_pools_status_check CHECK (status IN ('open', 'closed'));
                ALTER TABLE supplier_pool_members ADD CONSTRAINT supplier_pool_members_status_check CHECK (status IN ('applied', 'admitted', 'rejected', 'suspended', 'withdrawn'));
                ALTER TABLE framework_agreements ADD CONSTRAINT framework_agreements_status_check CHECK (status IN ('draft', 'active', 'expired', 'terminated'));
                ALTER TABLE framework_agreements ADD CONSTRAINT framework_agreements_dates_check CHECK (ends_on >= starts_on AND (ceiling_minor IS NULL OR ceiling_minor > 0));
                ALTER TABLE framework_items ADD CONSTRAINT framework_items_price_check CHECK (unit_price_minor >= 0);
                ALTER TABLE sourcing_events ADD CONSTRAINT sourcing_events_auction_check CHECK (auction_status IS NULL OR auction_status IN ('scheduled', 'running', 'closed', 'cancelled'));
                ALTER TABLE auction_bids ADD CONSTRAINT auction_bids_amount_check CHECK (total_minor > 0 AND total_base_minor > 0);
                -- A bid is a record of what was offered and when: never changed.
                CREATE OR REPLACE FUNCTION procurement_auction_bids_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'auction bids are append-only';
                END;
                $$ LANGUAGE plpgsql;
                CREATE TRIGGER procurement_auction_bids_append_only BEFORE UPDATE OR DELETE ON auction_bids FOR EACH ROW EXECUTE FUNCTION procurement_auction_bids_append_only();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS procurement_auction_bids_append_only ON auction_bids; DROP FUNCTION IF EXISTS procurement_auction_bids_append_only(); ALTER TABLE sourcing_events DROP CONSTRAINT IF EXISTS sourcing_events_auction_check;');
        }
        Schema::dropIfExists('auction_bids');
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropForeign('purchase_orders_framework_agreement_id_tenant_fk');
            $table->dropColumn('framework_agreement_id');
        });
        Schema::dropIfExists('framework_items');
        Schema::dropIfExists('framework_agreements');
        Schema::dropIfExists('sourcing_event_requisitions');
        Schema::table('sourcing_events', function (Blueprint $table) {
            $table->dropForeign('sourcing_events_pool_id_tenant_fk');
            $table->dropColumn(['pool_id', 'auction_status', 'auction_starts_at', 'auction_ends_at', 'auction_decrement_bp', 'auction_extension_minutes', 'auction_shows']);
        });
        Schema::dropIfExists('supplier_pool_members');
        Schema::dropIfExists('supplier_pools');
        Schema::table('procurement_categories', fn (Blueprint $table) => $table->dropColumn('sensitive'));
        Schema::table('workspaces', fn (Blueprint $table) => $table->dropColumn('dps_enabled'));
    }
};
