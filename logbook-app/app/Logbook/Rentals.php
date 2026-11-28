<?php

namespace App\Logbook;

use App\Logbook\Models\AssetReservation;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\RentalAgreement;
use App\Logbook\Models\RentalExtension;
use App\Logbook\Models\RentalItem;
use App\Logbook\Models\RentalParty;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rentals and hire, R1 (ADR-0035): customers and providers, agreements and
 * their assets, reservations against availability, extensions. Operational
 * only: nothing here takes or returns an amount.
 *
 * - Viewed by holders of rentals.view (and the other rental permissions,
 *   reports and audit); kept by holders of rentals.manage.
 * - A draft holds nothing. Reserving checks that no asset on it is on
 *   another reserved or active agreement overlapping the period, and that
 *   none is disposed, retired or inactive; the assets' rows are locked
 *   while it checks, so two reservations cannot both win.
 * - An extension moves the agreed return, is refused if it collides, and
 *   is kept (append-only).
 * - Handover, return, verification and closing come in R2.
 */
final class Rentals
{
    public const VIEW = 'logbook.rentals.view';

    public const MANAGE = 'logbook.rentals.manage';

    public static function views(?Member $member = null): bool
    {
        $member ??= Member::current();
        foreach ([self::VIEW, self::MANAGE, 'logbook.rentals.handover', 'logbook.rentals.close', 'logbook.reports.view', 'logbook.audit.view', 'logbook.manage'] as $permission) {
            if ($member->can($permission)) {
                return true;
            }
        }

        return false;
    }

    public static function manages(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::MANAGE) || $member->can('logbook.manage');
    }

    /** @return Builder<RentalAgreement> */
    public static function visible(): Builder
    {
        abort_unless(self::views(), 403, 'You do not see rentals here.');

        return RentalAgreement::query();
    }

    public static function find(string $id): RentalAgreement
    {
        return self::visible()->findOrFail($id);
    }

    // ---- Customers and providers ----

    /** @param  array<string, mixed>  $data */
    public static function saveParty(?RentalParty $party, array $data, User $by): RentalParty
    {
        abort_unless(self::manages(), 403, 'Only rental managers keep customers and providers.');
        $name = self::text($data['name'] ?? null, 160);
        $kind = is_string($data['kind'] ?? null) ? $data['kind'] : '';
        $errors = [];
        if ($name === null) {
            $errors['name'] = 'Give the name.';
        }
        if (! array_key_exists($kind, RentalParty::KINDS)) {
            $errors['kind'] = 'Choose customer, provider or both.';
        }
        $email = self::text($data['email'] ?? null, 160);
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Give a valid email address, or leave it empty.';
        }
        if ($party !== null && $kind !== $party->kind && $kind !== 'both') {
            $wrong = RentalAgreement::query()->where('party_id', $party->id)->where('direction', $kind === 'customer' ? 'inbound' : 'outbound')->exists();
            if ($wrong) {
                $errors['kind'] = $kind === 'customer'
                    ? 'This party has provided assets to us: keep it a provider or make it both.'
                    : 'This party has hired assets from us: keep it a customer or make it both.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $fields = [
            'kind' => $kind, 'name' => $name,
            'contact_person' => self::text($data['contact_person'] ?? null, 160), 'phone' => self::text($data['phone'] ?? null, 40),
            'email' => $email, 'address' => self::text($data['address'] ?? null, 300), 'reference' => self::text($data['reference'] ?? null, 80),
            'notes' => self::text($data['notes'] ?? null, 5000),
        ];

        return DB::transaction(function () use ($party, $fields, $by) {
            if ($party === null) {
                $party = RentalParty::query()->create([...$fields, 'created_by' => $by->id]);
                AuditTrail::record('rental.party_added', $party, $by, ['kind' => RentalParty::KINDS[$party->kind]]);

                return $party;
            }
            $party->fill($fields);
            $changed = array_keys($party->getDirty());
            $party->save();
            if ($changed !== []) {
                AuditTrail::record('rental.party_changed', $party, $by, ['fields' => $changed]);
            }

            return $party;
        });
    }

    public static function setPartyActive(RentalParty $party, bool $active, User $by): RentalParty
    {
        abort_unless(self::manages(), 403, 'Only rental managers keep customers and providers.');
        if (! $active && RentalAgreement::query()->where('party_id', $party->id)->whereIn('status', ['draft', 'reserved', 'active', 'returned'])->exists()) {
            throw ValidationException::withMessages(['party' => 'This party has agreements in progress. Archive it once they are closed or cancelled.']);
        }
        $party->forceFill(['active' => $active])->save();
        AuditTrail::record($active ? 'rental.party_restored' : 'rental.party_archived', $party, $by);

        return $party;
    }

    // ---- Agreements ----

    /** @param  array<string, mixed>  $data */
    public static function create(array $data, User $by): RentalAgreement
    {
        abort_unless(self::manages(), 403, 'Only rental managers make rental agreements.');
        [$fields, $assets] = self::input($data, null);

        return DB::transaction(function () use ($fields, $assets, $by) {
            $agreement = RentalAgreement::query()->create([
                ...$fields,
                'reference' => References::next(References::RENTALS['sequence'], References::RENTALS['prefix']),
                'created_by' => $by->id,
            ]);
            self::syncItems($agreement, $assets);
            AuditTrail::record('rental.created', $agreement, $by, [
                'direction' => RentalAgreement::DIRECTIONS[$agreement->direction], 'assets' => count($assets),
                'from' => self::local($agreement->starts_at), 'to' => self::local($agreement->ends_at),
            ]);

            return $agreement;
        });
    }

    /** @param  array<string, mixed>  $data */
    public static function update(RentalAgreement $agreement, array $data, User $by): RentalAgreement
    {
        abort_unless(self::manages(), 403, 'Only rental managers change rental agreements.');

        return DB::transaction(function () use ($agreement, $data, $by) {
            $agreement = self::lock($agreement, $data['revision'] ?? null);
            if (! in_array($agreement->status, RentalAgreement::EDITABLE, true)) {
                throw ValidationException::withMessages(['agreement' => 'Only a draft or reserved agreement is changed. Extend one on hire instead.']);
            }
            [$fields, $assets] = self::input($data, $agreement);
            if ($agreement->status === 'reserved') {
                self::mustBeFree($assets, $fields['starts_at'], $fields['ends_at'], $fields['direction'], $agreement);
            }
            $before = ['from' => self::local($agreement->starts_at), 'to' => self::local($agreement->ends_at)];
            $agreement->fill($fields);
            $changed = array_keys($agreement->getDirty());
            $agreement->revision++;
            $agreement->save();
            $itemsChanged = self::syncItems($agreement, $assets);
            self::syncHolds($agreement);
            AuditTrail::record('rental.changed', $agreement, $by, [
                'fields' => $changed, ...$itemsChanged,
                ...(array_intersect($changed, ['starts_at', 'ends_at']) !== [] ? ['before' => $before, 'after' => ['from' => self::local($agreement->starts_at), 'to' => self::local($agreement->ends_at)]] : []),
            ]);

            return $agreement;
        });
    }

    public static function reserve(RentalAgreement $agreement, User $by): RentalAgreement
    {
        abort_unless(self::manages(), 403, 'Only rental managers reserve.');

        return DB::transaction(function () use ($agreement, $by) {
            $agreement = self::lock($agreement, null);
            if ($agreement->status !== 'draft') {
                throw ValidationException::withMessages(['agreement' => 'Only a draft is reserved.']);
            }
            $assets = array_values($agreement->items()->pluck('log_resource_id')->map(fn ($id) => (string) $id)->all());
            if ($assets === []) {
                throw ValidationException::withMessages(['agreement' => 'Add the assets it covers first.']);
            }
            if ($agreement->ends_at->isPast()) {
                throw ValidationException::withMessages(['agreement' => 'Its agreed return has already passed. Change the dates first.']);
            }
            self::mustBeFree($assets, $agreement->starts_at, $agreement->ends_at, $agreement->direction, $agreement);
            $agreement->forceFill(['status' => 'reserved', 'reserved_by' => $by->id, 'reserved_at' => now(), 'revision' => $agreement->revision + 1])->save();
            self::syncHolds($agreement, $by);
            AuditTrail::record('rental.reserved', $agreement, $by, ['assets' => count($assets)]);
            foreach (LogResource::query()->whereIn('id', $assets)->get() as $resource) {
                AuditTrail::record('resource.rental_reserved', $resource, $by, ['rental' => $agreement->reference, 'from' => self::local($agreement->starts_at), 'to' => self::local($agreement->ends_at)]);
            }

            return $agreement;
        });
    }

    public static function cancel(RentalAgreement $agreement, ?string $reason, User $by): RentalAgreement
    {
        abort_unless(self::manages(), 403, 'Only rental managers cancel.');
        $reason = self::text($reason, 2000) ?? throw ValidationException::withMessages(['cancelled_reason' => 'Say why it is cancelled.']);

        return DB::transaction(function () use ($agreement, $reason, $by) {
            $agreement = self::lock($agreement, null);
            if (! in_array($agreement->status, RentalAgreement::EDITABLE, true)) {
                throw ValidationException::withMessages(['agreement' => 'Only a draft or reserved agreement is cancelled; one on hire is returned.']);
            }
            $agreement->forceFill(['status' => 'cancelled', 'cancelled_by' => $by->id, 'cancelled_at' => now(), 'cancelled_reason' => $reason, 'revision' => $agreement->revision + 1])->save();
            self::syncHolds($agreement, $by);
            AuditTrail::record('rental.cancelled', $agreement, $by, ['reason' => $reason]);

            return $agreement;
        });
    }

    public static function extend(RentalAgreement $agreement, mixed $newEnds, ?string $reason, User $by): RentalAgreement
    {
        abort_unless(self::manages(), 403, 'Only rental managers extend agreements.');
        $ends = self::moment($newEnds) ?? throw ValidationException::withMessages(['new_ends_at' => 'Give the new return date and time.']);
        $reason = self::text($reason, 2000) ?? throw ValidationException::withMessages(['reason' => 'Say why it is extended.']);

        return DB::transaction(function () use ($agreement, $ends, $reason, $by) {
            $agreement = self::lock($agreement, null);
            if (! in_array($agreement->status, RentalAgreement::HOLDING, true)) {
                throw ValidationException::withMessages(['new_ends_at' => 'Only a reserved agreement or one on hire is extended.']);
            }
            if ($ends->lte($agreement->starts_at)) {
                throw ValidationException::withMessages(['new_ends_at' => 'The return comes after the start.']);
            }
            if ($ends->eq($agreement->ends_at)) {
                throw ValidationException::withMessages(['new_ends_at' => 'That is already the agreed return.']);
            }
            $assets = array_values($agreement->items()->pluck('log_resource_id')->map(fn ($id) => (string) $id)->all());
            if ($ends->gt($agreement->ends_at)) {
                self::mustBeFree($assets, $agreement->ends_at, $ends, $agreement->direction, $agreement, 'new_ends_at');
            }
            RentalExtension::query()->create([
                'agreement_id' => $agreement->id, 'previous_ends_at' => $agreement->ends_at, 'new_ends_at' => $ends,
                'reason' => $reason, 'extended_by' => $by->id,
            ]);
            $previous = self::local($agreement->ends_at);
            $agreement->forceFill(['ends_at' => $ends, 'revision' => $agreement->revision + 1])->save();
            self::syncHolds($agreement);
            AuditTrail::record('rental.extended', $agreement, $by, ['from' => $previous, 'to' => self::local($ends), 'reason' => $reason]);

            return $agreement;
        });
    }

    // ---- Availability (ADR-0036: the shared holds) ----

    /**
     * Brings the agreement's holds in line with it: one hold per item in
     * log_asset_reservations. Outbound hires are exclusive bookings; an
     * inbound hire is the window the asset is ours to use. Drafts hold
     * nothing; a returned item's hold is completed.
     */
    public static function syncHolds(RentalAgreement $agreement, ?User $by = null): void
    {
        foreach ($agreement->items()->get() as $item) {
            $status = match ($agreement->status) {
                'reserved' => 'confirmed',
                'active' => $item->returned_at !== null ? 'completed' : ($item->handed_over_at !== null ? 'active' : 'confirmed'),
                'returned', 'closed' => 'completed',
                'cancelled' => 'cancelled',
                default => null,
            };
            $exists = AssetReservation::query()->where('source', 'rental')->where('source_id', $item->id)->exists();
            if ($status === null && ! $exists) {
                continue;
            }
            $status ??= 'cancelled';
            AssetAvailability::hold($item->log_resource_id, 'rental', $item->id, [
                'status' => $status,
                'exclusive' => $agreement->direction === 'outbound',
                'starts_at' => $agreement->starts_at,
                'ends_at' => $agreement->ends_at,
                'department_id' => $agreement->department_id,
                'responsible_id' => $agreement->responsible_id,
                'purpose' => "{$agreement->reference} · ".RentalAgreement::DIRECTIONS[$agreement->direction],
                'created_by' => $agreement->reserved_by ?? $agreement->created_by,
                'confirmed_by' => $agreement->reserved_by,
                'confirmed_at' => $agreement->reserved_at,
                ...($status === 'completed' ? ['completed_at' => $item->returned_at ?? now()] : []),
                ...($status === 'cancelled' ? ['cancelled_at' => $agreement->cancelled_at ?? now(), 'cancelled_by' => $agreement->cancelled_by ?? $by?->id, 'cancel_reason' => $agreement->cancelled_reason] : []),
            ]);
            // ADR-0036 phase 4: outbound handovers are in the shared check-out register.
            AssetCheckouts::mirrorRental($agreement, $item, $by);
        }
    }

    /**
     * The ids of the agreement's own holds, left out when it is checked again.
     *
     * @return list<string>
     */
    private static function ownHolds(RentalAgreement $agreement): array
    {
        return array_values(AssetReservation::query()->where('source', 'rental')
            ->whereIn('source_id', $agreement->items()->select('id'))->pluck('id')->map(fn ($id) => (string) $id)->all());
    }

    /**
     * The asset's rental state now, derived: on hire (out or in), reserved
     * next, or null.
     *
     * @return array{state: string, agreement: string, reference: string, until: string}|null
     */
    public static function stateOf(string $resourceId, ?CarbonImmutable $now = null): ?array
    {
        $now ??= CarbonImmutable::now();
        $item = RentalItem::query()->where('log_resource_id', $resourceId)
            ->whereHas('agreement', fn (Builder $q) => $q->where('status', 'active')
                ->orWhere(fn (Builder $r) => $r->where('status', 'reserved')->where('ends_at', '>', $now)))
            ->with('agreement')->get()
            ->sortBy(fn (RentalItem $i) => [$i->agreement->status === 'active' ? 0 : 1, $i->agreement->starts_at->getTimestamp()])
            ->first();
        if ($item === null) {
            return null;
        }
        $a = $item->agreement;
        $state = $a->status === 'active' ? ($a->direction === 'outbound' ? 'hired_out' : 'hired_in') : 'reserved';

        return ['state' => $state, 'agreement' => $a->id, 'reference' => $a->reference, 'until' => self::local($a->status === 'active' ? $a->ends_at : $a->starts_at)];
    }

    /** "2026-12-01 09:00" in the workspace's time zone. */
    public static function local(?CarbonImmutable $at): string
    {
        return $at?->setTimezone(self::tz())->format('Y-m-d H:i') ?? '';
    }

    /** For a datetime-local input. */
    public static function inputValue(?CarbonImmutable $at): string
    {
        return $at?->setTimezone(self::tz())->format('Y-m-d\TH:i') ?? '';
    }

    /**
     * @param  list<string>  $resourceIds
     */
    /**
     * The shared availability check (ADR-0036), inside the caller's
     * transaction: locks the assets, then checks every hold, safety
     * restriction, blocking maintenance and hire-in window.
     *
     * @param  list<string>  $resourceIds
     */
    private static function mustBeFree(array $resourceIds, CarbonImmutable $from, CarbonImmutable $to, string $direction, RentalAgreement $agreement, string $field = 'resource_ids'): void
    {
        AssetAvailability::claim($resourceIds, $from, $to, $direction === 'inbound' ? AssetAvailability::INBOUND : AssetAvailability::OUTBOUND, self::ownHolds($agreement), $field);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private static function input(array $data, ?RentalAgreement $current): array
    {
        $errors = [];
        $direction = is_string($data['direction'] ?? null) ? $data['direction'] : ($current->direction ?? '');
        if (! array_key_exists($direction, RentalAgreement::DIRECTIONS)) {
            $errors['direction'] = 'Choose hired out or hired in.';
        }
        $party = is_string($data['party_id'] ?? null) ? RentalParty::query()->find($data['party_id']) : null;
        if ($party === null) {
            $errors['party_id'] = 'Choose the customer or provider.';
        } elseif (! $party->serves($direction)) {
            $errors['party_id'] = $direction === 'outbound' ? 'Choose a customer (hired out).' : 'Choose a provider (hired in).';
        } elseif (! $party->active && $party->id !== $current?->party_id) {
            $errors['party_id'] = 'This party is archived.';
        }
        $starts = self::moment($data['starts_at'] ?? null);
        $ends = self::moment($data['ends_at'] ?? null);
        if ($starts === null) {
            $errors['starts_at'] = 'Give the start.';
        }
        if ($ends === null) {
            $errors['ends_at'] = 'Give the agreed return.';
        } elseif ($starts !== null && $ends->lte($starts)) {
            $errors['ends_at'] = 'The return comes after the start.';
        }
        $maintenance = is_string($data['maintenance_by'] ?? null) && $data['maintenance_by'] !== '' ? $data['maintenance_by'] : 'owner';
        if (! array_key_exists($maintenance, RentalAgreement::MAINTENANCE_BY)) {
            $errors['maintenance_by'] = 'Choose who maintains it.';
        }
        foreach (['pickup_location_id', 'return_location_id'] as $field) {
            $id = $data[$field] ?? null;
            if (is_string($id) && $id !== '' && ! Location::query()->whereKey($id)->exists()) {
                $errors[$field] = 'Choose a location of this workspace.';
            }
        }
        $department = is_string($data['department_id'] ?? null) && $data['department_id'] !== '' ? $data['department_id'] : null;
        if ($department !== null && ! array_key_exists($department, Departments::names())) {
            $errors['department_id'] = 'Choose one of the workspace departments.';
        }
        $responsible = is_string($data['responsible_id'] ?? null) && $data['responsible_id'] !== '' ? $data['responsible_id'] : null;
        if ($responsible !== null && ! WorkspaceMember::query()->ofUser($responsible)->exists()) {
            $errors['responsible_id'] = 'Choose a member of this workspace.';
        }
        $assets = array_values(array_unique(array_filter(is_array($data['resource_ids'] ?? null) ? $data['resource_ids'] : [], 'is_string')));
        $found = LogResource::query()->whereIn('id', $assets)->where('kind', 'asset')->get();
        if (count($assets) > 50) {
            $errors['resource_ids'] = 'At most 50 assets on one agreement.';
        } elseif ($found->count() !== count($assets)) {
            $errors['resource_ids'] = 'Choose assets of this workspace.';
        } elseif ($found->contains(fn (LogResource $r) => in_array($r->lifecycle_stage, ['disposed', 'retired'], true))) {
            $errors['resource_ids'] = 'A disposed or retired asset is not hired.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [[
            'direction' => $direction, 'party_id' => $party?->id, 'starts_at' => $starts, 'ends_at' => $ends,
            'terms' => self::text($data['terms'] ?? null, 20000), 'maintenance_by' => $maintenance,
            'maintenance_note' => self::text($data['maintenance_note'] ?? null, 2000),
            'pickup_location_id' => is_string($data['pickup_location_id'] ?? null) && $data['pickup_location_id'] !== '' ? $data['pickup_location_id'] : null,
            'return_location_id' => is_string($data['return_location_id'] ?? null) && $data['return_location_id'] !== '' ? $data['return_location_id'] : null,
            'department_id' => $department, 'responsible_id' => $responsible,
            'remind_days_before' => is_numeric($data['remind_days_before'] ?? null) ? max(0, min(30, (int) $data['remind_days_before'])) : 2,
        ], $assets];
    }

    /**
     * @param  list<string>  $assets
     * @return array{added?: list<string>, removed?: list<string>}
     */
    private static function syncItems(RentalAgreement $agreement, array $assets): array
    {
        $existing = $agreement->items()->pluck('log_resource_id')->map(fn ($id) => (string) $id)->all();
        $add = array_values(array_diff($assets, $existing));
        $remove = array_values(array_diff($existing, $assets));
        foreach ($add as $id) {
            RentalItem::query()->create(['agreement_id' => $agreement->id, 'log_resource_id' => $id]);
        }
        if ($remove !== []) {
            $gone = $agreement->items()->whereIn('log_resource_id', $remove)->pluck('id');
            foreach ($gone as $itemId) {
                AssetAvailability::settle('rental', (string) $itemId, 'cancelled', null, 'Taken off the agreement');
            }
            $agreement->items()->whereIn('log_resource_id', $remove)->delete();
        }
        $labels = fn (array $ids) => array_values(LogResource::query()->whereIn('id', $ids)->get()->map(fn (LogResource $r) => $r->label())->all());

        return array_filter(['added' => $add !== [] ? $labels($add) : null, 'removed' => $remove !== [] ? $labels($remove) : null]);
    }

    private static function lock(RentalAgreement $agreement, mixed $revision): RentalAgreement
    {
        $locked = RentalAgreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();
        if ($revision !== null && $revision !== '' && (int) $revision !== $locked->revision) {
            throw ValidationException::withMessages(['agreement' => 'Someone changed this agreement since you opened it. Reload to see their change.']);
        }

        return $locked;
    }

    private static function moment(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof CarbonImmutable) {
            return $value;
        }
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?$/', $value) !== 1) {
            return null;
        }

        return CarbonImmutable::parse($value, self::tz())->utc();
    }

    private static function tz(): string
    {
        return Workspace::current()->timezone ?? 'UTC';
    }

    private static function text(mixed $value, int $max): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
