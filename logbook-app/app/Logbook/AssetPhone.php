<?php

namespace App\Logbook;

use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\Verification;
use App\Logbook\Models\WorkFile;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The asset side of the phone (ADR-0034 phase 4): My assets, what a scan
 * opens, and the field actions (report an issue, request maintenance).
 * A scan resolves a label's random token inside the signed-in workspace:
 * the token itself names nothing, and the asset shown is only what the
 * member may already see on the web.
 */
final class AssetPhone
{
    /**
     * Assets in my custody, assigned to me today, or on their way to me.
     *
     * @return list<array<string, mixed>>
     */
    public static function mine(User $me): array
    {
        $today = Assignments::today();
        $custody = ResourceAssignment::query()->where('role', 'custodian')->where('user_id', $me->id)
            ->whereDate('starts_on', '<=', $today)->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))
            ->pluck('log_resource_id')->map(fn ($id) => (string) $id)->all();
        // Standing assignments include custody: "assigned" means allowed to use it without holding it.
        $assigned = array_values(array_diff(Assignments::assetIdsFor($me->id, $today), $custody));
        $incoming = AssetTransfer::query()->whereIn('status', ['approved', 'in_transit'])->where('to_type', 'user')->where('to_id', $me->id)
            ->pluck('resource_id')->map(fn ($id) => (string) $id)->all();
        $ids = array_values(array_unique([...$custody, ...$assigned, ...$incoming]));
        $open = LogException::query()->whereIn('resource_id', $ids)->whereIn('status', LogException::OPEN)
            ->selectRaw('resource_id, count(*) as n')->groupBy('resource_id')->pluck('n', 'resource_id');

        return array_values(LogResource::query()->whereIn('id', $ids)->with('location.parent')->orderBy('code')->get()
            ->map(fn (LogResource $r) => [
                ...self::summary($r),
                'roles' => array_values(array_filter([
                    in_array($r->id, $custody, true) ? 'custodian' : null,
                    in_array($r->id, $assigned, true) ? 'assigned' : null,
                    in_array($r->id, $incoming, true) ? 'incoming' : null,
                ])),
                'openIssues' => (int) ($open[$r->id] ?? 0),
            ])->all());
    }

    /** By a label's token, code or barcode; null when nothing matches here. */
    public static function scan(string $term): ?LogResource
    {
        $term = trim($term);
        if ($term === '' || mb_strlen($term) > 128) {
            return null;
        }
        // A label encodes the scan address: take the token from its last segment.
        if (preg_match('#/a/([A-Za-z0-9]{16,64})/?$#', $term, $m) === 1) {
            $found = AssetQr::find($m[1]);

            return $found !== null && Assets::reaches($found->id) ? $found : null;
        }

        $found = AssetQr::find($term) ?? Assets::visible()->where(fn ($q) => $q->where('code', $term)->orWhere('barcode', $term))->first();

        return $found !== null && Assets::reaches($found->id) ? $found : null;
    }

    /** @return array<string, mixed> */
    public static function detail(LogResource $r, User $me): array
    {
        $member = Member::current();
        $today = Assignments::today();
        $custodian = Assignments::custodianRow($r->id);
        $soon = CarbonImmutable::now(Workspace::current()->timezone ?? 'UTC')->addDays(30)->toDateString();
        $incoming = AssetTransfer::query()->where('resource_id', $r->id)->whereIn('status', AssetTransfer::OPEN)->latest('created_at')->first();
        $sheetIds = DB::table('log_sheet_resources')->where('organization_id', $r->organization_id)->where('log_resource_id', $r->id)->pluck('log_sheet_id');
        $writable = Access::writableSheets()->whereIn('id', $sheetIds)->where('status', 'active')->get(['id', 'code', 'name']);
        $closedStage = in_array($r->lifecycle_stage, ['disposed', 'retired'], true);

        return [
            ...self::summary($r),
            'description' => $r->description ?? null,
            'operationalNote' => $r->operational_note,
            'custodian' => $custodian?->holder(),
            'mine' => $custodian?->user_id === $me->id,
            'assignedToday' => Assignments::allows($r->id, $me->id, $today),
            'issues' => LogException::query()->where('resource_id', $r->id)->whereIn('status', LogException::OPEN)->latest('created_at')->limit(20)->get()
                ->map(fn (LogException $e) => ['id' => $e->id, 'reference' => $e->reference, 'title' => $e->title, 'severity' => $e->severity,
                    'status' => Exceptions::label($e->status), 'restriction' => $e->restriction])->values()->all(),
            'maintenance' => Maintenance::query()->where('resource_id', $r->id)->whereNotIn('status', Maintenance::ENDED)->latest('created_at')->limit(20)->get()
                ->map(fn (Maintenance $m) => ['id' => $m->id, 'reference' => $m->reference, 'title' => $m->title, 'status' => $m->status,
                    'dueOn' => $m->due_on?->toDateString()])->values()->all(),
            'documents' => WorkFile::query()->where('resource_id', $r->id)->whereNotNull('expires_on')->whereDate('expires_on', '<=', $soon)->orderBy('expires_on')->get()
                ->map(fn (WorkFile $f) => ['name' => $f->name, 'type' => $f->doc_type, 'expiresOn' => $f->expires_on?->toDateString(),
                    'expired' => $f->expires_on !== null && $f->expires_on->toDateString() < $today])->values()->all(),
            'rental' => Rentals::views() ? Rentals::stateOf($r->id) : null,
            'transfer' => $incoming === null ? null : [
                'id' => $incoming->id, 'reference' => $incoming->reference, 'status' => $incoming->status, 'to' => Transfers::destination($incoming),
                'canReceive' => Transfers::receivable($incoming) && Transfers::receives($incoming, $member),
            ],
            'sheets' => $writable->map(fn (LogSheet $s) => ['id' => $s->id, 'code' => $s->code, 'name' => $s->name])->values()->all(),
            // ADR-0036 phase 5: the booking to release, the check-out to confirm or check in.
            'booking' => BookingPhone::forAsset($r, $me),
            'can' => [
                'reportIssue' => ! $closedStage && self::reports($r, $me),
                'requestMaintenance' => ! $closedStage && MaintenanceWork::requests($member),
            ],
        ];
    }

    /** Who reports an issue from the phone: anyone looking after the asset, or the people who run assets and work. */
    public static function reports(LogResource $r, User $me): bool
    {
        $member = Member::current();
        if ($member->can(Tasks::MANAGE) || Gate::allows('manage-assets') || $member->can(Exceptions::RESOLVE)) {
            return true;
        }

        return Assignments::custodianRow($r->id)?->user_id === $me->id || Assignments::allows($r->id, $me->id, Assignments::today());
    }

    /** @param  array<string, mixed>  $data  key, title, description, severity, category, restriction */
    public static function reportIssue(LogResource $r, array $data, User $by): LogException
    {
        abort_unless(self::reports($r, $by), 403, 'Only people looking after this asset report issues on it here.');
        $key = is_string($data['key'] ?? null) ? $data['key'] : null;
        if ($key !== null && ($done = LogException::query()->where('client_key', $key)->first()) !== null) {
            return $done;
        }
        if (in_array($r->lifecycle_stage, ['disposed', 'retired'], true)) {
            throw ValidationException::withMessages(['resource' => "This asset is {$r->lifecycle_stage}."]);
        }
        try {
            return DB::transaction(fn () => Exceptions::raiseOnAsset($r, [...$data, 'category' => $data['category'] ?? 'other'], $by, key: $key));
        } catch (UniqueConstraintViolationException) {
            return LogException::query()->where('client_key', $key)->firstOrFail();
        }
    }

    /** @param  array<string, mixed>  $data  key, title, description, priority */
    public static function requestMaintenance(LogResource $r, array $data, User $by): Maintenance
    {
        $key = is_string($data['key'] ?? null) ? $data['key'] : null;
        if ($key !== null && ($done = Maintenance::query()->where('client_key', $key)->first()) !== null) {
            return $done;
        }
        try {
            return DB::transaction(function () use ($r, $data, $by, $key) {
                $record = MaintenanceWork::request([
                    'resource_id' => $r->id, 'title' => $data['title'] ?? null, 'description' => $data['description'] ?? null,
                    'priority' => $data['priority'] ?? 'normal',
                ], $by);
                if ($key !== null) {
                    $record->forceFill(['client_key' => $key])->save();
                }

                return $record;
            });
        } catch (UniqueConstraintViolationException) {
            return Maintenance::query()->where('client_key', $key)->firstOrFail();
        }
    }

    /**
     * Open counts the member takes part in, for the phone's count screen.
     *
     * @return list<array<string, mixed>>
     */
    public static function verifications(): array
    {
        if (! Verifications::verifies()) {
            return [];
        }

        $sessions = Verification::query()->where('status', 'open')->withCount(['items', 'items as checked_count' => fn ($q) => $q->whereNotNull('result')])
            ->latest('created_at')->limit(30)->get();
        $places = Location::query()->whereIn('id', $sessions->pluck('location_id')->filter())->get()->keyBy('id');

        return array_values($sessions
            ->map(fn (Verification $v) => ['id' => $v->id, 'reference' => $v->reference, 'title' => $v->title,
                'location' => $v->location_id !== null ? $places->get($v->location_id)?->path() : null,
                'items' => (int) $v->getAttribute('items_count'), 'checked' => (int) $v->getAttribute('checked_count')])->all());
    }

    /** @return array<string, mixed> */
    private static function summary(LogResource $r): array
    {
        return [
            'id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'label' => $r->label(), 'type' => $r->type,
            'condition' => $r->condition, 'operationalStatus' => $r->operational_status, 'stage' => $r->lifecycle_stage,
            'location' => $r->location?->path(),
        ];
    }
}
