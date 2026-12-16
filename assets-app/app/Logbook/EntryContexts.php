<?php

namespace App\Logbook;

use App\Logbook\Models\AssetCheckout;
use App\Logbook\Models\AssetReservation;
use App\Logbook\Models\Dispatch;
use App\Logbook\Models\Entry;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheetVersion;
use App\Logbook\Models\RentalAgreement;
use App\Logbook\Models\RentalItem;
use App\Logbook\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ADR-0037 A12: an entry started from a check-out, booking, rental item or
 * trip. The record fills the entry's asset, its opening reading and any
 * reference field to it, and the entry is linked to it
 * (log_entries.context_type/context_id) so it appears on that record and,
 * through its asset, in the asset's history.
 *
 * Also the `reference` field type (A3): a rental, booking, check-out,
 * entry or task named by its reference code, checked to exist here.
 */
final class EntryContexts
{
    /** What an entry can be started from. */
    public const TYPES = ['checkout', 'booking', 'rental_item', 'trip'];

    /** What a reference field can point at, with how people name it. */
    public const REFERS_TO = [
        'rental' => 'Rental agreement',
        'booking' => 'Booking',
        'checkout' => 'Check-out',
        'entry' => 'Logsheet entry',
        'task' => 'Task',
    ];

    /** A reference code as people write it: CKO-2026-000012. */
    public const CODE = '/^[A-Z][A-Z0-9]{1,15}-\d{4}-\d{1,9}$/';

    /**
     * The record an entry starts from, still open for work, or a
     * validation error.
     *
     * @return array{type: string, id: string, resource_id: string, reading: string|null, measure: string|null, refers: string|null, reference: string|null, label: string}
     */
    public static function resolve(string $type, string $id, User $by): array
    {
        $refuse = fn (string $why) => throw ValidationException::withMessages(['context' => $why]);
        if (! in_array($type, self::TYPES, true) || ! Str::isUuid($id)) {
            $refuse('This entry was started from a record that is not known here.');
        }

        switch ($type) {
            case 'checkout':
                $c = AssetCheckout::query()->find($id);
                if ($c === null || ! in_array($c->status, ['pending', 'out'], true)) {
                    $refuse('This check-out is no longer out: the entry cannot be started from it.');
                }

                return ['type' => $type, 'id' => $c->id, 'resource_id' => $c->log_resource_id, 'reading' => $c->opening_reading === null ? null : (string) $c->opening_reading, 'measure' => $c->reading_measure,
                    'refers' => 'checkout', 'reference' => $c->reference, 'label' => 'Check-out '.$c->reference];

            case 'booking':
                $r = AssetReservation::query()->find($id);
                if ($r === null || ! in_array($r->status, ['confirmed', 'active'], true)) {
                    $refuse('This booking is not confirmed or in use: the entry cannot be started from it.');
                }

                return ['type' => $type, 'id' => $r->id, 'resource_id' => $r->log_resource_id, 'reading' => null, 'measure' => null,
                    'refers' => 'booking', 'reference' => $r->reference, 'label' => 'Booking '.($r->reference ?? self::localTime($r->starts_at))];

            case 'rental_item':
                $i = RentalItem::query()->with('agreement')->find($id);
                if ($i === null || $i->handed_over_at === null || $i->returned_at !== null) {
                    $refuse('This rental item is not out on hire: the entry cannot be started from it.');
                }

                return ['type' => $type, 'id' => $i->id, 'resource_id' => $i->log_resource_id, 'reading' => $i->opening_reading === null ? null : (string) $i->opening_reading, 'measure' => $i->reading_measure,
                    'refers' => 'rental', 'reference' => $i->agreement->reference, 'label' => 'Rental '.$i->agreement->reference];

            default:
                $d = Dispatch::query()->find($id);
                if ($d === null || ! in_array($d->status, ['planned', 'started'], true) || $d->user_id !== $by->id) {
                    $refuse('This trip is not yours to record, or it is already done.');
                }

                return ['type' => $type, 'id' => $d->id, 'resource_id' => $d->log_resource_id, 'reading' => null, 'measure' => null,
                    'refers' => null, 'reference' => null, 'label' => 'Planned trip'.($d->destination ? ' to '.$d->destination : '')];
        }
    }

    /**
     * The values a new entry starts with from its record: the asset in the
     * main asset field, the opening reading when the sheet measures the
     * same thing, and the record's code in a reference field to its kind.
     *
     * @param  array{resource_id: string, reading: string|null, measure: string|null, refers: string|null, reference: string|null}  $context
     * @return array<string, mixed>
     */
    public static function prefill(LogSheetVersion $version, array $context): array
    {
        $values = [];
        if (($subject = Recording::subjectField($version)) !== null) {
            $values[$subject] = $context['resource_id'];
        }
        $activity = Recording::activity($version);
        if ($activity !== null && $activity['start_field'] !== null && $context['reading'] !== null
            && ($context['measure'] === null || $context['measure'] === $activity['measure'])) {
            $values[$activity['start_field']] = self::reading($context['reading']);
        }
        if ($context['refers'] !== null && $context['reference'] !== null) {
            foreach ($version->fields as $field) {
                if ($field['type'] === 'reference' && ($field['refers_to'] ?? null) === $context['refers'] && ! isset($values[$field['name']])) {
                    $values[$field['name']] = $context['reference'];
                }
            }
        }

        return $values;
    }

    /**
     * Checks a new entry against the record it starts from: the same asset.
     *
     * @param  array{resource_id: string, label: string}  $context
     */
    public static function check(Entry $entry, array $context): void
    {
        if ($entry->resource_id !== null && $entry->resource_id !== $context['resource_id']) {
            $found = LogResource::query()->find($context['resource_id']);
            $code = $found instanceof LogResource ? $found->code : 'another asset';
            throw ValidationException::withMessages(['context' => "{$context['label']} is for {$code}. Record that asset, or start the entry from the log sheet."]);
        }
    }

    /**
     * How the entry's record reads on the entry.
     *
     * @return array{type: string, id: string, label: string}|null
     */
    public static function present(Entry $entry): ?array
    {
        if ($entry->context_type === null || $entry->context_id === null) {
            return null;
        }
        $label = match ($entry->context_type) {
            'checkout' => ($c = AssetCheckout::query()->find($entry->context_id)) !== null ? 'Check-out '.$c->reference : null,
            'booking' => ($r = AssetReservation::query()->find($entry->context_id)) !== null ? 'Booking '.($r->reference ?? self::localTime($r->starts_at)) : null,
            'rental_item' => ($i = RentalItem::query()->with('agreement')->find($entry->context_id)) !== null ? 'Rental '.$i->agreement->reference : null,
            'trip' => 'Planned trip',
            default => null,
        };

        return $label === null ? null : ['type' => $entry->context_type, 'id' => $entry->context_id, 'label' => $label];
    }

    /**
     * Entries started from records, for the records' pages.
     *
     * @param  array<int, mixed>  $ids
     * @return array<string, list<array{id: string, reference: string|null, sheet: string, status: string, occurredAt: string, by: string}>>
     */
    public static function entriesFor(string $type, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (Access::entries()->with(['sheet:id,name', 'creator:id,name'])->where('context_type', $type)->whereIn('context_id', $ids)->orderByDesc('occurred_at')->limit(200)->get() as $e) {
            $out[(string) $e->context_id][] = [
                'id' => $e->id, 'reference' => $e->reference, 'sheet' => $e->sheet->name, 'status' => $e->status,
                'occurredAt' => $e->occurred_at->toIso8601String(), 'by' => $e->creator->name ?? '',
            ];
        }

        return $out;
    }

    /** Whether a reference code names a record of that kind in this workspace. */
    public static function referenceExists(?string $kind, string $code): bool
    {
        $query = match ($kind) {
            'rental' => RentalAgreement::query(),
            'booking' => AssetReservation::query(),
            'checkout' => AssetCheckout::query(),
            'entry' => Entry::query()->whereNotIn('status', ['draft']),
            'task' => Task::query(),
            default => null,
        };

        return $query !== null && $query->where('reference', $code)->exists();
    }

    /**
     * Recent records a reference field may name, for the web form.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, array<int, array{value: string, label: string}>>
     */
    public static function options(array $fields): array
    {
        $kinds = array_values(array_unique(array_filter(array_map(fn (array $f) => $f['type'] === 'reference' ? ($f['refers_to'] ?? null) : null, $fields), is_string(...))));
        $out = [];
        foreach ($kinds as $kind) {
            $out[$kind] = match ($kind) {
                'rental' => RentalAgreement::query()->whereNotIn('status', ['cancelled'])->latest('starts_at')->limit(100)->get()
                    ->map(fn (RentalAgreement $a) => ['value' => $a->reference, 'label' => $a->reference.' · '.$a->status])->values()->all(),
                'booking' => AssetReservation::query()->with('resource:id,code')->whereNotNull('reference')->whereIn('status', ['confirmed', 'active', 'completed'])->latest('starts_at')->limit(100)->get()
                    ->map(fn (AssetReservation $r) => ['value' => (string) $r->reference, 'label' => $r->reference.' · '.($r->resource->code ?? '')])->values()->all(),
                'checkout' => AssetCheckout::query()->with('resource:id,code')->latest('released_at')->limit(100)->get()
                    ->map(fn (AssetCheckout $c) => ['value' => $c->reference, 'label' => $c->reference.' · '.($c->resource->code ?? '').' · '.$c->status])->values()->all(),
                'entry' => Access::entries()->whereNotNull('reference')->latest('occurred_at')->limit(100)->get()
                    ->map(fn (Entry $e) => ['value' => (string) $e->reference, 'label' => (string) $e->reference])->values()->all(),
                'task' => Task::query()->whereNotNull('reference')->latest('created_at')->limit(100)->get()
                    ->map(fn (Task $t) => ['value' => (string) $t->reference, 'label' => $t->reference.' · '.$t->title])->values()->all(),
                default => [],
            };
        }

        return $out;
    }

    /** A reading as the form shows it: 88.00 becomes 88, 1520.50 becomes 1520.5. */
    private static function reading(mixed $reading): string
    {
        return is_numeric($reading) ? rtrim(rtrim(number_format((float) $reading, 6, '.', ''), '0'), '.') : (string) $reading;
    }

    private static function localTime(\DateTimeInterface $at): string
    {
        return AssetAvailability::local(CarbonImmutable::instance($at));
    }
}
