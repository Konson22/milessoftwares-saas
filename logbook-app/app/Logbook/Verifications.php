<?php

namespace App\Logbook;

use App\Logbook\Models\Branch;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\ResourceSubcategory;
use App\Logbook\Models\Verification;
use App\Logbook\Models\VerificationItem;
use App\Models\User;
use App\Models\WorkspaceMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Physical verification counts (ADR-0034 §19).
 *
 * - Started by holders of assets.verify for a location (and the places
 *   under it), a department and/or a category: every current asset there
 *   is expected.
 * - Each asset is checked as found, missing, damaged or found elsewhere;
 *   an asset that turns up but was not expected is added (by code or QR).
 * - Closing reconciles: the counts are kept, a missing or damaged asset
 *   raises one issue each.
 *
 * ADR-0039 C3 (brief §21): campaigns have a due date, assigned officers
 * and may cover one custodian; each item keeps what was expected when the
 * campaign started. Outcomes add wrong custodian, condition mismatch and
 * unable to verify; scanning the same asset again is reported as a
 * duplicate. A finding never overwrites official records by itself:
 * discrepancies wait for approval by someone other than whoever recorded
 * them (verification.resolve), and only then change the location, the
 * condition or mark the asset lost. Custody is corrected through custody
 * workflows (return, transfer), never here.
 */
final class Verifications
{
    public const VERIFY = 'logbook.assets.verify';

    public const RESOLVE = 'logbook.verification.resolve';

    public static function resolves(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::RESOLVE) || $member->can('logbook.manage');
    }

    public static function verifies(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::VERIFY) || $member->can('logbook.assets.manage') || $member->can('logbook.manage');
    }

    /** @return Builder<Verification> */
    public static function visible(): Builder
    {
        $member = Member::current();
        abort_unless(self::verifies($member) || self::resolves($member) || $member->can('logbook.audit.view') || $member->can('logbook.reports.view'), 403);

        return Verification::query();
    }

    /** @param  array<string, mixed>  $data  title, location_id, department_id, category_id, branch_id, subcategory_id, holder_type, holder_id, notes */
    public static function start(array $data, User $by): Verification
    {
        abort_unless(self::verifies(), 403, 'You do not run verification counts here.');
        $errors = [];
        $title = self::text($data['title'] ?? null, 160);
        if ($title === null) {
            $errors['title'] = 'Name the count.';
        }
        $location = is_string($data['location_id'] ?? null) && $data['location_id'] !== '' ? Location::query()->find($data['location_id']) : null;
        $department = is_string($data['department_id'] ?? null) && $data['department_id'] !== '' ? $data['department_id'] : null;
        $category = is_string($data['category_id'] ?? null) && $data['category_id'] !== '' ? ResourceCategory::query()->find($data['category_id']) : null;
        if (is_string($data['location_id'] ?? null) && $data['location_id'] !== '' && $location === null) {
            $errors['location_id'] = 'Choose a location of this workspace.';
        }
        if ($department !== null && ! array_key_exists($department, Departments::names())) {
            $errors['department_id'] = 'Choose one of the workspace departments.';
        }
        // ADR-0040 O5: a branch the member reaches, and a subcategory (of the category, if one is chosen).
        $branch = is_string($data['branch_id'] ?? null) && $data['branch_id'] !== '' ? $data['branch_id'] : null;
        if ($branch !== null && (! Branch::query()->whereKey($branch)->exists() || ! MemberScopes::reachesBranch($branch))) {
            $errors['branch_id'] = 'Choose a branch you look after.';
        }
        $subcategory = is_string($data['subcategory_id'] ?? null) && $data['subcategory_id'] !== '' ? ResourceSubcategory::query()->find($data['subcategory_id']) : null;
        if (is_string($data['subcategory_id'] ?? null) && $data['subcategory_id'] !== '' && ($subcategory === null || ($category !== null && $subcategory->category_id !== $category->id))) {
            $errors['subcategory_id'] = 'Choose a subcategory of the chosen category.';
        }
        // ADR-0039 C3: one custodian's assets, a due date, assigned officers.
        $holderType = in_array($data['holder_type'] ?? null, ['user', 'person'], true) ? $data['holder_type'] : null;
        $holderId = $holderType !== null && is_string($data['holder_id'] ?? null) && $data['holder_id'] !== '' ? $data['holder_id'] : null;
        if ($holderType !== null && $holderId === null) {
            $errors['holder_id'] = 'Choose the custodian.';
        }
        $due = is_string($data['due_on'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['due_on']) === 1 ? $data['due_on'] : null;
        $officers = array_values(array_filter(is_array($data['officer_ids'] ?? null) ? $data['officer_ids'] : [], 'is_string'));
        foreach ($officers as $officer) {
            if (! WorkspaceMember::query()->ofUser($officer)->exists()) {
                $errors['officer_ids'] = 'Choose members of this workspace.';
            }
        }
        if ($location === null && $department === null && $category === null && $holderId === null && $branch === null && $subcategory === null
            && ! filter_var($data['all_assets'] ?? false, FILTER_VALIDATE_BOOL)) {
            $errors['location_id'] = 'Choose where, which branch, department, category or custodian to count, or every asset.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($data, $by, $title, $location, $department, $category, $holderType, $holderId, $due, $officers, $branch, $subcategory) {
            $session = Verification::query()->create([
                'reference' => References::next(References::VERIFICATIONS['sequence'], References::VERIFICATIONS['prefix']),
                'title' => $title, 'location_id' => $location?->id, 'department_id' => $department, 'category_id' => $category?->id,
                'notes' => self::text($data['notes'] ?? null), 'started_by' => $by->id,
                'due_on' => $due, 'officer_ids' => $officers === [] ? null : $officers, 'holder_type' => $holderType, 'holder_id' => $holderId,
                'branch_id' => $branch, 'subcategory_id' => $subcategory?->id,
            ]);
            $places = $location !== null ? self::under($location->id) : null;
            $held = $holderId !== null ? ResourceAssignment::query()->where('role', 'custodian')->whereNull('ended_at')
                ->where($holderType === 'user' ? 'user_id' : 'person_id', $holderId)
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', Assignments::today()))->select('log_resource_id') : null;
            // ADR-0040 O5: an office or store counts what is there and what is assigned to it.
            $assignedThere = $places !== null ? ResourceAssignment::query()->where('role', 'custodian')->whereNull('ended_at')->whereIn('location_id', $places)
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', Assignments::today()))->select('log_resource_id') : null;
            // Within the starter's branch reach; the snapshot of what is expected (brief §21).
            $assets = Assets::visible()->where('kind', 'asset')->whereNotIn('lifecycle_stage', ['disposed', 'retired'])
                ->when($places !== null, fn (Builder $q) => $q->where(fn (Builder $w) => $w->whereIn('location_id', $places)->orWhereIn('id', $assignedThere)))
                ->when($branch !== null, fn (Builder $q) => $q->where('branch_id', $branch))
                ->when($subcategory !== null, fn (Builder $q) => $q->where('subcategory_id', $subcategory->id))
                ->when($department !== null, fn (Builder $q) => $q->where('department_id', $department))
                ->when($category !== null, fn (Builder $q) => $q->where('category_id', $category->id))
                ->when($held !== null, fn (Builder $q) => $q->whereIn('id', $held))
                ->with('location')->get();
            foreach ($assets as $asset) {
                $custody = Assignments::custodianRow($asset->id);
                VerificationItem::query()->create([
                    'verification_id' => $session->id, 'resource_id' => $asset->id, 'expected' => true,
                    'expected_location_id' => $asset->location_id, 'expected_location' => $asset->location?->path(),
                    'expected_holder' => $custody?->holder(), 'expected_condition' => $asset->condition,
                    // ADR-0040 O5: the expected branch, assignment and accountable custodian.
                    'expected_branch_id' => $asset->branch_id, 'expected_assignment' => $custody !== null ? ($custody->assignment_type ?? 'staff') : 'unallocated',
                    'expected_custodian' => $custody === null ? null : (mb_substr((string) ($custody->assignment_type === 'staff' ? $custody->holder() : $custody->accountable?->name), 0, 200) ?: null),
                ]);
            }
            AuditTrail::record('verification.started', $session, $by, ['assets' => $assets->count()]);

            return $session;
        });
    }

    /** @param  array<string, mixed>  $data  result, condition, seen_location_id, seen_holder, note, photo */
    public static function check(Verification $session, VerificationItem $item, array $data, User $by): VerificationItem
    {
        self::mustBeOpen($session);
        $result = is_string($data['result'] ?? null) ? $data['result'] : '';
        if (! array_key_exists($result, Verification::RESULTS)) {
            throw ValidationException::withMessages(['result' => 'Choose one of the outcomes offered.']);
        }
        $condition = is_string($data['condition'] ?? null) && $data['condition'] !== '' ? $data['condition'] : null;
        if ($condition !== null && ! array_key_exists($condition, LogResource::CONDITIONS)) {
            throw ValidationException::withMessages(['condition' => 'Choose one of the conditions offered.']);
        }
        $seen = is_string($data['seen_location_id'] ?? null) && $data['seen_location_id'] !== '' ? $data['seen_location_id'] : null;
        if ($result === 'elsewhere' && ($seen === null || ! Location::query()->whereKey($seen)->exists())) {
            throw ValidationException::withMessages(['seen_location_id' => 'Say where it was found.']);
        }
        $note = self::text($data['note'] ?? null, 500);
        if (in_array($result, ['missing', 'damaged', 'unable'], true) && $note === null) {
            throw ValidationException::withMessages(['note' => match ($result) {
                'missing' => 'Say where you looked.', 'unable' => 'Say why it could not be verified.', default => 'Describe the damage.',
            }]);
        }
        $seenHolder = self::text($data['seen_holder'] ?? null, 200);
        if ($result === 'wrong_custodian' && $seenHolder === null) {
            throw ValidationException::withMessages(['seen_holder' => 'Say who actually holds it.']);
        }
        if ($result === 'condition_mismatch' && $condition === null) {
            throw ValidationException::withMessages(['condition' => 'Say the condition it is actually in.']);
        }
        // ADR-0040 O5: the branch it was actually found in, and an optional photo (brief §22).
        $seenBranch = match (true) {
            $result === 'missing' || $result === 'unable' => null,
            $result === 'elsewhere' => Location::query()->whereKey($seen)->value('branch_id') ?? $item->expected_branch_id,
            default => $item->expected_branch_id,
        };
        $photo = $data['photo'] ?? null;
        $photoPath = $item->photo_path;
        if ($photo instanceof UploadedFile) {
            $stored = $photo->storeAs("logbook/{$session->organization_id}/verifications/{$session->id}", Str::uuid7()->toString().'.'.strtolower($photo->guessExtension() ?? 'jpg'), Attachments::DISK);
            if ($stored === false) {
                throw ValidationException::withMessages(['photo' => 'The photo could not be stored. Try again.']);
            }
            $photoPath = $stored;
        }
        $item->forceFill([
            'result' => $result, 'condition' => in_array($result, ['missing', 'unable'], true) ? null : $condition,
            'seen_location_id' => $result === 'elsewhere' ? $seen : null, 'seen_holder' => $result === 'wrong_custodian' ? $seenHolder : null,
            'seen_branch_id' => $seenBranch, 'photo_path' => $photoPath,
            'note' => $note, 'checked_by' => $by->id, 'checked_at' => now(), 'scan_count' => max(1, $item->scan_count),
        ])->save();

        return $item;
    }

    /**
     * A scan during the count (scanner, camera or typed code): an expected
     * asset not yet checked is verified; one already checked is reported as
     * a duplicate scan and left as it is; an unknown one is added as
     * unexpected.
     *
     * @return array{item: VerificationItem, duplicate: bool}
     */
    public static function scan(Verification $session, string $code, User $by): array
    {
        self::mustBeOpen($session);
        $term = trim($code);
        if (preg_match('~/a/([A-Za-z0-9]{24,40})(?:[/?#]|$)~', $term, $m) === 1) {
            $term = $m[1];
        }
        $resource = AssetQr::find($term) ?? Assets::visible()->where('kind', 'asset')->where(fn (Builder $q) => $q->whereRaw('lower(code) = ?', [mb_strtolower($term)])
            ->orWhereRaw('lower(barcode) = ?', [mb_strtolower($term)])->orWhereRaw('lower(serial_number) = ?', [mb_strtolower($term)]))->first();
        if ($resource === null) {
            throw ValidationException::withMessages(['code' => 'No asset has this code, barcode or label.']);
        }

        return DB::transaction(function () use ($session, $resource, $by) {
            $item = VerificationItem::query()->where('verification_id', $session->id)->where('resource_id', $resource->id)->lockForUpdate()->first();
            if ($item === null) {
                return ['item' => self::addFound($session, $resource->code, $by), 'duplicate' => false];
            }
            $duplicate = $item->scan_count > 0 || $item->result !== null;
            $item->forceFill([
                'scan_count' => $item->scan_count + 1, 'last_scanned_at' => now(),
                ...($item->result === null ? ['result' => 'found', 'condition' => $resource->condition, 'checked_by' => $by->id, 'checked_at' => now()] : []),
            ])->save();

            return ['item' => $item, 'duplicate' => $duplicate];
        });
    }

    /**
     * Someone other than whoever recorded the finding approves the
     * correction (records change then) or rejects it (nothing changes).
     */
    public static function resolve(VerificationItem $item, string $decision, ?string $note, User $by): VerificationItem
    {
        abort_unless(self::resolves(), 403, 'Only those who resolve verification discrepancies decide this.');
        $note = self::text($note) ?? throw ValidationException::withMessages(['resolution_note' => 'Say why.']);

        return DB::transaction(function () use ($item, $decision, $note, $by) {
            $item = VerificationItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            if ($item->resolution !== 'pending') {
                throw ValidationException::withMessages(['resolution' => 'Nothing is waiting for a decision on this finding.']);
            }
            if ($item->checked_by === $by->id) {
                abort(403, 'Whoever recorded the finding does not approve its correction.');
            }
            $session = Verification::query()->findOrFail($item->verification_id);
            $resource = LogResource::query()->whereKey($item->resource_id)->lockForUpdate()->firstOrFail();
            if ($decision === 'approve') {
                $place = $item->result === 'elsewhere' ? $item->seen_location_id : (! $item->expected ? $session->location_id : null);
                if ($place !== null && $place !== $resource->location_id) {
                    Movements::record($resource, 'verification', [
                        'from' => Assignments::custodianRow($resource->id), 'to_location_id' => $place,
                        'reason' => "Found elsewhere during {$session->reference}: {$note}", 'initiated_by' => $item->checked_by,
                        'approved_by' => $by->id, 'executed_by' => $by->id,
                        'source_type' => 'verification', 'source_id' => $session->id, 'source_reference' => $session->reference,
                    ]);
                    $from = $resource->location?->path();
                    $resource->forceFill(['location_id' => $place])->save();
                    $resource->unsetRelation('location');
                    AuditTrail::record('resource.location_changed', $resource, $by, ['from' => $from, 'to' => $resource->location?->path(), 'verification' => $session->reference]);
                }
                if (in_array($item->result, ['condition_mismatch', 'damaged'], true) && $item->condition !== null && $item->condition !== $resource->condition) {
                    $resource->forceFill(['condition' => $item->condition])->save();
                }
                if ($item->result === 'missing' && $resource->lost_at === null) {
                    AssetRegister::reportLost($resource, "Missing at verification {$session->reference}: {$item->note}", $by, $session->reference);
                }
            }
            $item->forceFill([
                'resolution' => $decision === 'approve' ? 'approved' : 'rejected', 'resolution_note' => $note,
                'resolved_by' => $by->id, 'resolved_at' => now(),
            ])->save();
            AuditTrail::record('verification.discrepancy_'.($decision === 'approve' ? 'approved' : 'rejected'), $session, $by, [
                'asset' => $resource->label(), 'result' => Verification::RESULTS[$item->result ?? ''] ?? 'Unexpected asset', 'note' => $note,
            ]);

            return $item;
        });
    }

    /** An asset found during the count that was not expected there. */
    public static function addFound(Verification $session, string $codeOrToken, User $by): VerificationItem
    {
        self::mustBeOpen($session);
        $term = trim($codeOrToken);
        $resource = LogResource::query()->where('code', $term)->orWhere('qr_token', $term)->orWhere('barcode', $term)->first();
        if ($resource === null) {
            throw ValidationException::withMessages(['code' => 'No asset has this code, barcode or label.']);
        }
        $item = VerificationItem::query()->where('verification_id', $session->id)->where('resource_id', $resource->id)->first();
        if ($item !== null) {
            return $item;
        }

        return VerificationItem::query()->create([
            'verification_id' => $session->id, 'resource_id' => $resource->id, 'expected' => false,
            'result' => 'found', 'checked_by' => $by->id, 'checked_at' => now(),
        ]);
    }

    /** Reconciles and closes the count (see the class comment). */
    public static function close(Verification $session, User $by, ?string $notes): Verification
    {
        return DB::transaction(function () use ($session, $by, $notes) {
            $session = Verification::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            self::mustBeOpen($session);
            $items = $session->items()->with('resource')->get();
            $unchecked = $items->whereNull('result')->count();
            if ($unchecked > 0) {
                throw ValidationException::withMessages(['verification' => "{$unchecked} ".($unchecked === 1 ? 'asset is' : 'assets are').' not checked yet. Mark each found, missing, damaged or found elsewhere.']);
            }
            $summary = ['expected' => $items->where('expected', true)->count(), 'unexpected' => $items->where('expected', false)->count()];
            foreach (array_keys(Verification::RESULTS) as $result) {
                $summary[$result] = $items->where('result', $result)->count();
            }
            foreach ($items as $item) {
                if (in_array($item->result, ['missing', 'damaged'], true) && $item->exception_id === null) {
                    $issue = LogException::query()->create([
                        'reference' => References::next(References::EXCEPTIONS['sequence'], References::EXCEPTIONS['prefix']),
                        'title' => mb_substr(($item->result === 'missing' ? 'Missing at verification: ' : 'Damaged at verification: ').$item->resource->label(), 0, 160),
                        'description' => "{$session->reference} · {$session->title}: {$item->note}",
                        'source' => 'manual', 'severity' => $item->result === 'missing' ? 'high' : 'medium',
                        'category' => $item->result === 'missing' ? 'missing' : 'damage',
                        'resource_id' => $item->resource_id, 'raised_by' => $by->id,
                    ]);
                    AuditTrail::record('exception.raised', $issue, $by, ['verification' => $session->reference]);
                    Notifications::later(Exceptions::class, 'notifyRaised', [$issue->id, $by->id]);
                    $item->forceFill(['exception_id' => $issue->id])->save();
                }
                // ADR-0039 C3: findings wait for approval; nothing official changes on close.
                if (in_array($item->result, Verification::DISCREPANCIES, true) || ! $item->expected) {
                    $item->forceFill(['resolution' => 'pending'])->save();
                }
                if (! in_array($item->result, ['missing', 'unable'], true)) {
                    $item->resource->forceFill(['last_verified_at' => $item->checked_at ?? now()])->save();
                }
                AuditTrail::record('resource.verified', $item->resource, $by, ['verification' => $session->reference, 'result' => Verification::RESULTS[$item->result ?? ''] ?? $item->result]);
            }
            $session->forceFill([
                'status' => 'closed', 'closed_by' => $by->id, 'closed_at' => now(), 'summary' => $summary,
                'notes' => self::text($notes) ?? $session->notes,
            ])->save();
            AuditTrail::record('verification.closed', $session, $by, $summary);

            return $session;
        });
    }

    /** @return list<string> the location and every place under it */
    public static function under(string $locationId): array
    {
        $ids = [$locationId];
        $frontier = [$locationId];
        while ($frontier !== []) {
            $frontier = Location::query()->whereIn('parent_id', $frontier)->pluck('id')->map(fn ($id) => (string) $id)->all();
            $ids = [...$ids, ...$frontier];
        }

        return array_values(array_unique($ids));
    }

    private static function mustBeOpen(Verification $session): void
    {
        abort_unless(self::verifies(), 403, 'You do not run verification counts here.');
        if ($session->status !== 'open') {
            throw ValidationException::withMessages(['verification' => 'This count is closed.']);
        }
    }

    private static function text(mixed $value, int $max = 5000): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
