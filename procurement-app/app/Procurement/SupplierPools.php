<?php

namespace App\Procurement;

use App\Models\User;
use App\Models\Workspace;
use App\Procurement\Models\SourcingEvent;
use App\Procurement\Models\Supplier;
use App\Procurement\Models\SupplierContact;
use App\Procurement\Models\SupplierDocument;
use App\Procurement\Models\SupplierDocumentType;
use App\Procurement\Models\SupplierPool;
use App\Procurement\Models\SupplierPoolMember;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dynamic supplier pools (ADR-0044 Phase 5). A pool stays open for
 * applications for its whole life; staff admit or reject each applicant
 * against the published criteria and required documents. A sourcing event
 * drawn on a pool invites its admitted members and nobody else. Pools are
 * used only once the organization has approved them (dps_enabled).
 */
final class SupplierPools
{
    public static function enabled(): bool
    {
        return (bool) Workspace::settings()->dps_enabled;
    }

    /** @param  array<string, mixed>  $data  name, category_id, description, admission_criteria, required_document_types, status, valid_until */
    public static function save(?SupplierPool $pool, array $data, User $by): SupplierPool
    {
        self::requireEnabled();

        return DB::transaction(function () use ($pool, $data, $by) {
            $model = $pool ?? new SupplierPool(['created_by' => $by->id]);
            $before = $pool?->only(['name', 'status', 'admission_criteria', 'valid_until']);
            $model->fill([
                'name' => trim((string) $data['name']),
                'category_id' => ($data['category_id'] ?? null) ?: null,
                'description' => ($data['description'] ?? null) ?: null,
                'admission_criteria' => trim((string) $data['admission_criteria']),
                'required_document_types' => array_values(array_filter((array) ($data['required_document_types'] ?? []))) ?: null,
                'status' => $data['status'] ?? $model->status ?? 'open',
                'valid_until' => ($data['valid_until'] ?? null) ?: null,
            ])->save();
            AuditTrail::record($pool === null ? 'pool.created' : 'pool.updated', $model, $by, ['before' => $before]);

            return $model;
        });
    }

    /** A supplier applies (from the portal, or staff on its behalf). A rejected or withdrawn supplier may apply again. */
    public static function apply(SupplierPool $pool, Supplier $supplier, ?string $note, User $by): SupplierPoolMember
    {
        self::requireEnabled();
        if (! $pool->takesApplications()) {
            throw ValidationException::withMessages(['pool' => 'This pool is not taking applications.']);
        }
        if ($supplier->status === 'blacklisted') {
            throw ValidationException::withMessages(['pool' => 'This supplier may not apply.']);
        }

        return DB::transaction(function () use ($pool, $supplier, $note, $by) {
            $member = SupplierPoolMember::query()->lockForUpdate()->firstOrNew(['pool_id' => $pool->id, 'supplier_id' => $supplier->id]);
            if ($member->exists && in_array($member->status, ['applied', 'admitted', 'suspended'], true)) {
                throw ValidationException::withMessages(['pool' => "Already {$member->status} in this pool."]);
            }
            $member->fill([
                'status' => 'applied', 'application_note' => $note ?: null, 'applied_by' => $by->id, 'applied_at' => now(),
                'decided_by' => null, 'decided_at' => null, 'decision_note' => null,
            ])->save();
            AuditTrail::record('pool.applied', $pool, $by, ['supplier' => $supplier->name]);
            Notifications::later(Notices::class, 'poolApplication', [$pool->id, $supplier->id]);

            return $member;
        });
    }

    /**
     * Admit, reject or suspend a member. Admission needs the pool's required
     * documents verified and in date, and a decider who is not the supplier.
     */
    public static function decide(SupplierPoolMember $member, string $decision, ?string $note, User $by): void
    {
        self::requireEnabled();
        $allowed = ['admitted' => ['applied', 'suspended'], 'rejected' => ['applied'], 'suspended' => ['admitted']];
        if (! isset($allowed[$decision]) || ! in_array($member->status, $allowed[$decision], true)) {
            throw ValidationException::withMessages(['decision' => "A {$member->status} member cannot be {$decision}."]);
        }
        if ($decision !== 'admitted' && trim((string) $note) === '') {
            throw ValidationException::withMessages(['note' => 'Give the reason; the supplier is told.']);
        }
        $supplier = $member->supplier;
        if (SupplierContact::query()->where('supplier_id', $supplier->id)->where('user_id', $by->id)->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['decision' => 'You are a contact of this supplier: someone else decides.']);
        }
        if ($decision === 'admitted') {
            if ($supplier->status !== 'active') {
                throw ValidationException::withMessages(['decision' => "{$supplier->name} is not active."]);
            }
            if (Workspace::settings()->require_qualification && ! $supplier->isQualified()) {
                throw ValidationException::withMessages(['decision' => "{$supplier->name} is not qualified."]);
            }
            $missing = self::missingDocuments($member->pool, $supplier);
            if ($missing !== []) {
                throw ValidationException::withMessages(['decision' => 'Missing or unverified: '.implode(', ', $missing).'.']);
            }
        }

        DB::transaction(function () use ($member, $decision, $note, $by, $supplier) {
            $member->fill(['status' => $decision, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note ?: null])->save();
            AuditTrail::record('pool.'.$decision, $member->pool, $by, ['supplier' => $supplier->name, 'note' => $note]);
            Notifications::later(SupplierNotices::class, 'poolDecided', [$supplier->id, $member->pool->name, $decision]);
        });
    }

    /** The supplier leaves the pool. */
    public static function withdraw(SupplierPoolMember $member, User $by): void
    {
        if (! in_array($member->status, ['applied', 'admitted', 'suspended'], true)) {
            throw ValidationException::withMessages(['pool' => 'Not a member.']);
        }
        DB::transaction(function () use ($member, $by) {
            $member->fill(['status' => 'withdrawn', 'decided_by' => $by->id, 'decided_at' => now()])->save();
            AuditTrail::record('pool.withdrawn', $member->pool, $by, ['supplier' => $member->supplier->name]);
        });
    }

    /**
     * Names of the pool's required document types the supplier does not hold verified and in date.
     *
     * @return list<string>
     */
    public static function missingDocuments(SupplierPool $pool, Supplier $supplier): array
    {
        $required = (array) ($pool->required_document_types ?? []);
        if ($required === []) {
            return [];
        }
        $today = CarbonImmutable::today();
        $held = SupplierDocument::query()->with('type')->where('supplier_id', $supplier->id)->where('status', '!=', 'superseded')
            ->whereIn('type_id', $required)->get()->keyBy('type_id');
        $names = SupplierDocumentType::query()->whereIn('id', $required)->pluck('name', 'id');
        $missing = [];
        foreach ($required as $typeId) {
            if (! in_array(SupplierDocuments::state($held->get($typeId), $today), ['verified', 'expiring'], true)) {
                $missing[] = (string) ($names[$typeId] ?? 'a document');
            }
        }

        return $missing;
    }

    /** Draw a draft event on a pool, or stop drawing on one. */
    public static function useFor(SourcingEvent $event, ?string $poolId, User $by): void
    {
        if ($event->status !== 'draft') {
            throw ValidationException::withMessages(['pool_id' => 'The pool is chosen while the event is a draft.']);
        }
        if ($poolId !== null) {
            self::requireEnabled();
            $pool = SupplierPool::query()->findOrFail($poolId);
            if ($pool->status !== 'open') {
                throw ValidationException::withMessages(['pool_id' => 'This pool is closed.']);
            }
        }
        DB::transaction(function () use ($event, $poolId, $by) {
            $event->forceFill(['pool_id' => $poolId])->save();
            if ($poolId !== null) {
                // Anyone invited earlier who is not an admitted member drops out.
                $members = self::admitted($poolId);
                $event->invited()->detach($event->invited()->whereNotIn('suppliers.id', $members)->pluck('suppliers.id')->all());
            }
            AuditTrail::record('sourcing.pool', $event, $by, ['pool' => $poolId]);
        });
    }

    /** A pool's event competes among admitted members only. */
    public static function requireMember(SourcingEvent $event, Supplier $supplier, string $field = 'supplier_id'): void
    {
        if ($event->pool_id !== null && ! in_array($supplier->id, self::admitted($event->pool_id), true)) {
            throw ValidationException::withMessages([$field => "{$supplier->name} is not an admitted member of this event's pool."]);
        }
    }

    /** On issue, invite every admitted member that may compete. */
    public static function inviteMembers(SourcingEvent $event): void
    {
        if ($event->pool_id === null) {
            return;
        }
        $invited = $event->invited()->pluck('suppliers.id')->all();
        $qualification = (bool) Workspace::settings()->require_qualification;
        $suppliers = Supplier::query()->whereIn('id', self::admitted($event->pool_id))->whereNotIn('id', $invited)->where('status', 'active')->get();
        foreach ($suppliers as $supplier) {
            if ($qualification && ! $supplier->isQualified()) {
                continue;
            }
            $event->invited()->attach($supplier->id, ['id' => (string) str()->uuid7(), 'organization_id' => $event->organization_id]);
        }
    }

    /** @return list<string> */
    public static function admitted(string $poolId): array
    {
        return array_values(SupplierPoolMember::query()->where('pool_id', $poolId)->where('status', 'admitted')->pluck('supplier_id')->map(fn ($id) => (string) $id)->all());
    }

    private static function requireEnabled(): void
    {
        if (! self::enabled()) {
            throw ValidationException::withMessages(['pool' => 'Supplier pools are not switched on for this organization.']);
        }
    }
}
